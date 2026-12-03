<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CoachNextSubmissionReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->coach = User::factory()->create();
        $this->coach->roles()->attach(Role::where('key', 'coach')->value('id'));
    }

    private function response(array $submission = [], array $enrollment = [], array $assignment = [], array $course = []): Submission
    {
        $c = Course::factory()->create($course + ['coach_id' => $this->coach->id]);
        $cohort = Cohort::factory()->create(['course_id' => $c->id]);
        $e = Enrollment::factory()->create($enrollment + ['course_id' => $c->id, 'cohort_id' => $cohort->id]);
        $a = Assignment::factory()->create($assignment + ['cohort_id' => $cohort->id]);

        return Submission::factory()->create($submission + ['enrollment_id' => $e->id, 'assignment_id' => $a->id, 'body' => 'PRIVATE-BODY136', 'feedback' => 'PRIVATE-FEEDBACK136', 'file_path' => 'private/NEVER-HOME136.pdf', 'file_name' => 'PRIVATE-FILE136.pdf', 'created_at' => now()->subHours(2)]);
    }

    private function newer(Submission $s, string $status): Submission
    {
        return Submission::factory()->create(['assignment_id' => $s->assignment_id, 'enrollment_id' => $s->enrollment_id, 'version' => $s->version + 1, 'status' => $status]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'assignments', 'submissions', 'submission_reviews', 'payments', 'installments', 'payment_allocations', 'lesson_progress', 'learning_reward_events', 'audit_events', 'notifications'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

return $out;
    }

    public function test_zero_home_has_no_invented_submission_or_side_effect(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review', null));
        $this->assertSame($before, $this->snapshot());
    }

    public static function unavailable(): array
    {
        return [['pending_payment'], ['cancelled'], ['expired']];
    }

    #[DataProvider('unavailable')]
    public function test_non_active_enrollment_is_not_a_pending_review_action(string $status): void
    {
        $this->response(enrollment: ['status' => $status]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review', null));
    }

    public static function terminal(): array
    {
        return [['reviewed'], ['revision_requested']];
    }

    #[DataProvider('terminal')]
    public function test_only_latest_submitted_version_is_a_pending_review(string $status): void
    {
        $s = $this->response();
        $this->newer($s, $status);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review', null));
    }

    public function test_a_new_submitted_version_replaces_an_old_revision_request_and_uses_its_own_queue_time(): void
    {
        $old = $this->response(['status' => 'revision_requested']);
        $new = $this->newer($old, 'submitted');
        $second = $this->response(['created_at' => now()->subHour()]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review.id', $second->id));
        $second->update(['status' => 'reviewed']);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review.id', $new->id)->where('next_submission_review.version', 2));
    }

    public function test_other_coach_and_mismatched_parent_chains_are_excluded(): void
    {
        $this->response(course: ['coach_id' => User::factory()->create()->id]);
        $badCourse = $this->response();
        $badCourse->enrollment->update(['course_id' => Course::factory()->create()->id]);
        $badCohort = $this->response();
        $badCohort->enrollment->update(['cohort_id' => Cohort::factory()->create()->id]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review', null));
    }

    public function test_oldest_submission_is_independent_of_course_filters_pages_and_only_exposes_eight_metadata_fields(): void
    {
        $s = $this->response();
        $student = $s->enrollment->user;
        $assignment = $s->assignment;
        $cohort = $assignment->cohort;
        $course = $cohort->course;
        for ($i = 0; $i < 21; $i++) {
            Course::factory()->create(['coach_id' => $this->coach->id]);
        }
        $this->response(['created_at' => now()->subHour()]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach?q=NO-SOFTWARE-MATCH136&page=3')->assertInertia(fn (Assert $p) => $p->has('courses', 0)->has('next_submission_review', 8)->where('next_submission_review.id', $s->id)->where('next_submission_review.version', 1)->where('next_submission_review.title', $assignment->title)->where('next_submission_review.course_title', $course->title)->where('next_submission_review.cohort_title', $cohort->title)->where('next_submission_review.student_name', $student->name)->where('next_submission_review.submitted_at', $s->created_at->toIso8601String())->where('next_submission_review.url', '/teaching/'.$course->id.'?cohort='.$cohort->id.'&tab=assignments#submission-'.$s->id)->missing('next_submission_review.body')->missing('next_submission_review.feedback')->missing('next_submission_review.file_name')->missing('next_submission_review.file_path')->missing('next_submission_review.score'));
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_closed_draft_and_unpublished_parents_do_not_revoke_existing_review_rights_or_inactive_student_history(): void
    {
        $s = $this->response(assignment: ['is_published' => false, 'available_at' => now()->addDay(), 'closes_at' => now()->subDay()], course: ['is_published' => false]);
        $s->enrollment->user->update(['is_active' => false]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review.id', $s->id));
    }

    public function test_equal_queue_times_use_submission_id_for_stable_order(): void
    {
        $first = $this->response();
        $this->response(['created_at' => $first->created_at]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_submission_review.id', $first->id));
    }

    public function test_internal_link_opens_selected_cohort_assignments_and_does_not_change_response_or_review(): void
    {
        $s = $this->response();
        $c = $s->assignment->cohort;
        $other = Cohort::factory()->create(['course_id' => $c->course_id]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/teaching/'.$c->course_id.'?cohort='.$c->id.'&tab=assignments')->assertInertia(fn (Assert $p) => $p->where('cohort.id', $c->id)->where('initial_tab', 'assignments')->has('submissions', 1)->where('submissions.0.id', $s->id));
        $this->assertSame($before, $this->snapshot());
        $this->get('/teaching/'.$c->course_id)->assertInertia(fn (Assert $p) => $p->where('initial_tab', 'lessons'));
    }

    public static function foreignRoles(): array
    {
        return [['student'], ['org_admin'], ['admin']];
    }

    #[DataProvider('foreignRoles')]
    public function test_other_single_role_accounts_cannot_read_coach_home(string $role): void
    {
        $this->response();
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));
        $before = $this->snapshot();
        $this->actingAs($user)->get('/coach')->assertForbidden();
        $this->assertSame($before,$this->snapshot());
    }
}
