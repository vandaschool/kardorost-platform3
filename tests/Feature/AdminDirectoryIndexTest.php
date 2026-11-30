<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\Course;
use App\Models\Organization;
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

class AdminDirectoryIndexTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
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

    public static function sections(): array
    {
        return [['courses'], ['organizations']];
    }

    #[DataProvider('sections')]
    public function test_private_lists_have_a_fixed_page_size_stable_id_order_and_no_duplicate_rows_across_pages(string $section): void
    {
        $model = $section === 'courses' ? Course::class : Organization::class;
        $rows = $model::factory()->count(45)->create(['created_at' => now()->startOfSecond()]);
        $ids = $rows->pluck('id')->sortDesc()->values()->all();
        $before = $this->snapshot();
        foreach ([1, 2, 3] as $page) {
            $expected = array_slice($ids, ($page - 1) * 20, 20);
            $this->actingAs($this->admin)->get('/admin/'.$section.'?page='.$page.'&per_page=99999')->assertOk()->assertInertia(fn (Assert $p) => $p->has($section, count($expected))->where($section, fn ($data) => collect($data)->pluck('id')->all() === $expected)->where('pagination.current_page', $page)->where('pagination.per_page', 20)->where('pagination.total', 45)->where('pagination.last_page', 3)->missing('pagination.data'));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_course_filters_combine_title_stage_publication_coach_and_resource_id_without_expanding_other_sections(): void
    {
        $target = Course::factory()->create(['title' => 'مسیر انتخابی نرم‌افزار۱۱۲', 'stage' => 2, 'is_published' => false, 'coach_id' => $this->coach->id]);
        Course::factory()->create(['title' => 'مسیر انتخابی دیگر۱۱۲', 'stage' => 1, 'is_published' => true]);
        Organization::factory()->create();
        $this->actingAs($this->admin)->get('/admin/courses?'.http_build_query(['q' => '  انتخابی  ', 'stage' => 2, 'publication' => 'draft', 'assignment' => 'assigned', 'coach_id' => $this->coach->id, 'id' => $target->id]))->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $target->id)->has('organizations', 0)->where('pagination.total', 1)->where('filters.q', 'انتخابی'));
    }

    public function test_organization_filters_combine_name_type_status_and_id_and_keep_member_counts(): void
    {
        $organization = Organization::factory()->create(['name' => 'دانشگاه منتخب نرم‌افزار۱۱۲', 'type' => 'university', 'status' => 'suspended']);
        $member = $this->user('student');
        $organization->members()->attach($member->id, ['kind' => 'member']);
        Organization::factory()->create(['name' => 'شرکت دیگر۱۱۲', 'type' => 'company', 'status' => 'active']);
        Course::factory()->create();
        $this->actingAs($this->admin)->get('/admin/organizations?'.http_build_query(['q' => 'منتخب', 'type' => 'university', 'status' => 'suspended', 'id' => $organization->id]))->assertOk()->assertInertia(fn (Assert $p) => $p->has('organizations', 1)->where('organizations.0.id', $organization->id)->where('organizations.0.members_count', 1)->has('courses', 0)->has('coaches', 0)->where('pagination.total', 1));
    }

    #[DataProvider('sections')]
    public function test_search_treats_percent_underscore_and_escape_characters_as_literal_text(string $section): void
    {
        $model = $section === 'courses' ? Course::class : Organization::class;
        $field = $section === 'courses' ? 'title' : 'name';
        $target = $model::factory()->create([$field => 'نشان 50%_! نرم‌افزار۱۱۲']);
        $model::factory()->create([$field => 'نشان 50abcX! نرم‌افزار۱۱۲']);
        $this->actingAs($this->admin)->get('/admin/'.$section.'?'.http_build_query(['q' => '50%_!']))->assertOk()->assertInertia(fn (Assert $p) => $p->has($section, 1)->where($section.'.0.id', $target->id)->where('filters.q', '50%_!'));
    }

    #[DataProvider('sections')]
    public function test_search_matches_case_insensitive_latin_text_and_escaped_quotes_without_sql_injection(string $section): void
    {
        $model = $section === 'courses' ? Course::class : Organization::class;
        $field = $section === 'courses' ? 'title' : 'name';
        $target = $model::factory()->create([$field => "Software ALPHA O'Neil112"]);
        $this->actingAs($this->admin)->get('/admin/'.$section.'?'.http_build_query(['q' => "alpha o'neil"]))->assertOk()->assertInertia(fn (Assert $p) => $p->has($section, 1)->where($section.'.0.id', $target->id));
        $this->get('/admin/'.$section.'?'.http_build_query(['q' => "%' OR 1=1 --"]))->assertOk()->assertInertia(fn (Assert $p) => $p->has($section, 0)->where('pagination.total', 0));
    }

    public function test_course_assignment_filters_distinguish_current_active_coaches_and_unavailable_historical_choices(): void
    {
        $unassigned = Course::factory()->create(['coach_id' => null]);
        $active = Course::factory()->create(['coach_id' => $this->coach->id]);
        $inactive = $this->user('coach');
        $inactive->forceFill(['is_active' => false])->save();
        $inactiveCourse = Course::factory()->create(['coach_id' => $inactive->id]);
        $lost = $this->user('student');
        $lostCourse = Course::factory()->create(['coach_id' => $lost->id]);
        $this->actingAs($this->admin)->get('/admin/courses?assignment=unassigned')->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $unassigned->id));
        $this->get('/admin/courses?assignment=assigned')->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 3));
        $this->get('/admin/courses?assignment=unavailable')->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 2)->where('courses', fn ($rows) => collect($rows)->pluck('id')->all() === [$lostCourse->id, $inactiveCourse->id]));
        $this->get('/admin/courses?coach_id='.$inactive->id)->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 1)->where('courses.0.id', $inactiveCourse->id));
        $this->assertSame($active->coach_id, $this->coach->id);
    }

    #[DataProvider('sections')]
    public function test_persian_and_arabic_digits_are_normalized_for_resource_identifiers_and_pages(string $section): void
    {
        $model = $section === 'courses' ? Course::class : Organization::class;
        $row = $model::factory()->create();
        $number = strtr((string) $row->id, array_combine(str_split('0123456789'), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
        $this->actingAs($this->admin)->get('/admin/'.$section.'?'.http_build_query(['id' => $number, 'page' => '١']))->assertOk()->assertInertia(fn (Assert $p) => $p->has($section, 1)->where($section.'.0.id', $row->id)->where('pagination.current_page', 1)->where('filters.id', (string) $row->id));
    }

    public function test_pagination_links_keep_current_filters_while_out_of_range_pages_remain_empty(): void
    {
        Course::factory()->count(23)->create(['title' => 'قابل یافتن۱۱۲', 'stage' => 3, 'is_published' => true]);
        $this->actingAs($this->admin)->get('/admin/courses?'.http_build_query(['q' => 'یافتن', 'stage' => 3, 'publication' => 'published']))->assertOk()->assertInertia(fn (Assert $p) => $p->where('pagination.next_page_url', fn ($url) => str_contains($url, 'page=2') && str_contains(urldecode($url), 'q=یافتن') && str_contains($url, 'stage=3') && str_contains($url, 'publication=published')));
        $this->get('/admin/courses?page=9999')->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 0)->where('pagination.current_page', 9999)->where('pagination.total', 23));
    }

    public static function invalidFilters(): array
    {
        return [
            ['courses', ['page' => 0]], ['organizations', ['page' => 1000001]], ['courses', ['id' => -1]], ['organizations', ['id' => 'not-id']], ['courses', ['coach_id' => ['invalid']]], ['courses', ['stage' => 4]], ['courses', ['publication' => 'unknown']], ['courses', ['assignment' => 'unknown']], ['organizations', ['type' => 'other']], ['organizations', ['status' => 'unknown']], ['courses', ['q' => str_repeat('x', 151)]], ['organizations', ['q' => "name\0hidden"]],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_fail_before_returning_directory_data(string $section, array $query): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->admin)->getJson('/admin/'.$section.'?'.http_build_query($query))->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public static function staleReaders(): array
    {
        $cases = [];
        foreach (['courses', 'organizations'] as $section) {
            foreach (['activity', 'role', 'verified'] as $change) {
                $cases[$section.'_'.$change] = [$section, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('staleReaders')]
    public function test_private_lists_recheck_current_admin_after_the_initial_request_context(string $section, string $change): void
    {
        $actor = $this->admin;
        $actor->load('roles');
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),'role' => $actor->roles()->sync(Role::where('key', 'student')->pluck('id'))
        };
        $request = Request::create('/admin/'.$section);
        $request->setUserResolver(fn () => $actor);
        $before = $this->snapshot();
        try {
            app(PanelController::class)->admin($request, $section);
            $this->fail('Directory materialization requires current active verified full Admin.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertSame($before, $this->snapshot());
        }
    }

    public static function otherRoles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('otherRoles')]
    public function test_other_roles_cannot_read_either_private_directory(string $role): void
    {
        $actor = $this->user($role);
        $before = $this->snapshot();
        $this->actingAs($actor)->get('/admin/courses')->assertForbidden();
        $this->get('/admin/organizations')->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }
}
