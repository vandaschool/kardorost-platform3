<?php

namespace Tests\Feature;

use App\Http\Controllers\ConsultationController;
use App\Models\Consultation;
use App\Models\ConsultationSlot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ConsultationDirectoryCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private User $student;

    private User $coach;

    private Consultation $target;

    private Consultation $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->student = $this->user('student');
        $this->coach = $this->user('coach');
        foreach (range(0, 13) as $number) {
            $start = now()->addDays($number + 1);
            $slot = ConsultationSlot::factory()->create(['coach_id' => $this->coach->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour(), 'booked' => true]);
            $booking = Consultation::factory()->create(['student_id' => $this->student->id, 'consultation_slot_id' => $slot->id, 'topic' => 'SOFTWARE-ONLY-OWN-128-'.$number]);
            if ($number === 0) {
                $this->target = $booking;
            }
        }
        $this->foreign = Consultation::factory()->create();
        $this->actor = $this->student;
        $this->actingAs($this->actor);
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
        $this->actingAs($this->actor);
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

    private function payload(string $role = 'student', array $query = []): array
    {
        $request = Request::create('/consultations', 'GET', ['view' => $role, ...$query]);
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $this->actor);
        app()->instance('request', $request);
        app('url')->setRequest($request);

        return json_decode(app(ConsultationController::class)->index($request)->toResponse($request)->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
    }

    public static function authorityChanges(): array
    {
        $cases = [];
        foreach (['student', 'coach', 'admin'] as $role) {
            foreach (['activity', 'verified', 'role'] as $change) {
                $cases[$role.'_'.$change] = [$role, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('authorityChanges')]
    public function test_directory_requires_current_active_verified_role_before_preparing_private_props(string $role, string $change): void
    {
        $this->asRole($role);
        match ($change) {
            'activity' => User::whereKey($this->actor->id)->update(['is_active' => false]),
            'verified' => User::whereKey($this->actor->id)->update(['phone_verified_at' => null]),
            'role' => $this->actor->roles()->detach(),
        };
        $before = $this->snapshot();
        try {
            $this->payload($role);
            $this->fail('Current active verified reader role is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function roles(): array
    {
        return [['student'], ['coach'], ['admin']];
    }

    #[DataProvider('roles')]
    public function test_owned_old_focus_is_found_outside_first_page_without_changing_other_directories(string $role): void
    {
        $this->asRole($role);
        $before = $this->snapshot();
        $normal = $this->payload($role);
        $this->assertCount(12, $normal['bookings']['data']);
        $this->assertNotContains($this->target->id, array_column($normal['bookings']['data'], 'id'));
        $focused = $this->payload($role, ['focus' => $this->target->id, 'bookings_page' => 99]);
        $this->assertArrayHasKey('focused_booking_id', $focused);
        $this->assertSame($this->target->id, $focused['focused_booking_id']);
        $this->assertSame([$this->target->id], array_column($focused['bookings']['data'], 'id'));
        $this->assertSame(1, $focused['bookings']['current_page']);
        $this->assertSame(1, $focused['bookings']['total']);
        $this->assertSame($normal['slots']['total'], $focused['slots']['total']);
        $this->assertSame($normal['requests']['total'] ?? null, $focused['requests']['total'] ?? null);
        $this->assertSame($before, $this->snapshot());
    }

    public static function scopedRoles(): array
    {
        return [['student'], ['coach']];
    }

    #[DataProvider('scopedRoles')]
    public function test_foreign_focus_is_404_after_applying_the_current_reader_scope(string $role): void
    {
        $this->asRole($role);
        $before = $this->snapshot();
        try {
            $this->payload($role, ['focus' => $this->foreign->id]);
            $this->fail('Foreign booking must be 404.');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_full_admin_can_focus_any_real_booking_and_missing_focus_is_404(): void
    {
        $this->asRole('admin');
        $before = $this->snapshot();
        $this->assertSame([$this->foreign->id], array_column($this->payload('admin', ['focus' => $this->foreign->id])['bookings']['data'], 'id'));
        try {
            $this->payload('admin', ['focus' => 999999]);
            $this->fail('Missing booking must be 404.');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_default_directory_pagination_and_cleared_focus_keep_all_owned_history(): void
    {
        $before = $this->snapshot();
        $first = $this->payload();
        $second = $this->payload('student', ['bookings_page' => 2]);
        $cleared = $this->payload('student', ['focus' => '']);
        $this->assertArrayHasKey('focused_booking_id', $first);
        $this->assertNull($first['focused_booking_id']);
        $this->assertNull($cleared['focused_booking_id']);
        $this->assertSame(14, $first['bookings']['total']);
        $this->assertCount(12, $first['bookings']['data']);
        $this->assertCount(2, $second['bookings']['data']);
        $this->assertSame($this->target->id, $second['bookings']['data'][1]['id']);
        $this->assertSame($first['bookings']['data'], $cleared['bookings']['data']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_focused_cancelled_history_remains_visible_without_changing_cancellation_policy(): void
    {
        $this->target->update(['status' => 'cancelled', 'cancellation_reason' => 'SOFTWARE-ONLY-CANCELLED-HISTORY-128']);
        $before = $this->snapshot();
        $focused = $this->payload('student', ['focus' => $this->target->id]);
        $this->assertSame('cancelled', $focused['bookings']['data'][0]['status']);
        $this->assertFalse($focused['bookings']['data'][0]['can_join']);
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidFocus(): array
    {
        return [[0], [-1], ['unknown'], [[1]], [1.5], ['1 OR 1=1']];
    }

    #[DataProvider('invalidFocus')]
    public function test_invalid_focus_is_rejected_without_business_writes(mixed $focus): void
    {
        $before = $this->snapshot();
        try {
            $this->payload('student', ['focus' => $focus]);
            $this->fail('Invalid focus must be rejected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('focus', $error->errors());
        }
        $this->assertSame($before, $this->snapshot());
    }
}
