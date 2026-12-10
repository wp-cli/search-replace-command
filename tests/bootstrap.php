<?php
/**
 * PHPUnit bootstrap file.
 */

// Load Composer autoloader.
$wpcli_search_autoloader = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( file_exists( $wpcli_search_autoloader ) ) {
	require_once $wpcli_search_autoloader;
}

if ( ! function_exists( 'esc_sql' ) ) {
	/**
	 * Minimal stand-in for WordPress' esc_sql(), which the quoting helpers rely on.
	 *
	 * @param string $data Value to escape.
	 * @return string Escaped value.
	 */
	function esc_sql( $data ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
		return addslashes( $data );
	}
}
