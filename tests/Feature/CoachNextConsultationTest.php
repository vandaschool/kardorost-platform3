<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\ConsultationSlot;
use App\Models\Course;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CoachNextConsultationTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Tehran'));
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->coach = User::factory()->create();
        $this->coach->roles()->attach(Role::where('key', 'coach')->value('id'));
    }

    private function booking(array $attributes = [], array $slotAttributes = []): Consultation
    {
        $slot = ConsultationSlot::factory()->create($slotAttributes + ['coach_id' => $this->coach->id, 'booked' => true]);

        return Consultation::factory()->create($attributes + ['student_id' => $this->student->id, 'consultation_slot_id' => $slot->id, 'topic' => 'PRIVATE-SOFTWARE-TOPIC-129', 'shared_summary' => 'PRIVATE-SOFTWARE-SUMMARY-129', 'amount' => 1000000]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['courses', 'users', 'role_user', 'consultation_slots', 'consultations', 'consultation_requests', 'consultation_grants', 'consultation_grant_uses', 'package_purchases', 'payments', 'installments', 'payment_allocations', 'notifications', 'audit_events', 'enrollments', 'lesson_progress'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function test_empty_home_has_no_fabricated_consultation_and_writes_nothing(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation', null));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_old_nearest_confirmed_booking_beyond_directory_page_one_has_only_seven_safe_fields(): void
    {
        $target = $this->booking([], ['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
        foreach (range(1, 13) as $i) {
            $this->booking([], ['starts_at' => now()->addDays($i), 'ends_at' => now()->addDays($i)->addHour()]);
        }
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->has('next_consultation', 7)->where('next_consultation.id', $target->id)->where('next_consultation.student_name', $this->student->name)->where('next_consultation.provider', 'meet')->where('next_consultation.starts_at', $target->slot->starts_at->toIso8601String())->where('next_consultation.ends_at', $target->slot->ends_at->toIso8601String())->where('next_consultation.ongoing', false)->where('next_consultation.url', '/consultations?view=coach&focus='.$target->id.'#consultation-'.$target->id)->missing('next_consultation.topic')->missing('next_consultation.shared_summary')->missing('next_consultation.amount')->missing('next_consultation.meeting_url'));
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function excludedStatuses(): array
    {
        return [['pending_payment'], ['expired'], ['cancelled'], ['completed'], ['no_show']];
    }

    #[DataProvider('excludedStatuses')]
    public function test_only_confirmed_bookings_are_actionable_on_home(string $status): void
    {
        $this->booking(['status' => $status, 'expires_at' => now()->subMinute()]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation', null));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_other_coach_booking_is_excluded_even_when_earlier_or_for_same_student(): void
    {
        $this->booking([], ['coach_id' => User::factory()->create()->id, 'starts_at' => now()->addMinutes(5), 'ends_at' => now()->addHour()]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation', null));
    }

    public static function timeBoundaries(): array
    {
        return [['-60 minutes', '+30 minutes', true], ['now', '+60 minutes', true], ['-60 minutes', 'now', null], ['-60 minutes', '-1 second', null], ['+60 minutes', '+60 minutes', null], ['+120 minutes', '+60 minutes', null]];
    }

    #[DataProvider('timeBoundaries')]
    public function test_ongoing_end_boundary_and_invalid_ranges_match_consultation_entry_window(string $start, string $end, ?bool $ongoing): void
    {
        $booking = $this->booking([], ['starts_at' => now()->modify($start), 'ends_at' => now()->modify($end)]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(function (Assert $p) use ($booking, $ongoing) {
            if ($ongoing === null) {
                $p->where('next_consultation', null);
            } else {
                $p->where('next_consultation.id', $booking->id)->where('next_consultation.ongoing', $ongoing);
            }
        });
    }

    public function test_ongoing_booking_precedes_a_later_upcoming_one(): void
    {
        $wanted = $this->booking([], ['starts_at' => now()->subMinutes(20), 'ends_at' => now()->addMinutes(10)]);
        $this->booking([], ['starts_at' => now()->addMinute(), 'ends_at' => now()->addHour()]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation.id', $wanted->id)->where('next_consultation.ongoing', true));
    }

    public function test_equal_starts_are_stable_by_slot_then_booking_id(): void
    {
        $first = ConsultationSlot::factory()->create(['coach_id' => $this->coach->id, 'booked' => true]);
        $second = ConsultationSlot::factory()->create(['coach_id' => $this->coach->id, 'starts_at' => $first->starts_at, 'ends_at' => $first->ends_at, 'booked' => true]);
        Consultation::factory()->create(['student_id' => $this->student->id, 'consultation_slot_id' => $second->id]);
        $wanted = Consultation::factory()->create(['student_id' => $this->student->id, 'consultation_slot_id' => $first->id]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation.id', $wanted->id));
    }

    public function test_existing_confirmed_booking_survives_catalog_unpublication_and_missing_meeting_url(): void
    {
        $wanted = $this->booking([], ['published' => false, 'meeting_url' => null]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation.id', $wanted->id)->missing('next_consultation.meeting_url'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_current_student_name_is_displayed_without_inventing_cancellation_for_an_inactive_student(): void
    {
        $wanted = $this->booking();
        $this->student->update(['name' => 'نام جاری صرفاً آزمایشی۱۳۰', 'is_active' => false]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_consultation.id', $wanted->id)->where('next_consultation.student_name', 'نام جاری صرفاً آزمایشی۱۳۰'));
        $this->assertSame($before, $this->snapshot());
    }

    public static function otherRoles(): array
    {
        return [['student'], ['admin'], ['org_admin']];
    }

    #[DataProvider('otherRoles')]
    public function test_other_roles_cannot_read_coach_home_consultation(string $role): void
    {
        $this->booking();
        $other = User::factory()->create();
        $other->roles()->attach(Role::where('key', $role)->value('id'));
        $before = $this->snapshot();
        $this->actingAs($other)->get('/coach')->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_course_directory_filters_do_not_hide_independent_confirmed_coach_consultation(): void
    {
        $booking = $this->booking();
        Course::factory()->create(['coach_id' => $this->coach->id, 'title' => 'Known software course130']);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach?q=no-matching-course130')->assertInertia(fn (Assert $p) => $p->has('courses', 0)->where('stats.courses', 1)->where('next_consultation.id', $booking->id));
        $this->assertSame($before, $this->snapshot());
    }
}
