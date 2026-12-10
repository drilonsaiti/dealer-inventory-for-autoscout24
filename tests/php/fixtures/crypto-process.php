<?php
/** Isolate the extension configuration and site keys from the parent PHP process. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
define( 'AUTH_KEY', 'synthetic-test-key-' . $argv[1] );
require dirname( __DIR__, 3 ) . '/includes/class-crypto.php';

use DealerInventory\Crypto;

switch ( $argv[2] ) {
	case 'encrypt':
		echo Crypto::encrypt( 'fixture secret' );
		break;
	case 'decrypt':
		echo Crypto::decrypt( stream_get_contents( STDIN ) );
		break;
	case 'unavailable':
		exit( ! Crypto::is_secure_storage_available() && '' === Crypto::encrypt( 'test' ) && '' === Crypto::decrypt( stream_get_contents( STDIN ) ) ? 0 : 1 );
	default:
		exit( 2 );
}
