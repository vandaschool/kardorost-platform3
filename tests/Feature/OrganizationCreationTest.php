<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationCreationRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\OrganizationCreation;
use App\Services\OrganizationManagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrganizationCreationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private string $key;

    private OrganizationCreation $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->manager = $this->user('student');
        $this->key = (string) Str::uuid();
        $this->service = app(OrganizationCreation::class);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::where('key', $role)->value('id'));

        return $u;
    }

    private function fields(array $changes = []): array
    {
        return [...['name' => 'Software-only organization creation107', 'type' => 'university', 'phone' => $this->manager->phone], ...$changes];
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_creation_requests', 'organization_management_states', 'organization_management_changes', 'audit_events', 'organization_invitations', 'organization_licenses', 'organization_seats', 'organization_invoices', 'enrollments', 'payments', 'installments', 'notifications'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $result[$t] = $rows;
        }

        return $result;
    }

    private function invalid(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Invalid creation must refuse without writes.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_first_creation_binds_current_verified_manager_and_exact_retries_do_not_duplicate_any_row(): void
    {
        $org = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $this->assertSame('active', $org->status);
        $this->assertSame('university', $org->type);
        $this->assertSame('manager', $org->members()->sole()->pivot->kind);
        $this->assertSame($this->manager->id, $org->members()->sole()->id);
        $this->assertTrue($this->manager->fresh()->hasRole('student'));
        $this->assertTrue($this->manager->fresh()->hasRole('org_admin'));
        $this->assertSame(2, $this->manager->fresh()->access_revision);
        $request = OrganizationCreationRequest::sole();
        $this->assertSame($this->manager->id, $request->manager_id);
        $this->assertSame($this->admin->id, $request->actor_id);
        $this->assertStringNotContainsString($this->key, json_encode($request->getAttributes()));
        $this->assertSame(64, strlen($request->request_hash));
        $before = $this->snapshot();
        $again = $this->service->create($this->admin, strtoupper($this->key), $this->fields(), true);
        $this->assertSame($org->id, $again->id);
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('organization_creation_requests', 1);
        $this->assertDatabaseCount('audit_events', 1);
        Http::assertNothingSent();
    }

    public function test_replay_uses_canonical_trimmed_name_and_normalized_persian_mobile(): void
    {
        $this->manager->update(['phone' => '989121234567']);
        $fields = $this->fields(['name' => '  Software-only organization creation107  ', 'phone' => '+98 912 123 4567']);
        $org = $this->service->create($this->admin, $this->key, $fields, true);
        $before = $this->snapshot();
        $again = $this->service->create($this->admin, $this->key, $this->fields(['phone' => '۰۹۱۲۱۲۳۴۵۶۷']), true);
        $this->assertSame($org->id, $again->id);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('Software-only organization creation107', $org->name);
    }

    public function test_a_different_payload_cannot_reuse_a_consumed_key(): void
    {
        $this->service->create($this->admin, $this->key, $this->fields(), true);
        foreach ([['name' => 'Changed creation name107'], ['type' => 'company'], ['phone' => $this->admin->phone]] as $changes) {
            $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields($changes), true));
        }
    }

    public function test_distinct_requests_and_distinct_admin_namespaces_are_deliberately_separate(): void
    {
        $one = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $two = $this->service->create($this->admin, (string) Str::uuid(), $this->fields(), true);
        $other = $this->user('admin');
        $three = $this->service->create($other, $this->key, $this->fields(), true);
        $this->assertCount(3, array_unique([$one->id, $two->id, $three->id]));
        $this->assertDatabaseCount('organization_creation_requests', 3);
        $this->assertSame(2, $this->manager->fresh()->access_revision);
    }

    public function test_existing_organization_manager_role_is_not_duplicated_or_access_revision_bumped(): void
    {
        $this->manager->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        $before = $this->manager->fresh()->access_revision;
        $this->service->create($this->admin, $this->key, $this->fields(), true);
        $this->assertSame($before, $this->manager->fresh()->access_revision);
        $this->assertSame(2, $this->manager->roles()->count());
    }

    public function test_replay_after_organization_edits_does_not_reopen_or_overwrite_the_current_source(): void
    {
        $org = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $s = app(OrganizationManagement::class);
        $s->update($this->admin, $org, 0, $s->fingerprint($org), ['name' => 'Changed actual display after creation107', 'type' => 'company', 'status' => 'suspended'], true, 'Private software-only pause107');
        $before = $this->snapshot();
        $again = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $this->assertSame($org->id, $again->id);
        $this->assertSame('suspended', $again->status);
        $this->assertSame('Changed actual display after creation107', $again->name);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_replay_does_not_regrant_revoked_manager_membership_or_role_even_after_manager_phone_changes(): void
    {
        $fields = $this->fields();
        $org = $this->service->create($this->admin, $this->key, $fields, true);
        $org->members()->detach($this->manager->id);
        $this->manager->roles()->sync(Role::where('key', 'student')->pluck('id'));
        $this->manager->update(['phone' => '989121231107', 'phone_verified_at' => null]);
        User::whereKey($this->manager->id)->update(['is_active' => false]);
        $before = $this->snapshot();
        $again = $this->service->create($this->admin, $this->key, $fields, true);
        $this->assertSame($org->id, $again->id);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse($this->manager->fresh()->hasRole('org_admin'));
        $this->assertSame(0, $org->members()->count());
    }

    public static function invalidFields(): array
    {
        return [[['name' => '  ']], [['name' => "bad\nname"]], [['name' => str_repeat('x', 151)]], [['type' => 'official']], [['phone' => 'invalid']], [['phone' => '989121239999']]];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_do_not_create_an_organization(array $changes): void
    {
        $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields($changes), true));
    }

    public function test_required_review_and_actual_request_argument_cannot_be_forged_by_extra_fields(): void
    {
        $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields(), false));
        $this->invalid(fn () => $this->service->create($this->admin, 'invalid', $this->fields(['request_key' => $this->key]), true));
    }

    public function test_http_requires_request_identity_and_explicit_review_and_ignores_client_manager_and_status(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->admin)->post('/admin/organizations', $this->fields())->assertSessionHasErrors(['request_key', 'reviewed']);
        $this->assertSame($before, $this->snapshot());
        $payload = [...$this->fields(), 'request_key' => $this->key, 'reviewed' => true, 'manager_id' => $this->admin->id, 'status' => 'suspended'];
        $this->post('/admin/organizations', $payload)->assertSessionHasNoErrors();
        $org = Organization::sole();
        $this->assertSame('active', $org->status);
        $this->assertSame($this->manager->id, $org->members()->sole()->id);
        $before = $this->snapshot();
        $this->post('/admin/organizations', $payload)->assertSessionHasNoErrors();
        $this->assertSame($before, $this->snapshot());
    }

    public static function accountCases(): array
    {
        return [['admin', 'activity'], ['admin', 'role'], ['manager', 'activity'], ['manager', 'phone'], ['manager', 'verified']];
    }

    #[DataProvider('accountCases')]
    public function test_current_account_state_refuses_a_new_creation(string $who, string $change): void
    {
        $fields = $this->fields();
        $account = $who === 'admin' ? $this->admin : $this->manager;
        $account->load('roles');
        match ($change) {
            'activity' => User::whereKey($account->id)->update(['is_active' => false]),'role' => $account->roles()->sync(Role::where('key', 'coach')->pluck('id')),'phone' => User::whereKey($account->id)->update(['phone' => '989121231108']),'verified' => User::whereKey($account->id)->update(['phone_verified_at' => null])
        };
        $before = $this->snapshot();
        try {
            $this->service->create($this->admin, $this->key, $fields, true);
            $this->fail('Current source must be rechecked.');
        } catch (ValidationException|HttpException $e) {
            if ($e instanceof HttpException) {
                $this->assertSame(403, $e->getStatusCode());
            }$this->assertSame($before, $this->snapshot());
        }
    }

    public function test_replay_also_requires_current_active_full_admin(): void
    {
        $this->service->create($this->admin, $this->key, $this->fields(), true);
        User::whereKey($this->admin->id)->update(['is_active' => false]);
        $before = $this->snapshot();
        try {
            $this->service->create($this->admin, $this->key, $this->fields(), true);
            $this->fail('Inactive creator cannot replay.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_ledger_and_original_organization_cannot_be_removed_by_rollback(): void
    {
        $this->service->create($this->admin,$this->key,$this->fields(),true);
        $migration = require database_path('migrations/2026_11_30_141405_create_organization_creation_requests_table.php');
        $before = $this->snapshot();
        try {
            $migration->down();
            $this->fail('Creation ledger must be retained.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('preserved',$e->getMessage());
            $this->assertSame($before,$this->snapshot());
        }
    }
}
