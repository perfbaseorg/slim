# Changelog

## Unreleased

### Added

- Buffered sending: `sending.mode` `file` saves finished traces and
  `vendor/bin/perfbase-slim sync` sends them in bulk; `clear` deletes them.
  `sync` stays the default and behaves as before.
- `vendor/bin/perfbase-slim show` prints the newest waiting trace without
  sending it.
- An optional third constructor argument on both middlewares and
  `CliTraceRunner`: the extension to read buffered traces from.
