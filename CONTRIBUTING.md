# Contributing to maatify/php-verification

`maatify/php-verification` is a reusable PHP library for one-time verification flows, built on a generic actor model. It is in foundation (P0): the public API is not fixed yet. The design baseline is [`docs/design.md`](https://github.com/Maatify-ltd/php-verification/blob/main/docs/design.md) and the staged plan is [`docs/build-plan.md`](https://github.com/Maatify-ltd/php-verification/blob/main/docs/build-plan.md).

Discuss changes to architecture, public contracts, schema guarantees or package boundaries before implementation, and follow the decision process in [AGENTS.md](https://github.com/Maatify-ltd/php-verification/blob/main/AGENTS.md).

## Local verification

Run verification from a complete Git checkout (consumer archives exclude repository governance assets via `.gitattributes`):

```bash
php scripts/verify-php-floor.php
scripts/verify-composer-capability.sh
composer update --no-interaction --prefer-dist --no-progress
composer validate --strict
composer check:static
composer test:unit
composer test:integration
composer verify:consumer
composer verify:examples
composer verify:archive
```

The README ["Development"](README.md#development) section lists each command and its CI mapping. Integration and the Consumer Verification Harness use a disposable MariaDB 11.4 through Docker Compose (`compose.integration.yaml`, started and removed by `scripts/with-integration-db.sh`). The public-API workflow and example execution are added with the contract and engine they verify.

Do not commit `composer.lock`. CI validates both the latest compatible and the lowest supported dependency resolutions.

## Development prerequisites

- `ext-redis` is a development requirement (`require-dev`): the Redis layer's tests exercise the phpredis bridge. It is not a requirement of the package, which carries it only in `suggest`. CI pins `redis-6.3.0`, the version the Package Reference records as tested, and fails if the loaded version differs. Without the extension use `composer install --ignore-platform-req=ext-redis` and expect the Redis integration tests to fail.
- `ext-pdo_mysql` is a runtime requirement: the library runs MariaDB-dialect SQL through an injected PDO, `pdo_mysql` is the PDO driver for the only qualified database, and `maatify/php-persistence` requires it itself. The code does not call the extension by name.
- The dependency floors in `composer.json` are the lowest versions that pass a full `--prefer-lowest` run (PHPStan, Unit and Integration). `maatify/php-persistence` 1.0.0 requires PHP 8.4.27 or later, so it cannot resolve on the 8.4.0 platform used for the lowest run and the floor stays at `^1.1`.

## Composer process timeout

`config.process-timeout` is 900 seconds. The longest script, `composer test:integration`, runs the Integration suite twice against a disposable database and takes about 6.5 minutes locally and under 10 in CI, which is longer than Composer's 300-second default. 900 seconds is about twice the slowest measurement; it must not be raised to hide a hanging command, and a script that needs more than it points to a defect.

## Code style

The style baseline is PER Coding Style 3.0 through PHP-CS-Fixer (`composer format`, `composer format:check`). `FormatterCoverageTest` requires every PHP file of the repository to be inside the formatter except `.agents/helpers/maatify-governance-context.php`, which is pinned by a recorded SHA-256 and must stay byte-for-byte as pinned. PER Coding Style sets a soft limit of 120 characters per line and forbids a hard limit; PHP-CS-Fixer has no rule for it, so the limit is a guideline that the toolchain does not enforce, and long lines are a review matter. The formatter constraint is `^3.88` and `composer.lock` is not committed, so the check runs on the newest compatible 3.x; a PER rule change in a later minor can therefore change what the check reports.

## Distributed archive

`composer verify:archive` builds the tree `git archive` would ship, checks that the consumer files are present and that no development asset (agent files, the Standards pin, the Decision Index, CI workflows, the design and build-plan documents, the experiment evidence) is shipped, installs it with development dependencies and runs the Unit suite inside it. Tests that read an excluded file are excluded too (`.gitattributes`); documentation that stays must link to excluded files by absolute URL.

## CI tooling installation policy

The CI workflow standard (§12) allows a downloaded CI validator when the repository documents an integrity-verifiable installation policy. This repository has exactly one such download, `scripts/lint-workflows.sh` (run as `scripts/lint-workflows.sh .github/workflows`; it is development tooling and is not shipped in the distributed archive):

- it installs **actionlint at one pinned version** (the `version` variable of the script) from the project's GitHub release, never a floating one;
- the archive is checked against a **pinned SHA-256 per platform** (Linux and macOS, amd64 and arm64) before anything is extracted, and the script fails if the checksum differs or the platform has no pinned build;
- it runs in a temporary directory that is removed on exit, so nothing is installed into the repository or the host, and it never edits a workflow.

It downloads on each run on purpose: the validator is small, a cache would add state that the integrity check already makes unnecessary, and the gate stays reproducible on a clean machine. To move to a newer actionlint, change `version` and all four SHA-256 values together from the release's published checksums, and run `scripts/lint-workflows.sh .github/workflows` on Linux and macOS in the same change.

## Approving a new PHP 8.6 patch release

PHP 8.6 has no canonical patch floor in the pinned runtime-security standard, so the runtime guard (`scripts/verify-php-floor.php`) accepts **one exactly reviewed 8.6 patch** (`APPROVED_PHP86_PATCH` in `scripts/lib/PhpSecurityFloorGuard.php`, currently 8.6.1) backed by the evidence file `docs/verification/php-8.6-security.json`. A newer 8.6 patch (for example 8.6.2) fails the CI jobs on PHP 8.6 until it is reviewed; this is deliberate fail-closed behaviour, not a defect. To approve a new patch, in one pull request: refresh the evidence file from the official release, advisory and support sources it lists, update `APPROVED_PHP86_PATCH` and `APPROVED_PHP86_EVIDENCE_SHA256`, and update the matching cases of `tests/Unit/Tooling/PhpSecurityFloorGuardTest.php`. Do not loosen the guard to accept "any 8.6".

## Pull requests

Explain the change, its scope and the verification you ran. Include relevant tests and update affected documentation. Wait for applicable checks and review before requesting integration.

Send vulnerabilities through the private route in [SECURITY.md](SECURITY.md). Follow the [Code of Conduct](CODE_OF_CONDUCT.md).
