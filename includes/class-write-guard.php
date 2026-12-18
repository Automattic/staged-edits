<?php
/**
 * Containment of writes to a published post, and the policy for the first one.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

use WP_Error;
use WP_Post;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Once a staged copy exists, nothing writes this post's staged fields.
 *
 * Two rules, and the second one used to be softer than it is now. A first write
 * by someone who cannot publish forks a staged copy and lands in it. Every write
 * after that, to either the published post or through any transport, is refused
 * until the copy is published or discarded.
 *
 * A third, added later and narrower: the copy itself may not be
 * given any status but staged or trash. Neither of the two rules above protects
 * this, because both judge a write to the *published* post; a write straight to
 * the copy's own status was never a write either rule had reason to see.
 *
 * The guarantee moved here from the REST seam because a seam is a transport, and
 * a transport-shaped guarantee is only true on that transport: Quick Edit, the
 * classic editor, XML-RPC, and a plain `wp_update_post()` all published straight
 * to the live post while the plugin's headline said otherwise. Every one of them
 * ends in `wp_insert_post()`, so that is where the rule now lives.
 *
 * The pair of hooks is not a choice of taste. `wp_insert_post_data` can
 * reshape the row but cannot stop it -- core unslashes whatever it returns with
 * no `is_wp_error()` check -- and `wp_insert_post_empty_content` is the only
 * abort inside `wp_insert_post()` that fires on every transport. So the divert
 * happens in the empty-content hook, which can also fail the whole update
 * closed, and the data hook only neutralizes what is left.
 *
 * Slashing is explicit in both directions, because the two hooks sit on opposite
 * sides of core's unslash. Values arriving in `$postarr` and `$data` are slashed;
 * the live row read back through `get_post()` is not. So incoming values are
 * unslashed before they are compared, restored values are re-slashed, and the
 * write to the staged copy is slashed. `includes/class-media.php` carries the
 * same warning for the same reason.
 *
 * The guard runs on every post write site-wide, so the predicate is ordered
 * cheapest first and reaches its one primary-key meta read only for a write
 * that changes a staged field of a published post. It adds no queries.
 *
 * Once that read comes back empty there is nothing to protect, and the guard
 * turns from containment to policy: `decide_first_write()` decides whether a
 * first write publishes, publishes with an audit event, is refused outright, or
 * establishes the copy that every later write is contained into. The capability
 * decides that, not the transport -- the transport names the one seam left open
 * on purpose, and the one surface that cannot show what staging did.
 *
 * Deciding and doing are separate: `classify()` answers what would happen with
 * nothing written, and `divert()` is the only thing that acts on the answer. The
 * split exists so `would_divert()` can hand the same answer to a surface that
 * has to refuse a write before it is ever attempted, rather than that
 * surface growing a second copy of this predicate.
 *
 * ## Why the second rule refuses rather than diverts
 *
 * It used to divert: a write to a post with a staged copy had its staged fields
 * redirected into the copy and was answered 200. The live post was never
 * touched, so the headline guarantee held, and the write was never lost. It was
 * still wrong, and refusing is the correction.
 *
 * The value being diverted is assembled against the live row. Somebody editing
 * the published post is reading published words, so what their editor sends is
 * the published body with one change in it -- and that body has never seen the
 * staged edits. Writing it into the copy reverts all of them. Diffing per field
 * bounds this to the fields that differ and no further, which saves an untouched
 * title but does nothing for the case that matters: `content` is a single field,
 * so one edited paragraph replaces the entire staged body.
 *
 * Making the divert safe would mean merging two bodies of text, which is a diff
 * tool this plugin deliberately does not have. So the copy is the only place its own fields
 * are written from.
 *
 * ## What this costs an integration, and why there is no filter for it
 *
 * The refusal has no valve, deliberately, and it costs more than the divert did.
 * A sync client, headless publisher, or scheduled importer writing to a post
 * that happens to have a staged copy now gets an error where it used to get 200,
 * and its content does not reach readers until somebody clears the copy. That is
 * louder than before and it is meant to be: the previous behavior spent
 * somebody's staged work to keep the integration quiet.
 *
 * No filter exempts a caller from this. A filter that did would be the defect
 * this class exists to close, re-entered through a named door. The remedies are
 * to publish or discard the copy, which returns the post to its first-save
 * state. The kill switch is not one of them: `staged_edits_is_enabled` stops new
 * staging and leaves every existing copy's lock standing, because a switch
 * thrown during an incident should not also put unreviewed text within one
 * save of going live. The readme says so where a site evaluating the plugin
 * will read it, rather than where a site running it will discover it.
 */
final class Write_Guard {

	/**
	 * Channels whose first write may publish on the carve-out seam.
	 *
	 * Enumerated, never inferred from what is missing. `internal`, `classic`, and
	 * `quickedit` are absent because a human is behind them; `cron` is absent
	 * because a write with no user has already passed through before this list is
	 * read, and a cron write that somehow carries one is safer staged.
	 *
	 * `quickedit` never reaches this list in practice: it is refused a few lines
	 * earlier, because its row cannot show what staging did to it. Being
	 * absent here as well is the second lock -- removing the refusal must not
	 * quietly turn Quick Edit into a publishing seam.
	 *
	 * @var string[]
	 */
	private const CARVE_OUT_CHANNELS = array( 'rest-token', 'xmlrpc', 'cli' );

	/**
	 * The write lands on the live post, as core would write it.
	 */
	private const PASS = 'pass';

	/**
	 * The write's staged fields divert into an existing staged copy.
	 */
	private const CONTAIN = 'contain';

	/**
	 * There is no copy yet, so one is created and the write diverts into it.
	 */
	private const ESTABLISH = 'establish';

	/**
	 * A staged copy already holds this post's next change, so the write is refused.
	 */
	private const BLOCK = 'block';

	/**
	 * A staged copy is being given a status other than staged or trash, so the
	 * write is refused.
	 *
	 * Distinct from `BLOCK`, which refuses a write to a *published* post because
	 * a copy exists for it. This refuses a write to the *copy itself* that would
	 * take it out of containment -- the one status transition the live-post refusal
	 * never had to consider, because nothing routed a status write to a staged
	 * copy until something outside the editor did.
	 */
	private const BLOCK_STAGED_STATUS = 'block_staged_status';

	/**
	 * A publish owns this post, so the write is refused until it finishes.
	 *
	 * Two writes meet it. A save to the staged copy while that copy is being
	 * published: the publish has already read the copy, or is about to delete
	 * it, and either way the save would be accepted and then lost. And a first
	 * save to the published post, by someone whose save stages, in the moment
	 * a publish has deleted its copy and not yet closed: there is no copy to
	 * refuse it, staging cannot start one, and letting it through would be
	 * publishing directly for the one person who may not.
	 */
	private const BLOCK_MERGING = 'block_merging';

	/**
	 * The write publishes on the named programmatic seam, and says so.
	 */
	private const CARVE_OUT = 'carve-out';

	/**
	 * The write is refused outright, because its surface cannot show what staging did.
	 */
	private const REFUSE = 'refuse';

	/**
	 * The post ID whose live write is sanctioned for this call, or 0.
	 *
	 * A post ID rather than a boolean. A merge's `wp_update_post()` fires
	 * core's whole `save_post` chain, and a third-party listener writing to some
	 * other post from inside that chain would ride a boolean sanction straight
	 * past the containment on a post it has nothing to do with.
	 *
	 * Request-scoped, never persisted: a merge that crashes mid-write would leave
	 * a persisted marker standing as an open bypass on that post.
	 *
	 * @var int
	 */
	private static int $sanctioned_id = 0;

	/**
	 * Live posts whose staged fields this request diverted, keyed by post ID.
	 *
	 * Holds the live post as it was before the write, which is what the data hook
	 * restores. Armed by the empty-content hook and consumed by the very next
	 * `wp_insert_post_data` for the same ID.
	 *
	 * @var array<int, WP_Post>
	 */
	private static array $neutralized = array();

	/**
	 * Staged copies this request diverted into, keyed by the live post ID.
	 *
	 * Request-scoped and never persisted, because the question it answers is
	 * "did this request stage something", not "does this post have a copy". The
	 * meta answers the second and would answer the first wrongly: a classic save
	 * that changed only a category on a post that already has a copy must keep
	 * core's own redirect, and meta cannot tell the two apart.
	 *
	 * @var array<int, int>
	 */
	private static array $engaged = array();

	/**
	 * Live posts whose write this request refused, keyed by post ID.
	 *
	 * The value is the staged copy that refused it, so a surface answering after
	 * the fact can name the way out without a second meta read.
	 *
	 * Request-scoped for the same reason `$engaged` is: the question is "did this
	 * request get refused", which the meta cannot answer. A classic save that
	 * changed only a category on a post with a copy was not refused, and belongs
	 * back where core would have put it.
	 *
	 * @var array<int, int>
	 */
	private static array $blocked = array();

	/**
	 * Posts whose write this request refused because a publish was in progress.
	 *
	 * Keyed by the post the write named, which is either post of the pair.
	 * Separate from `$blocked` because the way out is different: there is no
	 * staged copy to send anyone to, only a publish to wait for.
	 *
	 * @var array<int, true>
	 */
	private static array $merging = array();

	/**
	 * The staged copy the guard is writing to right now, or 0.
	 *
	 * The guard's own write to a copy has to get past the guard. Reentrancy is
	 * already clean by construction: `establish()` inserts a staged-status row
	 * and the field write updates one, while the guard only matches updates to
	 * `publish` rows. This is the second layer, so a change to either side
	 * cannot quietly turn the divert into a loop.
	 *
	 * A post ID and a site, not a flag. It was a flag, and while it was set
	 * `classify()` passed *every* write, not only this one. A copy's
	 * `wp_update_post()` fires core's whole save chain, so a `save_post`
	 * listener that wrote to some other published post with a staged copy --
	 * or switched to another site and wrote there -- rode the flag straight
	 * past that post's lock. `$sanctioned_id` carries the same warning for the
	 * publish's write; this exemption is scoped the same way, and further, to
	 * the site the copy lives on, because a post ID means a different post on
	 * every site of a network.
	 *
	 * Request-scoped, and restored rather than cleared, so nested writes
	 * unwind correctly.
	 *
	 * @var int
	 */
	private static int $writing_copy_id = 0;

	/**
	 * The site that copy is on.
	 *
	 * @var int
	 */
	private static int $writing_site_id = 0;

	/**
	 * The REST request currently running its route callback, if any.
	 *
	 * Recorded so channel detection can read the request's own `X-WP-Nonce`
	 * header rather than guessing from superglobals, and so a REST write is
	 * recognized as one wherever `wp_insert_post()` is reached from.
	 *
	 * @var WP_REST_Request|null
	 */
	private static ?WP_REST_Request $rest_request = null;

	/**
	 * Registers hooks.
	 *
	 * Called at plugin load rather than on `init`, for the same reason `Fork`,
	 * `Field_Lock`, `Merge_Route`, and `Stage_Route` are: another plugin can call
	 * `wp_insert_post()` before `init` fires, and a containment filter that was
	 * not attached yet does not fail loudly -- the write simply publishes. This
	 * only adds filters, so there is nothing here that needs post types or the
	 * staged status to be registered first.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'wp_insert_post_empty_content', array( __CLASS__, 'divert' ), 10, 2 );
		add_filter( 'wp_insert_post_empty_content', array( __CLASS__, 'disarm_on_abort' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'neutralize' ), 10, 2 );

		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'remember_rest_request' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'forget_rest_request' ), 10, 3 );
	}

	/**
	 * Runs the plugin's own write to a live post past the containment.
	 *
	 * The merge is the one writer allowed to land staged content on the live
	 * post; without this its `wp_update_post()` would be diverted straight back
	 * into the staged copy it is trying to publish.
	 *
	 * The previous value is restored rather than cleared, and it is restored in a
	 * `finally`, so neither an exception nor an early return can leave a sanction
	 * armed across the iterations of `wp staged-edits repair --all` or a cron-driven
	 * `Merge_Resume`.
	 *
	 * @param int      $post_id  The live post whose write is sanctioned.
	 * @param callable $callback The write to run.
	 * @return mixed Whatever the callback returned.
	 */
	public static function sanction( int $post_id, callable $callback ) {
		$previous = self::$sanctioned_id;

		self::$sanctioned_id = $post_id;

		try {
			return $callback();
		} finally {
			self::$sanctioned_id = $previous;
		}
	}

	/**
	 * Diverts a contained write into the staged copy, or fails it closed.
	 *
	 * Returns `false` on a successful divert, deliberately overriding whatever
	 * core thought about emptiness: the live update should carry on and land as a
	 * no-op, because `neutralize()` has been armed to put the live post's own
	 * values back. Returns `true` only when the staged copy could not be written,
	 * which aborts the whole update before any row is touched.
	 *
	 * The `empty_content` error identity that abort produces is wrong and known to
	 * be wrong. Core's message says the title, content, and excerpt are empty,
	 * when what actually happened is that the staged-copy write failed. It is
	 * accepted because this hook is the only universal abort core offers and the
	 * path is a rare already-broken one, and because a false failure is survivable
	 * where a silent publish is not. `staged_edits_staging_write_failed` carries the real
	 * reason; letting this hook pass a `WP_Error` through is the upstream fix.
	 *
	 * @param bool  $maybe_empty Whether core considers the post empty.
	 * @param array $postarr     Slashed, sanitized post data.
	 * @return bool Whether to abort the write.
	 */
	public static function divert( $maybe_empty, $postarr ): bool {
		$maybe_empty = (bool) $maybe_empty;

		if ( ! is_array( $postarr ) ) {
			return $maybe_empty;
		}

		$verdict = self::classify( $postarr );

		self::tell_cli( self::refusal_explanation( $verdict ) );

		if ( self::BLOCK === $verdict['decision'] ) {
			self::$blocked[ $verdict['live']->ID ] = $verdict['staged_copy']->ID;

			Events::write_blocked(
				$verdict['staged_copy']->ID,
				$verdict['live']->ID,
				$verdict['channel']
			);

			/*
			 * Aborts with core's `empty_content` identity, which is wrong and
			 * known to be wrong -- this hook is the only universal abort inside
			 * `wp_insert_post()` and it does not carry a `WP_Error` through. Every
			 * surface that can say something better says it before the write
			 * reaches here: `Fork` answers REST with `staged_edits_live_locked` and a
			 * 409, and `Admin_Surfaces` answers the classic editor and Quick Edit
			 * on their own screens. What is left underneath is a direct
			 * `wp_update_post()` from plugin code or WP-CLI, where a wrong error
			 * identity is survivable and a silent overwrite of somebody's staged
			 * work is not. `staged_edits_write_blocked` above carries the real reason.
			 */
			return true;
		}

		if ( self::BLOCK_STAGED_STATUS === $verdict['decision'] ) {
			$live_id = $verdict['live'] instanceof WP_Post ? $verdict['live']->ID : 0;

			/*
			 * Recorded against the copy, which is the post this write named.
			 * The classic editor ignores a failed update and redirects with
			 * "Post updated."; without this record nothing could correct it,
			 * and the editor's typed text was gone with no word that the save
			 * had been refused.
			 */
			self::$blocked[ $verdict['staged_copy']->ID ] = $verdict['staged_copy']->ID;

			Events::write_blocked(
				$verdict['staged_copy']->ID,
				$live_id,
				$verdict['channel']
			);

			/*
			 * Same abort mechanism as the BLOCK branch above, and the same
			 * `empty_content` caveat: this hook cannot carry a better error
			 * through. `staged_edits_write_blocked` carries the real reason, whatever
			 * status this write was trying to give the copy.
			 */
			return true;
		}

		if ( self::BLOCK_MERGING === $verdict['decision'] ) {
			self::$merging[ (int) $postarr['ID'] ] = true;

			/*
			 * Announced as a failed staging write, which is what it is from
			 * where a listener sits: a change that should have ended up staged
			 * and did not. The reason names the cause. Same abort, and the
			 * same `empty_content` caveat, as the branches above.
			 */
			Events::staging_write_failed(
				$verdict['live'] instanceof WP_Post ? $verdict['live']->ID : 0,
				'staged_edits_merge_in_progress'
			);

			return true;
		}

		if ( self::ESTABLISH === $verdict['decision'] ) {
			$staged_copy = Staged_Copy_Repository::establish( $verdict['live'] );

			if ( is_wp_error( $staged_copy ) ) {
				Events::staging_write_failed( $verdict['live']->ID, $staged_copy->get_error_code() );

				return true;
			}

			/*
			 * A copy this request did not create was made by another write in
			 * the moment since the guard looked. It is that writer's copy, so
			 * this write is refused exactly as it would have been had the copy
			 * been there when it was classified.
			 */
			if ( ! Staged_Copy_Repository::created_by_this_request( $staged_copy->ID ) ) {
				self::$blocked[ $verdict['live']->ID ] = $staged_copy->ID;

				Events::write_blocked( $staged_copy->ID, $verdict['live']->ID, $verdict['channel'] );

				return true;
			}

			return self::contain( $verdict['live'], $staged_copy, $verdict['changed'] );
		}

		if ( self::CARVE_OUT === $verdict['decision'] ) {
			Events::published_via_carveout( $verdict['live']->ID, $verdict['channel'] );

			return $maybe_empty;
		}

		if ( self::REFUSE === $verdict['decision'] ) {
			/*
			 * The fail-closed backstop, and the one place the data
			 * layer is allowed to reach for `wp_die()`. The decision is only ever
			 * REFUSE on the `quickedit` channel, which is core's inline-save ajax
			 * request and nothing else -- so the ajax scoping `wp_die()` needs is
			 * a property of the decision, not a hope about the caller. Dying in
			 * the general data layer stays vetoed: it would kill CLI loops, cron,
			 * and importers mid-batch.
			 *
			 * The abort below is not reached while `wp_die()` does what it says.
			 * It is here because a backstop that fails open when its own mechanism
			 * is filtered away is not a backstop -- `wp_die()` is filterable by
			 * design, and the fallthrough from this branch publishes.
			 */
			Admin_Surfaces::refuse_quick_edit( $verdict['live']->ID );

			return true;
		}

		return $maybe_empty;
	}

	/**
	 * What the guard would do with this write, without doing any of it.
	 *
	 * Split out of `divert()` so the Quick Edit handler can ask the question one
	 * hook earlier and answer it on its own surface. The two must not
	 * drift: the handler refuses exactly the writes this would divert, so a
	 * predicate of its own would eventually refuse a write that publishes, or
	 * publish one that vanishes into a copy. There is one predicate, and this is
	 * it.
	 *
	 * Two questions, in this order: is this write refused because a copy
	 * exists, and if there is no copy, should it start one. Everything that
	 * decides whether staging *applies* -- the kill switch, revisions, an
	 * autosave request, the status the write asks for -- belongs to the second
	 * question and is asked only after the first has said no.
	 *
	 * @param array $postarr Slashed, sanitized post data.
	 * @return array{decision: string, live: ?WP_Post, staged_copy: ?WP_Post, changed: array<string, string>, channel: string} The verdict.
	 */
	private static function classify( array $postarr ): array {
		$verdict = array(
			'decision'    => self::PASS,
			'live'        => null,
			'staged_copy' => null,
			'changed'     => array(),
			'channel'     => '',
		);

		// An update, not a creation. A create has no live post to contain.
		$live_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;

		if ( $live_id <= 0 ) {
			return $verdict;
		}

		// The guard's own write to a staged copy, and nothing else that
		// happens to run while it is in progress.
		if ( $live_id === self::$writing_copy_id && get_current_blog_id() === self::$writing_site_id ) {
			return $verdict;
		}

		$live = get_post( $live_id );

		if ( ! $live instanceof WP_Post ) {
			return $verdict;
		}

		/*
		 * A staged copy may leave the staged status for exactly two reasons:
		 * trash (`Transitions::discard_trashed_staged_copy()` turns that into a
		 * discard at shutdown) and deletion, which is not a status write at all.
		 * Anything else -- `publish`, `future`, `draft`, `pending`, `private` --
		 * would let the copy become an ordinary post of its own, still carrying
		 * both pointers, while the published post it stages sits untouched.
		 * Nothing downstream of this file catches that: the
		 * REST-only `Field_Lock` never sees a WP-CLI or plugin write, and the
		 * containment below only judges a write to a *published* post.
		 *
		 * Checked here, ahead of everything that decides whether staging applies:
		 * whether this row -- already a staged copy -- may be given another
		 * status does not depend on the kill switch, on revisions, or on what
		 * kind of request this is.
		 *
		 * `$live` here is the row `$postarr['ID']` names, which in this branch
		 * is the staged copy itself, not the published post -- the same
		 * variable, the opposite post.
		 */
		if ( Status::is_staged( $live ) ) {
			/*
			 * A publish in progress owns the copy. It reads the copy's fields
			 * once and deletes the copy at the end, so a save landing in
			 * between is accepted, answered 200, and then deleted along with
			 * its revision. Refused instead, whatever it changes and whatever
			 * status it asks for -- trash included, since discarding a copy
			 * halfway through its own publish leaves the published post
			 * carrying revisions of text that never went live.
			 *
			 * Two primary-key meta reads, and only on a write to a staged copy.
			 */
			$published = self::published_post_mid_publish( $live );

			if ( $published > 0 ) {
				$verdict['staged_copy'] = $live;
				$verdict['live']        = get_post( $published );
				$verdict['channel']     = self::channel();
				$verdict['decision']    = self::BLOCK_MERGING;

				return $verdict;
			}

			$target_status = isset( $postarr['post_status'] ) ? (string) $postarr['post_status'] : '';

			if ( '' === $target_status || Status::NAME === $target_status || 'trash' === $target_status ) {
				return $verdict;
			}

			$verdict['staged_copy'] = $live;
			$verdict['live']        = Staged_Copy_Repository::find_live_for_staged_copy( $live->ID );
			$verdict['channel']     = self::channel();
			$verdict['decision']    = self::BLOCK_STAGED_STATUS;

			return $verdict;
		}

		/*
		 * Containment: does a staged copy already hold this post's next change?
		 *
		 * Asked before anything that decides whether staging *applies*, because
		 * none of those questions bear on a copy that already exists. Each one
		 * used to sit above this and each was a way around the lock:
		 *
		 * - The requested status. A write asking for `future`, `private`, or
		 *   `draft` was waved through as a status transition, with its new title
		 *   or content attached. Core even turns `future` with a past date back
		 *   into `publish` after this hook has run. Only the *stored* status is
		 *   read now: a published post with a copy refuses a change to its staged
		 *   fields whatever status rides along. A write that changes the status
		 *   alone still passes, which is what keeps trash, untrash, and
		 *   unpublishing working.
		 * - Revisions. Turning them off after a copy exists does not make the copy
		 *   stop existing. `Staged_Copy_Repository::can_establish()` is where
		 *   revisions decide whether a copy may be *created*.
		 * - The kill switch. It stops staging; it does not release what is staged.
		 * - `DOING_AUTOSAVE`. An autosave of a published post writes a revision
		 *   row, which has its own ID and is not a published post, so it never
		 *   matches here. A write to the published row itself is not an autosave,
		 *   whatever request it was made from.
		 *
		 * Still ordered cheapest first: two string comparisons and an integer one
		 * before the single primary-key meta read.
		 */
		if ( 'publish' !== $live->post_status ) {
			return $verdict;
		}

		/*
		 * Only the staged fields whose value actually differs. Core
		 * merges the live row into `$postarr` before this hook sees it, so every
		 * write carries all three fields whether or not the writer touched them --
		 * diverting all three would overwrite staged work nobody asked to change,
		 * and a write that changes none of them must pass through as core.
		 */
		$changed = self::changed_staged_fields( $postarr, $live );

		if ( empty( $changed ) ) {
			return $verdict;
		}

		if ( $live_id === self::$sanctioned_id ) {
			return $verdict;
		}

		$verdict['live']    = $live;
		$verdict['changed'] = $changed;

		$staged_copy = Staged_Copy_Repository::find_for_live( $live_id );

		if ( $staged_copy instanceof WP_Post ) {
			/*
			 * Tier 1. No capability check and no user check: the rule holds as
			 * written, including for a write with no authenticated user.
			 *
			 * The answer is a refusal rather than a divert, and the difference is
			 * the whole of this rule. Diverting looked like the safer half of the same
			 * guarantee -- the live post is untouched either way -- but the value
			 * it diverted was assembled against the live row, not the staged one.
			 * An editor on the published post is looking at published words, so
			 * their save carries published words plus one change, and writing
			 * that into the copy reverts every staged change it did not know
			 * about. Per-field diffing bounded the damage to the fields that
			 * actually differ and no further: `content` is one field, so one
			 * edited paragraph took the whole staged body with it.
			 *
			 * There is no version of the divert that is safe without merging two
			 * bodies of text, which is a diff tool this plugin does not have and
			 * does not want. So the copy is the only place its own fields may be
			 * written from, and the published post says no until the copy is
			 * published or discarded.
			 */
			$verdict['staged_copy'] = $staged_copy;
			$verdict['channel']     = self::channel();
			$verdict['decision']    = self::BLOCK;

			return $verdict;
		}

		/*
		 * No staged copy, so nothing to contain. From here the question is
		 * whether this write should *start* staging, and the exits containment
		 * could not take apply again.
		 *
		 * Autosave writes its own revision row and never touches the live post,
		 * and diverting one would stage text the author has not decided to keep.
		 * Core defines the constant and offers no `wp_doing_autosave()`.
		 */
		if ( ! is_enabled() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return $verdict;
		}

		/*
		 * The write must leave the post published. A real status transition --
		 * unpublishing, scheduling -- is core's to make and is not staged. The
		 * status is read as core will resolve it, not as it was requested.
		 */
		if ( 'publish' !== self::effective_status( $postarr ) ) {
			return $verdict;
		}

		// No staged copy yet, so nothing to contain: this is a first write, and
		// what happens to it is a policy question rather than a containment one.
		return self::decide_first_write( $verdict );
	}

	/**
	 * The status this write will leave the post in, as core will resolve it.
	 *
	 * `wp_insert_post()` rewrites two requests after the hook the guard decides
	 * on: `future` with a date that is not in the future becomes `publish`, and
	 * `publish` with a date that is becomes `future`. Reading the requested
	 * status alone let a title change through as "scheduling" when what core
	 * went on to write was an ordinary update of a published post. Quick Edit
	 * sends exactly that request when the browser's clock is ahead of the
	 * site's.
	 *
	 * The date is resolved the way core resolves it at that point: the GMT
	 * column if the write carries one, otherwise the local one converted, and
	 * now if neither is set.
	 *
	 * @param array $postarr Slashed, sanitized post data.
	 * @return string The status core will store, for the two statuses it rewrites; otherwise the one requested.
	 */
	private static function effective_status( array $postarr ): string {
		$status = isset( $postarr['post_status'] ) ? (string) $postarr['post_status'] : '';

		if ( 'publish' !== $status && 'future' !== $status ) {
			return $status;
		}

		$unset    = array( '', '0000-00-00 00:00:00' );
		$date_gmt = isset( $postarr['post_date_gmt'] ) ? (string) $postarr['post_date_gmt'] : '';

		if ( in_array( $date_gmt, $unset, true ) ) {
			$date     = isset( $postarr['post_date'] ) ? (string) $postarr['post_date'] : '';
			$date_gmt = in_array( $date, $unset, true ) ? gmdate( 'Y-m-d H:i:s' ) : get_gmt_from_date( $date );
		}

		// Core's own comparison, to the same minute it rounds to.
		$in_future = strtotime( $date_gmt ) - strtotime( gmdate( 'Y-m-d H:i:59' ) ) >= MINUTE_IN_SECONDS;

		return $in_future ? 'future' : 'publish';
	}

	/**
	 * Whether this write would keep its staged fields off the published post.
	 *
	 * The narrow internal check the fail-closed backstop needs, and the only thing outside the guard that
	 * may ask: it runs the same predicate `divert()` runs, one hook earlier, with
	 * nothing written and no event fired. A surface that cannot represent staging
	 * uses it to refuse before the write is attempted.
	 *
	 * @param array $postarr Slashed, sanitized post data, as `wp_insert_post()` would see it.
	 * @return bool True when the write would divert, be established into a copy, or be refused.
	 */
	public static function would_divert( array $postarr ): bool {
		return in_array(
			self::classify( $postarr )['decision'],
			array( self::CONTAIN, self::ESTABLISH, self::REFUSE, self::BLOCK, self::BLOCK_STAGED_STATUS, self::BLOCK_MERGING ),
			true
		);
	}

	/**
	 * The staged copy this request diverted a write into, if it diverted one.
	 *
	 * @param int $live_id Published post ID.
	 * @return int The staged copy ID, or 0 when this request staged nothing for it.
	 */
	public static function staged_copy_engaged( int $live_id ): int {
		return isset( self::$engaged[ $live_id ] ) ? (int) self::$engaged[ $live_id ] : 0;
	}

	/**
	 * The staged copy that refused this request's write, if one did.
	 *
	 * For a surface that only learns the write failed after the fact. The classic
	 * editor is the one that needs it: `edit_post()` ignores what
	 * `wp_update_post()` returned, so without this it redirects saying "Post
	 * updated" over a save that wrote nothing.
	 *
	 * @param int $live_id Published post ID.
	 * @return int The staged copy ID, or 0 when this request refused nothing for it.
	 */
	public static function write_blocked_for( int $live_id ): int {
		return isset( self::$blocked[ $live_id ] ) ? (int) self::$blocked[ $live_id ] : 0;
	}

	/**
	 * What a refused write would be told on the command line, without refusing it.
	 *
	 * The refusal reaches WP-CLI as core's own `empty_content` failure --
	 * "Content, title, and excerpt are empty." -- because the hook the guard
	 * aborts through is the only one every transport passes and it cannot carry
	 * an error of its own. Someone scripting against a post with staged changes
	 * reads that the command is broken. This is the sentence printed ahead of
	 * it, saying what actually happened and what to do.
	 *
	 * @param array $postarr Slashed, sanitized post data, as `wp_insert_post()` would see it.
	 * @return string The explanation, or '' for a write that is not refused.
	 */
	public static function explain_refusal( array $postarr ): string {
		return self::refusal_explanation( self::classify( $postarr ) );
	}

	/**
	 * The explanation for one verdict.
	 *
	 * @param array{decision: string, live: ?WP_Post, staged_copy: ?WP_Post, changed: array<string, string>, channel: string} $verdict The verdict.
	 * @return string The explanation, or '' when the verdict is not a refusal.
	 */
	private static function refusal_explanation( array $verdict ): string {
		$live_id = $verdict['live'] instanceof WP_Post ? $verdict['live']->ID : 0;
		$copy_id = $verdict['staged_copy'] instanceof WP_Post ? $verdict['staged_copy']->ID : 0;

		switch ( $verdict['decision'] ) {
			case self::BLOCK:
				return sprintf(
					/* translators: 1: published post ID, 2: staged copy ID. */
					__( 'Staged Edits refused this write. Post %1$d has staged changes waiting in staged copy %2$d, so its title, content, and excerpt cannot be changed until they are published (wp staged-edits publish %2$d --user=<user>) or discarded. The error below is WordPress\'s own and names the wrong problem.', 'staged-edits' ),
					$live_id,
					$copy_id
				);

			case self::BLOCK_STAGED_STATUS:
				return sprintf(
					/* translators: %1$d: staged copy ID. */
					__( 'Staged Edits refused this write. Post %1$d is a staged copy and cannot be given another status. Publish it with wp staged-edits publish %1$d --user=<user>, or trash it to discard it. The error below is WordPress\'s own and names the wrong problem.', 'staged-edits' ),
					$copy_id
				);

			case self::BLOCK_MERGING:
				return sprintf(
					/* translators: %1$d: published post ID. */
					__( 'Staged Edits refused this write. Staged changes to post %1$d are being published. Try again once that finishes, or run wp staged-edits repair %1$d if it was interrupted. The error below is WordPress\'s own and names the wrong problem.', 'staged-edits' ),
					$live_id
				);
		}

		return '';
	}

	/**
	 * Prints an explanation on the command line, and nowhere else.
	 *
	 * A warning rather than an error: an error would end a script that is
	 * updating many posts at the first one with staged changes, and core's own
	 * failure for this post follows immediately either way.
	 *
	 * @param string $message The explanation, or '' to say nothing.
	 * @return void
	 */
	private static function tell_cli( string $message ): void {
		if ( '' === $message || 'cli' !== self::channel() || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::warning( $message );
	}

	/**
	 * Whether this request's write to a post was refused for a publish in progress.
	 *
	 * For the same after-the-fact surface `write_blocked_for()` serves, with a
	 * different thing to say: nothing here needs clearing, only waiting for.
	 *
	 * @param int $post_id Either post of the pair, as the write named it.
	 * @return bool True when this request refused a write to it mid-publish.
	 */
	public static function write_refused_mid_publish( int $post_id ): bool {
		return isset( self::$merging[ $post_id ] );
	}

	/**
	 * The published post a staged copy is being published to, if it is.
	 *
	 * Read from the copy's own pointer rather than through the validated pair:
	 * a finishing publish clears both pointers before it deletes the copy, and
	 * a missing pointer there must read as "no publish found" rather than be
	 * looked up some other way.
	 *
	 * @param WP_Post $staged_copy The staged copy being written to.
	 * @return int The published post's ID, or 0 when no publish is in progress.
	 */
	private static function published_post_mid_publish( WP_Post $staged_copy ): int {
		$live_id = (int) get_post_meta( $staged_copy->ID, Staged_Copy_Repository::LIVE_META, true );

		if ( $live_id <= 0 || null === Merge_Marker::get( $live_id ) ) {
			return 0;
		}

		return $live_id;
	}

	/**
	 * Decides what a first write to an unstaged post does.
	 *
	 * Four outcomes, mutually exclusive, at most one event between them:
	 *
	 * 1. The capability says yes, so the write publishes and nothing is announced.
	 *    An ordinary save by someone who may publish has never fired an event and
	 *    does not start now.
	 * 2. The write arrived from Quick Edit, whose row cannot show what staging did
	 *    to it, so it is refused.
	 * 3. No capability, but the write positively identifies as programmatic and
	 *    the seam is open: it publishes and says so.
	 * 4. Anything else stages -- or, while a publish owns the post and no copy
	 *    can be started, is refused until it finishes.
	 *
	 * A fourth answer sits before all three and announces nothing: a post staging
	 * could not cover at all publishes as core, because there is no copy to divert
	 * into and no gate anyone got around.
	 *
	 * The authenticated-user check lives here rather than up in the predicate, and
	 * the position is load-bearing: containment above must hold for a write with
	 * no user behind it. Here there is no such write to contain, no human waiting
	 * on a staged copy, and no user whose capability could be read -- so it
	 * publishes as core does.
	 *
	 * Channels are identified positively, and anything unrecognized stages. A
	 * default that published would let a front-end editor or a custom admin screen
	 * publish for a user without the capability, which is the exact defect this
	 * guard exists to close, surviving as the default branch. The valve for an
	 * integration that must keep publishing is a capability grant through
	 * `staged_edits_can_publish_directly`, not a transport nobody enumerated.
	 *
	 * @param array{decision: string, live: ?WP_Post, staged_copy: ?WP_Post, changed: array<string, string>, channel: string} $verdict The verdict so far, carrying the live post.
	 * @return array{decision: string, live: ?WP_Post, staged_copy: ?WP_Post, changed: array<string, string>, channel: string} The completed verdict.
	 */
	private static function decide_first_write( array $verdict ): array {
		$live = $verdict['live'];

		if ( ! $live instanceof WP_Post || get_current_user_id() <= 0 ) {
			return $verdict;
		}

		if ( Capabilities::current_user_can_publish_directly( $live->ID ) ) {
			return $verdict;
		}

		/*
		 * The preconditions the deliberate entry points already share, because
		 * `establish()` enforces none of its own -- its callers do. Without this
		 * the guard would create copies for types `Field_Lock` and `Fork` never
		 * attach to, where a copy nobody locks can be flipped to publish as a
		 * public duplicate, and copies during a merge that the merge then adopts
		 * and deletes. A refusal falls back to publishing as core: staging is not
		 * available here, so there is nothing to divert into.
		 *
		 * It is asked before the seam, not after, and that order is what keeps the
		 * audit trail honest. A write that publishes because staging was never
		 * available for this post did not publish because the seam is open, and
		 * closing the seam would not change what it did -- so announcing it as a
		 * carve-out would point a site at a remedy that cannot work.
		 *
		 * Tier 1 containment above deliberately keeps the wider predicate. The two
		 * answer different questions: what may be created, and what must be
		 * contained once it exists.
		 */
		$establishable = Staged_Copy_Repository::can_establish( $live );

		/*
		 * One refusal is not "staging does not apply here". A publish in
		 * progress means it applies and cannot start yet. The write is judged
		 * as any other first write is, and where the answer would have been
		 * to stage, it is refused instead: this user's saves stage, and
		 * falling through to core published their text directly in the gap a
		 * finishing -- or interrupted -- publish leaves behind.
		 */
		$merging = is_wp_error( $establishable )
			&& 'staged_edits_merge_in_progress' === $establishable->get_error_code();

		if ( is_wp_error( $establishable ) && ! $merging ) {
			return $verdict;
		}

		$channel            = self::channel();
		$verdict['channel'] = $channel;

		/*
		 * Ahead of the carve-out, deliberately. Quick Edit is a human surface, so
		 * it is not on the carve-out list and would otherwise stage here -- and a
		 * staged Quick Edit re-renders the row from the published post, which
		 * still holds the old title. The editor watches their change disappear
		 * with nothing to click. This is the backstop for a priority-0 handler
		 * that never ran, and `Admin_Surfaces` owns what the refusal says.
		 */
		if ( 'quickedit' === $channel ) {
			$verdict['decision'] = self::REFUSE;

			return $verdict;
		}

		if ( in_array( $channel, self::CARVE_OUT_CHANNELS, true ) && ! self::seam_closed( $live->ID ) ) {
			$verdict['decision'] = self::CARVE_OUT;

			return $verdict;
		}

		$verdict['decision'] = $merging ? self::BLOCK_MERGING : self::ESTABLISH;

		return $verdict;
	}

	/**
	 * Whether this site has closed the programmatic first-save seam.
	 *
	 * Open by default, and that is a decision rather than an oversight. Closing it
	 * by default would divert the writes of every programmatic client already
	 * running as a low-capability user -- sync plugins, headless publishers,
	 * WP-CLI scripts -- into staged copies nobody asked for and nobody is watching.
	 * And it would stop only a determined evader while the merge seam stays open,
	 * so the safety it buys is smaller than it looks.
	 *
	 * What it costs instead is disclosed: the seam is named, every use of it fires
	 * `staged_edits_published_via_carveout`, and this filter closes it for a site that
	 * wants those writes staged at the data layer.
	 *
	 * Containment is copy-scoped, so the seam reopens: discarding or merging a
	 * staged copy returns the post to its first-save state, where the carve-out
	 * applies again. Closing the seam is the remedy for a site that needs it shut.
	 *
	 * @param int $live_id Published post ID being written to.
	 * @return bool True when the write should stage rather than publish.
	 */
	private static function seam_closed( int $live_id ): bool {
		/**
		 * Filters whether a programmatic first save stages instead of publishing.
		 *
		 * Return true to close the seam site-wide:
		 *
		 *     add_filter( 'staged_edits_enforce_programmatic_first_save', '__return_true' );
		 *
		 * @since 0.1.0
		 *
		 * @param bool $enforce Whether to stage the write. Default false.
		 * @param int  $live_id Published post ID being written to.
		 */
		return (bool) apply_filters( 'staged_edits_enforce_programmatic_first_save', false, $live_id );
	}

	/**
	 * Puts the live post's own values back into the write it already diverted.
	 *
	 * Runs only for a post the empty-content hook armed, and only once per
	 * arming, so an unrelated write later in the same request cannot pick up a
	 * stale restore.
	 *
	 * The `post_modified` restore is not cosmetic. Core recomputes both modified
	 * columns on every update, and `Drift::has_drifted()` compares
	 * `post_modified_gmt` byte for byte against a baseline frozen at fork -- so
	 * without this, every contained write would leave the live post permanently
	 * reading as drifted and the author's next merge would be refused for a
	 * change that never happened. It is restored only when the write carries no
	 * change to any other field, because a write that also edits a non-staged
	 * field really did modify the live post and should say so.
	 *
	 * @param array $data    Slashed, processed row data about to be written.
	 * @param array $postarr Slashed, sanitized post data.
	 * @return array The row data to write.
	 */
	public static function neutralize( $data, $postarr ): array {
		$data = (array) $data;

		if ( ! is_array( $postarr ) ) {
			return $data;
		}

		$live_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;

		if ( $live_id <= 0 || ! isset( self::$neutralized[ $live_id ] ) ) {
			return $data;
		}

		$live = self::$neutralized[ $live_id ];

		unset( self::$neutralized[ $live_id ] );

		foreach ( Staged_Copy_Repository::STAGED_FIELDS as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				// Re-slashed: core unslashes this array the moment the filter returns.
				$data[ $field ] = wp_slash( (string) $live->$field );
			}
		}

		if ( self::changes_nothing_else( $data, $live ) ) {
			$data['post_modified']     = $live->post_modified;
			$data['post_modified_gmt'] = $live->post_modified_gmt;
		} elseif ( isset( self::$engaged[ $live_id ], $data['post_modified_gmt'] ) ) {
			/*
			 * This write really does modify the published post -- a slug, a
			 * date, an author sent along with the staged fields -- so its
			 * modified time moves, as it should. The copy it has just created
			 * took its drift baseline from before the write, and would read
			 * this save as somebody else's change. The baseline follows it.
			 */
			Staged_Copy_Repository::rebaseline(
				self::$engaged[ $live_id ],
				(string) wp_unslash( (string) $data['post_modified_gmt'] )
			);
		}

		return $data;
	}

	/**
	 * Drops an arming that its own write is never going to reach.
	 *
	 * `apply_filters()` runs every callback, so this sees the value core will
	 * actually act on. If something else on this hook aborts the update after the
	 * divert has already run, `neutralize()` never fires and the arming would sit
	 * there waiting for the next write to the same post in the same request --
	 * which it would then quietly restore to a stale snapshot. The divert itself
	 * stands: the staged copy holds the change and the event said so.
	 *
	 * @param bool  $maybe_empty Whether the write is about to be aborted.
	 * @param array $postarr     Slashed, sanitized post data.
	 * @return bool The decision, untouched.
	 */
	public static function disarm_on_abort( $maybe_empty, $postarr ): bool {
		$maybe_empty = (bool) $maybe_empty;

		if ( ! $maybe_empty || ! is_array( $postarr ) ) {
			return $maybe_empty;
		}

		$live_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;

		if ( $live_id > 0 ) {
			unset( self::$neutralized[ $live_id ] );
		}

		return $maybe_empty;
	}

	/**
	 * Records the REST request whose callback is about to run.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  The request.
	 * @return mixed The response, untouched.
	 */
	public static function remember_rest_request( $response, $handler, $request ) {
		if ( $request instanceof WP_REST_Request ) {
			self::$rest_request = $request;
		}

		return $response;
	}

	/**
	 * Forgets the REST request once its callback has finished.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  The request.
	 * @return mixed The response, untouched.
	 */
	public static function forget_rest_request( $response, $handler, $request ) {
		self::$rest_request = null;

		return $response;
	}

	/**
	 * Diverts the changed fields into the staged copy and arms the neutralizer.
	 *
	 * @param WP_Post               $live        The live post.
	 * @param WP_Post               $staged_copy Its staged copy.
	 * @param array<string, string> $changed     Unslashed staged fields that differ.
	 * @return bool True to abort the update, false to let it proceed as a no-op.
	 */
	private static function contain( WP_Post $live, WP_Post $staged_copy, array $changed ): bool {
		$written = self::write_to_staged_copy( $staged_copy->ID, $changed );

		if ( is_wp_error( $written ) ) {
			// The copy was created for this write alone. Left behind empty, it
			// would refuse the retry.
			Staged_Copy_Repository::abandon( $live->ID, $staged_copy->ID );

			Events::staging_write_failed( $live->ID, $written->get_error_code() );

			return true;
		}

		self::$neutralized[ $live->ID ] = $live;
		self::$engaged[ $live->ID ]     = $staged_copy->ID;

		Events::write_staged( $staged_copy->ID, $live->ID, self::channel() );

		return false;
	}

	/**
	 * Writes the changed staged fields onto the staged copy.
	 *
	 * @param int                   $staged_copy_id Staged copy post ID.
	 * @param array<string, string> $changed        Unslashed staged fields that differ.
	 * @return int|WP_Error The staged copy ID, or the reason the write failed.
	 */
	private static function write_to_staged_copy( int $staged_copy_id, array $changed ) {
		$update = array_merge( array( 'ID' => $staged_copy_id ), $changed );

		$previous_copy = self::$writing_copy_id;
		$previous_site = self::$writing_site_id;

		self::$writing_copy_id = $staged_copy_id;
		self::$writing_site_id = get_current_blog_id();

		try {
			// Slashed, because `wp_update_post()` merges the stored row and the
			// insert then strips one level of slashes off the whole array.
			$result = wp_update_post( wp_slash( $update ), true );
		} finally {
			self::$writing_copy_id = $previous_copy;
			self::$writing_site_id = $previous_site;
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( (int) $result <= 0 ) {
			return new WP_Error(
				'staged_edits_staged_copy_write_failed',
				__( 'The change could not be written to the staged copy.', 'staged-edits' )
			);
		}

		return (int) $result;
	}

	/**
	 * The staged fields whose incoming value differs from the live row.
	 *
	 * @param array   $postarr Slashed, sanitized post data.
	 * @param WP_Post $live    The live post.
	 * @return array<string, string> Unslashed values, keyed by field.
	 */
	private static function changed_staged_fields( array $postarr, WP_Post $live ): array {
		$changed = array();

		foreach ( Staged_Copy_Repository::STAGED_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $postarr ) || ! is_scalar( $postarr[ $field ] ) ) {
				continue;
			}

			// Unslashed before comparing: `$postarr` is slashed at this hook and
			// the live row read back from `get_post()` is not.
			$incoming = (string) wp_unslash( (string) $postarr[ $field ] );

			if ( $incoming !== (string) $live->$field ) {
				$changed[ $field ] = $incoming;
			}
		}

		return $changed;
	}

	/**
	 * Whether the write, once neutralized, changes nothing on the live row.
	 *
	 * Compared field by field against the stored row rather than against a list
	 * of known columns, so a column core adds later is covered without this
	 * having to hear about it.
	 *
	 * @param array   $data Slashed row data, staged fields already restored.
	 * @param WP_Post $live The live post as it was before the write.
	 * @return bool True when only the modified timestamps would change.
	 */
	private static function changes_nothing_else( array $data, WP_Post $live ): bool {
		foreach ( $data as $field => $value ) {
			if ( 'post_modified' === $field || 'post_modified_gmt' === $field ) {
				continue;
			}

			if ( ! is_scalar( $value ) ) {
				return false;
			}

			$stored = isset( $live->$field ) ? (string) $live->$field : '';

			if ( (string) wp_unslash( (string) $value ) !== $stored ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The transport this write arrived on.
	 *
	 * Best-effort by design, and worth saying so plainly: core exposes no request
	 * origin at this seam, so every arm below is an inference from a constant, a
	 * request header, or an admin page name. It mostly labels an event for a
	 * site's own audit trail. It never decides whether a post with a staged copy
	 * is locked. The one thing it does decide is a first save by a logged-in
	 * user without the direct-publish capability: Quick Edit is refused, and a
	 * token, XML-RPC or WP-CLI write publishes through the programmatic
	 * first-save seam while that is open. Every other channel stages.
	 *
	 * `rest-token` covers application passwords, OAuth, and anything else without
	 * a `wp_rest` nonce; those are not reliably distinguishable from each other at
	 * this seam and the distinction would not change what a listener does.
	 *
	 * @return string One of rest-cookie, rest-token, xmlrpc, classic, cli, cron,
	 *                quickedit, internal.
	 */
	public static function channel(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}

		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}

		if ( wp_doing_cron() ) {
			return 'cron';
		}

		if ( self::is_quick_edit() ) {
			return 'quickedit';
		}

		if ( self::$rest_request instanceof WP_REST_Request ) {
			return self::rest_channel( self::$rest_request );
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest-token';
		}

		if ( isset( $GLOBALS['pagenow'] ) && 'post.php' === $GLOBALS['pagenow'] ) {
			return 'classic';
		}

		return 'internal';
	}

	/**
	 * Whether a REST write is the editor's cookie save or a token client's.
	 *
	 * A valid `wp_rest` nonce is the only signal core offers, and it is the same
	 * one `Fork` reads. Token clients do not send it.
	 *
	 * @param WP_REST_Request $request The in-flight request.
	 * @return string Either rest-cookie or rest-token.
	 */
	private static function rest_channel( WP_REST_Request $request ): string {
		if ( ! is_user_logged_in() ) {
			return 'rest-token';
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! is_string( $nonce ) || '' === $nonce ) {
			return 'rest-token';
		}

		return false !== wp_verify_nonce( $nonce, 'wp_rest' ) ? 'rest-cookie' : 'rest-token';
	}

	/**
	 * Whether this is core's inline-save ajax request.
	 *
	 * @return bool True when the write came from Quick Edit.
	 */
	private static function is_quick_edit(): bool {
		// `wp_doing_ajax()` rather than the constant it wraps: it is core's own
		// reading of the same thing, `wp_die()` dispatches on it, and it is
		// filterable -- which is the only way a test can simulate an ajax request
		// without a define that outlives the rest of the suite.
		if ( ! wp_doing_ajax() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reads the action name to label an event; core's own inline-save handler owns the nonce check, and nothing here acts on request data.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		return 'inline-save' === $action;
	}
}
