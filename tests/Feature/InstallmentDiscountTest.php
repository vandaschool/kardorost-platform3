<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\ConsultationGrant;
use App\Models\Course;
use App\Models\CourseDiscountCode;
use App\Models\CourseDiscountVersion;
use App\Models\Enrollment;
use App\Models\EnrollmentConsultationBenefit;
use App\Models\EnrollmentDiscountRedemption;
use App\Models\Role;
use App\Models\User;
use App\Services\BillingService;
use App\Services\CourseConsultationBenefits;
use App\Services\CourseDiscounts;
use App\Services\DiscountedInstallmentSchedule;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InstallmentDiscountTest extends TestCase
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
        $this->cohort = Cohort::factory()->create(['course_id' => $this->course->id, 'installment_enabled' => true]);
        $this->cohort->installmentPlan()->createMany([['sequence' => 1, 'amount' => 400000, 'due_date' => now()->toDateString()], ['sequence' => 2, 'amount' => 600000, 'due_date' => now()->addMonth()->toDateString()]]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function coupon(array $plans = ['full', 'installments'], array $changes = []): CourseDiscountCode
    {
        $service = app(CourseDiscounts::class);
        $code = $service->create($this->admin, $this->course, ['code' => 'INSTALLMENT-102', 'max_uses' => 10, 'per_user_limit' => 2]);
        $service->draft($this->admin, $code, 1, [...['kind' => 'fixed', 'value' => 100000, 'payment_plans' => $plans], ...$changes]);
        $service->publish($this->admin, $code->fresh(), 2, true);

        return $code->fresh();
    }

    private function reserve(CourseDiscountCode $code): Enrollment
    {
        return app(EnrollmentService::class)->reserve($this->student, $this->cohort, 'installments', $code->code);
    }

    private function invalid(callable $action): void
    {
        try {
            $action();
            $this->fail('Unsupported policy, unsafe source or impossible discounted schedule must be refused.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public static function distributions(): array
    {
        return [
            'forty_sixty' => [[400000, 600000], 900000, [360000, 540000]],
            'three_weights' => [[100000, 300000, 600000], 670000, [67000, 201000, 402000]],
            'equal_remainders_use_sequence' => [[100, 100, 100], 200, [70, 70, 60]],
            'minimum_toman' => [[10, 9990], 20, [10, 10]],
            'all_at_minimum' => [[10, 10, 9980], 30, [10, 10, 10]],
            'clamp_minimum_reduces_largest' => [[10, 10, 10, 970], 50, [10, 10, 10, 20]],
            'highest_remainder_first' => [[900, 100], 990, [890, 100]],
        ];
    }

    #[DataProvider('distributions')]
    public function test_discounted_installments_preserve_exact_total_positive_toman_and_deterministic_rounding(array $base, int $net, array $expected): void
    {
        $lines = array_map(fn ($value, $index) => ['sequence' => $index + 1, 'base_amount' => $value, 'due_date' => '2026-12-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)], $base, array_keys($base));
        $result = app(DiscountedInstallmentSchedule::class)->calculate($lines, array_sum($base), $net, 'installments');
        $this->assertSame($expected, array_column($result, 'amount'));
        $this->assertSame($net, array_sum(array_column($result, 'amount')));
        $this->assertSame(array_column($lines, 'due_date'), array_column($result, 'due_date'));
    }

    public function test_installment_code_requires_explicit_administrator_opt_in_for_that_edition(): void
    {
        $code = $this->coupon(['full']);
        $this->invalid(fn () => $this->reserve($code));
        app(CourseDiscounts::class)->draft($this->admin, $code, 3, ['kind' => 'fixed', 'value' => 100000, 'payment_plans' => ['installments']]);
        app(CourseDiscounts::class)->publish($this->admin, $code->fresh(), 4, true);
        $enrollment = $this->reserve($code);
        $this->assertSame(900000, $enrollment->amount);
        $this->assertSame([360000, 540000], $enrollment->installments()->pluck('amount')->all());
        $peer = $this->user('student');
        $this->invalid(fn () => app(EnrollmentService::class)->reserve($peer, $this->cohort, 'full', $code->code));
        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_partial_and_final_payment_use_frozen_net_installments_and_one_coupon_use_after_role_loss(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $source = EnrollmentDiscountRedemption::sole()->getAttributes();
        $billing = app(BillingService::class);
        $invoices = $enrollment->installments()->get();
        $first = $billing->attempt($this->student, $invoices[0]);
        $this->assertSame(360000, $first->amount);
        $this->assertTrue($billing->capture($first, 'software-installment102-first'));
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(540000, $billing->summary($enrollment->fresh())['remaining']);
        app(CourseDiscounts::class)->draft($this->admin, $code, 3, ['kind' => 'percent', 'value' => 20, 'payment_plans' => ['full']]);
        app(CourseDiscounts::class)->publish($this->admin, $code->fresh(), 4, true);
        app(CourseDiscounts::class)->availability($this->admin, $code->fresh(), 5, false);
        $this->student->roles()->sync(Role::where('key', 'coach')->pluck('id'));
        $second = $billing->attempt($this->student, $invoices[1]);
        $this->assertSame(540000, $second->amount);
        $this->assertTrue($billing->capture($second, 'software-installment102-final'));
        $this->assertSame(0, $billing->summary($enrollment->fresh())['remaining']);
        $this->assertSame(1, app(CourseDiscounts::class)->usage($code)['total']);
        $this->assertSame($source, EnrollmentDiscountRedemption::sole()->getAttributes());
        $this->assertDatabaseCount('payment_allocations', 2);
    }

    private function legacyQuote(): array
    {
        $terms = ['kind' => 'fixed', 'value' => 100000, 'opens_at' => null, 'closes_at' => null];
        $code = CourseDiscountCode::factory()->create(['course_id' => $this->course->id, 'code' => 'LEGACY-102', 'max_uses' => 10, 'per_user_limit' => 2, 'draft' => $terms, 'revision' => 3, 'current_version' => 1, 'enabled' => true]);
        $definition = ['schema' => 1, 'code_id' => $code->id, 'course_id' => $this->course->id, 'code' => 'LEGACY-102', 'max_uses' => 10, 'per_user_limit' => 2, 'terms' => $terms];
        $hash = fn ($value) => hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $version = CourseDiscountVersion::create(['course_discount_code_id' => $code->id, 'number' => 1, 'definition' => $definition, 'content_hash' => $hash($definition), 'published_by' => $this->admin->id, 'published_at' => now()->startOfSecond()]);
        $enrollment = app(EnrollmentService::class)->reserve($this->student, $this->cohort);
        $enrollment->update(['amount' => 900000]);
        $enrollment->installments()->sole()->update(['amount' => 900000]);
        $quote = ['schema' => 1, 'discount_version_id' => $version->id, 'code_definition' => $definition, 'enrollment_id' => $enrollment->id, 'billing_version' => 1, 'user_id' => $this->student->id, 'base_amount' => 1000000, 'discount_amount' => 100000, 'final_amount' => 900000, 'held_until' => $enrollment->expires_at->copy()->utc()->toIso8601String()];
        $source = EnrollmentDiscountRedemption::create(['course_discount_code_id' => $code->id, 'course_discount_version_id' => $version->id, 'enrollment_id' => $enrollment->id, 'user_id' => $this->student->id, 'billing_version' => 1, 'base_amount' => 1000000, 'discount_amount' => 100000, 'final_amount' => 900000, 'quote_definition' => $quote, 'quote_hash' => $hash($quote), 'held_until' => $enrollment->expires_at]);
        $enrollment->update(['current_discount_redemption_id' => $source->id]);

        return [$code, $enrollment, $source, $version];
    }

    public function test_literal_legacy_full_quote_can_still_be_paid_after_installments_only_new_edition_without_rewriting_source(): void
    {
        [$code, $enrollment, $source, $version] = $this->legacyQuote();
        $oldSource = $source->fresh()->getAttributes();
        $oldVersion = $version->fresh()->getAttributes();
        app(CourseDiscounts::class)->draft($this->admin, $code, 3, ['kind' => 'percent', 'value' => 20, 'payment_plans' => ['installments']]);
        app(CourseDiscounts::class)->publish($this->admin, $code->fresh(), 4, true);
        $this->assertSame(900000, app(CourseDiscounts::class)->summary($enrollment)['final_amount']);
        $this->assertSame($enrollment->id, app(EnrollmentService::class)->reserve($this->student, $this->cohort, 'full', 'LEGACY-102')->id);
        $billing = app(BillingService::class);
        $payment = $billing->attempt($this->student, $enrollment->installments()->sole());
        $this->assertTrue($billing->capture($payment, 'software-installment102-legacy'));
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame($oldSource, $source->fresh()->getAttributes());
        $this->assertSame($oldVersion, $version->fresh()->getAttributes());
        $this->assertSame(2, $code->fresh()->current_version);
    }

    public function test_legacy_full_only_code_admits_new_full_quote_with_new_frozen_schedule_but_never_implicitly_installments(): void
    {
        [$code, $oldEnrollment, $oldSource] = $this->legacyQuote();
        $peer = $this->user('student');
        $this->invalid(fn () => app(EnrollmentService::class)->reserve($peer, $this->cohort, 'installments', $code->code));
        $new = app(EnrollmentService::class)->reserve($peer, $this->cohort, 'full', $code->code);
        $source = EnrollmentDiscountRedemption::findOrFail($new->current_discount_redemption_id);
        $this->assertSame(2, $source->quote_definition['schema']);
        $this->assertSame(1, $source->quote_definition['code_definition']['schema']);
        $this->assertSame(900000, app(CourseDiscounts::class)->summary($new)['final_amount']);
        $this->assertSame(1, $oldSource->fresh()->quote_definition['schema']);
        $this->assertSame(900000, $oldEnrollment->fresh()->amount);
    }

    public function test_template_edit_and_later_day_do_not_change_frozen_discounted_amounts_or_dates(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $source = EnrollmentDiscountRedemption::sole()->getAttributes();
        $invoices = $enrollment->installments()->get()->map(fn ($row) => $row->getAttributes())->all();
        $this->cohort->installmentPlan()->update(['amount' => 500000]);
        $peer = $this->user('student');
        $next = app(EnrollmentService::class)->reserve($peer, $this->cohort, 'installments', $code->code);
        $this->assertSame([450000, 450000], $next->installments()->pluck('amount')->all());
        $this->assertSame($invoices, $enrollment->installments()->get()->map(fn ($row) => $row->getAttributes())->all());
        $this->travel(1)->days();
        $this->assertSame(900000, app(CourseDiscounts::class)->summary($enrollment)['final_amount']);
        $this->assertSame($source, EnrollmentDiscountRedemption::whereKey($enrollment->current_discount_redemption_id)->sole()->getAttributes());
    }

    public function test_modified_actual_installment_source_prevents_allocation_while_preserving_received_money(): void
    {
        $code = $this->coupon();
        $enrollment = $this->reserve($code);
        $billing = app(BillingService::class);
        $invoices = $enrollment->installments()->get();
        $payment = $billing->attempt($this->student, $invoices[0]);
        $invoices[1]->update(['due_date' => now()->addMonths(2)->toDateString()]);
        $this->assertNull(app(CourseDiscounts::class)->summary($enrollment));
        $this->assertFalse($billing->capture($payment, 'software-installment102-changed-source'));
        $this->assertNotNull($payment->fresh()->captured_at);
        $this->assertSame('discount_source_invalid', $payment->fresh()->review_reason);
        $this->assertDatabaseCount('payment_allocations', 0);
    }

    public function test_new_quote_cannot_downgrade_to_legacy_shape_to_evade_frozen_schedule_validation(): void
    {
        $code = $this->coupon();
        $enrollment = app(EnrollmentService::class)->reserve($this->student, $this->cohort, 'full', $code->code);
        $source = EnrollmentDiscountRedemption::sole();
        $quote = $source->quote_definition;
        $quote['schema'] = 1;
        unset($quote['payment_plan'], $quote['schedule_policy'], $quote['schedule']);
        $source->update(['quote_definition' => $quote, 'quote_hash' => hash('sha256', json_encode($quote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))]);
        $this->assertNull(app(CourseDiscounts::class)->summary($enrollment));
    }

    public function test_preview_exposes_only_selected_net_schedule_without_creating_a_quote(): void
    {
        $this->coupon();
        $this->actingAs($this->student)->getJson('/cohorts/'.$this->cohort->id.'/discount-preview?discount_code=INSTALLMENT-102&payment_plan=installments')->assertOk()->assertJsonPath('quote.payment_plan', 'installments')->assertJsonPath('quote.schedule.0.amount', 360000)->assertJsonPath('quote.schedule.1.amount', 540000)->assertJsonMissingPath('quote.definition');
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 0);
    }

    public function test_disabled_invalid_and_too_small_installment_templates_roll_back_without_financial_quote(): void
    {
        $code = $this->coupon();
        $this->cohort->update(['installment_enabled' => false]);
        $this->invalid(fn () => $this->reserve($code));
        $this->cohort->update(['installment_enabled' => true]);
        $this->cohort->installmentPlan()->where('sequence', 2)->update(['amount' => 500000]);
        $this->invalid(fn () => $this->reserve($code));
        $this->cohort->installmentPlan()->where('sequence', 2)->update(['amount' => 600000]);
        app(CourseDiscounts::class)->draft($this->admin, $code, 3, ['kind' => 'fixed', 'value' => 999990, 'payment_plans' => ['installments']]);
        app(CourseDiscounts::class)->publish($this->admin, $code->fresh(), 4, true);
        $this->invalid(fn () => $this->reserve($code));
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('installments', 0);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 0);
    }

    public static function invalidPolicies(): array
    {
        return [[[]], [['full', 'full']], [['organization']], [['named' => 'full']], [['installments', 'full', 'installments']]];
    }

    #[DataProvider('invalidPolicies')]
    public function test_payment_policy_must_be_nonempty_ordered_unique_and_known(array $plans): void
    {
        $this->invalid(fn () => app(CourseDiscounts::class)->terms(['kind' => 'fixed', 'value' => 100000, 'payment_plans' => $plans]));
        $this->assertDatabaseCount('course_discount_codes', 0);
    }

    public function test_paid_in_full_course_benefit_waits_for_all_net_installments_and_keeps_original_contract(): void
    {
        $coach = $this->user('coach');
        $benefits = app(CourseConsultationBenefits::class);
        $settings = ['revision' => 0, 'enabled' => true, 'coach_id' => $coach->id, 'title' => 'Software-only installment benefit102', 'sessions' => 2, 'session_minutes' => 60, 'valid_days' => 30, 'activation' => 'paid_in_full', 'reviewed' => true];
        $benefits->configure($this->admin, $this->cohort, $settings);
        $enrollment = $this->reserve($this->coupon());
        $contract = EnrollmentConsultationBenefit::sole();
        $original = $contract->definition;
        $benefits->configure($this->admin, $this->cohort, [...$settings, 'revision' => 1, 'sessions' => 3]);
        $billing = app(BillingService::class);
        $invoices = $enrollment->installments()->get();
        $first = $billing->attempt($this->student, $invoices[0]);
        $this->assertTrue($billing->capture($first, 'software-installment102-benefit-first'));
        $this->assertDatabaseCount('consultation_grants', 0);
        $this->assertSame('waiting', $contract->fresh()->status);
        $second = $billing->attempt($this->student, $invoices[1]);
        $this->assertTrue($billing->capture($second, 'software-installment102-benefit-final'));
        $this->assertSame('issued', $contract->fresh()->status);
        $this->assertSame(2, ConsultationGrant::sole()->total_sessions);
        $this->assertSame($original, $contract->fresh()->definition);
    }
}
