<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountMutationCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current self-account mutation serialization requires PostgreSQL.');
        }
        $this->actor = User::factory()->create(['password' => 'software-current-132', 'remember_token' => 'software-remember-132']);
        $this->actor->roles()->attach(Role::where('key', 'student')->value('id'));
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'sessions', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'consultation_slots', 'consultations', 'consultation_requests', 'consultation_grants', 'consultation_grant_uses', 'package_purchases', 'notifications', 'enrollments', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $operation): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$app->make('auth')->guard('web')->setUser($actor);$operation=$argv[2];$data=$operation==='password'?['current_password'=>'software-current-132','password'=>'software-replacement-132','password_confirmation'=>'software-replacement-132']:['name'=>'SOFTWARE-ONLY-CHILD-NAME-132'];$request=\Illuminate\Http\Request::create('/account'.($operation==='password'?'/password':''),'PATCH',$data);$app->instance('request',$request);$app->make('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);$request->setLaravelSession($app->make('session.store'));$request->session()->setId(str_repeat('c',40));$request->session()->start();echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&str_contains($sql,'for update')){$waiting=true;echo "WAIT\n";flush();}});try{$controller=app(\App\Http\Controllers\PanelController::class);$operation==='password'?$controller->changePassword($request):$controller->updateProfile($request);$fresh=$actor->fresh();echo 'OK:'.json_encode(['name'=>$fresh->name,'replacement_valid'=>\Illuminate\Support\Facades\Hash::check('software-replacement-132',$fresh->password),'request_hash_matches'=>hash_equals($actor->password,$fresh->password),'session_rotated'=>$request->session()->getId()!==str_repeat('c',40)],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}catch(\Illuminate\Validation\ValidationException $error){echo 'VALIDATION:'.implode(',',array_keys($error->errors()));}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->actor->id, $operation], base_path(), null, null, 20);
    }

    private function waitOnAccount(Process $process): void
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
        $this->assertTrue($blocked, 'The child must actually wait on this account row before self-account mutation.');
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

    public static function operations(): array
    {
        return [['profile'], ['password']];
    }

    #[DataProvider('operations')]
    public function test_waiting_self_mutation_cannot_write_after_account_deactivation(string $operation): void
    {
        $process = $this->process($operation);
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            User::whereKey($this->actor->id)->update(['is_active' => false]);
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

    private function parentMutation(string $operation): void
    {
        $this->actingAs($this->actor);
        $data = $operation === 'password' ? ['current_password' => 'software-current-132', 'password' => 'software-parent-132', 'password_confirmation' => 'software-parent-132'] : ['name' => 'SOFTWARE-ONLY-PARENT-NAME-132'];
        $request = Request::create('/account'.($operation === 'password' ? '/password' : ''), 'PATCH', $data);
        $request->setUserResolver(fn () => $this->actor);
        $request->setLaravelSession(app('session.store'));
        $request->session()->setId(str_repeat('p', 40));
        $request->session()->start();
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $controller = app(PanelController::class);
        $operation === 'password' ? $controller->changePassword($request) : $controller->updateProfile($request);
    }

    public function test_waiting_password_form_cannot_overwrite_a_real_committed_password_change_using_its_old_password(): void
    {
        $process = $this->process('password');
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $this->parentMutation('password');
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('VALIDATION:current_password', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue(Hash::check('software-parent-132', $this->actor->fresh()->password));
        $this->assertSame(1, AuditEvent::where('action', 'password.changed')->count());
    }

    public static function crossedMutations(): array
    {
        return [['password', 'profile'], ['profile', 'password']];
    }

    #[DataProvider('crossedMutations')]
    public function test_waiting_other_self_field_preserves_real_committed_name_or_password(string $child, string $parent): void
    {
        $process = $this->process($child);
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            $this->parentMutation($parent);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $out = $this->processOutput($process);
        $this->assertStringStartsWith('OK:', $out);
        $data = json_decode(substr($out, 3), true);
        $this->assertSame($child === 'profile' ? 'SOFTWARE-ONLY-CHILD-NAME-132' : 'SOFTWARE-ONLY-PARENT-NAME-132', $data['name']);
        $this->assertSame($child === 'password', $data['replacement_valid']);
        $this->assertTrue($data['request_hash_matches']);
        $this->assertSame($child === 'password', $data['session_rotated']);
        $this->assertTrue(Hash::check($child === 'password' ? 'software-replacement-132' : 'software-parent-132', $this->actor->fresh()->password));
        $this->assertSame(1, AuditEvent::where('action', 'password.changed')->count());
        $this->assertSame(1, $this->actor->fresh()->access_revision);
        $this->assertTrue($this->actor->fresh()->hasRole('student'));
        $after = $this->snapshot();
        unset($before['users'],$after['users']);
        if ($child === 'password') {
            unset($before['audit_events'],$after['audit_events']);
        }$this->assertSame($before,$after);
    }
}
