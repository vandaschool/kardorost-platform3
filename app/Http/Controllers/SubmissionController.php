<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Notifications\AssignmentReviewed;
use App\Services\LearningAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubmissionController extends Controller
{
    public function store(Request $request, Enrollment $enrollment, Assignment $assignment, LearningAccess $access): RedirectResponse
    {
        $access->learn($request->user(), $enrollment);
        abort_unless($assignment->cohort_id === $enrollment->cohort_id && $assignment->available(), 403);
        $data = $request->validate(['body' => 'nullable|required_without:file|string|max:12000', 'file' => 'nullable|required_without:body|file|mimes:pdf,jpg,jpeg,png,docx|max:10240', 'expected_version' => 'required|integer|min:0']);
        $path = null;
        try {
            DB::transaction(function () use ($request, $data, $enrollment, $assignment, $access, &$path) {
                $cohort = Cohort::whereKey($enrollment->cohort_id)->sharedLock()->firstOrFail();
                $enrollment = Enrollment::whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
                $assignment = Assignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
                $actor = User::whereKey($request->user()->id)->sharedLock()->first();
                abort_unless($actor?->phone_verified_at, 403);
                $access->learn($actor, $enrollment);
                abort_unless($assignment->cohort_id === $enrollment->cohort_id && $cohort->id === $enrollment->cohort_id && $cohort->course_id === $enrollment->course_id, 403);
                if (! $assignment->open()) {
                    throw ValidationException::withMessages(['body' => 'مهلت ارسال این تمرین بسته شده است.']);
                }
                $latest = Submission::where('assignment_id', $assignment->id)->where('enrollment_id', $enrollment->id)->orderByDesc('version')->first();
                if (($latest?->version ?? 0) !== (int) $data['expected_version']) {
                    throw ValidationException::withMessages(['body' => 'پاسخ جدیدتری ثبت شده است. صفحه را به‌روز کنید.']);
                }
                if ($latest?->status === 'reviewed') {
                    throw ValidationException::withMessages(['body' => 'پاسخ بررسی شده است؛ ارسال مجدد نیازمند درخواست اصلاح مربی است.']);
                }
                if ($request->hasFile('file')) {
                    $path = $request->file('file')->store('submissions', 'learning');
                }
                $name = $request->hasFile('file') ? mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '_', str_replace(['\\', '/'], '_', $request->file('file')->getClientOriginalName())), 0, 200) : null;
                $submission = Submission::create(['assignment_id' => $assignment->id, 'enrollment_id' => $enrollment->id, 'version' => ($latest?->version ?? 0) + 1, 'body' => $data['body'] ?? null, 'file_path' => $path, 'file_name' => $name]);
                AuditEvent::create(['actor_id' => $actor->id, 'action' => 'assignment.submitted', 'subject_type' => 'submission', 'subject_id' => $submission->id, 'metadata' => ['version' => $submission->version]]);
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('learning')->delete($path);
            }throw $exception;
        }

        return back()->with('success', 'پاسخ تمرین ذخیره شد و منتظر بررسی مربی است.');
    }

    public function review(Request $request, Submission $submission, LearningAccess $access): RedirectResponse
    {
        $access->manage($request->user(), $submission->assignment->cohort->course);
        $courseId = $submission->assignment->cohort->course_id;
        $cohortId = $submission->assignment->cohort_id;
        $assignmentId = $submission->assignment_id;
        $enrollmentId = $submission->enrollment_id;
        $data = $request->validate(['status' => 'required|in:reviewed,revision_requested', 'score' => 'nullable|required_if:status,reviewed|integer|min:0|max:'.$submission->assignment->max_score, 'feedback' => 'nullable|required_if:status,revision_requested|string|max:12000', 'expected_review_version' => 'required|integer|min:0']);
        DB::transaction(function () use ($request, $submission, $data, $access, $courseId, $cohortId, $assignmentId, $enrollmentId) {
            $course = Course::whereKey($courseId)->sharedLock()->firstOrFail();
            $cohort = Cohort::whereKey($cohortId)->sharedLock()->firstOrFail();
            $enrollment = Enrollment::whereKey($enrollmentId)->lockForUpdate()->firstOrFail();
            $assignment = Assignment::whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            $submission = Submission::whereKey($submission->id)->lockForUpdate()->firstOrFail();
            $actor = User::whereKey($request->user()->id)->sharedLock()->first();
            abort_unless($actor?->phone_verified_at, 403);
            $access->manage($actor, $course);
            abort_unless($submission->enrollment_id === $enrollment->id && $submission->assignment_id === $assignment->id && $assignment->cohort_id === $cohort->id && $enrollment->cohort_id === $cohort->id && $cohort->course_id === $course->id && $enrollment->course_id === $course->id && $enrollment->status === 'active', 403);
            $latest = Submission::where('assignment_id', $submission->assignment_id)->where('enrollment_id', $enrollment->id)->max('version');
            if ((int) $latest !== $submission->version || $submission->review_version !== (int) $data['expected_review_version']) {
                throw ValidationException::withMessages(['score' => 'پاسخ یا بازخورد جدیدتری ثبت شده است. صفحه را به‌روز کنید.']);
            }
            if ($data['status'] === 'reviewed' && (int) $data['score'] > $assignment->max_score) {
                throw ValidationException::withMessages(['score' => 'نمره از سقف فعلی تمرین بیشتر است.']);
            }
            $submission->update(['status' => $data['status'], 'score' => $data['status'] === 'reviewed' ? $data['score'] : null, 'feedback' => $data['feedback'] ?? null, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_version' => $submission->review_version + 1]);
            $submission->reviews()->create(['reviewer_id' => $actor->id, 'revision' => $submission->review_version, 'status' => $submission->status, 'score' => $submission->score, 'feedback' => $submission->feedback]);
            $enrollment->user->notify(new AssignmentReviewed($submission));
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'assignment.reviewed', 'subject_type' => 'submission', 'subject_id' => $submission->id, 'metadata' => ['status' => $data['status'], 'version' => $submission->version]]);
        });

        return back()->with('success', 'بازخورد ذخیره شد و دانشجو اعلان دریافت کرد.');
    }

    public function file(Request $request, Submission $submission, LearningAccess $access): StreamedResponse
    {
        $organization = $request->user()->hasRole('org_admin') ? app(OrganizationController::class)->selected($request) : null;
        $courseId = $submission->assignment->cohort->course_id;
        $cohortId = $submission->assignment->cohort_id;
        $assignmentId = $submission->assignment_id;
        $enrollmentId = $submission->enrollment_id;
        $stream = null;
        try {
            return DB::transaction(function () use ($request, $submission, $access, $organization, $courseId, $cohortId, $assignmentId, $enrollmentId, &$stream): StreamedResponse {
                $course = Course::whereKey($courseId)->sharedLock()->firstOrFail();
                $cohort = Cohort::whereKey($cohortId)->sharedLock()->firstOrFail();
                $enrollment = Enrollment::whereKey($enrollmentId)->sharedLock()->firstOrFail();
                $assignment = Assignment::whereKey($assignmentId)->sharedLock()->firstOrFail();
                $submission = Submission::whereKey($submission->id)->sharedLock()->firstOrFail();
                $organization = $organization ? Organization::whereKey($organization->id)->sharedLock()->first() : null;
                $accounts = User::whereIn('id', [$request->user()->id, $enrollment->user_id])->orderBy('id')->sharedLock()->get()->keyBy('id');
                $actor = $accounts->get($request->user()->id);
                abort_unless($actor?->is_active && $actor->phone_verified_at, 403);
                abort_unless($submission->enrollment_id === $enrollment->id && $submission->assignment_id === $assignment->id && $assignment->cohort_id === $cohort->id && $enrollment->cohort_id === $cohort->id && $cohort->course_id === $course->id && $enrollment->course_id === $course->id, 403);
                $enrollment->setRelation('course', $course);
                $submission->setRelation('enrollment', $enrollment);
                $access->download($actor, $submission, $organization);
                $disk = Storage::disk('learning');
                abort_unless($submission->file_path && $disk->exists($submission->file_path), 404);
                $response = $disk->download($submission->file_path, $submission->file_name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive']);
                $stream = $disk->readStream($submission->file_path);
                abort_unless(is_resource($stream), 404);
                $response->setCallback(static function () use ($stream): void {
                    try {
                        fpassthru($stream);
                    } finally {
                        fclose($stream);
                    }
                });

                return $response;
            });
        } catch (\Throwable $exception) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw $exception;
        }
    }
}
