<?php
/**
 * Database write fence for one revision of the sync lease.
 *
 * @package DealerInventory
 */

namespace DealerInventory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A matching lease row authorizes the write and stays locked until it finishes. */
final class Sync_Lease {

	public const OPTION = 'dinv_sync_lock';

	/**
	 * Exact serialized value in the options table.
	 *
	 * @var string
	 */
	private string $value;

	/**
	 * Exclusive end of this lease revision, in Unix time.
	 *
	 * @var int
	 */
	private int $expires_at;

	/**
	 * Capture the revision returned by a successful renewal.
	 *
	 * @param array $payload Renewed lease.
	 */
	public function __construct( array $payload ) {
		$this->value      = maybe_serialize( $payload );
		$this->expires_at = $payload['expires_at'];
	}

	/**
	 * The locking read sees the current row under REPEATABLE READ and orders
	 * the enclosing mutation against the successor's UPDATE.
	 */
	public function predicate(): string {
		global $wpdb;
		return $wpdb->prepare(
			'EXISTS (SELECT 1 FROM %i WHERE option_name=%s AND BINARY option_value=%s AND UNIX_TIMESTAMP() < %d LOCK IN SHARE MODE)',
			$wpdb->options,
			self::OPTION,
			$this->value,
			$this->expires_at
		);
	}

	/**
	 * Distinguish a valid no-op or SQL error from a fenced-out write.
	 *
	 * @param int|bool $result wpdb query result.
	 * @throws Sync_Lock_Lost If the lease is no longer current.
	 */
	public function check_result( int|bool $result ): void {
		global $wpdb;
		if ( $result ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check the persisted revision after a zero-row write.
		$current = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT option_value FROM %i WHERE option_name=%s AND UNIX_TIMESTAMP() < %d LOCK IN SHARE MODE',
				$wpdb->options,
				self::OPTION,
				$this->expires_at
			)
		);
		if ( $this->value !== $current ) {
			throw new Sync_Lock_Lost();
		}
	}

	/**
	 * Insert or update a plugin-owned sync option from the matching lease row.
	 *
	 * @param string       $name     Option name.
	 * @param string|array $value    Option value.
	 * @param bool         $autoload Load the option on startup.
	 */
	public function write_option( string $name, string|array $value, bool $autoload ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The lease participates in the option write.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (option_name, option_value, autoload)
				SELECT %s, %s, %s FROM %i WHERE option_name=%s AND BINARY option_value=%s AND UNIX_TIMESTAMP() < %d LOCK IN SHARE MODE
				ON DUPLICATE KEY UPDATE option_value=VALUES(option_value), autoload=VALUES(autoload)',
				$wpdb->options,
				$name,
				maybe_serialize( $value ),
				$autoload ? 'yes' : 'no',
				$wpdb->options,
				self::OPTION,
				$this->value,
				$this->expires_at
			)
		);
		$this->check_result( $result );
		if ( false === $result ) {
			return false;
		}
		// Re-read from the database, including after an insert previously cached as absent.
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( $autoload || isset( $alloptions[ $name ] ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
		return true;
	}
}
