# Changelog

All notable changes to `adamblansett/laravel-idempotent-webhooks` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-29

### Added

- Added `.github/workflows/release-verify.yml` to run strict `composer validate`, PHP syntax linting, and PHPUnit across PHP 8.2, 8.3, and 8.4 on published releases and manual dispatch.

### Changed

- Tagged `v0.2.0` release for Packagist version synchronization (no `version` key in `composer.json`).

## [0.1.0] - 2026-12-08

### Added

- **Signature & Replay-Window Verifiers:**
  - `StripeSignatureVerifier` supporting `Stripe-Signature` (`t=...,v1=...`), replay tolerance enforcement, and key-rotation multi-`v1` verification via `hash_equals`.
  - `GitHubSignatureVerifier` supporting `X-Hub-Signature-256` (`sha256=<hex>`) verification via `hash_equals` and `X-GitHub-Delivery` event ID extraction with payload fallback.
  - `RevenueCatSignatureVerifier` supporting `Authorization: Bearer <secret>` and raw shared-secret verification via `hash_equals` with `event.id` JSON payload extraction.
  - `HmacSignatureVerifier` supporting configurable signature/timestamp headers, optional `sha256=` prefixes, `timestamp.payload` signing, and replay-window validation.
- **Atomic Idempotency Store (`IdempotencyStore`):**
  - Database-backed deduplication via `webhook_deliveries` (`UNIQUE (provider, event_id)`), automatic fallback to atomic cache locks (`Cache::lock` / `Cache::add`), sensitive header redaction, and `pruneOlderThan(int $days, bool $dryRun = false)`.
- **Middleware & Queued Processing:**
  - `VerifyIdempotentWebhook` (`webhook.idempotent:{provider}`) returning `200 OK` duplicate responses on replays and `400`/`401` JSON rejections on invalid signatures or timestamps.
  - `ProcessVerifiedWebhookJob` supporting queued or synchronous execution, custom `WebhookHandler` classes, and status tracking (`received`, `processed`, `failed`).
- **Artisan Pruning Command (`webhooks:prune`):**
  - `PruneWebhooksCommand` supporting `--days=30`, `--dry-run`, and `--json` for scheduled retention cleanup.
- **Domain Events:** `WebhookReceived`, `WebhookReplayDetected`, and `WebhookSignatureFailed`.
