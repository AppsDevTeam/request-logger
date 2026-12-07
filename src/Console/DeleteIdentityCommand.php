<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Console;

use ADT\RequestLogger\RequestLogEraser;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Erases the request log of one identity by hand - an erasure request handled outside
 * the application, or a cleanup after an account deleted before the project called
 * RequestLogEraser itself.
 */
#[AsCommand(name: 'request-logger:delete-identity', description: 'Deletes the request log records of one identity')]
class DeleteIdentityCommand extends Command
{
	public function __construct(
		private readonly RequestLogEraser $eraser,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('identity-id', InputArgument::REQUIRED, 'request_log.identity_id');
		$this->addOption('bodies-only', null, InputOption::VALUE_NONE, 'Delete only the bodies, keep the headers');
		$this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be deleted');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		$identityId = (string) $input->getArgument('identity-id');
		if (!ctype_digit($identityId)) {
			throw new InvalidArgumentException("Identity id '$identityId' is not a positive integer.");
		}
		$identityId = (int) $identityId;

		if ($input->getOption('dry-run')) {
			$counts = $this->eraser->countByIdentity($identityId);
			$io->text("Would delete {$counts['bodies']} bodies" . ($input->getOption('bodies-only') ? '.' : " and {$counts['requests']} requests."));

			return self::SUCCESS;
		}

		if ($input->getOption('bodies-only')) {
			$io->text('Deleted ' . $this->eraser->deleteBodiesByIdentity($identityId) . ' bodies.');
		} else {
			$io->text('Deleted ' . $this->eraser->deleteByIdentity($identityId) . ' requests with their bodies.');
		}

		return self::SUCCESS;
	}
}
