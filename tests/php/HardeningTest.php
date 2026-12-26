<?php
/**
 * Regression tests for the 1.1.1 audit.
 *
 * @package DealerInventory
 */

namespace DealerInventory\Tests;

use DealerInventory\Connection;
use DealerInventory\Crypto;
use DealerInventory\Design;
use DealerInventory\Detail;
use DealerInventory\Format;
use DealerInventory\Repository;
use DealerInventory\Rest;
use DealerInventory\Settings;
use DealerInventory\Shortcode;
use DealerInventory\Sync;
use DealerInventory\Vehicle;

/**
 * Runs complete synchronizations against a fake AutoScout24 API.
 */
class HardeningTest extends Test_Case {

	/**
	 * Number of vehicles the fake API has.
	 *
	 * @var int
	 */
	private int $stock = 5;

	/**
	 * Changes a search response: callable( array $response ): mixed.
	 *
	 * @var callable|null
	 */
	private $search_response = null;

	/**
	 * Detail requests per listing id.
	 *
	 * @var array<int, int>
	 */
	private array $detail_requests = array();

	/**
	 * Listing ids whose detail request answers with this HTTP status.
	 *
	 * @var array<int, int>
	 */
	private array $detail_status = array();

	public function set_up(): void {
		parent::set_up();
		delete_option( 'dinv_sync_lock' );
		Settings::save(
			array(
				'client_id'     => 'id',
				'client_secret' => 'top-secret',
				'seller_id'     => '7',
				'sync_warranty' => '0',
			)
		);
		add_filter( 'pre_http_request', array( $this, 'fake_api' ), 10, 3 );
	}

	/**
	 * Fake API.
	 *
	 * @param mixed  $pre  Short circuit value.
	 * @param array  $args Request.
	 * @param string $url  URL.
	 */
	public function fake_api( $pre, array $args, string $url ): array {
		$json = static fn( $data, int $status = 200 ): array => array(
			'headers'  => array(),
			'body'     => is_string( $data ) ? $data : (string) wp_json_encode( $data ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		if ( str_contains( $url, '/oauth/token' ) ) {
			return $json( array( 'access_token' => 'token', 'expires_in' => 3600 ) );
		}
		if ( str_contains( $url, '/sellers/' ) ) {
			return $json( array( 'name' => 'Garage' ) );
		}
		if ( str_contains( $url, '/listings/search' ) ) {
			$page  = json_decode( $args['body'], true )['pagination'];
			$ids   = $this->stock ? range( 1, $this->stock ) : array();
			$pages = (int) ceil( $this->stock / $page['size'] );
			$data  = array(
				'content'    => array_map(
					static fn( int $id ): array => array(
						'id'              => $id,
						'make'            => array( 'key' => 'bmw', 'name' => 'BMW' ),
						'model'           => array( 'key' => 'x5', 'name' => 'X5' ),
						'versionFullName' => 'X5 No ' . $id,
						'price'           => 1000 * $id,
					),
					array_slice( $ids, $page['page'] * $page['size'], $page['size'] )
				),
				'totalPages' => $pages,
				'last'       => $page['page'] + 1 >= $pages,
			);
			return $json( $this->search_response ? ( $this->search_response )( $data ) : $data );
		}
		if ( preg_match( '#/listings/(\d+)(/equipment)?#', $url, $match ) ) {
			if ( isset( $match[2] ) ) {
				return $json( array( 'standard' => array( array( 'name' => 'Navigation' ) ) ) );
			}
			$id                           = (int) $match[1];
			$this->detail_requests[ $id ] = ( $this->detail_requests[ $id ] ?? 0 ) + 1;
			return $json( array( 'description' => '<p>Text</p>' ), $this->detail_status[ $id ] ?? 200 );
		}
		return $json( array(), 500 );
	}

	/**
	 * Two lock refreshes within one second used to look like a lost lock, so
	 * stocks of exactly 20, 40, 60 … vehicles could never be synchronized.
	 *
	 * @dataProvider stock_sizes
	 *
	 * @param int $stock Vehicles.
	 */
	public function test_every_stock_size_synchronizes( int $stock ): void {
		$this->stock = $stock;
		$result      = Sync::run();
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $stock, $result['active'] );
		$this->assertIsArray( Sync::run(), 'A second run right after the first one works too.' );
	}

	/**
	 * Stock sizes around the page size of the API.
	 */
	public function stock_sizes(): array {
		return array( array( 1 ), array( 19 ), array( 20 ), array( 21 ), array( 40 ), array( 60 ) );
	}

	/**
	 * A successful answer without a listing array is not "no vehicles".
	 *
	 * @dataProvider broken_responses
	 *
	 * @param mixed $broken Response.
	 */
	public function test_incomplete_answer_hides_no_vehicles( $broken ): void {
		Sync::run();
		$this->search_response = static fn() => $broken;

		$this->assertWPError( Sync::run() );
		$this->assertSame( 5, Repository::count_active() );
	}

	/**
	 * Answers with HTTP status 200 that contain no listing array.
	 */
	public function broken_responses(): array {
		return array(
			'empty body'  => array( '' ),
			'other json'  => array( array( 'message' => 'maintenance' ) ),
			'null'        => array( array( 'content' => null, 'last' => true ) ),
		);
	}

	public function test_empty_stock_is_accepted(): void {
		Sync::run();
		$this->stock = 0;
		$this->assertIsArray( Sync::run() );
		$this->assertSame( 0, Repository::count_active() );
	}

	public function test_all_pages_are_read_without_the_last_flag(): void {
		$this->stock           = 45;
		$this->search_response = static function ( array $data ): array {
			unset( $data['last'] );
			return $data;
		};
		$this->assertSame( 45, Sync::run()['active'] );

		$this->search_response = static function ( array $data ): array {
			unset( $data['last'], $data['totalPages'] );
			return $data;
		};
		$this->assertSame( 45, Sync::run()['active'] );
	}

	public function test_failed_database_write_hides_no_vehicles(): void {
		Sync::run();
		$this->assertSame( 5, Repository::count_active() );

		global $wpdb;
		$break = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO ' . Repository::vehicles_table() ) ? 'INSERT INTO nope' : $query;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		$result   = Sync::run();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertWPError( $result );
		$this->assertSame( 'dinv_sync_write_failed', $result->get_error_code() );
		$this->assertSame( 5, Repository::count_active() );
	}

	public function test_failing_details_do_not_block_other_vehicles(): void {
		Settings::save( array( 'sync_details' => '1' ) );
		add_filter( 'dinv_detail_batch_size', static fn(): int => 3 );
		$this->detail_status = array( 1 => 500, 2 => 500, 3 => 500 );

		Sync::run();
		Sync::run();
		Sync::run();

		$this->assertSame( 1, max( $this->detail_requests ), 'Nothing is requested twice.' );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), array_values( array_map( 'intval', $this->sorted( array_keys( $this->detail_requests ) ) ) ) );
		$this->assertStringContainsString( 'Navigation', (string) Repository::get_vehicle( 5 )['detail_json'] );
	}

	/**
	 * Sorted copy.
	 *
	 * @param array $values Values.
	 */
	private function sorted( array $values ): array {
		sort( $values );
		return $values;
	}

	public function test_long_sold_vehicles_are_deleted(): void {
		global $wpdb;
		$this->fixture();
		$wpdb->query( 'UPDATE ' . Repository::vehicles_table() . " SET status='inactive', updated_at='2020-01-01 00:00:00' WHERE external_id IN (1,2)" );
		$wpdb->query( 'UPDATE ' . Repository::vehicles_table() . " SET status='inactive' WHERE external_id=3" );

		$this->assertSame( 2, Repository::prune_inactive( Connection::DEFAULT_ID ) );
		$this->assertNotNull( Repository::get_vehicle( 3, false ), 'Recently sold vehicles stay.' );
		$this->assertSame( 3, Repository::count_active() );
	}

	public function test_slug_is_plain_ascii(): void {
		$vehicle = $this->vehicle( 9, array( 'version_full_name' => 'X5 ★ M-Sport ✔ 3.0 ² ' . str_repeat( 'Vollausstattung ✔ ', 9 ) ) );
		$slug    = Detail::slug( $vehicle );

		$this->assertMatchesRegularExpression( '/^9-[a-z0-9-]+$/', $slug );
		$this->assertStringStartsWith( '9-bmw-x5-m-sport-3-0', $slug );
		$this->assertSame( $slug, rawurldecode( $slug ), 'WordPress hands the decoded URL back; it has to match.' );
		$this->assertSame( '', Vehicle::slug( array( 'make_name' => '★' ) ) );
	}

	public function test_makes_are_sorted_without_accents(): void {
		$this->store(
			array(
				$this->vehicle( 1, array( 'make_key' => 'vw', 'make_name' => 'VW' ) ),
				$this->vehicle( 2, array( 'make_key' => 'skoda', 'make_name' => 'Škoda' ) ),
				$this->vehicle( 3 ),
			)
		);
		$this->assertSame( array( 'BMW', 'Škoda', 'VW' ), array_column( Repository::make_tree(), 'label' ) );
	}

	/**
	 * Reading \NumberFormatter::CURRENCY is a fatal error without the intl
	 * extension, before any class_exists() check runs.
	 */
	public function test_intl_constants_are_only_read_after_the_class_check(): void {
		$source = (string) file_get_contents( ( new \ReflectionClass( Format::class ) )->getFileName() );
		$guard  = strpos( $source, "class_exists( '\\NumberFormatter' )" );
		preg_match_all( '/^(?!\s*\*).*\\\\NumberFormatter::/m', $source, $matches, PREG_OFFSET_CAPTURE );

		$this->assertNotEmpty( $matches[0] );
		foreach ( $matches[0] as $match ) {
			$this->assertGreaterThan( $guard, $match[1] );
		}
	}

	public function test_infinite_and_huge_filter_numbers_are_ignored(): void {
		$this->assertSame( array(), Shortcode::filters_from_request( array( 'dinv_price_from' => '1e309', 'dinv_price_to' => '-1', 'dinv_year_from' => '99999999999' ) ) );
		$this->assertSame( array( 'price_from' => 20000.0 ), Shortcode::filters_from_request( array( 'dinv_price_from' => '20000' ) ) );

		global $wpdb;
		$this->fixture();
		$this->assertSame( 6, Repository::search( array( 'price_from' => INF ), 1, 12, 'newest' )['total'] );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_rest_ignores_array_parameters_and_huge_pages(): void {
		$this->fixture();
		$request = new \WP_REST_Request( 'GET', '/' . Rest::NAMESPACE . '/vehicles' );
		$request->set_query_params(
			array(
				'dinv_locale' => array( 'x' ),
				'dinv_base'   => array( 'x' ),
				'v'           => array( 'x' ),
				'layout'      => array( 'x' ),
				'dinv_page'   => '99999999999999999999',
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 6, $response->get_data()['total'] );
		$this->assertSame( 1, $response->get_data()['page'] );
	}

	public function test_public_version_does_not_depend_on_credentials(): void {
		$before = Sync::cache_version();
		Settings::save( array( 'client_secret' => 'another-secret', 'client_id' => 'other' ) );
		$this->assertSame( $before, Sync::cache_version() );
		Settings::save( array( 'layout' => 'list' ) );
		$this->assertNotSame( $before, Sync::cache_version() );
	}

	public function test_secret_can_be_deleted(): void {
		$this->assertTrue( Connection::current()->is_configured() );
		$this->assertStringNotContainsString( 'top-secret', (string) wp_json_encode( get_option( Settings::OPTION ) ) );
		Settings::forget_secret();
		$this->assertSame( '', get_option( Settings::OPTION )['client_secret'] );
		$this->assertFalse( Connection::current()->is_configured() );
		$this->assertFalse( Connection::current()->secret_unreadable );
	}

	public function test_sample_security_keys_are_not_used_for_encryption(): void {
		$method = new \ReflectionMethod( Crypto::class, 'without_placeholders' );
		$method->setAccessible( true );
		$this->assertSame( array( 'real' ), $method->invoke( null, array( 'put your unique phrase here', 'real', '' ) ) );
		$this->assertSame( 'value', Crypto::decrypt( Crypto::encrypt( 'value' ) ) );
	}

	public function test_phone_padding_follows_the_design_setting(): void {
		$css = Design::css( array( 'design_padding' => 32 ) );
		$this->assertStringContainsString( '@media (max-width:760px){.dinv-inventory,.dinv-detail{--dinv-pad:min(16px,32px)}}', $css );
		$this->assertSame( substr_count( $css, '{' ), substr_count( $css, '}' ) );
	}
}
