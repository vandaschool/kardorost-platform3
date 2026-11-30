<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\OrganizationCreationRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OrganizationCreation
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['organization' => $message]);
    }

    public function create(User $actor, string $requestKey, array $fields, bool $reviewed): Organization
    {
        Validator::make([...$fields, 'request_key' => $requestKey], ['request_key' => 'required|uuid', 'name' => 'required|string|min:3|max:150', 'type' => 'required|in:company,university', 'phone' => 'required|string|max:30'], [], ['request_key' => 'شناسه درخواست', 'name' => 'نام سازمان', 'type' => 'نوع سازمان', 'phone' => 'شماره مدیر'])->validate();
        $name = trim($fields['name']);
        if (! mb_check_encoding($name, 'UTF-8') || mb_strlen($name) < 3 || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            $this->fail('نام سازمان باید متن تک‌خطی معتبر باشد.');
        }
        if (! $reviewed) {
            $this->fail('نام، نوع و شماره مدیر همین سازمان را بررسی و تأیید کنید.');
        }
        $phone = Phone::normalize($fields['phone']);
        $definition = ['schema' => 1, 'name' => $name, 'type' => $fields['type'], 'phone' => $phone];
        $payloadHash = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $keyHash = hash('sha256', $actor->id.'|'.strtolower($requestKey));

        return DB::transaction(function () use ($actor, $definition, $phone, $payloadHash, $keyHash): Organization {
            $candidateId = User::where('phone', $phone)->value('id');
            User::whereIn('id', array_unique(array_filter([$actor->id, $candidateId])))->orderBy('id')->lockForUpdate()->get();
            $actor = User::findOrFail($actor->id);
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $previous = OrganizationCreationRequest::where('actor_id', $actor->id)->where('request_hash', $keyHash)->lockForUpdate()->first();
            if ($previous) {
                if (! hash_equals($previous->payload_hash, $payloadHash)) {
                    $this->fail('این درخواست با مشخصات دیگری ثبت شده است؛ صفحه را تازه و سازمان ثبت‌شده را بررسی کنید.');
                }

                return Organization::findOrFail($previous->organization_id);
            }
            $manager = $candidateId ? User::find($candidateId) : null;
            if (! $manager || $manager->phone !== $phone || ! $manager->is_active || ! $manager->phone_verified_at) {
                throw ValidationException::withMessages(['phone' => 'مدیر باید حساب فعال با همین شماره تأییدشده داشته باشد؛ مشخصات را تازه کنید.']);
            }
            $organization = Organization::create(['name' => $definition['name'], 'type' => $definition['type']]);
            $organization->members()->attach($manager->id, ['kind' => 'manager']);
            $roleChanges = $manager->roles()->syncWithoutDetaching([Role::where('key', 'org_admin')->value('id')]);
            if ($roleChanges['attached'] !== []) {
                $manager->increment('access_revision');
            }
            OrganizationCreationRequest::create(['organization_id' => $organization->id, 'actor_id' => $actor->id, 'manager_id' => $manager->id, 'request_hash' => $keyHash, 'payload_hash' => $payloadHash]);
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'organization.created', 'subject_type' => 'organization', 'subject_id' => $organization->id]);

            return $organization->fresh();
        }, 3);
    }
}
