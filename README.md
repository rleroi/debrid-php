# Debrid Library

A PHP library with one API for several debrid services (Real-Debrid, AllDebrid, Premiumize, TorBox, Debrid-Link, EasyDebrid): list the files of a torrent and get a download/stream link for one of them.

## Installation

```bash
composer require rleroi/debrid
```

Requires PHP 8.1+.

## Quick Start

```php
use RLeroi\Debrid\Client;
use RLeroi\Debrid\Exceptions\DebridException;

$client = (new Client())->setClientPremiumize('your-token');
$magnet = 'magnet:?xt=urn:btih:34FF1FAE9661D72152FB1FC31E27C15297072654&dn=example+torrent';

try {
    // 1. Files that can be downloaded right now (empty when the torrent is not cached / not ready)
    $files = $client->getCachedFiles($magnet);

    if ($files === []) {
        // 2. Not available yet: add it to the account and try again later
        $client->addMagnet($magnet);

        return null;
    }

    // 3. Download/stream link for one file
    return $client->getLink($magnet, $files[0]->path);
} catch (DebridException $exception) {
    // every provider error ends up here
}
```

A bare 40 character info hash is accepted wherever a magnet link is.

## Supported Services

```php
$client->setClientRealDebrid('token');
$client->setClientAllDebrid('token');
$client->setClientPremiumize('token');
$client->setClientTorBox('token');
$client->setClientDebridLink('token');
$client->setClientEasyDebrid('token');
```

The services do not all work the same way:

| Service     | `getCachedFiles()` without adding the torrent | `addMagnet()` |
|-------------|-----------------------------------------------|---------------|
| Premiumize  | Yes, checks Premiumize's cache                | Starts a transfer |
| TorBox      | Yes, checks TorBox's cache                    | Adds the torrent (`getLink()` adds a cached torrent by itself) |
| EasyDebrid  | Yes, checks EasyDebrid's cache                | Only confirms the torrent is cached; EasyDebrid cannot download new torrents |
| Real-Debrid | No. Empty until the torrent is added and downloaded | Adds the torrent and selects all files |
| AllDebrid   | No. Empty until the magnet is added and ready | Uploads the magnet |
| Debrid-Link | No. Empty until the torrent is added and downloaded | Adds the torrent to the seedbox |

For the last three, call `addMagnet()` first; a cached torrent is ready (almost) immediately.

> Debrid-Link and EasyDebrid are built from the API behaviour of well-tested open source clients, but have not been verified against a live account yet. Please open an issue if something is off.

## API

| Method | Returns |
|--------|---------|
| `getCachedFiles(string $magnet)` | `DebridFileDto[]` of files that are available now |
| `isFileCached(string $magnet, string $path)` | `bool` |
| `getLink(string $magnet, string $path)` | Download/stream URL |
| `addMagnet(string $magnet)` | The provider's torrent id |

`DebridFileDto` has `path`, `size` (bytes), `data` (the provider's raw file data) and the helpers `getFilename()`, `getExtension()` and `getFormattedSize()`.

Paths are relative to the torrent. A path is matched exactly first (ignoring a leading slash and repeated spaces); otherwise a single file that only differs by leading folders is accepted, so a path from one provider keeps working on another that includes or omits the torrent's root folder.

## Errors

Every failure is a `RLeroi\Debrid\Exceptions\DebridException`. Catch a subclass to react to a specific problem:

| Exception | Meaning |
|-----------|---------|
| `AuthenticationException` | Token missing, invalid, expired or not allowed to use the service |
| `RateLimitException` | Too many requests |
| `InvalidMagnetException` | Magnet link is malformed or was rejected |
| `TorrentNotFoundException` | Torrent is not in the account: call `addMagnet()` first |
| `TorrentNotReadyException` | Torrent is not cached or still downloading |
| `FileNotFoundException` | The path does not exist in the torrent |

`getCode()` is the HTTP status of the failed call and `getErrorCode()` the provider's own error code (e.g. `BAD_TOKEN`), when there is one.

## Custom HTTP client

Each provider client accepts any Guzzle `ClientInterface`, for example to set a proxy or other timeouts:

```php
use GuzzleHttp\Client as HttpClient;
use RLeroi\Debrid\Client;
use RLeroi\Debrid\Clients\TorBoxClient;

$client = (new Client())->setClient(
    new TorBoxClient('token', new HttpClient(['timeout' => 10, 'proxy' => 'http://proxy:8080'])),
);
```

## Good to know

- A file listing is reused for up to 60 seconds by the same client instance, so `getCachedFiles()` followed by `getLink()` does not look everything up twice. Empty results are never reused.
- `getLink()` on TorBox waits a few seconds (at most about five) when a cached torrent was only just added, because TorBox needs a moment before the files are available in the account.

## Development

```bash
composer test   # PHPUnit
composer stan   # PHPStan (level max)
```
