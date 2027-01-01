<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine;

use function array_filter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\FetchMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use eZ\Publish\Core\Base\Exceptions\DatabaseException;
use eZ\Publish\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use eZ\Publish\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use eZ\Publish\Core\Persistence\Legacy\Filter\Gateway\Gateway;
use eZ\Publish\SPI\Persistence\Content\ContentInfo;
use eZ\Publish\SPI\Persistence\Filter\CriterionVisitor;
use eZ\Publish\SPI\Persistence\Filter\Doctrine\FilteringQueryBuilder;
use eZ\Publish\SPI\Persistence\Filter\SortClauseVisitor;
use eZ\Publish\SPI\Repository\Values\Filter\FilteringCriterion;
use function iterator_to_array;
use function sprintf;
use Traversable;

/**
 * @internal for internal use by Legacy Storage
 */
final class DoctrineGateway implements Gateway
{
    public const COLUMN_MAP = [
        // Content Info
        'content_id' => 'content.id',
        'content_type_id' => 'content.contentclass_id',
        'content_current_version' => 'content.current_version',
        'content_initial_language_id' => 'content.initial_language_id',
        'content_language_mask' => 'content.language_mask',
        'content_modified' => 'content.modified',
        'content_name' => 'content.name',
        'content_owner_id' => 'content.owner_id',
        'content_published' => 'content.published',
        'content_remote_id' => 'content.remote_id',
        'content_section_id' => 'content.section_id',
        'content_status' => 'content.status',
        'content_is_hidden' => 'content.is_hidden',
        // Version Info
        'content_version_id' => 'version.id',
        'content_version_no' => 'version.version',
        'content_version_creator_id' => 'version.creator_id',
        'content_version_created' => 'version.created',
        'content_version_modified' => 'version.modified',
        'content_version_status' => 'version.status',
        'content_version_language_mask' => 'version.language_mask',
        'content_version_initial_language_id' => 'version.initial_language_id',
        // Main Location (nullable)
        'content_main_location_id' => 'main_location.main_node_id',
    ];

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    /** @var \eZ\Publish\SPI\Persistence\Filter\CriterionVisitor */
    private $criterionVisitor;

    /** @var \eZ\Publish\SPI\Persistence\Filter\SortClauseVisitor */
    private $sortClauseVisitor;

    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages|null
     */
    private $extraLanguages;

    public function __construct(
        Connection $connection,
        CriterionVisitor $criterionVisitor,
        SortClauseVisitor $sortClauseVisitor,
        ?ExtraLanguages $extraLanguages = null
    ) {
        $this->connection = $connection;
        $this->criterionVisitor = $criterionVisitor;
        $this->sortClauseVisitor = $sortClauseVisitor;
        $this->extraLanguages = $extraLanguages;
    }

    private function getDatabasePlatform(): AbstractPlatform
    {
        try {
            return $this->connection->getDatabasePlatform();
        } catch (DBALException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function count(FilteringCriterion $criterion): int
    {
        $query = $this->buildQuery(
            [$this->getDatabasePlatform()->getCountExpression('DISTINCT content.id')],
            $criterion
        );

        return (int)$query->execute()->fetch(FetchMode::COLUMN);
    }

    public function find(
        FilteringCriterion $criterion,
        array $sortClauses,
        int $limit,
        int $offset
    ): iterable {
        $query = $this->buildQuery(iterator_to_array($this->getColumns()), $criterion);
        $this->sortClauseVisitor->visitSortClauses($query, $sortClauses);

        // get additional data for the same query constraints
        $names = $this->bulkFetchVersionNames(clone $query);
        $fieldValues = $this->bulkFetchFieldValues(clone $query);
        $extraTranslations = $this->extraLanguages === null ? [] : $this->extraLanguages->loadContentTranslations(array_map(
            'intval',
            array_unique(array_merge(array_column($names, 'content_id'), array_column($fieldValues, 'content_id')))
        ));

        // wrap query to avoid duplicate entries for multiple Locations
        $wrappedQuery = $this->wrapMainQuery($query);
        $wrappedQuery->setFirstResult($offset);
        if ($limit > 0) {
            $wrappedQuery->setMaxResults($limit);
        }

        $resultStatement = $wrappedQuery->execute();
        while (false !== ($row = $resultStatement->fetch(FetchMode::ASSOCIATIVE))) {
            $contentId = (int)$row['content_id'];
            $versionNo = (int)$row['content_version_no'];
            $row['content_version_names'] = $this->extractVersionNames(
                $names,
                $contentId,
                $versionNo
            );
            $row['content_version_fields'] = $this->extractFieldValues(
                $fieldValues,
                $contentId,
                $versionNo
            );
            if (isset($extraTranslations[$contentId][$versionNo])) {
                $row['content_version_names'] += $extraTranslations[$contentId][$versionNo]['names'];
                $row['content_version_extra_languages'] = $extraTranslations[$contentId][$versionNo];
            }

            yield $row;
        }
    }

    private function buildQuery(
        array $columns,
        FilteringCriterion $criterion
    ): FilteringQueryBuilder {
        $queryBuilder = new FilteringQueryBuilder($this->connection);

        $expressionBuilder = $queryBuilder->expr();
        $queryBuilder
            ->select($columns)
            ->distinct()
            ->from(ContentGateway::CONTENT_ITEM_TABLE, 'content')
            ->joinPublishedVersion()
            ->leftJoin(
                'content',
                LocationGateway::CONTENT_TREE_TABLE,
                'main_location',
                $expressionBuilder->andX(
                    'content.id = main_location.contentobject_id',
                    'main_location.main_node_id = main_location.node_id'
                )
            );

        $constraint = $this->criterionVisitor->visitCriteria($queryBuilder, $criterion);
        if (null !== $constraint) {
            $queryBuilder->where($constraint);
        }

        // The version alone does not tell, the Content item itself has to be published as well
        $queryBuilder->andWhere(
            $expressionBuilder->eq(
                'content.status',
                $queryBuilder->createNamedParameter(ContentInfo::STATUS_PUBLISHED, ParameterType::INTEGER)
            )
        );

        return $queryBuilder;
    }

    /**
     * Return names as a map of <code>'<translation_language_code>' => '<name>'</code>.
     *
     * Process data fetched by {@see bulkFetchVersionNames}
     */
    private function extractVersionNames(array $names, int $contentId, int $versionNo): array
    {
        $rawVersionNames = $this->extractVersionData($names, $contentId, $versionNo);

        $names = [];
        foreach ($rawVersionNames as $nameRow) {
            $names[$nameRow['real_translation']] = $nameRow['name'];
        }

        return $names;
    }

    private function extractFieldValues(array $fieldValues, int $contentId, int $versionNo): array
    {
        return $this->extractVersionData($fieldValues, $contentId, $versionNo);
    }

    /**
     * Extract Version-specific data from bulk-loaded rows.
     */
    private function extractVersionData(array $rows, int $contentId, int $versionNo): array
    {
        return array_filter(
            $rows,
            static function (array $row) use ($contentId, $versionNo) {
                return (int)$row['content_id'] === $contentId
                    && (int)$row['version_no'] === $versionNo;
            }
        );
    }

    private function bulkFetchVersionNames(FilteringQueryBuilder $query): array
    {
        $query
            // completely reset SELECT part to get only needed data
            ->select(
                'content.id AS content_id',
                'version.version AS version_no',
                'content_name.name',
                'content_name.real_translation'
            )
            ->distinct()
            // join names table to pre-existing query
            ->joinOnce(
                'content',
                ContentGateway::CONTENT_NAME_TABLE,
                'content_name',
                (string)$query->expr()->andX(
                    'content.id = content_name.contentobject_id',
                    'version.version = content_name.content_version',
                    'version.language_mask & content_name.language_id > 0'
                )
            )
            // reset not needed parts, keeping FROM, other JOINs, and WHERE constraints
            ->setMaxResults(null)
            ->setFirstResult(null)
            ->resetQueryPart('orderBy');

        return $query->execute()->fetchAll(FetchMode::ASSOCIATIVE);
    }

    private function bulkFetchFieldValues(FilteringQueryBuilder $query): array
    {
        $query
            // completely reset SELECT part to get only needed data
            ->select(
                'content_field.contentobject_id AS content_id',
                'content_field.version AS version_no',
                'content_field.id AS field_id',
                'content_field.contentclassattribute_id AS field_definition_id',
                'content_field.data_type_string AS field_type',
                'content_field.language_code AS field_language_code',
                'content_field.data_float AS field_data_float',
                'content_field.data_int AS field_data_int',
                'content_field.data_text AS field_data_text',
                'content_field.sort_key_int AS field_sort_key_int',
                'content_field.sort_key_string AS field_sort_key_string'
            )
            ->distinct()
            ->joinOnce(
                'content',
                ContentGateway::CONTENT_FIELD_TABLE,
                'content_field',
                (string)$query->expr()->andX(
                    'content.id = content_field.contentobject_id',
                    'version.version = content_field.version',
                    'version.language_mask & content_field.language_id = content_field.language_id'
                )
            )
            // reset not needed parts, keeping FROM, other JOINs, and WHERE constraints
            ->setMaxResults(null)
            ->setFirstResult(null)
            ->resetQueryPart('orderBy');

        return $query->execute()->fetchAll(FetchMode::ASSOCIATIVE);
    }

    private function getColumns(): Traversable
    {
        foreach (self::COLUMN_MAP as $columnAlias => $columnName) {
            yield "{$columnName} AS {$columnAlias}";
        }
    }

    /**
     * Wrap query to avoid duplicate entries for multiple Locations.
     *
     * PostgreSQL does not keep the order of the subquery, so the outer query sorts there. It returns one row per
     * Content item: an item with several values to sort by, e.g. priorities of its Locations, takes the place of the
     * first of them in the requested direction. Content ID comes last, so that pages neither repeat nor miss items.
     *
     * The other databases keep the order, and sorting in the outer query makes pages slower on MariaDB.
     */
    private function wrapMainQuery(FilteringQueryBuilder $query): QueryBuilder
    {
        $columns = array_keys(self::COLUMN_MAP);
        $sorting = 'postgresql' === $this->getDatabasePlatform()->getName()
            ? SortingParser::parse($query->getQueryPart('orderBy'), $query->getQueryPart('select'))
            : null;
        if (null === $sorting) {
            // another database, or sorting of a project which cannot be moved to the outer query
            return $this->connection->createQueryBuilder()
                ->select($columns)
                ->distinct()
                ->from(sprintf('(%s)', $query->getSQL()), 'wrapped')
                ->setParameters($query->getParameters(), $query->getParameterTypes());
        }

        $sortExpressions = $this->moveSorting($query, $sorting);

        // the outer query groups the rows, duplicates do not have to be removed twice
        $query->resetQueryPart('distinct');

        $wrappedQuery = $this->connection->createQueryBuilder();
        $wrappedQuery
            ->select($columns)
            ->from(sprintf('(%s)', $query->getSQL()), 'wrapped')
            ->groupBy($columns)
            ->setParameters($query->getParameters(), $query->getParameterTypes());

        foreach ($sortExpressions as $sortExpression => $direction) {
            $wrappedQuery->addOrderBy($sortExpression, $direction);
        }

        return $wrappedQuery;
    }

    /**
     * Remove sorting from the given query, make the values to sort by its columns and return how to sort by them.
     *
     * @param array<int, array{expression: string, direction: string, selected: bool}> $sorting
     *
     * @return array<string, string> expressions for the outer query mapped to their directions
     */
    private function moveSorting(FilteringQueryBuilder $query, array $sorting): array
    {
        $sortExpressions = [];
        foreach ($sorting as $position => ['expression' => $expression, 'direction' => $direction, 'selected' => $selected]) {
            $column = isset(self::COLUMN_MAP[$expression])
                ? $expression
                : array_search($expression, self::COLUMN_MAP, true);
            if (false === $column) {
                $column = $expression;
                if (!$selected) {
                    $column = "filter_sort_{$position}";
                    $query->addSelect("({$expression}) AS {$column}");
                }
                // the first value of the group; MIN and MAX do not accept every type which can be sorted, e.g. boolean
                $column = "PERCENTILE_DISC(0) WITHIN GROUP (ORDER BY {$column} {$direction})";
            }

            // sorting by the same value again has no effect
            $sortExpressions += [$column => $direction];
        }
        $query->resetQueryPart('orderBy');

        return $sortExpressions + ['content_id' => 'ASC'];
    }
}
