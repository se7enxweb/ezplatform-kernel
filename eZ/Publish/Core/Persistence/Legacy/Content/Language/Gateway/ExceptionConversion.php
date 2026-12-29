<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway;

use Doctrine\DBAL\DBALException;
use eZ\Publish\Core\Base\Exceptions\DatabaseException;
use eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway;
use eZ\Publish\SPI\Persistence\Content\Language;
use PDOException;
use eZ\Publish\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;

/**
 * @internal Internal exception conversion layer.
 */
final class ExceptionConversion extends Gateway
{
    /**
     * @var \eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway
     */
    private $innerGateway;

    /** @var ExtraLanguagesGuard|null */
    private $guard;

    public function __construct(
        Gateway $innerGateway,
        ?ExtraLanguagesGuard $guard = null
    ) {
        $this->innerGateway = $innerGateway;
        $this->guard = $guard;
    }

    public function insertLanguage(Language $language): int
    {
        $this->refuseWithExtraLanguages();
        try {
            return $this->innerGateway->insertLanguage($language);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function updateLanguage(Language $language): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->updateLanguage($language);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadLanguageListData(array $ids): iterable
    {
        try {
            return $this->innerGateway->loadLanguageListData($ids);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadLanguageListDataByLanguageCode(array $languageCodes): iterable
    {
        try {
            return $this->innerGateway->loadLanguageListDataByLanguageCode($languageCodes);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadAllLanguagesData(): array
    {
        try {
            return $this->innerGateway->loadAllLanguagesData();
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function deleteLanguage(int $id): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->deleteLanguage($id);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function canDeleteLanguage(int $id): bool
    {
        try {
            return $this->innerGateway->canDeleteLanguage($id);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    private function refuseWithExtraLanguages(): void
    {
        if ($this->guard !== null) {
            $this->guard->refuseSaving();
        }
    }
}
