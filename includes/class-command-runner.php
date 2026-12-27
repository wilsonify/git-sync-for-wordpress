<?php
/**
 * Lightweight command runner without shell invocation or external libraries.
 */

namespace GitSync;

if ( ! defined( 'ABSPATH' ) && ! defined( 'GITSYNC_CLI' ) ) {
    exit;
}

class GitSyncCommandRunner {

    /**
     * Execute a command safely without invoking the system shell.
     *
     * @param array       $command Array of command parts, e.g. ['git','status'].
     * @param string|null $working_directory Optional working directory.
     * @param int         $timeout Seconds before the process is aborted.
     *
     * @return array{
     *     success: bool,
     *     exit_code: int|null,
     *     output: string[],
     * }
     */
    public static function run( array $command, $working_directory = null, $timeout = 120 ) {
        $descriptors = array(
            0 => array( 'pipe', 'r' ),
            1 => array( 'pipe', 'w' ),
            2 => array( 'pipe', 'w' ),
        );

        $process = @proc_open( $command, $descriptors, $pipes, $working_directory ?: null, null );
        if ( ! is_resource( $process ) ) {
            return array(
                'success'   => false,
                'exit_code' => null,
                'output'    => array( 'Failed to start process.' ),
            );
        }

        fclose( $pipes[0] );
        stream_set_blocking( $pipes[1], false );
        stream_set_blocking( $pipes[2], false );

        $stdout     = '';
        $stderr     = '';
        $started    = microtime( true );
        $exit_code  = null;
        $timed_out  = false;
        $read       = array( $pipes[1], $pipes[2] );

        while ( true ) {
            $status = proc_get_status( $process );
            $open   = array();
            foreach ( $read as $pipe ) {
                if ( is_resource( $pipe ) && ! feof( $pipe ) ) {
                    $open[] = $pipe;
                }
            }

            if ( ! empty( $open ) ) {
                $write = null;
                $except = null;
                @stream_select( $open, $write, $except, 0, 200000 );
                foreach ( $open as $pipe ) {
                    $chunk = stream_get_contents( $pipe );
                    if ( false !== $chunk && '' !== $chunk ) {
                        if ( $pipe === $pipes[1] ) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                }
            } else {
                usleep( 50000 );
            }

            if ( ! $status['running'] ) {
                $exit_code = $status['exitcode'];
                break;
            }

            if ( $timeout > 0 && ( microtime( true ) - $started ) > $timeout ) {
                $timed_out = true;
                proc_terminate( $process );
                $exit_code = -1;
                break;
            }
        }

        foreach ( array( $pipes[1], $pipes[2] ) as $pipe ) {
            if ( is_resource( $pipe ) ) {
                $chunk = stream_get_contents( $pipe );
                if ( false !== $chunk && '' !== $chunk ) {
                    if ( $pipe === $pipes[1] ) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
                fclose( $pipe );
            }
        }
        proc_close( $process );

        if ( $timed_out ) {
            $stderr .= "\nCommand timed out after {$timeout} seconds.";
        }

        return array(
            'success'   => 0 === $exit_code && ! $timed_out,
            'exit_code' => $exit_code,
            'output'    => self::normalizeOutput( $stdout, $stderr ),
        );
    }

    /**
     * Convert stdout/stderr into a trimmed array of lines.
     */
    private static function normalizeOutput( $stdout, $stderr ) {
        $combined = trim( (string) $stdout . ( $stderr ? "\n" . $stderr : '' ) );

        if ( '' === $combined ) {
            return array();
        }

        return preg_split( '/\r\n|\n|\r/', $combined );
    }
}
