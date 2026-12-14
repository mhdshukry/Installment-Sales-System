<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Supplier extends Model
{
    protected $fillable = [
        'branch_id',
        'code',
        'name',
        'contact_person',
        'phone',
        'email',
        'address',
        'tax_number',
        'payment_terms',
        'notes',
        'active',
    ];

    protected $casts = ['active' => 'boolean'];

    protected $appends = ['outstanding_balance', 'total_purchased', 'total_paid'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function purchases()
    {
        return $this->hasMany(Purchase::class);
    }

    public function products()
    {
        return $this->belongsToMany(Product::class, 'product_supplier')
            ->withPivot(['supplier_sku', 'agreed_unit_cost', 'last_unit_cost', 'lead_time_days', 'is_preferred'])
            ->withTimestamps();
    }

    public function getTotalPurchasedAttribute(): float
    {
        $purchases = Purchase::where('supplier_id', $this->id)
            ->whereIn('status', ['received', 'partial', 'short_closed'])
            ->get();

        $sum = $purchases->sum(fn (Purchase $p) => (float) $p->payableTotal());

        return round($sum, 2);
    }

    public function getTotalPaidAttribute(): float
    {
        return (float) (DB::table('supplier_payments')
            ->join('purchases', 'purchases.id', '=', 'supplier_payments.purchase_id')
            ->where('purchases.supplier_id', $this->id)
            ->where('supplier_payments.status', 'approved')
            ->sum('supplier_payments.amount') ?? 0);
    }

    public function getOutstandingBalanceAttribute(): float
    {
        return round($this->total_purchased - $this->total_paid, 2);
    }
}
