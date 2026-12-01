<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffWalletRequest extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['amount' => 'decimal:2'];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}
