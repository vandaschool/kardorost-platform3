<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Consultation;
use App\Models\ConsultationSlot;
use App\Models\Enrollment;
use App\Models\LiveSession;
use App\Models\Role;
use App\Models\User;
use App\Services\ConsultationService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StudentHomeCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $student;

    private Enrollment $enrollment;

    private Consultation $consultation;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current home authorization and account lock ordering require PostgreSQL.');
        }
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id]);
        $this->withoutVite();
        LiveSession::factory()->create(['cohort_id' => $this->enrollment->cohort_id, 'title' => 'Software-only next class122']);
        Assignment::factory()->create(['cohort_id' => $this->enrollment->cohort_id, 'closes_at' => now()->addDay()]);
        $this->consultation = app(ConsultationService::class)->book($this->student, ConsultationSlot::factory()->create(), 'SOFTWARE-ONLY-HOME-CONSULTATION-129');
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'consultation_slots', 'consultations', 'consultation_requests', 'consultation_grants', 'consultation_grant_uses', 'package_purchases', 'notifications', 'enrollments', 'live_sessions', 'attendances', 'assignments', 'submissions', 'submission_reviews', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$request=\Illuminate\Http\Request::create('/student','GET');$request->headers->set('X-Inertia','true');$app->instance('request',$request);$app->make('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$result=app(\App\Http\Controllers\PanelController::class)->dashboard($request,'student')->toResponse($request);$data=json_decode($result->getContent(),true,flags:JSON_THROW_ON_ERROR);echo 'OK:'.json_encode(['stats'=>$data['props']['stats'],'previews'=>$data['props']['enrollments'],'next_session'=>$data['props']['next_session'],'assignment_deadline'=>$data['props']['assignment_deadline'],'next_consultation'=>$data['props']['next_consultation']],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->student->id], base_path(), null, null, 20);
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
    public function test_waiting_home_rechecks_current_active_verified_student_before_private_data(string $change): void
    {
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereKey($this->student->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            match ($change) {
                'activity' => User::whereKey($this->student->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->student->id)->update(['phone_verified_at' => null]),
                'role' => $this->student->roles()->sync(Role::where('key', 'coach')->pluck('id')),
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

    public function test_home_waiting_for_a_current_account_reads_the_committed_enrollment_status_without_mutating_history(): void
    {
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $page) => $page->where('next_session.enrollment_id', $this->enrollment->id)->where('assignment_deadline.enrollment_id', $this->enrollment->id));
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereKey($this->student->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $this->enrollment->update(['status' => 'cancelled']);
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
        $this->assertSame($this->consultation->id, $data['next_consultation']['id']);
        $this->assertCount(7, $data['next_consultation']);
        unset($data['next_consultation']);
        $this->assertSame(['stats' => ['courses' => 1, 'active' => 0, 'pending' => 0], 'previews' => [], 'next_session' => null, 'assignment_deadline' => null], $data);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_home_hides_a_real_cancelled_consultation_without_changing_courses_or_history(): void
    {
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereIn('id', [$this->student->id, $this->consultation->slot->coach_id])->orderBy('id')->lockForUpdate()->get();
            ConsultationSlot::whereKey($this->consultation->consultation_slot_id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            app(ConsultationService::class)->change($this->student, $this->consultation, 1, 'cancel', 'SOFTWARE-ONLY-HOME-CANCELLATION-129', null);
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
        $this->assertNull($data['next_consultation']);
        $this->assertSame($this->enrollment->id, $data['next_session']['enrollment_id']);
        $this->assertSame($this->enrollment->id, $data['assignment_deadline']['enrollment_id']);
        $this->assertSame(1, $data['stats']['active']);
        $this->assertSame($before, $this->snapshot());
    }
}
