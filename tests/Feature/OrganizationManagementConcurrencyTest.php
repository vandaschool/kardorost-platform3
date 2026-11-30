<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\CohortManagementChange;
use App\Models\CohortManagementState;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationManagementChange;
use App\Models\OrganizationManagementState;
use App\Models\Role;
use App\Models\User;
use App\Services\CohortCapacity;
use App\Services\CohortManagement;
use App\Services\EnrollmentService;
use App\Services\OrganizationEnrollment;
use App\Services\OrganizationManagement;
use App\Services\OrganizationMembership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OrganizationManagementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $manager;

    private User $student;

    private Organization $organization;

    private Cohort $cohort;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual organization authorization, capacity and membership races require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->manager = $this->user('org_admin');
        $this->student = $this->user('student');
        $this->organization = Organization::factory()->create()->fresh();
        $this->organization->members()->attach($this->manager->id, ['kind' => 'manager']);
        $this->organization->members()->attach($this->student->id, ['kind' => 'member']);
        $this->cohort = Cohort::factory()->create(['capacity' => 2])->fresh();
        $this->cohort->course->update(['price' => 1000000]);
        OrganizationLicense::factory()->create(['organization_id' => $this->organization->id, 'cohort_id' => $this->cohort->id, 'created_by' => $this->admin->id, 'seat_limit' => 2]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            OrganizationManagementChange::query()->delete();
            OrganizationManagementState::query()->delete();
            CohortManagementChange::query()->delete();
            CohortManagementState::query()->delete();
        }
        parent::tearDown();
    }

    private function edit(array $changes): void
    {
        $org = $this->organization->fresh();
        $service = app(OrganizationManagement::class);
        $service->update($this->admin, $org, (int) OrganizationManagementState::where('organization_id', $org->id)->value('revision'), $service->fingerprint($org), [...$org->only('name', 'type', 'status'), ...$changes], true, 'Private software-only pause106', true);
    }

    private function process(string $operation = 'update', ?Organization $org = null): Process
    {
        $org ??= $this->organization->fresh();
        $revision = (int) OrganizationManagementState::where('organization_id', $org->id)->value('revision');
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$org=\App\Models\Organization::findOrFail((int)$argv[2]);$cohort=\App\Models\Cohort::findOrFail((int)$argv[3]);$op=$argv[4];$seen=false;$target=in_array($op,['resume','reserve'])?'"cohorts"':'"organizations"';\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen,$target){if(!$seen&&str_contains($sql,$target)&&(str_contains($sql,'for update')||str_contains($sql,'for share'))){$seen=true;echo "AT_LOCK\n";flush();}});$s=app(\App\Services\OrganizationManagement::class);try{if($op==='show'){$r=\Illuminate\Http\Request::create('/admin/organizations/'.$org->id.'/edit');$r->setUserResolver(fn()=>$actor);app(\App\Http\Controllers\OrganizationManagementController::class)->show($r,$org,$s);echo 'SUCCESS';}elseif($op==='portal'){$r=\Illuminate\Http\Request::create('/organization','GET',[],[],[],['HTTP_X_INERTIA'=>'true']);$r->setUserResolver(fn()=>$actor);$r->setLaravelSession(app('session.store'));$r->session()->put('organization_id',$org->id);$response=app(\App\Http\Controllers\OrganizationController::class)->index($r)->toResponse($r);$data=$response->getData(true)['props'];echo 'PORTAL:'.json_encode(array_intersect_key($data,array_flip(['organization','members','inactiveOrganizations'])));}elseif($op==='reserve'){app(\App\Services\EnrollmentService::class)->reserve($actor,$cohort);echo 'SUCCESS';}else{$fields=$org->only('name','type','status');if($op==='resume'){$fields['status']='active';}else{$fields['name']='Reviewed organization after wait106';}$s->update($actor,$org,(int)$argv[5],$argv[6],$fields,true,null,true);echo 'SUCCESS';}}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;
        $actor = $operation === 'portal' ? $this->manager : ($operation === 'reserve' ? $this->student : $this->admin);

        return new Process([PHP_BINARY, '-r', $code, (string) $actor->id, (string) $org->id, (string) $this->cohort->id, $operation, (string) $revision, app(OrganizationManagement::class)->fingerprint($org)], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'AT_LOCK')), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return substr($process->getOutput(), strpos($process->getOutput(), "AT_LOCK\n") + strlen("AT_LOCK\n"));
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    private function snapshot(): array
    {
        return collect(['organizations', 'organization_management_states', 'organization_management_changes', 'organization_licenses', 'organization_seats', 'cohorts', 'cohort_management_states', 'cohort_management_changes', 'enrollments', 'installments', 'organization_invoices', 'payments', 'payment_allocations', 'organization_payment_allocations', 'audit_events', 'notifications', 'lesson_progress', 'assessment_attempts', 'consultation_grants'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->all()])->all();
    }

    public static function accessCases(): array
    {
        return [['update', 'activity'], ['update', 'role'], ['show', 'activity'], ['show', 'role'], ['resume', 'activity'], ['resume', 'role'], ['portal', 'activity'], ['portal', 'role']];
    }

    #[DataProvider('accessCases')]
    public function test_current_account_is_rechecked_after_waiting_for_parent(string $operation, string $change): void
    {
        if ($operation === 'resume') {
            $this->edit(['status' => 'suspended']);
        }
        $process = $this->process($operation);
        $expected = null;
        DB::transaction(function () use ($operation, $change, $process, &$expected): void {
            if ($operation === 'resume') {
                Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            } else {
                Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            }
            $this->waitAtLock($process);
            $actor = $operation === 'portal' ? $this->manager : $this->admin;
            if ($change === 'activity') {
                User::whereKey($actor->id)->update(['is_active' => false]);
            } else {
                $actor->roles()->sync(Role::where('key', 'student')->pluck('id'));
            }
            $expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_two_old_forms_append_only_one_change(): void
    {
        $processes = [$this->process(), $this->process()];
        DB::transaction(function () use ($processes): void {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            foreach ($processes as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $processes);
        sort($results);
        $this->assertSame(['INVALID', 'SUCCESS'], $results);
        $this->assertDatabaseCount('organization_management_changes', 1);
        $this->assertSame(1, OrganizationManagementState::sole()->revision);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'organization.management_updated')->count());
    }

    public function test_two_paused_organizations_cannot_reactivate_into_the_same_last_capacity(): void
    {
        $this->edit(['status' => 'suspended']);
        $other = Organization::factory()->create(['status' => 'suspended'])->fresh();
        OrganizationLicense::factory()->create(['organization_id' => $other->id, 'cohort_id' => $this->cohort->id, 'created_by' => $this->admin->id, 'seat_limit' => 2]);
        $processes = [$this->process('resume'), $this->process('resume', $other)];
        DB::transaction(function () use ($processes): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            foreach ($processes as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $processes);
        sort($results);
        $this->assertSame(['INVALID', 'SUCCESS'], $results);
        $this->assertSame(1, Organization::where('status', 'active')->count());
        $this->assertSame(0, app(CohortCapacity::class)->available($this->cohort->fresh()));
        $this->assertDatabaseCount('organization_management_changes', 2);
    }

    public function test_reactivation_waiter_rechecks_new_personal_reservation(): void
    {
        $this->edit(['status' => 'suspended']);
        $p = $this->process('resume');
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            app(EnrollmentService::class)->reserve($this->student, $this->cohort);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_personal_reservation_waiter_rechecks_reactivated_organization_commitments(): void
    {
        $this->edit(['status' => 'suspended']);
        $p = $this->process('reserve');
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $this->edit(['status' => 'active']);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_reactivation_waiter_rechecks_actual_cohort_capacity_edit(): void
    {
        $this->edit(['status' => 'suspended']);
        $p = $this->process('resume');
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            $c = Cohort::whereKey($this->cohort->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $s = app(CohortManagement::class);
            $fields = array_intersect_key($s->source($c), array_flip(['title', 'format', 'capacity', 'starts_at', 'registration_open']));
            $s->update($this->admin, $c, 0, $s->fingerprint($c), [...$fields, 'capacity' => 1], true);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_reactivation_refuses_changed_license_parent_set_while_waiting_for_last_parent(): void
    {
        $second = Cohort::factory()->create()->fresh();
        $license = OrganizationLicense::factory()->create(['organization_id' => $this->organization->id, 'cohort_id' => $second->id, 'created_by' => $this->admin->id, 'seat_limit' => 1]);
        $this->edit(['status' => 'suspended']);
        $p = $this->process('resume');
        $expected = null;
        DB::transaction(function () use ($second, $license, $p, &$expected): void {
            Cohort::whereKey($second->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            app(OrganizationEnrollment::class)->configure($this->admin, $this->organization, $second, ['seat_limit' => 1, 'expires_on' => $license->expires_on->toDateString(), 'active' => false, 'contract_reference' => 'Software-only changed parent106', 'revision' => $license->revision], $license);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_direct_source_change_while_waiting_is_not_overwritten(): void
    {
        $p = $this->process();
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $this->organization->update(['name' => 'Actual newer source106']);
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_manager_portal_waiter_does_not_receive_members_after_suspension(): void
    {
        $p = $this->process('portal');
        $expected = null;
        DB::transaction(function () use ($p, &$expected): void {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $this->edit(['status' => 'suspended']);
            $expected = $this->snapshot();
        });
        $output = $this->processOutput($p);
        $this->assertStringStartsWith('PORTAL:', $output);
        $data = json_decode(substr($output, 7), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNull($data['organization']);
        $this->assertSame([], $data['members']);
        $this->assertSame($this->organization->id, $data['inactiveOrganizations'][0]['id']);
        $this->assertStringNotContainsString('Private software-only', $output);
        $this->assertEquals($expected, $this->snapshot());
    }

    public function test_manager_portal_waiter_does_not_receive_members_after_current_membership_removal(): void
    {
        $replacement = $this->user('org_admin');
        $this->organization->members()->attach($replacement->id, ['kind' => 'manager']);
        $key = $this->organization->members()->where('users.id', $this->manager->id)->firstOrFail()->pivot->membership_key;
        $p = $this->process('portal');
        $expected = null;
        DB::transaction(function () use ($p, $key, &$expected): void {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            app(OrganizationMembership::class)->endMembership($this->admin, $this->organization, $this->manager, $key, 'Software-only current manager revocation106', 'revoke_manager');
            $expected = $this->snapshot();
        });
        $output = $this->processOutput($p);
        $data = json_decode(substr($output, 7), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNull($data['organization']);
        $this->assertSame([], $data['members']);
        $this->assertSame([], $data['inactiveOrganizations']);
        $this->assertEquals($expected, $this->snapshot());
    }
}
