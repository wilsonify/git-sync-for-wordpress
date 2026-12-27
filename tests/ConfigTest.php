<?php

use GitSync\GitSyncConfig;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase {
    private $saved_env = array();

    private function setEnv( $name, $value ) {
        if ( ! array_key_exists( $name, $this->saved_env ) ) {
            $this->saved_env[ $name ] = getenv( $name );
        }
        putenv( $value === null ? $name : $name . '=' . $value );
    }

    protected function tearDown(): void {
        foreach ( $this->saved_env as $name => $value ) {
            putenv( false === $value ? $name : $name . '=' . $value );
        }
        $this->saved_env = array();
        $GLOBALS['gitsync_options'] = array();
    }

    public function test_environment_beats_wordpress_options() {
        $GLOBALS['gitsync_options'] = array(
            'gitsync_repo_url' => 'https://example.com/old.git',
            'gitsync_branch'   => 'old',
        );
        $this->setEnv( 'GITSYNC_REPO_URL', 'https://example.com/new.git' );
        $this->setEnv( 'GITSYNC_BRANCH', 'main' );

        $config = new GitSyncConfig();
        $this->assertSame( 'https://example.com/new.git', $config->repoUrl() );
        $this->assertSame( 'main', $config->branch() );
    }

    public function test_arguments_beat_environment() {
        $this->setEnv( 'GITSYNC_REPO_URL', 'https://example.com/env.git' );
        $config = new GitSyncConfig( array( 'repo_url' => 'https://example.com/arg.git', 'dry_run' => true ) );
        $this->assertSame( 'https://example.com/arg.git', $config->repoUrl() );
        $this->assertTrue( $config->dryRun() );
    }

    public function test_codecommit_credentials_and_rewrite_origins() {
        $this->setEnv( 'GITSYNC_CODECOMMIT_USERNAME', 'user' );
        $this->setEnv( 'GITSYNC_CODECOMMIT_PASSWORD', 'pass' );
        $this->setEnv( 'GITSYNC_REWRITE_ORIGINS', 'https://www.example.com/, https://shop.example.com' );

        $config = new GitSyncConfig();
        $this->assertSame( 'user', $config->username() );
        $this->assertSame( 'pass', $config->password() );
        $this->assertSame( array( 'https://www.example.com', 'https://shop.example.com' ), $config->rewriteOrigins() );
    }

    public function test_boolean_env_flags() {
        $this->setEnv( 'GITSYNC_NO_FETCH', 'true' );
        $this->setEnv( 'GITSYNC_DRY_RUN', '0' );
        $config = new GitSyncConfig();
        $this->assertTrue( $config->noFetch() );
        $this->assertFalse( $config->dryRun() );
    }
}
