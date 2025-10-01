<?php

namespace NarpatBishnoi\UserDiscounts\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountAudit extends Model
{
    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
        'applied_at' => 'datetime',
    ];
}
