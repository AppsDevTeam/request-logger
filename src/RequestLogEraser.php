<?php

declare(strict_types=1);

namespace ADT\RequestLogger;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;

/**
 * Erases the request log of one identity, e.g. when the account is deleted (right to erasure).
 *
 * Only requests the logger linked to the identity are found - those made while the user was
 * logged in. Requests before the login (sign-in, sign-up, contact checks) carry no identity_id;
 * they are left to the retention (see PurgeCommand) and to personal data masking in the sanitizer.
 *
 * Uses its own connection from the same parameters as RequestLogger and deletes in batches
 * the same way as PurgeCommand: ids first, then `DELETE ... WHERE id IN (...)`, bodies before
 * their headers so it does not depend on ON DELETE CASCADE.
 */
final class RequestLogEraser
{
	public const int BATCH_SIZE = 1000;

	/**
	 * @param array<string, mixed> $dbParams the same connection parameters as RequestLogger gets
	 */
	public function __construct(
		private readonly array $dbParams,
	) {
	}

	/**
	 * Deletes the identity's requests entirely - headers and bodies.
	 *
	 * @return int number of deleted requests (headers)
	 * @throws Exception
	 */
	public function deleteByIdentity(int $identityId): int
	{
		$connection = $this->connect();
		$deleted = 0;

		while ($ids = $connection->fetchFirstColumn(
			'SELECT id FROM request_log WHERE identity_id = ? ORDER BY id LIMIT ' . self::BATCH_SIZE,
			[$identityId],
		)) {
			$connection->executeStatement('DELETE FROM request_log_body WHERE request_log_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
			$deleted += $connection->executeStatement('DELETE FROM request_log WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
		}

		return $deleted;
	}

	/**
	 * Deletes only the bodies (headers, parameters, payload, response) - the part with personal
	 * data. The header (time, method, URL, status code, IP, identity_id) stays for security
	 * investigation and goes with the regular retention.
	 *
	 * @return int number of deleted bodies
	 * @throws Exception
	 */
	public function deleteBodiesByIdentity(int $identityId): int
	{
		$connection = $this->connect();
		$deleted = 0;

		while ($ids = $connection->fetchFirstColumn(
			'SELECT b.id FROM request_log_body b JOIN request_log l ON l.id = b.request_log_id WHERE l.identity_id = ? ORDER BY b.id LIMIT ' . self::BATCH_SIZE,
			[$identityId],
		)) {
			$deleted += $connection->executeStatement('DELETE FROM request_log_body WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
		}

		return $deleted;
	}

	/**
	 * @return array{requests: int, bodies: int}
	 * @throws Exception
	 */
	public function countByIdentity(int $identityId): array
	{
		$connection = $this->connect();

		return [
			'requests' => (int) $connection->fetchOne('SELECT COUNT(*) FROM request_log WHERE identity_id = ?', [$identityId]),
			'bodies' => (int) $connection->fetchOne(
				'SELECT COUNT(*) FROM request_log_body b JOIN request_log l ON l.id = b.request_log_id WHERE l.identity_id = ?',
				[$identityId],
			),
		];
	}

	private function connect(): Connection
	{
		return DriverManager::getConnection($this->dbParams);
	}
}
