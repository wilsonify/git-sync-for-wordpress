<?php
/**
 * Media importer for product and content images.
 */

namespace GitSync;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GitSyncMedia {

    /** @var array */
    private $warnings = array();

    public function getWarnings() {
        return $this->warnings;
    }

    private function warn( $message ) {
        $this->warnings[] = $message;
    }

    /**
     * Build image descriptors for an item.
     *
     * @return array<int, array{key: string, path: string|null, url: string|null, filename: string}>
     */
    public function resolveSources( $item ) {
        $metadata  = isset( $item['metadata'] ) ? $item['metadata'] : array();
        $media_dir = isset( $item['media_dir'] ) ? $item['media_dir'] : '';
        $slug      = isset( $item['slug'] ) ? $item['slug'] : 'item';
        $entries   = array();

        if ( ! empty( $metadata['coverImage'] ) ) {
            $entries[] = $metadata['coverImage'];
        }
        if ( ! empty( $metadata['images'] ) ) {
            $images = $metadata['images'];
            if ( is_string( $images ) ) {
                $images = preg_split( '/[\r\n,]+/', $images );
            }
            if ( is_array( $images ) ) {
                foreach ( $images as $image ) {
                    $entries[] = $image;
                }
            }
        }

        $local_files = array();
        if ( '' !== $media_dir && is_dir( $media_dir ) ) {
            $candidates = glob( $media_dir . '/*' );
            if ( $candidates ) {
                sort( $candidates );
                foreach ( $candidates as $candidate ) {
                    if ( is_file( $candidate ) ) {
                        $local_files[ basename( $candidate ) ] = $candidate;
                    }
                }
            }
        }

        if ( empty( $entries ) ) {
            $entries = array_keys( $local_files );
        }

        $sources = array();
        $seen    = array();
        foreach ( $entries as $entry ) {
            if ( is_array( $entry ) ) {
                $entry = isset( $entry['src'] ) ? $entry['src'] : ( isset( $entry['url'] ) ? $entry['url'] : '' );
            }
            $entry = trim( (string) $entry );
            if ( '' === $entry ) {
                continue;
            }
            $basename = basename( parse_url( $entry, PHP_URL_PATH ) ?: $entry );
            if ( isset( $local_files[ $basename ] ) ) {
                $path = $local_files[ $basename ];
                $key  = 'media:' . $slug . '/images/' . $basename;
                $url  = null;
            } elseif ( is_file( $entry ) ) {
                $path = $entry;
                $key  = 'media:' . $slug . '/images/' . basename( $entry );
                $url  = null;
            } elseif ( preg_match( '#^https?://#i', $entry ) ) {
                $path = null;
                $url  = $entry;
                $key  = 'media:' . $slug . '/images/' . $basename;
            } else {
                $this->warn( 'Image "' . $entry . '" for ' . $slug . ' was not found locally or as a URL.' );
                continue;
            }
            if ( isset( $seen[ $key ] ) ) {
                continue;
            }
            $seen[ $key ] = true;
            $sources[] = array(
                'key'      => $key,
                'path'     => $path,
                'url'      => $url,
                'filename' => $basename,
            );
        }

        return $sources;
    }

    /**
     * Import or find attachments for an item's images.
     *
     * @return array{ids: int[], created: int, warnings: string[]}
     */
    public function syncImages( $item, $dry_run = false ) {
        $this->warnings = array();
        $metadata = isset( $item['metadata'] ) ? $item['metadata'] : array();
        $title    = isset( $item['title'] ) && '' !== $item['title'] ? $item['title'] : ( isset( $item['slug'] ) ? $item['slug'] : '' );
        $alt      = ! empty( $metadata['image_alt'] ) ? $metadata['image_alt'] : $title;
        $date     = isset( $item['date'] ) ? $item['date'] : '';

        $ids     = array();
        $created = 0;
        foreach ( $this->resolveSources( $item ) as $source ) {
            $hash = $this->hashSource( $source );
            if ( $dry_run ) {
                $existing = $this->findExisting( $source, $hash, false );
                $ids[]    = $existing ? (int) $existing : 0;
                continue;
            }
            $id = $this->importSource( $item, $source, $hash, $date, $title, $alt );
            if ( $id ) {
                $ids[] = (int) $id;
                if ( get_post_meta( $id, '_gitsync_media_created', true ) === '1' ) {
                    $created++;
                    delete_post_meta( $id, '_gitsync_media_created' );
                }
            }
        }

        return array(
            'ids'     => array_values( array_filter( $ids ) ),
            'created' => $created,
            'warnings' => $this->warnings,
        );
    }

    private function hashSource( $source ) {
        if ( ! empty( $source['path'] ) && is_file( $source['path'] ) ) {
            return hash_file( 'sha256', $source['path'] );
        }
        return '';
    }

    /**
     * Find an existing attachment by source meta or by identical file content.
     */
    public function findExisting( $source, $hash, $write = true ) {
        $by_source = get_posts( array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_gitsync_media_source',
            'meta_value'     => $source['key'],
        ) );
        if ( ! empty( $by_source ) ) {
            $id = (int) $by_source[0];
            $file = get_attached_file( $id );
            if ( $file && file_exists( $file ) ) {
                return $id;
            }
            wp_delete_attachment( $id, true );
        }

        if ( '' === $hash ) {
            return 0;
        }

        $by_hash = get_posts( array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_gitsync_media_hash',
            'meta_value'     => $hash,
        ) );
        if ( ! empty( $by_hash ) ) {
            $id = (int) $by_hash[0];
            if ( $write ) {
                update_post_meta( $id, '_gitsync_media_source', $source['key'] );
            }
            return $id;
        }

        // No plugin meta yet: adopt an existing attachment with the same file
        // name and identical bytes. This keeps earlier imports in place.
        $filename = $source['filename'];
        $candidates = get_posts( array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                array(
                    'key'     => '_wp_attached_file',
                    'value'   => '/' . pathinfo( $filename, PATHINFO_FILENAME ),
                    'compare' => 'LIKE',
                ),
            ),
        ) );
        foreach ( $candidates as $candidate ) {
            $file = get_attached_file( (int) $candidate );
            if ( $file && file_exists( $file ) && hash_file( 'sha256', $file ) === $hash ) {
                $id = (int) $candidate;
                if ( $write ) {
                    update_post_meta( $id, '_gitsync_media_source', $source['key'] );
                    update_post_meta( $id, '_gitsync_media_hash', $hash );
                }
                return $id;
            }
        }

        return 0;
    }

    private function importSource( $item, $source, $hash, $date, $title, $alt ) {
        if ( '' === $hash && ! empty( $source['path'] ) ) {
            $hash = $this->hashSource( $source );
        }
        $existing = $this->findExisting( $source, $hash );
        if ( $existing ) {
            $this->syncAlt( $existing, $alt );
            return $existing;
        }

        if ( empty( $source['path'] ) ) {
            $download = $this->download( $source['url'] );
            if ( is_wp_error( $download ) ) {
                $this->warn( 'Failed to download ' . $source['url'] . ': ' . $download->get_error_message() );
                return 0;
            }
            $source['path'] = $download;
            $hash = hash_file( 'sha256', $download );
        }

        $time = $date ? gmdate( 'Y/m', strtotime( $date . ' 00:00:00' ) ) : null;
        $uploads = wp_upload_dir( $time );
        if ( ! empty( $uploads['error'] ) ) {
            $this->warn( 'Uploads directory error: ' . $uploads['error'] );
            return 0;
        }

        wp_mkdir_p( $uploads['path'] );
        $filename = sanitize_file_name( $source['filename'] );
        $target   = $uploads['path'] . '/' . $filename;

        if ( file_exists( $target ) && hash_file( 'sha256', $target ) === $hash ) {
            // Reuse the existing upload without duplicating it.
            $abs_path = $target;
        } else {
            if ( file_exists( $target ) ) {
                $filename = wp_unique_filename( $uploads['path'], $filename );
                $target   = $uploads['path'] . '/' . $filename;
            }
            if ( ! copy( $source['path'], $target ) ) {
                $this->warn( 'Failed to copy image ' . $source['filename'] . ' into uploads.' );
                return 0;
            }
            $abs_path = $target;
        }

        $filetype = wp_check_filetype( $filename );
        $rel      = ltrim( $uploads['subdir'], '/' ) . '/' . $filename;
        $guid     = $uploads['baseurl'] . $uploads['subdir'] . '/' . $filename;
        $post_date = $date ? $date . ' 00:00:00' : current_time( 'mysql' );

        $attachment_id = wp_insert_attachment( array(
            'post_mime_type' => $filetype['type'] ? $filetype['type'] : 'application/octet-stream',
            'post_title'     => $title,
            'post_content'   => '',
            'post_status'    => 'inherit',
            'post_date'      => $post_date,
            'guid'           => $guid,
        ), $abs_path, 0, true );

        if ( is_wp_error( $attachment_id ) ) {
            $this->warn( 'Failed to create attachment for ' . $filename . ': ' . $attachment_id->get_error_message() );
            return 0;
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        $metadata = wp_generate_attachment_metadata( $attachment_id, $abs_path );
        if ( $metadata ) {
            wp_update_attachment_metadata( $attachment_id, $metadata );
        }

        update_post_meta( $attachment_id, '_gitsync_media_source', $source['key'] );
        update_post_meta( $attachment_id, '_gitsync_media_hash', $hash );
        update_post_meta( $attachment_id, '_gitsync_media_created', '1' );
        $this->syncAlt( $attachment_id, $alt );

        // Remember the relative path WP expects (also keeps non-standard names).
        update_post_meta( $attachment_id, '_wp_attached_file', $rel );

        if ( ! empty( $source['path'] ) && $source['path'] !== $abs_path && is_file( $source['path'] ) && strpos( $source['path'], sys_get_temp_dir() ) === 0 ) {
            @unlink( $source['path'] );
        }

        return (int) $attachment_id;
    }

    private function syncAlt( $attachment_id, $alt ) {
        if ( '' === $alt ) {
            return;
        }
        if ( get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) !== $alt ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
        }
    }

    private function download( $url ) {
        $response = wp_remote_get( $url, array( 'timeout' => 60 ) );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = wp_remote_retrieve_response_code( $response );
        if ( 200 !== (int) $code ) {
            return new \WP_Error( 'download_failed', 'HTTP ' . $code );
        }
        $tmp = wp_tempnam( basename( parse_url( $url, PHP_URL_PATH ) ) );
        if ( ! $tmp || false === file_put_contents( $tmp, wp_remote_retrieve_body( $response ) ) ) {
            return new \WP_Error( 'download_failed', 'Could not write temporary file.' );
        }
        return $tmp;
    }

    /**
     * Remove attachments owned by GitSync that are no longer referenced.
     */
    public function cleanup( $active_sources ) {
        $owned = get_posts( array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                array(
                    'key'     => '_gitsync_media_source',
                    'compare' => 'EXISTS',
                ),
            ),
        ) );
        $deleted = 0;
        foreach ( $owned as $attachment_id ) {
            $source = get_post_meta( (int) $attachment_id, '_gitsync_media_source', true );
            if ( ! in_array( $source, $active_sources, true ) ) {
                wp_delete_attachment( (int) $attachment_id, true );
                $deleted++;
            }
        }
        return $deleted;
    }
}
