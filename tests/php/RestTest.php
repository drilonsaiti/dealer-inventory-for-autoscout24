<?php
/**
 * Public REST endpoints.
 *
 * @package DealerInventory
 */

namespace DealerInventory\Tests;

use DealerInventory\Rest;
use DealerInventory\Sync;

/**
 * @covers \DealerInventory\Rest
 */
class RestTest extends Test_Case {

	/**
	 * Run a GET request.
	 *
	 * @param string $route  Route.
	 * @param array  $params Query parameters.
	 */
	private function get( string $route, array $params = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'GET', '/' . Rest::NAMESPACE . $route );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/** @dataProvider render_outcomes */
	public function test_vehicles_restores_locale_and_language( bool $throw ): void {
		global $wp_locale_switcher;
		$this->fixture();
		$original = $wp_locale_switcher;
		$languages = static fn() => array( 'fr_FR' );
		$visitor = static fn() => 'it';
		$seen = array();
		$render = static function ( $args ) use ( $throw, &$seen ) {
			$seen = array( determine_locale(), \DealerInventory\I18n::current_language() );
			if ( $throw ) {
				throw new \RuntimeException( 'Test template failure' );
			}
			return $args;
		};
		add_filter( 'get_available_languages', $languages );
		$wp_locale_switcher = new \WP_Locale_Switcher();
		$wp_locale_switcher->init();
		add_filter( 'dinv_current_language', $visitor );
		add_filter( 'dinv_template_args', $render );
		$before = determine_locale();
		try {
			try {
				$this->get( '/vehicles', array( 'dinv_locale' => 'fr_FR' ) );
				$this->assertFalse( $throw );
			} catch ( \RuntimeException $exception ) {
				$this->assertTrue( $throw );
				$this->assertSame( 'Test template failure', $exception->getMessage() );
			}
			$this->assertSame( array( 'fr_FR', 'fr' ), $seen );
			$this->assertSame( $before, determine_locale() );
			$this->assertSame( 'it', \DealerInventory\I18n::current_language() );
		} finally {
			remove_filter( 'dinv_template_args', $render );
			remove_filter( 'dinv_current_language', $visitor );
			restore_current_locale();
			remove_filter( 'locale', array( $wp_locale_switcher, 'filter_locale' ) );
			remove_filter( 'determine_locale', array( $wp_locale_switcher, 'filter_locale' ) );
			$wp_locale_switcher = $original;
			remove_filter( 'get_available_languages', $languages );
		}
	}

	public function render_outcomes(): array {
		return array( 'success' => array( false ), 'template exception' => array( true ) );
	}

	public function test_routes_are_public_and_read_only(): void {
		$routes = rest_get_server()->get_routes( Rest::NAMESPACE );

		foreach ( array( '/vehicles', '/models', '/status' ) as $route ) {
			$this->assertArrayHasKey( '/' . Rest::NAMESPACE . $route, $routes );
			foreach ( $routes[ '/' . Rest::NAMESPACE . $route ] as $handler ) {
				$this->assertArrayHasKey( 'permission_callback', $handler );
				$this->assertSame( array( 'GET' => true ), $handler['methods'] );
			}
		}
	}

	public function test_vehicles_returns_filtered_html_and_facets(): void {
		$this->fixture();

		$response = $this->get(
			'/vehicles',
			array(
				'dinv_make' => 'bmw',
				'per_page'  => '2',
				'dinv_base' => '/cars/',
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 3, $data['total'] );
		$this->assertSame( 2, $data['totalPages'] );
		$this->assertSame( 2, substr_count( $data['html'], 'data-vehicle-id=' ) );
		$this->assertStringContainsString( '/cars/?dinv_make=bmw&#038;dinv_page=2', $data['pagination'] );
		$this->assertSame( 3, $data['facets']['makes']['bmw'] );
		$this->assertSame( \DealerInventory\Repository::make_tree(), $data['tree'] ?? null );
	}

	public function test_local_links_keep_subdirectory_and_base_query(): void {
		$this->set_permalink_structure( '' );
		update_option( 'home', 'http://example.org/dealer' );
		$this->fixture();
		$data = $this->get( '/vehicles', array( 'link_to' => 'local', 'dinv_base' => '/dealer/?page_id=5&lang=fr' ) )->get_data();
		$this->assertStringContainsString( 'http://example.org/dealer/?page_id=5&lang=fr&dinv_vehicle=', html_entity_decode( $data['html'] ) );
	}

	public function test_items_part_returns_only_vehicles(): void {
		$this->fixture();

		$data = $this->get( '/vehicles', array( 'dinv_part' => 'items', 'per_page' => '4', 'dinv_page' => '2' ) )->get_data();

		$this->assertStringNotContainsString( 'dinv-items', $data['html'] );
		$this->assertSame( 2, substr_count( $data['html'], 'data-vehicle-id=' ) );
		$this->assertArrayNotHasKey( 'facets', $data );
		$this->assertArrayNotHasKey( 'tree', $data );
	}

	public function test_preset_filters_are_kept(): void {
		$this->fixture();

		$data = $this->get( '/vehicles', array( 'make' => 'audi', 'dinv_make' => 'bmw' ) )->get_data();

		$this->assertSame( 2, $data['total'] );
	}

	public function test_hostile_base_url_is_ignored(): void {
		$this->fixture();

		$data = $this->get( '/vehicles', array( 'per_page' => '1', 'dinv_base' => '//evil.example/' ) )->get_data();

		$this->assertStringNotContainsString( 'evil.example', $data['pagination'] );
	}

	/** @dataProvider invalid_public_params */
	public function test_rejects_invalid_public_query_scalar( string $key, $value ): void {
		$response = $this->get( '/vehicles', array( $key => $value ) );
		$this->assertSame( 400, $response->get_status() );
	}

	public function invalid_public_params(): array {
		return array(
			array( 'dinv_locale', array( 'fr_FR' ) ), array( 'dinv_base', array( '/cars/' ) ),
			array( 'v', array( 'version' ) ), array( 'filters', array( 'price' ) ),
			array( 'dinv_version', str_repeat( 'a', 81 ) ), array( 'query', str_repeat( 'a', 2049 ) ),
			array( 'dinv_view', 'unknown' ), array( 'per_page', '49' ), array( 'dinv_per_page', '49' ),
			array( 'dinv_price_to', '1e999' ), array( 'price_to', '1e999' ),
		);
	}

	public function test_deep_page_is_clamped_before_querying_rows(): void {
		$this->fixture();
		$offsets = array();
		$observe = static function ( $sql ) use ( &$offsets ) {
			if ( preg_match( '/LIMIT \d+ OFFSET (\d+)/i', $sql, $match ) ) {
				$offsets[] = (int) $match[1];
			}
			return $sql;
		};
		add_filter( 'query', $observe );
		try {
			$data = $this->get( '/vehicles', array( 'dinv_page' => '19999', 'dinv_make' => 'bmw', 'per_page' => '2' ) )->get_data();
			$this->assertSame( 2, $data['page'] );
			$this->assertSame( array( 2 ), $offsets );
		} finally {
			remove_filter( 'query', $observe );
		}
	}

	public function test_body_parameters_cannot_mask_an_invalid_query_value(): void {
		$request = new \WP_REST_Request( 'GET', '/' . Rest::NAMESPACE . '/vehicles' );
		$request->set_query_params( array( 'per_page' => array( 2 ) ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{"per_page":2}' );
		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_external_and_backslash_bases_cannot_change_the_link_origin(): void {
		$this->fixture();
		$bases = array( 'https://outside.invalid/cars/', '//outside.invalid/cars/', '/\\outside.invalid/cars/' );
		foreach ( $bases as $base ) {
			$data = $this->get( '/vehicles', array( 'link_to' => 'local', 'per_page' => '2', 'dinv_base' => $base ) )->get_data();
			$this->assertStringNotContainsString( 'outside.invalid', $data['html'] . $data['pagination'] );
		}
	}

	public function test_cache_headers_depend_on_version(): void {
		$current = $this->get( '/vehicles', array( 'v' => Sync::cache_version() ) );
		$stale   = $this->get( '/vehicles', array( 'v' => 'old' ) );

		$this->assertStringContainsString( 'public', $current->get_headers()['Cache-Control'] );
		$this->assertStringContainsString( 'no-cache', $stale->get_headers()['Cache-Control'] );
	}

	public function test_cache_version_changes_with_settings(): void {
		$before = Sync::cache_version();
		update_option( \DealerInventory\Settings::OPTION, array( 'card_fields' => array( 'image', 'title' ) ) );
		\DealerInventory\Settings::reset_cache();

		$this->assertNotSame( $before, Sync::cache_version(), 'Cached responses with old settings are not reused.' );
		$this->assertStringContainsString( 'no-cache', $this->get( '/vehicles', array( 'v' => $before ) )->get_headers()['Cache-Control'] );
	}
}
