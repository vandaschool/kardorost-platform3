<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Course;
use App\Models\CourseSurvey;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\SurveyPublication;
use App\Models\User;
use App\Services\CourseSurveys;
use App\Services\SurveyExports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SurveyCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private CourseSurvey $survey;

    private SurveyPublication $publication;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->survey = CourseSurvey::factory()->create();
        $this->admin = $this->user('admin');
        $service = app(CourseSurveys::class);
        $service->draft($this->admin, $this->survey, 1, [...$this->survey->draft, 'mode' => 'identified']);
        $this->publication = $service->publish($this->admin, $this->survey->fresh(), 2, null, null);
        $this->survey->refresh();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function snapshot(): array
    {
        return collect(['course_surveys', 'survey_publications', 'survey_responses', 'audit_events', 'payments', 'enrollments', 'lesson_progress', 'learning_reward_events', 'certificate_requests', 'course_certificates'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all();
    }

    public static function managementCases(): array
    {
        $cases = [];
        foreach (['create', 'draft', 'publish', 'availability', 'receiving'] as $operation) {
            foreach (['role', 'activity'] as $change) {
                $cases[$operation.'_'.$change] = [$operation, $change];
            }
        }

        return $cases;
    }

    private function management(string $operation): void
    {
        $service = app(CourseSurveys::class);
        match ($operation) {
            'create' => $service->create($this->admin, $this->survey->cohort, 'Unauthorized survey'),
            'draft' => $service->draft($this->admin, $this->survey, $this->survey->revision, [...$this->survey->draft, 'title' => 'Unauthorized draft']),
            'publish' => $service->publish($this->admin, $this->survey, $this->survey->revision, null, null),
            'availability' => $service->availability($this->admin, $this->survey, $this->survey->revision, false),
            'receiving' => $service->receiving($this->admin, $this->publication, 1, false),
        };
    }

    private function forbidden(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Current role, activity and assignment must authorize this operation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertEquals($before, $this->snapshot());
        Http::assertNothingSent();
    }

    #[DataProvider('managementCases')]
    public function test_stale_admin_cannot_manage_surveys_after_role_or_activity_loss(string $operation, string $change): void
    {
        if ($operation === 'publish') {
            app(CourseSurveys::class)->draft($this->admin, $this->survey, $this->survey->revision, [...$this->survey->draft, 'title' => 'Ready publication']);
            $this->survey->refresh();
        }
        $this->admin->load('roles');
        if ($change === 'role') {
            $this->admin->roles()->sync(Role::where('key', 'coach')->pluck('id'));
        } else {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
        }
        $this->forbidden(fn () => $this->management($operation));
    }

    public static function readerChanges(): array
    {
        return [['role'], ['activity'], ['assignment']];
    }

    #[DataProvider('readerChanges')]
    public function test_report_reloads_stale_actor_and_course_assignment(string $change): void
    {
        $coach = User::findOrFail($this->survey->cohort->course->coach_id);
        $coach->load('roles');
        $this->publication->load('survey.cohort.course');
        match ($change) {
            'role' => $coach->roles()->sync(Role::where('key', 'student')->pluck('id')),
            'activity' => User::whereKey($coach->id)->update(['is_active' => false]),
            'assignment' => Course::whereKey($this->survey->cohort->course_id)->update(['coach_id' => $this->user('coach')->id]),
        };
        $this->forbidden(fn () => app(CourseSurveys::class)->report($coach, $this->publication));
    }

    public function test_freshly_granted_admin_is_authorized_even_when_loaded_roles_are_old(): void
    {
        $this->admin->roles()->sync(Role::where('key', 'coach')->pluck('id'));
        $this->admin->load('roles');
        $this->admin->roles()->sync(Role::where('key', 'admin')->pluck('id'));
        $created = app(CourseSurveys::class)->create($this->admin, $this->survey->cohort, 'Current admin grant');
        $this->assertSame('Current admin grant', $created->title);
    }

    #[DataProvider('readerChanges')]
    public function test_export_reloads_stale_actor_and_assignment_and_has_no_audit_on_denial(string $change): void
    {
        $coach = User::findOrFail($this->survey->cohort->course->coach_id);
        $coach->load('roles');
        $this->publication->load('survey.cohort.course');
        match ($change) {
            'role' => $coach->roles()->sync(Role::where('key', 'student')->pluck('id')),
            'activity' => User::whereKey($coach->id)->update(['is_active' => false]),
            'assignment' => Course::whereKey($this->survey->cohort->course_id)->update(['coach_id' => $this->user('coach')->id]),
        };
        $this->forbidden(fn () => app(SurveyExports::class)->prepare($coach, $this->publication, 'summary'));
        $this->assertSame(0, AuditEvent::where('action', 'survey.exported')->count());
    }

    public function test_current_student_start_and_final_retry_require_eligibility_without_changing_answers(): void
    {
        $student = $this->user('student');
        $enrollment = Enrollment::factory()->create(['user_id' => $student->id, 'cohort_id' => $this->survey->cohort_id, 'course_id' => $this->survey->cohort->course_id]);
        $service = app(CourseSurveys::class);
        $response = $service->start($student, $this->publication);
        $service->save($student, $response, 1, ['quality' => 5, 'comment' => 'Immutable answer'], true);
        $student->load('roles');
        $student->roles()->sync(Role::where('key', 'coach')->pluck('id'));
        $this->forbidden(fn () => $service->start($student, $this->publication));
        $this->forbidden(fn () => $service->save($student, $response, 1, ['quality' => 1], true));
        $student->roles()->sync(Role::where('key', 'student')->pluck('id'));
        $enrollment->update(['status' => 'cancelled']);
        $this->forbidden(fn () => $service->start($student, $this->publication));
        $this->forbidden(fn () => $service->save($student, $response, 1, ['quality' => 1], true));
        $this->assertSame(5, $response->fresh()->answers['quality']);
    }
}
