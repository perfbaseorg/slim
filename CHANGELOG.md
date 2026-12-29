# Changelog

## 1.4.0 (2026-12-29)

### Changed

- Requires `perfbase/php-sdk` 1.11. Its default flags no longer record the list
  of running programs, and the description of the server has its own flag,
  `TrackHost`, which is on.

### Fixed

- Traces no longer hold an exception of this package's own when it runs before
  Slim's routing.

### Added

- Buffered sending: `sending.mode` `file` saves finished traces and
  `vendor/bin/perfbase-slim sync` sends them in bulk; `clear` deletes them.
  `sync` stays the default and behaves as before.
- `vendor/bin/perfbase-slim show` prints the newest waiting trace without
  sending it.
- An optional third constructor argument on both middlewares and
  `CliTraceRunner`: the extension to read buffered traces from.
