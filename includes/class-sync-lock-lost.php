<?php
/**
 * Interrupt a sync when ownership changes during a provider callback.
 *
 * @package DealerInventory
 */

namespace DealerInventory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Internal signal caught at the synchronization boundary. */
final class Sync_Lock_Lost extends \RuntimeException {}
