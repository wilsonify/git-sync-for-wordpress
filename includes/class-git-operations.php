<?php
/**
 * Git Operations Class
 * Handles all Git operations for the plugin.
 */

namespace GitSync;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_Error;
use function __;
use function get_option;
use function wp_mkdir_p;
use function wp_upload_dir;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GitSyncGitOperations {

    /**
     * Local repository path.
     */
    private $repoPath;

    /**
     * Optional configuration instance.
     */
    private $config;

    /**
     * Constructor.
     */
    public function __construct( $repoPath = null, $config = null ) {
        $this->config = $config instanceof GitSyncConfig ? $config : null;
        $this->repoPath = $repoPath ? rtrim( $repoPath, '/' ) : $this->determineDefaultRepoPath();
    }

    private function determineDefaultRepoPath() {
        if ( $this->config ) {
            return $this->config->repoPath();
        }
        $upload_dir = wp_upload_dir();
        return rtrim( $upload_dir['basedir'], '/' ) . '/gitsync-repo';
    }

    /**
     * Get repository path.
     */
    public function getRepoPath() {
        return $this->repoPath;
    }

    public function setRepoPath( $path ) {
        if ( ! empty( $path ) ) {
            $this->repoPath = rtrim( $path, '/' );
        }
    }

    /**
     * Check if git is available.
     */
    public function isGitAvailable() {
        $result = GitSyncCommandRunner::run( array( 'git', '--version' ), null, 15 );
        return (bool) $result['success'];
    }

    /**
     * Clone or update repository.
     */
    public function syncRepository() {
        $configuration = $this->prepareSyncConfiguration();
        if ( $configuration instanceof WP_Error ) {
            return $configuration;
        }

        $repo_url = $configuration['repo_url'];
        $branch   = $configuration['branch'];

        return $this->isRepoInitialized()
            ? $this->pullChanges( $branch )
            : $this->cloneRepository( $repo_url, $branch );
    }

    private function prepareSyncConfiguration() {
        if ( $this->config ) {
            $repo_url = $this->config->repoUrl();
            $branch   = $this->config->branch();
        } else {
            $repo_url = (string) get_option( 'gitsync_repo_url', '' );
            $branch   = (string) get_option( 'gitsync_branch', 'main' );
        }

        if ( empty( $repo_url ) ) {
            return new WP_Error( 'no_repo_url', __( 'Repository URL is not configured.', 'gitsync' ) );
        }

        if ( ! $this->isGitAvailable() ) {
            return new WP_Error( 'git_not_available', __( 'Git is not available on this server.', 'gitsync' ) );
        }

        return array(
            'repo_url' => $repo_url,
            'branch'   => $branch,
        );
    }

    /**
     * Check if repository is initialized.
     */
    private function isRepoInitialized() {
        return file_exists( $this->repoPath . '/.git' );
    }

    private function credentials() {
        if ( $this->config ) {
            return array( $this->config->username(), $this->config->password() );
        }
        return array(
            (string) get_option( 'gitsync_username', '' ),
            (string) get_option( 'gitsync_token', '' ),
        );
    }

    private function authedUrl( $url, $username, $password ) {
        if ( '' === $username || '' === $password ) {
            return $url;
        }
        return $this->addCredentialsToUrl( $url, $username, $password );
    }

    /**
     * Clone repository.
     */
    private function cloneRepository( $repo_url, $branch ) {
        if ( ! file_exists( $this->repoPath ) ) {
            wp_mkdir_p( $this->repoPath );
        }

        list( $username, $password ) = $this->credentials();

        $validation_error = $this->validateCloneInputs( $repo_url, $branch );
        if ( $validation_error instanceof WP_Error ) {
            return $validation_error;
        }

        $clone_url = $this->authedUrl( $repo_url, $username, $password );
        $command   = array( 'git', 'clone', '--depth', '1', '--branch', $branch, '--single-branch', $clone_url, $this->repoPath );
        $result    = GitSyncCommandRunner::run( $command, null, 300 );

        if ( ! $result['success'] ) {
            $message = implode( "\n", $result['output'] );
            $this->logError( 'Clone failed: ' . $this->maskSecrets( $message, $username, $password ) );
            return new WP_Error( 'clone_failed', __( 'Failed to clone repository.', 'gitsync' ), array() );
        }

        // Do not keep credentials in .git/config.
        GitSyncCommandRunner::run( array( 'git', 'remote', 'set-url', 'origin', $repo_url ), $this->repoPath, 30 );

        $this->logInfo( 'Repository cloned successfully.' );
        return true;
    }

    /**
     * Pull changes from repository.
     */
    private function pullChanges( $branch ) {
        list( $username, $password ) = $this->credentials();

        $branch_validation = $this->validateBranchInput( $branch );
        if ( $branch_validation instanceof WP_Error ) {
            return $branch_validation;
        }

        $repo_url = '';
        if ( $this->config ) {
            $repo_url = $this->config->repoUrl();
        } else {
            $repo_url = (string) get_option( 'gitsync_repo_url', '' );
        }
        $fetch_url = $this->authedUrl( $repo_url, $username, $password );

        $fetch = GitSyncCommandRunner::run(
            array( 'git', 'fetch', '--depth', '1', $fetch_url, $branch ),
            $this->repoPath,
            300
        );
        if ( ! $fetch['success'] ) {
            $message = implode( "\n", $fetch['output'] );
            $this->logError( 'Pull failed: ' . $this->maskSecrets( $message, $username, $password ) );
            return new WP_Error( 'pull_failed', __( 'Failed to pull changes.', 'gitsync' ), array() );
        }

        $reset = GitSyncCommandRunner::run( array( 'git', 'reset', '--hard', 'FETCH_HEAD' ), $this->repoPath, 120 );
        if ( ! $reset['success'] ) {
            $message = implode( "\n", $reset['output'] );
            $this->logError( 'Reset failed: ' . $this->maskSecrets( $message, $username, $password ) );
            return new WP_Error( 'pull_failed', __( 'Failed to pull changes.', 'gitsync' ), array() );
        }

        $clean = GitSyncCommandRunner::run( array( 'git', 'clean', '-ffd' ), $this->repoPath, 120 );
        if ( ! $clean['success'] ) {
            $message = implode( "\n", $clean['output'] );
            $this->logError( 'Clean failed: ' . $this->maskSecrets( $message, $username, $password ) );
            return new WP_Error( 'pull_failed', __( 'Failed to clean repository.', 'gitsync' ), array() );
        }

        $this->logInfo( 'Changes pulled successfully.' );
        return true;
    }

    /**
     * Add credentials to URL.
     */
    private function addCredentialsToUrl( $url, $username, $token ) {
        $parsed = parse_url( $url );
        if ( ! $parsed ) {
            return $url;
        }

        $scheme = isset( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
        $host   = isset( $parsed['host'] ) ? $parsed['host'] : '';
        $port   = isset( $parsed['port'] ) ? ':' . $parsed['port'] : '';
        $path   = isset( $parsed['path'] ) ? $parsed['path'] : '';

        $u = rawurlencode( $username );
        $t = rawurlencode( $token );

        return sprintf( '%s://%s:%s@%s%s%s', $scheme, $u, $t, $host, $port, $path );
    }

    /**
     * Validate a branch name to avoid shell injection via branch input.
     */
    private function validateBranch( $branch ) {
        if ( ! is_string( $branch ) ) {
            return false;
        }
        return (bool) preg_match( '/^[A-Za-z0-9._\-\/]+$/', $branch );
    }

    /**
     * Basic repo URL validation.
     */
    private function validateRepoUrl( $url ) {
        $looks_like_scp = strpos( $url, '@' ) !== false
            && strpos( $url, ':' ) !== false
            && strpos( $url, '://' ) === false;

        if ( $looks_like_scp ) {
            return true;
        }

        $parsed = parse_url( $url );
        if ( ! $parsed || empty( $parsed['host'] ) ) {
            return false;
        }

        $scheme  = isset( $parsed['scheme'] ) ? $parsed['scheme'] : '';
        $allowed = array( 'https', 'http', 'git', 'ssh' );
        return in_array( $scheme, $allowed, true );
    }

    /**
     * Mask token values in a message to avoid leaking secrets in logs.
     */
    private function maskTokenInMessage( $message, $token ) {
        if ( empty( $token ) ) {
            return $message;
        }
        return str_replace( $token, '****', $message );
    }

    private function maskSecrets( $message, $username, $password ) {
        $message = $this->maskTokenInMessage( $message, $password );
        if ( '' !== $password ) {
            $message = $this->maskTokenInMessage( $message, rawurlencode( $password ) );
        }
        return $message;
    }

    /**
     * Validate clone inputs while keeping return count low.
     */
    private function validateCloneInputs( $repo_url, $branch ) {
        if ( ! $this->validateRepoUrl( $repo_url ) ) {
            $this->logError( 'Invalid repository URL provided.' );
            return new WP_Error( 'invalid_repo_url', __( 'Repository URL is invalid.', 'gitsync' ) );
        }

        return $this->validateBranchInput( $branch );
    }

    /**
     * Validate branch input and return WP_Error when invalid.
     */
    private function validateBranchInput( $branch ) {
        if ( ! $this->validateBranch( $branch ) ) {
            $this->logError( 'Invalid branch name provided: ' . $branch );
            return new WP_Error( 'invalid_branch', __( 'Branch name is invalid.', 'gitsync' ) );
        }

        return null;
    }

    /**
     * Get list of markdown files in repository.
     */
    public function getMarkdownFiles() {
        if ( ! $this->isRepoInitialized() ) {
            return array();
        }

        $files    = array();
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $this->repoPath, RecursiveDirectoryIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ( $iterator as $file ) {
            if ( ! $file->isFile() ) {
                continue;
            }
            $path = str_replace( '\\', '/', $file->getPathname() );
            if ( strpos( $path, '/.git/' ) !== false ) {
                continue;
            }
            if ( in_array( strtolower( $file->getExtension() ), array( 'md', 'markdown' ), true ) ) {
                $files[] = $file->getPathname();
            }
        }

        sort( $files );
        return $files;
    }

    /**
     * Log error message.
     */
    private function logError( $message ) {
        error_log( '[GitSync Error] ' . $message );
    }

    /**
     * Log info message.
     */
    private function logInfo( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[GitSync Info] ' . $message );
        }
    }
}
