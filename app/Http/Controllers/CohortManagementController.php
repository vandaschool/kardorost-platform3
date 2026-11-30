<?php

namespace App\Http\Controllers;

use App\Models\Cohort;
use App\Models\CohortManagementState;
use App\Models\Course;
use App\Models\User;
use App\Services\CohortCapacity;
use App\Services\CohortManagement;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CohortManagementController extends Controller
{
    public function index(Request $request, Course $course, CohortCapacity $capacity): Response
    {
        return DB::transaction(function () use ($request, $course, $capacity): Response {
            $course = Course::whereKey($course->id)->sharedLock()->firstOrFail();
            $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $cohorts = $course->cohorts()->latest('id')->paginate(15)->through(fn ($cohort) => [...$cohort->only('id', 'title', 'format', 'capacity', 'starts_at', 'registration_open'), 'occupied' => $capacity->occupied($cohort), 'reserved' => $capacity->reserved($cohort)]);

            return Inertia::render('AdminCohorts', ['course' => $course->only('id', 'title', 'is_published'), 'cohorts' => $cohorts, 'requestKey' => (string) Str::uuid()]);
        });
    }

    public function show(Request $request, Cohort $cohort, CohortManagement $service, CohortCapacity $capacity): Response
    {
        $data = $request->validate(['change' => 'nullable|integer|min:1|max:1000000000', 'changes_page' => 'nullable|integer|min:1|max:1000000']);

        return DB::transaction(function () use ($request, $cohort, $service, $capacity, $data): Response {
            $courseId = Cohort::whereKey($cohort->id)->value('course_id');
            $course = Course::whereKey($courseId)->sharedLock()->firstOrFail();
            $cohort = Cohort::whereKey($cohort->id)->sharedLock()->firstOrFail();
            abort_unless((int) $cohort->course_id === $course->id, 409);
            $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $state = CohortManagementState::where('cohort_id', $cohort->id)->sharedLock()->first();
            $change = isset($data['change']) ? $state?->changes()->where('number', $data['change'])->first() : null;
            abort_if(isset($data['change']) && ! $change, 404);
            $history = $change ? $service->history($state, $change) : null;

            return Inertia::render('CohortEditor', [
                'course' => $course->only('id', 'title', 'is_published'),
                'cohort' => ['id' => $cohort->id, ...$service->source($cohort)],
                'inputStartsAt' => $cohort->starts_at?->copy()->timezone('Asia/Tehran')->format('Y-m-d\TH:i:s') ?? '',
                'revision' => $state?->revision ?? 0,
                'fingerprint' => $service->fingerprint($cohort),
                'occupied' => $capacity->occupied($cohort),
                'reserved' => $capacity->reserved($cohort),
                'changes' => $state?->changes()->latest('number')->paginate(10, ['number', 'action', 'recorded_at'], 'changes_page')->withQueryString(),
                'history' => $history,
                'historyInvalid' => $change && $history === null,
            ]);
        });
    }

    private function validated(Request $request, bool $creating): array
    {
        $rules = ['definition' => 'required|array', 'definition.title' => 'required|string|min:3|max:150', 'definition.format' => 'required|in:live,recorded,hybrid', 'definition.capacity' => 'required|integer|between:1,10000', 'definition.starts_at' => 'present|nullable|string|date_format:Y-m-d\TH:i:s', 'definition.registration_open' => 'required|boolean', 'reviewed' => 'required|accepted'];
        if ($creating) {
            $rules['request_key'] = 'required|uuid';
        } else {
            $rules['revision'] = 'required|integer|min:0|max:1000000000';
            $rules['fingerprint'] = 'required|string|size:64|regex:/^[0-9a-f]+$/';
        }

        return $request->validate($rules, [], ['definition' => 'مشخصات نوبت', 'definition.title' => 'عنوان نوبت', 'definition.format' => 'شیوه برگزاری', 'definition.capacity' => 'ظرفیت نوبت', 'definition.starts_at' => 'زمان شروع نوبت', 'definition.registration_open' => 'بازبودن ثبت‌نام', 'reviewed' => 'بررسی مشخصات', 'revision' => 'نسخه فرم', 'fingerprint' => 'مشخصات اولیه فرم', 'request_key' => 'درخواست ساخت']);
    }

    private function fields(array $input, ?Cohort $cohort = null): array
    {
        $local = $input['starts_at'] ?? null;
        if ($local === null || $local === '') {
            return [...$input, 'starts_at' => null];
        }
        if ($cohort?->starts_at && $local === $cohort->starts_at->copy()->timezone('Asia/Tehran')->format('Y-m-d\TH:i:s')) {
            return [...$input, 'starts_at' => $cohort->starts_at->copy()->utc()->toIso8601String()];
        }
        $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s', $local, 'Asia/Tehran');
        if (! $start || $start->format('Y-m-d\TH:i:s') !== $local) {
            throw ValidationException::withMessages(['definition.starts_at' => 'تاریخ و ساعت شروع معتبر نیست.']);
        }

        return [...$input, 'starts_at' => $start->utc()->toIso8601String()];
    }

    public function create(Request $request, Course $course, CohortManagement $service): RedirectResponse
    {
        $data = $this->validated($request, true);
        $cohort = $service->create($request->user(), $course, $data['request_key'], $this->fields($data['definition']), true);

        return redirect()->route('admin.cohorts.edit', $cohort)->with('success', 'نوبت ساخته شد؛ تنظیم مالی و جلسه واقعی را جداگانه مشخص کنید.');
    }

    public function update(Request $request, Cohort $cohort, CohortManagement $service): RedirectResponse
    {
        $data = $this->validated($request, false);
        $service->update($request->user(), $cohort, (int) $data['revision'], $data['fingerprint'], $this->fields($data['definition'], $cohort), true);

        return back()->with('success', 'مشخصات نوبت و سابقه تغییر ثبت شد؛ ثبت‌نام‌ها، اقساط و جلسه‌های قبلی تغییر نکردند.');
    }
}
