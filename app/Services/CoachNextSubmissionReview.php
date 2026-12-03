<?php

namespace App\Services;

use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Query\Builder;

class CoachNextSubmissionReview
{
    /** The caller holds the current verified coach's account lock through DTO preparation. */
    public function preview(User $coach): ?array
    {
        $submission = Submission::query()
            ->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')
            ->join('enrollments', 'enrollments.id', '=', 'submissions.enrollment_id')
            ->join('cohorts', 'cohorts.id', '=', 'assignments.cohort_id')
            ->join('courses', 'courses.id', '=', 'cohorts.course_id')
            ->join('users as submission_students', 'submission_students.id', '=', 'enrollments.user_id')
            ->where('courses.coach_id', $coach->id)
            ->where('enrollments.status', 'active')
            ->whereColumn('enrollments.course_id', 'courses.id')
            ->whereColumn('enrollments.cohort_id', 'cohorts.id')
            ->where('submissions.status', 'submitted')
            ->where('submissions.version', function (Builder $query): void {
                $query->from('submissions as newer')->selectRaw('MAX(newer.version)')
                    ->whereColumn('newer.assignment_id', 'submissions.assignment_id')
                    ->whereColumn('newer.enrollment_id', 'submissions.enrollment_id');
            })
            ->orderBy('submissions.created_at')->orderBy('submissions.id')
            ->first(['submissions.id', 'submissions.version', 'submissions.created_at', 'assignments.title', 'courses.id as course_id', 'courses.title as course_title', 'cohorts.id as cohort_id', 'cohorts.title as cohort_title', 'submission_students.name as student_name']);
        if (! $submission) {
            return null;
        }

        return ['id' => $submission->id, 'version' => $submission->version, 'title' => $submission->title, 'course_title' => $submission->course_title, 'cohort_title' => $submission->cohort_title, 'student_name' => $submission->student_name, 'submitted_at' => $submission->created_at->toIso8601String(), 'url' => route('teaching.course', ['course' => $submission->course_id, 'cohort' => $submission->cohort_id, 'tab' => 'assignments'], false).'#submission-'.$submission->id];
    }
}
