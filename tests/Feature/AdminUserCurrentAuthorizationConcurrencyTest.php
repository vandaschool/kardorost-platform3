<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminUserController;
use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminUserCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current report and export authorization races require PostgreSQL.');
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $this->target = User::factory()->create();
        $this->target->roles()->attach(Role::where('key', 'student')->value('id'));
        DB::table('sessions')->insert(['id' => 'software-race121', 'user_id' => $this->target->id, 'payload' => 'software-only', 'last_activity' => time()]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'organizations', 'organization_user', 'course_coach_states', 'course_creation_requests', 'organization_creation_requests', 'audit_events', 'sessions', 'enrollments', 'installments', 'payments', 'payment_allocations', 'refunds', 'refund_events', 'organization_invoices', 'organization_payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $operation): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');\Illuminate\Support\Facades\Auth::guard()->setUser($actor);$target=\App\Models\User::findOrFail((int)$argv[3]);$request=\Illuminate\Http\Request::create('/admin/users',$argv[2]==='view'?'GET':'PATCH',$argv[2]==='view'?['user_id'=>$target->id]:['revision'=>1,'roles'=>['student','coach'],'is_active'=>false]);$request->headers->set('X-Inertia','true');$request->setLaravelSession(app('session.store'));app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting){if(!$waiting&&str_contains($sql,'"users"')&&(str_contains($sql,'for share')||str_contains($sql,'for update'))){$waiting=true;echo "WAIT\n";flush();}});try{$controller=app(\App\Http\Controllers\AdminUserController::class);if($argv[2]==='view'){$response=$controller->index($request)->toResponse($request);$props=json_decode($response->getContent(),true,512,JSON_THROW_ON_ERROR)['props'];$row=$props['users']['data'][0];$roles=array_column($row['roles'],'key');sort($roles);echo 'OK:'.$row['access_revision'].':'.implode(',',$roles);}else{$controller->update($request,$target);echo 'OK:update';}}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->admin->id, $operation, (string) $this->target->id], base_path(), null, null, 20);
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
        $this->assertTrue($blocked, 'The child must actually wait on this account row before reading counts or previews.');
    }

    private function processOutput(Process $process): string
    {
        try {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());

            return preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput());
        } finally {
            $process->stop();
        }
    }

    public static function authorityChanges(): array
    {
        return [['activity', 'view'], ['role', 'view'], ['verified', 'view'], ['activity', 'update'], ['role', 'update'], ['verified', 'update']];
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_directory_or_access_update_rechecks_current_verified_full_admin(string $change, string $operation): void
    {
        $process = $this->process($operation);
        DB::beginTransaction();
        try {
            User::whereKey($this->admin->id)->lockForUpdate()->firstOrFail();
            $this->waitOnAccount($process);
            match ($change) {
                'activity' => User::whereKey($this->admin->id)->update(['is_active' => false]),
                'verified' => User::whereKey($this->admin->id)->update(['phone_verified_at' => null]),
                'role' => $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id')),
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

    public function test_waiting_directory_reads_real_committed_access_revision_without_changing_business_records(): void
    {
        $process = $this->process('view');
        DB::beginTransaction();
        try {
            User::whereIn('id', [$this->admin->id, $this->target->id])->orderBy('id')->lockForUpdate()->get();
            $this->waitOnAccount($process);
            $request = Request::create('/admin/users/'.$this->target->id, 'PATCH', ['revision' => 1, 'roles' => ['student', 'coach'], 'is_active' => true]);
            $request->setUserResolver(fn () => $this->admin);
            $request->setLaravelSession(app('session.store'));
            app('auth')->guard()->setUser($this->admin);
            app(AdminUserController::class)->update($request, $this->target);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK:2:coach,student', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(2, $this->target->fresh()->access_revision);
        $this->assertSame(1, AuditEvent::where('action', 'user.access_updated')->count());
    }
}
