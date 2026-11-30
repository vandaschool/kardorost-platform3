<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\CohortManagementChange;
use App\Models\CohortManagementState;
use App\Models\Course;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class CohortManagement
{
    private function fail(string $message = 'مشخصات یا نسخه نوبت تغییر کرده است؛ صفحه را تازه و دوباره بررسی کنید.'): never
    {
        throw ValidationException::withMessages(['cohort' => $message]);
    }

    private function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function source(Cohort $cohort): array
    {
        return ['schema' => 1, 'course_id' => (int) $cohort->course_id, 'cohort_id' => $cohort->id, 'title' => $cohort->title, 'format' => $cohort->format, 'capacity' => (int) $cohort->capacity, 'starts_at' => $cohort->starts_at?->copy()->utc()->toIso8601String(), 'registration_open' => $cohort->registration_open];
    }

    public function fingerprint(Cohort $cohort): string
    {
        return $this->hash($this->source($cohort));
    }

    private function fields(array $fields): array
    {
        Validator::make($fields, ['title' => 'required|string|min:3|max:150', 'format' => 'required|in:live,recorded,hybrid', 'capacity' => 'required|integer|between:1,10000', 'starts_at' => 'present|nullable|string|date', 'registration_open' => 'required|boolean'])->validate();
        if (! mb_check_encoding($fields['title'], 'UTF-8') || mb_strlen(trim($fields['title'])) < 3 || preg_match('/[\x00-\x1F\x7F]/u', $fields['title'])) {
            $this->fail('عنوان نوبت باید متن تک‌خطی معتبر باشد.');
        }
        $start = $fields['starts_at'] === null ? null : CarbonImmutable::parse($fields['starts_at'])->utc();
        if ($start && ($start->year < 1900 || $start->year > 2200 || $start->toIso8601String() !== $fields['starts_at'])) {
            $this->fail('زمان شروع باید تاریخ معتبر با منطقه زمانی مشخص باشد.');
        }

        return ['title' => trim($fields['title']), 'format' => $fields['format'], 'capacity' => (int) $fields['capacity'], 'starts_at' => $start?->toIso8601String(), 'registration_open' => (bool) $fields['registration_open']];
    }

    private function storedFields(array $fields): array
    {
        return [...$fields, 'starts_at' => $fields['starts_at'] === null ? null : CarbonImmutable::parse($fields['starts_at'])->setTimezone(config('app.timezone'))];
    }

    private function record(User $actor, Cohort $cohort, CohortManagementState $state, string $action, ?array $before): void
    {
        $after = $this->source($cohort);
        $state->changes()->create(['number' => $state->revision, 'action' => $action, 'before_definition' => $before, 'after_definition' => $after, 'before_hash' => $before === null ? null : $this->hash($before), 'after_hash' => $this->hash($after), 'actor_id' => $actor->id, 'recorded_at' => now()->startOfSecond()]);
        AuditEvent::create(['actor_id' => $actor->id, 'action' => 'cohort.management_'.$action, 'subject_type' => 'cohort', 'subject_id' => $cohort->id, 'metadata' => ['revision' => $state->revision, 'changed_fields' => array_keys(array_filter($after, fn ($value, $key) => $before === null || ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH))]]);
    }

    public function create(User $actor, Course $course, string $requestKey, array $fields, bool $reviewed): Cohort
    {
        Validator::make(['request_key' => $requestKey], ['request_key' => 'required|uuid'])->validate();
        try {
            return DB::transaction(function () use ($actor, $course, $requestKey, $fields, $reviewed): Cohort {
                $course = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
                $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
                $fields = $this->fields($fields);
                if (! $reviewed) {
                    $this->fail('بررسی صریح مشخصات و ظرفیت نوبت تازه لازم است.');
                }
                $keyHash = hash('sha256', strtolower($requestKey));
                $payloadHash = $this->hash(['course_id' => $course->id, 'actor_id' => $actor->id, 'fields' => $fields]);
                $existing = CohortManagementState::where('creation_key_hash', $keyHash)->first();
                if ($existing) {
                    if (! hash_equals($existing->creation_payload_hash ?? '', $payloadHash)) {
                        $this->fail('این درخواست قبلاً با مشخصات دیگری استفاده شده است.');
                    }

                    return Cohort::findOrFail($existing->cohort_id);
                }
                $cohort = Cohort::create(['course_id' => $course->id, ...$this->storedFields($fields), 'installment_enabled' => false, 'manual_payment_enabled' => false])->fresh();
                $state = CohortManagementState::create(['cohort_id' => $cohort->id, 'revision' => 1, 'creation_key_hash' => $keyHash, 'creation_payload_hash' => $payloadHash]);
                $this->record($actor, $cohort, $state, 'created', null);

                return $cohort;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $this->fail('این درخواست ساخت هم‌زمان استفاده شده است؛ فهرست نوبت‌ها را تازه کنید.');
        }
    }

    public function update(User $actor, Cohort $cohort, int $revision, string $fingerprint, array $fields, bool $reviewed): void
    {
        DB::transaction(function () use ($actor, $cohort, $revision, $fingerprint, $fields, $reviewed): void {
            $courseId = Cohort::whereKey($cohort->id)->value('course_id');
            $course = Course::whereKey($courseId)->sharedLock()->firstOrFail();
            $cohort = Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $cohort->course_id === $course->id, 409);
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $state = CohortManagementState::where('cohort_id', $cohort->id)->lockForUpdate()->first();
            if (($state?->revision ?? 0) !== $revision || ! hash_equals($this->fingerprint($cohort), $fingerprint)) {
                $this->fail();
            }
            $fields = $this->fields($fields);
            if (! $reviewed) {
                $this->fail('بررسی صریح مشخصات و ظرفیت همین نوبت لازم است.');
            }
            $before = $this->source($cohort);
            if ([...$before, ...$fields] === $before) {
                $this->fail('تغییری برای ثبت وجود ندارد.');
            }
            $capacity = app(CohortCapacity::class);
            if ($fields['capacity'] < $capacity->occupied($cohort) + $capacity->reserved($cohort)) {
                $this->fail('ظرفیت تازه از ثبت‌نام فعال، رزرو معتبر و صندلی سازمانی تعهدشده کمتر است.');
            }
            $state = $state ? tap($state, fn ($row) => $row->update(['revision' => $revision + 1])) : CohortManagementState::create(['cohort_id' => $cohort->id, 'revision' => 1]);
            $cohort->update($this->storedFields($fields));
            $this->record($actor, $cohort->fresh(), $state, 'updated', $before);
        }, 3);
    }

    public function history(CohortManagementState $state, CohortManagementChange $change): ?array
    {
        try {
            if ($change->cohort_management_state_id !== $state->id || $change->number < 1 || $change->number > $state->revision || ! $change->recorded_at || $change->recorded_at->isFuture() || ! in_array($change->action, ['created', 'updated'], true)) {
                return null;
            }
            $courseId = (int) Cohort::whereKey($state->cohort_id)->value('course_id');
            $result = [];
            foreach (['before', 'after'] as $side) {
                $definition = $change->{$side.'_definition'};
                if ($definition === null && $side === 'before' && $change->action === 'created' && $change->number === 1 && $change->before_hash === null) {
                    $result[$side] = null;

                    continue;
                }
                if (! is_array($definition) || ! hash_equals($change->{$side.'_hash'} ?? '', $this->hash($definition)) || ($definition['schema'] ?? null) !== 1 || ($definition['cohort_id'] ?? null) !== $state->cohort_id || ($definition['course_id'] ?? null) !== $courseId) {
                    return null;
                }
                Validator::make($definition, ['title' => 'required|string|max:255', 'format' => 'required|in:live,recorded,hybrid', 'capacity' => 'required|integer|min:1', 'starts_at' => 'present|nullable|string|date', 'registration_open' => 'required|boolean'])->validate();
                $core = array_intersect_key($definition, array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
                if (! mb_check_encoding($core['title'], 'UTF-8') || ! is_int($core['capacity']) || ! is_bool($core['registration_open']) || ($side === 'after' && $core !== $this->fields($core)) || $definition !== ['schema' => 1, 'course_id' => $definition['course_id'], 'cohort_id' => $state->cohort_id, ...$core]) {
                    return null;
                }
                $result[$side] = $definition;
            }
            if ($result['before'] && ($change->action !== 'updated' || $result['before']['course_id'] !== $result['after']['course_id'])) {
                return null;
            }

            return ['number' => $change->number, 'action' => $change->action, 'recorded_at' => $change->recorded_at, ...$result];
        } catch (Throwable) {
            return null;
        }
    }
}
