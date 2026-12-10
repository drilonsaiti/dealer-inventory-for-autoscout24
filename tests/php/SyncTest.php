<?php
/**
 * Synchronization lock ownership.
 *
 * @package DealerInventory
 */

namespace DealerInventory\Tests;

use DealerInventory\Sync;

/**
 * @covers \DealerInventory\Sync
 */
class SyncTest extends Test_Case {

	public function test_concurrent_first_acquisition_keeps_the_first_owner(): void {
		$winner = null;
		$acquire = new \ReflectionMethod( Sync::class, 'acquire_lock' );
		$racer = static function ( $sql ) use ( &$winner, $acquire ) {
			if ( null === $winner && str_starts_with( $sql, 'INSERT' ) && str_contains( $sql, "'dinv_sync_lock'" ) ) {
				$winner = 'acquiring';
				$winner = $acquire->invoke( null );
			}
			return $sql;
		};
		add_filter( 'query', $racer );
		try {
			$loser = $acquire->invoke( null );
			$this->assertIsString( $winner );
			$this->assertSame( $winner, get_option( 'dinv_sync_lock' )['token'] );
			$this->assertWPError( $loser );
			$this->assertSame( 'dinv_sync_locked', $loser->get_error_code() );
		} finally {
			remove_filter( 'query', $racer );
			delete_option( 'dinv_sync_lock' );
		}
	}

	public function test_repeated_renewals_at_the_same_time_succeed(): void {
		$clock = 1700000000;
		$token = 'same-second-owner';
		$option = 'dinv_sync_lock';
		$expires = $clock + 10 * MINUTE_IN_SECONDS;
		update_option( $option, array( 'token' => $token, 'expires_at' => $expires ), false );
		$refresh = new \ReflectionMethod( Sync::class, 'refresh_lock' );
		try {
			for ( $i = 0; $i < 3; ++$i ) {
				$this->assertInstanceOf( \DealerInventory\Sync_Lease::class, $refresh->invoke( null, $token, $clock ) );
				$this->assertSame( $expires, get_option( $option )['expires_at'] );
			}
		} finally {
			delete_option( $option );
		}
	}

	public function test_expired_revision_cannot_write_even_before_a_successor_arrives(): void {
		$token = 'expired-owner';
		update_option( 'dinv_sync_lock', array( 'token' => $token, 'expires_at' => 1700000000 ), false );
		$lease = ( new \ReflectionMethod( Sync::class, 'refresh_lock' ) )->invoke( null, $token, 1700000000 );
		try {
			$this->assertInstanceOf( \DealerInventory\Sync_Lease::class, $lease );
			$this->expectException( \DealerInventory\Sync_Lock_Lost::class );
			\DealerInventory\Repository::upsert_rows( array( $this->vehicle( 99 ) ), 'expired', true, $lease );
		} finally {
			$this->assertNull( \DealerInventory\Repository::get_vehicle( 99, false ) );
			delete_option( 'dinv_sync_lock' );
		}
	}

	public function test_release_does_not_delete_a_successor_acquired_after_read(): void {
		global $wpdb;
		$lock = 'dinv_sync_lock';
		update_option( $lock, array( 'token' => 'old', 'expires_at' => time() + 600 ), false );
		$raced = false;
		$takeover = static function ( $sql ) use ( $wpdb, $lock, &$raced ) {
			if ( ! $raced && str_starts_with( $sql, 'DELETE FROM' ) && str_contains( $sql, $lock ) ) {
				$raced = true;
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'token' => 'new', 'expires_at' => time() + 600 ) ) ), array( 'option_name' => $lock ) );
			}
			return $sql;
		};
		add_filter( 'query', $takeover );
		try {
			( new \ReflectionMethod( Sync::class, 'release_lock' ) )->invoke( null, 'old' );
			$this->assertTrue( $raced );
			$this->assertSame( 'new', get_option( $lock )['token'] ?? null );
		} finally {
			remove_filter( 'query', $takeover );
			delete_option( $lock );
		}
	}

	public function test_lock_refresh_does_not_overwrite_a_concurrent_takeover(): void {
		global $wpdb;

		$lock_option = 'dinv_sync_lock';
		delete_option( $lock_option );

		$acquire = new \ReflectionMethod( Sync::class, 'acquire_lock' );
		$token = $acquire->invoke( null );
		$this->assertIsString( $token );

		$raced = false;
		$simulate_takeover = static function ( string $query ) use ( &$raced, $wpdb, $lock_option ): string {
			if ( ! $raced && str_starts_with( $query, "UPDATE {$wpdb->options} SET option_value" ) ) {
				$raced = true;
				$wpdb->update(
					$wpdb->options,
					array( 'option_value' => maybe_serialize( array( 'token' => 'new-owner', 'expires_at' => time() + 600 ) ) ),
					array( 'option_name' => $lock_option ),
					array( '%s' ),
					array( '%s' )
				);
			}
			return $query;
		};
		add_filter( 'query', $simulate_takeover );

		try {
			$refresh = new \ReflectionMethod( Sync::class, 'refresh_lock' );

			$this->assertFalse( $refresh->invoke( null, $token ) );
			$this->assertTrue( $raced, 'The simulated takeover ran between the lock read and update.' );
			$this->assertSame( 'new-owner', get_option( $lock_option )['token'] );
		} finally {
			remove_filter( 'query', $simulate_takeover );
			delete_option( $lock_option );
		}
	}
}
