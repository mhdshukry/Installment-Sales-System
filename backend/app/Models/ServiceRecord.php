<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceRecord extends Model
{
    protected $fillable = [
        'branch_id',
        'service_job_number',
        'warranty_claim_number',
        'warranty_number',
        'customer_id',
        'customer_name',
        'customer_phone',
        'customer_nic',
        'customer_address',
        'product_id',
        'product_name',
        'brand_name',
        'sku',
        'serial_number',
        'branch_name',
        'service_type',
        'service_location',
        'workshop_bay',
        'technician',
        'technician_phone',
        'service_date',
        'completed_date',
        'customer_reported_issue',
        'diagnostic_findings',
        'action_taken',
        'resolution',
        'parts_replaced',
        'labor_cost',
        'parts_total_cost',
        'discount_amount',
        'net_total_cost',
        'billing_type',
        'payment_status',
        'status',
        'warranty_extended_months',
    ];

    protected $casts = [
        'parts_replaced' => 'array',
        'labor_cost' => 'decimal:2',
        'parts_total_cost' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'net_total_cost' => 'decimal:2',
        'service_date' => 'date:Y-m-d',
        'completed_date' => 'date:Y-m-d',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}

