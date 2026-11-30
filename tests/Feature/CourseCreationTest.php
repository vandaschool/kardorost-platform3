<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCreationRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\CohortManagement;
use App\Services\CourseCatalogManagement;
use App\Services\CourseCreation;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CourseCreationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $key;

    private CourseCreation $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->key = (string) Str::uuid();
        $this->service = app(CourseCreation::class);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::where('key', $role)->value('id'));

        return $u;
    }

    private function fields(array $changes = []): array
    {
        return [...['title' => 'Software-only course creation108', 'description' => 'Software verification only. No real training, sale or funds.', 'stage' => 1, 'price' => 100000, 'capacity' => 5, 'format' => 'hybrid', 'is_published' => false], ...$changes];
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['courses', 'cohorts', 'course_creation_requests', 'course_catalog_states', 'course_catalog_changes', 'cohort_management_states', 'cohort_management_changes', 'audit_events', 'cohort_installments', 'installments', 'payments', 'payment_allocations', 'enrollments', 'organization_licenses', 'organization_seats', 'organization_invoices', 'notifications', 'lesson_progress', 'assessment_attempts', 'consultation_grants'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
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

    public function test_first_creation_is_one_private_course_one_nonfinancial_first_cohort_and_one_audit(): void
    {
        $course = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $cohort = $course->cohorts()->sole();
        $ledger = CourseCreationRequest::sole();
        $this->assertSame(1000000, $course->price);
        $this->assertFalse($course->is_published);
        $this->assertNull($course->coach_id);
        $this->assertTrue($cohort->registration_open);
        $this->assertSame(5, $cohort->capacity);
        $this->assertSame('hybrid', $cohort->format);
        $this->assertNull($cohort->starts_at);
        $this->assertFalse($cohort->installment_enabled);
        $this->assertFalse($cohort->manual_payment_enabled);
        $this->assertSame(0, $cohort->billing_revision);
        $this->assertSame($course->id, $ledger->course_id);
        $this->assertSame($cohort->id, $ledger->initial_cohort_id);
        $this->assertSame($this->admin->id, $ledger->actor_id);
        $this->assertStringNotContainsString($this->key, json_encode($ledger->getAttributes()));
        foreach (['courses', 'cohorts', 'course_creation_requests', 'audit_events'] as $t) {
            $this->assertDatabaseCount($t, 1);
        }foreach (['enrollments', 'payments', 'installments', 'course_catalog_states', 'cohort_management_states'] as $t) {
            $this->assertDatabaseCount($t, 0);
        }
        $before = $this->snapshot();
        $this->get('/catalog/'.$course->slug)->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_exact_retry_and_canonical_numeric_and_whitespace_forms_return_the_same_objects_without_any_write(): void
    {
        $fields = $this->fields(['title' => '  Software-only course creation108  ', 'description' => ' Software verification only. No real training, sale or funds. ', 'stage' => '1', 'price' => '100000', 'capacity' => '5', 'is_published' => '0']);
        $course = $this->service->create($this->admin, $this->key, $fields, true);
        $before = $this->snapshot();
        $again = $this->service->create($this->admin, strtoupper($this->key), $this->fields(), true);
        $this->assertSame($course->id, $again->id);
        $this->assertSame($course->slug, $again->slug);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_changed_payload_cannot_reuse_the_consumed_request_identity(): void
    {
        $this->service->create($this->admin, $this->key, $this->fields(), true);
        foreach ([['title' => 'Other software-only title108'], ['description' => 'Changed source108'], ['stage' => 2], ['price' => 90000], ['capacity' => 6], ['format' => 'recorded'], ['is_published' => true]] as $c) {
            $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields($c), true));
        }
    }

    public function test_distinct_request_keys_and_distinct_admin_namespaces_can_intentionally_create_the_same_title(): void
    {
        $one = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $two = $this->service->create($this->admin, (string) Str::uuid(), $this->fields(), true);
        $three = $this->service->create($this->user('admin'), $this->key, $this->fields(), true);
        $this->assertCount(3, array_unique([$one->id, $two->id, $three->id]));
        $this->assertCount(3, array_unique([$one->slug, $two->slug, $three->slug]));
        $this->assertDatabaseCount('courses', 3);
        $this->assertDatabaseCount('cohorts', 3);
        $this->assertDatabaseCount('course_creation_requests', 3);
        $this->assertDatabaseCount('audit_events', 3);
    }

    public function test_retry_preserves_later_catalogue_and_first_cohort_edits_and_existing_held_invoice(): void
    {
        $fields = $this->fields(['is_published' => true]);
        $course = $this->service->create($this->admin, $this->key, $fields, true);
        $cohort = $course->cohorts()->sole();
        $enrollment = app(EnrollmentService::class)->reserve($this->user('student'), $cohort);
        $catalog = app(CourseCatalogManagement::class);
        $catalog->update($this->admin, $course, 0, $catalog->fingerprint($course), ['title' => 'Edited actual course after creation108', 'description' => 'Edited current course source108', 'stage' => 2, 'price' => 800000, 'is_published' => false], true, true);
        $management = app(CohortManagement::class);
        $core = array_intersect_key($management->source($cohort), array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
        $management->update($this->admin, $cohort, 0, $management->fingerprint($cohort), [...$core, 'title' => 'Edited actual first cohort108', 'format' => 'recorded', 'capacity' => 2, 'registration_open' => false], true);
        $before = $this->snapshot();
        $again = $this->service->create($this->admin, $this->key, $fields, true);
        $this->assertSame($course->id, $again->id);
        $this->assertSame(800000, $again->price);
        $this->assertFalse($again->is_published);
        $this->assertFalse($cohort->fresh()->registration_open);
        $this->assertSame(2, $cohort->fresh()->capacity);
        $this->assertSame('recorded', $cohort->fresh()->format);
        $this->assertSame(1000000, $enrollment->fresh()->amount);
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('installments', 1);
    }

    public function test_client_cannot_override_slug_coach_first_cohort_parent_or_financial_flags(): void
    {
        $course = $this->service->create($this->admin, $this->key, $this->fields(['slug' => 'forged-slug', 'coach_id' => $this->admin->id, 'course_id' => 999, 'initial_cohort_id' => 999, 'registration_open' => false, 'installment_enabled' => true, 'manual_payment_enabled' => true]), true);
        $cohort = $course->cohorts()->sole();
        $this->assertNotSame('forged-slug', $course->slug);
        $this->assertNull($course->coach_id);
        $this->assertSame($course->id, $cohort->course_id);
        $this->assertTrue($cohort->registration_open);
        $this->assertFalse($cohort->installment_enabled);
        $this->assertFalse($cohort->manual_payment_enabled);
    }

    public function test_maximum_length_persian_title_gets_a_bounded_unique_slug_and_a_stable_replay(): void
    {
        $fields = $this->fields(['title' => str_repeat('غ', 150)]);
        $course = $this->service->create($this->admin, $this->key, $fields, true);
        $this->assertLessThanOrEqual(191, mb_strlen($course->slug));
        $this->assertNotSame('', $course->slug);
        $before = $this->snapshot();
        $this->assertSame($course->slug, $this->service->create($this->admin, $this->key, $fields, true)->slug);
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidFields(): array
    {
        return [[['price' => -1]], [['price' => 0.5]], [['price' => 1000000001]], [['capacity' => 0]], [['format' => 'unknown']], [['is_published' => 'yes']], [['title' => '  ']], [['description' => "bad\xFFdescription"]]];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_amount_capacity_source_or_publication_fields_do_not_partially_create(array $changes): void
    {
        $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields($changes), true));
    }

    public function test_explicit_review_and_actual_request_argument_are_required(): void
    {
        $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields(), false));
        $this->invalid(fn () => $this->service->create($this->admin, 'invalid', $this->fields(['request_key' => $this->key]), true));
        $this->actingAs($this->admin)->post('/admin/courses', $this->fields())->assertSessionHasErrors(['request_key', 'reviewed']);
        $this->assertDatabaseCount('courses', 0);
        $this->assertDatabaseCount('cohorts', 0);
    }

    public function test_http_creation_and_exact_retry_use_toman_once_and_ignore_forged_price_units(): void
    {
        $payload = [...$this->fields(), 'request_key' => $this->key, 'reviewed' => true, 'price_rial' => 1];
        $this->actingAs($this->admin)->post('/admin/courses', $payload)->assertSessionHasNoErrors();
        $this->assertSame(1000000, Course::sole()->price);
        $before = $this->snapshot();
        $this->post('/admin/courses', $payload)->assertSessionHasNoErrors();
        $this->assertSame($before, $this->snapshot());
    }

    public static function accessCases(): array
    {
        return [['activity', false], ['role', false], ['activity', true], ['role', true]];
    }

    #[DataProvider('accessCases')]
    public function test_current_active_full_admin_is_required_for_new_creation_and_replay(string $change, bool $replay): void
    {
        if ($replay) {
            $this->service->create($this->admin, $this->key, $this->fields(), true);
        }$this->admin->load('roles');
        if ($change === 'activity') {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
        } else {
            $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        }
        $before = $this->snapshot();
        try {
            $this->service->create($this->admin, $this->key, $this->fields(), true);
            $this->fail('Current administrator source must be checked.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_corrupt_replay_hash_and_changed_first_cohort_binding_fail_closed_without_repairing_sources(): void
    {
        $course = $this->service->create($this->admin, $this->key, $this->fields(), true);
        $root = CourseCreationRequest::sole();
        $original = $root->payload_hash;
        $root->update(['payload_hash' => str_repeat('0', 64)]);
        $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields(), true));
        $root->update(['payload_hash' => $original]);
        Cohort::whereKey($root->initial_cohort_id)->update(['course_id' => Course::factory()->create()->id]);
        $this->invalid(fn () => $this->service->create($this->admin, $this->key, $this->fields(), true));
        $this->assertSame(0, $course->cohorts()->count());
    }

    public function test_rollback_preserves_creation_and_first_cohort_identities(): void
    {
        $this->service->create($this->admin,$this->key,$this->fields(),true);
        $migration = require database_path('migrations/2026_11_30_143426_create_course_creation_requests_table.php');
        $before = $this->snapshot();
        try {
            $migration->down();
            $this->fail('Creation binding must be preserved.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('preserved',$e->getMessage());
            $this->assertSame($before,$this->snapshot());
        }
    }
}
