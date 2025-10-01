<?php

namespace NarpatBishnoi\UserDiscounts\Events;

use Illuminate\Queue\SerializesModels;

class DiscountApplied
{
    use SerializesModels;

    /**
     * @param array<int, array{discount_id:int, amount_cents:int}> $lines
     */
    public function __construct(
        public int $userId,
        public string $applicationUid,
        public string $contextKey,
        public int $subtotalBeforeCents,
        public int $subtotalAfterCents,
        public array $lines
    ) {}
}
