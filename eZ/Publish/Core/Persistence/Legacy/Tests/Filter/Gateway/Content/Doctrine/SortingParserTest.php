<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine;

use eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\SortingParser;
use PHPUnit\Framework\TestCase;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\SortingParser
 */
final class SortingParserTest extends TestCase
{
    private const SELECT = [
        'content.id AS content_id',
        'location.priority',
        'COALESCE(a.first, a.second) custom_sort, a.third AS "Quoted"',
    ];

    /**
     * @dataProvider getSorting
     *
     * @param array<int, array{string, string, bool}> $expected
     */
    public function testParse(string $orderBy, array $expected): void
    {
        self::assertSame(
            array_map(
                static function (array $item): array {
                    return array_combine(['expression', 'direction', 'selected'], $item);
                },
                $expected
            ),
            SortingParser::parse([$orderBy], self::SELECT)
        );
    }

    public function getSorting(): iterable
    {
        yield 'column' => ['a.b DESC', [['a.b', 'DESC', false]]];
        yield 'column without a direction' => ['a.b', [['a.b', 'ASC', false]]];
        yield 'column without a table' => ['other desc', [['other', 'DESC', false]]];
        yield 'alias' => ['custom_sort ASC', [['custom_sort', 'ASC', true]]];
        yield 'quoted alias' => ['"Quoted" ASC', [['"Quoted"', 'ASC', true]]];
        yield 'name of a selected column' => ['priority ASC', [['priority', 'ASC', true]]];
        yield 'list' => ['a.b, a.c DESC', [['a.b', 'ASC', false], ['a.c', 'DESC', false]]];
        yield 'commas within brackets and quotes' => [
            "FIELD(a.b, 3, (1), 2) DESC, REPLACE(a.c, ',(', ''), ARRAY[a.d, a.e] ASC",
            [
                ['FIELD(a.b, 3, (1), 2)', 'DESC', false],
                ["REPLACE(a.c, ',(', '')", 'ASC', false],
                ['ARRAY[a.d, a.e]', 'ASC', false],
            ],
        ];
        yield 'names of selected columns which mean something else' => [
            "CASE WHEN a.priority = 'priority' AND b.x = :priority THEN 0 ELSE priority(a.b) END ASC",
            [["CASE WHEN a.priority = 'priority' AND b.x = :priority THEN 0 ELSE priority(a.b) END", 'ASC', false]],
        ];
    }

    /**
     * @dataProvider getSortingWhichCannotBeTakenApart
     */
    public function testParseReturnsNull(string $orderBy): void
    {
        self::assertNull(SortingParser::parse(['a.b ASC', $orderBy], self::SELECT));
    }

    public function getSortingWhichCannotBeTakenApart(): iterable
    {
        yield 'alias within an expression' => ['custom_sort + 1 ASC'];
        yield 'alias within a function' => ['LOWER(custom_sort) ASC'];
        yield 'quoted alias within a function' => ['LOWER("Quoted") ASC'];
        yield 'alias within an item of a list' => ['a.c, LOWER(custom_sort) ASC'];
        yield 'number of a column' => ['2 DESC'];
        yield 'place of empty values' => ['a.c DESC NULLS LAST'];
        yield 'placeholder without a name' => ['a.c = ? ASC'];
        yield 'escaping within a string' => ["REPLACE(a.c, '\\'', '') ASC"];
        yield 'open bracket' => ['LOWER(a.c ASC'];
        yield 'open quote' => ["a.c = ' ASC"];
        yield 'empty item' => ['a.c, , a.d ASC'];
    }

    public function testParseNothing(): void
    {
        self::assertSame([], SortingParser::parse([], self::SELECT));
    }
}
