<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Course;
use App\Models\CourseReview;
use App\Models\CourseReviewPublication;
use App\Models\CourseReviewSubmission;
use App\Models\CourseReviewWithdrawal;
use App\Models\Enrollment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class CourseReviews
{
    public const PUBLIC_CONSENT = 'نام نمایشی انتخاب‌شده، امتیاز و همین متن پس از بررسی مدیریت در صفحه عمومی این دوره نمایش داده شوند. از انتشار اطلاعاتی که اجازه اشتراک آن‌ها را ندارم خودداری کرده‌ام.';

    private const POLICY = 'active_verified_enrolled_student_course_review_v1';

    private const DEFINITION_KEYS = ['schema', 'review_id', 'owner_id', 'course_id', 'enrollment_id', 'review_revision', 'display_name', 'rating', 'body', 'policy', 'consent_text', 'consented_at'];

    private function fail(string $message = 'نسخه یا وضعیت نظر تغییر کرده است؛ صفحه را تازه کنید.'): never
    {
        throw ValidationException::withMessages(['review' => $message]);
    }

    private function account(User $user): bool
    {
        return $user->is_active && $user->phone_verified_at !== null && $user->hasRole('student');
    }

    public function eligible(User $user, Course $course): bool
    {
        return $this->account($user) && Enrollment::where('user_id', $user->id)->where('course_id', $course->id)->where('status', 'active')->exists();
    }

    /** Course, existing enrollment rows and ordered actors precede review/submission locks. */
    private function locked(User $actor, Course $course, int $ownerId): array
    {
        $course = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
        $enrollments = Enrollment::where('course_id', $course->id)->where('user_id', $ownerId)->orderBy('id')->lockForUpdate()->get();
        $users = User::whereIn('id', [$actor->id, $ownerId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $actor = $users->get($actor->id);
        $owner = $users->get($ownerId);
        abort_unless($actor?->is_active && $owner, 403);

        return [$actor, $owner, $course, $enrollments];
    }

    private function current(CourseReview $hint, Course $course, int $ownerId): CourseReview
    {
        $review = CourseReview::whereKey($hint->id)->lockForUpdate()->firstOrFail();
        if ($review->course_id !== $course->id || $review->user_id !== $ownerId) {
            $this->fail();
        }

        return $review;
    }

    private function fields(array $input): array
    {
        foreach (['display_name', 'body'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                if (! mb_check_encoding($input[$key], 'UTF-8')) {
                    $this->fail('نام نمایش و متن باید معتبر باشند.');
                }
                $input[$key] = trim($input[$key]);
            }
        }
        $data = Validator::make($input, ['display_name' => 'required|string|min:1|max:80', 'rating' => 'required|integer|between:1,5', 'body' => 'required|string|min:3|max:4000'], [], ['display_name' => 'نام نمایشی', 'rating' => 'امتیاز', 'body' => 'متن نظر'])->validate();
        if (preg_match('/[\x00-\x1F\x7F]/u', $data['display_name'])) {
            $this->fail('نام نمایش باید یک متن تک‌خطی باشد.');
        }

        return ['display_name' => $data['display_name'], 'rating' => (int) $data['rating'], 'body' => $data['body']];
    }

    private function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function audit(User $actor, CourseReview $review, string $action): void
    {
        AuditEvent::create(['actor_id' => $actor->id, 'action' => 'course_review.'.$action, 'subject_type' => 'course_review', 'subject_id' => $review->id, 'metadata' => ['revision' => $review->revision, 'public_version' => $review->current_version]]);
    }

    public function save(User $actor, Course $course, array $input, int $revision): CourseReview
    {
        $fields = $this->fields($input);

        return DB::transaction(function () use ($actor, $course, $fields, $revision) {
            [$actor, $owner, $course, $enrollments] = $this->locked($actor, $course, $actor->id);
            abort_unless($this->account($owner) && $enrollments->contains('status', 'active'), 403);
            $review = CourseReview::where('user_id', $owner->id)->where('course_id', $course->id)->lockForUpdate()->first();
            if (($review?->revision ?? 0) !== $revision) {
                $this->fail();
            }
            if (! $review) {
                $review = CourseReview::create(['user_id' => $owner->id, 'course_id' => $course->id, 'draft' => $fields]);
            } else {
                $pending = $review->submissions()->whereKey($review->latest_submission_id)->lockForUpdate()->first();
                if ($pending?->status === 'pending') {
                    $pending->update(['status' => 'withdrawn', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'note' => 'پیش‌نویس تازه جایگزین شد.']);
                }
                $review->update(['draft' => $fields, 'state' => 'draft', 'revision' => $review->revision + 1]);
            }
            $this->audit($actor, $review, 'draft_saved');

            return $review;
        }, 3);
    }

    public function submit(User $actor, CourseReview $hint, int $revision, bool $consented): void
    {
        DB::transaction(function () use ($actor, $hint, $revision, $consented): void {
            [$actor, $owner, $course, $enrollments] = $this->locked($actor, $hint->course, $hint->user_id);
            abort_unless($actor->id === $owner->id && $this->account($owner), 403);
            $enrollment = $enrollments->firstWhere('status', 'active');
            abort_unless($enrollment, 403);
            $review = $this->current($hint, $course, $owner->id);
            if ($review->revision !== $revision || ! in_array($review->state, ['draft', 'rejected'], true)) {
                $this->fail();
            }
            if (! $consented) {
                throw ValidationException::withMessages(['public_consent' => 'رضایت صریح نمایش عمومی همین نسخه لازم است.']);
            }
            $at = CarbonImmutable::now()->startOfSecond();
            $fields = $this->fields($review->draft);
            $definition = ['schema' => 1, 'review_id' => $review->id, 'owner_id' => $owner->id, 'course_id' => $course->id, 'enrollment_id' => $enrollment->id, 'review_revision' => $review->revision, ...$fields, 'policy' => self::POLICY, 'consent_text' => self::PUBLIC_CONSENT, 'consented_at' => $at->utc()->toIso8601String()];
            $submission = CourseReviewSubmission::create(['course_review_id' => $review->id, 'enrollment_id' => $enrollment->id, 'review_revision' => $review->revision, 'definition' => $definition, 'definition_hash' => $this->hash($definition), 'consented_at' => $at]);
            $review->update(['latest_submission_id' => $submission->id, 'state' => 'submitted', 'revision' => $review->revision + 1]);
            $this->audit($actor, $review, 'submitted');
        }, 3);
    }

    /** Validate the consented immutable source before reading public fields or approving a submission. */
    private function submissionDefinition(CourseReview $review, CourseReviewSubmission $submission, array $statuses): ?array
    {
        try {
            if ($submission->course_review_id !== $review->id || ! in_array($submission->status, $statuses, true) || ! $submission->consented_at || $submission->consented_at->isFuture()) {
                return null;
            }
            $enrollment = $submission->enrollment;
            if (! $enrollment || $enrollment->id !== $submission->enrollment_id || $enrollment->course_id !== $review->course_id || $enrollment->user_id !== $review->user_id || $enrollment->status !== 'active') {
                return null;
            }
            $definition = $submission->definition;
            if (! is_array($definition) || array_keys($definition) !== self::DEFINITION_KEYS || ! hash_equals($submission->definition_hash, $this->hash($definition))) {
                return null;
            }
            if ($definition['schema'] !== 1 || $definition['review_id'] !== $review->id || $definition['owner_id'] !== $review->user_id || $definition['course_id'] !== $review->course_id || $definition['enrollment_id'] !== $enrollment->id || $definition['review_revision'] !== $submission->review_revision || $submission->review_revision < 1 || $review->revision <= $submission->review_revision || $definition['policy'] !== self::POLICY || $definition['consent_text'] !== self::PUBLIC_CONSENT || $definition['consented_at'] !== $submission->consented_at->copy()->utc()->toIso8601String()) {
                return null;
            }
            $fields = ['display_name' => $definition['display_name'], 'rating' => $definition['rating'], 'body' => $definition['body']];
            if ($this->fields($fields) !== $fields) {
                return null;
            }

            return $definition;
        } catch (Throwable) {
            return null;
        }
    }

    public function review(User $actor, CourseReview $hint, int $revision, string $action, ?string $note = null, bool $reviewed = false): void
    {
        DB::transaction(function () use ($actor, $hint, $revision, $action, $note, $reviewed): void {
            [$actor, $owner, $course] = $this->locked($actor, $hint->course, $hint->user_id);
            abort_unless($actor->hasRole('admin'), 403);
            $data = Validator::make(['action' => $action, 'note' => $note], ['action' => 'required|in:publish,reject', 'note' => 'required_if:action,reject|nullable|string|min:3|max:2000'])->validate();
            $review = $this->current($hint, $course, $owner->id);
            $submission = $review->submissions()->whereKey($review->latest_submission_id)->lockForUpdate()->first();
            if ($review->revision !== $revision || $review->state !== 'submitted' || $submission?->status !== 'pending') {
                $this->fail();
            }
            $at = CarbonImmutable::now()->startOfSecond();
            if ($action === 'publish') {
                abort_unless($this->account($owner), 403);
                if (! $reviewed) {
                    throw ValidationException::withMessages(['reviewed' => 'بررسی نام نمایش، متن و رضایت همین نسخه لازم است.']);
                }
                $definition = $this->submissionDefinition($review, $submission, ['pending']);
                if ($definition === null) {
                    $this->fail('منبع، رضایت یا ثبت‌نام همین نسخه معتبر نیست؛ صاحب نظر باید نسخه تازه‌ای بفرستد.');
                }
                $number = 1 + (int) $review->publications()->max('number');
                $publication = CourseReviewPublication::create(['course_review_id' => $review->id, 'course_review_submission_id' => $submission->id, 'number' => $number, 'definition' => $definition, 'definition_hash' => $submission->definition_hash, 'consented_at' => $submission->consented_at, 'published_by' => $actor->id, 'published_at' => $at]);
                $review->update(['current_publication_id' => $publication->id, 'current_version' => $number, 'public_enabled' => true, 'public_published_at' => $at, 'state' => 'approved', 'revision' => $review->revision + 1]);
                $submission->update(['status' => 'published']);
            } else {
                $review->update(['state' => 'rejected', 'revision' => $review->revision + 1]);
                $submission->update(['status' => 'rejected']);
            }
            $submission->update(['reviewed_by' => $actor->id, 'reviewed_at' => $at, 'note' => $data['note']]);
            $this->audit($actor, $review, $action === 'publish' ? 'published' : 'rejected');
        }, 3);
    }

    public function withdraw(User $actor, CourseReview $hint, int $revision, ?string $reason = null): void
    {
        DB::transaction(function () use ($actor, $hint, $revision, $reason): void {
            [$actor, $owner, $course] = $this->locked($actor, $hint->course, $hint->user_id);
            $owns = $actor->id === $owner->id;
            abort_unless($owns || $actor->hasRole('admin'), 403);
            Validator::make(['reason' => $reason], ['reason' => $owns ? 'nullable|string|max:2000' : 'required|string|min:3|max:2000'])->validate();
            $review = $this->current($hint, $course, $owner->id);
            if ($review->revision !== $revision || (! $review->public_enabled && $review->state !== 'submitted')) {
                $this->fail();
            }
            $submission = $review->submissions()->whereKey($review->latest_submission_id)->lockForUpdate()->first();
            if ($submission?->status === 'pending') {
                $submission->update(['status' => 'withdrawn', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'note' => $reason ?: 'انصراف صاحب نظر از انتشار.']);
            }
            $review->update(['public_enabled' => false, 'state' => 'draft', 'revision' => $review->revision + 1]);
            CourseReviewWithdrawal::create(['course_review_id' => $review->id, 'actor_id' => $actor->id, 'review_revision' => $review->revision, 'reason' => $reason ?: 'انصراف صاحب نظر از انتشار.']);
            $this->audit($actor, $review, 'withdrawn');
        }, 3);
    }

    /** Only fresh, eager-loaded candidate rows from publicListing reach this projection. */
    private function publicFields(CourseReview $review): ?array
    {
        try {
            $publication = $review->currentPublication;
            $owner = $review->owner;
            if (! $review->public_enabled || ! $owner?->is_active || ! $owner->phone_verified_at || ! $owner->roles->contains('key', 'student') || ! $publication || $publication->id !== $review->current_publication_id || $publication->course_review_id !== $review->id || $publication->number !== $review->current_version || ! $publication->published_at || $publication->published_at->isFuture()) {
                return null;
            }
            $submission = $publication->submission;
            if (! $submission || $publication->course_review_submission_id !== $submission->id || ! $submission->reviewed_at || $publication->published_by !== $submission->reviewed_by || ! $publication->published_at->equalTo($submission->reviewed_at) || ! $publication->consented_at || ! $publication->consented_at->equalTo($submission->consented_at)) {
                return null;
            }
            $definition = $this->submissionDefinition($review, $submission, ['published']);
            if ($definition === null || $publication->definition !== $definition || ! hash_equals($publication->definition_hash, $submission->definition_hash) || ! hash_equals($publication->definition_hash, $this->hash($publication->definition))) {
                return null;
            }

            return ['display_name' => $definition['display_name'], 'rating' => $definition['rating'], 'body' => $definition['body'], 'published_at' => $publication->published_at];
        } catch (Throwable) {
            return null;
        }
    }

    public function publicListing(Course $course, int $page = 1): array
    {
        Validator::make(['page' => $page], ['page' => 'required|integer|min:1|max:1000000'])->validate();
        $course = $course->fresh();
        abort_unless($course?->is_published, 404);
        $items = [];
        $count = 0;
        $sum = 0;
        $query = CourseReview::where('course_id', $course->id)->where('public_enabled', true)->where('current_version', '>', 0)
            ->whereHas('owner', fn ($owner) => $owner->where('is_active', true)->whereNotNull('phone_verified_at')->whereHas('roles', fn ($role) => $role->where('key', 'student')))
            ->whereHas('currentPublication.submission.enrollment', fn ($enrollment) => $enrollment->where('status', 'active'))
            ->with('owner:id,is_active,phone_verified_at', 'owner.roles:id,key', 'currentPublication.submission.enrollment:id,user_id,course_id,status');
        foreach ($query->orderBy('id')->lazy(200) as $review) {
            $fields = $this->publicFields($review);
            if ($fields === null) {
                continue;
            }
            if ($count >= ($page - 1) * 12 && count($items) < 12) {
                $items[] = $fields;
            }
            $sum += $fields['rating'];
            $count++;
        }

        return ['reviews' => new LengthAwarePaginator($items, $count, 12, $page, ['path' => route('public.course', $course->slug, false), 'pageName' => 'reviews_page']), 'review_count' => $count, 'review_mean' => $count ? round($sum / $count, 1) : null];
    }
}
