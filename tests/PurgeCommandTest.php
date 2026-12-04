<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests;

use ADT\RequestLogger\Console\PurgeCommand;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * request-logger:purge - deleting request log records older than their retention.
 *
 * The body has a shorter retention than the header; a header past its retention takes its
 * body with it.
 */
final class PurgeCommandTest extends TestCase
{
	private string $dbFile;
	private Connection $connection;

	protected function setUp(): void
	{
		$this->dbFile = sys_get_temp_dir() . '/request-logger-purge-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';
		$this->connection = DriverManager::getConnection($this->dbParams());
		// no foreign keys on purpose: the command must not rely on ON DELETE CASCADE
		$this->connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL)');
		$this->connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY, request_log_id INTEGER NOT NULL, created_at TEXT NOT NULL)');
	}

	protected function tearDown(): void
	{
		$this->connection->close();
		@unlink($this->dbFile);
	}

	public function testDeletesBodiesAndHeadersPastTheirRetention(): void
	{
		$this->insertRequest(1, '-2 days');
		$this->insertRequest(2, '-2 months');
		$this->insertRequest(3, '-8 months');

		$tester = $this->purge(new PurgeCommand($this->dbParams(), '6 months', '1 month'));

		self::assertSame(Command::SUCCESS, $tester->getStatusCode());
		// the 2 months old request keeps its header, only its body is gone
		self::assertSame([1, 2], $this->ids('request_log'));
		self::assertSame([1], $this->ids('request_log_body', 'request_log_id'));
	}

	public function testHeaderPurgeDeletesItsBodyWithoutCascade(): void
	{
		// a body newer than the header (written later in the same request) would survive
		// the body purge - the header purge must take it along, not leave it orphaned
		$this->connection->insert('request_log', ['id' => 1, 'created_at' => $this->at('-8 months')]);
		$this->connection->insert('request_log_body', ['id' => 1, 'request_log_id' => 1, 'created_at' => $this->at('-2 days')]);

		$this->purge(new PurgeCommand($this->dbParams(), '6 months', '1 month'));

		self::assertSame([], $this->ids('request_log'));
		self::assertSame([], $this->ids('request_log_body'));
	}

	public function testDryRunOnlyCounts(): void
	{
		$this->insertRequest(1, '-2 months');
		$this->insertRequest(2, '-8 months');

		$tester = $this->purge(new PurgeCommand($this->dbParams(), '6 months', '1 month'), ['--dry-run' => true]);

		self::assertSame([1, 2], $this->ids('request_log'));
		self::assertSame([1, 2], $this->ids('request_log_body', 'request_log_id'));
		self::assertStringContainsString('to delete', $tester->getDisplay());
		self::assertMatchesRegularExpression('/request_log_body\s+1 month\s+2/', $tester->getDisplay());
		self::assertMatchesRegularExpression('/request_log\s+6 months\s+1/', $tester->getDisplay());
	}

	public function testDeletesEverythingAcrossBatches(): void
	{
		for ($i = 1; $i <= 7; $i++) {
			$this->insertRequest($i, '-8 months');
		}
		$this->insertRequest(8, '-2 days');

		$this->purge(new PurgeCommand($this->dbParams(), '6 months', '1 month'), ['--batch-size' => '3']);

		self::assertSame([8], $this->ids('request_log'));
		self::assertSame([8], $this->ids('request_log_body', 'request_log_id'));
	}

	public function testBodyRetentionLongerThanHeaderIsRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);

		$this->purge(new PurgeCommand($this->dbParams(), '1 month', '6 months'));
	}

	public function testInvalidRetentionIsRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);

		$this->purge(new PurgeCommand($this->dbParams(), 'forever', '1 month'));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function dbParams(): array
	{
		return ['driver' => 'pdo_sqlite', 'path' => $this->dbFile];
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function purge(PurgeCommand $command, array $input = []): CommandTester
	{
		$tester = new CommandTester($command->setSleepMs(0));
		$tester->execute($input);

		return $tester;
	}

	private function insertRequest(int $id, string $age): void
	{
		// header and body share one instant, the same as RequestLogger writes them
		$createdAt = $this->at($age);
		$this->connection->insert('request_log', ['id' => $id, 'created_at' => $createdAt]);
		$this->connection->insert('request_log_body', ['id' => $id, 'request_log_id' => $id, 'created_at' => $createdAt]);
	}

	private function at(string $age): string
	{
		return new DateTimeImmutable('now', new DateTimeZone('UTC'))->modify($age)->format('Y-m-d H:i:s.u');
	}

	/**
	 * @return list<int>
	 */
	private function ids(string $table, string $column = 'id'): array
	{
		return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT $column FROM $table ORDER BY $column"));
	}
}
