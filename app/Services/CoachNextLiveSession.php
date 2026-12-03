<?php

namespace App\Services;

use App\Models\LiveSession;
use App\Models\User;

class CoachNextLiveSession
{
    /** The caller holds the current verified coach's account lock through DTO preparation. */
    public function preview(User $coach): ?array
    {
        $at = now();
        $session = LiveSession::query()
            ->join('cohorts', 'cohorts.id', '=', 'live_sessions.cohort_id')
            ->join('courses', 'courses.id', '=', 'cohorts.course_id')
            ->where('courses.coach_id', $coach->id)
            ->where('live_sessions.is_published', true)
            ->where('live_sessions.ends_at', '>=', $at)
            ->whereColumn('live_sessions.ends_at', '>=', 'live_sessions.starts_at')
            ->orderBy('live_sessions.starts_at')->orderBy('live_sessions.id')
            ->first(['live_sessions.id', 'live_sessions.title', 'live_sessions.provider', 'live_sessions.starts_at', 'live_sessions.ends_at', 'courses.id as course_id', 'courses.title as course_title', 'cohorts.id as cohort_id', 'cohorts.title as cohort_title']);
        if (! $session) {
            return null;
        }

        return ['id' => $session->id, 'title' => $session->title, 'course_title' => $session->course_title, 'cohort_title' => $session->cohort_title, 'provider' => $session->provider, 'starts_at' => $session->starts_at->toIso8601String(), 'ends_at' => $session->ends_at->toIso8601String(), 'ongoing' => $session->starts_at->lessThanOrEqualTo($at), 'url' => route('teaching.course', ['course' => $session->course_id, 'cohort' => $session->cohort_id, 'tab' => 'sessions'], false).'#live-'.$session->id];
    }
}
