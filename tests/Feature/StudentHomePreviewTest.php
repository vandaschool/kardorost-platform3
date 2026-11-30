<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StudentHomePreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->student = $this->user('student');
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
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function test_home_sends_only_three_latest_active_cards_but_counts_every_owned_enrollment_without_leaking_financial_or_catalogue_fields(): void
    {
        $active = Enrollment::factory()->count(20)->create(['user_id' => $this->student->id, 'created_at' => now()->startOfSecond()]);
        foreach (['pending_payment' => 6, 'cancelled' => 3, 'expired' => 2] as $status => $count) {
            Enrollment::factory()->count($count)->create(['user_id' => $this->student->id, 'status' => $status]);
        }
        Enrollment::factory()->count(4)->create(['user_id' => $this->user('student')->id]);
        $expected = $active->sortByDesc('id')->take(3)->map(fn ($e) => ['id' => $e->id, 'status' => 'active', 'course' => ['title' => $e->course->title], 'cohort' => ['title' => $e->cohort->title]])->values()->all();
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/student')->assertOk()->assertInertia(fn (Assert $p) => $p->where('role', 'student')->where('stats.courses', 31)->where('stats.active', 20)->where('stats.pending', 6)->has('enrollments', 3)->where('enrollments', fn ($rows) => collect($rows)->toArray() === $expected)->has('courses', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_pending_only_home_keeps_exact_counts_and_no_active_preview_or_other_owners_rows(): void
    {
        Enrollment::factory()->count(5)->create(['user_id' => $this->student->id, 'status' => 'pending_payment']);
        Enrollment::factory()->create(['user_id' => $this->user('student')->id]);
        $this->actingAs($this->student)->get('/student')->assertOk()->assertInertia(fn (Assert $p) => $p->has('enrollments', 0)->where('stats.courses', 5)->where('stats.active', 0)->where('stats.pending', 5));
    }

    public function test_new_student_home_starts_with_zero_counts_and_no_sample_cards(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/student')->assertOk()->assertInertia(fn (Assert $p) => $p->has('enrollments', 0)->has('courses', 0)->where('stats.courses', 0)->where('stats.active', 0)->where('stats.pending', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_home_for_a_multi_role_student_keeps_the_same_owner_scope(): void
    {
        $this->student->roles()->attach(Role::where('key', 'coach')->value('id'));
        $enrollment = Enrollment::factory()->create(['user_id' => $this->student->id]);
        Enrollment::factory()->create(['user_id' => $this->user('student')->id]);
        $this->actingAs($this->student)->get('/student')->assertOk()->assertInertia(fn (Assert $p) => $p->where('stats.courses', 1)->where('stats.active', 1)->has('enrollments', 1)->where('enrollments.0.id', $enrollment->id));
    }

    public static function authorityChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('authorityChanges')]
    public function test_home_checks_current_authority_after_the_initial_request_context(string $change): void
    {
        $actor = $this->student;
        $actor->load('roles');
        Enrollment::factory()->create(['user_id' => $actor->id]);
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
            'role' => $actor->roles()->sync(Role::where('key', 'coach')->pluck('id')),
        };
        $request = Request::create('/student');
        $request->setUserResolver(fn () => $actor);
        $before = $this->snapshot();
        try {
            app(PanelController::class)->dashboard($request, 'student');
            $this->fail('Home requires a current active verified student.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function otherRoles(): array
    {
        return [['coach'], ['admin'], ['org_admin']];
    }

    #[DataProvider('otherRoles')]
    public function test_other_panels_cannot_open_a_student_home_without_the_student_role(string $role): void
    {
        $this->actingAs($this->user($role))->get('/student')->assertForbidden();
    }
}
