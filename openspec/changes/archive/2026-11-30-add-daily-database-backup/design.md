## Context

Production uses a dedicated Laravel scheduler service and a PHP 8.3 image with ZIP and a MySQL-compatible dump client. Sail uses a MySQL 8 client. R2 upload storage is configured separately.

## Goals / Non-Goals

Provide a nightly dump to private R2 with visible failures. Restore tooling, Filament UI and automatic deletion are outside scope.

## Decisions

- Use Spatie Backup 9.3.x for Laravel 11. Configure the primary database as the only source and `r2_backup` as the only destination. Use a single transaction and skip tablespace metadata for MySQL.
- Use separate R2 credentials and a production opt-in flag. Validate the destination configuration during deployment when enabled.
- Run `backup:database` in the existing production scheduler at 03:00 Asia/Jakarta with an overlap lock and background execution. The command passes the current Jakarta date as the ZIP filename to Spatie and preserves its exit code. A repeat for the same date writes to the same key. Report command failures through Laravel logging and disable package email notifications.

## Risks / Trade-offs

- A deploy can enable the schedule only after the private bucket and its credentials are available.
- Database and R2 failures must fail the command. Validate the production dump client separately from Sail.
- Backup objects accumulate until an operator sets a retention policy separately.
