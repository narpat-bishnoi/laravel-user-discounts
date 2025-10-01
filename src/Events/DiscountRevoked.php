<?php

namespace NarpatBishnoi\UserDiscounts\Events;

use Illuminate\Queue\SerializesModels;

class DiscountRevoked
{
    use SerializesModels;

    public function __construct(
        public int $userId,
        public int $discountId
    ) {}
}
