<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\ConsultationGrant;
use App\Models\Course;
use App\Models\CourseDiscountCode;
use App\Models\Enrollment;
use App\Models\EnrollmentConsultationBenefit;
use App\Models\EnrollmentDiscountRedemption;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Services\BillingService;
use App\Services\CourseConsultationBenefits;
use App\Services\CourseDiscounts;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CourseDiscountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Course $course;

    private Cohort $cohort;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->student = $this->user('student');
        $this->course = Course::factory()->create(['price' => 1000000]);
        $this->cohort = Cohort::factory()->create(['course_id' => $this->course->id, 'capacity' => 10]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function coupon(array $terms = [], array $limits = []): CourseDiscountCode
    {
        $service = app(CourseDiscounts::class);
        $code = $service->create($this->admin, $this->course, [...['code' => ' COURSE-101 ', 'max_uses' => 10, 'per_user_limit' => 1], ...$limits]);
        $service->draft($this->admin, $code, 1, [...['kind' => 'fixed', 'value' => 100000, 'opens_at' => null, 'closes_at' => null], ...$terms]);
        $service->publish($this->admin, $code->fresh(), 2, true);

        return $code->fresh();
    }

    private function reserve(CourseDiscountCode $code, ?User $user = null, ?Cohort $cohort = null): Enrollment
    {
        return app(EnrollmentService::class)->reserve($user ?? $this->student, $cohort ?? $this->cohort, 'full', strtolower($code->code));
    }

    private function invalid(callable $action): void
    {
        try {
            $action();
            $this->fail('Invalid discount admission or changed source must be refused.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    private function snapshot(): array
    {
        return collect(['enrollments', 'installments', 'payments', 'payment_allocations', 'enrollment_discount_redemptions', 'audit_events'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    }

    public function test_zero_state_has_no_code_or_redemption(): void
    {
        $this->assertDatabaseCount('course_discount_codes', 0);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 0);
    }

    public function test_private_draft_requires_review_and_source_identity_and_caps_remain_fixed(): void
    {
        $service = app(CourseDiscounts::class);
        $code = $service->create($this->admin, $this->course, ['code' => ' course-101 ', 'max_uses' => 8, 'per_user_limit' => 2]);
        $this->assertSame('COURSE-101', $code->code);
        $this->assertFalse($code->enabled);
        $service->draft($this->admin, $code, 1, ['kind' => 'percent', 'value' => 25, 'code' => 'FORGED', 'course_id' => 999, 'max_uses' => 999]);
        $this->invalid(fn () => $service->publish($this->admin, $code->fresh(), 2, false));
        $service->publish($this->admin, $code->fresh(), 2, true);
        $this->assertSame(['kind' => 'percent', 'value' => 25, 'opens_at' => null, 'closes_at' => null, 'payment_plans' => ['full']], $code->fresh()->draft);
        $this->assertSame(['COURSE-101', 8, 2], [$code->fresh()->code, $code->fresh()->max_uses, $code->fresh()->per_user_limit]);
        $this->invalid(fn () => $service->draft($this->admin, $code, 1, ['kind' => 'fixed', 'value' => 1000]));
        $this->invalid(fn () => $service->publish($this->admin, $code->fresh(), 3, true));
        $this->assertSame(1, $code->versions()->count());
    }

    public function test_fixed_discount_is_frozen_in_server_invoice_and_forged_values_are_ignored(): void
    {
        $code = $this->coupon();
        $this->actingAs($this->student)->post('/cohorts/'.$this->cohort->id.'/enroll', ['discount_code' => ' course-101 ', 'payment_plan' => 'full', 'amount' => 1, 'discount_amount' => 999999, 'base_amount' => 1])->assertSessionHasNoErrors();
        $enrollment = Enrollment::sole();
        $this->assertSame(900000, $enrollment->amount);
        $this->assertSame(900000, $enrollment->installments()->sole()->amount);
        $source = EnrollmentDiscountRedemption::sole();
        $this->assertSame($source->id, $enrollment->current_discount_redemption_id);
        $this->assertSame([1000000, 100000, 900000], [$source->base_amount, $source->discount_amount, $source->final_amount]);
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
        $this->assertSame(100000, app(BillingService::class)->summary($enrollment)['discount']['discount_amount']);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_percentage_rounds_discount_down_to_whole_toman(): void
    {
        $this->course->update(['price' => 1000030]);
        $enrollment = $this->reserve($this->coupon(['kind' => 'percent', 'value' => 17]));
        $this->assertSame(830030, $enrollment->amount);
        $this->assertSame(170000, EnrollmentDiscountRedemption::sole()->discount_amount);
    }

    public function test_new_edition_private_draft_disable_and_course_price_change_do_not_reprice_existing_hold(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $original = $code->versions()->sole()->getAttributes();
        $service = app(CourseDiscounts::class);
        $service->draft($this->admin, $code, 3, ['kind' => 'percent', 'value' => 50]);
        $this->assertSame(1, $code->fresh()->current_version);
        $service->publish($this->admin, $code->fresh(), 4, true);
        $service->availability($this->admin, $code->fresh(), 5, false);
        $this->course->update(['price' => 2000000]);
        $before = $this->snapshot();
        $this->assertSame($enrollment->id, $this->reserve($code)->id);
        $this->assertSame($enrollment->id, app(EnrollmentService::class)->reserve($this->student, $this->cohort)->id);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($original, $code->versions()->where('number', 1)->sole()->getAttributes());
        $this->assertSame(900000, $enrollment->fresh()->amount);
        $this->invalid(fn () => app(EnrollmentService::class)->reserve($this->student, $this->cohort, 'full', 'OTHER-101'));
    }

    public function test_global_limit_is_shared_across_cohorts_and_rejection_has_no_writes(): void
    {
        $code = $this->coupon([], ['max_uses' => 1]);
        $this->reserve($code);
        $other = Cohort::factory()->create(['course_id' => $this->course->id]);
        $peer = $this->user('student');
        $before = $this->snapshot();
        $this->invalid(fn () => $this->reserve($code, $peer, $other));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_per_user_limit_is_shared_across_cohorts(): void
    {
        $code = $this->coupon();
        $this->reserve($code);
        $other = Cohort::factory()->create(['course_id' => $this->course->id]);
        $this->invalid(fn () => $this->reserve($code, $this->student, $other));
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code, $this->student->id)['user']);
    }

    public function test_expired_unpaid_hold_releases_limit_and_new_quote_preserves_old_history(): void
    {
        $code = $this->coupon([], ['max_uses' => 1]);
        $first = $this->reserve($code);
        $old = EnrollmentDiscountRedemption::sole()->getAttributes();
        $this->travel(16)->minutes();
        $this->assertSame(0, app(CourseDiscounts::class)->usage($code)['total']);
        $service = app(CourseDiscounts::class);
        $service->draft($this->admin, $code, 3, ['kind' => 'fixed', 'value' => 200000]);
        $service->publish($this->admin, $code->fresh(), 4, true);
        $second = $this->reserve($code);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(2, $second->billing_version);
        $this->assertSame(800000, $second->amount);
        $this->assertSame($old, EnrollmentDiscountRedemption::oldest('id')->first()->getAttributes());
        $this->assertDatabaseCount('enrollment_discount_redemptions', 2);
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
    }

    public function test_valid_hold_can_be_paid_after_campaign_is_disabled_without_repricing(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $payment = app(BillingService::class)->attempt($this->student, $enrollment->installments()->sole());
        app(CourseDiscounts::class)->availability($this->admin, $code, 3, false);
        $this->assertTrue(app(BillingService::class)->capture($payment, 'software-discount-101-valid'));
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(900000, DB::table('payment_allocations')->sole()->amount);
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
    }

    public function test_late_money_is_captured_for_review_when_another_valid_hold_takes_last_discount_use(): void
    {
        $code = $this->coupon([], ['max_uses' => 1]);
        $enrollment = $this->reserve($code);
        $billing = app(BillingService::class);
        $payment = $billing->attempt($this->student, $enrollment->installments()->sole());
        $this->travel(16)->minutes();
        $peer = $this->user('student');
        $other = $this->reserve($code, $peer);
        $source = EnrollmentDiscountRedemption::where('enrollment_id', $enrollment->id)->sole()->getAttributes();
        $this->assertFalse($billing->capture($payment, 'software-discount-101-late'));
        $this->assertNotNull($payment->fresh()->captured_at);
        $this->assertSame('discount_capacity_unavailable', $payment->fresh()->review_reason);
        $this->assertSame('review_required', $payment->fresh()->status);
        $this->assertSame('pending_payment', $enrollment->fresh()->status);
        $this->assertSame($source, EnrollmentDiscountRedemption::where('enrollment_id', $enrollment->id)->sole()->getAttributes());
        $this->assertDatabaseCount('payment_allocations', 0);
        $this->invalid(fn () => $billing->resolve($payment->fresh(), $this->admin));
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
        $this->travel(16)->minutes();
        $this->assertTrue($billing->resolve($payment->fresh(), $this->admin));
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame('pending_payment', $other->fresh()->status);
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
    }

    public function test_late_money_with_unused_quota_uses_original_frozen_discount_even_after_disable(): void
    {
        $code = $this->coupon([], ['max_uses' => 1]);
        $enrollment = $this->reserve($code);
        $billing = app(BillingService::class);
        $payment = $billing->attempt($this->student, $enrollment->installments()->sole());
        app(CourseDiscounts::class)->availability($this->admin, $code, 3, false);
        $this->travel(16)->minutes();
        $this->assertTrue($billing->capture($payment, 'software-discount-101-late-free'));
        $this->assertSame(900000, $payment->fresh()->amount);
        $this->assertSame('active', $enrollment->fresh()->status);
    }

    public function test_timely_pending_manual_receipt_keeps_discount_claim_after_hold_expires(): void
    {
        $code = $this->coupon([], ['max_uses' => 1]);
        $enrollment = $this->reserve($code);
        $invoice = $enrollment->installments()->sole();
        Payment::factory()->create(['user_id' => $this->student->id, 'enrollment_id' => $enrollment->id, 'installment_id' => $invoice->id, 'method' => 'manual', 'amount' => $invoice->amount, 'status' => 'pending_review']);
        $this->travel(16)->minutes();
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
        $this->invalid(fn () => $this->reserve($code, $this->user('student')));
    }

    public function test_installments_free_course_and_other_course_cannot_use_discount(): void
    {
        $code = $this->coupon();
        $this->invalid(fn () => app(EnrollmentService::class)->reserve($this->student, $this->cohort, 'installments', $code->code));
        $other = Cohort::factory()->create();
        $this->invalid(fn () => $this->reserve($code, $this->student, $other));
        $this->course->update(['price' => 0]);
        $this->invalid(fn () => $this->reserve($code));
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_existing_non_discounted_hold_cannot_be_repriced_with_a_code(): void
    {
        $code = $this->coupon();
        $original = app(EnrollmentService::class)->reserve($this->student, $this->cohort);
        $before = $this->snapshot();
        $this->invalid(fn () => $this->reserve($code));
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1000000, $original->fresh()->amount);
    }

    public function test_unknown_invalid_disabled_future_and_expired_codes_have_no_redemptions(): void
    {
        $code = $this->coupon(['opens_at' => now()->addHour()->toIso8601String(), 'closes_at' => now()->addHours(2)->toIso8601String()]);
        foreach (['NOT-FOUND', '<img src=x>', $code->code] as $input) {
            $this->invalid(fn () => app(EnrollmentService::class)->reserve($this->student, $this->cohort, 'full', $input));
        }
        $this->travel(61)->minutes();
        app(CourseDiscounts::class)->availability($this->admin, $code, 3, false);
        $this->invalid(fn () => $this->reserve($code));
        app(CourseDiscounts::class)->availability($this->admin, $code->fresh(), 4, true);
        $this->travel(60)->minutes();
        $this->invalid(fn () => $this->reserve($code));
        $this->assertDatabaseCount('enrollment_discount_redemptions', 0);
    }

    public function test_corrupt_version_or_quote_never_loses_money_or_allocates_invalid_discount(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $payment = app(BillingService::class)->attempt($this->student, $enrollment->installments()->sole());
        $code->versions()->sole()->update(['content_hash' => str_repeat('0', 64)]);
        $this->assertNull(app(CourseDiscounts::class)->summary($enrollment));
        $this->assertFalse(app(BillingService::class)->capture($payment, 'software-discount-101-bad-source'));
        $this->assertSame('discount_source_invalid', $payment->fresh()->review_reason);
        $this->assertNotNull($payment->fresh()->captured_at);
        $this->assertDatabaseCount('payment_allocations', 0);
    }

    public static function accessChanges(): array
    {
        $cases = [];
        foreach (['create', 'draft', 'publish', 'availability'] as $operation) {
            foreach (['role', 'activity'] as $change) {
                $cases[$operation.'_'.$change] = [$operation, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('accessChanges')]
    public function test_current_admin_permission_is_required_after_loading_old_account(string $operation, string $change): void
    {
        $code = $this->coupon();
        $this->admin->load('roles');
        if ($change === 'role') {
            $this->admin->roles()->sync(Role::where('key', 'coach')->pluck('id'));
        } else {
            User::whereKey($this->admin->id)->update(['is_active' => false]);
        }
        $before = $this->snapshot();
        try {
            $service = app(CourseDiscounts::class);
            match ($operation) {
                'create' => $service->create($this->admin, $this->course, ['code' => 'OTHER-101', 'max_uses' => 1, 'per_user_limit' => 1]),
                'draft' => $service->draft($this->admin, $code, 3, ['kind' => 'percent', 'value' => 50]),
                'publish' => $service->publish($this->admin, $code, 3, true),
                'availability' => $service->availability($this->admin, $code, 3, false),
            };
            $this->fail('Current admin permission is required.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_migration_guard_preserves_coupon_and_financial_quote_history(): void
    {
        $this->coupon();
        $migration = require database_path('migrations/2026_11_30_043344_create_course_discount_codes.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_student_preview_does_not_reserve_or_create_audit_and_reuses_frozen_hold_after_disable(): void
    {
        $code = $this->coupon();
        $before = $this->snapshot();
        $url = '/cohorts/'.$this->cohort->id.'/discount-preview?discount_code=course-101';
        $this->actingAs($this->student)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('quote.final_amount', 900000)->assertJsonMissingPath('quote.definition')->assertJsonMissingPath('quote.max_uses');
        $this->assertSame($before, $this->snapshot());
        $enrollment = $this->reserve($code);
        app(CourseDiscounts::class)->availability($this->admin, $code, 3, false);
        $before = $this->snapshot();
        $this->getJson($url)->assertOk()->assertJsonPath('quote.final_amount', 900000)->assertJsonPath('quote.version', 1);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(900000, $enrollment->fresh()->amount);
    }

    public function test_other_panels_cannot_preview_or_manage_discount_and_student_cannot_read_private_draft(): void
    {
        $code = $this->coupon();
        foreach (['student', 'coach', 'org_admin'] as $role) {
            $actor = $this->user($role);
            $this->actingAs($actor)->get('/admin/course-discounts')->assertForbidden();
            $this->get('/admin/course-discounts/'.$code->id)->assertForbidden();
            $this->post('/admin/course-discounts', ['course_id' => $this->course->id])->assertForbidden();
            $this->patch('/admin/course-discounts/'.$code->id.'/draft', ['revision' => 3, 'definition' => ['kind' => 'percent', 'value' => 99]])->assertForbidden();
            $this->post('/admin/course-discounts/'.$code->id.'/publish', ['revision' => 3, 'reviewed' => true])->assertForbidden();
            $this->post('/admin/course-discounts/'.$code->id.'/availability', ['revision' => 3, 'enabled' => false])->assertForbidden();
            if ($role !== 'student') {
                $this->getJson('/cohorts/'.$this->cohort->id.'/discount-preview?discount_code=COURSE-101')->assertForbidden();
            }
        }
    }

    public function test_admin_http_create_draft_publish_and_disable_ignore_forged_identity_fields(): void
    {
        $this->actingAs($this->admin)->post('/admin/course-discounts', ['course_id' => $this->course->id, 'code' => 'HTTP-101', 'max_uses' => 5, 'per_user_limit' => 2, 'enabled' => true, 'current_version' => 9])->assertRedirect();
        $code = CourseDiscountCode::sole();
        $this->assertSame(0, $code->current_version);
        $this->assertFalse($code->enabled);
        $this->patch('/admin/course-discounts/'.$code->id.'/draft', ['revision' => 1, 'definition' => ['kind' => 'fixed', 'value' => 100000, 'max_uses' => 999, 'code' => 'FORGED']])->assertSessionHasNoErrors();
        $this->post('/admin/course-discounts/'.$code->id.'/publish', ['revision' => 2, 'reviewed' => false])->assertSessionHasErrors('reviewed');
        $this->post('/admin/course-discounts/'.$code->id.'/publish', ['revision' => 2, 'reviewed' => true])->assertSessionHasNoErrors();
        $this->post('/admin/course-discounts/'.$code->id.'/availability', ['revision' => 3, 'enabled' => false])->assertSessionHasNoErrors();
        $this->assertSame(5, $code->fresh()->max_uses);
        $this->assertFalse($code->fresh()->enabled);
        $this->assertSame('HTTP-101', $code->fresh()->code);
    }

    public function test_new_discount_draft_and_version_are_never_listed_in_public_course_html(): void
    {
        $code = $this->coupon();
        app(CourseDiscounts::class)->draft($this->admin, $code, 3, ['kind' => 'fixed', 'value' => 200000]);
        $this->get('/catalog/'.$this->course->slug)->assertOk()->assertDontSee('COURSE-101');
        $this->assertSame(1, $code->versions()->count());
    }

    public function test_source_pointer_tampering_records_money_for_review_without_discount_allocation(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $billing = app(BillingService::class);
        $payment = $billing->attempt($this->student, $enrollment->installments()->sole());
        $enrollment->update(['current_discount_redemption_id' => null]);
        $this->assertFalse($billing->capture($payment, 'software-discount-101-pointer'));
        $this->assertNotNull($payment->fresh()->captured_at);
        $this->assertSame('discount_source_invalid', $payment->fresh()->review_reason);
        $this->assertDatabaseCount('payment_allocations', 0);
    }

    public function test_discounted_full_payment_issues_only_original_frozen_course_benefit(): void
    {
        $coach = $this->user('coach');
        $benefits = app(CourseConsultationBenefits::class);
        $settings = ['revision' => 0, 'enabled' => true, 'coach_id' => $coach->id, 'title' => 'Software-only original benefit101', 'sessions' => 2, 'session_minutes' => 60, 'valid_days' => 30, 'activation' => 'paid_in_full', 'reviewed' => true];
        $benefits->configure($this->admin, $this->cohort, $settings);
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $contract = EnrollmentConsultationBenefit::sole();
        $original = $contract->definition;
        $benefits->configure($this->admin, $this->cohort, [...$settings, 'revision' => 1, 'sessions' => 3]);
        $billing = app(BillingService::class);
        $payment = $billing->attempt($this->student, $enrollment->installments()->sole());
        $this->assertTrue($billing->capture($payment, 'software-discount-101-benefit'));
        $this->assertTrue($billing->capture($payment->fresh(), 'software-discount-101-benefit'));
        $this->assertSame($original, $contract->fresh()->definition);
        $this->assertSame(2, ConsultationGrant::sole()->total_sessions);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertSame(900000, $enrollment->fresh()->amount);
    }
}
