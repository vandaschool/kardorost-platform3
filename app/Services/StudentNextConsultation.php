<?php

namespace App\Services;

use App\Models\ConsultationSlot;
use App\Models\User;

class StudentNextConsultation
{
    /** The caller holds the current verified student's account lock through DTO preparation. */
    public function preview(User $student): ?array
    {
        $at = now();
        $slot = ConsultationSlot::query()
            ->join('consultations', 'consultations.consultation_slot_id', '=', 'consultation_slots.id')
            ->join('users as consultation_coaches', 'consultation_coaches.id', '=', 'consultation_slots.coach_id')
            ->where('consultations.student_id', $student->id)
            ->where('consultations.status', 'confirmed')
            ->where('consultation_slots.ends_at', '>', $at)
            ->whereColumn('consultation_slots.ends_at', '>', 'consultation_slots.starts_at')
            ->orderBy('consultation_slots.starts_at')->orderBy('consultation_slots.id')->orderBy('consultations.id')
            ->first(['consultations.id as booking_id', 'consultation_coaches.name as coach_name', 'consultation_slots.provider', 'consultation_slots.starts_at', 'consultation_slots.ends_at']);
        if (! $slot) {
            return null;
        }

        return ['id' => (int) $slot->booking_id, 'coach_name' => $slot->coach_name, 'provider' => $slot->provider, 'starts_at' => $slot->starts_at->toIso8601String(), 'ends_at' => $slot->ends_at->toIso8601String(), 'ongoing' => $slot->starts_at->lessThanOrEqualTo($at), 'url' => route('consultations', ['view' => 'student', 'focus' => $slot->booking_id], false).'#consultation-'.$slot->booking_id];
    }
}
