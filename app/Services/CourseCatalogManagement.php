<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCatalogChange;
use App\Models\CourseCatalogState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class CourseCatalogManagement
{
    private function fail(string $message = 'مشخصات دوره یا نسخه فرم تغییر کرده است؛ صفحه را تازه و دوباره بررسی کنید.'): never
    {
        throw ValidationException::withMessages(['course' => $message]);
    }

    public function source(Course $course): array
    {
        return ['schema' => 1, 'course_id' => $course->id, 'slug' => $course->slug, 'title' => $course->title, 'description' => $course->description, 'stage' => (int) $course->stage, 'price' => $course->price, 'is_published' => $course->is_published];
    }

    private function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function fingerprint(Course $course): string
    {
        return $this->hash($this->source($course));
    }

    private function fields(array $fields): array
    {
        Validator::make($fields, ['title' => 'required|string|min:3|max:150', 'description' => 'required|string|min:3|max:5000', 'stage' => 'required|integer|between:1,3', 'price' => 'required|integer|min:0|max:10000000000', 'is_published' => 'required|boolean'])->validate();
        if (! mb_check_encoding($fields['title'], 'UTF-8') || ! mb_check_encoding($fields['description'], 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/u', $fields['title']) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $fields['description']) || mb_strlen(trim($fields['title'])) < 3 || mb_strlen(trim($fields['description'])) < 3 || (int) $fields['price'] % 10 !== 0) {
            $this->fail('عنوان تک‌خطی و توضیح معتبر لازم است؛ قیمت باید تومان کامل و نامنفی باشد.');
        }

        return ['title' => trim($fields['title']), 'description' => trim($fields['description']), 'stage' => (int) $fields['stage'], 'price' => (int) $fields['price'], 'is_published' => (bool) $fields['is_published']];
    }

    public function update(User $actor, Course $course, int $revision, string $fingerprint, array $fields, bool $reviewed, bool $priceReviewed = false): void
    {
        DB::transaction(function () use ($actor, $course, $revision, $fingerprint, $fields, $reviewed, $priceReviewed): void {
            $course = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $state = CourseCatalogState::where('course_id', $course->id)->lockForUpdate()->first();
            if (($state?->revision ?? 0) !== $revision || ! hash_equals($this->fingerprint($course), $fingerprint)) {
                $this->fail();
            }
            $fields = $this->fields($fields);
            if (! $reviewed) {
                $this->fail('بررسی صریح مشخصات و وضعیت انتشار همین دوره لازم است.');
            }
            $before = $this->source($course);
            $after = [...$before, ...$fields];
            if ($before === $after) {
                $this->fail('تغییری برای ثبت وجود ندارد.');
            }
            if ($course->price !== $fields['price']) {
                if (! $priceReviewed) {
                    $this->fail('تأیید جداگانه تغییر قیمت فقط برای خرید تازه لازم است؛ قرارداد قبلی تغییر نمی‌کند.');
                }
                if (Cohort::where('course_id', $course->id)->where('installment_enabled', true)->exists()) {
                    $this->fail('پیش از تغییر قیمت، برنامه اقساط فعال نوبت‌های این دوره را از تنظیمات مالی غیرفعال کنید؛ اقساط صادرشده قبلی محفوظ می‌مانند.');
                }
            }
            if (! $state) {
                $state = CourseCatalogState::create(['course_id' => $course->id, 'revision' => $revision + 1]);
            } else {
                $state->update(['revision' => $revision + 1]);
            }
            $state->changes()->create(['number' => $revision + 1, 'before_definition' => $before, 'after_definition' => $after, 'before_hash' => $this->hash($before), 'after_hash' => $this->hash($after), 'actor_id' => $actor->id, 'recorded_at' => now()->startOfSecond()]);
            $course->update($fields);
            $changed = array_keys(array_filter($fields, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'course.catalog_updated', 'subject_type' => 'course', 'subject_id' => $course->id, 'metadata' => ['revision' => $revision + 1, 'changed_fields' => $changed]]);
        }, 3);
    }

    public function history(CourseCatalogState $state, CourseCatalogChange $change): ?array
    {
        try {
            if ($change->course_catalog_state_id !== $state->id || $change->number < 1 || $change->number > $state->revision || ! $change->recorded_at || $change->recorded_at->isFuture()) {
                return null;
            }
            $result = [];
            foreach (['before', 'after'] as $side) {
                $definition = $change->{$side.'_definition'};
                if (! is_array($definition) || ! hash_equals($change->{$side.'_hash'}, $this->hash($definition)) || ($definition['schema'] ?? null) !== 1 || ($definition['course_id'] ?? null) !== $state->course_id || ! is_string($definition['slug'] ?? null) || $definition['slug'] === '') {
                    return null;
                }
                Validator::make($definition, ['title' => 'required|string|max:150', 'description' => 'required|string|max:5000', 'stage' => 'required|integer|between:1,3', 'price' => 'required|integer|min:0|max:10000000000', 'is_published' => 'required|boolean'])->validate();
                $core = array_intersect_key($definition, array_flip(['title', 'description', 'stage', 'price', 'is_published']));
                if (! mb_check_encoding($core['title'], 'UTF-8') || ! mb_check_encoding($core['description'], 'UTF-8') || ! is_int($core['stage']) || ! is_int($core['price']) || ! is_bool($core['is_published']) || $core['price'] % 10 !== 0 || ($side === 'after' && $core !== $this->fields($core))) {
                    return null;
                }
                if ($definition !== ['schema' => 1, 'course_id' => $state->course_id, 'slug' => $definition['slug'], ...$core]) {
                    return null;
                }
                $result[$side] = $definition;
            }
            if ($result['before']['slug'] !== $result['after']['slug']) {
                return null;
            }

            return ['number' => $change->number, 'recorded_at' => $change->recorded_at, ...$result];
        } catch (Throwable) {
            return null;
        }
    }
}
