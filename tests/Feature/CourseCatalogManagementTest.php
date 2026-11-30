<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCatalogChange;
use App\Models\CourseCatalogState;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\CourseCatalogManagement;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CourseCatalogManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    private Cohort $cohort;

    private CourseCatalogManagement $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->course = Course::factory()->create(['price' => 1000000, 'is_published' => true])->fresh();
        $this->cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        $this->service = app(CourseCatalogManagement::class);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function fields(array $changes = []): array
    {
        return [...$this->course->fresh()->only('title', 'description', 'stage', 'price', 'is_published'), ...$changes];
    }

    private function edit(array $changes, bool $priceReviewed = false): void
    {
        $this->service->update($this->admin, $this->course, (int) CourseCatalogState::where('course_id', $this->course->id)->value('revision'), $this->service->fingerprint($this->course->fresh()), $this->fields($changes), true, $priceReviewed);
    }

    private function snapshot(): array
    {
        return collect(['courses', 'cohorts', 'cohort_installments', 'course_catalog_states', 'course_catalog_changes', 'enrollments', 'installments', 'payments', 'payment_allocations', 'audit_events'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
    }

    private function invalid(callable $action): void
    {
        $before = $this->snapshot();
        try {
            $action();
            $this->fail('Invalid or stale catalogue write must be refused.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_editor_get_starts_with_existing_course_without_creating_state_or_history(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get('/admin/courses/'.$this->course->id.'/edit')->assertOk()->assertInertia(fn (Assert $p) => $p->component('CourseCatalogEditor')->where('revision', 0)->where('fingerprint', $this->service->fingerprint($this->course))->where('history', null)->where('course.price', 1000000)->where('changes', null));
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('course_catalog_states', 0);
    }

    public function test_reviewed_update_changes_only_allowed_fields_and_records_encrypted_immutable_before_after(): void
    {
        $before = $this->service->source($this->course);
        $coach = $this->course->coach_id;
        $this->edit(['title' => 'New software-only title104', 'description' => 'New description <img src=x onerror="window.catalogXss=1">', 'stage' => 2, 'slug' => 'FORGED', 'coach_id' => 999, 'id' => 999]);
        $this->assertSame($before['slug'], $this->course->fresh()->slug);
        $this->assertSame($coach, $this->course->fresh()->coach_id);
        $change = CourseCatalogChange::sole();
        $this->assertSame($before, $change->before_definition);
        $this->assertSame($this->service->source($this->course->fresh()), $change->after_definition);
        $this->assertStringNotContainsString('New description', $change->getRawOriginal('after_definition'));
        $this->assertStringNotContainsString($before['description'], $change->getRawOriginal('before_definition'));
        $this->assertStringNotContainsString('New description', json_encode(DB::table('audit_events')->get()));
        $first = $change->getAttributes();
        $this->edit(['title' => 'Second software-only title104']);
        $this->assertSame($first, $change->fresh()->getAttributes());
        $this->assertSame(2, CourseCatalogState::sole()->revision);
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertSee('Second software-only title104')->assertSee('New description &lt;img', false)->assertDontSee('<img src=x', false);
    }

    public function test_review_source_fingerprint_revision_and_unchanged_form_guards_are_atomic(): void
    {
        $hash = $this->service->fingerprint($this->course);
        $fields = $this->fields(['title' => 'New title']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->course, 0, $hash, $fields, false));
        $this->invalid(fn () => $this->service->update($this->admin, $this->course, 0, str_repeat('0', 64), $fields, true));
        $this->invalid(fn () => $this->service->update($this->admin, $this->course, 1, $hash, $fields, true));
        $this->invalid(fn () => $this->edit([]));
        $this->course->update(['description' => 'Changed by an existing source writer']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->course, 0, $hash, $fields, true));
        $this->edit(['title' => 'First committed edit']);
        $this->invalid(fn () => $this->service->update($this->admin, $this->course, 0, $this->service->fingerprint($this->course->fresh()), $fields, true));
    }

    public function test_coach_assignment_does_not_get_overwritten_or_invalidate_text_only_form(): void
    {
        $hash = $this->service->fingerprint($this->course);
        $coach = $this->user('coach');
        $this->course->update(['coach_id' => $coach->id]);
        $this->service->update($this->admin, $this->course, 0, $hash, $this->fields(['description' => 'Reviewed description with new assigned coach']), true);
        $this->assertSame($coach->id, $this->course->fresh()->coach_id);
    }

    public function test_price_requires_separate_review_and_preserves_existing_hold_invoice_and_terms(): void
    {
        $owner = $this->user('student');
        $old = app(EnrollmentService::class)->reserve($owner, $this->cohort);
        $oldSource = $old->fresh()->getAttributes();
        $oldInvoices = $old->installments()->get()->map(fn ($r) => $r->getAttributes())->all();
        $this->invalid(fn () => $this->edit(['price' => 800000]));
        $this->edit(['price' => 800000], true);
        $reused = app(EnrollmentService::class)->reserve($owner, $this->cohort);
        $this->assertSame($oldSource, $reused->fresh()->getAttributes());
        $this->assertSame($oldInvoices, $old->installments()->get()->map(fn ($r) => $r->getAttributes())->all());
        $next = app(EnrollmentService::class)->reserve($this->user('student'), $this->cohort);
        $this->assertSame(800000, $next->amount);
        $this->assertSame(800000, (int) $next->installments()->sum('amount'));
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_enabled_installment_plan_blocks_price_until_explicitly_disabled_without_repricing_old_invoices(): void
    {
        $this->cohort->update(['installment_enabled' => true]);
        $this->cohort->installmentPlan()->createMany([['sequence' => 1, 'amount' => 400000, 'due_date' => now()->toDateString()], ['sequence' => 2, 'amount' => 600000, 'due_date' => now()->addMonth()->toDateString()]]);
        $old = app(EnrollmentService::class)->reserve($this->user('student'), $this->cohort, 'installments');
        $invoices = $old->installments()->get()->map(fn ($r) => $r->getAttributes())->all();
        $this->invalid(fn () => $this->edit(['price' => 800000], true));
        $this->edit(['description' => 'Text-only edit keeps active plan unchanged']);
        $this->assertTrue($this->cohort->fresh()->installment_enabled);
        $this->actingAs($this->admin)->patch('/admin/cohorts/'.$this->cohort->id.'/billing', ['expected_revision' => 0, 'installment_enabled' => false, 'manual_payment_enabled' => false, 'parts' => []])->assertSessionHasNoErrors();
        $this->edit(['price' => 800000], true);
        $this->assertSame($invoices, $old->installments()->get()->map(fn ($r) => $r->getAttributes())->all());
        $this->actingAs($this->admin)->patch('/admin/cohorts/'.$this->cohort->id.'/billing', ['expected_revision' => 1, 'installment_enabled' => true, 'manual_payment_enabled' => false, 'parts' => [['amount' => 40000], ['amount' => 40000, 'due_date' => now()->addMonth()->toDateString()]]])->assertSessionHasNoErrors();
        $this->assertSame(800000, (int) $this->cohort->installmentPlan()->sum('amount'));
        $this->assertSame($invoices, $old->installments()->get()->map(fn ($r) => $r->getAttributes())->all());
    }

    public function test_visibility_toggle_preserves_existing_learning_and_does_not_create_other_domain_records(): void
    {
        $student = $this->user('student');
        $old = Enrollment::factory()->create(['user_id' => $student->id, 'course_id' => $this->course->id, 'cohort_id' => $this->cohort->id, 'status' => 'active']);
        $tables = ['enrollments', 'installments', 'payments', 'lesson_progress', 'assessment_attempts', 'learning_reward_events', 'course_certificates', 'consultation_grants'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->all()])->all();
        $this->edit(['is_published' => false]);
        $this->get('/catalog/'.$this->course->slug)->assertNotFound();
        $this->actingAs($student)->get('/courses')->assertOk()->assertInertia(fn (Assert $p) => $p->has('courses', 0));
        $this->get('/learning/'.$old->id)->assertOk();
        $after = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->all()])->all();
        $this->assertSame($before, $after);
        $this->edit(['is_published' => true]);
        $this->get('/catalog/'.$this->course->slug)->assertOk();
    }

    public function test_http_converts_toman_once_requires_review_and_does_not_accept_other_course_identity(): void
    {
        $payload = ['revision' => 0, 'fingerprint' => $this->service->fingerprint($this->course), 'definition' => $this->fields(['price' => 80000, 'id' => 999, 'slug' => 'forged']), 'reviewed' => false, 'price_reviewed' => true];
        $this->actingAs($this->admin)->patch('/admin/courses/'.$this->course->id, $payload)->assertSessionHasErrors('reviewed');
        $this->patch('/admin/courses/'.$this->course->id, [...$payload, 'reviewed' => true])->assertSessionHasNoErrors();
        $this->assertSame(800000, $this->course->fresh()->price);
        $this->assertSame(800000, CourseCatalogChange::sole()->after_definition['price']);
        $other = Course::factory()->create();
        $this->patch('/admin/courses/'.$other->id, [...$payload, 'reviewed' => true])->assertSessionHasErrors('course');
        $this->assertDatabaseCount('course_catalog_states', 1);
    }

    public static function invalidFields(): array
    {
        return [[['title' => 'ab']], [['title' => str_repeat('a', 151)]], [['title' => "Title\nnext"]], [['description' => '  ']], [['description' => "Description\0"]], [['description' => str_repeat('a', 5001)]], [['stage' => 4]], [['price' => -10]], [['price' => 800001]], [['price' => 10000000010]], [['is_published' => 'arbitrary']]];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_leave_source_and_history_unchanged(array $fields): void
    {
        $this->invalid(fn () => $this->edit($fields, true));
    }

    public function test_history_supports_short_legacy_title_and_is_private_scoped_bounded_and_immutable(): void
    {
        $this->course->update(['title' => 'A', 'description' => "Old description\nnext"]);
        $this->edit(['title' => 'Reviewed software-only title104']);
        $this->actingAs($this->admin)->get('/admin/courses/'.$this->course->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history.before.title', 'A')->where('historyInvalid', false)->missing('changes.data.0.before_definition'));
        $other = Course::factory()->create();
        $this->get('/admin/courses/'.$other->id.'/edit?change=1')->assertNotFound();
        $this->get('/admin/courses/'.$this->course->id.'/edit?change=2')->assertNotFound();
        DB::table('course_catalog_changes')->update(['after_hash' => str_repeat('0', 64)]);
        $this->get('/admin/courses/'.$this->course->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('history', null)->where('historyInvalid', true));
        DB::table('course_catalog_changes')->update(['before_definition' => 'corrupt-encryption']);
        $this->get('/admin/courses/'.$this->course->id.'/edit?change=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('historyInvalid', true));
        $before = $this->snapshot();
        try {
            $migration = require database_path('migrations/2026_11_30_091740_create_course_catalog_management_tables.php');
            $migration->down();
            $this->fail('History must prevent rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('must be preserved', $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function roles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('roles')]
    public function test_other_roles_cannot_read_private_history_or_change_catalogue(string $role): void
    {
        $this->edit(['description' => 'Private software-only history104', 'is_published' => false]);
        $before = $this->snapshot();
        $this->actingAs($this->user($role))->get('/admin/courses/'.$this->course->id.'/edit?change=1')->assertForbidden();
        $this->patch('/admin/courses/'.$this->course->id, ['revision' => 1, 'reviewed' => true])->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public static function accessChanges(): array
    {
        return [['activity'], ['role']];
    }

    #[DataProvider('accessChanges')]
    public function test_stale_admin_model_does_not_authorize_edits(string $change): void
    {
        if ($change === 'activity') {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
        } else {
            $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        }
        $before = $this->snapshot();
        try {
            $this->edit(['title' => 'Forbidden edit']);
            $this->fail('Current admin account required.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($before,$this->snapshot());
    }
}
