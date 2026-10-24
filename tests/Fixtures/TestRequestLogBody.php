<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests\Fixtures;

use ADT\DoctrineComponents\Entities\Traits\Identifier;
use Doctrine\ORM\Mapping as ORM;
use ADT\RequestLogger\Entities\RequestLogBody;
use ADT\RequestLogger\Entities\RequestLogBodyTrait;

#[ORM\Entity]
final class TestRequestLogBody implements RequestLogBody
{
	use Identifier;
	use RequestLogBodyTrait;
}
