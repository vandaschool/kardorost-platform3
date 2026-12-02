<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class EnrollmentRepeatReports
{
    public function filters(array $input): array
    {
        $dates = app(OperationalReports::class)->filters(array_intersect_key($input, array_flip(['from', 'to'])) + ['dataset' => 'enrollments']);
        $data = Validator::make($input, ['status' => 'nullable|in:all,active,pending_payment,cancelled,expired'])->validate();

        return ['from' => $dates['from'], 'to' => $dates['to'], 'status' => $data['status'] ?? 'all'];
    }

    private function administrator(User $actor): User
    {
        $current = User::whereKey($actor->id)->sharedLock()->first();
        abort_unless($current?->is_active && $current->phone_verified_at && $current->hasRole('admin'), 403);

        return $current;
    }

    private function accounts(array $filters, CarbonImmutable $generated): Builder
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], 'Asia/Tehran')->timezone(config('app.timezone'));
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], 'Asia/Tehran')->addDay()->timezone(config('app.timezone'));
        $current = DB::table('enrollments as current')->where('current.created_at', '>=', $start)->where('current.created_at', '<', $end)->where('current.created_at', '<=', $generated->timezone(config('app.timezone')));
        if ($filters['status'] !== 'all') {
            $current->where('current.status', $filters['status']);
        }
        $group = (clone $current)->select('current.user_id')->selectRaw('COUNT(*) as records_count, COUNT(DISTINCT current.course_id) as courses_count, MIN(current.created_at) as first_enrollment_at, MAX(current.created_at) as last_enrollment_at')->groupBy('current.user_id');
        $repeated = (clone $current)->whereExists(function (Builder $prior): void {
            $prior->selectRaw('1')->from('enrollments as prior')->whereColumn('prior.user_id', 'current.user_id')->whereColumn('prior.course_id', '!=', 'current.course_id')->where(function (Builder $order): void {
                $order->whereColumn('prior.created_at', '<', 'current.created_at')->orWhere(fn (Builder $tie) => $tie->whereColumn('prior.created_at', 'current.created_at')->whereColumn('prior.id', '<', 'current.id'));
            });
        })->select('current.user_id')->distinct();

        return DB::table('users')->joinSub($group, 'recent', fn ($join) => $join->on('users.id', '=', 'recent.user_id'))->leftJoinSub($repeated, 'repeated', fn ($join) => $join->on('users.id', '=', 'repeated.user_id'))->select('users.id', 'users.name', 'users.phone', 'recent.records_count', 'recent.courses_count', 'recent.first_enrollment_at', 'recent.last_enrollment_at')->selectRaw('CASE WHEN repeated.user_id IS NULL THEN 0 ELSE 1 END as is_repeat');
    }

    private function row(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'phone' => $row->phone, 'records_count' => (int) $row->records_count, 'courses_count' => (int) $row->courses_count, 'first_enrollment_at' => CarbonImmutable::parse($row->first_enrollment_at, config('app.timezone'))->timezone('Asia/Tehran')->toIso8601String(), 'last_enrollment_at' => CarbonImmutable::parse($row->last_enrollment_at, config('app.timezone'))->timezone('Asia/Tehran')->toIso8601String(), 'is_repeat' => (bool) $row->is_repeat];
    }

    public function view(User $actor, array $filters, int $page, string $path): array
    {
        return DB::transaction(function () use ($actor, $filters, $page, $path): array {
            $actor = $this->administrator($actor);
            $generated = CarbonImmutable::now('Asia/Tehran');
            $query = DB::query()->fromSub($this->accounts($filters, $generated), 'accounts')->select('accounts.*')->selectRaw('COUNT(*) OVER () as total_accounts, SUM(is_repeat) OVER () as repeated_accounts, SUM(records_count) OVER () as total_records')->orderByDesc('last_enrollment_at')->orderByDesc('id');
            $rows = (clone $query)->offset(($page - 1) * 20)->limit(20)->get();
            $totals = $rows->first() ?? (clone $query)->first();
            $total = (int) ($totals?->total_accounts ?? 0);
            $repeated = (int) ($totals?->repeated_accounts ?? 0);
            $summary = ['accounts' => $total, 'repeated_accounts' => $repeated, 'other_accounts' => $total - $repeated, 'records' => (int) ($totals?->total_records ?? 0), 'repeat_percent' => $total ? round($repeated * 100 / $total, 2) : null];
            $records = new LengthAwarePaginator($rows->map(fn ($row) => $this->row($row)), $total, 20, $page, ['path' => $path]);
            $records->appends($filters);
            AuditEvent::create(['actor_id' => $actor->id, 'action' => 'enrollment_repeat.viewed', 'subject_type' => 'enrollment_repeat_report', 'metadata' => [...$filters, 'formula' => 'enrollment_repeat_v1', 'accounts' => $total]]);

            return ['summary' => $summary, 'records' => $records, 'generated_at' => $generated->toIso8601String()];
        }, 3);
    }

    private function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[=+@\-\t\r\n]/u', ltrim($value)) ? "'".$value : $value;
    }

    /** @return array{stream:resource,filename:string} */
    public function prepare(User $actor, array $filters): array
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new \RuntimeException('Could not prepare the enrollment report.');
        }
        try {
            DB::transaction(function () use ($actor, $filters, $stream): void {
                rewind($stream);
                if (! ftruncate($stream, 0)) {
                    throw new \RuntimeException('Could not prepare the enrollment report.');
                }
                $actor = $this->administrator($actor);
                $generated = CarbonImmutable::now('Asia/Tehran');
                if (fwrite($stream, "\xEF\xBB\xBF") !== 3) {
                    throw new \RuntimeException('Could not prepare the enrollment report.');
                }
                $this->csv($stream, ['شناسه حساب', 'نام', 'موبایل', 'رکوردهای بازه', 'دوره‌های متمایز بازه', 'اولین رکورد بازه به وقت تهران', 'آخرین رکورد بازه به وقت تهران', 'رکورد قبلی دوره دیگر', 'زمان تهیه به وقت تهران']);
                $count = 0;
                foreach ($this->accounts($filters, $generated)->orderBy('users.id')->cursor() as $account) {
                    $row = $this->row($account);
                    $this->csv($stream, [$row['id'], $row['name'], $row['phone'], $row['records_count'], $row['courses_count'], $row['first_enrollment_at'], $row['last_enrollment_at'], $row['is_repeat'] ? 'بله' : 'خیر', $generated->toIso8601String()]);
                    $count++;
                }
                AuditEvent::create(['actor_id' => $actor->id, 'action' => 'enrollment_repeat.export_prepared', 'subject_type' => 'enrollment_repeat_report', 'metadata' => [...$filters, 'formula' => 'enrollment_repeat_v1', 'rows' => $count]]);
            }, 3);
            rewind($stream);

            return ['stream' => $stream, 'filename' => 'kardorost-enrollment-repeat-'.$filters['from'].'-'.$filters['to'].'.csv'];
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    /** @param resource $stream */
    private function csv($stream, array $values): void
    {
        if (fputcsv($stream, array_map(fn ($value) => $this->cell($value), $values), ',', '"', '') === false) {
            throw new \RuntimeException('Could not prepare the enrollment report.');
        }
    }
}
