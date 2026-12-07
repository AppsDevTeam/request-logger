<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests\Fixtures;

use Nette\Application\UI\Presenter;

/** An API error presenter: answers with JSON, optionally with its own status code. */
final class ErrorPresenter extends Presenter
{
	public ?int $code = null;

	protected function startup(): void
	{
		parent::startup();

		if ($this->code !== null) {
			$this->getHttpResponse()->setCode($this->code);
		}

		$this->sendJson(['error' => 'Request rejected.']);
	}
}
