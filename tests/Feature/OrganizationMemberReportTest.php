<?php

namespace Tests\Feature;

use App\Http\Controllers\OrganizationController;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\LearningProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrganizationMemberReportTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $member;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->manager = $this->user('org_admin');
        $this->member = $this->user('student');
        $this->organization = Organization::factory()->create(['status' => 'active']);
        $this->organization->members()->attach($this->manager->id, ['kind' => 'manager']);
        $this->organization->members()->attach($this->member->id, ['kind' => 'member']);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function snapshot(bool $audit = true): array
    {
        $out = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_invitations', 'organization_invitation_imports', 'organization_management_states', 'organization_management_changes', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'notifications', ...($audit ? ['audit_events'] : [])] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function report(?User $member = null): array
    {
        $actor = $this->manager->loadMissing('roles');
        $request = Request::create('/organization/members/'.($member ?? $this->member)->id, 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('organization_id', $this->organization->id);
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $request->setUserResolver(fn () => $actor);
        $response = app(OrganizationController::class)->report($request, $member ?? $this->member)->toResponse($request);

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
    }

    public static function accountChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('accountChanges')]
    public function test_stale_authenticated_manager_cannot_read_after_current_account_authority_is_lost(string $change): void
    {
        $this->manager->load('roles');
        match ($change) {
            'activity' => User::whereKey($this->manager->id)->update(['is_active' => false]),
            'role' => $this->manager->roles()->sync(Role::where('key', 'student')->pluck('id')),
            'verified' => User::whereKey($this->manager->id)->update(['phone_verified_at' => null]),
        };
        $before = $this->snapshot();
        try {
            $this->report();
            $this->fail('Current account authority must be checked before report and audit.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function scopeChanges(): array
    {
        return [['suspended'], ['manager_removed'], ['manager_demoted'], ['member_removed']];
    }

    #[DataProvider('scopeChanges')]
    public function test_selected_hint_is_rechecked_before_materializing_report_or_audit(string $change): void
    {
        $changed = false;
        DB::connection()->beforeExecuting(function ($sql) use ($change, &$changed): void {
            if ($changed || ! str_contains($sql, '"organizations"') || ! str_contains($sql, 'select') || str_contains($sql, ' join ') || ! str_contains($sql, 'where "organizations"."id"')) {
                return;
            }
            $changed = true;
            match ($change) {
                'suspended' => $this->organization->update(['status' => 'suspended']),
                'manager_removed' => $this->organization->members()->detach($this->manager->id),
                'manager_demoted' => $this->organization->members()->updateExistingPivot($this->manager->id, ['kind' => 'member']),
                'member_removed' => $this->organization->members()->detach($this->member->id),
            };
        });
        try {
            $this->report();
            $this->fail('A selected organization hint cannot grant current report access.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertTrue($changed);
        $this->assertSame(0, AuditEvent::where('action', 'organization.report_viewed')->count());
    }

    public function test_current_member_projection_replaces_stale_route_bound_name_and_phone_without_modifying_records(): void
    {
        User::whereKey($this->member->id)->update(['name' => 'نام جاری صرفاً آزمایشی۱۱۷', 'phone' => '989151234567']);
        $before = $this->snapshot(false);
        $props = $this->report();
        $this->assertSame(['id' => $this->member->id, 'name' => 'نام جاری صرفاً آزمایشی۱۱۷', 'phone' => '989151234567'], $props['member']);
        $this->assertSame([], $props['assessmentReports']);
        $this->assertSame([], $props['enrollments']);
        $this->assertSame($before, $this->snapshot(false));
        $event = AuditEvent::where('action', 'organization.report_viewed')->sole();
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame($this->member->id, $event->subject_id);
        $this->assertSame(['organization_id' => $this->organization->id], $event->metadata);
    }

    public function test_historical_personal_learning_of_an_inactive_current_member_is_preserved(): void
    {
        $this->member->forceFill(['is_active' => false])->save();
        $enrollment = Enrollment::factory()->create(['user_id' => $this->member->id, 'status' => 'expired']);
        $before = $this->snapshot(false);
        $this->actingAs($this->manager)->withSession(['organization_id' => $this->organization->id])->get('/organization/members/'.$this->member->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn (Assert $page) => $page->component('Member')->where('member.id', $this->member->id)->where('enrollments.0.id', $enrollment->id)->where('enrollments.0.status', 'expired')->has('learningReports.'.$enrollment->id.'.progress')->has('assessmentReports', 0));
        $this->assertSame($before, $this->snapshot(false));
        $this->assertSame(1, AuditEvent::where('action', 'organization.report_viewed')->count());
    }

    public function test_manager_can_view_own_current_membership_with_one_account_lock(): void
    {
        $props = $this->report($this->manager);
        $this->assertSame($this->manager->id, $props['member']['id']);
        $this->assertSame(1, AuditEvent::where('action', 'organization.report_viewed')->count());
    }

    public function test_foreign_selected_organization_cannot_supply_member_access(): void
    {
        $other = Organization::factory()->create();
        $other->members()->attach($this->manager->id, ['kind' => 'manager']);
        $before = $this->snapshot();
        $this->actingAs($this->manager)->withSession(['organization_id' => $other->id])->get('/organization/members/'.$this->member->id)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_failure_while_building_report_rolls_back_the_view_audit(): void
    {
        Enrollment::factory()->create(['user_id' => $this->member->id]);
        $this->mock(LearningProgress::class, function ($mock): void {
            $mock->shouldReceive('summary')->once()->andThrow(new \RuntimeException('Software-only report construction failure117'));
        });
        $before = $this->snapshot();
        try {
            $this->report();
            $this->fail('Expected report construction failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Software-only report construction failure117', $error->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }
}
