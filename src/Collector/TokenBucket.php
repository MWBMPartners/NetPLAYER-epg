<?php
/**
 * The daily request budget as a token bucket (collector design section 1, FETCH-ETIQUETTE section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * A counter that refills at a steady rate and is spent one per request. Capacity is the provider's daily budget and
 * the refill is budget / 86 400 per second. Stored as milli-tokens (thousandths) so no fractions are lost: one request
 * costs 1000. After a 429 or 503 the capacity and rate are halved for 24 hours (`budget_halved_until`).
 */
final class TokenBucket
{
    /**
     * Milli-tokens one request costs.
     */
    private const COST = 1000;

    /**
     * Seconds in a day: the bucket refills completely in this time when idle.
     */
    private const DAY_SECONDS = 86400;

    /**
     * @param DatabaseGateway $gateway The database.
     * @param SourceStateStore $state The provider state rows.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly SourceStateStore $state // state rows
    ) {
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param int $dailyBudget Requests per day from the register (at least 1).
     * @param int $nowMs Current Unix milliseconds.
     * @return BudgetDecision Whether one request was taken, and when the next one is available.
     */
    public function tryTake(int $sourceId, int $dailyBudget, int $nowMs): BudgetDecision
    {
        // Read, refill, maybe spend, write: one transaction.
        $result = $this->gateway->transaction(function () use ($sourceId, $dailyBudget, $nowMs): BudgetDecision {
            // The refilled level (and the time it counts from) and the effective daily budget.
            $filled = $this->refill($sourceId, $dailyBudget, $nowMs);
            $level = $filled['level'];
            $effective = $this->effectiveBudget($sourceId, $dailyBudget, $nowMs);
            // Enough for one request: spend it.
            if ($level >= self::COST) {
                $this->save($sourceId, $level - self::COST, $filled['at']);
                return new BudgetDecision(true, $nowMs);
            }
            // Not enough: work out how long until it is (rounded up).
            $missing = self::COST - $level;
            $waitMs = intdiv($missing * self::DAY_SECONDS + $effective - 1, $effective);
            // Keep the refilled level even though nothing was spent.
            $this->save($sourceId, $level, $filled['at']);
            return new BudgetDecision(false, $nowMs + $waitMs);
        });
        // The callback always returns a decision.
        assert($result instanceof BudgetDecision);
        return $result;
    }

    /**
     * Gives one request's worth back (used when a request was not sent after all).
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $dailyBudget Requests per day from the register.
     * @param int $nowMs Current Unix milliseconds.
     */
    public function refund(int $sourceId, int $dailyBudget, int $nowMs): void
    {
        // Same transaction rules as taking.
        $this->gateway->transaction(function () use ($sourceId, $dailyBudget, $nowMs): void {
            // Refill first, then add one request's worth, up to the capacity.
            $filled = $this->refill($sourceId, $dailyBudget, $nowMs);
            $capacity = $this->effectiveBudget($sourceId, $dailyBudget, $nowMs) * self::COST;
            $this->save($sourceId, min($capacity, $filled['level'] + self::COST), $filled['at']);
        });
    }

    /**
     * Halves the capacity and rate until the given time.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $untilSec Unix seconds until which the budget is halved.
     */
    public function halveUntil(int $sourceId, int $untilSec): void
    {
        // Never shorten an existing halving.
        $row = $this->state->row($sourceId);
        $existing = $row['budget_halved_until'];
        if ($existing !== null && (int) $existing >= $untilSec) {
            return;
        }
        // Record it.
        $this->state->update($sourceId, ['budget_halved_until' => $untilSec]);
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param int $dailyBudget Requests per day from the register.
     * @param int $nowMs Current Unix milliseconds.
     * @return int The daily budget in force: half (at least 1) while the halving lasts.
     */
    public function effectiveBudget(int $sourceId, int $dailyBudget, int $nowMs): int
    {
        // A budget below 1 would divide by zero; treat it as 1.
        $budget = max(1, $dailyBudget);
        // Still halved?
        $row = $this->state->row($sourceId);
        $until = $row['budget_halved_until'];
        if ($until !== null && (int) $until * 1000 > $nowMs) {
            return max(1, intdiv($budget, 2));
        }
        return $budget;
    }

    /**
     * Brings the stored level up to date. Starts a full bucket the first time. Does not write.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $dailyBudget Requests per day.
     * @param int $nowMs Current Unix milliseconds.
     * @return array{level: int, at: int} The level in milli-tokens now, and the time (Unix ms) the refill counts from.
     *         The time only moves on by what was earned, so frequent calls never lose the fractions.
     */
    private function refill(int $sourceId, int $dailyBudget, int $nowMs): array
    {
        // The stored row and the capacity in force.
        $row = $this->state->row($sourceId);
        $effective = $this->effectiveBudget($sourceId, $dailyBudget, $nowMs);
        $capacity = $effective * self::COST;
        // A bucket that was never started begins full.
        if ((int) $row['budget_refilled_ms'] === 0) {
            return ['level' => $capacity, 'at' => $nowMs];
        }
        // Never above the (possibly halved) capacity.
        $level = min((int) $row['budget_milli'], $capacity);
        // Time since the last refill; a clock that went backwards adds nothing.
        $elapsed = max(0, $nowMs - (int) $row['budget_refilled_ms']);
        // Milli-tokens earned: elapsed ms x budget / 86 400 (the rate is budget x 1000 per 86 400 000 ms).
        $earned = intdiv($elapsed * $effective, self::DAY_SECONDS);
        // Nothing earned yet: keep the old start time so the fraction keeps building.
        if ($earned < 1) {
            return ['level' => $level, 'at' => (int) $row['budget_refilled_ms']];
        }
        // Full: nothing more can be earned, so the clock simply restarts now.
        if ($level + $earned >= $capacity) {
            return ['level' => $capacity, 'at' => $nowMs];
        }
        // Not full: move the start on by exactly the time the earned milli-tokens took (rounded up, so nothing is
        // ever over-credited), leaving the unspent part of the interval to count towards the next one.
        $usedMs = intdiv($earned * self::DAY_SECONDS + $effective - 1, $effective);
        return ['level' => $level + $earned, 'at' => (int) $row['budget_refilled_ms'] + $usedMs];
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param int $level New level in milli-tokens.
     * @param int $atMs The refill time to store, in Unix milliseconds.
     */
    private function save(int $sourceId, int $level, int $atMs): void
    {
        // Write the level and move the refill time on.
        $this->state->update($sourceId, ['budget_milli' => $level, 'budget_refilled_ms' => $atMs]);
    }
}
