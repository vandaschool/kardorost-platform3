<?php

namespace Tests\Feature;

use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\SubmissionController;
use App\Models\Assignment;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\LearningAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SubmissionFileCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private User $student;

    private Course $course;

    private Enrollment $enrollment;

    private Assignment $assignment;

    private Submission $submission;

    private Organization $organization;

    private const BYTES = '%PDF-1.4 SOFTWARE-ONLY-PRIVATE-FILE-126';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('learning');
        Http::preventStrayRequests();
        $this->actor = User::factory()->create();
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->course = Course::factory()->create();
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id, 'cohort_id' => $cohort->id]);
        $this->assignment = Assignment::factory()->create(['cohort_id' => $cohort->id]);
        Storage::disk('learning')->put('software-file126.pdf', self::BYTES);
        $this->submission = Submission::factory()->create(['assignment_id' => $this->assignment->id, 'enrollment_id' => $this->enrollment->id, 'file_path' => 'software-file126.pdf', 'file_name' => 'software-only126.pdf']);
        $this->organization = Organization::factory()->create();
    }

    private function asRole(string $role): void
    {
        if ($role === 'student') {
            $this->actor = $this->student;
        } else {
            $this->actor->roles()->sync(Role::where('key', $role)->pluck('id'));
        }
        if ($role === 'coach') {
            $this->course->update(['coach_id' => $this->actor->id]);
        }
        if ($role === 'org_admin') {
            $this->organization->members()->attach($this->actor->id, ['kind' => 'manager']);
            $this->organization->members()->attach($this->student->id, ['kind' => 'member']);
        }
        $this->submission->load('assignment.cohort.course', 'enrollment.course');
        $this->actor->load('roles');
        $this->actingAs($this->actor);
    }

    private function response(): StreamedResponse
    {
        $request = Request::create('/submissions/'.$this->submission->id.'/file');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('organization_id', $this->organization->id);
        $request->setUserResolver(fn () => $this->actor);

        return app(SubmissionController::class)->file($request, $this->submission, app(LearningAccess::class));
    }

    private function content(StreamedResponse $response): string
    {
        ob_start();
        try {
            $response->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'assignments', 'submissions', 'submission_reviews', 'notifications', 'audit_events', 'payments', 'installments', 'payment_allocations', 'organizations', 'organization_user', 'organization_licenses', 'organization_seats', 'lesson_progress', 'learning_reward_events'] as $table) {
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

    public static function authorityChanges(): array
    {
        $cases = [];
        foreach (['student', 'coach', 'admin', 'org_admin'] as $role) {
            foreach (['activity', 'verified', 'role'] as $change) {
                $cases[$role.'_'.$change] = [$role, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('authorityChanges')]
    public function test_current_verified_actor_required_before_preparing_private_bytes(string $role, string $change): void
    {
        $this->asRole($role);
        match ($change) {
            'activity' => User::whereKey($this->actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($this->actor->id)->update(['phone_verified_at' => null]),
            'role' => $this->actor->roles()->detach(),
        };
        $before = $this->snapshot();
        try {
            $this->response();
            $this->fail('Current active verified actor authority is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function parentChanges(): array
    {
        return [['enrollment_course'], ['enrollment_cohort'], ['cohort_course'], ['assignment_cohort'], ['submission_assignment'], ['submission_enrollment']];
    }

    #[DataProvider('parentChanges')]
    public function test_full_admin_cannot_download_using_a_stale_mismatched_parent_chain(string $change): void
    {
        $this->asRole('admin');
        $otherCourse = Course::factory()->create();
        $otherCohort = Cohort::factory()->create(['course_id' => $otherCourse->id]);
        $otherAssignment = Assignment::factory()->create(['cohort_id' => $otherCohort->id]);
        $otherEnrollment = Enrollment::factory()->create(['cohort_id' => $this->enrollment->cohort_id]);
        match ($change) {
            'enrollment_course' => Enrollment::whereKey($this->enrollment->id)->update(['course_id' => $otherCourse->id]),
            'enrollment_cohort' => Enrollment::whereKey($this->enrollment->id)->update(['cohort_id' => $otherCohort->id]),
            'cohort_course' => Cohort::whereKey($this->enrollment->cohort_id)->update(['course_id' => $otherCourse->id]),
            'assignment_cohort' => Assignment::whereKey($this->assignment->id)->update(['cohort_id' => $otherCohort->id]),
            'submission_assignment' => Submission::whereKey($this->submission->id)->update(['assignment_id' => $otherAssignment->id]),
            'submission_enrollment' => Submission::whereKey($this->submission->id)->update(['enrollment_id' => $otherEnrollment->id]),
        };
        $before = $this->snapshot();
        try {
            $this->response();
            $this->fail('An unchanged matching current parent chain is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_former_owner_cannot_download_after_current_enrollment_ownership_changes(): void
    {
        $this->asRole('student');
        Enrollment::whereKey($this->enrollment->id)->update(['user_id' => User::factory()->create()->id]);
        $before = $this->snapshot();
        try {
            $this->response();
            $this->fail('The former owner must be denied.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function staffAndOwner(): array
    {
        return [['student'], ['coach'], ['admin'], ['org_admin']];
    }

    #[DataProvider('staffAndOwner')]
    public function test_authorized_current_reader_gets_exact_private_bytes_without_business_changes(string $role): void
    {
        $this->asRole($role);
        $before = $this->snapshot();
        $response = $this->response();
        $this->assertSame(self::BYTES, $this->content($response));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow, noarchive', $response->headers->get('X-Robots-Tag'));
        $this->assertSame($before, $this->snapshot());
    }

    public static function organizationChanges(): array
    {
        return [['status'], ['manager'], ['member']];
    }

    #[DataProvider('organizationChanges')]
    public function test_stale_selected_organization_requires_current_active_scope(string $change): void
    {
        $this->asRole('org_admin');
        $selector = \Mockery::mock(OrganizationController::class);
        $selector->shouldReceive('selected')->once()->andReturn($this->organization);
        $this->app->instance(OrganizationController::class, $selector);
        match ($change) {
            'status' => Organization::whereKey($this->organization->id)->update(['status' => 'suspended']),
            'manager' => $this->organization->members()->updateExistingPivot($this->actor->id, ['kind' => 'member']),
            'member' => $this->organization->members()->detach($this->student->id),
        };
        $before = $this->snapshot();
        try {
            $this->response();
            $this->fail('A current active selected organization and both memberships are required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_prepared_download_keeps_authorized_open_stream_without_late_database_queries(): void
    {
        $this->asRole('student');
        $response = $this->response();
        User::whereKey($this->actor->id)->update(['is_active' => false]);
        Storage::disk('learning')->move('software-file126.pdf', 'software-preserved126.pdf');
        Storage::disk('learning')->put('software-file126.pdf', 'REPLACEMENT-NOT-AUTHORIZED-BY-PREPARED-RESPONSE');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(self::BYTES, $this->content($response));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame(self::BYTES, Storage::disk('learning')->get('software-preserved126.pdf'));
    }

    public function test_missing_private_file_returns_404_without_writes(): void
    {
        $this->asRole('student');
        Storage::disk('learning')->delete('software-file126.pdf');
        $before = $this->snapshot();
        try {
            $this->response();
            $this->fail('The missing file must return 404.');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_current_private_file_path_and_name_replace_the_cached_route_hint(): void
    {
        $this->asRole('student');
        $bytes = '%PDF-1.4 SOFTWARE-ONLY-CURRENT-PATH-126';
        Storage::disk('learning')->put('software-current126.pdf', $bytes);
        Submission::whereKey($this->submission->id)->update(['file_path' => 'software-current126.pdf', 'file_name' => 'current126.pdf']);
        $before = $this->snapshot();
        $response = $this->response();
        $this->assertSame($bytes, $this->content($response));
        $this->assertStringContainsString('current126.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('staffAndOwner')]
    public function test_current_cancelled_enrollment_preserves_existing_staff_history_access_and_denies_student(string $role): void
    {
        $this->asRole($role);
        Enrollment::whereKey($this->enrollment->id)->update(['status' => 'cancelled']);
        $before = $this->snapshot();
        if ($role === 'student') {
            try {
                $this->response();
                $this->fail('Cancelled students cannot read private response files.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        } else {
            $this->assertSame(self::BYTES, $this->content($this->response()));
        }
        $this->assertSame($before, $this->snapshot());
    }
}
