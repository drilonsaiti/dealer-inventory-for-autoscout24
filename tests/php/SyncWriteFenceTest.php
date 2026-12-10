<?php
/** Exercise the write fence across two independent InnoDB sessions. */
namespace DealerInventory\Tests;

use DealerInventory\Repository;
use DealerInventory\Sync_Lease;
use DealerInventory\Sync_Lock_Lost;
use PHPUnit\Framework\TestCase;

final class SyncWriteFenceTest extends TestCase {
	public function test_inventory_write_and_takeover_are_ordered_across_sessions(): void {
		global $wpdb;
		$original = $wpdb;
		$worker = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$successor = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$prefix = 'dinv_f05_' . str_replace( '-', '', wp_generate_uuid4() ) . '_';
		$worker->set_prefix( $prefix );
		$lock_table = $worker->options;
		$payload = array( 'token' => 'first', 'expires_at' => time() + 600 );
		$replacement = array( 'token' => 'second', 'expires_at' => time() + 600 );
		$takeover = $successor->prepare( 'UPDATE %i SET option_value=%s WHERE option_name=%s', $lock_table, serialize( $replacement ), Sync_Lease::OPTION );
		$read_lock = $worker->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $lock_table, Sync_Lease::OPTION );
		$created = false;
		try {
			// Only the lease table must be visible to both connections.
			$this->assertNotFalse( $worker->query( $worker->prepare( 'CREATE TABLE %i (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL) ENGINE=InnoDB', $lock_table ) ) );
			$created = true;
			$this->assertSame( 1, $worker->insert( $lock_table, array( 'option_name' => Sync_Lease::OPTION, 'option_value' => serialize( $payload ) ) ) );
			$wpdb = $worker;
			$vehicles = Repository::vehicles_table();
			$this->assertNotFalse( $worker->query( $worker->prepare( 'CREATE TEMPORARY TABLE %i (external_id INT PRIMARY KEY, connection_id VARCHAR(40), detail_json TEXT, detail_synced_at DATETIME) ENGINE=InnoDB', $vehicles ) ) );
			$this->assertSame( 1, $worker->insert( $vehicles, array( 'external_id' => 1, 'connection_id' => 'default' ) ) );
			$lease = new Sync_Lease( $payload );

			// A write already in progress holds the lease row until commit.
			$this->assertNotFalse( $worker->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) );
			$this->assertNotFalse( $worker->query( 'START TRANSACTION' ) );
			Repository::store_details( 'default', 1, array( 'owner' => 'first' ), $lease );
			$this->assertNotFalse( $successor->query( 'SET SESSION innodb_lock_wait_timeout=1' ) );
			$successor->suppress_errors();
			$this->assertFalse( $successor->query( $takeover ) );
			$this->assertSame( '1205', (string) $successor->get_var( 'SHOW WARNINGS', 1 ) );
			$this->assertNotFalse( $worker->query( 'COMMIT' ) );

			// B now commits takeover between A's check and its next detail write.
			$this->assertNotFalse( $worker->query( 'START TRANSACTION' ) );
			$this->assertSame( serialize( $payload ), $worker->get_var( $read_lock ) );
			$this->assertSame( 1, $successor->query( $takeover ) );
			$this->assertSame( serialize( $payload ), $worker->get_var( $read_lock ), 'A normal read still sees the stale snapshot.' );
			try {
				Repository::store_details( 'default', 1, array( 'owner' => 'stale' ), $lease );
				$this->fail( 'A committed takeover must fence the next write.' );
			} catch ( Sync_Lock_Lost $error ) {
				$this->assertSame( '{"owner":"first"}', $worker->get_var( $worker->prepare( 'SELECT detail_json FROM %i WHERE external_id=1', $vehicles ) ) );
			}
		} finally {
			$wpdb = $original;
			$worker->query( 'ROLLBACK' );
			if ( $created ) {
				$worker->query( $worker->prepare( 'DROP TABLE %i', $lock_table ) );
			}
			$worker->close();
			$successor->close();
		}
	}
}
