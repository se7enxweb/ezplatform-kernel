<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine;

use Doctrine\DBAL\Logging\DebugStack;
use eZ\Publish\API\Repository\Values\Content\Query;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\API\Repository\Values\Content\Query\SortClause;
use eZ\Publish\Core\Persistence\Legacy\Filter\CriterionQueryBuilder;
use eZ\Publish\Core\Persistence\Legacy\Filter\CriterionVisitor;
use eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\DoctrineGateway;
use eZ\Publish\Core\Persistence\Legacy\Filter\SortClauseQueryBuilder;
use eZ\Publish\Core\Persistence\Legacy\Filter\SortClauseVisitor;
use eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine\Stub\CustomSortClause;
use eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine\Stub\CustomSortClauseQueryBuilder;
use eZ\Publish\Core\Persistence\Legacy\Tests\TestCase;
use eZ\Publish\Core\Repository\Values\Content\VersionInfo;
use eZ\Publish\SPI\Repository\Values\Filter\FilteringCriterion;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\DoctrineGateway
 */
final class DoctrineGatewayTest extends TestCase
{
    private const CONTENT_TYPE_ID = 9999;

    /** The database returns items in the order of their creation or their IDs, if it is not told to sort. */
    private const CONTENT_IDS = [1007, 1002, 1011, 1005, 1001, 1010, 1003, 1012, 1008, 1004, 1009, 1006];

    /** @var array<int, array<string, array>> values to sort by, per Content ID; Locations have several */
    private $values = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->insertSharedDatabaseFixture();
        $this->getDatabaseConnection()->insert('ezcontentclass', [
            'id' => self::CONTENT_TYPE_ID,
            'version' => 0,
            'identifier' => 'sorted_item',
        ]);
        foreach (self::CONTENT_IDS as $position => $contentId) {
            $this->insertContent($position, $contentId);
        }
    }

    /**
     * @dataProvider getSortClauses
     *
     * @param array<string, string> $sorting names of values mapped to directions
     * @param \eZ\Publish\SPI\Repository\Values\Filter\FilteringSortClause[] $sortClauses
     */
    public function testFindSortsAllPages(array $sorting, array $sortClauses): void
    {
        $this->skipUnlessPostgreSql();

        $gateway = $this->createGateway();
        $criterion = new Criterion\ContentTypeId([self::CONTENT_TYPE_ID]);
        $expectedIds = $this->sortContentIds($sorting);

        self::assertSame(count($expectedIds), $gateway->count($criterion));
        self::assertSame($expectedIds, $this->findIds($gateway, $criterion, $sortClauses, 0, 0));

        foreach ([1, 5] as $limit) {
            $ids = [];
            for ($offset = 0; $offset < count($expectedIds); $offset += $limit) {
                $page = $this->findIds($gateway, $criterion, $sortClauses, $limit, $offset);
                self::assertLessThanOrEqual($limit, count($page));
                $ids = array_merge($ids, $page);
            }
            self::assertSame($expectedIds, $ids, "Pages of {$limit} do not add up to the whole list");
        }
    }

    public function getSortClauses(): iterable
    {
        yield 'none' => [[], []];

        foreach ([Query::SORT_ASC => 'ASC', Query::SORT_DESC => 'DESC'] as $direction => $name) {
            $sortClauses = [
                'id' => new SortClause\ContentId($direction),
                'name' => new SortClause\ContentName($direction),
                'modified' => new SortClause\DateModified($direction),
                'published' => new SortClause\DatePublished($direction),
                'section_identifier' => new SortClause\SectionIdentifier($direction),
                'section_name' => new SortClause\SectionName($direction),
                'depth' => new SortClause\Location\Depth($direction),
                'node_id' => new SortClause\Location\Id($direction),
                'path' => new SortClause\Location\Path($direction),
                'priority' => new SortClause\Location\Priority($direction),
                'visibility' => new SortClause\Location\Visibility($direction),
            ];
            foreach ($sortClauses as $value => $sortClause) {
                yield "{$value} {$name}" => [[$value => $name], [$sortClause]];
            }

            yield "section_name {$name}, priority DESC, id DESC" => [
                ['section_name' => $name, 'priority' => 'DESC', 'id' => 'DESC'],
                [
                    $sortClauses['section_name'],
                    new SortClause\Location\Priority(Query::SORT_DESC),
                    new SortClause\ContentId(Query::SORT_DESC),
                ],
            ];
            yield "custom, own column {$name}" => [
                ['sort_field' => $name],
                [new CustomSortClause('location.sort_field', $direction)],
            ];
            yield "custom, selected column {$name}" => [
                ['sort_field' => $name],
                [new CustomSortClause('location.sort_field', $direction, 'location.sort_field')],
            ];
            yield "custom, alias of a selected column {$name}" => [
                ['sort_field' => $name],
                [new CustomSortClause('custom_sort', $direction, 'location.sort_field AS custom_sort')],
            ];
            yield "custom, name of a selected column {$name}" => [
                ['sort_field' => $name],
                [new CustomSortClause('sort_field', $direction, 'location.sort_field')],
            ];
            yield "custom, list of columns {$name}" => [
                ['section_name' => 'DESC', 'sort_field' => 'ASC', 'priority' => $name],
                [
                    new SortClause\SectionName(Query::SORT_DESC),
                    new CustomSortClause('COALESCE(location.sort_field, 0), location.priority', $direction),
                ],
            ];
            yield "custom, list of columns with a direction {$name}" => [
                ['sort_field' => 'DESC', 'priority' => $name],
                [new CustomSortClause('location.sort_field DESC, location.priority', $direction)],
            ];
            yield "custom, condition {$name}" => [
                ['high_priority' => $name],
                [new CustomSortClause('location.priority > 5', $direction)],
            ];
        }
    }

    /**
     * Only PostgreSQL loses the order of a subquery. Every other database gets the same query as ever.
     */
    public function testFindKeepsQueryOfOtherDatabases(): void
    {
        $connection = $this->getDatabaseConnection();
        if ('postgresql' === $connection->getDatabasePlatform()->getName()) {
            self::markTestSkipped('PostgreSQL sorts in the outer query');
        }

        $logger = new DebugStack();
        $connection->getConfiguration()->setSQLLogger($logger);
        $this->findIds(
            $this->createGateway(),
            new Criterion\ContentTypeId([self::CONTENT_TYPE_ID]),
            [new SortClause\Location\Priority(Query::SORT_DESC)],
            0,
            0
        );
        $connection->getConfiguration()->setSQLLogger(null);

        self::assertSame(
            'SELECT DISTINCT content_id, content_type_id, content_current_version, content_initial_language_id, '
                . 'content_language_mask, content_modified, content_name, content_owner_id, content_published, '
                . 'content_remote_id, content_section_id, content_status, content_is_hidden, content_version_id, '
                . 'content_version_no, content_version_creator_id, content_version_created, content_version_modified, '
                . 'content_version_status, content_version_language_mask, content_version_initial_language_id, '
                . 'content_main_location_id'
                . ' FROM (SELECT DISTINCT content.id AS content_id, content.contentclass_id AS content_type_id, '
                . 'content.current_version AS content_current_version, '
                . 'content.initial_language_id AS content_initial_language_id, '
                . 'content.language_mask AS content_language_mask, content.modified AS content_modified, '
                . 'content.name AS content_name, content.owner_id AS content_owner_id, '
                . 'content.published AS content_published, content.remote_id AS content_remote_id, '
                . 'content.section_id AS content_section_id, content.status AS content_status, '
                . 'content.is_hidden AS content_is_hidden, version.id AS content_version_id, '
                . 'version.version AS content_version_no, version.creator_id AS content_version_creator_id, '
                . 'version.created AS content_version_created, version.modified AS content_version_modified, '
                . 'version.status AS content_version_status, version.language_mask AS content_version_language_mask, '
                . 'version.initial_language_id AS content_version_initial_language_id, '
                . 'main_location.main_node_id AS content_main_location_id, location.priority'
                . ' FROM ezcontentobject content'
                . ' INNER JOIN ezcontentobject_version version ON (content.id = version.contentobject_id) AND (content.current_version = version.version) AND (version.status = :dcValue1)'
                . ' LEFT JOIN ezcontentobject_tree main_location ON (content.id = main_location.contentobject_id) AND (main_location.main_node_id = main_location.node_id)'
                . ' INNER JOIN ezcontentclass content_type ON content.contentclass_id = content_type.id AND content_type.version = 0'
                . ' INNER JOIN ezcontentobject_tree location ON content.id = location.contentobject_id'
                . ' WHERE (content_type.id IN (:dcValue2)) AND (content.status = :dcValue3)'
                . ' ORDER BY location.priority DESC) wrapped',
            end($logger->queries)['sql']
        );
    }

    /**
     * Sorting which cannot be moved to the outer query stays where it is: the items are found as before, without
     * an error.
     *
     * @dataProvider getSortingWhichCannotBeMoved
     */
    public function testFindWithSortingWhichCannotBeMoved(CustomSortClause $sortClause): void
    {
        $this->skipUnlessPostgreSql();

        $gateway = $this->createGateway();
        $criterion = new Criterion\ContentTypeId([self::CONTENT_TYPE_ID]);

        $ids = $this->findIds($gateway, $criterion, [$sortClause], 0, 0);
        self::assertCount(count(self::CONTENT_IDS), $ids);
        self::assertEqualsCanonicalizing(self::CONTENT_IDS, $ids);
        self::assertCount(5, $this->findIds($gateway, $criterion, [$sortClause], 5, 5));
    }

    public function getSortingWhichCannotBeMoved(): iterable
    {
        yield 'number of a column' => [new CustomSortClause('1', Query::SORT_DESC)];
        yield 'place of empty values' => [
            new CustomSortClause('location.sort_field DESC NULLS LAST, content.id', Query::SORT_ASC, 'location.sort_field'),
        ];
    }

    /**
     * Only the Locations which match the criterion count.
     */
    public function testFindSortsByMatchedLocations(): void
    {
        $this->skipUnlessPostgreSql();

        $gateway = $this->createGateway();
        $criterion = new Criterion\LogicalAnd([
            new Criterion\ContentTypeId([self::CONTENT_TYPE_ID]),
            new Criterion\ParentLocationId(5),
        ]);
        $ids = array_keys(array_filter(
            $this->values,
            static function (array $values): bool {
                return isset($values['priority'][1]);
            }
        ));
        $priorities = [];
        foreach ($ids as $id) {
            $priorities[$id] = $this->values[$id]['priority'][1];
        }
        ksort($priorities);
        asort($priorities);

        self::assertSame(count($ids), $gateway->count($criterion));
        self::assertSame(
            array_keys($priorities),
            $this->findIds($gateway, $criterion, [new SortClause\Location\Priority(Query::SORT_ASC)], 0, 0)
        );
    }

    private function skipUnlessPostgreSql(): void
    {
        if ('postgresql' !== $this->getDatabaseConnection()->getDatabasePlatform()->getName()) {
            self::markTestSkipped('Only PostgreSQL sorts in the outer query');
        }
    }

    private function createGateway(): DoctrineGateway
    {
        $criterionVisitor = new CriterionVisitor([]);
        $criterionVisitor->setCriterionQueryBuilders([
            new CriterionQueryBuilder\LogicalAndQueryBuilder($criterionVisitor),
            new CriterionQueryBuilder\Content\Type\IdQueryBuilder(),
            new CriterionQueryBuilder\Location\ParentLocationIdQueryBuilder(),
        ]);

        return new DoctrineGateway(
            $this->getDatabaseConnection(),
            $criterionVisitor,
            new SortClauseVisitor([
                new SortClauseQueryBuilder\Content\IdSortClauseQueryBuilder(),
                new SortClauseQueryBuilder\Content\NameSortClauseQueryBuilder(),
                new SortClauseQueryBuilder\Content\DateModifiedSortClauseQueryBuilder(),
                new SortClauseQueryBuilder\Content\DatePublishedSortClauseQueryBuilder(),
                new SortClauseQueryBuilder\Content\SectionIdentifierSortClauseQueryBuilder(),
                new SortClauseQueryBuilder\Content\SectionNameSortClauseQueryBuilder(),
                new SortClauseQueryBuilder\Location\DepthQueryBuilder(),
                new SortClauseQueryBuilder\Location\IdQueryBuilder(),
                new SortClauseQueryBuilder\Location\PathQueryBuilder(),
                new SortClauseQueryBuilder\Location\PriorityQueryBuilder(),
                new SortClauseQueryBuilder\Location\VisibilityQueryBuilder(),
                new CustomSortClauseQueryBuilder(),
            ])
        );
    }

    /**
     * @return int[]
     */
    private function findIds(
        DoctrineGateway $gateway,
        FilteringCriterion $criterion,
        array $sortClauses,
        int $limit,
        int $offset
    ): array {
        $ids = [];
        foreach ($gateway->find($criterion, $sortClauses, $limit, $offset) as $row) {
            $ids[] = (int)$row['content_id'];
        }

        return $ids;
    }

    /**
     * @return int[]
     */
    private function sortContentIds(array $sorting): array
    {
        $ids = self::CONTENT_IDS;
        usort($ids, function (int $first, int $second) use ($sorting): int {
            foreach ($sorting as $name => $direction) {
                $a = $this->values[$first][$name];
                $b = $this->values[$second][$name];
                $result = 'ASC' === $direction ? min($a) <=> min($b) : max($b) <=> max($a);
                if (0 !== $result) {
                    return $result;
                }
            }

            return $first <=> $second;
        });

        return $ids;
    }

    /**
     * Insert an item; every third one has a second Location with a different priority, depth, path and visibility.
     */
    private function insertContent(int $position, int $contentId): void
    {
        $connection = $this->getDatabaseConnection();
        $sections = [1 => ['standard', 'Standard'], 2 => ['users', 'Users'], 3 => ['media', 'Media']];
        $sectionId = $position % 3 + 1;
        $values = [
            'id' => [$contentId],
            'name' => [sprintf('Item %d', $position % 4)],
            'modified' => [1000 + $position % 5],
            'published' => [2000 - $position % 6],
            'section_identifier' => [$sections[$sectionId][0]],
            'section_name' => [$sections[$sectionId][1]],
        ];

        $connection->insert('ezcontentobject', [
            'id' => $contentId,
            'contentclass_id' => self::CONTENT_TYPE_ID,
            'current_version' => 1,
            'initial_language_id' => 2,
            'language_mask' => 2,
            'modified' => $values['modified'][0],
            'name' => $values['name'][0],
            'owner_id' => 14,
            'published' => $values['published'][0],
            'remote_id' => "item-{$contentId}",
            'section_id' => $sectionId,
            'status' => 1,
        ]);
        $connection->insert('ezcontentobject_version', [
            'id' => $contentId,
            'contentobject_id' => $contentId,
            'version' => 1,
            'status' => VersionInfo::STATUS_PUBLISHED,
            'initial_language_id' => 2,
            'language_mask' => 2,
        ]);

        $mainLocationId = 5000 - $contentId;
        $locations = [
            [
                'node_id' => $mainLocationId,
                'parent_node_id' => 2,
                'depth' => 2,
                'path_string' => "/1/2/{$mainLocationId}/",
                'priority' => $position % 7,
                'sort_field' => $position % 8,
                'is_invisible' => (int)(0 === $position % 4),
            ],
        ];
        if (0 === $position % 3) {
            $locationId = 7000 + $contentId;
            $locations[] = [
                'node_id' => $locationId,
                'parent_node_id' => 5,
                'depth' => 3,
                'path_string' => "/1/5/{$locationId}/",
                'priority' => 9 - $position,
                'sort_field' => 9 - $position % 5,
                'is_invisible' => (int)(0 !== $position % 4),
            ];
        }
        foreach ($locations as $location) {
            $connection->insert('ezcontentobject_tree', $location + [
                'contentobject_id' => $contentId,
                'contentobject_version' => 1,
                'main_node_id' => $mainLocationId,
                'remote_id' => "location-{$location['node_id']}",
            ]);
            $values['depth'][] = $location['depth'];
            $values['node_id'][] = $location['node_id'];
            $values['path'][] = $location['path_string'];
            $values['priority'][] = $location['priority'];
            $values['sort_field'][] = $location['sort_field'];
            $values['visibility'][] = $location['is_invisible'];
            $values['high_priority'][] = $location['priority'] > 5;
        }

        $this->values[$contentId] = $values;
    }
}
