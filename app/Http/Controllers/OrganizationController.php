<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAttempt;
use App\Models\Attendance;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Services\Certification;
use App\Services\LearningProgress;
use App\Services\OrganizationLearningExports;
use App\Services\OrganizationMembership;
use App\Services\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationController extends Controller
{
    public function selected(Request $request): ?Organization
    {
        return $request->user()->organizations()->wherePivot('kind', 'manager')->where('status', 'active')->when($request->session()->has('organization_id'), fn ($q) => $q->where('organizations.id', $request->session()->get('organization_id')))->first();
    }

    public function index(Request $request): Response
    {
        $selected = $this->selected($request);

        return DB::transaction(function () use ($request, $selected): Response {
            $org = $selected ? Organization::whereKey($selected->id)->sharedLock()->first() : null;
            $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('org_admin'), 403);
            if ($org && ($org->status !== 'active' || ! $org->members()->where('users.id', $actor->id)->wherePivot('kind', 'manager')->exists())) {
                $org = null;
            }

            return Inertia::render('Organization', [
                'organization' => $org?->only('id', 'name', 'type', 'status'),
                'organizations' => $actor->organizations()->wherePivot('kind', 'manager')->where('status', 'active')->get(['organizations.id', 'name']),
                'inactiveOrganizations' => $actor->organizations()->wherePivot('kind', 'manager')->where('status', '!=', 'active')->get(['organizations.id', 'name', 'status'])->map(fn ($row) => $row->only('id', 'name', 'status')),
                'members' => $org?->members()->get(['users.id', 'name', 'phone', 'is_active']) ?? [],
            ]);
        });
    }

    public function switch(Request $request): RedirectResponse
    {
        $data = $request->validate(['organization_id' => 'required|integer']);
        abort_unless($request->user()->organizations()->wherePivot('kind', 'manager')->where('organizations.id', $data['organization_id'])->where('status', 'active')->exists(), 403);
        $request->session()->put('organization_id', $data['organization_id']);

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active && $actor->hasRole('admin'), 403);
        $data = $request->validate(['name' => 'required|string|max:150', 'type' => 'required|in:university,company', 'phone' => 'required|string|max:30']);
        $manager = User::where('phone', Phone::normalize($data['phone']))->where('is_active', true)->whereNotNull('phone_verified_at')->first();
        if (! $manager) {
            throw ValidationException::withMessages(['phone' => 'مدیر ابتدا باید ثبت‌نام کند و شماره‌اش را تأیید کند.']);
        }
        DB::transaction(function () use ($data, $manager, $actor) {
            User::whereIn('id', [$actor->id, $manager->id])->orderBy('id')->lockForUpdate()->get();
            $actor = User::findOrFail($actor->id);
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $manager = User::findOrFail($manager->id);
            if (! $manager->is_active || ! $manager->phone_verified_at) {
                throw ValidationException::withMessages(['phone' => 'حساب مدیر باید فعال و شماره او تأییدشده باشد.']);
            }
            $org = Organization::create(['name' => $data['name'], 'type' => $data['type']]);
            $org->members()->attach($manager->id, ['kind' => 'manager']);
            $roleChanges = $manager->roles()->syncWithoutDetaching([Role::where('key', 'org_admin')->value('id')]);
            if ($roleChanges['attached'] !== []) {
                $manager->increment('access_revision');
            }
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'organization.created', 'subject_type' => 'organization', 'subject_id' => $org->id]);
        });

        return back()->with('success', 'سازمان ساخته و مدیر آن تعیین شد.');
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
        $org = $this->selected($request);
        abort_unless($org && $org->members()->where('users.id', $member->id)->exists(), 403);
        AuditEvent::create(['actor_id' => $request->user()->id, 'action' => 'organization.report_viewed', 'subject_type' => 'user', 'subject_id' => $member->id, 'metadata' => ['organization_id' => $org->id]]);

        return Inertia::render('Member', ['learning_export_url' => route('organization.members.learning-export', $member), 'member' => $member->only('id', 'name', 'phone'), 'organization' => $org, 'assessmentReports' => AssessmentAttempt::where('user_id', $member->id)->where('status', 'completed')->with('edition')->latest('completed_at')->get()->map(fn ($a) => ['id' => $a->id, 'title' => $a->edition->definition['title'], 'number' => $a->edition->number, 'completed_at' => $a->completed_at]), 'enrollments' => Enrollment::where('user_id', $member->id)->with('course', 'cohort')->get(), 'learningReports' => Enrollment::where('user_id', $member->id)->get()->mapWithKeys(fn ($e) => [$e->id => ['certificate_status' => app(Certification::class)->status($e), 'progress' => app(LearningProgress::class)->summary($e), 'attendance' => Attendance::where('enrollment_id', $e->id)->whereHas('liveSession', fn ($session) => $session->where('cohort_id', $e->cohort_id))->get(['live_session_id', 'status']), 'submissions' => Submission::where('enrollment_id', $e->id)->whereHas('assignment', fn ($assignment) => $assignment->where('cohort_id', $e->cohort_id))->with('assignment:id,title,max_score', 'reviews')->latest('version')->get()->values()->map(fn ($s) => ['id' => $s->id, 'title' => $s->assignment->title, 'max_score' => $s->assignment->max_score, 'status' => $s->status, 'score' => $s->score, 'feedback' => $s->feedback, 'version' => $s->version, 'body' => $s->body, 'file_name' => $s->file_name, 'download_url' => $s->file_path ? route('submissions.file', $s) : null, 'reviews' => $s->reviews->map(fn ($r) => $r->only('id', 'revision', 'status', 'score', 'feedback', 'created_at'))])]])]);
    }
}
