<?php

namespace NarpatBishnoi\UserDiscounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserDiscount extends Model
{
    protected $guarded = [];

    protected $casts = [
        'assigned_at' => 'datetime',
        'revoked_at'  => 'datetime',
        'meta'        => 'array',
    ];

    public function discount(): BelongsTo
    {
        return $this->belongsTo(Discount::class);
    }

    public function scopeNotRevoked($query)
    {
        return $query->whereNull('revoked_at');
    }

    public function remainingUses(): int
    {
        return max(0, (int)$this->usage_limit - (int)$this->used_count);
    }
}
