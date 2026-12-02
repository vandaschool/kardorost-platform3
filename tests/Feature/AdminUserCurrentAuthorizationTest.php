<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminUserController;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AdminUserCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public static function authorityChanges(): array
    {
        return [['view', 'activity'], ['view', 'role'], ['view', 'verified'], ['update', 'activity'], ['update', 'role'], ['update', 'verified']];
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'sessions', 'audit_events', 'enrollments', 'payments', 'refunds', 'course_coach_states', 'organization_user'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    #[DataProvider('authorityChanges')]
    public function test_stale_actor_requires_current_active_verified_full_admin_before_directory_or_access_write(string $operation, string $change): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('key', 'admin')->value('id'));
        $admin->load('roles');
        $target = User::factory()->create();
        $target->roles()->attach(Role::where('key', 'student')->value('id'));
        DB::table('sessions')->insert(['id' => 'software-current121', 'user_id' => $target->id, 'payload' => 'software-only', 'last_activity' => time()]);
        match ($change) {
            'activity' => User::whereKey($admin->id)->update(['is_active' => false]),
            'role' => $admin->roles()->sync(Role::where('key', 'student')->pluck('id')),
            'verified' => User::whereKey($admin->id)->update(['phone_verified_at' => null]),
        };
        $this->actingAs($admin);
        $request = Request::create('/admin/users', $operation === 'view' ? 'GET' : 'PATCH', $operation === 'view' ? [] : ['revision' => 1, 'roles' => ['student', 'coach'], 'is_active' => false]);
        $request->setUserResolver(fn () => $admin);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $before = $this->snapshot();
        try {
            $controller = app(AdminUserController::class);
            if ($operation === 'view') {
                $controller->index($request)->toResponse($request);
            } else {
                $controller->update($request, $target);
            }
            $this->fail('Current verified full administrator authority is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }
}
