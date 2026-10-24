<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests;

use ADT\DoctrineComponents\Listeners\TraitIndexListener;
use ADT\RequestLogger\Tests\Fixtures\TestRequestLog;
use ADT\RequestLogger\Tests\Fixtures\TestRequestLogBody;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\ResolveTargetEntityListener;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/**
 * Indexes declared on RequestLogTrait and RequestLogBodyTrait reach the entity's schema.
 */
final class TraitIndexesTest extends TestCase
{
	public function testRequestLogIsIndexedByPurgeAndSearchColumns(): void
	{
		self::assertSame(
			[['created_at'], ['identity_id'], ['api_key_id'], ['ip'], ['correlation_id'], ['identifier']],
			$this->getIndexedColumns(TestRequestLog::class)
		);
	}

	public function testRequestLogBodyIsIndexedByCreatedAtForRetentionPurging(): void
	{
		self::assertContains(['created_at'], $this->getIndexedColumns(TestRequestLogBody::class));
	}

	/**
	 * @return list<list<string>> columns of every non-primary, non-unique index
	 */
	private function getIndexedColumns(string $entityClass): array
	{
		$config = new Configuration();
		$config->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/Fixtures']));
		$config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
		$config->enableNativeLazyObjects(true);

		$resolveTargetEntity = new ResolveTargetEntityListener();
		$resolveTargetEntity->addResolveTargetEntity('ADT\RequestLogger\Tests\Fixtures\RequestLog', TestRequestLog::class, []);

		$eventManager = new EventManager();
		$eventManager->addEventSubscriber(new TraitIndexListener());
		$eventManager->addEventSubscriber($resolveTargetEntity);

		$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
		$em = new EntityManager($connection, $config, $eventManager);

		$schema = (new SchemaTool($em))->getSchemaFromMetadata([
			$em->getClassMetadata(TestRequestLog::class),
			$em->getClassMetadata(TestRequestLogBody::class),
		]);
		$table = $schema->getTable($em->getClassMetadata($entityClass)->getTableName());

		$columns = [];
		foreach ($table->getIndexes() as $index) {
			if (!$index->isPrimary() && !$index->isUnique()) {
				$columns[] = $index->getColumns();
			}
		}

		return $columns;
	}
}
