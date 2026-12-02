<?php

namespace App\Services;

use App\Models\ConsultationSlot;
use App\Models\User;

class CoachNextConsultation
{
    /** The caller holds the current verified coach's account lock through DTO preparation. */
    public function preview(User $coach): ?array
    {
        $at = now();
        $slot = ConsultationSlot::query()
            ->join('consultations', 'consultations.consultation_slot_id', '=', 'consultation_slots.id')
            ->join('users as consultation_students', 'consultation_students.id', '=', 'consultations.student_id')
            ->where('consultation_slots.coach_id', $coach->id)
            ->where('consultations.status', 'confirmed')
            ->where('consultation_slots.ends_at', '>', $at)
            ->whereColumn('consultation_slots.ends_at', '>', 'consultation_slots.starts_at')
            ->orderBy('consultation_slots.starts_at')->orderBy('consultation_slots.id')->orderBy('consultations.id')
            ->first(['consultations.id as booking_id', 'consultation_students.name as student_name', 'consultation_slots.provider', 'consultation_slots.starts_at', 'consultation_slots.ends_at']);
        if (! $slot) {
            return null;
        }

        return ['id' => (int) $slot->booking_id, 'student_name' => $slot->student_name, 'provider' => $slot->provider, 'starts_at' => $slot->starts_at->toIso8601String(), 'ends_at' => $slot->ends_at->toIso8601String(), 'ongoing' => $slot->starts_at->lessThanOrEqualTo($at), 'url' => route('consultations', ['view' => 'coach', 'focus' => $slot->booking_id], false).'#consultation-'.$slot->booking_id];
    }
}
