# platform-database-backup Specification

## Purpose
TBD - created by archiving change add-daily-database-backup. Update Purpose after archive.

## Requirements

### Requirement: Daily database-only backups

The application SHALL schedule a database-only backup at 03:00 Asia/Jakarta daily when backups are enabled in production.

#### Scenario: Enabled production schedule

- **WHEN** the production scheduler reaches 03:00 Asia/Jakarta with backups enabled
- **THEN** it runs the database-only backup without overlapping a prior scheduled run

#### Scenario: Disabled or nonproduction schedule

- **WHEN** backups are disabled or the application is outside production
- **THEN** the scheduled backup does not run

### Requirement: Dedicated private backup destination

The backup SHALL contain only the primary database dump and SHALL be written to the independently configured private `r2_backup` disk.

#### Scenario: Successful database backup

- **WHEN** the database dump and upload succeed
- **THEN** a ZIP containing the database dump is available at `<APP_NAME>/YYYY-MM-DD.zip` on `r2_backup`, using the Asia/Jakarta date

#### Scenario: Failed backup

- **WHEN** the dump fails or R2 rejects the upload
- **THEN** the command fails and the failure is recorded in Laravel logs
