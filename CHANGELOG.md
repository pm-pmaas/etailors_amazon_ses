Changelog

All notable changes to this project will be documented in this file.

The format is based on Keep a Changelog, and this project adheres to Semantic Versioning.

## [Unreleased]
### Added
- Opt-in `bulk=auto` sending with shared SES templates, per-recipient raw fallback, configurable batch size and concurrency, and a durable outbox for delivery recovery.
- `mautic:ses:bulk` commands to install, inspect, retry, reconcile statistics and prune the outbox. SNS delivery events update recorded recipients; ambiguous outcomes are never retried automatically.
- Outbox entities and the `Version_1_0_42` migration. The upstream merge bumps the plugin to 1.0.46; existing installations must run `mautic:ses:bulk install` before enabling bulk mode.

### Changed
- Pace raw and bulk submissions from the first request without accumulating an idle burst allowance. Bulk sends reserve each concurrent group together and complete it before reserving another; raw inline retries also charge the shared recipient rate limit.
- Propagate nested SNS notification errors and recognize Send, Reject and Rendering Failure events.
- Require `aws/aws-sdk-php:^3.325.1` for SES inline template content and replacement headers.

### Fixed
- Fixed deadlocks between workers of one bulk send: the shared content row is now saved and refreshed by a single upsert instead of a failed insert followed by an update, which left a shared lock on the row for the rest of the message's transaction.

## [1.0.46] - 2026-11-15
### Fixed
- Fixed SES recipient rejection handling so complete batch failures are retried while partial failures do not resend accepted recipients.
- Added the missing default for the Amazon SNS topic ARN System Setting so opening Mautic's configuration does not trigger an undefined array key warning.
- Fixed SES rejecting recipients with a long display name or a backslash in it, which Mautic counted as sent.
- Fixed no-metadata SES sends losing payload headers such as `ConfigurationSetName` and `ReplyToAddresses` after `addSesHeaders()` prepared them.

## [1.0.45] - 2026-10-30
### Added
- Added protected Amazon SES transport extension points for creating the transport and accessing the current message and envelope.
- Added PHPUnit 10 data provider attribute support for the Amazon SES transport factory password provider while keeping the PHPUnit 9 data provider annotation.

### Fixed
- Fixed stalled SES requests from blocking Messenger workers indefinitely by configuring explicit HTTP timeouts on the AWS SES client, with `connect_timeout` and `timeout` DSN options for overrides.

## [1.0.44] - 2026-10-25
### Fixed
- Fixed PHPUnit 10 data provider deprecation by making the Amazon SES transport factory password data provider static.

## [1.0.43] - 2026-10-19
### Fixed
- Fixed contactfield tokens in email `From address` and `From name` for SES sends by resolving tokenized values per recipient before building the Symfony address.
- Prevented Mautic's segment email batch preparation from failing on a raw tokenized `From address` before the SES transport can resolve it per recipient.
- Improved segment email token resolution by reading contactfield values from the contact row when queued metadata does not contain hydrated custom fields, and keep the `Sender` header in sync with a resolved tokenized `From`.
- Kept existing fixed `From` behaviour unchanged and fall back to an already valid sender when a contactfield token is empty or unresolved.

## [1.0.42] - 2026-10-12
### Fixed
- Fixed `CallbackSubscriber` construction for both legacy translator/logger and authenticator-first generated service container argument orders, preventing SNS callbacks from failing with a `TypeError` before subscription confirmation can be processed.
- Fixed SNS authentication diagnostics by logging the concrete failure reason for `403` callback rejections at production-visible error level and fetching signing certificates through Symfony's HTTP client instead of relying on PHP stream defaults.
- Fixed SNS callback authentication when the optional `aws/aws-php-sns-message-validator` package is not installed in a copied plugin deployment by verifying SNS signatures natively with OpenSSL.

## [1.0.41] - 2026-09-25
- `CallbackSubscriber` now unescapes Mautic's `%%` in `mailer_dsn` before parsing it, so an `sns_topic_arn` DSN option saved through the Email settings UI (stored as `arn%%3Aaws%%3A...`) matches the SNS `TopicArn` instead of decoding to `arn%:aws%:...` and rejecting every callback with 403.

## [1.0.40] - 2026-09-21
### Security
- Authenticate SNS webhook signatures with AWS's maintained validator and require an exact allowed topic ARN before processing feedback.

## [1.0.39] - 2026-09-07
### Fixed
- Merged Fix per-email bounce attribution when SES omits headers- #154
  https://github.com/pm-pmaas/etailors_amazon_ses/pull/154.

## [1.0.38] - 2026-08-31
### Fixed
- Fixed the release branch metadata so the plugin reports version `1.0.38`.

## [1.0.37] - 2026-07-24
### Fixed
- Changed DNC channel value from `soft bounce` to `soft_bounce` to fix `RouteNotFoundException` in Mautic reports. **Note: requires manual SQL migration: `UPDATE lead_donotcontact SET channel = 'soft_bounce' WHERE channel = 'soft bounce';`**
- Fixed SES rate limit token bucket cache permission errors by returning a clear transport error instead of crashing with a `flock()` `TypeError` when the Mautic cache directory is not writable.

## [1.0.36] - 2026-06-10
### Fixed
- Fixed missing `eventType` fallback in `CallbackSubscriber.php` for the `Notification` case: added null-coalescing fallback `$message['notificationType'] ?? $message['eventType'] ?? 'unknown'` to handle SNS notifications that use `eventType` instead of `notificationType`.

## [1.0.35] - 2026-05-21
### Fixed
- Fixed multi-region SES support: `AmazonSesTransportFactory` now caches `SesV2Client` instances per region instead of a single shared client, preventing the first configured region from being silently reused for all subsequent transports with different regions.

## [1.0.34] - 2026-05-21
### Fixed
- Re-released fix from 1.0.33 branch that was missing from the 1.0.33 tag: mailer DSN not being recognized in worker/messenger context due to static properties in `AmazonSesTransportFactory`.

## [1.0.33] - 2026-05-21
### Fixed
- Fixed mailer DSN not being recognized in worker/messenger context by converting static properties and methods in `AmazonSesTransportFactory` to instance-based, ensuring each process gets its own properly initialized factory.
- Fixed cache permission errors by moving the SES send quota cache file from the `cache` directory to the `tmp` directory.
- Removed unused `$amazonclient` constructor parameter from `AmazonSesTransportFactory`.

## [1.0.32] - 2026-04-22
### Added
- Shared file-based token bucket for cross-worker SES rate coordination.
- New DSN option `batchmultiplier` (default 10) to control contacts per queue message.
- Inline retry with exponential backoff (1s, 2s, 4s) within `doSend()`, replacing Symfony Messenger retry to prevent metadata loss.
### Changed
- Improved throughput pacing by sending emails in micro-batches (ceil(rate/10)) via `CommandPool`.
- Moved rate limiting to sit between actual SES API calls rather than payload building.
- Updated `getMaxBatchLimit()` to return `rate` × `batchmultiplier`.
### Fixed
- Fixed `processFailures()` throwing an exception which caused Symfony Messenger to retry entire batches and result in duplicate sends.
- Fixed `throttle()` positioning to ensure effective rate limiting.
- Prevented throughput spikes above SES limit when using multiple workers by implementing shared rate limiting.

## [1.0.31] - 2026-01-24
### Added
- Mautic 7 compatibility.
### Changed
- Updated `composer.json` to support `mautic/core-lib` version `^7.0`.
- Maintained backward compatibility with Mautic 5 and 6.
- Ensured PHP 8.1 compatibility remains (Note: Mautic 7 itself requires PHP 8.2+).
- Internal alignment with Mautic 7 platform requirements.

## [1.0.30] - 2026-01-24
### Added
- Added Zurich (`eu-central-2`) region support.
### Fixed
- Fixed bug in updating soft bounce DNC entry logic in `CallbackSubscriber.php`.

## [1.0.29] - 2025-12-09
### Added
- Added `CHANGELOG.md` and `SECURITY.md`.
- Improved soft bounce handling with custom channel and labeling.
### Fixed
- Improved resilience in `CallbackSubscriber.php` when processing various SNS payload types.

## [1.0.28] - 2025-12-09
### Security
- Fixed a security issue by validating the Amazon SNS `SubscribeURL` endpoint. This ensures that only legitimate SNS subscription confirmation requests are accepted (mitigates SSRF).
### Added
- Added `eu-west-3` (Paris) region support.
### Changed
- Improved handling of special characters and IDN encoding in the "From" name using Symfony's `Address` class.

## [1.0.27] - 2025-11-20
### Added
- Added `eu-west-2` (London) region support.
### Fixed
- Fixed escaping of quotes in `FromEmailAddress`.

## [1.0.26] - 2025-11-15
### Changed
- Updated `README.MD` with detailed Composer installation instructions (using `-W` flag and VCS repository).

## [1.0.25] - 2025-11-10
### Added
- Added `composer/installers` requirement to ensure correct plugin installation directory.
### Changed
- Improved `composer.json` with `prefer-stable: true`.

## [1.0.24] - 2025-11-05
### Added
- Added example IAM user policy to `README.MD`.

## [1.0.23] - 2025-11-01
### Changed
- Updated `mautic/core-lib` version requirement to support `^6.0`.

## [1.0.22] - 2025-10-25
### Fixed
- Fixed `getAccount` method failure when `ses:GetAccount` action permissions are missing by adding a fallback to `DEFAULT_RATE`.
- Cleaned up default rate limit handling in `AmazonSesTransportFactory.php`.

## [1.0.21] - 2025-10-20
### Added
- Added `us-west-1` (N. California) region support.

---

Older changes may be documented in commit messages and release notes on the repository.
