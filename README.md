# Inventory reconciliation: PHP demonstration

A newly created AI-assisted portfolio demonstration for review. All SKUs and event data are synthetic; no customer, employer or production code/data is used. This is not a deployed service or a claim of Ben's personal authorship.

## Run

Requires PHP 8.4+ with PDO SQLite. From this directory:

```shell
php import.php demo.sqlite fixtures/feed.json
php import.php demo.sqlite fixtures/feed.json
php test.php
```

On Windows, if PDO SQLite is not enabled in php.ini, use `php -d extension_dir=C:\php84\ext -d extension=pdo_sqlite` instead of `php` (adjust the extension directory to your installation).

Expected initial result: {"applied":3,"duplicate":0,"stale":1}. Replay: {"applied":0,"duplicate":4,"stale":0}. Delete demo.sqlite afterwards if desired.

Optional quality checks with PHPStan 2.x and Pint installed:

```shell
phpstan analyse --configuration=phpstan.neon
pint --test Importer.php import.php test.php
```

## Design

Inventory events contain absolute quantities, a stable event identifier and a positive per-SKU revision. Rather than applying deltas twice, a transaction records event receipts and updates quantities using prepared SQL. Duplicate identifiers with identical canonical content are harmless; identifier collisions or inconsistent same-revision quantities reject and roll back the whole batch. Older revisions are recorded but do not replace newer inventory. JSON and field validation occur before database updates. The importer returns a small summary suitable for a scheduled worker.

SQLite is selected for a runnable, dependency-free sample. The upsert is SQLite-specific; a production MariaDB adapter would use its corresponding conditional upsert and transactional locking, with production-database integration and concurrency tests. SQLite may report lock contention; retrying an aborted batch is safe. This demonstration does not implement marketplace HTTP/authentication, multi-source revision ordering, retries/backoff, receipt retention, operational monitoring or production migration management. The CLI accepts trusted local file paths and is not a public web endpoint. It limits event count but a production transport should also bound payload bytes.
