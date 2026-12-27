<?php
/**
 * Configuration reader for GitSync.
 *
 * Environment variables win over WordPress options so the same plugin works
 * from WP-CLI in Kubernetes, from cron and from the admin screen.
 */

namespace GitSync;

use function get_option;
use function getenv;
use function rtrim;
use function wp_upload_dir;

if ( ! defined( 'ABSPATH' ) && ! defined( 'GITSYNC_CLI' ) ) {
    exit;
}

class GitSyncConfig {

    /** @var array */
    private $args;

    public function __construct( $args = array() ) {
        $this->args = is_array( $args ) ? $args : array();
    }

    private function arg( $name ) {
        return isset( $this->args[ $name ] ) && $this->args[ $name ] !== null && $this->args[ $name ] !== ''
            ? $this->args[ $name ]
            : null;
    }

    /**
     * Read an environment variable. Supports boolean-like strings.
     */
    private function env( $name ) {
        $value = getenv( $name );
        if ( false === $value || '' === $value ) {
            return null;
        }
        return $value;
    }

    public function repoUrl() {
        $arg = $this->arg( 'repo_url' );
        if ( null !== $arg ) {
            return $arg;
        }
        $env = $this->env( 'GITSYNC_REPO_URL' );
        if ( null !== $env ) {
            return $env;
        }
        return (string) get_option( 'gitsync_repo_url', '' );
    }

    public function branch() {
        $arg = $this->arg( 'branch' );
        if ( null !== $arg ) {
            return $arg;
        }
        $env = $this->env( 'GITSYNC_BRANCH' );
        if ( null !== $env ) {
            return $env;
        }
        $option = get_option( 'gitsync_branch', 'main' );
        return $option ? (string) $option : 'main';
    }

    public function username() {
        foreach ( array( 'GITSYNC_CODECOMMIT_USERNAME', 'GITSYNC_USERNAME' ) as $name ) {
            $env = $this->env( $name );
            if ( null !== $env ) {
                return $env;
            }
        }
        return (string) get_option( 'gitsync_username', '' );
    }

    public function password() {
        foreach ( array( 'GITSYNC_CODECOMMIT_PASSWORD', 'GITSYNC_PASSWORD', 'GITSYNC_TOKEN' ) as $name ) {
            $env = $this->env( $name );
            if ( null !== $env ) {
                return $env;
            }
        }
        return (string) get_option( 'gitsync_token', '' );
    }

    public function repoPath() {
        $arg = $this->arg( 'repo' );
        if ( null !== $arg ) {
            return rtrim( $arg, '/' );
        }
        $env = $this->env( 'GITSYNC_REPO_DIR' );
        if ( null !== $env ) {
            return rtrim( $env, '/' );
        }
        $dir = wp_upload_dir();
        return rtrim( $dir['basedir'], '/' ) . '/gitsync-repo';
    }

    public function noFetch() {
        if ( ! empty( $this->args['no_fetch'] ) ) {
            return true;
        }
        $env = $this->env( 'GITSYNC_NO_FETCH' );
        if ( null !== $env ) {
            return in_array( strtolower( $env ), array( '1', 'true', 'yes', 'on' ), true );
        }
        return false;
    }

    public function dryRun() {
        if ( ! empty( $this->args['dry_run'] ) ) {
            return true;
        }
        $env = $this->env( 'GITSYNC_DRY_RUN' );
        return null !== $env && in_array( strtolower( $env ), array( '1', 'true', 'yes', 'on' ), true );
    }

    /**
     * Origins whose scheme and host should be replaced with home_url().
     *
     * @return string[]
     */
    public function rewriteOrigins() {
        $raw = $this->arg( 'rewrite_origins' );
        if ( null === $raw ) {
            $raw = $this->env( 'GITSYNC_REWRITE_ORIGINS' );
        }
        if ( null === $raw ) {
            return array();
        }
        if ( is_array( $raw ) ) {
            $items = $raw;
        } else {
            $items = preg_split( '/[\s,]+/', (string) $raw );
        }
        $origins = array();
        foreach ( $items as $item ) {
            $item = rtrim( trim( (string) $item ), '/' );
            if ( '' !== $item ) {
                $origins[] = $item;
            }
        }
        return array_values( array_unique( $origins ) );
    }

    /**
     * Page slugs that belong to WooCommerce workflows and must not be changed.
     *
     * @return string[]
     */
    public function protectedPageSlugs() {
        $slugs = array( 'shop', 'cart', 'checkout', 'my-account' );
        $raw   = $this->arg( 'protected_page_slugs' );
        if ( null === $raw ) {
            $raw = $this->env( 'GITSYNC_PROTECTED_PAGE_SLUGS' );
        }
        if ( null !== $raw ) {
            $extra = is_array( $raw ) ? $raw : preg_split( '/[\s,]+/', (string) $raw );
            foreach ( $extra as $slug ) {
                $slug = trim( (string) $slug );
                if ( '' !== $slug ) {
                    $slugs[] = $slug;
                }
            }
        }
        return array_values( array_unique( $slugs ) );
    }

    public function autoSync() {
        $env = $this->env( 'GITSYNC_AUTO_SYNC' );
        if ( null !== $env ) {
            return in_array( strtolower( $env ), array( '1', 'true', 'yes', 'on' ), true );
        }
        return (bool) get_option( 'gitsync_auto_sync', false );
    }
}
