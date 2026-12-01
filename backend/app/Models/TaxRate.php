<?php
namespace App\Models;
class TaxRate extends \Illuminate\Database\Eloquent\Model {protected $guarded=['id'];protected $casts=['rate'=>'decimal:4','inclusive'=>'boolean'];}
