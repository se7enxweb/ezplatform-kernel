<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Command;

use eZ\Bundle\EzPublishCoreBundle\Command\UpdateTimestampsToUTCCommand;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \eZ\Bundle\EzPublishCoreBundle\Command\UpdateTimestampsToUTCCommand
 */
final class UpdateTimestampsToUTCCommandTest extends RepositoryTestCase
{
    private const FIELD_TABLE = 'ezcontentobject_attribute';
    private const VERSION_TABLE = 'ezcontentobject_version';

    // five hours behind UTC, without summer time on the dates used here
    private const TIMEZONE = 'America/Bogota';
    private const SHIFT = -18000;

    // seven dates, two on a page
    private const DATES = [1700000000, 1700100000, 1700200000, 1700300000, 1700400000, 1700500000, 1700600000];

    /** @var mixed */
    private $script;

    /** @var string|null */
    private $databaseUrl;

    /** @var string|null */
    private $databaseFile;

    protected function setUp(): void
    {
        // The command starts a process for each page, and these cannot see a database in the memory of this one
        $url = $_ENV['DATABASE_URL'] ?? 'sqlite://:memory:';
        if (strpos($url, ':memory:') !== false) {
            $file = tempnam(sys_get_temp_dir(), 'timestamps');
            self::assertIsString($file);
            $this->databaseUrl = $url;
            $this->databaseFile = $file;
            $this->setDatabaseUrl('sqlite://localhost/' . $file);
        }

        parent::setUp();

        $this->script = $_SERVER['argv'][0] ?? null;
        $_SERVER['argv'][0] = __DIR__ . '/_fixtures/update_timestamps_console.php';
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'][0] = $this->script;

        parent::tearDown();

        if ($this->databaseUrl !== null && $this->databaseFile !== null) {
            $this->setDatabaseUrl($this->databaseUrl);
            unlink($this->databaseFile);
        }
    }

    public function testEveryDateIsShiftedOnce(): void
    {
        $this->storeDates(self::DATES);

        // On PostgreSQL the rows that have just been changed come last when nothing sorts them
        self::assertStringContainsString('Done: 7', $this->executeCommand());
        self::assertSame($this->shift(self::DATES), $this->fetchDates());
    }

    public function testADateThatIsNoLongerFoundDoesNotHideAnotherOne(): void
    {
        // an hour after the start of 1970 is before it when it has been shifted
        $dates = array_replace(self::DATES, [0 => 3600, 3 => 18000]);
        $this->storeDates($dates);

        self::assertStringContainsString('Done: 7', $this->executeCommand());
        self::assertSame($this->shift($dates), $this->fetchDates());
    }

    public function testADryRunChangesNothing(): void
    {
        $this->storeDates(self::DATES);

        self::assertStringContainsString('Done: 7', $this->executeCommand(['--dry-run' => true]));
        self::assertSame(self::DATES, $this->fetchDates());
    }

    public function testOnlyVersionsOfTheGivenTimeAreShifted(): void
    {
        $this->storeDates(self::DATES);
        $connection = self::getDoctrineConnection();
        $connection->executeStatement('UPDATE ' . self::VERSION_TABLE . ' SET modified = 1000000000');

        self::assertStringContainsString('Nothing to process', $this->executeCommand(['--from' => '-1 day']));
        self::assertStringContainsString('Nothing to process', $this->executeCommand(['--to' => '2001-09-08']));
        self::assertSame(self::DATES, $this->fetchDates());

        self::assertStringContainsString(
            'Done: 7',
            $this->executeCommand(['--from' => '2001-09-08', '--to' => 'yesterday'])
        );
        self::assertSame($this->shift(self::DATES), $this->fetchDates());
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function executeCommand(array $options = []): string
    {
        $command = new UpdateTimestampsToUTCCommand(self::getDoctrineConnection());
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        $tester = new CommandTester($command);
        $tester->setInputs(['yes']);

        self::assertSame(0, $tester->execute(
            $options + ['timezone' => self::TIMEZONE, '--iteration-count' => '2']
        ));

        return $tester->getDisplay();
    }

    /**
     * Gives the first fields of the fixtures these dates and leaves no other date.
     *
     * @param int[] $dates
     */
    private function storeDates(array $dates): void
    {
        $connection = self::getDoctrineConnection();
        $connection->executeStatement(
            'UPDATE ' . self::FIELD_TABLE . ' SET data_int = NULL WHERE ' . $this->isDate()
        );
        $keys = $connection->fetchAllAssociative(
            'SELECT a.id, a.version FROM ' . self::FIELD_TABLE . ' a'
            . ' INNER JOIN ' . self::VERSION_TABLE . ' v'
            . ' ON v.contentobject_id = a.contentobject_id AND v.version = a.version'
            . ' ORDER BY a.id, a.version'
        );
        self::assertGreaterThanOrEqual(count($dates), count($keys));

        foreach ($dates as $i => $date) {
            $connection->update(
                self::FIELD_TABLE,
                ['data_type_string' => 'ezdate', 'data_int' => $date, 'sort_key_int' => $date],
                $keys[$i]
            );
        }
        self::assertSame($dates, $this->fetchDates());
    }

    /**
     * @return int[]
     */
    private function fetchDates(): array
    {
        $query = 'SELECT data_int, sort_key_int FROM ' . self::FIELD_TABLE
            . ' WHERE data_int IS NOT NULL AND ' . $this->isDate() . ' ORDER BY id, version';
        $rows = self::getDoctrineConnection()->fetchAllAssociative($query);
        $dates = array_map('intval', array_column($rows, 'data_int'));
        self::assertSame($dates, array_map('intval', array_column($rows, 'sort_key_int')));

        return $dates;
    }

    private function setDatabaseUrl(string $url): void
    {
        $_ENV['DATABASE_URL'] = $url;
        putenv('DATABASE_URL=' . $url);
    }

    private function isDate(): string
    {
        return "data_type_string IN ('ezdate', 'ezdatetime')";
    }

    /**
     * @param int[] $dates
     *
     * @return int[]
     */
    private function shift(array $dates): array
    {
        return array_map(static function (int $date): int {
            return $date + self::SHIFT;
        }, $dates);
    }
}
