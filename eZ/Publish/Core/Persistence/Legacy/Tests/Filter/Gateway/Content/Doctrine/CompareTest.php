<?php

declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine;

use Doctrine\DBAL\Logging\DebugStack;
use eZ\Publish\API\Repository\Values\Content\Query;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\API\Repository\Values\Content\Query\SortClause;
use eZ\Publish\Core\Persistence\Legacy\Filter\CriterionQueryBuilder as CQB;
use eZ\Publish\Core\Persistence\Legacy\Filter\CriterionVisitor;
use eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\DoctrineGateway;
use eZ\Publish\Core\Persistence\Legacy\Filter\SortClauseQueryBuilder as SQB;
use eZ\Publish\Core\Persistence\Legacy\Filter\SortClauseVisitor;
use eZ\Publish\Core\Persistence\Legacy\Tests\TestCase;

/** Temporary: the previous and the corrected gateway side by side. */
final class CompareTest extends TestCase
{
    private const SORT = [
        'id' => SortClause\ContentId::class,
        'name' => SortClause\ContentName::class,
        'modified' => SortClause\DateModified::class,
        'published' => SortClause\DatePublished::class,
        'section identifier' => SortClause\SectionIdentifier::class,
        'section name' => SortClause\SectionName::class,
        'depth' => SortClause\Location\Depth::class,
        'location id' => SortClause\Location\Id::class,
        'path' => SortClause\Location\Path::class,
        'priority' => SortClause\Location\Priority::class,
        'visibility' => SortClause\Location\Visibility::class,
    ];

    private function gateways(): array
    {
        $visitor = new CriterionVisitor([]);
        $visitor->setCriterionQueryBuilders([
            new CQB\LogicalAndQueryBuilder($visitor),
            new CQB\LogicalOrQueryBuilder($visitor),
            new CQB\LogicalNotQueryBuilder($visitor),
            new CQB\MatchAllQueryBuilder(),
            new CQB\MatchNoneQueryBuilder(),
            new CQB\Content\Type\IdQueryBuilder(),
            new CQB\Content\Section\IdQueryBuilder(),
            new CQB\Content\ContentIdQueryBuilder(),
            new CQB\Content\LanguageCodeQueryBuilder(),
            new CQB\Location\ParentLocationIdQueryBuilder(),
            new CQB\Location\SubtreeQueryBuilder(),
            new CQB\Location\VisibilityQueryBuilder(),
            new CQB\Location\IsMainLocationQueryBuilder(),
            new CQB\Location\PriorityQueryBuilder(),
        ]);
        $sorter = new SortClauseVisitor([
            new SQB\Content\IdSortClauseQueryBuilder(),
            new SQB\Content\NameSortClauseQueryBuilder(),
            new SQB\Content\DateModifiedSortClauseQueryBuilder(),
            new SQB\Content\DatePublishedSortClauseQueryBuilder(),
            new SQB\Content\SectionIdentifierSortClauseQueryBuilder(),
            new SQB\Content\SectionNameSortClauseQueryBuilder(),
            new SQB\Location\DepthQueryBuilder(),
            new SQB\Location\IdQueryBuilder(),
            new SQB\Location\PathQueryBuilder(),
            new SQB\Location\PriorityQueryBuilder(),
            new SQB\Location\VisibilityQueryBuilder(),
        ]);
        $connection = $this->getDatabaseConnection();

        return [
            new PreviousGateway($connection, $visitor, $sorter),
            new DoctrineGateway($connection, $visitor, $sorter),
            new EverywhereGateway($connection, $visitor, $sorter),
        ];
    }

    private function ids($gateway, $criterion, array $sort, int $limit = 0, int $offset = 0): array
    {
        $ids = [];
        foreach ($gateway->find($criterion, $sort, $limit, $offset) as $row) {
            $ids[] = (int)$row['content_id'];
        }

        return $ids;
    }

    /** Values repeat often; every third item has a second Location, every tenth item none. */
    private function insertItems(int $count): void
    {
        $connection = $this->getDatabaseConnection();
        $rows = ['ezcontentobject' => [], 'ezcontentobject_version' => [], 'ezcontentobject_tree' => []];
        $flush = static function () use (&$rows, $connection): void {
            foreach ($rows as $table => $values) {
                if ([] !== $values) {
                    $connection->executeStatement(
                        "INSERT INTO {$table} (" . implode(', ', array_keys($values[0])) . ') VALUES '
                        . implode(', ', array_map(static function (array $row): string {
                            return '(' . implode(', ', array_map(static function ($value): string {
                                return is_int($value) ? (string)$value : "'{$value}'";
                            }, $row)) . ')';
                        }, $values))
                    );
                    $rows[$table] = [];
                }
            }
        };
        $connection->beginTransaction();
        foreach ([9990, 9991, 9992] as $typeId) {
            $connection->insert('ezcontentclass', ['id' => $typeId, 'version' => 0, 'identifier' => "type_{$typeId}"]);
        }
        mt_srand(7);
        $ids = range(100001, 100000 + $count);
        for ($i = $count - 1; $i > 0; --$i) {
            $j = mt_rand(0, $i);
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        }
        foreach ($ids as $n => $id) {
            $rows['ezcontentobject'][] = [
                'id' => $id, 'contentclass_id' => 9990 + $n % 3, 'current_version' => 1, 'initial_language_id' => 2,
                'language_mask' => 2, 'modified' => mt_rand(1, (int)($count / 4)), 'name' => 'Item ' . mt_rand(1000, 1000 + (int)($count / 4)),
                'owner_id' => 14, 'published' => mt_rand(1, (int)($count / 4)), 'remote_id' => "i{$id}", 'section_id' => mt_rand(1, 5), 'status' => 1,
            ];
            $rows['ezcontentobject_version'][] = [
                'id' => $id, 'contentobject_id' => $id, 'version' => 1, 'status' => 1, 'initial_language_id' => 2,
                'language_mask' => 2, 'created' => 1, 'modified' => 1, 'creator_id' => 14, 'user_id' => 14,
            ];
            $main = 700000 - $id;
            $locations = 0 === $n % 10 ? [] : [[$main, 2, 2, "/1/2/{$main}/"]];
            if (0 !== $n % 10 && 0 === $n % 3) {
                $second = $id + 800000;
                $locations[] = [$second, 5, 3, "/1/5/43/{$second}/"];
            }
            foreach ($locations as [$node, $parent, $depth, $path]) {
                $rows['ezcontentobject_tree'][] = [
                    'node_id' => $node, 'parent_node_id' => $parent, 'depth' => $depth, 'path_string' => $path,
                    'main_node_id' => $main, 'contentobject_id' => $id, 'contentobject_version' => 1,
                    'priority' => mt_rand(0, 40), 'is_invisible' => mt_rand(0, 1), 'is_hidden' => 0, 'remote_id' => "l{$node}",
                ];
            }
            if (0 === $n % 500) {
                $flush();
            }
        }
        $flush();
        $connection->commit();
        $platform = $connection->getDatabasePlatform()->getName();
        // SQLite would keep a table of its own, which the import of the schema for the next test cannot read
        foreach ('sqlite' === $platform ? [] : array_keys($rows) as $table) {
            $connection->executeQuery(('mysql' === $platform ? 'ANALYZE TABLE ' : 'ANALYZE ') . $table)->fetchAll();
        }
    }

    public function testCompare(): void
    {
        $this->insertSharedDatabaseFixture();
        $this->insertItems(180);
        [$previous, $corrected] = $this->gateways();
        $type = new Criterion\ContentTypeId([9990, 9991, 9992]);
        $criteria = [
            'all' => new Criterion\MatchAll(),
            'none' => new Criterion\MatchNone(),
            'type' => new Criterion\ContentTypeId([9990]),
            'section' => new Criterion\LogicalAnd([$type, new Criterion\SectionId([1, 2])]),
            'language' => new Criterion\LogicalAnd([$type, new Criterion\LanguageCode(['eng-US'], true)]),
            'not' => new Criterion\LogicalAnd([$type, new Criterion\LogicalNot(new Criterion\SectionId([1]))]),
            'parent' => new Criterion\ParentLocationId([5]),
            'parents' => new Criterion\ParentLocationId([2, 5]),
            'subtree' => new Criterion\Subtree('/1/2/'),
            'visible' => new Criterion\LogicalAnd([$type, new Criterion\Visibility(Criterion\Visibility::VISIBLE)]),
            'second locations' => new Criterion\Location\IsMainLocation(Criterion\Location\IsMainLocation::NOT_MAIN),
            'priority' => new Criterion\Location\Priority(Criterion\Operator::GT, 10),
            'or' => new Criterion\LogicalOr([new Criterion\ContentTypeId([9991]), new Criterion\ParentLocationId([5])]),
        ];

        $connection = $this->getDatabaseConnection();
        $isPostgreSql = 'postgresql' === $connection->getDatabasePlatform()->getName();
        $sameQuery = 0;
        $wrongOrder = $wrongPages = $wrongPagesWithId = [];
        $faults = [];
        $compared = $pages = $previousOrder = $previousPages = 0;
        $countDiffers = [];
        foreach ($criteria as $criterionName => $criterion) {
            $total = $corrected->count($criterion);
            self::assertSame($previous->count($criterion), $total);
            self::assertSame('none' === $criterionName, 0 === $total, "{$criterionName}: {$total} items");
            printf("%s: %d items\n", $criterionName, $total);
            foreach (['' => null] + self::SORT as $sortName => $class) {
                foreach (null === $class ? [''] : [Query::SORT_ASC, Query::SORT_DESC] as $direction) {
                    $sort = null === $class ? [] : [new $class($direction)];
                    $name = trim("{$criterionName} / {$sortName} {$direction}");
                    $queries = [];
                    foreach ([$previous, $corrected] as $gateway) {
                        $connection->getConfiguration()->setSQLLogger($logger = new DebugStack());
                        $lists[(int)($gateway === $corrected)] = $this->ids($gateway, $criterion, $sort, 7, 7);
                        $query = end($logger->queries);
                        $queries[] = [$query['sql'], $query['params'], $query['types']];
                    }
                    $connection->getConfiguration()->setSQLLogger(null);
                    $sameQuery += (int)($queries[0] === $queries[1]);
                    $before = $this->ids($previous, $criterion, $sort);
                    $after = $this->ids($corrected, $criterion, $sort);
                    $withId = array_merge($sort, [new SortClause\ContentId(Query::SORT_ASC)]);
                    $beforeWithId = $this->ids($previous, $criterion, $withId);
                    $walkedWithId = [];
                    ++$compared;
                    $a = $before;
                    $b = $after;
                    sort($a);
                    sort($b);
                    if ($a !== $b || count(array_unique($b)) !== count($b)) {
                        $faults[] = "{$name}: other items";
                    }
                    if (count($after) !== $total) {
                        $countDiffers[] = sprintf('%s: count %d, list before %d, after %d', $name, $total, count($before), count($after));
                    }
                    $walked = $walkedBefore = [];
                    for ($offset = 0; $offset < count($after); $offset += 7) {
                        $walked = array_merge($walked, $this->ids($corrected, $criterion, $sort, 7, $offset));
                        $walkedBefore = array_merge($walkedBefore, $this->ids($previous, $criterion, $sort, 7, $offset));
                        $walkedWithId = array_merge($walkedWithId, $this->ids($previous, $criterion, $withId, 7, $offset));
                        ++$pages;
                    }
                    if ($walked !== $after) {
                        $faults[] = "{$name}: pages differ from the list";
                    }
                    $sameSequence = $walkedBefore === $before;
                    sort($walkedBefore);
                    if ($walkedBefore !== $a) {
                        ++$previousPages;
                        $wrongPages[] = $name . ' (' . count(array_diff($a, $walkedBefore)) . ' of ' . count($a) . ' items missing)';
                    } elseif (!$sameSequence) {
                        $otherSequence[] = $name;
                    }
                    if ($walkedWithId !== $beforeWithId) {
                        $wrongPagesWithId[] = $name;
                    }
                    if (null !== $class) {
                        if (!$this->isSorted($sortName, $direction, $before, $criterionName)) {
                            ++$previousOrder;
                            $wrongOrder[] = $name;
                        }
                        if (!$this->isSorted($sortName, $direction, $after, $criterionName)) {
                            $faults[] = "{$name}: not sorted";
                        }
                    }
                }
            }
        }
        printf(
            "\n%d lists and %d pages compared; before: %d lists in the wrong order, %d whose pages repeat or miss items\n",
            $compared,
            $pages,
            $previousOrder,
            $previousPages
        );
        printf("count differs from the list (before and after) in %d lists:\n  %s\n", count($countDiffers), implode("\n  ", array_slice($countDiffers, 0, 12)));
        printf("the same query, parameters included: %d of %d lists\n", $sameQuery, $compared);
        $show = static function (string $title, array $names): void {
            $unsorted = array_values(array_filter($names, static function (string $name): bool {
                return 1 === preg_match('~ /( \(|$)~', $name);
            }));
            printf("%s: %d, of these without sorting %d\n  %s\n", $title, count($names), count($unsorted), implode("\n  ", $names));
        };
        $show('before, wrong order', $wrongOrder);
        $show('before, pages repeat or miss items', $wrongPages);
        $show('before, pages have all items in another sequence than the list', $otherSequence ?? []);
        $show('before with the ID as last sort key, pages differ from the list', $wrongPagesWithId);
        printf("faults of the present query:\n  %s\n", implode("\n  ", $faults));
        if ($isPostgreSql) {
            self::assertSame([], $faults);
        } else {
            self::assertSame($compared, $sameQuery);
        }
    }

    /** Only for values which do not depend on the Locations matched, or for criteria without Locations. */
    private function isSorted(string $sortName, string $direction, array $ids, string $criterionName): bool
    {
        $columns = [
            'id' => 'c.id', 'name' => 'c.name', 'modified' => 'c.modified', 'published' => 'c.published',
            'section identifier' => 's.identifier', 'section name' => 's.name', 'depth' => 't.depth',
            'location id' => 't.node_id', 'path' => 't.path_string', 'priority' => 't.priority', 'visibility' => 't.is_invisible',
        ];
        $column = $columns[$sortName];
        if ('t' === $column[0] && !in_array($criterionName, ['all', 'type', 'section', 'language', 'not', 'parents'], true)) {
            return true;
        }
        $function = Query::SORT_ASC === $direction ? 'MIN' : 'MAX';
        $values = [];
        // the rank comes from the database, so that its own collation counts
        $sql = "SELECT c.id, {$function}({$column}) AS v FROM ezcontentobject c JOIN ezsection s ON s.id = c.section_id"
            . ('t' === $column[0] ? ' JOIN ezcontentobject_tree t ON t.contentobject_id = c.id' : '')
            . " GROUP BY c.id ORDER BY {$function}({$column})";
        $rank = 0;
        $last = null;
        foreach ($this->getDatabaseConnection()->executeQuery($sql)->fetchAll() as $row) {
            if ($row['v'] !== $last) {
                ++$rank;
                $last = $row['v'];
            }
            $values[$row['id']] = $rank;
        }
        for ($i = 1; $i < count($ids); ++$i) {
            $difference = $values[$ids[$i]] - $values[$ids[$i - 1]];
            if (Query::SORT_ASC === $direction ? $difference < 0 : $difference > 0) {
                return false;
            }
        }

        return true;
    }

    public function testCost(): void
    {
        $this->insertSharedDatabaseFixture();
        $this->insertItems(20000);
        $connection = $this->getDatabaseConnection();
        [$previous, $corrected, $everywhere] = $this->gateways();
        $variants = 'postgresql' === $connection->getDatabasePlatform()->getName()
            ? ['before' => [$previous, false], 'after' => [$corrected, false]]
            : ['before' => [$previous, false], 'before with ID' => [$previous, true], 'sorted outside' => [$everywhere, false]];
        self::assertSame(20000, $corrected->count(new Criterion\ContentTypeId([9990, 9991, 9992])));
        printf("\n20000 items; milliseconds of the query for the items (median of 5): %s\n", implode(' -> ', array_keys($variants)));
        $types = new Criterion\ContentTypeId([9990, 9991, 9992]);
        foreach (['by type' => $types, 'by parent' => new Criterion\ParentLocationId([2, 5])] as $criterionName => $criterion) {
            foreach (['' => null] + self::SORT as $sortName => $class) {
                $line = [];
                foreach ([[25, 0], [25, 10000], [0, 0]] as [$limit, $offset]) {
                    $times = [];
                    foreach ($variants as [$gateway, $withId]) {
                        $logger = new DebugStack();
                        $connection->getConfiguration()->setSQLLogger($logger);
                        $this->ids($gateway, $criterion, array_merge(null === $class ? [] : [new $class(Query::SORT_ASC)], $withId ? [new SortClause\ContentId(Query::SORT_ASC)] : []), $limit, $offset);
                        $connection->getConfiguration()->setSQLLogger(null);
                        $query = end($logger->queries);
                        $runs = [];
                        for ($i = 0; $i < 5; ++$i) {
                            $start = microtime(true);
                            $connection->executeQuery($query['sql'], $query['params'], $query['types'])->fetchAll();
                            $runs[] = (microtime(true) - $start) * 1000;
                        }
                        sort($runs);
                        $times[] = sprintf('%.0f', $runs[2]);
                    }
                    $line[] = sprintf('%s: %s', $limit > 0 ? "{$limit} from {$offset}" : 'all', implode(' -> ', $times));
                }
                printf("  %-10s %-19s %s\n", $criterionName, $sortName ?: '(no sorting)', implode(' | ', $line));
            }
        }
        foreach ([$previous, $corrected] as $i => $gateway) {
            $start = microtime(true);
            $this->ids($gateway, $types, [new SortClause\ContentName()], 25, 0);
            printf("  whole call for one page of 25, %s: %.0f ms\n", 0 === $i ? 'before' : 'after', (microtime(true) - $start) * 1000);
        }
        self::assertTrue(true);
    }
}
