<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationManagementChange;
use App\Models\OrganizationManagementState;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class OrganizationManagement
{
    private function fail(string $message = 'مشخصات یا نسخه فرم سازمان تغییر کرده است؛ صفحه را تازه و دوباره بررسی کنید.'): never
    {
        throw ValidationException::withMessages(['organization' => $message]);
    }

    public function source(Organization $organization): array
    {
        return ['schema' => 1, 'organization_id' => $organization->id, 'name' => $organization->name, 'type' => $organization->type, 'status' => $organization->status];
    }

    private function hash(array $definition): string
    {
        return hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function fingerprint(Organization $organization): string
    {
        return $this->hash($this->source($organization));
    }

    private function fields(array $fields): array
    {
        Validator::make($fields, ['name' => 'required|string|min:3|max:150', 'type' => 'required|in:company,university', 'status' => 'required|in:active,suspended'], [], ['name' => 'نام نمایشی سازمان', 'type' => 'نوع سازمان', 'status' => 'وضعیت سازمان'])->validate();
        if (! mb_check_encoding($fields['name'], 'UTF-8') || mb_strlen(trim($fields['name'])) < 3 || preg_match('/[\x00-\x1F\x7F]/u', $fields['name'])) {
            $this->fail('نام نمایشی سازمان باید متن تک‌خطی معتبر باشد.');
        }

        return ['name' => trim($fields['name']), 'type' => $fields['type'], 'status' => $fields['status']];
    }

    private function validLicenses(int $organizationId): Builder
    {
        return OrganizationLicense::where('organization_id', $organizationId)->where('active', true)->where('expires_on', '>=', now()->toDateString());
    }

    private function parentIds(int $organizationId): array
    {
        return $this->validLicenses($organizationId)->distinct()->orderBy('cohort_id')->pluck('cohort_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Read-only display. Reactivation repeats these calculations while holding every relevant cohort lock. */
    public function commitments(Organization $organization): array
    {
        $licenses = $this->validLicenses($organization->id)->withCount('seats')->get()->groupBy('cohort_id');
        $result = [];
        foreach (Cohort::whereIn('id', $licenses->keys())->orderBy('id')->get() as $cohort) {
            $unused = (int) $licenses[$cohort->id]->sum(fn ($license) => max(0, $license->seat_limit - (int) $license->seats_count));
            $available = app(CohortCapacity::class)->available($cohort);
            $result[] = ['cohort_id' => $cohort->id, 'title' => $cohort->title, 'unused_seats' => $unused, 'available' => $available, 'fits' => $organization->status === 'active' || $unused <= $available];
        }

        return $result;
    }

    public function update(User $actor, Organization $organization, int $revision, string $fingerprint, array $fields, bool $reviewed, ?string $reason = null, bool $resumeReviewed = false): void
    {
        DB::transaction(function () use ($actor, $organization, $revision, $fingerprint, $fields, $reviewed, $reason, $resumeReviewed): void {
            $observedStatus = Organization::whereKey($organization->id)->value('status');
            $parentIds = ($fields['status'] ?? null) === 'active' && $observedStatus !== 'active' ? $this->parentIds($organization->id) : [];
            $parents = Cohort::whereIn('id', $parentIds)->orderBy('id')->lockForUpdate()->get();
            $organization = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $state = OrganizationManagementState::where('organization_id', $organization->id)->lockForUpdate()->first();
            if (($state?->revision ?? 0) !== $revision || ! hash_equals($this->fingerprint($organization), $fingerprint)) {
                $this->fail();
            }
            $fields = $this->fields($fields);
            if (! $reviewed) {
                $this->fail('بررسی صریح مشخصات و وضعیت همین سازمان لازم است.');
            }
            $before = $this->source($organization);
            $after = [...$before, ...$fields];
            if ($before === $after) {
                $this->fail('تغییری برای ثبت وجود ندارد.');
            }
            $suspending = $organization->status !== 'suspended' && $fields['status'] === 'suspended';
            $resuming = $organization->status !== 'active' && $fields['status'] === 'active';
            if ($suspending) {
                $reason = is_string($reason) ? trim($reason) : null;
                Validator::make(['reason' => $reason], ['reason' => 'required|string|min:3|max:2000'], [], ['reason' => 'دلیل خصوصی تعلیق'])->validate();
                if (! mb_check_encoding($reason, 'UTF-8')) {
                    $this->fail('دلیل خصوصی باید متن معتبر باشد.');
                }
            } else {
                $reason = null;
            }
            if ($resuming) {
                if (! $resumeReviewed) {
                    $this->fail('بررسی جداگانه بازفعال‌سازی سازمان و تعهد سهمیه‌های معتبر فعلی لازم است.');
                }
                if ($this->parentIds($organization->id) !== $parentIds || $parents->count() !== count($parentIds)) {
                    $this->fail('نوبت‌های دارای سهمیه تغییر کرده‌اند؛ صفحه را تازه کنید.');
                }
                foreach ($this->commitments($organization) as $commitment) {
                    if (! in_array($commitment['cohort_id'], $parentIds, true) || ! $commitment['fits']) {
                        $this->fail('ظرفیت آزاد برای بازگشت همه سهمیه‌های معتبر کافی نیست؛ ابتدا ظرفیت نوبت‌های مربوط را بررسی کنید.');
                    }
                }
            }
            $state = $state ? tap($state, fn ($row) => $row->update(['revision' => $revision + 1])) : OrganizationManagementState::create(['organization_id' => $organization->id, 'revision' => 1]);
            $state->changes()->create(['number' => $revision + 1, 'before_definition' => $before, 'after_definition' => $after, 'before_hash' => $this->hash($before), 'after_hash' => $this->hash($after), 'reason' => $reason, 'actor_id' => $actor->id, 'recorded_at' => now()->startOfSecond()]);
            $organization->update($fields);
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'organization.management_updated', 'subject_type' => 'organization', 'subject_id' => $organization->id, 'metadata' => ['revision' => $revision + 1, 'changed_fields' => array_keys(array_filter($fields, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH)), 'resumed_cohorts' => $resuming ? count($parentIds) : 0]]);
        }, 3);
    }

    public function history(OrganizationManagementState $state, OrganizationManagementChange $change): ?array
    {
        try {
            if ($change->organization_management_state_id !== $state->id || $change->number < 1 || $change->number > $state->revision || ! $change->recorded_at || $change->recorded_at->isFuture()) {
                return null;
            }
            $result = [];
            foreach (['before', 'after'] as $side) {
                $definition = $change->{$side.'_definition'};
                if (! is_array($definition) || ! hash_equals($change->{$side.'_hash'}, $this->hash($definition)) || ($definition['schema'] ?? null) !== 1 || ($definition['organization_id'] ?? null) !== $state->organization_id) {
                    return null;
                }
                Validator::make($definition, ['name' => 'required|string|max:255', 'type' => 'required|in:company,university', 'status' => 'required|string|max:30'])->validate();
                $core = array_intersect_key($definition, array_flip(['name', 'type', 'status']));
                if (! mb_check_encoding($core['name'], 'UTF-8') || ($side === 'after' && $core !== $this->fields($core)) || $definition !== ['schema' => 1, 'organization_id' => $state->organization_id, ...$core]) {
                    return null;
                }
                $result[$side] = $definition;
            }

            $reason = $change->reason;
            if ($result['before']['status'] !== 'suspended' && $result['after']['status'] === 'suspended') {
                Validator::make(['reason' => $reason], ['reason' => 'required|string|min:3|max:2000'])->validate();
                if (! mb_check_encoding($reason, 'UTF-8')) {
                    return null;
                }
            } elseif ($reason !== null) {
                return null;
            }

            return ['number' => $change->number, 'recorded_at' => $change->recorded_at, 'reason' => $reason, ...$result];
        } catch (Throwable) {
            return null;
        }
    }
}
