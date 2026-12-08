# Contributing to Laravel Idempotent Webhooks

Thank you for considering contributing to `adamblansett/laravel-idempotent-webhooks`!

## Local Setup

1. Fork and clone the repository.
2. Install dependencies:

   ```bash
   composer install
   ```

3. Run syntax lint and the PHPUnit / Orchestra Testbench suite:

   ```bash
   find src tests config -name '*.php' -print0 | xargs -0 -n1 php -l
   vendor/bin/phpunit --testdox
   ```

4. Validate `composer.json`:

   ```bash
   composer validate --strict
   ```

## Coding Standards

- Target **PHP 8.2+** with `declare(strict_types=1);` in every PHP file.
- Maintain compatibility with **Laravel 11 and 12** (`illuminate/*: ^11.0|^12.0`).
- Always verify webhook signatures and shared secrets using constant-time `hash_equals()` comparisons.
- Keep `webhook_deliveries` sensitive header redaction intact (`Authorization`, `Cookie`, `Set-Cookie`, `X-API-Key`).
- Add Orchestra Testbench tests in `tests/` for every new verifier, store method, Artisan command, or bug fix.

## Pull Request Process

1. Create a feature or fix branch from `main`.
2. Ensure all existing and new tests pass (`vendor/bin/phpunit --testdox`).
3. Update `README.md` and `CHANGELOG.md` if you add or change user-facing behavior or configuration options.
4. Keep commits focused and descriptive.
