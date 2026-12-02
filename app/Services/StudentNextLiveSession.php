<?php

namespace App\Services;

use App\Models\LiveSession;
use App\Models\User;

class StudentNextLiveSession
{
    /** The caller holds the current verified student's account lock through DTO preparation. */
    public function preview(User $student): ?array
    {
        $at = now();
        $session = LiveSession::query()
            ->join('enrollments', 'enrollments.cohort_id', '=', 'live_sessions.cohort_id')
            ->join('cohorts', 'cohorts.id', '=', 'live_sessions.cohort_id')
            ->join('courses', 'courses.id', '=', 'cohorts.course_id')
            ->where('enrollments.user_id', $student->id)
            ->where('enrollments.status', 'active')
            ->whereColumn('enrollments.course_id', 'cohorts.course_id')
            ->where('live_sessions.is_published', true)
            ->where('live_sessions.ends_at', '>=', $at)
            ->whereColumn('live_sessions.ends_at', '>=', 'live_sessions.starts_at')
            ->orderBy('live_sessions.starts_at')->orderBy('live_sessions.id')->orderBy('enrollments.id')
            ->first(['live_sessions.id', 'live_sessions.title', 'live_sessions.provider', 'live_sessions.starts_at', 'live_sessions.ends_at', 'enrollments.id as enrollment_id', 'courses.title as course_title', 'cohorts.title as cohort_title']);
        if (! $session) {
            return null;
        }

        return ['id' => $session->id, 'enrollment_id' => (int) $session->enrollment_id, 'title' => $session->title, 'course_title' => $session->course_title, 'cohort_title' => $session->cohort_title, 'provider' => $session->provider, 'starts_at' => $session->starts_at->toIso8601String(), 'ends_at' => $session->ends_at->toIso8601String(), 'ongoing' => $session->starts_at->lessThanOrEqualTo($at), 'url' => route('learning.room', ['enrollment' => $session->enrollment_id, 'tab' => 'sessions'], false).'#live-'.$session->id];
    }
}
