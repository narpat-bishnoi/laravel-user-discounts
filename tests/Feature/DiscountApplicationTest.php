<?php

use NarpatBishnoi\UserDiscounts\Facades\UserDiscounts;
use NarpatBishnoi\UserDiscounts\Models\Discount;
use Illuminate\Foundation\Auth\User;

it('applies discounts deterministically, respects caps, audits, and is idempotent', function () {

    // Create a user
    $user = User::query()->create(['name' => 'Tina Tester']);

    // Discounts:
    //  - 20% (priority 10)
    //  - $5 fixed (500 cents) (priority 20)
    // Cap: 80% of subtotal (config default)
    $pct = Discount::query()->create([
        'code' => 'PCT20',
        'name' => '20 percent off',
        'type' => 'percentage',
        'percent' => '20.00',
        'priority' => 10,
        'active' => true,
    ]);

    $fixed = Discount::query()->create([
        'code' => 'FIX5',
        'name' => '$5 off',
        'type' => 'fixed',
        'amount_cents' => 500,
        'priority' => 20,
        'active' => true,
    ]);

    // Assign with per-user usage caps (1 each)
    UserDiscounts::assign($user, $pct, 1);
    UserDiscounts::assign($user, $fixed, 1);

    // Subtotal $30.00 (3000 cents). Expected deterministic stack:
    // 1) percentage first: 20% of 3000 = 600
    // 2) then fixed $5 => 500
    // Total discount = 1100; after = 1900.
    $context = 'order:1001';

    $res1 = app('acme.user-discounts')->apply($user, 3000, $context);

    expect($res1['total_discount_cents'])->toBe(1100)
        ->and($res1['subtotal_after_cents'])->toBe(1900)
        ->and($res1['lines'])->toHaveCount(2);

    // Run apply() again with the same context (idempotent)
    $res2 = app('acme.user-discounts')->apply($user, 3000, $context);

    // Same result, and user_discounts used_count should be 1 for each (not incremented twice)
    expect($res2['total_discount_cents'])->toBe(1100)
        ->and($res2['subtotal_after_cents'])->toBe(1900);

    $ud = \NarpatBishnoi\UserDiscounts\Models\UserDiscount::where('user_id', $user->id)->get()->keyBy('discount_id');
    expect($ud[$pct->id]->used_count)->toBe(1)
        ->and($ud[$fixed->id]->used_count)->toBe(1);

    // Now, applying again with a NEW context should be blocked by per-user cap (usage_limit=1)
    $res3 = app('acme.user-discounts')->apply($user, 3000, 'order:1002');
    expect($res3['total_discount_cents'])->toBe(0)
        ->and($res3['lines'])->toHaveCount(0);
});
