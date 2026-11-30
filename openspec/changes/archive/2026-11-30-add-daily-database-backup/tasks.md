## 1. Backup integration

- [x] 1.1 Install compatible Spatie Backup through Sail and configure the database-only archive and private R2 destination.
- [x] 1.2 Add the production schedule and deployment configuration for opt-in activation.

## 2. Verification

- [x] 2.1 Verify schedule eligibility, archive contents, and failure handling with Sail tests.
- [x] 2.2 Verify the production image and dump client.
- [x] 2.3 Verify upload and access denial against a dedicated R2 test bucket.
- [x] 2.4 Verify the Jakarta date filename through the scheduled command and on R2.
