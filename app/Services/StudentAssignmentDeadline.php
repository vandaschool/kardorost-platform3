<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class StudentAssignmentDeadline
{
    /** The caller holds the current verified student's account lock through DTO preparation. */
    public function preview(User $student): ?array
    {
        $at = now();
        $latest = DB::table('submissions')->select('status')->whereColumn('submissions.assignment_id', 'assignments.id')->whereColumn('submissions.enrollment_id', 'enrollments.id')->orderByDesc('version')->orderByDesc('id')->limit(1);
        $task = Assignment::query()
            ->join('enrollments', 'enrollments.cohort_id', '=', 'assignments.cohort_id')
            ->join('cohorts', 'cohorts.id', '=', 'assignments.cohort_id')
            ->join('courses', 'courses.id', '=', 'cohorts.course_id')
            ->where('enrollments.user_id', $student->id)->where('enrollments.status', 'active')
            ->whereColumn('enrollments.course_id', 'cohorts.course_id')
            ->where('assignments.is_published', true)
            ->where(fn ($query) => $query->whereNull('assignments.available_at')->orWhere('assignments.available_at', '<=', $at))
            ->where('assignments.closes_at', '>', $at)
            ->whereNotExists(function (QueryBuilder $query): void {
                $query->selectRaw('1')->from('submissions as submitted')
                    ->whereColumn('submitted.assignment_id', 'assignments.id')->whereColumn('submitted.enrollment_id', 'enrollments.id')
                    ->whereIn('submitted.status', ['submitted', 'reviewed'])
                    ->where('submitted.version', function (QueryBuilder $versions): void {
                        $versions->from('submissions as newer')->selectRaw('MAX(newer.version)')->whereColumn('newer.assignment_id', 'assignments.id')->whereColumn('newer.enrollment_id', 'enrollments.id');
                    });
            })
            ->orderBy('assignments.closes_at')->orderBy('assignments.id')->orderBy('enrollments.id')
            ->select(['assignments.id', 'assignments.title', 'assignments.closes_at', 'enrollments.id as enrollment_id', 'courses.title as course_title', 'cohorts.title as cohort_title'])
            ->selectSub($latest, 'latest_status')->first();
        if (! $task) {
            return null;
        }

        return ['id' => $task->id, 'enrollment_id' => (int) $task->enrollment_id, 'title' => $task->title, 'course_title' => $task->course_title, 'cohort_title' => $task->cohort_title, 'closes_at' => $task->closes_at->toIso8601String(), 'revision_requested' => $task->latest_status === 'revision_requested', 'url' => route('learning.room', ['enrollment' => $task->enrollment_id, 'tab' => 'assignments'], false).'#assignment-'.$task->id];
    }
}
