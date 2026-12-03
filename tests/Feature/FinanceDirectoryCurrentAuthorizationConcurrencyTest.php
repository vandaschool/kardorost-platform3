<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminUserController;
use App\Models\Enrollment;
use App\Models\Installment;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FinanceDirectoryCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    private User $operator;

    private Enrollment $enrollment;

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current finance actor locking requires PostgreSQL.');
        }
        Http::preventStrayRequests();
        $this->actor = User::factory()->create();
        $this->operator = User::factory()->create();
        $this->operator->roles()->attach(Role::where('key', 'admin')->value('id'));
    }

    private function fixture(string $page): void
    {
        $this->page = $page;
        $this->actor->roles()->sync(Role::where('key', $page === 'personal' ? 'student' : 'admin')->pluck('id'));
        $owner = $page === 'personal' ? $this->actor : User::factory()->create();
        $this->enrollment = Enrollment::factory()->create(['user_id' => $owner->id, 'amount' => 1000000]);
        $installment = Installment::factory()->create(['enrollment_id' => $this->enrollment->id, 'due_date' => now()->subDay()->toDateString()]);
        $payment = Payment::factory()->create(['user_id' => $owner->id, 'enrollment_id' => $this->enrollment->id, 'installment_id' => $installment->id, 'amount' => $installment->amount, 'status' => 'pending_review', 'method' => 'manual', 'reference' => null, 'captured_at' => null]);
        PaymentReceipt::factory()->create(['payment_id' => $payment->id, 'status' => 'pending']);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_receipts', 'receipt_claims', 'payment_allocations', 'organization_invoices', 'organization_payment_allocations', 'refunds', 'refund_events', 'package_purchases', 'consultations', 'consultation_slots', 'consultation_grants', 'consultation_grant_uses', 'notifications', 'audit_events', 'lesson_progress', 'learning_reward_events', 'attendances', 'assessment_attempts'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        foreach (['learning', 'receipts'] as $disk) {
            $files = [];
            foreach (Storage::disk($disk)->allFiles() as $file) {
                $files[$file] = hash('sha256', Storage::disk($disk)->get($file));
            }ksort($files);
            $out[$disk.'_files'] = $files;
        }

        return $out;
    }

    private function process(): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();\Illuminate\Support\Facades\Http::preventStrayRequests();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$page=$argv[2];$request=\Illuminate\Http\Request::create($page==='personal'?'/finance':'/admin/finance','GET',$page==='personal'?[]:['tab'=>$page]);$request->headers->set('X-Inertia','true');$request->setLaravelSession(app('session.store'));app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$checked=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,&$checked){if(preg_match('/from "(?:payments|payment_receipts|installments|enrollments|payment_allocations|organization_payment_allocations|refunds)"/',$sql)&&(!$checked||\Illuminate\Support\Facades\DB::transactionLevel()<1))throw new \RuntimeException('Financial data queried outside the current account permission transaction.');if(!$waiting&&str_contains($sql,'from "users"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});\Illuminate\Support\Facades\DB::listen(function($query)use(&$checked){if(str_contains($query->sql,'from "users"')&&str_contains($query->sql,'for share'))$checked=true;});try{$controller=app(\App\Http\Controllers\FinanceController::class);$billing=app(\App\Services\BillingService::class);$response=$page==='personal'?$controller->index($request,$billing):$controller->admin($request,$billing);$data=json_decode($response->toResponse($request)->getContent(),true,flags:JSON_THROW_ON_ERROR)['props'];if(!$checked)throw new \RuntimeException('No current actor guard');echo 'OK:'.($page==='personal'?count($data['payments']['data']).':'.$data['enrollments'][0]['id']:count($data['rows']['data']).':'.$data['tab']);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){if(!$checked)throw new \RuntimeException('No current actor guard');echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->actor->id, $this->page], base_path(), null, null, 20);
    }

    private function waitingRead(?string $change, string $expected): void
    {
        $process = $this->process();
        DB::beginTransaction();
        try {
            User::whereIn('id', [$this->actor->id, $this->operator->id])->orderBy('id')->lockForUpdate()->get();
            $process->start();
            $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput().$process->getOutput());
            preg_match('/BACKEND:(\d+)/', $process->getOutput(), $backend);
            $this->assertNotEmpty($backend);
            $blocked = false;
            for ($i = 0; $i < 100; $i++) {
                DB::select('select pg_stat_clear_snapshot()');
                $blocked = (bool) DB::selectOne("select exists(select 1 from pg_stat_activity where pid=? and wait_event_type='Lock') as waiting", [(int) $backend[1]])->waiting;
                if ($blocked) {
                    break;
                }usleep(10000);
            }$this->assertTrue($blocked, 'The directory request must actually wait on its current actor row.');
            if ($change) {
                $role = $change === 'role' ? 'student' : ($change === 'personal_role' ? 'coach' : ($this->page === 'personal' ? 'student' : 'admin'));
                $request = Request::create('/admin/users/'.$this->actor->id, 'PATCH', ['revision' => $this->actor->access_revision, 'roles' => [$role], 'is_active' => $change !== 'activity']);
                $request->setUserResolver(fn () => $this->operator);
                app(AdminUserController::class)->update($request, $this->actor);
                $this->assertDatabaseCount('audit_events', 1);
                $this->assertDatabaseHas('audit_events', ['action' => 'user.access_updated', 'subject_id' => $this->actor->id]);
            }
            $before = $this->snapshot();
            DB::commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $this->assertSame($expected, preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput()));
            $this->assertSame($before, $this->snapshot());
            Http::assertNothingSent();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }$process->stop();
        }
    }

    public static function pages(): array
    {
        return [['personal'], ['receipts'], ['payments'], ['debts']];
    }

    #[DataProvider('pages')]
    public function test_current_reader_waits_before_any_financial_query_and_changes_no_business_data(string $page): void
    {
        $this->fixture($page);
        $this->waitingRead(null, 'OK:1:'.($page === 'personal' ? $this->enrollment->id : $page));
    }

    public static function denied(): array
    {
        $out = [['personal', 'activity']];
        foreach (['receipts', 'payments', 'debts'] as $page) {
            foreach (['activity', 'role'] as $change) {
                $out[] = [$page, $change];
            }
        }

        return $out;
    }

    #[DataProvider('denied')]
    public function test_waiting_directory_rechecks_real_admin_access_change_before_disclosing_financial_data(string $page, string $change): void
    {
        $this->fixture($page);
        $this->waitingRead($change, 'HTTP:403');
    }

    public function test_personal_history_remains_available_after_real_role_change_without_student_role(): void
    {
        $this->fixture('personal');
        $this->waitingRead('personal_role', 'OK:1:'.$this->enrollment->id);
    }
}
