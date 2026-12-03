<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\LiveSession;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CoachNextLiveSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2030-02-11 10:15:00', 'Asia/Tehran'));
        $this->coach = User::factory()->create();
        $this->coach->roles()->attach(Role::where('key', 'coach')->value('id'));
    }

    private function scheduledClass(array $attributes = [], array $course = []): LiveSession
    {
        $c = Course::factory()->create($course + ['coach_id' => $this->coach->id]);
        $cohort = Cohort::factory()->create(['course_id' => $c->id]);

        return LiveSession::factory()->create($attributes + ['cohort_id' => $cohort->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'is_published' => true, 'meeting_url' => 'https://meet.google.com/PRIVATE-SOFTWARE-CLASS137', 'recording_url' => 'https://example.test/PRIVATE-RECORDING137.mp4']);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'live_sessions', 'attendances', 'assignments', 'submissions', 'submission_reviews', 'enrollments', 'payments', 'installments', 'lesson_progress', 'learning_reward_events', 'audit_events', 'notifications'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

return $out;
    }

    public function test_zero_state_has_no_fake_class_or_attendance(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
        $this->assertSame($before, $this->snapshot());
    }

    public static function excluded(): array
    {
        return [['draft'], ['ended'], ['invalid_duration'], ['other_coach']];
    }

    #[DataProvider('excluded')]
    public function test_only_own_published_unended_valid_class_is_a_home_action(string $change): void
    {
        $s = $this->scheduledClass();
        match ($change) {
            'draft' => $s->update(['is_published' => false]),'ended' => $s->update(['starts_at' => now()->subHour(), 'ends_at' => now()->subSecond()]),'invalid_duration' => $s->update(['starts_at' => now()->addDays(2), 'ends_at' => now()->addDay()]),'other_coach' => $s->cohort->course->update(['coach_id' => User::factory()->create()->id])
        };
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
    }

    public static function timeBoundaries(): array
    {
        return [['ongoing', true], ['starting_now', true], ['ending_now', true], ['future', false]];
    }

    #[DataProvider('timeBoundaries')]
    public function test_time_boundary_matches_the_existing_student_class_preview(string $case, bool $ongoing): void
    {
        $start = match ($case) {
            'ongoing','ending_now' => now()->subHour(),'starting_now' => now(),default => now()->addHour()
        };
        $end = $case === 'ending_now' ? now() : $start->copy()->addHours(2);
        $s = $this->scheduledClass(['starts_at' => $start, 'ends_at' => $end]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_session.id', $s->id)->where('next_session.ongoing', $ongoing));
    }

    public function test_class_metadata_uses_all_current_courses_independent_of_filters_enrollment_counts_and_publication(): void
    {
        $s = $this->scheduledClass(course: ['is_published' => false]);
        $cohort = $s->cohort;
        $course = $cohort->course;
        for ($i = 0; $i < 21; $i++) {
            Course::factory()->create(['coach_id' => $this->coach->id]);
        }$before = $this->snapshot();
        $this->actingAs($this->coach)->get('/coach?q=NO-MATCH137&page=3')->assertInertia(fn (Assert $p) => $p->has('courses', 0)->has('next_session', 9)->where('next_session.id', $s->id)->where('next_session.title', $s->title)->where('next_session.course_title', $course->title)->where('next_session.cohort_title', $cohort->title)->where('next_session.provider', $s->provider)->where('next_session.starts_at', $s->starts_at->toIso8601String())->where('next_session.ends_at', $s->ends_at->toIso8601String())->where('next_session.url', '/teaching/'.$course->id.'?cohort='.$cohort->id.'&tab=sessions#live-'.$s->id)->missing('next_session.meeting_url')->missing('next_session.recording_url')->missing('next_session.enrollment_id'));
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('attendances', 0);
        Http::assertNothingSent();
    }

    public function test_nearest_start_and_then_id_give_stable_order_and_ongoing_precedes_future(): void
    {
        $first = $this->scheduledClass(['starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour()]);
        $this->scheduledClass(['starts_at' => $first->starts_at, 'ends_at' => $first->ends_at]);
        $this->scheduledClass(['starts_at' => now()->addMinute(), 'ends_at' => now()->addHours(2)]);
        $this->actingAs($this->coach)->get('/coach')->assertInertia(fn (Assert $p) => $p->where('next_session.id', $first->id)->where('next_session.ongoing', true));
    }

    public function test_internal_link_selects_the_sessions_tab_and_second_cohort_without_business_writes(): void
    {
        $s = $this->scheduledClass();
        $cohort = $s->cohort;
        Cohort::factory()->create(['course_id' => $cohort->course_id]);
        $before = $this->snapshot();
        $this->actingAs($this->coach)->get('/teaching/'.$cohort->course_id.'?cohort='.$cohort->id.'&tab=sessions')->assertInertia(fn (Assert $p) => $p->where('cohort.id', $cohort->id)->where('initial_tab', 'sessions')->where('sessions.0.id',$s->id));
        $this->assertSame($before,$this->snapshot());
    }
}
