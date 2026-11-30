<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseCatalogState;
use App\Models\User;
use App\Services\CourseCatalogManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CourseCatalogController extends Controller
{
    public function show(Request $request, Course $course, CourseCatalogManagement $service): Response
    {
        $data = $request->validate(['change' => 'nullable|integer|min:1|max:1000000000', 'changes_page' => 'nullable|integer|min:1|max:1000000']);

        return DB::transaction(function () use ($request, $course, $service, $data): Response {
            $course = Course::whereKey($course->id)->sharedLock()->firstOrFail();
            $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $state = CourseCatalogState::where('course_id', $course->id)->sharedLock()->first();
            $change = isset($data['change']) ? $state?->changes()->where('number', $data['change'])->first() : null;
            abort_if(isset($data['change']) && ! $change, 404);

            $history = $change ? $service->history($state, $change) : null;

            return Inertia::render('CourseCatalogEditor', [
                'course' => $course->only('id', 'slug', 'title', 'description', 'stage', 'price', 'is_published'),
                'revision' => $state?->revision ?? 0,
                'fingerprint' => $service->fingerprint($course),
                'enabledInstallmentCohorts' => $course->cohorts()->where('installment_enabled', true)->get(['id', 'title'])->map(fn ($row) => $row->only('id', 'title')),
                'changes' => $state?->changes()->latest('number')->paginate(10, ['number', 'recorded_at'], 'changes_page')->withQueryString(),
                'history' => $history,
                'historyInvalid' => $change && $history === null,
            ]);
        });
    }

    public function update(Request $request, Course $course, CourseCatalogManagement $service): RedirectResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:0|max:1000000000', 'fingerprint' => 'required|string|size:64|regex:/^[0-9a-f]+$/', 'definition' => 'required|array', 'definition.title' => 'required|string|min:3|max:150', 'definition.description' => 'required|string|min:3|max:5000', 'definition.stage' => 'required|integer|between:1,3', 'definition.is_published' => 'required|boolean', 'definition.price' => 'required|integer|min:0|max:1000000000', 'reviewed' => 'required|accepted', 'price_reviewed' => 'sometimes|boolean']);
        $fields = [...$data['definition'], 'price' => (int) $data['definition']['price'] * 10];
        $service->update($request->user(), $course, (int) $data['revision'], $data['fingerprint'], $fields, true, (bool) ($data['price_reviewed'] ?? false));

        return back()->with('success', 'مشخصات دوره و سابقه تغییر ثبت شد؛ مبالغ رزروها و صورتحساب‌های قبلی تغییر نکردند.');
    }
}
