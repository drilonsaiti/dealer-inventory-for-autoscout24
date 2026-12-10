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

	public function test_empty_write_succeeds(): void {
		$this->assertTrue( Repository::upsert_rows( array(), 'empty' ) );
	}
}
