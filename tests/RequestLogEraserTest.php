<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests;

use ADT\RequestLogger\Console\DeleteIdentityCommand;
use ADT\RequestLogger\RequestLogEraser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * RequestLogEraser and request-logger:delete-identity - erasing the request log of one identity
 * when the account is deleted.
 */
final class RequestLogEraserTest extends TestCase
{
	private string $dbFile;
	private Connection $connection;

	protected function setUp(): void
	{
		$this->dbFile = sys_get_temp_dir() . '/request-logger-eraser-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';
		$this->connection = DriverManager::getConnection($this->dbParams());
		// no foreign keys on purpose: the eraser must not rely on ON DELETE CASCADE
		$this->connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY, identity_id INTEGER NULL)');
		$this->connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY, request_log_id INTEGER NOT NULL)');
	}

	protected function tearDown(): void
	{
		$this->connection->close();
		@unlink($this->dbFile);
	}

	public function testDeletesOnlyTheIdentitysRequestsWithTheirBodies(): void
	{
		$this->insertRequest(1, identityId: 15);
		$this->insertRequest(2, identityId: 16);
		$this->insertRequest(3, identityId: 15);
		$this->insertRequest(4, identityId: null);

		self::assertSame(2, new RequestLogEraser($this->dbParams())->deleteByIdentity(15));

		self::assertSame([2, 4], $this->ids('request_log'));
		self::assertSame([2, 4], $this->ids('request_log_body', 'request_log_id'));
	}

	public function testBodiesOnlyKeepTheHeaders(): void
	{
		// the header (time, URL, code, IP) stays for security investigation, the body with
		// personal data goes
		$this->insertRequest(1, identityId: 15);
		$this->insertRequest(2, identityId: 16);

		self::assertSame(1, new RequestLogEraser($this->dbParams())->deleteBodiesByIdentity(15));

		self::assertSame([1, 2], $this->ids('request_log'));
		self::assertSame([2], $this->ids('request_log_body', 'request_log_id'));
	}

	public function testDeletesAcrossBatches(): void
	{
		$this->connection->transactional(function (): void {
			for ($i = 1; $i <= RequestLogEraser::BATCH_SIZE + 1; $i++) {
				$this->insertRequest($i, identityId: 15);
			}
		});

		self::assertSame(RequestLogEraser::BATCH_SIZE + 1, new RequestLogEraser($this->dbParams())->setSleepMs(0)->deleteByIdentity(15));
		self::assertSame([], $this->ids('request_log'));
		self::assertSame([], $this->ids('request_log_body'));
	}

	public function testFailedBatchKeepsItsBodies(): void
	{
		// a header delete failing after the bodies were deleted must not leave headers without
		// their bodies - the whole batch rolls back
		$this->insertRequest(1, identityId: 15);
		$this->insertRequest(2, identityId: 15);
		$this->connection->executeStatement(
			"CREATE TRIGGER fail_header_delete BEFORE DELETE ON request_log WHEN OLD.id = 2 BEGIN SELECT RAISE(ABORT, 'locked'); END",
		);

		try {
			new RequestLogEraser($this->dbParams())->deleteByIdentity(15);
			self::fail('The failing delete should have thrown.');
		} catch (DbalException) {
		}

		self::assertSame([1, 2], $this->ids('request_log'));
		self::assertSame([1, 2], $this->ids('request_log_body', 'request_log_id'));
	}

	public function testUnknownIdentityDeletesNothing(): void
	{
		$this->insertRequest(1, identityId: 15);

		self::assertSame(0, new RequestLogEraser($this->dbParams())->deleteByIdentity(99));
		self::assertSame(['requests' => 1, 'bodies' => 1], new RequestLogEraser($this->dbParams())->countByIdentity(15));
	}

	public function testCommandDeletes(): void
	{
		$this->insertRequest(1, identityId: 15);
		$this->insertRequest(2, identityId: 16);

		$tester = $this->runCommand(['identity-id' => '15']);

		self::assertSame(Command::SUCCESS, $tester->getStatusCode());
		self::assertStringContainsString('Deleted 1 requests', $tester->getDisplay());
		self::assertSame([2], $this->ids('request_log'));
	}

	public function testCommandDryRunOnlyCounts(): void
	{
		$this->insertRequest(1, identityId: 15);

		$tester = $this->runCommand(['identity-id' => '15', '--dry-run' => true]);

		self::assertStringContainsString('Would delete 1 bodies and 1 requests', $tester->getDisplay());
		self::assertSame([1], $this->ids('request_log_body'));
	}

	public function testCommandBodiesOnly(): void
	{
		$this->insertRequest(1, identityId: 15);

		$this->runCommand(['identity-id' => '15', '--bodies-only' => true]);

		self::assertSame([1], $this->ids('request_log'));
		self::assertSame([], $this->ids('request_log_body'));
	}

	public function testCommandRejectsNonNumericIdentity(): void
	{
		$this->expectException(InvalidArgumentException::class);

		$this->runCommand(['identity-id' => '15 OR 1=1']);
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
	private function runCommand(array $input): CommandTester
	{
		$tester = new CommandTester(new DeleteIdentityCommand(new RequestLogEraser($this->dbParams())));
		$tester->execute($input);

		return $tester;
	}

	private function insertRequest(int $id, ?int $identityId): void
	{
		$this->connection->insert('request_log', ['id' => $id, 'identity_id' => $identityId]);
		$this->connection->insert('request_log_body', ['id' => $id, 'request_log_id' => $id]);
	}

	/**
	 * @return list<int>
	 */
	private function ids(string $table, string $column = 'id'): array
	{
		return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT $column FROM $table ORDER BY $column"));
	}
}
