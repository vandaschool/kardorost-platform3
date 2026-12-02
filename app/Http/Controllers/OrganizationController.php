<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAttempt;
use App\Models\Attendance;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Services\Certification;
use App\Services\LearningProgress;
use App\Services\OrganizationCreation;
use App\Services\OrganizationLearningExports;
use App\Services\OrganizationMembership;
use App\Services\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationController extends Controller
{
    public function selected(Request $request): ?Organization
    {
        return $request->user()->organizations()->wherePivot('kind', 'manager')->where('status', 'active')->when($request->session()->has('organization_id'), fn ($q) => $q->where('organizations.id', $request->session()->get('organization_id')))->orderBy('organizations.id')->first();
    }

    public function index(Request $request): Response
    {
        $selected = $this->selected($request);

        return DB::transaction(function () use ($request, $selected): Response {
            $org = $selected ? Organization::whereKey($selected->id)->sharedLock()->first() : null;
            $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
            abort_unless($actor->is_active && $actor->phone_verified_at && $actor->hasRole('org_admin'), 403);
            if ($org && ($org->status !== 'active' || ! $org->members()->where('users.id', $actor->id)->wherePivot('kind', 'manager')->exists())) {
                $org = null;
            }

            $filters = $this->memberFilters($request);
            $memberCount = $org ? $org->members()->count() : 0;
            if ($org) {
                $query = $org->members();
                if ($filters['id'] !== '') {
                    $query->where('users.id', (int) $filters['id']);
                }
                if ($filters['kind'] !== 'all') {
                    $query->wherePivot('kind', $filters['kind']);
                }
                if ($filters['activity'] !== 'all') {
                    $query->where('users.is_active', $filters['activity'] === 'active');
                }
                if ($filters['q'] !== '') {
                    $digits = array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
                    $phone = preg_replace('/[\s()\-]/u', '', strtr($filters['q'], $digits));
                    if (preg_match('/\A(?:\+98|0098|98|0)?9[0-9]{9}\z/D', $phone)) {
                        $phone = Phone::normalize($phone);
                    }
                    $phone = ltrim($phone, '+');
                    $literal = fn ($value) => '%'.strtr(mb_strtolower($value, 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $query->where(function ($names) use ($filters, $phone, $literal) {
                        $names->whereRaw("lower(users.name) like ? escape '!'", [$literal($filters['q'])]);
                        if (preg_match('/\A[0-9]+\z/D', $phone)) {
                            $names->orWhereRaw("users.phone like ? escape '!'", [$literal($phone)]);
                        }
                    });
                }
                $page = $query->orderByDesc('users.id')->paginate(20, ['users.id', 'name', 'phone', 'is_active']);
            } else {
                $page = new LengthAwarePaginator([], 0, 20, (int) $request->input('page', 1), ['path' => $request->url()]);
            }
            $page->appends(array_filter($filters, fn ($value, $key) => $value !== '' && (! in_array($key, ['kind', 'activity'], true) || $value !== 'all'), ARRAY_FILTER_USE_BOTH));

            return Inertia::render('Organization', [
                'organization' => $org?->only('id', 'name', 'type', 'status'),
                'organizations' => $actor->organizations()->wherePivot('kind', 'manager')->where('status', 'active')->get(['organizations.id', 'name']),
                'inactiveOrganizations' => $actor->organizations()->wherePivot('kind', 'manager')->where('status', '!=', 'active')->get(['organizations.id', 'name', 'status'])->map(fn ($row) => $row->only('id', 'name', 'status')),
                'members' => $page->getCollection()->map(fn ($member) => $member->toArray())->all(), 'memberCount' => $memberCount, 'filters' => $filters,
                'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'first_page_url' => $page->url(1), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()],
            ]);
        });
    }

    private function memberFilters(Request $request): array
    {
        $digits = array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
        foreach (['id', 'page'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $request->merge([$field => strtr(trim($value), $digits)]);
            }
        }
        $data = $request->validate(['q' => 'nullable|string|max:150', 'id' => 'nullable|integer|min:1', 'page' => 'nullable|integer|between:1,1000000', 'kind' => 'nullable|in:all,member,manager', 'activity' => 'nullable|in:all,active,inactive'], [], ['q' => 'نام یا موبایل', 'id' => 'شناسه عضو', 'page' => 'شماره صفحه', 'kind' => 'نوع عضویت', 'activity' => 'وضعیت حساب']);
        $query = (string) ($data['q'] ?? '');
        if (! mb_check_encoding($query, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/u', $query)) {
            throw ValidationException::withMessages(['q' => 'متن جست‌وجوی معتبر وارد کنید.']);
        }

        return ['q' => trim($query), 'id' => isset($data['id']) && $data['id'] !== '' ? (string) (int) $data['id'] : '', 'kind' => $data['kind'] ?? 'all', 'activity' => $data['activity'] ?? 'all'];
    }

    public function switch(Request $request): RedirectResponse
    {
        $data = $request->validate(['organization_id' => 'required|integer']);
        DB::transaction(function () use ($request, $data) {
            $organization = Organization::whereKey($data['organization_id'])->sharedLock()->first();
            $actor = User::whereKey($request->user()?->id)->sharedLock()->first();
            abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('org_admin') && $organization?->status === 'active' && $organization->members()->where('users.id', $actor->id)->wherePivot('kind', 'manager')->exists(), 403);
            $request->session()->put('organization_id', (int) $organization->id);
        }, 3);

        return redirect()->route('panel.org_admin');
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active && $actor->hasRole('admin'), 403);
        $data = $request->validate(['request_key' => 'required|uuid', 'name' => 'required|string|min:3|max:150', 'type' => 'required|in:university,company', 'phone' => 'required|string|max:30', 'reviewed' => 'required|accepted'], [], ['request_key' => 'شناسه درخواست', 'name' => 'نام سازمان', 'type' => 'نوع سازمان', 'phone' => 'شماره مدیر', 'reviewed' => 'بررسی مشخصات و مدیر']);
        app(OrganizationCreation::class)->create($actor, $data['request_key'], $data, true);

        return back()->with('success', 'درخواست ساخت سازمان ثبت یا قبلاً انجام شده است؛ وضعیت و مدیران فعلی را بررسی کنید.');
    }

    public function addMember(Request $request): RedirectResponse
    {
        $org = $this->selected($request);
        abort_unless($org, 403);
        $data = $request->validate(['phone' => 'required|string|max:30']);
        app(OrganizationMembership::class)->invite($request->user(), $org, $data['phone']);

        return back()->with('success', 'دعوت ثبت شد یا از قبل وجود داشت؛ عضویت تازه پس از پذیرش فرد فعال می‌شود.');
    }

    private function downloadLearning(array $prepared): StreamedResponse
    {
        return response()->streamDownload(function () use ($prepared): void {
            try {
                fpassthru($prepared['stream']);
            } finally {
                fclose($prepared['stream']);
            }
        }, $prepared['filename'], ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function exportLearning(Request $request, User $member, OrganizationLearningExports $exports): StreamedResponse
    {
        $organization = $this->selected($request);
        abort_unless($organization, 403);
        $data = $request->validate(['dataset' => 'nullable|string|in:summary,attendance,submissions,reviews']);

        return $this->downloadLearning($exports->prepare($request->user(), $organization, $member, false, $data['dataset'] ?? 'summary'));
    }

    public function adminExportLearning(Request $request, Organization $organization, User $member, OrganizationLearningExports $exports): StreamedResponse
    {
        $data = $request->validate(['dataset' => 'nullable|string|in:summary,attendance,submissions,reviews']);

        return $this->downloadLearning($exports->prepare($request->user(), $organization, $member, true, $data['dataset'] ?? 'summary'));
    }

    public function report(Request $request, User $member): Response
    {
        $selected = $this->selected($request);
        abort_unless($selected, 403);

        return DB::transaction(function () use ($request, $selected, $member): Response {
            $org = Organization::whereKey($selected->id)->sharedLock()->first();
            $accounts = User::whereIn('id', [$request->user()->id, $member->id])->orderBy('id')->sharedLock()->get()->keyBy('id');
            $actor = $accounts->get($request->user()->id);
            $member = $accounts->get($member->id);
            abort_unless($actor?->is_active && $actor->phone_verified_at && $actor->hasRole('org_admin') && $member && $org?->status === 'active', 403);
            abort_unless($org->members()->where('users.id', $actor->id)->wherePivot('kind', 'manager')->exists() && $org->members()->where('users.id', $member->id)->exists(), 403);
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'organization.report_viewed', 'subject_type' => 'user', 'subject_id' => $member->id, 'metadata' => ['organization_id' => $org->id]]);

            return Inertia::render('Member', ['learning_export_url' => route('organization.members.learning-export', $member), 'member' => $member->only('id', 'name', 'phone'), 'organization' => $org, 'assessmentReports' => AssessmentAttempt::where('user_id', $member->id)->where('status', 'completed')->with('edition')->latest('completed_at')->get()->map(fn ($a) => ['id' => $a->id, 'title' => $a->edition->definition['title'], 'number' => $a->edition->number, 'completed_at' => $a->completed_at]), 'enrollments' => Enrollment::where('user_id', $member->id)->with('course', 'cohort')->get(), 'learningReports' => Enrollment::where('user_id', $member->id)->get()->mapWithKeys(fn ($e) => [$e->id => ['certificate_status' => app(Certification::class)->status($e), 'progress' => app(LearningProgress::class)->summary($e), 'attendance' => Attendance::where('enrollment_id', $e->id)->whereHas('liveSession', fn ($session) => $session->where('cohort_id', $e->cohort_id))->get(['live_session_id', 'status']), 'submissions' => Submission::where('enrollment_id', $e->id)->whereHas('assignment', fn ($assignment) => $assignment->where('cohort_id', $e->cohort_id))->with('assignment:id,title,max_score', 'reviews')->latest('version')->get()->values()->map(fn ($s) => ['id' => $s->id, 'title' => $s->assignment->title, 'max_score' => $s->assignment->max_score, 'status' => $s->status, 'score' => $s->score, 'feedback' => $s->feedback, 'version' => $s->version, 'body' => $s->body, 'file_name' => $s->file_name, 'download_url' => $s->file_path ? route('submissions.file', $s) : null, 'reviews' => $s->reviews->map(fn ($r) => $r->only('id', 'revision', 'status', 'score', 'feedback', 'created_at'))])]])]);
        }, 3);
    }
}
