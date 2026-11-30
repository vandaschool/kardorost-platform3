<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\OrganizationManagementState;
use App\Models\User;
use App\Services\OrganizationManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationManagementController extends Controller
{
    public function show(Request $request, Organization $organization, OrganizationManagement $service): Response
    {
        $data = $request->validate(['change' => 'nullable|integer|min:1|max:1000000000', 'changes_page' => 'nullable|integer|min:1|max:1000000']);

        return DB::transaction(function () use ($request, $organization, $service, $data): Response {
            $organization = Organization::whereKey($organization->id)->sharedLock()->firstOrFail();
            $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $state = OrganizationManagementState::where('organization_id', $organization->id)->sharedLock()->first();
            $change = isset($data['change']) ? $state?->changes()->where('number', $data['change'])->first() : null;
            abort_if(isset($data['change']) && ! $change, 404);
            $history = $change ? $service->history($state, $change) : null;

            return Inertia::render('OrganizationEditor', [
                'organization' => $organization->only('id', 'name', 'type', 'status'),
                'revision' => $state?->revision ?? 0,
                'fingerprint' => $service->fingerprint($organization),
                'commitments' => $service->commitments($organization),
                'changes' => $state?->changes()->latest('number')->paginate(10, ['number', 'recorded_at'], 'changes_page')->withQueryString(),
                'history' => $history,
                'historyInvalid' => $change && $history === null,
            ]);
        });
    }

    public function update(Request $request, Organization $organization, OrganizationManagement $service): RedirectResponse
    {
        $data = $request->validate([
            'revision' => 'required|integer|min:0|max:1000000000',
            'fingerprint' => 'required|string|size:64|regex:/^[0-9a-f]+$/',
            'definition' => 'required|array',
            'definition.name' => 'required|string|min:3|max:150',
            'definition.type' => 'required|in:company,university',
            'definition.status' => 'required|in:active,suspended',
            'reviewed' => 'required|accepted',
            'reason' => 'nullable|string|max:2000',
            'resume_reviewed' => 'sometimes|boolean',
        ], [], ['definition.name' => 'نام نمایشی سازمان', 'definition.type' => 'نوع سازمان', 'definition.status' => 'وضعیت سازمان', 'revision' => 'نسخه فرم', 'fingerprint' => 'مشخصات اولیه فرم', 'definition' => 'مشخصات سازمان', 'reviewed' => 'بررسی مشخصات', 'reason' => 'دلیل خصوصی تعلیق', 'resume_reviewed' => 'بررسی بازفعال‌سازی']);
        $service->update($request->user(), $organization, (int) $data['revision'], $data['fingerprint'], $data['definition'], true, $data['reason'] ?? null, (bool) ($data['resume_reviewed'] ?? false));

        return back()->with('success', 'مشخصات سازمان و سابقه تغییر ثبت شد؛ عضویت‌ها، آموزش قبلی و اسناد مالی حفظ‌اند.');
    }
}
