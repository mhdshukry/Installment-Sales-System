<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Purchase extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['total' => 'decimal:2', 'is_draft' => 'boolean', 'revision' => 'integer'];

    public function supplier() { return $this->belongsTo(Supplier::class); }

    public function warehouse() { return $this->belongsTo(Warehouse::class); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    public function approver() { return $this->belongsTo(User::class, 'approved_by'); }

    public function items()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function receipts()
    {
        return $this->hasMany(PurchaseReceipt::class)->orderByDesc('id');
    }

    public function returns()
    {
        return $this->hasMany(PurchaseReturn::class)->orderByDesc('id');
    }

    public function payableTotal(): string
    {
        if (! in_array($this->status, ['received', 'partial', 'short_closed'], true)) {
            return '0.00';
        }

        if ($this->status === 'received') {
            $gross = bcadd((string) $this->total, '0', 2);
        } else {
            $receivedItems = (string) ($this->receipts()->sum('total_received_value') ?? 0);
            if (bccomp($receivedItems, '0', 2) <= 0) {
                return '0.00';
            }

            $itemsSubtotal = (string) ($this->items()->sum('line_total') ?? 0);
            $shipping = (string) ($this->shipping_fee ?? '0.00');
            $vatRate = (string) ($this->vat_rate ?? '0.00');

            $propShipping = (bccomp($itemsSubtotal, '0', 2) > 0 && bccomp($shipping, '0', 2) > 0)
                ? bcmul($shipping, bcdiv($receivedItems, $itemsSubtotal, 8), 2)
                : '0.00';
            if (bccomp($propShipping, $shipping, 2) === 1) {
                $propShipping = bcadd($shipping, '0', 2);
            }

            $taxable = bcadd($receivedItems, $propShipping, 2);
            $propTax = bccomp($vatRate, '0', 2) > 0
                ? bcdiv(bcmul($taxable, $vatRate, 4), '100', 2)
                : '0.00';

            $computed = bcadd($taxable, $propTax, 2);
            $gross = bccomp($computed, (string) $this->total, 2) === 1
                ? bcadd((string) $this->total, '0', 2)
                : $computed;
        }

        $returnedTotal = (string) ($this->returns()->where('status', 'approved')->sum('total_return_value') ?? 0);
        $net = bcsub($gross, $returnedTotal, 2);

        return bccomp($net, '0', 2) < 0 ? '0.00' : bcadd($net, '0', 2);
    }
}
