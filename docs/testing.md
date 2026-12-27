---
layout: default
title: Testing
---

# Testing

Quick instructions to run the unit tests for this plugin.

## Prerequisites
- PHP >= 7.4
- Composer

## Install dev dependencies

```bash
composer install
```

## Run the test suite

```bash
vendor/bin/phpunit -v
```

Notes
- Unit tests stub minimal WordPress functions in `tests/bootstrap.php` (29 tests, 89 assertions).

## Integration tests against real WordPress, WooCommerce and PostgreSQL

`tests/integration/run.sh` starts throwaway PostgreSQL and WordPress containers
using the shop image (WordPress 7.2, WooCommerce 11.4.1, pg4wp) and runs
`tests/integration/run.php` inside WordPress. It covers dry run, first import,
idempotent re-run, updates, deletions, media cleanup, protected pages, options,
menus, CSV precedence, and (when the sibling `renewed-renaissance-content`
checkout exists) the real content repository.

Requirements: Docker, and the image available locally or pullable from GHCR.

```bash
bash tests/integration/run.sh
```

Override images with `WORDPRESS_IMAGE` and `POSTGRES_IMAGE` if needed. Set
`KEEP_HARNESS=1` to keep the containers after a failure for inspection.
