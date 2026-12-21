<?php
/**
 * Proves the command line of `bin/collector.php` is checked strictly (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\CollectorArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CollectorArgumentsTest extends TestCase
{
    /** Each command parses with its own options. */
    public function testValidCommands(): void
    {
        $run = CollectorArguments::parse(['run', '--quiet', '--no-jitter', '--config=/x/collector.php']);
        self::assertSame('run', $run->command);
        self::assertTrue($run->flag('quiet'));
        self::assertTrue($run->flag('no-jitter'));
        self::assertSame('/x/collector.php', $run->option('config'));
        self::assertNull($run->option('db-config'));
        $enqueue = CollectorArguments::parse(['enqueue', '--source=prov-a', '--channel=ch1', '--day=2026-12-21', '--kind=fetch_day', '--by=Alex']);
        self::assertSame('prov-a', $enqueue->option('source'));
        self::assertFalse($enqueue->flag('quiet'));
        $gap = CollectorArguments::parse(['enqueue', '--source=prov-a', '--kind=gap_scan']);
        self::assertSame('gap_scan', $gap->option('kind'));
        self::assertSame('discover', CollectorArguments::parse(['enqueue', '--source=a', '--kind=discover', '--channel=c1'])->option('kind'));
        self::assertSame('status', CollectorArguments::parse(['status'])->command);
        self::assertSame('12', CollectorArguments::parse(['replay', '--snapshot=12'])->option('snapshot'));
    }

    /** The dead-letters command takes an action, and an id for requeue and discard. */
    public function testDeadLettersCommands(): void
    {
        $list = CollectorArguments::parse(['dead-letters', 'list', '--limit=20', '--after=7']);
        self::assertSame('dead-letters', $list->command);
        self::assertSame('list', $list->subcommand);
        self::assertNull($list->targetId);
        self::assertSame('20', $list->option('limit'));
        self::assertSame('7', $list->option('after'));
        $requeue = CollectorArguments::parse(['dead-letters', 'requeue', '42', '--by=Alex']);
        self::assertSame('requeue', $requeue->subcommand);
        self::assertSame(42, $requeue->targetId);
        self::assertSame('Alex', $requeue->option('by'));
        $discard = CollectorArguments::parse(['dead-letters', 'discard', '9']);
        self::assertSame('discard', $discard->subcommand);
        self::assertSame(9, $discard->targetId);
        self::assertNull(CollectorArguments::parse(['status'])->subcommand);
    }

    /**
     * @return array<string, array{0: list<string>}> Command lines that must be refused.
     */
    public static function badLines(): array
    {
        return [
            'nothing' => [[]],
            'unknown command' => [['sweep']],
            'plain word' => [['run', 'now']],
            'unknown flag' => [['status', '--quiet']],
            'unknown option' => [['run', '--speed=9']],
            'empty value' => [['enqueue', '--source=']],
            'enqueue without source' => [['enqueue']],
            'bad kind' => [['enqueue', '--source=a', '--kind=nuke']],
            'bad day' => [['enqueue', '--source=a', '--day=21-12-2026']],
            'fetch_day without channel' => [['enqueue', '--source=a', '--day=2026-12-21']],
            'fetch_day without day' => [['enqueue', '--source=a', '--channel=c1']],
            'discover without channel' => [['enqueue', '--source=a', '--kind=discover']],
            'replay without id' => [['replay']],
            'replay with text id' => [['replay', '--snapshot=abc']],
            'replay with zero' => [['replay', '--snapshot=0']],
            'dead-letters alone' => [['dead-letters']],
            'dead-letters unknown action' => [['dead-letters', 'purge']],
            'requeue without id' => [['dead-letters', 'requeue']],
            'requeue with text id' => [['dead-letters', 'requeue', 'abc']],
            'discard with zero' => [['dead-letters', 'discard', '0']],
            'discard with option as id' => [['dead-letters', 'discard', '--by=Alex']],
            'list with an id' => [['dead-letters', 'list', '5']],
            'list with by' => [['dead-letters', 'list', '--by=Alex']],
            'requeue with limit' => [['dead-letters', 'requeue', '5', '--limit=3']],
            'limit zero' => [['dead-letters', 'list', '--limit=0']],
            'limit too big' => [['dead-letters', 'list', '--limit=501']],
            'after not a number' => [['dead-letters', 'list', '--after=x']],
            'by too long' => [['dead-letters', 'requeue', '5', '--by=' . str_repeat('a', 101)]],
        ];
    }

    /**
     * @param list<string> $words A bad command line.
     */
    #[DataProvider('badLines')]
    public function testBadLinesAreRefused(array $words): void
    {
        $this->expectException(InvalidArgumentException::class);
        CollectorArguments::parse($words);
    }
}
