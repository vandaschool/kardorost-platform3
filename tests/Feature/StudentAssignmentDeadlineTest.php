<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentAssignmentDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Tehran'));
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
    }

    private function enrollment(array $attributes = []): Enrollment
    {
        return Enrollment::factory()->create($attributes + ['user_id' => $this->student->id]);
    }

    private function task(Enrollment $enrollment, array $attributes = []): Assignment
    {
        return Assignment::factory()->create($attributes + ['cohort_id' => $enrollment->cohort_id, 'closes_at' => now()->addDay()]);
    }

    private function response(Enrollment $enrollment, Assignment $assignment, int $version, string $status): Submission
    {
        return Submission::factory()->create(['assignment_id' => $assignment->id, 'enrollment_id' => $enrollment->id, 'version' => $version, 'status' => $status, 'body' => 'PRIVATE-SOFTWARE-RESPONSE-123', 'file_path' => 'private/SOFTWARE-FILE-123.pdf', 'feedback' => 'PRIVATE-FEEDBACK-123']);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'assignments', 'submissions', 'submission_reviews', 'live_sessions', 'attendances', 'payments', 'installments', 'payment_allocations', 'refunds', 'organization_licenses', 'organization_seats', 'lesson_progress', 'learning_reward_events', 'audit_events', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function test_zero_state_has_no_fabricated_deadline(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline', null));
        $this->assertSame($before, $this->snapshot());
    }

    public static function inaccessibleStatuses(): array
    {
        return [['pending_payment'], ['cancelled'], ['expired']];
    }

    #[DataProvider('inaccessibleStatuses')]
    public function test_non_active_enrollment_cannot_expose_a_task_deadline(string $status): void
    {
        $this->task($this->enrollment(['status' => $status]));
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline', null));
    }

    public function test_other_owner_other_cohort_and_mismatched_course_are_excluded(): void
    {
        $owned = $this->enrollment();
        $cohort = Cohort::factory()->create(['course_id' => $owned->course_id]);
        $this->task($this->enrollment(['cohort_id' => $cohort->id, 'course_id' => $owned->course_id, 'user_id' => User::factory()->create()->id]));
        $bad = $this->enrollment();
        $this->task($bad);
        $bad->update(['course_id' => Course::factory()->create()->id]);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline', null));
    }

    public function test_draft_unreleased_closed_and_undated_tasks_are_not_future_submission_deadlines(): void
    {
        $e = $this->enrollment();
        $this->task($e, ['is_published' => false]);
        $this->task($e, ['available_at' => now()->addHour()]);
        $this->task($e, ['closes_at' => now()]);
        $this->task($e, ['closes_at' => now()->subSecond()]);
        $this->task($e, ['closes_at' => null, 'due_at' => now()->addHour()]);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline', null));
    }

    public function test_nearest_hard_close_uses_all_enrollments_and_does_not_treat_suggested_due_as_submission_close(): void
    {
        $old = $this->enrollment();
        $wanted = $this->task($old, ['due_at' => now()->subDay(), 'closes_at' => now()->addHour(), 'available_at' => now()]);
        for ($i = 0; $i < 4; $i++) {
            $this->task($this->enrollment(), ['due_at' => now()->addMinutes(5), 'closes_at' => now()->addDays(2 + $i)]);
        }
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->has('enrollments', 3)->where('assignment_deadline.id', $wanted->id)->where('assignment_deadline.enrollment_id', $old->id)->where('assignment_deadline.closes_at', $wanted->closes_at->toIso8601String())->where('assignment_deadline.url', '/learning/'.$old->id.'?tab=assignments#assignment-'.$wanted->id));
        $this->assertSame($before, $this->snapshot());
    }

    public static function waitingOrCompleted(): array
    {
        return [['submitted'], ['reviewed']];
    }

    #[DataProvider('waitingOrCompleted')]
    public function test_latest_waiting_or_reviewed_response_removes_a_task_from_this_action_card(string $status): void
    {
        $e = $this->enrollment();
        $a = $this->task($e);
        $this->response($e, $a, 1, 'revision_requested');
        $this->response($e, $a, 2, $status);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline', null));
    }

    public function test_latest_revision_request_is_actionable_without_leaking_response_or_file_fields(): void
    {
        $e = $this->enrollment();
        $a = $this->task($e, ['title' => '<script>SOFTWARE-TASK-123</script>']);
        $this->response($e, $a, 1, 'submitted');
        $this->response($e, $a, 2, 'revision_requested');
        $before = $this->snapshot();
        $expected = ['id' => $a->id, 'enrollment_id' => $e->id, 'title' => $a->title, 'course_title' => $e->course->title, 'cohort_title' => $e->cohort->title, 'closes_at' => $a->closes_at->toIso8601String(), 'revision_requested' => true, 'url' => '/learning/'.$e->id.'?tab=assignments#assignment-'.$a->id];
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline', fn ($row) => $row->toArray() === $expected))->assertDontSee('PRIVATE-SOFTWARE-RESPONSE-123')->assertDontSee('SOFTWARE-FILE-123')->assertDontSee('PRIVATE-FEEDBACK-123');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_submissions_of_another_enrollment_do_not_hide_the_owned_tasks(): void
    {
        $e = $this->enrollment();
        $a = $this->task($e);
        $other = $this->enrollment(['user_id' => User::factory()->create()->id, 'course_id' => $e->course_id, 'cohort_id' => $e->cohort_id]);
        $this->response($other, $a, 1, 'reviewed');
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline.id', $a->id)->where('assignment_deadline.revision_requested', false));
    }

    public function test_ties_are_stable_and_exact_closing_boundary_disappears_without_changing_attempts(): void
    {
        $e = $this->enrollment();
        $first = $this->task($e, ['closes_at' => now()->addSecond()]);
        $second = $this->task($e);
        $this->task($e);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline.id', $first->id));
        $this->travel(1)->seconds();
        $this->get('/student')->assertInertia(fn (Assert $p) => $p->where('assignment_deadline.id', $second->id));
    }
}
