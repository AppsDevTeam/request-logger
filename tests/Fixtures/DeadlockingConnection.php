<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;

/**
 * Loses the body insert to a deadlock the first `deadlocks` times (a connection parameter),
 * as MySQL does when the log move holds locks on request_log_body.
 */
final class DeadlockingConnection extends Connection
{
	public int $bodyAttempts = 0;

	public function insert(string $table, array $data, array $types = []): int|string
	{
		if ($table === 'request_log_body' && ++$this->bodyAttempts <= $this->getParams()['deadlocks']) {
			throw new DeadlockException(
				new class ('Deadlock found when trying to get lock; try restarting transaction', '40001', 1213) extends AbstractException {},
				null,
			);
		}

		return parent::insert($table, $data, $types);
	}
}
