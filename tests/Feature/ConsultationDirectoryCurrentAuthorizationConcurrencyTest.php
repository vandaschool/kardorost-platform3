<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\ConsultationSlot;
use App\Models\Role;
use App\Models\User;
use App\Services\ConsultationBilling;
use App\Services\ConsultationService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConsultationDirectoryCurrentAuthorizationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    private User $student;

    private User $coach;

    private ConsultationSlot $slot;

    private Consultation $booking;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Current consultation directory lock races require PostgreSQL.');
        }
        $this->coach = $this->user('coach');
        $this->student = $this->user('student');
        $this->slot = ConsultationSlot::factory()->create(['coach_id' => $this->coach->id]);
        $this->booking = app(ConsultationService::class)->book($this->student, $this->slot, 'SOFTWARE-ONLY-REAL-BOOKING-128');
        $this->actor = $this->student;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function asRole(string $role): void
    {
        $this->actor = match ($role) {
            'student' => $this->student,'coach' => $this->coach,default => $this->user('admin')
        };
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'consultation_slots', 'consultations', 'consultation_requests', 'consultation_grants', 'consultation_grant_uses', 'package_purchases', 'payments', 'installments', 'payment_allocations', 'notifications', 'audit_events', 'enrollments', 'lesson_progress'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function process(string $role, string $lock = 'share'): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();\Illuminate\Support\Facades\Http::preventStrayRequests();$actor=\App\Models\User::findOrFail((int)$argv[1]);$actor->load('roles');\Illuminate\Support\Facades\Auth::guard()->setUser($actor);$request=\Illuminate\Http\Request::create('/consultations','GET',['view'=>$argv[2],'focus'=>(int)$argv[3]]);$request->headers->set('X-Inertia','true');$request->setLaravelSession(app('session.store'));app()->instance('request',$request);app('url')->setRequest($request);$request->setUserResolver(fn()=>$actor);echo 'BACKEND:'.(int)\Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as id')->id."\n";flush();$waiting=false;$lock=$argv[4];\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$waiting,$lock){if(!$waiting&&str_contains($sql,'from "users"')&&str_contains($sql,'for '.$lock)){$waiting=true;echo "WAIT\n";flush();}});try{$response=app(\App\Http\Controllers\ConsultationController::class)->index($request)->toResponse($request);$p=json_decode($response->getContent(),true,flags:JSON_THROW_ON_ERROR)['props'];echo 'OK:'.json_encode(['focus'=>$p['focused_booking_id'],'ids'=>array_column($p['bookings']['data'],'id'),'status'=>$p['bookings']['data'][0]['status']??null,'version'=>$p['bookings']['data'][0]['version']??null,'total'=>$p['bookings']['total']],JSON_THROW_ON_ERROR);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){echo 'HTTP:'.$error->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, (string) $this->actor->id, $role, (string) $this->booking->id, $lock], base_path(), null, null, 20);
    }

    private function waitOnLock(Process $process): void
    {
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
        $this->assertTrue($blocked, 'The directory child must actually wait on the protected account row.');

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
        $out = [];
        foreach (['student', 'coach', 'admin'] as $role) {
            foreach (['activity', 'verified', 'role'] as $change) {
                $out[$role.'_'.$change] = [$role, $change];
            }
        }

        return $out;
    }

    #[DataProvider('authorityChanges')]
    public function test_waiting_directory_rechecks_current_role_before_returning_private_bookings(string $role, string $change): void
    {
        $this->asRole($role);
        $process = $this->process($role);
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            match ($change) {
                'activity' => User::whereKey($this->actor->id)->update(['is_active' => false]),'verified' => User::whereKey($this->actor->id)->update(['phone_verified_at' => null]),'role' => $this->actor->roles()->detach()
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

    public static function scopedRoles(): array
    {
        return [['student'], ['coach']];
    }

    #[DataProvider('scopedRoles')]
    public function test_waiting_focus_rechecks_current_booking_scope_after_ownership_changes(string $role): void
    {
        $this->asRole($role);
        $other = $this->user($role);
        $process = $this->process($role);
        DB::beginTransaction();
        try {
            User::whereKey($this->actor->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            if ($role === 'student') {
                Consultation::whereKey($this->booking->id)->update(['student_id' => $other->id]);
            } else {
                ConsultationSlot::whereKey($this->slot->id)->update(['coach_id' => $other->id]);
            }
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('HTTP:404', $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_waiting_focus_shows_real_cancellation_without_inverse_account_and_slot_locks(): void
    {
        $process = $this->process('student');
        DB::beginTransaction();
        try {
            User::whereIn('id', [$this->coach->id, $this->student->id])->orderBy('id')->lockForUpdate()->get();
            ConsultationSlot::whereKey($this->slot->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            app(ConsultationService::class)->change($this->student, $this->booking, 1, 'cancel', 'SOFTWARE-ONLY-REAL-CANCELLATION-128', null);
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK:'.json_encode(['focus' => $this->booking->id, 'ids' => [$this->booking->id], 'status' => 'cancelled', 'version' => 2, 'total' => 1], JSON_THROW_ON_ERROR), $this->processOutput($process));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_expiry_precedes_reader_lock_and_releases_the_hold_once_without_inverse_account_order(): void
    {
        $this->booking->update(['status' => 'pending_payment', 'amount' => 1000, 'expires_at' => now()->subMinute()]);
        $this->slot->update(['price' => 1000]);
        $process = $this->process('student', 'update');
        DB::beginTransaction();
        try {
            User::whereKey($this->coach->id)->lockForUpdate()->firstOrFail();
            $this->waitOnLock($process);
            User::whereKey($this->student->id)->lockForUpdate()->firstOrFail();
            app(ConsultationBilling::class)->expire($this->slot->id);
            $this->assertSame('expired', $this->booking->fresh()->status);
            $this->assertFalse($this->slot->fresh()->booked);
            $this->assertSame(1, DB::table('audit_events')->where('action', 'consultation.hold_expired')->count());
            $before = $this->snapshot();
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
        }
        $this->assertSame('OK:'.json_encode(['focus' => $this->booking->id, 'ids' => [$this->booking->id], 'status' => 'expired', 'version' => 2, 'total' => 1], JSON_THROW_ON_ERROR), $this->processOutput($process));
        $this->assertSame($before,$this->snapshot());
    }
}
