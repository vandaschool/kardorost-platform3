<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseCoachState;
use App\Models\Role;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CourseCoachAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $first;

    private User $second;

    private User $third;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->admin = $this->user('admin');
        $this->first = $this->user('coach');
        $this->second = $this->user('coach');
        $this->third = $this->user('coach');
        $this->course = Course::factory()->create(['title' => 'Software-only coach assignment111', 'coach_id' => $this->first->id, 'price' => 1000000])->fresh();
        $cohort = Cohort::factory()->create(['course_id' => $this->course->id]);
        app(EnrollmentService::class)->reserve($this->user('student'), $cohort);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function payload(?int $target, int $revision = 0, ?Course $source = null): array
    {
        $source ??= $this->course;

        return ['coach_id' => $target, 'revision' => $revision, 'fingerprint' => hash('sha256', json_encode(['schema' => 1, 'course_id' => $source->id, 'coach_id' => $source->coach_id === null ? null : (int) $source->coach_id], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 'reviewed' => true];
    }

    private function assign(array $data): TestResponse
    {
        return $this->actingAs($this->admin)->patchJson('/admin/courses/'.$this->course->id.'/coach', $data);
    }

    private function independent(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'cohort_installments', 'cohort_consultation_benefits', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'submissions', 'submission_reviews', 'course_certificates', 'certificate_requests', 'consultation_grants'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $out['course_catalogue'] = hash('sha256', json_encode($this->course->fresh()->only('id', 'title', 'slug', 'description', 'price', 'stage', 'is_published'), JSON_THROW_ON_ERROR));

        return $out;
    }

    public static function missingFields(): array
    {
        return [['revision'], ['fingerprint'], ['reviewed'], ['coach_id']];
    }

    #[DataProvider('missingFields')]
    public function test_assignment_requires_the_complete_reviewed_source(string $field): void
    {
        $data = $this->payload($this->second->id);
        unset($data[$field]);
        $before = $this->independent();
        $this->assign($data)->assertUnprocessable();
        $this->assertSame($this->first->id, $this->course->fresh()->coach_id);
        $this->assertSame(0, AuditEvent::where('action', 'course.coach_assigned')->count());
        $this->assertSame($before, $this->independent());
    }

    public function test_unreviewed_selection_is_rejected_without_overwriting_current_coach(): void
    {
        $this->assign([...$this->payload($this->second->id), 'reviewed' => false])->assertUnprocessable();
        $this->assertSame($this->first->id, $this->course->fresh()->coach_id);
    }

    public function test_unchanged_selection_is_a_noop_without_an_audit_or_course_touch(): void
    {
        $before = $this->course->getAttributes();
        $independent = $this->independent();
        $this->assign($this->payload($this->first->id))->assertRedirect();
        $this->assertSame($before, $this->course->fresh()->getAttributes());
        $this->assertSame(0, AuditEvent::where('action', 'course.coach_assigned')->count());
        $this->assertSame($independent, $this->independent());
    }

    public function test_exact_retry_creates_one_assignment_audit_and_preserves_financial_contract_and_other_facts(): void
    {
        $data = $this->payload($this->second->id);
        $independent = $this->independent();
        $this->assign($data)->assertRedirect();
        $after = $this->course->fresh()->getAttributes();
        $this->assign($data)->assertRedirect();
        $this->assertSame($after, $this->course->fresh()->getAttributes());
        $this->assertSame($this->second->id, $this->course->fresh()->coach_id);
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
        $this->assertSame($independent, $this->independent());
        $this->assertDatabaseHas('installments', ['amount' => 1000000]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_stale_form_cannot_replace_another_administrators_different_choice(): void
    {
        $stale = $this->payload($this->third->id);
        $peer = $this->user('admin');
        $this->actingAs($peer)->patchJson('/admin/courses/'.$this->course->id.'/coach', $this->payload($this->second->id))->assertRedirect();
        $this->assign($stale)->assertUnprocessable();
        $this->assertSame($this->second->id, $this->course->fresh()->coach_id);
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_revision_detects_a_coach_changed_away_and_back_after_the_form_was_opened(): void
    {
        $stale = $this->payload($this->third->id);
        $this->assign($this->payload($this->second->id))->assertRedirect();
        $this->assign($this->payload($this->first->id, 1, $this->course->fresh()))->assertRedirect();
        $this->assign($stale)->assertUnprocessable();
        $this->assertSame($this->first->id, $this->course->fresh()->coach_id);
        $this->assertSame(2, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_fingerprint_detects_a_parent_source_change_without_a_new_assignment_revision(): void
    {
        $stale = $this->payload($this->third->id);
        Course::whereKey($this->course->id)->update(['coach_id' => $this->second->id]);
        $this->assign($stale)->assertUnprocessable();
        $this->assertSame($this->second->id, $this->course->fresh()->coach_id);
    }

    public function test_a_course_source_fingerprint_cannot_be_replayed_for_another_course(): void
    {
        $other = Course::factory()->create(['coach_id' => $this->first->id]);
        $this->assign($this->payload($this->second->id, 0, $other))->assertUnprocessable();
        $this->assertSame($this->first->id, $this->course->fresh()->coach_id);
    }

    public function test_a_fresh_explicit_removal_preserves_existing_finance_and_other_role_assignments(): void
    {
        $before = $this->independent();
        $this->assign($this->payload(null))->assertRedirect();
        $this->assertNull($this->course->fresh()->coach_id);
        $this->assertTrue($this->first->fresh()->hasRole('coach'));
        $this->assertSame($before, $this->independent());
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_unrelated_catalogue_edits_do_not_invalidate_assignment_source_or_get_overwritten(): void
    {
        $data = $this->payload($this->second->id);
        $this->course->update(['title' => 'Different current catalogue111', 'price' => 800000, 'is_published' => false]);
        $before = $this->independent();
        $this->assign($data)->assertRedirect();
        $this->assign($data)->assertRedirect();
        $this->assertSame($before, $this->independent());
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_admin_get_returns_source_without_creating_assignment_state(): void
    {
        $before = $this->independent();
        $this->actingAs($this->admin)->get('/admin/courses')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('courses.0.coach_assignment.revision', 0)->where('courses.0.coach_assignment.available', true)->where('courses.0.coach_assignment.fingerprint', $this->payload($this->first->id)['fingerprint']));
        $this->assertDatabaseCount('course_coach_states', 0);
        $this->assertSame($before, $this->independent());
    }

    public function test_invalid_target_role_or_activity_does_not_grant_coach_access(): void
    {
        $this->second->roles()->sync(Role::where('key', 'student')->pluck('id'));
        $before = $this->independent();
        $this->assign($this->payload($this->second->id))->assertUnprocessable();
        $this->assertSame($before, $this->independent());
        User::whereKey($this->third->id)->update(['is_active' => false]);
        $before = $this->independent();
        $this->assign($this->payload($this->third->id))->assertUnprocessable();
        $this->assertSame($before, $this->independent());
        $this->assertDatabaseCount('course_coach_states', 0);
    }

    public function test_exact_noop_retry_after_target_role_loss_keeps_the_historical_assignment_without_regranting_role(): void
    {
        $payload = $this->payload($this->second->id);
        $this->assign($payload)->assertRedirect();
        $this->second->roles()->sync(Role::where('key', 'student')->pluck('id'));
        $before = $this->independent();
        $state = CourseCoachState::sole()->getAttributes();
        $this->assign($payload)->assertRedirect();
        $this->assertSame($before, $this->independent());
        $this->assertSame($state, CourseCoachState::sole()->getAttributes());
        $this->assertFalse($this->second->fresh()->hasRole('coach'));
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_original_retry_cannot_restore_its_coach_after_a_later_different_choice(): void
    {
        $payload = $this->payload($this->second->id);
        $this->assign($payload)->assertRedirect();
        $this->assign($this->payload($this->third->id, 1, $this->course->fresh()))->assertRedirect();
        $this->assign($payload)->assertUnprocessable();
        $this->assertSame($this->third->id, $this->course->fresh()->coach_id);
        $this->assertSame(2, CourseCoachState::sole()->revision);
        $this->assertSame(2, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_old_request_identity_is_scoped_to_the_same_administrator_while_a_fresh_peer_noop_is_allowed(): void
    {
        $payload = $this->payload($this->second->id);
        $this->assign($payload)->assertRedirect();
        $peer = $this->user('admin');
        $this->actingAs($peer)->patchJson('/admin/courses/'.$this->course->id.'/coach', $payload)->assertUnprocessable();
        $fresh = $this->payload($this->second->id, 1, $this->course->fresh());
        $this->actingAs($peer)->patchJson('/admin/courses/'.$this->course->id.'/coach', $fresh)->assertRedirect();
        $this->assertSame(1, CourseCoachState::sole()->revision);
        $this->assertSame(1, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public function test_noop_cannot_bypass_a_forged_source_fingerprint(): void
    {
        $this->assign([...$this->payload($this->first->id), 'fingerprint' => str_repeat('0', 64)])->assertUnprocessable();
        $this->assertDatabaseCount('course_coach_states', 0);
        $this->assertSame(0, AuditEvent::where('action', 'course.coach_assigned')->count());
    }

    public static function invalidStates(): array
    {
        return [['revision', -1], ['last_request_hash', 'invalid']];
    }

    #[DataProvider('invalidStates')]
    public function test_invalid_assignment_state_is_not_silently_reset(string $field, int|string $value): void
    {
        $this->assign($this->payload($this->second->id))->assertRedirect();
        DB::table('course_coach_states')->update([$field => $value]);
        $state = CourseCoachState::sole()->getAttributes();
        $this->assign($this->payload($this->third->id, 1, $this->course->fresh()))->assertUnprocessable();
        $this->assertSame($state, CourseCoachState::sole()->getAttributes());
        $this->assertSame($this->second->id, $this->course->fresh()->coach_id);
    }

    public function test_revision_history_prevents_accidental_migration_rollback(): void
    {
        $this->assign($this->payload($this->second->id))->assertRedirect();
        $migration = require database_path('migrations/2026_11_30_202500_create_course_coach_states_table.php');
        try {
            $migration->down();
            $this->fail('Assignment revision history must survive rollback attempts.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Course coach assignment revisions must be preserved.', $exception->getMessage());
        }
        $this->assertDatabaseCount('course_coach_states', 1);
        $this->assertSame($this->second->id, $this->course->fresh()->coach_id);
    }
}
