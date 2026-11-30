## Why

Issue [#17](https://github.com/vanrezky/toko-online-filament-5/issues/17) requests a nightly database copy that operators can retrieve from private Cloudflare R2 storage.

## What Changes

- Run a database-only Spatie backup daily at 03:00 WIB when production scheduling is enabled.
- Store archives on the dedicated `r2_backup` disk at `<APP_NAME>/YYYY-MM-DD.zip` with separate credentials and report failed runs.

## Capabilities

### New Capabilities

- `platform-database-backup` provides scheduled MySQL backups to private R2 storage.

### Modified Capabilities

None.

## Impact

Laravel scheduler, Composer dependencies, filesystem configuration and production deployment environment. Restore tools, retention and admin UI are outside this change.
