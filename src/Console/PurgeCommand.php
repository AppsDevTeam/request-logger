<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Console;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes request log records older than their retention.
 *
 * The body (`request_log_body`: headers, parameters, payload, response) is the bulky and
 * the sensitive part, so it has its own, shorter retention; the header (`request_log`: method,
 * URL, status code, IP, response time) is kept longer for investigating incidents. A header
 * older than its retention takes the rest of its body with it.
 *
 * Deletes over DBAL, not the ORM: there may be millions of rows and hydrating them into
 * entities only to throw them away would eat memory and time. In batches with a pause in
 * between, because one big DELETE holds locks and the replica falls behind. A batch selects
 * the ids first and then deletes them - `DELETE ... LIMIT` is MySQL only and MySQL in turn
 * does not allow LIMIT in an `IN` subquery.
 *
 * Uses its own connection from the same parameters as RequestLogger, so it works in projects
 * that do not run Doctrine ORM on the log tables at all.
 *
 * Not for projects that move the logs to separate storage (adt/log-mover) - there the target
 * storage holds the retention and deleting in the source by age could lose records that have
 * not been moved yet.
 */
#[AsCommand(name: 'request-logger:purge', description: 'Deletes request log records older than their retention')]
class PurgeCommand extends Command
{
	/** A compromise between how long locks are held and the number of queries. */
	public const int BATCH_SIZE = 10000;

	public const string HEADER_TABLE = 'request_log';
	public const string BODY_TABLE = 'request_log_body';

	/** Pause between batches so the replica and other traffic keep up. */
	private int $sleepMs = 200;

	/**
	 * @param array<string, mixed> $dbParams the same connection parameters as RequestLogger gets
	 * @param string $retention how long the header (request_log) is kept, e.g. '6 months'
	 * @param string $bodyRetention how long the body (request_log_body) is kept, e.g. '1 month'
	 */
	public function __construct(
		private readonly array $dbParams,
		private readonly string $retention,
		private readonly string $bodyRetention,
	) {
		parent::__construct();
	}

	/** Tests run without the pause between batches. */
	public function setSleepMs(int $sleepMs): static
	{
		$this->sleepMs = $sleepMs;
		return $this;
	}

	protected function configure(): void
	{
		$this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be deleted');
		$this->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows per batch', (string) self::BATCH_SIZE);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dryRun = (bool) $input->getOption('dry-run');
		$batchSize = max(1, (int) $input->getOption('batch-size'));

		// The threshold is computed once for the whole run: recomputing it with every batch
		// would move it in time and the last batch would delete different data than the first.
		// UTC, the same as RequestLogger writes created_at.
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$bodyThreshold = self::threshold($now, $this->bodyRetention);
		$headerThreshold = self::threshold($now, $this->retention);

		// A body cannot outlive its header - it goes with the header. A longer body retention
		// would only pretend to keep data that the header purge deletes anyway.
		if ($bodyThreshold < $headerThreshold) {
			throw new InvalidArgumentException("Body retention '$this->bodyRetention' must not be longer than the header retention '$this->retention'.");
		}

		$connection = DriverManager::getConnection($this->dbParams);

		$rows = [];
		foreach ([[self::BODY_TABLE, $this->bodyRetention, $bodyThreshold], [self::HEADER_TABLE, $this->retention, $headerThreshold]] as [$table, $retention, $threshold]) {
			$count = $dryRun
				? $this->count($connection, $table, $threshold)
				: $this->purge($connection, $table, $threshold, $batchSize);
			$rows[] = [$table, $retention, $count];
		}

		$io->table(['table', 'retention', $dryRun ? 'to delete' : 'deleted'], $rows);

		return self::SUCCESS;
	}

	private static function threshold(DateTimeImmutable $now, string $retention): string
	{
		try {
			$threshold = $now->modify('-' . $retention);
		} catch (DateMalformedStringException) {
			$threshold = false;
		}
		if ($threshold === false || $threshold >= $now) {
			throw new InvalidArgumentException("Retention '$retention' is not a valid positive interval.");
		}

		return $threshold->format('Y-m-d H:i:s.u');
	}

	private function count(Connection $connection, string $table, string $threshold): int
	{
		return (int) $connection->fetchOne("SELECT COUNT(*) FROM $table WHERE created_at < ?", [$threshold]);
	}

	private function purge(Connection $connection, string $table, string $threshold, int $batchSize): int
	{
		$deleted = 0;
		while (true) {
			$ids = $connection->fetchFirstColumn(
				"SELECT id FROM $table WHERE created_at < ? ORDER BY id LIMIT $batchSize",
				[$threshold],
			);
			if (!$ids) {
				return $deleted;
			}

			// the header's bodies first: without ON DELETE CASCADE (or with foreign keys off)
			// the header delete would fail on the foreign key or leave orphaned bodies
			if ($table === self::HEADER_TABLE) {
				$connection->executeStatement(
					'DELETE FROM ' . self::BODY_TABLE . ' WHERE request_log_id IN (?)',
					[$ids],
					[ArrayParameterType::INTEGER],
				);
			}

			$deleted += $connection->executeStatement(
				"DELETE FROM $table WHERE id IN (?)",
				[$ids],
				[ArrayParameterType::INTEGER],
			);

			if (count($ids) < $batchSize) {
				return $deleted;
			}

			if ($this->sleepMs > 0) {
				usleep($this->sleepMs * 1000);
			}
		}
	}
}
