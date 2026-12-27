---
layout: default
title: Changelog
---

# Changelog

All notable changes to GitSync will be documented in this file.

## [2.0.0] - 2026-12-27

### Added
- Unified content loader for Markdown pages/posts/products, WooCommerce CSV exports, and YAML/JSON menus
- WooCommerce variations, attributes, categories, tags, prices, stock, and gallery/media imports
- Media reuse by SHA-256, adoption of existing attachments, dated upload folders, and cleanup for removed sources
- Page slug resolution from title, explicit slug, date-stripped directory, and adoption of existing content
- Menu sync with nested items, post/page/URL resolution, and theme locations
- Deletion sync, dry-run mode, protected WooCommerce pages, URL origin rewriting, and structured CLI reports
- WP-CLI commands `wp gitsync sync` and `wp gitsync status`, plus environment-based configuration
- Real WordPress/WooCommerce/PostgreSQL integration harness (`tests/integration/run.sh`)

### Changed
- Runtime command runner no longer requires Composer's `symfony/process` or `vendor/autoload.php`
- Markdown and YAML parsing rewritten for robust frontmatter and HTML conversion
- Newest WooCommerce CSV export is authoritative; older exports are skipped with a warning
- Unchanged content is compared in WordPress-normalized form so re-runs rewrite nothing

## [1.0.0] - 2025-01-15

### Added
- Initial release of GitSync WordPress plugin
- Git repository integration (HTTPS)
- Support for public and private repositories
- Markdown to HTML conversion
- YAML frontmatter parsing for metadata
- WordPress Post synchronization
- WordPress Page synchronization
- WooCommerce Product synchronization
- Manual sync via admin interface
- Scheduled hourly sync option
- Admin settings page for configuration
- AJAX-based sync with real-time status updates
- Smart conflict resolution (updates by slug)
- Category and tag support for posts
- WooCommerce product metadata (price, sale_price, SKU, stock)
- Content type detection from directory structure
- Content type override via metadata
- Error logging and debugging support
- Security features (nonce verification, capability checks)

## [Unreleased]

### Planned Features
- Bi-directional sync (WordPress to Git)
- Webhook support for instant sync
- Conflict resolution UI
- Content preview before sync
- Sync history and rollback capability
- Multi-repository support
- REST API endpoints
- Advanced markdown features (tables, footnotes)
- Custom post type support
- Media file synchronization
- Translation support
- Performance optimizations for large repositories
- Shallow clone support
- Selective directory sync
- Custom metadata field mapping
