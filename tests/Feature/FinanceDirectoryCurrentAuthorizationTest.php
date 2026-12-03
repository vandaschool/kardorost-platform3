<?php

namespace Tests\Feature;

use App\Http\Controllers\FinanceController;
use App\Models\Enrollment;
use App\Models\Installment;
use App\Models\OrganizationInvoice;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Role;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FinanceDirectoryCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $foreign;

    private Enrollment $enrollment;

    private Payment $payment;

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
            $installment = Installment::factory()->create(['enrollment_id' => $enrollment->id, 'due_date' => now()->subDay()->toDateString()]);
            $payment = Payment::factory()->create(['user_id' => $actor->id, 'enrollment_id' => $enrollment->id, 'installment_id' => $installment->id, 'amount' => $installment->amount, 'status' => 'pending_review', 'method' => 'manual', 'reference' => null, 'captured_at' => null]);
            PaymentReceipt::factory()->create(['payment_id' => $payment->id, 'file_name' => 'PRIVATE-SOFTWARE-RECEIPT140-'.$actor->id.'.pdf', 'status' => 'pending']);
            if ($actor->id === $this->owner->id) {
                $this->enrollment = $enrollment;
                $this->payment = $payment;
            }
        }
    }

    private function requestFor(User $actor, string $page = 'personal', array $query = []): Request
    {
        $actor->load('roles');
        $request = Request::create($page === 'personal' ? '/finance' : '/admin/finance', 'GET', $page === 'personal' ? $query : ['tab' => $page, ...$query]);
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $request->setUserResolver(fn () => $actor);

        return $request;
    }

    private function page(Request $request, string $page): array
    {
        $controller = app(FinanceController::class);
        $response = $page === 'personal' ? $controller->index($request, app(BillingService::class)) : $controller->admin($request, app(BillingService::class));

        return json_decode($response->toResponse($request)->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'installments', 'payments', 'payment_receipts', 'receipt_claims', 'payment_allocations', 'organization_invoices', 'organization_payment_allocations', 'refunds', 'refund_events', 'package_purchases', 'consultations', 'consultation_slots', 'consultation_grants', 'consultation_grant_uses', 'notifications', 'audit_events', 'lesson_progress', 'learning_reward_events', 'attendances', 'assessment_attempts'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        foreach (['learning', 'receipts'] as $disk) {
            $files = [];
            foreach (Storage::disk($disk)->allFiles() as $file) {
                $files[$file] = hash('sha256', Storage::disk($disk)->get($file));
            }ksort($files);
            $out[$disk.'_files'] = $files;
        }

        return $out;
    }

    public static function denied(): array
    {
        $out = [['personal', 'activity']];
        foreach (['receipts', 'payments', 'debts'] as $page) {
            foreach (['activity', 'role'] as $change) {
                $out[] = [$page, $change];
            }
        }

        return $out;
    }

    #[DataProvider('denied')]
    public function test_cached_actor_is_denied_after_current_account_access_changes(string $page, string $change): void
    {
        $actor = $page === 'personal' ? $this->owner : $this->admin;
        $request = $this->requestFor($actor, $page);
        if ($change === 'activity') {
            User::whereKey($actor->id)->update(['is_active' => false]);
        } else {
            $actor->roles()->sync(Role::where('key', 'student')->pluck('id'));
        }
        $before = $this->snapshot();
        try {
            $this->page($request, $page);
            $this->fail('A previously authorized actor cannot disclose current financial data.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function pages(): array
    {
        return [['personal'], ['receipts'], ['payments'], ['debts']];
    }

    #[DataProvider('pages')]
    public function test_current_financial_read_preserves_existing_no_phone_verification_condition_and_all_business_data(string $page): void
    {
        $actor = $page === 'personal' ? $this->owner : $this->admin;
        User::whereKey($actor->id)->update(['phone_verified_at' => null]);
        $before = $this->snapshot();
        $data = $this->page($this->requestFor($actor, $page), $page);
        if ($page === 'personal') {
            $this->assertSame([$this->enrollment->id], array_column($data['enrollments'], 'id'));
            $this->assertSame([$this->payment->id], array_column($data['payments']['data'], 'id'));
        } else {
            $this->assertSame($page, $data['tab']);
            $this->assertCount(2, $data['rows']['data']);
            $this->assertSame(['allocated' => 0, 'unallocated' => 0, 'pending_receipts' => 2], $data['stats']);
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public function test_personal_history_is_available_without_a_remaining_panel_role_and_excludes_organization_payments(): void
    {
        $this->owner->roles()->detach();
        $this->enrollment->update(['status' => 'cancelled']);
        $invoice = OrganizationInvoice::factory()->create();
        Payment::factory()->create(['user_id' => $this->owner->id, 'organization_invoice_id' => $invoice->id, 'amount' => $invoice->amount, 'enrollment_id' => null, 'installment_id' => null, 'status' => 'pending_review']);
        $before = $this->snapshot();
        $data = $this->page($this->requestFor($this->owner), 'personal');
        $this->assertSame([$this->enrollment->id], array_column($data['enrollments'], 'id'));
        $this->assertSame('cancelled', $data['enrollments'][0]['status']);
        $this->assertSame([$this->payment->id], array_column($data['payments']['data'], 'id'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_personal_twenty_row_pagination_stays_scoped_to_the_owner(): void
    {
        Payment::factory()->count(21)->create(['user_id' => $this->owner->id, 'enrollment_id' => $this->enrollment->id, 'installment_id' => $this->payment->installment_id, 'status' => 'failed']);
        $before = $this->snapshot();
        $data = $this->page($this->requestFor($this->owner, query: ['page' => 2]), 'personal');
        $this->assertSame(22, $data['payments']['total']);
        $this->assertSame(2, $data['payments']['current_page']);
        $this->assertCount(2, $data['payments']['data']);
        $this->assertNotContains(Payment::where('user_id', $this->foreign->id)->value('id'), array_column($data['payments']['data'], 'id'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_admin_receipt_status_filter_preserves_inactive_buyers_history(): void
    {
        User::whereKey($this->owner->id)->update(['is_active' => false]);
        $this->payment->receipt->update(['status' => 'rejected']);
        $before = $this->snapshot();
        $data = $this->page($this->requestFor($this->admin, 'receipts', ['status' => 'rejected']), 'receipts');
        $this->assertCount(1, $data['rows']['data']);
        $this->assertSame($this->payment->receipt->id, $data['rows']['data'][0]['id']);
        $this->assertSame($this->owner->id, $data['rows']['data'][0]['student']['id']);
        $this->assertSame('rejected', $data['status']);
        $this->assertSame($before, $this->snapshot());
    }

    public static function foreignRoles(): array
    {
        return [['student'], ['coach'], ['org_admin']];
    }

    #[DataProvider('foreignRoles')]
    public function test_foreign_current_role_cannot_call_any_admin_finance_tab(string $role): void
    {
        $this->owner->roles()->sync(Role::where('key', $role)->pluck('id'));
        $before = $this->snapshot();
        foreach (['receipts', 'payments', 'debts'] as $page) {
            try {
                $this->page($this->requestFor($this->owner, $page), $page);
                $this->fail('Administrator financial data requires a current full administrator.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }$this->assertSame($before, $this->snapshot());
    }
}
