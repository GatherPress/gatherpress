<?php
/**
 * Gives one date of a repeating event its own title, content, venue and meta.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Block;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Per-date overrides of a repeating event.
 *
 * A date's override is a post of its own, holding only what that date sets:
 * a title, content, an excerpt, terms such as a venue, and post meta such as
 * a featured image or an online link. While the series shows that date, each
 * of those reads comes from the override when it sets it, and from the
 * series when it doesn't.
 *
 * An override is a child of its series, named by the date's recurrence ID.
 * Its post type doesn't declare event dates, so it never gets a row in the
 * events table or the date index. A published override has the `inherit`
 * status and a draft the `draft` status, neither of which term counts
 * include. Only a published override changes what its date shows, except in
 * a preview. It moves with its date when a schedule change carries the date
 * over, and goes when its series is deleted.
 *
 * @since TBD
 */
final class Date_Overrides {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The override post type.
	 *
	 * @since TBD
	 * @var string
	 */
	const POST_TYPE = 'gatherpress_date';

	/**
	 * The status of a published override, whose changes its date shows.
	 *
	 * `inherit`, as revisions have, rather than `publish`, since an override
	 * is only data for its series: it keeps the override out of term counts.
	 *
	 * @since TBD
	 * @var string
	 */
	const STATUS = 'inherit';

	/**
	 * The status of a draft override, whose date shows its series' details until it is published.
	 *
	 * @since TBD
	 * @var string
	 */
	const DRAFT = 'draft';

	/**
	 * Cache group holding, for each series by post ID, the dates looked up so far and their override IDs, 0 for none.
	 *
	 * @since TBD
	 * @var string
	 */
	const CACHE_GROUP = 'gatherpress_date_overrides';

	/**
	 * How many overrides deleting a series removes per query.
	 *
	 * @since TBD
	 * @var int
	 */
	const DELETE_BATCH = 100;

	/**
	 * The most words the Excerpt block shows, so a list row's excerpt made from content has enough for it.
	 *
	 * @since TBD
	 * @var int
	 */
	const EXCERPT_LENGTH = 100;

	/**
	 * Meta always read from the series: its dates and schedule, which the date itself supplies.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const SERIES_META = array(
		'gatherpress_datetime',
		'gatherpress_datetime_start',
		'gatherpress_datetime_start_gmt',
		'gatherpress_datetime_end',
		'gatherpress_datetime_end_gmt',
		'gatherpress_timezone',
		'gatherpress_is_all_day',
		Rules::META_KEY,
		Date_Aliases::META_KEY,
		Change::META_KEY,
	);

	/**
	 * Prefixes of WordPress's own bookkeeping meta, also always read from the series.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const SERIES_META_PREFIXES = array( '_edit_', '_wp_' );

	/**
	 * Whether a date's title is being run through the title filters, so `title()` leaves it alone.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $titling = false;

	/**
	 * The overrides this request's schedule writes renamed, by series ID.
	 *
	 * A write that's undone restores them in the database, so their caches
	 * are dropped when the write cleans its series' cache.
	 *
	 * @since TBD
	 *
	 * @var array<int, int[]>
	 */
	protected array $moved = array();

	/**
	 * Whether a schedule change is renaming overrides, so `keep_with_date()` lets their slugs change.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $carrying = false;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the post type, the reads that fall through to an override, and its upkeep.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		// After Shadow_Source attaches the venue taxonomy to event post types at 12.
		add_action( 'init', array( $this, 'register_taxonomies' ), 13 );
		add_filter( 'wp_insert_post_empty_content', array( $this, 'allow_empty' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'drop_password' ) );
		add_filter( 'wp_insert_post_data', array( $this, 'keep_with_date' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'keep_status' ) );
		add_filter( 'wp_unique_post_slug', array( $this, 'keep_slug' ), 10, 6 );
		add_filter( 'pre_trash_post', array( $this, 'refuse_trash' ), 10, 2 );
		add_action( 'clean_post_cache', array( $this, 'flush' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prime' ) );
		add_action( 'before_delete_post', array( $this, 'delete_for_series' ), 10, 2 );
		add_action( 'after_delete_post', array( $this, 'touch_series' ), 10, 2 );
		add_filter( 'gatherpress_event_dates_carried', array( $this, 'carry' ), 10, 3 );
		// Last, since it runs the date's title through every title filter itself.
		add_filter( 'the_title', array( $this, 'title' ), PHP_INT_MAX, 2 );
		// Before wptexturize() and strip_tags() at 10, so they format the date's title too.
		add_filter( 'single_post_title', array( $this, 'single_title' ), 9, 2 );
		add_filter( 'content_pagination', array( $this, 'content' ), 10, 2 );
		add_filter( 'pre_handle_404', array( $this, 'check_page' ), 10, 2 );
		add_filter( 'render_block_core/post-content', array( $this, 'page_links' ), 10, 3 );
		// Before wp_trim_excerpt() at 10 makes one from the content, so a date's own excerpt is used as written.
		add_filter( 'get_the_excerpt', array( $this, 'excerpt' ), 9, 2 );
		add_filter( 'get_the_terms', array( $this, 'terms' ), 10, 3 );
		add_filter( 'get_post_metadata', array( $this, 'meta' ), 10, 3 );
	}

	/**
	 * Register the override post type.
	 *
	 * Not public and not listed anywhere: an override is only read through its
	 * series, and edited from the date's page.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				// The date editor names a date after its own event's post type.
				'labels'                => self::labels( _x( 'Event', 'Post type singular name', 'gatherpress' ) ),
				'public'                => false,
				// Edited in the block editor, opened from the date's page rather than from a menu.
				'show_ui'               => true,
				'show_in_menu'          => false,
				'show_in_rest'          => true,
				// Only the date's editor reads overrides over REST.
				'rest_controller_class' => Date_Rest_Controller::class,
				'map_meta_cap'          => true,
				// Only created for a date its event has, by Date_Editor::open().
				'capabilities'          => array( 'create_posts' => 'do_not_allow' ),
				// Hierarchical so a slug only has to be unique among its series' overrides.
				'hierarchical'          => true,
				'rewrite'               => false,
				'query_var'             => false,
				'can_export'            => true,
				'supports'              => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields' ),
			)
		);
	}

	/**
	 * The override post type's labels, naming a date after its event's post type.
	 *
	 * @since TBD
	 *
	 * @param string $singular The singular name of the event's post type, such as "Event".
	 *
	 * @return array<string, string> The labels.
	 */
	public static function labels( string $singular ): array {
		$formats = array(
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'name'                     => _x( '%s Dates', 'Post type general name', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'singular_name'            => _x( '%s Date', 'Post type singular name', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'add_new'                  => __( 'Add %s Date', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'add_new_item'             => __( 'Add %s Date', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'new_item'                 => __( 'New %s Date', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'edit_item'                => __( 'Edit %s Date', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'view_item'                => __( 'View %s Date', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'view_items'               => __( 'View %s Dates', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'all_items'                => __( 'All %s Dates', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'search_items'             => __( 'Search %s Dates', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'not_found'                => __( 'No %s dates found.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'not_found_in_trash'       => __( 'No %s dates found in Trash.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'attributes'               => __( '%s Date Attributes', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_published'           => __( '%s Date published.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_published_privately' => __( '%s Date published privately.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_reverted_to_draft'   => __( '%s Date reverted to draft.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_scheduled'           => __( '%s Date scheduled.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_updated'             => __( '%s Date updated.', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_link'                => _x( '%s Date Link', 'navigation link block title', 'gatherpress' ),
			/* translators: %s: Singular name of the event's post type, such as "Event". */
			'item_link_description'    => _x(
				'A link to a %s date.',
				'navigation link block description',
				'gatherpress',
			),
		);

		return array_map( static fn( string $format ): string => sprintf( $format, $singular ), $formats );
	}

	/**
	 * Give overrides the taxonomies of every event post type, so a date can have its own venue, topics or status.
	 *
	 * An override gets the event status taxonomy's default term when it's
	 * created, which `Occurrence_Status::own()` reads as following the event.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_taxonomies(): void {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
				register_taxonomy_for_object_type( $taxonomy, self::POST_TYPE );
			}
		}
	}

	/**
	 * The override of one date of a series.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return WP_Post|null The override, or null when the date has none.
	 */
	public function find( int $series_id, string $recurrence_id ): ?WP_Post {
		$id = $this->overrides_of( $series_id )[ strtolower( $recurrence_id ) ] ?? 0;

		return $id ? get_post( $id ) : null;
	}

	/**
	 * Load the overrides of a list's events together.
	 *
	 * Hooked to `the_posts`. Showing an event's date, or finding its next one,
	 * reads the event's overrides, which would otherwise be a query for each event.
	 *
	 * @since TBD
	 *
	 * @param mixed $posts The posts of the list.
	 *
	 * @return mixed The posts.
	 */
	public function prime( mixed $posts ): mixed {
		$events  = array_filter(
			is_array( $posts ) ? $posts : array(),
			static fn( mixed $post ): bool => $post instanceof WP_Post
				&& post_type_supports( $post->post_type, Event::SUPPORT )
		);
		$ids     = array_unique( array_map( 'intval', array_column( $events, 'ID' ) ) );
		$missing = array_filter(
			$ids,
			static fn( int $id ): bool => ! is_array( wp_cache_get( $id, self::CACHE_GROUP ) )
		);

		// One event is looked up when it's asked about.
		if ( count( $missing ) > 1 ) {
			foreach ( $this->lookup( $missing ) as $series_id => $lookup ) {
				wp_cache_set( $series_id, $lookup, self::CACHE_GROUP );
			}
		}

		return $posts;
	}

	/**
	 * A series' override IDs by slug, cached.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<string, int> Each override's post ID, by its slug.
	 */
	private function overrides_of( int $series_id ): array {
		$lookup = wp_cache_get( $series_id, self::CACHE_GROUP );

		// All of a series' overrides at once, since a list or calendar asks about many of its dates.
		if ( ! is_array( $lookup ) ) {
			$lookup = $this->lookup( array( $series_id ) )[ $series_id ];

			wp_cache_set( $series_id, $lookup, self::CACHE_GROUP );
		}

		return $lookup;
	}

	/**
	 * A series' published overrides, by the slug of each, which is its date's recurrence ID in lowercase.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<string, WP_Post> The overrides.
	 */
	public function published( int $series_id ): array {
		return array_filter(
			array_map( 'get_post', $this->overrides_of( $series_id ) ),
			static fn( ?WP_Post $override ): bool => self::STATUS === $override?->post_status
		);
	}

	/**
	 * The override of the date a series is showing.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|int $post The event post, or its ID. A post carrying a date, as a list row does, shows that date.
	 *
	 * @return WP_Post|null The override, or null when no date is shown or the date has no published
	 *                      override. A preview shows a draft, and the previewer's unsaved changes.
	 */
	public function current( WP_Post|int $post ): ?WP_Post {
		$post_id = $post instanceof WP_Post ? $post->ID : $post;

		// An override reads as itself, and a post that isn't an event has no dates.
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT ) ) {
			return null;
		}

		$date = ( $post instanceof WP_Post ? Current_Occurrence::from_post( $post ) : null )
			?? Current_Occurrence::get_instance()->get( $post_id );

		$override = null === $date ? null : $this->find( $post_id, $date['recurrence_id'] );

		return $override ? Date_Editor::get_instance()->shown( $override ) : null;
	}

	/**
	 * When the changes of the date a series is showing, or of an earlier one, were last modified, in GMT.
	 *
	 * For a calendar entry's sequence. A series' dates share one UID, so the
	 * earlier dates count too: without them the sequence would drop as the
	 * entry moves on from a changed date, and a client ignores an entry whose
	 * sequence dropped. A draft counts, so that unpublishing a date's changes
	 * raises the sequence too.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event post. One carrying a date, as a list row does, shows that date.
	 *
	 * @return string Date and time in `Y-m-d H:i:s`, or an empty string when no date up to the shown one has changes.
	 */
	public function latest_change( WP_Post $post ): string {
		$date = Current_Occurrence::from_post( $post ) ?? Current_Occurrence::get_instance()->get( $post->ID );

		if ( null === $date ) {
			return '';
		}

		$shown  = strtolower( $date['recurrence_id'] );
		$latest = '';

		foreach ( $this->overrides_of( $post->ID ) as $slug => $override_id ) {
			// Local times, so dates in different timezones within a day of each other can sort out of order.
			if ( strcmp( (string) $slug, $shown ) <= 0 ) {
				$latest = max( $latest, (string) ( get_post( $override_id )->post_modified_gmt ?? '' ) );
			}
		}

		return $latest;
	}

	/**
	 * The override of one date of a series, created if the date doesn't have one yet.
	 *
	 * Only for a date the series has, so a date a schedule change removed,
	 * whose override is kept with its RSVPs, isn't opened again.
	 *
	 * Set what the date overrides on the returned post: its title, content and
	 * excerpt with `wp_update_post()`, its terms with `wp_set_object_terms()`,
	 * and its meta with `update_post_meta()`. Terms and meta don't change when
	 * the override was modified, so call `wp_update_post()` after them, or
	 * subscribed calendars keep the date's old details.
	 *
	 * Created while holding the schedule's lock, which a schedule change takes
	 * to carry overrides with their dates, so the date is checked and its
	 * override created against the same schedule, and two requests opening a
	 * date at once share its override.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 * @param string $status        The status a new override gets: `STATUS` to publish it, or `DRAFT`.
	 *                              An existing override keeps its own.
	 *
	 * @return int|WP_Error The override's post ID, or why it couldn't be created, such as another
	 *                      request saving the date for longer than the lock waits.
	 */
	public function save( int $series_id, string $recurrence_id, string $status = self::STATUS ): int|WP_Error {
		$busy = static fn(): WP_Error => new WP_Error(
			'gatherpress_date_busy',
			__( 'Another request is saving this date. Try again in a moment.', 'gatherpress' ),
			array( 'status' => 409 )
		);

		return ( new Lock( $series_id, 'rules' ) )->run(
			function () use ( $series_id, $recurrence_id, $status ): int|WP_Error {
				// Read fresh, as a schedule change or another save may have run meanwhile.
				wp_cache_delete( $series_id, 'post_meta' );
				wp_cache_delete( $series_id, self::CACHE_GROUP );

				if ( ! $this->has_date( $series_id, $recurrence_id ) ) {
					return self::no_such_date( $series_id );
				}

				$existing = $this->find( $series_id, $recurrence_id );

				return $existing ? $existing->ID : wp_insert_post(
					array(
						'post_type'   => self::POST_TYPE,
						'post_status' => self::DRAFT === $status ? self::DRAFT : self::STATUS,
						'post_parent' => $series_id,
						'post_name'   => strtolower( $recurrence_id ),
						'post_author' => (int) get_post_field( 'post_author', $series_id ),
					),
					true
				);
			},
			$busy
		);
	}

	/**
	 * Remove a date's override, so the date reads everything from its series again.
	 *
	 * Removed while holding the schedule's lock, so a schedule change can't
	 * carry the override to another date between finding and deleting it.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return bool True if the date had an override and it was removed.
	 */
	public function delete( int $series_id, string $recurrence_id ): bool {
		return (bool) ( new Lock( $series_id, 'rules' ) )->run(
			function () use ( $series_id, $recurrence_id ): bool {
				wp_cache_delete( $series_id, self::CACHE_GROUP );

				$override = $this->find( $series_id, $recurrence_id );

				return $override && wp_delete_post( $override->ID, true );
			},
			static fn(): bool => false
		);
	}

	/**
	 * Whether a series has a date.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return bool True when the post is an event with that date on its schedule.
	 */
	private function has_date( int $series_id, string $recurrence_id ): bool {
		return post_type_supports( (string) get_post_type( $series_id ), Event::SUPPORT )
			&& null !== ( new Event( $series_id ) )->occurrences()->find( $recurrence_id );
	}

	/**
	 * The error for a date its series doesn't have.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return WP_Error The error, with a 404 status.
	 */
	public static function no_such_date( int $series_id ): WP_Error {
		$singular = Utility::post_type_label( 'singular_name', (string) get_post_type( $series_id ) );

		return new WP_Error(
			'gatherpress_date_not_found',
			sprintf(
				/* translators: %s: Singular post type label, e.g. "event". */
				__( 'The %s has no such date.', 'gatherpress' ),
				strtolower( '' !== $singular ? $singular : __( 'Event', 'gatherpress' ) )
			),
			array( 'status' => 404 )
		);
	}

	/**
	 * Look up series' overrides in the database, by the slug of each, which is its date's recurrence ID in lowercase.
	 *
	 * One query for every series, each of which has few overrides however many
	 * dates it has. The first created wins should two ever name the same
	 * date. Filters are suppressed, as `get_posts()` does by default, so a
	 * plugin's query filters can't hide an override and lead `save()` to
	 * create a second.
	 *
	 * @since TBD
	 *
	 * @param int[] $series_ids The event post IDs.
	 *
	 * @return array<int, array<string, int>> For each event, its overrides' post IDs by slug.
	 */
	protected function lookup( array $series_ids ): array {
		$overrides = get_posts(
			array(
				'post_type'       => self::POST_TYPE,
				'post_status'     => array( self::STATUS, self::DRAFT ),
				'post_parent__in' => $series_ids,
				'posts_per_page'  => -1,
				'orderby'         => 'ID',
				'order'           => 'ASC',
				'no_found_rows'   => true,
			)
		);
		$lookup    = array_fill_keys( $series_ids, array() );

		foreach ( $overrides as $override ) {
			$lookup[ $override->post_parent ][ $override->post_name ] ??= $override->ID;
		}

		return $lookup;
	}

	/**
	 * Keep overrides out of the trash.
	 *
	 * Hooked to `pre_trash_post`. A trashed override would leave its date
	 * free for `save()` to give it a second, and restoring the first would
	 * leave the date with two. Removing a date's changes deletes its
	 * override instead.
	 *
	 * @since TBD
	 *
	 * @param bool|null $trash Whether to go ahead, or null to let WordPress decide.
	 * @param WP_Post   $post  The post being trashed.
	 *
	 * @return bool|null False for an override.
	 */
	public function refuse_trash( ?bool $trash, WP_Post $post ): ?bool {
		return self::POST_TYPE === $post->post_type ? false : $trash;
	}

	/**
	 * Let an override be created before it sets anything.
	 *
	 * Hooked to `wp_insert_post_empty_content`. An override may set only a
	 * venue or meta, so empty title, content and excerpt are expected.
	 *
	 * @since TBD
	 *
	 * @param bool                 $maybe_empty Whether the post counts as empty.
	 * @param array<string, mixed> $postarr     The post being saved.
	 *
	 * @return bool False for an override.
	 */
	public function allow_empty( bool $maybe_empty, array $postarr ): bool {
		return self::POST_TYPE !== ( $postarr['post_type'] ?? '' ) && $maybe_empty;
	}

	/**
	 * Keep an override from storing a password, which would protect nothing.
	 *
	 * Hooked to `wp_insert_post_data`, so it covers every save, such as an
	 * import or XML-RPC, and clears a password already stored. A date's page
	 * uses its event's password. The date editor's REST saves are refused
	 * with a reason before this, by `Date_Editor::keep_changes()`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The post's columns about to be saved, slashed.
	 *
	 * @return array<string, mixed> The columns, without a password for an override.
	 */
	public function drop_password( array $data ): array {
		if ( self::POST_TYPE === ( $data['post_type'] ?? '' ) ) {
			$data['post_password'] = '';
		}

		return $data;
	}

	/**
	 * Keep an override with its event and date, whatever a save sends.
	 *
	 * Hooked to `wp_insert_post_data`, so it covers every save, such as the
	 * classic edit screen, Quick Edit or XML-RPC. Whoever can edit an event
	 * can edit its overrides, so a save that gave an override another parent
	 * would hand it to an event its editor may not be able to edit, and one
	 * that gave it another slug would move it to another date. Only a
	 * schedule change, through `carry()`, renames an override. The date
	 * editor's REST saves drop both before this, in `Date_Editor::keep_changes()`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data    The post's columns about to be saved, slashed.
	 * @param array<string, mixed> $postarr The post as the save was given it.
	 *
	 * @return array<string, mixed> The columns, with the stored parent and slug for an existing override.
	 */
	public function keep_with_date( array $data, array $postarr ): array {
		$post_id = (int) ( $postarr['ID'] ?? 0 );
		// A new post has no ID, and get_post( 0 ) would return the global post.
		$existing = $post_id ? get_post( $post_id ) : null;

		if (
			self::POST_TYPE !== ( $data['post_type'] ?? '' )
			|| ! $existing instanceof WP_Post
			|| self::POST_TYPE !== $existing->post_type
		) {
			return $data;
		}

		$data['post_parent'] = $existing->post_parent;

		if ( ! $this->carrying ) {
			// A save that sends the trash status has core store the slug suffixed before this runs.
			$data['post_name'] = wp_slash( (string) preg_replace( '/__trashed$/', '', $existing->post_name ) );
		}

		return $data;
	}

	/**
	 * Keep an override in a status its date is looked up by.
	 *
	 * Hooked to `wp_insert_post_data`, so it covers every save, such as the
	 * classic edit screen, Bulk Edit or XML-RPC. `lookup()` finds only
	 * published and draft overrides, so one saved under another status would
	 * leave its date free for `save()` to give it a second. Publishing stores
	 * the `inherit` status, and any other status sent, such as private or
	 * trash, stores a draft, which no viewer sees. The date editor's REST
	 * saves do the same, or are refused with a reason, before this, in
	 * `Date_Editor::keep_changes()`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The post's columns about to be saved, slashed.
	 *
	 * @return array<string, mixed> The columns, with a published or draft status for an override.
	 */
	public function keep_status( array $data ): array {
		if ( self::POST_TYPE === ( $data['post_type'] ?? '' ) ) {
			$data['post_status'] = in_array( $data['post_status'] ?? '', array( 'publish', self::STATUS ), true )
				? self::STATUS
				: self::DRAFT;
		}

		return $data;
	}

	/**
	 * Keep an override's slug its date's recurrence ID.
	 *
	 * Hooked to `wp_unique_post_slug`. Core suffixes an all-digit slug, such
	 * as an all-day date's, so it can't be read as a page number, but an
	 * override has no URL of its own.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param string $slug          The unique slug.
	 * @param int    $post_id       The post ID.
	 * @param string $post_status   The post status.
	 * @param string $post_type     The post type.
	 * @param int    $post_parent   The parent post ID.
	 * @param string $original_slug The slug asked for.
	 *
	 * @return string The slug asked for, for an override.
	 */
	public function keep_slug(
		string $slug,
		int $post_id,
		string $post_status,
		string $post_type,
		int $post_parent,
		string $original_slug
	): string {
		return self::POST_TYPE === $post_type ? $original_slug : $slug;
	}

	/**
	 * Forget a series' overrides once one of them changes.
	 *
	 * Hooked to `clean_post_cache`, which saving or deleting a post fires.
	 * Cleaning a series, as an undone schedule write does, also drops the
	 * overrides this request renamed, which the database has as they were.
	 *
	 * @since TBD
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post.
	 *
	 * @return void
	 */
	public function flush( int $post_id, WP_Post $post ): void {
		if ( self::POST_TYPE === $post->post_type ) {
			wp_cache_delete( (int) $post->post_parent, self::CACHE_GROUP );

			return;
		}

		foreach ( $this->moved[ $post_id ] ?? array() as $override_id ) {
			clean_post_cache( $override_id );
		}
	}

	/**
	 * Delete a series' overrides with it.
	 *
	 * Hooked to `before_delete_post`. Core only moves children of the same post type, so these would be left behind.
	 *
	 * @since TBD
	 *
	 * @param int     $post_id The post being deleted.
	 * @param WP_Post $post    The post.
	 *
	 * @return void
	 */
	public function delete_for_series( int $post_id, WP_Post $post ): void {
		if ( ! post_type_supports( $post->post_type, Event::SUPPORT ) ) {
			return;
		}

		// In batches, since a long series can have many. Each pass deletes
		// what it found, so the next one starts again from the first.
		do {
			$ids = get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => array( self::STATUS, self::DRAFT ),
					'post_parent'    => $post_id,
					'posts_per_page' => self::DELETE_BATCH,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);

			$deleted = array_filter( array_map( static fn( int $id ) => wp_delete_post( $id, true ), $ids ) );

			// Stop once a pass finds none, or can't delete one, which the next pass would find again.
			$more = $ids && count( $deleted ) === count( $ids );
		} while ( $more );
	}

	/**
	 * Mark a series modified once one of its overrides is deleted.
	 *
	 * Hooked to `after_delete_post`, so it covers `delete()` and the date
	 * editor's reset, and runs once the override's caches are gone. A calendar
	 * entry's sequence counts when an override was modified, so without this it
	 * would drop with the override, and a client ignores an entry whose
	 * sequence dropped. A series being deleted is left alone.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's after_delete_post signature.
	 *
	 * @param int     $post_id The deleted post ID.
	 * @param WP_Post $post    The deleted post.
	 *
	 * @return void
	 */
	public function touch_series( int $post_id, WP_Post $post ): void {
		$series = Date_Editor::series_of( $post );

		// Still running while `delete_for_series()` deletes a series' overrides.
		if ( $series && ! doing_action( 'before_delete_post' ) ) {
			wp_update_post( array( 'ID' => $series->ID ) );
		}
	}

	/**
	 * Move overrides with the dates a schedule change carried over.
	 *
	 * Hooked to `gatherpress_event_dates_carried`. An override belongs to its
	 * occurrence, whatever its date and time become, as its RSVPs do. An
	 * override a removed date kept at the new date is set aside, its slug
	 * suffixed with its ID, so the carried one shows. Part of the
	 * schedule's write, so a failed rename undoes it.
	 *
	 * @since TBD
	 *
	 * @param mixed                 $carried True so far, or why something couldn't follow.
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Each carried date's old ID to its new one.
	 *
	 * @return mixed True once the overrides followed their dates, false if a rename failed, or the earlier failure.
	 */
	public function carry( mixed $carried, int $post_id, array $map ): mixed {
		if ( true !== $carried ) {
			return $carried;
		}

		// Every override is looked up before any is renamed, so a date carried to another's old ID isn't moved twice.
		$moves = array();

		foreach ( $map as $from => $to ) {
			$override = $this->find( $post_id, $from );

			if ( $override ) {
				$moves[ $override->ID ] = strtolower( $to );
			}
		}

		// One a removed date kept would hide the carried one, so it's set aside under its own ID, not deleted.
		foreach ( $moves as $to ) {
			$there = $this->find( $post_id, $to );

			if ( $there && ! isset( $moves[ $there->ID ] ) ) {
				$moves[ $there->ID ] = "{$to}-{$there->ID}";
			}
		}

		$this->moved[ $post_id ] = array_merge( $this->moved[ $post_id ] ?? array(), array_keys( $moves ) );

		// Put back as found, so a schedule change a save's listener starts doesn't end this one's renames.
		$was_carrying   = $this->carrying;
		$this->carrying = true;

		try {
			foreach ( $moves as $override_id => $to ) {
				$renamed = wp_update_post(
					array(
						'ID'        => $override_id,
						'post_name' => $to,
					),
					true
				);

				if ( is_wp_error( $renamed ) ) {
					return false;
				}
			}
		} finally {
			$this->carrying = $was_carrying;
		}

		return true;
	}

	/**
	 * A date's own title.
	 *
	 * Hooked to `the_title`. The date's title goes through `get_the_title()`,
	 * so it gets the event's Protected or Private label and the same title
	 * filters as the event's title. An event still behind its password keeps
	 * its own title: a date is shown outside its own page too, such as in the
	 * event feed, where nothing else checks the password first.
	 *
	 * @since TBD
	 *
	 * @param string $title   The title.
	 * @param mixed  $post_id The post ID. Some callers leave it out or pass null.
	 *
	 * @return string The override's title when it sets one and the event's password isn't needed, or the title.
	 */
	public function title( string $title, mixed $post_id = 0 ): string {
		$override = ! $this->titling && is_numeric( $post_id ) && $post_id ? $this->current( (int) $post_id ) : null;
		$post     = $override ? get_post( (int) $post_id ) : null;

		if (
			! $override
			|| '' === $override->post_title
			|| ! $post instanceof WP_Post
			|| post_password_required( $post )
		) {
			return $title;
		}

		$post             = clone $post;
		$post->post_title = $override->post_title;
		$this->titling    = true;

		try {
			return get_the_title( $post );
		} finally {
			$this->titling = false;
		}
	}

	/**
	 * A date's own title, on the date's page.
	 *
	 * Hooked to `single_post_title`, which the document title reads. An event
	 * still behind its password keeps its own title, as in `title()`.
	 *
	 * @since TBD
	 *
	 * @param string  $title The title.
	 * @param WP_Post $post  The post.
	 *
	 * @return string The override's title when it sets one and the event's password isn't needed, or the title.
	 */
	public function single_title( string $title, WP_Post $post ): string {
		$override = $this->current( $post );

		return $override && '' !== $override->post_title && ! post_password_required( $post )
			? $override->post_title
			: $title;
	}

	/**
	 * A date's own content.
	 *
	 * Hooked to `content_pagination`, which runs as a post is set up, before
	 * `get_the_content()` reads it and before its blocks render, so the
	 * date's own blocks are the ones rendered, its excerpt is made from them,
	 * and its page breaks are its own.
	 *
	 * @since TBD
	 *
	 * @param string[] $pages The content, split into pages.
	 * @param WP_Post  $post  The post.
	 *
	 * @return string[] The override's pages when it sets content, or the pages.
	 */
	public function content( array $pages, WP_Post $post ): array {
		$override = $this->current( $post );

		return $override && '' !== $override->post_content ? self::paginate( $override->post_content ) : $pages;
	}

	/**
	 * Check the page a date's URL asks for against the date's own content.
	 *
	 * Hooked to `pre_handle_404`. Core counts the event's pages, so a date
	 * with more pages than its event would 404 past the event's last page,
	 * and one with fewer would show a page it doesn't have. A repeating
	 * event's plain URL goes to its next date, so its pages are that date's.
	 * An event still behind its password is left to core, so its dates' page
	 * counts aren't revealed.
	 *
	 * @since TBD
	 *
	 * @param bool     $preempt Whether something already handled the request.
	 * @param WP_Query $query   The main query.
	 *
	 * @return bool True once the page is checked against the date's content, or whether it was handled.
	 */
	public function check_page( bool $preempt, WP_Query $query ): bool {
		$page = (int) $query->get( 'page' );
		$post = $query->post;

		if (
			$preempt
			|| $page < 2
			|| ! $post instanceof WP_Post
			|| ! $query->is_singular()
			|| ! post_type_supports( $post->post_type, Event::SUPPORT )
			|| post_password_required( $post )
		) {
			return $preempt;
		}

		$key      = (string) $query->get( Date_Pages::QUERY_VAR );
		$event    = new Event( $post->ID );
		$date     = '' !== $key
			? $event->occurrences()->find( $key )
			: ( get_post_meta( $post->ID, Rules::META_KEY, false ) ? $event->occurrences()->primary() : null );
		$override = $date
			? Current_Occurrence::get_instance()->with( $post->ID, $date, fn(): ?WP_Post => $this->current( $post ) )
			: null;

		if ( ! $override || '' === $override->post_content ) {
			return $preempt;
		}

		if ( $page > count( self::paginate( $override->post_content ) ) ) {
			$query->set_404();
			status_header( 404 );
			nocache_headers();
		}

		return true;
	}

	/**
	 * Links to a date's own pages, when only the date's content has page breaks.
	 *
	 * Hooked to `render_block_core/post-content`. The block adds page links
	 * when the post's content has a Page Break block, and it checks the
	 * event's content, not the date's.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The rendered block.
	 * @param array<string, mixed> $block         The parsed block, whose `tagName` is its wrapper's tag.
	 * @param WP_Block             $instance      The block, whose context has the post it shows.
	 *
	 * @return string The rendered block, with the date's page links when the block didn't add them.
	 */
	public function page_links( string $block_content, array $block, WP_Block $instance ): string {
		// The wrapper's tag, picked as the block picks it.
		$tag      = $block['attrs']['tagName'] ?? 'div';
		$tag      = is_string( $tag ) && '' !== $tag && tag_escape( $tag ) === $tag ? $tag : 'div';
		$post     = get_post( isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : null );
		$override = $post ? $this->current( $post ) : null;
		$end      = strrpos( $block_content, "</{$tag}>" );

		if (
			! $override
			|| false === $end
			|| ! has_block( 'core/nextpage', $override->post_content )
			|| has_block( 'core/nextpage', $post )
		) {
			return $block_content;
		}

		// Inside the block's wrapper, where the block puts its own page links.
		return substr_replace( $block_content, wp_link_pages( array( 'echo' => 0 ) ), $end, 0 );
	}

	/**
	 * Split content into pages at its page breaks, as `WP_Query::generate_postdata()` does.
	 *
	 * @since TBD
	 *
	 * @param string $content The content.
	 *
	 * @return string[] The pages.
	 */
	public static function paginate( string $content ): array {
		if ( ! str_contains( $content, '<!--nextpage-->' ) ) {
			return array( $content );
		}

		$content = str_replace(
			array( "\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n" ),
			'<!--nextpage-->',
			$content
		);
		// The page break block's delimiters go, so no page holds half a block.
		$content = str_replace( array( '<!-- wp:nextpage -->', '<!-- /wp:nextpage -->' ), '', $content );

		// A break at the very start doesn't make an empty first page.
		if ( str_starts_with( $content, '<!--nextpage-->' ) ) {
			$content = substr( $content, strlen( '<!--nextpage-->' ) );
		}

		return explode( '<!--nextpage-->', $content );
	}

	/**
	 * A date's own excerpt.
	 *
	 * Hooked to `get_the_excerpt`. Without one, the series' excerpt is used,
	 * or one made from the date's content when the series has none either.
	 *
	 * @since TBD
	 *
	 * @param mixed $excerpt The excerpt.
	 * @param mixed $post    The post. Some callers leave it out, for the global post, or pass an ID.
	 *
	 * @return mixed The override's excerpt when it sets one, or the excerpt unchanged.
	 */
	public function excerpt( mixed $excerpt, mixed $post = null ): mixed {
		$post     = is_numeric( $post ) ? (int) $post : $post;
		$post     = is_int( $post ) || $post instanceof WP_Post || null === $post ? get_post( $post ) : null;
		$override = $post ? $this->current( $post ) : null;

		return $override && '' !== $override->post_excerpt ? $override->post_excerpt : $excerpt;
	}

	/**
	 * A date's own terms, such as its venue.
	 *
	 * Hooked to `get_the_terms`. A date with no terms in a taxonomy has the series' terms in it.
	 * So does one that sets no status of its own, and every date of a canceled series is canceled.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[]|WP_Error|false $terms    The terms.
	 * @param int                      $post_id  The post ID.
	 * @param string                   $taxonomy The taxonomy.
	 *
	 * @return WP_Term[]|WP_Error|false The override's terms when it has some in the taxonomy, or the terms.
	 */
	public function terms( array|WP_Error|false $terms, int $post_id, string $taxonomy ): array|WP_Error|false {
		$override = $this->current( $post_id );
		$own      = $override ? get_the_terms( $override, $taxonomy ) : false;
		$shared   = is_array( $terms ) ? array_column( $terms, 'slug' ) : array();

		if (
			Event::TAXONOMY_STATUS === $taxonomy
			&& (
				'' === Occurrence_Status::own( $override )
				|| in_array( Status::STATUS_CANCELED, $shared, true )
			)
		) {
			return $terms;
		}

		return is_array( $own ) && $own ? $own : $terms;
	}

	/**
	 * A date's own post meta, such as its featured image or online link.
	 *
	 * Hooked to `get_post_metadata`. A key the date doesn't have is read from
	 * the series, and so is every key in `SERIES_META`, since the date itself
	 * gives the dates. Reading every key at once returns the series' meta with
	 * the date's on top.
	 *
	 * @since TBD
	 *
	 * @param mixed  $value     The value so far: null unless something else short-circuited the read.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key, or empty for every key.
	 *
	 * @return mixed The override's values when it has the key, or the value. Core takes the first for a single read.
	 */
	public function meta( mixed $value, int $object_id, string $meta_key ): mixed {
		$override = null === $value && self::overridable( $meta_key ) ? $this->current( $object_id ) : null;

		if ( ! $override ) {
			return $value;
		}

		$own = array_filter(
			self::raw_meta( $override->ID ),
			static fn( string $key ): bool => self::overridable( $key ),
			ARRAY_FILTER_USE_KEY
		);

		// Read as empty, so the date shows no image instead of the event's.
		if ( Date_Editor::NO_THUMBNAIL === (int) ( $own[ Date_Editor::THUMBNAIL_KEY ][0] ?? 0 ) ) {
			$own[ Date_Editor::THUMBNAIL_KEY ] = array( '' );
		}

		if ( '' === $meta_key ) {
			return array_merge( self::raw_meta( $object_id ), $own );
		}

		return isset( $own[ $meta_key ] ) ? array_map( 'maybe_unserialize', $own[ $meta_key ] ) : $value;
	}

	/**
	 * Whether a date can set its own value for a meta key.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key, or empty for every key.
	 *
	 * @return bool False for the keys always read from the series.
	 */
	public static function overridable( string $meta_key ): bool {
		foreach ( self::SERIES_META_PREFIXES as $prefix ) {
			if ( str_starts_with( $meta_key, $prefix ) ) {
				return false;
			}
		}

		return ! in_array( $meta_key, self::SERIES_META, true );
	}

	/**
	 * A post's meta as stored, read from the meta cache without the `get_post_metadata` filter.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<string, string[]> Each key's stored values.
	 */
	public static function raw_meta( int $post_id ): array {
		$meta = wp_cache_get( $post_id, 'post_meta' );

		if ( ! is_array( $meta ) ) {
			$meta = update_meta_cache( 'post', array( $post_id ) )[ $post_id ] ?? array();
		}

		return $meta;
	}
}
