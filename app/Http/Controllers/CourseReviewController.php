<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseReview;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CourseReviews;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class CourseReviewController extends Controller
{
    private function role(User $user): string
    {
        return $user->hasRole('admin') ? 'admin' : ($user->hasRole('student') ? 'student' : ($user->hasRole('coach') ? 'coach' : 'org_admin'));
    }

    private function fields(?Model $model, string $attribute): ?array
    {
        try {
            $definition = $model?->getAttribute($attribute);

            return is_array($definition) ? array_intersect_key($definition, array_flip(['display_name', 'rating', 'body'])) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function text(Model $model, string $attribute): ?string
    {
        try {
            $value = $model->getAttribute($attribute);

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function data(CourseReview $review): array
    {
        $review->loadMissing('currentPublication', 'latestSubmission.enrollment');
        $publication = $review->currentPublication;
        $submission = $review->latestSubmission;

        return [...$review->only('id', 'revision', 'state', 'public_enabled', 'current_version'), 'draft' => $this->fields($review, 'draft'), 'published' => $publication && $publication->course_review_id === $review->id ? [...$publication->only('number', 'published_at'), 'definition' => $this->fields($publication, 'definition')] : null, 'submission' => $submission && $submission->course_review_id === $review->id ? [...$submission->only('id', 'review_revision', 'status', 'consented_at', 'reviewed_at'), 'definition' => $this->fields($submission, 'definition'), 'note' => $this->text($submission, 'note'), 'source_active' => $submission->enrollment?->status === 'active'] : null];
    }

    private function history(CourseReview $review): array
    {
        return ['submissions' => $review->submissions()->latest('id')->paginate(10, ['*'], 'submissions_page')->through(fn ($row) => [...$row->only('review_revision', 'status', 'consented_at', 'reviewed_at', 'created_at'), 'definition' => $this->fields($row, 'definition'), 'note' => $this->text($row, 'note')]), 'publications' => $review->publications()->latest('number')->paginate(10, ['*'], 'publications_page')->through(fn ($row) => [...$row->only('number', 'published_at'), 'definition' => $this->fields($row, 'definition')]), 'withdrawals' => $review->withdrawals()->latest('id')->limit(20)->get()->map(fn ($row) => ['by_owner' => $row->actor_id === $review->user_id, 'reason' => $this->text($row, 'reason'), 'created_at' => $row->created_at])];
    }

    public function index(Request $request): Response
    {
        $user = $request->user()->fresh();
        $canStart = $user->phone_verified_at && $user->hasRole('student');
        $courses = Course::where(function ($query) use ($user, $canStart): void {
            $query->whereIn('id', Enrollment::where('user_id', $user->id)->where('status', 'active')->when(! $canStart, fn ($rows) => $rows->whereRaw('1=0'))->select('course_id'))
                ->orWhereIn('id', CourseReview::where('user_id', $user->id)->select('course_id'));
        })->latest('id')->paginate(15, ['id', 'title', 'slug', 'is_published']);
        $reviews = CourseReview::where('user_id', $user->id)->whereIn('course_id', $courses->getCollection()->pluck('id'))->get(['course_id', 'state', 'public_enabled'])->keyBy('course_id');
        $courses->through(fn ($course) => [...$course->only('id', 'title', 'slug', 'is_published'), 'review' => $reviews->get($course->id)?->only('state', 'public_enabled')]);

        return Inertia::render('CourseReviews', ['courses' => $courses, 'role' => $this->role($user)]);
    }

    public function own(Request $request, Course $course, CourseReviews $service): Response
    {
        $request->validate(['submissions_page' => 'nullable|integer|min:1|max:1000000', 'publications_page' => 'nullable|integer|min:1|max:1000000']);
        $user = $request->user()->fresh();
        $review = CourseReview::where('user_id', $user->id)->where('course_id', $course->id)->first();
        $canEdit = $service->eligible($user, $course);
        abort_unless($canEdit || $review, 403);

        return Inertia::render('CourseReviewEditor', ['course' => $course->only('id', 'title', 'slug', 'is_published'), 'review' => $review ? $this->data($review) : null, 'can_edit' => $canEdit, 'public_consent' => CourseReviews::PUBLIC_CONSENT, 'history' => $review ? $this->history($review) : null, 'role' => $this->role($user)]);
    }

    public function save(Request $request, Course $course, CourseReviews $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:0', 'definition' => 'required|array']);
        $service->save($request->user(), $course, $data['definition'], (int) $data['revision']);

        return redirect()->route('course-reviews.own', $course)->with('success', 'پیش‌نویس خصوصی ذخیره شد؛ نسخه عمومی قبلی تغییر نکرد.');
    }

    private function ownerReview(Request $request, Course $course): CourseReview
    {
        return CourseReview::where('user_id', $request->user()->id)->where('course_id', $course->id)->firstOrFail();
    }

    public function submit(Request $request, Course $course, CourseReviews $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'public_consent' => 'required|accepted']);
        $service->submit($request->user(), $this->ownerReview($request, $course), (int) $data['revision'], true);

        return back()->with('success', 'همین نسخه با رضایت شما برای بررسی مدیریت ثبت شد.');
    }

    public function ownWithdraw(Request $request, Course $course, CourseReviews $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'reason' => 'nullable|string|max:2000']);
        $service->withdraw($request->user(), $this->ownerReview($request, $course), (int) $data['revision'], $data['reason'] ?? null);

        return back()->with('success', 'نمایش عمومی و بررسی در انتظار این نظر بسته شدند؛ سوابق محفوظ است.');
    }

    public function admin(Request $request, CourseReviews $service, ?CourseReview $review = null): Response
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $data = $request->validate(['state' => 'nullable|in:all,draft,submitted,approved,rejected', 'submissions_page' => 'nullable|integer|min:1|max:1000000', 'publications_page' => 'nullable|integer|min:1|max:1000000']);
        $state = $data['state'] ?? 'submitted';
        $rows = CourseReview::with('owner:id,name,phone', 'course:id,title')->when($state !== 'all', fn ($query) => $query->where('state', $state))->latest('id')->paginate(15)->appends(['state' => $state])->through(fn ($row) => [...$row->only('id', 'state', 'revision', 'public_enabled'), 'owner' => $row->owner->only('name', 'phone'), 'course' => $row->course->only('title')]);

        return Inertia::render('AdminCourseReviews', ['reviews' => $rows, 'state' => $state, 'selected' => $review ? [...$this->data($review), 'owner' => $review->owner->only('name', 'phone'), 'course' => $review->course->only('id', 'title', 'slug', 'is_published')] : null, 'eligible' => $review ? $service->eligible($review->owner, $review->course) : false, 'history' => $review ? $this->history($review) : null]);
    }

    public function review(Request $request, CourseReview $review, CourseReviews $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'action' => 'required|in:publish,reject', 'reviewed' => 'exclude_unless:action,publish|required|accepted', 'note' => 'required_if:action,reject|nullable|string|min:3|max:2000']);
        $service->review($request->user(), $review, (int) $data['revision'], $data['action'], $data['note'] ?? null, (bool) ($data['reviewed'] ?? false));

        return back()->with('success', 'نتیجه بررسی همین نسخه ثبت شد.');
    }

    public function adminWithdraw(Request $request, CourseReview $review, CourseReviews $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'reason' => 'required|string|min:3|max:2000']);
        $service->withdraw($request->user(), $review, (int) $data['revision'], $data['reason']);

        return back()->with('success', 'نمایش عمومی و بررسی در انتظار این نظر بسته شدند.');
    }
}
