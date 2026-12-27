<?php

use GitSync\GitSyncContentLoader;
use PHPUnit\Framework\TestCase;

class ContentLoaderTest extends TestCase {
    private function fixture() {
        return __DIR__ . '/fixtures/content';
    }

    public function test_loads_pages_posts_products_menus_and_csv_sources() {
        $loader = new GitSyncContentLoader();
        $result = $loader->load( $this->fixture() );

        $sources = array_column( $result['items'], 'type', 'source' );
        $this->assertArrayHasKey( 'page:about-test', $sources );
        $this->assertArrayHasKey( 'post:hello-test', $sources );
        $this->assertArrayHasKey( 'product:simple-test-product', $sources );
        $this->assertArrayHasKey( 'product:variable-test-product', $sources );
        $this->assertArrayHasKey( 'product:csv-only-product', $sources );
        $this->assertArrayHasKey( 'menu:primary', $sources );

        $this->assertSame( 'page', $sources['page:about-test'] );
        $this->assertSame( 'menu', $sources['menu:primary'] );

        $warnings = implode( "\n", $result['warnings'] );
        $this->assertStringContainsString( 'markdown product/2025-01-03-simple-test-product/index.md takes precedence', $warnings );
        $this->assertStringContainsString( 'has no SKU', $warnings );
        $this->assertStringContainsString( 'duplicates', $warnings );
    }

    public function test_product_frontmatter_keeps_html_description_and_local_media() {
        $loader = new GitSyncContentLoader();
        $result = $loader->load( $this->fixture() );
        $item = null;
        foreach ( $result['items'] as $candidate ) {
            if ( 'product:simple-test-product' === $candidate['source'] ) {
                $item = $candidate;
            }
        }
        $this->assertNotNull( $item );
        $this->assertSame( "Line one.\nLine two with <strong>HTML</strong>.", $item['metadata']['description'] );
        $this->assertSame( 'A short line with a comma, and a "quote".', $item['metadata']['short_description'] );
        $this->assertNotSame( '', $item['media_dir'] );
        $this->assertFileExists( $item['media_dir'] . '/sample.png' );
    }

    public function test_variable_product_has_variations_with_nested_attributes() {
        $loader = new GitSyncContentLoader();
        $result = $loader->load( $this->fixture() );
        $item = null;
        foreach ( $result['items'] as $candidate ) {
            if ( 'product:variable-test-product' === $candidate['source'] ) {
                $item = $candidate;
            }
        }
        $this->assertCount( 2, $item['metadata']['variations'] );
        $this->assertSame( 'VAR-1-S', $item['metadata']['variations'][0]['sku'] );
        $this->assertSame( 'Small', $item['metadata']['variations'][0]['attributes']['Size'] );
        $this->assertSame( '10', $item['metadata']['variations'][1]['sale_price'] );
    }

    public function test_csv_only_product_maps_woocommerce_columns() {
        $loader = new GitSyncContentLoader();
        $result = $loader->load( $this->fixture() );
        $item = null;
        foreach ( $result['items'] as $candidate ) {
            if ( 'product:csv-only-product' === $candidate['source'] ) {
                $item = $candidate;
            }
        }
        $this->assertSame( 'CSV Only Product', $item['title'] );
        $this->assertSame( '4.50', $item['metadata']['sale_price'] );
        $this->assertSame( '5.00', $item['metadata']['regular_price'] );
        $this->assertSame( '3', $item['metadata']['stock_quantity'] );
        $this->assertSame( 'publish', $item['metadata']['status'] );
    }
}
