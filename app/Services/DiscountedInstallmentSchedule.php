<?php

namespace App\Services;

use App\Models\Cohort;
use App\Models\Enrollment;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DiscountedInstallmentSchedule
{
    public const POLICY = 'direct_full_or_proportional_installments_toman_minimum_one_v1';

    private function fail(): never
    {
        throw ValidationException::withMessages(['discount_code' => 'برای این تخفیف، برنامه معتبر اقساط با جمع دقیق و حداقل یک تومان برای هر قسط لازم است.']);
    }

    public function forQuote(Cohort $cohort, int $base, int $net, string $plan): array
    {
        if ($plan === 'full') {
            return $this->calculate([['sequence' => 1, 'base_amount' => $base, 'due_date' => now()->toDateString()]], $base, $net, $plan);
        }
        if (! $cohort->installment_enabled) {
            $this->fail();
        }
        $lines = $cohort->installmentPlan()->orderBy('sequence')->get()->map(fn ($part) => ['sequence' => (int) $part->sequence, 'base_amount' => $part->amount, 'due_date' => (int) $part->sequence === 1 ? now()->toDateString() : $part->due_date?->toDateString()])->all();

        return $this->calculate($lines, $base, $net, $plan);
    }

    /** Historical validation uses frozen dates and weights; it never consults today's plan or date. */
    public function calculate(array $lines, int $base, int $net, string $plan): array
    {
        if (! array_is_list($lines) || ! in_array($plan, ['full', 'installments'], true) || $base <= 0 || $net <= 0 || $net >= $base || ($plan === 'full' ? count($lines) !== 1 : (count($lines) < 2 || count($lines) > 12))) {
            $this->fail();
        }
        $previousDate = null;
        foreach ($lines as $index => $line) {
            if (! is_array($line) || array_keys($line) !== ['sequence', 'base_amount', 'due_date'] || $line['sequence'] !== $index + 1 || ! is_int($line['base_amount']) || $line['base_amount'] < 1 || ! is_string($line['due_date']) || Validator::make(['date' => $line['due_date']], ['date' => 'required|date_format:Y-m-d'])->fails() || ($previousDate !== null && $line['due_date'] < $previousDate)) {
                $this->fail();
            }
            $previousDate = $line['due_date'];
        }
        if (array_sum(array_column($lines, 'base_amount')) !== $base) {
            $this->fail();
        }
        if ($plan === 'full') {
            return [['sequence' => 1, 'base_amount' => $base, 'amount' => $net, 'due_date' => $lines[0]['due_date']]];
        }
        if ($base % 10 !== 0 || $net % 10 !== 0 || $net < count($lines) * 10 || array_filter($lines, fn ($line) => $line['base_amount'] < 10 || $line['base_amount'] % 10 !== 0)) {
            $this->fail();
        }
        $total = intdiv($base, 10);
        $remaining = intdiv($net, 10);
        $amounts = [];
        $fractions = [];
        foreach ($lines as $index => $line) {
            $product = $remaining * intdiv($line['base_amount'], 10);
            $amounts[$index] = max(1, intdiv($product, $total));
            $fractions[$index] = $product % $total;
        }
        $difference = $remaining - array_sum($amounts);
        $indices = array_keys($lines);
        if ($difference > 0) {
            usort($indices, fn ($a, $b) => ($fractions[$b] <=> $fractions[$a]) ?: ($a <=> $b));
            foreach ($indices as $index) {
                if ($difference === 0) {
                    break;
                }
                $amounts[$index]++;
                $difference--;
            }
        } elseif ($difference < 0) {
            usort($indices, fn ($a, $b) => ($amounts[$b] <=> $amounts[$a]) ?: ($a <=> $b));
            foreach ($indices as $index) {
                $reduction = min($amounts[$index] - 1, -$difference);
                $amounts[$index] -= $reduction;
                $difference += $reduction;
            }
        }
        if ($difference !== 0 || array_sum($amounts) * 10 !== $net) {
            $this->fail();
        }

        return array_map(fn ($line, $index) => ['sequence' => $line['sequence'], 'base_amount' => $line['base_amount'], 'amount' => $amounts[$index] * 10, 'due_date' => $line['due_date']], $lines, array_keys($lines));
    }

    public function validateFrozen(array $schedule, int $base, int $net, string $plan): array
    {
        if (! array_is_list($schedule) || array_filter($schedule, fn ($line) => ! is_array($line) || array_keys($line) !== ['sequence', 'base_amount', 'amount', 'due_date'])) {
            $this->fail();
        }
        $weights = array_map(fn ($line) => ['sequence' => $line['sequence'], 'base_amount' => $line['base_amount'], 'due_date' => $line['due_date']], $schedule);
        $expected = $this->calculate($weights, $base, $net, $plan);
        if ($schedule !== $expected) {
            $this->fail();
        }

        return $expected;
    }

    public function matchesInvoices(Enrollment $enrollment, array $schedule): bool
    {
        $actual = $enrollment->installments()->where('billing_version', $enrollment->billing_version)->whereNull('voided_at')->orderBy('sequence')->get()->map(fn ($invoice) => ['sequence' => (int) $invoice->sequence, 'amount' => $invoice->amount, 'due_date' => $invoice->due_date->toDateString()])->all();
        $expected = array_map(fn ($line) => ['sequence' => $line['sequence'], 'amount' => $line['amount'], 'due_date' => $line['due_date']], $schedule);

        return $actual === $expected;
    }
}
