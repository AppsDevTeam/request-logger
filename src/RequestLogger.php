<?php

declare(strict_types=1);

namespace ADT\RequestLogger;

use ADT\LogSanitizer\SensitiveDataSanitizer;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\RetryableException;
use Nette\Application\BadRequestException;
use Nette\Application\Response;
use Nette\Application\Responses\FileResponse;
use Nette\Application\UI\Presenter;
use Nette\Http\IResponse;
use Nette\Utils\Json;
use Nette\Utils\JsonException;
use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;

final class RequestLogger
{
	/**
	 * The deepest nesting MySQL accepts in a `json` column; a deeper document is rejected
	 * with error 3157 (The JSON document exceeds the maximum depth). PHP parses up to
	 * 512 levels, so a body between these two limits passes through the application and
	 * only breaks here.
	 */
	private const int MAX_JSON_COLUMN_DEPTH = 100;

	/** How many times the log is written before a deadlock or a lock wait timeout is given up on. */
	private const int WRITE_ATTEMPTS = 3;

	/** The `identifier` of a failed authentication the project did not label itself. */
	public const string AUTHENTICATION_FAILED = 'authentication_failed';

	/**
	 * Request headers whose value is not stored: a header is sensitive when its lowercased name
	 * CONTAINS any of these (`x-auth`, `x-auth-token`, `x-signature`, `x-api-key`...). Projects
	 * authenticate with headers of their own names, and the sanitizer only drops a fixed few -
	 * a failed attempt with an expired key of a legitimate user used to store the key in full.
	 */
	public const array DEFAULT_SENSITIVE_HEADERS = ['auth', 'token', 'signature', 'key', 'secret', 'password'];

	/**
	 * Query parameters whose value is not stored: a parameter is sensitive when a WORD of its
	 * name (snake_case, camelCase, kebab-case) or the whole name without separators equals any
	 * of these - `?key=`, `?api_key=`, `?apiKey=`, `?access_token=`, but not `?keyword=`
	 * or `?author=`. Query names are arbitrary words, so a substring match would mask search terms.
	 */
	public const array DEFAULT_SENSITIVE_QUERY_PARAMETERS = ['key', 'apikey', 'token', 'signature', 'sig', 'secret', 'password', 'auth', 'hmac'];

	public static bool $logResponse = false;
	public static ?int $apiKeyId = null;

	/** @var array<string, mixed> Custom project columns for the `request_log` table */
	private static array $extraLogData = [];

	private static bool $authenticationFailed = false;

	/**
	 * @param bool $logFailedAuthentication log also anonymous requests that failed to authenticate
	 *        - marked by authenticationFailed() or answered with 401 - without their payload
	 * @param bool $maskPersonalData shorten e-mails, phone numbers, IBANs and account numbers
	 *        in the request log (see adt/log-sanitizer), without switching the shared sanitizer
	 *        for its other users
	 * @param list<string> $sensitiveHeaders see DEFAULT_SENSITIVE_HEADERS; replaces the defaults
	 * @param list<string> $sensitiveQueryParameters see DEFAULT_SENSITIVE_QUERY_PARAMETERS; replaces the defaults
	 */
	public function __construct(
		private readonly array $dbParams,
		private readonly SecurityUser $securityUser,
		private readonly SensitiveDataSanitizer $sanitizer,
		private readonly bool $logFailedAuthentication = false,
		private readonly bool $maskPersonalData = false,
		private array $sensitiveHeaders = self::DEFAULT_SENSITIVE_HEADERS,
		private array $sensitiveQueryParameters = self::DEFAULT_SENSITIVE_QUERY_PARAMETERS,
	) {
	}

	/** Adds request headers (name fragments) whose value is not stored, to the defaults. */
	public function addSensitiveHeaders(string ...$headers): static
	{
		array_push($this->sensitiveHeaders, ...$headers);

		return $this;
	}

	/** Adds query parameter names whose value is not stored, to the defaults. */
	public function addSensitiveQueryParameters(string ...$parameters): static
	{
		array_push($this->sensitiveQueryParameters, ...$parameters);

		return $this;
	}

	/**
	 * Adds a custom column to the request log (the `request_log` table).
	 *
	 * Call it at any point while the request is being processed (typically in a presenter), e.g.:
	 *   RequestLogger::addValue('device_id', $deviceId);
	 *
	 * System columns (created_at, method, url, ip, code, response_time,
	 * identity_id, api_key_id) cannot be overridden – this is for ADDING columns only.
	 */
	public static function addValue(string $column, mixed $value): void
	{
		self::$extraLogData[$column] = $value;
	}

	/**
	 * Marks the request as a failed authentication attempt (invalid API key, wrong credentials),
	 * so that it is logged even without a logged-in user or a valid API key - when the logger
	 * runs with `logFailedAuthentication`. The identifier goes into the `identifier` column, e.g.:
	 *   RequestLogger::authenticationFailed('invalid_api_key');
	 */
	public static function authenticationFailed(string $identifier = self::AUTHENTICATION_FAILED): void
	{
		self::$authenticationFailed = true;
		self::addValue('identifier', $identifier);
	}

	public function logRequest(Presenter $presenter, Response $response): void
	{
		$authenticated = self::$apiKeyId || $this->securityUser->isLoggedIn();
		$failedAuthentication = !$authenticated
			&& $this->logFailedAuthentication
			&& (self::$authenticationFailed || self::isUnauthorized($presenter));

		if (!$authenticated && !$failedAuthentication) {
			return;
		}

		try {
			$this->doLogRequest($presenter, $response, $failedAuthentication);
		} catch (Throwable $e) {
			Debugger::log('RequestLogger failed: ' . $e->getMessage(), ILogger::CRITICAL);
		}
	}

	/**
	 * @throws JsonException
	 * @throws Exception
	 * @throws \Exception
	 */
	private function doLogRequest(Presenter $presenter, Response $response, bool $failedAuthentication): void
	{
		// a copy made only now takes over all secrets registered via hideValue() during the request
		$sanitizer = $this->maskPersonalData ? $this->sanitizer->withPersonalDataMasking() : $this->sanitizer;

		// Anyone can send a failed attempt, as many as they like and as large as the server
		// accepts - storing its payload would let an anonymous client fill the database. Headers
		// and query string are bounded by the web server, and the credential is not in them:
		// see DEFAULT_SENSITIVE_HEADERS and DEFAULT_SENSITIVE_QUERY_PARAMETERS.
		$logPayload = !$failedAuthentication;
		$extraLogData = $failedAuthentication
			? self::$extraLogData + ['identifier' => self::AUTHENTICATION_FAILED]
			: self::$extraLogData;

		// Depth is checked together with validity: whatever does not fit into a `json` column
		// is stored as text. Such a request used to break the whole insert into
		// `request_log_body`, losing both the body and the response - sending one was enough
		// to stay out of the log. Text is harder to query, but it is still the full content.
		//
		// A form body (sign-in, password change) is not stored raw: PHP has already parsed it into
		// $_POST, which is stored sanitized in `post_data`. The sanitizer masks values by their keys,
		// and a urlencoded string has none for it - `password=...` used to end up readable here.
		if (!$logPayload || self::isFormBody($presenter->getHttpRequest()->getHeader('Content-Type'))) {
			$raw_data_text = null;
			$raw_data_json = null;
		} elseif (json_validate($presenter->getHttpRequest()->getRawBody(), self::MAX_JSON_COLUMN_DEPTH)) {
			$raw_data_text = null;
			$raw_data_json = Json::decode($presenter->getHttpRequest()->getRawBody(), forceArrays: true);
		} else {
			$raw_data_json = null;
			$raw_data_text = $presenter->getHttpRequest()->getRawBody();
		}

		if (self::$logResponse && $logPayload) {
			if (!$response instanceof FileResponse) {
				ob_start();
				$response->send($presenter->getHttpRequest(), $presenter->getHttpResponse());
				$response = ob_get_clean();
				if (json_validate($response, self::MAX_JSON_COLUMN_DEPTH)) {
					$response_text = null;
					$response_json = Json::decode($response, forceArrays: true);
				} else {
					$response_text = $response;
					$response_json = null;
				}
			} else {
				$response_text = null;
				$response_json = null;
			}
		} else {
			$response_text = null;
			$response_json = null;
		}

		// sanitizeHeaders() drops access-bearing headers entirely (authorization,
		// x-api-key, cookie...) and sanitizes the rest as values
		$headers = $sanitizer->sanitizeHeaders($this->maskSensitiveHeaders($presenter->getHttpRequest()->getHeaders()));

		// The response is our own output, so it is masked but does not raise the alert: a card
		// number could only get into it by coming in through some input first, and inputs are
		// checked. Otherwise random digits with a valid Luhn (EANs, coordinates in an SVG) of
		// our own data send a false alarm. Created only now, so it takes over all secrets
		// registered via hideValue() during the request.
		$responseSanitizer = $sanitizer->withoutCardNumberAlert();

		$connection = DriverManager::getConnection($this->dbParams);

		// Thanks to `+`, system columns always take precedence – extra data (see addValue())
		// can only ADD custom columns, never override the default logging.
		// One instant for both parent and body: retention purging compares them with each
		// other (the body has a shorter retention), so they must not differ even by a millisecond
		$createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');

		$this->writeLog(
			$connection,
			[
				// UTC - same as audit_log, for correlation and to stay unambiguous across
				// the DST switch (2:30 happens twice)
				'created_at' => $createdAt,
				'method' => $presenter->getHttpRequest()->getMethod(),
				'url' => $presenter->getHttpRequest()->getUrl()->getBaseUrl() . ltrim($presenter->getHttpRequest()->getUrl()->getPath(), '/'),
				// the IP length is controlled by the client (X-Forwarded-For) - must not break the insert
				'ip' => mb_substr((string) $presenter->getHttpRequest()->getRemoteAddress(), 0, 45),
				'code' => $presenter->getHttpResponse()->getCode(),
				'response_time' => (microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']),
				'identity_id' => $this->securityUser->isLoggedIn() ? $this->securityUser->getId() : null,
				'api_key_id' => self::$apiKeyId,
			] + $extraLogData,
			[
				'created_at' => $createdAt,
				'headers' => $headers ? Json::encode($headers) : null,
				'params' => $_GET ? Json::encode($sanitizer->sanitize($this->maskSensitiveQueryParameters($_GET))) : null,
				'post_data' => $_POST && $logPayload ? Json::encode($sanitizer->sanitize($_POST)) : null,
				'raw_data_json' => $raw_data_json ? Json::encode($sanitizer->sanitize($raw_data_json)) : null,
				'raw_data_text' => $raw_data_text === null ? null : $sanitizer->sanitize($raw_data_text),
				'response_json' => $response_json ? Json::encode($responseSanitizer->sanitize($response_json)) : null,
				'response_text' => $response_text === null ? null : $responseSanitizer->sanitize($response_text),
			],
		);
	}

	/**
	 * Writes the request header and body in ONE TRANSACTION, even though it is two inserts.
	 *
	 * Otherwise there is a moment between writing the header and the body when the parent
	 * is already in the database but the body is not. A log move (e.g. fancyadmin:move-logs)
	 * runs concurrently and at that moment nothing stops it from moving the parent away and
	 * deleting it from the source - the body then fails on the foreign key:
	 *
	 *   Cannot add or update a child row: a foreign key constraint fails
	 *   (`request_log_body`, CONSTRAINT `FK_...` FOREIGN KEY (`request_log_id`))
	 *
	 * and nothing is left of the request, neither the header nor the body. Within
	 * a transaction the parent does not exist for the move until the body is written too.
	 *
	 * A deadlock or a lock wait timeout is retried. The log tables are written concurrently
	 * by every request and emptied by the log move, and MySQL resolves a deadlock by rolling
	 * back the smaller transaction - which is always this one, two rows against a batch.
	 * The whole transaction is repeated: the database has already rolled back both inserts.
	 *
	 * @param array<string, mixed> $requestLog
	 * @param array<string, mixed> $requestLogBody
	 * @throws Exception
	 */
	private function writeLog(Connection $connection, array $requestLog, array $requestLogBody): void
	{
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->writeLogOnce($connection, $requestLog, $requestLogBody);

				return;
			} catch (RetryableException $e) {
				if ($attempt >= self::WRITE_ATTEMPTS) {
					throw $e;
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $requestLog
	 * @param array<string, mixed> $requestLogBody
	 * @throws Exception
	 */
	private function writeLogOnce(Connection $connection, array $requestLog, array $requestLogBody): void
	{
		$connection->beginTransaction();
		try {
			$connection->insert('request_log', $requestLog);
			$connection->insert('request_log_body', ['request_log_id' => $connection->lastInsertId()] + $requestLogBody);
			$connection->commit();
		} catch (Throwable $e) {
			$connection->rollBack();

			throw $e;
		}
	}

	/**
	 * `$this->error('...', 401)` ends the presenter with BadRequestException, so its shutdown never
	 * runs and the request is logged by the error presenter it is forwarded to. That one may answer
	 * with its own code - an API error presenter turns every BadRequestException into 400 - and the
	 * rejected authentication is then only in the exception it got as a parameter.
	 */
	private static function isUnauthorized(Presenter $presenter): bool
	{
		if ($presenter->getHttpResponse()->getCode() === IResponse::S401_Unauthorized) {
			return true;
		}

		$exception = $presenter->getParameter('exception');

		return $exception instanceof BadRequestException && $exception->getHttpCode() === IResponse::S401_Unauthorized;
	}

	/**
	 * @param array<string, mixed> $headers
	 * @return array<string, mixed>
	 */
	private function maskSensitiveHeaders(array $headers): array
	{
		foreach (array_keys($headers) as $name) {
			foreach ($this->sensitiveHeaders as $fragment) {
				if ($fragment !== '' && str_contains(strtolower((string) $name), strtolower($fragment))) {
					$headers[$name] = SensitiveDataSanitizer::MASK;
					break;
				}
			}
		}

		return $headers;
	}

	/**
	 * @param array<array-key, mixed> $query
	 * @return array<array-key, mixed>
	 */
	private function maskSensitiveQueryParameters(array $query): array
	{
		$sensitive = array_map(self::normalizeName(...), $this->sensitiveQueryParameters);

		foreach (array_keys($query) as $name) {
			$words = self::words((string) $name);
			if (array_intersect([...$words, implode('', $words)], $sensitive)) {
				$query[$name] = SensitiveDataSanitizer::MASK;
			}
		}

		return $query;
	}

	/** @return list<string> */
	private static function words(string $name): array
	{
		$spaced = preg_replace('/(?<=[\p{Ll}\p{N}])(?=\p{Lu})/u', ' ', $name) ?? $name;

		return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [];
	}

	private static function normalizeName(string $name): string
	{
		return implode('', self::words($name));
	}

	private static function isFormBody(?string $contentType): bool
	{
		$mediaType = strtolower(trim(explode(';', (string) $contentType)[0]));

		return $mediaType === 'application/x-www-form-urlencoded' || $mediaType === 'multipart/form-data';
	}

}
