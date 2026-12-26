<?php
/**
 * Site-wide settings storage.
 *
 * @package DealerInventory
 */

namespace DealerInventory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the site-wide values of every Schema field in one option.
 *
 * The option is autoloaded and kept complete (all keys present), so normal
 * requests read it without building the translated schema. When the plugin
 * version changes, missing keys are filled from the schema once.
 */
final class Settings {

	public const OPTION = 'dinv_settings';

	/**
	 * Per-request cache.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $runtime_cache = null;

	/**
	 * The last save() received a secret that could not be encrypted.
	 *
	 * @var bool
	 */
	private static bool $secret_rejected = false;

	/**
	 * All site-wide settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( is_array( self::$runtime_cache ) ) {
			return self::$runtime_cache;
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		if ( DINV_VERSION !== ( $stored['_version'] ?? '' ) ) {
			$stored             = array_merge( Schema::global_defaults(), $stored );
			$stored['_version'] = DINV_VERSION;
			update_option( self::OPTION, $stored, true );
		}

		self::$runtime_cache = $stored;
		return $stored;
	}

	/**
	 * One setting.
	 *
	 * @param string $key      Setting name.
	 * @param mixed  $fallback Value when the key is unknown.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$settings = self::all();
		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}
		$field = Schema::field( $key );
		return null !== $field && Schema::SCOPE_INSTANCE !== $field['scope'] ? $field['default'] : $fallback;
	}

	/**
	 * Patch-style save: only keys present in $input change.
	 *
	 * Each admin screen submits its own subset of fields.
	 *
	 * @param array $input Unslashed form input.
	 * @return array<string, mixed> New settings.
	 */
	public static function save( array $input ): array {
		$new                   = self::all();
		self::$secret_rejected = false;

		foreach ( $input as $key => $raw ) {
			$field = Schema::field( (string) $key );
			if ( null === $field || Schema::SCOPE_INSTANCE === $field['scope'] || is_array( $raw ) ) {
				continue;
			}

			// Values defined in wp-config.php cannot be changed from the admin.
			if ( ! empty( $field['constant'] ) && defined( $field['constant'] ) ) {
				continue;
			}

			if ( 'secret' === $field['type'] ) {
				$secret = trim( (string) $raw );
				if ( '' === $secret ) {
					continue;
				}
				$encrypted = Crypto::encrypt( $secret );
				if ( '' !== $encrypted ) {
					$new[ $key ] = $encrypted;
				} else {
					self::$secret_rejected = true;
				}
				continue;
			}

			$new[ $key ] = Schema::sanitize( (string) $key, $raw );
		}

		return self::replace( $new );
	}

	/**
	 * Whether the last save() could not store the secret (no OpenSSL).
	 */
	public static function secret_rejected(): bool {
		return self::$secret_rejected;
	}

	/**
	 * Delete the stored API secret.
	 */
	public static function forget_secret(): void {
		$settings                  = self::all();
		$settings['client_secret'] = '';
		self::replace( $settings );
	}

	/**
	 * Reset every design setting to the default preset.
	 *
	 * @return array<string, mixed>
	 */
	public static function reset_design(): array {
		$settings = self::all();
		foreach ( Schema::group( 'design' ) as $key => $field ) {
			$settings[ $key ] = $field['default'];
		}
		return self::replace( $settings );
	}

	/**
	 * Store a complete settings array.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	private static function replace( array $settings ): array {
		$settings['_version'] = DINV_VERSION;
		update_option( self::OPTION, $settings, true );
		self::$runtime_cache = $settings;
		Connection::reset();
		return $settings;
	}

	/**
	 * Use unsaved values for the rest of this request (admin live preview).
	 *
	 * @param array $values Raw values keyed by setting name.
	 */
	public static function preview( array $values ): void {
		$settings = self::all();
		foreach ( $values as $key => $raw ) {
			$field = Schema::field( (string) $key );
			if ( null === $field || Schema::SCOPE_INSTANCE === $field['scope'] || ! in_array( $field['group'], array( 'display', 'filters', 'card', 'format', 'design' ), true ) ) {
				continue;
			}
			$settings[ $key ] = Schema::sanitize( (string) $key, is_array( $raw ) ? implode( ',', array_map( 'strval', $raw ) ) : (string) $raw );
		}
		self::$runtime_cache = $settings;
	}

	/**
	 * Forget the per-request cache (tests).
	 */
	public static function reset_cache(): void {
		self::$runtime_cache = null;
		Connection::reset();
	}
}
