<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $canViewCost = $user && ($user->hasRole('Super Administrator') || $user->hasPermissionTo('products.view_cost'));

        return [
            'id' => $this->id,
            'name' => $this->name,
            'sku' => $this->sku,
            'barcode' => $this->barcode,
            'category_id' => $this->category_id,
            'category_name' => $this->whenLoaded('category', fn() => $this->category?->name),
            'brand_id' => $this->brand_id,
            'brand_name' => $this->whenLoaded('brand', fn() => $this->brand?->name),
            'unit' => $this->unit,
            'cost_price' => $canViewCost ? $this->cost_price : null,
            'wholesale_price' => $canViewCost ? $this->wholesale_price : null,
            'cash_price' => $this->cash_price,
            'installment_price' => $this->installment_price,
            'reorder_level' => $this->reorder_level,
            'serial_tracked' => $this->serial_tracked,
            'batch_tracked' => $this->batch_tracked,
            'active' => $this->active,
            'description' => $this->description,
            'stock' => $this->whenLoaded('stockBalances', fn() => $this->stockBalances->sum('quantity')),
        ];
    }
}