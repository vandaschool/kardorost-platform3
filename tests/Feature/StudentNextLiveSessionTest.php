<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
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

class StudentNextLiveSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Tehran'));
        $this->student = User::factory()->create();
        $this->student->roles()->attach(Role::where('key', 'student')->value('id'));
    }

    private function enrollment(array $attributes = []): Enrollment
    {
        return Enrollment::factory()->create($attributes + ['user_id' => $this->student->id]);
    }

    private function liveClass(Enrollment $enrollment, array $attributes = []): LiveSession
    {
        return LiveSession::factory()->create($attributes + ['cohort_id' => $enrollment->cohort_id]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'live_sessions', 'attendances', 'payments', 'payment_allocations', 'installments', 'refunds', 'organization_licenses', 'organization_seats', 'lesson_progress', 'learning_reward_events', 'audit_events', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function test_empty_student_has_no_fabricated_next_class(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
        $this->assertSame($before, $this->snapshot());
    }

    public static function inaccessibleStatuses(): array
    {
        return [['pending_payment'], ['cancelled'], ['expired']];
    }

    #[DataProvider('inaccessibleStatuses')]
    public function test_non_active_enrollment_cannot_expose_a_next_class(string $status): void
    {
        $this->liveClass($this->enrollment(['status' => $status]));
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
    }

    public function test_other_owner_and_other_cohort_are_excluded_even_for_same_course(): void
    {
        $owned = $this->enrollment();
        $otherCohort = Cohort::factory()->create(['course_id' => $owned->course_id]);
        $foreign = $this->enrollment(['user_id' => User::factory()->create()->id, 'cohort_id' => $otherCohort->id, 'course_id' => $owned->course_id]);
        $this->liveClass($foreign);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
    }

    public function test_draft_finished_and_invalid_time_range_sessions_are_not_selected(): void
    {
        $enrollment = $this->enrollment();
        $this->liveClass($enrollment, ['is_published' => false]);
        $this->liveClass($enrollment, ['starts_at' => now()->subHours(2), 'ends_at' => now()->subSecond()]);
        $this->liveClass($enrollment, ['starts_at' => now()->addHours(3), 'ends_at' => now()->addHour()]);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
    }

    public function test_nearest_class_uses_all_active_enrollments_beyond_three_home_previews(): void
    {
        $old = $this->enrollment();
        $wanted = $this->liveClass($old, ['starts_at' => now()->addMinutes(20), 'ends_at' => now()->addHour()]);
        for ($i = 0; $i < 4; $i++) {
            $this->liveClass($this->enrollment(), ['starts_at' => now()->addHours(2 + $i), 'ends_at' => now()->addHours(3 + $i)]);
        }
        $before = $this->snapshot();
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->has('enrollments', 3)->where('stats.active', 5)->where('next_session.id', $wanted->id)->where('next_session.enrollment_id', $old->id)->where('next_session.ongoing', false)->where('next_session.url', '/learning/'.$old->id.'?tab=sessions#live-'.$wanted->id));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_ongoing_class_is_first_and_end_boundary_matches_classroom_access(): void
    {
        $enrollment = $this->enrollment();
        $ongoing = $this->liveClass($enrollment, ['starts_at' => now()->subHour(), 'ends_at' => now()]);
        $future = $this->liveClass($enrollment);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session.id', $ongoing->id)->where('next_session.ongoing', true));
        $this->travel(1)->seconds();
        $this->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session.id', $future->id)->where('next_session.ongoing', false));
    }

    public function test_ties_have_stable_session_id_order_and_only_minimal_private_safe_fields(): void
    {
        $enrollment = $this->enrollment();
        $first = $this->liveClass($enrollment, ['title' => '<script>SOFTWARE-ONLY-NEXT-CLASS</script>', 'provider' => 'zoom', 'meeting_url' => 'https://zoom.us/j/PRIVATE-MEETING-122', 'recording_url' => 'https://example.test/PRIVATE-RECORDING-122.m3u8']);
        $this->liveClass($enrollment);
        $expected = ['id' => $first->id, 'enrollment_id' => $enrollment->id, 'title' => $first->title, 'course_title' => $enrollment->course->title, 'cohort_title' => $enrollment->cohort->title, 'provider' => 'zoom', 'starts_at' => $first->starts_at->toIso8601String(), 'ends_at' => $first->ends_at->toIso8601String(), 'ongoing' => false, 'url' => '/learning/'.$enrollment->id.'?tab=sessions#live-'.$first->id];
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session', fn ($row) => $row->toArray() === $expected))->assertDontSee('PRIVATE-MEETING-122')->assertDontSee('PRIVATE-RECORDING-122');
    }

    public function test_catalog_unpublication_does_not_hide_a_class_from_an_existing_active_student(): void
    {
        $course = Course::factory()->create(['is_published' => false]);
        $cohort = Cohort::factory()->create(['course_id' => $course->id]);
        $wanted = $this->liveClass($this->enrollment(['course_id' => $course->id, 'cohort_id' => $cohort->id]));
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session.id', $wanted->id));
    }

    public function test_mismatched_enrollment_course_and_cohort_cannot_expose_a_class(): void
    {
        $enrollment = $this->enrollment();
        $this->liveClass($enrollment);
        $enrollment->update(['course_id' => Course::factory()->create()->id]);
        $this->actingAs($this->student)->get('/student')->assertInertia(fn (Assert $p) => $p->where('next_session', null));
    }
}
