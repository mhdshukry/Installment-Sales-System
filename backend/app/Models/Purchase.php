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

    public function payableTotal(): string
    {
        if ($this->status === 'received') {
            return bcadd((string) $this->total, '0', 2);
        }

        if ($this->status === 'partial') {
            $receivedSum = (string) ($this->receipts()->sum('total_received_value') ?? 0);
            $capped = bccomp($receivedSum, (string) $this->total, 2) === 1
                ? (string) $this->total
                : $receivedSum;

            return bcadd($capped, '0', 2);
        }

        return '0.00';
    }
}
