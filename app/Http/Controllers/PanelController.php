<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\CoachCredential;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\User;
use App\Services\CoachNextConsultation;
use App\Services\CoachNextLiveSession;
use App\Services\CoachNextSubmissionReview;
use App\Services\CourseCoachAssignments;
use App\Services\LearningProgress;
use App\Services\PasswordRules;
use App\Services\StudentAssignmentDeadline;
use App\Services\StudentNextConsultation;
use App\Services\StudentNextLiveSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PanelController extends Controller
{
    public function home(Request $request): RedirectResponse
    {
        abort_unless($request->user()->is_active, 403);
        $roles = $request->user()->roleKeys();
        $role = $request->session()->get('panel_role');
        if (! $role || ! in_array($role, $roles, true)) {
            $role = in_array('student', $roles, true) ? 'student' : ($roles[0] ?? null);
        }
        abort_unless($role, 403);

        return redirect()->route('panel.'.$role);
    }

    public function switch(Request $request): RedirectResponse
    {
        $role = $request->validate(['role' => 'required|in:student,coach,org_admin,admin'])['role'];
        abort_unless($request->user()->hasRole($role), 403);
        $request->session()->put('panel_role', $role);

        return redirect()->route('panel.'.$role);
    }

    public function dashboard(Request $request, string $role): Response
    {
        if ($role === 'student') {
            return DB::transaction(function () use ($request) {
                $actor = User::whereKey($request->user()?->id)->sharedLock()->first();
                abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('student'), 403);
                $counts = Enrollment::where('user_id', $actor->id)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
                $previews = Enrollment::where('user_id', $actor->id)->where('status', 'active')->with('course:id,title', 'cohort:id,title')->orderByDesc('id')->limit(3)->get(['id', 'course_id', 'cohort_id'])->map(fn ($enrollment) => ['id' => $enrollment->id, 'status' => 'active', 'course' => ['title' => $enrollment->course->title], 'cohort' => ['title' => $enrollment->cohort->title]])->all();

                return Inertia::render('Dashboard', ['role' => 'student', 'next_consultation' => app(StudentNextConsultation::class)->preview($actor), 'next_session' => app(StudentNextLiveSession::class)->preview($actor), 'assignment_deadline' => app(StudentAssignmentDeadline::class)->preview($actor), 'enrollments' => $previews, 'courses' => [], 'stats' => ['courses' => (int) $counts->sum(), 'active' => (int) ($counts['active'] ?? 0), 'pending' => (int) ($counts['pending_payment'] ?? 0)]]);
            }, 3);
        }

        if ($role === 'coach') {
            return DB::transaction(function () use ($request) {
                $actor = User::whereKey($request->user()?->id)->sharedLock()->first();
                abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('coach'), 403);
                $filters = array_intersect_key($this->directoryFilters($request, 'courses'), array_flip(['q', 'id', 'stage', 'publication']));
                $query = Course::where('coach_id', $actor->id);
                $this->directoryText($query, 'title', $filters['q']);
                if ($filters['id'] !== '') {
                    $query->whereKey((int) $filters['id']);
                }
                if ($filters['stage'] !== '') {
                    $query->where('stage', (int) $filters['stage']);
                }
                if ($filters['publication'] !== 'all') {
                    $query->where('is_published', $filters['publication'] === 'published');
                }
                $appends = array_filter($filters, fn ($value, $key) => $value !== '' && ($key !== 'publication' || $value !== 'all'), ARRAY_FILTER_USE_BOTH);
                $page = $query->orderByDesc('id')->paginate(20, ['id', 'title', 'stage', 'is_published'])->appends($appends);

                return Inertia::render('Dashboard', ['role' => 'coach', 'next_session' => app(CoachNextLiveSession::class)->preview($actor), 'next_submission_review' => app(CoachNextSubmissionReview::class)->preview($actor), 'next_consultation' => app(CoachNextConsultation::class)->preview($actor), 'enrollments' => [], 'courses' => $page->getCollection()->map(fn ($course) => $course->toArray())->all(), 'stats' => ['courses' => Course::where('coach_id', $actor->id)->count()], 'filters' => $filters,
                    'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'first_page_url' => $page->url(1), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()]]);
            }, 3);
        }

        if ($role === 'admin') {
            return DB::transaction(function () use ($request) {
                $actor = User::whereKey($request->user()?->id)->sharedLock()->first();
                abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('admin'), 403);

                return Inertia::render('Dashboard', ['role' => 'admin', 'enrollments' => [], 'courses' => [], 'stats' => ['users' => User::count(), 'courses' => Course::count(), 'organizations' => Organization::count(), 'enrollments' => Enrollment::where('status', 'active')->count()]]);
            }, 3);
        }

        return Inertia::render('Dashboard', ['role' => $role, 'enrollments' => [], 'stats' => ['courses' => 0], 'courses' => []]);
    }

    public function learning(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $actor = User::whereKey($request->user()?->id)->sharedLock()->first();
            abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('student'), 403);
            $filters = $this->learningFilters($request);
            $query = Enrollment::where('user_id', $actor->id)->with('course', 'cohort', 'organizationLicense:id,organization_id', 'organizationLicense.organization:id,name');
            if ($filters['id'] !== '') {
                $query->whereKey((int) $filters['id']);
            }
            if ($filters['q'] !== '') {
                $query->where(function ($titles) use ($filters) {
                    $titles->whereHas('course', fn ($course) => $this->directoryText($course, 'title', $filters['q']))->orWhereHas('cohort', fn ($cohort) => $this->directoryText($cohort, 'title', $filters['q']));
                });
            }
            if ($filters['status'] !== 'all') {
                $query->where('status', $filters['status']);
            }
            if ($filters['funding'] === 'personal') {
                $query->whereNull('organization_license_id');
            } elseif ($filters['funding'] === 'organization') {
                $query->whereNotNull('organization_license_id');
            }
            $appends = array_filter($filters, fn ($value, $key) => $value !== '' && (! in_array($key, ['status', 'funding'], true) || $value !== 'all'), ARRAY_FILTER_USE_BOTH);
            $page = $query->orderByDesc('id')->paginate(20)->appends($appends);
            $rows = $page->getCollection();
            $progress = $rows->where('status', 'active')->mapWithKeys(fn ($enrollment) => [$enrollment->id => app(LearningProgress::class)->summary($enrollment)])->all();

            return Inertia::render('Learning', ['enrollments' => $rows->map(fn ($enrollment) => $enrollment->toArray())->all(), 'progress' => (object) $progress, 'paymentEnabled' => (bool) config('platform.zibal.enabled'), 'filters' => $filters,
                'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'first_page_url' => $page->url(1), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()]]);
        }, 3);
    }

    public function profile(Request $request): Response
    {
        return Inertia::render('Profile', ['has_coach_credentials' => $request->user()->hasRole('coach') || CoachCredential::where('user_id', $request->user()->id)->exists()]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100']);
        $actor = DB::transaction(function () use ($request, $data) {
            $actor = User::whereKey($request->user()?->id)->lockForUpdate()->first();
            abort_unless($actor?->is_active, 403);
            $actor->update($data);

            return $actor;
        }, 3);
        $request->user()->setRawAttributes($actor->getAttributes(), true);

        return back()->with('success', 'نام شما به‌روز شد.');
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $data = $request->validate(['current_password' => [...PasswordRules::input(), 'current_password:web'], 'password' => PasswordRules::replacement()]);
        $actor = DB::transaction(function () use ($request, $data) {
            $actor = User::whereKey($request->user()?->id)->lockForUpdate()->first();
            abort_unless($actor?->is_active, 403);
            if (! Hash::check($data['current_password'], $actor->password)) {
                throw ValidationException::withMessages(['current_password' => 'رمز فعلی درست نیست.']);
            }
            $actor->forceFill(['password' => $data['password'], 'remember_token' => null])->save();
            DB::table('sessions')->where('user_id', $actor->id)->where('id', '!=', $request->session()->getId())->delete();
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'password.changed']);

            return $actor;
        }, 3);
        $request->user()->setRawAttributes($actor->getAttributes(), true);
        $request->session()->regenerate(true);

        return back()->with('success', 'رمز عبور تغییر کرد و نشست‌های دیگر بسته شدند.');
    }

    private function learningFilters(Request $request): array
    {
        $digits = array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
        foreach (['id', 'page'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $request->merge([$field => strtr(trim($value), $digits)]);
            }
        }
        $data = $request->validate(['q' => 'nullable|string|max:150', 'id' => 'nullable|integer|min:1', 'page' => 'nullable|integer|between:1,1000000', 'status' => 'nullable|in:all,active,pending_payment,cancelled,expired', 'funding' => 'nullable|in:all,personal,organization'], [], ['q' => 'عبارت جست‌وجو', 'id' => 'شناسه ثبت‌نام', 'page' => 'شماره صفحه', 'status' => 'وضعیت ثبت‌نام', 'funding' => 'منبع پوشش']);
        $query = (string) ($data['q'] ?? '');
        if (! mb_check_encoding($query, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/u', $query)) {
            throw ValidationException::withMessages(['q' => 'متن جست‌وجوی معتبر وارد کنید.']);
        }

        return ['q' => trim($query), 'id' => isset($data['id']) && $data['id'] !== '' ? (string) (int) $data['id'] : '', 'status' => $data['status'] ?? 'all', 'funding' => $data['funding'] ?? 'all'];
    }

    private function directoryFilters(Request $request, string $section): array
    {
        $digits = array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
        foreach (['id', 'coach_id', 'stage', 'page'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $request->merge([$field => strtr(trim($value), $digits)]);
            }
        }
        $rules = ['q' => 'nullable|string|max:150', 'id' => 'nullable|integer|min:1', 'page' => 'nullable|integer|between:1,1000000'];
        $rules = [...$rules, ...($section === 'courses'
            ? ['stage' => 'nullable|in:1,2,3', 'publication' => 'nullable|in:all,published,draft', 'assignment' => 'nullable|in:all,assigned,unassigned,unavailable', 'coach_id' => 'nullable|integer|min:1']
            : ['type' => 'nullable|in:all,company,university', 'status' => 'nullable|in:all,active,suspended'])];
        $data = $request->validate($rules, [], ['q' => 'عبارت جست‌وجو', 'id' => 'شناسه', 'page' => 'شماره صفحه', 'stage' => 'مرحله', 'publication' => 'وضعیت انتشار', 'assignment' => 'وضعیت مربی', 'coach_id' => 'شناسه مربی', 'type' => 'نوع سازمان', 'status' => 'وضعیت سازمان']);
        $query = (string) ($data['q'] ?? '');
        if (! mb_check_encoding($query, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/u', $query)) {
            throw ValidationException::withMessages(['q' => 'متن جست‌وجوی معتبر وارد کنید.']);
        }
        $filters = ['q' => trim($query), 'id' => isset($data['id']) && $data['id'] !== '' ? (string) (int) $data['id'] : ''];

        return [...$filters, ...($section === 'courses'
            ? ['stage' => isset($data['stage']) && $data['stage'] !== '' ? (string) (int) $data['stage'] : '', 'publication' => $data['publication'] ?? 'all', 'assignment' => $data['assignment'] ?? 'all', 'coach_id' => isset($data['coach_id']) && $data['coach_id'] !== '' ? (string) (int) $data['coach_id'] : '']
            : ['type' => $data['type'] ?? 'all', 'status' => $data['status'] ?? 'all'])];
    }

    private function directoryText(Builder $query, string $column, string $value): void
    {
        if ($value !== '') {
            $literal = strtr(mb_strtolower($value, 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("lower({$column}) like ? escape '!'", ['%'.$literal.'%']);
        }
    }

    public function admin(Request $request, string $section = 'courses'): Response
    {
        abort_unless(in_array($section, ['courses', 'organizations'], true), 404);

        return DB::transaction(function () use ($request, $section) {
            $actor = User::whereKey($request->user()?->id)->sharedLock()->first();
            abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('admin'), 403);
            $filters = $this->directoryFilters($request, $section);
            $query = $section === 'courses' ? Course::query() : Organization::query();
            $this->directoryText($query, $section === 'courses' ? 'title' : 'name', $filters['q']);
            if ($filters['id'] !== '') {
                $query->whereKey((int) $filters['id']);
            }
            $available = $section === 'courses' && Schema::hasTable('course_coach_states');
            if ($section === 'courses') {
                $query->with('cohorts.installmentPlan', 'cohorts.consultationBenefit')->when($available, fn ($builder) => $builder->with('coachAssignmentState'));
                if ($filters['stage'] !== '') {
                    $query->where('stage', (int) $filters['stage']);
                }
                if ($filters['publication'] !== 'all') {
                    $query->where('is_published', $filters['publication'] === 'published');
                }
                if ($filters['coach_id'] !== '') {
                    $query->where('coach_id', (int) $filters['coach_id']);
                }
                if ($filters['assignment'] === 'unassigned') {
                    $query->whereNull('coach_id');
                } elseif ($filters['assignment'] === 'assigned') {
                    $query->whereNotNull('coach_id');
                } elseif ($filters['assignment'] === 'unavailable') {
                    $query->whereNotNull('coach_id')->whereDoesntHave('coach', fn ($coach) => $coach->where('is_active', true)->whereHas('roles', fn ($role) => $role->where('key', 'coach')));
                }
            } else {
                $query->withCount('members');
                foreach (['type', 'status'] as $field) {
                    if ($filters[$field] !== 'all') {
                        $query->where($field, $filters[$field]);
                    }
                }
            }
            $appends = array_filter($filters, fn ($value, $key) => $value !== '' && (! in_array($key, ['publication', 'assignment', 'type', 'status'], true) || $value !== 'all'), ARRAY_FILTER_USE_BOTH);
            $page = $query->orderByDesc('id')->paginate(20)->appends($appends);
            $rows = $page->getCollection()->map(function ($row) use ($section, $available) {
                $data = $row->toArray();
                unset($data['coach_assignment_state']);

                return $section === 'courses' ? [...$data, 'coach_assignment' => app(CourseCoachAssignments::class)->editor($row, $available)] : $data;
            })->all();

            return Inertia::render('Admin', ['section' => $section, 'courses' => $section === 'courses' ? $rows : [], 'organizations' => $section === 'organizations' ? $rows : [],
                'coaches' => $section === 'courses' ? User::where('is_active', true)->whereHas('roles', fn ($role) => $role->where('key', 'coach'))->orderBy('id')->get(['id', 'name']) : [],
                'filters' => $filters, 'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'first_page_url' => $page->url(1), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()]]);
        }, 3);
    }
}
