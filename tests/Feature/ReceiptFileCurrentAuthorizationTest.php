<?php

namespace Tests\Feature;

use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\ReceiptController;
use App\Models\Enrollment;
use App\Models\Installment;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReceiptFileCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $manager;

    private User $foreign;

    private Organization $organization;

    private PaymentReceipt $receipt;

    private const BYTES = "%PDF-1.4\nSOFTWARE-ONLY-PRIVATE-RECEIPT139\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Storage::fake('receipts');
        foreach (['owner' => 'student', 'admin' => 'admin', 'manager' => 'org_admin', 'foreign' => 'student'] as $field => $role) {
            $this->$field = User::factory()->create();
            $this->$field->roles()->attach(Role::where('key', $role)->value('id'));
        }
        $this->organization = Organization::factory()->create(['status' => 'active']);
        $this->organization->members()->attach($this->manager->id, ['kind' => 'manager']);
        Storage::disk('receipts')->put('software139.pdf', self::BYTES);
    }

    private function fixture(string $kind = 'personal', string $status = 'pending'): void
    {
        if ($kind === 'organization') {
            $invoice = OrganizationInvoice::factory()->create(['organization_id' => $this->organization->id, 'created_by' => $this->manager->id]);
            $payment = Payment::factory()->create(['organization_invoice_id' => $invoice->id, 'user_id' => $this->manager->id, 'enrollment_id' => null, 'installment_id' => null, 'amount' => $invoice->amount, 'method' => 'manual', 'status' => 'pending_review']);
        } else {
            $enrollment = Enrollment::factory()->create(['user_id' => $this->owner->id]);
            $installment = Installment::factory()->create(['enrollment_id' => $enrollment->id]);
            $payment = Payment::factory()->create(['user_id' => $this->owner->id, 'enrollment_id' => $enrollment->id, 'installment_id' => $installment->id, 'amount' => $installment->amount, 'method' => 'manual', 'status' => 'pending_review']);
        }
        $this->receipt = PaymentReceipt::factory()->create(['payment_id' => $payment->id, 'file_path' => 'software139.pdf', 'file_name' => 'software-only139.pdf', 'file_hash' => hash('sha256', self::BYTES), 'status' => $status]);
        $this->receipt->load('payment.organizationInvoice.organization');
    }

    private function requestFor(User $actor): Request
    {
        $actor->load('roles');
        $request = Request::create('/receipts/'.$this->receipt->id.'/file');
        $request->setUserResolver(fn () => $actor);
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('organization_id', $this->organization->id);

        return $request;
    }

    private function prepareDownload(Request $request): StreamedResponse
    {
        return app(ReceiptController::class)->file($request, $this->receipt);
    }

    private function bytes(StreamedResponse $response): string
    {
        ob_start();
        try {
            $response->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'organizations', 'organization_user', 'organization_invoices', 'payments', 'payment_receipts', 'receipt_claims', 'enrollments', 'installments', 'payment_allocations', 'organization_payment_allocations', 'refunds', 'refund_events', 'package_purchases', 'consultations', 'consultation_slots', 'notifications', 'audit_events', 'lesson_progress'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($r) => json_encode($r, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$t] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $files = [];
        foreach (Storage::disk('receipts')->allFiles() as $f) {
            $files[$f] = hash('sha256', Storage::disk('receipts')->get($f));
        }ksort($files);
        $out['files'] = $files;

        return $out;
    }

    public static function allowed(): array
    {
        $out = [];
        foreach (['owner', 'admin', 'manager'] as $actor) {
            foreach (['pending', 'approved', 'rejected'] as $status) {
                $out[] = [$actor, $status];
            }
        }

        return $out;
    }

    #[DataProvider('allowed')]
    public function test_current_authorized_actor_can_read_historical_receipt_with_private_headers_without_financial_writes(string $actor, string $status): void
    {
        $this->fixture($actor === 'manager' ? 'organization' : 'personal', $status);
        $request = $this->requestFor($this->$actor);
        $before = $this->snapshot();
        $response = $this->prepareDownload($request);
        $this->assertSame(self::BYTES, $this->bytes($response));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow, noarchive', $response->headers->get('X-Robots-Tag'));
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
    }

    public static function actors(): array
    {
        return [['owner'], ['admin'], ['manager']];
    }

    #[DataProvider('actors')]
    public function test_existing_file_policy_does_not_add_a_phone_verification_condition(string $actor): void
    {
        $this->fixture($actor === 'manager' ? 'organization' : 'personal');
        $this->$actor->update(['phone_verified_at' => null]);
        $before = $this->snapshot();
        $this->assertSame(self::BYTES, $this->bytes($this->prepareDownload($this->requestFor($this->$actor))));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_active_personal_owner_keeps_historical_receipt_access_after_role_removal_and_enrollment_cancellation(): void
    {
        $this->fixture(status: 'rejected');
        $this->owner->roles()->detach();
        $this->receipt->payment->enrollment->update(['status' => 'cancelled']);
        $before = $this->snapshot();
        $this->assertSame(self::BYTES, $this->bytes($this->prepareDownload($this->requestFor($this->owner))));
        $this->assertSame($before, $this->snapshot());
    }

    public static function staleActors(): array
    {
        return [['admin', 'role'], ['admin', 'activity'], ['owner', 'activity'], ['manager', 'role'], ['manager', 'activity']];
    }

    #[DataProvider('staleActors')]
    public function test_cached_request_actor_cannot_authorize_after_current_permission_is_removed(string $actor, string $change): void
    {
        $this->fixture($actor === 'manager' ? 'organization' : 'personal');
        $request = $this->requestFor($this->$actor);
        if ($change === 'role') {
            $this->$actor->roles()->detach();
        } else {
            User::whereKey($this->$actor->id)->update(['is_active' => false]);
        }
        $before = $this->snapshot();
        try {
            $response = $this->prepareDownload($request);
            $this->bytes($response);
            $this->fail('A cached actor cannot grant a revoked receipt-file permission.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
    }

    public static function staleSelection(): array
    {
        return [['membership'], ['member_kind'], ['suspended']];
    }

    #[DataProvider('staleSelection')]
    public function test_already_selected_organization_is_rechecked_before_opening_its_receipt(string $change): void
    {
        $this->fixture('organization');
        $request = $this->requestFor($this->manager);
        $selected = $this->organization;
        $this->mock(OrganizationController::class)->shouldReceive('selected')->once()->andReturn($selected);
        match ($change) {
            'membership' => $this->organization->members()->detach($this->manager->id),'member_kind' => $this->organization->members()->updateExistingPivot($this->manager->id, ['kind' => 'member']),'suspended' => Organization::whereKey($selected->id)->update(['status' => 'suspended'])
        };
        $before = $this->snapshot();
        try {
            $response = $this->prepareDownload($request);
            $this->bytes($response);
            $this->fail('A selector snapshot cannot grant a revoked organization receipt permission.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
    }

    public function test_foreign_personal_account_and_former_organization_buyer_do_not_gain_access(): void
    {
        $this->fixture();
        try {
            $this->prepareDownload($this->requestFor($this->foreign));
            $this->fail('Foreign account cannot read the file.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->fixture('organization');
        $this->organization->members()->detach($this->manager->id);
        try {
            $this->prepareDownload($this->requestFor($this->manager));
            $this->fail('Invoice buyer identity does not replace current management.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_cached_payment_owner_is_reloaded_before_file_authorization(): void
    {
        $this->fixture();
        $request = $this->requestFor($this->owner);
        Payment::whereKey($this->receipt->payment_id)->update(['user_id' => $this->foreign->id]);
        $before = $this->snapshot();
        try {
            $response = $this->prepareDownload($request);
            $this->bytes($response);
            $this->fail('A prior payment owner cannot authorize the current receipt.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
    }

    public function test_receipt_rebound_to_another_payment_cannot_use_the_old_loaded_parent(): void
    {
        $this->fixture();
        $request = $this->requestFor($this->owner);
        $payment = Payment::factory()->create(['user_id' => $this->foreign->id]);
        PaymentReceipt::whereKey($this->receipt->id)->update(['payment_id' => $payment->id]);
        $before = $this->snapshot();
        try {
            $response = $this->prepareDownload($request);
            $this->bytes($response);
            $this->fail('A stale bound receipt parent cannot authorize its file.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }$this->assertSame($before, $this->snapshot());
    }

    public function test_prepared_file_uses_its_open_handle_without_reopening_a_replaced_path_or_querying_during_the_body(): void
    {
        $this->fixture();
        $response = $this->prepareDownload($this->requestFor($this->owner));
        $disk = Storage::disk('receipts');
        $disk->move('software139.pdf', 'software139-original.pdf');
        $disk->put('software139.pdf', "%PDF-1.4\nOTHER-SOFTWARE-BYTES139\n%%EOF");
        $expected = $this->snapshot();
        $duringBody = false;
        $queries = 0;
        DB::listen(function () use (&$duringBody, &$queries) {
            if ($duringBody) {
                $queries++;
            }
        });
        $duringBody = true;
        try {
            $bytes = $this->bytes($response);
        } finally {
            $duringBody = false;
        }
        $this->assertSame(self::BYTES, $bytes);
        $this->assertSame(0, $queries);
        $this->assertSame($expected, $this->snapshot());
    }

    public function test_already_authorized_open_stream_does_not_promise_recall_after_account_revocation(): void
    {
        $this->fixture();
        $response = $this->prepareDownload($this->requestFor($this->owner));
        User::whereKey($this->owner->id)->update(['is_active' => false]);
        $expected = $this->snapshot();
        $this->assertSame(self::BYTES, $this->bytes($response));
        $this->assertSame($expected, $this->snapshot());
    }

    public function test_current_full_admin_retains_organization_history_without_a_selected_active_organization_or_active_buyer(): void
    {
        $this->fixture('organization', 'rejected');
        Organization::whereKey($this->organization->id)->update(['status' => 'suspended']);
        User::whereKey($this->manager->id)->update(['is_active' => false]);
        $request = $this->requestFor($this->admin);
        $request->session()->forget('organization_id');
        $this->mock(OrganizationController::class)->shouldNotReceive('selected');
        $before = $this->snapshot();
        $this->assertSame(self::BYTES, $this->bytes($this->prepareDownload($request)));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_missing_private_file_is_not_found_without_financial_or_file_writes(): void
    {
        $this->fixture();
        Storage::disk('receipts')->delete('software139.pdf');
        $before = $this->snapshot();
        try {
            $this->prepareDownload($this->requestFor($this->owner));
            $this->fail('A missing private receipt cannot be streamed.');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }
}
