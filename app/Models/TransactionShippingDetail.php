<?php

namespace App\Models;

use App\Enums\CourierCode;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionShippingDetail extends Model
{
    use HasFactory;

    protected $fillable = [
        'transaction_id',
        'warehouse_id',
        'courier_code',
        'courier_name',
        'price',
        'weight',
        'estimation',
        'receipt_code',
        'status',
        'ready_at',
        'dispatched_at',
        'fulfilled_at',
    ];

    protected $attributes = ['status' => 'packed'];

    protected $casts = [
        'ready_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'fulfilled_at' => 'datetime',
    ];

    public function isPickup(): bool
    {
        return strtolower($this->courier_code) === CourierCode::PICKUP->value;
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
