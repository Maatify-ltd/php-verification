# Contributing to maatify/php-verification

`maatify/php-verification` is a reusable PHP library for one-time verification flows, built on a generic actor model. It is in foundation (P0): the public API is not fixed yet. The design baseline is [`docs/design.md`](docs/design.md) and the staged plan is [`docs/build-plan.md`](docs/build-plan.md).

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
```

The README ["Development"](README.md#development) section lists each command and its CI mapping. Integration and the Consumer Verification Harness use a disposable MariaDB 11.4 through Docker Compose (`compose.integration.yaml`, started and removed by `scripts/with-integration-db.sh`). The public-API workflow and example execution are added with the contract and engine they verify.

Do not commit `composer.lock`. CI validates both the latest compatible and the lowest supported dependency resolutions.

## Pull requests

Explain the change, its scope and the verification you ran. Include relevant tests and update affected documentation. Wait for applicable checks and review before requesting integration.

Send vulnerabilities through the private route in [SECURITY.md](SECURITY.md). Follow the [Code of Conduct](CODE_OF_CONDUCT.md).
