<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AuthController;
use App\Models\AuditEvent;
use App\Models\OtpChallenge;
use App\Models\Role;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class VerifiedPhoneFlowCompletionConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Actual phone proof and unique phone serialization requires PostgreSQL.');
        }
        Http::preventStrayRequests();
    }

    private function account(string $role = 'student'): User
    {
        $user = User::factory()->create(['password' => 'software-original135']);
        $user->roles()->attach(Role::where('key', $role)->value('id'));
        DB::table('sessions')->insert(['id' => 'software-session135-'.$user->id, 'user_id' => $user->id, 'payload' => 'software-only', 'last_activity' => time()]);

        return $user;
    }

    private function proof(string $phone, string $mode): OtpChallenge
    {
        $challenge = OtpChallenge::create(['phone' => $phone, 'purpose' => $mode, 'code_hash' => Hash::make('54321'), 'expires_at' => now()->addMinutes(2)]);
        $this->assertTrue(app(OtpService::class)->consume($challenge->id, $phone, $mode, '54321'));

        return $challenge->fresh();
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'otp_challenges', 'sessions', 'audit_events', 'enrollments', 'payments', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function complete(OtpChallenge $challenge): void
    {
        $session = new Store('software135', new ArraySessionHandler(120), str_repeat('p', 40));
        $session->start();
        $session->put('verification', ['id' => $challenge->id, 'phone' => $challenge->phone, 'mode' => $challenge->purpose, 'verified_until' => $challenge->verified_at->copy()->addMinutes(10)->timestamp]);
        $request = Request::create('/auth/complete', 'POST', ['name' => 'SOFTWARE-ONLY-PARENT135', 'password' => 'software-parent135', 'password_confirmation' => 'software-parent135']);
        $request->setLaravelSession($session);
        app()->instance('session.store', $session);
        app('auth')->forgetGuards();
        app()->instance('request', $request);
        app('url')->setRequest($request);
        app(AuthController::class)->complete($request);
    }

    private function process(OtpChallenge $challenge, string $waitTable = 'otp_challenges'): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$session=new \Illuminate\Session\Store('software135',new \Illuminate\Session\ArraySessionHandler(120),str_repeat('c',40));$session->start();$session->put('verification',json_decode($argv[1],true,512,JSON_THROW_ON_ERROR));$request=\Illuminate\Http\Request::create('/auth/complete','POST',['name'=>'SOFTWARE-ONLY-CHILD135','password'=>'software-child135','password_confirmation'=>'software-child135']);$request->setLaravelSession($session);$app->instance('session.store',$session);$app->make('auth')->forgetGuards();$app->instance('request',$request);$app->make('url')->setRequest($request);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$table=$argv[2];\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$table){if(!$waiting&&($table==='otp_challenges'?str_contains($sql,'"otp_challenges"')&&str_contains($sql,'for update'):str_starts_with($sql,'insert into "users"'))){$waiting=true;echo "WAIT\n";flush();}});try{app(\App\Http\Controllers\AuthController::class)->complete($request);echo 'OK';}catch(\Illuminate\Validation\ValidationException $error){echo 'VALIDATION:'.implode(',',array_keys($error->errors()));}
CODE;

        return new Process([PHP_BINARY, '-r', $code, json_encode(['id' => $challenge->id, 'phone' => $challenge->phone, 'mode' => $challenge->purpose, 'verified_until' => $challenge->verified_at->copy()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR), $waitTable], base_path(), null, null, 20);
    }

    private function waitForActualLock(Process $process): void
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
        $this->assertTrue($blocked, 'The child backend must actually wait on the held proof or unique phone constraint.');
    }

    private function childOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function modes(): array
    {
        return [['register'], ['forgot-password']];
    }

    #[DataProvider('modes')]
    public function test_waiting_copied_proof_cannot_finalize_a_real_committed_account_mutation_twice(string $mode): void
    {
        $phone = $mode === 'register' ? '989121234640' : $this->account()->phone;
        $proof = $this->proof($phone, $mode);
        $process = $this->process($proof);
        DB::beginTransaction();
        try {
            OtpChallenge::whereKey($proof->id)->lockForUpdate()->firstOrFail();
            $this->waitForActualLock($process);
            $this->complete($proof);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('VALIDATION:phone', $this->childOutput($process));
        $this->assertSame($before, $this->snapshot());
        $this->assertNotNull($proof->fresh()->completed_at);
        $this->assertTrue(Hash::check('software-parent135', User::where('phone', $phone)->sole()->password));
        $this->assertDatabaseCount('audit_events', 1);
        Http::assertNothingSent();
    }

    public function test_distinct_verified_reset_proofs_each_keep_their_own_single_completion(): void
    {
        $user = $this->account();
        $first = $this->proof($user->phone, 'forgot-password');
        $second = $this->proof($user->phone, 'forgot-password');
        $process = $this->process($second);
        DB::beginTransaction();
        try {
            OtpChallenge::whereIn('id', [$first->id, $second->id])->orderBy('id')->lockForUpdate()->get();
            $this->waitForActualLock($process);
            $this->complete($first);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK', $this->childOutput($process));
        $this->assertNotNull($first->fresh()->completed_at);
        $this->assertNotNull($second->fresh()->completed_at);
        $this->assertTrue(Hash::check('software-child135', $user->fresh()->password));
        $this->assertSame(2, AuditEvent::where('action', 'password.reset')->count());
        $this->assertDatabaseCount('users', 1);
        Http::assertNothingSent();
    }

    public function test_distinct_registration_proofs_racing_on_one_phone_return_validation_without_overwriting_the_winner(): void
    {
        $first = $this->proof('989121234641', 'register');
        $second = $this->proof($first->phone, 'register');
        $process = $this->process($second, 'users');
        DB::beginTransaction();
        try {
            $this->complete($first);
            $this->waitForActualLock($process);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('VALIDATION:phone', $this->childOutput($process));
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($second->fresh()->completed_at);
        $this->assertTrue(Hash::check('software-parent135', User::where('phone', $first->phone)->sole()->password));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_events', 1);
        Http::assertNothingSent();
    }

    public function test_waiting_reset_proof_cannot_change_an_account_after_real_admin_deactivation(): void
    {
        $admin = $this->account('admin');
        $user = $this->account();
        $proof = $this->proof($user->phone, 'forgot-password');
        $process = $this->process($proof);
        DB::beginTransaction();
        try {
            OtpChallenge::whereKey($proof->id)->lockForUpdate()->firstOrFail();
            User::whereIn('id', [$admin->id, $user->id])->orderBy('id')->lockForUpdate()->get();
            $this->waitForActualLock($process);
            $request = Request::create('/admin/users/'.$user->id, 'PATCH', ['revision' => $user->access_revision, 'roles' => ['student'], 'is_active' => false]);
            $request->setUserResolver(fn () => $admin);
            $request->setLaravelSession(app('session.store'));
            app(AdminUserController::class)->update($request, $user);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('VALIDATION:phone', $this->childOutput($process));
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($proof->fresh()->completed_at);
        $this->assertFalse($user->fresh()->is_active);
        $this->assertTrue(Hash::check('software-original135', $user->fresh()->password));
        $this->assertSame(1, AuditEvent::where('action', 'user.access_updated')->count());
        $this->assertSame(0, AuditEvent::where('action', 'password.reset')->count());
        Http::assertNothingSent();
    }
}
