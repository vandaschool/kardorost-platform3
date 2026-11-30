<?php

namespace App\Http\Controllers;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseDiscountCode;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CourseDiscounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CourseDiscountController extends Controller
{
    public function admin(Request $request, CourseDiscounts $service, ?CourseDiscountCode $discount = null): Response
    {
        $data = $request->validate(['versions_page' => 'nullable|integer|min:1|max:1000000']);
        $codes = CourseDiscountCode::with('course:id,title')->latest('id')->paginate(15)->through(fn ($code) => [...$code->only('id', 'code', 'enabled', 'current_version', 'max_uses', 'per_user_limit'), 'course' => $code->course->only('title'), 'usage' => $service->usage($code)]);

        return Inertia::render('AdminCourseDiscounts', ['codes' => $codes, 'courses' => Course::latest('id')->get(['id', 'title']), 'selected' => $discount ? [...$discount->only('id', 'code', 'course_id', 'revision', 'current_version', 'enabled', 'max_uses', 'per_user_limit', 'draft'), 'course' => $discount->course->only('title'), 'usage' => $service->usage($discount)] : null, 'versions' => $discount ? $discount->versions()->latest('number')->paginate(10, ['number', 'definition', 'published_at'], 'versions_page') : null]);
    }

    public function create(Request $request, CourseDiscounts $service): RedirectResponse
    {
        $data = $request->validate(['course_id' => 'required|integer|exists:courses,id', 'code' => 'required|string|max:32', 'max_uses' => 'required|integer|between:1,1000000', 'per_user_limit' => 'required|integer|between:1,1000']);
        $code = $service->create($request->user(), Course::findOrFail($data['course_id']), $data);

        return redirect()->route('admin.course-discounts.show', $code);
    }

    public function draft(Request $request, CourseDiscountCode $discount, CourseDiscounts $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'definition' => 'required|array']);
        $service->draft($request->user(), $discount, (int) $data['revision'], $data['definition']);

        return back()->with('success', 'پیش‌نویس ذخیره شد؛ شرایط رزروهای قبلی تغییر نکرد.');
    }

    public function publish(Request $request, CourseDiscountCode $discount, CourseDiscounts $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'reviewed' => 'required|accepted']);
        $service->publish($request->user(), $discount, (int) $data['revision'], true);

        return back()->with('success', 'شرایط این نسخه برای رزروهای تازه فعال شد.');
    }

    public function availability(Request $request, CourseDiscountCode $discount, CourseDiscounts $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:1', 'enabled' => 'required|boolean']);
        $service->availability($request->user(), $discount, (int) $data['revision'], (bool) $data['enabled']);

        return back()->with('success', 'وضعیت رزرو تازه با این کد ثبت شد؛ شرایط رزروهای قبلی محفوظ است.');
    }

    public function preview(Request $request, Cohort $cohort, CourseDiscounts $service): JsonResponse
    {
        $data = $request->validate(['discount_code' => 'required|string|max:32', 'payment_plan' => 'sometimes|in:full,installments']);
        $actorId = $request->user()->id;
        $quote = DB::transaction(function () use ($actorId, $cohort, $service, $data) {
            $cohort = Cohort::whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            $course = Course::findOrFail($cohort->course_id);
            $existing = Enrollment::where('user_id', $actorId)->where('cohort_id', $cohort->id)->lockForUpdate()->first();
            $actor = User::whereKey($actorId)->lockForUpdate()->firstOrFail();
            abort_unless($actor->is_active && $actor->phone_verified_at && $actor->hasRole('student') && $cohort->registration_open && $course->is_published, 403);
            $canonical = $service->normalize($data['discount_code']);
            if ($existing && ($existing->status === 'active' || ($existing->status === 'pending_payment' && $existing->expires_at?->isFuture()))) {
                if ($existing->payment_plan !== ($data['payment_plan'] ?? 'full')) {
                    throw ValidationException::withMessages(['discount_code' => 'شیوه پرداخت این رزرو قبلاً ثبت شده است.']);
                }
                $service->reusable($existing, $canonical);

                return $service->summary($existing);
            }
            $quote = $service->quoteLocked($actor, $course, $canonical ?? '', $data['payment_plan'] ?? 'full', $cohort);

            return ['code' => $quote['code']->code, 'version' => $quote['version']->number, 'payment_plan' => $quote['payment_plan'], 'schedule' => $quote['schedule'], 'base_amount' => $quote['base_amount'], 'discount_amount' => $quote['discount_amount'], 'final_amount' => $quote['final_amount']];
        }, 3);

        return response()->json(['quote' => $quote])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
