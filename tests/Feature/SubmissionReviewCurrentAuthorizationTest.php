<?php

namespace Tests\Feature;

use App\Http\Controllers\SubmissionController;
use App\Models\Assignment;
use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\LearningAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SubmissionReviewCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private User $student;

    private Course $course;

    private Enrollment $enrollment;

    private Assignment $assignment;

    private Submission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('learning');
        Http::preventStrayRequests();
        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('key', 'coach')->value('id'));
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->course = Course::factory()->create(['coach_id' => $this->actor->id]);
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $cohort->id]);
        $this->assignment = Assignment::factory()->create(['cohort_id' => $cohort->id, 'max_score' => 20]);
        Storage::disk('learning')->put('software-review125.pdf', '%PDF-1.4 SOFTWARE-ONLY-REVIEW-125');
        $this->submission = Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'file_path' => 'software-review125.pdf', 'body' => 'SOFTWARE-ONLY-RESPONSE-125']);
        $this->submission->load('assignment.cohort.course', 'enrollment');
        $this->actor->load('roles');
        $this->actingAs($this->actor);
    }

    private function asAdmin(): void
    {
        $this->actor->roles()->sync(Role::where('key', 'admin')->pluck('id'));
        $coach = User::factory()->create();
        $coach->roles()->attach(Role::where('key', 'coach')->value('id'));
        $this->course->update(['coach_id' => $coach->id]);
        $this->actor->load('roles');
        $this->submission->load('assignment.cohort.course', 'enrollment');
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'assignments', 'submissions', 'submission_reviews', 'notifications', 'audit_events', 'payments', 'installments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'learning_reward_events'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $files = [];
        foreach (Storage::disk('learning')->allFiles() as $file) {
            $files[$file] = hash('sha256', Storage::disk('learning')->get($file));
        }
        ksort($files);
        $out['private_files'] = $files;

        return $out;
    }

    private function reviewAttempt(): void
    {
        $request = Request::create('/submissions/'.$this->submission->id.'/review', 'PATCH', ['status' => 'reviewed', 'score' => 0, 'feedback' => 'SOFTWARE-ONLY-FEEDBACK-125', 'expected_review_version' => 0]);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $request->setUserResolver(fn () => $this->actor);
        app(SubmissionController::class)->review($request, $this->submission, app(LearningAccess::class));
    }

    public static function authorityChanges(): array
    {
        return [['coach', 'activity'], ['coach', 'verified'], ['coach', 'role'], ['admin', 'activity'], ['admin', 'verified'], ['admin', 'role']];
    }

    #[DataProvider('authorityChanges')]
    public function test_current_verified_staff_required_before_review_history_notification_or_audit(string $role, string $change): void
    {
        if ($role === 'admin') {
            $this->asAdmin();
        }
        match ($change) {
            'activity' => User::whereKey($this->actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($this->actor->id)->update(['phone_verified_at' => null]),
            'role' => $this->actor->roles()->sync(Role::where('key', 'student')->pluck('id')),
        };
        $before = $this->snapshot();
        try {
            $this->reviewAttempt();
            $this->fail('Current active verified staff authority is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function parentChanges(): array
    {
        return [['status'], ['enrollment_course'], ['cohort_course'], ['assignment_cohort'], ['submission_assignment'], ['submission_enrollment']];
    }

    #[DataProvider('parentChanges')]
    public function test_even_full_admin_cannot_review_a_stale_or_mismatched_parent_chain(string $change): void
    {
        $this->asAdmin();
        $otherCourse = Course::factory()->create();
        $otherCohort = Cohort::factory()->create(['course_id' => $otherCourse->id]);
        $otherAssignment = Assignment::factory()->create(['cohort_id' => $otherCohort->id]);
        $otherEnrollment = Enrollment::factory()->create(['cohort_id' => $this->enrollment->cohort_id]);
        $changed = false;
        $before = null;
        Validator::resolver(function ($translator, $data, $rules, $messages, $attributes) use ($change, $otherCourse, $otherCohort, $otherAssignment, $otherEnrollment, &$changed, &$before) {
            $validator = new \Illuminate\Validation\Validator($translator, $data, $rules, $messages, $attributes);
            $validator->after(function () use ($change, $otherCourse, $otherCohort, $otherAssignment, $otherEnrollment, &$changed, &$before): void {
                if ($changed) {
                    return;
                }
                $changed = true;
                match ($change) {
                    'status' => Enrollment::whereKey($this->enrollment->id)->update(['status' => 'cancelled']),
                    'enrollment_course' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $otherCourse->id]),
                    'cohort_course' => Cohort::whereKey($this->enrollment->cohort_id)->update(['course_id' => $otherCourse->id]),
                    'assignment_cohort' => Assignment::whereKey($this->assignment->id)->update(['cohort_id' => $otherCohort->id]),
                    'submission_assignment' => Submission::whereKey($this->submission->id)->update(['assignment_id' => $otherAssignment->id]),
                    'submission_enrollment' => Submission::whereKey($this->submission->id)->update(['enrollment_id' => $otherEnrollment->id]),
                };
                if ($change === 'submission_enrollment') {
                    Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'version' => 1]);
                }
                $before = $this->snapshot();
            });

            return $validator;
        });
        try {
            $this->reviewAttempt();
            $this->fail('Fresh unchanged authorized parent binding is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertTrue($changed);
        $this->assertNotNull($before);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_reassigned_coach_is_denied_after_the_initial_guard(): void
    {
        $other = User::factory()->create();
        $other->roles()->attach(Role::where('key', 'coach')->value('id'));
        $before = null;
        Validator::resolver(function ($translator, $data, $rules, $messages, $attributes) use ($other, &$before) {
            $validator = new \Illuminate\Validation\Validator($translator, $data, $rules, $messages, $attributes);
            $validator->after(function () use ($other, &$before): void {
                Course::whereKey($this->course->id)->update(['coach_id' => $other->id]);
                $before = $this->snapshot();
            });

            return $validator;
        });
        try {
            $this->reviewAttempt();
            $this->fail('The previous coach must not grade after reassignment.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function staffRoles(): array
    {
        return [['coach'], ['admin']];
    }

    #[DataProvider('staffRoles')]
    public function test_authorized_staff_zero_score_creates_one_review_and_notification_and_stale_retry_changes_nothing(string $role): void
    {
        if ($role === 'admin') {
            $this->asAdmin();
        }
        $old = $this->submission->getAttributes();
        $this->reviewAttempt();
        $current = $this->submission->fresh();
        $this->assertSame('reviewed', $current->status);
        $this->assertSame(0, $current->score);
        $this->assertSame(1, $current->review_version);
        $this->assertSame($this->actor->id, $current->reviewed_by);
        $this->assertSame($old['body'], $current->body);
        $this->assertSame($old['file_path'], $current->file_path);
        $this->assertDatabaseCount('submission_reviews', 1);
        $this->assertSame(1, $this->student->notifications()->count());
        $this->assertSame(1, AuditEvent::where('action', 'assignment.reviewed')->count());
        $before = $this->snapshot();
        try {
            $this->reviewAttempt();
            $this->fail('An old review revision must not write twice.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('score', $error->errors());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_notification_failure_rolls_back_the_grade_history_and_success_audit(): void
    {
        Event::listen(NotificationSending::class, function (): void {
            throw new \RuntimeException('SOFTWARE-ONLY-NOTIFICATION-FAILURE-125');
        });
        $before = $this->snapshot();
        try {
            $this->reviewAttempt();
            $this->fail('Expected notification failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('SOFTWARE-ONLY-NOTIFICATION-FAILURE-125', $error->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }
}
