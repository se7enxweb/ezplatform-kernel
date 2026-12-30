<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Command;

use eZ\Publish\API\Repository\ContentService;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\Values\Content\ContentList;
use eZ\Publish\API\Repository\Values\Content\Query\SortClause;
use eZ\Publish\API\Repository\Values\Filter\Filter;
use eZ\Publish\SPI\Persistence\User\Handler;
use eZ\Publish\SPI\Repository\Decorator\ContentServiceDecorator;
use Ibexa\Bundle\Core\Command\ExpireUserPasswordsCommand;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @covers \Ibexa\Bundle\Core\Command\ExpireUserPasswordsCommand
 */
final class ExpireUserPasswordsCommandTest extends RepositoryTestCase
{
    public function testEveryPageOfUsersIsSorted(): void
    {
        $contentService = new class(self::getContentService()) extends ContentServiceDecorator {
            /** @var list<\eZ\Publish\SPI\Repository\Values\Filter\FilteringSortClause[]> */
            public $sortClauses = [];

            public function find(Filter $filter, ?array $languages = null): ContentList
            {
                $this->sortClauses[] = $filter->getSortClauses();

                return parent::find($filter, $languages);
            }
        };

        $this->executeCommand([], $contentService);

        self::assertGreaterThan(2, count($contentService->sortClauses));
        foreach ($contentService->sortClauses as $sortClauses) {
            self::assertEquals([new SortClause\ContentId()], $sortClauses);
        }
    }

    /**
     * @dataProvider getOptionsForRestorableUsers
     *
     * @param array<string, string[]> $options
     */
    public function testPasswordOfARestorableUserExpires(array $options, bool $isReached): void
    {
        $userService = self::getUserService();
        $trashService = self::getServiceByClassName(Repository::class)->getTrashService();
        $struct = $userService->newUserCreateStruct('restored', 'restored@example.com', 'VerySecret@Password.1234', 'eng-GB');
        $struct->setField('first_name', 'Restored');
        $struct->setField('last_name', 'User');
        $user = $userService->createUser($struct, [$userService->loadUserGroup(13)]);
        $location = $user->contentInfo->getMainLocation();
        self::assertNotNull($location);
        $trashItem = $trashService->trash($location);
        self::assertNotNull($trashItem);

        foreach ($options as $name => $values) {
            $options[$name] = str_replace('<user>', (string)$user->id, $values);
        }
        self::assertSame($isReached ? 1 : 0, substr_count($this->executeCommand($options), ': restored'));
        self::assertNotSame(1, $this->fetchPasswordUpdatedAt($user->id));

        $display = $this->executeCommand($options + ['--force' => true]);
        self::assertSame($isReached ? 1 : 0, substr_count($display, ': restored'));

        $trashService->recover($trashItem);
        self::assertSame($isReached, 1 === $this->fetchPasswordUpdatedAt($user->id));
    }

    /**
     * @return iterable<string, array{array<string, string[]>, bool}>
     */
    public static function getOptionsForRestorableUsers(): iterable
    {
        yield 'all users' => [[], true];
        yield 'user ID' => [['--user-id' => ['<user>']], true];
        yield 'other user ID' => [['--user-id' => ['14']], false];
        yield 'content type' => [['--user-content-type-identifier' => ['user']], true];
        yield 'user group, which needs a Location' => [['--user-group-id' => ['12']], false];
    }

    /**
     * @param array<string, bool|string[]> $options
     */
    private function executeCommand(array $options, ?ContentService $contentService = null): string
    {
        $userHandler = self::getContainer()->get('ezpublish.spi.persistence.user_handler');
        self::assertInstanceOf(Handler::class, $userHandler);
        $command = new ExpireUserPasswordsCommand(
            self::getServiceByClassName(Repository::class),
            $contentService ?? self::getContentService(),
            self::getContentTypeService(),
            $userHandler
        );
        $output = new BufferedOutput();
        self::assertSame(0, $command->run(new ArrayInput($options + ['--iteration-count' => '1']), $output));

        return $output->fetch();
    }

    private function fetchPasswordUpdatedAt(int $userId): int
    {
        return (int)self::getDoctrineConnection()->fetchOne(
            'SELECT password_updated_at FROM ezuser WHERE contentobject_id = ' . $userId
        );
    }
}
