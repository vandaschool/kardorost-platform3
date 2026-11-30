<?php

namespace Tests\Feature;

use App\Http\Controllers\BillingPlanController;
use App\Models\Cohort;
use App\Models\CohortManagementChange;
use App\Models\CohortManagementState;
use App\Models\Course;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\CohortManagement;
use App\Services\EnrollmentService;
use App\Services\OrganizationEnrollment;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CohortManagementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $student;

    private Course $course;

    private Cohort $cohort;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual cohort capacity, idempotency and authorization races require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->student = $this->user('student');
        $this->course = Course::factory()->create(['price' => 1000000])->fresh();
        $this->cohort = Cohort::factory()->create(['course_id' => $this->course->id])->fresh();
        $this->key = (string) Str::uuid();
        $this->edit(['title' => 'Initial private source for lock tests105']);
        $this->cohort->refresh();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CohortManagementChange::query()->delete();
            CohortManagementState::query()->delete();
        }
        parent::tearDown();
    }

    private function edit(array $changes): void
    {
        $fresh = $this->cohort->fresh();
        $s = app(CohortManagement::class);
        $core = array_intersect_key($s->source($fresh), array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
        $s->update($this->admin, $fresh, (int) CohortManagementState::where('cohort_id', $fresh->id)->value('revision'), $s->fingerprint($fresh), [...$core, ...$changes], true);
    }

    private function process(string $operation = 'update'): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$student=\App\Models\User::findOrFail((int)$argv[2]);$course=\App\Models\Course::findOrFail((int)$argv[3]);$cohort=\App\Models\Cohort::findOrFail((int)$argv[4]);$seen=false;$target=$argv[5]==='create'?'"courses"':'"cohorts"';\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen,$target){if(!$seen&&str_contains($sql,$target)&&(str_contains($sql,'for update')||str_contains($sql,'for share'))){$seen=true;echo "AT_LOCK\n";flush();}});$s=app(\App\Services\CohortManagement::class);try{if($argv[5]==='create'){$r=$s->create($actor,$course,$argv[7],['title'=>'Idempotent software-only cohort105','format'=>'hybrid','capacity'=>20,'starts_at'=>null,'registration_open'=>false],true);echo 'CREATED:'.$r->id;}elseif($argv[5]==='show'){$r=\Illuminate\Http\Request::create('/admin/cohorts/'.$cohort->id.'/edit','GET',['change'=>1]);$r->setUserResolver(fn()=>$actor);app(\App\Http\Controllers\CohortManagementController::class)->show($r,$cohort,$s,app(\App\Services\CohortCapacity::class));echo 'SUCCESS';}elseif($argv[5]==='reserve'){app(\App\Services\EnrollmentService::class)->reserve($student,$cohort);echo 'SUCCESS';}else{$core=array_intersect_key($s->source($cohort),array_flip(['title','format','capacity','starts_at','registration_open']));$fields=[...$core,'title'=>'Next reviewed software-only title105'];if($argv[5]==='capacity'){$fields['capacity']=1;}$s->update($actor,$cohort,1,$argv[6],$fields,true);echo 'SUCCESS';}}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, (string) $this->student->id, (string) $this->course->id, (string) $this->cohort->id, $operation, app(CohortManagement::class)->fingerprint($this->cohort), $this->key], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'AT_LOCK')), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return substr($process->getOutput(), strpos($process->getOutput(), "AT_LOCK\n") + strlen("AT_LOCK\n"));
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    private function snapshot(): array
    {
        return collect(['cohorts', 'cohort_management_states', 'cohort_management_changes', 'cohort_installments', 'organization_licenses', 'organization_seats', 'enrollments', 'installments', 'payments', 'audit_events', 'lesson_progress', 'assessment_attempts', 'consultation_grants'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->all()])->all();
    }

    public static function accessCases(): array
    {
        return [['create', 'activity'], ['create', 'role'], ['update', 'activity'], ['update', 'role'], ['show', 'activity'], ['show', 'role']];
    }

    #[DataProvider('accessCases')]
    public function test_current_admin_is_rechecked_after_parent_wait_for_creation_edit_and_private_history(string $operation, string $change): void
    {
        $process = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($operation, $change, $process, &$expected): void {
            if ($operation === 'create') {
                Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            } else {
                Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            }
            $this->waitAtLock($process);
            if ($change === 'activity') {
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            } else {
                $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
            }$expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_two_same_key_creations_return_one_cohort_and_one_creation_history(): void
    {
        $processes = [$this->process('create'), $this->process('create')];
        DB::transaction(function () use ($processes): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            foreach ($processes as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $processes);
        $this->assertSame($results[0], $results[1]);
        $this->assertStringStartsWith('CREATED:', $results[0]);
        $this->assertDatabaseCount('cohorts', 2);
        $this->assertDatabaseCount('cohort_management_changes', 2);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'cohort.management_created')->count());
    }

    public function test_two_old_revision_forms_record_only_one_edit(): void
    {
        $processes = [$this->process(), $this->process()];
        DB::transaction(function () use ($processes): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            foreach ($processes as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $processes);
        sort($results);
        $this->assertSame(['INVALID', 'SUCCESS'], $results);
        $this->assertDatabaseCount('cohort_management_changes', 2);
        $this->assertSame(2, CohortManagementState::sole()->revision);
    }

    public function test_capacity_waiter_rechecks_new_valid_personal_holds_before_reduction(): void
    {
        $peer = $this->user('student');
        $process = $this->process('capacity');
        $expected = null;
        DB::transaction(function () use ($peer, $process, &$expected): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            app(EnrollmentService::class)->reserve($this->student, $this->cohort);
            app(EnrollmentService::class)->reserve($peer, $this->cohort);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
        $this->assertSame(20, $this->cohort->fresh()->capacity);
    }

    public function test_capacity_waiter_rechecks_new_unused_organization_license_seats(): void
    {
        $org = Organization::factory()->create();
        $process = $this->process('capacity');
        $expected = null;
        DB::transaction(function () use ($org, $process, &$expected): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            app(OrganizationEnrollment::class)->configure($this->admin, $org, $this->cohort, ['seat_limit' => 2, 'expires_on' => now()->addMonth()->toDateString(), 'active' => true, 'contract_reference' => 'Software-only capacity105']);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
        $this->assertSame(20, $this->cohort->fresh()->capacity);
    }

    public function test_direct_source_change_while_waiting_does_not_get_overwritten_without_management_revision_change(): void
    {
        $process = $this->process();
        $expected = null;
        DB::transaction(function () use ($process, &$expected): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            $this->cohort->update(['title' => 'Actual changed source while old form waits']);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_registration_waiter_refuses_cohort_closed_before_it_obtains_lock(): void
    {
        $process = $this->process('reserve');
        $expected = null;
        DB::transaction(function () use ($process, &$expected): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            $this->edit(['registration_open' => false]);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_text_edit_waiter_preserves_billing_plan_committed_while_it_waits(): void
    {
        $process = $this->process();
        $plans = [];
        DB::transaction(function () use ($process, &$plans): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            $request = Request::create('/admin/cohorts/'.$this->cohort->id.'/billing', 'PATCH', ['expected_revision' => 0, 'installment_enabled' => true, 'manual_payment_enabled' => false, 'parts' => [['amount' => 40000], ['amount' => 60000, 'due_date' => now()->addMonth()->toDateString()]]]);
            $request->setUserResolver(fn () => $this->admin);
            app(BillingPlanController::class)->update($request, $this->cohort);
            $plans = DB::table('cohort_installments')->orderBy('id')->get()->all();
        });
        $this->assertSame('SUCCESS', $this->processOutput($process));
        $this->assertEquals($plans, DB::table('cohort_installments')->orderBy('id')->get()->all());
        $this->assertTrue($this->cohort->fresh()->installment_enabled);
        $this->assertSame(1,$this->cohort->fresh()->billing_revision);
        $this->assertSame('Next reviewed software-only title105',$this->cohort->fresh()->title);
    }
}
