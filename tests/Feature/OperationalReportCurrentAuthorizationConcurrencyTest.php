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

class OperationalReportCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current report and export authorization races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'enrollments', 'installments', 'payments', 'payment_allocations', 'refunds', 'refund_events', 'organization_invoices', 'organization_payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $operation): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$service=app(\App\Services\OperationalReports::class);$filters=$service->filters(['dataset'=>'enrollments']);if($argv[2]==='view'){$data=$service->view($actor,$filters,1,'http://localhost/admin/reports');echo 'OK:'.$data['summary']['totals']['new_enrollments'];}else{$prepared=$service->prepare($actor,$filters);$csv=stream_get_contents($prepared['stream']);fclose($prepared['stream']);echo 'OK:export:'.substr_count(rtrim($csv),"\n");}}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, $operation], base_path(), null, null, 20);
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
        return [['activity', 'view'], ['role', 'view'], ['verified', 'view'], ['activity', 'prepare'], ['role', 'prepare'], ['verified', 'prepare']];
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_report_or_export_rechecks_current_full_admin_before_data_and_audit(string $change, string $operation): void
    {
        $process = $this->process($operation);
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

    public static function readOperations(): array
    {
        return [['view'], ['prepare']];
    }

    #[DataProvider('readOperations')]
    public function test_report_waiting_on_admin_account_reads_a_real_committed_free_enrollment_without_inverse_parent_locks(string $operation): void
    {
        $this->admin->roles()->attach(Role::where('key', 'student')->value('id'));
        $course = Course::factory()->create(['price' => 0, 'is_published' => true]);
        $cohort = Cohort::factory()->create(['course_id' => $course->id, 'registration_open' => true]);
        $process = $this->process($operation);
        DB::beginTransaction();
        try {
            Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $enrollment = app(EnrollmentService::class)->reserve($this->admin, $cohort);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame($operation === 'view' ? 'OK:1' : 'OK:export:1', $this->processOutput($process));
        $after = $this->snapshot();
        unset($before['audit_events'], $after['audit_events']);
        $this->assertSame($before, $after);
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(1, AuditEvent::where('action', $operation === 'view' ? 'operational_report.viewed' : 'operational_report.exported')->count());
        $this->assertSame(1, AuditEvent::where('action', 'enrollment.created')->count());
    }
}
