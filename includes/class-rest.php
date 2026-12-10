<?php
/**
 * Public read-only REST endpoints.
 *
 * @package DealerInventory
 */

namespace DealerInventory;

use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local inventory endpoints used by the front-end script.
 *
 * They expose only data that is already public on the inventory page and
 * never call the marketplace API, so they are intentionally public
 * (permission_callback returns true).
 */
final class Rest {

	public const NAMESPACE = 'dinv/v1';

	/**
	 * Register routes.
	 */
	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/vehicles',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'vehicles' ),
				'args'                => self::vehicle_args(),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'status' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/models',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'models' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'make' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Bound browser inputs using the same instance schema as the shortcode.
	 */
	private static function vehicle_args(): array {
		$args = array(
			'dinv_page'         => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => PHP_INT_MAX,
			),
			'dinv_part'         => array(
				'type' => 'string',
				'enum' => array( '', 'items' ),
			),
			'dinv_view'         => array(
				'type' => 'string',
				'enum' => array( '', 'grid', 'list' ),
			),
			'dinv_sort'         => array(
				'type' => 'string',
				'enum' => Repository::sort_keys(),
			),
			'dinv_locale'       => array(
				'type'      => 'string',
				'maxLength' => 32,
			),
			'dinv_base'         => array(
				'type'      => 'string',
				'maxLength' => 2048,
			),
			'v'                 => array(
				'type'      => 'string',
				'maxLength' => 64,
			),
			'dinv_tree_version' => array(
				'type'      => 'string',
				'maxLength' => 64,
			),
		);
		foreach ( Schema::instance_fields() as $attr => $field ) {
			if ( ! in_array( $field['group'], Shortcode::CLIENT_GROUPS, true ) ) {
				continue;
			}
			$arg = array(
				'type'      => 'string',
				'maxLength' => $field['max_length'] ?? 2048,
			);
			switch ( $field['type'] ) {
				case 'int':
					$arg = array(
						'type'    => 'integer',
						'minimum' => $field['min'] ?? 0,
						'maximum' => $field['max'] ?? PHP_INT_MAX,
					);
					break;
				case 'number':
					$arg = array(
						'type'    => 'number',
						'minimum' => 0,
						'maximum' => PHP_INT_MAX,
					);
					break;
				case 'enum':
					$arg['enum'] = array_map( 'strval', array_keys( $field['options'] ) );
					break;
				case 'filter_value':
					$arg['maxLength'] = 191;
					break;
			}
			if ( 'version' === $attr ) {
				$arg['maxLength'] = 80;
			}
			$args[ $attr ] = $arg;
			if ( 'preset' === $field['group'] && ! in_array( $attr, array( 'instance', 'query' ), true ) ) {
				$args[ 'dinv_' . $attr ] = $arg;
			}
		}
		$args['dinv_per_page'] = $args['per_page'];
		return $args;
	}

	/**
	 * Filtered, sorted and paginated vehicles as rendered HTML, plus make /
	 * model counts for the new filter state.
	 *
	 * Parameters: instance settings (as shortcode attributes), unprefixed
	 * request parameters (dinv_make, dinv_page, dinv_sort, dinv_per_page,
	 * dinv_view …), dinv_base (page path for links), dinv_part ("items" to
	 * get only the vehicles for appending), dinv_locale and v (version).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function vehicles( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_query_params();

		$locale   = preg_replace( '/[^A-Za-z_]/', '', is_string( $params['dinv_locale'] ?? null ) ? $params['dinv_locale'] : '' );
		$switched = self::switch_locale( $locale );
		$language = static fn() => I18n::two_letter( $locale );
		if ( $switched ) {
			add_filter( 'dinv_current_language', $language );
		}
		$base     = Shortcode::sanitize_base_url( is_string( $params['dinv_base'] ?? null ) ? $params['dinv_base'] : '' );
		$previous = Detail::set_context_base( $base );
		try {
			return self::render_vehicles( $params, $base );
		} finally {
			Detail::set_context_base( $previous );
			if ( $switched ) {
				remove_filter( 'dinv_current_language', $language );
				restore_previous_locale();
			}
		}
	}

	/**
	 * Render the response in the current locale.
	 *
	 * @param array  $params Query parameters.
	 * @param string $base   Inventory page path and query.
	 */
	private static function render_vehicles( array $params, string $base ): WP_REST_Response {
		// Settings of the instance (only groups the browser may send).
		$atts = array();
		foreach ( Schema::instance_fields() as $attr => $field ) {
			if ( in_array( $field['group'], Shortcode::CLIENT_GROUPS, true ) && isset( $params[ $attr ] ) && is_scalar( $params[ $attr ] ) ) {
				$atts[ $attr ] = wp_unslash( (string) $params[ $attr ] );
			}
		}
		$config = Schema::resolve( $atts );

		$inventory = new Inventory( $config, $params, '', $config['url_state'] ? $base : '', true );
		$results   = $inventory->results;
		$renderer  = $inventory->renderer;
		$items     = 'items' === ( $params['dinv_part'] ?? '' );
		$offset    = ( (int) $results['page'] - 1 ) * (int) $results['per_page'];

		$data = array(
			'success'    => true,
			'total'      => $results['total'],
			'countLabel' => Labels::vehicle_noun( (int) $results['total'] ),
			'page'       => $results['page'],
			'totalPages' => $results['total_pages'],
			'layout'     => $inventory->config['layout'],
			'html'       => $items ? $renderer->items( $results['items'], $offset ) : $renderer->body( $results['items'] ),
			'pagination' => $config['show_pagination'] ? $renderer->pagination( $results ) : '',
		);
		if ( ! $items && $inventory->shows_make_control() ) {
			$data['facets'] = $inventory->facets();
			$tree_version   = Sync::cache_version();
			if ( ( $params['dinv_tree_version'] ?? '' ) !== $tree_version ) {
				$data['tree']        = Repository::make_tree();
				$data['treeVersion'] = $tree_version;
			}
		}
		if ( ! $items && $config['show_filters'] ) {
			$data['choices'] = (object) array_map( static fn( $counts ) => (object) $counts, $inventory->choice_counts() );
		}

		return self::response( $data, ( $params['v'] ?? '' ) === Sync::cache_version() );
	}

	/**
	 * Switch to an installed locale.
	 *
	 * @param string $locale Requested locale, e.g. "fr_FR".
	 * @return bool Whether the locale was switched.
	 */
	private static function switch_locale( string $locale ): bool {
		if ( '' === $locale || determine_locale() === $locale ) {
			return false;
		}
		if ( 'en_US' !== $locale && ! in_array( $locale, get_available_languages(), true ) ) {
			return false;
		}
		return switch_to_locale( $locale );
	}

	/**
	 * Current inventory version (changes after every successful sync).
	 */
	public static function status(): WP_REST_Response {
		return self::response( array( 'version' => Sync::cache_version() ), false );
	}

	/**
	 * Models of a make with vehicle counts.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function models( WP_REST_Request $request ): WP_REST_Response {
		return self::response( array( 'models' => Repository::models_for_make( (string) $request->get_param( 'make' ) ) ), false );
	}

	/**
	 * Response that is publicly cacheable when it is tied to the current
	 * inventory version (the URL then changes after every sync), and not
	 * cacheable otherwise.
	 *
	 * @param array $data      Body.
	 * @param bool  $cacheable Version-bound response.
	 */
	private static function response( array $data, bool $cacheable ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );

		if ( $cacheable && ! is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'public, max-age=600, s-maxage=600' );
			return $response;
		}

		foreach ( wp_get_nocache_headers() as $name => $value ) {
			if ( '' !== $value ) {
				$response->header( $name, $value );
			}
		}
		return $response;
	}
}
