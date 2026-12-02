<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AdminHomeCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public static function changes(): array
    {
        return [['activity'], ['verified'], ['role']];
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'enrollments', 'payments', 'installments', 'audit_events', 'notifications', 'organization_user', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    #[DataProvider('changes')]
    public function test_cached_admin_must_still_be_active_verified_full_admin_before_counts(string $change): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $actor = $this->user('admin');
        $actor->load('roles');
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
            'role' => $actor->roles()->sync(Role::where('key', 'student')->pluck('id')),
        };
        $this->actingAs($actor);
        $request = Request::create('/admin');
        $request->setUserResolver(fn () => $actor);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $before = $this->snapshot();
        try {
            app(PanelController::class)->dashboard($request, 'admin')->toResponse($request);
            $this->fail('Fresh verified administrator authority is required before aggregate data.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_zero_home_has_only_the_real_admin_account_and_no_seeded_business_counts(): void
    {
        $this->withoutVite();
        $actor = $this->user('admin');
        $before = $this->snapshot();
        $this->actingAs($actor)->get('/admin')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard')->where('role', 'admin')->where('stats', ['users' => 1, 'courses' => 0, 'organizations' => 0, 'enrollments' => 0])->has('courses', 0)->has('enrollments', 0)->missing('next_consultation')->missing('next_session')->missing('assignment_deadline'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_counts_keep_all_accounts_courses_and_organizations_but_only_active_enrollments(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $admin = $this->user('admin');
        $student = $this->user('student');
        $coach = $this->user('coach');
        $this->user('org_admin');
        $other = $this->user('student');
        $other->update(['is_active' => false]);
        $course = Course::factory()->create(['price' => 0, 'coach_id' => $coach->id, 'is_published' => true]);
        $draft = Course::factory()->create(['price' => 0, 'coach_id' => $coach->id, 'is_published' => false]);
        $cohort = Cohort::factory()->create(['course_id' => $course->id]);
        app(EnrollmentService::class)->reserve($student, $cohort);
        foreach (['pending_payment', 'cancelled', 'expired'] as $status) {
            Enrollment::factory()->create(['user_id' => $other->id, 'cohort_id' => Cohort::factory()->create(['course_id' => $draft->id])->id, 'course_id' => $draft->id, 'status' => $status]);
        }
        Organization::factory()->create(['status' => 'active']);
        Organization::factory()->create(['status' => 'suspended']);
        $before = $this->snapshot();
        $this->actingAs($admin)->get('/admin')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard')->where('stats', ['users' => 5, 'courses' => 2, 'organizations' => 2, 'enrollments' => 1])->has('courses', 0)->has('enrollments', 0)->missing('users')->missing('payments'));
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function otherRoles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('otherRoles')]
    public function test_other_panel_roles_cannot_read_admin_home(string $role): void
    {
        $this->withoutVite();
        $actor = $this->user($role);
        $before = $this->snapshot();
        $this->actingAs($actor)->get('/admin')->assertForbidden();
        $this->assertSame($before,$this->snapshot());
    }
}
