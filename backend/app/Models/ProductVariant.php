<?php
namespace App\Models;
class ProductVariant extends \Illuminate\Database\Eloquent\Model {protected $guarded=['id'];protected $casts=['attributes'=>'array'];public function product(){return $this->belongsTo(Product::class);}}
