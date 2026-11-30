<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCoachState;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseCoachAssignments;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CourseCoachAssignmentConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $first;

    private User $second;

    private User $third;

    private Course $course;

    private array $original;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual assignment, account and source races require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->first = $this->user('coach');
        $this->second = $this->user('coach');
        $this->third = $this->user('coach');
        $this->course = Course::factory()->create(['title' => 'Software-only coach race111', 'coach_id' => $this->first->id, 'price' => 1000000])->fresh();
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        app(EnrollmentService::class)->reserve($this->user('student'), $cohort);
        $this->original = $this->payload($this->course, $this->second->id);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            CourseCoachState::query()->delete();
        }
        parent::tearDown();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function payload(Course $course, ?int $target): array
    {
        $editor = app(CourseCoachAssignments::class)->editor($course->fresh());

        return ['revision' => $editor['revision'], 'fingerprint' => $editor['fingerprint'], 'coach_id' => $target, 'reviewed' => true];
    }

    private function assign(User $actor, Course $course, array $payload): bool
    {
        return app(CourseCoachAssignments::class)->assign($actor, $course, $payload['revision'], $payload['fingerprint'], $payload['coach_id'], $payload['reviewed']);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'course_coach_states', 'audit_events', 'enrollments', 'installments', 'payments', 'payment_allocations', 'cohort_installments', 'lesson_progress', 'assessment_attempts', 'submissions', 'submission_reviews', 'course_certificates', 'consultation_grants'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(array $payload, string $barrier = 'courses', ?User $actor = null, ?Course $course = null): Process
    {
        $actor ??= $this->admin;
        $course ??= $this->course;
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$course=\App\Models\Course::findOrFail((int)$argv[2]);$data=json_decode($argv[3],true,flags:JSON_THROW_ON_ERROR);$seen=false;$barrier='"'.$argv[4].'"';\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen,$barrier){if(!$seen&&str_contains($sql,$barrier)&&str_contains($sql,'for update')){$seen=true;echo "WAIT\n";flush();}});try{$changed=app(\App\Services\CourseCoachAssignments::class)->assign($actor,$course,$data['revision'],$data['fingerprint'],$data['coach_id'],$data['reviewed']);echo $changed?'CHANGED':'UNCHANGED';}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $actor->id, (string) $course->id, json_encode($payload, JSON_THROW_ON_ERROR), $barrier], base_path(), null, null, 20);
    }

    private function wait(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return substr($process->getOutput(), strpos($process->getOutput(), "WAIT\n") + strlen("WAIT\n"));
        } finally {
            $process->stop();
        }
    }

    public static function authorities(): array
    {
        $cases = [];
        foreach (['change', 'retry', 'noop'] as $operation) {
            foreach (['activity', 'role'] as $change) {
                foreach (['courses', 'users'] as $barrier) {
                    $cases[$operation.'_admin_'.$change.'_'.$barrier] = [$operation, 'admin', $change, $barrier];
                    if ($operation !== 'noop') {
                        $cases[$operation.'_target_'.$change.'_'.$barrier] = [$operation, 'target', $change, $barrier];
                    }
                }
            }
        }

        return $cases;
    }

    #[DataProvider('authorities')]
    public function test_waiting_assignment_and_retries_require_current_admin_and_new_choices_require_current_coach(string $operation, string $kind, string $change, string $barrier): void
    {
        if ($operation === 'retry') {
            $this->assertTrue($this->assign($this->admin, $this->course, $this->original));
        }
        $payload = $operation === 'noop' ? $this->payload($this->course, $this->first->id) : $this->original;
        $target = $operation === 'noop' ? $this->first : $this->second;
        $changed = $kind === 'admin' ? $this->admin : $target;
        $process = $this->process($payload, $barrier);
        DB::beginTransaction();
        try {
            if ($barrier === 'courses') {
                Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            } else {
                User::whereKey($changed->id)->lockForUpdate()->firstOrFail();
            }
            $this->wait($process);
            if ($change === 'activity') {
                User::whereKey($changed->id)->update(['is_active' => false]);
            } else {
                $changed->roles()->sync(Role::where('key', 'student')->pluck('id'));
            }
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $expected = $kind === 'admin' ? 'HTTP:403' : ($operation === 'retry' ? 'UNCHANGED' : 'INVALID');
        $this->assertSame($expected, $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public static function simultaneousChoices(): array
    {
        return [['same'], ['different']];
    }

    #[DataProvider('simultaneousChoices')]
    public function test_simultaneous_forms_preserve_one_actual_choice_revision_and_audit(string $mode): void
    {
        $other = $this->original;
        if ($mode === 'different') {
            $other['coach_id'] = $this->third->id;
        }
        $first = $this->process($this->original);
        $second = $this->process($other);
        $first->start();
        $second->start();
        $out = [$this->processOutput($first), $this->processOutput($second)];
        sort($out);
        $this->assertSame($mode === 'same' ? ['CHANGED', 'UNCHANGED'] : ['CHANGED', 'INVALID'], $out);
        $this->assertSame(1, CourseCoachState::sole()->revision);
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
        $this->assertContains($this->course->fresh()->coach_id, [$this->second->id, $this->third->id]);
        $this->assertDatabaseHas('installments', ['amount' => 1000000]);
        $this->assertDatabaseCount('payments', 0);
    }

    public static function sourceChanges(): array
    {
        return [['coach'], ['away_and_back'], ['catalogue']];
    }

    #[DataProvider('sourceChanges')]
    public function test_waiting_form_uses_its_assignment_revision_and_only_its_coach_source(string $change): void
    {
        $payload = $this->original;
        $payload['coach_id'] = $this->third->id;
        $process = $this->process($payload);
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->wait($process);
            if ($change === 'coach') {
                Course::whereKey($this->course->id)->update(['coach_id' => $this->second->id]);
            } elseif ($change === 'away_and_back') {
                $this->assign($this->admin, $this->course, $this->original);
                $this->assign($this->admin, $this->course, $this->payload($this->course, $this->first->id));
            } else {
                Course::whereKey($this->course->id)->update(['title' => 'Current software-only catalogue111', 'price' => 800000, 'is_published' => false]);
            }
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame($change === 'catalogue' ? 'CHANGED' : 'INVALID', $this->processOutput($process));
        if ($change !== 'catalogue') {
            $this->assertSame($before, $this->snapshot());
        } else {
            $this->assertSame(800000, $this->course->fresh()->price);
            $this->assertFalse($this->course->fresh()->is_published);
            $this->assertSame($this->third->id, $this->course->fresh()->coach_id);
            $this->assertDatabaseHas('installments', ['amount' => 1000000]);
            $this->assertDatabaseCount('payments', 0);
        }
    }

    public function test_multi_role_admin_cannot_become_its_own_new_coach_after_losing_only_coach_role_during_wait(): void
    {
        $this->admin->roles()->attach(Role::where('key', 'coach')->value('id'));
        $process = $this->process($this->payload($this->course, $this->admin->id));
        DB::beginTransaction();
        try {
            Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
            $this->wait($process);
            $this->admin->roles()->sync(Role::where('key', 'admin')->pluck('id'));
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('INVALID', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_reciprocal_multi_role_admin_assignments_use_one_sorted_account_order(): void
    {
        $this->admin->roles()->attach(Role::where('key', 'coach')->value('id'));
        $other = $this->user('admin');
        $other->roles()->attach(Role::where('key', 'coach')->value('id'));
        $course = Course::factory()->create(['coach_id' => $this->first->id]);
        $a = $this->process($this->payload($this->course, $other->id));
        $b = $this->process($this->payload($course, $this->admin->id), 'courses', $other, $course);
        $a->start();
        $b->start();
        $this->assertSame('CHANGED', $this->processOutput($a));
        $this->assertSame('CHANGED', $this->processOutput($b));
        $this->assertSame($other->id, $this->course->fresh()->coach_id);
        $this->assertSame($this->admin->id, $course->fresh()->coach_id);
        $this->assertSame([1, 1],CourseCoachState::orderBy('course_id')->pluck('revision')->all());
        $this->assertSame(2,AuditEvent::where('action','course.coach_assigned')->count());
    }
}
