<?php
/**
 * WP-CLI command for GitSync.
 */

namespace GitSync;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GitSyncCliCommand {

    /**
     * Sync content from the configured Git repository into WordPress.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report what would change without writing to WordPress.
     *
     * [--fetch]
     * : Fetch from the remote repository before syncing (default).
     *
     * Use --no-fetch to skip git fetch and sync the existing checkout.
     *
     * [--repo=<path>]
     * : Path to an existing repository checkout.
     *
     * ## EXAMPLES
     *
     *     wp gitsync sync
     *     wp gitsync sync --dry-run --no-fetch
     */
    public function sync( $args, $assoc_args ) {
        $options = array(
            'dry_run'  => ! empty( $assoc_args['dry-run'] ),
            'no_fetch' => array_key_exists( 'fetch', $assoc_args ) && ! $assoc_args['fetch'],
        );
        if ( ! empty( $assoc_args['repo'] ) ) {
            $options['repo'] = $assoc_args['repo'];
        }

        $report = GitSyncContentSync::run( $options );
        $this->printReport( $report );

        if ( ! empty( $report['errors'] ) ) {
            \WP_CLI::halt( 1 );
        }
    }

    /**
     * Show the effective GitSync configuration.
     *
     * ## EXAMPLES
     *
     *     wp gitsync status
     */
    public function status() {
        $config = new GitSyncConfig();
        \WP_CLI::line( 'Repository: ' . $config->repoUrl() );
        \WP_CLI::line( 'Branch: ' . $config->branch() );
        \WP_CLI::line( 'Checkout: ' . $config->repoPath() );
        \WP_CLI::line( 'No fetch: ' . ( $config->noFetch() ? 'yes' : 'no' ) );
        \WP_CLI::line( 'Rewrite origins: ' . ( implode( ', ', $config->rewriteOrigins() ) ?: '(none)' ) );
    }

    private function printReport( $report ) {
        $stats = $report['stats'];
        $mode  = $report['dry_run'] ? 'dry run' : 'apply';
        \WP_CLI::line( 'GitSync ' . $mode . ' (' . $report['repo_path'] . ')' );

        if ( ! empty( $report['changes'] ) ) {
            foreach ( $report['changes'] as $change ) {
                \WP_CLI::line( '  ' . $change );
            }
        }
        if ( ! empty( $report['warnings'] ) ) {
            foreach ( $report['warnings'] as $warning ) {
                \WP_CLI::line( 'WARNING: ' . $warning );
            }
        }
        if ( ! empty( $report['errors'] ) ) {
            foreach ( $report['errors'] as $error ) {
                \WP_CLI::warning( 'ERROR: ' . $error );
            }
        }

        \WP_CLI::line( sprintf(
            'Summary: created=%d updated=%d skipped=%d deleted=%d errors=%d (would_create=%d would_update=%d would_delete=%d)',
            $stats['created'],
            $stats['updated'],
            $stats['skipped'],
            $stats['deleted'],
            $stats['errors'],
            $stats['would_create'],
            $stats['would_update'],
            $stats['would_delete']
        ) );
    }
}
