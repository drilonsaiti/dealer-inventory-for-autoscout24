<?php
/** Exercise the real formatter with PHP's optional extensions disabled. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( class_exists( 'NumberFormatter' ) ) {
	throw new RuntimeException( 'Run this test with php -n.' );
}
define( 'ABSPATH', __DIR__ );
function apply_filters( $hook, $value ) {
	return $value;
}
function number_format_i18n( $value, $decimals = 0 ) {
	return number_format( $value, $decimals, '.', "'" );
}
require dirname( __DIR__, 3 ) . '/includes/class-format.php';

$checks = array(
	'price'   => static fn() => "CHF\u{00A0}25'000" === \DealerInventory\Format::price( 25000, 'chf' ),
	'integer' => static fn() => "25'000" === \DealerInventory\Format::integer( 25000 ),
);
$failed = false;
foreach ( $checks as $name => $check ) {
	try {
		if ( ! $check() ) {
			throw new RuntimeException( 'Incorrect WordPress fallback output' );
		}
	} catch ( Throwable $error ) {
		fwrite( STDERR, $name . ': ' . $error->getMessage() . PHP_EOL );
		$failed = true;
	}
}
exit( $failed ? 1 : 0 );
