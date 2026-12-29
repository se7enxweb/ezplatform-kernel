<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine\Stub;

use eZ\Publish\SPI\Persistence\Filter\Doctrine\FilteringQueryBuilder;
use eZ\Publish\SPI\Repository\Values\Filter\FilteringSortClause;
use eZ\Publish\SPI\Repository\Values\Filter\SortClauseQueryBuilder;

final class CustomSortClauseQueryBuilder implements SortClauseQueryBuilder
{
    public function accepts(FilteringSortClause $sortClause): bool
    {
        return $sortClause instanceof CustomSortClause;
    }

    public function buildQuery(
        FilteringQueryBuilder $queryBuilder,
        FilteringSortClause $sortClause
    ): void {
        /** @var \eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine\Stub\CustomSortClause $sortClause */
        $queryBuilder->joinAllLocations();
        if (null !== $sortClause->select) {
            $queryBuilder->addSelect($sortClause->select);
        }
        $queryBuilder->addOrderBy($sortClause->expression, $sortClause->direction);
    }
}
