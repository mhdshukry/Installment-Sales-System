<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentSchedule extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['principal' => 'decimal:2', 'interest' => 'decimal:2', 'due_date' => 'date:Y-m-d'];
}
