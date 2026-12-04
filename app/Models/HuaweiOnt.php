<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'pon_index',
    'ont_id',
    'pon',
    'description',
    'serial',
    'vendor',
    'model',
    'firmware_version',
    'hardware_version',
    'product_type',
    'status',
    'rx_power',
    'last_activity',
    'last_down_cause',
    'user_id',
])]
class HuaweiOnt extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
