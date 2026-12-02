<?php

namespace Tests\Feature;

use App\Http\Controllers\OperationalReportController;
use App\Models\AuditEvent;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Services\OperationalReports;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OperationalReportCurrentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Tehran'));
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('key', 'admin')->value('id'));
    }

    private function url(bool $export = false): string
    {
        return '/admin/reports'.($export ? '/export' : '').'?from=2026-03-01&to=2026-03-03&dataset=captures';
    }

    private function captured(string $reference = 'SOFTWARE-ONLY-120'): Payment
    {
        return Payment::factory()->create(['status' => 'paid', 'captured_at' => '2026-03-02 12:00:00', 'paid_at' => '2026-03-02 12:00:00', 'amount' => 1234000, 'reference' => $reference]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'courses', 'cohorts', 'enrollments', 'payments', 'installments', 'payment_allocations', 'refunds', 'refund_events', 'organization_invoices', 'organization_payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'audit_events', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    private function response(string $operation): Response
    {
        $request = Request::create($this->url($operation === 'export'), 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);
        app('url')->setRequest($request);
        $request->setUserResolver(fn () => $this->admin);
        $controller = app(OperationalReportController::class);
        $reports = app(OperationalReports::class);

        return $operation === 'export'
            ? $controller->export($request, $reports)
            : $controller->index($request, $reports)->toResponse($request);
    }

    public static function authorityChanges(): array
    {
        return [['view', 'activity'], ['view', 'role'], ['view', 'verified'], ['export', 'activity'], ['export', 'role'], ['export', 'verified']];
    }

    #[DataProvider('authorityChanges')]
    public function test_stale_request_requires_current_active_verified_full_admin_before_report_or_audit(string $operation, string $change): void
    {
        $this->captured();
        $this->admin->load('roles');
        match ($change) {
            'activity' => User::whereKey($this->admin->id)->update(['is_active' => false]),
            'verified' => User::whereKey($this->admin->id)->update(['phone_verified_at' => null]),
            'role' => $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id')),
        };
        $before = $this->snapshot();
        try {
            $this->response($operation);
            $this->fail('Current full administrator authority is required.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function operations(): array
    {
        return [['view'], ['export']];
    }

    #[DataProvider('operations')]
    public function test_failed_report_construction_does_not_leave_a_successful_view_or_export_audit(string $operation): void
    {
        $this->captured();
        $this->partialMock(OperationalReports::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('Software-only report construction failure120'));
        });
        $before = $this->snapshot();
        try {
            $response = $this->response($operation);
            if ($operation === 'export') {
                ob_start();
                try {
                    $response->sendContent();
                } finally {
                    ob_end_clean();
                }
            }
            $this->fail('Expected report construction failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Software-only report construction failure120', $error->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_prepared_csv_reads_no_database_or_private_records_during_network_streaming(): void
    {
        $this->captured();
        $response = $this->actingAs($this->admin)->get($this->url(true))->assertOk();
        $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'));
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $csv = $response->streamedContent();
        $this->assertSame([], $queries, 'The authorized prepared file must be the only source during delivery.');
        $this->assertStringContainsString('SOFTWARE-ONLY-120', $csv);
        $this->assertSame(1, AuditEvent::where('action', 'operational_report.exported')->count());
    }

    public function test_export_watermark_excludes_new_higher_ids_created_while_the_file_is_prepared(): void
    {
        $original = $this->captured('ORIGINAL-120');
        $created = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$created): void {
            if ($created || ! str_contains($sql, 'from "payments"') || ! str_contains($sql, 'order by') || ! str_contains($sql, 'limit 200')) {
                return;
            }
            $created = true;
            $this->captured('LATER-120');
        });
        $csv = $this->actingAs($this->admin)->get($this->url(true))->assertOk()->streamedContent();
        $this->assertTrue($created);
        $this->assertSame(2, Payment::whereNotNull('captured_at')->count());
        $this->assertStringContainsString('ORIGINAL-120', $csv);
        $this->assertStringNotContainsString('LATER-120', $csv);
        $this->assertSame(1234000, $original->fresh()->amount);
    }

    public function test_more_than_one_csv_batch_is_fully_prepared_in_stable_id_order(): void
    {
        $original = $this->captured('BATCH-120-0');
        $ids = [$original->id];
        for ($index = 1; $index <= 204; $index++) {
            $ids[] = Payment::factory()->create(['installment_id' => $original->installment_id, 'user_id' => $original->user_id, 'enrollment_id' => $original->enrollment_id, 'status' => 'paid', 'captured_at' => '2026-03-02 12:00:00', 'amount' => 1, 'reference' => 'BATCH-120-'.$index])->id;
        }
        $before = $this->snapshot();
        unset($before['audit_events']);
        $csv = $this->actingAs($this->admin)->get($this->url(true))->assertOk()->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
        $this->assertCount(206, $rows);
        $this->assertSame($ids, array_map(fn ($row) => (int) $row[0], array_slice($rows, 1)));
        $after = $this->snapshot();
        unset($after['audit_events']);
        $this->assertSame($before, $after);
        $this->assertSame(1, AuditEvent::where('action', 'operational_report.exported')->count());
        Http::assertNothingSent();
    }
}
