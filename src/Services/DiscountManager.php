<?php

namespace NarpatBishnoi\UserDiscounts\Services;

use NarpatBishnoi\UserDiscounts\Events\DiscountApplied;
use NarpatBishnoi\UserDiscounts\Events\DiscountAssigned;
use NarpatBishnoi\UserDiscounts\Events\DiscountRevoked;
use NarpatBishnoi\UserDiscounts\Models\Discount;
use NarpatBishnoi\UserDiscounts\Models\DiscountAudit;
use NarpatBishnoi\UserDiscounts\Models\UserDiscount;
use NarpatBishnoi\UserDiscounts\Support\Math;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DiscountManager
{
    /**
     * Assign a discount to a user (idempotent). Returns the UserDiscount model.
     */
    public function assign(Authenticatable $user, Discount|int $discount, ?int $usageLimit = null): UserDiscount
    {
        $discount = $discount instanceof Discount ? $discount : Discount::findOrFail($discount);

        $usageLimit ??= config('discounts.defaults.per_user_usage_limit', 1);

        $ud = UserDiscount::firstOrCreate(
            ['user_id' => $user->getAuthIdentifier(), 'discount_id' => $discount->id],
            ['usage_limit' => $usageLimit, 'used_count' => 0, 'assigned_at' => now()]
        );

        if ($ud->wasRecentlyCreated) {
            event(new DiscountAssigned((int)$user->getAuthIdentifier(), (int)$discount->id));
        }

        // If exists but usage limit differs and caller passed a limit, update it.
        if (!$ud->wasRecentlyCreated && $usageLimit !== null && $ud->usage_limit !== $usageLimit) {
            $ud->usage_limit = $usageLimit;
            $ud->save();
        }

        return $ud;
    }

    /**
     * Soft-revoke (default) or hard-delete a user's discount.
     */
    public function revoke(Authenticatable $user, Discount|int $discount, bool $hardDelete = false): void
    {
        $discount = $discount instanceof Discount ? $discount : Discount::findOrFail($discount);
        $ud = UserDiscount::where('user_id', $user->getAuthIdentifier())
            ->where('discount_id', $discount->id)
            ->first();

        if (!$ud) {
            return;
        }

        if ($hardDelete) {
            $ud->delete();
        } else {
            if (is_null($ud->revoked_at)) {
                $ud->revoked_at = now();
                $ud->save();
            }
        }

        event(new DiscountRevoked((int)$user->getAuthIdentifier(), (int)$discount->id));
    }

    /**
     * Return eligible discounts for user (active, in window, not revoked, under usage caps).
     * @return Collection<int, Discount>
     */
    public function eligibleFor(Authenticatable $user): Collection
    {
        $userId = (int) $user->getAuthIdentifier();

        return Discount::query()
            ->activeWindow()
            ->whereHas('userDiscounts', function ($q) use ($userId) {
                $q->where('user_id', $userId)
                  ->notRevoked()
                  ->whereColumn('used_count', '<', 'usage_limit');
            })
            ->get();
    }

    /**
     * Apply eligible discounts to a subtotal (in integer cents).
     * Deterministic, idempotent (context key), and safe for concurrent calls.
     *
     * @return array{
     *   application_uid:string,
     *   context_key:string,
     *   subtotal_before_cents:int,
     *   subtotal_after_cents:int,
     *   total_discount_cents:int,
     *   lines: array<int, array{discount_id:int, amount_cents:int}>
     * }
     */
    public function apply(Authenticatable $user, int $subtotalCents, string $contextKey): array
    {
        if (config('discounts.idempotency.require_context', true) && trim($contextKey) === '') {
            throw new \InvalidArgumentException('context_key is required for idempotency.');
        }

        $userId = (int) $user->getAuthIdentifier();

        return DB::transaction(function () use ($userId, $subtotalCents, $contextKey) {

            // 1) If this context already has audits, return them => idempotent
            $existing = DiscountAudit::where('user_id', $userId)
                ->where('context_key', $contextKey)
                ->orderBy('id')
                ->get();

            if ($existing->isNotEmpty()) {
                $lines = $existing->map(fn($a) => [
                    'discount_id' => (int)$a->discount_id,
                    'amount_cents' => (int)$a->line_amount_cents,
                ])->all();

                $total = array_sum(array_column($lines, 'amount_cents'));
                $after = max(0, $subtotalCents - $total);

                return [
                    'application_uid'       => $existing->first()->application_uid,
                    'context_key'           => $contextKey,
                    'subtotal_before_cents' => $subtotalCents,
                    'subtotal_after_cents'  => $after,
                    'total_discount_cents'  => $total,
                    'lines'                 => $lines,
                ];
            }

            // 2) Gather and lock relevant user_discount rows to enforce per-user usage caps (concurrency-safe)
            $eligible = $this->eligibleForUserIds([$userId]);
            $eligibleForUser = $eligible[$userId] ?? collect();

            if ($eligibleForUser->isEmpty()) {
                // Still create a stable "no-op" application? We choose not to audit zero lines.
                return [
                    'application_uid'       => (string) Str::ulid(),
                    'context_key'           => $contextKey,
                    'subtotal_before_cents' => $subtotalCents,
                    'subtotal_after_cents'  => $subtotalCents,
                    'total_discount_cents'  => 0,
                    'lines'                 => [],
                ];
            }

            // Lock the pivot rows
            $discountIds = $eligibleForUser->pluck('id')->all();

            /** @var \Illuminate\Support\Collection<int, UserDiscount> $pivots */
            $pivots = UserDiscount::where('user_id', $userId)
                ->whereIn('discount_id', $discountIds)
                ->lockForUpdate() // <— prevents concurrent double-increments
                ->get()
                ->keyBy('discount_id');

            // Re-check caps (another tx might have used some in between)
            $eligibleForUser = $eligibleForUser->filter(function (Discount $d) use ($pivots) {
                $ud = $pivots->get($d->id);
                return $ud && is_null($ud->revoked_at) && $ud->used_count < $ud->usage_limit;
            });

            if ($eligibleForUser->isEmpty()) {
                return [
                    'application_uid'       => (string) Str::ulid(),
                    'context_key'           => $contextKey,
                    'subtotal_before_cents' => $subtotalCents,
                    'subtotal_after_cents'  => $subtotalCents,
                    'total_discount_cents'  => 0,
                    'lines'                 => [],
                ];
            }

            // 3) Deterministic stacking order
            $stackTypeOrder = config('discounts.stacking.type_order', ['percentage', 'fixed']);
            $sorted = $eligibleForUser->sort(function (Discount $a, Discount $b) use ($stackTypeOrder) {
                $ta = array_search($a->type, $stackTypeOrder, true);
                $tb = array_search($b->type, $stackTypeOrder, true);
                if ($ta === $tb) {
                    if ($a->priority === $b->priority) {
                        return $a->id <=> $b->id;
                    }
                    return $a->priority <=> $b->priority;
                }
                return $ta <=> $tb;
            })->values();

            // 4) Compute line amounts (on a running subtotal for mixed stacking)
            $running = $subtotalCents;
            $computedLines = [];
            foreach ($sorted as $d) {
                if ($running <= 0) break;

                $lineAmount = 0;
                if ($d->type === 'percentage') {
                    $pct = (float) $d->percent; // e.g., 12.50
                    $lineAmount = Math::roundCents($running * ($pct / 100.0));
                } else { // fixed
                    $lineAmount = (int) min($d->amount_cents, $running);
                }

                if ($lineAmount <= 0) continue;

                $computedLines[] = ['discount' => $d, 'amount_cents' => $lineAmount];
                $running -= $lineAmount;
            }

            if (empty($computedLines)) {
                return [
                    'application_uid'       => (string) Str::ulid(),
                    'context_key'           => $contextKey,
                    'subtotal_before_cents' => $subtotalCents,
                    'subtotal_after_cents'  => $subtotalCents,
                    'total_discount_cents'  => 0,
                    'lines'                 => [],
                ];
            }

            // 5) Enforce aggregate percentage cap vs original subtotal
            $total = array_sum(array_column($computedLines, 'amount_cents'));
            $cap = config('discounts.max_percent_cap');
            if ($cap !== null) {
                $capCents = Math::roundCents($subtotalCents * ((float)$cap / 100.0));
                if ($total > $capCents) {
                    $scaled = Math::scaleToTotal(array_column($computedLines, 'amount_cents'), $capCents)['scaled'];
                    foreach ($computedLines as $i => &$line) {
                        $line['amount_cents'] = $scaled[$i];
                    }
                    unset($line);
                    $total = $capCents;
                }
            }

            $after = max(0, $subtotalCents - $total);

            // 6) Persist audits (unique per (user, discount, context)) and increment used_count once
            $applicationUid = (string) Str::ulid();
            $linesOut = [];

            foreach ($computedLines as $line) {
                /** @var Discount $discount */
                $discount = $line['discount'];
                $amount   = (int)$line['amount_cents'];

                // Respect usage cap at the moment of write
                $ud = $pivots->get($discount->id);
                if (!$ud || $ud->used_count >= $ud->usage_limit) {
                    continue;
                }

                try {
                    $audit = DiscountAudit::create([
                        'application_uid'        => $applicationUid,
                        'user_id'                => $userId,
                        'discount_id'            => $discount->id,
                        'context_key'            => $contextKey,
                        'subtotal_before_cents'  => $subtotalCents,
                        'line_amount_cents'      => $amount,
                        'subtotal_after_cents'   => $after,
                        'meta'                   => [
                            'ordered_type' => $discount->type,
                            'priority'     => $discount->priority,
                        ],
                    ]);
                    // increment usage
                    $ud->increment('used_count');
                    $linesOut[] = ['discount_id' => $discount->id, 'amount_cents' => $amount];
                } catch (QueryException $e) {
                    // Unique constraint hit by a concurrent apply(): fetch existing line and reuse it
                    $existingLine = DiscountAudit::where('user_id', $userId)
                        ->where('discount_id', $discount->id)
                        ->where('context_key', $contextKey)
                        ->first();

                    if ($existingLine) {
                        $linesOut[] = [
                            'discount_id'  => (int)$existingLine->discount_id,
                            'amount_cents' => (int)$existingLine->line_amount_cents,
                        ];
                    }
                    // Do not increment used_count again.
                }
            }

            // If all lines skipped (caps raced), read audits (if any were written concurrently)
            if (empty($linesOut)) {
                $existing = DiscountAudit::where('user_id', $userId)
                    ->where('context_key', $contextKey)
                    ->orderBy('id')
                    ->get();

                if ($existing->isNotEmpty()) {
                    $linesOut = $existing->map(fn($a) => [
                        'discount_id' => (int)$a->discount_id,
                        'amount_cents' => (int)$a->line_amount_cents,
                    ])->all();
                    $total = array_sum(array_column($linesOut, 'amount_cents'));
                    $after = max(0, $subtotalCents - $total);
                    $applicationUid = $existing->first()->application_uid;
                } else {
                    // Return a deterministic no-op
                    return [
                        'application_uid'       => $applicationUid,
                        'context_key'           => $contextKey,
                        'subtotal_before_cents' => $subtotalCents,
                        'subtotal_after_cents'  => $subtotalCents,
                        'total_discount_cents'  => 0,
                        'lines'                 => [],
                    ];
                }
            }

            // 7) Fire domain event
            event(new DiscountApplied(
                userId: $userId,
                applicationUid: $applicationUid,
                contextKey: $contextKey,
                subtotalBeforeCents: $subtotalCents,
                subtotalAfterCents: $after,
                lines: $linesOut
            ));

            return [
                'application_uid'       => $applicationUid,
                'context_key'           => $contextKey,
                'subtotal_before_cents' => $subtotalCents,
                'subtotal_after_cents'  => $after,
                'total_discount_cents'  => $subtotalCents - $after,
                'lines'                 => $linesOut,
            ];
        });
    }

    /**
     * Helper: eligible discounts keyed by user id (locks performed in apply()).
     *
     * @param array<int> $userIds
     * @return array<int, \Illuminate\Support\Collection<int, Discount>>
     */
    protected function eligibleForUserIds(array $userIds): array
    {
        $byUser = [];
        foreach ($userIds as $uid) {
            $byUser[$uid] = Discount::query()
                ->activeWindow()
                ->whereHas('userDiscounts', function ($q) use ($uid) {
                    $q->where('user_id', $uid)
                      ->notRevoked()
                      ->whereColumn('used_count', '<', 'usage_limit');
                })
                ->get();
        }
        return $byUser;
    }
}
