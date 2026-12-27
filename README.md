GitSync for WordPress
=====

A WordPress plugin that keeps WordPress content (pages, posts, WooCommerce products and variations, media, and menus) in sync with a Git repository.

[documentation](https://wilsonify.github.io/git-sync-for-wordpress)

## Features

- **Automatic Content Sync**: Pull content from a Git repository and create, update, or delete WordPress pages, posts, WooCommerce products/variations, media, and menus
- **Markdown + CSV Sources**: YAML frontmatter Markdown for pages/posts/products, plus WooCommerce CSV exports (newest export wins; Markdown products take precedence)
- **Layout Handling**: Nested or flat date-prefixed directories, pages addressed by title slug, explicit slugs/slug candidates, and existing content adoption without duplicates
- **Media**: Local product images imported into dated upload folders, reused when bytes match, adopted from earlier imports, and cleaned up when their source is removed
- **Menus**: YAML/JSON menus with post/page/URL items, nested parents, and theme locations
- **Idempotent Re-runs**: A second run reports zero changes; unchanged content is not rewritten
- **Safe by Default**: Dry run, protected WooCommerce pages, no settings-option writes, URL origin rewriting, structured warnings/errors, and WP-CLI reporting
- **Kubernetes Friendly**: Works from WP-CLI with environment configuration and a read-only plugin mount; no Composer dependencies at runtime

## Installation (short)

1. Upload the `git-sync-for-wordpress` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress (or `wp plugin activate git-sync-for-wordpress/git-sync.php`)
3. Configure your Git repository settings in the GitSync admin menu, or use the environment variables below

## WP-CLI and Environment Configuration

```bash
wp gitsync status
wp gitsync sync --dry-run --no-fetch --repo=/path/to/checkout
wp gitsync sync --no-fetch --repo=/path/to/checkout
```

Supported environment variables: `GITSYNC_REPO_URL`, `GITSYNC_BRANCH`,
`GITSYNC_CODECOMMIT_USERNAME` / `GITSYNC_CODECOMMIT_PASSWORD` (also
`GITSYNC_USERNAME` / `GITSYNC_PASSWORD` / `GITSYNC_TOKEN`), `GITSYNC_REPO_DIR`,
`GITSYNC_NO_FETCH`, `GITSYNC_DRY_RUN`, `GITSYNC_REWRITE_ORIGINS`,
`GITSYNC_PROTECTED_PAGE_SLUGS`, and `GITSYNC_AUTO_SYNC`.

When Git is not available in the WordPress image, run `git clone`/`git fetch` in
a separate init container (for example `alpine/git`) and call the plugin with
`GITSYNC_NO_FETCH=1` against the shared checkout.

For detailed installation instructions, see the Installation guide in the sidebar or [docs/installation.md](docs/installation.md).

## Documentation

- Quick Start: [docs/quickstart.md](docs/quickstart.md)
- Installation: [docs/installation.md](docs/installation.md)
- Contributing: [docs/contributing.md](docs/contributing.md)
- Testing: [docs/testing.md](docs/testing.md)
- Changelog: [docs/changelog.md](docs/changelog.md)

## License

MIT

## Support

For issues, questions, or contributions, please visit the [GitHub repository](https://github.com/wilsonify/git-sync-for-wordpress).
