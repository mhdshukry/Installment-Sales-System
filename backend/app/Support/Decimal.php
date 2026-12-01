<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class Decimal
{
    public static function scaled(string|int $value, int $scale = 2): int
    {
        $value = (string) $value;
        if (! preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D', $value)) {
            throw ValidationException::withMessages(['amount' => 'Use a positive decimal with at most '.$scale.' decimal places.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');

        return (int) $whole * (10 ** $scale) + (int) str_pad($fraction, $scale, '0');
    }

    public static function format(int $value, int $scale = 2): string
    {
        $sign = $value < 0 ? '-' : '';
        $value = abs($value);
        $factor = 10 ** $scale;

        return $sign.intdiv($value, $factor).'.'.str_pad((string) ($value % $factor), $scale, '0', STR_PAD_LEFT);
    }
}
