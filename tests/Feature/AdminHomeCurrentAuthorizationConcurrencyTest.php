<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Role;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminHomeCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current admin home reader serialization requires PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'consultation_slots', 'consultations', 'consultation_requests', 'consultation_grants', 'consultation_grant_uses', 'package_purchases', 'notifications', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$request=\Illuminate\Http\Request::create('/admin','GET');$request->headers->set('X-Inertia','true');$app->instance('request',$request);$app->make('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$result=app(\App\Http\Controllers\PanelController::class)->dashboard($request,'admin')->toResponse($request);$data=json_decode($result->getContent(),true,flags:JSON_THROW_ON_ERROR);echo 'OK:'.json_encode(['stats'=>$data['props']['stats'],'courses'=>$data['props']['courses'],'enrollments'=>$data['props']['enrollments']],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id], base_path(), null, null, 20);
    }

    private function waitOnAccount(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput());
        preg_match('/BACKEND:(\d+)/', $process->getOutput(), $backend);
        $this->assertNotEmpty($backend);
        $blocked = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            DB::select('select pg_stat_clear_snapshot()');
            $blocked = (bool) DB::selectOne("select exists(select 1 from pg_stat_activity where pid = ? and wait_event_type = 'Lock') as waiting", [(int) $backend[1]])->waiting;
            if ($blocked) {
                break;
            }
            usleep(10000);
        }
        $this->assertTrue($blocked, 'The child must actually wait on this account row before reading counts or previews.');
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function authorityChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_admin_home_rechecks_current_active_verified_admin_before_counts(string $change): void
    {
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            match ($change) {
                'activity' => User::whereKey($this->admin->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->admin->id)->update(['phone_verified_at' => null]),
                'role' => $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id')),
            };
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_admin_home_reads_committed_actual_free_enrollment_without_repeating_its_audit(): void
    {
        $student = User::factory()->create();
        $student->roles()->attach(Role::where('key', 'student')->value('id'));
        $course = Course::factory()->create(['price' => 0, 'is_published' => true]);
        $cohort = Cohort::factory()->create(['course_id' => $course->id]);
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $enrollment = app(EnrollmentService::class)->reserve($student, $cohort);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $data = json_decode(substr($out, 3), true);
        $this->assertSame(['stats' => ['users' => 2, 'courses' => 1, 'organizations' => 0, 'enrollments' => 1], 'courses' => [], 'enrollments' => []], $data);
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(1, AuditEvent::where('action', 'enrollment.created')->count());
        $this->assertSame($before, $this->snapshot());
    }
}
