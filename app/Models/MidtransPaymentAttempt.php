<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MidtransPaymentAttempt extends Model
{
    protected $fillable = ['order_id', 'mode', 'snap_token', 'closed_at', 'replacement_requested_at'];

    protected $hidden = ['snap_token'];

    protected $casts = [
        'snap_token' => 'encrypted',
        'closed_at' => 'datetime',
        'replacement_requested_at' => 'datetime',
    ];
}
