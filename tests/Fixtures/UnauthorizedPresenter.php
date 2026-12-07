<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests\Fixtures;

use Nette\Application\UI\Presenter;
use Nette\Http\IResponse;

/** Rejects the request the usual Nette way - BadRequestException handled by the error presenter. */
final class UnauthorizedPresenter extends Presenter
{
	public function actionDefault(): void
	{
		$this->error('Incorrect X-API-Key.', IResponse::S401_Unauthorized);
	}
}
