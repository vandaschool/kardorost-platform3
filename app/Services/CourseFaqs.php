<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Course;
use App\Models\CourseFaq;
use App\Models\CourseFaqPublication;
use App\Models\CourseFaqWithdrawal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class CourseFaqs
{
    private function fail(string $message = 'نسخه یا وضعیت پرسش‌های متداول تغییر کرده است؛ صفحه را تازه کنید.'): never
    {
        throw ValidationException::withMessages(['faq' => $message]);
    }

    /** @return list<array{question: string, answer: string}> */
    private function fields(array $items, bool $allowEmpty): array
    {
        Validator::make(['items' => $items], ['items' => 'present|array|max:20', 'items.*.question' => 'required|string|min:3|max:300', 'items.*.answer' => 'required|string|min:3|max:4000'], [], ['items' => 'پرسش‌ها', 'items.*.question' => 'پرسش', 'items.*.answer' => 'پاسخ'])->validate();
        if (! array_is_list($items) || (! $allowEmpty && $items === [])) {
            $this->fail('برای انتشار، دست‌کم یک پرسش و پاسخ معتبر لازم است؛ برای بستن نمایش از گزینه مربوط استفاده کنید.');
        }
        $result = [];
        $seen = [];
        foreach ($items as $item) {
            if (! mb_check_encoding($item['question'], 'UTF-8') || ! mb_check_encoding($item['answer'], 'UTF-8')) {
                $this->fail('متن پرسش و پاسخ باید معتبر باشد.');
            }
            if (preg_match('/[\x00-\x1F\x7F]/u', $item['question']) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $item['answer'])) {
                $this->fail('متن پرسش و پاسخ نباید نویسه کنترلی نامعتبر داشته باشد.');
            }
            $question = trim($item['question']);
            $answer = trim($item['answer']);
            $key = mb_strtolower($question);
            if (mb_strlen($question) < 3 || mb_strlen($answer) < 3 || preg_match('/[\x00-\x1F\x7F]/u', $question) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $answer) || in_array($key, $seen, true)) {
                $this->fail('پرسش‌ها باید یکتا، تک‌خطی و دارای پاسخ معتبر باشند.');
            }
            $seen[] = $key;
            $result[] = ['question' => $question, 'answer' => $answer];
        }

        return $result;
    }

    private function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function locked(User $actor, Course $course, int $revision, bool $allowMissing = false): array
    {
        $course = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
        $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
        $faq = CourseFaq::where('course_id', $course->id)->lockForUpdate()->first();
        if (($faq?->revision ?? 0) !== $revision || (! $faq && ! $allowMissing)) {
            $this->fail();
        }

        return [$actor, $course, $faq];
    }

    private function audit(User $actor, CourseFaq $faq, string $action): void
    {
        AuditEvent::create(['actor_id' => $actor->id, 'action' => 'course_faq.'.$action, 'subject_type' => 'course_faq', 'subject_id' => $faq->id, 'metadata' => ['revision' => $faq->revision, 'version' => $faq->current_version, 'available' => $faq->available]]);
    }

    public function save(User $actor, Course $course, int $revision, array $items): CourseFaq
    {
        return DB::transaction(function () use ($actor, $course, $revision, $items) {
            [$actor, $course, $faq] = $this->locked($actor, $course, $revision, true);
            $items = $this->fields($items, true);
            if ($faq) {
                $encrypted = (new CourseFaq)->fill(['draft' => $items])->getAttributes()['draft'];
                DB::table('course_faqs')->where('id', $faq->id)->update(['draft' => $encrypted, 'revision' => $revision + 1, 'updated_at' => now()]);
                $faq = $faq->fresh();
            } else {
                $faq = CourseFaq::create(['course_id' => $course->id, 'draft' => $items]);
            }
            $this->audit($actor, $faq, 'draft_saved');

            return $faq;
        }, 3);
    }

    public function draft(?CourseFaq $faq): ?array
    {
        try {
            $items = $faq?->draft;

            return is_array($items) ? $this->fields($items, true) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function publicationItems(CourseFaq $faq, ?CourseFaqPublication $publication): ?array
    {
        try {
            if (! $publication || $publication->course_faq_id !== $faq->id || $publication->number < 1 || $publication->number > $faq->current_version || ! $publication->published_at || $publication->published_at->isFuture()) {
                return null;
            }
            $definition = $publication->definition;
            if (! is_array($definition) || ! is_array($definition['items'] ?? null) || ! hash_equals($publication->content_hash, $this->hash($definition))) {
                return null;
            }
            $items = $this->fields($definition['items'], false);
            if ($definition !== ['schema' => 1, 'faq_id' => $faq->id, 'course_id' => $faq->course_id, 'items' => $items]) {
                return null;
            }

            return $items;
        } catch (Throwable) {
            return null;
        }
    }

    public function publish(User $actor, Course $course, int $revision, bool $reviewed): void
    {
        DB::transaction(function () use ($actor, $course, $revision, $reviewed): void {
            [$actor, $course, $faq] = $this->locked($actor, $course, $revision);
            $items = $this->draft($faq);
            if (! $reviewed || ! $items) {
                $this->fail('متن ذخیره‌شده معتبر و تأیید صریح بررسی همین نسخه لازم است.');
            }
            $definition = ['schema' => 1, 'faq_id' => $faq->id, 'course_id' => $course->id, 'items' => $items];
            $hash = $this->hash($definition);
            $previous = $faq->publications()->where('number', $faq->current_version)->first();
            if ($this->publicationItems($faq, $previous) !== null && hash_equals($previous->content_hash, $hash)) {
                $this->fail('متن نسبت به انتشار قبلی تغییر نکرده است؛ برای بازگرداندن نمایش، همان نسخه را دوباره بررسی و فعال کنید.');
            }
            $next = max($faq->current_version, (int) $faq->publications()->max('number')) + 1;
            $faq->publications()->create(['number' => $next, 'definition' => $definition, 'content_hash' => $hash, 'published_by' => $actor->id, 'published_at' => now()->startOfSecond()]);
            $faq->update(['current_version' => $next, 'available' => true, 'revision' => $revision + 1]);
            $this->audit($actor, $faq, 'published');
        }, 3);
    }

    public function availability(User $actor, Course $course, int $revision, bool $available, bool $reviewed = false, ?string $reason = null): void
    {
        DB::transaction(function () use ($actor, $course, $revision, $available, $reviewed, $reason): void {
            [$actor, $course, $faq] = $this->locked($actor, $course, $revision);
            if ($faq->available === $available || $faq->current_version < 1) {
                $this->fail();
            }
            if ($available) {
                if (! $reviewed || $this->publicationItems($faq, $faq->publications()->where('number', $faq->current_version)->first()) === null) {
                    $this->fail('بررسی صریح همان نسخه منتشرشده معتبر برای بازگرداندن نمایش لازم است.');
                }
            } else {
                $reason = is_string($reason) ? trim($reason) : null;
                Validator::make(['reason' => $reason], ['reason' => 'required|string|min:3|max:2000'], [], ['reason' => 'دلیل بستن نمایش'])->validate();
                CourseFaqWithdrawal::create(['course_faq_id' => $faq->id, 'faq_revision' => $revision + 1, 'public_version' => $faq->current_version, 'actor_id' => $actor->id, 'reason' => $reason]);
            }
            $faq->update(['available' => $available, 'revision' => $revision + 1]);
            $this->audit($actor, $faq, 'availability_changed');
        }, 3);
    }

    /** Optional public widget stays empty for older owned fixtures without this module; administration requires migration. */
    public function publicItems(Course $course): array
    {
        $course = $course->fresh();
        if (! $course?->is_published || ! Schema::hasTable('course_faqs') || ! Schema::hasTable('course_faq_publications')) {
            return [];
        }
        $faq = CourseFaq::where('course_id', $course->id)->where('available', true)->first(['id', 'course_id', 'current_version', 'available']);
        if (! $faq || $faq->current_version < 1) {
            return [];
        }

        return $this->publicationItems($faq, $faq->publications()->where('number', $faq->current_version)->first()) ?? [];
    }
}
