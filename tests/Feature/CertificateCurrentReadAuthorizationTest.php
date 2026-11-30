<?php

namespace Tests\Feature;

use App\Http\Controllers\CertificateController;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\Certification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CertificateCurrentReadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = $this->user('admin');
        $this->student = $this->user('student');
        $this->enrollment = Enrollment::factory()->create(['user_id' => $this->student->id])->fresh();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function read(string $page, User $actor): mixed
    {
        $request = Request::create('/certificates');
        $request->setUserResolver(fn () => $actor);
        $controller = app(CertificateController::class);

        return match ($page) {
            'policies' => $controller->policies($request),
            'admin' => $controller->admin($request, app(Certification::class)),
            'student' => $controller->index($request, app(Certification::class)),
            'enrollment' => $controller->enrollment($request, $this->enrollment, app(Certification::class)),
        };
    }

    private function hashes(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'certificate_policies', 'certificate_requests', 'course_certificates', 'certificate_visibility_events', 'audit_events', 'notifications', 'lesson_progress', 'installments', 'payments', 'payment_allocations', 'organization_licenses', 'organization_seats'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public static function adminPages(): array
    {
        $cases = [];
        foreach (['policies', 'admin', 'enrollment'] as $page) {
            foreach (['activity', 'role', 'verified'] as $change) {
                $cases[$page.'_'.$change] = [$page, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('adminPages')]
    public function test_private_administrator_reads_recheck_current_account_and_full_role(string $page, string $change): void
    {
        $actor = $this->admin;
        $actor->load('roles');
        match ($change) {
            'activity' => User::whereKey($actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($actor->id)->update(['phone_verified_at' => null]),
            'role' => $actor->roles()->sync(Role::where('key', 'student')->pluck('id')),
        };
        $before = $this->hashes();
        try {
            $this->read($page, $actor);
            $this->fail('Private certificate data must require current active verified authority.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame($before, $this->hashes());
        }
    }

    public static function studentChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('studentChanges')]
    public function test_student_list_rechecks_current_account_before_loading_certificate_data(string $change): void
    {
        match ($change) {
            'activity' => User::whereKey($this->student->id)->update(['is_active' => false]),
            'verified' => User::whereKey($this->student->id)->update(['phone_verified_at' => null]),
            'role' => $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id')),
        };
        $before = $this->hashes();
        try {
            $this->read('student', $this->student);
            $this->fail('Stale Student request context must not read list.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame($before, $this->hashes());
        }
    }

    public function test_active_owner_keeps_private_detail_after_student_role_loss_without_creating_state(): void
    {
        $this->student->roles()->sync(Role::where('key', 'org_admin')->pluck('id'));
        $before = $this->hashes();
        $this->assertInstanceOf(Response::class, $this->read('enrollment', $this->student));
        $this->assertSame($before, $this->hashes());
    }

    public function test_inactive_owner_cannot_read_private_detail_from_a_stale_account(): void
    {
        User::whereKey($this->student->id)->update(['is_active' => false]);
        $this->expectException(HttpException::class);
        $this->read('enrollment', $this->student);
    }

    public function test_former_owner_cannot_follow_a_stale_enrollment_model_after_ownership_changes(): void
    {
        Enrollment::whereKey($this->enrollment->id)->update(['user_id' => $this->user('student')->id]);
        $this->expectException(HttpException::class);
        $this->read('enrollment', $this->student);
    }

    public function test_even_an_admin_cannot_read_detail_from_a_mismatched_parent_binding(): void
    {
        Enrollment::whereKey($this->enrollment->id)->update(['course_id' => Course::factory()->create()->id]);
        $this->expectException(HttpException::class);
        $this->read('enrollment',$this->admin);
    }
}
