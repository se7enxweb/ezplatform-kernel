<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine;

/**
 * Takes the ORDER BY part of a query apart, so that a query around it can sort by the same values.
 *
 * Projects can add Sort Clause Query Builders with any SQL. What is not understood for certain is not touched.
 *
 * @internal for internal use by Legacy Storage
 */
final class SortingParser
{
    private const QUOTED = '\'[^\']*+\'|"[^"]*+"|`[^`]*+`';

    /**
     * @param string[] $orderByParts
     * @param string[] $selectParts
     *
     * @return array<int, array{expression: string, direction: string, selected: bool}>|null
     *         "selected" expressions are names of columns the query returns; null if sorting cannot be taken apart
     */
    public static function parse(array $orderByParts, array $selectParts): ?array
    {
        $selectedNames = self::getSelectedNames($selectParts);
        if (null === $selectedNames) {
            return null;
        }

        $sorting = [];
        foreach ($orderByParts as $orderByPart) {
            // placeholders without a name depend on their position, escaping in strings on the database
            if (1 === preg_match('~[?\\\\]|--|/\*~', $orderByPart)) {
                return null;
            }

            $items = self::split($orderByPart);
            if (null === $items) {
                return null;
            }

            foreach ($items as $item) {
                preg_match('/^(.*?)(?:\s+(ASC|DESC))?$/is', $item, $matches);
                $expression = $matches[1];
                $selected = 1 === preg_match('/^(["`]?)(\w+)\1$/', $expression, $name)
                    && isset($selectedNames[strtolower($name[2])]);

                if (!$selected && !self::isIndependent($expression, $selectedNames)) {
                    return null;
                }

                $sorting[] = [
                    'expression' => $expression,
                    'direction' => strtoupper($matches[2] ?? 'ASC'),
                    'selected' => $selected,
                ];
            }
        }

        return $sorting;
    }

    /**
     * Check if the expression means the same in the SELECT part.
     *
     * @param array<string, true> $selectedNames
     */
    private static function isIndependent(string $expression, array $selectedNames): bool
    {
        // nothing, the number of a column, or an option of the sorting
        if (1 === preg_match('/^\d*$|\bNULLS\s+(?:FIRST|LAST)$|\bUSING\b[^)]*$/i', $expression)) {
            return false;
        }

        // names without a table, which are neither a function nor a parameter
        $withoutStrings = (string)preg_replace('/\'[^\']*+\'/', "''", $expression);
        preg_match_all('/(?<![\w.:])["`]?([a-z_]\w*+)["`]?(?!\s*[.(])/i', $withoutStrings, $matches);
        foreach ($matches[1] as $name) {
            if (isset($selectedNames[strtolower($name)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $selectParts
     *
     * @return array<string, true>|null names of returned columns, in lower case
     */
    private static function getSelectedNames(array $selectParts): ?array
    {
        $names = [];
        foreach ($selectParts as $selectPart) {
            $items = self::split($selectPart);
            if (null === $items) {
                return null;
            }

            foreach ($items as $item) {
                if (1 === preg_match('/(?:^|[\s.])["`]?(\w+)["`]?$/', $item, $matches)) {
                    $names[strtolower($matches[1])] = true;
                }
            }
        }

        return $names;
    }

    /**
     * Split a list at its commas, except for those within brackets and quotes.
     *
     * @return string[]|null null if brackets or quotes are not closed
     */
    private static function split(string $list): ?array
    {
        $pattern = sprintf(
            '/(?:[^,()\[\]\'"`]|%1$s|([(\[](?:[^()\[\]\'"`]|%1$s|(?1))*+[)\]]))++/',
            self::QUOTED
        );
        if (false === preg_match_all($pattern, $list, $matches) || implode(',', $matches[0]) !== $list) {
            return null;
        }

        return array_map('trim', $matches[0]);
    }
}
