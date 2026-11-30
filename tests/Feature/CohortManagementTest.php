<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\CohortManagementChange;
use App\Models\CohortManagementState;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\OrganizationLicense;
use App\Models\OrganizationSeat;
use App\Models\Role;
use App\Models\User;
use App\Services\CohortCapacity;
use App\Services\CohortManagement;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CohortManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    private Cohort $cohort;

    private CohortManagement $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->course = Course::factory()->create(['price' => 1000000])->fresh();
        $this->cohort = Cohort::factory()->create(['course_id' => $this->course->id])->fresh();
        $this->service = app(CohortManagement::class);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::where('key', $role)->value('id'));

        return $u;
    }

    private function fields(array $changes = []): array
    {
        return [...['title' => 'Software-only cohort105', 'format' => 'hybrid', 'capacity' => 20, 'starts_at' => null, 'registration_open' => true], ...$changes];
    }

    private function edit(array $fields): void
    {
        $fresh = $this->cohort->fresh();
        $source = $this->service->source($fresh);
        $core = array_intersect_key($source, array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
        $this->service->update($this->admin, $fresh, (int) CohortManagementState::where('cohort_id', $fresh->id)->value('revision'), $this->service->fingerprint($fresh), [...$core, ...$fields], true);
    }

    private function snapshot(): array
    {
        return collect(['courses', 'cohorts', 'cohort_installments', 'cohort_management_states', 'cohort_management_changes', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'audit_events'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
    }

    private function invalid(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Invalid/stale cohort operation must fail.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_existing_and_empty_course_gets_create_no_state_or_history(): void
    {
        $empty = Course::factory()->create();
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get('/admin/courses/'.$empty->id.'/cohorts')->assertOk()->assertInertia(fn (Assert $p) => $p->component('AdminCohorts')->has('cohorts.data', 0)->where('requestKey', fn ($key) => Str::isUuid($key)));
        $this->get('/admin/cohorts/'.$this->cohort->id.'/edit')->assertOk()->assertInertia(fn (Assert $p) => $p->component('CohortEditor')->where('revision', 0)->where('fingerprint', $this->service->fingerprint($this->cohort))->where('history', null));
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('cohort_management_states', 0);
    }

    public function test_reviewed_creation_is_idempotent_binds_actor_course_and_payload_and_keeps_financial_defaults_off(): void
    {
        $key = (string) Str::uuid();
        $fields = $this->fields(['installment_enabled' => true, 'manual_payment_enabled' => true, 'billing_revision' => 999, 'course_id' => 999]);
        $this->invalid(fn () => $this->service->create($this->admin, $this->course, $key, $fields, false));
        $created = $this->service->create($this->admin, $this->course, $key, $fields, true);
        $this->assertSame($this->course->id, $created->course_id);
        $this->assertFalse($created->installment_enabled);
        $this->assertFalse($created->manual_payment_enabled);
        $this->assertSame(0, $created->billing_revision);
        $before = $this->snapshot();
        $same = $this->service->create($this->admin, $this->course, strtoupper($key), $fields, true);
        $this->assertSame($created->id, $same->id);
        $this->assertSame($before, $this->snapshot());
        $this->invalid(fn () => $this->service->create($this->admin, $this->course, $key, $this->fields(['capacity' => 21]), true));
        $other = Course::factory()->create();
        $this->invalid(fn () => $this->service->create($this->admin, $other, $key, $fields, true));
        $otherAdmin = $this->user('admin');
        $this->invalid(fn () => $this->service->create($otherAdmin, $this->course, $key, $fields, true));
        $this->assertDatabaseCount('cohort_management_changes', 1);
        $root = CohortManagementState::sole();
        $change = CohortManagementChange::sole();
        $this->assertNull($change->before_definition);
        $this->assertSame('created', $change->action);
        $this->assertNotNull($this->service->history($root, $change));
        $this->cohort = $created;
        $this->edit(['title' => 'Edited after initial idempotent creation']);
        $before = $this->snapshot();
        $this->assertSame('Edited after initial idempotent creation', $this->service->create($this->admin, $this->course, $key, $fields, true)->title);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_plain_text_edit_preserves_parent_financial_flags_plans_and_immutable_encrypted_history(): void
    {
        $this->cohort->update(['installment_enabled' => true, 'manual_payment_enabled' => true]);
        $this->cohort->forceFill(['billing_revision' => 3])->save();
        $this->cohort->installmentPlan()->createMany([['sequence' => 1, 'amount' => 400000, 'due_date' => now()->toDateString()], ['sequence' => 2, 'amount' => 600000, 'due_date' => now()->addMonth()->toDateString()]]);
        $parts = DB::table('cohort_installments')->get()->map(fn ($r) => (array) $r)->all();
        $before = $this->service->source($this->cohort->fresh());
        $title = 'Software-only <img src=x onerror="window.cohortXss=1">';
        $this->edit(['title' => $title, 'format' => 'recorded', 'capacity' => 25, 'course_id' => 999, 'installment_enabled' => false, 'manual_payment_enabled' => false, 'billing_revision' => 999]);
        $fresh = $this->cohort->fresh();
        $this->assertSame($this->course->id, $fresh->course_id);
        $this->assertTrue($fresh->installment_enabled);
        $this->assertTrue($fresh->manual_payment_enabled);
        $this->assertSame(3, $fresh->billing_revision);
        $this->assertSame($parts, DB::table('cohort_installments')->get()->map(fn ($r) => (array) $r)->all());
        $change = CohortManagementChange::sole();
        $first = $change->getAttributes();
        $this->assertSame($before, $change->before_definition);
        $this->assertSame($this->service->source($fresh), $change->after_definition);
        $this->assertStringNotContainsString($title, $change->getRawOriginal('after_definition'));
        $this->assertStringNotContainsString($title, json_encode(DB::table('audit_events')->get()));
        $this->edit(['title' => 'Second software-only title105']);
        $this->assertSame($first, $change->fresh()->getAttributes());
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertSee('Second software-only title105')->assertDontSee('<img src=x', false);
    }

    public function test_review_revision_source_and_unchanged_forms_are_checked_without_history_mutation(): void
    {
        $hash = $this->service->fingerprint($this->cohort);
        $fields = $this->fields(['title' => 'New software-only title']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->cohort, 0, $hash, $fields, false));
        $this->invalid(fn () => $this->service->update($this->admin, $this->cohort, 1, $hash, $fields, true));
        $this->invalid(fn () => $this->service->update($this->admin, $this->cohort, 0, str_repeat('0', 64), $fields, true));
        $this->invalid(fn () => $this->edit([]));
        $this->cohort->update(['title' => 'Source changed outside management revision']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->cohort, 0, $hash, $fields, true));
        $this->edit(['capacity' => 21]);
        $this->invalid(fn () => $this->service->update($this->admin, $this->cohort, 0, $this->service->fingerprint($this->cohort->fresh()), $fields, true));
    }

    public function test_capacity_covers_active_enrollment_valid_hold_and_unused_license_without_double_counting_consumed_seat(): void
    {
        Enrollment::factory()->count(2)->create(['cohort_id' => $this->cohort->id]);
        $hold = app(EnrollmentService::class)->reserve($this->user('student'), $this->cohort);
        Enrollment::factory()->create(['cohort_id' => $this->cohort->id, 'status' => 'pending_payment', 'expires_at' => now()->subMinute()]);
        Enrollment::factory()->create(['cohort_id' => $this->cohort->id, 'status' => 'cancelled']);
        $license = OrganizationLicense::factory()->create(['cohort_id' => $this->cohort->id, 'seat_limit' => 3, 'created_by' => $this->admin->id]);
        $sponsored = Enrollment::factory()->create(['cohort_id' => $this->cohort->id, 'organization_license_id' => $license->id, 'payment_plan' => 'organization']);
        OrganizationSeat::create(['organization_license_id' => $license->id, 'enrollment_id' => $sponsored->id, 'user_id' => $sponsored->user_id, 'created_by' => $this->admin->id, 'member_name' => 'Software-only member105', 'member_phone' => '989121234500']);
        $capacity = app(CohortCapacity::class);
        $this->assertSame(4, $capacity->occupied($this->cohort));
        $this->assertSame(2, $capacity->reserved($this->cohort));
        $this->invalid(fn () => $this->edit(['capacity' => 5]));
        $contracts = DB::table('enrollments')->get()->map(fn ($r) => (array) $r)->all();
        $invoices = $hold->installments()->get()->map(fn ($r) => $r->getAttributes())->all();
        $this->edit(['capacity' => 6]);
        $this->assertSame(0, $capacity->available($this->cohort->fresh()));
        $this->assertSame($contracts, DB::table('enrollments')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($invoices, $hold->installments()->get()->map(fn ($r) => $r->getAttributes())->all());
    }

    public function test_closing_registration_keeps_existing_learning_and_frozen_debt(): void
    {
        $student = $this->user('student');
        $active = Enrollment::factory()->create(['cohort_id' => $this->cohort->id, 'user_id' => $student->id]);
        $hold = app(EnrollmentService::class)->reserve($this->user('student'), $this->cohort);
        $before = $hold->fresh()->getAttributes();
        $invoices = $hold->installments()->get()->map(fn ($r) => $r->getAttributes())->all();
        $this->edit(['registration_open' => false]);
        $this->actingAs($student)->get('/learning/'.$active->id)->assertOk();
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertDontSee($this->cohort->title);
        $this->invalid(fn () => app(EnrollmentService::class)->reserve($this->user('student'), $this->cohort));
        $this->assertSame($before, $hold->fresh()->getAttributes());
        $this->assertSame($invoices, $hold->installments()->get()->map(fn ($r) => $r->getAttributes())->all());
        $this->edit(['registration_open' => true]);
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertSee($this->cohort->title);
    }

    public function test_http_local_tehran_start_roundtrips_as_exact_utc_and_non_date_edits_preserve_seconds(): void
    {
        $key = (string) Str::uuid();
        $local = '2027-03-21T10:15:42';
        $utc = '2027-03-21T06:45:42+00:00';
        $this->actingAs($this->admin)->post('/admin/courses/'.$this->course->id.'/cohorts', ['request_key' => $key, 'definition' => $this->fields(['starts_at' => $local]), 'reviewed' => true])->assertSessionHasNoErrors();
        $created = Cohort::latest('id')->firstOrFail();
        $this->assertSame($utc, $this->service->source($created)['starts_at']);
        $this->get('/admin/cohorts/'.$created->id.'/edit')->assertOk()->assertInertia(fn (Assert $p) => $p->where('inputStartsAt', $local)->where('cohort.starts_at', $utc));
        $payload = ['revision' => 1, 'fingerprint' => $this->service->fingerprint($created), 'definition' => $this->fields(['title' => 'Title-only exact start preservation', 'starts_at' => $local]), 'reviewed' => true];
        $this->patch('/admin/cohorts/'.$created->id, $payload)->assertSessionHasNoErrors();
        $this->assertSame($utc, $this->service->source($created->fresh())['starts_at']);
        $before = $this->snapshot();
        $this->post('/admin/courses/'.$this->course->id.'/cohorts', ['request_key' => $key, 'definition' => $this->fields(['starts_at' => $local]), 'reviewed' => true])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->snapshot());
        $this->post('/admin/courses/'.$this->course->id.'/cohorts', ['request_key' => (string) Str::uuid(), 'definition' => $this->fields(['starts_at' => '2027-02-29T10:15:42']), 'reviewed' => true])->assertSessionHasErrors('definition.starts_at');
    }

    public function test_missing_date_field_is_not_interpreted_as_implicit_clear_of_existing_start(): void
    {
        $created = $this->service->create($this->admin, $this->course, (string) Str::uuid(), $this->fields(['starts_at' => '2027-03-21T06:45:42+00:00']), true);
        $fields = $this->fields(['title' => 'Incomplete source must not clear start105']);
        unset($fields['starts_at']);
        $before = $this->snapshot();
        $this->actingAs($this->admin)->patch('/admin/cohorts/'.$created->id, ['revision' => 1, 'fingerprint' => $this->service->fingerprint($created), 'definition' => $fields, 'reviewed' => true])->assertSessionHasErrors('definition.starts_at');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('2027-03-21T06:45:42+00:00', $this->service->source($created->fresh())['starts_at']);
        $this->post('/admin/courses/'.$this->course->id.'/cohorts', ['request_key' => (string) Str::uuid(), 'definition' => $fields, 'reviewed' => true])->assertSessionHasErrors('definition.starts_at');
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidFields(): array
    {
        return [[['title' => 'ab']], [['title' => str_repeat('a', 151)]], [['title' => "Title\0"]], [['format' => 'unknown']], [['capacity' => 0]], [['capacity' => 10001]], [['registration_open' => 'unknown']], [['starts_at' => 'not-a-date']], [['starts_at' => '2027-03-21T10:15:00']], [['starts_at' => '2027-03-21T10:15:00+03:30']], [['starts_at' => '1800-01-01T00:00:00+00:00']]];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_creation_never_adds_cohort_state_or_audit(array $changes): void
    {
        $this->invalid(fn () => $this->service->create($this->admin, $this->course, (string) Str::uuid(), $this->fields($changes), true));
    }

    public function test_private_history_is_selected_only_for_same_cohort_and_invalid_snapshots_stay_unreadable(): void
    {
        $this->edit(['title' => 'Private history source105', 'registration_open' => false]);
        $root = CohortManagementState::sole();
        $change = CohortManagementChange::sole();
        $this->actingAs($this->admin)->get('/admin/cohorts/'.$this->cohort->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history.after.title', 'Private history source105')->where('historyInvalid', false)->missing('changes.data.0.after_definition'));
        $other = Cohort::factory()->create();
        $this->get('/admin/cohorts/'.$other->id.'/edit?change=1')->assertNotFound();
        $definition = $change->after_definition;
        $definition['course_id']++;
        $change->update(['after_definition' => $definition, 'after_hash' => hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))]);
        $this->assertNull($this->service->history($root, $change->fresh()));
        DB::table('cohort_management_changes')->update(['after_definition' => 'corrupt-encryption']);
        $this->get('/admin/cohorts/'.$this->cohort->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history', null)->where('historyInvalid', true));
        $before = $this->snapshot();
        try {
            $migration = require database_path('migrations/2026_11_30_093555_create_cohort_management_tables.php');
            $migration->down();
            $this->fail('History must prevent rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('must be preserved', $e->getMessage());
        }$this->assertSame($before, $this->snapshot());
    }

    public static function roles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('roles')]
    public function test_other_panels_cannot_read_history_create_or_edit(string $role): void
    {
        $this->edit(['title' => 'Private history105']);
        $before = $this->snapshot();
        $this->actingAs($this->user($role))->get('/admin/courses/'.$this->course->id.'/cohorts')->assertForbidden();
        $this->get('/admin/cohorts/'.$this->cohort->id.'/edit?change=1')->assertForbidden();
        $this->post('/admin/courses/'.$this->course->id.'/cohorts', ['request_key' => (string) Str::uuid()])->assertForbidden();
        $this->patch('/admin/cohorts/'.$this->cohort->id, ['revision' => 1])->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public static function accessChanges(): array
    {
        return [['activity'], ['role']];
    }

    #[DataProvider('accessChanges')]
    public function test_preloaded_admin_cannot_create_or_edit_after_current_access_changes(string $change): void
    {
        if ($change === 'activity') {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
        } else {
            $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        }
        $before = $this->snapshot();
        foreach (['create', 'update'] as $action) {
            try {
                if ($action === 'create') {
                    $this->service->create($this->admin, $this->course, (string) Str::uuid(), $this->fields(), true);
                } else {
                    $this->edit(['title' => 'Forbidden edit']);
                }$this->fail('Current active admin required.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }$this->assertSame($before, $this->snapshot());
    }
}
