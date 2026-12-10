<?php
namespace DealerInventory\Tests;

use PHPUnit\Framework\TestCase;

final class ReleaseLintTest extends TestCase {
	public function test_release_build_is_excluded_from_source_lint(): void {
		$rules = simplexml_load_file( dirname( __DIR__, 2 ) . '/phpcs.xml.dist' );
		$this->assertContains( '/build/*', array_map( 'strval', $rules->xpath( '/ruleset/exclude-pattern' ) ) );
	}
}
