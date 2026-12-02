<?php

namespace Tests\Feature;

use App\Http\Controllers\PanelController;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AccountMutationCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role = 'student'): User
    {
        $actor = User::factory()->create(['password' => 'software-current-132', 'remember_token' => 'software-remember-132']);
        $actor->roles()->attach(Role::where('key', $role)->value('id'));

        return $actor;
    }

    private function request(User $actor, string $operation): Request
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->actingAs($actor);
        $request = Request::create('/account'.($operation === 'password' ? '/password' : ''), 'PATCH', $operation === 'password' ? ['current_password' => 'software-current-132', 'password' => 'software-replacement-132', 'password_confirmation' => 'software-replacement-132'] : ['name' => 'نام جاری صرفاً آزمایشی۱۳۲']);
        $request->setUserResolver(fn () => $actor);
        $request->setLaravelSession(app('session.store'));
        $request->session()->start();
        app()->instance('request', $request);
        app('url')->setRequest($request);

        return $request;
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'sessions', 'audit_events', 'notifications', 'enrollments', 'payments', 'refunds', 'organization_user', 'course_coach_states'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function sessions(User $actor, Request $request): void
    {
        foreach ([$request->session()->getId(), 'software-other-132'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $actor->id, 'payload' => 'software-only', 'last_activity' => time()]);
        }
        $other = User::factory()->create();
        DB::table('sessions')->insert(['id' => 'software-foreign-132', 'user_id' => $other->id, 'payload' => 'software-only', 'last_activity' => time()]);
    }

    public static function operations(): array
    {
        return [['profile'], ['password']];
    }

    #[DataProvider('operations')]
    public function test_inactive_cached_actor_cannot_mutate_own_name_or_password(string $operation): void
    {
        $actor = $this->actor();
        $request = $this->request($actor, $operation);
        $this->sessions($actor, $request);
        User::whereKey($actor->id)->update(['is_active' => false]);
        $before = $this->snapshot();
        try {
            $controller = app(PanelController::class);
            $operation === 'password' ? $controller->changePassword($request) : $controller->updateProfile($request);
            $this->fail('Current active account required before a self-account mutation.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_password_validated_against_cached_hash_cannot_replace_a_newer_committed_password(): void
    {
        $actor = $this->actor();
        $request = $this->request($actor, 'password');
        $this->sessions($actor, $request);
        User::whereKey($actor->id)->update(['password' => Hash::make('software-concurrent-132')]);
        $before = $this->snapshot();
        try {
            app(PanelController::class)->changePassword($request);
            $this->fail('Current password must match the freshly locked account.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('current_password', $error->errors());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_failed_password_audit_rolls_back_password_remember_token_and_other_database_sessions(): void
    {
        $actor = $this->actor();
        $request = $this->request($actor, 'password');
        $this->sessions($actor, $request);
        $before = $this->snapshot();
        $session = $request->session()->getId();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $fail = false;
                throw new \RuntimeException('SOFTWARE-ONLY-AUDIT-FAILURE-132');
            }
        });
        try {
            app(PanelController::class)->changePassword($request);
            $this->fail('The injected audit failure must reach the caller.');
        } catch (\RuntimeException $error) {
            $this->assertSame('SOFTWARE-ONLY-AUDIT-FAILURE-132', $error->getMessage());
        } finally {
            $fail = false;
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($session, $request->session()->getId());
        $this->assertTrue(Hash::check('software-current-132', $actor->password));
    }

    public function test_successful_change_keeps_current_and_foreign_database_sessions_clears_other_sessions_and_syncs_request_hash(): void
    {
        $actor = $this->actor();
        $request = $this->request($actor, 'password');
        $this->sessions($actor, $request);
        $session = $request->session()->getId();
        app(PanelController::class)->changePassword($request);
        $fresh = $actor->fresh();
        $this->assertTrue(Hash::check('software-replacement-132', $fresh->password));
        $this->assertSame($fresh->password, $actor->password);
        $this->assertNull($fresh->remember_token);
        $this->assertNotSame($session, $request->session()->getId());
        $this->assertDatabaseHas('sessions', ['id' => $session]);
        $this->assertDatabaseMissing('sessions', ['id' => 'software-other-132']);
        $this->assertDatabaseHas('sessions', ['id' => 'software-foreign-132']);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $actor->id, 'action' => 'password.changed']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertSame(1, $fresh->access_revision);
        $this->assertTrue($fresh->hasRole('student'));
        Http::assertNothingSent();
    }

    public function test_database_session_rotation_removes_old_current_identifier_and_saves_the_authenticated_replacement(): void
    {
        $actor = $this->actor();
        $request = $this->request($actor, 'password');
        $oldId = $request->session()->getId();
        $handler = new DatabaseSessionHandler(DB::connection(), 'sessions', 120, app());
        $session = new Store('software132', $handler, $oldId);
        $session->start();
        $session->save();
        $request->setLaravelSession($session);
        $this->assertDatabaseHas('sessions', ['id' => $oldId, 'user_id' => $actor->id]);
        app(PanelController::class)->changePassword($request);
        $session->save();
        $this->assertDatabaseMissing('sessions', ['id' => $oldId]);
        $this->assertDatabaseHas('sessions', ['id' => $session->getId(), 'user_id' => $actor->id]);
        $this->assertNotSame($oldId, $session->getId());
        $this->assertDatabaseCount('sessions', 1);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public static function roles(): array
    {
        return [['student'], ['coach'], ['org_admin'], ['admin']];
    }

    #[DataProvider('roles')]
    public function test_active_own_profile_keeps_existing_any_role_and_unverified_account_policy(string $role): void
    {
        $actor = $this->actor($role);
        $actor->update(['phone_verified_at' => null]);
        $request = $this->request($actor, 'profile');
        $before = $this->snapshot();
        app(PanelController::class)->updateProfile($request);
        $this->assertSame('نام جاری صرفاً آزمایشی۱۳۲', $actor->fresh()->name);
        $after = $this->snapshot();
        unset($before['users'],$after['users']);
        $this->assertSame($before, $after);
        $this->assertNull($actor->fresh()->phone_verified_at);
        $this->assertTrue($actor->fresh()->hasRole($role));
        Http::assertNothingSent();
    }
}
