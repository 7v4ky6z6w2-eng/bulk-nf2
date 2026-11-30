<?php
/**
 * Plugin Name: Catalog Export
 * Description: One-click export of the published product catalog (SKU, name, prices, stock, category, photo links) as CSV or JSON, with an optional zip of the photos. WooCommerce > Catalog Export.
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'admin_menu', function () {
    add_submenu_page( 'woocommerce', 'Catalog Export', 'Catalog Export', 'manage_woocommerce',
        'catalog-export', 'cex_render_page' );
} );

function cex_render_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
    ?>
    <div class="wrap" style="max-width:720px">
        <h1>Catalog Export</h1>
        <p>Download every <strong>published</strong> product with its reference (SKU), name, prices, stock, category and photo links. Send the file to your partner &mdash; it opens in Excel.</p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="cex_download">
            <?php wp_nonce_field( 'cex_download' ); ?>
            <table class="form-table">
                <tr><th>Format</th><td>
                    <select name="format">
                        <option value="csv">Excel / CSV (.csv)</option>
                        <option value="json">JSON (for developers)</option>
                        <option value="zip">Photos only (.zip, files named by SKU)</option>
                    </select></td></tr>
                <tr><th>Options</th><td>
                    <label><input type="checkbox" name="only_photos" value="1" checked> Only products that have a photo</label><br>
                    <label><input type="checkbox" name="in_stock" value="1"> Only products in stock</label>
                </td></tr>
            </table>
            <?php submit_button( 'Download catalog' ); ?>
        </form>
        <p style="color:#666">Large catalogs can take a minute &mdash; keep the page open until the download starts.</p>
    </div>
    <?php
}

add_action( 'admin_post_cex_download', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Not allowed.' ); }
    check_admin_referer( 'cex_download' );
    if ( ! function_exists( 'wc_get_products' ) ) { wp_die( 'WooCommerce is required.' ); }

    @set_time_limit( 0 );
    @ini_set( 'memory_limit', '512M' );
    $format      = isset( $_POST['format'] ) ? sanitize_key( $_POST['format'] ) : 'csv';
    $only_photos = ! empty( $_POST['only_photos'] );
    $in_stock    = ! empty( $_POST['in_stock'] );

    $rows = array();
    $page = 1;
    do {
        $products = wc_get_products( array(
            'status' => 'publish', 'limit' => 200, 'page' => $page,
            'orderby' => 'ID', 'order' => 'ASC', 'type' => array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ),
        ) );
        foreach ( $products as $p ) {
            if ( $p->is_type( 'variation' ) ) { continue; }
            $image_ids = array_filter( array_merge( array( $p->get_image_id() ), $p->get_gallery_image_ids() ) );
            if ( $only_photos && ! $image_ids ) { continue; }
            if ( $in_stock && ! $p->is_in_stock() ) { continue; }
            $urls = array();
            foreach ( $image_ids as $id ) {
                $u = wp_get_attachment_url( $id );
                if ( $u ) { $urls[ $id ] = $u; }
            }
            $cats = wp_get_post_terms( $p->get_id(), 'product_cat', array( 'fields' => 'names' ) );
            $first = $urls ? reset( $urls ) : '';
            $rows[] = array(
                'sku'              => $p->get_sku(),
                'name'             => $p->get_name(),
                'regular_price'    => $p->get_regular_price(),
                'sale_price'       => $p->get_sale_price(),
                'price'            => $p->get_price(),
                'stock_quantity'   => $p->managing_stock() ? $p->get_stock_quantity() : '',
                'stock_status'     => $p->get_stock_status(),
                'category'         => is_wp_error( $cats ) ? '' : implode( ', ', $cats ),
                'product_url'      => get_permalink( $p->get_id() ),
                'image_url'        => $first,
                'extra_image_urls' => implode( ' | ', array_slice( array_values( $urls ), 1 ) ),
                '_image_id'        => $image_ids ? reset( $image_ids ) : 0,
            );
        }
        $page++;
    } while ( count( $products ) === 200 );

    $stamp = gmdate( 'Y-m-d' );
    if ( 'zip' === $format ) {
        if ( ! class_exists( 'ZipArchive' ) ) { wp_die( 'Your server has no zip support (ZipArchive).' ); }
        $tmp = wp_tempnam( 'catalog-photos' );
        $zip = new ZipArchive();
        $zip->open( $tmp, ZipArchive::OVERWRITE );
        $used = array();
        foreach ( $rows as $i => $r ) {
            $file = $r['_image_id'] ? get_attached_file( $r['_image_id'] ) : '';
            if ( ! $file || ! is_readable( $file ) ) { continue; }
            $base = preg_replace( '/[^A-Za-z0-9._-]+/', '_', $r['sku'] ?: 'product-' . $i );
            $name = $base . '.' . pathinfo( $file, PATHINFO_EXTENSION );
            if ( isset( $used[ $name ] ) ) { $name = $base . '-' . $i . '.' . pathinfo( $file, PATHINFO_EXTENSION ); }
            $used[ $name ] = true;
            $zip->addFile( $file, $name );
        }
        $zip->close();
        header( 'Content-Type: application/zip' );
        header( "Content-Disposition: attachment; filename=catalog-photos-$stamp.zip" );
        header( 'Content-Length: ' . filesize( $tmp ) );
        readfile( $tmp );
        @unlink( $tmp );
        exit;
    }

    foreach ( $rows as &$r ) { unset( $r['_image_id'] ); }
    unset( $r );

    if ( 'json' === $format ) {
        header( 'Content-Type: application/json; charset=utf-8' );
        header( "Content-Disposition: attachment; filename=catalog-$stamp.json" );
        echo wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        exit;
    }

    header( 'Content-Type: text/csv; charset=utf-8' );
    header( "Content-Disposition: attachment; filename=catalog-$stamp.csv" );
    $out = fopen( 'php://output', 'w' );
    fwrite( $out, "\xEF\xBB\xBF" ); // BOM so Excel reads Arabic/French correctly
    fputcsv( $out, array_keys( $rows ? $rows[0] : array_flip( array(
        'sku', 'name', 'regular_price', 'sale_price', 'price', 'stock_quantity', 'stock_status',
        'category', 'product_url', 'image_url', 'extra_image_urls' ) ) ) );
    foreach ( $rows as $r ) { fputcsv( $out, $r ); }
    fclose( $out );
    exit;
} );
