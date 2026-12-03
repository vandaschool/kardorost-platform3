<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\OtpChallenge;
use App\Models\Role;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SmsSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerifiedPhoneFlowCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function user(string $phone = '989121234630'): User
    {
        $user = User::factory()->create(['phone' => $phone, 'password' => 'software-original135']);
        $user->roles()->attach(Role::where('key', 'student')->value('id'));
        DB::table('sessions')->insert(['id' => 'software-existing135-'.$user->id, 'user_id' => $user->id, 'payload' => 'software-only', 'last_activity' => time()]);

        return $user;
    }

    private function challenge(string $phone, string $purpose = 'forgot-password', bool $verify = true): OtpChallenge
    {
        $challenge = OtpChallenge::create(['phone' => $phone, 'purpose' => $purpose, 'code_hash' => Hash::make('54321'), 'expires_at' => now()->addMinutes(2)]);
        if ($verify) {
            $this->assertTrue(app(OtpService::class)->consume($challenge->id, $phone, $purpose, '54321'));
        }

        return $challenge->fresh();
    }

    private function flow(OtpChallenge $challenge): array
    {
        return ['id' => $challenge->id, 'phone' => $challenge->phone, 'mode' => $challenge->purpose, 'verified_until' => now()->addMinutes(10)->timestamp];
    }

    /** Each in-flight guest request already holds its session payload before either response rotates the identifier. */
    private function request(array $flow, string $password = 'software-replacement135'): Request
    {
        $session = new Store('software135', new ArraySessionHandler(120), str_repeat('v', 40));
        $session->start();
        $session->put('verification', $flow);
        $request = Request::create('/auth/complete', 'POST', ['name' => 'حساب صرفاً آزمایشی۱۳۵', 'password' => $password, 'password_confirmation' => $password]);
        $request->setLaravelSession($session);

        return $request;
    }

    private function complete(Request $request): void
    {
        app()->instance('session.store', $request->session());
        app('auth')->forgetGuards();
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $this->assertGuest();
        app(AuthController::class)->complete($request);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'otp_challenges', 'sessions', 'audit_events', 'enrollments', 'payments', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

return $out;
    }

    public static function modes(): array
    {
        return [['register'], ['forgot-password']];
    }

    #[DataProvider('modes')]
    public function test_two_already_prepared_guest_requests_cannot_complete_the_same_verified_phone_flow_twice(string $mode): void
    {
        if ($mode === 'forgot-password') {
            $this->user();
        }
        $challenge = $this->challenge('989121234630', $mode);
        $flow = $this->flow($challenge);
        $first = $this->request($flow, 'software-first135');
        $second = $this->request($flow, 'software-second135');
        $this->complete($first);
        $before = $this->snapshot();
        try {
            $this->complete($second);
            $this->fail('A verified phone proof can finalize an account only once.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('phone', $error->errors());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue(Hash::check('software-first135', User::where('phone', '989121234630')->sole()->password));
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertNotNull($challenge->fresh()->getAttributes()['completed_at'] ?? null);
        Http::assertNothingSent();
    }

    public static function badBindings(): array
    {
        return [['missing_id'], ['unknown_id'], ['wrong_phone'], ['wrong_purpose'], ['unverified'], ['invalidated'], ['expired_database_proof']];
    }

    #[DataProvider('badBindings')]
    public function test_copied_flow_requires_its_own_live_verified_database_challenge(string $change): void
    {
        $user = $this->user();
        if ($change === 'expired_database_proof') {
            $this->travelTo(CarbonImmutable::now()->subMinutes(11));
        }
        $challenge = $this->challenge($user->phone, $change === 'wrong_purpose' ? 'register' : 'forgot-password', ! in_array($change, ['unverified', 'invalidated'], true));
        if ($change === 'expired_database_proof') {
            $this->travelBack();
        }
        if ($change === 'invalidated') {
            $sender = \Mockery::mock(SmsSender::class);
            $sender->shouldReceive('sendCode')->once()->with($user->phone, \Mockery::type('string'));
            app()->instance(SmsSender::class, $sender);
            app(OtpService::class)->issue($user->phone, 'forgot-password');
            $this->assertNotNull($challenge->fresh()->consumed_at);
        }
        $flow = $this->flow($challenge);
        $flow['mode'] = 'forgot-password';
        if ($change === 'missing_id') {
            unset($flow['id']);
        }
        if ($change === 'unknown_id') {
            $flow['id'] += 1000;
        }
        if ($change === 'wrong_phone') {
            $flow['phone'] = $this->user('989121234631')->phone;
        }
        $before = $this->snapshot();
        try {
            $this->complete($this->request($flow));
            $this->fail('Session data alone cannot replace the bound, successfully verified phone proof.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('phone', $error->errors());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_successful_code_verification_records_its_time_and_derives_the_password_step_deadline(): void
    {
        $user = $this->user();
        $challenge = $this->challenge($user->phone, verify: false);
        $flow = $this->flow($challenge);
        $flow['verified_until'] = 0;
        $response = $this->withSession(['verification' => $flow])->post('/auth/verify-code', ['code' => '54321']);
        $response->assertSessionHasNoErrors()->assertRedirect();
        $attrs = $challenge->fresh()->getAttributes();
        $this->assertNotNull($attrs['verified_at'] ?? null);
        $this->assertNull($attrs['completed_at'] ?? null);
        $this->assertSame(1, $challenge->fresh()->attempts);
        $response->assertSessionHas('verification.verified_until', CarbonImmutable::parse($attrs['verified_at'], config('app.timezone'))->addMinutes(10)->timestamp);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_an_audit_failure_leaves_the_verified_proof_available_and_credentials_and_database_sessions_unchanged(): void
    {
        $user = $this->user();
        $challenge = $this->challenge($user->phone);
        $request = $this->request($this->flow($challenge));
        $before = $this->snapshot();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $fail = false;
                throw new \RuntimeException('SOFTWARE-ONLY-PROOF-AUDIT-FAILURE135');
            }
        });
        try {
            $this->complete($request);
            $this->fail('The injected audit error must reach the caller.');
        } catch (\RuntimeException $error) {
            $this->assertSame('SOFTWARE-ONLY-PROOF-AUDIT-FAILURE135', $error->getMessage());
        } finally {
            $fail = false;
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertNotNull($request->session()->get('verification'));
        $this->assertNull($challenge->fresh()->getAttributes()['completed_at'] ?? null);
    }

    public function test_code_expiry_boundary_is_not_an_extra_verification_instant(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-10 10:00:00', 'Asia/Tehran'));
        $challenge = OtpChallenge::create(['phone' => '989121234630', 'purpose' => 'register', 'code_hash' => Hash::make('54321'), 'expires_at' => now()]);
        $before = $this->snapshot();
        $this->assertFalse(app(OtpService::class)->consume($challenge->id, $challenge->phone, 'register', '54321'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_verified_password_step_stays_available_after_code_expiry_within_the_existing_ten_minute_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-10 10:00:00', 'Asia/Tehran'));
        $user = $this->user();
        $challenge = $this->challenge($user->phone);
        $flow = $this->flow($challenge);
        $this->travel(3)->minutes();
        $this->complete($this->request($flow));
        $this->assertTrue(Hash::check('software-replacement135', $user->fresh()->password));
        $this->assertNotNull($challenge->fresh()->getAttributes()['completed_at'] ?? null);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_exact_end_of_the_verified_password_step_requires_another_phone_proof(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-10 10:00:00', 'Asia/Tehran'));
        $user = $this->user();
        $challenge = $this->challenge($user->phone);
        $flow = $this->flow($challenge);
        $this->travel(10)->minutes();
        $before = $this->snapshot();
        try {
            $this->complete($this->request($flow));
            $this->fail('The exact verification deadline has elapsed.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('phone', $error->errors());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_legacy_consumed_challenges_remain_unverified_after_the_additive_migration(): void
    {
        $user = $this->user();
        $migration = require database_path('migrations/2026_12_03_035306_add_verification_completion_to_otp_challenges_table.php');
        $migration->down();
        $id = DB::table('otp_challenges')->insertGetId(['phone' => $user->phone, 'purpose' => 'forgot-password', 'code_hash' => Hash::make('54321'), 'expires_at' => now()->addMinutes(2), 'consumed_at' => now(), 'attempts' => 0]);
        $migration->up();
        $challenge = OtpChallenge::findOrFail($id);
        $this->assertNull($challenge->verified_at);
        $this->assertNull($challenge->completed_at);
        $before = $this->snapshot();
        try {
            $this->complete($this->request($this->flow($challenge)));
            $this->fail('A legacy invalidated challenge must never become a verified proof.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('phone',$error->errors());
        }
        $this->assertSame($before,$this->snapshot());
    }
}
