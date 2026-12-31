<?php
/**
 * Content Sync Class
 * Synchronises pages, posts, WooCommerce products, media and menus from a
 * Git checkout into WordPress.
 */

namespace GitSync;

use function __;
use function check_ajax_referer;
use function current_time;
use function current_user_can;
use function get_option;
use function get_user_by;
use function home_url;
use function is_wp_error;
use function sanitize_title;
use function update_post_meta;
use function untrailingslashit;
use function wp_insert_post;
use function wp_send_json_error;
use function wp_send_json_success;
use function wp_slash;
use function wp_strip_all_tags;
use function wp_update_post;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GitSyncContentSync {

    /** @var GitSyncConfig */
    private $config;

    /** @var GitSyncMedia */
    private $media;

    /** @var array */
    private $report;

    /** @var int */
    private $rewrite_count = 0;

    /** @var array */
    private $protected_ids = array();

    public function __construct( $config, $media, $report ) {
        $this->config = $config;
        $this->media  = $media;
        $this->report = $report;
    }

    /**
     * Manual sync triggered from admin.
     */
    public static function manualSync() {
        check_ajax_referer( 'gitsync_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'gitsync' ) ) );
        }

        $result = self::run();

        if ( ! empty( $result['errors'] ) && empty( $result['stats']['created'] ) && empty( $result['stats']['updated'] ) ) {
            wp_send_json_error( array(
                'message' => implode( '; ', $result['errors'] ),
                'data'    => $result,
            ) );
        }

        wp_send_json_success( array(
            'message' => __( 'Sync completed successfully!', 'gitsync' ),
            'data'    => $result,
        ) );
    }

    /**
     * Scheduled sync.
     */
    public static function scheduledSync() {
        $config = new GitSyncConfig();
        if ( $config->autoSync() ) {
            self::run();
        }
    }

    /**
     * Run a full sync.
     *
     * @param array $args Optional overrides: dry_run, no_fetch, repo, repo_url, branch, rewrite_origins.
     * @return array
     */
    public static function run( $args = array() ) {
        $config = new GitSyncConfig( $args );
        $report = array(
            'dry_run'   => $config->dryRun(),
            'repo_path' => $config->repoPath(),
            'fetched'   => false,
            'stats'     => array(
                'created'      => 0,
                'updated'      => 0,
                'skipped'      => 0,
                'deleted'      => 0,
                'errors'       => 0,
                'would_create' => 0,
                'would_update' => 0,
                'would_delete' => 0,
            ),
            'changes'   => array(),
            'warnings'  => array(),
            'errors'    => array(),
        );

        $repo_path = $config->repoPath();
        if ( ! $config->noFetch() ) {
            $git_ops = new GitSyncGitOperations( $repo_path, $config );
            $result  = $git_ops->syncRepository();
            if ( is_wp_error( $result ) ) {
                $report['errors'][]    = $result->get_error_message();
                $report['stats']['errors']++;
                return $report;
            }
            $report['fetched'] = true;
        }

        if ( ! is_dir( $repo_path ) ) {
            $report['errors'][] = 'Repository path does not exist: ' . $repo_path;
            $report['stats']['errors']++;
            return $report;
        }

        $loader = new GitSyncContentLoader();
        $loaded = $loader->load( $repo_path );
        $report['warnings'] = array_merge( $report['warnings'], $loaded['warnings'] );

        $media  = new GitSyncMedia();
        $engine = new self( $config, $media, $report );
        $engine->sync( $loaded['items'] );

        return $engine->getReport();
    }

    private function getReport() {
        $this->report['warnings'] = array_values( array_unique( array_merge(
            $this->report['warnings'],
            $this->media->getWarnings()
        ) ) );
        $this->report['warnings'] = array_values( array_unique( $this->report['warnings'] ) );
        return $this->report;
    }

    private function dryRun() {
        return ! empty( $this->report['dry_run'] );
    }

    private function recordChange( $action, $source, $detail = '' ) {
        $label = $source . ( '' !== $detail ? ' (' . $detail . ')' : '' );
        if ( $this->dryRun() ) {
            $key = 'would_' . $action;
            if ( isset( $this->report['stats'][ $key ] ) ) {
                $this->report['stats'][ $key ]++;
            }
            $this->report['changes'][] = 'DRY-RUN would ' . $action . ' ' . $label;
            return;
        }
        $key = $action . 'd';
        if ( isset( $this->report['stats'][ $key ] ) ) {
            $this->report['stats'][ $key ]++;
        }
        $this->report['changes'][] = $action . ' ' . $label;
    }

    private function recordError( $message ) {
        $this->report['errors'][] = $message;
        $this->report['stats']['errors']++;
        error_log( '[GitSync Error] ' . $message );
    }

    /**
     * Compare text allowing WordPress/KSES entity normalization differences.
     * The same content may be stored as & or &amp; depending on request context.
     */
    private function textsEqual( $current, $desired ) {
        if ( (string) $current === (string) $desired ) {
            return true;
        }
        return html_entity_decode( (string) $current, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
            === html_entity_decode( (string) $desired, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Rewrite configured origins to the current site URL.
     */
    private function rewriteText( $text ) {
        $text = (string) $text;
        if ( '' === trim( $text ) ) {
            return $text;
        }
        $home      = untrailingslashit( home_url() );
        $home_host = strtolower( (string) parse_url( $home, PHP_URL_HOST ) );

        foreach ( $this->config->rewriteOrigins() as $origin ) {
            $host = strtolower( (string) parse_url( $origin, PHP_URL_HOST ) );
            if ( '' === $host ) {
                continue;
            }
            if ( $host === $home_host ) {
                continue;
            }
            $pattern = '#https?://' . preg_quote( $host, '#' ) . '(?![A-Za-z0-9.-])#i';
            $count   = 0;
            $text    = preg_replace_callback( $pattern, function () use ( $home, &$count ) {
                $count++;
                return $home;
            }, $text );
            $this->rewrite_count += $count;
        }
        return $text;
    }

    private function sync( $items ) {
        $this->protected_ids = $this->collectProtectedPageIds();
        $protected_slugs     = $this->config->protectedPageSlugs();

        $pages_posts = array();
        $products    = array();
        $menus       = array();
        foreach ( $items as $item ) {
            if ( 'page' === $item['type'] || 'post' === $item['type'] ) {
                if ( 'page' === $item['type'] && in_array( $item['slug'], $protected_slugs, true ) ) {
                    $this->report['warnings'][] = 'Skipped protected WooCommerce page "' . $item['slug'] . '" (' . $item['source_path'] . ').';
                    $this->report['stats']['skipped']++;
                    continue;
                }
                $pages_posts[] = $item;
            } elseif ( 'product' === $item['type'] ) {
                $products[] = $item;
            } elseif ( 'menu' === $item['type'] ) {
                $menus[] = $item;
            }
        }

        $pages_posts = $this->sortByParent( $pages_posts );

        foreach ( $pages_posts as $item ) {
            try {
                $this->syncPagePost( $item );
            } catch ( \Throwable $e ) {
                $this->recordError( $item['source'] . ': ' . $e->getMessage() );
            }
        }

        foreach ( $products as $item ) {
            try {
                $this->syncProduct( $item );
            } catch ( \Throwable $e ) {
                $this->recordError( $item['source'] . ': ' . $e->getMessage() );
            }
        }

        foreach ( $menus as $item ) {
            try {
                $this->syncMenu( $item );
            } catch ( \Throwable $e ) {
                $this->recordError( $item['source'] . ': ' . $e->getMessage() );
            }
        }

        $this->cleanupDeletedContent( $items );
        $this->cleanupMenus( $menus );

        if ( $this->rewrite_count > 0 ) {
            $this->report['warnings'][] = 'Rewrote ' . $this->rewrite_count . ' URL(s) to ' . untrailingslashit( home_url() ) . '.';
        }

        if ( ! $this->dryRun() && $this->hasNonSkipChanges() ) {
            if ( class_exists( 'Cache_Enabler' ) && method_exists( 'Cache_Enabler', 'clear_site_cache' ) ) {
                \Cache_Enabler::clear_site_cache();
            }
            flush_rewrite_rules( false );
        }
    }

    private function hasNonSkipChanges() {
        $stats = $this->report['stats'];
        return $stats['created'] > 0 || $stats['updated'] > 0 || $stats['deleted'] > 0;
    }

    private function collectProtectedPageIds() {
        $ids = array();
        $option_keys = array(
            'woocommerce_shop_page_id',
            'woocommerce_cart_page_id',
            'woocommerce_checkout_page_id',
            'woocommerce_myaccount_page_id',
        );
        foreach ( $option_keys as $key ) {
            $id = (int) get_option( $key, 0 );
            if ( $id > 0 ) {
                $ids[] = $id;
            }
        }
        foreach ( $this->config->protectedPageSlugs() as $slug ) {
            $page = get_page_by_path( $slug, OBJECT, 'page' );
            if ( $page ) {
                $ids[] = (int) $page->ID;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    private function sortByParent( $items ) {
        $by_source = array();
        foreach ( $items as $item ) {
            $by_source[ $item['source'] ] = $item;
        }
        $sorted  = array();
        $visited = array();
        $visit   = function ( $item, $depth = 0 ) use ( &$visit, &$sorted, &$visited, $items ) {
            if ( isset( $visited[ $item['source'] ] ) || $depth > 10 ) {
                return;
            }
            $visited[ $item['source'] ] = true;
            $parent = isset( $item['metadata']['parent'] ) ? $item['metadata']['parent'] : '';
            if ( '' !== $parent ) {
                foreach ( $items as $candidate ) {
                    if ( $candidate['type'] === $item['type'] && ( $candidate['slug'] === $parent || $candidate['title'] === $parent ) ) {
                        $visit( $candidate, $depth + 1 );
                        break;
                    }
                }
            }
            $sorted[] = $item;
        };
        foreach ( $items as $item ) {
            $visit( $item );
        }
        return $sorted;
    }

    /**
     * Find existing post by managed source, slug candidates or SKU.
     */
    private function findExisting( $type, $item, $is_product = false ) {
        $post_types = 'product' === $type ? array( 'product' ) : array( $type );
        $statuses   = array( 'publish', 'draft', 'pending', 'private', 'future' );

        $by_source = get_posts( array(
            'post_type'      => $post_types,
            'post_status'    => $statuses,
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_gitsync_source',
            'meta_value'     => $item['source'],
        ) );
        if ( ! empty( $by_source ) ) {
            return (int) $by_source[0];
        }

        $candidates = isset( $item['slug_candidates'] ) ? $item['slug_candidates'] : array( $item['slug'] );
        foreach ( $candidates as $slug ) {
            if ( '' === $slug ) {
                continue;
            }
            $posts = get_posts( array(
                'name'           => $slug,
                'post_type'      => $post_types,
                'post_status'    => $statuses,
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'orderby'        => 'ID',
                'order'          => 'ASC',
            ) );
            if ( ! empty( $posts ) ) {
                return (int) $posts[0];
            }
        }

        if ( $is_product && function_exists( 'wc_get_product_id_by_sku' ) ) {
            $sku = isset( $item['metadata']['sku'] ) ? trim( (string) $item['metadata']['sku'] ) : '';
            if ( '' !== $sku ) {
                $id = (int) wc_get_product_id_by_sku( $sku );
                if ( $id > 0 && 'product' === get_post_type( $id ) ) {
                    return $id;
                }
            }
        }

        return 0;
    }

    private function syncMetaSource( $post_id, $item ) {
        $changed = false;
        if ( get_post_meta( $post_id, '_gitsync_source', true ) !== $item['source'] ) {
            $changed = true;
            if ( ! $this->dryRun() ) {
                update_post_meta( $post_id, '_gitsync_source', $item['source'] );
            }
        }
        if ( get_post_meta( $post_id, '_gitsync_file_path', true ) !== $item['source_path'] ) {
            $changed = true;
            if ( ! $this->dryRun() ) {
                update_post_meta( $post_id, '_gitsync_file_path', $item['source_path'] );
            }
        }
        return $changed;
    }

    private function syncCustomFields( $post_id, $metadata ) {
        $changed = 0;
        if ( empty( $metadata['custom_fields'] ) || ! is_array( $metadata['custom_fields'] ) ) {
            return 0;
        }
        foreach ( $metadata['custom_fields'] as $key => $value ) {
            $value = is_string( $value ) ? $this->rewriteText( $value ) : $value;
            if ( get_post_meta( $post_id, $key, true ) !== $value ) {
                update_post_meta( $post_id, $key, $value );
                $changed++;
            }
        }
        return $changed;
    }

    private function resolveTitle( $item ) {
        if ( ! empty( $item['title'] ) ) {
            return (string) $item['title'];
        }
        if ( ! empty( $item['metadata']['title'] ) ) {
            return (string) $item['metadata']['title'];
        }
        if ( preg_match( '/<h1>(.+?)<\/h1>/', (string) $item['content'], $match ) ) {
            return wp_strip_all_tags( $match[1] );
        }
        return ucwords( str_replace( array( '-', '_' ), ' ', $item['slug'] ) );
    }

    private function normalizeStatus( $status, $default = 'publish' ) {
        $status = strtolower( trim( (string) $status ) );
        $allowed = array( 'publish', 'draft', 'pending', 'private', 'future' );
        if ( in_array( $status, $allowed, true ) ) {
            return $status;
        }
        if ( '1' === $status ) {
            return 'publish';
        }
        if ( '0' === $status ) {
            return 'draft';
        }
        return $default;
    }

    private function syncPagePost( $item ) {
        $metadata = $item['metadata'];
        $type     = $item['type'];
        $existing_id = $this->findExisting( $type, $item );
        if ( $existing_id && in_array( $existing_id, $this->protected_ids, true ) ) {
            $this->report['warnings'][] = 'Skipped protected WooCommerce page "' . $item['slug'] . '" (' . $item['source_path'] . ').';
            $this->report['stats']['skipped']++;
            return;
        }

        $title   = $this->resolveTitle( $item );
        $content = $this->rewriteText( $item['content'] );
        $status  = $this->normalizeStatus( isset( $metadata['status'] ) ? $metadata['status'] : 'publish' );
        $postarr = array(
            'post_title'   => $title,
            'post_content' => $content,
            'post_name'    => $item['slug'],
            'post_status'  => $status,
            'post_type'    => $type,
        );

        if ( ! empty( $item['date'] ) ) {
            $postarr['post_date'] = $item['date'] . ' 00:00:00';
        }
        if ( isset( $metadata['excerpt'] ) ) {
            $postarr['post_excerpt'] = $this->rewriteText( (string) $metadata['excerpt'] );
        }
        if ( isset( $metadata['order'] ) || isset( $metadata['menu_order'] ) || isset( $metadata['position'] ) ) {
            $order = isset( $metadata['order'] ) ? $metadata['order'] : ( isset( $metadata['menu_order'] ) ? $metadata['menu_order'] : $metadata['position'] );
            $postarr['menu_order'] = (int) $order;
        }
        if ( ! empty( $metadata['author'] ) ) {
            $author = get_user_by( 'login', (string) $metadata['author'] );
            if ( $author ) {
                $postarr['post_author'] = (int) $author->ID;
            }
        }
        if ( ! empty( $metadata['parent'] ) && 'page' === $type ) {
            $parent = get_page_by_path( (string) $metadata['parent'], OBJECT, 'page' );
            if ( $parent ) {
                $postarr['post_parent'] = (int) $parent->ID;
            }
        }

        if ( ! $existing_id ) {
            if ( $this->dryRun() ) {
                $this->recordChange( 'create', $item['source'], 'new ' . $type );
                return;
            }
            $post_id = wp_insert_post( wp_slash( $postarr ), true );
            if ( is_wp_error( $post_id ) ) {
                $this->recordError( $item['source'] . ': ' . $post_id->get_error_message() );
                return;
            }
            $this->syncMetaSource( $post_id, $item );
            $this->syncCustomFields( $post_id, $metadata );
            $this->syncPostTaxonomies( $post_id, $item );
            $this->recordChange( 'create', $item['source'], $type );
            return;
        }

        $post  = get_post( $existing_id );
        $diffs = array();
        foreach ( array( 'post_title', 'post_content', 'post_status', 'post_name' ) as $field ) {
            if ( in_array( $field, array( 'post_title', 'post_content' ), true ) ) {
                $different = ! $this->textsEqual( $post->$field, $postarr[ $field ] );
            } else {
                $different = (string) $post->$field !== (string) $postarr[ $field ];
            }
            if ( $different ) {
                $diffs[] = $field;
            }
        }
        foreach ( array( 'post_date', 'post_excerpt', 'menu_order', 'post_author', 'post_parent' ) as $field ) {
            if ( isset( $postarr[ $field ] ) && (string) $post->$field !== (string) $postarr[ $field ] ) {
                $diffs[] = $field;
            }
        }

        $meta_changed = $this->syncMetaSource( $existing_id, $item );
        $custom_changed = $this->dryRun() ? 0 : $this->syncCustomFields( $existing_id, $metadata );
        $tax_changed = $this->syncPostTaxonomies( $existing_id, $item );

        if ( empty( $diffs ) && ! $meta_changed && ! $custom_changed && ! $tax_changed ) {
            $this->report['stats']['skipped']++;
            return;
        }

        if ( $this->dryRun() ) {
            $this->recordChange( 'update', $item['source'], implode( ', ', array_unique( array_merge( $diffs, $meta_changed ? array( 'meta' ) : array(), $tax_changed ? array( 'taxonomies' ) : array() ) ) ) );
            return;
        }

        if ( ! empty( $diffs ) ) {
            $update = array( 'ID' => $existing_id, 'post_type' => $type );
            foreach ( $diffs as $field ) {
                $update[ $field ] = $postarr[ $field ];
            }
            $result = wp_update_post( wp_slash( $update ), true );
            if ( is_wp_error( $result ) ) {
                $this->recordError( $item['source'] . ': ' . $result->get_error_message() );
                return;
            }
        }

        $this->recordChange( 'update', $item['source'], implode( ', ', array_unique( array_merge( $diffs, $meta_changed ? array( 'meta' ) : array(), $custom_changed ? array( 'custom_fields' ) : array(), $tax_changed ? array( 'taxonomies' ) : array() ) ) ) );
    }

    private function syncPostTaxonomies( $post_id, $item ) {
        if ( 'post' !== $item['type'] ) {
            return false;
        }
        $metadata = $item['metadata'];
        $changed  = false;

        if ( isset( $metadata['categories'] ) ) {
            $names = $this->normalizeList( $metadata['categories'] );
            $ids   = array();
            foreach ( $names as $name ) {
                $term = term_exists( $name, 'category' );
                if ( ! $term ) {
                    if ( $this->dryRun() ) {
                        $changed = true;
                        continue;
                    }
                    $term = wp_insert_term( $name, 'category' );
                }
                if ( is_array( $term ) ) {
                    $ids[] = (int) $term['term_id'];
                } elseif ( is_numeric( $term ) ) {
                    $ids[] = (int) $term;
                }
            }
            $current = wp_get_post_terms( $post_id, 'category', array( 'fields' => 'ids' ) );
            sort( $current );
            sort( $ids );
            if ( $current !== $ids && ! empty( $ids ) ) {
                $changed = true;
                if ( ! $this->dryRun() ) {
                    wp_set_post_categories( $post_id, $ids, false );
                }
            }
        }

        if ( isset( $metadata['tags'] ) ) {
            $names = $this->normalizeList( $metadata['tags'] );
            $current_terms = wp_get_post_terms( $post_id, 'post_tag', array( 'fields' => 'names' ) );
            sort( $current_terms );
            $wanted = $names;
            sort( $wanted );
            if ( $current_terms !== $wanted ) {
                $changed = true;
                if ( ! $this->dryRun() ) {
                    wp_set_post_tags( $post_id, $names, false );
                }
            }
        }

        return $changed;
    }

    private function normalizeList( $value ) {
        if ( is_array( $value ) ) {
            return array_values( array_filter( array_map( 'trim', $value ), function ( $v ) { return '' !== $v; } ) );
        }
        if ( is_string( $value ) ) {
            return array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $value ) ), function ( $v ) { return '' !== $v; } ) );
        }
        return array();
    }

    private function normalizeAttributes( $raw ) {
        $attributes = array();
        if ( ! is_array( $raw ) ) {
            return $attributes;
        }
        foreach ( $raw as $key => $value ) {
            if ( is_numeric( $key ) && is_array( $value ) ) {
                $name = isset( $value['name'] ) ? (string) $value['name'] : ( isset( $value['attribute'] ) ? (string) $value['attribute'] : '' );
                if ( '' === $name ) {
                    continue;
                }
                $values = isset( $value['values'] ) ? $value['values'] : ( isset( $value['options'] ) ? $value['options'] : array() );
                $visible = isset( $value['visible'] ) ? (bool) $value['visible'] : true;
                $variation = isset( $value['variation'] ) ? (bool) $value['variation'] : true;
            } else {
                $name = (string) $key;
                $values = $value;
                $visible = true;
                $variation = false;
            }
            if ( is_string( $values ) ) {
                $values = array_values( array_filter( array_map( 'trim', explode( ',', $values ) ), function ( $v ) { return '' !== $v; } ) );
            }
            if ( ! is_array( $values ) ) {
                $values = array( (string) $values );
            }
            $slug = sanitize_title( $name );
            $attributes[ $slug ] = array(
                'name'      => $name,
                'slug'      => $slug,
                'options'   => array_values( array_unique( array_map( 'strval', $values ) ) ),
                'visible'   => $visible,
                'variation' => $variation,
            );
        }
        return $attributes;
    }

    private function productAttributes( $item ) {
        $metadata   = $item['metadata'];
        $attributes = $this->normalizeAttributes( isset( $metadata['attributes'] ) ? $metadata['attributes'] : array() );
        $variations = isset( $metadata['variations'] ) && is_array( $metadata['variations'] ) ? $metadata['variations'] : array();

        foreach ( $variations as $variation ) {
            if ( empty( $variation['attributes'] ) || ! is_array( $variation['attributes'] ) ) {
                continue;
            }
            foreach ( $variation['attributes'] as $name => $value ) {
                $slug = sanitize_title( (string) $name );
                if ( ! isset( $attributes[ $slug ] ) ) {
                    $attributes[ $slug ] = array(
                        'name'      => (string) $name,
                        'slug'      => $slug,
                        'options'   => array(),
                        'visible'   => true,
                        'variation' => true,
                    );
                }
                $attributes[ $slug ]['variation'] = true;
                if ( ! in_array( (string) $value, $attributes[ $slug ]['options'], true ) ) {
                    $attributes[ $slug ]['options'][] = (string) $value;
                }
            }
        }
        return $attributes;
    }

    private function productCategoryIds( $item, &$changed_flag ) {
        $metadata = $item['metadata'];
        if ( ! isset( $metadata['categories'] ) ) {
            return null;
        }
        $paths = is_array( $metadata['categories'] ) ? $metadata['categories'] : preg_split( '/[\r\n,]+/', (string) $metadata['categories'] );
        $ids   = array();
        foreach ( $paths as $path ) {
            $path = trim( (string) $path );
            if ( '' === $path ) {
                continue;
            }
            $segments = array_map( 'trim', explode( '>', $path ) );
            $parent   = 0;
            $term_id  = 0;
            foreach ( $segments as $segment ) {
                if ( '' === $segment ) {
                    continue;
                }
                $term = term_exists( $segment, 'product_cat', $parent );
                if ( ! $term ) {
                    if ( $this->dryRun() ) {
                        $changed_flag = true;
                        $parent = 0;
                        $term_id = 0;
                        continue;
                    }
                    $created = wp_insert_term( $segment, 'product_cat', array(
                        'parent' => $parent,
                        'slug'   => sanitize_title( $segment ),
                    ) );
                    if ( is_wp_error( $created ) ) {
                        $existing = term_exists( $segment, 'product_cat', $parent );
                        if ( $existing ) {
                            $created = $existing;
                        } else {
                            $this->recordError( 'product_cat "' . $segment . '": ' . $created->get_error_message() );
                            continue;
                        }
                    }
                    $term = $created;
                }
                if ( is_array( $term ) ) {
                    $term_id = (int) $term['term_id'];
                } else {
                    $term_id = (int) $term;
                }
                $parent = $term_id;
            }
            if ( $term_id > 0 ) {
                $ids[] = $term_id;
            }
        }
        $ids = array_values( array_unique( $ids ) );
        return $ids;
    }

    private function productTagIds( $item, &$changed_flag ) {
        $metadata = $item['metadata'];
        if ( ! isset( $metadata['tags'] ) ) {
            return null;
        }
        $names = $this->normalizeList( $metadata['tags'] );
        $ids   = array();
        foreach ( $names as $name ) {
            $term = term_exists( $name, 'product_tag' );
            if ( ! $term ) {
                if ( $this->dryRun() ) {
                    $changed_flag = true;
                    continue;
                }
                $term = wp_insert_term( $name, 'product_tag', array( 'slug' => sanitize_title( $name ) ) );
            }
            if ( is_array( $term ) ) {
                $ids[] = (int) $term['term_id'];
            } elseif ( is_numeric( $term ) ) {
                $ids[] = (int) $term;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    private function buildProductAttributes( $attributes ) {
        $result = array();
        foreach ( $attributes as $attribute ) {
            $wc_attribute = new \WC_Product_Attribute();
            $wc_attribute->set_id( 0 );
            $wc_attribute->set_name( $attribute['name'] );
            $wc_attribute->set_options( $attribute['options'] );
            $wc_attribute->set_visible( $attribute['visible'] );
            $wc_attribute->set_variation( $attribute['variation'] );
            $result[] = $wc_attribute;
        }
        return $result;
    }

    private function attributesEqual( $current, $desired ) {
        $normalize = function ( $attrs ) {
            $result = array();
            foreach ( $attrs as $attribute ) {
                if ( is_object( $attribute ) ) {
                    $result[ sanitize_title( $attribute->get_name() ) ] = array(
                        'name'      => $attribute->get_name(),
                        'options'   => array_map( 'strval', $attribute->get_options() ),
                        'visible'   => (bool) $attribute->get_visible(),
                        'variation' => (bool) $attribute->get_variation(),
                    );
                }
            }
            ksort( $result );
            return $result;
        };
        $current_n = $normalize( $current );
        $desired_n = array();
        foreach ( $desired as $slug => $attribute ) {
            $desired_n[ $slug ] = array(
                'name'      => $attribute['name'],
                'options'   => array_map( 'strval', $attribute['options'] ),
                'visible'   => (bool) $attribute['visible'],
                'variation' => (bool) $attribute['variation'],
            );
        }
        ksort( $desired_n );
        return $current_n === $desired_n;
    }

    private function syncProduct( $item ) {
        if ( ! class_exists( 'WC_Product' ) ) {
            $this->recordError( $item['source'] . ': WooCommerce is not active.' );
            return;
        }

        $metadata = $item['metadata'];
        $existing_id = $this->findExisting( 'product', $item, true );
        $variations  = isset( $metadata['variations'] ) && is_array( $metadata['variations'] ) ? $metadata['variations'] : array();
        $desired_type = isset( $metadata['type'] ) ? strtolower( trim( (string) $metadata['type'] ) ) : 'simple';
        if ( ! in_array( $desired_type, array( 'simple', 'variable', 'external', 'grouped' ), true ) ) {
            $desired_type = 'simple';
        }
        if ( ! empty( $variations ) ) {
            $desired_type = 'variable';
        }

        $title       = $this->resolveTitle( $item );
        $description = isset( $metadata['description'] ) && '' !== trim( (string) $metadata['description'] )
            ? (string) $metadata['description']
            : (string) $item['content'];
        $description = $this->rewriteText( $description );
        $short_description = isset( $metadata['short_description'] ) ? $this->rewriteText( (string) $metadata['short_description'] ) : '';
        $status      = $this->normalizeStatus( isset( $metadata['status'] ) ? $metadata['status'] : 'publish' );
        $attributes  = $this->productAttributes( $item );
        $tag_flag    = false;
        $cat_flag    = false;
        $category_ids = $this->productCategoryIds( $item, $cat_flag );
        $tag_ids      = $this->productTagIds( $item, $tag_flag );

        $media = $this->media->syncImages( $item, $this->dryRun() );
        foreach ( $media['warnings'] as $warning ) {
            $this->report['warnings'][] = $warning;
        }
        $image_id  = ! empty( $media['ids'] ) ? (int) $media['ids'][0] : 0;
        $gallery   = array_slice( array_map( 'intval', $media['ids'] ), 1 );

        $is_new = 0 === $existing_id;
        if ( ! $is_new ) {
            $existing_product = wc_get_product( $existing_id );
            if ( $existing_product && $existing_product->get_type() !== $desired_type ) {
                if ( $this->dryRun() ) {
                    $this->recordChange( 'update', $item['source'], 'type' );
                    return;
                }
                $existing_product->delete( true );
                $existing_id = 0;
                $is_new      = true;
            }
        }

        $product = $is_new
            ? $this->newProduct( $desired_type )
            : wc_get_product( $existing_id );

        if ( ! $product ) {
            $this->recordError( $item['source'] . ': Could not load product.' );
            return;
        }

        $diffs = array();
        $set   = function ( $field, $desired, $current ) use ( &$diffs ) {
            if ( $desired !== $current ) {
                $diffs[] = $field;
                return true;
            }
            return false;
        };

        if ( $is_new ) {
            $product->set_name( $title );
            $product->set_slug( $item['slug'] );
            $product->set_status( $status );
            $product->set_description( $description );
            $product->set_short_description( $short_description );
            $this->applyProductPrices( $product, $metadata );
            $this->applyProductStock( $product, $metadata );
            if ( ! empty( $item['date'] ) ) {
                $product->set_date_created( strtotime( $item['date'] . ' 00:00:00' ) );
            }
            if ( isset( $metadata['menu_order'] ) && '' !== $metadata['menu_order'] ) {
                $product->set_menu_order( (int) $metadata['menu_order'] );
            }
            if ( ! empty( $attributes ) ) {
                $product->set_attributes( $this->buildProductAttributes( $attributes ) );
            }
            if ( null !== $category_ids && ! empty( $category_ids ) ) {
                $product->set_category_ids( $category_ids );
            }
            if ( null !== $tag_ids ) {
                $product->set_tag_ids( $tag_ids );
            }
            if ( $image_id > 0 ) {
                $product->set_image_id( $image_id );
            }
            if ( ! empty( $gallery ) ) {
                $product->set_gallery_image_ids( $gallery );
            }
            $this->applyProductExtras( $product, $metadata );

            if ( $this->dryRun() ) {
                $this->recordChange( 'create', $item['source'], 'new product' );
                foreach ( $variations as $variation ) {
                    if ( is_array( $variation ) ) {
                        $this->recordChange( 'create', $item['source'] . '#variation:' . $this->variationKey( $variation ), 'variation' );
                    }
                }
                return;
            }

            try {
                $product_id = $product->save();
            } catch ( \Throwable $e ) {
                $this->recordError( $item['source'] . ': ' . $e->getMessage() );
                return;
            }
            $this->ensureProductSlug( $product_id, $item['slug'] );
            $this->syncMetaSource( $product_id, $item );
            $this->syncCustomFields( $product_id, $metadata );
            $this->recordChange( 'create', $item['source'], 'product' );
            $this->syncVariations( $item, $product_id, $variations );
            return;
        }

        // Compare existing product fields and apply the matching setters.
        if ( ! $this->textsEqual( $title, $product->get_name() ) ) {
            $diffs[] = 'name';
            $product->set_name( $title );
        }
        if ( (string) $item['slug'] !== (string) $product->get_slug() ) {
            $diffs[] = 'slug';
            $product->set_slug( $item['slug'] );
        }
        if ( $status !== $product->get_status() ) {
            $diffs[] = 'status';
            $product->set_status( $status );
        }
        if ( ! $this->textsEqual( $description, (string) $product->get_description( 'edit' ) ) ) {
            $diffs[] = 'description';
            $product->set_description( $description );
        }
        if ( ! $this->textsEqual( $short_description, (string) $product->get_short_description( 'edit' ) ) ) {
            $diffs[] = 'short_description';
            $product->set_short_description( $short_description );
        }

        $regular = isset( $metadata['regular_price'] ) ? (string) $metadata['regular_price'] : null;
        if ( null !== $regular ) {
            if ( $set( 'regular_price', $regular, (string) $product->get_regular_price( 'edit' ) ) ) {
                $product->set_regular_price( $regular );
            }
        }
        $sale = isset( $metadata['sale_price'] ) ? (string) $metadata['sale_price'] : null;
        if ( null !== $sale ) {
            if ( $set( 'sale_price', $sale, (string) $product->get_sale_price( 'edit' ) ) ) {
                $product->set_sale_price( $sale );
            }
        }
        if ( isset( $metadata['sku'] ) && $set( 'sku', trim( (string) $metadata['sku'] ), (string) $product->get_sku( 'edit' ) ) ) {
            $product->set_sku( trim( (string) $metadata['sku'] ) );
        }
        if ( isset( $metadata['stock_status'] ) ) {
            $stock_status = (string) $metadata['stock_status'];
            if ( $set( 'stock_status', $stock_status, $product->get_stock_status() ) ) {
                $product->set_stock_status( $stock_status );
            }
        }
        if ( isset( $metadata['stock_quantity'] ) || isset( $metadata['manage_stock'] ) ) {
            $manage = isset( $metadata['manage_stock'] ) ? (bool) $metadata['manage_stock'] : true;
            if ( $set( 'manage_stock', $manage, (bool) $product->get_manage_stock() ) ) {
                $product->set_manage_stock( $manage );
            }
            if ( isset( $metadata['stock_quantity'] ) ) {
                $qty = (int) $metadata['stock_quantity'];
                if ( $set( 'stock_quantity', $qty, null === $product->get_stock_quantity( 'edit' ) ? null : (int) $product->get_stock_quantity( 'edit' ) ) ) {
                    $product->set_stock_quantity( $qty );
                }
            }
        }
        if ( isset( $metadata['backorders'] ) && $set( 'backorders', (string) $metadata['backorders'], $product->get_backorders() ) ) {
            $product->set_backorders( (string) $metadata['backorders'] );
        }
        if ( isset( $metadata['featured'] ) && $set( 'featured', (bool) $metadata['featured'], (bool) $product->get_featured() ) ) {
            $product->set_featured( (bool) $metadata['featured'] );
        }
        if ( isset( $metadata['catalog_visibility'] ) && $set( 'catalog_visibility', (string) $metadata['catalog_visibility'], $product->get_catalog_visibility() ) ) {
            $product->set_catalog_visibility( (string) $metadata['catalog_visibility'] );
        }
        if ( isset( $metadata['tax_status'] ) && $set( 'tax_status', (string) $metadata['tax_status'], $product->get_tax_status() ) ) {
            $product->set_tax_status( (string) $metadata['tax_status'] );
        }
        if ( isset( $metadata['reviews_allowed'] ) && $set( 'reviews_allowed', (bool) $metadata['reviews_allowed'], (bool) $product->get_reviews_allowed() ) ) {
            $product->set_reviews_allowed( (bool) $metadata['reviews_allowed'] );
        }
        if ( isset( $metadata['sold_individually'] ) && $set( 'sold_individually', (bool) $metadata['sold_individually'], (bool) $product->get_sold_individually() ) ) {
            $product->set_sold_individually( (bool) $metadata['sold_individually'] );
        }
        foreach ( array( 'weight', 'length', 'width', 'height' ) as $dimension ) {
            if ( isset( $metadata[ $dimension ] ) && '' !== trim( (string) $metadata[ $dimension ] ) ) {
                $value = (string) $metadata[ $dimension ];
                $getter = 'get_' . $dimension;
                if ( $set( $dimension, $value, (string) $product->$getter( 'edit' ) ) ) {
                    $setter = 'set_' . $dimension;
                    $product->$setter( $value );
                }
            }
        }
        if ( ! empty( $item['date'] ) ) {
            $timestamp = strtotime( $item['date'] . ' 00:00:00' );
            $current   = $product->get_date_created();
            $current_ts = $current ? $current->getTimestamp() : 0;
            if ( $set( 'date', $timestamp, $current_ts ) ) {
                $product->set_date_created( $timestamp );
            }
        }
        if ( isset( $metadata['menu_order'] ) && '' !== $metadata['menu_order'] ) {
            $order = (int) $metadata['menu_order'];
            if ( $set( 'menu_order', $order, (int) $product->get_menu_order() ) ) {
                $product->set_menu_order( $order );
            }
        }
        if ( ! empty( $attributes ) ) {
            if ( ! $this->attributesEqual( $product->get_attributes(), $attributes ) ) {
                $diffs[] = 'attributes';
                $product->set_attributes( $this->buildProductAttributes( $attributes ) );
            }
        }
        if ( null !== $category_ids ) {
            $current_categories = $product->get_category_ids();
            sort( $current_categories );
            $wanted_categories = $category_ids;
            sort( $wanted_categories );
            if ( $current_categories !== $wanted_categories ) {
                $diffs[] = 'categories';
                $product->set_category_ids( $wanted_categories );
            }
        }
        if ( null !== $tag_ids ) {
            $current_tags = $product->get_tag_ids();
            sort( $current_tags );
            $wanted_tags = $tag_ids;
            sort( $wanted_tags );
            if ( $current_tags !== $wanted_tags ) {
                $diffs[] = 'tags';
                $product->set_tag_ids( $wanted_tags );
            }
        }
        if ( $set( 'image', $image_id, (int) $product->get_image_id() ) ) {
            $product->set_image_id( $image_id );
        }
        $current_gallery = array_map( 'intval', $product->get_gallery_image_ids() );
        $wanted_gallery  = array_map( 'intval', $gallery );
        if ( $current_gallery !== $wanted_gallery ) {
            $diffs[] = 'gallery';
            $product->set_gallery_image_ids( $wanted_gallery );
        }
        $this->compareProductExtras( $product, $metadata, $diffs );

        $meta_changed   = $this->syncMetaSource( $existing_id, $item );
        $custom_changed = $this->dryRun() ? 0 : $this->syncCustomFields( $existing_id, $metadata );

        if ( empty( $diffs ) && ! $meta_changed && ! $custom_changed ) {
            $this->report['stats']['skipped']++;
            $this->syncVariations( $item, $existing_id, $variations );
            return;
        }

        if ( $this->dryRun() ) {
            $detail = array_unique( array_merge( $diffs, $meta_changed ? array( 'meta' ) : array(), $custom_changed ? array( 'custom_fields' ) : array() ) );
            $this->recordChange( 'update', $item['source'], implode( ', ', $detail ) );
            $this->syncVariations( $item, $existing_id, $variations );
            return;
        }

        if ( ! empty( $diffs ) ) {
            try {
                $product->save();
            } catch ( \Throwable $e ) {
                $this->recordError( $item['source'] . ': ' . $e->getMessage() );
                return;
            }
            $this->ensureProductSlug( $existing_id, $item['slug'] );
        }
        $this->recordChange( 'update', $item['source'], implode( ', ', array_unique( array_merge( $diffs, $meta_changed ? array( 'meta' ) : array(), $custom_changed ? array( 'custom_fields' ) : array() ) ) ) );
        $this->syncVariations( $item, $existing_id, $variations );
    }

    private function newProduct( $type ) {
        switch ( $type ) {
            case 'variable':
                return new \WC_Product_Variable();
            case 'external':
                return new \WC_Product_External();
            case 'grouped':
                return new \WC_Product_Grouped();
            default:
                return new \WC_Product_Simple();
        }
    }

    private function ensureProductSlug( $product_id, $slug ) {
        if ( get_post_field( 'post_name', $product_id ) !== $slug ) {
            wp_update_post( array( 'ID' => $product_id, 'post_name' => $slug ) );
        }
    }

    private function applyProductPrices( $product, $metadata ) {
        if ( isset( $metadata['regular_price'] ) ) {
            $product->set_regular_price( (string) $metadata['regular_price'] );
        }
        if ( isset( $metadata['sale_price'] ) ) {
            $product->set_sale_price( (string) $metadata['sale_price'] );
        }
        if ( isset( $metadata['sku'] ) ) {
            $product->set_sku( trim( (string) $metadata['sku'] ) );
        }
    }

    private function applyProductStock( $product, $metadata ) {
        if ( isset( $metadata['stock_status'] ) ) {
            $product->set_stock_status( (string) $metadata['stock_status'] );
        }
        if ( isset( $metadata['stock_quantity'] ) || isset( $metadata['manage_stock'] ) ) {
            $product->set_manage_stock( isset( $metadata['manage_stock'] ) ? (bool) $metadata['manage_stock'] : true );
        }
        if ( isset( $metadata['stock_quantity'] ) ) {
            $product->set_stock_quantity( (int) $metadata['stock_quantity'] );
        }
        if ( isset( $metadata['backorders'] ) ) {
            $product->set_backorders( (string) $metadata['backorders'] );
        }
    }

    private function applyProductExtras( $product, $metadata ) {
        if ( isset( $metadata['featured'] ) ) {
            $product->set_featured( (bool) $metadata['featured'] );
        }
        if ( isset( $metadata['catalog_visibility'] ) ) {
            $product->set_catalog_visibility( (string) $metadata['catalog_visibility'] );
        }
        if ( isset( $metadata['tax_status'] ) ) {
            $product->set_tax_status( (string) $metadata['tax_status'] );
        }
        if ( isset( $metadata['reviews_allowed'] ) ) {
            $product->set_reviews_allowed( (bool) $metadata['reviews_allowed'] );
        }
        if ( isset( $metadata['sold_individually'] ) ) {
            $product->set_sold_individually( (bool) $metadata['sold_individually'] );
        }
        foreach ( array( 'weight', 'length', 'width', 'height' ) as $dimension ) {
            if ( isset( $metadata[ $dimension ] ) && '' !== trim( (string) $metadata[ $dimension ] ) ) {
                $setter = 'set_' . $dimension;
                $product->$setter( (string) $metadata[ $dimension ] );
            }
        }
        if ( 'external' === $product->get_type() ) {
            if ( ! empty( $metadata['external_url'] ) ) {
                $product->set_product_url( (string) $metadata['external_url'] );
            }
            if ( isset( $metadata['button_text'] ) ) {
                $product->set_button_text( (string) $metadata['button_text'] );
            }
        }
    }

    private function compareProductExtras( $product, $metadata, &$diffs ) {
        if ( isset( $metadata['featured'] ) && (bool) $product->get_featured() !== (bool) $metadata['featured'] ) {
            $diffs[] = 'featured';
            $product->set_featured( (bool) $metadata['featured'] );
        }
        if ( isset( $metadata['catalog_visibility'] ) && $product->get_catalog_visibility() !== (string) $metadata['catalog_visibility'] ) {
            $diffs[] = 'catalog_visibility';
            $product->set_catalog_visibility( (string) $metadata['catalog_visibility'] );
        }
        if ( 'external' === $product->get_type() ) {
            if ( ! empty( $metadata['external_url'] ) && $product->get_product_url() !== (string) $metadata['external_url'] ) {
                $diffs[] = 'external_url';
                $product->set_product_url( (string) $metadata['external_url'] );
            }
        }
    }

    private function variationKey( $variation ) {
        if ( ! empty( $variation['sku'] ) ) {
            return 'sku:' . $variation['sku'];
        }
        if ( ! empty( $variation['attributes'] ) && is_array( $variation['attributes'] ) ) {
            $parts = array();
            foreach ( $variation['attributes'] as $name => $value ) {
                $parts[] = sanitize_title( (string) $name ) . '=' . (string) $value;
            }
            sort( $parts );
            return 'attr:' . implode( '|', $parts );
        }
        return 'variation:' . hash( 'sha256', wp_json_encode( $variation ) );
    }

    private function getProductVariationIds( $product_id ) {
        return get_posts( array(
            'post_type'      => 'product_variation',
            'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
            'post_parent'    => $product_id,
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ) );
    }

    private function findVariationId( $item, $parent_id, $variation, $key ) {
        $source = $item['source'] . '#variation:' . $key;
        $by_source = get_posts( array(
            'post_type'      => 'product_variation',
            'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_gitsync_source',
            'meta_value'     => $source,
        ) );
        if ( ! empty( $by_source ) ) {
            return (int) $by_source[0];
        }

        if ( ! empty( $variation['sku'] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
            $id = (int) wc_get_product_id_by_sku( $variation['sku'] );
            if ( $id > 0 && 'product_variation' === get_post_type( $id ) && (int) get_post_field( 'post_parent', $id ) === (int) $parent_id ) {
                return $id;
            }
        }

        if ( ! empty( $variation['attributes'] ) && is_array( $variation['attributes'] ) ) {
            $wanted = array();
            foreach ( $variation['attributes'] as $name => $value ) {
                $wanted[ sanitize_title( (string) $name ) ] = (string) $value;
            }
            ksort( $wanted );
            foreach ( $this->getProductVariationIds( $parent_id ) as $candidate ) {
                $var = wc_get_product( $candidate );
                if ( $var && $var->get_attributes() ) {
                    $current = $var->get_attributes();
                    ksort( $current );
                    if ( $current === $wanted ) {
                        return (int) $candidate;
                    }
                }
            }
        }
        return 0;
    }

    private function syncVariations( $item, $parent_id, $variations ) {
        $desired_keys = array();
        foreach ( $variations as $variation ) {
            if ( ! is_array( $variation ) ) {
                continue;
            }
            $key = $this->variationKey( $variation );
            $desired_keys[] = $key;
            $source = $item['source'] . '#variation:' . $key;
            $vid    = $this->findVariationId( $item, $parent_id, $variation, $key );
            $is_new = ! $vid;
            $var    = $is_new ? new \WC_Product_Variation() : wc_get_product( $vid );
            if ( ! $var ) {
                $this->recordError( $source . ': Could not load variation.' );
                continue;
            }

            $diffs = array();
            $var->set_parent_id( $parent_id );

            $attrs = array();
            if ( ! empty( $variation['attributes'] ) && is_array( $variation['attributes'] ) ) {
                foreach ( $variation['attributes'] as $name => $value ) {
                    $attrs[ sanitize_title( (string) $name ) ] = (string) $value;
                }
                ksort( $attrs );
            }
            $current_attrs = $var->get_attributes();
            ksort( $current_attrs );
            $attrs_changed = $attrs !== $current_attrs;
            if ( $is_new || $attrs_changed ) {
                if ( ! $is_new ) {
                    $diffs[] = 'attributes';
                }
                $var->set_attributes( $attrs );
            }

            foreach ( array( 'regular_price', 'sale_price' ) as $price_field ) {
                if ( isset( $variation[ $price_field ] ) ) {
                    $desired_price = (string) $variation[ $price_field ];
                    $getter = 'get_' . $price_field;
                    $setter = 'set_' . $price_field;
                    if ( $is_new || (string) $var->$getter( 'edit' ) !== $desired_price ) {
                        if ( ! $is_new ) {
                            $diffs[] = $price_field;
                        }
                        $var->$setter( $desired_price );
                    }
                }
            }
            if ( ! empty( $variation['sku'] ) ) {
                $sku = trim( (string) $variation['sku'] );
                if ( $is_new || (string) $var->get_sku( 'edit' ) !== $sku ) {
                    if ( ! $is_new ) {
                        $diffs[] = 'sku';
                    }
                    $var->set_sku( $sku );
                }
            }
            if ( isset( $variation['stock_status'] ) ) {
                $stock_status = (string) $variation['stock_status'];
                if ( $is_new || $var->get_stock_status() !== $stock_status ) {
                    if ( ! $is_new ) {
                        $diffs[] = 'stock_status';
                    }
                    $var->set_stock_status( $stock_status );
                }
            }
            if ( isset( $variation['stock_quantity'] ) ) {
                $qty = (int) $variation['stock_quantity'];
                if ( $is_new || (int) $var->get_stock_quantity( 'edit' ) !== $qty ) {
                    if ( ! $is_new ) {
                        $diffs[] = 'stock_quantity';
                    }
                    $var->set_manage_stock( true );
                    $var->set_stock_quantity( $qty );
                }
            }
            $var_status = $this->normalizeStatus( isset( $variation['status'] ) ? $variation['status'] : 'publish' );
            if ( $is_new || $var->get_status() !== $var_status ) {
                if ( ! $is_new ) {
                    $diffs[] = 'status';
                }
                $var->set_status( $var_status );
            }
            if ( isset( $variation['menu_order'] ) && (int) $var->get_menu_order() !== (int) $variation['menu_order'] ) {
                if ( ! $is_new ) {
                    $diffs[] = 'menu_order';
                }
                $var->set_menu_order( (int) $variation['menu_order'] );
            }

            if ( $is_new ) {
                if ( $this->dryRun() ) {
                    $this->recordChange( 'create', $source, 'variation' );
                    continue;
                }
                try {
                    $vid = $var->save();
                } catch ( \Throwable $e ) {
                    $this->recordError( $source . ': ' . $e->getMessage() );
                    continue;
                }
                update_post_meta( $vid, '_gitsync_source', $source );
                $this->recordChange( 'create', $source, 'variation' );
            } elseif ( ! empty( $diffs ) ) {
                if ( $this->dryRun() ) {
                    $this->recordChange( 'update', $source, implode( ', ', $diffs ) );
                    continue;
                }
                try {
                    $var->save();
                } catch ( \Throwable $e ) {
                    $this->recordError( $source . ': ' . $e->getMessage() );
                    continue;
                }
                update_post_meta( $vid, '_gitsync_source', $source );
                $this->recordChange( 'update', $source, implode( ', ', $diffs ) );
            } else {
                if ( get_post_meta( $vid, '_gitsync_source', true ) !== $source ) {
                    if ( $this->dryRun() ) {
                        $this->recordChange( 'update', $source, 'meta' );
                    } else {
                        update_post_meta( $vid, '_gitsync_source', $source );
                        $this->recordChange( 'update', $source, 'meta' );
                    }
                } else {
                    $this->report['stats']['skipped']++;
                }
            }
        }

        // Delete managed variations that are no longer in the content.
        $existing_children = $this->getProductVariationIds( $parent_id );
        foreach ( $existing_children as $child_id ) {
            $source = get_post_meta( (int) $child_id, '_gitsync_source', true );
            if ( 0 !== strpos( $source, $item['source'] . '#variation:' ) ) {
                continue;
            }
            $key = substr( $source, strlen( $item['source'] . '#variation:' ) );
            if ( in_array( $key, $desired_keys, true ) ) {
                continue;
            }
            if ( $this->dryRun() ) {
                $this->recordChange( 'delete', $source, 'variation' );
                continue;
            }
            $child = wc_get_product( $child_id );
            if ( $child ) {
                $child->delete( true );
            } else {
                wp_delete_post( $child_id, true );
            }
            $this->recordChange( 'delete', $source, 'variation' );
        }
    }

    private function syncMenu( $item ) {
        $menu = wp_get_nav_menu_object( $item['slug'] );
        if ( ! $menu ) {
            $menu = wp_get_nav_menu_object( $item['title'] );
        }

        if ( ! $menu ) {
            if ( $this->dryRun() ) {
                $this->recordChange( 'create', $item['source'], 'menu' );
                return;
            }
            $menu_id = wp_create_nav_menu( $item['title'] );
            if ( is_wp_error( $menu_id ) ) {
                $this->recordError( $item['source'] . ': ' . $menu_id->get_error_message() );
                return;
            }
            wp_update_term( $menu_id, 'nav_menu', array( 'slug' => $item['slug'] ) );
            $menu = wp_get_nav_menu_object( $menu_id );
            $this->recordChange( 'create', $item['source'], 'menu' );
        } else {
            $menu_id = (int) $menu->term_id;
            if ( get_term_meta( $menu_id, '_gitsync_source', true ) !== $item['source'] ) {
                update_term_meta( $menu_id, '_gitsync_source', $item['source'] );
            }
        }

        $menu_id = (int) $menu_id;
        $desired = array();
        $this->flattenMenuItems( $item['items'], -1, $desired );

        if ( ! $this->dryRun() && $menu ) {
            if ( $menu->name !== $item['title'] || $menu->slug !== $item['slug'] ) {
                wp_update_term( $menu_id, 'nav_menu', array( 'name' => $item['title'], 'slug' => $item['slug'] ) );
            }
        }

        $current_items = wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any' ) );
        if ( ! is_array( $current_items ) ) {
            $current_items = array();
        }
        $items_changed = $this->menuItemsDiffer( $desired, $current_items );

        if ( $items_changed ) {
            if ( $this->dryRun() ) {
                $this->recordChange( 'update', $item['source'], 'menu items' );
            } else {
                foreach ( $current_items as $current ) {
                    wp_delete_post( $current->ID, true );
                }
                $id_map = array();
                foreach ( $desired as $entry ) {
                    $parent_id = isset( $entry['parent_index'] ) && isset( $id_map[ $entry['parent_index'] ] ) ? $id_map[ $entry['parent_index'] ] : 0;
                    $args = array(
                        'menu-item-title'     => $entry['title'],
                        'menu-item-url'       => $entry['url'],
                        'menu-item-type'      => $entry['type'] ? $entry['type'] : 'custom',
                        'menu-item-object'    => $entry['object'] ? $entry['object'] : 'custom',
                        'menu-item-object-id' => (int) $entry['object_id'],
                        'menu-item-status'    => 'publish',
                        'menu-item-position'  => (int) $entry['position'],
                        'menu-item-parent-id' => $parent_id,
                    );
                    $new_id = wp_update_nav_menu_item( $menu_id, 0, $args );
                    if ( ! is_wp_error( $new_id ) ) {
                        $id_map[ $entry['index'] ] = (int) $new_id;
                    }
                }
                update_term_meta( $menu_id, '_gitsync_source', $item['source'] );
                $this->recordChange( 'update', $item['source'], 'menu items' );
            }
        } else {
            $this->report['stats']['skipped']++;
        }

        if ( ! empty( $item['locations'] ) ) {
            $locations = get_theme_mod( 'nav_menu_locations', array() );
            $changed   = false;
            foreach ( $item['locations'] as $location ) {
                $location = (string) $location;
                if ( ! isset( $locations[ $location ] ) || (int) $locations[ $location ] !== $menu_id ) {
                    $locations[ $location ] = $menu_id;
                    $changed = true;
                }
            }
            if ( $changed ) {
                if ( $this->dryRun() ) {
                    $this->recordChange( 'update', $item['source'], 'menu locations' );
                } else {
                    set_theme_mod( 'nav_menu_locations', $locations );
                    $this->recordChange( 'update', $item['source'], 'menu locations' );
                }
            }
        }
    }

    private function menuItemsDiffer( $desired, $current_items ) {
        if ( count( $desired ) !== count( $current_items ) ) {
            return true;
        }
        $current_ids = array();
        foreach ( $current_items as $i => $current ) {
            $current_ids[ $i ] = (int) $current->ID;
        }
        foreach ( $desired as $i => $entry ) {
            $compare = $current_items[ $i ];
            if ( $entry['title'] !== (string) $compare->title ) {
                return true;
            }
            if ( $entry['type'] !== (string) $compare->type || $entry['object'] !== (string) $compare->object ) {
                return true;
            }
            if ( 'post_type' === $entry['type'] || 'taxonomy' === $entry['type'] ) {
                if ( (int) $entry['object_id'] !== (int) $compare->object_id ) {
                    return true;
                }
            } elseif ( $entry['url'] !== (string) $compare->url ) {
                return true;
            }
            $expected_parent = $entry['parent_index'] < 0 ? 0 : ( isset( $current_ids[ $entry['parent_index'] ] ) ? $current_ids[ $entry['parent_index'] ] : 0 );
            if ( $expected_parent !== (int) $compare->menu_item_parent ) {
                return true;
            }
        }
        return false;
    }

    private function flattenMenuItems( $items, $parent_index, &$desired, $base_index = 0 ) {
        if ( ! is_array( $items ) ) {
            return $base_index;
        }
        $position = 0;
        foreach ( $items as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $title = isset( $entry['title'] ) ? (string) $entry['title'] : '';
            $type  = 'custom';
            $object = 'custom';
            $object_id = 0;
            $url = isset( $entry['url'] ) ? $this->rewriteText( (string) $entry['url'] ) : '';
            if ( isset( $entry['link'] ) ) {
                $url = $this->rewriteText( (string) $entry['link'] );
            }
            if ( ! empty( $entry['page'] ) ) {
                $page = get_page_by_path( (string) $entry['page'], OBJECT, 'page' );
                if ( ! $page ) {
                    $this->report['warnings'][] = 'Menu "' . ( isset( $entry['title'] ) ? $entry['title'] : $entry['page'] ) . '": page "' . $entry['page'] . '" not found; item skipped.';
                    continue;
                }
                $type = 'post_type';
                $object = 'page';
                $object_id = (int) $page->ID;
                $url = get_permalink( $page );
                if ( '' === $title ) {
                    $title = $page->post_title;
                }
            } elseif ( ! empty( $entry['product'] ) ) {
                $posts = get_posts( array( 'name' => $entry['product'], 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 1 ) );
                if ( empty( $posts ) ) {
                    $this->report['warnings'][] = 'Menu item: product "' . $entry['product'] . '" not found; item skipped.';
                    continue;
                }
                $type = 'post_type';
                $object = 'product';
                $object_id = (int) $posts[0]->ID;
                $url = get_permalink( $posts[0] );
                if ( '' === $title ) {
                    $title = $posts[0]->post_title;
                }
            } elseif ( ! empty( $entry['post'] ) ) {
                $posts = get_posts( array( 'name' => $entry['post'], 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1 ) );
                if ( empty( $posts ) ) {
                    $this->report['warnings'][] = 'Menu item: post "' . $entry['post'] . '" not found; item skipped.';
                    continue;
                }
                $type = 'post_type';
                $object = 'post';
                $object_id = (int) $posts[0]->ID;
                $url = get_permalink( $posts[0] );
                if ( '' === $title ) {
                    $title = $posts[0]->post_title;
                }
            } elseif ( ! empty( $entry['category'] ) ) {
                $term = get_term_by( 'slug', $entry['category'], 'category' );
                if ( ! $term ) {
                    $term = get_term_by( 'name', $entry['category'], 'category' );
                }
                if ( ! $term ) {
                    $this->report['warnings'][] = 'Menu item: category "' . $entry['category'] . '" not found; item skipped.';
                    continue;
                }
                $type = 'taxonomy';
                $object = 'category';
                $object_id = (int) $term->term_id;
                $url = get_term_link( $term );
                if ( '' === $title ) {
                    $title = $term->name;
                }
            }
            $index = count( $desired );
            $desired[] = array(
                'index'        => $index,
                'title'        => $title,
                'type'         => $type,
                'object'       => $object,
                'object_id'    => $object_id,
                'url'          => $url,
                'parent_index' => $parent_index,
                'position'     => $index,
            );
            $position++;
            if ( ! empty( $entry['children'] ) ) {
                $this->flattenMenuItems( $entry['children'], $index, $desired );
            }
        }
        return count( $desired );
    }

    private function cleanupMenus( $items ) {
        $active = array();
        foreach ( $items as $item ) {
            $active[] = $item['source'];
        }
        $terms = get_terms( array(
            'taxonomy'   => 'nav_menu',
            'hide_empty' => false,
            'meta_query' => array(
                array(
                    'key'     => '_gitsync_source',
                    'compare' => 'EXISTS',
                ),
            ),
        ) );
        if ( is_wp_error( $terms ) ) {
            return;
        }
        foreach ( $terms as $term ) {
            $source = get_term_meta( $term->term_id, '_gitsync_source', true );
            if ( ! in_array( $source, $active, true ) ) {
                if ( $this->dryRun() ) {
                    $this->recordChange( 'delete', $source, 'menu' );
                } else {
                    wp_delete_nav_menu( $term->term_id );
                    $this->recordChange( 'delete', $source, 'menu' );
                }
            }
        }
    }

    private function cleanupDeletedContent( $items ) {
        $active_sources = array();
        $active_media   = array();
        foreach ( $items as $item ) {
            $active_sources[] = $item['source'];
            if ( 'product' === $item['type'] ) {
                foreach ( $this->media->resolveSources( $item ) as $source ) {
                    $active_media[] = $source['key'];
                }
                if ( ! empty( $item['metadata']['variations'] ) && is_array( $item['metadata']['variations'] ) ) {
                    foreach ( $item['metadata']['variations'] as $variation ) {
                        if ( is_array( $variation ) ) {
                            $active_sources[] = $item['source'] . '#variation:' . $this->variationKey( $variation );
                        }
                    }
                }
            }
        }

        $managed = get_posts( array(
            'post_type'      => array( 'page', 'post', 'product', 'product_variation' ),
            'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                array(
                    'key'     => '_gitsync_source',
                    'compare' => 'EXISTS',
                ),
            ),
        ) );

        foreach ( $managed as $post_id ) {
            $post_id = (int) $post_id;
            $source  = get_post_meta( $post_id, '_gitsync_source', true );
            if ( '' === $source || in_array( $source, $active_sources, true ) ) {
                continue;
            }
            if ( in_array( $post_id, $this->protected_ids, true ) ) {
                $this->report['warnings'][] = 'Kept protected page "' . get_post_field( 'post_name', $post_id ) . '" although it is not in content.';
                continue;
            }
            if ( 'product_variation' === get_post_type( $post_id ) ) {
                $parent_source = substr( $source, 0, strpos( $source, '#variation:' ) );
                if ( strpos( $source, '#variation:' ) !== false && in_array( $parent_source, $active_sources, true ) ) {
                    continue; // Variation cleanup is handled with its parent.
                }
            }
            if ( $this->dryRun() ) {
                $this->recordChange( 'delete', $source, get_post_type( $post_id ) );
                continue;
            }
            if ( in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) && function_exists( 'wc_get_product' ) ) {
                $product = wc_get_product( $post_id );
                if ( $product ) {
                    $product->delete( true );
                } else {
                    wp_delete_post( $post_id, true );
                }
            } else {
                wp_delete_post( $post_id, true );
            }
            $this->recordChange( 'delete', $source, 'content' );
        }

        if ( ! $this->dryRun() ) {
            $deleted_media = $this->media->cleanup( $active_media );
            if ( $deleted_media > 0 ) {
                $this->report['changes'][] = 'delete ' . $deleted_media . ' unreferenced managed media item(s)';
                $this->report['stats']['deleted'] += $deleted_media;
            }
        }
    }
}
