<?php
/** Inventory snapshot integration tests with the HTTP boundary mocked. */
namespace DealerInventory\Tests;

use DealerInventory\Crypto;
use DealerInventory\Repository;
use DealerInventory\Settings;
use DealerInventory\Sync;

final class SnapshotTest extends Test_Case {
	private array $pages = array();
	private array $warranty_pages = array();

	public function set_up(): void {
		parent::set_up();
		update_option( Settings::OPTION, array( 'seller_id' => 1, 'client_id' => 'test', 'client_secret' => Crypto::encrypt( 'test' ) ) );
		Settings::reset_cache();
		$this->store( array( $this->vehicle( 1 ), $this->vehicle( 2 ), $this->vehicle( 3 ) ) );
		update_option( 'dinv_sync_stats', array( 'version' => 17 ) );
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'respond' ), 10 );
		parent::tear_down();
	}

	public function respond( $pre, $args, $url ) {
		$status = 200;
		if ( str_contains( $url, '/oauth/token' ) ) {
			$body = array( 'access_token' => 'test-token' );
		} elseif ( str_contains( $url, '/listings/search' ) ) {
			$query = json_decode( $args['body'], true );
			$page = $query['pagination']['page'];
			$source = empty( $query['query']['hasWarrantyOnly'] ) ? $this->pages : $this->warranty_pages;
			$body = $source[ $page ] ?? $this->page( array(), 0, 0, true );
			if ( 204 === $body ) {
				$status = 204;
				$body = '';
			}
		} else {
			$body = array( 'id' => 1, 'name' => 'Test dealer' );
		}
		return array( 'headers' => array(), 'response' => array( 'code' => $status ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ) );
	}

	private function page( array $ids, int $total, int $pages, bool $last ): array {
		return array(
			'content' => array_map( static fn( $id ) => array( 'id' => $id ), $ids ),
			'totalElements' => $total, 'totalPages' => $pages, 'last' => $last,
		);
	}

	/** @dataProvider failed_writes */
	public function test_write_failure_keeps_public_ids_and_version( string $fail, int $batch ): void {
		global $wpdb;
		$this->pages = array( $this->page( range( 10, 29 ), 21, 2, false ), $this->page( array( 30 ), 21, 2, true ) );
		$seen = 0;
		$table = Repository::vehicles_table();
		$fault = static function ( $sql ) use ( $table, $fail, $batch, &$seen ) {
			$insert = str_starts_with( $sql, "INSERT INTO $table " );
			$publish = str_starts_with( $sql, "UPDATE \x60$table\x60 SET status=" );
			if ( ( 'insert' === $fail && $insert && ++$seen === $batch ) || ( 'publish' === $fail && $publish ) ) {
				return 'SELECT dinv_test_missing_column';
			}
			return $sql;
		};
		$actions = did_action( 'dinv_inventory_synced' );
		add_filter( 'query', $fault );
		$previous = $wpdb->suppress_errors();
		try {
			$result = Sync::run();
		} finally {
			$wpdb->suppress_errors( $previous );
			remove_filter( 'query', $fault );
		}
		$this->assertWPError( $result );
		$this->assertSame( 17, Sync::version() );
		$this->assertSame( $actions, did_action( 'dinv_inventory_synced' ) );
		$this->assertSame( array( '1', '2', '3' ), $wpdb->get_col( $wpdb->prepare( "SELECT external_id FROM %i WHERE status='active' ORDER BY external_id", $table ) ) );
	}

	public function failed_writes(): array {
		return array( 'full flush' => array( 'insert', 1 ), 'final flush' => array( 'insert', 2 ), 'visibility update' => array( 'publish', 0 ) );
	}

	/** @dataProvider malformed_pages */
	public function test_invalid_snapshot_preserves_stock( array $pages ): void {
		$this->pages = $pages;
		$this->assertWPError( Sync::run() );
		$this->assertSame( 17, Sync::version() );
		$this->assertSame( 3, Repository::count_active() );
		foreach ( array( 1, 2, 3 ) as $id ) {
			$this->assertNotNull( Repository::get_vehicle( $id ) );
		}
	}

	public function malformed_pages(): array {
		$valid = $this->page( array( 4 ), 1, 1, true );
		$first = $this->page( range( 4, 23 ), 21, 2, false );
		return array(
			'empty object' => array( array( '{}' ) ),
			'empty list' => array( array( '[]' ) ),
			'empty 204' => array( array( 204 ) ),
			'missing pagination' => array( array( array( 'content' => array() ) ) ),
			'object content' => array( array( '{"content":{},"last":true,"totalPages":0,"totalElements":0}' ) ),
			'string last' => array( array( array_merge( $valid, array( 'last' => 'true' ) ) ) ),
			'string total' => array( array( array_merge( $valid, array( 'totalElements' => '1' ) ) ) ),
			'string pages' => array( array( array_merge( $valid, array( 'totalPages' => '1' ) ) ) ),
			'negative id' => array( array( $this->page( array( -4 ), 1, 1, true ) ) ),
			'missing id' => array( array( array_merge( $valid, array( 'content' => array( array() ) ) ) ) ),
			'scalar row' => array( array( array_merge( $valid, array( 'content' => array( 4 ) ) ) ) ),
			'duplicate page ids' => array( array( $first, $this->page( array( 4 ), 21, 2, true ) ) ),
			'truncated last page' => array( array( $first, $this->page( array(), 21, 2, true ) ) ),
			'premature last' => array( array( array_merge( $first, array( 'last' => true ) ) ) ),
			'missing last' => array( array( array_merge( $valid, array( 'last' => false ) ) ) ),
			'changing total' => array( array( $first, $this->page( array( 24, 25 ), 22, 2, true ) ) ),
		);
	}

	public function test_valid_empty_snapshot_can_hide_stock(): void {
		$this->pages = array( $this->page( array(), 0, 0, true ) );
		$result = Sync::run();
		$this->assertIsArray( $result );
		$this->assertSame( 3, $result['deactivated'] );
		$this->assertSame( 0, Repository::count_active() );
	}

	public function test_bad_warranty_snapshot_keeps_previous_flags(): void {
		Repository::set_warranty_flags( 'default', array( 1 ) );
		$this->pages = array( $this->page( array( 1, 2, 3 ), 3, 1, true ) );
		$this->warranty_pages = array( $this->page( array( 2 ), 2, 1, true ) );
		$result = Sync::run();
		$this->assertFalse( $result['warranty_refreshed'] );
		$this->assertSame( 1, (int) Repository::get_vehicle( 1 )['has_warranty'] );
		$this->assertSame( 0, (int) Repository::get_vehicle( 2 )['has_warranty'] );
	}

	/** @dataProvider takeover_sites */
	public function test_lost_worker_cannot_overwrite_successor( string $stage, int $size ): void {
		$this->pages = array( $this->page( range( 1, $size ), $size, 1, true ) );
		if ( 'detail' === $stage ) {
			$options = get_option( Settings::OPTION );
			$options['sync_details'] = true;
			update_option( Settings::OPTION, $options );
			Settings::reset_cache();
		}
		$successor = null;
		$takeover = function ( $pre, $args, $url ) use ( $stage, &$successor ) {
			$warranty = is_string( $args['body'] ) && str_contains( $args['body'], 'hasWarrantyOnly' );
			$match = ( 'listings' === $stage && str_contains( $url, '/listings/search' ) && ! $warranty )
				|| ( 'seller' === $stage && str_contains( $url, '/sellers/' ) )
				|| ( 'warranty' === $stage && $warranty )
				|| ( 'detail' === $stage && str_contains( $url, '/public/v1/listings/' ) && ! str_contains( $url, '/search' ) );
			if ( $match && null === $successor ) {
				$lock = get_option( 'dinv_sync_lock' );
				$lock['expires_at'] = time() - 1;
				update_option( 'dinv_sync_lock', $lock );
				$successor = ( new \ReflectionMethod( Sync::class, 'acquire_lock' ) )->invoke( null );
				$this->store( array( $this->vehicle( 1 ) ), 'successor' );
				update_option( 'dinv_sync_stats', array( 'version' => 18, 'last_error' => '' ) );
			}
			return $pre;
		};
		$actions = did_action( 'dinv_inventory_synced' );
		add_filter( 'pre_http_request', $takeover, 9, 3 );
		try {
			$result = Sync::run();
			$this->assertIsString( $successor );
			$this->assertSame( 'successor', Repository::get_vehicle( 1 )['sync_batch'] );
			$this->assertWPError( $result );
			$this->assertSame( 'dinv_sync_lock_lost', $result->get_error_code() );
			$this->assertSame( array( 'version' => 18, 'last_error' => '' ), get_option( 'dinv_sync_stats' ) );
			$this->assertSame( $actions, did_action( 'dinv_inventory_synced' ) );
			$this->assertSame( $successor, get_option( 'dinv_sync_lock' )['token'] );
			$this->assertNotNull( Repository::get_vehicle( 3 ) );
		} finally {
			remove_filter( 'pre_http_request', $takeover, 9 );
			delete_option( 'dinv_sync_lock' );
		}
	}

	public function takeover_sites(): array {
		return array( 'full flush' => array( 'listings', 20 ), 'final flush' => array( 'listings', 3 ), 'seller' => array( 'seller', 3 ), 'warranty' => array( 'warranty', 3 ), 'detail' => array( 'detail', 3 ) );
	}

	/** @dataProvider fenced_writes */
	public function test_takeover_at_the_database_write( string $stage, int $occurrence = 1 ): void {
		global $wpdb;
		$table = Repository::vehicles_table();
		$this->pages = 'failure stats' === $stage ? array( '{}' ) : array( $this->page( range( 1, 20 ), 21, 2, false ), $this->page( array( 21 ), 21, 2, true ) );
		$this->warranty_pages = array( $this->page( array( 1, 2 ), 2, 1, true ) );
		$options = get_option( Settings::OPTION );
		$options['sync_details'] = true;
		update_option( Settings::OPTION, $options );
		Settings::reset_cache();
		update_option( 'dinv_seller_profile', array( 'name' => 'Before' ) );
		update_option( 'dinv_connection_status', 'pending' );

		$rows = static fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY external_id', $table ), ARRAY_A );
		$before = null;
		$successor = null;
		$actions = did_action( 'dinv_inventory_synced' );
		$takeover = function ( $sql ) use ( $table, $stage, &$occurrence, &$before, &$successor, $rows ) {
			if ( null !== $successor || ! preg_match( '/^(INSERT|UPDATE)\s/i', $sql ) ) {
				return $sql;
			}
			$query = str_replace( "\x60", '', $sql );
			$match = match ( $stage ) {
				'upsert' => str_starts_with( $query, "INSERT INTO $table " ),
				'visibility' => str_starts_with( $query, "UPDATE $table " ) && str_contains( $query, 'SET status=' ),
				'warranty reset', 'warranty set' => str_starts_with( $query, "UPDATE $table " ) && str_contains( $query, 'SET has_warranty=' . ( 'warranty set' === $stage ? '1' : '0' ) ),
				'detail' => str_starts_with( $query, "UPDATE $table " ) && str_contains( $query, 'SET detail_json' ),
				'seller' => str_contains( $query, "'dinv_seller_profile'" ),
				'success stats', 'failure stats' => str_contains( $query, "'dinv_sync_stats'" ),
				'status' => str_contains( $query, "'dinv_connection_status'" ),
			};
			if ( ! $match || 0 !== --$occurrence ) {
				return $sql;
			}

			// wpdb has prepared A's write but has not sent it to the database.
			$successor = 'acquiring';
			$lock = get_option( 'dinv_sync_lock' );
			$this->assertArrayHasKey( 'revision', $lock, 'A renewed before this write.' );
			$lock['expires_at'] = time() - 1;
			update_option( 'dinv_sync_lock', $lock );
			$successor = ( new \ReflectionMethod( Sync::class, 'acquire_lock' ) )->invoke( null );
			$this->assertIsString( $successor );
			$this->store( array( $this->vehicle( 1 ), $this->vehicle( 90 ) ), 'successor' );
			Repository::set_warranty_flags( 'default', array( 90 ) );
			Repository::store_details( 'default', 1, array( 'description' => 'Successor details' ) );
			update_option( 'dinv_seller_profile', array( 'name' => 'Successor' ) );
			update_option( 'dinv_sync_stats', array( 'version' => 18 ) );
			update_option( 'dinv_connection_status', 'successor' );
			$before = $rows();
			return $sql;
		};
		add_filter( 'query', $takeover );
		try {
			$result = Sync::run();
			$this->assertNotNull( $before, 'Takeover reached the intended SQL statement.' );
			$this->assertSame( $before, $rows(), 'The old worker changed vehicle rows after takeover.' );
			$this->assertSame( array( 'name' => 'Successor' ), get_option( 'dinv_seller_profile' ) );
			$this->assertSame( array( 'version' => 18 ), get_option( 'dinv_sync_stats' ) );
			$this->assertSame( 'successor', get_option( 'dinv_connection_status' ) );
			$this->assertSame( $actions, did_action( 'dinv_inventory_synced' ) );
			$this->assertSame( $successor, get_option( 'dinv_sync_lock' )['token'] );
			$this->assertWPError( $result );
			$this->assertSame( 'dinv_sync_lock_lost', $result->get_error_code() );
		} finally {
			remove_filter( 'query', $takeover );
			delete_option( 'dinv_sync_lock' );
		}
	}

	public function fenced_writes(): array {
		return array(
			'full flush' => array( 'upsert' ), 'final flush' => array( 'upsert', 2 ),
			'visibility' => array( 'visibility' ), 'warranty reset' => array( 'warranty reset' ),
			'warranty set' => array( 'warranty set' ), 'detail' => array( 'detail' ),
			'seller' => array( 'seller' ), 'success stats' => array( 'success stats' ),
			'failure stats' => array( 'failure stats' ), 'connection status' => array( 'status' ),
		);
	}

	public function test_delayed_cache_save_cannot_replace_the_warmed_generation(): void {
		// Reader A builds the old state and has not run its shutdown save yet.
		$this->assertSame( 3, Repository::active_total() );
		$class = new \ReflectionClass( Repository::class );
		$request = array_filter( $class->getStaticProperties(), static fn( $key ) => str_starts_with( $key, 'cache' ), ARRAY_FILTER_USE_KEY );
		$old_stats = get_option( 'dinv_sync_stats' );
		// The sync now publishes an empty snapshot and warms its cache.
		$this->assertIsArray( Sync::run() );
		$warm = get_option( Repository::CACHE_OPTION );
		foreach ( $request as $key => $value ) {
			$class->setStaticPropertyValue( $key, $value );
		}
		// An already-running request may still see its old alloptions snapshot.
		$stale = static fn() => $old_stats;
		add_filter( 'pre_option_dinv_sync_stats', $stale );
		try {
			Repository::save_public_cache();
		} finally {
			remove_filter( 'pre_option_dinv_sync_stats', $stale );
		}
		wp_cache_delete( Repository::CACHE_OPTION, 'options' );
		$this->assertSame( $warm, get_option( Repository::CACHE_OPTION ) );
		$this->assertSame( Sync::version(), $warm['generation'] );
		$this->assertSame( 0, $warm['data']['total'] );
		$this->assertSame( 0, Repository::active_total() );
	}

	public function test_sync_version_advances_even_in_the_same_second(): void {
		$previous = time() + 5;
		update_option( 'dinv_sync_stats', array( 'version' => $previous ) );
		$this->assertIsArray( Sync::run() );
		$this->assertGreaterThan( $previous, Sync::version() );
	}

	public function test_complete_snapshot_publishes_new_and_returning_vehicles(): void {
		Repository::deactivate_missing( 'default', 'sold' );
		$this->pages = array( $this->page( array( 1, 4 ), 2, 1, true ) );
		$result = Sync::run();
		$this->assertIsArray( $result );
		$this->assertSame( 2, $result['active'] );
		$this->assertSame( 0, $result['deactivated'] );
		$this->assertNotNull( Repository::get_vehicle( 1 ) );
		$this->assertNull( Repository::get_vehicle( 2 ) );
		$this->assertNotNull( Repository::get_vehicle( 4 ) );
	}

	public function test_empty_write_succeeds(): void {
		$this->assertTrue( Repository::upsert_rows( array(), 'empty' ) );
	}
}
