<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Search\Legacy\Tests\Content\Common\Gateway\CriterionHandler;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Query\QueryBuilder;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion\Operator;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use eZ\Publish\Core\Persistence\TransformationProcessor;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler\Collection;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldValue\Handler\Composite;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FullText;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\UserEmail;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\UserLogin;
use PHPUnit\Framework\TestCase;

/**
 * "%", "_" and a backslash in a searched text stand for themselves.
 *
 * Runs on SQLite, which knows no escape character unless the condition names one.
 */
final class SearchedTextWithWildcardsTest extends TestCase
{
    /** One value per content item, the content ID is the position. */
    private const VALUES = [
        1 => '100% cotton',
        2 => '100x cotton',
        3 => 'web_admin',
        4 => 'webxadmin',
        5 => 'c:\temp',
        6 => 'c:xtemp',
    ];

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE ezcontentobject (id INTEGER, current_version INTEGER)',
            'CREATE TABLE ezuser (contentobject_id INTEGER, login VARCHAR(150), email VARCHAR(150))',
            'CREATE TABLE test_field (content_id INTEGER, sort_key_string VARCHAR(255))',
        ] as $sql) {
            $this->connection->executeStatement($sql);
        }
        foreach (self::VALUES as $id => $value) {
            $this->connection->insert('ezcontentobject', ['id' => $id, 'current_version' => 1]);
            $this->connection->insert('ezuser', ['contentobject_id' => $id, 'login' => $value, 'email' => $value]);
        }
    }

    /**
     * @dataProvider provideSearchedTexts
     *
     * @param list<int> $expectedIds
     */
    public function testUserLogin(string $text, array $expectedIds): void
    {
        self::assertSame(
            $expectedIds,
            $this->findContent(
                new UserLogin($this->connection, $this->createTransformationProcessor()),
                new Criterion\UserLogin($text, Operator::LIKE)
            )
        );
    }

    /**
     * @dataProvider provideSearchedTexts
     *
     * @param list<int> $expectedIds
     */
    public function testUserEmail(string $text, array $expectedIds): void
    {
        self::assertSame(
            $expectedIds,
            $this->findContent(
                new UserEmail($this->connection, $this->createTransformationProcessor()),
                new Criterion\UserEmail($text, Operator::LIKE)
            )
        );
    }

    /**
     * @dataProvider provideSearchedTexts
     *
     * @param list<int> $expectedIds
     */
    public function testFieldMatchesPattern(string $text, array $expectedIds): void
    {
        $this->insertFields('%s');

        self::assertSame(
            $expectedIds,
            $this->findFields(
                new Composite($this->connection, $this->createTransformationProcessor()),
                Operator::LIKE,
                $text
            )
        );
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function provideSearchedTexts(): iterable
    {
        yield 'percent sign' => ['100% cotton', [1]];
        yield 'percent sign and wildcard' => ['100%*', [1]];
        yield 'underscore' => ['web_admin', [3]];
        yield 'underscore and wildcard' => ['*b_a*', [3]];
        yield 'backslash' => ['c:\temp', [5]];
        yield 'backslash and wildcard' => ['c:\*', [5]];
    }

    /**
     * @dataProvider provideFullTexts
     *
     * @param list<int> $expectedIds
     */
    public function testFullText(string $text, array $expectedIds): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE ezsearch_word (id INTEGER, word VARCHAR(150), object_count INTEGER)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE ezsearch_object_word_link (contentobject_id INTEGER, word_id INTEGER)'
        );
        foreach (self::VALUES as $id => $value) {
            $this->connection->insert('ezsearch_word', ['id' => $id, 'word' => $value, 'object_count' => 1]);
            $this->connection->insert('ezsearch_object_word_link', ['contentobject_id' => $id, 'word_id' => $id]);
        }

        $processor = $this->createMock(TransformationProcessor::class);
        $processor->method('transform')->willReturnArgument(0);

        self::assertSame(
            $expectedIds,
            $this->findContent(
                new FullText(
                    $this->connection,
                    $processor,
                    $this->createMock(MaskGenerator::class),
                    ['stopWordThresholdFactor' => 1]
                ),
                new Criterion\FullText($text)
            )
        );
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function provideFullTexts(): iterable
    {
        yield 'underscore, wildcard at the end' => ['web_*', [3]];
        yield 'underscore, wildcard at the beginning' => ['*b_admin', [3]];
        yield 'nothing to escape' => ['web*', [3, 4]];
    }

    /**
     * @dataProvider provideContainedTexts
     *
     * @param list<int> $expectedIds
     */
    public function testFieldContainsText(string $text, array $expectedIds): void
    {
        $this->insertFields('%s');

        self::assertSame(
            $expectedIds,
            $this->findFields(
                new Composite($this->connection, $this->createTransformationProcessor()),
                Operator::CONTAINS,
                $text
            )
        );
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function provideContainedTexts(): iterable
    {
        yield 'percent sign' => ['00% c', [1]];
        yield 'underscore' => ['b_a', [3]];
        yield 'backslash' => [':\t', [5]];
    }

    /**
     * @dataProvider provideValuesOfCollections
     *
     * @param list<int> $expectedIds
     */
    public function testCollectionContainsValue(string $storedValue, string $operator, string $text, array $expectedIds): void
    {
        $this->insertFields($storedValue);

        self::assertSame(
            $expectedIds,
            $this->findFields(
                new Collection($this->connection, $this->createTransformationProcessor(), ','),
                $operator,
                $text
            )
        );
    }

    /**
     * @return iterable<string, array{string, string, string, list<int>}>
     */
    public static function provideValuesOfCollections(): iterable
    {
        $positions = [
            'the only value' => '%s',
            'the first value' => '%s,other',
            'the last value' => 'other,%s',
            'a value in the middle' => 'other,%s,more',
        ];
        foreach ($positions as $position => $storedValue) {
            foreach ([Operator::CONTAINS, Operator::LIKE] as $operator) {
                foreach (['100% cotton' => 1, 'web_admin' => 3, 'c:\temp' => 5] as $text => $id) {
                    yield "$position $operator $text" => [$storedValue, $operator, $text, [$id]];
                }
            }
        }
    }

    private function insertFields(string $format): void
    {
        foreach (self::VALUES as $id => $value) {
            $this->connection->insert(
                'test_field',
                ['content_id' => $id, 'sort_key_string' => sprintf($format, $value)]
            );
        }
    }

    /**
     * @return list<int>
     */
    private function findContent(CriterionHandler $handler, Criterion $criterion): array
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('c.id')
            ->from('ezcontentobject', 'c')
            ->where(
                $handler->handle($this->createMock(CriteriaConverter::class), $query, $criterion, ['languages' => []])
            )
            ->orderBy('c.id');

        return $this->fetchIds($query);
    }

    /**
     * @return list<int>
     */
    private function findFields(Handler $handler, string $operator, string $text): array
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('content_id')
            ->from('test_field')
            ->where(
                $handler->handle(
                    $query,
                    $this->connection->createQueryBuilder(),
                    new Criterion\Field('test', $operator, $text),
                    'sort_key_string'
                )
            )
            ->orderBy('content_id');

        return $this->fetchIds($query);
    }

    /**
     * @return list<int>
     */
    private function fetchIds(QueryBuilder $query): array
    {
        $ids = $this->connection->fetchFirstColumn(
            $query->getSQL(),
            $query->getParameters(),
            $query->getParameterTypes()
        );

        return array_map('intval', array_values($ids));
    }

    private function createTransformationProcessor(): TransformationProcessor
    {
        $processor = $this->createMock(TransformationProcessor::class);
        $processor->method('transformByGroup')->willReturnCallback(
            static function (string $text): string {
                return mb_strtolower($text);
            }
        );

        return $processor;
    }
}
