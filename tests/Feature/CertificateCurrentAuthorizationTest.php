<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\CertificateRequest;
use App\Models\Course;
use App\Models\CourseCertificate;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\LiveSession;
use App\Models\Role;
use App\Models\User;
use App\Services\Certification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CertificateCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Enrollment $enrollment;

    private Lesson $lesson;

    private Certification $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->student = $this->user('student');
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id])->fresh();
        $this->lesson = Lesson::factory()->create(['course_section_id' => CourseSection::factory()->create(['course_id' => $this->enrollment->course_id])->id]);
        LessonProgress::create(['enrollment_id' => $this->enrollment->id, 'lesson_id' => $this->lesson->id, 'completed_at' => now()]);
        $this->service = app(Certification::class);
        $this->service->configure($this->admin, $this->enrollment->cohort, $this->settings(0));
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::where('key', $role)->value('id'));

        return $u;
    }

    private function settings(int $revision = 1): array
    {
        return ['revision' => $revision, 'enabled' => true, 'title' => 'Software-only completion109', 'issuer' => 'Software-only issuer, no official validity', 'lesson_ids' => [$this->lesson->id], 'session_ids' => [], 'assignment_ids' => [], 'attendance_percent' => 100, 'score_percent' => 70, 'require_settled' => false, 'reviewed' => true];
    }

    private function pending(): CertificateRequest
    {
        return $this->service->request($this->student, $this->enrollment, 1, $this->student->name);
    }

    private function issue(CertificateRequest $request): CourseCertificate
    {
        return $this->service->review($this->admin, $request, 1, 'issue', 'Software-only facts and consent reviewed109');
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['users', 'role_user', 'certificate_policies', 'certificate_requests', 'course_certificates', 'certificate_visibility_events', 'audit_events', 'notifications', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'consultation_grants'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $result[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $result;
    }

    private function denied(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Current account must be denied before returning or changing certificate data.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame($before, $this->snapshot());
        }
    }

    public static function adminCases(): array
    {
        $cases = [];
        foreach (['configure', 'disable', 'issue', 'reject', 'issue_replay', 'revoke'] as $mode) {
            foreach (['activity', 'role'] as $change) {
                $cases[$mode.'_'.$change] = [$mode, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('adminCases')]
    public function test_every_admin_action_and_issued_retry_requires_current_active_full_admin(string $mode, string $change): void
    {
        $request = in_array($mode, ['configure', 'disable'], true) ? null : $this->pending();
        $certificate = in_array($mode, ['issue_replay', 'revoke'], true) ? $this->issue($request) : null;
        $this->admin->load('roles');
        if ($change === 'activity') {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
            $this->assertTrue($this->admin->is_active);
        } else {
            $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        }
        $this->denied(fn () => match ($mode) {
            'configure' => $this->service->configure($this->admin, $this->enrollment->cohort, [...$this->settings(), 'title' => 'New software-only definition109']),'disable' => $this->service->configure($this->admin, $this->enrollment->cohort, [...$this->settings(), 'enabled' => false]),'issue','issue_replay' => $this->service->review($this->admin, $request, 1, 'issue', 'Software-only review109'),'reject' => $this->service->review($this->admin, $request, 1, 'reject', 'Software-only correction109'),'revoke' => $this->service->revoke($this->admin, $certificate, 1, 'Software-only revocation109')
        });
    }

    public static function studentCases(): array
    {
        return [['new', 'activity'], ['new', 'role'], ['pending', 'activity'], ['pending', 'role']];
    }

    #[DataProvider('studentCases')]
    public function test_new_request_and_existing_pending_retry_require_current_active_student(string $mode, string $change): void
    {
        if ($mode === 'pending') {
            $this->pending();
        }$this->student->load('roles');
        if ($change === 'activity') {
            User::whereKey($this->student->id)->update(['is_active' => false]);
        } else {
            $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
        }$this->denied(fn () => $this->service->request($this->student, $this->enrollment, 1, $this->student->name));
    }

    public function test_existing_pending_retry_preserves_original_name_definition_and_consent_after_profile_and_policy_changes(): void
    {
        $request = $this->pending();
        $oldName = $this->student->name;
        $definition = $request->definition;
        $consent = $request->public_consent_at->toIso8601String();
        $this->student->update(['name' => 'Changed current profile after pending request109']);
        $this->service->configure($this->admin, $this->enrollment->cohort, [...$this->settings(), 'enabled' => false]);
        $before = $this->snapshot();
        $again = $this->service->request($this->student, $this->enrollment, 1, $oldName);
        $this->assertSame($request->id, $again->id);
        $this->assertSame($oldName, $again->recipient_name);
        $this->assertSame($definition, $again->definition);
        $this->assertSame($consent, $again->public_consent_at->toIso8601String());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_current_admin_can_replay_an_existing_issued_document_after_recipient_role_or_activity_loss_without_reissuing(): void
    {
        $request = $this->pending();
        $certificate = $this->issue($request);
        User::whereKey($this->student->id)->update(['is_active' => false]);
        $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
        $before = $this->snapshot();
        $again = $this->service->review($this->admin, $request, 1, 'issue', 'Replay existing historical document109');
        $this->assertSame($certificate->id, $again->id);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_active_owner_can_withdraw_pending_request_after_student_role_loss_and_keep_historical_consent(): void
    {
        $request = $this->pending();
        $consent = $request->public_consent_at->toIso8601String();
        $definition = $request->definition;
        $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
        $this->service->withdraw($this->student, $request, 1);
        $request->refresh();
        $this->assertSame('withdrawn', $request->status);
        $this->assertSame($consent, $request->public_consent_at->toIso8601String());
        $this->assertSame($definition, $request->definition);
        $this->assertDatabaseCount('course_certificates', 0);
    }

    public function test_active_owner_can_close_public_visibility_after_role_loss_without_changing_issued_facts(): void
    {
        $certificate = $this->issue($this->pending());
        $definition = $certificate->definition;
        $serial = $certificate->serial;
        $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
        $this->service->visibility($this->student, $certificate, 1, false, false);
        $certificate->refresh();
        $this->assertFalse($certificate->public_enabled);
        $this->assertSame('issued', $certificate->status);
        $this->assertSame($serial, $certificate->serial);
        $this->assertSame($definition, $certificate->definition);
        $this->assertSame('active', $this->enrollment->fresh()->status);
    }

    public function test_fresh_enrollment_owner_must_match_the_requesting_student_even_when_passed_model_is_stale(): void
    {
        $other = $this->user('student');
        Enrollment::whereKey($this->enrollment->id)->update(['user_id' => $other->id]);
        $this->denied(fn () => $this->service->request($this->student, $this->enrollment, 1, $this->student->name));
    }

    public function test_course_and_cohort_binding_drift_cannot_create_a_request_using_unlocked_different_parent_facts(): void
    {
        $session = LiveSession::factory()->create(['cohort_id' => $this->enrollment->cohort_id, 'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
        Attendance::factory()->create(['enrollment_id' => $this->enrollment->id, 'live_session_id' => $session->id, 'status' => 'present']);
        $this->service->configure($this->admin, $this->enrollment->cohort, [...$this->settings(), 'lesson_ids' => [], 'session_ids' => [$session->id]]);
        $other = Course::factory()->create();
        Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $other->id]);
        $before = $this->snapshot();
        try {
            $this->service->request($this->student, $this->enrollment, 2, $this->student->name);
            $this->fail('Changed parent binding must refuse without creating facts.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_withdrawal_cannot_follow_a_request_reparented_after_the_model_was_loaded(): void
    {
        $request = $this->pending();
        $other = Enrollment::factory()->create(['user_id' => $this->user('student')->id]);
        CertificateRequest::whereKey($request->id)->update(['enrollment_id' => $other->id]);
        $before = $this->snapshot();
        try {
            $this->service->withdraw($this->student, $request, 1);
            $this->fail('Reparented request must refuse.');
        } catch (ValidationException|ModelNotFoundException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_visibility_cannot_follow_a_certificate_reparented_after_the_model_was_loaded(): void
    {
        $certificate = $this->issue($this->pending());
        $other = Enrollment::factory()->create(['user_id' => $this->user('student')->id]);
        CourseCertificate::whereKey($certificate->id)->update(['enrollment_id' => $other->id]);
        $before = $this->snapshot();
        try {
            $this->service->visibility($this->student, $certificate, 1, false, false);
            $this->fail('Reparented certificate must refuse.');
        } catch (ValidationException|ModelNotFoundException) {
            $this->assertSame($before, $this->snapshot());
        }
    }
}
