<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stacking & Determinism
    |--------------------------------------------------------------------------
    | Apply discounts in a deterministic order.
    | 1) Type order: percentage first, then fixed (change to your liking).
    | 2) Priority ASC within a type.
    | 3) Tie-breaker: discount ID ASC.
    */
    'stacking' => [
        'type_order' => ['percentage', 'fixed'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Max aggregate percentage cap
    |--------------------------------------------------------------------------
    | Limits the total effect of all discounts relative to the original subtotal.
    | e.g. 80 means total discount cannot exceed 80% of original subtotal.
    | Set to null to disable.
    */
    'max_percent_cap' => 80,

    /*
    |--------------------------------------------------------------------------
    | Rounding
    |--------------------------------------------------------------------------
    | All monetary math is done in integer "cents". Percentage math can land
    | on a fraction of a cent; use this to control rounding to cents.
    | PHP constants: PHP_ROUND_HALF_UP, PHP_ROUND_HALF_DOWN, PHP_ROUND_HALF_EVEN, PHP_ROUND_HALF_ODD
    */
    'rounding' => [
        'mode' => PHP_ROUND_HALF_UP,
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'per_user_usage_limit' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency
    |--------------------------------------------------------------------------
    | apply() requires a caller-provided context key (e.g., "order:1234").
    | (user_id, discount_id, context_key) is enforced unique.
    */
    'idempotency' => [
        'require_context' => true,
    ],
];
