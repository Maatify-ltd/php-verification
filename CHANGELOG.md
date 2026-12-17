# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

Foundation only. No public API, schema or release exists yet.

### Added

- Pinned engineering Standards adoption, governance assets, Decision Index and the design and build-plan documents.
- Package skeleton: `composer.json` (dependencies declared, none consumed yet), PHPStan level max, PHP-CS-Fixer (`@PER-CS3x0`), PHPUnit Unit suite, a vendor-independent PHP runtime security guard, and a standalone CI workflow.
- Integration environment qualification on MariaDB 11.4 through Docker Compose, a Consumer Verification Harness (two clean states, installation boundary only), `schema/` structure and a structural Package Reference. No public API or DDL exists yet.
