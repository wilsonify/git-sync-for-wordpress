<?php
/**
 * Content loader: discovers markdown, CSV and menu sources in a checkout.
 */

namespace GitSync;

use function sanitize_title;

if ( ! defined( 'ABSPATH' ) && ! defined( 'GITSYNC_CLI' ) ) {
    exit;
}

class GitSyncContentLoader {

    /** @var GitSyncMarkdownParser */
    private $parser;

    /** @var array */
    private $warnings = array();

    public function __construct( $parser = null ) {
        $this->parser = $parser ? $parser : new GitSyncMarkdownParser();
    }

    public function getWarnings() {
        return $this->warnings;
    }

    private function warn( $message ) {
        if ( ! in_array( $message, $this->warnings, true ) ) {
            $this->warnings[] = $message;
        }
    }

    /**
     * Load all content from a repository checkout.
     *
     * @return array{ items: array, media: array, warnings: array }
     */
    public function load( $repo_path ) {
        $this->warnings = array();
        $this->csv_variations = array();
        $repo_path      = rtrim( str_replace( '\\', '/', $repo_path ), '/' );

        $items = array();
        $media = array();

        if ( ! is_dir( $repo_path ) ) {
            return array(
                'items'    => array(),
                'media'    => array(),
                'warnings' => array( 'Content repository path does not exist: ' . $repo_path ),
            );
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $repo_path, \RecursiveDirectoryIterator::SKIP_DOTS )
        );

        $markdown_files = array();
        $csv_files      = array();
        $menu_files     = array();

        foreach ( $iterator as $file ) {
            if ( ! $file->isFile() ) {
                continue;
            }
            $path = str_replace( '\\', '/', $file->getPathname() );
            if ( strpos( $path, '/.git/' ) !== false ) {
                continue;
            }
            $ext = strtolower( $file->getExtension() );
            if ( in_array( $ext, array( 'md', 'markdown' ), true ) ) {
                $markdown_files[] = $path;
            } elseif ( 'csv' === $ext ) {
                $csv_files[] = $path;
            } elseif ( in_array( $ext, array( 'yaml', 'yml', 'json' ), true ) ) {
                $relative = ltrim( substr( $path, strlen( $repo_path ) ), '/' );
                if ( preg_match( '#^(menu|menus)/#i', $relative ) ) {
                    $menu_files[] = $path;
                }
            }
        }

        sort( $markdown_files );
        sort( $csv_files );
        sort( $menu_files );

        foreach ( $markdown_files as $file ) {
            $relative = ltrim( substr( $file, strlen( $repo_path ) ), '/' );
            $parsed   = $this->parser->parseFile( $file );
            if ( is_wp_error( $parsed ) ) {
                $this->warn( 'Skipped ' . $relative . ': ' . $parsed->get_error_message() );
                continue;
            }

            $type = $parsed['content_type'];
            if ( ! in_array( $type, array( 'page', 'post', 'product' ), true ) ) {
                continue;
            }

            $item = $this->buildItem( $parsed, $type, $file, $relative, $repo_path );
            if ( 'product' === $type ) {
                $dir = dirname( $file );
                $item['media_dir'] = is_dir( $dir . '/images' ) ? $dir . '/images' : '';
                if ( '' !== $item['media_dir'] ) {
                    foreach ( glob( $item['media_dir'] . '/*' ) as $media_file ) {
                        if ( is_file( $media_file ) ) {
                            $media[] = array(
                                'source'   => 'media:' . ltrim( substr( str_replace( '\\', '/', $media_file ), strlen( $repo_path ) ), '/' ),
                                'path'     => $media_file,
                                'item'     => $item['source'],
                            );
                        }
                    }
                }
            }
            $items[ $item['source'] ] = $item;
        }

        $csv_items = $this->loadCsv( $csv_files, $repo_path );
        foreach ( $csv_items as $item ) {
            $key = $item['source'];
            if ( isset( $items[ $key ] ) ) {
                $this->warn( 'CSV ' . $item['source_path'] . ' skipped for "' . $item['slug'] . '": markdown ' . $items[ $key ]['source_path'] . ' takes precedence.' );
                continue;
            }
            $items[ $key ] = $item;
        }

        $menus = $this->loadMenus( $menu_files, $repo_path );
        foreach ( $menus as $menu ) {
            $items[ $menu['source'] ] = $menu;
        }

        // Deterministic order: pages, posts, products, menus.
        $order = array( 'page' => 1, 'post' => 2, 'product' => 3, 'menu' => 4 );
        uasort( $items, function ( $a, $b ) use ( $order ) {
            $oa = isset( $order[ $a['type'] ] ) ? $order[ $a['type'] ] : 9;
            $ob = isset( $order[ $b['type'] ] ) ? $order[ $b['type'] ] : 9;
            if ( $oa !== $ob ) {
                return $oa - $ob;
            }
            return strcmp( $a['source'], $b['source'] );
        } );

        return array(
            'items'    => array_values( $items ),
            'media'    => $media,
            'warnings' => $this->warnings,
        );
    }

    private function buildItem( $parsed, $type, $file, $relative, $repo_path ) {
        $metadata = $parsed['metadata'];
        $dir_slug = $this->parser->extractSlug( $parsed );
        $title    = '';
        if ( ! empty( $metadata['title'] ) ) {
            $title = (string) $metadata['title'];
        } elseif ( ! empty( $metadata['name'] ) ) {
            $title = (string) $metadata['name'];
        }
        $title_slug = $this->parser->titleSlug( $parsed );

        // Pages use the title as their URL slug when no explicit slug exists:
        // page/2025-02-02-about-renewed-renaissance with title "About" is /about/.
        if ( 'page' === $type && $title_slug !== '' && empty( $metadata['slug'] ) ) {
            $slug = $title_slug;
        } else {
            $slug = $dir_slug;
        }
        if ( '' === $slug ) {
            $slug = sanitize_title( $this->parser->extractDate( $parsed ) ?: basename( $relative ) );
        }

        $slug_candidates = array_values( array_unique( array_filter( array(
            isset( $metadata['slug'] ) ? sanitize_title( (string) $metadata['slug'] ) : '',
            $slug,
            $dir_slug,
            $title_slug,
        ) ) ) );

        return array(
            'type'            => $type,
            'source'          => $type . ':' . $slug,
            'slug'            => $slug,
            'slug_candidates' => $slug_candidates,
            'title'           => $title,
            'date'            => $this->parser->extractDate( $parsed ),
            'metadata'        => $metadata,
            'content'         => $parsed['html_content'],
            'raw_content'     => $parsed['content'],
            'source_path'     => $relative,
            'dir'             => dirname( $file ),
            'media_dir'       => '',
            'origin'          => 'markdown',
        );
    }

    /**
     * Load WooCommerce CSV exports. Newest export filename wins for duplicate
     * rows; markdown products take precedence later.
     */
    private function loadCsv( $csv_files, $repo_path ) {
        $items    = array();
        $seen     = array();
        $file_map = array();

        // Sort newest export first. WooCommerce filenames use non-padded
        // day-month-year (for example 13-2-2025), so lexical sorting is wrong
        // (3-2-2025 would beat 13-2-2025). Parse the export date and fall back
        // to file modification time.
        usort( $csv_files, function ( $a, $b ) {
            $key_a = $this->csvExportTime( $a );
            $key_b = $this->csvExportTime( $b );
            if ( $key_a !== $key_b ) {
                return $key_b <=> $key_a;
            }
            return strcmp( basename( $b ), basename( $a ) );
        } );

        // The newest export is the current catalog. Older exports are
        // historical snapshots: using them as a fallback would resurrect
        // products that were intentionally removed from the latest export.
        if ( count( $csv_files ) > 1 ) {
            $newest_name = basename( $csv_files[0] );
            foreach ( array_slice( $csv_files, 1 ) as $older_file ) {
                $older_relative = ltrim( substr( $older_file, strlen( $repo_path ) ), '/' );
                $this->warn( 'CSV ' . $older_relative . ' skipped: duplicates newer export ' . $newest_name . '.' );
            }
            $csv_files = array( $csv_files[0] );
        }

        foreach ( $csv_files as $file ) {
            $relative = ltrim( substr( $file, strlen( $repo_path ) ), '/' );
            $handle   = fopen( $file, 'r' );
            if ( ! $handle ) {
                $this->warn( 'Could not read CSV ' . $relative );
                continue;
            }

            $header = fgetcsv( $handle, 0, ',', '"', '\\' );
            if ( ! is_array( $header ) ) {
                fclose( $handle );
                continue;
            }
            if ( isset( $header[0] ) ) {
                $header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $header[0] );
            }
            $header = array_map( 'trim', $header );
            if ( ! in_array( 'Name', $header, true ) || ! in_array( 'Type', $header, true ) ) {
                fclose( $handle );
                continue;
            }

            $file_map[ $relative ] = 0;
            while ( ( $row = fgetcsv( $handle, 0, ',', '"', '\\' ) ) !== false ) {
                if ( count( array_filter( $row, function ( $v ) { return '' !== trim( (string) $v ); } ) ) === 0 ) {
                    continue;
                }
                $data = array();
                foreach ( $header as $i => $name ) {
                    $data[ $name ] = isset( $row[ $i ] ) ? $row[ $i ] : '';
                }
                $type = strtolower( trim( $data['Type'] ) );
                if ( 'variation' === $type ) {
                    $this->mergeCsvVariation( $data, $relative );
                    continue;
                }
                if ( ! in_array( $type, array( 'simple', 'variable', 'external', 'grouped' ), true ) ) {
                    continue;
                }
                $name = trim( $data['Name'] );
                if ( '' === $name ) {
                    continue;
                }
                $slug = sanitize_title( $name );
                $sku  = trim( $data['SKU'] );
                if ( '' === $sku ) {
                    $this->warn( 'CSV ' . $relative . ' row "' . $name . '" has no SKU; matched by slug.' );
                }
                $source = 'product:' . $slug;
                $file_map[ $relative ]++;

                if ( isset( $seen[ $source ] ) ) {
                    $this->warn( 'CSV ' . $relative . ' row "' . $name . '" duplicates ' . $seen[ $source ] . '; newest export wins.' );
                    continue;
                }
                $seen[ $source ] = $relative;

                $metadata = $this->csvRowToMetadata( $data );
                $metadata['_csv_source'] = $relative;
                $items[ $source ] = array(
                    'type'            => 'product',
                    'source'          => $source,
                    'slug'            => $slug,
                    'slug_candidates' => array( $slug, $this->parser->titleSlug( array( 'metadata' => $metadata ) ) ),
                    'title'           => $name,
                    'date'            => '',
                    'metadata'        => $metadata,
                    'content'         => '',
                    'raw_content'     => '',
                    'source_path'     => $relative,
                    'dir'             => dirname( $file ),
                    'media_dir'       => '',
                    'origin'          => 'csv',
                );
            }
            fclose( $handle );
        }

        // Attach variations to their parent product row.
        foreach ( $this->csv_variations as $parent_key => $variations ) {
            if ( isset( $items[ $parent_key ] ) ) {
                $items[ $parent_key ]['metadata']['variations'] = $variations;
            }
        }
        $this->csv_variations = array();

        return array_values( $items );
    }

    /** @var array */
    private $csv_variations = array();

    private function mergeCsvVariation( $data, $relative ) {
        $parent = isset( $data['Parent'] ) ? trim( $data['Parent'] ) : '';
        if ( '' === $parent ) {
            return;
        }
        $slug = sanitize_title( $parent );
        $parent_key = 'product:' . $slug;

        $attributes = array();
        // Woo CSV variation rows put attribute values in the header columns only
        // if the export includes them; common exports include "Attribute N name"
        // and "Attribute N value(s)" columns.
        foreach ( $data as $column => $value ) {
            if ( preg_match( '/^Attribute\s+\d+\s+value/i', $column ) || preg_match( '/^Attribute\s+\d+$/', $column ) ) {
                if ( preg_match( '/^Attribute\s+(\d+)\s+name/i', $column ) ) {
                    continue;
                }
                // Not enough information alone; handled below for explicit columns.
            }
        }
        foreach ( $data as $column => $value ) {
            if ( preg_match( '/^Attribute\s+\d+\s+name/i', $column ) ) {
                $number = preg_match( '/(\d+)/', $column, $m ) ? $m[1] : '';
                $attr_value = isset( $data[ 'Attribute ' . $number . ' value(s)' ] ) ? $data[ 'Attribute ' . $number . ' value(s)' ] : '';
                if ( '' !== $attr_value ) {
                    $attributes[ trim( $value ) ] = $attr_value;
                }
            }
        }

        $variation = array(
            'sku'            => trim( $data['SKU'] ),
            'regular_price'  => trim( $data['Regular price'] ),
            'sale_price'     => trim( $data['Sale price'] ),
            'stock_status'   => '1' === trim( $data['In stock?'] ) ? 'instock' : 'outofstock',
            'attributes'     => $attributes,
            '_csv_source'    => $relative,
        );
        if ( '' !== trim( $data['Stock'] ) ) {
            $variation['stock_quantity'] = trim( $data['Stock'] );
        }
        $this->csv_variations[ $parent_key ][] = $variation;
    }

    private function csvRowToMetadata( $data ) {
        $metadata = array(
            'title'         => trim( $data['Name'] ),
            'name'          => trim( $data['Name'] ),
            'type'          => strtolower( trim( $data['Type'] ) ),
            'sku'           => trim( $data['SKU'] ),
            'status'        => '1' === trim( $data['Published'] ) ? 'publish' : 'draft',
            'featured'      => '1' === trim( $data['Is featured?'] ),
            'categories'    => trim( $data['Categories'] ),
            'tags'          => isset( $data['Tags'] ) ? trim( $data['Tags'] ) : '',
            'short_description' => isset( $data['Short description'] ) ? $data['Short description'] : '',
            'description'   => isset( $data['Description'] ) ? $data['Description'] : '',
            'images'        => isset( $data['Images'] ) ? trim( $data['Images'] ) : '',
            'regular_price' => isset( $data['Regular price'] ) ? trim( $data['Regular price'] ) : '',
            'sale_price'    => isset( $data['Sale price'] ) ? trim( $data['Sale price'] ) : '',
            'attributes'    => array(),
        );

        $visibility = isset( $data['Visibility in catalog'] ) ? trim( $data['Visibility in catalog'] ) : '';
        $map = array(
            'visible' => 'visible',
            'catalog' => 'catalog',
            'search'  => 'search',
            'hidden'  => 'hidden',
        );
        if ( isset( $map[ strtolower( $visibility ) ] ) ) {
            $metadata['catalog_visibility'] = $map[ strtolower( $visibility ) ];
        }

        $metadata['stock_status'] = isset( $data['In stock?'] ) && '1' === trim( $data['In stock?'] ) ? 'instock' : 'outofstock';
        if ( isset( $data['Stock'] ) && '' !== trim( $data['Stock'] ) ) {
            $metadata['stock_quantity'] = trim( $data['Stock'] );
            $metadata['manage_stock']   = true;
        }
        $backorders = isset( $data['Backorders allowed?'] ) ? trim( $data['Backorders allowed?'] ) : '';
        if ( '' === $backorders ) {
            $metadata['backorders'] = 'no';
        } elseif ( '1' === $backorders ) {
            $metadata['backorders'] = 'onbackorder';
        } else {
            $metadata['backorders'] = 'no';
        }
        if ( isset( $data['Allow customer reviews?'] ) && '1' === trim( $data['Allow customer reviews?'] ) ) {
            $metadata['reviews_allowed'] = true;
        }
        if ( isset( $data['Tax status'] ) && '' !== trim( $data['Tax status'] ) ) {
            $metadata['tax_status'] = trim( $data['Tax status'] );
        }
        if ( isset( $data['Sold individually?'] ) && '1' === trim( $data['Sold individually?'] ) ) {
            $metadata['sold_individually'] = true;
        }
        foreach ( array(
            'Weight (lbs)' => 'weight',
            'Length (in)'  => 'length',
            'Width (in)'   => 'width',
            'Height (in)'  => 'height',
            'Position'     => 'menu_order',
        ) as $column => $key ) {
            if ( isset( $data[ $column ] ) && '' !== trim( $data[ $column ] ) ) {
                $metadata[ $key ] = trim( $data[ $column ] );
            }
        }
        if ( isset( $data['External URL'] ) && '' !== trim( $data['External URL'] ) ) {
            $metadata['external_url'] = trim( $data['External URL'] );
        }
        if ( isset( $data['Button text'] ) && '' !== trim( $data['Button text'] ) ) {
            $metadata['button_text'] = trim( $data['Button text'] );
        }
        if ( isset( $data['Purchase note'] ) && '' !== trim( $data['Purchase note'] ) ) {
            $metadata['purchase_note'] = $data['Purchase note'];
        }
        return $metadata;
    }

    private function csvExportTime( $file ) {
        $base = basename( $file );
        if ( preg_match( '/export-(\d{1,2})-(\d{1,2})-(\d{4})/', $base, $m ) ) {
            $timestamp = gmmktime( 0, 0, 0, (int) $m[2], (int) $m[1], (int) $m[3] );
            if ( $timestamp ) {
                return (int) $timestamp;
            }
        }
        return (int) filemtime( $file );
    }

    private function loadMenus( $menu_files, $repo_path ) {
        $menus = array();
        foreach ( $menu_files as $file ) {
            $relative = ltrim( substr( $file, strlen( $repo_path ) ), '/' );
            $content  = file_get_contents( $file );
            if ( false === $content ) {
                $this->warn( 'Could not read menu file ' . $relative );
                continue;
            }
            if ( 'json' === strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
                $data = json_decode( $content, true );
            } else {
                $yaml = new GitSyncYamlParser();
                $data = $yaml->parse( $content );
            }
            if ( ! is_array( $data ) ) {
                $this->warn( 'Menu file ' . $relative . ' is not valid.' );
                continue;
            }
            $slug = isset( $data['slug'] ) ? sanitize_title( (string) $data['slug'] ) : sanitize_title( pathinfo( $file, PATHINFO_FILENAME ) );
            if ( '' === $slug ) {
                continue;
            }
            $menus[ 'menu:' . $slug ] = array(
                'type'        => 'menu',
                'source'      => 'menu:' . $slug,
                'slug'        => $slug,
                'title'       => isset( $data['name'] ) ? (string) $data['name'] : ucwords( str_replace( '-', ' ', $slug ) ),
                'locations'   => isset( $data['locations'] ) ? (array) $data['locations'] : array(),
                'items'       => isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array(),
                'metadata'    => $data,
                'source_path' => $relative,
                'dir'         => dirname( $file ),
                'media_dir'   => '',
                'origin'      => 'menu',
            );
        }
        return array_values( $menus );
    }
}
