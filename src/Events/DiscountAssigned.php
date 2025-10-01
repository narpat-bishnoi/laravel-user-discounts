<?php

namespace NarpatBishnoi\UserDiscounts\Events;

use Illuminate\Queue\SerializesModels;

class DiscountAssigned
{
    use SerializesModels;

    public function __construct(
        public int $userId,
        public int $discountId
    ) {}
}
