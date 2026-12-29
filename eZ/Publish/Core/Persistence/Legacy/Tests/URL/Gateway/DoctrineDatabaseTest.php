<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\URL\Gateway;

use eZ\Publish\API\Repository\Values\URL\Query\Criterion;
use eZ\Publish\Core\Persistence\Legacy\Tests\TestCase;
use eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase;
use eZ\Publish\Core\Persistence\Legacy\URL\Query\CriteriaConverter;
use eZ\Publish\Core\Persistence\Legacy\URL\Query\CriterionHandler;
use eZ\Publish\Core\Persistence\Legacy\URL\Query\CriterionHandler\MatchAll;

/**
 * @covers \eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase
 */
class DoctrineDatabaseTest extends TestCase
{
    /**
     * Database gateway to test.
     *
     * @var \eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase
     */
    private $gateway;

    /** @var array[] */
    private $fixtureData;

    protected function setUp(): void
    {
        parent::setUp();

        $fixtureLocation = __DIR__ . '/_fixtures/urls.php';
        $this->fixtureData = (require $fixtureLocation)['ezurl'];
        $this->insertDatabaseFixture($fixtureLocation);
        $this->initGateway();
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase::loadUrlData
     */
    public function testLoadUrlData(): void
    {
        $row = $this->gateway->loadUrlData(23);

        self::assertEquals(
            $this->fixtureData[0],
            $row[0]
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase::loadUrlDataByUrl
     */
    public function testLoadUrlDataByUrl(): void
    {
        $rows = $this->gateway->loadUrlDataByUrl('https://doc.ez.no/display/USER/');

        self::assertEquals(
            $this->fixtureData[0],
            $rows[0]
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase::find
     */
    public function testFind(): void
    {
        $criterion = new \eZ\Publish\API\Repository\Values\URL\Query\Criterion\MatchAll();
        $results = $this->gateway->find($criterion, 0, 10);

        self::assertEquals(
            [
                'count' => count($this->fixtureData),
                'rows' => $this->fixtureData,
            ],
            $results
        );
    }

    /**
     * @covers \eZ\Publish\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase::find
     */
    public function testFindWithDisabledCounting(): void
    {
        $criterion = new \eZ\Publish\API\Repository\Values\URL\Query\Criterion\MatchAll();
        $results = $this->gateway->find($criterion, 0, 10, [], false);

        self::assertEquals(
            [
                'count' => null,
                'rows' => $this->fixtureData,
            ],
            $results
        );
    }

    public function testFindWithSeveralConditionsOfOneKind(): void
    {
        $user = new Criterion\Pattern('USER');
        $bicycle = new Criterion\Pattern('bicycle');
        $valid = new Criterion\Validity(true);
        $invalid = new Criterion\Validity(false);

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalOr([$user, $bicycle])));
        self::assertSame([], $this->findIds(new Criterion\LogicalAnd([$user, $bicycle])));
        self::assertSame([23, 24, 25], $this->findIds(new Criterion\LogicalOr([$valid, $invalid])));
        self::assertSame([], $this->findIds(new Criterion\LogicalAnd([$valid, $invalid])));
    }

    public function testFindWithSeveralSectionIds(): void
    {
        $this->linkUrlsToContent();

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalOr([
            new Criterion\SectionId([23]),
            new Criterion\SectionId([25]),
        ])));
    }

    public function testFindWithSeveralSectionIdentifiers(): void
    {
        $this->linkUrlsToContent();

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalOr([
            new Criterion\SectionIdentifier(['first']),
            new Criterion\SectionIdentifier(['third']),
        ])));
    }

    public function testFindWithSeveralConditionsOnVisibleContent(): void
    {
        $this->linkUrlsToContent();

        self::assertSame([23, 25], $this->findIds(new Criterion\LogicalAnd([
            new Criterion\VisibleOnly(),
            new Criterion\VisibleOnly(),
        ])));
        self::assertSame([25], $this->findIds(new Criterion\LogicalAnd([
            new Criterion\VisibleOnly(),
            new Criterion\SectionIdentifier(['second', 'third']),
        ])));
    }

    /**
     * Links each of the three URLs to one content item in a section of its own. The second item is hidden.
     */
    private function linkUrlsToContent(): void
    {
        $connection = $this->getDatabaseConnection();
        foreach ([23 => 'first', 24 => 'second', 25 => 'third'] as $id => $section) {
            $connection->insert('ezsection', ['id' => $id, 'identifier' => $section]);
            $connection->insert('ezcontentobject', ['id' => $id, 'section_id' => $id]);
            $connection->insert('ezcontentobject_attribute', ['id' => $id, 'version' => 1, 'contentobject_id' => $id]);
            $connection->insert('ezcontentobject_tree', [
                'node_id' => $id,
                'contentobject_id' => $id,
                'contentobject_version' => 1,
                'is_invisible' => $id === 24 ? 1 : 0,
            ]);
            $connection->insert('ezurl_object_link', [
                'url_id' => $id,
                'contentobject_attribute_id' => $id,
                'contentobject_attribute_version' => 1,
            ]);
        }
    }

    /**
     * @return int[]
     */
    private function findIds(Criterion $criterion): array
    {
        $gateway = new DoctrineDatabase($this->getDatabaseConnection(), new CriteriaConverter([
            new CriterionHandler\LogicalAnd(),
            new CriterionHandler\LogicalOr(),
            new CriterionHandler\Pattern(),
            new CriterionHandler\Validity(),
            new CriterionHandler\SectionId(),
            new CriterionHandler\SectionIdentifier(),
            new CriterionHandler\VisibleOnly(),
        ]));
        $ids = array_map('intval', array_column($gateway->find($criterion, 0, 10)['rows'], 'id'));
        sort($ids);

        return $ids;
    }

    /**
     * Return the DoctrineDatabase gateway to test.
     */
    protected function initGateway(): DoctrineDatabase
    {
        if (!isset($this->gateway)) {
            $criteriaConverter = new CriteriaConverter([new MatchAll()]);
            $this->gateway = new DoctrineDatabase($this->getDatabaseConnection(), $criteriaConverter);
        }

        return $this->gateway;
    }
}
