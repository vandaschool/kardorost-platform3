<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseDiscountCode;
use App\Models\CourseDiscountVersion;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscountRedemption;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class CourseDiscounts
{
    private function fail(string $message = 'کد تخفیف برای این ثبت‌نام معتبر یا در دسترس نیست.'): never
    {
        throw ValidationException::withMessages(['discount_code' => $message]);
    }

    public function normalize(?string $code): ?string
    {
        $code = strtoupper(trim($code ?? ''));
        if ($code === '') {
            return null;
        }
        if (! preg_match('/^[A-Z0-9][A-Z0-9-]{3,31}$/D', $code)) {
            $this->fail();
        }

        return $code;
    }

    private function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function terms(array $input): array
    {
        $plans = $input['payment_plans'] ?? ['full'];
        Validator::make(['payment_plans' => $plans], ['payment_plans' => 'required|array|min:1|max:2', 'payment_plans.*' => 'required|distinct|in:full,installments'], [], ['payment_plans' => 'شیوه‌های پرداخت مشمول'])->validate();
        if (! array_is_list($plans)) {
            $this->fail();
        }

        return [...$this->legacyTerms($input), 'payment_plans' => array_values(array_intersect(['full', 'installments'], $plans))];
    }

    private function legacyTerms(array $input): array
    {
        $data = Validator::make($input, ['kind' => 'required|in:fixed,percent', 'value' => 'required|integer|min:1|max:1000000000000', 'opens_at' => 'nullable|string|date', 'closes_at' => 'nullable|string|date'], [], ['kind' => 'نوع تخفیف', 'value' => 'مقدار تخفیف', 'opens_at' => 'شروع اعتبار', 'closes_at' => 'پایان اعتبار'])->validate();
        $value = (int) $data['value'];
        if (($data['kind'] === 'percent' && $value > 99) || ($data['kind'] === 'fixed' && ($value < 10 || $value % 10 !== 0))) {
            $this->fail('درصد باید۱تا۹۹ و مبلغ ریالی باید مضرب۱۰ و مثبت باشد.');
        }
        $opens = empty($data['opens_at']) ? null : CarbonImmutable::parse($data['opens_at'])->utc();
        $closes = empty($data['closes_at']) ? null : CarbonImmutable::parse($data['closes_at'])->utc();
        if ($opens && $closes && $closes->lte($opens)) {
            $this->fail('پایان اعتبار باید پس از شروع باشد.');
        }

        return ['kind' => $data['kind'], 'value' => $value, 'opens_at' => $opens?->toIso8601String(), 'closes_at' => $closes?->toIso8601String()];
    }

    private function admin(User $actor, Course $course): array
    {
        $course = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
        $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        abort_unless($actor->is_active && $actor->hasRole('admin'), 403);

        return [$actor, $course];
    }

    private function audit(User $actor, CourseDiscountCode $code, string $action): void
    {
        AuditEvent::create(['actor_id' => $actor->id, 'action' => 'course_discount.'.$action, 'subject_type' => 'course_discount_code', 'subject_id' => $code->id, 'metadata' => ['revision' => $code->revision, 'version' => $code->current_version]]);
    }

    public function create(User $actor, Course $course, array $input): CourseDiscountCode
    {
        try {
            return DB::transaction(function () use ($actor, $course, $input) {
                [$actor, $course] = $this->admin($actor, $course);
                $data = Validator::make($input, ['code' => 'required|string|max:32', 'max_uses' => 'required|integer|between:1,1000000', 'per_user_limit' => 'required|integer|between:1,1000|lte:max_uses'])->validate();
                $canonical = $this->normalize($data['code']);
                if (! $canonical || CourseDiscountCode::where('code', $canonical)->exists()) {
                    $this->fail('کد معتبر و یکتای دیگری انتخاب کنید.');
                }
                $code = CourseDiscountCode::create(['course_id' => $course->id, 'code' => $canonical, 'max_uses' => $data['max_uses'], 'per_user_limit' => $data['per_user_limit']]);
                $this->audit($actor, $code, 'created');

                return $code;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $this->fail('کد معتبر و یکتای دیگری انتخاب کنید.');
        }
    }

    private function current(CourseDiscountCode $hint, Course $course, int $revision): CourseDiscountCode
    {
        $code = CourseDiscountCode::whereKey($hint->id)->lockForUpdate()->firstOrFail();
        if ($code->course_id !== $course->id || $code->revision !== $revision) {
            $this->fail('نسخه یا وضعیت کد تغییر کرده است؛ صفحه را تازه کنید.');
        }

        return $code;
    }

    public function draft(User $actor, CourseDiscountCode $hint, int $revision, array $input): void
    {
        DB::transaction(function () use ($actor, $hint, $revision, $input): void {
            [$actor, $course] = $this->admin($actor, $hint->course);
            $code = $this->current($hint, $course, $revision);
            $code->update(['draft' => $this->terms($input), 'revision' => $revision + 1]);
            $this->audit($actor, $code, 'draft_saved');
        }, 3);
    }

    private function definition(CourseDiscountCode $code, array $terms, int $schema = 2): array
    {
        return ['schema' => $schema, 'code_id' => $code->id, 'course_id' => $code->course_id, 'code' => $code->code, 'max_uses' => $code->max_uses, 'per_user_limit' => $code->per_user_limit, 'terms' => $terms];
    }

    public function publish(User $actor, CourseDiscountCode $hint, int $revision, bool $reviewed): void
    {
        DB::transaction(function () use ($actor, $hint, $revision, $reviewed): void {
            [$actor, $course] = $this->admin($actor, $hint->course);
            $code = $this->current($hint, $course, $revision);
            if (! $reviewed || ! is_array($code->draft) || $course->price <= 0) {
                $this->fail('بررسی صریح شرایط و دوره دارای مبلغ لازم است.');
            }
            $terms = $this->terms($code->draft);
            if (($terms['closes_at'] && CarbonImmutable::parse($terms['closes_at'])->lte(now())) || ($terms['kind'] === 'fixed' && $terms['value'] >= $course->price)) {
                $this->fail('بازه معتبر و تخفیف کمتر از تمام مبلغ دوره لازم است.');
            }
            $definition = $this->definition($code, $terms);
            $hash = $this->hash($definition);
            if ($code->versions()->where('number', $code->current_version)->value('content_hash') === $hash) {
                $this->fail('شرایط نسبت به آخرین نسخه تغییر نکرده‌اند.');
            }
            $code->versions()->create(['number' => $code->current_version + 1, 'definition' => $definition, 'content_hash' => $hash, 'published_by' => $actor->id, 'published_at' => now()->startOfSecond()]);
            $code->update(['current_version' => $code->current_version + 1, 'enabled' => true, 'revision' => $revision + 1]);
            $this->audit($actor, $code, 'published');
        }, 3);
    }

    public function availability(User $actor, CourseDiscountCode $hint, int $revision, bool $enabled): void
    {
        DB::transaction(function () use ($actor, $hint, $revision, $enabled): void {
            [$actor, $course] = $this->admin($actor, $hint->course);
            $code = $this->current($hint, $course, $revision);
            if ($enabled && ! $this->validVersion($code, $code->versions()->where('number', $code->current_version)->first())) {
                $this->fail();
            }
            $code->update(['enabled' => $enabled, 'revision' => $revision + 1]);
            $this->audit($actor, $code, 'availability_changed');
        }, 3);
    }

    private function validVersion(CourseDiscountCode $code, ?CourseDiscountVersion $version): ?array
    {
        try {
            if (! $version || $version->course_discount_code_id !== $code->id || $version->number < 1 || $version->number > $code->current_version || ! $version->published_at || $version->published_at->isFuture()) {
                return null;
            }
            $definition = $version->definition;
            if (! is_array($definition) || ! in_array($definition['schema'] ?? null, [1, 2], true)) {
                return null;
            }
            $terms = $definition['schema'] === 1 ? $this->legacyTerms($definition['terms'] ?? []) : $this->terms($definition['terms'] ?? []);
            if (! hash_equals($version->content_hash, $this->hash($definition)) || $definition !== $this->definition($code, $terms, $definition['schema'])) {
                return null;
            }

            return $definition;
        } catch (Throwable) {
            return null;
        }
    }

    /** A pending receipt submitted within the original hold keeps that claim while it is reviewed. Allocated use is never recycled by a refund. */
    private function claims(CourseDiscountCode $code): Builder
    {
        return EnrollmentDiscountRedemption::where('course_discount_code_id', $code->id)->where(function ($query): void {
            $query->whereExists(function ($allocations): void {
                $allocations->selectRaw('1')->from('payment_allocations')->join('installments', 'installments.id', '=', 'payment_allocations.installment_id')
                    ->whereColumn('installments.enrollment_id', 'enrollment_discount_redemptions.enrollment_id')->whereColumn('installments.billing_version', 'enrollment_discount_redemptions.billing_version');
            })->orWhereExists(function ($enrollments): void {
                $enrollments->selectRaw('1')->from('enrollments')->whereColumn('enrollments.id', 'enrollment_discount_redemptions.enrollment_id')->whereColumn('enrollments.billing_version', 'enrollment_discount_redemptions.billing_version')
                    ->where(function ($status): void {
                        $status->where('enrollments.status', 'active')->orWhere(function ($held): void {
                            $held->where('enrollments.status', 'pending_payment')->where(function ($pending): void {
                                $pending->where(function ($unexpired): void {
                                    $unexpired->where('enrollments.expires_at', '>', now())->where('enrollment_discount_redemptions.held_until', '>', now());
                                })->orWhereExists(function ($receipts): void {
                                    $receipts->selectRaw('1')->from('payments')->join('installments', 'installments.id', '=', 'payments.installment_id')->whereColumn('installments.enrollment_id', 'enrollments.id')->whereColumn('installments.billing_version', 'enrollment_discount_redemptions.billing_version')
                                        ->where('payments.status', 'pending_review')->whereColumn('payments.created_at', '<=', 'enrollment_discount_redemptions.held_until');
                                });
                            });
                        });
                    });
            });
        });
    }

    public function usage(CourseDiscountCode $code, ?int $userId = null, ?int $except = null): array
    {
        $claims = $this->claims($code)->when($except, fn ($query) => $query->where('id', '!=', $except));

        return ['total' => (clone $claims)->count(), 'user' => $userId ? (clone $claims)->where('user_id', $userId)->count() : null];
    }

    private function capacity(CourseDiscountCode $code, int $userId, ?int $except = null): bool
    {
        $usage = $this->usage($code, $userId, $except);

        return $usage['total'] < $code->max_uses && $usage['user'] < $code->per_user_limit;
    }

    /** Caller holds cohort, existing enrollment and sorted account locks; acquire the shared coupon row last. */
    public function quoteLocked(User $user, Course $course, string $input, string $plan, Cohort $cohort): array
    {
        if (! in_array($plan, ['full', 'installments'], true) || $course->price <= 0 || $cohort->course_id !== $course->id) {
            $this->fail('کد تخفیف برای این شیوه پرداخت شخصی یا نوبت معتبر نیست.');
        }
        $canonical = $this->normalize($input);
        $code = CourseDiscountCode::where('code', $canonical)->lockForUpdate()->first();
        if (! $code || ! $code->enabled || $code->course_id !== $course->id) {
            $this->fail();
        }
        $version = $code->versions()->where('number', $code->current_version)->first();
        $definition = $this->validVersion($code, $version);
        if (! $definition) {
            $this->fail();
        }
        $terms = $definition['terms'];
        if (! in_array($plan, $terms['payment_plans'] ?? ['full'], true)) {
            $this->fail('این شیوه پرداخت در نسخه فعال کد انتخاب نشده است.');
        }
        if (($terms['opens_at'] && CarbonImmutable::parse($terms['opens_at'])->gt(now())) || ($terms['closes_at'] && CarbonImmutable::parse($terms['closes_at'])->lte(now())) || ! $this->capacity($code, $user->id)) {
            $this->fail();
        }
        $base = $course->price;
        $discount = $terms['kind'] === 'fixed' ? $terms['value'] : intdiv($base * $terms['value'], 1000) * 10;
        if ($discount < 10 || $discount >= $base) {
            $this->fail();
        }

        $schedule = app(DiscountedInstallmentSchedule::class)->forQuote($cohort, $base, $base - $discount, $plan);

        return ['code' => $code, 'version' => $version, 'definition' => $definition, 'payment_plan' => $plan, 'schedule' => $schedule, 'base_amount' => $base, 'discount_amount' => $discount, 'final_amount' => $base - $discount];
    }

    public function recordLocked(Enrollment $enrollment, array $quote): void
    {
        if (! $enrollment->expires_at || $enrollment->amount !== $quote['final_amount'] || ! in_array($enrollment->payment_plan, ['full', 'installments'], true) || $enrollment->organization_license_id) {
            $this->fail();
        }
        $schedule = app(DiscountedInstallmentSchedule::class)->validateFrozen($quote['schedule'], $quote['base_amount'], $quote['final_amount'], $enrollment->payment_plan);
        if ($quote['payment_plan'] !== $enrollment->payment_plan || ! app(DiscountedInstallmentSchedule::class)->matchesInvoices($enrollment, $schedule)) {
            $this->fail();
        }
        $definition = ['schema' => 2, 'discount_version_id' => $quote['version']->id, 'code_definition' => $quote['definition'], 'enrollment_id' => $enrollment->id, 'billing_version' => $enrollment->billing_version, 'user_id' => $enrollment->user_id, 'base_amount' => $quote['base_amount'], 'discount_amount' => $quote['discount_amount'], 'final_amount' => $quote['final_amount'], 'held_until' => $enrollment->expires_at->copy()->utc()->toIso8601String(), 'payment_plan' => $enrollment->payment_plan, 'schedule_policy' => DiscountedInstallmentSchedule::POLICY, 'schedule' => $schedule];
        $redemption = EnrollmentDiscountRedemption::create(['course_discount_code_id' => $quote['code']->id, 'course_discount_version_id' => $quote['version']->id, 'enrollment_id' => $enrollment->id, 'user_id' => $enrollment->user_id, 'billing_version' => $enrollment->billing_version, 'base_amount' => $quote['base_amount'], 'discount_amount' => $quote['discount_amount'], 'final_amount' => $quote['final_amount'], 'quote_definition' => $definition, 'quote_hash' => $this->hash($definition), 'held_until' => $enrollment->expires_at]);
        $enrollment->update(['current_discount_redemption_id' => $redemption->id]);
    }

    public function hasDiscount(Enrollment $enrollment): bool
    {
        return $enrollment->current_discount_redemption_id !== null || EnrollmentDiscountRedemption::where('enrollment_id', $enrollment->id)->where('billing_version', $enrollment->billing_version)->exists();
    }

    private function source(Enrollment $enrollment): ?EnrollmentDiscountRedemption
    {
        if ($enrollment->current_discount_redemption_id === null) {
            return null;
        }
        try {
            $row = EnrollmentDiscountRedemption::with('code', 'version')->find($enrollment->current_discount_redemption_id);
            if (! $row || $row->enrollment_id !== $enrollment->id || $row->billing_version !== $enrollment->billing_version || $row->user_id !== $enrollment->user_id || $row->final_amount !== $enrollment->amount || ! in_array($enrollment->payment_plan, ['full', 'installments'], true) || $enrollment->organization_license_id || $row->code?->course_id !== $enrollment->course_id) {
                return null;
            }
            $version = $this->validVersion($row->code, $row->version);
            if ($version === null) {
                return null;
            }
            $quote = $row->quote_definition;
            if (! is_array($quote) || ! in_array($quote['schema'] ?? null, [1, 2], true) || ! in_array($enrollment->payment_plan, $version['terms']['payment_plans'] ?? ['full'], true)) {
                return null;
            }
            $expected = ['schema' => $quote['schema'], 'discount_version_id' => $row->course_discount_version_id, 'code_definition' => $version, 'enrollment_id' => $row->enrollment_id, 'billing_version' => $row->billing_version, 'user_id' => $row->user_id, 'base_amount' => $row->base_amount, 'discount_amount' => $row->discount_amount, 'final_amount' => $row->final_amount, 'held_until' => $row->held_until->copy()->utc()->toIso8601String()];
            if ($quote['schema'] === 1) {
                $invoices = $enrollment->installments()->where('billing_version', $enrollment->billing_version)->whereNull('voided_at')->get();
                if ($version['schema'] !== 1 || $enrollment->payment_plan !== 'full' || $invoices->count() !== 1 || (int) $invoices->first()->sequence !== 1 || $invoices->first()->amount !== $row->final_amount) {
                    return null;
                }
            } else {
                $schedule = app(DiscountedInstallmentSchedule::class)->validateFrozen($quote['schedule'] ?? [], $row->base_amount, $row->final_amount, $enrollment->payment_plan);
                if (! app(DiscountedInstallmentSchedule::class)->matchesInvoices($enrollment, $schedule)) {
                    return null;
                }
                $expected = [...$expected, 'payment_plan' => $enrollment->payment_plan, 'schedule_policy' => DiscountedInstallmentSchedule::POLICY, 'schedule' => $schedule];
            }
            $discount = $version['terms']['kind'] === 'fixed' ? $version['terms']['value'] : intdiv($row->base_amount * $version['terms']['value'], 1000) * 10;
            if ($quote !== $expected || ! hash_equals($row->quote_hash, $this->hash($quote)) || $row->discount_amount !== $discount || $discount < 10 || $row->final_amount <= 0 || $row->base_amount - $discount !== $row->final_amount) {
                return null;
            }

            return $row;
        } catch (Throwable) {
            return null;
        }
    }

    public function reusable(Enrollment $enrollment, ?string $requested): void
    {
        $hasDiscount = $this->hasDiscount($enrollment);
        $source = $hasDiscount ? $this->source($enrollment) : null;
        if (($hasDiscount && ! $source) || ($requested !== null && $requested !== $source?->code->code)) {
            $this->fail('کد یا مبلغ این رزرو قابل تغییر نیست؛ شرایط نسخه ثبت‌شده را از بخش مالی ببینید.');
        }
    }

    /** Capture callers already hold cohort/enrollment/invoice/accounts/payment; keep coupon locked through allocation. */
    public function allocationReason(Enrollment $enrollment): ?string
    {
        if (! $this->hasDiscount($enrollment)) {
            return null;
        }
        $hint = EnrollmentDiscountRedemption::find($enrollment->current_discount_redemption_id);
        $code = $hint ? CourseDiscountCode::whereKey($hint->course_discount_code_id)->lockForUpdate()->first() : null;
        $source = $code ? $this->source($enrollment) : null;
        if (! $source) {
            return 'discount_source_invalid';
        }
        if ($this->claims($code)->whereKey($source->id)->exists()) {
            return null;
        }

        return $this->capacity($code, $enrollment->user_id, $source->id) ? null : 'discount_capacity_unavailable';
    }

    public function summary(Enrollment $enrollment): ?array
    {
        $source = $this->source($enrollment);

        return $source ? ['code' => $source->code->code, 'version' => $source->version->number, 'payment_plan' => $enrollment->payment_plan, 'schedule' => $source->quote_definition['schedule'] ?? null, ...$source->only('base_amount', 'discount_amount', 'final_amount')] : null;
    }
}
