# Contributing to maatify/php-verification

`maatify/php-verification` is a reusable PHP library for one-time verification flows, built on a generic actor model. This version is a release candidate, which carries no Stable compatibility commitment. That is not permission to break the public contract: before you change it, classify the effect on consumers under the [Public Contract Evolution Standard](https://github.com/Maatify-ltd/php-verification/blob/main/docs/php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md). The contract is [`VERIFICATION_PACKAGE_REFERENCE.md`](VERIFICATION_PACKAGE_REFERENCE.md), and the reasons behind it are in [`docs/design.md`](https://github.com/Maatify-ltd/php-verification/blob/main/docs/design.md).

## Ways to contribute

- Report a defect or a documentation mismatch with the exact version, PHP and MariaDB versions and a minimal reproduction; a behavioral defect is proven by a failing test first.
- Propose a change to behavior, the public contract, the schema or a boundary in an issue before writing code.
- Send documentation, test and tooling improvements as a pull request (see below).

## What belongs to this package

It issues and verifies one-time codes, enforces attempts, cooldowns and the guess budget, and owns the persisted verification state. It does not deliver codes, decide whether an account exists, depend on any Host code, configuration or data, or ship a framework integration, an HTTP layer or a migration runner. Host-specific seeds, wiring and migrations belong to the consuming Host.

Discuss changes to architecture, public contracts, schema guarantees or package boundaries before implementation, and follow the decision process in [AGENTS.md](https://github.com/Maatify-ltd/php-verification/blob/main/AGENTS.md).

## Local verification

Run verification from a complete Git checkout (consumer archives exclude repository governance assets via `.gitattributes`):

```bash
php scripts/verify-php-interpreter.php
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

The README ["Development and Testing"](README.md#development-and-testing) section lists each command and its CI mapping. `composer test:integration`, `composer verify:consumer` and `composer verify:examples` need Docker with the Compose plugin and `openssl`, and start a disposable MariaDB 11.4 **and Redis 7.4** through `compose.integration.yaml` (started and removed by `scripts/with-integration-db.sh`); the Redis layer's tests therefore also need `ext-redis`. CI additionally runs `composer audit`, `composer check-platform-reqs`, the lowest-dependency resolution (`composer update --prefer-lowest --prefer-stable`), `composer analyse`, the workflow lint and the PHP 8.4, 8.5 and 8.6 matrix; run `composer check:static` plus the commands above before opening a pull request, and the lowest resolution when you touch a type or a `@throws`.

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

## Release verification

Two commands check a release. They need Git and Composer, run from a Git checkout (the distributed archive leaves them out), and publish nothing.

**Before the publication**, on the commit of `main` that is to receive the tag:

```bash
php scripts/release/verify-release-artifact.php --target=1.0.0-rc.1 --sha=<full commit SHA> --evidence=<new file outside the repository>
```

The target is an exact version, `X.Y.Z` or `X.Y.Z-rc.N`. The checkout must be at that commit without local changes, because the verifier is part of what is verified. The command builds the `git archive` and the `composer archive` of the commit in a clean clone and checks that:

- both archives have the required files and every file of `src/`, `schema/` and `examples/`, ship the same files with the bytes of the commit, and ship no development asset, private key or machine-specific file;
- `composer.json` names this package and sets no `version`;
- `CHANGELOG.md` has the section of the target once, without a date, as the first release section (below `## [Unreleased]` if that is present);
- the documents have these lines, each on a line of its own and exactly once (for a version without `-rc.N`, `Stable` takes the place of `Release Candidate`):

| File | Line |
|---|---|
| `README.md` | ``This release artifact targets Release Candidate `1.0.0-rc.1`.`` |
| `README.md` | `The install command resolves only after this exact version is published.` |
| `README.md` | `composer require maatify/php-verification:1.0.0-rc.1` |
| `SECURITY.md` | ``This security policy accompanies the Release Candidate target `1.0.0-rc.1`.`` |

A pass is the mechanical part only. The Lead still reads the documents, decides the obligations that the output leaves to them, and records the acceptance with the SHA-256 of the evidence file. Keep that file: the second command needs it. The Release artifact workflow, started by hand on `main` with the target, runs the same command and keeps its evidence for 90 days.

**After the publication**, from a checkout of the tag:

```bash
php scripts/release/verify-published-artifact.php --target=1.0.0-rc.1 --sha=<qualified SHA> --channel=https://repo.packagist.org \
    --evidence=<kept evidence file> --evidence-sha256=<hash in the acceptance record> --report=<new file outside the repository>
```

The approved channel is Packagist. The command installs the exact version from it into a new project with an empty Composer home and cache, and requires a `dist` installation of the qualified commit whose files are exactly the files of the evidence. The report says `PASS`, or `NOT PASS` with a cause: `channel` (it serves something else; correct it and run the command again), `content` (the published files themselves are defective; that takes a new version) or `undetermined` (the check could not tell, for example because the network failed). A published version is never moved or replaced. The command has no default channel, so the call always names it.

## CI tooling installation policy

The CI workflow standard (§12) allows a downloaded CI tool when the repository documents an integrity-verifiable installation policy. This repository has two such downloads. Both are development tooling and neither is shipped in the distributed archive.

**Composer**, through `scripts/install-composer.sh [target]` (CI runs it in every PHP job):

- it installs **one pinned Composer release** (`COMPOSER_VERSION` in the script) from getcomposer.org, never a floating one;
- the file is checked against a **pinned SHA-256** (`COMPOSER_SHA256`) before it is made executable, and the script fails if the checksum differs or no checksum tool is available;
- the default target is `/usr/local/bin/composer`, so on your own machine pass a path you own, or keep the Composer you have.

`composer verify:composer-capability` then checks that the Composer in use is 2.10.0 or newer, whoever installed it: the dependency-policy gate needs the policy model of that release, and an older Composer would ignore the policy silently. To move to a newer Composer, change `COMPOSER_VERSION` and `COMPOSER_SHA256` together from the release's published checksum.

**actionlint**, through `scripts/lint-workflows.sh` (run as `scripts/lint-workflows.sh .github/workflows`):

- it installs **actionlint at one pinned version** (the `version` variable of the script) from the project's GitHub release, never a floating one;
- the archive is checked against a **pinned SHA-256 per platform** (Linux and macOS, amd64 and arm64) before anything is extracted, and the script fails if the checksum differs or the platform has no pinned build;
- it runs in a temporary directory that is removed on exit, so nothing is installed into the repository or the host, and it never edits a workflow.

This validator is downloaded on each run on purpose: the validator is small, a cache would add state that the integrity check already makes unnecessary, and the gate stays reproducible on a clean machine. To move to a newer actionlint, change `version` and all four SHA-256 values together from the release's published checksums, and run `scripts/lint-workflows.sh .github/workflows` on Linux and macOS in the same change.

## PHP interpreter check

`scripts/verify-php-interpreter.php` runs before Composer in every PHP job of CI. It proves that the interpreter is a Stable release of the requested minor inside the technical range of `composer.json`, records the tested patch, and fails closed when it cannot determine the version. A new patch needs no change here. The check is compatibility evidence and not a security certification: the project that runs PHP chooses and updates its interpreter. When `require.php` changes, update `scripts/lib/PhpInterpreterGuard.php` and `scripts/verify-php-constraint.php` with it.

## Pull requests

Explain the change, its scope and the verification you ran. Include relevant tests and update affected documentation. Wait for applicable checks and review before requesting integration.

Send vulnerabilities through the private route in [SECURITY.md](SECURITY.md). Follow the [Code of Conduct](CODE_OF_CONDUCT.md).
