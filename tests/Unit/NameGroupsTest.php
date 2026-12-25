<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\Support\NameGroups;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NameGroups::class)]
final class NameGroupsTest extends TestCase
{
    public function testEveryNameGetsTwoPagesBeforeAnyNameGetsAThird(): void
    {
        $groups = ['a' => [1, 2, 3, 4], 'b' => [5], 'c' => [6, 7]];

        self::assertSame([1, 5, 6], NameGroups::pick($groups, 'x', 10, 3, 50));
        self::assertSame([1, 5, 6, 2, 7, 3, 4], NameGroups::pick($groups, 'a', 10, 100, 50));
        self::assertSame([1, 5, 6, 2, 7, 3], NameGroups::pick($groups, 'x', 10, 6, 50));
        self::assertSame([1, 5, 6, 2, 7, 3, 4], NameGroups::pick($groups, 'x', 10, 100, 50));
    }

    public function testTheSearchedNameFillsUpFirstAndOnlyToItsShare(): void
    {
        $groups = ['a' => [1, 2, 3], 'b' => [4, 5, 6, 7], 'c' => [8, 9]];

        // Two pages each, then b up to three pages, then the others in turns.
        self::assertSame([1, 4, 8, 2, 5, 9, 6], NameGroups::pick($groups, 'b', 10, 7, 3));
        // b stays at its share although there is room.
        self::assertSame([1, 4, 8, 2, 5, 9, 6, 3], NameGroups::pick($groups, 'b', 10, 100, 3));
    }

    public function testNamesBeyondTheLimitAreLeftOut(): void
    {
        self::assertSame([1, 2], NameGroups::pick(['a' => [1], 'b' => [2], 'c' => [3]], 'c', 2, 100, 50));
        self::assertSame([], NameGroups::pick([], 'a', 2, 100, 50));
    }

    public function testANameMadeOfDigitsIsANameLikeAnyOther(): void
    {
        // PHP turns such a key into an integer.
        $groups = ['7' => [1, 2, 3], '42' => [4, 5, 6]];

        self::assertSame([1, 4, 2, 5, 6, 3], NameGroups::pick($groups, '42', 10, 100, 50));
        self::assertSame([42 => [4, 5], 7 => [1]], NameGroups::rows([4, 1, 5], [1 => '7', 4 => '42', 5 => '42'], 10));
    }

    public function testANameStandsWhereItsBestPageStands(): void
    {
        $names = [1 => 'a', 2 => 'b', 3 => 'a', 4 => 'c'];

        self::assertSame(['b' => [2], 'a' => [3, 1], 'c' => [4]], NameGroups::rows([2, 3, 4, 1], $names, 10));
        self::assertSame(['b' => [2], 'a' => [3, 1]], NameGroups::rows([2, 3, 4, 1], $names, 2));
    }
}
