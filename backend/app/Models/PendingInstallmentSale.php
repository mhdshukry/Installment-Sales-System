<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PendingInstallmentSale extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'first_due_date' => 'date:Y-m-d',
        'deposit_amount' => 'decimal:2',
        'order_discount' => 'decimal:2',
        'tax_rate' => 'decimal:4',
        'subtotal' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'financed_amount' => 'decimal:2',
        'interest_amount' => 'decimal:2',
        'installment_amount' => 'decimal:2',
        'payload' => 'array',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function inventoryLocation()
    {
        return $this->belongsTo(InventoryLocation::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function schemeVersion()
    {
        return $this->belongsTo(InstallmentSchemeVersion::class, 'installment_scheme_version_id');
    }
}
