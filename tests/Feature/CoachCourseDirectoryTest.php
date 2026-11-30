<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseCoachAssignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CoachCourseDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->coach = $this->user('coach');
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

    public function test_only_twenty_assigned_minimal_course_cards_are_sent_in_stable_id_order_without_private_catalogue_fields(): void
    {
        $rows = Course::factory()->count(45)->create(['coach_id' => $this->coach->id, 'created_at' => now()->startOfSecond(), 'stage' => 2]);
        Course::factory()->count(2)->create(['coach_id' => $this->user('coach')->id]);
        Course::factory()->create(['coach_id' => null]);
        $expected = $rows->sortByDesc('id')->map(fn ($course) => $course->only('id', 'title', 'stage', 'is_published'))->values()->all();
        $before = $this->snapshot();
        foreach ([1, 2, 3] as $page) {
            $slice = array_slice($expected, ($page - 1) * 20, 20);
            $this->actingAs($this->coach)->get('/coach?page='.$page.'&per_page=9999')->assertOk()->assertInertia(fn (Assert $p) => $p->where('role', 'coach')->has('courses', count($slice))->where('courses', fn ($data) => collect($data)->toArray() === $slice)->where('stats.courses', 45)->where('pagination.total', 45)->where('pagination.per_page', 20)->where('pagination.current_page', $page)->has('enrollments', 0)->missing('pagination.data'));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_text_id_stage_and_publication_filters_combine_without_allowing_a_different_coach_scope(): void
    {
        $target = Course::factory()->create(['title' => 'مسیر انتخابی۱۱۵', 'coach_id' => $this->coach->id, 'stage' => 2, 'is_published' => false]);
        $other = $this->user('coach');
        $foreign = Course::factory()->create(['title' => $target->title, 'coach_id' => $other->id, 'stage' => 2, 'is_published' => false]);
        Course::factory()->create(['title' => 'مسیر دیگر۱۱۵', 'coach_id' => $this->coach->id, 'stage' => 1]);
        $this->actingAs($this->coach)->get('/coach?'.http_build_query(['q' => 'انتخابی', 'id' => $target->id, 'stage' => 2, 'publication' => 'draft', 'coach_id' => $other->id, 'assignment' => 'unassigned']))->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $target->id)->where('pagination.total', 1)->where('stats.courses', 2)->missing('filters.coach_id')->missing('filters.assignment'));
        $this->get('/coach?id='.$foreign->id)->assertInertia(fn (Assert $p) => $p->has('courses', 0)->where('pagination.total', 0)->where('stats.courses', 2));
    }

    public function test_literal_symbols_case_quotes_zero_and_all_are_plain_text_and_cannot_expand_access(): void
    {
        $target = Course::factory()->create(['coach_id' => $this->coach->id, 'title' => "Literal 50%_! O'Reilly 0 all"]);
        Course::factory()->create(['coach_id' => $this->coach->id, 'title' => 'غیرمرتبط۱۱۵']);
        Course::factory()->create(['coach_id' => $this->user('coach')->id, 'title' => $target->title]);
        foreach (['50%_!', "o'reilly", '0', 'all'] as $q) {
            $this->actingAs($this->coach)->get('/coach?'.http_build_query(['q' => $q]))->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $target->id)->where('filters.q', $q));
        }
        $this->get('/coach?'.http_build_query(['q' => "' OR 1=1 --"]))->assertInertia(fn (Assert $p) => $p->has('courses', 0)->where('pagination.total', 0));
    }

    public function test_persian_ids_arabic_pages_and_filter_links_keep_stable_owned_results_and_empty_out_of_range_pages(): void
    {
        $rows = Course::factory()->count(23)->create(['coach_id' => $this->coach->id, 'title' => 'all example۱۱۵', 'stage' => 3]);
        Course::factory()->create(['coach_id' => $this->coach->id, 'title' => 'غیرمرتبط۱۱۵']);
        $id = $rows->first()->id;
        $number = strtr((string) $id, array_combine(str_split('0123456789'), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
        $this->actingAs($this->coach)->get('/coach?'.http_build_query(['id' => $number, 'page' => '١']))->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $id)->where('filters.id', (string) $id));
        $this->get('/coach?q=all&stage=3')->assertInertia(fn (Assert $p) => $p->where('pagination.next_page_url', fn ($url) => str_contains($url, 'q=all') && str_contains($url, 'stage=3') && str_contains($url, 'page=2'))->where('pagination.total', 23)->where('stats.courses', 24));
        $this->get('/coach?q=all&stage=3&page=9999')->assertInertia(fn (Assert $p) => $p->has('courses', 0)->where('pagination.total', 23)->where('stats.courses', 24)->where('pagination.first_page_url', fn ($url) => str_contains($url, 'q=all') && str_contains($url, 'page=1')));
    }

    public function test_a_student_coach_sees_assigned_courses_instead_of_their_personal_enrollments(): void
    {
        $this->coach->roles()->attach(Role::where('key', 'student')->value('id'));
        $course = Course::factory()->create(['coach_id' => $this->coach->id]);
        Enrollment::factory()->create(['user_id' => $this->coach->id]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $course->id)->where('stats.courses', 1)->has('enrollments', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_empty_coach_directory_has_zero_counts_and_no_sample_courses(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->has('courses', 0)->has('enrollments', 0)->where('stats.courses', 0)->where('pagination.total', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_committed_reassignment_removes_the_course_from_the_previous_coachs_list_without_rewriting_history(): void
    {
        $course = Course::factory()->create(['coach_id' => $this->coach->id]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->has('courses', 1));
        $service = app(CourseCoachAssignments::class);
        $source = $service->editor($course);
        $service->assign($this->user('admin'), $course, $source['revision'], $source['fingerprint'], $this->user('coach')->id, true);
        $before = $this->snapshot();
        $this->get('/coach')->assertInertia(fn (Assert $p) => $p->has('courses', 0)->where('stats.courses', 0)->where('pagination.total', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidFilters(): array
    {
        return [['page', 0], ['page', 1000001], ['id', -1], ['id', 'other'], ['stage', 4], ['publication', 'unknown'], ['q', str_repeat('x', 151)], ['q', ['array']], ['q', "hidden\0text"]];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_do_not_return_private_coach_courses(string $field, mixed $value): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->coach)->getJson('/coach?'.http_build_query([$field => $value]))->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public static function authorityChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('authorityChanges')]
    public function test_coach_directory_rechecks_current_authority_after_a_stale_initial_request_context(string $change): void
    {
        $actor = $this->coach;
        $actor->load('roles');
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
            'role' => $actor->roles()->sync(Role::where('key', 'student')->pluck('id')),
        };
        $request = Request::create('/coach');
        $request->setUserResolver(fn () => $actor);
        $before = $this->snapshot();
        try {
            app(PanelController::class)->dashboard($request, 'coach');
            $this->fail('Coach directory requires current active verified coach authority.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function otherRoles(): array
    {
        return [['student'], ['admin'], ['org_admin']];
    }

    #[DataProvider('otherRoles')]
    public function test_other_roles_cannot_open_the_coach_home_without_the_coach_role(string $role): void
    {
        $this->actingAs($this->user($role))->get('/coach')->assertForbidden();
    }
}
