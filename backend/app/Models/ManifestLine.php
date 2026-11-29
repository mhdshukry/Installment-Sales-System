<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ManifestLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'decimal:3','tracking'=>'array'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
