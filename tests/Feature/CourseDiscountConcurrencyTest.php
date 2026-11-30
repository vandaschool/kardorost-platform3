<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseDiscountCode;
use App\Models\CourseDiscountVersion;
use App\Models\Enrollment;
use App\Models\EnrollmentDiscountRedemption;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Services\BillingService;
use App\Services\CourseDiscounts;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CourseDiscountConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private Course $course;

    private CourseDiscountCode $code;

    private User $admin;

    private array $students;

    private array $cohorts;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real coupon quota and received-money allocation races require PostgreSQL.');
        }
        $this->admin = $this->user('admin');
        $this->students = [$this->user('student'), $this->user('student')];
        $this->course = Course::factory()->create(['price' => 1000000]);
        $this->cohorts = [Cohort::factory()->create(['course_id' => $this->course->id]), Cohort::factory()->create(['course_id' => $this->course->id])];
        $this->travelTo(now()->subHour()->startOfSecond());
        $service = app(CourseDiscounts::class);
        $this->code = $service->create($this->admin, $this->course, ['code' => 'RACE-101', 'max_uses' => 1, 'per_user_limit' => 1]);
        $service->draft($this->admin, $this->code, 1, ['kind' => 'fixed', 'value' => 100000]);
        $service->publish($this->admin, $this->code->fresh(), 2, true);
        $this->code->refresh();
        $this->travelBack();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            Enrollment::query()->update(['current_discount_redemption_id' => null]);
            EnrollmentDiscountRedemption::query()->delete();
            CourseDiscountVersion::query()->delete();
            CourseDiscountCode::query()->delete();
        }
        parent::tearDown();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function process(string $operation, int $student = 0, ?Payment $payment = null, string $plan = 'full'): Process
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();$user=\App\Models\User::findOrFail((int)$argv[2]);$user->load('roles');$coupon=\App\Models\CourseDiscountCode::with('course')->findOrFail((int)$argv[4]);$seen=false;\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function($sql)use(&$seen){if(!$seen&&(str_contains($sql,'"cohorts"')||str_contains($sql,'"courses"'))&&str_contains($sql,'for update')){$seen=true;echo "FIRST_LOCK\n";flush();}});try{if($argv[1]==='reserve'){app(\App\Services\EnrollmentService::class)->reserve($user,\App\Models\Cohort::findOrFail((int)$argv[3]),$argv[6],$coupon->code);echo 'RESERVED';}elseif($argv[1]==='capture'){echo app(\App\Services\BillingService::class)->capture(\App\Models\Payment::findOrFail((int)$argv[5]),'software-race-101-'.$argv[5])?'PAID':'REVIEW';}else{app(\App\Services\CourseDiscounts::class)->publish($user,$coupon,$coupon->revision,true);echo 'PUBLISHED';}}catch(\Illuminate\Validation\ValidationException){echo 'INVALID';}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'HTTP:'.$e->getStatusCode();}
CODE;

        return new Process([PHP_BINARY, '-r', $code, $operation, (string) ($operation === 'publish' ? $this->admin->id : $this->students[$student]->id), (string) $this->cohorts[$student]->id, (string) $this->code->id, (string) $payment?->id, $plan], base_path(), null, null, 20);
    }

    private function start(Process $process): void
    {
        $process->start();
        $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'FIRST_LOCK')), $process->getErrorOutput());
    }

    private function processOutput(Process $process): string
    {
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return trim(explode("\n", trim($process->getOutput()))[1]);
    }

    private function stop(array $processes): void
    {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function test_two_cohorts_compete_for_one_shared_coupon_use(): void
    {
        $processes = [$this->process('reserve', 0), $this->process('reserve', 1)];
        try {
            DB::transaction(function () use ($processes): void {
                CourseDiscountCode::whereKey($this->code->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->start($process);
                }
            });
            $results = array_map($this->processOutput(...), $processes);
        } finally {
            $this->stop($processes);
        }
        sort($results);
        $this->assertSame(['INVALID', 'RESERVED'], $results);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 1);
        $this->assertSame(1, app(CourseDiscounts::class)->usage($this->code)['total']);
    }

    public function test_per_user_limit_is_atomic_across_two_cohorts(): void
    {
        $service = app(CourseDiscounts::class);
        $this->code = $service->create($this->admin, $this->course, ['code' => 'USER-RACE-101', 'max_uses' => 2, 'per_user_limit' => 1]);
        $service->draft($this->admin, $this->code, 1, ['kind' => 'fixed', 'value' => 100000]);
        $service->publish($this->admin, $this->code->fresh(), 2, true);
        $this->code->refresh();
        $this->students[1] = $this->students[0];
        $processes = [$this->process('reserve', 0), $this->process('reserve', 1)];
        try {
            DB::transaction(function () use ($processes): void {
                CourseDiscountCode::whereKey($this->code->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->start($process);
                }
            });
            $results = array_map($this->processOutput(...), $processes);
        } finally {
            $this->stop($processes);
        }
        sort($results);
        $this->assertSame(['INVALID', 'RESERVED'], $results);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 1);
    }

    public function test_code_disabled_while_signup_waits_is_rejected_before_any_quote(): void
    {
        $process = $this->process('reserve');
        try {
            DB::transaction(function () use ($process): void {
                Cohort::whereKey($this->cohorts[0]->id)->lockForUpdate()->firstOrFail();
                $this->start($process);
                app(CourseDiscounts::class)->availability($this->admin, $this->code, 3, false);
            });
            $this->assertSame('INVALID', $this->processOutput($process));
        } finally {
            $this->stop([$process]);
        }
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 0);
    }

    public function test_current_admin_is_rechecked_when_publication_waits(): void
    {
        app(CourseDiscounts::class)->draft($this->admin, $this->code, 3, ['kind' => 'percent', 'value' => 25]);
        $process = $this->process('publish');
        try {
            DB::transaction(function () use ($process): void {
                Course::whereKey($this->course->id)->lockForUpdate()->firstOrFail();
                $this->start($process);
                User::whereKey($this->admin->id)->update(['is_active' => false]);
            });
            $this->assertSame('HTTP:403', $this->processOutput($process));
        } finally {
            $this->stop([$process]);
        }
        $this->assertSame(1, $this->code->versions()->count());
        $this->assertSame(4, $this->code->fresh()->revision);
    }

    public function test_two_late_captures_keep_both_received_payments_but_allocate_only_one_discount(): void
    {
        $this->travelTo(now()->subMinutes(32));
        $first = app(EnrollmentService::class)->reserve($this->students[0], $this->cohorts[0], 'full', $this->code->code);
        $paymentA = app(BillingService::class)->attempt($this->students[0], $first->installments()->sole());
        $this->travel(16)->minutes();
        $second = app(EnrollmentService::class)->reserve($this->students[1], $this->cohorts[1], 'full', $this->code->code);
        $paymentB = app(BillingService::class)->attempt($this->students[1], $second->installments()->sole());
        $this->travelBack();
        $history = EnrollmentDiscountRedemption::orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all();
        $processes = [$this->process('capture', 0, $paymentA), $this->process('capture', 1, $paymentB)];
        try {
            DB::transaction(function () use ($processes): void {
                CourseDiscountCode::whereKey($this->code->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->start($process);
                }
            });
            $results = array_map($this->processOutput(...), $processes);
        } finally {
            $this->stop($processes);
        }
        sort($results);
        $this->assertSame(['PAID', 'REVIEW'], $results);
        $this->assertSame(2, Payment::whereNotNull('captured_at')->count());
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertSame(1, Enrollment::where('status', 'active')->count());
        $this->assertSame(1, app(CourseDiscounts::class)->usage($this->code)['total']);
        $this->assertSame($history, EnrollmentDiscountRedemption::orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all());
    }

    private function installmentPolicy(): void
    {
        foreach ($this->cohorts as $cohort) {
            $cohort->update(['installment_enabled' => true]);
            $cohort->installmentPlan()->createMany([['sequence' => 1, 'amount' => 400000, 'due_date' => now()->toDateString()], ['sequence' => 2, 'amount' => 600000, 'due_date' => now()->addMonth()->toDateString()]]);
        }
        $service = app(CourseDiscounts::class);
        $service->draft($this->admin, $this->code, 3, ['kind' => 'fixed', 'value' => 100000, 'payment_plans' => ['installments']]);
        $service->publish($this->admin, $this->code->fresh(), 4, true);
        $this->code->refresh();
    }

    public function test_two_cohorts_compete_for_one_installment_discount_use_without_partial_invoices(): void
    {
        $this->installmentPolicy();
        $processes = [$this->process('reserve', 0, null, 'installments'), $this->process('reserve', 1, null, 'installments')];
        try {
            DB::transaction(function () use ($processes): void {
                CourseDiscountCode::whereKey($this->code->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->start($process);
                }
            });
            $results = array_map($this->processOutput(...), $processes);
        } finally {
            $this->stop($processes);
        }
        sort($results);
        $this->assertSame(['INVALID', 'RESERVED'], $results);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('installments', 2);
        $this->assertDatabaseCount('enrollment_discount_redemptions', 1);
        $this->assertSame([360000, 540000], Enrollment::sole()->installments()->pluck('amount')->all());
    }

    public function test_changed_template_is_loaded_after_wait_before_discounted_schedule_is_frozen(): void
    {
        $this->installmentPolicy();
        $process = $this->process('reserve', 0, null, 'installments');
        try {
            DB::transaction(function () use ($process): void {
                Cohort::whereKey($this->cohorts[0]->id)->lockForUpdate()->firstOrFail();
                $this->start($process);
                $this->cohorts[0]->installmentPlan()->update(['amount' => 500000]);
            });
            $this->assertSame('RESERVED', $this->processOutput($process));
        } finally {
            $this->stop([$process]);
        }
        $this->assertSame([450000, 450000], Enrollment::sole()->installments()->pluck('amount')->all());
        $this->assertSame([500000, 500000], array_column(EnrollmentDiscountRedemption::sole()->quote_definition['schedule'], 'base_amount'));
    }

    public function test_two_late_first_installments_keep_both_payments_and_only_one_discount_allocation(): void
    {
        $this->travelTo(now()->subMinutes(40));
        $this->installmentPolicy();
        $this->travel(8)->minutes();
        $first = app(EnrollmentService::class)->reserve($this->students[0], $this->cohorts[0], 'installments', $this->code->code);
        $paymentA = app(BillingService::class)->attempt($this->students[0], $first->installments()->first());
        $this->travel(16)->minutes();
        $second = app(EnrollmentService::class)->reserve($this->students[1], $this->cohorts[1], 'installments', $this->code->code);
        $paymentB = app(BillingService::class)->attempt($this->students[1], $second->installments()->first());
        $this->travelBack();
        $history = EnrollmentDiscountRedemption::orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all();
        $processes = [$this->process('capture', 0, $paymentA), $this->process('capture', 1, $paymentB)];
        try {
            DB::transaction(function () use ($processes): void {
                CourseDiscountCode::whereKey($this->code->id)->lockForUpdate()->firstOrFail();
                foreach ($processes as $process) {
                    $this->start($process);
                }
            });
            $results = array_map($this->processOutput(...), $processes);
        } finally {
            $this->stop($processes);
        }
        sort($results);
        $this->assertSame(['PAID', 'REVIEW'], $results);
        $this->assertSame(720000, (int) Payment::whereNotNull('captured_at')->sum('amount'));
        $this->assertSame(360000, (int) DB::table('payment_allocations')->sum('amount'));
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertSame(1, Enrollment::where('status', 'active')->count());
        $this->assertSame(1, app(CourseDiscounts::class)->usage($this->code)['total']);
        $this->assertSame($history, EnrollmentDiscountRedemption::orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all());
    }
}
