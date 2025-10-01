<?php

namespace NarpatBishnoi\UserDiscounts\Facades;

use Illuminate\Support\Facades\Facade;

class UserDiscounts extends Facade
{
    protected static function getFacadeAccessor()
    {
        return 'acme.user-discounts';
    }
}
