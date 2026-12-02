<?php

namespace Tests\Feature;

use App\Http\Controllers\OrganizationController;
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

class OrganizationMemberDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->manager = $this->user('org_admin', ['name' => 'مدیر صرفاً آزمایشی۱۱۶']);
        $this->organization = Organization::factory()->create();
        $this->organization->members()->attach($this->manager->id, ['kind' => 'manager']);
    }

    private function user(string $role = 'student', array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function member(array $attributes = [], ?Organization $org = null): User
    {
        $user = $this->user('student', $attributes);
        ($org ?? $this->organization)->members()->attach($user->id, ['kind' => 'member']);

        return $user;
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_invitations', 'organization_invitation_imports', 'audit_events', 'organization_management_states', 'organization_management_changes', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function test_primary_members_are_limited_to_twenty_stable_ids_without_expanding_the_selected_organization(): void
    {
        for ($index = 0; $index < 45; $index++) {
            $this->member();
        }
        $this->member([], Organization::factory()->create());
        $ids = $this->organization->members()->orderByDesc('users.id')->pluck('users.id')->all();
        $keys = $this->organization->members()->get()->mapWithKeys(fn ($user) => [$user->id => $user->pivot->membership_key])->all();
        $before = $this->snapshot();
        foreach ([1, 2, 3] as $page) {
            $expected = array_slice($ids, ($page - 1) * 20, 20);
            $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->get('/organization?page='.$page.'&per_page=9999')->assertOk()->assertInertia(fn (Assert $p) => $p->where('organization.id', $this->organization->id)->has('members', count($expected))->where('members', fn ($data) => collect($data)->pluck('id')->all() === $expected && collect($data)->every(fn ($row) => $row['pivot']['membership_key'] === $keys[$row['id']]))->where('memberCount', 46)->where('pagination.total', 46)->where('pagination.per_page', 20)->where('pagination.current_page', $page)->missing('pagination.data')->missing('members.0.password')->missing('members.0.email'));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_literal_names_full_local_mobile_and_persian_arabic_partial_numbers_stay_in_the_selected_scope(): void
    {
        $target = $this->member(['name' => "نشان 50%_! O'Reilly all", 'phone' => '989121234567']);
        $this->member(['name' => 'نام غیرمرتبط۱۱۶', 'phone' => '989131111111']);
        $this->member(['name' => $target->name, 'phone' => '989141234567'], Organization::factory()->create());
        foreach (['50%_!', "o'reilly", 'all', '09121234567', '۰۹۱۲۱۲۳۴۵۶۷', '٠٩١٢١٢٣٤٥٦٧', '۵۶۷'] as $q) {
            $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->get('/organization?'.http_build_query(['q' => $q]))->assertInertia(fn (Assert $p) => $p->has('members', 1)->where('members.0.id', $target->id)->where('pagination.total', 1)->where('memberCount', 3)->where('filters.q', $q));
        }
        $this->get('/organization?'.http_build_query(['q' => "' OR 1=1 --"]))->assertInertia(fn (Assert $p) => $p->has('members', 0)->where('pagination.total', 0)->where('memberCount', 3));
    }

    public function test_member_id_kind_and_account_activity_filters_keep_generation_keys_and_total_counts(): void
    {
        $target = $this->member(['is_active' => true]);
        $inactive = $this->member(['is_active' => false]);
        $key = $this->organization->members()->where('users.id', $target->id)->sole()->pivot->membership_key;
        $id = strtr((string) $target->id, array_combine(str_split('0123456789'), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
        $before = $this->snapshot();
        $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->get('/organization?'.http_build_query(['id' => $id, 'page' => '١', 'kind' => 'member', 'activity' => 'active']))->assertInertia(fn (Assert $p) => $p->has('members', 1)->where('members.0.id', $target->id)->where('members.0.pivot.membership_key', $key)->where('filters.id', (string) $target->id)->where('pagination.current_page', 1)->where('memberCount', 3));
        $this->get('/organization?kind=member&activity=inactive')->assertInertia(fn (Assert $p) => $p->has('members', 1)->where('members.0.id', $inactive->id)->where('memberCount', 3));
        $this->get('/organization?kind=manager')->assertInertia(fn (Assert $p) => $p->has('members', 1)->where('members.0.id', $this->manager->id));
        $this->get('/organization?kind=manager&activity=inactive')->assertInertia(fn (Assert $p) => $p->has('members', 0)->where('pagination.total', 0)->where('memberCount', 3));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_filter_links_keep_literal_all_and_out_of_range_pages_return_no_members(): void
    {
        for ($index = 0; $index < 23; $index++) {
            $this->member(['name' => 'all member۱۱۶']);
        }
        $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->get('/organization?q=all&kind=member&activity=active')->assertInertia(fn (Assert $p) => $p->where('memberCount', 24)->where('pagination.total', 23)->where('pagination.next_page_url', fn ($url) => str_contains($url, 'q=all') && str_contains($url, 'kind=member') && str_contains($url, 'activity=active') && str_contains($url, 'page=2')));
        $this->get('/organization?q=all&kind=member&page=9999')->assertInertia(fn (Assert $p) => $p->has('members', 0)->where('pagination.total', 23)->where('pagination.current_page', 9999)->where('pagination.first_page_url', fn ($url) => str_contains($url, 'q=all') && str_contains($url, 'page=1')));
    }

    public function test_manager_without_an_active_selected_organization_has_zero_members_and_no_sample_data(): void
    {
        $this->actingAs($this->user('org_admin'))->get('/organization')->assertInertia(fn (Assert $p) => $p->where('organization', null)->has('members', 0)->where('memberCount', 0)->where('pagination.total', 0));
    }

    public function test_forged_selection_cannot_show_an_unmanaged_organizations_members(): void
    {
        $other = Organization::factory()->create();
        $this->member([], $other);
        $before = $this->snapshot();
        $this->actingAs($this->manager)->withSession(['organization_id' => $other->id])->get('/organization')->assertInertia(fn (Assert $p) => $p->where('organization', null)->has('members', 0)->where('memberCount', 0)->where('pagination.total', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_switching_owned_organizations_returns_to_an_unfiltered_first_page_without_changing_domain_records(): void
    {
        $other = Organization::factory()->create();
        $other->members()->attach($this->manager->id, ['kind' => 'manager']);
        $target = $this->member([], $other);
        $before = $this->snapshot();
        $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->from('/organization?q=old&page=2')->post('/organization/switch', ['organization_id' => $other->id])->assertRedirect('/organization')->assertSessionHas('organization_id', $other->id);
        $this->get('/organization')->assertInertia(fn (Assert $p) => $p->where('organization.id', $other->id)->where('pagination.current_page', 1)->where('filters.q', '')->where('memberCount', 2)->has('members', 2)->where('members.0.id', $target->id));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_switch_cannot_select_an_unmanaged_organization_or_change_the_previous_selection(): void
    {
        $other = Organization::factory()->create();
        $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->post('/organization/switch', ['organization_id' => $other->id])->assertForbidden()->assertSessionHas('organization_id', $this->organization->id);
    }

    public static function invalidFilters(): array
    {
        return [['page', 0], ['page', 1000001], ['id', -1], ['id', 'other'], ['kind', 'unknown'], ['activity', 'unknown'], ['q', str_repeat('x', 151)], ['q', ['array']], ['q', "hidden\0text"]];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_do_not_return_private_member_data(string $field, mixed $value): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->getJson('/organization?'.http_build_query([$field => $value]))->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public static function staleAuthority(): array
    {
        $cases = [];
        foreach (['index', 'switch'] as $operation) {
            foreach (['activity', 'role', 'verified'] as $change) {
                $cases[] = [$operation, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('staleAuthority')]
    public function test_current_manager_authority_is_required_after_the_initial_request_context(string $operation, string $change): void
    {
        $actor = $this->manager;
        $actor->load('roles');
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
            'role' => $actor->roles()->sync(Role::where('key', 'student')->pluck('id')),
        };
        $request = Request::create('/organization'.($operation === 'switch' ? '/switch' : ''), $operation === 'switch' ? 'POST' : 'GET', ['organization_id' => $this->organization->id]);
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('organization_id', $this->organization->id);
        $request->setUserResolver(fn () => $actor);
        $before = $this->snapshot();
        try {
            $controller = app(OrganizationController::class);
            $operation === 'switch' ? $controller->switch($request) : $controller->index($request);
            $this->fail('Current active verified manager authority is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }
}
