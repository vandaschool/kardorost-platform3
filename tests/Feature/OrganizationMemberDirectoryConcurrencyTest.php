<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\OrganizationMembership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OrganizationMemberDirectoryConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $manager;

    private User $member;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current organization, account and membership races require PostgreSQL.');
        }
        $this->manager = User::factory()->create();
        $this->manager->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        $this->member = User::factory()->create();
        $this->member->roles()->attach(Role::where('key', 'student')->value('id'));
        $this->organization = Organization::factory()->create();
        $this->organization->members()->attach($this->manager->id, ['kind' => 'manager']);
        $this->organization->members()->attach($this->member->id, ['kind' => 'member']);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_invitations', 'organization_invitation_imports', 'audit_events', 'organization_management_states', 'organization_management_changes', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $gate): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$request=\Illuminate\Http\Request::create('/organization','GET');$request->headers->set('X-Inertia','true');$request->setLaravelSession(app('session.store'));$request->session()->put('organization_id',(int)$argv[2]);$app->instance('request',$request);$app->make('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$gate='"'.$argv[3].'"';\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$gate){if(!$waiting&&str_contains($sql,$gate)&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$response=app(\App\Http\Controllers\OrganizationController::class)->index($request)->toResponse($request);$data=json_decode($response->getContent(),true,flags:JSON_THROW_ON_ERROR)['props'];echo 'OK:'.json_encode(['organization_id'=>$data['organization']['id']??null,'member_ids'=>array_column($data['members'],'id'),'memberCount'=>$data['memberCount'],'total'=>$data['pagination']['total']],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->manager->id, (string) $this->organization->id, $gate], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput());
        preg_match('/BACKEND:(\d+)/', $process->getOutput(), $backend);
        $this->assertNotEmpty($backend);
        $blocked = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            DB::select('select pg_stat_clear_snapshot()');
            $blocked = (bool) DB::selectOne("select exists(select 1 from pg_stat_activity where pid = ? and wait_event_type = 'Lock') as waiting", [(int) $backend[1]])->waiting;
            if ($blocked) {
                break;
            }
            usleep(10000);
        }
        $this->assertTrue($blocked, 'The child must actually wait at the selected organization or current account row.');
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function accountChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('accountChanges')]
    public function test_waiting_member_directory_requires_current_active_verified_manager(string $change): void
    {
        $process = $this->process('users');
        DB::beginTransaction();
        try {
            User::whereKey($this->manager->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            match ($change) {
                'activity' => User::whereKey($this->manager->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->manager->id)->update(['phone_verified_at' => null]),
                'role' => $this->manager->roles()->sync(Role::where('key', 'student')->pluck('id')),
            };
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('HTTP:403', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public static function scopeChanges(): array
    {
        return [['suspended'], ['detached'], ['demoted']];
    }

    #[DataProvider('scopeChanges')]
    public function test_waiting_member_directory_discards_a_stale_organization_selection_after_access_ends(string $change): void
    {
        $process = $this->process('organizations');
        DB::beginTransaction();
        try {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            match ($change) {
                'suspended' => $this->organization->update(['status' => 'suspended']),
                'detached' => $this->organization->members()->detach($this->manager->id),
                'demoted' => $this->organization->members()->updateExistingPivot($this->manager->id, ['kind' => 'member']),
            };
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK:'.json_encode(['organization_id' => null, 'member_ids' => [], 'memberCount' => 0, 'total' => 0]), $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_membership_ended_while_the_reader_waits_is_not_returned_or_recreated(): void
    {
        $key = $this->organization->members()->where('users.id', $this->member->id)->sole()->pivot->membership_key;
        $process = $this->process('organizations');
        DB::beginTransaction();
        try {
            Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($process);
            app(OrganizationMembership::class)->endMembership($this->manager, $this->organization, $this->member, $key, 'Software-only membership race116', 'remove');
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK:'.json_encode(['organization_id' => $this->organization->id, 'member_ids' => [$this->manager->id], 'memberCount' => 1, 'total' => 1]), $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }
}
