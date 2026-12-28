<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace EzSystems\PlatformInstallerBundle\Command;

use EzSystems\PlatformInstallerBundle\Sqlite\KeyRepair;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class RepairSqliteKeysCommand extends Command
{
    /** @var \EzSystems\PlatformInstallerBundle\Sqlite\KeyRepair */
    private $keyRepair;

    public function __construct(KeyRepair $keyRepair)
    {
        $this->keyRepair = $keyRepair;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('exponential:sqlite:repair-keys')
            ->setDescription('Shows, and with --apply repairs, SQLite tables that cannot hold several versions of a row')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write a copy of the database, then repair the tables')
            ->addOption('copy', null, InputOption::VALUE_REQUIRED, 'File for the copy, which must not exist yet (default: next to the database)')
            ->setHelp(
                <<<'HELP'
Without <info>--apply</info> the command only shows which tables have a key with fewer columns than declared. In such a
database, content and content types can be created but not edited.

With <info>--apply</info> it writes a copy of the database file, compares it with the database, and rebuilds the tables
in one transaction. The database stays as it was if anything differs afterwards. Other programs wait until it is done.
HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->keyRepair->isSqlite()) {
            $output->writeln('This is not an SQLite database, there is nothing to repair.');

            return 0;
        }

        $wrong = $this->keyRepair->findWrongKeys();
        if ($wrong === []) {
            $output->writeln('<info>Every table has the key it is declared with, there is nothing to repair.</info>');

            return 0;
        }

        foreach ($wrong as $table => $keys) {
            $output->writeln(sprintf(
                '%s: key (%s), declared (%s), %d rows',
                $table,
                implode(', ', $keys['actual']),
                implode(', ', $keys['declared']),
                $keys['rows']
            ));
        }

        if (!$input->getOption('apply')) {
            $output->writeln('<comment>Nothing was changed. Run the command again with --apply to repair these tables.</comment>');

            return 0;
        }

        try {
            $copy = $this->keyRepair->repair(
                $input->getOption('copy'),
                static function (string $message) use ($output): void {
                    $output->writeln($message);
                }
            );
        } catch (Throwable $e) {
            $output->writeln('<error>The database was left as it was.</error>');
            $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);

            return 1;
        }
        if ($copy === null) {
            $output->writeln('<info>Another process has repaired the tables in the meantime.</info>');

            return 0;
        }
        $output->writeln('<info>Repaired. Keep the copy until you have checked the site.</info>');

        return 0;
    }
}
