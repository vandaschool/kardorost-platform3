<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\OtpChallenge;
use App\Models\Role;
use App\Models\User;
use App\Services\OtpService;
use App\Services\PasswordRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordInputBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function account(?string $password = null): User
    {
        $user = User::factory()->create(['phone' => '989121230001', 'password' => $password ?? str_repeat('x', 72)]);
        $user->roles()->attach(Role::where('key', 'student')->value('id'));
        DB::table('sessions')->insert(['id' => 'software-boundary134-session', 'user_id' => $user->id, 'payload' => 'software-only', 'last_activity' => time()]);

        return $user;
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'sessions', 'audit_events', 'otp_challenges', 'payments', 'enrollments', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function flow(string $operation, User $user): array
    {
        $phone = $operation === 'register' ? '989121230002' : $user->phone;
        $mode = $operation === 'register' ? 'register' : 'forgot-password';
        $challenge = OtpChallenge::create(['phone' => $phone, 'purpose' => $mode, 'code_hash' => Hash::make('54321'), 'expires_at' => now()->addMinutes(2)]);
        $this->assertTrue(app(OtpService::class)->consume($challenge->id, $phone, $mode, '54321'));

        return ['id' => $challenge->id, 'mode' => $mode, 'phone' => $phone, 'verified_until' => now()->addMinutes(10)->timestamp];
    }

    public static function rejectedNewPasswords(): array
    {
        $cases = ['ASCII73' => str_repeat('x', 73), 'Persian74bytes' => str_repeat('ژ', 37), 'NUL' => 'software-pw'."\0".'tail', 'over200' => str_repeat('x', 201), 'nonstring' => ['software-only']];
        $out = [];
        foreach (['register', 'reset', 'change'] as $operation) {
            foreach ($cases as $name => $value) {
                $out[$operation.'_'.$name] = [$operation, $value];
            }
        }

        return $out;
    }

    #[DataProvider('rejectedNewPasswords')]
    public function test_rejected_new_secret_changes_no_account_audit_or_database_session_and_preserves_phone_proof(string $operation, mixed $password): void
    {
        $user = $this->account();
        $flow = $operation === 'change' ? null : $this->flow($operation, $user);
        $before = $this->snapshot();
        $data = ['name' => 'حساب صرفاً آزمایشی۱۳۴', 'password' => $password, 'password_confirmation' => $password];
        if ($operation === 'change') {
            $response = $this->actingAs($user)->patchJson('/account/password', [...$data, 'current_password' => str_repeat('x', 72)]);
        } else {
            $response = $this->withSession(['verification' => $flow])->postJson('/auth/complete', $data);
        }
        $response->assertUnprocessable()->assertJsonValidationErrors('password');
        if ($operation !== 'change') {
            $response->assertSessionHas('verification', $flow);
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function rejectedLoginPasswords(): array
    {
        return ['different_suffix' => [str_repeat('x', 72).'y'], 'NUL_suffix' => [str_repeat('x', 72)."\0"]];
    }

    #[DataProvider('rejectedLoginPasswords')]
    public function test_login_does_not_accept_a_suffix_ignored_by_bcrypt(string $password): void
    {
        $user = $this->account();
        $before = $this->snapshot();
        $this->postJson('/login', ['phone' => $user->phone, 'password' => $password])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertGuest();
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_current_password_does_not_accept_an_ignored_suffix_before_replacing_the_secret(): void
    {
        $user = $this->account();
        $before = $this->snapshot();
        $this->actingAs($user)->patchJson('/account/password', ['current_password' => str_repeat('x', 72).'y', 'password' => 'software-replacement134', 'password_confirmation' => 'software-replacement134'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function acceptedNewPasswords(): array
    {
        $out = [];
        foreach (['register', 'reset', 'change'] as $operation) {
            foreach (['ASCII72' => str_repeat('a', 72), 'Persian72bytes' => str_repeat('ژ', 36), 'spaces_preserved' => ' '.str_repeat('a', 70).' '] as $name => $value) {
                $out[$operation.'_'.$name] = [$operation, $value];
            }
        }

        return $out;
    }

    #[DataProvider('acceptedNewPasswords')]
    public function test_valid_boundary_secret_is_stored_exactly_with_existing_roles_and_phone_proof_policy(string $operation, string $password): void
    {
        $user = $this->account();
        $data = ['name' => 'حساب مرز رمز صرفاً آزمایشی۱۳۴', 'password' => $password, 'password_confirmation' => $password];
        if ($operation === 'change') {
            $response = $this->actingAs($user)->patch('/account/password', [...$data, 'current_password' => str_repeat('x', 72)]);
        } else {
            $flow = $this->flow($operation, $user);
            $response = $this->withSession(['verification' => $flow])->post('/auth/complete', $data);
        }
        $response->assertSessionHasNoErrors()->assertRedirect();
        $target = $operation === 'register' ? User::where('phone', '989121230002')->sole() : $user->fresh();
        $this->assertTrue(Hash::check($password, $target->password));
        $this->assertSame(['student'], $target->roleKeys());
        $this->assertSame(1, $target->access_revision);
        $this->assertSame(match ($operation) {
            'register' => 'account.registered','reset' => 'password.reset','change' => 'password.changed'
        }, AuditEvent::sole()->action);
        $this->assertSame($target->id, AuditEvent::sole()->actor_id);
        $this->assertDatabaseCount('otp_challenges', $operation === 'change' ? 0 : 1);
        if ($operation !== 'change') {
            $this->assertNotNull(OtpChallenge::findOrFail($flow['id'])->completed_at);
        }
        if ($operation !== 'change') {
            $response->assertSessionMissing('verification');
        }Http::assertNothingSent();
    }

    public static function acceptedLoginPasswords(): array
    {
        return [[str_repeat('a', 72)], [str_repeat('ژ', 36)], [' '.str_repeat('a', 70).' ']];
    }

    #[DataProvider('acceptedLoginPasswords')]
    public function test_login_keeps_supported_boundary_and_whitespace_secrets_unchanged(string $password): void
    {
        $user = $this->account($password);
        $before = $this->snapshot();
        $this->post('/login', ['phone' => $user->phone, 'password' => $password])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_existing_short_password_can_still_log_in_without_adding_creation_minimum_to_login(): void
    {
        $user = $this->account('old-pw7');
        $before = $this->snapshot();
        $this->post('/login', ['phone' => $user->phone, 'password' => 'old-pw7'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($before, $this->snapshot());
    }

    public static function inputCompatibility(): array
    {
        return [
            ['bcrypt', null, str_repeat('x', 72), true],
            ['bcrypt', null, str_repeat('x', 73), false],
            ['bcrypt', null, str_repeat('ژ', 36), true],
            ['bcrypt', null, str_repeat('ژ', 37), false],
            ['bcrypt', 16, str_repeat('x', 16), true],
            ['bcrypt', 16, str_repeat('x', 17), false],
            ['bcrypt', 100, str_repeat('x', 73), false],
            ['argon2id', null, str_repeat('x', 100), true],
            ['argon2id', null, str_repeat('x', 201), false],
            ['argon2id', null, "software\0secret", false],
            ['bcrypt', null, "software\xFFsecret", false],
            ['bcrypt', null, ['software-only'], false],
        ];
    }

    #[DataProvider('inputCompatibility')]
    public function test_input_policy_follows_driver_byte_boundary_and_keeps_text_limit_without_hashing_other_algorithms(string $driver, ?int $configuredLimit, mixed $value, bool $accepted): void
    {
        config(['hashing.driver' => $driver, 'hashing.bcrypt.limit' => $configuredLimit]);
        $validator = Validator::make(['password' => $value], ['password' => PasswordRules::input()]);
        $this->assertSame($accepted, $validator->passes());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('audit_events', 0);
        Http::assertNothingSent();
    }
}
