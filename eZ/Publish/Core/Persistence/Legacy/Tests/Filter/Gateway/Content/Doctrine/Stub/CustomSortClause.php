<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Tests\Filter\Gateway\Content\Doctrine\Stub;

use eZ\Publish\SPI\Repository\Values\Filter\FilteringSortClause;

/**
 * Sort Clause of a project: sorts by the given SQL expression, optionally selecting something first.
 */
final class CustomSortClause implements FilteringSortClause
{
    /** @var string */
    public $expression;

    /** @var string */
    public $direction;

    /** @var string|null */
    public $select;

    public function __construct(string $expression, string $direction, ?string $select = null)
    {
        $this->expression = $expression;
        $this->direction = $direction;
        $this->select = $select;
    }
}
