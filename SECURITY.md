# Security Policy

## Supported Versions

| Version | Supported |
| --- | --- |
| 0.1.x | Yes |

## Reporting a Vulnerability

If you discover a security vulnerability in `adamblansett/laravel-idempotent-webhooks`, please **do not** open a public GitHub issue.

Instead, report it privately via GitHub Security Advisories on [adamblansett/laravel-idempotent-webhooks](https://github.com/adamblansett/laravel-idempotent-webhooks/security/advisories/new) or contact the maintainer directly through the repository's GitHub profile.

Please include:

- A description of the vulnerability and potential impact (e.g., signature verification bypass, timing side-channel, replay-window bypass, or sensitive credential leakage).
- Steps to reproduce or a minimal proof of concept.
- The affected PHP and Laravel versions.

We aim to acknowledge reports within 72 hours and coordinate a fix before public disclosure.

## Operational Security Notes

- **Webhook Secrets:** Store `STRIPE_WEBHOOK_SECRET`, `GITHUB_WEBHOOK_SECRET`, `REVENUECAT_WEBHOOK_SECRET`, and `WEBHOOK_SECRET` in environment variables or a secret manager — never commit them to source control.
- **Stored Headers & Payloads:** `IdempotencyStore` strips `Authorization`, `Cookie`, `Set-Cookie`, and `X-API-Key` headers before persisting deliveries. If your webhook payloads contain PII or sensitive metadata, set `idempotent-webhooks.store.store_payload` to `false` or schedule `webhooks:prune` to enforce a strict retention window.
- **CSRF Exclusion:** Exclude only your dedicated webhook routes (e.g., `webhooks/*`) from CSRF verification so browser-authenticated endpoints remain protected.
