# Changelog

This file records notable user-visible changes to the MagnusBilling 8 release
line. The project is under active development; release tags and database
migration instructions remain authoritative for deployment.

## Unreleased

### Added

- The cryptocurrency payment method accepts Nano (XNO) without an exchange
  account. Add a wallet line such as `XNO(NANO)=>nano_...` to the method's
  wallet list. The price comes from CoinGecko in the user's currency, and the
  `cryptocurrency` cron confirms the payment by reading the address from a
  public Nano node (`https://node.somenano.com/proxy`) instead of the Binance
  deposit history, so no Binance API key is needed for XNO. Nano has no
  network fees. Apply migration 8.0.0.30 before enabling XNO. The payment
  table reserves the quoted amount per wallet for 30 minutes and records
  each confirmed send hash once. The public node is trusted for confirmation
  and timestamps. Use a dedicated wallet and reconcile late transfers manually.

- Users > Personal data now accepts optional Telegram ID and username fields.
  Authorized `POST /index.php/user/read` responses include `telegram_id` and
  `telegram_username` as strings in each row. Use digits for the ID and a
  username with or without a leading `@`. These values are unverified contact
  details and do not link accounts or send messages.

### Fixed

- Debit monthly DID fees from the reseller for DIDs assigned to their customers.
  Save the debit, ledger entry, and paid month in one transaction for both
  reseller and direct customer charges.
- Fix PHP 8 errors that made `call0800Web/callback`, `sms/send`, and
  `buyCredit/method` with the `l` parameter return HTTP 500.
- Refund the unused share of the paid period when a service is cancelled. The
  refund used the number of days in the month of cancellation, so it was too
  low or too high when the paid period had a different length.
- Restrict inbound identification to the provider IP for static PJSIP trunks
  with `insecure=invite`, preserving outbound authentication and registration
  and keeping dynamic gateways authenticated.

### Added

- Added daily, monthly, and all-time CDR summaries grouped by rated prefix,
  including prefix search, destination, answered and failed calls, buy and sell
  totals, gross profit, markup percentage, ALOC, and ASR.

### Fixed

- Backfill all historical prefix summaries on first run, keep prefix updates
  independent from other CDR dimensions, and handle failed-only periods without
  producing a null ALOC value.
- Display prefix-summary months in `MM/YYYY` format.
- Display prefix-summary duration as whole minutes by discarding fractional
  minutes, and show CallerID by default in the failed-CDR grid.

### Documentation

- Reworked the repository introduction, installation, migration, development,
  architecture, support, security, and contribution guidance.
- Added the project mission, scope, engineering priorities, and roadmap.
- Corrected the repository license description to LGPL-3.0.

## MagnusBilling 8

### Changed

- Moved the supported telephony baseline to Asterisk 20.
- Replaced `chan_sip` with PJSIP for new installations.
- Added a side-by-side MagnusBilling 7 to 8 migration path.

For detailed version 8 behavior, see
[What's new in MB8](wiki/en/whats_new_mb8.rst). For database-specific changes,
review the update command and migration guidance before deployment.
