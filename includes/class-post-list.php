<?php
/**
 * Staged state in the posts list, and the discard action.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows staged state where editors already look, and owns discarding.
 *
 * Core's posts list already has the two extension points this needs: the post
 * state label beside the title and the row actions beneath it. Using them means
 * staged work is visible without a screen of its own, and an editor finds
 * it while doing something else rather than by going looking.
 *
 * Discard is the other place in the plugin that destroys staged work, so it is
 * gated the same way the merge is: capability, nonce, and an explicit
 * confirmation. Row actions are ordinary links, so without a nonce an
 * irreversible force-delete would be one crafted URL away.
 */
final class Post_List {

	/**
	 * Query arg carrying the live post being discarded.
	 */
	private const ARG_POST = 'staged_edits_post';

	/**
	 * Admin-post action name.
	 */
	private const ACTION = 'staged_edits_discard';

	/**
	 * Admin-post action that begins staging.
	 */
	private const STAGE_ACTION = 'staged_edits_stage';

	/**
	 * Query arg selecting the staged-changes view of a posts list.
	 */
	public const VIEW_ARG = 'staged_edits_view';

	/**
	 * The one value that query arg takes.
	 */
	private const VIEW = 'staged';

	/**
	 * The column the staged-changes view adds, and what it sorts by.
	 */
	private const COLUMN  = 'staged_edits_publishing';
	private const ORDERBY = 'staged_edits_scheduled';

	/**
	 * How many staged copies of one post type the view will look at.
	 *
	 * The view is built from the copies, not from a meta query on the posts
	 * (see `staged_pairs()`), so it has to stop somewhere. A site with more
	 * staged changes than this at once has `wp staged-edits list`, which pages.
	 */
	private const VIEW_LIMIT = 500;

	/**
	 * Staged pairs already looked up this request, keyed by post type.
	 *
	 * @var array<string, array<int, int>>
	 */
	private static array $pairs = array();

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'current_screen', array( __CLASS__, 'register_view' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'limit_to_staged' ) );
		add_filter( 'the_posts', array( __CLASS__, 'prime_staged_copy_caches' ), 10, 2 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_state' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_discard' ) );
		add_action( 'admin_post_' . self::STAGE_ACTION, array( __CLASS__, 'handle_stage' ) );
		add_action( 'admin_notices', array( __CLASS__, 'discard_notice' ) );
	}

	/**
	 * Loads every staged copy on the screen in one query.
	 *
	 * Without this the label would load each staged copy separately and listing a
	 * hundred posts would issue a hundred extra queries. The pointers
	 * themselves are free: core primes post meta for the whole result set
	 * already, so reading them adds nothing.
	 *
	 * @param WP_Post[] $posts The listed posts.
	 * @param WP_Query  $query The query.
	 * @return WP_Post[] The posts, unchanged.
	 */
	public static function prime_staged_copy_caches( $posts, $query ) {
		if ( ! is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() || empty( $posts ) ) {
			return $posts;
		}

		self::prime( $posts );

		return $posts;
	}

	/**
	 * Loads the staged copies belonging to a set of posts.
	 *
	 * Separate from the filter so the gate and the work can each be checked on
	 * their own: a priming step that silently never runs looks identical to one
	 * that works.
	 *
	 * @param WP_Post[] $posts The posts.
	 * @return void
	 */
	public static function prime( array $posts ): void {
		$staged_copy_ids = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$staged_copy_id = (int) get_post_meta( $post->ID, Staged_Copy_Repository::STAGED_COPY_META, true );

			if ( $staged_copy_id > 0 ) {
				$staged_copy_ids[] = $staged_copy_id;
			}
		}

		if ( ! empty( $staged_copy_ids ) ) {
			/*
			 * Meta is primed alongside the posts, not skipped: validating a
			 * pointer reads the staged copy's reverse pointer, so priming only the
			 * post rows would still cost one meta query per row. Terms are not
			 * needed -- nothing here reads them.
			 */
			_prime_post_caches( $staged_copy_ids, false, true );
		}
	}

	/**
	 * Adds the staged label beside the post title.
	 *
	 * @param string[] $states Existing post states.
	 * @param WP_Post  $post   The post.
	 * @return string[] The states.
	 */
	public static function post_state( $states, $post ) {
		if ( ! $post instanceof WP_Post || ! self::has_staged_copy( $post ) ) {
			return $states;
		}

		/*
		 * Core's shape, with the one difference that matters: every state core
		 * adds in `get_post_states()` describes the post itself -- a Draft is a
		 * draft, a Scheduled post is scheduled -- and this one does not. This
		 * post is published and serving readers. What is staged is attached to
		 * it. So the noun stays: a row reading "Staged" claims the post is the
		 * staged thing, which is the opposite of what is true.
		 */
		$states['staged_edits'] = _x( 'Staged changes', 'post status', 'staged-edits' );

		if ( 'publish' !== $post->post_status ) {
			$states['staged_edits_stranded'] = _x( 'Cannot be published', 'post status', 'staged-edits' );
		}

		/*
		 * A second state rather than a longer first one, the
		 * same way `staged_edits_stranded` above is: core joins every state in this
		 * array with its own separator, so "Staged changes" stays one
		 * sentence a translator can work with on its own, and this is a
		 * fact about the schedule, not a rewording of what is staged.
		 *
		 * Mutually exclusive by construction: `Scheduled_Publish::schedule()`
		 * clears any recorded refusal the moment a new schedule is set, so a
		 * copy is never both at once.
		 */
		$staged_copy = Staged_Copy_Repository::find_for_live( $post->ID );

		if ( $staged_copy instanceof WP_Post ) {
			$schedule = Scheduled_Publish::scheduled( $staged_copy->ID );

			if ( null !== $schedule ) {
				/*
				 * With the time in it. "Scheduled" on its own answered whether
				 * and left when to be found by opening the post, on the one
				 * screen where somebody is looking across posts to see what is
				 * about to change.
				 */
				$states['staged_edits_scheduled'] = sprintf(
					/* translators: %s: the date and time the staged changes will publish, in the site's own formats. */
					_x( 'Scheduled for %s', 'post status', 'staged-edits' ),
					self::when( (string) $schedule['at_gmt'] )
				);
			} elseif ( null !== Scheduled_Publish::refusal( $staged_copy->ID ) ) {
				// "Stopped" rather than "refused" or "failed": from this list,
				// the fact worth saying is that it is not going to happen on
				// its own any more, not that something went wrong.
				$states['staged_edits_schedule_stopped'] = _x( 'Schedule stopped', 'post status', 'staged-edits' );
			}
		}

		return $states;
	}

	/**
	 * Adds the row action that opens the staged copy.
	 *
	 * @param array<string, string> $actions Existing row actions.
	 * @param WP_Post               $post    The post.
	 * @return array<string, string> The actions.
	 */
	public static function row_actions( $actions, $post ) {
		if ( ! $post instanceof WP_Post ) {
			return $actions;
		}

		if ( ! self::has_staged_copy( $post ) ) {
			/*
			 * Nothing staged yet: the row offers the way in, to exactly the
			 * people whose Update would publish. Anyone else stages by saving,
			 * so showing them "Stage changes" would offer a choice they do not
			 * have. The shared preconditions keep this link honest too --
			 * offering it for a type staging does not cover, or one without
			 * revisions, would offer an action the handler must refuse.
			 */
			if (
				is_enabled()
				&& current_user_can( 'edit_post', $post->ID )
				&& Capabilities::current_user_can_publish_directly( $post->ID )
				&& true === Staged_Copy_Repository::can_establish( $post )
			) {
				$actions[ self::STAGE_ACTION ] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( self::stage_url( $post->ID ) ),
					esc_html__( 'Stage changes', 'staged-edits' )
				);
			}

			return $actions;
		}

		$staged_copy = Staged_Copy_Repository::find_for_live( $post->ID );

		if ( ! $staged_copy instanceof WP_Post || ! Capabilities::current_user_can_manage( $staged_copy->ID ) ) {
			return $actions;
		}

		/*
		 * Two actions, not four. Core's own row already carries Edit, Quick
		 * Edit, Trash, and View, and a row reading "... | Review staged changes
		 * | Edit staged changes | Discard staged changes" is a wall of text
		 * wrapping onto a second line. Reviewing and discarding are decisions
		 * about the staged copy, so they are offered where that copy is open.
		 *
		 * Previewing is not a decision. It is the row's own View, for the
		 * version that is not live yet: what a reader will see once this
		 * publishes, without opening an editor to find out.
		 */
		$actions['staged_edits_open'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( (string) get_edit_post_link( $staged_copy->ID ) ),
			esc_html__( 'Edit staged changes', 'staged-edits' )
		);

		$preview = (string) get_preview_post_link( $staged_copy );

		if ( '' !== $preview && is_post_type_viewable( $staged_copy->post_type ) ) {
			$actions['staged_edits_preview'] = sprintf(
				'<a href="%s" rel="bookmark">%s</a>',
				esc_url( $preview ),
				esc_html__( 'Preview changes', 'staged-edits' )
			);
		}

		return $actions;
	}

	/**
	 * Whether this request is the staged-changes view of a posts list.
	 *
	 * @return bool True when the view is selected.
	 */
	public static function is_staged_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects which rows a list shows, like core's own post_status argument; it changes nothing.
		return is_admin() && isset( $_GET[ self::VIEW_ARG ] ) && self::VIEW === sanitize_key( wp_unslash( $_GET[ self::VIEW_ARG ] ) );
	}

	/**
	 * Adds the view to the posts list of every post type that stages.
	 *
	 * Each post signals its own staged state well. Nothing gathered them: to
	 * find out what was about to change on the site, and when, an editor had
	 * to already know which post to open. A scheduled publish is exactly the
	 * case where nobody is looking at the post when it goes live.
	 *
	 * A view on the list core already has, beside All and Published, rather
	 * than a screen of the plugin's own.
	 *
	 * @param \WP_Screen $screen The current screen.
	 * @return void
	 */
	public static function register_view( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base || '' === (string) $screen->post_type ) {
			return;
		}

		if ( ! in_array( $screen->post_type, staged_post_types(), true ) ) {
			return;
		}

		add_filter( "views_{$screen->id}", array( __CLASS__, 'add_view' ) );

		if ( ! self::is_staged_view() ) {
			return;
		}

		// The column says when each will publish, which only this view is
		// about; every other view keeps exactly the columns it had.
		add_filter( "manage_{$screen->post_type}_posts_columns", array( __CLASS__, 'add_column' ) );
		add_filter( "manage_{$screen->id}_sortable_columns", array( __CLASS__, 'sortable_column' ) );
		add_action( "manage_{$screen->post_type}_posts_custom_column", array( __CLASS__, 'render_column' ), 10, 2 );
	}

	/**
	 * The published posts of one type that have a staged copy.
	 *
	 * Found from the copies rather than with a meta query on the posts. A
	 * staged copy is a post in a status of its own, so "every staged copy of
	 * this type" is an ordinary indexed query; "every post carrying this meta
	 * key" is the slow kind this plugin does not make anywhere. Each copy names
	 * its post, and each pair is validated the way a pointer always is.
	 *
	 * @param string $post_type Post type name.
	 * @return array<int, int> Published post ID => staged copy ID.
	 */
	public static function staged_pairs( string $post_type ): array {
		if ( isset( self::$pairs[ $post_type ] ) ) {
			return self::$pairs[ $post_type ];
		}

		$copies = new WP_Query(
			array(
				'post_type'              => $post_type,
				'post_status'            => Status::NAME,
				'posts_per_page'         => self::VIEW_LIMIT,
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'ignore_sticky_posts'    => true,
			)
		);

		$candidates = array();

		foreach ( $copies->posts as $copy ) {
			$live_id = (int) get_post_meta( $copy->ID, Staged_Copy_Repository::LIVE_META, true );

			if ( $live_id > 0 ) {
				$candidates[ $live_id ] = $copy->ID;
			}
		}

		if ( ! empty( $candidates ) ) {
			// One query for the posts and their meta, which validating each
			// pair below would otherwise read one at a time.
			_prime_post_caches( array_keys( $candidates ), false, true );
		}

		$pairs = array();

		foreach ( $candidates as $live_id => $copy_id ) {
			if ( 'trash' === get_post_status( $live_id ) ) {
				continue;
			}

			if ( Staged_Copy_Repository::pointers_agree( $live_id, $copy_id ) ) {
				$pairs[ $live_id ] = $copy_id;
			}
		}

		self::$pairs[ $post_type ] = $pairs;

		return $pairs;
	}

	/**
	 * Forgets what `staged_pairs()` looked up.
	 *
	 * For a long-running process and for tests; a web request reads it once.
	 *
	 * @return void
	 */
	public static function forget_pairs(): void {
		self::$pairs = array();
	}

	/**
	 * Adds "Staged changes (n)" beside All, Published, and the rest.
	 *
	 * Shown only when there is something in it, the way core shows Drafts
	 * only when there are drafts -- and whenever it is the view being looked
	 * at, so emptying it does not remove the link somebody just followed.
	 *
	 * @param array<string, string> $views The list's views.
	 * @return array<string, string> The views.
	 */
	public static function add_view( $views ): array {
		$views  = (array) $views;
		$screen = get_current_screen();

		if ( ! $screen instanceof \WP_Screen ) {
			return $views;
		}

		$count   = count( self::staged_pairs( (string) $screen->post_type ) );
		$current = self::is_staged_view();

		if ( 0 === $count && ! $current ) {
			return $views;
		}

		$views['staged_edits'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url(
				add_query_arg(
					array(
						'post_type'    => $screen->post_type,
						self::VIEW_ARG => self::VIEW,
					),
					admin_url( 'edit.php' )
				)
			),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html_x( 'Staged changes', 'posts list view', 'staged-edits' ),
			esc_html( number_format_i18n( $count ) )
		);

		return $views;
	}

	/**
	 * Narrows the posts list to posts with a staged copy, when that view is selected.
	 *
	 * @param WP_Query $query The query about to run.
	 * @return void
	 */
	public static function limit_to_staged( $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->is_main_query() || ! self::is_staged_view() ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base ) {
			return;
		}

		$pairs = self::staged_pairs( (string) $screen->post_type );

		if ( empty( $pairs ) ) {
			// `post__in` with nothing in it means "no restriction" to core.
			$query->set( 'post__in', array( 0 ) );

			return;
		}

		$live_ids = array_keys( $pairs );

		if ( self::ORDERBY === $query->get( 'orderby' ) ) {
			/*
			 * The time lives on the staged copy, not on the post being
			 * listed, so the database cannot order by it without a join on
			 * meta. The set is already in hand and bounded, so it is ordered
			 * here and the query is told to keep that order.
			 */
			$descending = 'desc' === strtolower( (string) $query->get( 'order' ) );
			$live_ids   = self::by_scheduled_time( $pairs, $descending );

			$query->set( 'orderby', 'post__in' );
		}

		$query->set( 'post__in', $live_ids );
	}

	/**
	 * Published post IDs, ordered by when their staged changes will publish.
	 *
	 * Unscheduled posts go last in either direction: the question the sort
	 * answers is what is about to go out, and they are not.
	 *
	 * @param array<int, int> $pairs      Published post ID => staged copy ID.
	 * @param bool            $descending Latest first.
	 * @return int[] Published post IDs.
	 */
	private static function by_scheduled_time( array $pairs, bool $descending ): array {
		$scheduled   = array();
		$unscheduled = array();

		foreach ( $pairs as $live_id => $copy_id ) {
			$schedule = Scheduled_Publish::scheduled( $copy_id );

			if ( null === $schedule ) {
				$unscheduled[] = $live_id;
			} else {
				$scheduled[ $live_id ] = (string) $schedule['at_gmt'];
			}
		}

		if ( $descending ) {
			arsort( $scheduled );
		} else {
			asort( $scheduled );
		}

		return array_merge( array_keys( $scheduled ), $unscheduled );
	}

	/**
	 * Adds the "Publishing" column, ahead of the date.
	 *
	 * @param array<string, string> $columns The list's columns.
	 * @return array<string, string> The columns.
	 */
	public static function add_column( $columns ): array {
		$columns = (array) $columns;
		$added   = array( self::COLUMN => _x( 'Publishing', 'posts list column', 'staged-edits' ) );

		if ( ! isset( $columns['date'] ) ) {
			return $columns + $added;
		}

		$position = (int) array_search( 'date', array_keys( $columns ), true );

		return array_slice( $columns, 0, $position, true ) + $added + array_slice( $columns, $position, null, true );
	}

	/**
	 * Makes that column sortable.
	 *
	 * @param array<string, mixed> $columns The sortable columns.
	 * @return array<string, mixed> The sortable columns.
	 */
	public static function sortable_column( $columns ): array {
		$columns                 = (array) $columns;
		$columns[ self::COLUMN ] = self::ORDERBY;

		return $columns;
	}

	/**
	 * Prints when a post's staged changes will publish.
	 *
	 * @param string $column  The column being printed.
	 * @param int    $post_id The post in this row.
	 * @return void
	 */
	public static function render_column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$staged_copy = Staged_Copy_Repository::find_for_live( (int) $post_id );

		if ( ! $staged_copy instanceof WP_Post ) {
			return;
		}

		$schedule = Scheduled_Publish::scheduled( $staged_copy->ID );

		if ( null !== $schedule ) {
			echo esc_html( self::when( (string) $schedule['at_gmt'] ) );

			return;
		}

		if ( null !== Scheduled_Publish::refusal( $staged_copy->ID ) ) {
			echo esc_html_x( 'Schedule stopped', 'post status', 'staged-edits' );

			return;
		}

		// Core's own shape for an empty cell: a dash to look at, words to hear.
		printf(
			'<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">%s</span>',
			esc_html__( 'Not scheduled', 'staged-edits' )
		);
	}

	/**
	 * A GMT datetime, formatted for the site to read.
	 *
	 * The site's own date and time formats in the site's own timezone, the
	 * same reading the editor's notices and Summary row give.
	 *
	 * @param string $gmt MySQL datetime, GMT.
	 * @return string The formatted date and time, or '' when there is nothing to format.
	 */
	private static function when( string $gmt ): string {
		$timestamp = '' === $gmt ? false : strtotime( $gmt . ' GMT' );

		if ( false === $timestamp ) {
			return '';
		}

		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * The nonced URL that begins staging from the list.
	 *
	 * @param int $live_id Live post ID.
	 * @return string The URL.
	 */
	public static function stage_url( int $live_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'       => self::STAGE_ACTION,
					self::ARG_POST => $live_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::STAGE_ACTION . '_' . $live_id
		);
	}

	/**
	 * Begins staging from the posts list.
	 *
	 * The same establishment the editor's control and the redirected save use,
	 * with nothing to write: the copy holds the published content and the
	 * editor opens on it. Where a copy already exists this lands on it, so a
	 * stale row action never creates a second copy.
	 *
	 * @return void
	 */
	public static function handle_stage(): void {
		$live_id = isset( $_REQUEST[ self::ARG_POST ] ) ? absint( $_REQUEST[ self::ARG_POST ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified on the next line, against this value.

		check_admin_referer( self::STAGE_ACTION . '_' . $live_id );

		$live = get_post( $live_id );

		if (
			! is_enabled()
			|| ! $live instanceof WP_Post
			|| ! current_user_can( 'edit_post', $live->ID )
		) {
			wp_die( esc_html__( 'There is no published post here to stage a change to.', 'staged-edits' ) );
		}

		// The same preconditions the REST route enforces, so a stale or
		// crafted URL cannot begin staging the route would refuse.
		$establishable = Staged_Copy_Repository::can_establish( $live );

		if ( is_wp_error( $establishable ) ) {
			wp_die( esc_html( $establishable->get_error_message() ) );
		}

		$staged_copy = Staged_Copy_Repository::establish( $live );

		if ( is_wp_error( $staged_copy ) ) {
			wp_die( esc_html( $staged_copy->get_error_message() ) );
		}

		wp_safe_redirect( (string) get_edit_post_link( $staged_copy->ID, 'raw' ) );
		exit;
	}

	/**
	 * The nonced URL that begins a discard.
	 *
	 * @param int $live_id Live post ID.
	 * @return string The URL.
	 */
	public static function discard_url( int $live_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'       => self::ACTION,
					self::ARG_POST => $live_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $live_id
		);
	}

	/**
	 * Handles a discard request.
	 *
	 * Order is deliberate: capability and nonce are both checked before the
	 * confirmation is even offered, so an unauthorized request never learns
	 * whether staged changes exist.
	 *
	 * @return void
	 */
	public static function handle_discard(): void {
		$live_id = isset( $_REQUEST[ self::ARG_POST ] ) ? absint( $_REQUEST[ self::ARG_POST ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified on the next line, against this value.

		check_admin_referer( self::ACTION . '_' . $live_id );

		$staged_copy = Staged_Copy_Repository::find_for_live( $live_id );

		if ( ! $staged_copy instanceof WP_Post || ! Capabilities::current_user_can_manage( $staged_copy->ID ) ) {
			wp_die(
				esc_html__( 'You are not allowed to discard these staged changes.', 'staged-edits' ),
				'',
				array( 'response' => 403 )
			);
		}

		/*
		 * Not while it is being published. Discarding a copy halfway through
		 * its own publish deletes what the publish is working from: the
		 * published post is left holding staged revisions of text that never
		 * went live, and a marker naming a copy that no longer exists. Asked
		 * before the confirmation, so nobody confirms something that will then
		 * be refused.
		 */
		if ( null !== Merge_Marker::get( $live_id ) ) {
			wp_die(
				esc_html__( 'These staged changes are being published, so they cannot be discarded. If that publish was interrupted, open the post to resume it.', 'staged-edits' ),
				'',
				array( 'response' => 409 )
			);
		}

		if ( empty( $_REQUEST['staged_edits_confirmed'] ) ) {
			self::confirm( $live_id, $staged_copy );
		}

		// Read before the delete; afterwards there is nothing left to ask.
		$post_type = $staged_copy->post_type;

		Staged_Copy_Repository::unlink( $live_id, $staged_copy->ID );

		// Force-delete, never trash. A trashed staged copy keeps a full copy of
		// unreviewed content discoverable in the admin after it was discarded.
		wp_delete_post( $staged_copy->ID, true );

		/*
		 * Back to the post type's list, the way core's row actions behave.
		 *
		 * Not `wp_get_referer()`: the confirmation step means the referer is
		 * this handler's own URL, so redirecting there re-enters the handler
		 * with the work already done and reports a failure for a discard that
		 * actually succeeded. Not the post's editor either, because the block
		 * editor does not surface classic admin notices and the discard would
		 * complete with no visible outcome.
		 */
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'       => $post_type,
					'staged_edits_discarded' => $live_id,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * Shows the confirmation, then stops.
	 *
	 * Staged work cannot be recovered once discarded, and there is no trash to
	 * fall back on, so the confirmation says exactly that rather than asking a
	 * generic "are you sure".
	 *
	 * @param int     $live_id Live post ID.
	 * @param WP_Post $staged_copy  The staged copy.
	 * @return void
	 */
	private static function confirm( int $live_id, WP_Post $staged_copy ): void {
		$message = sprintf(
			'<h1>%s</h1><p>%s</p><p><a class="button button-primary" href="%s">%s</a> <a class="button" href="%s">%s</a></p>',
			esc_html__( 'Discard staged changes?', 'staged-edits' ),
			esc_html(
				sprintf(
					/* translators: %s: post title. */
					__( 'The staged changes to "%s" will be permanently deleted. They cannot be restored, and the published post keeps serving what it serves now.', 'staged-edits' ),
					get_the_title( $live_id )
				)
			),
			esc_url( add_query_arg( 'staged_edits_confirmed', '1', self::discard_url( $live_id ) ) ),
			esc_html__( 'Discard permanently', 'staged-edits' ),
			esc_url( (string) get_edit_post_link( $staged_copy->ID, 'raw' ) ),
			esc_html__( 'Keep editing', 'staged-edits' )
		);

		wp_die(
			wp_kses_post( $message ),
			esc_html__( 'Discard staged changes?', 'staged-edits' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Confirms a discard happened, on the post the changes were staged against.
	 *
	 * @return void
	 */
	public static function discard_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of an outcome; the action itself was nonced.
		if ( empty( $_GET['staged_edits_discarded'] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html__( 'The staged changes were discarded. The published post is unchanged.', 'staged-edits' )
		);
	}

	/**
	 * Whether a post has a valid staged copy.
	 *
	 * @param WP_Post $post The post.
	 * @return bool True when staged changes exist.
	 */
	private static function has_staged_copy( WP_Post $post ): bool {
		if ( Status::is_staged( $post ) ) {
			return false;
		}

		return Staged_Copy_Repository::find_for_live( $post->ID ) instanceof WP_Post;
	}
}
