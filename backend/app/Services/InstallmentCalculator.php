<?php

namespace App\Services;

use App\Support\Decimal;
use App\Support\SystemPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class InstallmentCalculator
{
    public function calculate(int $principal, array $terms, string $firstDue): array
    {
        $count = (int) $terms['installments'];
        if ($principal < $count || $count < 1 || $count > 360) {
            throw ValidationException::withMessages(['installments' => 'Principal must cover at least one cent per installment; maximum term is 360.']);
        }
        $rate = Decimal::scaled((string) $terms['period_interest_rate'], 4);
        $decimalPlaces = min(2, max(0, SystemPolicy::int('decimal_places', 2)));
        $remaining = $principal;
        $interestTotal = 0;
        $lines = [];
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $firstDue);
        $allocatedPrincipal = 0;
        for ($i = 1; $i <= $count; $i++) {
            if ($decimalPlaces === 0 && $count > 1) {
                if ($i < $count) {
                    $step = (int) (round(intdiv($principal, $count) / 100) * 100);
                    $amount = min($step, max(0, $principal - $allocatedPrincipal));
                } else {
                    $amount = $principal - $allocatedPrincipal;
                }
            } else {
                $amount = intdiv($principal, $count) + ($i <= $principal % $count ? 1 : 0);
            }
            $allocatedPrincipal += $amount;
            $basis = $terms['interest_method'] === 'flat' ? $principal : $remaining;
            $interest = $terms['interest_method'] === 'zero' ? 0 : intdiv($basis * $rate + 500000, 1000000);
            if ($decimalPlaces === 0 && $interest > 0) {
                $interest = (int) (round($interest / 100) * 100);
            }
            $due = match ($terms['frequency']) {
                'daily' => $date->addDays($i - 1), 'weekly' => $date->addWeeks($i - 1), 'fortnightly' => $date->addWeeks(2 * ($i - 1)), 'monthly' => $date->addMonthsNoOverflow($i - 1)
            };
            $lines[] = ['number' => $i, 'due_date' => $due->toDateString(), 'principal' => Decimal::format($amount), 'interest' => Decimal::format($interest)];
            $interestTotal += $interest;
            $remaining -= $amount;
        }

        return ['principal' => Decimal::format($principal), 'interest' => Decimal::format($interestTotal), 'total' => Decimal::format($principal + $interestTotal), 'schedule' => $lines,
            'allocation_priority' => 'oldest_due_interest_then_principal', 'rounding' => 'LKR cents, half up; principal remainder in earliest installments'];
    }
}
