<?php

namespace Tests\Feature;

use App\Models\OrganizationCreationRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\OrganizationCreation;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OrganizationCreationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $manager;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual account, request identity and role races require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->manager = $this->user('student');
        $this->key = (string) Str::uuid();
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::where('key', $role)->value('id'));

        return $u;
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            OrganizationCreationRequest::query()->delete();
        }
        parent::tearDown();
    }

    private function fields(): array
    {
        return ['name' => 'Software-only organization race107', 'type' => 'university', 'phone' => $this->manager->phone];
    }

    private function process(?string $key = null, ?array $fields = null, ?User $actor = null): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&str_contains($sql,'"users"')&&str_contains($sql,'for update')){$seen=true;echo "AT_LOCK\n";flush();}});try{$org=app(\App\Services\OrganizationCreation::class)->create($actor,$argv[2],json_decode($argv[3],true,flags:JSON_THROW_ON_ERROR),true);echo 'CREATED:'.$org->id;}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) ($actor ?? $this->admin)->id, $key ?? $this->key, json_encode($fields ?? $this->fields(), JSON_THROW_ON_ERROR)], base_path(), null, null, 20);
    }

    private function waitAtLock(Process $p): void
    {
        $p->start();
        $this->assertTrue($p->waitUntil(fn ($type, $output) => str_contains($output, 'AT_LOCK')), $p->getErrorOutput());
    }

    private function processOutput(Process $p): string
    {
        try {
            $p->wait();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

            return substr($p->getOutput(), strpos($p->getOutput(), "AT_LOCK\n") + strlen("AT_LOCK\n"));
        } finally {
            if ($p->isRunning()) {
                $p->stop();
            }
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_creation_requests', 'audit_events', 'organization_licenses', 'organization_seats', 'organization_invoices', 'enrollments', 'payments', 'installments', 'notifications'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $result[$t] = $rows;
        }

return $result;
    }

    public function test_two_identical_requests_return_exactly_one_organization_membership_role_change_and_audit(): void
    {
        $ps = [$this->process(), $this->process()];
        DB::transaction(function () use ($ps): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $ps);
        $this->assertSame($results[0], $results[1]);
        $this->assertStringStartsWith('CREATED:', $results[0]);
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('organization_creation_requests', 1);
        $this->assertDatabaseCount('organization_user', 1);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertSame(2, $this->manager->fresh()->access_revision);
    }

    public function test_same_key_with_different_payloads_cannot_create_two_organizations(): void
    {
        $ps = [$this->process(), $this->process(fields: [...$this->fields(), 'name' => 'Other simultaneous source107'])];
        DB::transaction(function () use ($ps): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        $results = array_map(fn ($p) => $this->processOutput($p), $ps);
        sort($results);
        $this->assertStringStartsWith('CREATED:', $results[0]);
        $this->assertSame('INVALID', $results[1]);
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('organization_creation_requests', 1);
    }

    public static function accessCases(): array
    {
        return [['create', 'activity'], ['create', 'role'], ['replay', 'activity'], ['replay', 'role']];
    }

    #[DataProvider('accessCases')]
    public function test_current_admin_is_checked_after_account_lock_for_creation_and_replay(string $operation, string $change): void
    {
        if ($operation === 'replay') {
            app(OrganizationCreation::class)->create($this->admin, $this->key, $this->fields(), true);
        }
        $p = $this->process();
        $expected = null;
        DB::transaction(function () use ($p, $change, &$expected): void {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            if ($change === 'activity') {
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            } else {
                $this->admin->roles()->sync(Role::where('key', 'coach')->pluck('id'));
            }$expected = $this->snapshot();
        });
        $this->assertSame('HTTP:403', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
    }

    public static function managerCases(): array
    {
        return [['activity'], ['phone'], ['verification']];
    }

    #[DataProvider('managerCases')]
    public function test_new_creation_rechecks_current_manager_under_account_lock(string $change): void
    {
        $p = $this->process();
        $expected = null;
        DB::transaction(function () use ($p, $change, &$expected): void {
            User::whereKey($this->manager->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            User::whereKey($this->manager->id)->update(match ($change) {
                'activity' => ['is_active' => false],'phone' => ['phone' => '989121231109'],'verification' => ['phone_verified_at' => null]
            });
            $expected = $this->snapshot();
        });
        $this->assertSame('INVALID', $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
        $this->assertDatabaseCount('organizations', 0);
    }

    public function test_exact_replay_after_manager_eligibility_changes_does_not_regrant_access(): void
    {
        $fields = $this->fields();
        $org = app(OrganizationCreation::class)->create($this->admin, $this->key, $fields, true);
        $p = $this->process(fields: $fields);
        $expected = null;
        DB::transaction(function () use ($p, $org, &$expected): void {
            User::whereKey($this->manager->id)->lockForUpdate()->firstOrFail();
            $this->waitAtLock($p);
            $org->members()->detach($this->manager->id);
            $this->manager->roles()->sync(Role::where('key', 'student')->pluck('id'));
            User::whereKey($this->manager->id)->update(['is_active' => false, 'phone_verified_at' => null, 'phone' => '989121231110']);
            $expected = $this->snapshot();
        });
        $this->assertSame('CREATED:'.$org->id, $this->processOutput($p));
        $this->assertSame($expected, $this->snapshot());
        $this->assertFalse($this->manager->fresh()->hasRole('org_admin'));
    }

    public function test_two_distinct_admin_requests_for_one_manager_increment_access_only_once(): void
    {
        $other = $this->user('admin');
        $ps = [$this->process(), $this->process(actor: $other)];
        DB::transaction(function () use ($ps): void {
            User::whereKey($this->manager->id)->lockForUpdate()->firstOrFail();
            foreach ($ps as $p) {
                $this->waitAtLock($p);
            }
        });
        foreach ($ps as $p) {
            $this->assertStringStartsWith('CREATED:', $this->processOutput($p));
        }$this->assertDatabaseCount('organizations', 2);
        $this->assertDatabaseCount('organization_creation_requests', 2);
        $this->assertDatabaseCount('audit_events',2);
        $this->assertSame(2,$this->manager->fresh()->access_revision);
        $this->assertSame(2,$this->manager->roles()->count());
    }
}
