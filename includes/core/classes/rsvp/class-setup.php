<?php
/**
 * File comment block for Setup class.
 *
 * This file contains the definition of the Setup class, which handles
 * setup tasks related to RSVP functionality within the GatherPress plugin.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.30.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Rsvp as Rsvp_Block;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Flag\Check_In_Registry;
use GatherPress\Core\Rsvp\Flag\Rest_Api as Flag_Rest_Api;
use GatherPress\Core\Rsvp\Flag\Setup as Flag_Setup;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Block_Type_Registry;
use WP_Comment;
use WP_Post;

/**
 * Handles setup tasks related to RSVP functionality.
 *
 * The Setup class initializes necessary hooks and configurations for managing RSVPs.
 * It registers a custom taxonomy for RSVPs and adjusts comment counts specifically for events.
 * Also owns instantiation of the Rsvp\* sibling singletons (Cleanup, Form, Query, Token) so
 * the outer `Setup::instantiate_classes()` can hand off the whole rsvp subsystem with a
 * single `Rsvp\Setup::get_instance()` line — same shape as `Settings::instantiate_classes()`.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.34.0
 */
final class Setup {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The field the button on a magic link's page sends to confirm the RSVP.
	 *
	 * @since 0.37.2
	 * @var string
	 */
	public const CONFIRM_FIELD = 'gatherpress_rsvp_confirm';

	/**
	 * The RSVP list table instance.
	 *
	 * @since 0.34.0
	 * @var List_Table|null
	 */
	protected $list_table = null;

	/**
	 * Post IDs awaiting their RSVP default at shutdown, keyed by site ID.
	 *
	 * Keyed by post ID so a post saved more than once in a request is only
	 * resolved once, and by site so a post inserted inside switch_to_blog()
	 * is resolved on its own site. See `maybe_set_rsvp_meta_default()` for
	 * why the default is deferred.
	 *
	 * @since 0.37.3
	 *
	 * @var array<int, array<int, bool>>
	 */
	protected array $pending_rsvp_defaults = array();

	/**
	 * Class constructor.
	 *
	 * Instantiates the sibling Rsvp\* singletons before wiring hooks so
	 * `Setup::instantiate_classes()` can hand off the whole rsvp
	 * subsystem with a single `Rsvp\Setup::get_instance()` line — same
	 * shape as `Settings::instantiate_classes()`.
	 *
	 * @since 0.34.0
	 */
	protected function __construct() {
		$this->instantiate_classes();
		$this->setup_hooks();
	}

	/**
	 * Instantiate each Rsvp\* sibling singleton.
	 *
	 * Keeps the outer `Setup::instantiate_classes()` slim — adding a new
	 * Rsvp\* class lands as a single line here rather than edits to
	 * Setup. Each subclass is a singleton, so repeat calls are safe.
	 *
	 * @since 0.34.0
	 * @since TBD    Instantiates Occurrence_Link.
	 * @since 0.37.3 Instantiates Comment_Access.
	 * @since TBD    Instantiates Rest_Api.
	 * @since TBD    Instantiates External_Id.
	 * @since TBD    Instantiates Schedule_Change_Email.
	 * @since TBD    Instantiates Schedule_Change_Job.
	 * @since TBD    Instantiates Counts.
	 *
	 * @return void
	 */
	protected function instantiate_classes(): void {
		Abilities::get_instance();
		Check_In_Registry::get_instance();
		Cleanup::get_instance();
		Comment_Access::get_instance();
		Counts::get_instance();
		Email::get_instance();
		External_Id::get_instance();
		Flag_Setup::get_instance();
		Flag_Rest_Api::get_instance();
		Form::get_instance();
		Occurrence_Link::get_instance();
		Query::get_instance();
		Provider_Registry::get_instance();
		Rest_Api::get_instance();
		Schedule_Change_Email::get_instance();
		Schedule_Change_Job::get_instance();
		Waiting_List::get_instance();
	}

	/**
	 * Gets the per page option name for RSVP list table.
	 *
	 * @since 0.34.0
	 *
	 * @return string The per page option name.
	 */
	private function get_per_page_option(): string {
		return sprintf( '%s_per_page', Rsvp::COMMENT_TYPE );
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.34.0
	 * @since 0.37.3 Leaves the comment notification and comment text hooks to `Comment_Access`.
	 * @since TBD    Removes a deleted RSVP's terms.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'register_taxonomy' ) );
		add_action( 'deleted_comment', array( $this, 'delete_terms' ), 10, 2 );
		// Priority 11 ensures post types are already registered (priority 10) before removing RSVP support.
		add_action( 'init', array( $this, 'maybe_disable_rsvp' ), 11 );
		// After the event taxonomies are registered at 11 and occurrences share them from 13, since it reads the event.
		// Without its status, a canceled event would look scheduled.
		add_action( 'init', array( $this, 'handle_rsvp_token' ), 14 );
		// Before the capacity check at 10, so nothing it does reads the old list.
		add_action( 'transition_comment_status', array( $this, 'clear_responses_cache' ), 9, 3 );
		add_action( 'transition_comment_status', array( $this, 'enforce_capacity_on_approval' ), 10, 3 );
		add_action( 'transition_comment_status', array( $this, 'track_unapproval' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'maybe_set_rsvp_meta_default' ), 10, 3 );
		add_action( 'admin_menu', array( $this, 'add_rsvp_submenu_page' ) );
		add_filter( 'allowed_block_types_all', array( $this, 'filter_rsvp_block_types' ) );

		add_filter(
			sprintf( 'set_screen_option_%s_per_page', Rsvp::COMMENT_TYPE ),
			array( $this, 'set_rsvp_screen_options' ),
			10,
			3
		);
		add_filter( 'parent_file', array( $this, 'highlight_admin_menu' ) );
		add_filter( 'get_comments_number', array( $this, 'adjust_comments_number' ), 10, 2 );
		add_filter( Assets::CONFIG_FILTER, array( $this, 'add_script_config' ) );
	}

	/**
	 * Send what the RSVP window's fields share with the server to JavaScript.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The values sent so far.
	 *
	 * @return array<string, mixed> The values, with these.
	 */
	public function add_script_config( array $data ): array {
		$data['rsvpClosesBeforeMeta'] = Rsvp::CLOSES_BEFORE_META;
		$data['rsvpOpensBeforeMeta']  = Rsvp::OPENS_BEFORE_META;
		$data['rsvpWindowMaxAmount']  = Window_Offset::MAX_AMOUNT;

		return $data;
	}

	/**
	 * Register custom comment taxonomy for RSVPs.
	 *
	 * Registers a custom taxonomy 'gatherpress_rsvp' for managing RSVP related functionalities
	 * specifically for comments.
	 *
	 * @since 0.34.0
	 * @since TBD    Leaves both taxonomies out of the REST API.
	 *
	 * @return void
	 */
	public function register_taxonomy(): void {
		// No register_taxonomy_for_object_type() here (#1639): core requires a
		// post type object and returns false for 'comment'. Neither taxonomy is
		// in REST: GatherPress reads them in PHP only, and the RSVP routes
		// report each response's status themselves.
		register_taxonomy(
			Status::TAXONOMY,
			'comment',
			array(
				'labels'             => array(),
				'hierarchical'       => false,
				'public'             => true,
				'show_ui'            => false,
				'show_admin_column'  => false,
				'query_var'          => true,
				'publicly_queryable' => false,
				'rewrite'            => false,
				'show_in_rest'       => false,
			)
		);

		register_taxonomy(
			Provider::TAXONOMY,
			'comment',
			array(
				'labels'             => array(),
				'hierarchical'       => false,
				'public'             => true,
				'show_ui'            => false,
				'show_admin_column'  => false,
				'query_var'          => true,
				'publicly_queryable' => false,
				'rewrite'            => false,
				'show_in_rest'       => false,
			)
		);
	}

	/**
	 * Remove an RSVP's status and provider when it is deleted.
	 *
	 * WordPress core deletes a comment's meta with it but never its terms, so
	 * without this their rows would be left behind, and the counts of the
	 * status and provider terms would still include the RSVP. `Flag\Setup`
	 * removes the flags the same way. A trashed RSVP keeps its terms, since
	 * it can be restored.
	 *
	 * The check reads the comment object the action passes, since the row is
	 * gone by the time `deleted_comment` fires.
	 *
	 * @since TBD
	 *
	 * @param int|string $comment_id The deleted comment ID.
	 * @param WP_Comment $comment    The deleted comment.
	 *
	 * @return void
	 */
	public function delete_terms( $comment_id, WP_Comment $comment ): void {
		if ( ! Rsvp::is_comment_type( $comment ) ) {
			return;
		}

		wp_delete_object_term_relationships( (int) $comment_id, array( Status::TAXONOMY, Provider::TAXONOMY ) );
	}

	/**
	 * Disables RSVP sitewide when the master RSVP switch is turned off.
	 *
	 * Removes the `gatherpress-rsvp` post type support from all post types
	 * that currently support it. This causes all existing `post_type_supports()`
	 * guards throughout the plugin to return false, effectively disabling RSVP
	 * functionality without requiring individual checks everywhere.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function maybe_disable_rsvp(): void {
		if ( 'disabled' !== Settings::get_instance()->get( 'rsvp_mode' ) ) {
			return;
		}

		foreach ( get_post_types_by_support( Rsvp::SUPPORT ) as $post_type ) {
			remove_post_type_support( $post_type, Rsvp::SUPPORT );
		}
	}

	/**
	 * Filters RSVP blocks out of the allowed block types when RSVP is globally disabled.
	 *
	 * Removes all `gatherpress/rsvp*` blocks from the block inserter while leaving
	 * existing RSVP blocks already placed in posts fully intact for editing.
	 *
	 * @since 0.34.0
	 *
	 * @param bool|string[] $allowed_block_types Array of block type slugs or true for all blocks.
	 *
	 * @return bool|string[] Filtered allowed block types.
	 */
	public function filter_rsvp_block_types( $allowed_block_types ): bool|array {
		$settings         = Settings::get_instance();
		$remove_all_rsvp  = 'disabled' === $settings->get( 'rsvp_mode' );
		$remove_open_form = ! $settings->get( 'enable_open_rsvp' );

		if ( ! $remove_all_rsvp && ! $remove_open_form ) {
			return $allowed_block_types;
		}

		// Build list from all registered blocks when all are currently allowed.
		if ( true === $allowed_block_types ) {
			$allowed_block_types = array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() );
		}

		if ( is_array( $allowed_block_types ) ) {
			return array_values(
				array_filter(
					$allowed_block_types,
					static function ( $name ) use ( $remove_all_rsvp, $remove_open_form ): bool {
						if ( $remove_all_rsvp && str_contains( $name, 'gatherpress/rsvp' ) ) {
							return false;
						}
						if ( $remove_open_form && 'gatherpress/rsvp-form' === $name ) {
							return false;
						}
						return true;
					}
				)
			);
		}

		return $allowed_block_types;
	}

	/**
	 * Get user identifier for RSVP operations.
	 *
	 * Returns the current user ID if logged in, or the email address from
	 * the event's RSVP session cookie if the magic link was clicked.
	 *
	 * @since 0.34.0
	 * @since 0.37.0 Reads the session cookie for `$post_id` instead of the URL token.
	 *
	 * @param int $post_id The event's post ID. Defaults to the current post.
	 *
	 * @return string|int User ID if logged in, email address if via token, or 0 if neither.
	 */
	public function get_user_identifier( int $post_id = 0 ): string|int {
		$user_identifier = get_current_user_id();
		$rsvp_token      = Token::from_cookie( $post_id ? $post_id : (int) get_the_ID() );

		if ( $rsvp_token ) {
			$user_identifier = $rsvp_token->get_email();
		}

		return $user_identifier;
	}

	/**
	 * Adjusts the number of comments displayed for event posts.
	 *
	 * Retrieves and returns the count of approved RSVP comments for event posts.
	 *
	 * @since 0.34.0
	 *
	 * @param int $comments_number The original number of comments.
	 * @param int $post_id         The ID of the post.
	 *
	 * @return int Adjusted number of comments.
	 */
	public function adjust_comments_number( int $comments_number, int $post_id ): int {
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
			return $comments_number;
		}

		$comment_count = get_comment_count( $post_id );

		return $comment_count['approved'];
	}

	/**
	 * Clears an event's stored attendee list when the status of one of its RSVPs changes.
	 *
	 * Covers a moderator approving, unapproving, trashing or deleting an RSVP,
	 * or marking it as spam, on any screen or in code.
	 *
	 * @since TBD
	 *
	 * @param string     $new_status The new comment status, or `delete` for a deleted comment.
	 * @param string     $old_status The old comment status.
	 * @param WP_Comment $comment    The comment.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's transition_comment_status hook signature.
	 *
	 * @return void
	 */
	public function clear_responses_cache( string $new_status, string $old_status, WP_Comment $comment ): void {
		if ( Rsvp::is_comment_type( $comment ) ) {
			( new Cache( (int) $comment->comment_post_ID ) )->delete();
		}
	}

	/**
	 * Keeps a newly approved RSVP within the event's capacity.
	 *
	 * Covers every way a pending RSVP gets approved: the email link, the
	 * comments screen, and code or REST requests that approve comments. For
	 * a repeating event, the capacity is the RSVP's occurrence's.
	 *
	 * @since 0.37.0
	 * @since TBD    Checks the RSVP's own occurrence of a repeating event.
	 *
	 * @param string     $new_status The new comment status.
	 * @param string     $old_status The old comment status.
	 * @param WP_Comment $comment    The comment.
	 *
	 * @return void
	 */
	public function enforce_capacity_on_approval(
		string $new_status,
		string $old_status,
		WP_Comment $comment
	): void {
		if ( 'approved' !== $new_status || 'approved' === $old_status || ! Rsvp::is_comment_type( $comment ) ) {
			return;
		}

		$comment_id    = (int) $comment->comment_ID;
		$post_id       = (int) $comment->comment_post_ID;
		$link          = Occurrence_Link::get_instance();
		$recurrence_id = $link->occurrence_of( $comment_id );

		// An occurrence taken off the schedule has no capacity, and another occurrence's mustn't decide.
		if ( null === $recurrence_id || $link->has_occurrence( $post_id, $recurrence_id ) ) {
			( new Rsvp( $post_id, $recurrence_id ) )->enforce_capacity( $comment_id );
		}
	}

	/**
	 * Marks an RSVP a moderator unapproved, until it is approved again.
	 *
	 * An unapproved RSVP has the same comment status as one waiting for its
	 * emailed link to be opened. The mark is what stops that link, or a fresh
	 * one from the form, from approving it again.
	 *
	 * Any move to unapproved is marked, from approved, spam or trash alike,
	 * since only a moderator makes one: an RSVP nobody confirmed is saved as
	 * unapproved and never moves there. So an RSVP a moderator restores from
	 * spam or trash to unapproved stays off the list until it is approved.
	 *
	 * @since 0.37.3
	 *
	 * @param string     $new_status The new comment status.
	 * @param string     $old_status The old comment status.
	 * @param WP_Comment $comment    The comment.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's transition_comment_status hook signature.
	 *
	 * @return void
	 */
	public function track_unapproval( string $new_status, string $old_status, WP_Comment $comment ): void {
		if ( ! Rsvp::is_comment_type( $comment ) ) {
			return;
		}

		$comment_id = (int) $comment->comment_ID;

		if ( 'approved' === $new_status ) {
			delete_comment_meta( $comment_id, Token::UNAPPROVED_META_KEY );
		} elseif ( 'unapproved' === $new_status ) {
			update_comment_meta( $comment_id, Token::UNAPPROVED_META_KEY, '1' );
		}
	}

	/**
	 * Queues the RSVP defaults of a post saved without them.
	 *
	 * Runs on wp_after_insert_post. The default is written at shutdown by
	 * `resolve_pending_rsvp_defaults()` through Rsvp::initialize_enabled().
	 * A new post gets the site's default RSVP window too, which an existing one
	 * never does.
	 *
	 * @since 0.34.0
	 * @since 0.37.3 Writes the default at shutdown instead of during the insert.
	 * @since TBD    Sets when a new post takes RSVPs.
	 *
	 * @param int          $post_id The ID of the post being saved.
	 * @param WP_Post|null $post    The post being saved.
	 * @param bool         $update  Whether the post existed before.
	 *
	 * @return void
	 */
	public function maybe_set_rsvp_meta_default( int $post_id, ?WP_Post $post = null, bool $update = false ): void {
		// Nothing to queue for other post types, or when an existing post's meta is already stored.
		if (
			! post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			|| ( $update && metadata_exists( 'post', $post_id, 'gatherpress_enable_rsvp' ) )
		) {
			return;
		}

		// The editor reads its new post's meta in this same request, before shutdown, and saves it back.
		if ( ! $update && 'auto-draft' === $post?->post_status ) {
			Window::initialize( $post_id );
		}

		// This hook fires from inside wp_insert_post(), before the caller
		// writes any meta. Duplicate and import tools copy meta afterwards
		// with add_post_meta(), which appends: a default seeded here would
		// leave two rows, the first one winning every single-value read, and
		// the REST meta update of the copy failing with a 500. Decide at
		// shutdown instead, as Event\Setup::set_datetimes() does (#2116).
		$site_id = get_current_blog_id();
		$is_new  = ! $update || ( $this->pending_rsvp_defaults[ $site_id ][ $post_id ] ?? false );

		$this->pending_rsvp_defaults[ $site_id ][ $post_id ] = $is_new;

		add_action( 'shutdown', array( $this, 'resolve_pending_rsvp_defaults' ) );
	}

	/**
	 * Writes the RSVP default of every post that is still without one.
	 *
	 * Runs on shutdown, once the request's meta writes are done, so a value
	 * copied or imported after the insert is kept.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function resolve_pending_rsvp_defaults(): void {
		$pending                     = $this->pending_rsvp_defaults;
		$this->pending_rsvp_defaults = array();
		$current                     = get_current_blog_id();

		foreach ( $pending as $site_id => $post_ids ) {
			// The post may have been inserted inside switch_to_blog().
			$switched = $site_id !== $current;

			if ( $switched ) {
				switch_to_blog( $site_id );
			}

			foreach ( $post_ids as $post_id => $is_new ) {
				// The post can be gone by shutdown: a duplicate that failed, or
				// an insert rolled back after this hook ran.
				if ( ! post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
					continue;
				}

				// Writes only when the meta still does not exist.
				( new Rsvp( $post_id ) )->initialize_enabled();

				if ( $is_new ) {
					Window::initialize( $post_id );
				}
			}

			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Adds an RSVPs submenu page to every RSVP-supporting post type's menu.
	 *
	 * Each post type declaring `gatherpress-rsvp` support gets its own
	 * RSVPs page under its admin menu, scoped to that post type's RSVPs —
	 * the same way WordPress scopes post lists per type (#1849). The page
	 * provides a dedicated interface for viewing and managing RSVPs, with
	 * capabilities similar to the WordPress comments page but specifically
	 * tailored for RSVPs.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function add_rsvp_submenu_page(): void {
		// Do not show any RSVPs submenu when RSVP is globally disabled.
		if ( 'disabled' === Settings::get_instance()->get( 'rsvp_mode' ) ) {
			return;
		}

		// When no post type declares `gatherpress-rsvp` support — e.g. a
		// companion plugin removed it from the event post type — the loop
		// simply adds nothing (#1849).
		foreach ( get_post_types_by_support( Rsvp::SUPPORT ) as $post_type ) {
			$hook = add_submenu_page(
				sprintf( 'edit.php?post_type=%s', $post_type ),
				__( 'RSVPs', 'gatherpress' ),
				__( 'RSVPs', 'gatherpress' ),
				Rsvp::CAPABILITY,
				Rsvp::COMMENT_TYPE,
				array( $this, 'render_rsvp_admin_page' ),
				2
			);

			if ( false === $hook ) {
				continue;
			}

			add_action(
				sprintf( 'load-%s', $hook ),
				array( $this, 'prepare_rsvp_admin_page' )
			);
		}
	}

	/**
	 * Prepares the RSVP admin page for the post type being viewed.
	 *
	 * Runs on the `load-{$hook}` action of each per-post-type RSVPs page.
	 * Instantiates the list table scoped to the current screen's post type
	 * and registers its screen options (#1849).
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function prepare_rsvp_admin_page(): void {
		$screen_post_type = get_current_screen()->post_type ?? '';

		// Fall back to the event post type when the screen doesn't carry a
		// supporting post type (defensive; the submenu is only registered
		// for supporting post types).
		if ( ! post_type_supports( $screen_post_type, Rsvp::SUPPORT ) ) {
			$screen_post_type = Event::POST_TYPE;
		}

		$this->list_table = new List_Table( array( 'post_type' => $screen_post_type ) );

		$this->redirect_after_action( $this->list_table );
		$this->setup_rsvp_list_table_screen_options();
		$this->enqueue_rsvp_admin_assets();
	}

	/**
	 * Adds the action result args to the query args core removes.
	 *
	 * Core then takes them out of the address bar and out of the table's
	 * paging and sorting links.
	 *
	 * @since 0.37.0
	 *
	 * @param string[] $args Query args core removes.
	 *
	 * @return string[] The query args, with the result args.
	 */
	public function add_removable_result_args( array $args ): array {
		return array_values( array_unique( array_merge( $args, List_Table::RESULT_ARGS ) ) );
	}

	/**
	 * Processes a row or bulk action, then redirects to the list without it.
	 *
	 * Runs before the screen sends output, as edit-comments.php does. The
	 * browser lands on a URL without the action and its nonce, so a reload
	 * cannot repeat the action, and the counts on that URL become the notice
	 * that says what happened.
	 *
	 * The result args are also made removable, so core takes them out of the
	 * address bar and out of the table's paging and sorting links.
	 *
	 * @since 0.37.0
	 *
	 * @param List_Table $list_table The list table for the current screen.
	 *
	 * @return void
	 */
	protected function redirect_after_action( List_Table $list_table ): void {
		add_filter( 'removable_query_args', array( $this, 'add_removable_result_args' ) );

		$result = $list_table->process_bulk_action();

		// A wp_redirect filter can cancel the redirect, which leaves the screen
		// to render as before. Tests stop inside that filter.
		if ( ! empty( $result ) && wp_safe_redirect( $list_table->get_action_redirect_url( $result ), 303 ) ) {
			// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar -- PHPUnit annotation.
			// @codeCoverageIgnoreStart
			exit;
			// @codeCoverageIgnoreEnd
		}
	}

	/**
	 * Loads the scripts the RSVP screen's filters need.
	 *
	 * Enqueued from the screen's own `load-` action, because the hook suffix
	 * varies per supporting post type and this is where it is known.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	protected function enqueue_rsvp_admin_assets(): void {
		$asset = Assets::get_instance()->get_asset_data( 'rsvp_admin' );

		wp_enqueue_script(
			'gatherpress-rsvp-admin',
			GATHERPRESS_CORE_URL . 'build/rsvp_admin.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'gatherpress-rsvp-admin', 'gatherpress' );

		// Admin screens do not load the components stylesheet by default.
		wp_enqueue_style( 'wp-components' );
	}

	/**
	 * Sets up screen options for the RSVP list table.
	 *
	 * This method registers the per-page screen option and column options
	 * for the RSVP list table in the WordPress admin.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function setup_rsvp_list_table_screen_options(): void {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'RSVPs per page', 'gatherpress' ),
				'default' => List_Table::DEFAULT_PER_PAGE,
				'option'  => $this->get_per_page_option(),
			)
		);

		// The list table only exists when `prepare_rsvp_admin_page()` created it for this screen.
		if ( $this->list_table instanceof List_Table ) {
			$this->list_table->register_column_options();
		}
	}

	/**
	 * Renders the RSVP admin page in the WordPress dashboard.
	 *
	 * This method displays the custom admin interface for managing GatherPress RSVPs.
	 * It initializes and displays the List_Table which contains all RSVPs
	 * with options for filtering, bulk actions, and individual RSVP management.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function render_rsvp_admin_page(): void {
		if ( ! current_user_can( Rsvp::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage RSVPs.', 'gatherpress' ), 403 );
		}

		// The load-{$hook} action has already scoped the list table to the
		// current screen's post type; fall back to a default instance when
		// called outside that flow (#1849).
		$rsvp_table  = $this->list_table ?? new List_Table();
		$search_term = Utility::get_request_input( 's' );
		$status      = Utility::get_request_input( 'status' );

		Utility::render_template(
			sprintf( '%s/includes/templates/admin/rsvp/list-table.php', GATHERPRESS_CORE_PATH ),
			array(
				'rsvp_table'    => $rsvp_table,
				'search_term'   => $search_term,
				'status'        => $status,
				'post_id'       => $rsvp_table->get_filtered_post_id(),
				'responses'     => $rsvp_table->get_filtered_responses(),
				'check_in'      => Check_In_Controls::get_filtered(),
				'recurrence_id' => $rsvp_table->get_filtered_recurrence_id(),
			),
			true
		);
	}

	/**
	 * Registers screen options for the RSVP administration page.
	 *
	 * Adds options to control the number of RSVPs displayed per page and
	 * which columns are visible in the table. These settings are accessible
	 * via the Screen Options tab on the RSVP admin page.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function add_rsvp_screen_options(): void {
		if ( Rsvp::COMMENT_TYPE !== Utility::get_http_input( INPUT_GET, 'page' ) ) {
			return;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'RSVPs per page', 'gatherpress' ),
				'default' => List_Table::DEFAULT_PER_PAGE,
				'option'  => $this->get_per_page_option(),
			)
		);

		$screen = get_current_screen();

		if ( $screen ) {
			$screen->add_option( 'columns', array() );
		}
	}

	/**
	 * Saves user preferences for per-page display options.
	 *
	 * Processes and saves the screen options for controlling how many RSVPs
	 * display per page in the admin table. Only processes options relevant
	 * to the RSVP listing page.
	 *
	 * @since 0.34.0
	 *
	 * @param mixed  $status Screen option value. Default false to skip.
	 * @param string $option The option name.
	 * @param mixed  $value  The option value.
	 *
	 * @return mixed The screen option value or false to use default.
	 */
	public function set_rsvp_screen_options( $status, $option, $value ): mixed {
		if ( $this->get_per_page_option() === $option ) {
			return $value;
		}

		return $status;
	}

	/**
	 * Ensures the correct parent menu item is highlighted for the RSVP admin page.
	 *
	 * When viewing the RSVP admin page, this function sets the appropriate parent
	 * menu item to be highlighted in the admin menu. It also adds a filter to
	 * set the correct submenu item.
	 *
	 * @since 0.34.0
	 *
	 * @param string $parent_file The current parent file.
	 *
	 * @return string Modified parent file path to highlight the correct menu item.
	 */
	public function highlight_admin_menu( string $parent_file ): string {
		global $plugin_page, $typenow;

		if ( isset( $plugin_page ) && Rsvp::COMMENT_TYPE === $plugin_page ) {
			add_filter( 'submenu_file', array( $this, 'set_submenu_file' ) );

			// Each RSVP-supporting post type has its own RSVPs page, so
			// highlight whichever post type menu the page lives under (#1849).
			$post_type = ( ! empty( $typenow ) && post_type_supports( $typenow, Rsvp::SUPPORT ) )
				? $typenow
				: Event::POST_TYPE;

			return sprintf( 'edit.php?post_type=%s', $post_type );
		}

		return $parent_file;
	}

	/**
	 * Sets the active submenu file for the RSVP admin page.
	 *
	 * Ensures the RSVP submenu item is correctly highlighted when viewing
	 * the RSVP admin page. Works with WordPress admin menu highlighting
	 * system to indicate the current active page.
	 *
	 * @since 0.34.0
	 *
	 * @return string The submenu file slug to mark as active.
	 */
	public function set_submenu_file(): string {
		return Rsvp::COMMENT_TYPE;
	}

	/**
	 * Turn a magic link into a browser session.
	 *
	 * A valid token in the URL moves into a session cookie for that event,
	 * and comes off the URL with a redirect, so it isn't left in the address
	 * bar or browser history.
	 *
	 * An RSVP still waiting for confirmation is confirmed only by the button
	 * on the page the link opens. Mail scanners, link checkers and browser
	 * prefetches open links in emails before anyone reads them, but none of
	 * them presses a button, so only the person who got the email confirms.
	 *
	 * Any request carrying a session cookie also queues `nocache_headers()`
	 * onto `send_headers`, since the page shows that person's RSVP (#1626).
	 *
	 * @since 0.34.0
	 * @since 0.37.0 Starts a session cookie and redirects to the event without the token.
	 * @since 0.37.2 Confirms a waiting RSVP only when the person presses the button the link opens,
	 *               and does nothing for an RSVP marked as spam or trashed.
	 * @since 0.37.3 Does nothing for an RSVP a moderator unapproved either, and for one a moderator
	 *               took off the list, redirects to the event without the token.
	 * @since 0.37.4 Does nothing for an event a session may not act on, besides taking the token out of
	 *               the address bar. For an event with a password, says to enter it and open the link again.
	 * @since TBD    Refuses to confirm once RSVPs have closed, once the event or the RSVP's occurrence is canceled, or
	 *               once that occurrence is off the schedule. Does nothing while RSVPs are disabled sitewide.
	 *               Says in the redirect that the RSVP was just confirmed, and goes to its own occurrence.
	 *
	 * @return void
	 */
	public function handle_rsvp_token(): void {
		if ( Token::has_session_cookie() ) {
			add_action( 'send_headers', 'nocache_headers' );
		}

		$rsvp_token = Token::from_url_parameter();
		$post       = $rsvp_token?->get_post();
		$status     = (string) $rsvp_token?->get_comment()?->comment_approved;

		if ( ! $rsvp_token || ! $post ) {
			return;
		}

		// A link does nothing for an RSVP a moderator marked as spam, trashed or
		// unapproved, or for an event the viewer can't see now, besides taking the token out of the address bar.
		$refused = $rsvp_token->is_moderated() || ! Token::admits_session( $post->ID );

		if ( $refused && ! $rsvp_token->is_moderated() ) {
			$this->ask_for_password( $rsvp_token, $post, $status );
		}

		$is_confirmed = false;

		// An RSVP already confirmed only needs the session.
		if ( ! $refused && '0' === $status ) {
			$comment_id    = (int) $rsvp_token->get_comment()?->comment_ID;
			$recurrence_id = Occurrence_Link::get_instance()->occurrence_of( $comment_id );

			$this->refuse_removed_occurrence( $post, $recurrence_id );
			$this->refuse_when_canceled( $rsvp_token, $post, $recurrence_id );
			$this->refuse_after_closing( $rsvp_token, $post, $recurrence_id );

			if ( ! $this->is_confirm_request() ) {
				$this->show_confirm_page( $post, $comment_id );
			}

			$rsvp_token->approve_comment();
			$is_confirmed = true;
		}

		// The cookie and redirect need headers, which the PHPUnit runner has
		// always sent by now.
		if ( headers_sent() ) {
			return;
		}

		// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar -- PHPUnit annotation.
		// @codeCoverageIgnoreStart
		nocache_headers();

		if ( ! $refused ) {
			setcookie(
				Token::get_cookie_name( $post->ID ),
				$rsvp_token->get_token_string(),
				Token::get_cookie_options()
			);
		}

		// 303, so the browser does not send the confirmation again on reload.
		wp_safe_redirect( $this->get_token_landing_url( $rsvp_token, $post, $is_confirmed ), 303 );
		exit;
		// @codeCoverageIgnoreEnd
	}

	/**
	 * Builds the event URL a magic link redirects to.
	 *
	 * The event's page, or the page of the RSVP's own occurrence for a repeating
	 * event, as in the link itself. The pages that refuse an RSVP after
	 * closing or canceling link there too. Right after the person confirmed, the URL
	 * carries the RSVP's comment ID, so the block showing that RSVP can say what
	 * happened (see `Blocks\Rsvp::get_confirmation_markup()`). Approving can
	 * put the RSVP on the waiting list when the event is full, so the block
	 * reads the status itself. The token stays off the URL.
	 *
	 * @since TBD
	 *
	 * @param Token   $rsvp_token   The magic link's token.
	 * @param WP_Post $post         The event.
	 * @param bool    $is_confirmed Whether this request confirmed the RSVP.
	 *
	 * @return string The event URL, with the confirmation argument when the RSVP was just confirmed.
	 */
	private function get_token_landing_url( Token $rsvp_token, WP_Post $post, bool $is_confirmed ): string {
		$comment_id = (int) $rsvp_token->get_comment()?->comment_ID;
		$url        = (string) Occurrence_Link::get_instance()->with_occurrence_of(
			$comment_id,
			static fn(): string => (string) get_permalink( $post )
		);

		return $is_confirmed ? add_query_arg( Rsvp_Block::CONFIRMED_QUERY_ARG, $comment_id, $url ) : $url;
	}

	/**
	 * Whether the request is the press of the confirm button.
	 *
	 * A POST with the button's field. Nothing that only opens, checks or
	 * preloads a link sends one.
	 *
	 * @since 0.37.2
	 *
	 * @return bool True when the person pressed the confirm button.
	 */
	public function is_confirm_request(): bool {
		return 'POST' === strtoupper( Utility::get_server_input( 'REQUEST_METHOD' ) )
			&& '1' === Utility::get_http_input( INPUT_POST, self::CONFIRM_FIELD );
	}

	/**
	 * Stop with a page saying that the RSVP's date is gone, if a schedule change removed its occurrence.
	 *
	 * An RSVP waiting for confirmation stays with a removed occurrence, so
	 * confirming it would make someone an attendee of a date nobody can attend.
	 * It is left waiting, for the organizer to decide on. The page names the
	 * date, since someone can have a link for each of several, and links to the
	 * event itself, since the occurrence has no page anymore.
	 *
	 * @since TBD
	 *
	 * @param WP_Post     $post          The event the RSVP is for.
	 * @param string|null $recurrence_id The RSVP's occurrence, or null for an event whose RSVPs aren't kept per
	 *                                   occurrence.
	 *
	 * @return void
	 */
	private function refuse_removed_occurrence( WP_Post $post, ?string $recurrence_id ): void {
		if (
			null === $recurrence_id
			|| null !== ( new Event( $post->ID ) )->occurrences()->find( $recurrence_id )
		) {
			return;
		}

		$date    = (string) Occurrence_Link::get_instance()->occurrence_for( $post->ID, $recurrence_id )?->label();
		$message = '' === $date
			? __( 'This date is no longer on the schedule, so your RSVP wasn\'t confirmed.', 'gatherpress' )
			: sprintf(
				/* translators: %s: The removed date and time, such as "January 12, 2027 7:00 pm". */
				__( '%s is no longer on the schedule, so your RSVP wasn\'t confirmed.', 'gatherpress' ),
				$date
			);

		wp_die(
			esc_html( $message ),
			esc_html__( 'Date Removed', 'gatherpress' ),
			array(
				'response'  => 403,
				'link_url'  => esc_url( (string) get_permalink( $post ) ),
				'link_text' => esc_html__( 'View event', 'gatherpress' ),
			)
		);
	}

	/**
	 * Stop with a page saying that the event, or the RSVP's occurrence, is canceled, if it is.
	 *
	 * A canceled event takes no new RSVPs, and confirming one would tell someone
	 * they are attending an event that isn't happening. The RSVP is left waiting,
	 * so the link works again if the event goes ahead after all before the link expires.
	 *
	 * @since TBD
	 *
	 * @param Token       $rsvp_token    The token of an RSVP waiting for confirmation.
	 * @param WP_Post     $post          The event the RSVP is for.
	 * @param string|null $recurrence_id The RSVP's occurrence, or null for an event whose RSVPs aren't kept per
	 *                                   occurrence.
	 *
	 * @return void
	 */
	private function refuse_when_canceled( Token $rsvp_token, WP_Post $post, ?string $recurrence_id ): void {
		if ( ! ( new Rsvp( $post->ID, $recurrence_id ) )->is_canceled() ) {
			return;
		}

		$singular = Utility::post_type_label( 'singular_name', $post->post_type );
		$date     = null === $recurrence_id
			? ''
			: (string) Occurrence_Link::get_instance()->occurrence_for( $post->ID, $recurrence_id )?->label();

		if ( '' === $date ) {
			$message = sprintf(
				/* translators: %s: Singular post type label, e.g. "event". */
				__( 'This %s has been canceled, so your RSVP wasn\'t confirmed.', 'gatherpress' ),
				strtolower( $singular )
			);
			$title = sprintf(
				/* translators: %s: Singular post type label, e.g. "Event". */
				__( '%s Has Been Canceled', 'gatherpress' ),
				$singular
			);
		} else {
			$message = sprintf(
				/* translators: %s: The canceled date and time, such as "January 12, 2027 7:00 pm". */
				__( '%s has been canceled, so your RSVP wasn\'t confirmed.', 'gatherpress' ),
				$date
			);
			$title = __( 'Date Canceled', 'gatherpress' );
		}

		wp_die(
			esc_html( $message ),
			esc_html( $title ),
			array(
				'response'  => 403,
				'link_url'  => esc_url( $this->get_token_landing_url( $rsvp_token, $post, false ) ),
				'link_text' => esc_html__( 'View event', 'gatherpress' ),
			)
		);
	}

	/**
	 * Stop with a page saying when RSVPs closed, if they have.
	 *
	 * An RSVP counts from when it is confirmed, so one submitted in time is
	 * too late once the event, or its occurrence, has closed.
	 *
	 * @since TBD
	 *
	 * @param Token       $rsvp_token    The token of an RSVP waiting for confirmation.
	 * @param WP_Post     $post          The event the RSVP is for.
	 * @param string|null $recurrence_id The RSVP's occurrence, or null for an event whose RSVPs aren't kept per
	 *                                   occurrence.
	 *
	 * @return void
	 */
	private function refuse_after_closing( Token $rsvp_token, WP_Post $post, ?string $recurrence_id ): void {
		$window = ( new Rsvp( $post->ID, $recurrence_id ) )->window();

		if ( Window::CLOSED !== $window->state() ) {
			return;
		}

		wp_die(
			esc_html(
				sprintf(
					/* translators: %s: When RSVPs closed, such as "RSVPs closed on December 29." */
					__( '%s Your RSVP wasn\'t confirmed in time.', 'gatherpress' ),
					$window->message()
				)
			),
			esc_html__( 'RSVPs Closed', 'gatherpress' ),
			array(
				'response'  => 403,
				'link_url'  => esc_url( $this->get_token_landing_url( $rsvp_token, $post, false ) ),
				'link_text' => esc_html__( 'View event', 'gatherpress' ),
			)
		);
	}

	/**
	 * Says to enter a published event's password and open the link again, and stops.
	 *
	 * A link can't start a session or confirm an RSVP before the password is
	 * entered, and the password form doesn't bring the link back. Without this,
	 * the person lands on the form and can think their RSVP is confirmed when
	 * it isn't. A draft or private event gets no page, so the link says nothing
	 * about it.
	 *
	 * @since 0.37.4
	 *
	 * @param Token   $rsvp_token The magic link's token.
	 * @param WP_Post $post       The event.
	 * @param string  $status     The RSVP comment's approval status.
	 *
	 * @return void
	 */
	private function ask_for_password( Token $rsvp_token, WP_Post $post, string $status ): void {
		if ( 'publish' !== get_post_status( $post ) || ! post_password_required( $post ) ) {
			return;
		}

		$message = '0' === $status
			// phpcs:ignore Generic.Files.LineLength.TooLong
			? __( 'This event has a password. Enter it on the event page, then open the link in your email again to confirm your RSVP. Your RSVP isn\'t confirmed until you do.', 'gatherpress' )
			// phpcs:ignore Generic.Files.LineLength.TooLong
			: __( 'This event has a password. Enter it on the event page, then open the link in your email again.', 'gatherpress' );

		wp_die(
			esc_html( $message ),
			esc_html__( 'Enter the event password', 'gatherpress' ),
			array(
				'response'  => 200,
				'link_url'  => esc_url( $this->get_token_landing_url( $rsvp_token, $post, false ) ),
				'link_text' => esc_html__( 'View event', 'gatherpress' ),
			)
		);
	}

	/**
	 * Show the page with the button that confirms an RSVP, and stop.
	 *
	 * A level-one heading and a link to the event orient the person who
	 * opened the emailed link. For a repeating event, the link and title
	 * follow the RSVP's own occurrence, matching the emailed link. The link is a
	 * plain GET to the event, so following it cannot confirm the RSVP. Only
	 * the form's POST does.
	 *
	 * The form posts back to the link it was opened from, so the token, and
	 * any occurrence in the URL, come with it. `wp_die()` sends the page with
	 * no-cache headers and `noindex`, whatever the request method.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post       The event the RSVP is for.
	 * @param int     $comment_id The ID of the RSVP comment.
	 *
	 * @return void
	 */
	private function show_confirm_page( WP_Post $post, int $comment_id ): void {
		// Read for the RSVP's own occurrence, which can have its own title and URL.
		[ $event_title, $event_url ] = Occurrence_Link::get_instance()->with_occurrence_of(
			$comment_id,
			static fn(): array => array(
				// A lone `<`, as in `I <3 WordPress`, is encoded first, or the rest would be stripped as a tag.
				wp_strip_all_tags( wp_pre_kses_less_than( get_the_title( $post ) ) ),
				(string) get_permalink( $post ),
			)
		);

		// An event without a title still needs a complete sentence, and a link with a name.
		$link_text = __( 'View event', 'gatherpress' );
		$sentence  = __( 'Press the button to confirm your RSVP.', 'gatherpress' );

		if ( '' !== $event_title ) {
			$link_text = $event_title;
			$sentence  = sprintf(
				/* translators: %s: Event title. */
				__( 'Press the button to confirm your RSVP for %s.', 'gatherpress' ),
				$event_title
			);
		}

		$message = sprintf(
			'<h1>%1$s</h1><p>%2$s</p><p>%3$s <a href="%4$s">%5$s</a></p>'
				. '<form method="post"><input type="hidden" name="%6$s" value="1" />'
				. '<p><button type="submit" class="button button-large">%7$s</button></p></form>',
			esc_html__( 'Confirm your RSVP', 'gatherpress' ),
			esc_html( $sentence ),
			esc_html__( 'See the event before you confirm:', 'gatherpress' ),
			esc_url( $event_url ),
			esc_html( $link_text ),
			esc_attr( self::CONFIRM_FIELD ),
			esc_html__( 'Confirm RSVP', 'gatherpress' )
		);

		wp_die(
			$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			esc_html__( 'Confirm your RSVP', 'gatherpress' ),
			array( 'response' => 200 )
		);
	}
}
