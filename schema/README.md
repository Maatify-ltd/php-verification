# Schema

Install assets for `maatify/php-verification`. The DDL for the three approved tables (`verification_codes`, `verification_scopes`, `verification_issuance_ledger`) is not defined yet: column names and state representation are reconciled in the public-contract stage (P1) and the DDL with its constraint tests lands in the schema stage (P2). See the [design](../docs/design.md) and the [build plan](../docs/build-plan.md).

This directory ships with the distributed artifact so the install path is stable from the first release.
