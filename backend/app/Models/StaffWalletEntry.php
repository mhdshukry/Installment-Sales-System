<?php

namespace App\Models;

class StaffWalletEntry extends AppendOnlyRecord
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = ['credit' => 'decimal:2', 'debit' => 'decimal:2'];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}
