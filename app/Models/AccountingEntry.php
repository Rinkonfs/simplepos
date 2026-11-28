<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingEntry extends Model
{
    protected $fillable = [
        'entry_date', 'category', 'account_name', 'amount', 'payment_method', 'description', 'user_id',
    ];
}