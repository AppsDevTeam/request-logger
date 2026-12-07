# ADT Request Logger

Logs HTTP requests (and optionally responses) of a Nette application into the
`request_log` and `request_log_body` tables.

```
composer require adt/request-logger
```

## Why

When investigating an incident or a customer complaint, you need to know exactly
what the client sent and what it got back — including headers and body. The logger
stores this in two tables with different retention: the request header (method,
URL, status code, IP, response time) is kept for a long time, while the bulky body
(headers, parameters, payload, response) is purged sooner.

- Sensitive data (passwords, tokens, card numbers) is stripped by
  [adt/log-sanitizer](https://github.com/AppsDevTeam/log-sanitizer) before anything is written;
  personal data (e-mail, phone, IBAN, account number) is shortened on request.
  The response is our own output, so it is masked without the card number alert
  (`withoutCardNumberAlert()`) - the alert is meant for data that someone else sent.
- The header and the body are written in **a single transaction** — a concurrent
  log move/purge never catches an orphaned header without its body. A deadlock or a lock
  wait timeout (MySQL rolls back the logger's transaction, as the smaller one) is retried
  up to three times.
- Timestamps are always UTC with microseconds (`DATETIME(6)` in both tables), for correlation with the audit log
  and to stay unambiguous across the DST switch.
- Writes go through **a dedicated database connection** (outside the Doctrine
  EntityManager), so rolling back the application's transaction does not discard the log.
- A logging failure never breaks the request — it is logged via Tracy and the
  request carries on.

## Usage

Register the service (it opens its own connection, so it takes connection
parameters, not a `Connection`):

```neon
services:
	- ADT\RequestLogger\RequestLogger(%database%)
```

Your project's security user implements the minimal
`ADT\RequestLogger\SecurityUser` interface (`isLoggedIn()`, `getId()`).

In your base presenter:

```php
protected function shutdown(Nette\Application\Response $response): void
{
	$this->requestLogger->logRequest($this, $response);
}
```

Only requests of a logged-in user, or requests carrying an API key
(`RequestLogger::$apiKeyId`), are logged. Anonymous traffic is not - except failed
authentication attempts, when switched on (see below).

### Optional switches

```php
// log the response body as well (mind the volume)
RequestLogger::$logResponse = true;

// the request came with an API key - log it even without a logged-in user
RequestLogger::$apiKeyId = $apiKey->getId();
```

### Failed authentication

An invalid API key or wrong credentials end the request before the project knows who is
calling, so such a request is anonymous and not logged - attempts to guess a key or a password
leave no trace. Switch it on:

```neon
services:
	- ADT\RequestLogger\RequestLogger(%database%, logFailedAuthentication: true)
```

and mark the request where authentication fails:

```php
if (!$apiKey || !$this->isValid($apiKey)) {
	RequestLogger::authenticationFailed('invalid_api_key');
	$this->sendError('Incorrect X-API-Key.');
}
```

An anonymous request answered with `401` (e.g. failed Basic auth) is logged even without the
mark - also when the presenter rejects it with `$this->error('...', 401)` and the error presenter
answers with a code of its own (an API error presenter turning every `BadRequestException` into
`400`): the 401 is then read from the exception the error presenter was forwarded with. The
request is logged in the error presenter's shutdown, so the error presenter has to be a
`UI\Presenter` with the logger hooked in like the others. The identifier goes into the
`identifier` column (`authentication_failed` when the project did not set any), so attempts can
be counted by IP and time.

What is stored for such a request:

- the header (time, method, URL, status code, IP, identifier) and in the body only the request
  headers and the query string
- **not** the payload, post data or response - anyone can send any number of attempts, of any
  size, and storing them would let an anonymous client fill the database
- **never the credential** - the sanitizer drops `Authorization`, `X-Api-Key` and `Cookie`
  entirely and the logger masks the value of every sensitive header and query parameter (see
  below). To record which key or account was tried, store a non-secret identifier in a column
  of your own (`RequestLogger::addValue('api_key_name', $name)`) - not the secret, and not its
  plain hash either: a hash of a short secret or a password can be brute-forced.

Off by default: it is the project's decision whether the volume of anonymous attempts belongs
in its log (rate limiting is not the logger's job).

### Sensitive headers and query parameters

Projects authenticate with headers and parameters of their own names (`X-Auth`, `X-Signature`,
`?key=`), which the sanitizer does not know. The logger stores them as `***` - for every logged
request, not only the failed ones:

- a **header** whose lowercased name contains any of `DEFAULT_SENSITIVE_HEADERS` (`auth`, `token`,
  `signature`, `key`, `secret`, `password`)
- a **query parameter** with a word of its name, or the whole name without separators, equal to any
  of `DEFAULT_SENSITIVE_QUERY_PARAMETERS` (`key`, `apikey`, `token`, `signature`, `sig`, `secret`,
  `password`, `auth`, `hmac`) - so `api_key`, `apiKey` and `access_token` too, but not `keyword`
  or `author`

Add your own, or replace the defaults:

```neon
services:
	requestLogger:
		factory: ADT\RequestLogger\RequestLogger(%database%)
		setup:
			- addSensitiveHeaders('x-device-pin')
			- addSensitiveQueryParameters('pin')

	# or the whole lists
	- ADT\RequestLogger\RequestLogger(%database%, sensitiveHeaders: ['auth', 'x-device-pin'], sensitiveQueryParameters: ['key'])
```

### Personal data

The sanitizer masks secrets (passwords, tokens, card numbers) by default, but e-mails, phone
numbers, IBANs and account numbers stay readable - in the query string, the payload and the
response - for the whole retention. Switch on their shortening for the request log:

```neon
services:
	- ADT\RequestLogger\RequestLogger(%database%, maskPersonalData: true)
```

The values are shortened, not dropped, so the log stays usable for diagnostics:
`***@example.com`, `+*********456`, `CZ** **** **** **** **** 5399`, `******5399/0800`.
They are found by key (`email`, `phone_number`, `iban`, `bank_account`...) and by content
(e-mail, IBAN with a valid checksum, phone with an international prefix) - see
[adt/log-sanitizer](https://github.com/AppsDevTeam/log-sanitizer) for the details and for adding
keys of your own (`addPersonalDataKeys()` on the sanitizer service).

The option applies to the request log only; other users of the shared sanitizer service are not
affected. Requests can no longer be looked up by a full e-mail or phone number in the body -
look them up by `identity_id`, or by the domain or the last digits.

### Labelling a request

Two optional columns the trait already provides; fill them at any point while the
request is being processed:

```php
// the id of the operation the request carried - the same value as audit_log.correlation_id,
// so an audit event leads to the request including its payload in a single query
RequestLogger::addValue('correlation_id', $transactionId);

// what happened to the request - a category from a closed set of project constants,
// so requests can be looked up by outcome, not only by URL and status code
RequestLogger::addValue('identifier', 'duplicate_order');
```

The two are complementary: `correlation_id` points at one record elsewhere,
`identifier` sorts requests into buckets.

### Custom columns

A project can add columns of its own to `request_log` the same way:

```php
RequestLogger::addValue('device_id', $deviceId);
```

System columns (`created_at`, `method`, `url`, `ip`, `code`, `response_time`,
`identity_id`, `api_key_id`) cannot be overridden.

## Purging old records

`request-logger:purge` deletes records older than their retention. The body
(`request_log_body`) has its own, shorter retention - it is the bulky and the sensitive part;
the header (`request_log`) is kept longer and takes the rest of its body with it.

Register the command with the same connection parameters as the logger (Symfony Console
via e.g. contributte/console picks it up) and run it from cron, e.g. once a day:

```neon
services:
	- ADT\RequestLogger\Console\PurgeCommand(%database%, retention: '6 months', bodyRetention: '1 month')
```

```
bin/console request-logger:purge             # delete
bin/console request-logger:purge --dry-run   # only count what would be deleted
bin/console request-logger:purge --batch-size=5000
```

It deletes over DBAL in batches with a short pause, so one big `DELETE` does not hold locks
for long. The body retention must not be longer than the header retention.

Do not use it in projects that move the logs to separate storage with
[adt/log-mover](https://github.com/AppsDevTeam/log-mover) - there the target storage holds
the retention, and deleting in the source by age could lose records that have not been moved
yet.

## Erasing an identity's log

When an account is deleted, its request log has to go too - the bodies carry the payloads and
responses with personal data, the headers the identity, IP and URLs. `RequestLogEraser` deletes
everything the logger linked to the identity (`request_log.identity_id`), in batches of 1000
requests, each in its own transaction, with a short pause in between:

```neon
services:
	- ADT\RequestLogger\RequestLogEraser(%database%)
```

```php
// in the account deletion, after the identity is anonymized
$this->requestLogEraser->deleteByIdentity($identity->getId());

// or keep the headers (time, method, URL, code, IP) for security investigation
// and delete only the bodies; the headers then go with the regular retention
$this->requestLogEraser->deleteBodiesByIdentity($identity->getId());
```

Which of the two is a decision for the project (what its privacy policy promises and whether
it keeps security logs under legitimate interest). The same from the command line, for an
erasure request handled by hand:

```neon
services:
	- ADT\RequestLogger\Console\DeleteIdentityCommand
```

```
bin/console request-logger:delete-identity 15 --dry-run      # only count
bin/console request-logger:delete-identity 15                # requests and their bodies
bin/console request-logger:delete-identity 15 --bodies-only  # bodies only
```

What it does not reach:

- **requests made before the login** (sign-in, sign-up, contact checks) - they carry no
  `identity_id`. They go with the retention; personal data in them is best not stored at all
  (personal data masking in adt/log-sanitizer).
- **the request that deletes the account** - it is logged at its end, after the erasure (with
  the identity, if the user is still logged in by then). It is the record that the erasure
  happened.
- **logs moved elsewhere** with [adt/log-mover](https://github.com/AppsDevTeam/log-mover) - the
  target storage has to be erased separately.

## Entities

The package provides interfaces and traits; the entities themselves are declared
by the project:

```php
#[ORM\Entity]
class RequestLog implements \ADT\RequestLogger\Entities\RequestLog
{
	use Identifier;
	use \ADT\RequestLogger\Entities\RequestLogTrait;
}

#[ORM\Entity]
class RequestLogBody implements \ADT\RequestLogger\Entities\RequestLogBody
{
	use Identifier;
	use \ADT\RequestLogger\Entities\RequestLogBodyTrait;
}
```

### Indexes

The traits declare their indexes: `RequestLogTrait` on `createdAt`, `identityId`, `apiKeyId`,
`ip`, `correlationId` and `identifier`, `RequestLogBodyTrait` on `createdAt` (without it,
retention purging scans the whole table). Indexes on project-specific columns belong to the
entity.

Doctrine itself reads `#[Index]` only from the entity class and ignores it on traits. The
indexes are added by `TraitIndexListener` from `adt/doctrine-components`, which the project
registers via its extension:

```neon
extensions:
	doctrineComponents: ADT\DoctrineComponents\DI\DoctrineComponentsExtension
```

`adt/fancyadmin` registers the listener itself when the extension is missing. Without the
listener, the entity has to declare the indexes itself, otherwise the next schema diff drops
them.

## Upgrading

### to the version with `maskPersonalData`

Requires `adt/log-sanitizer` `^1.4` (personal data masking). Nothing changes until the option is
switched on.

## Tests

```
composer test
```
