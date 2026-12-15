<?php

namespace App\Services;

use App\Models\Branch;
use App\Support\SystemPolicy;
use Illuminate\Support\Facades\DB;

class DocumentNumberService
{
    public function next(int $branch, string $kind): string
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Number allocation requires a transaction.');
        }
        if (! in_array($kind, ['INV', 'AGR', 'RCT', 'PUR', 'QTN', 'POR', 'SRV', 'WAR', 'CLM', 'TRP', 'CUST', 'GRN', 'PND'], true)) {
            throw new \InvalidArgumentException('Invalid document kind.');
        }
        Branch::whereKey($branch)->lockForUpdate()->firstOrFail();
        $key = ['branch_id' => $branch, 'kind' => $kind, 'year' => now()->year];
        $sequence = DB::table('document_sequences')->where($key)->lockForUpdate()->first();
        $value = ($sequence->value ?? 0) + 1;
        if ($sequence) {
            DB::table('document_sequences')->where('id', $sequence->id)->update(['value' => $value]);
        } else {
            DB::table('document_sequences')->insert($key + ['value' => $value]);
        }

        $settingKey = match ($kind) {
            'INV' => 'invoice_prefix',
            'AGR' => 'agreement_prefix',
            'QTN' => 'quotation_prefix',
            'TRP' => 'trip_prefix',
            'CUST' => 'customer_prefix',
            'GRN' => 'grn_prefix',
            default => null,
        };
        $prefix = $settingKey ? SystemPolicy::prefix($settingKey, $kind) : $kind;

        return sprintf('%s-%d-%d-%08d', $prefix, $branch, now()->year, $value);
    }
}
