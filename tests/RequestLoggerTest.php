<?php

declare(strict_types=1);

namespace ADT\RequestLogger\Tests;

use ADT\LogSanitizer\SensitiveDataSanitizer;
use ADT\RequestLogger\RequestLogger;
use ADT\RequestLogger\Tests\Fixtures\DeadlockingConnection;
use ADT\RequestLogger\Tests\Fixtures\ErrorPresenter;
use ADT\RequestLogger\Tests\Fixtures\TestPresenter;
use ADT\RequestLogger\Tests\Fixtures\TestSecurityUser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DeadlockException;
use Nette\Application\Application;
use Nette\Application\PresenterFactory;
use Nette\Application\Responses\TextResponse;
use Nette\Application\Routers\SimpleRouter;
use Nette\Application\UI\Presenter;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use Tracy\Debugger;

/**
 * RequestLogger - writing requests into the request_log table.
 *
 * Covers what does not need a database: custom project columns and the condition
 * under which a request is not logged at all.
 */
final class RequestLoggerTest extends TestCase
{
	private ?string $originalLogDirectory;
	private string $logDir;

	/** @var list<string> */
	private array $tempFiles = [];

	protected function setUp(): void
	{
		// All tests run in a single process - the logger's static state must be reset,
		// otherwise it would leak over from the previous test.
		self::resetRequestLogger();

		$this->originalLogDirectory = Debugger::$logDirectory;
		$this->logDir = sys_get_temp_dir() . '/request-logger-tests/' . getmypid() . '-' . bin2hex(random_bytes(4));
		mkdir($this->logDir, 0777, recursive: true);
		Debugger::$logDirectory = $this->logDir;
	}

	protected function tearDown(): void
	{
		self::resetRequestLogger();

		Debugger::$logDirectory = $this->originalLogDirectory;
		array_map(unlink(...), array_filter($this->tempFiles, file_exists(...)));
		array_map(unlink(...), glob($this->logDir . '/*') ?: []);
		@rmdir($this->logDir);
	}

	public function testCustomColumnsAreAdded(): void
	{
		self::assertSame([], self::extraLogData());

		RequestLogger::addValue('device_id', 'abc');
		RequestLogger::addValue('correlation_id', 'export-42');

		self::assertSame(['device_id' => 'abc', 'correlation_id' => 'export-42'], self::extraLogData());
	}

	public function testSameColumnIsOverwritten(): void
	{
		RequestLogger::addValue('device_id', 'first');
		RequestLogger::addValue('device_id', 'second');

		self::assertSame(['device_id' => 'second'], self::extraLogData());
	}

	public function testColumnValueCanBeAnything(): void
	{
		RequestLogger::addValue('count', 42);
		RequestLogger::addValue('flag', true);
		RequestLogger::addValue('nothing', null);

		self::assertSame(['count' => 42, 'flag' => true, 'nothing' => null], self::extraLogData());
	}

	public function testLoggingSwitchesAreOffByDefault(): void
	{
		self::assertFalse(RequestLogger::$logResponse);
		self::assertNull(RequestLogger::$apiKeyId);
	}

	public function testAnonymousRequestIsNotLogged(): void
	{
		// Without this, every request of an anonymous visitor would create a row in request_log.
		// There is no database in the test - if it tried to log, it would fail and the failure
		// would be written to critical.log.
		self::createLogger(isLoggedIn: false)->logRequest(new TestPresenter(), new TextResponse('ok'));

		self::assertFileDoesNotExist($this->logDir . '/critical.log');
	}

	public function testRequestWithApiKeyIsLoggedEvenWithoutLogin(): void
	{
		RequestLogger::$apiKeyId = 7;

		// Logging starts (does not return early) and fails only on the unassembled request.
		// A logging failure must never break the request - it is logged and the request carries on.
		self::createLogger(isLoggedIn: false)->logRequest(new TestPresenter(), new TextResponse('ok'));

		self::assertStringContainsString('RequestLogger failed', file_get_contents($this->logDir . '/critical.log'));
	}

	public function testJsonDepthIsLimitedToMysqlLimit(): void
	{
		// MySQL accepts 100 levels in a json column, PHP parses up to 512 - a body between these
		// limits would pass through the application and only break on insert.
		self::assertSame(100, new ReflectionClassConstant(RequestLogger::class, 'MAX_JSON_COLUMN_DEPTH')->getValue());
	}

	public function testWhenBodyFailsNoHeaderIsLeftBehind(): void
	{
		// Header and body are two inserts, but one transaction. Without it there is a moment
		// when the parent is already in the database but the body is not - and a concurrent
		// log move can move it away and delete it at that moment, so the body fails on the
		// foreign key:
		//   Cannot add or update a child row: a foreign key constraint fails
		// Here the same is simulated by a missing body table: when writing the body fails,
		// no orphaned header may be left behind.
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';
		$dbParams = ['driver' => 'pdo_sqlite', 'path' => $file];

		try {
			$connection = DriverManager::getConnection($dbParams);
			$connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT)');
			// request_log_body intentionally does not exist

			$logger = new RequestLogger($dbParams, new TestSecurityUser(isLoggedIn: true), new SensitiveDataSanitizer());
			$writeLog = new ReflectionMethod(RequestLogger::class, 'writeLog');

			$failed = false;
			try {
				$writeLog->invoke($logger, $connection, ['created_at' => '2026-09-20 12:00:00'], ['headers' => null]);
			} catch (DbalException) {
				$failed = true;
			}

			self::assertTrue($failed, 'writing the body should have failed');
			self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM request_log'), 'the header must have been rolled back');
		} finally {
			@unlink($file);
		}
	}

	public function testWriteIsRetriedAfterDeadlock(): void
	{
		// The log move deletes from the same tables. MySQL resolves a deadlock by rolling back
		// the smaller transaction - always the logger's - and the request used to be lost:
		//   SQLSTATE[40001]: Serialization failure: 1213 Deadlock found
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';

		try {
			$connection = self::createLogTables($file, deadlocks: 2);

			self::writeLog($connection);

			self::assertSame(3, $connection->bodyAttempts);
			self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM request_log'), 'the rolled back attempts leave nothing behind');
			self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM request_log_body'));
		} finally {
			@unlink($file);
		}
	}

	public function testRepeatedDeadlockIsGivenUp(): void
	{
		// Retried only a few times - a request must not hang on its own log.
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';

		try {
			$connection = self::createLogTables($file, deadlocks: PHP_INT_MAX);

			try {
				self::writeLog($connection);
				self::fail('Expected a deadlock.');
			} catch (DeadlockException) {
			}

			self::assertSame(3, $connection->bodyAttempts);
			self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM request_log'));
		} finally {
			@unlink($file);
		}
	}

	public function testCardNumberInResponseIsMaskedWithoutAlert(): void
	{
		// The alert means "broken integration upstream" and belongs to data someone else sent.
		// The response is our own output - random digits with a valid Luhn in it (EANs,
		// coordinates in an SVG) used to send a false alarm on every sync.
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';
		$dbParams = ['driver' => 'pdo_sqlite', 'path' => $file];

		try {
			$connection = DriverManager::getConnection($dbParams);
			$connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at, method, url, ip, code, response_time, identity_id, api_key_id)');
			$connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY AUTOINCREMENT, request_log_id, created_at, headers, params, post_data, raw_data_json, raw_data_text, response_json, response_text)');

			$alerts = [];
			$sanitizer = new SensitiveDataSanitizer()
				->onCardNumberDetected(function (string $scheme, int $length, string $path) use (&$alerts): void {
					$alerts[] = $path;
				});

			$presenter = new TestPresenter();
			$presenter->injectPrimary(
				new Request(
					new UrlScript('https://example.com/v1/items'),
					method: 'POST',
					rawBodyCallback: fn() => '{"note":"4111111111111111"}',
				),
				new Response(),
			);

			RequestLogger::$apiKeyId = 7;
			RequestLogger::$logResponse = true;
			new RequestLogger($dbParams, new TestSecurityUser(isLoggedIn: false), $sanitizer)
				->logRequest($presenter, new TextResponse('{"ean":"30569309025904"}'));

			self::assertFileDoesNotExist($this->logDir . '/critical.log');
			self::assertSame(['note'], $alerts, 'only the request raises the alert');
			self::assertSame(
				['{"note":"************1111"}', '{"ean":"**********5904"}'],
				array_values($connection->fetchAssociative('SELECT raw_data_json, response_json FROM request_log_body')),
				'both are masked',
			);
		} finally {
			@unlink($file);
		}
	}

	public function testFormBodyIsNotStoredRaw(): void
	{
		// The sanitizer masks values by their keys and a urlencoded string has none for it,
		// so the password of a sign-in form used to be stored readable in raw_data_text.
		// The same data is in $_POST, stored sanitized in post_data.
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';
		$dbParams = ['driver' => 'pdo_sqlite', 'path' => $file];
		$post = $_POST;

		try {
			$connection = DriverManager::getConnection($dbParams);
			$connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at, method, url, ip, code, response_time, identity_id, api_key_id)');
			$connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY AUTOINCREMENT, request_log_id, created_at, headers, params, post_data, raw_data_json, raw_data_text, response_json, response_text)');

			foreach (['application/x-www-form-urlencoded; charset=UTF-8', 'multipart/form-data; boundary=x'] as $contentType) {
				$_POST = ['email' => 'user@example.com', 'password' => 'secret-password'];
				$presenter = new TestPresenter();
				$presenter->injectPrimary(
					new Request(
						new UrlScript('https://example.com/sign/in'),
						method: 'POST',
						headers: ['content-type' => $contentType],
						rawBodyCallback: fn() => 'email=user%40example.com&password=secret-password',
					),
					new Response(),
				);

				RequestLogger::$apiKeyId = 7;
				new RequestLogger($dbParams, new TestSecurityUser(isLoggedIn: false), new SensitiveDataSanitizer())
					->logRequest($presenter, new TextResponse(''));
			}

			$rows = $connection->fetchAllAssociative('SELECT post_data, raw_data_json, raw_data_text FROM request_log_body');
			self::assertCount(2, $rows);
			foreach ($rows as $row) {
				self::assertNull($row['raw_data_text']);
				self::assertNull($row['raw_data_json']);
				self::assertStringContainsString('user@example.com', $row['post_data']);
				self::assertStringNotContainsString('secret-password', $row['post_data']);
			}
		} finally {
			$_POST = $post;
			@unlink($file);
		}
	}

	public function testFailedAuthenticationIsNotLoggedByDefault(): void
	{
		// Off by default: logging anonymous attempts is a decision of the project (volume, retention).
		RequestLogger::authenticationFailed('invalid_api_key');

		self::createLogger(isLoggedIn: false)->logRequest(new TestPresenter(), new TextResponse('ok'));

		self::assertFileDoesNotExist($this->logDir . '/critical.log');
	}

	public function testMarkedFailedAuthenticationIsLoggedWithoutPayloadOrCredential(): void
	{
		// An invalid API key used to end the request before $apiKeyId was set, so the attempt
		// left no trace at all. The credential must not get into the log, and neither may the
		// payload - anyone can send any number of attempts, of any size.
		$post = $_POST;

		try {
			$_POST = ['email' => 'user@example.com'];
			$connection = $this->logFailedAttempt(
				code: 400,
				headers: ['x-api-key' => 'mobile-app s3cr3t-k3y-value', 'user-agent' => 'curl/8.0'],
				query: ['lang' => 'en'],
				mark: 'invalid_api_key',
			);

			$log = $connection->fetchAssociative('SELECT code, identity_id, api_key_id, identifier FROM request_log');
			self::assertEquals(['code' => 400, 'identity_id' => null, 'api_key_id' => null, 'identifier' => 'invalid_api_key'], $log);

			$body = $connection->fetchAssociative('SELECT headers, params, post_data, raw_data_json, raw_data_text, response_json, response_text FROM request_log_body');
			self::assertSame(['user-agent' => 'curl/8.0'], json_decode($body['headers'], true), 'X-Api-Key is dropped');
			self::assertSame('{"lang":"en"}', $body['params']);
			self::assertNull($body['post_data']);
			self::assertNull($body['raw_data_json']);
			self::assertNull($body['raw_data_text']);
			self::assertNull($body['response_json']);
			self::assertNull($body['response_text']);
			self::assertStringNotContainsString('s3cr3t', implode('', array_filter($log + $body)));
		} finally {
			$_POST = $post;
		}
	}

	public function testAnonymous401IsLoggedAsFailedAuthentication(): void
	{
		// e.g. a failed Basic auth - the project does not have to mark it
		$connection = $this->logFailedAttempt(code: 401);

		self::assertSame('authentication_failed', $connection->fetchOne('SELECT identifier FROM request_log'));
	}

	public function testProjectCredentialsInHeadersAndQueryAreNotStored(): void
	{
		// A project authenticates with headers and parameters of its own names; a failed attempt
		// with an expired key of a legitimate user used to store the key in full.
		$connection = $this->logFailedAttempt(
			code: 401,
			headers: [
				'x-auth' => 'expired-key-1',
				'x-signature' => 'expired-key-2',
				'x-device-token' => 'expired-key-3',
				'x-client-secret' => 'expired-key-4',
				'user-agent' => 'curl/8.0',
			],
			query: [
				'key' => 'expired-key-5',
				'api_key' => 'expired-key-6',
				'apiKey' => 'expired-key-7',
				'access_token' => 'expired-key-8',
				'signature' => 'expired-key-9',
				'lang' => 'en',
				'keyword' => 'shoes',
				'author' => 'Jan',
			],
		);

		$body = $connection->fetchAssociative('SELECT headers, params FROM request_log_body');
		self::assertSame(
			['x-auth' => '***', 'x-signature' => '***', 'x-device-token' => '***', 'x-client-secret' => '***', 'user-agent' => 'curl/8.0'],
			json_decode($body['headers'], true),
		);
		self::assertSame(
			['key' => '***', 'api_key' => '***', 'apiKey' => '***', 'access_token' => '***', 'signature' => '***', 'lang' => 'en', 'keyword' => 'shoes', 'author' => 'Jan'],
			json_decode($body['params'], true),
		);
		self::assertStringNotContainsString('expired-key', implode('', $body));
	}

	public function testCredentialsOfAnAuthenticatedRequestAreNotStoredEither(): void
	{
		// a valid key is worth even more than an expired one
		$connection = $this->logFailedAttempt(code: 200, headers: ['x-auth' => 'valid-key'], query: ['key' => 'valid-key'], isLoggedIn: true);

		self::assertStringNotContainsString('valid-key', implode('', $connection->fetchAssociative('SELECT headers, params FROM request_log_body')));
	}

	public function testSensitiveHeadersAndQueryParametersAreConfigurable(): void
	{
		$connection = $this->logFailedAttempt(
			code: 401,
			headers: ['x-device' => 'device-secret', 'x-auth' => 'kept'],
			query: ['pin' => '1234', 'key' => 'kept'],
			loggerOptions: ['sensitiveHeaders' => ['X-Device'], 'sensitiveQueryParameters' => ['pin']],
		);

		$body = $connection->fetchAssociative('SELECT headers, params FROM request_log_body');
		self::assertSame(['x-device' => '***', 'x-auth' => 'kept'], json_decode($body['headers'], true), 'the list replaces the defaults');
		self::assertSame(['pin' => '***', 'key' => 'kept'], json_decode($body['params'], true));

		$connection = $this->logFailedAttempt(
			code: 401,
			headers: ['x-device' => 'device-secret', 'x-auth' => 'expired-key'],
			query: ['otp' => '123456', 'key' => 'expired-key'],
			setup: fn(RequestLogger $logger) => $logger->addSensitiveHeaders('x-device')->addSensitiveQueryParameters('otp'),
		);

		$body = $connection->fetchAssociative('SELECT headers, params FROM request_log_body');
		self::assertSame(['x-device' => '***', 'x-auth' => '***'], json_decode($body['headers'], true), 'added to the defaults');
		self::assertSame(['otp' => '***', 'key' => '***'], json_decode($body['params'], true));
	}

	public function testAnonymous401FromErrorIsLoggedAsFailedAuthentication(): void
	{
		// $this->error('...', 401) throws BadRequestException: the presenter's shutdown does not
		// run and the request is logged by the error presenter
		$connection = $this->runApplicationWithFailedAuthentication(errorPresenterCode: null);

		self::assertEquals(
			['code' => 401, 'identifier' => 'authentication_failed'],
			$connection->fetchAssociative('SELECT code, identifier FROM request_log'),
		);
	}

	public function testAnonymous401FromErrorIsLoggedEvenWhenErrorPresenterChangesTheCode(): void
	{
		// an API error presenter answering every BadRequestException with 400 hides the 401
		// from the response - the rejected authentication is still in the exception
		$connection = $this->runApplicationWithFailedAuthentication(errorPresenterCode: 400);

		self::assertEquals(
			['code' => 400, 'identifier' => 'authentication_failed'],
			$connection->fetchAssociative('SELECT code, identifier FROM request_log'),
		);
	}

	public function testOwnIdentifierOfA401IsKept(): void
	{
		RequestLogger::addValue('identifier', 'expired_session');

		$connection = $this->logFailedAttempt(code: 401);

		self::assertSame('expired_session', $connection->fetchOne('SELECT identifier FROM request_log'));
	}

	public function testOtherAnonymousRequestsAreStillNotLogged(): void
	{
		$connection = $this->logFailedAttempt(code: 200);

		self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM request_log'));
	}

	/**
	 * Logs one anonymous request with logFailedAuthentication on, into a fresh SQLite database.
	 *
	 * @param array<string, string> $headers
	 * @param array<string, string> $query
	 */
	private function logFailedAttempt(
		int $code,
		array $headers = [],
		array $query = [],
		?string $mark = null,
		array $loggerOptions = [],
		?\Closure $setup = null,
		bool $isLoggedIn = false,
	): Connection
	{
		$connection = $this->createFailedAttemptDatabase($dbParams);

		$get = $_GET;
		try {
			$_GET = $query;
			$response = new Response();
			$response->setCode($code);
			$presenter = new TestPresenter();
			$presenter->injectPrimary(
				new Request(
					new UrlScript('https://example.com/v1/sessions'),
					headers: $headers,
					method: 'POST',
					rawBodyCallback: fn() => '{"email":"user@example.com","code":"1234"}',
				),
				$response,
			);

			if ($mark !== null) {
				RequestLogger::authenticationFailed($mark);
			}
			RequestLogger::$logResponse = true;
			$logger = new RequestLogger($dbParams, new TestSecurityUser(isLoggedIn: $isLoggedIn), new SensitiveDataSanitizer(), true, ...$loggerOptions);
			if ($setup !== null) {
				$setup($logger);
			}
			$logger->logRequest($presenter, new TextResponse('{"error":"Incorrect X-API-Key."}'));
		} finally {
			$_GET = $get;
		}

		self::assertFileDoesNotExist($this->logDir . '/critical.log');

		return $connection;
	}

	/**
	 * Runs a real Nette application whose presenter rejects the request with `$this->error('...', 401)`;
	 * the logger is hooked to onShutdown of every presenter, as projects do it.
	 */
	private function runApplicationWithFailedAuthentication(?int $errorPresenterCode): Connection
	{
		$connection = $this->createFailedAttemptDatabase($dbParams);
		$logger = new RequestLogger($dbParams, new TestSecurityUser(isLoggedIn: false), new SensitiveDataSanitizer(), logFailedAuthentication: true);

		$httpRequest = new Request(new UrlScript('https://example.com/v1/sessions'), method: 'POST');
		$httpResponse = new Response();
		$router = new SimpleRouter('Unauthorized:default');
		$presenterFactory = new PresenterFactory(function (string $class) use (&$presenterFactory, $httpRequest, $httpResponse, $router, $logger, $errorPresenterCode): Presenter {
			$presenter = new $class();
			$presenter->injectPrimary($httpRequest, $httpResponse, $presenterFactory, $router);
			$presenter->onShutdown[] = $logger->logRequest(...);
			if ($presenter instanceof ErrorPresenter) {
				$presenter->code = $errorPresenterCode;
			}

			return $presenter;
		});
		$presenterFactory->setMapping(['*' => 'ADT\RequestLogger\Tests\Fixtures\*Presenter']);

		$application = new Application($presenterFactory, $router, $httpRequest, $httpResponse);
		$application->errorPresenter = 'Error';
		$application->catchExceptions = true;

		ob_start();
		try {
			$application->run();
		} finally {
			ob_end_clean();
		}

		self::assertFileDoesNotExist($this->logDir . '/critical.log');

		return $connection;
	}

	/**
	 * @param-out array<string, mixed> $dbParams
	 */
	private function createFailedAttemptDatabase(?array &$dbParams): Connection
	{
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';
		$this->tempFiles[] = $file;
		$dbParams = ['driver' => 'pdo_sqlite', 'path' => $file];

		$connection = DriverManager::getConnection($dbParams);
		$connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at, method, url, ip, code, response_time, identity_id, api_key_id, identifier)');
		$connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY AUTOINCREMENT, request_log_id, created_at, headers, params, post_data, raw_data_json, raw_data_text, response_json, response_text)');

		return $connection;
	}

	public function testPersonalDataIsShortenedWhenSwitchedOn(): void
	{
		// The request log used to keep e-mails, phone numbers, IBANs and account numbers readable
		// for the whole retention - in the query, the payload and the response alike.
		$rows = [];
		foreach ([false, true] as $maskPersonalData) {
			$rows[] = $this->logProfileRequest($maskPersonalData);
		}

		self::assertSame(
			[
				'{"email":"jan@example.com"}',
				'{"phone_number":"+420777123456","note":"jan@example.com"}',
				'{"data":{"email":"jan@example.com","bank_account":"2000145399/0800","iban":"CZ6508000000192000145399"}}',
			],
			$rows[0],
			'off by default',
		);
		self::assertSame(
			[
				'{"email":"***@example.com"}',
				'{"phone_number":"+*********456","note":"***@example.com"}',
				'{"data":{"email":"***@example.com","bank_account":"******5399/0800","iban":"CZ******************5399"}}',
			],
			$rows[1],
		);
	}

	/**
	 * @return list<string> params, raw_data_json and response_json of the logged request
	 */
	private function logProfileRequest(bool $maskPersonalData): array
	{
		$file = tempnam(sys_get_temp_dir(), 'requestlog') . '.sqlite';
		$dbParams = ['driver' => 'pdo_sqlite', 'path' => $file];
		$get = $_GET;

		try {
			$connection = DriverManager::getConnection($dbParams);
			$connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at, method, url, ip, code, response_time, identity_id, api_key_id)');
			$connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY AUTOINCREMENT, request_log_id, created_at, headers, params, post_data, raw_data_json, raw_data_text, response_json, response_text)');

			$_GET = ['email' => 'jan@example.com'];
			$presenter = new TestPresenter();
			$presenter->injectPrimary(
				new Request(
					new UrlScript('https://example.com/v1/identities/me'),
					method: 'PATCH',
					rawBodyCallback: fn() => '{"phone_number":"+420777123456","note":"jan@example.com"}',
				),
				new Response(),
			);

			RequestLogger::$logResponse = true;
			new RequestLogger($dbParams, new TestSecurityUser(isLoggedIn: true), new SensitiveDataSanitizer(), maskPersonalData: $maskPersonalData)
				->logRequest($presenter, new TextResponse('{"data":{"email":"jan@example.com","bank_account":"2000145399/0800","iban":"CZ6508000000192000145399"}}'));

			self::assertFileDoesNotExist($this->logDir . '/critical.log');

			return array_values($connection->fetchAssociative('SELECT params, raw_data_json, response_json FROM request_log_body'));
		} finally {
			$_GET = $get;
			@unlink($file);
		}
	}

	private static function createLogTables(string $file, int $deadlocks): DeadlockingConnection
	{
		/** @var DeadlockingConnection $connection */
		$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file, 'wrapperClass' => DeadlockingConnection::class, 'deadlocks' => $deadlocks]);
		$connection->executeStatement('CREATE TABLE request_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT)');
		$connection->executeStatement('CREATE TABLE request_log_body (id INTEGER PRIMARY KEY AUTOINCREMENT, request_log_id, headers)');

		return $connection;
	}

	private static function writeLog(DeadlockingConnection $connection): void
	{
		$logger = new RequestLogger([], new TestSecurityUser(isLoggedIn: true), new SensitiveDataSanitizer());
		new ReflectionMethod(RequestLogger::class, 'writeLog')
			->invoke($logger, $connection, ['created_at' => '2026-11-04 17:49:23'], ['headers' => null]);
	}

	private static function extraLogData(): array
	{
		return new ReflectionProperty(RequestLogger::class, 'extraLogData')->getValue();
	}

	private static function resetRequestLogger(): void
	{
		new ReflectionProperty(RequestLogger::class, 'extraLogData')->setValue(null, []);
		new ReflectionProperty(RequestLogger::class, 'authenticationFailed')->setValue(null, false);
		RequestLogger::$apiKeyId = null;
		RequestLogger::$logResponse = false;
	}

	private static function createLogger(bool $isLoggedIn): RequestLogger
	{
		return new RequestLogger(
			['driver' => 'pdo_sqlite', 'memory' => true],
			new TestSecurityUser(isLoggedIn: $isLoggedIn),
			new SensitiveDataSanitizer(),
		);
	}
}
