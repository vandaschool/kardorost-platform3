<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationLicense;
use App\Models\OrganizationManagementChange;
use App\Models\OrganizationManagementState;
use App\Models\Role;
use App\Models\User;
use App\Services\CohortCapacity;
use App\Services\CohortManagement;
use App\Services\OrganizationEnrollment;
use App\Services\OrganizationManagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrganizationManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $student;

    private Organization $organization;

    private OrganizationLicense $license;

    private Cohort $cohort;

    private OrganizationManagement $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->manager = $this->user('org_admin');
        $this->student = $this->user('student');
        $this->organization = Organization::factory()->create(['name' => 'Original software-only organization106'])->fresh();
        $this->organization->members()->attach($this->manager->id, ['kind' => 'manager']);
        $this->organization->members()->attach($this->student->id, ['kind' => 'member']);
        $this->cohort = Cohort::factory()->create(['capacity' => 4])->fresh();
        $this->license = OrganizationLicense::factory()->create(['organization_id' => $this->organization->id, 'cohort_id' => $this->cohort->id, 'created_by' => $this->admin->id, 'seat_limit' => 3]);
        app(OrganizationEnrollment::class)->enroll($this->manager, $this->organization, $this->license, 1, [$this->student->id]);
        $this->service = app(OrganizationManagement::class);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function fields(array $changes = []): array
    {
        return [...$this->organization->fresh()->only('name', 'type', 'status'), ...$changes];
    }

    private function edit(array $changes, ?string $reason = null, bool $resumeReviewed = false): void
    {
        $fresh = $this->organization->fresh();
        $revision = (int) OrganizationManagementState::where('organization_id', $fresh->id)->value('revision');
        $this->service->update($this->admin, $fresh, $revision, $this->service->fingerprint($fresh), $this->fields($changes), true, $reason, $resumeReviewed);
    }

    private function snapshot(): array
    {
        $tables = ['organizations', 'organization_management_states', 'organization_management_changes', 'organization_licenses', 'organization_seats', 'organization_invoices', 'organization_payment_allocations', 'organization_user', 'cohorts', 'cohort_management_states', 'cohort_management_changes', 'enrollments', 'installments', 'payments', 'payment_allocations', 'lesson_progress', 'assessment_attempts', 'consultation_grants', 'notifications', 'audit_events'];

        return collect($tables)->mapWithKeys(function ($table) {
            $q = DB::table($table);
            if ($table === 'organization_user') {
                $q->orderBy('organization_id')->orderBy('user_id');
            } else {
                $q->orderBy('id');
            }

            return [$table => $q->get()->map(fn ($r) => (array) $r)->all()];
        })->all();
    }

    private function invalid(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Invalid organization transition must fail.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_staff_get_and_manager_get_do_not_create_management_state_or_history(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get('/admin/organizations/'.$this->organization->id.'/edit')->assertOk()->assertInertia(fn (Assert $p) => $p->component('OrganizationEditor')->where('revision', 0)->where('fingerprint', $this->service->fingerprint($this->organization))->where('history', null)->where('commitments.0.unused_seats', 2));
        $this->actingAs($this->manager)->get('/organization')->assertOk()->assertInertia(fn (Assert $p) => $p->where('organization.id', $this->organization->id)->has('members', 2)->has('inactiveOrganizations', 0));
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('organization_management_states', 0);
    }

    public function test_reviewed_name_type_edit_keeps_frozen_invoice_memberships_roles_and_enrollment_sources(): void
    {
        $invoice = OrganizationInvoice::factory()->create(['organization_id' => $this->organization->id, 'created_by' => $this->admin->id, 'organization_name' => $this->organization->name]);
        $preserved = $this->snapshot();
        $name = 'Software-only <img src=x onerror="window.orgXss=1">';
        $this->edit(['name' => $name, 'type' => 'university', 'manager_id' => 999, 'organization_id' => 999]);
        $this->assertSame($name, $this->organization->fresh()->name);
        $this->assertSame('university', $this->organization->fresh()->type);
        $this->assertSame('Original software-only organization106', $invoice->fresh()->organization_name);
        foreach (['organization_user', 'enrollments', 'organization_seats', 'organization_licenses', 'organization_invoices', 'payments', 'notifications'] as $t) {
            $this->assertSame($preserved[$t], $this->snapshot()[$t]);
        }
        $change = OrganizationManagementChange::sole();
        $first = $change->getAttributes();
        $this->assertSame($name, $change->after_definition['name']);
        $this->assertStringNotContainsString($name, $change->getRawOriginal('after_definition'));
        $this->assertStringNotContainsString($name, json_encode(DB::table('audit_events')->where('action', 'organization.management_updated')->get()));
        $this->actingAs($this->manager)->get('/organization')->assertOk()->assertInertia(fn (Assert $p) => $p->where('organization.name', $name));
        $this->edit(['name' => 'Next software-only organization106']);
        $this->assertSame($first, $change->fresh()->getAttributes());
    }

    public function test_suspension_requires_private_reason_keeps_learning_and_billing_and_pauses_manager_members(): void
    {
        $this->invalid(fn () => $this->edit(['status' => 'suspended']));
        $before = $this->snapshot();
        $reason = 'Private software-only suspension106';
        $this->edit(['status' => 'suspended'], $reason);
        $change = OrganizationManagementChange::sole();
        $this->assertSame($reason, $change->reason);
        $this->assertStringNotContainsString($reason, $change->getRawOriginal('reason'));
        $this->assertStringNotContainsString($reason, json_encode(DB::table('audit_events')->where('action', 'organization.management_updated')->get()));
        foreach (['organization_user', 'enrollments', 'organization_seats', 'organization_licenses', 'organization_invoices', 'payments', 'installments', 'notifications'] as $t) {
            $this->assertSame($before[$t], $this->snapshot()[$t]);
        }
        $this->actingAs($this->manager)->get('/organization')->assertOk()->assertInertia(fn (Assert $p) => $p->where('organization', null)->has('members', 0)->where('inactiveOrganizations.0.id', $this->organization->id)->missing('inactiveOrganizations.0.reason'));
        $this->get('/organization/members/'.$this->student->id)->assertForbidden();
        $enrollment = Enrollment::where('user_id', $this->student->id)->sole();
        $this->actingAs($this->student)->get('/learning/'.$enrollment->id)->assertOk();
        $this->assertSame(0, app(CohortCapacity::class)->reserved($this->cohort));
        $this->assertSame(1, app(CohortCapacity::class)->occupied($this->cohort));
        $member = $this->user('student');
        $this->organization->members()->attach($member->id, ['kind' => 'member']);
        $beforeRejectedEnrollment = $this->snapshot();
        try {
            app(OrganizationEnrollment::class)->enroll($this->manager, $this->organization->fresh(), $this->license->fresh(), 1, [$member->id]);
            $this->fail('Suspended organization manager cannot enroll another member.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame($beforeRejectedEnrollment, $this->snapshot());
    }

    public function test_reactivation_requires_separate_review_and_room_for_unused_valid_license_seats(): void
    {
        $this->edit(['status' => 'suspended'], 'Private suspension before capacity test106');
        $this->invalid(fn () => $this->edit(['status' => 'active']));
        $cohort = $this->cohort->fresh();
        $c = app(CohortManagement::class);
        $core = array_intersect_key($c->source($cohort), array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
        $c->update($this->admin, $cohort, 0, $c->fingerprint($cohort), [...$core, 'capacity' => 1], true);
        $this->invalid(fn () => $this->edit(['status' => 'active'], null, true));
        $this->assertSame('suspended', $this->organization->fresh()->status);
        $this->actingAs($this->admin)->get('/admin/organizations/'.$this->organization->id.'/edit')->assertOk()->assertInertia(fn (Assert $p) => $p->where('commitments.0.unused_seats', 2)->where('commitments.0.available', 0)->where('commitments.0.fits', false));
        $cohort = $this->cohort->fresh();
        $c->update($this->admin, $cohort, 1, $c->fingerprint($cohort), [...$core, 'capacity' => 3], true);
        $preserved = $this->snapshot();
        $first = OrganizationManagementChange::sole()->getAttributes();
        $this->edit(['status' => 'active'], null, true);
        $this->assertSame('active', $this->organization->fresh()->status);
        $this->assertSame(2, app(CohortCapacity::class)->reserved($this->cohort));
        $this->assertSame(0, app(CohortCapacity::class)->available($this->cohort->fresh()));
        $this->assertSame($first, OrganizationManagementChange::where('number', 1)->sole()->getAttributes());
        foreach (['organization_user', 'organization_seats', 'organization_licenses', 'enrollments', 'payments', 'organization_invoices'] as $t) {
            $this->assertSame($preserved[$t], $this->snapshot()[$t]);
        }
        $this->actingAs($this->manager)->get('/organization')->assertOk()->assertInertia(fn (Assert $p) => $p->where('organization.id', $this->organization->id)->has('members', 2));
    }

    public function test_expired_and_disabled_licenses_are_not_reactivated_or_extended_by_status_change(): void
    {
        $this->license->update(['expires_on' => now()->subDay()->toDateString()]);
        OrganizationLicense::factory()->create(['organization_id' => $this->organization->id, 'cohort_id' => Cohort::factory()->create()->id, 'created_by' => $this->admin->id, 'active' => false, 'seat_limit' => 9]);
        $this->edit(['status' => 'suspended'], 'Private suspension with no valid unused license106');
        $before = $this->snapshot();
        $this->edit(['status' => 'active'], null, true);
        $this->assertSame($before['organization_licenses'], $this->snapshot()['organization_licenses']);
        $this->assertSame([], $this->service->commitments($this->organization->fresh()));
        $this->assertSame(0, app(CohortCapacity::class)->reserved($this->cohort));
    }

    public function test_review_revision_fingerprint_and_unchanged_form_are_required_before_mutation(): void
    {
        $hash = $this->service->fingerprint($this->organization);
        $fields = $this->fields(['name' => 'Reviewed next name106']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->organization, 0, $hash, $fields, false));
        $this->invalid(fn () => $this->service->update($this->admin, $this->organization, 1, $hash, $fields, true));
        $this->invalid(fn () => $this->service->update($this->admin, $this->organization, 0, str_repeat('0', 64), $fields, true));
        $this->invalid(fn () => $this->edit([]));
        $this->organization->update(['name' => 'Actual changed source without new management revision']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->organization, 0, $hash, $fields, true));
        $this->edit(['type' => 'university']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->organization, 0, $this->service->fingerprint($this->organization->fresh()), $fields, true));
    }

    public function test_http_update_validates_review_and_drops_manager_or_membership_replacement_fields(): void
    {
        $payload = ['revision' => 0, 'fingerprint' => $this->service->fingerprint($this->organization), 'definition' => $this->fields(['name' => 'HTTP-only software organization106', 'manager_id' => 999]), 'reviewed' => false];
        $before = $this->snapshot();
        $this->actingAs($this->admin)->patch('/admin/organizations/'.$this->organization->id, $payload)->assertSessionHasErrors('reviewed');
        $this->assertSame($before, $this->snapshot());
        $this->patch('/admin/organizations/'.$this->organization->id, [...$payload, 'reviewed' => true])->assertSessionHasNoErrors();
        $this->assertSame('HTTP-only software organization106', $this->organization->fresh()->name);
        $this->assertSame($before['organization_user'], $this->snapshot()['organization_user']);
        $other = Organization::factory()->create();
        $this->patch('/admin/organizations/'.$other->id, [...$payload, 'reviewed' => true])->assertSessionHasErrors('organization');
    }

    public static function invalidFields(): array
    {
        return [[['name' => 'ab']], [['name' => str_repeat('a', 151)]], [['name' => "Name\nnext"]], [['name' => '   ']], [['type' => 'unknown']], [['status' => 'unknown']], [['status' => false]]];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_never_change_memberships_financial_source_or_history(array $fields): void
    {
        $this->invalid(fn () => $this->edit($fields));
    }

    public function test_history_is_private_source_bound_and_supports_short_legacy_names_without_overwriting(): void
    {
        $this->organization->update(['name' => 'A']);
        $this->edit(['name' => 'Legacy-compatible next name106']);
        $this->actingAs($this->admin)->get('/admin/organizations/'.$this->organization->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history.before.name', 'A')->where('historyInvalid', false)->missing('changes.data.0.before_definition'));
        $other = Organization::factory()->create();
        $this->get('/admin/organizations/'.$other->id.'/edit?change=1')->assertNotFound();
        $root = OrganizationManagementState::sole();
        $change = OrganizationManagementChange::sole();
        $definition = $change->after_definition;
        $definition['organization_id']++;
        $change->update(['after_definition' => $definition, 'after_hash' => hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))]);
        $this->assertNull($this->service->history($root, $change->fresh()));
        DB::table('organization_management_changes')->update(['before_definition' => 'corrupt-encryption']);
        $this->get('/admin/organizations/'.$this->organization->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history', null)->where('historyInvalid', true));
        $before = $this->snapshot();
        try {
            $migration = require database_path('migrations/2026_11_30_102506_create_organization_management_tables.php');
            $migration->down();
            $this->fail('Organization history must block rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('must be preserved', $e->getMessage());
        }$this->assertSame($before, $this->snapshot());
    }

    public function test_inactive_manager_notice_does_not_expose_other_organizations_or_private_reason(): void
    {
        $other = Organization::factory()->create(['name' => 'Other unowned private organization106', 'status' => 'suspended']);
        $this->edit(['status' => 'suspended'], 'Private reason never sent to organization manager106');
        $this->actingAs($this->manager)->get('/organization')->assertOk()->assertInertia(fn (Assert $p) => $p->has('inactiveOrganizations', 1)->where('inactiveOrganizations.0.name', $this->organization->name)->missing('inactiveOrganizations.0.reason'))->assertDontSee($other->name)->assertDontSee('Private reason never sent');
    }

    public static function roles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('roles')]
    public function test_other_panels_including_own_organization_manager_cannot_edit_or_read_staff_history(string $role): void
    {
        $this->edit(['status' => 'suspended'], 'Private admin-only reason106');
        $before = $this->snapshot();
        $actor = $role === 'org_admin' ? $this->manager : $this->user($role);
        $this->actingAs($actor)->get('/admin/organizations/'.$this->organization->id.'/edit?change=1')->assertForbidden();
        $this->patch('/admin/organizations/'.$this->organization->id, ['revision' => 1, 'reviewed' => true])->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public static function accessChanges(): array
    {
        return [['activity'], ['role']];
    }

    #[DataProvider('accessChanges')]
    public function test_preloaded_admin_does_not_authorize_name_or_status_changes_after_access_loss(string $change): void
    {
        if ($change === 'activity') {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
        } else {
            $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        }$before = $this->snapshot();
        try {
            $this->edit(['name' => 'Forbidden next name106']);
            $this->fail('Current active admin required.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
    }
}
