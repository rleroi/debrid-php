# Changelog

This project follows [Semantic Versioning](https://semver.org/). The version is set in `composer.json` and must match the git tag of the release.

## 2.0.0

A major release: the public `Client` API (`setClient…()`, `getCachedFiles()`, `isFileCached()`, `addMagnet()`,
`getLink()`) is unchanged, but some behaviour and types changed in ways that can break existing code.

### Breaking changes

- **PHP 8.1 or newer is required** (1.x declared `^8.0` but already used 8.1 functions).
- **`DebridFileDto` properties are `readonly`.** Code that modified `path`, `size` or `data` has to build a new DTO.
- **Errors are always a `DebridException`.** `GuzzleException` and `JsonException` no longer escape, so `catch`
  blocks for those never run. The message is now the provider's own message, without prefixes such as
  `API Error (CODE):`; use `getErrorCode()` and the new exception subclasses instead of matching on the text.
- **`Client::setToken('')` throws `InvalidArgumentException`** for every provider (1.x only did for some).
- **Real-Debrid `getCachedFiles()` only returns files that were selected for download**, and only for a torrent
  whose status is `downloaded` (1.x returned the files of a torrent in any status because of a bug).
- **Premiumize `getCachedFiles()` returns `[]` for a torrent that is not cached** instead of throwing.
- **AllDebrid file paths include sub folders** (`Season 1/Episode 1.mkv`). 1.x returned only the file name for
  files in a folder and broke on deeper folders. The torrent's own top-level folder is still left out.
- **Provider clients extend `AbstractClient`**: `getCachedFiles()`, `isFileCached()`, `getLink()` and `setToken()`
  are `final`, and the second constructor argument of `TorBoxClient` and `AllDebridClient` is named `$http`
  (was `$httpClient`), which matters when it is passed as a named argument.
- **AllDebrid sends the API key in the `Authorization` header** instead of the URL.
- `DebridLinkMapper::mapTorrent()` was removed (it referenced classes that never existed).

### Added

- **Debrid-Link** provider: `Client::setClientDebridLink()`.
- **EasyDebrid** provider: `Client::setClientEasyDebrid()`.
- `Client::setClient()` to use a custom strategy, e.g. a provider client with its own Guzzle client.
- Exception subclasses: `AuthenticationException`, `RateLimitException`, `InvalidMagnetException`,
  `TorrentNotFoundException`, `TorrentNotReadyException`, `FileNotFoundException`, plus
  `DebridException::getErrorCode()` (the HTTP status is the exception code).
- A bare info hash, and magnet links with a base32 hash, are accepted wherever a magnet link is.
- Path lookup tolerates a missing or extra root folder when that points to exactly one file.

### Fixed

- **TorBox**: the first `getLink()` for a cached torrent that was just added failed with "file not found", and only
  a second call worked. TorBox needs a moment to attach the files to the account; `getLink()` now waits for that.
- **Real-Debrid**: the link of a file was picked by file id, which is wrong when not every file is selected.
- **Real-Debrid**: only the first 100 torrents of the account were searched.
- **Real-Debrid**: `addMagnet()` selected files before the magnet was converted, which could leave the torrent
  waiting forever; a later `addMagnet()` now completes the selection, and failed torrents are added again.
- **AllDebrid**: `getLink()` and `isFileCached()` compared paths differently.
- API tokens no longer appear in exception messages.
- Real-Debrid and Premiumize requests had no timeout.

### Performance

- A file listing is reused for 60 seconds per client instance: `getCachedFiles()` followed by `getLink()` takes
  3 requests instead of 5 on Real-Debrid and AllDebrid, and 1 instead of 2 on Premiumize.
- AllDebrid `addMagnet()` takes 1 request instead of 2.
- Responses are requested gzip-compressed.

### Upgrading from 1.x

```bash
composer require rleroi/debrid:^2.0
```

1. Make sure the project runs on PHP 8.1+.
2. Replace `catch (GuzzleException | JsonException ...)` around library calls with `catch (DebridException ...)`.
3. Replace checks on exception messages with the exception subclasses or `getErrorCode()`.
4. If you stored AllDebrid file paths from 1.x, they still resolve as long as the file name is unique in the torrent.
