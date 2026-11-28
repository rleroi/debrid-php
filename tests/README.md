# Test Suite

No test talks to a real debrid service: the provider clients run against canned API responses.

## Structure

- `Feature/ClientTest.php`: the `Client` facade (choosing a provider, tokens, delegation, validation).
- `Feature/Clients/*ClientTest.php`: one file per provider. Each test queues the API responses with Guzzle's
  `MockHandler` and asserts both the result and the requests that were sent (URL, auth, parameters).
  `ClientTestCase` holds the shared helpers; waits are recorded instead of slept.
- `Unit/Mappers/MappersTest.php`: mapping of each provider's response shapes to `DebridFileDto`.
- `Unit/Support/*`: magnet parsing, path matching and the listing cache.
- `Unit/DebridFileDtoTest.php`: the DTO helpers.

## Running

```bash
composer test                                   # everything
vendor/bin/phpunit --testdox                    # readable output
vendor/bin/phpunit tests/Feature/Clients        # provider clients only
vendor/bin/phpunit --filter TorBoxClientTest    # one class
composer stan                                   # static analysis of src and tests
```

## Adding a provider test

Extend `ClientTestCase`, build the client with `$this->http(...$responses)` and `$this->sleeper()`, then use
`assertRequest()`, `query()` and `form()` to check what was sent.
