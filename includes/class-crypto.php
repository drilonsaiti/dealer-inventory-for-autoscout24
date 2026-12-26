<?php
/**
 * Encryption of stored secrets.
 *
 * @package DealerInventory
 */

namespace DealerInventory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AES-256-GCM encryption for the API client secret and cached access tokens.
 *
 * The key is derived from the WordPress security keys in wp-config.php, so a
 * database dump alone does not reveal the secret. Rotating those keys makes
 * stored values unreadable; the admin then asks for the secret again.
 */
final class Crypto {

	private const PREFIX = 'dinvenc:';
	private const CIPHER = 'aes-256-gcm';

	/**
	 * Encrypt a value. Returns '' when encryption is unavailable.
	 *
	 * @param string $plaintext Value.
	 */
	public static function encrypt( string $plaintext ): string {
		if ( '' === $plaintext || ! self::is_secure_storage_available() ) {
			return '';
		}

		$iv         = random_bytes( 12 );
		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, self::keys()[0], OPENSSL_RAW_DATA, $iv, $tag, '', 16 );

		if ( false === $ciphertext ) {
			return '';
		}

		// Binary-safe storage of IV + tag + ciphertext (not code obfuscation).
		return self::PREFIX . base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored value. Returns '' when it cannot be decrypted.
	 *
	 * @param string $stored Stored value.
	 */
	public static function decrypt( string $stored ): string {
		if ( '' === $stored || ! str_starts_with( $stored, self::PREFIX ) || ! self::is_secure_storage_available() ) {
			return '';
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding our own stored ciphertext.
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}

		foreach ( self::keys() as $key ) {
			$plaintext = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			if ( false !== $plaintext ) {
				return $plaintext;
			}
		}
		return '';
	}

	/**
	 * Whether OpenSSL is available.
	 */
	public static function is_secure_storage_available(): bool {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' );
	}

	/**
	 * 256-bit keys derived from the site's security keys: the current key
	 * first, then the key older versions used when it differs.
	 *
	 * @return string[]
	 */
	private static function keys(): array {
		$values = array();
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY' ) as $constant ) {
			if ( defined( $constant ) ) {
				$values[] = (string) constant( $constant );
			}
		}

		$all    = implode( '', $values );
		$secret = implode( '', self::without_placeholders( $values ) );
		$salt   = wp_salt( 'auth' );
		$keys   = array( hash( 'sha256', '' !== $secret ? $secret : $salt, true ) );
		if ( $all !== $secret ) {
			$keys[] = hash( 'sha256', '' !== $all ? $all : $salt, true );
		}
		return $keys;
	}

	/**
	 * Drop the sample text of wp-config-sample.php. It is the same on every
	 * site that never replaced it, so it protects nothing.
	 *
	 * @param string[] $values Security keys.
	 * @return string[]
	 */
	private static function without_placeholders( array $values ): array {
		return array_values( array_filter( $values, static fn( string $value ): bool => '' !== $value && 'put your unique phrase here' !== $value ) );
	}
}
