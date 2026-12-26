<?php
/**
 * Vehicle row helpers.
 *
 * @package DealerInventory
 */

namespace DealerInventory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Small, presentation-independent helpers for vehicle rows.
 */
final class Vehicle {

	/**
	 * "Make Model Version" without repeating the model when the version
	 * already starts with it ("BMW X6 X6 M50i" becomes "BMW X6 M50i").
	 *
	 * @param array $vehicle Vehicle row.
	 */
	public static function title( array $vehicle ): string {
		$make    = trim( sanitize_text_field( (string) ( $vehicle['make_name'] ?? '' ) ) );
		$model   = trim( sanitize_text_field( (string) ( $vehicle['model_name'] ?? '' ) ) );
		$version = trim( sanitize_text_field( (string) ( $vehicle['version_full_name'] ?? '' ) ) );

		if ( '' !== $model && '' !== $version ) {
			// The mbstring extension is optional in WordPress.
			$lower              = static fn( string $text ): string => function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
			$model_normalized   = (string) preg_replace( '/\s+/', ' ', $lower( $model ) );
			$version_normalized = (string) preg_replace( '/\s+/', ' ', $lower( $version ) );
			if ( str_starts_with( $version_normalized, $model_normalized ) ) {
				$model = '';
			}
		}

		return trim( implode( ' ', array_filter( array( $make, $model, $version ) ) ) );
	}

	/**
	 * URL slug of the title, plain ASCII only.
	 *
	 * Characters such as ★ or ✔ are common in dealer titles. sanitize_title()
	 * percent-encodes them, but WordPress hands the decoded URL back, so the
	 * canonical check would never match and redirect forever.
	 *
	 * @param array $vehicle Vehicle row.
	 */
	public static function slug( array $vehicle ): string {
		$slug = (string) preg_replace( '/%[0-9a-f]{2}/i', '', sanitize_title( self::title( $vehicle ) ) );
		$slug = (string) preg_replace( '/-{2,}/', '-', $slug );
		return trim( substr( trim( $slug, '-' ), 0, 80 ), '-' );
	}
}
