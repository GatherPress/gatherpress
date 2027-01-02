<?php
/**
 * Gives one occurrence of a repeating event its own title, content, venue and meta.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Change;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Block;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Per-occurrence overrides of a repeating event.
 *
 * An occurrence's override is a post of its own, holding only what that occurrence sets:
 * a title, content, an excerpt, terms such as a venue, and post meta such as
 * a featured image or an online link. While the series shows that occurrence, each
 * of those reads comes from the override when it sets it, and from the
 * series when it doesn't. A past occurrence without a title of its own has the
 * one its series had then, which `Titles` keeps.
 *
 * An override is a child of its series, named by the occurrence's recurrence ID.
 * Its post type doesn't declare event dates, so it never gets a row in the
 * events table or the occurrence index. A published override has the `inherit`
 * status and a draft the `draft` status, neither of which term counts
 * include. Only a published override changes what its occurrence shows, except in
 * a preview. It moves with its occurrence when a schedule change carries the occurrence
 * over, and goes when its series is deleted.
 *
 * @since TBD
 */
final class Overrides {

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
	const POST_TYPE = 'gatherpress_override';

	/**
	 * The status of a published override, whose changes its occurrence shows.
	 *
	 * `inherit`, as revisions have, rather than `publish`, since an override
	 * is only data for its series: it keeps the override out of term counts.
	 *
	 * @since TBD
	 * @var string
	 */
	const STATUS = 'inherit';

	/**
	 * The status of a draft override, whose occurrence shows its series' details until it is published.
	 *
	 * @since TBD
	 * @var string
	 */
	const DRAFT = 'draft';

	/**
	 * Cache group holding, for each series by post ID, the occurrences looked up so far and their override IDs, 0 for
	 * none.
	 *
	 * @since TBD
	 * @var string
	 */
	const CACHE_GROUP = 'gatherpress_occurrence_overrides';

	/**
	 * How many overrides to read per query.
	 *
	 * @since TBD
	 * @var int
	 */
	const BATCH_SIZE = 100;

	/**
	 * The most words the Excerpt block shows, so a list row's excerpt made from content has enough for it.
	 *
	 * @since TBD
	 * @var int
	 */
	const EXCERPT_LENGTH = 100;

	/**
	 * Meta always read from the series: its occurrences and schedule, which the occurrence itself supplies.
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
		Permalink::META_KEY,
		Aliases::META_KEY,
		Change::META_KEY,
		Move::META_KEY,
		Titles::META_KEY,
	);

	/**
	 * Prefixes of WordPress's own bookkeeping meta, also always read from the series.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const SERIES_META_PREFIXES = array( '_edit_', '_wp_' );

	/**
	 * The series whose overrides' posts, meta and terms this request has loaded, by blog ID and then post ID.
	 *
	 * @since TBD
	 * @var array<int, array<int, true>>
	 */
	private array $primed = array();

	/**
	 * Whether an occurrence's title is being run through the title filters, so `title()` leaves it alone.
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
	 * Whether a schedule change is renaming overrides, so `keep_with_occurrence()` lets their slugs change.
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
		add_filter( 'wp_insert_post_data', array( $this, 'keep_with_occurrence' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'keep_status' ) );
		add_filter( 'wp_unique_post_slug', array( $this, 'keep_slug' ), 10, 6 );
		add_filter( 'pre_trash_post', array( $this, 'refuse_trash' ), 10, 2 );
		add_action( 'clean_post_cache', array( $this, 'flush' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prime' ) );
		add_action( 'before_delete_post', array( $this, 'delete_for_series' ), 10, 2 );
		add_action( 'after_delete_post', array( $this, 'touch_series' ), 10, 2 );
		add_filter( 'gatherpress_event_occurrences_carry_result', array( $this, 'carry' ), 10, 3 );
		// Last, since it runs the occurrence's title through every title filter itself.
		add_filter( 'the_title', array( $this, 'title' ), PHP_INT_MAX, 2 );
		// Before wptexturize() and strip_tags() at 10, so they format the occurrence's title too.
		add_filter( 'single_post_title', array( $this, 'single_title' ), 9, 2 );
		add_filter( 'content_pagination', array( $this, 'content' ), 10, 2 );
		add_filter( 'pre_handle_404', array( $this, 'check_page' ), 10, 2 );
		add_filter( 'render_block_core/post-content', array( $this, 'page_links' ), 10, 3 );
		// Before wp_trim_excerpt() at 10 makes one from the content, so an occurrence's own excerpt is used as written.
		add_filter( 'get_the_excerpt', array( $this, 'excerpt' ), 9, 2 );
		add_filter( 'get_the_terms', array( $this, 'terms' ), 10, 3 );
		add_filter( 'get_post_metadata', array( $this, 'meta' ), 10, 3 );
		add_filter( 'map_meta_cap', array( Rest_Controller::class, 'map_type_caps' ), 10, 3 );
	}

	/**
	 * Register the override post type.
	 *
	 * Not public and not listed anywhere: an override is only read through its
	 * series, and edited from the occurrence's page.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				// The occurrence editor names an occurrence after its own event's post type.
				'labels'                => self::labels(),
				'public'                => false,
				// Edited in the block editor, opened from the occurrence's page rather than from a menu.
				'show_ui'               => true,
				'show_in_menu'          => false,
				'show_in_rest'          => true,
				// Only the occurrence's editor reads overrides over REST.
				'rest_controller_class' => Rest_Controller::class,
				'map_meta_cap'          => true,
				// Its own names, which no role has. `Rest_Controller::map_type_caps()` answers them.
				'capability_type'       => array( 'gatherpress_override', 'gatherpress_overrides' ),
				// Only created for an occurrence its event has, by Editor::open().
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
	 * The override post type's labels.
	 *
	 * @since TBD
	 *
	 * @return array<string, string> The labels.
	 */
	protected static function labels(): array {
		return array(
			'name'                     => _x( 'Occurrences', 'Post type general name', 'gatherpress' ),
			'singular_name'            => _x( 'Occurrence', 'Post type singular name', 'gatherpress' ),
			'add_new'                  => __( 'Add Occurrence', 'gatherpress' ),
			'add_new_item'             => __( 'Add Occurrence', 'gatherpress' ),
			'new_item'                 => __( 'New Occurrence', 'gatherpress' ),
			'edit_item'                => __( 'Edit Occurrence', 'gatherpress' ),
			'view_item'                => __( 'View Occurrence', 'gatherpress' ),
			'view_items'               => __( 'View Occurrences', 'gatherpress' ),
			'all_items'                => __( 'All Occurrences', 'gatherpress' ),
			'search_items'             => __( 'Search Occurrences', 'gatherpress' ),
			'not_found'                => __( 'No occurrences found.', 'gatherpress' ),
			'not_found_in_trash'       => __( 'No occurrences found in Trash.', 'gatherpress' ),
			'attributes'               => __( 'Occurrence Attributes', 'gatherpress' ),
			'item_published'           => __( 'Occurrence published.', 'gatherpress' ),
			'item_published_privately' => __( 'Occurrence published privately.', 'gatherpress' ),
			'item_reverted_to_draft'   => __( 'Occurrence reverted to draft.', 'gatherpress' ),
			'item_scheduled'           => __( 'Occurrence scheduled.', 'gatherpress' ),
			'item_updated'             => __( 'Occurrence updated.', 'gatherpress' ),
			'item_link'                => _x( 'Occurrence Link', 'navigation link block title', 'gatherpress' ),
			'item_link_description'    => _x(
				'A link to an occurrence.',
				'navigation link block description',
				'gatherpress',
			),
		);
	}

	/**
	 * Give overrides the taxonomies of every event post type, so an occurrence can have its own venue, topics or
	 * status.
	 *
	 * An override gets the event status taxonomy's default term when it's
	 * created, which `Status::own()` reads as following the event unless it was chosen.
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
	 * The override of one occurrence of a series.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return WP_Post|null The override, or null when the occurrence has none.
	 */
	public function find( int $series_id, string $recurrence_id ): ?WP_Post {
		$id = $this->overrides_of( $series_id )[ strtolower( $recurrence_id ) ] ?? 0;

		return $id ? get_post( $id ) : null;
	}

	/**
	 * Load the overrides of a list's events together.
	 *
	 * Hooked to `the_posts`. Showing an event's occurrence, or finding its next one,
	 * reads the event's overrides, which would otherwise be a query for each event.
	 *
	 * @since TBD
	 *
	 * @param mixed $posts The posts of the list.
	 *
	 * @return mixed The posts.
	 */
	public function prime( mixed $posts ): mixed {
		$events = array_filter(
			is_array( $posts ) ? $posts : array(),
			static fn( mixed $post ): bool => $post instanceof WP_Post
				&& post_type_supports( $post->post_type, Event::SUPPORT )
		);

		if ( ! $events ) {
			return $posts;
		}

		$ids     = array_unique( array_map( 'intval', array_column( $events, 'ID' ) ) );
		$cached  = array_filter( wp_cache_get_multiple( $ids, self::CACHE_GROUP ), 'is_array' );
		$missing = array_diff( $ids, array_keys( $cached ) );

		// One event is looked up when it's asked about.
		if ( count( $missing ) > 1 ) {
			foreach ( $this->lookup( $missing ) as $series_id => $lookup ) {
				wp_cache_set( $series_id, $lookup, self::CACHE_GROUP );
			}
		}

		// A lookup loads the overrides it finds, but a cached one has only their IDs. Counts rows rather than events,
		// since a list of each occurrence can have many rows of one event.
		if ( count( $events ) > 1 ) {
			$this->prime_posts( $cached );
		}

		return $posts;
	}

	/**
	 * Load the posts, meta and terms of series' overrides together, once per request.
	 *
	 * With a persistent object cache, a series' override IDs can be cached while
	 * nothing has loaded the overrides, and each would then be read by itself.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, int>> $lookups For each event, its overrides' post IDs by slug.
	 *
	 * @return void
	 */
	private function prime_posts( array $lookups ): void {
		$blog_id = get_current_blog_id();
		$primed  = $this->primed[ $blog_id ] ?? array();
		$lookups = array_diff_key( $lookups, $primed );

		if ( ! $lookups ) {
			return;
		}

		// Without their slugs, which series share, so merging keeps every ID.
		_prime_post_caches( array_merge( ...array_map( 'array_values', array_values( $lookups ) ) ) );

		$this->primed[ $blog_id ] = $primed + array_fill_keys( array_keys( $lookups ), true );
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

		// All of a series' overrides at once, since a list or calendar asks about many of its occurrences.
		if ( ! is_array( $lookup ) ) {
			$lookup = $this->lookup( array( $series_id ) )[ $series_id ];

			wp_cache_set( $series_id, $lookup, self::CACHE_GROUP );
		}

		return $lookup;
	}

	/**
	 * A series' published overrides, by the slug of each, which is its occurrence's recurrence ID in lowercase.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<string, WP_Post> The overrides.
	 */
	public function published( int $series_id ): array {
		return array_filter(
			$this->all_of( $series_id ),
			static fn( ?WP_Post $override ): bool => self::STATUS === $override?->post_status
		);
	}

	/**
	 * A series' overrides, drafts included, by slug, loaded together.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<string, WP_Post|null> The overrides, with null for one that no longer exists.
	 */
	private function all_of( int $series_id ): array {
		$overrides = $this->overrides_of( $series_id );

		$this->prime_posts( array( $series_id => $overrides ) );

		return array_map( 'get_post', $overrides );
	}

	/**
	 * The override of the occurrence a series is showing.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|int $post The event post, or its ID. A post carrying an occurrence, as a list row does, shows that
	 *                          occurrence.
	 *
	 * @return WP_Post|null The override, or null when no occurrence is shown or the occurrence has no published
	 *                      override, or when the event no longer repeats. A preview shows a draft, and the previewer's
	 *                      unsaved changes.
	 */
	public function current( WP_Post|int $post ): ?WP_Post {
		$post_id = $post instanceof WP_Post ? $post->ID : $post;

		// An override reads as itself, and a post that isn't an event has no occurrences.
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT ) ) {
			return null;
		}

		$occurrence = self::shown_occurrence( $post );
		$override   = null === $occurrence ? null : $this->find( $post_id, $occurrence['recurrence_id'] );

		return $override && self::repeats( $post_id ) ? Editor::get_instance()->shown( $override ) : null;
	}

	/**
	 * Whether an event repeats, so its occurrences can show changes of their own.
	 *
	 * An event that stopped repeating keeps its overrides, for when it repeats
	 * again. Its one occurrence has the key its first one had, but is the event
	 * itself, so it shows the event's own values.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True if it has repeat rules.
	 */
	public static function repeats( int $post_id ): bool {
		return (bool) get_post_meta( $post_id, Rules::META_KEY, false );
	}

	/**
	 * The occurrence a series is showing.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|int $post The event post, or its ID. A post carrying an occurrence, as a list row does, shows that
	 *                          occurrence.
	 *
	 * @return array<string, string>|null The occurrence, keyed by `Current::FIELDS`, or null when none is shown.
	 */
	private static function shown_occurrence( WP_Post|int $post ): ?array {
		return $post instanceof WP_Post
			? Current::from_post( $post ) ?? Current::get_instance()->get( $post->ID )
			: Current::get_instance()->get( $post );
	}

	/**
	 * The title of the occurrence a series is showing, where it isn't the series' own.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|int $post The event post, or its ID, as `current()` takes it.
	 *
	 * @return string The title the occurrence sets, or else the one its series had when it ended, as stored. An empty
	 *                string when it shows the series' title.
	 */
	public function own_title( WP_Post|int $post ): string {
		$own        = $this->current( $post )->post_title ?? '';
		$occurrence = '' === $own ? self::shown_occurrence( $post ) : null;

		return $occurrence
			? Titles::at( $post instanceof WP_Post ? $post->ID : $post, $occurrence['datetime_end_gmt'] )
			: $own;
	}

	/**
	 * When the changes of any of an event's occurrences were last modified, in GMT.
	 *
	 * For a calendar entry's sequence. An occurrence with changes of its own is
	 * part of its series' entry, and one canceled is left out of it, so a change to
	 * one changes the series. All of its entries have the same sequence, so one
	 * downloaded alone is never older than the copy a feed gave. A draft counts, so
	 * that unpublishing an occurrence's changes raises the sequence too.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string Date and time in `Y-m-d H:i:s`, or an empty string when no occurrence has changes.
	 */
	public function latest_change( int $post_id ): string {
		$changes = array_map(
			static fn( ?WP_Post $override ): string => (string) ( $override->post_modified_gmt ?? '' ),
			$this->all_of( $post_id )
		);

		return $changes ? max( $changes ) : '';
	}

	/**
	 * The override of one occurrence of a series, created if the occurrence doesn't have one yet.
	 *
	 * Only for an occurrence the series has, so an occurrence a schedule change removed,
	 * whose override is kept with its RSVPs, isn't opened again.
	 *
	 * Set what the occurrence overrides on the returned post: its title, content and
	 * excerpt with `wp_update_post()`, its terms with `wp_set_object_terms()`,
	 * and its meta with `update_post_meta()`. Terms and meta don't change when
	 * the override was modified, so call `wp_update_post()` after them, or
	 * subscribed calendars keep the occurrence's old details.
	 *
	 * Created while holding the schedule's lock, which a schedule change takes
	 * to carry overrides with their occurrences, so the occurrence is checked and its
	 * override created against the same schedule, and two requests opening a
	 * occurrence at once share its override.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param string $status        The status a new override gets: `STATUS` to publish it, or `DRAFT`.
	 *                              An existing override keeps its own.
	 *
	 * @return int|WP_Error The override's post ID, or why it couldn't be created, such as another
	 *                      request saving the occurrence for longer than the lock waits.
	 */
	public function save( int $series_id, string $recurrence_id, string $status = self::STATUS ): int|WP_Error {
		$busy = static fn(): WP_Error => new WP_Error(
			'gatherpress_occurrence_busy',
			__( 'Another request is saving this occurrence. Try again in a moment.', 'gatherpress' ),
			array( 'status' => 409 )
		);

		return ( new Lock( $series_id, 'rules' ) )->run(
			function () use ( $series_id, $recurrence_id, $status ): int|WP_Error {
				// Read fresh, as a schedule change or another save may have run meanwhile.
				wp_cache_delete( $series_id, 'post_meta' );
				wp_cache_delete( $series_id, self::CACHE_GROUP );

				if ( ! $this->has_occurrence( $series_id, $recurrence_id ) ) {
					return self::no_such_occurrence( $series_id );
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
	 * Remove an occurrence's override, so the occurrence reads everything from its series again.
	 *
	 * Removed while holding the schedule's lock, so a schedule change can't
	 * carry the override to another occurrence between finding and deleting it.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return bool True if the occurrence had an override and it was removed.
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
	 * Whether a series has an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return bool True when the post is an event with that occurrence on its schedule.
	 */
	private function has_occurrence( int $series_id, string $recurrence_id ): bool {
		return post_type_supports( (string) get_post_type( $series_id ), Event::SUPPORT )
			&& null !== ( new Event( $series_id ) )->occurrences()->find( $recurrence_id );
	}

	/**
	 * The error for an occurrence its series doesn't have.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return WP_Error The error, with a 404 status.
	 */
	public static function no_such_occurrence( int $series_id ): WP_Error {
		$singular = Utility::post_type_label( 'singular_name', (string) get_post_type( $series_id ) );

		return new WP_Error(
			'gatherpress_occurrence_not_found',
			sprintf(
				/* translators: %s: Singular post type label, e.g. "event". */
				__( 'The %s has no such occurrence.', 'gatherpress' ),
				strtolower( '' !== $singular ? $singular : __( 'Event', 'gatherpress' ) )
			),
			array( 'status' => 404 )
		);
	}

	/**
	 * Look up series' overrides in the database, by the slug of each, which is its occurrence's recurrence ID in
	 * lowercase.
	 *
	 * One query for every series, unless they have more than a batch of overrides
	 * between them. The first created wins should two ever name the same
	 * occurrence. Filters are suppressed, as `get_posts()` does by default, so a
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
		$lookup = array_fill_keys( $series_ids, array() );
		$page   = 1;

		// Every override is needed, since one left out would show its occurrence without its changes.
		do {
			$overrides = get_posts(
				array(
					'post_type'       => self::POST_TYPE,
					'post_status'     => array( self::STATUS, self::DRAFT ),
					'post_parent__in' => $series_ids,
					'posts_per_page'  => self::BATCH_SIZE,
					'paged'           => $page,
					'orderby'         => 'ID',
					'order'           => 'ASC',
					'no_found_rows'   => true,
				)
			);
			$is_full   = self::BATCH_SIZE === count( $overrides );

			foreach ( $overrides as $override ) {
				$lookup[ $override->post_parent ][ $override->post_name ] ??= $override->ID;
			}

			++$page;
		} while ( $is_full );

		return $lookup;
	}

	/**
	 * Keep overrides out of the trash.
	 *
	 * Hooked to `pre_trash_post`. A trashed override would leave its occurrence
	 * free for `save()` to give it a second, and restoring the first would
	 * leave the occurrence with two. Removing an occurrence's changes deletes its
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
	 * import or XML-RPC, and clears a password already stored. An occurrence's page
	 * uses its event's password. The occurrence editor's REST saves are refused
	 * with a reason before this, by `Editor::keep_changes()`.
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
	 * Keep an override with its event and occurrence, whatever a save sends.
	 *
	 * Hooked to `wp_insert_post_data`, so it covers every save, such as the
	 * classic edit screen, Quick Edit or XML-RPC. Whoever can edit an event
	 * can edit its overrides, so a save that gave an override another parent
	 * would hand it to an event its editor may not be able to edit, and one
	 * that gave it another slug would move it to another occurrence. Only a
	 * schedule change, through `carry()`, renames an override. The occurrence
	 * editor's REST saves drop both before this, in `Editor::keep_changes()`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data    The post's columns about to be saved, slashed.
	 * @param array<string, mixed> $postarr The post as the save was given it.
	 *
	 * @return array<string, mixed> The columns, with the stored parent and slug for an existing override.
	 */
	public function keep_with_occurrence( array $data, array $postarr ): array {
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
	 * Keep an override in a status its occurrence is looked up by.
	 *
	 * Hooked to `wp_insert_post_data`, so it covers every save, such as the
	 * classic edit screen, Bulk Edit or XML-RPC. `lookup()` finds only
	 * published and draft overrides, so one saved under another status would
	 * leave its occurrence free for `save()` to give it a second. Publishing stores
	 * the `inherit` status, and any other status sent, such as private or
	 * trash, stores a draft, which no viewer sees. The occurrence editor's REST
	 * saves do the same, or are refused with a reason, before this, in
	 * `Editor::keep_changes()`.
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
	 * Keep an override's slug its occurrence's recurrence ID.
	 *
	 * Hooked to `wp_unique_post_slug`. Core suffixes an all-digit slug, such
	 * as an all-day occurrence's, so it can't be read as a page number, but an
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
					'posts_per_page' => self::BATCH_SIZE,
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
	 * Hooked to `after_delete_post`, so it covers `delete()` and the occurrence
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
		$series = Editor::series_of( $post );

		// Still running while `delete_for_series()` deletes a series' overrides.
		if ( $series && ! doing_action( 'before_delete_post' ) ) {
			Move_Observer::mark_modified( $series->ID );
		}
	}


	/**
	 * Move overrides with the occurrences a schedule change carried over.
	 *
	 * Hooked to `gatherpress_event_occurrences_carry_result`. An override belongs to its
	 * occurrence, whatever its date and time become, as its RSVPs do. None is
	 * carried onto another, since `Aliases` carries no occurrence to one with an
	 * override of its own. Part of the schedule's write, so a failed rename
	 * undoes it.
	 *
	 * @since TBD
	 *
	 * @param mixed                 $carried True so far, or why something couldn't follow.
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Each carried occurrence's old ID to its new one.
	 *
	 * @return mixed True once the overrides followed their occurrences, false if a rename failed, or the earlier
	 *               failure.
	 */
	public function carry( mixed $carried, int $post_id, array $map ): mixed {
		if ( true !== $carried ) {
			return $carried;
		}

		// Every override is looked up before any is renamed, so an occurrence carried to another's old ID isn't moved
		// twice.
		$moves = array();

		foreach ( $map as $from => $to ) {
			$override = $this->find( $post_id, $from );

			if ( $override ) {
				$moves[ $override->ID ] = strtolower( $to );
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

		( new Permalink( new Event( $post_id ) ) )->carry( $map );

		return true;
	}

	/**
	 * An occurrence's own title, or the one its series had when it ended.
	 *
	 * Hooked to `the_title`. The occurrence's title goes through `get_the_title()`,
	 * so it gets the event's Protected or Private label and the same title
	 * filters as the event's title. An event still behind its password keeps
	 * its own title: an occurrence is shown outside its own page too, such as in the
	 * event feed, where nothing else checks the password first.
	 *
	 * @since TBD
	 *
	 * @param string $title   The title.
	 * @param mixed  $post_id The post ID. Some callers leave it out or pass null.
	 *
	 * @return string The occurrence's title when it has one and the event's password isn't needed, or the title.
	 */
	public function title( string $title, mixed $post_id = 0 ): string {
		$own  = ! $this->titling && is_numeric( $post_id ) && $post_id ? $this->own_title( (int) $post_id ) : '';
		$post = '' !== $own ? get_post( (int) $post_id ) : null;

		if ( ! $post instanceof WP_Post || post_password_required( $post ) ) {
			return $title;
		}

		$post             = clone $post;
		$post->post_title = $own;
		$this->titling    = true;

		try {
			return get_the_title( $post );
		} finally {
			$this->titling = false;
		}
	}

	/**
	 * An occurrence's own title, on the occurrence's page.
	 *
	 * Hooked to `single_post_title`, which the document title reads. An event
	 * still behind its password keeps its own title, as in `title()`.
	 *
	 * @since TBD
	 *
	 * @param string  $title The title.
	 * @param WP_Post $post  The post.
	 *
	 * @return string The occurrence's title when it has one and the event's password isn't needed, or the title.
	 */
	public function single_title( string $title, WP_Post $post ): string {
		$own = $this->own_title( $post );

		return '' !== $own && ! post_password_required( $post ) ? $own : $title;
	}

	/**
	 * An occurrence's own content.
	 *
	 * Hooked to `content_pagination`, which runs as a post is set up, before
	 * `get_the_content()` reads it and before its blocks render, so the
	 * occurrence's own blocks are the ones rendered, its excerpt is made from them,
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
	 * Check the page an occurrence's URL asks for against the occurrence's own content.
	 *
	 * Hooked to `pre_handle_404`. Core counts the event's pages, so an occurrence
	 * with more pages than its event would 404 past the event's last page,
	 * and one with fewer would show a page it doesn't have. A repeating
	 * event's plain URL goes to its next occurrence, so its pages are that occurrence's.
	 * An event still behind its password is left to core, so its occurrences' page
	 * counts aren't revealed.
	 *
	 * @since TBD
	 *
	 * @param bool     $preempt Whether something already handled the request.
	 * @param WP_Query $query   The main query.
	 *
	 * @return bool True once the page is checked against the occurrence's content, or whether it was handled.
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

		$key        = (string) $query->get( Pages::QUERY_VAR );
		$event      = new Event( $post->ID );
		$occurrence = '' !== $key
			? ( new Permalink( $event ) )->find( $key )
			: ( get_post_meta( $post->ID, Rules::META_KEY, false ) ? $event->occurrences()->primary() : null );
		$override   = $occurrence
			? Current::get_instance()->with( $post->ID, $occurrence, fn(): ?WP_Post => $this->current( $post ) )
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
	 * Links to an occurrence's own pages, when only the occurrence's content has page breaks.
	 *
	 * Hooked to `render_block_core/post-content`. The block adds page links
	 * when the post's content has a Page Break block, and it checks the
	 * event's content, not the occurrence's.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content The rendered block.
	 * @param array<string, mixed> $block         The parsed block, whose `tagName` is its wrapper's tag.
	 * @param WP_Block             $instance      The block, whose context has the post it shows.
	 *
	 * @return string The rendered block, with the occurrence's page links when the block didn't add them.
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
	 * An occurrence's own excerpt.
	 *
	 * Hooked to `get_the_excerpt`. Without one, the series' excerpt is used,
	 * or one made from the occurrence's content when the series has none either.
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
	 * An occurrence's own terms, such as its venue.
	 *
	 * Hooked to `get_the_terms`. An occurrence with no terms in a taxonomy has the series' terms in it.
	 * So does one that sets no status of its own.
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

		if ( Event::TAXONOMY_STATUS === $taxonomy && '' === Status::own( $override ) ) {
			return $terms;
		}

		return is_array( $own ) && $own ? $own : $terms;
	}

	/**
	 * An occurrence's own post meta, such as its featured image or online link.
	 *
	 * Hooked to `get_post_metadata`. A key the occurrence doesn't have is read from
	 * the series, and so is every key in `SERIES_META`, since the occurrence itself
	 * gives the occurrences. Reading every key at once returns the series' meta with
	 * the occurrence's on top.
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

		// Read as empty, so the occurrence shows no image instead of the event's.
		if ( Editor::NO_THUMBNAIL === (int) ( $own[ Editor::THUMBNAIL_KEY ][0] ?? 0 ) ) {
			$own[ Editor::THUMBNAIL_KEY ] = array( '' );
		}

		if ( '' === $meta_key ) {
			return array_merge( self::raw_meta( $object_id ), $own );
		}

		return isset( $own[ $meta_key ] ) ? array_map( 'maybe_unserialize', $own[ $meta_key ] ) : $value;
	}

	/**
	 * Whether an occurrence can set its own value for a meta key.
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
