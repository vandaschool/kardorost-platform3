<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminUserController;
use App\Models\Enrollment;
use App\Models\Installment;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Services\OrganizationMembership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RefundProofCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    private User $admin;

    private Organization $organization;

    private Refund $refund;

    private const BYTES = '%PDF-1.4 SOFTWARE-ONLY-REFUND-141';

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Receipt file current authorization lock races require PostgreSQL.');
        }
        Http::preventStrayRequests();
        Storage::fake('refunds');
        $this->actor = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $this->organization = Organization::factory()->create(['status' => 'active']);
        Storage::disk('refunds')->put('software-refund141.pdf', self::BYTES);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            Refund::whereIn('payment_id', Payment::whereNotNull('organization_invoice_id')->select('id'))->delete();
            Payment::whereNotNull('organization_invoice_id')->delete();
        }
        parent::tearDown();
    }

    private function fixture(string $role): void
    {
        $this->actor->roles()->sync(Role::where('key', $role)->pluck('id'));
        if ($role === 'org_admin') {
            $this->organization->members()->attach($this->actor->id, ['kind' => 'manager']);
            $invoice = OrganizationInvoice::factory()->create(['organization_id' => $this->organization->id, 'created_by' => $this->actor->id]);
            $payment = Payment::factory()->create(['organization_invoice_id' => $invoice->id, 'user_id' => $this->actor->id, 'enrollment_id' => null, 'installment_id' => null, 'amount' => $invoice->amount, 'method' => 'manual', 'status' => 'refunded', 'captured_at' => now(), 'reference' => fake()->unique()->uuid()]);
        } else {
            $owner = $role === 'student' ? $this->actor : User::factory()->create();
            $enrollment = Enrollment::factory()->create(['user_id' => $owner->id]);
            $installment = Installment::factory()->create(['enrollment_id' => $enrollment->id]);
            $payment = Payment::factory()->create(['user_id' => $owner->id, 'enrollment_id' => $enrollment->id, 'installment_id' => $installment->id, 'amount' => $installment->amount, 'method' => 'manual', 'status' => 'refunded', 'captured_at' => now(), 'reference' => fake()->unique()->uuid()]);
        }
        $this->refund = Refund::factory()->create(['payment_id' => $payment->id, 'file_path' => 'software-refund141.pdf', 'file_name' => 'software-only141.pdf', 'file_hash' => hash('sha256', self::BYTES), 'status' => 'completed', 'amount' => $payment->amount, 'completed_at' => now()]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_invitations', 'organization_invoices', 'payments', 'payment_receipts', 'receipt_claims', 'enrollments', 'installments', 'payment_allocations', 'organization_payment_allocations', 'refunds', 'refund_events', 'package_purchases', 'consultations', 'consultation_slots', 'notifications', 'audit_events', 'lesson_progress', 'sessions'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $files = [];
        foreach (Storage::disk('refunds')->allFiles() as $file) {
            $files[$file] = hash('sha256', Storage::disk('refunds')->get($file));
        }
        ksort($files);
        $out['private_files'] = $files;

        return $out;
    }

    private function assertOnlyDownloadAudit(array $before, User $actor): void
    {
        $event = DB::table('audit_events')->orderByDesc('id')->first();
        $this->assertNotNull($event);
        $this->assertSame('refund.proof_downloaded', $event->action);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame('refund', $event->subject_type);
        $this->assertSame($this->refund->id, $event->subject_id);
        $rows = DB::table('audit_events')->where('id', '<', $event->id)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
        sort($rows);
        $this->assertSame($before['audit_events'], hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)));
        $after = $this->snapshot();
        unset($before['audit_events'], $after['audit_events']);
        $this->assertSame($before, $after);
    }

    private function process(string $table): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();config(['filesystems.disks.refunds.root'=>$argv[4]]);\Illuminate\Support\Facades\Http::preventStrayRequests();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');$refund=\App\Models\Refund::findOrFail((int)$argv[2]);$refund->load('payment.organizationInvoice.organization');$request=\Illuminate\Http\Request::create('/refunds/'.$refund->id.'/file');$request->setLaravelSession(app('session.store'));$request->session()->put('organization_id',(int)$argv[5]);app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$table=$argv[3];\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$table){if(!$waiting&&str_contains($sql,'from "'.$table.'"')&&str_contains($sql,'for share')){$waiting=true;echo "WAIT\n";flush();}});try{$response=app(\App\Http\Controllers\RefundController::class)->file($request,$refund);ob_start();$response->sendContent();$bytes=ob_get_clean();echo 'FILE:'.hash('sha256',$bytes);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->actor->id, (string) $this->refund->id, $table, Storage::disk('refunds')->path(''), (string) $this->organization->id], base_path(), null, null, 20);
    }

    private function waitingRead(string $table, \Closure $lock, \Closure $change, string $expected): void
    {
        $process = $this->process($table);
        DB::beginTransaction();
        try {
            $lock();
            $process->start();
            $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, "WAIT\n")), $process->getErrorOutput().$process->getOutput());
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
            $this->assertTrue($blocked, 'The refund proof reader must actually wait on the current account or organization row.');
            $change();
            $before = $this->snapshot();
            DB::commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $this->assertSame($expected, preg_replace('/^(?:WAIT|BACKEND:\d+)\R/m', '', $process->getOutput()));
            if (str_starts_with($expected, 'FILE:')) {
                $this->assertOnlyDownloadAudit($before, $this->actor);
            } else {
                $this->assertSame($before, $this->snapshot());
            }
            Http::assertNothingSent();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            $process->stop();
        }
    }

    public static function readers(): array
    {
        return [['student'], ['admin'], ['org_admin']];
    }

    #[DataProvider('readers')]
    public function test_authorized_reader_waits_and_receives_exact_bytes_without_business_writes(string $role): void
    {
        $this->fixture($role);
        $this->waitingRead('users', fn () => User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail(), fn () => null, 'FILE:'.hash('sha256', self::BYTES));
    }

    public static function accountChanges(): array
    {
        return [['student', 'activity'], ['admin', 'activity'], ['admin', 'role'], ['org_admin', 'activity'], ['org_admin', 'role']];
    }

    #[DataProvider('accountChanges')]
    public function test_waiting_reader_rechecks_real_admin_account_change(string $role, string $change): void
    {
        $this->fixture($role);
        $this->waitingRead('users', fn () => User::whereIn('id', [$this->admin->id, $this->actor->id])->orderBy('id')->lockForUpdate()->get(), function () use ($role, $change): void {
            $request = Request::create('/admin/users/'.$this->actor->id, 'PATCH', ['revision' => $this->actor->access_revision, 'roles' => [$change === 'role' ? 'student' : $role], 'is_active' => $change !== 'activity']);
            $request->setUserResolver(fn () => $this->admin);
            app(AdminUserController::class)->update($request, $this->actor);
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertDatabaseHas('audit_events', ['action' => 'user.access_updated', 'subject_id' => $this->actor->id]);
        }, 'HTTP:403');
    }

    public function test_waiting_manager_cannot_read_after_real_membership_revocation(): void
    {
        $this->fixture('org_admin');
        $backup = User::factory()->create();
        $backup->roles()->attach(Role::where('key', 'org_admin')->value('id'));
        $this->organization->members()->attach($backup->id, ['kind' => 'manager']);
        $key = $this->organization->members()->where('users.id', $this->actor->id)->firstOrFail()->pivot->membership_key;
        $this->waitingRead('organizations', fn () => Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail(), function () use ($key): void {
            app(OrganizationMembership::class)->endMembership($this->admin, $this->organization, $this->actor, $key, 'SOFTWARE-ONLY-REVOKE141', 'revoke_manager');
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertDatabaseHas('audit_events', ['action' => 'organization_membership.revoke_manager', 'subject_id' => $this->actor->id]);
        }, 'HTTP:403');
    }

    public function test_waiting_manager_cannot_read_a_suspended_selected_organization(): void
    {
        $this->fixture('org_admin');
        $this->waitingRead('organizations', fn () => Organization::whereKey($this->organization->id)->lockForUpdate()->firstOrFail(), fn () => Organization::whereKey($this->organization->id)->update(['status' => 'suspended']), 'HTTP:403');
    }

    public function test_waiting_personal_reader_cannot_use_a_previous_payment_owner(): void
    {
        $this->fixture('student');
        $other = User::factory()->create();
        $this->waitingRead('users', fn () => User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail(), fn () => Payment::whereKey($this->refund->payment_id)->update(['user_id' => $other->id]), 'HTTP:403');
    }

    public function test_waiting_reader_cannot_use_a_refund_rebound_to_another_payment(): void
    {
        $this->fixture('student');
        $other = Payment::factory()->create();
        $this->waitingRead('users', fn () => User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail(), fn () => Refund::whereKey($this->refund->id)->update(['payment_id' => $other->id]), 'HTTP:404');
    }
}
