<?php

namespace Tests\Feature;

use App\Http\Controllers\BillingPlanController;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCatalogChange;
use App\Models\CourseCatalogState;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseCatalogManagement;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CourseCatalogManagementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private Course $course;

    private Cohort $cohort;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual catalogue/source/plan lock races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $this->course = Course::factory()->create(['price' => 1000000, 'is_published' => true])->fresh();
        $this->cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        app(CourseCatalogManagement::class)->update($this->admin, $this->course, 0, app(CourseCatalogManagement::class)->fingerprint($this->course), [...$this->course->only('title', 'description', 'stage', 'price', 'is_published'), 'title' => 'Initial software-only history104'], true);
        $this->course->refresh();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CourseCatalogChange::query()->delete();
            CourseCatalogState::query()->delete();
        }
        parent::tearDown();
    }

    private function process(string $operation = 'update'): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$course=\App\Models\Course::findOrFail((int)$argv[2]);$cohort=\App\Models\Cohort::findOrFail((int)$argv[3]);$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"courses"')&&(str_contains($sql,'for update')||str_contains($sql,'for share'))){$seen=true;echo "COURSE_LOCK\n";flush();}});$service=app(\App\Services\CourseCatalogManagement::class);try{if($argv[4]==='show'){$r=\Illuminate\Http\Request::create('/admin/courses/'.$course->id.'/edit','GET',['change'=>1]);$r->setUserResolver(fn()=>$actor);app(\App\Http\Controllers\CourseCatalogController::class)->show($r,$course,$service);}elseif($argv[4]==='plan'){$r=\Illuminate\Http\Request::create('/admin/cohorts/'.$cohort->id.'/billing','PATCH',['expected_revision'=>0,'installment_enabled'=>true,'manual_payment_enabled'=>false,'parts'=>[['amount'=>40000],['amount'=>60000,'due_date'=>now()->addMonth()->toDateString()]]]);$r->setUserResolver(fn()=>$actor);app(\App\Http\Controllers\BillingPlanController::class)->update($r,$cohort);}else{$fields=[...$course->only('title','description','stage','price','is_published'),'title'=>'Next software-only edition104'];if($argv[4]==='price'){$fields['price']=800000;}$service->update($actor,$course,1,$argv[5],$fields,true,true);}echo 'SUCCESS';}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, (string) $this->course->id, (string) $this->cohort->id, $operation, app(CourseCatalogManagement::class)->fingerprint($this->course)], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'COURSE_LOCK')), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return substr($process->getOutput(), strpos($process->getOutput(), "COURSE_LOCK\n") + strlen("COURSE_LOCK\n"));
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    private function snapshot(): array
    {
        return collect(['courses', 'cohorts', 'cohort_installments', 'course_catalog_states', 'course_catalog_changes', 'audit_events', 'enrollments', 'installments', 'payments', 'lesson_progress', 'assessment_attempts', 'consultation_grants'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->all()])->all();
    }

    public static function accessCases(): array
    {
        return [['update', 'active'], ['update', 'role'], ['show', 'active'], ['show', 'role']];
    }

    #[DataProvider('accessCases')]
    public function test_waiting_edit_and_private_history_recheck_current_admin_before_access(string $operation, string $change): void
    {
        $process = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($process, $change, &$expected): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            if ($change === 'active') {
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            } else {
                $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
            }
            $expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_two_same_revision_forms_record_only_one_immutable_change(): void
    {
        $processes = [$this->process(), $this->process()];
        DB::transaction(function () use ($processes): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            foreach ($processes as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $processes);
        sort($results);
        $this->assertSame(['INVALID', 'SUCCESS'], $results);
        $this->assertDatabaseCount('course_catalog_changes', 2);
        $this->assertSame(2, CourseCatalogState::sole()->revision);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'course.catalog_updated')->count());
    }

    public function test_actual_course_change_while_waiting_is_not_overwritten_even_if_management_revision_did_not_change(): void
    {
        $process = $this->process();
        $expected = null;
        DB::transaction(function () use ($process, &$expected): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            $this->course->update(['description' => 'Actual source changed while old form waits']);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_waiting_price_change_refuses_plan_enabled_under_same_parent_lock(): void
    {
        $process = $this->process('price');
        $expected = null;
        DB::transaction(function () use ($process, &$expected): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            $request = Request::create('/admin/cohorts/'.$this->cohort->id.'/billing', 'PATCH', ['expected_revision' => 0, 'installment_enabled' => true, 'manual_payment_enabled' => false, 'parts' => [['amount' => 40000], ['amount' => 60000, 'due_date' => now()->addMonth()->toDateString()]]]);
            $request->setUserResolver(fn () => $this->admin);
            app(BillingPlanController::class)->update($request, $this->cohort);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
        $this->assertSame(1000000, $this->course->fresh()->price);
    }

    public function test_waiting_plan_checks_new_current_price_and_cannot_enable_old_sum(): void
    {
        $process = $this->process('plan');
        $expected = null;
        DB::transaction(function () use ($process, &$expected): void {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            app(CourseCatalogManagement::class)->update($this->admin, $this->course, 1, app(CourseCatalogManagement::class)->fingerprint($this->course), [...$this->course->only('title', 'description', 'stage', 'price', 'is_published'), 'price' => 800000], true, true);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID',$this->processOutput($process));
        $this->assertEquals($expected,$this->snapshot());
        $this->assertFalse($this->cohort->fresh()->installment_enabled);
        $this->assertDatabaseCount('cohort_installments',0);
    }
}
