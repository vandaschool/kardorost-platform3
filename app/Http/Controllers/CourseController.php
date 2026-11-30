<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Services\CohortCapacity;
use App\Services\CourseConsultationBenefits;
use App\Services\CourseCreation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CourseController extends Controller
{
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $courses = Course::where('is_published', true)->when($q, fn ($query) => $query->where('title', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%'))->with(['cohorts' => fn ($q) => $q->where('registration_open', true)->with('installmentPlan', 'consultationBenefit.coach:id,name')])->latest()->get();

        $courses->each(fn ($course) => $course->cohorts->each(function ($cohort) {
            $benefit = $cohort->consultationBenefit;
            $cohort->unsetRelation('consultationBenefit');
            $cohort->setAttribute('consultation_benefit', $benefit?->enabled ? app(CourseConsultationBenefits::class)->publicDefinition($benefit) : null);
            $cohort->setAttribute('available_seats', app(CohortCapacity::class)->available($cohort));
        }));

        return Inertia::render('Courses', ['courses' => $courses, 'query' => $q]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active && $actor->hasRole('admin'), 403);
        $data = $request->validate(['request_key' => 'required|uuid', 'reviewed' => 'required|accepted', 'title' => 'required|string|min:3|max:150', 'description' => 'required|string|min:3|max:5000', 'stage' => 'required|integer|between:1,3', 'price' => 'required|integer|min:0|max:1000000000', 'capacity' => 'required|integer|between:1,10000', 'format' => 'required|in:live,recorded,hybrid', 'is_published' => 'required|boolean'], [], ['request_key' => 'شناسه درخواست', 'reviewed' => 'بررسی مشخصات دوره و نوبت اول', 'title' => 'عنوان دوره', 'description' => 'توضیح دوره', 'stage' => 'مرحله', 'price' => 'قیمت به تومان', 'capacity' => 'ظرفیت نوبت اول', 'format' => 'شیوه برگزاری', 'is_published' => 'انتشار دوره']);
        app(CourseCreation::class)->create($actor, $data['request_key'], $data, true);

        return back()->with('success', 'درخواست ساخت دوره و نوبت اول ثبت یا قبلاً انجام شده است؛ وضعیت فعلی را از فهرست بررسی کنید.');
    }
}
