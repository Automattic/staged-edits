<?php
/**
 * Gives every test the fresh request it is pretending to be.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Fixtures;

use PHPUnit\Runner\BeforeTestHook;
use StagedEdits\Post_List;
use StagedEdits\Review_Link;
use StagedEdits\Staged_Copy_Repository;

/**
 * Clears the plugin's request-scoped state before each test.
 *
 * Some of what the plugin remembers is true for one request and is held in a
 * static for exactly that long: which staged copies this request created, for
 * one. A test run is one PHP process standing in for hundreds of requests, and
 * the database hands post IDs out again once a test's transaction is rolled
 * back. So a copy created in one test could share an ID with an unrelated copy
 * in a later one, which then looked like something "this request" had made.
 *
 * A request ends; a test process does not. This is the end of the request.
 */
final class RequestState implements BeforeTestHook {

	/**
	 * Runs before each test.
	 *
	 * @param string $test The test about to run.
	 * @return void
	 */
	public function executeBeforeTest( string $test ): void {
		if ( class_exists( Staged_Copy_Repository::class ) ) {
			Staged_Copy_Repository::forget_created();
		}

		if ( class_exists( Post_List::class ) && method_exists( Post_List::class, 'forget_pairs' ) ) {
			Post_List::forget_pairs();
		}

		if ( class_exists( Review_Link::class ) ) {
			Review_Link::forget_spans();
		}
	}
}
