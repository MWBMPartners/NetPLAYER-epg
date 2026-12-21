<?php
/**
 * Tests for FieldCatalog and Validation. Pure PHP: no database needed.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Catalogue and validation checks.
 */
final class FieldCatalogTest extends TestCase
{
    /** The design lists exactly these groups. */
    public function testGroupsMatchTheDesign(): void
    {
        $catalog = new FieldCatalog();
        self::assertSame(
            ['times', 'titles', 'descriptions', 'episode', 'credits', 'categories', 'images', 'flags', 'ratings', 'links', 'language'],
            $catalog->groups(),
        );
        self::assertTrue($catalog->isGroup('times'));
        self::assertFalse($catalog->isGroup('*'), 'the all-groups mark is not a group');
        self::assertTrue($catalog->isPriorityGroup('*'), 'but it may be stored as a priority group');
        self::assertFalse($catalog->isPriorityGroup('nonsense'));
    }

    /** Every field belongs to a real group, has a known type, and every group has at least one field. */
    public function testEveryFieldIsComplete(): void
    {
        $catalog = new FieldCatalog();
        $types = [FieldCatalog::TYPE_UNIX, FieldCatalog::TYPE_INT, FieldCatalog::TYPE_BOOL, FieldCatalog::TYPE_STR, FieldCatalog::TYPE_KEY, FieldCatalog::TYPE_TEXT, FieldCatalog::TYPE_JSON];
        foreach ($catalog->fieldNames() as $field) {
            self::assertTrue($catalog->isGroup($catalog->groupOf($field)), $field . ' has a real group');
            self::assertContains($catalog->typeOf($field), $types, $field . ' has a known type');
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{0,39}$/D', $field, $field . ' fits the key(40) column');
            if ($catalog->typeOf($field) === FieldCatalog::TYPE_STR || $catalog->typeOf($field) === FieldCatalog::TYPE_KEY) {
                self::assertNotNull($catalog->maxLengthOf($field), $field . ' has a limit');
            }
        }
        foreach ($catalog->groups() as $group) {
            self::assertNotSame([], $catalog->fieldsInGroup($group), $group . ' has fields');
        }
        self::assertSame(['start', 'end'], $catalog->fieldsInGroup('times'));
        self::assertSame('titles', $catalog->groupOf('title'));
        self::assertSame(500, $catalog->maxLengthOf('title'));
    }

    /** An unknown field or group is refused. */
    public function testUnknownNamesRefused(): void
    {
        $catalog = new FieldCatalog();
        self::assertFalse($catalog->has('nonsense'));
        $this->expectException(InvalidArgumentException::class);
        $catalog->groupOf('nonsense');
    }

    /** A value must fit its field's type and length. */
    public function testValueChecks(): void
    {
        $catalog = new FieldCatalog();
        $catalog->assertValue('title', str_repeat('x', 500)); // exactly at the limit
        $catalog->assertValue('is_live', '1');
        $catalog->assertValue('season_number', '3');
        $catalog->assertValue('credits', '[{"name":"Made-up Person"}]');
        $this->addToAssertionCount(4); // the four good values above raised no error
        $bad = [['title', str_repeat('x', 501)], ['is_live', '2'], ['season_number', 'three'], ['credits', '{broken'], ['start', '-5'], ['language', 'en '], ['episode_ref', "a\tb"]];
        foreach ($bad as [$field, $value]) {
            try {
                $catalog->assertValue($field, $value);
                self::fail('A bad value for ' . $field . ' was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }

    /** Keys with edge whitespace or control characters are refused (issue #96); good ones pass. */
    public function testKeyRules(): void
    {
        Validation::assertKey('bbc-one', 'k', 40);
        $this->addToAssertionCount(1); // a good key raised no error
        foreach (['bbc ', ' bbc', "bbc\n", "\tbbc", "b\x00c", "b\x7Fc", '', str_repeat('a', 41)] as $bad) {
            try {
                Validation::assertKey($bad, 'k', 40);
                self::fail('A bad key was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }

    /** Channel codes follow ^[a-z0-9][a-z0-9.-]*$. */
    public function testChannelCodeRules(): void
    {
        foreach (['bbc-one', 'bbc1.uk', '4music'] as $good) {
            Validation::assertChannelCode($good);
            $this->addToAssertionCount(1); // a good code raised no error
        }
        foreach (['BBC', '-bbc', '.bbc', 'bbc_one', 'bbc one', 'bbc ', 'bbc/one', "bbc\n"] as $bad) {
            try {
                Validation::assertChannelCode($bad);
                self::fail('A bad channel code was accepted: ' . $bad);
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }

    /** A time range needs a whole, non-negative start and an end after it. */
    public function testRangeRules(): void
    {
        Validation::assertRange(100, 101);
        $this->addToAssertionCount(1); // a good range raised no error
        foreach ([[100, 100], [100, 99], [-1, 5]] as [$start, $end]) {
            try {
                Validation::assertRange($start, $end);
                self::fail('A bad range was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }
}
