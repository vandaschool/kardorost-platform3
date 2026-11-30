<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCreationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CourseCreation
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['course' => $message]);
    }

    public function create(User $actor, string $requestKey, array $fields, bool $reviewed): Course
    {
        Validator::make([...$fields, 'request_key' => $requestKey], ['request_key' => 'required|uuid', 'title' => 'required|string|min:3|max:150', 'description' => 'required|string|min:3|max:5000', 'stage' => 'required|integer|between:1,3', 'price' => 'required|integer|min:0|max:1000000000', 'capacity' => 'required|integer|between:1,10000', 'format' => 'required|in:live,recorded,hybrid', 'is_published' => 'required|boolean'], [], ['request_key' => 'شناسه درخواست', 'title' => 'عنوان دوره', 'description' => 'توضیح دوره', 'stage' => 'مرحله', 'price' => 'قیمت به تومان', 'capacity' => 'ظرفیت نوبت اول', 'format' => 'شیوه برگزاری', 'is_published' => 'انتشار دوره'])->validate();
        $title = trim($fields['title']);
        $description = trim($fields['description']);
        if (! mb_check_encoding($title, 'UTF-8') || mb_strlen($title) < 3 || preg_match('/[\x00-\x1F\x7F]/u', $title) || ! mb_check_encoding($description, 'UTF-8') || mb_strlen($description) < 3 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description)) {
            $this->fail('عنوان تک‌خطی و توضیح دوره باید متن معتبر باشند.');
        }
        if (! $reviewed) {
            $this->fail('مشخصات دوره، قیمت به تومان و ظرفیت نوبت اول را بررسی و تأیید کنید.');
        }
        $definition = ['schema' => 1, 'title' => $title, 'description' => $description, 'stage' => (int) $fields['stage'], 'price_toman' => (int) $fields['price'], 'capacity' => (int) $fields['capacity'], 'format' => $fields['format'], 'is_published' => (bool) $fields['is_published']];
        $payloadHash = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $keyHash = hash('sha256', $actor->id.'|'.strtolower($requestKey));

        return DB::transaction(function () use ($actor, $definition, $payloadHash, $keyHash): Course {
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->is_active && $actor->hasRole('admin'), 403);
            $previous = CourseCreationRequest::where('actor_id', $actor->id)->where('request_hash', $keyHash)->lockForUpdate()->first();
            if ($previous) {
                if (! hash_equals($previous->payload_hash, $payloadHash) || ! Cohort::whereKey($previous->initial_cohort_id)->where('course_id', $previous->course_id)->exists()) {
                    $this->fail('این درخواست با مشخصات دیگری ثبت شده یا منبع آن تغییر کرده است؛ صفحه را تازه و دوره ثبت‌شده را بررسی کنید.');
                }

                return Course::findOrFail($previous->course_id);
            }
            $slug = Str::substr(Str::slug($definition['title']), 0, 180);
            $course = Course::create(['title' => $definition['title'], 'slug' => ($slug !== '' ? $slug : 'course').'-'.Str::lower(Str::random(10)), 'description' => $definition['description'], 'stage' => $definition['stage'], 'price' => $definition['price_toman'] * 10, 'is_published' => $definition['is_published']]);
            $cohort = Cohort::create(['course_id' => $course->id, 'title' => 'نوبت اول', 'format' => $definition['format'], 'capacity' => $definition['capacity'], 'starts_at' => null, 'registration_open' => true, 'installment_enabled' => false, 'manual_payment_enabled' => false]);
            CourseCreationRequest::create(['course_id' => $course->id, 'initial_cohort_id' => $cohort->id, 'actor_id' => $actor->id, 'request_hash' => $keyHash, 'payload_hash' => $payloadHash]);
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'course.created', 'subject_type' => 'course', 'subject_id' => $course->id]);

            return $course->fresh();
        }, 3);
    }
}
