#!/usr/bin/env bash
# Runs the Integration suite twice against the same fresh database (repeatability)
# and proves no package-owned schema object remains afterwards (residue check).
# Expects the VERIFICATION_INTEGRATION_DB_* variables from scripts/with-integration-db.sh.
set -euo pipefail

vendor/bin/phpunit --testsuite Integration
vendor/bin/phpunit --testsuite Integration

php -r '
$pdo = new PDO(getenv("VERIFICATION_INTEGRATION_DB_DSN"), getenv("VERIFICATION_INTEGRATION_DB_USER"), getenv("VERIFICATION_INTEGRATION_DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
if ($tables !== []) {
    fwrite(STDERR, "Residue check failed, tables left behind: " . implode(", ", $tables) . PHP_EOL);
    exit(1);
}
echo "Residue check passed: no package-owned objects remain." . PHP_EOL;
'
