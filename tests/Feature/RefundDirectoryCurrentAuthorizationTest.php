<?php

namespace Tests\Feature;

use App\Http\Controllers\RefundController;
use App\Models\Enrollment;
use App\Models\Installment;
use App\Models\OrganizationInvoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RefundDirectoryCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $foreign;

    private Payment $payment;

    private Payment $foreignPayment;

    private Refund $refund;

    private Refund $foreignRefund;

    private const IBAN = 'IR820540102680020817909002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        foreach (['owner' => 'student', 'admin' => 'admin', 'foreign' => 'student'] as $field => $role) {
            $this->$field = User::factory()->create();
            $this->$field->roles()->attach(Role::where('key', $role)->value('id'));
        }
        foreach ([$this->owner, $this->foreign] as $actor) {
            $enrollment = Enrollment::factory()->create(['user_id' => $actor->id, 'amount' => 1000000]);
            $installment = Installment::factory()->create(['enrollment_id' => $enrollment->id]);
            $payment = Payment::factory()->create(['user_id' => $actor->id, 'enrollment_id' => $enrollment->id, 'installment_id' => $installment->id, 'amount' => 1000000, 'status' => 'review_required', 'captured_at' => now(), 'reference' => fake()->unique()->uuid()]);
            $refund = Refund::factory()->create(['payment_id' => $payment->id, 'amount' => $payment->amount, 'destination' => self::IBAN, 'reason' => 'PRIVATE-SOFTWARE-REASON142-'.$actor->id]);
            if ($actor->id === $this->owner->id) {
                $this->payment = $payment;
                $this->refund = $refund;
            } else {
                $this->foreignPayment = $payment;
                $this->foreignRefund = $refund;
            }
        }
    }

    private function requestFor(User $actor, string $mode = 'personal', array $query = []): Request
    {
        $actor->load('roles');
        $request = Request::create('/refunds', 'GET', $mode === 'admin' ? ['view' => 'admin', ...$query] : $query);
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $request->setUserResolver(fn () => $actor);

        return $request;
    }

    private function page(Request $request): array
    {
        return json_decode(app(RefundController::class)->index($request, app(RefundService::class))->toResponse($request)->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_receipts', 'receipt_claims', 'payment_allocations', 'organization_invoices', 'organization_payment_allocations', 'refunds', 'refund_events', 'package_purchases', 'consultations', 'consultation_slots', 'consultation_grants', 'consultation_grant_uses', 'notifications', 'audit_events', 'lesson_progress', 'learning_reward_events', 'attendances', 'assessment_attempts'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        foreach (['learning', 'receipts', 'refunds'] as $disk) {
            $files = [];
            foreach (Storage::disk($disk)->allFiles() as $file) {
                $files[$file] = hash('sha256', Storage::disk($disk)->get($file));
            }ksort($files);
            $out[$disk.'_files'] = $files;
        }

        return $out;
    }

    public static function modes(): array
    {
        return [['personal'], ['admin']];
    }

    #[DataProvider('modes')]
    public function test_cached_actor_is_denied_after_current_account_deactivation(string $mode): void
    {
        $actor = $mode === 'personal' ? $this->owner : $this->admin;
        $request = $this->requestFor($actor, $mode);
        User::whereKey($actor->id)->update(['is_active' => false]);
        $before = $this->snapshot();
        try {
            $this->page($request);
            $this->fail('A deactivated current account cannot disclose refund or bank details.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_lost_administrator_role_cannot_disclose_destination_details(): void
    {
        $request = $this->requestFor($this->admin, 'admin');
        $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        $before = $this->snapshot();
        try {
            $this->page($request);
            $this->fail('Current administrator role is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('modes')]
    public function test_existing_phone_policy_and_personal_mask_or_admin_destination_are_preserved_without_business_writes(string $mode): void
    {
        $actor = $mode === 'personal' ? $this->owner : $this->admin;
        User::whereKey($actor->id)->update(['phone_verified_at' => null]);
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($actor, $mode));
        $this->assertSame($mode === 'admin', $p['admin']);
        $this->assertSame($mode === 'admin' ? 'requested' : 'all', $p['status']);
        if ($mode === 'personal') {
            $this->assertSame([$this->refund->id], array_column($p['rows']['data'], 'id'));
            $this->assertSame(null, $p['rows']['data'][0]['destination']);
            $this->assertSame('IR ···· 9002', $p['rows']['data'][0]['destination_mask']);
            $this->assertSame(0, $p['candidates']['total']);
        } else {
            $this->assertSame(2, $p['rows']['total']);
            $this->assertNull($p['candidates']);
            foreach ($p['rows']['data'] as $row) {
                $this->assertSame(self::IBAN, $row['destination']);
            }
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_personal_history_survives_role_removal_and_cancelled_enrollment(): void
    {
        $this->owner->roles()->detach();
        $this->payment->enrollment->update(['status' => 'cancelled']);
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($this->owner));
        $this->assertSame([$this->refund->id], array_column($p['rows']['data'], 'id'));
        $this->assertNull($p['rows']['data'][0]['destination']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_completed_refund_keeps_admin_history_for_inactive_buyer_but_hides_full_destination(): void
    {
        User::whereKey($this->owner->id)->update(['is_active' => false]);
        $this->refund->update(['status' => 'completed', 'completed_at' => now()]);
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($this->admin, 'admin', ['status' => 'completed']));
        $this->assertSame([$this->refund->id], array_column($p['rows']['data'], 'id'));
        $this->assertNull($p['rows']['data'][0]['destination']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_personal_history_excludes_organization_refund_even_for_original_buyer(): void
    {
        $invoice = OrganizationInvoice::factory()->create();
        $payment = Payment::factory()->create(['user_id' => $this->owner->id, 'organization_invoice_id' => $invoice->id, 'enrollment_id' => null, 'installment_id' => null, 'amount' => $invoice->amount, 'status' => 'review_required', 'captured_at' => now(), 'reference' => fake()->unique()->uuid()]);
        Refund::factory()->create(['payment_id' => $payment->id, 'amount' => $payment->amount, 'beneficiary_name' => 'PRIVATE-SOFTWARE-ORG-BENEFICIARY142']);
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($this->owner));
        $this->assertSame([$this->refund->id], array_column($p['rows']['data'], 'id'));
        $this->assertSame($before, $this->snapshot());
        $this->actingAs($this->owner)->get('/refunds?payment='.$payment->id)->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_foreign_personal_payment_selection_is_not_found_without_writes(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->owner)->get('/refunds?payment='.$this->foreignPayment->id)->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rejected_status_filter_and_candidate_scope_remain_owner_only(): void
    {
        $this->refund->update(['status' => 'rejected']);
        $this->foreignRefund->update(['status' => 'rejected']);
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($this->owner, query: ['status' => 'rejected']));
        $this->assertSame([$this->refund->id], array_column($p['rows']['data'], 'id'));
        $this->assertSame([$this->payment->id], array_column($p['candidates']['data'], 'id'));
        $this->assertTrue($p['candidates']['data'][0]['eligible']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_two_twelve_row_paginators_keep_independent_pages_and_owner_scope(): void
    {
        $base = ['user_id' => $this->owner->id, 'enrollment_id' => $this->payment->enrollment_id, 'installment_id' => $this->payment->installment_id, 'amount' => 1000000, 'status' => 'review_required', 'captured_at' => now()];
        for ($i = 0; $i < 13; $i++) {
            $payment = Payment::factory()->create([...$base, 'reference' => fake()->unique()->uuid()]);
            Refund::factory()->create(['payment_id' => $payment->id]);
        }for ($i = 0; $i < 15; $i++) {
            Payment::factory()->create([...$base, 'reference' => fake()->unique()->uuid()]);
        }$before = $this->snapshot();
        $p = $this->page($this->requestFor($this->owner, query: ['page' => 2, 'payments_page' => 2]));
        $this->assertSame(14, $p['rows']['total']);
        $this->assertSame(2, $p['rows']['current_page']);
        $this->assertCount(2, $p['rows']['data']);
        $this->assertSame(15, $p['candidates']['total']);
        $this->assertSame(2, $p['candidates']['current_page']);
        $this->assertCount(3, $p['candidates']['data']);
        $this->assertNotContains($this->foreignRefund->id, array_column($p['rows']['data'], 'id'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_current_admin_can_select_another_buyers_refund_with_existing_destination_policy(): void
    {
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($this->admin, 'admin', ['payment' => $this->foreignPayment->id]));
        $this->assertSame($this->foreignPayment->id, $p['selected_payment']);
        $this->assertSame([$this->foreignRefund->id], array_column($p['rows']['data'], 'id'));
        $this->assertSame(self::IBAN, $p['rows']['data'][0]['destination']);
        $this->assertNull($p['candidates']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_other_current_account_has_empty_personal_refund_and_candidate_lists(): void
    {
        $before = $this->snapshot();
        $p = $this->page($this->requestFor($this->admin));
        $this->assertSame(0, $p['rows']['total']);
        $this->assertSame(0, $p['candidates']['total']);
        $this->assertSame($before, $this->snapshot());
    }
}
