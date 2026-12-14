<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemPolicy
{
    public static function all(): array
    {
        if (! Schema::hasTable('system_settings')) {
            return [];
        }

        return DB::table('system_settings')
            ->pluck('value', 'key')
            ->all();
    }

    public static function has(string $key): bool
    {
        if (! Schema::hasTable('system_settings')) {
            return false;
        }

        return DB::table('system_settings')->where('key', $key)->exists();
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $all = self::all();

        return array_key_exists($key, $all) ? (string) $all[$key] : $default;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);

        return $value !== null && $value !== '' ? (int) $value : $default;
    }

    public static function float(string $key, float $default): float
    {
        $value = self::get($key);

        return $value !== null && $value !== '' ? (float) $value : $default;
    }

    public static function bool(string $key, bool $default): bool
    {
        $value = self::get($key);
        if ($value === null || $value === '') {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function prefix(string $key, string $default): string
    {
        $raw = trim((string) (self::get($key) ?? ''));
        if ($raw === '') {
            return $default;
        }

        $normalized = rtrim(strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', $raw) ?: ''), '-');

        return $normalized !== '' ? $normalized : $default;
    }

    public static function fiscalYearStartDate(?string $refDate = null): string
    {
        $mmdd = (string) (self::get('fiscal_year_start') ?? '01-01');
        if (! preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/', $mmdd, $m)) {
            $m = [null, '01', '01'];
        }

        $ref = $refDate ? CarbonImmutable::parse($refDate) : CarbonImmutable::today();
        $candidate = CarbonImmutable::createFromDate($ref->year, (int) $m[1], (int) $m[2]);

        return $candidate->gt($ref)
            ? $candidate->subYear()->toDateString()
            : $candidate->toDateString();
    }

    public static function businessDaysBetween(string $startDate, string $endDate): int
    {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = CarbonImmutable::parse($endDate)->startOfDay();
        if ($end->lte($start)) {
            return 0;
        }

        $days = 0;
        $cursor = $start->addDay();
        while ($cursor->lte($end)) {
            if (! $cursor->isWeekend()) {
                $days++;
            }
            $cursor = $cursor->addDay();
        }

        return $days;
    }

    public static function effectiveGraceElapsed(string $dueDate, ?string $asOfDate = null): array
    {
        $asOf = $asOfDate ? CarbonImmutable::parse($asOfDate)->toDateString() : now()->toDateString();
        $due = CarbonImmutable::parse($dueDate)->toDateString();
        $calendarDays = max(0, (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($asOf), false));
        $graceDays = max(0, self::int('grace_period_days', 7));
        $graceBase = self::get('grace_period_base', 'calendar') === 'business' ? 'business' : 'calendar';
        $elapsed = $graceBase === 'business'
            ? self::businessDaysBetween($due, $asOf)
            : $calendarDays;

        return [
            'days_overdue' => $calendarDays,
            'grace_days' => $graceDays,
            'grace_base' => $graceBase,
            'elapsed' => $elapsed,
            'chargeable_days' => max(0, $elapsed - $graceDays),
        ];
    }

    public static function computeLatePenalty(float $overdueAmount, string $dueDate, ?string $asOfDate = null): float
    {
        if ($overdueAmount <= 0) {
            return 0.0;
        }

        $grace = self::effectiveGraceElapsed($dueDate, $asOfDate);
        if ($grace['chargeable_days'] <= 0) {
            return 0.0;
        }

        $mode = self::get('penalty_mode', 'percentage');
        if (! in_array($mode, ['percentage', 'fixed', 'daily'], true)) {
            $mode = 'percentage';
        }

        $ratePct = max(0.0, self::float('penalty_percent', 2.5));
        $fixedAmount = max(0.0, self::float('penalty_fixed_amount', 500.0));
        $capPct = max(0.0, self::float('penalty_max_cap_percent', 25.0));
        $compound = self::bool('compound_penalty_interest', false);

        if ($mode === 'fixed') {
            $raw = $fixedAmount;
        } elseif ($mode === 'daily') {
            $days = $grace['chargeable_days'];
            $raw = $compound
                ? $overdueAmount * (pow(1 + ($ratePct / 100), $days) - 1)
                : $overdueAmount * ($ratePct / 100) * $days;
        } else {
            $periods = $compound ? max(1, (int) ceil($grace['chargeable_days'] / 30)) : 1;
            $raw = $compound
                ? $overdueAmount * (pow(1 + ($ratePct / 100), $periods) - 1)
                : $overdueAmount * ($ratePct / 100);
        }

        if ($capPct > 0) {
            $raw = min($raw, $overdueAmount * ($capPct / 100));
        }

        $decimals = min(4, max(0, self::int('decimal_places', 2)));

        return round(max(0.0, $raw), $decimals);
    }

    public static function equivalentMonths(int $installments, string $frequency): float
    {
        return match ($frequency) {
            'daily' => $installments / 30.0,
            'weekly' => ($installments * 12.0) / 52.0,
            'fortnightly' => $installments / 2.0,
            default => (float) $installments,
        };
    }
}
