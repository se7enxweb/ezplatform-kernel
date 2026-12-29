<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use Doctrine\DBAL\Connection;
use eZ\Publish\API\Repository\Repository;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * @coversNothing
 */
final class BasicKernelTest extends IbexaKernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();

        self::loadSchema();
        self::loadFixtures();
    }

    public function testBasicKernelCompiles(): void
    {
        self::getServiceByClassName(Repository::class);
        $this->expectNotToPerformAssertions();
    }

    public function testRouterIsAvailable(): void
    {
        $router = self::getContainer()->get('router');
        $router->match('/');
        $this->expectNotToPerformAssertions();
    }

    /**
     * Doctrine would remove the tables of Exponential, see SharedDatabaseCommandListener.
     */
    public function testCommandStopsOnDatabaseOfExponential(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $connection->beginTransaction();
        try {
            $connection->executeStatement('DELETE FROM ezsite_data');
            $connection->insert('ezsite_data', ['name' => 'ezpublish-version', 'value' => '6.0.0']);

            self::assertNotNull(self::$kernel);
            $application = new Application(self::$kernel);
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);
            // The message is wrapped to the width of the terminal
            $getDisplay = static function () use ($tester): string {
                return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
            };
            $tester->run(['command' => 'doctrine:schema:update', '--complete' => true, '--dump-sql' => true]);

            self::assertSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('Exponential uses this database too', $getDisplay());

            $tester->run(['command' => 'doctrine:schema:update', '--dump-sql' => true]);
            self::assertStringNotContainsString('was not run', $getDisplay());
        } finally {
            $connection->rollBack();
        }
    }
}
