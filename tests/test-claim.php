<?php
/**
 * Claim tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests;

use StagedEdits\Claim;
use WP_UnitTestCase;

/**
 * Proves a claim can be held by one taker at a time.
 *
 * The test suite has no persistent object cache, so this exercises the path
 * that used to be no lock at all: `wp_cache_add()` against a per-request
 * array, which every request wins.
 */
class Test_Claim extends WP_UnitTestCase {

	/**
	 * The claim under test.
	 */
	private const NAME = 'test_claim_1';

	/**
	 * Releases whatever a test left held.
	 */
	public function tear_down(): void {
		Claim::release( self::NAME );
		delete_option( 'staged_edits_' . self::NAME . '.lock' );

		parent::tear_down();
	}

	/**
	 * A second taker is refused while the first holds the claim.
	 */
	public function test_a_held_claim_cannot_be_taken_again(): void {
		$this->assertTrue( Claim::take( self::NAME, 300 ) );
		$this->assertFalse( Claim::take( self::NAME, 300 ) );
	}

	/**
	 * Releasing a claim lets the next taker in.
	 */
	public function test_a_released_claim_can_be_taken(): void {
		$this->assertTrue( Claim::take( self::NAME, 300 ) );

		Claim::release( self::NAME );

		$this->assertTrue( Claim::take( self::NAME, 300 ) );
	}

	/**
	 * The claim lives in the database, where another request can see it.
	 *
	 * This is the difference from the per-request cache: the row is there for
	 * a second PHP process to collide with.
	 */
	public function test_without_an_object_cache_the_claim_is_stored(): void {
		if ( wp_using_ext_object_cache() ) {
			$this->markTestSkipped( 'A persistent object cache holds the claim instead.' );
		}

		Claim::take( self::NAME, 300 );

		$this->assertNotFalse( get_option( 'staged_edits_' . self::NAME . '.lock' ) );

		Claim::release( self::NAME );

		$this->assertFalse( get_option( 'staged_edits_' . self::NAME . '.lock' ) );
	}

	/**
	 * A request that lost the claim does not release the winner's.
	 */
	public function test_a_loser_cannot_release_the_holders_claim(): void {
		if ( wp_using_ext_object_cache() ) {
			$this->markTestSkipped( 'A persistent object cache holds the claim instead.' );
		}

		// Somebody else's claim: taken the way another request's would be,
		// without this request ever holding it.
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		\WP_Upgrader::create_lock( 'staged_edits_' . self::NAME, 300 );

		$this->assertFalse( Claim::take( self::NAME, 300 ) );

		Claim::release( self::NAME );

		$this->assertFalse( Claim::take( self::NAME, 300 ), 'Releasing a claim this request never held released somebody else\'s.' );
	}

	/**
	 * A claim left behind by a request that died is void once it expires.
	 */
	public function test_an_expired_claim_can_be_taken(): void {
		if ( wp_using_ext_object_cache() ) {
			$this->markTestSkipped( 'A persistent object cache expires the claim itself.' );
		}

		update_option( 'staged_edits_' . self::NAME . '.lock', time() - 600, false );

		$this->assertTrue( Claim::take( self::NAME, 300 ) );
	}
}
