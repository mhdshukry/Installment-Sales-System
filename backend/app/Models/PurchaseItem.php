<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PurchaseItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $appends = ['received_quantity'];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_cost' => 'decimal:2',
        'line_total' => 'decimal:2',
        'tracking' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function receiptItems()
    {
        return $this->hasMany(PurchaseReceiptItem::class, 'purchase_item_id');
    }

    public function getReceivedQuantityAttribute(): string
    {
        $sum = $this->relationLoaded('receiptItems')
            ? (float) $this->receiptItems->sum('quantity_received')
            : (float) DB::table('purchase_receipt_items')
                ->where('purchase_item_id', $this->id)
                ->sum('quantity_received');

        if ($sum <= 0) {
            $status = $this->relationLoaded('purchase')
                ? $this->purchase?->status
                : DB::table('purchases')->where('id', $this->purchase_id)->value('status');
            if ($status === 'received') {
                return number_format((float) $this->quantity, 3, '.', '');
            }
        }

        return number_format($sum, 3, '.', '');
    }
}
