<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\API\Repository\Tests\Filtering;

use function array_map;
use function count;
use eZ\Publish\API\Repository\Values\Content\Content;
use eZ\Publish\API\Repository\Values\Content\ContentList;
use eZ\Publish\API\Repository\Values\Content\Location;
use eZ\Publish\API\Repository\Values\Content\Query;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\API\Repository\Values\Content\Query\SortClause;
use eZ\Publish\API\Repository\Values\Content\Search\SearchHit;
use eZ\Publish\API\Repository\Values\Filter\Filter;
use eZ\Publish\API\Repository\Values\ObjectState\ObjectStateCreateStruct;
use eZ\Publish\API\Repository\Values\ObjectState\ObjectStateGroupCreateStruct;
use eZ\Publish\Core\FieldType\Keyword;
use eZ\Publish\SPI\Repository\Values\Filter\FilteringSortClause;
use IteratorAggregate;
use function sprintf;

/**
 * @internal
 */
final class ContentFilteringTest extends BaseRepositoryFilteringTestCase
{
    /**
     * Test that special cases of Location Sort Clauses are working correctly.
     *
     * Content can have multiple Locations, so we need to check if the list of results
     * doesn't contain duplicates.
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\ForbiddenException
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException
     * @throws \eZ\Publish\API\Repository\Exceptions\UnauthorizedException
     */
    public function testFindWithLocationSortClauses(): void
    {
        $repository = $this->getRepository(false);
        $locationService = $repository->getLocationService();
        $contentService = $repository->getContentService();

        $this->contentProvider->createSharedContentStructure();

        // sanity check
        $locations = $locationService->loadLocations(
            $contentService->loadContentInfoByRemoteId(
                TestContentProvider::CONTENT_REMOTE_IDS['folder2']
            )
        );
        self::assertCount(2, $locations);
        [$location1, $location2] = $locations;
        self::assertNotEquals($location1->depth, $location2->depth);

        $sortClause = new SortClause\Location\Depth(Query::SORT_ASC);

        $filter = new Filter();
        $filter
            ->withCriterion(
                new Criterion\RemoteId(TestContentProvider::CONTENT_REMOTE_IDS['folder2'])
            )
            ->orWithCriterion(
                new Criterion\RemoteId(TestContentProvider::CONTENT_REMOTE_IDS['folder1'])
            )
            ->withSortClause(new SortClause\ContentName(Query::SORT_ASC))
            ->withSortClause($sortClause);

        $contentList = $contentService->find($filter);
        $this->assertFoundContentItemsByRemoteIds(
            $contentList,
            [
                TestContentProvider::CONTENT_REMOTE_IDS['folder1'],
                TestContentProvider::CONTENT_REMOTE_IDS['folder2'],
            ]
        );
    }

    /**
     * @throws \eZ\Publish\API\Repository\Exceptions\InvalidArgumentException
     * @throws \Exception
     */
    protected function compareWithSearchResults(Filter $filter, IteratorAggregate $filteredContentList): void
    {
        $query = $this->buildSearchQueryFromFilter($filter);
        $contentListFromSearch = $this->findUsingContentSearch($query);
        self::assertCount($contentListFromSearch->getTotalCount(), $filteredContentList);
        $filteredContentListIterator = $filteredContentList->getIterator();
        foreach ($contentListFromSearch as $pos => $expectedContentItem) {
            $this->assertContentItemEquals(
                $expectedContentItem,
                $filteredContentListIterator->offsetGet($pos),
                "Content items at the position {$pos} are not the same"
            );
        }
    }

    /**
     * @throws \eZ\Publish\API\Repository\Exceptions\InvalidArgumentException
     */
    protected function findUsingContentSearch(Query $query): ContentList
    {
        $repository = $this->getRepository(false);
        $searchService = $repository->getSearchService();
        $searchResults = $searchService->findContent($query);

        return new ContentList(
            $searchResults->totalCount,
            array_map(
                static function (SearchHit $searchHit) {
                    return $searchHit->valueObject;
                },
                $searchResults->searchHits
            )
        );
    }

    protected function getDefaultSortClause(): FilteringSortClause
    {
        return new SortClause\ContentId();
    }

    public function getFilterFactories(): iterable
    {
        yield from parent::getFilterFactories();

        yield 'Content remote ID for an item without any Location' => [
            static function (Content $parentFolder): Filter {
                return (new Filter())
                    ->withCriterion(
                        new Criterion\RemoteId(TestContentProvider::CONTENT_REMOTE_IDS['no-location'])
                    );
            },
            // expected total count
            1,
        ];
    }

    /**
     * The flag belongs to the content, so changing it makes no new version.
     */
    public function testAlwaysAvailableIsReadFromTheContent(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $folder = $this->createFolder(['eng-US' => 'Folder'], 2);

        foreach ([!$folder->contentInfo->alwaysAvailable, $folder->contentInfo->alwaysAvailable] as $alwaysAvailable) {
            $metadataUpdate = $contentService->newContentMetadataUpdateStruct();
            $metadataUpdate->alwaysAvailable = $alwaysAvailable;
            $changed = $contentService->updateContentMetadata($folder->contentInfo, $metadataUpdate);
            self::assertSame($alwaysAvailable, $changed->contentInfo->alwaysAvailable);

            $filter = (new Filter())
                ->withCriterion(new Criterion\ContentId($folder->id))
                ->andWithCriterion(new Criterion\LanguageCode(['ger-DE'], true));
            self::assertCount($alwaysAvailable ? 1 : 0, $contentService->find($filter, []));
        }
    }

    /**
     * Create Folder and sub-folders matching expected paginator page size (creates `$pageSize` * `$noOfPages` items).
     *
     * @param int $pageSize
     * @param int $noOfPages
     *
     * @return int parent Folder Location ID
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\ForbiddenException
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException
     * @throws \eZ\Publish\API\Repository\Exceptions\UnauthorizedException
     */
    private function createMultiplePagesOfContentItems(int $pageSize, int $noOfPages): int
    {
        $parentFolder = $this->createFolder(['eng-GB' => 'Parent Folder'], 2);
        $parentFolderMainLocationId = $parentFolder->contentInfo->mainLocationId;

        $noOfItems = $pageSize * $noOfPages;
        for ($itemNo = 1; $itemNo <= $noOfItems; ++$itemNo) {
            $this->createFolder(['eng-GB' => "Child no #{$itemNo}"], $parentFolderMainLocationId);
        }

        return $parentFolderMainLocationId;
    }

    /**
     * @throws \eZ\Publish\API\Repository\Exceptions\ForbiddenException
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException
     * @throws \eZ\Publish\API\Repository\Exceptions\UnauthorizedException
     */
    public function testPagination(): void
    {
        $pageSize = 10;
        $noOfPages = 4;
        $parentLocationId = $this->createMultiplePagesOfContentItems($pageSize, $noOfPages);

        $collectedContentIDs = [];
        $filter = new Filter(new Criterion\ParentLocationId($parentLocationId));
        for ($offset = 0; $offset < $noOfPages; $offset += $pageSize) {
            $filter->sliceBy($pageSize, 0);
            $contentList = $this->find($filter);

            // a total count reflects a total number of items, not a number of items on a current page
            self::assertSame($pageSize * $noOfPages, $contentList->getTotalCount());

            // an actual number of items on a current page
            self::assertCount($pageSize, $contentList);

            // check if results are not duplicated across multiple pages
            foreach ($contentList as $contentItem) {
                self::assertNotContains(
                    $contentItem->id,
                    $collectedContentIDs,
                    "Content item ID={$contentItem->id} exists on multiple pages"
                );
                $collectedContentIDs[] = $contentItem->id;
            }
        }
    }

    /**
     * @throws \eZ\Publish\API\Repository\Exceptions\ForbiddenException
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException
     * @throws \eZ\Publish\API\Repository\Exceptions\UnauthorizedException
     */
    public function testFindContentWithExternalStorageFields(): void
    {
        $repository = $this->getRepository();
        $contentService = $repository->getContentService();
        $contentTypeService = $repository->getContentTypeService();

        $blogType = $contentTypeService->loadContentTypeByIdentifier('blog');
        $contentCreate = $contentService->newContentCreateStruct($blogType, 'eng-GB');
        $contentCreate->setField('name', 'British Blog');
        $contentCreate->setField('tags', new Keyword\Value(['British', 'posts']));
        $contentDraft = $contentService->createContent($contentCreate);
        $contentService->publishVersion($contentDraft->getVersionInfo());

        $filter = new Filter(new Criterion\ContentTypeIdentifier('blog'));
        $contentList = $this->find($filter, []);

        self::assertSame(1, $contentList->getTotalCount());
        self::assertCount(1, $contentList);

        foreach ($contentList as $content) {
            $legacyLoadedContent = $contentService->loadContent($content->id, []);
            self::assertEquals($legacyLoadedContent, $content);
        }
    }

    /**
     * @dataProvider getDataForTestFindContentWithLocationCriterion
     *
     * @param string[] $expectedContentRemoteIds
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\ForbiddenException
     * @throws \eZ\Publish\API\Repository\Exceptions\NotFoundException
     * @throws \eZ\Publish\API\Repository\Exceptions\UnauthorizedException
     */
    public function testFindContentUsingLocationCriterion(
        callable $filterFactory,
        array $expectedContentRemoteIds
    ): void {
        $parentFolder = $this->contentProvider->createSharedContentStructure();
        $filter = $this->buildFilter($filterFactory, $parentFolder);
        $this->assertFoundContentItemsByRemoteIds(
            $this->find($filter, []),
            $expectedContentRemoteIds
        );
    }

    public function getDataForTestFindContentWithLocationCriterion(): iterable
    {
        yield 'Content items with secondary Location, sorted by Content ID' => [
            static function (Content $parentFolder): Filter {
                return (new Filter())
                    ->withCriterion(
                        new Criterion\Location\IsMainLocation(
                            Criterion\Location\IsMainLocation::NOT_MAIN
                        )
                    )
                    ->withSortClause(new SortClause\ContentId(Query::SORT_ASC));
            },
            [TestContentProvider::CONTENT_REMOTE_IDS['folder2']],
        ];

        yield 'Folders with Location, sorted by Content ID' => [
            static function (Content $parentFolder): Filter {
                return (new Filter())
                    ->withCriterion(
                        new Criterion\Location\IsMainLocation(
                            Criterion\Location\IsMainLocation::MAIN
                        )
                    )
                    ->andWithCriterion(
                        new Criterion\ParentLocationId($parentFolder->contentInfo->mainLocationId)
                    )
                    ->andWithCriterion(
                        new Criterion\ContentTypeIdentifier('folder')
                    )
                    ->withSortClause(new SortClause\ContentId(Query::SORT_ASC));
            },
            [
                TestContentProvider::CONTENT_REMOTE_IDS['folder1'],
                TestContentProvider::CONTENT_REMOTE_IDS['folder2'],
            ],
        ];
    }

    protected function assertFoundContentItemsByRemoteIds(
        iterable $list,
        array $expectedContentRemoteIds
    ): void {
        self::assertCount(count($expectedContentRemoteIds), $list);
        foreach ($list as $content) {
            /** @var \eZ\Publish\API\Repository\Values\Content\Content $content */
            self::assertContainsEquals(
                $content->contentInfo->remoteId,
                $expectedContentRemoteIds,
                sprintf(
                    'Content %d (%s) was not supposed to be found',
                    $content->id,
                    $content->contentInfo->remoteId
                )
            );
        }
    }

    /**
     * @dataProvider getListOfSupportedSortClauses
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\BadStateException
     */
    public function testFindWithSortClauses(string $sortClauseFQCN): void
    {
        $this->performAndAssertSimpleSortClauseQuery(new $sortClauseFQCN(Query::SORT_ASC));
        $this->performAndAssertSimpleSortClauseQuery(new $sortClauseFQCN(Query::SORT_DESC));
    }

    /**
     * Simple test to check each sort clause validity on a database integration level.
     *
     * Note: It should be expanded in the future to check validity of the sorting logic itself
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\BadStateException
     */
    private function performAndAssertSimpleSortClauseQuery(FilteringSortClause $sortClause): void
    {
        $filter = new Filter(new Criterion\ContentId(57), [$sortClause]);
        $contentList = $this->find($filter, []);
        self::assertCount(1, $contentList);
        self::assertSame(57, $contentList->getIterator()[0]->id);
    }

    /**
     * @throws \eZ\Publish\API\Repository\Exceptions\Exception
     */
    public function testObjectStateIdCriterionOnMultipleObjectStates(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $contentTypeService = $this->getRepository()->getContentTypeService();
        $locationService = $this->getRepository()->getLocationService();
        $objectStateService = $this->getRepository()->getObjectStateService();

        // Create additional Object States
        $objectStateGroupStruct = new ObjectStateGroupCreateStruct();
        $objectStateGroupStruct->identifier = 'domain';
        $objectStateGroupStruct->names = ['eng-GB' => 'Domain'];
        $objectStateGroupStruct->defaultLanguageCode = 'eng-GB';
        $objectStateGroup = $objectStateService->createObjectStateGroup($objectStateGroupStruct);

        $objectStateCreateStruct = new ObjectStateCreateStruct();
        $objectStateCreateStruct->identifier = 'public';
        $objectStateCreateStruct->names = ['eng-GB' => 'Public'];
        $objectStateCreateStruct->defaultLanguageCode = 'eng-GB';
        $objectStateService->createObjectState($objectStateGroup, $objectStateCreateStruct);

        $objectStateCreateStruct->identifier = 'private';
        $objectStateCreateStruct->names = ['eng-GB' => 'Private'];
        $objectStatePrivate = $objectStateService->createObjectState($objectStateGroup, $objectStateCreateStruct);

        // Create a new content object and assign object state "Private" to it:
        $contentCreate = $contentService->newContentCreateStruct(
            $contentTypeService->loadContentTypeByIdentifier('folder'),
            'eng-GB'
        );
        $contentCreate->setField('name', 'Private Folder');
        $content = $contentService->createContent(
            $contentCreate,
            [$locationService->newLocationCreateStruct(2)]
        );
        $contentService->publishVersion(
            $content->getVersionInfo()
        );
        $objectStateService->setContentState(
            $content->getVersionInfo()->getContentInfo(),
            $objectStateGroup,
            $objectStatePrivate
        );

        $filter = new Filter();
        $filter
            ->withCriterion(new Criterion\LogicalAnd([
                new Criterion\ParentLocationId(2),
                new Criterion\LogicalAnd([
                    new Criterion\ObjectStateId(1),
                    new Criterion\ObjectStateId($objectStatePrivate->id),
                ]),
            ]));

        $results = $this->find($filter);

        self::assertEquals(
            1,
            $results->getTotalCount(),
            'Expected to find only one object which has state "not_locked" and "private"'
        );

        foreach ($results as $result) {
            self::assertEquals($result->id, $content->id, 'Expected to find "Private Folder"');
        }
    }

    /**
     * @dataProvider getListOfSupportedSortClauses
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\Exception
     */
    public function testPagesWithSortClausesAddUpToWholeList(string $sortClauseFQCN): void
    {
        $parentFolder = $this->contentProvider->createSharedContentStructure();
        $parentLocationId = $parentFolder->contentInfo->mainLocationId;

        foreach ([Query::SORT_ASC, Query::SORT_DESC] as $direction) {
            $filter = new Filter(
                new Criterion\LogicalOr([
                    new Criterion\ParentLocationId($parentLocationId),
                    new Criterion\ParentLocationId(2),
                ]),
                [new $sortClauseFQCN($direction)]
            );
            $wholeList = $this->find($filter, []);
            $ids = $this->getContentIds($wholeList);
            self::assertSame($wholeList->getTotalCount(), count($ids));
            self::assertSame(array_unique($ids), $ids);

            $idsOfPages = [];
            for ($offset = 0; $offset < count($ids); $offset += 2) {
                $page = $this->find($filter->sliceBy(2, $offset), []);
                self::assertSame(count($ids), $page->getTotalCount());
                $idsOfPages = array_merge($idsOfPages, $this->getContentIds($page));
            }
            self::assertSame($ids, $idsOfPages);
        }
    }

    /**
     * A Content item with several Locations is found once, at the place of the first of them.
     *
     * @throws \eZ\Publish\API\Repository\Exceptions\Exception
     */
    public function testFindSortsByPriorityOfSeveralLocations(): void
    {
        $locationService = $this->getRepository(false)->getLocationService();
        $parentLocationId = $this->createFolder(['eng-GB' => 'Parent'], 2)->contentInfo->mainLocationId;
        $otherParentLocationId = $this->createFolder(['eng-GB' => 'Other'], 2)->contentInfo->mainLocationId;

        $ids = [];
        foreach (['low and high' => [1, 9], 'middle' => [5], 'above middle' => [6]] as $name => $priorities) {
            $contentInfo = $this->createFolder(['eng-GB' => $name], $parentLocationId)->contentInfo;
            $ids[$name] = $contentInfo->id;
            if (isset($priorities[1])) {
                $locationService->createLocation(
                    $contentInfo,
                    $locationService->newLocationCreateStruct($otherParentLocationId)
                );
            }
            foreach ($locationService->loadLocations($contentInfo) as $location) {
                $locationUpdate = $locationService->newLocationUpdateStruct();
                $locationUpdate->priority = $priorities[$location->id === $contentInfo->mainLocationId ? 0 : 1];
                $locationService->updateLocation($location, $locationUpdate);
            }
        }

        $expectedNames = [
            Query::SORT_ASC => ['low and high', 'middle', 'above middle'],
            Query::SORT_DESC => ['low and high', 'above middle', 'middle'],
        ];
        foreach ($expectedNames as $direction => $names) {
            $contentList = $this->find(
                new Filter(
                    new Criterion\ParentLocationId([$parentLocationId, $otherParentLocationId]),
                    [new SortClause\Location\Priority($direction)]
                ),
                []
            );
            self::assertSame(3, $contentList->getTotalCount());
            self::assertSame(
                array_map(
                    static function (string $name) use ($ids): int {
                        return $ids[$name];
                    },
                    $names
                ),
                $this->getContentIds($contentList)
            );
        }
    }

    /**
     * @return int[]
     */
    private function getContentIds(iterable $contentList): array
    {
        $ids = [];
        foreach ($contentList as $content) {
            $ids[] = $content->id;
        }

        return $ids;
    }

    public function getListOfSupportedSortClauses(): iterable
    {
        yield 'Content\\Id' => [SortClause\ContentId::class];
        yield 'ContentName' => [SortClause\ContentName::class];
        yield 'DateModified' => [SortClause\DateModified::class];
        yield 'DatePublished' => [SortClause\DatePublished::class];
        yield 'SectionIdentifier' => [SortClause\SectionIdentifier::class];
        yield 'SectionName' => [SortClause\SectionName::class];
        yield 'Location\\Depth' => [SortClause\Location\Depth::class];
        yield 'Location\\Id' => [SortClause\Location\Id::class];
        yield 'Location\\Path' => [SortClause\Location\Path::class];
        yield 'Location\\Priority' => [SortClause\Location\Priority::class];
        yield 'Location\\Visibility' => [SortClause\Location\Visibility::class];
    }

    /**
     * @return \eZ\Publish\API\Repository\Values\Content\ContentList
     */
    protected function find(Filter $filter, ?array $contextLanguages = null): iterable
    {
        $repository = $this->getRepository(false);
        $contentService = $repository->getContentService();

        return $contentService->find($filter, $contextLanguages);
    }

    private function buildSearchQueryFromFilter(Filter $filter): Query
    {
        $limit = $filter->getLimit();

        return new Query(
            [
                'filter' => $filter->getCriterion(),
                'sortClauses' => $filter->getSortClauses(),
                'offset' => $filter->getOffset(),
                'limit' => $limit > 0 ? $limit : 999,
            ]
        );
    }

    /**
     * @covers \eZ\Publish\API\Repository\ContentService::find
     * @covers \eZ\Publish\API\Repository\ContentService::count
     */
    public function testContentListContainsPublishedContentOnly(): void
    {
        $repository = $this->getRepository(false);
        $contentService = $repository->getContentService();
        $trashService = $repository->getTrashService();

        $folder = $this->createFolder(['eng-GB' => 'Folder'], 2);
        $child = $this->createFolder(['eng-GB' => 'Child'], $folder->contentInfo->mainLocationId);
        $other = $this->createFolder(['eng-GB' => 'Other'], 2);
        $ids = [$folder->id, $child->id, $other->id];

        $trashItem = $trashService->trash(
            $repository->getLocationService()->loadLocation($folder->contentInfo->mainLocationId)
        );
        self::assertNotNull($trashItem);

        $sortClauses = [
            null,
            new SortClause\ContentId(Query::SORT_ASC),
            new SortClause\ContentName(Query::SORT_DESC),
            new SortClause\DatePublished(Query::SORT_ASC),
            new SortClause\Location\Depth(Query::SORT_ASC),
        ];
        foreach ($sortClauses as $sortClause) {
            $filter = new Filter(new Criterion\ContentId($ids));
            if (null !== $sortClause) {
                $filter->withSortClause($sortClause);
            }

            $contentList = $contentService->find($filter, []);
            self::assertSame([$other->id], $this->listContentIds($contentList));
            self::assertSame(1, $contentList->getTotalCount());
            self::assertSame(1, $contentService->count($filter, []));
        }

        // the condition applies to each of the alternatives
        $filter = (new Filter(new Criterion\ContentId($folder->id)))->orWithCriterion(new Criterion\ContentId($other->id));
        self::assertSame([$other->id], $this->listContentIds($contentService->find($filter, [])));

        // restored content is published again
        $trashedIds = [];
        $childItem = null;
        foreach ($trashService->findTrashItems(new Query()) as $item) {
            $trashedIds[] = $item->contentInfo->id;
            if ($item->contentInfo->id === $child->id) {
                $childItem = $item;
            }
        }
        sort($trashedIds);
        self::assertSame([$folder->id, $child->id], $trashedIds);
        self::assertNotNull($childItem);

        $folderLocation = $trashService->recover($trashItem);
        $trashService->recover($childItem, $folderLocation);
        $contentList = $contentService->find(
            new Filter(new Criterion\ContentId($ids), [new SortClause\ContentId(Query::SORT_ASC)]),
            []
        );
        self::assertSame($ids, $this->listContentIds($contentList));
        self::assertSame(3, $contentList->getTotalCount());
    }

    /**
     * @return int[]
     */
    private function listContentIds(iterable $contentList): array
    {
        $ids = [];
        foreach ($contentList as $content) {
            $ids[] = $content->id;
        }

        return $ids;
    }
}
