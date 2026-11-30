<?php

namespace Tests\Feature;

use App\Models\CohortManagementChange;
use App\Models\CohortManagementState;
use App\Models\Course;
use App\Models\CourseCatalogChange;
use App\Models\CourseCatalogState;
use App\Models\CourseCreationRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\CohortManagement;
use App\Services\CourseCatalogManagement;
use App\Services\CourseCreation;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CourseCreationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual course creation identity, actor and parent-source races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $this->key = (string) Str::uuid();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CourseCreationRequest::query()->delete();
            CourseCatalogChange::query()->delete();
            CourseCatalogState::query()->delete();
            CohortManagementChange::query()->delete();
            CohortManagementState::query()->delete();
        }
        parent::tearDown();
    }

    private function fields(): array
    {
        return ['title' => 'Software-only course race108', 'description' => 'Isolated software verification, no real course or funds.', 'stage' => 1, 'price' => 100000, 'capacity' => 5, 'format' => 'hybrid', 'is_published' => false];
    }

    private function process(?string $key = null, ?array $fields = null): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"users"')&&str_contains($sql,'for update')){$seen=true;echo "AT_LOCK\n";flush();}});try{$course=app(\App\Services\CourseCreation::class)->create($actor,$argv[2],json_decode($argv[3],true,flags:JSON_THROW_ON_ERROR),true);echo 'CREATED:'.$course->id;}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, $key ?? $this->key, json_encode($fields ?? $this->fields(), JSON_THROW_ON_ERROR)], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $p): void
    {
        $p->start();
        $this->assertTrue($p->waitUntil(fn ($type, $output) => str_contains($output, 'AT_LOCK')), $p->getErrorOutput());
    }

    private function processOutput(Process $p): string
    {
        try {
            $p->wait();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

            return substr($p->getOutput(), strpos($p->getOutput(), "AT_LOCK\n") + strlen("AT_LOCK\n"));
        } finally {
            if ($p->isRunning()) {
                $p->stop();
            }
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['courses', 'cohorts', 'course_creation_requests', 'course_catalog_states', 'course_catalog_changes', 'cohort_management_states', 'cohort_management_changes', 'audit_events', 'cohort_installments', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'notifications'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $result[$t] = $rows;
        }

return $result;
    }

    public function test_two_identical_requests_create_one_course_first_cohort_binding_and_audit(): void
    {
        $ps = [$this->process(), $this->process()];
        DB::transaction(function () use ($ps): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $ps);
        $this->assertSame($results[0], $results[1]);
        $this->assertStringStartsWith('CREATED:', $results[0]);
        foreach (['courses', 'cohorts', 'course_creation_requests', 'audit_events'] as $t) {
            $this->assertDatabaseCount($t, 1);
        }
    }

    public function test_same_key_with_different_payloads_cannot_create_two_course_pairs(): void
    {
        $ps = [$this->process(), $this->process(fields: [...$this->fields(), 'price' => 90000])];
        DB::transaction(function () use ($ps): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $ps);
        sort($results);
        $this->assertStringStartsWith('CREATED:', $results[0]);
        $this->assertSame('INVALID', $results[1]);
        foreach (['courses', 'cohorts', 'course_creation_requests', 'audit_events'] as $t) {
            $this->assertDatabaseCount($t, 1);
        }
    }

    public static function accessCases(): array
    {
        return [['create', 'activity'], ['create', 'role'], ['replay', 'activity'], ['replay', 'role']];
    }

    #[DataProvider('accessCases')]
    public function test_current_admin_is_rechecked_after_wait_for_new_creation_and_replay(string $operation, string $change): void
    {
        if ($operation === 'replay') {
            app(CourseCreation::class)->create($this->admin, $this->key, $this->fields(), true);
        }$p = $this->process();
        $expected = null;
        DB::transaction(function () use ($p, $change, &$expected): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            if ($change === 'activity') {
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            } else {
                $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
            }$expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
    }

    public function test_two_distinct_keys_can_create_independent_same_title_courses_without_changing_account_access(): void
    {
        $ps = [$this->process(), $this->process((string) Str::uuid())];
        DB::transaction(function () use ($ps): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $ps);
        $this->assertNotSame($results[0], $results[1]);
        foreach ($results as $r) {
            $this->assertStringStartsWith('CREATED:', $r);
        }foreach (['courses', 'cohorts', 'course_creation_requests', 'audit_events'] as $t) {
            $this->assertDatabaseCount($t, 2);
        }$this->assertSame(1, $this->admin->fresh()->access_revision);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_exact_retry_waiter_preserves_actual_catalogue_and_cohort_changes_committed_while_it_waits(): void
    {
        $course = app(CourseCreation::class)->create($this->admin, $this->key, $this->fields(), true);
        $cohort = $course->cohorts()->sole();
        $p = $this->process();
        $expected = null;
        DB::transaction(function () use ($course, $cohort, $p, &$expected): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $s = app(CourseCatalogManagement::class);
            $s->update($this->admin, $course, 0, $s->fingerprint($course), ['title' => 'Actual changed course during retry108', 'description' => 'Current reviewed source108', 'stage' => 2, 'price' => 800000, 'is_published' => true], true, true);
            $c = app(CohortManagement::class);
            $fields = array_intersect_key($c->source($cohort), array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
            $c->update($this->admin, $cohort, 0, $c->fingerprint($cohort), [...$fields, 'capacity' => 2, 'format' => 'recorded', 'registration_open' => false], true);
            $expected = $this->snapshot();
        });
        $this->assertSame('CREATED:'.$course->id, $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
        $this->assertSame(800000, $course->fresh()->price);
        $this->assertFalse($cohort->fresh()->registration_open);
    }

    public function test_retry_waiter_rechecks_first_cohort_parent_binding_without_repairing_a_changed_source(): void
    {
        $course = app(CourseCreation::class)->create($this->admin, $this->key, $this->fields(), true);
        $other = Course::factory()->create();
        $cohort = $course->cohorts()->sole();
        $p = $this->process();
        $expected = null;
        DB::transaction(function () use ($cohort, $other, $p, &$expected): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $cohort->update(['course_id' => $other->id]);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID',$this->processOutput($p));
        $this->assertSame($expected,$this->snapshot());
        $this->assertSame(0,$course->cohorts()->count());
    }
}
