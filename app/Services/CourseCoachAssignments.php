<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Course;
use App\Models\CourseCoachState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CourseCoachAssignments
{
    private function fail(string $message = 'انتخاب مربی یا نسخه فرم تغییر کرده است؛ صفحه را تازه و دوباره بررسی کنید.'): never
    {
        throw ValidationException::withMessages(['coach_id' => $message]);
    }

    public function source(Course $course): array
    {
        return ['schema' => 1, 'course_id' => $course->id, 'coach_id' => $course->coach_id === null ? null : (int) $course->coach_id];
    }

    private function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function fingerprint(Course $course): string
    {
        return $this->hash($this->source($course));
    }

    public function editor(Course $course, ?bool $available = null): array
    {
        $available ??= Schema::hasTable('course_coach_states');
        $state = ! $available ? null : ($course->relationLoaded('coachAssignmentState') ? $course->getRelation('coachAssignmentState') : CourseCoachState::where('course_id', $course->id)->first());

        return ['available' => $available, 'revision' => $state?->revision ?? 0, 'fingerprint' => $this->fingerprint($course)];
    }

    public function assign(User $actor, Course $hint, int $revision, string $fingerprint, ?int $coachId, bool $reviewed): bool
    {
        if (! Schema::hasTable('course_coach_states')) {
            $this->fail('تعیین مربی فعلاً آماده نیست؛ با مدیریت پیگیری کنید.');
        }

        return DB::transaction(function () use ($actor, $hint, $revision, $fingerprint, $coachId, $reviewed) {
            $course = Course::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            $accounts = User::whereIn('id', array_unique(array_filter([$actor->id, $coachId])))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $accounts->get($actor->id);
            abort_unless($actor?->is_active && $actor->hasRole('admin'), 403);
            if (! $reviewed || $revision < 0 || ! preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint)) {
                $this->fail('بررسی صریح انتخاب مربی و نسخه معتبر همین فرم لازم است.');
            }
            $state = CourseCoachState::where('course_id', $course->id)->lockForUpdate()->first();
            if ($state && ($state->revision < 0 || ($state->revision === 0 && $state->last_request_hash !== null) || ($state->revision > 0 && ! preg_match('/\A[a-f0-9]{64}\z/D', (string) $state->last_request_hash)))) {
                $this->fail('سابقه تعیین مربی معتبر نیست؛ با مدیریت پیگیری کنید.');
            }
            $current = $course->coach_id === null ? null : (int) $course->coach_id;
            $requestHash = $this->hash(['schema' => 1, 'actor_id' => $actor->id, 'course_id' => $course->id, 'revision' => $revision, 'fingerprint' => $fingerprint, 'coach_id' => $coachId]);
            if ($current === $coachId && $state?->revision === $revision + 1 && hash_equals((string) $state->last_request_hash, $requestHash)) {
                return false;
            }
            if (($state?->revision ?? 0) !== $revision || ! hash_equals($this->fingerprint($course), $fingerprint)) {
                $this->fail();
            }
            if ($current === $coachId) {
                return false;
            }
            if ($coachId !== null) {
                $coach = $accounts->get($coachId);
                if (! $coach?->is_active || ! $coach->hasRole('coach')) {
                    $this->fail('کاربر انتخاب‌شده باید مربی فعال باشد.');
                }
            }
            if ($state) {
                $state->update(['revision' => $revision + 1, 'last_request_hash' => $requestHash]);
            } else {
                CourseCoachState::create(['course_id' => $course->id, 'revision' => $revision + 1, 'last_request_hash' => $requestHash]);
            }
            $course->update(['coach_id' => $coachId]);
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'course.coach_assigned', 'subject_type' => 'course', 'subject_id' => $course->id, 'metadata' => ['coach_id' => $coachId, 'previous_coach_id' => $current, 'revision' => $revision + 1]]);

            return true;
        }, 3);
    }
}
