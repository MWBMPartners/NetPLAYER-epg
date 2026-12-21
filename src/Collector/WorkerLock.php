<?php
/**
 * A named lock kept in the `locks` table, so only one worker runs at a time (collector design section 2, D-004).
 *
 * A lock is held until its expiry time. Another owner may take it over ONLY after that time has passed, and the
 * takeover is one guarded UPDATE that must change exactly one row.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;

/**
 * Named, expiring, owner-checked lock.
 */
final class WorkerLock
{
    /**
     * The lock name the collector worker uses.
     */
    public const WORKER = 'collector.worker';

    /**
     * Longest name or owner text, in characters (the columns hold 64, ASCII).
     */
    private const TEXT_MAX = 64;

    /**
     * @param DatabaseGateway $gateway The database to use.
     */
    public function __construct(private readonly DatabaseGateway $gateway)
    {
    }

    /**
     * Takes the lock when it is free, or when the current holder's time has run out.
     *
     * The same owner asking again while its own lock is still live gets false: use `renew` for that, so a mistake
     * in the caller can never silently double-acquire.
     *
     * @param string $name  Lock name (1 to 64 ASCII characters).
     * @param string $owner Who is asking (1 to 64 ASCII characters; unique per worker run).
     * @param int    $now   Current time, Unix seconds.
     * @param int    $ttl   Seconds the lock lasts from now (1 or more).
     * @return bool True when this owner now holds the lock.
     * @throws InvalidArgumentException When an argument cannot be used.
     */
    public function tryAcquire(string $name, string $owner, int $now, int $ttl): bool
    {
        $this->assertArguments($name, $owner, $ttl);
        $expires = $now + $ttl;
        // Two rounds: the holder may release (delete) the row between our failed insert and our takeover.
        for ($round = 0; $round < 2; $round++) {
            try {
                $this->gateway->execute(
                    'INSERT INTO `locks` (`name`, `owner`, `expires_at`) VALUES (?, ?, ?)',
                    [$name, $owner, $expires],
                );
                return true; // the row did not exist: we hold the lock
            } catch (ConstraintViolationException $e) {
                if ($e->kind() !== ConstraintViolationException::KIND_UNIQUE) {
                    throw $e; // not a clash over the name
                }
            }
            // The row exists. Take it over only when its time ran out (strictly before now).
            $taken = $this->gateway->execute(
                'UPDATE `locks` SET `owner` = ?, `expires_at` = ? WHERE `name` = ? AND `expires_at` < ?',
                [$owner, $expires, $name, $now],
            );
            if ($taken === 1) {
                return true;
            }
            $stillThere = $this->gateway->fetchValue('SELECT COUNT(*) FROM `locks` WHERE `name` = ?', [$name]);
            if ((int) $stillThere > 0) {
                return false; // a live holder
            }
            // The row vanished: go round once more and insert.
        }
        return false;
    }

    /**
     * Extends the lock, only for the owner that holds it. False means the lock is lost (someone else holds it, or
     * it was released): the caller must stop work at once.
     *
     * @param string $name  Lock name.
     * @param string $owner The owner that acquired it.
     * @param int    $now   Current time, Unix seconds.
     * @param int    $ttl   Seconds the lock lasts from now (1 or more).
     * @return bool True when the lock is still this owner's and was extended.
     * @throws InvalidArgumentException When an argument cannot be used.
     */
    public function renew(string $name, string $owner, int $now, int $ttl): bool
    {
        $this->assertArguments($name, $owner, $ttl);
        $changed = $this->gateway->execute(
            'UPDATE `locks` SET `expires_at` = ? WHERE `name` = ? AND `owner` = ?',
            [$now + $ttl, $name, $owner],
        );
        return $changed === 1;
    }

    /**
     * Gives the lock up. Does nothing when the lock is held by someone else or is already gone.
     *
     * @param string $name  Lock name.
     * @param string $owner The owner that acquired it.
     * @throws InvalidArgumentException When the name or owner cannot be used.
     */
    public function release(string $name, string $owner): void
    {
        $this->assertArguments($name, $owner, 1);
        $this->gateway->delete('locks', ['name' => $name, 'owner' => $owner]);
    }

    /**
     * @param string $name  Lock name.
     * @param string $owner Owner text.
     * @param int    $ttl   Lifetime in seconds.
     * @throws InvalidArgumentException When one of them is empty, too long, not plain ASCII, or less than 1.
     */
    private function assertArguments(string $name, string $owner, int $ttl): void
    {
        foreach ([$name, $owner] as $text) {
            // Printable ASCII only: the columns are ASCII and a wrong byte must not become a different name.
            if ($text === '' || strlen($text) > self::TEXT_MAX || preg_match('/^[\x21-\x7e]+$/D', $text) !== 1) {
                throw new InvalidArgumentException('A lock name and owner must be 1 to 64 printable ASCII characters.');
            }
        }
        if ($ttl < 1) {
            throw new InvalidArgumentException('A lock must last at least one second.');
        }
    }
}
