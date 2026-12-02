<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\EnrollmentRepeatReports;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EnrollmentRepeatReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Tehran'));
        $this->admin = $this->user('admin');
    }

    private function user(string $role = 'student', array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::where('key', $role)->value('id'));

        return $user;
    }

    private function enrollment(User $user, string $date, ?Course $course = null, string $status = 'active'): Enrollment
    {
        $course ??= Course::factory()->create();
        $cohort = Cohort::factory()->create(['course_id' => $course->id]);

        return Enrollment::factory()->create(['user_id' => $user->id, 'cohort_id' => $cohort->id, 'course_id' => $course->id, 'created_at' => $date, 'status' => $status]);
    }

    private function url(array $filters = [], bool $export = false): string
    {
        return '/admin/reports/enrollment-repeat'.($export ? '/export' : '').'?'.http_build_query($filters + ['from' => '2026-03-01', 'to' => '2026-03-03']);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['users', 'role_user', 'enrollments', 'courses', 'cohorts', 'payments', 'installments', 'payment_allocations', 'organization_licenses', 'organization_seats', 'lesson_progress', 'assessment_attempts', 'notifications'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    public function test_zero_state_has_no_fabricated_people_or_percentage(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get($this->url())->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn (Assert $p) => $p->component('EnrollmentRepeatReport')->where('summary.accounts', 0)->where('summary.repeated_accounts', 0)->where('summary.records', 0)->where('summary.repeat_percent', null)->where('records.total', 0)->has('records.data', 0));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_each_account_is_counted_once_and_only_an_earlier_different_course_qualifies(): void
    {
        $returning = $this->user();
        $this->enrollment($returning, '2026-02-10 10:00:00');
        $this->enrollment($returning, '2026-03-01 10:00:00');
        $this->enrollment($returning, '2026-03-02 10:00:00');
        $sameCourse = $this->user();
        $course = Course::factory()->create();
        $this->enrollment($sameCourse, '2026-02-10 10:00:00', $course);
        $this->enrollment($sameCourse, '2026-03-01 10:00:00', $course);
        $within = $this->user();
        $this->enrollment($within, '2026-03-01 12:00:00');
        $this->enrollment($within, '2026-03-03 12:00:00');
        $new = $this->user();
        $this->enrollment($new, '2026-03-01 12:00:00');
        $this->enrollment($new, '2026-03-04 00:00:00');
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('summary.accounts', 4)->where('summary.repeated_accounts', 2)->where('summary.other_accounts', 2)->where('summary.records', 6)->where('summary.repeat_percent', 50)->where('records.total', 4)->has('records.data', 4)->where('records.data', fn ($rows) => collect($rows)->where('is_repeat', true)->pluck('id')->sort()->values()->all() === collect([$returning->id, $within->id])->sort()->values()->all()));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_current_status_filter_applies_to_period_records_and_prior_status_does_not_imply_paid_purchase(): void
    {
        $user = $this->user();
        $this->enrollment($user, '2026-02-01 10:00:00', status: 'cancelled');
        $this->enrollment($user, '2026-03-01 10:00:00', status: 'pending_payment');
        $this->enrollment($user, '2026-03-02 10:00:00', status: 'active');
        $this->actingAs($this->admin)->get($this->url(['status' => 'pending_payment']))->assertInertia(fn (Assert $p) => $p->where('summary.accounts', 1)->where('summary.records', 1)->where('summary.repeated_accounts', 1)->where('summary.repeat_percent', 100));
        $this->get($this->url(['status' => 'expired']))->assertInertia(fn (Assert $p) => $p->where('summary.accounts', 0)->where('summary.repeat_percent', null));
    }

    public function test_tehran_day_boundaries_equal_timestamps_and_future_records_are_handled_explicitly(): void
    {
        $sameTime = $this->user();
        $this->enrollment($sameTime, '2026-03-01 00:00:00');
        $this->enrollment($sameTime, '2026-03-01 00:00:00');
        $last = $this->user();
        $this->enrollment($last, '2026-03-03 23:59:59');
        $this->enrollment($this->user(), '2026-03-04 00:00:00');
        $this->enrollment($this->user(), '2026-02-28 23:59:59');
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('summary.accounts', 2)->where('summary.repeated_accounts', 1)->where('summary.records', 3)->where('records.data.0.first_enrollment_at', '2026-03-03T23:59:59+03:30')->where('records.data.1.last_enrollment_at', '2026-03-01T00:00:00+03:30'));
        $future = $this->user();
        $this->enrollment($future, '2026-03-10 12:00:01');
        $this->enrollment($this->user(), '2026-03-10 12:00:00');
        $this->get($this->url(['from' => '2026-03-10', 'to' => '2026-03-11']))->assertInertia(fn (Assert $p) => $p->where('summary.accounts', 1)->where('summary.records', 1)->where('generated_at', '2026-03-10T12:00:00+03:30'));
    }

    public function test_twenty_rows_stable_paging_and_out_of_range_keep_full_summary_and_whitelisted_filters(): void
    {
        $ids = [];
        for ($i = 0; $i < 43; $i++) {
            $user = $this->user();
            $ids[] = $user->id;
            $this->enrollment($user, '2026-03-02 12:00:00');
        }rsort($ids);
        foreach ([1, 2, 3, 999] as $page) {
            $this->actingAs($this->admin)->get($this->url(['page' => $page, 'per_page' => 999, 'dataset' => 'passwords']))->assertInertia(fn (Assert $p) => $p->where('summary.accounts', 43)->where('records.total', 43)->where('records.per_page', 20)->where('records.current_page', $page)->where('records.data', fn ($rows) => collect($rows)->pluck('id')->all() === array_slice($ids, ($page - 1) * 20, 20))->where('filters', ['from' => '2026-03-01', 'to' => '2026-03-03', 'status' => 'all'])->missing('records.data.0.password')->missing('records.data.0.email'));
        }
        $this->get($this->url(['page' => '٢']))->assertInertia(fn (Assert $p) => $p->where('records.current_page', 2));
        $csv = $this->get($this->url(['page' => 2], true))->assertOk()->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
        $this->assertCount(44, $rows);
        $this->assertSame(array_reverse($ids), array_map(fn ($row) => (int) $row[0], array_slice($rows, 1)));
        $this->assertSame(43, AuditEvent::where('action', 'enrollment_repeat.export_prepared')->sole()->metadata['rows']);
    }

    public function test_invalid_period_status_or_page_is_rejected_without_audit(): void
    {
        $this->actingAs($this->admin);
        foreach ([['from' => '2026-02-30'], ['from' => '2026-03-04'], ['from' => '2020-01-01'], ['status' => 'paid'], ['page' => 0], ['page' => ['2']]] as $f) {
            $this->get($this->url($f))->assertSessionHasErrors();
            $this->get($this->url($f, true))->assertSessionHasErrors();
        }
        $this->assertSame(0, AuditEvent::where('subject_type', 'enrollment_repeat_report')->count());
    }

    public function test_csv_contains_all_accounts_once_escapes_spreadsheet_cells_and_preserves_business_state(): void
    {
        $user = $this->user(attributes: ['name' => '=HYPERLINK("https://invalid.example")']);
        for ($i = 0; $i < 23; $i++) {
            $this->enrollment($user, '2026-03-02 12:00:00');
        }
        $before = $this->snapshot();
        $r = $this->actingAs($this->admin)->get($this->url([], true))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $csv = $r->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = explode("\n", trim(substr($csv, 3)));
        $this->assertCount(2, $lines);
        $row = str_getcsv($lines[1], ',', '"', '');
        $this->assertSame("'".$user->name, $row[1]);
        $this->assertSame('23', $row[3]);
        $this->assertStringNotContainsString($user->email, $csv);
        $this->assertSame($before, $this->snapshot());
        $event = AuditEvent::where('action', 'enrollment_repeat.export_prepared')->sole();
        $this->assertSame(1, $event->metadata['rows']);
        $this->assertSame('enrollment_repeat_v1', $event->metadata['formula']);
        Http::assertNothingSent();
    }

    public function test_all_roles_except_current_full_admin_are_denied_view_and_export(): void
    {
        $this->get($this->url())->assertRedirect('/login');
        foreach (['student', 'coach', 'org_admin'] as $role) {
            $this->actingAs($this->user($role))->get($this->url())->assertForbidden();
            $this->get($this->url([], true))->assertForbidden();
        }
        $this->assertSame(0, AuditEvent::where('subject_type', 'enrollment_repeat_report')->count());
    }

    public static function accountChanges(): array
    {
        return [['activity'], ['role'], ['verified']];
    }

    #[DataProvider('accountChanges')]
    public function test_service_rechecks_stale_admin_before_private_data_or_audit(string $change): void
    {
        match ($change) {
            'activity' => User::whereKey($this->admin->id)->update(['is_active' => false]),'verified' => User::whereKey($this->admin->id)->update(['phone_verified_at' => null]),'role' => $this->admin->roles()->sync(Role::where('key', 'student')->pluck('id'))
        };
        $before = $this->snapshot();
        $service = app(EnrollmentRepeatReports::class);
        $filters = $service->filters(['from' => '2026-03-01', 'to' => '2026-03-03']);
        foreach (['view', 'prepare'] as $operation) {
            try {
                $operation === 'view' ? $service->view($this->admin, $filters, 1, url('/admin/reports/enrollment-repeat')) : $service->prepare($this->admin, $filters);
                $this->fail('Fresh full admin authority required.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, AuditEvent::where('subject_type', 'enrollment_repeat_report')->count());
    }
}
