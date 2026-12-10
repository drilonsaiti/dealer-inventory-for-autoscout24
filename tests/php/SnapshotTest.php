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

	public function test_empty_write_succeeds(): void {
		$this->assertTrue( Repository::upsert_rows( array(), 'empty' ) );
	}
}
