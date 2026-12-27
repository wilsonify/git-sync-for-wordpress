<?php
/**
 * Real WordPress + WooCommerce + PostgreSQL (pg4wp) integration scenarios.
 * Executed inside the WordPress image by tests/integration/run.sh.
 */

$passed = 0;
$failed = 0;

function check( $condition, $message ) {
    global $passed, $failed;
    if ( $condition ) {
        $passed++;
        echo "PASS: {$message}\n";
    } else {
        $failed++;
        echo "FAIL: {$message}\n";
    }
}

function sync_now( $repo_dir, $extra_env = array() ) {
    putenv( 'GITSYNC_REPO_DIR=' . $repo_dir );
    putenv( 'GITSYNC_NO_FETCH=1' );
    putenv( 'GITSYNC_REWRITE_ORIGINS=https://www.renewed-renaissance.com,https://shop.renewed-renaissance.com' );
    putenv( 'GITSYNC_DRY_RUN=0' );
    foreach ( $extra_env as $key => $value ) {
        putenv( $key . '=' . $value );
    }
    $options = array(
        'no_fetch'        => true,
        'repo'            => $repo_dir,
        'rewrite_origins' => 'https://www.renewed-renaissance.com,https://shop.renewed-renaissance.com',
        'dry_run'         => ! empty( $extra_env['GITSYNC_DRY_RUN'] ) && '1' === $extra_env['GITSYNC_DRY_RUN'],
    );
    return \GitSync\GitSyncContentSync::run( $options );
}

function find_post( $type, $slug ) {
    $posts = get_posts( array(
        'name'           => $slug,
        'post_type'      => $type,
        'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
        'posts_per_page' => 1,
    ) );
    return empty( $posts ) ? null : $posts[0];
}

function find_product( $slug ) {
    $post = find_post( 'product', $slug );
    return $post ? wc_get_product( $post->ID ) : null;
}

function remove_tree( $dir ) {
    if ( ! is_dir( $dir ) ) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $items as $item ) {
        if ( $item->isDir() ) {
            rmdir( $item->getPathname() );
        } else {
            unlink( $item->getPathname() );
        }
    }
    rmdir( $dir );
}

function copy_tree( $source, $destination ) {
    remove_tree( $destination );
    mkdir( $destination, 0777, true );
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ( $items as $item ) {
        $target = $destination . '/' . substr( $item->getPathname(), strlen( $source ) + 1 );
        if ( $item->isDir() ) {
            mkdir( $target, 0777, true );
        } else {
            copy( $item->getPathname(), $target );
        }
    }
}

$_SERVER['HTTP_HOST']   = 'gitsync.test';
$_SERVER['REQUEST_URI'] = '/';
require_once '/var/www/html/wp-load.php';

global $wpdb;
$version = $wpdb->db_version();
$pg_pid  = $wpdb->get_var( 'SELECT pg_backend_pid()' );
echo 'Database backend PID: ' . ( $pg_pid ? $pg_pid : 'unknown' ) . ' (compat version ' . $version . ")\n";
check( $pg_pid && (int) $pg_pid > 0, 'WordPress is running on PostgreSQL through pg4wp' );
check( class_exists( 'WC_Product' ), 'WooCommerce is active' );

$content_repo = '/opt/content';
$real_repo    = '/opt/real-content';

// Fixed site settings that the sync must never change.
update_option( 'blogname', 'Integration Shop' );
update_option( 'woocommerce_currency', 'USD' );

// Protected WooCommerce pages must keep their block content and options.
$shop_id = wp_insert_post( array(
    'post_type'    => 'page',
    'post_status'  => 'publish',
    'post_title'   => 'Shop',
    'post_name'    => 'shop',
    'post_content' => '<!-- wp:woocommerce/product-catalog -->KEEP-SHOP<!-- /wp:woocommerce/product-catalog -->',
) );
$cart_id = wp_insert_post( array(
    'post_type'    => 'page',
    'post_status'  => 'publish',
    'post_title'   => 'Cart',
    'post_name'    => 'cart',
    'post_content' => '<!-- wp:woocommerce/cart -->KEEP-CART<!-- /wp:woocommerce/cart -->',
) );
update_option( 'woocommerce_shop_page_id', $shop_id );
update_option( 'woocommerce_cart_page_id', $cart_id );
$options_before = array(
    'blogname'                => get_option( 'blogname' ),
    'woocommerce_currency'    => get_option( 'woocommerce_currency' ),
    'woocommerce_shop_page_id' => get_option( 'woocommerce_shop_page_id' ),
    'woocommerce_cart_page_id' => get_option( 'woocommerce_cart_page_id' ),
);

// ---------------------------------------------------------------------------
// 1. Dry run of the initial import changes nothing.
// ---------------------------------------------------------------------------
$dry = sync_now( $content_repo, array( 'GITSYNC_DRY_RUN' => '1' ) );
check( $dry['dry_run'] && $dry['stats']['would_create'] > 0, 'dry run reports content to create' );
check( null === find_post( 'page', 'about-test' ), 'dry run does not create the page' );
check( null === find_product( 'simple-test-product' ), 'dry run does not create the product' );
check( empty( $dry['errors'] ), 'dry run has no errors' );

// ---------------------------------------------------------------------------
// 2. Apply the fixture content.
// ---------------------------------------------------------------------------
$first = sync_now( $content_repo );
echo "First sync changes:\n  " . implode( "\n  ", $first['changes'] ) . "\n";
check( empty( $first['errors'] ), 'first sync has no errors' );
check( $first['stats']['created'] > 0, 'first sync creates content' );
check( $first['stats']['skipped'] === 0, 'first sync skips nothing new' );

$about = find_post( 'page', 'about-test' );
check( $about && 'About Test' === $about->post_title, 'page imported with title and slug' );
check( $about && false !== strpos( $about->post_content, 'http://gitsync.test/shop' ), 'page URL rewritten to current site' );
check( $about && false === strpos( $about->post_content, 'renewed-renaissance.com' ), 'old origin removed from page content' );

$post = find_post( 'post', 'hello-test' );
check( $post && 'Hello Test Post' === $post->post_title, 'post imported from date-prefixed directory' );
$post_categories = wp_get_post_terms( $post->ID, 'category', array( 'fields' => 'names' ) );
$post_tags       = wp_get_post_terms( $post->ID, 'post_tag', array( 'fields' => 'names' ) );
sort( $post_categories );
sort( $post_tags );
check( array( 'News', 'Notes' ) === $post_categories, 'post categories created' );
check( array( 'alpha', 'beta' ) === $post_tags, 'post tags created' );
check( false !== strpos( $post->post_content, '<strong>bold</strong>' ) && false !== strpos( $post->post_content, '<li>one</li>' ), 'markdown converted to HTML' );

$simple = find_product( 'simple-test-product' );
check( $simple && 'Simple Test Product' === $simple->get_name(), 'simple product created' );
check( $simple && 'SIMPLE-1' === $simple->get_sku(), 'simple product SKU stored' );
check( $simple && 10.0 === (float) $simple->get_regular_price() && 8.0 === (float) $simple->get_sale_price(), 'simple product prices stored' );
check( $simple && 'A short line with a comma, and a "quote".' === $simple->get_short_description(), 'short description with commas and quotes preserved' );
check( $simple && false !== strpos( $simple->get_description(), '<strong>HTML</strong>' ) && false !== strpos( $simple->get_description(), "\n" ), 'description escapes decoded' );
check( $simple && 'instock' === $simple->get_stock_status(), 'stock status stored' );
$categories = $simple ? $simple->get_category_ids() : array();
$prints = get_term_by( 'slug', 'prints', 'product_cat' );
$art    = get_term_by( 'slug', 'art', 'product_cat' );
check( $prints && $art && (int) $prints->parent === (int) $art->term_id, 'product category hierarchy created' );
check( $simple && in_array( (int) $prints->term_id, $categories, true ), 'product assigned to leaf category' );

$image_id = $simple ? (int) $simple->get_image_id() : 0;
check( $image_id > 0, 'product featured image attachment created' );
$image_file = $image_id ? get_attached_file( $image_id ) : '';
check( $image_file && file_exists( $image_file ), 'product image file exists in uploads' );
$guid = $image_id ? get_post_field( 'guid', $image_id ) : '';
check( false !== strpos( $guid, 'http://gitsync.test/wp-content/uploads/2025/01/sample.png' ), 'product image stored under product date path' );
check( $image_id && get_post_meta( $image_id, '_gitsync_media_source', true ) === 'media:simple-test-product/images/sample.png', 'attachment records managed media source' );

$variable = find_product( 'variable-test-product' );
check( $variable && 'variable' === $variable->get_type(), 'variable product type stored' );
$variation_ids = $variable ? $variable->get_children() : array();
check( count( $variation_ids ) === 2, 'two variations created' );
$variation_skus = array();
$variation_prices = array();
foreach ( $variation_ids as $variation_id ) {
    $variation = wc_get_product( $variation_id );
    $variation_skus[] = $variation->get_sku();
    $variation_prices[ $variation->get_sku() ] = array( (float) $variation->get_regular_price(), (float) $variation->get_sale_price() );
}
sort( $variation_skus );
check( array( 'VAR-1-L', 'VAR-1-S' ) === $variation_skus, 'variation SKUs stored' );
check( $variation_prices['VAR-1-S'] === array( 11.0, 0.0 ) && $variation_prices['VAR-1-L'] === array( 12.0, 10.0 ), 'variation prices stored' );

$csv_only = find_product( 'csv-only-product' );
check( $csv_only && 'CSV Only Product' === $csv_only->get_name(), 'CSV-only product created' );
check( $csv_only && 5.0 === (float) $csv_only->get_regular_price() && 4.5 === (float) $csv_only->get_sale_price(), 'CSV prices mapped' );
check( $csv_only && 3 === (int) $csv_only->get_stock_quantity(), 'CSV stock quantity mapped' );

$warning_text = implode( "\n", $first['warnings'] );
check( false !== strpos( $warning_text, 'markdown product/2025-01-03-simple-test-product/index.md takes precedence' ), 'warning reports markdown overriding CSV' );
check( false !== strpos( $warning_text, 'has no SKU' ), 'warning reports CSV rows without SKU' );
check( false !== strpos( $warning_text, 'duplicates' ), 'warning reports duplicate CSV exports' );
check( false !== strpos( $warning_text, 'Rewrote' ), 'warning reports URL rewrites' );

$cart = get_post( $cart_id );
$shop = get_post( $shop_id );
check( false !== strpos( $cart->post_content, 'KEEP-CART' ) && false !== strpos( $shop->post_content, 'KEEP-SHOP' ), 'protected WooCommerce page content untouched' );
$options_after = array(
    'blogname'                => get_option( 'blogname' ),
    'woocommerce_currency'    => get_option( 'woocommerce_currency' ),
    'woocommerce_shop_page_id' => get_option( 'woocommerce_shop_page_id' ),
    'woocommerce_cart_page_id' => get_option( 'woocommerce_cart_page_id' ),
);
check( $options_before === $options_after, 'site and WooCommerce options untouched' );

$menu = wp_get_nav_menu_object( 'primary' );
check( $menu && 'Primary Menu' === $menu->name, 'menu created from menu yaml' );
$menu_items = $menu ? wp_get_nav_menu_items( $menu->term_id ) : array();
check( is_array( $menu_items ) && count( $menu_items ) === 3, 'menu has three items' );
$menu_by_title = array();
foreach ( (array) $menu_items as $menu_item ) {
    $menu_by_title[ $menu_item->title ] = $menu_item;
}
check( isset( $menu_by_title['Home'], $menu_by_title['About'], $menu_by_title['External'] ), 'menu item titles resolved' );
check( isset( $menu_by_title['External'] ) && 'http://gitsync.test/faq' === $menu_by_title['External']->url, 'menu custom URL rewritten' );
check( isset( $menu_by_title['External'], $menu_by_title['About'] ) && (int) $menu_by_title['External']->menu_item_parent === (int) $menu_by_title['About']->ID, 'nested menu parent stored' );
$locations = get_theme_mod( 'nav_menu_locations', array() );
check( isset( $locations['primary'] ) && (int) $locations['primary'] === (int) $menu->term_id, 'menu location assigned' );

// ---------------------------------------------------------------------------
// 3. Second run is idempotent.
// ---------------------------------------------------------------------------
$modified_before = get_post_field( 'post_modified', $about->ID );
$product_modified_before = get_post_field( 'post_modified', $simple->get_id() );
$attachment_count_before = count( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
$second = sync_now( $content_repo );
echo "Second sync changes:\n  " . implode( "\n  ", $second['changes'] ) . "\n";
check( 0 === $second['stats']['created'] && 0 === $second['stats']['updated'] && 0 === $second['stats']['deleted'], 'second run reports zero changes' );
check( empty( $second['changes'] ), 'second run lists no changes' );
check( empty( $second['errors'] ), 'second run has no errors' );
check( get_post_field( 'post_modified', $about->ID ) === $modified_before, 'page not rewritten on second run' );
check( get_post_field( 'post_modified', $simple->get_id() ) === $product_modified_before, 'product not rewritten on second run' );
$attachment_count_after = count( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
check( $attachment_count_after === $attachment_count_before, 'media not duplicated on second run' );
$menu_items_after = $menu ? wp_get_nav_menu_items( $menu->term_id ) : array();
check( count( $menu_items_after ) === count( $menu_items ), 'menu items not duplicated on second run' );

// ---------------------------------------------------------------------------
// 4. Dry run reports changes without writing.
// ---------------------------------------------------------------------------
$about_file = $content_repo . '/page/2025-01-01-about-test/index.md';
$about_md   = file_get_contents( $about_file );
file_put_contents( $about_file, str_replace( 'Welcome to', 'Updated welcome to', $about_md ) );
$product_file = $content_repo . '/product/2025-01-03-simple-test-product/index.md';
$product_md   = file_get_contents( $product_file );
file_put_contents( $product_file, str_replace( array( 'regular_price: "10"', 'Line two with' ), array( 'regular_price: "12"', 'Updated line two with' ), $product_md ) );
mkdir( $content_repo . '/page/2025-05-05-new-page', 0777, true );
file_put_contents( $content_repo . '/page/2025-05-05-new-page/index.md', "---\ntitle: \"New Page\"\ndate: \"2025-05-05\"\n---\n\nNew page body.\n" );
remove_tree( $content_repo . '/post/2025-01-02-hello-test' );

$dry2 = sync_now( $content_repo, array( 'GITSYNC_DRY_RUN' => '1' ) );
check( $dry2['stats']['would_update'] >= 2, 'dry run reports would_update for page and product' );
check( $dry2['stats']['would_create'] >= 1, 'dry run reports would_create for new page' );
check( $dry2['stats']['would_delete'] >= 1, 'dry run reports would_delete for removed post' );
check( false === strpos( get_post_field( 'post_content', $about->ID ), 'Updated welcome' ), 'dry run leaves page content unchanged' );
check( null === find_product( 'simple-test-product' ) || 10.0 === (float) find_product( 'simple-test-product' )->get_regular_price(), 'dry run leaves product price unchanged' );
check( null === find_post( 'page', 'new-page' ), 'dry run does not create new page' );
check( null !== find_post( 'post', 'hello-test' ), 'dry run does not delete post' );

// ---------------------------------------------------------------------------
// 5. Apply updates, additions and deletions.
// ---------------------------------------------------------------------------
$third = sync_now( $content_repo );
echo "Third sync changes:\n  " . implode( "\n  ", $third['changes'] ) . "\n";
check( empty( $third['errors'] ), 'update sync has no errors' );
$about_updated = get_post( $about->ID );
check( false !== strpos( $about_updated->post_content, 'Updated welcome' ), 'page content updated' );
$simple_updated = find_product( 'simple-test-product' );
check( $simple_updated && 12.0 === (float) $simple_updated->get_regular_price(), 'product price updated' );
check( $simple_updated && false !== strpos( $simple_updated->get_description( 'edit' ), 'Updated line two with' ), 'product description updated' );
$new_page = find_post( 'page', 'new-page' );
check( $new_page && 'New Page' === $new_page->post_title && 'new-page' === $new_page->post_name, 'new page created with date stripped from slug' );
check( null === get_post( $post->ID ), 'removed post deleted from WordPress' );
check( null !== find_post( 'page', 'about-test' ), 'unrelated page kept' );

// ---------------------------------------------------------------------------
// 6. Removing a product deletes its managed media; a markdown product with
//    CSV fallback behaves as documented.
// ---------------------------------------------------------------------------
$simple_attachment_id = $simple_updated ? (int) $simple_updated->get_image_id() : 0;
$simple_attachment_file = $simple_attachment_id ? get_attached_file( $simple_attachment_id ) : '';
remove_tree( $content_repo . '/product/2025-01-03-simple-test-product' );
$csv_file = $content_repo . '/product/wc-product-export-13-2-2025-120000.csv';
$csv_lines = file( $csv_file, FILE_IGNORE_NEW_LINES );
$csv_lines = array_values( array_filter( $csv_lines, function ( $line ) {
    return false === strpos( $line, 'Simple Test Product' );
} ) );
file_put_contents( $csv_file, implode( "\n", $csv_lines ) . "\n" );

$fourth = sync_now( $content_repo );
check( empty( $fourth['errors'] ), 'delete sync has no errors' );
check( null === find_post( 'product', 'simple-test-product' ), 'removed product deleted' );
check( $simple_attachment_id > 0 && null === get_post( $simple_attachment_id ), 'managed attachment deleted with product' );
check( '' === $simple_attachment_file || ! file_exists( $simple_attachment_file ), 'managed image file removed from uploads' );
check( null !== find_post( 'product', 'csv-only-product' ), 'other CSV product still present' );

// ---------------------------------------------------------------------------
// 7. Real renewed-renaissance-content repository (optional sibling checkout).
// ---------------------------------------------------------------------------
if ( '1' === getenv( 'REAL_CONTENT_AVAILABLE' ) && is_dir( $real_repo ) ) {
    copy_tree( $real_repo, '/tmp/real-content-copy' );
    $real = sync_now( '/tmp/real-content-copy' );
    echo "Real content summary:\n  " . implode( "\n  ", array_slice( $real['changes'], 0, 20 ) ) . "\n";
    check( empty( $real['errors'] ), 'real content sync has no errors' );

    $real_about = find_post( 'page', 'about' );
    check( $real_about && 'About' === $real_about->post_title, 'real About page uses slug about' );
    check( $real_about && false !== strpos( $real_about->post_content, 'http://gitsync.test' ) && false === strpos( $real_about->post_content, 'shop.renewed-renaissance.com' ), 'real page links rewritten to current host' );
    $real_faq = find_post( 'page', 'faqs' );
    check( $real_faq && false !== strpos( $real_faq->post_content, 'tax-deductible' ), 'real FAQs page imported' );
    $real_terms = find_post( 'page', 'terms-and-conditions' );
    check( $real_terms && false !== strpos( $real_terms->post_content, 'SECTION 1 - ONLINE STORE TERMS' ), 'real Terms page imported' );
    check( false !== strpos( $real_terms->post_content, '<h2>' ), 'real Terms markdown headings converted' );
    $real_sample = find_post( 'page', 'sample-page' );
    check( $real_sample && false !== strpos( $real_sample->post_content, 'example page' ), 'real Sample Page imported' );

    $real_cart = get_post( $cart_id );
    check( false !== strpos( $real_cart->post_content, 'KEEP-CART' ), 'real content leaves protected cart page untouched' );

    $real_hello = find_post( 'post', 'hello-world' );
    $hello_count = count( get_posts( array( 'post_type' => 'post', 'name' => 'hello-world', 'post_status' => 'any', 'posts_per_page' => -1 ) ) );
    check( 1 === $hello_count && $real_hello && false !== strpos( $real_hello->post_title, 'Welcome to Renewed Renaissance' ), 'real hello-world post updated without duplicate' );

    $expected_products = array(
        'eternal-flight-handcrafted-origami-crane-print' => array( 'Ete/pri/4in', 100.0, 80.0 ),
        'ethereal-drift-handcrafted-jellyfish-print'     => array( 'Eth/pri/9in', 150.0, 90.0 ),
        'elegant-bloom-hand-printed-dahlia-print'        => array( 'Ele/pri/6in', 200.0, 180.0 ),
    );
    foreach ( $expected_products as $slug => $expected ) {
        $product = find_product( $slug );
        check( $product && $expected[0] === $product->get_sku(), 'real product SKU: ' . $slug );
        check( $product && $expected[1] === (float) $product->get_regular_price() && $expected[2] === (float) $product->get_sale_price(), 'real product prices: ' . $slug );
        $pid = $product ? $product->get_image_id() : 0;
        $pfile = $pid ? get_attached_file( $pid ) : '';
        check( $pid > 0 && $pfile && file_exists( $pfile ), 'real product image imported: ' . $slug );
    }
    $real_warnings = implode( "\n", $real['warnings'] );
    check( false !== strpos( $real_warnings, 'takes precedence' ), 'real sync reports CSV rows overridden by markdown' );
    check( false !== strpos( $real_warnings, 'has no SKU' ), 'real sync reports empty CSV SKUs' );
    check( false !== strpos( $real_warnings, 'Skipped protected WooCommerce page' ), 'real sync reports protected pages skipped' );

    $second_real = sync_now( '/tmp/real-content-copy' );
    if ( ! empty( $second_real['changes'] ) ) {
        echo "Real content second sync changes:\n  " . implode( "\n  ", $second_real['changes'] ) . "\n";
    }
    check( 0 === $second_real['stats']['created'] && 0 === $second_real['stats']['updated'] && 0 === $second_real['stats']['deleted'], 'real content second run is idempotent' );
    check( empty( $second_real['errors'] ), 'real content second run has no errors' );

    $options_after_real = array(
        'blogname'                => get_option( 'blogname' ),
        'woocommerce_currency'    => get_option( 'woocommerce_currency' ),
        'woocommerce_shop_page_id' => get_option( 'woocommerce_shop_page_id' ),
        'woocommerce_cart_page_id' => get_option( 'woocommerce_cart_page_id' ),
    );
    check( $options_before === $options_after_real, 'real content sync leaves site options untouched' );
} else {
    echo "SKIP: real content repository checks (sibling checkout not found)\n";
}

echo "\nIntegration result: {$passed} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );
