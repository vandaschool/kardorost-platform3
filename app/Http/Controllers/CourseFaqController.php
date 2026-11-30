<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseFaq;
use App\Services\CourseFaqs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CourseFaqController extends Controller
{
    public function index(): Response
    {
        $courses = Course::latest('id')->paginate(15, ['id', 'title', 'is_published']);
        $faqs = CourseFaq::whereIn('course_id', $courses->pluck('id'))->get(['course_id', 'current_version', 'available'])->keyBy('course_id');
        $courses->through(fn ($course) => [...$course->only('id', 'title', 'is_published'), 'faq' => $faqs->get($course->id)?->only('current_version', 'available')]);

        return Inertia::render('AdminCourseFaqs', ['courses' => $courses]);
    }

    public function show(Request $request, Course $course, CourseFaqs $service): Response
    {
        $data = $request->validate(['version' => 'nullable|integer|min:1|max:1000000', 'versions_page' => 'nullable|integer|min:1|max:1000000', 'withdrawals_page' => 'nullable|integer|min:1|max:1000000']);
        $faq = CourseFaq::where('course_id', $course->id)->first();
        $current = $faq?->publications()->where('number', $faq->current_version)->first();
        $historical = isset($data['version']) ? $faq?->publications()->where('number', $data['version'])->first() : null;
        abort_if(isset($data['version']) && ! $historical, 404);

        return Inertia::render('CourseFaqEditor', [
            'course' => $course->only('id', 'title', 'slug', 'is_published'),
            'faq' => $faq ? [...$faq->only('revision', 'current_version', 'available'), 'draft' => $service->draft($faq)] : null,
            'currentItems' => $faq ? $service->publicationItems($faq, $current) : null,
            'history' => $historical ? ['number' => $historical->number, 'items' => $service->publicationItems($faq, $historical)] : null,
            'versions' => $faq?->publications()->latest('number')->paginate(10, ['number', 'published_at'], 'versions_page')->withQueryString(),
            'withdrawals' => $faq?->withdrawals()->latest('faq_revision')->paginate(20, ['faq_revision', 'public_version', 'reason', 'created_at'], 'withdrawals_page')->through(fn ($row) => $row->only('faq_revision', 'public_version', 'reason', 'created_at'))->withQueryString(),
        ]);
    }

    public function save(Request $request, Course $course, CourseFaqs $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:0|max:1000000000', 'items' => 'present|array|max:20']);
        $service->save($request->user(), $course, (int) $data['revision'], $data['items']);

        return back()->with('success', 'پیش‌نویس خصوصی ذخیره شد؛ متن عمومی با ذخیره عوض نمی‌شود.');
    }

    public function publish(Request $request, Course $course, CourseFaqs $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1|max:1000000000', 'reviewed' => 'required|accepted']);
        $service->publish($request->user(), $course, (int) $data['revision'], true);

        return back()->with('success', 'نسخه بررسی‌شده منتشر شد؛ نمایش آن به انتشار خود دوره هم وابسته است.');
    }

    public function availability(Request $request, Course $course, CourseFaqs $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1|max:1000000000', 'available' => 'required|boolean', 'reviewed' => 'nullable|boolean', 'reason' => 'nullable|string|max:2000']);
        $service->availability($request->user(), $course, (int) $data['revision'], (bool) $data['available'], (bool) ($data['reviewed'] ?? false), $data['reason'] ?? null);

        return back()->with('success', 'وضعیت نمایش ثبت شد؛ نسخه‌های منتشرشده محفوظ‌اند.');
    }
}
