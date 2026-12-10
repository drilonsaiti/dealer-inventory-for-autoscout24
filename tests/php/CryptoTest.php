<?php
/** Credential storage and precedence regressions. */
namespace DealerInventory\Tests;

use DealerInventory\Connection;
use DealerInventory\Crypto;
use DealerInventory\Settings;

final class CryptoTest extends Test_Case {
	private function child( string $key, string $action, string $input = '' ): string {
		$command = array( PHP_BINARY );
		if ( 'unavailable' === $action ) {
			array_push( $command, '-d', 'disable_functions=openssl_encrypt,openssl_decrypt' );
		}
		array_push( $command, __DIR__ . '/fixtures/crypto-process.php', $key, $action );
		$process = proc_open( $command, array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), STDERR ), $pipes );
		$this->assertIsResource( $process );
		fwrite( $pipes[0], $input );
		fclose( $pipes[0] );
		$value = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$this->assertSame( 0, proc_close( $process ) );
		return $value;
	}

	public function test_rotated_site_keys_and_unavailable_openssl(): void {
		$stored = $this->child( 'original', 'encrypt' );
		$this->assertStringStartsWith( 'dinvenc:', $stored );
		$this->assertSame( 'fixture secret', $this->child( 'original', 'decrypt', $stored ) );
		$this->assertSame( '', $this->child( 'rotated', 'decrypt', $stored ) );
		$this->assertSame( '', $this->child( 'original', 'unavailable', $stored ) );
	}

	public function test_tampering_fails_authentication(): void {
		$value = Crypto::encrypt( 'test secret' );
		list( $prefix, $encoded ) = explode( ':', $value, 2 );
		$raw = base64_decode( $encoded, true );
		foreach ( array( 0, 12, 28 ) as $offset ) {
			$changed = $raw;
			$changed[ $offset ] = chr( ord( $changed[ $offset ] ) ^ 1 );
			$this->assertSame( '', Crypto::decrypt( $prefix . ':' . base64_encode( $changed ) ) );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constants_take_precedence_over_saved_credentials(): void {
		update_option( Settings::OPTION, array( 'client_id' => 'saved', 'client_secret' => 'unreadable', 'seller_id' => 1 ) );
		define( 'DINV_CLIENT_ID', 'constant-id' );
		define( 'DINV_CLIENT_SECRET', 'constant-secret' );
		define( 'DINV_SELLER_ID', 92 );
		Settings::reset_cache();
		$connection = Connection::current();
		$this->assertSame( 'constant-id', $connection->client_id );
		$this->assertSame( 'constant-secret', $connection->client_secret );
		$this->assertSame( 92, $connection->seller_id );
		$this->assertFalse( $connection->secret_unreadable );
	}
}
