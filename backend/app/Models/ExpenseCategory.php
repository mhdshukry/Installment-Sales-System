<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseCategory extends Model
{
    protected $table = 'expense_categories';

    protected $fillable = [
        'name',
        'code',
        'gl_code',
        'monthly_budget_cap',
        'description',
        'active',
    ];

    protected $casts = [
        'monthly_budget_cap' => 'decimal:2',
        'active' => 'boolean',
    ];

    public function expenses()
    {
        return $this->hasMany(Expense::class, 'expense_category_id');
    }
}
