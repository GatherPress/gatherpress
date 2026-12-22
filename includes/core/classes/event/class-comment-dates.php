<?php
/**
 * Keeps each comment on a repeating event with one of its dates.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Comment;
use WP_Comment_Query;
use WP_Query;
use WP_REST_Request;

/**
 * Class Comment_Dates.
 *
 * A repeating event isn't an event itself, but holds what its dates share, so
 * a comment on it belongs to one of its dates, whatever its type: discussion,
 * a fediverse reply or like, a webmention or a pingback. RSVPs have rules of
 * their own, in `Rsvp\Occurrence_Link`, whose table this shares.
 *
 * - A new comment gets its date when it's inserted, from what WordPress
 *   itself passes along, so no comment type or plugin has to opt in.
 * - A comment without a row belongs to the event's first date, as RSVPs do,
 *   so comments made before this need no migration.
 * - While an event shows a date, comment queries, counts and links for it are
 *   that date's.
 *
 * @since TBD
 */
final class Comment_Dates {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Comment types that are about editing the event, which belong to no date.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const EDITORIAL_TYPES = array( 'note', 'reaction' );

	/**
	 * How many looked-up URLs to remember.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_URLS = 10;

	/**
	 * How many comments' dates to read at once.
	 *
	 * @since TBD
	 * @var int
	 */
	const BATCH = 100;

	/**
	 * URLs looked up in this request, latest last.
	 *
	 * @since TBD
	 * @var string[]
	 */
	protected array $urls = array();

	/**
	 * Dates of comments already read, by site and comment ID.
	 *
	 * @since TBD
	 * @var array<int, array<int, string>>
	 */
	protected array $dates = array();

	/**
	 * Event IDs of listed comments whose dates haven't been read, by site and comment ID.
	 *
	 * @since TBD
	 * @var array<int, array<int, int>>
	 */
	protected array $unread = array();

	/**
	 * Whether a comment's link is being built with its date shown.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $linking = false;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the comment hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'url_to_postid', array( $this, 'remember_url' ) );
		add_filter( 'comment_id_fields', array( $this, 'add_form_field' ), 10, 2 );
		add_filter( 'duplicate_comment_id', array( $this, 'check_duplicate' ), 10, 2 );
		// First, so every other callback can read the comment's date.
		add_action( 'wp_insert_comment', array( $this, 'link_new_comment' ), PHP_INT_MIN, 2 );
		// Priority 9: before Occurrence_Link::vary_cache_key() at 10, which reads the date.
		add_action( 'pre_get_comments', array( $this, 'scope_query' ), 9 );
		add_filter( 'the_comments', array( $this, 'remember_dates' ), 10, 2 );
		add_filter( 'get_comments_number', array( $this, 'count' ), 10, 2 );
		add_filter( 'get_comment_link', array( $this, 'comment_link' ), 10, 3 );
		add_filter( 'comment_feed_join', array( $this, 'feed_join' ), 10, 2 );
		add_filter( 'comment_feed_where', array( $this, 'feed_where' ), 10, 2 );
		add_filter( 'rest_comment_collection_params', array( $this, 'add_rest_param' ) );
		add_filter( 'rest_comment_query', array( $this, 'scope_rest_query' ), 10, 2 );
		add_action( 'clean_comment_cache', array( $this, 'forget_date' ) );
		// Priority 11: after Occurrence_Link::carry() at 10 moves the comments.
		add_filter( 'gatherpress_event_dates_carried', array( $this, 'forget_dates' ), 11 );
	}

	/**
	 * The date a comment belongs to.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return string|null The recurrence ID, or null for a comment that isn't on a repeating event.
	 */
	public function date_of( int $comment_id ): ?string {
		$this->read_dates( $comment_id );

		$known = $this->dates[ get_current_blog_id() ][ $comment_id ] ?? null;

		if ( null !== $known ) {
			return $known;
		}

		$link    = Occurrence_Link::get_instance();
		$comment = get_comment( $comment_id );
		$post_id = (int) ( $comment->comment_post_ID ?? 0 );

		return $comment && $link->has_dates( $post_id ) && ! $this->is_editorial( $comment->comment_type )
			? $link->linked_date( $comment_id, $post_id )
			: null;
	}

	/**
	 * The dates of an event that have comments, other than RSVPs, and its first date.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[] The recurrence IDs in date order, or none for an event that doesn't repeat.
	 */
	public function dates_with_comments( int $post_id ): array {
		global $wpdb;

		$link = Occurrence_Link::get_instance();

		if ( ! $link->has_dates( $post_id ) ) {
			return array();
		}

		// The table's index finds this event's rows, so the type is only checked on those, each read by its key.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table.
		$linked = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT l.recurrence_id FROM %i AS l
				INNER JOIN %i AS c ON c.comment_ID = l.comment_id AND c.comment_type NOT IN ( %s, %s, %s )
				WHERE l.series_post_id = %d',
				Occurrence_Link::table(),
				$wpdb->comments,
				Rsvp::COMMENT_TYPE,
				self::EDITORIAL_TYPES[0],
				self::EDITORIAL_TYPES[1],
				$post_id
			)
		);

		$dates = array_values( array_unique( array_filter( array( $link->first_date( $post_id ), ...$linked ) ) ) );

		// In date order, since an ID starts with its day.
		sort( $dates, SORT_STRING );

		return $dates;
	}

	/**
	 * Remember a URL WordPress or a plugin looks up, since the comment made next may be about its date.
	 *
	 * Hooked to `url_to_postid`. A pingback, webmention or fediverse reply
	 * arrives with the URL it's about, and only the post's ID gets as far as
	 * the comment.
	 *
	 * @since TBD
	 *
	 * @param mixed $url The URL.
	 *
	 * @return mixed The URL, unchanged.
	 */
	public function remember_url( mixed $url ): mixed {
		if ( is_string( $url ) ) {
			$this->urls[] = $url;
			$this->urls   = array_slice( $this->urls, - self::MAX_URLS );
		}

		return $url;
	}

	/**
	 * Name the date shown in its comment form.
	 *
	 * Hooked to `comment_id_fields`.
	 *
	 * @since TBD
	 *
	 * @param string $fields  The form's hidden fields.
	 * @param int    $post_id The post ID.
	 *
	 * @return string The fields, with the date on a repeating event.
	 */
	public function add_form_field( string $fields, int $post_id ): string {
		$date = $this->shown( $post_id );

		return null === $date ? $fields : $fields . sprintf(
			'<input type="hidden" name="%s" value="%s" />' . "\n",
			esc_attr( Occurrence_Link::FORM_FIELD ),
			esc_attr( $date )
		);
	}

	/**
	 * Let someone say the same thing on two dates.
	 *
	 * Hooked to `duplicate_comment_id`. Core looks for the same comment
	 * anywhere on the event, and refuses it. A reply has its parent's date, so
	 * core's answer holds for those.
	 *
	 * @since TBD
	 *
	 * @param mixed                $duplicate_id The duplicate's ID, or a falsy value for none.
	 * @param array<string, mixed> $data         The new comment's data, slashed.
	 *
	 * @return mixed The ID of a duplicate on the same date, or 0 for none.
	 */
	public function check_duplicate( mixed $duplicate_id, array $data ): mixed {
		$post_id = (int) ( $data['comment_post_ID'] ?? 0 );

		if (
			! $duplicate_id
			|| ! empty( $data['comment_parent'] )
			|| $this->is_rsvp( (string) ( $data['comment_type'] ?? '' ) )
			|| ! Occurrence_Link::get_instance()->has_dates( $post_id )
		) {
			return $duplicate_id;
		}

		$content = trim( (string) wp_unslash( $data['comment_content'] ?? '' ) );
		$author  = wp_unslash( $data['comment_author'] ?? '' );
		$email   = wp_unslash( $data['comment_author_email'] ?? '' );
		$same    = array_filter(
			(array) get_comments(
				array(
					'post_id'                  => $post_id,
					'parent'                   => 0,
					'status'                   => 'any',
					'type'                     => 'all',
					Occurrence_Link::QUERY_VAR => (string) $this->date_for( $post_id ),
				)
			),
			static fn( mixed $comment ): bool => $comment instanceof WP_Comment
				&& trim( $comment->comment_content ) === $content
				&& ( $comment->comment_author === $author
					|| ( '' !== $email && $comment->comment_author_email === $email ) )
				&& 'trash' !== $comment->comment_approved
		);

		return (int) ( reset( $same )->comment_ID ?? 0 );
	}

	/**
	 * Record which date a new comment belongs to.
	 *
	 * Hooked to `wp_insert_comment`. Imported comments are left to the
	 * event's first date, since the import can't say which they were for.
	 *
	 * @since TBD
	 *
	 * @param int        $comment_id The comment ID.
	 * @param WP_Comment $comment    The comment.
	 *
	 * @return void
	 */
	public function link_new_comment( int $comment_id, WP_Comment $comment ): void {
		$post_id = (int) $comment->comment_post_ID;
		$link    = Occurrence_Link::get_instance();

		if (
			did_action( 'import_start' ) > did_action( 'import_end' )
			|| $this->is_rsvp( $comment->comment_type )
			|| $this->is_editorial( $comment->comment_type )
			|| ! $link->has_dates( $post_id )
		) {
			return;
		}

		// Under the schedule's lock and read fresh, so a change made meanwhile is followed, or moves this link.
		( new Lock( $post_id, 'rules' ) )->run(
			function () use ( $comment_id, $comment, $post_id, $link ): bool {
				wp_cache_delete( $post_id, 'post_meta' );

				$date = $this->date_for( $post_id, (int) $comment->comment_parent );

				return null !== $date && $link->link( $comment_id, $post_id, $date );
			}
		);

		// Used, so a later comment in this request doesn't take this one's date.
		$this->urls = array();
	}

	/**
	 * Narrow a comment query on one event to the date it shows.
	 *
	 * Hooked to `pre_get_comments`, so it covers the comments template and
	 * blocks, comment counts and paging, and any plugin's own list. A query
	 * can name a date in `gatherpress_recurrence_id`, or pass an empty string
	 * for every date's comments. RSVP queries say which date they want, and
	 * notes about editing the event belong to none.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment_Query $query The query.
	 *
	 * @return void
	 */
	public function scope_query( WP_Comment_Query $query ): void {
		$vars  = $query->query_vars;
		$types = array_merge( (array) ( $vars['type'] ?? '' ), (array) ( $vars['type__in'] ?? '' ) );

		if (
			array_key_exists( Occurrence_Link::QUERY_VAR, $vars )
			|| array_intersect( array( Rsvp::COMMENT_TYPE, ...self::EDITORIAL_TYPES ), $types )
		) {
			return;
		}

		$date = $this->shown( (int) ( $vars['post_id'] ?? 0 ) );

		if ( null !== $date ) {
			$query->query_vars[ Occurrence_Link::QUERY_VAR ] = $date;
		}
	}

	/**
	 * Remember which comments a query found, so linking to each needs no query of its own.
	 *
	 * Hooked to `the_comments`. A query narrowed to a date says which date
	 * they're for. Any other list's dates are read together, once one is
	 * asked for, so a list that shows no dates or links costs nothing.
	 *
	 * @since TBD
	 *
	 * @param mixed            $comments The comments.
	 * @param WP_Comment_Query $query    The query.
	 *
	 * @return mixed The comments, unchanged.
	 */
	public function remember_dates( mixed $comments, WP_Comment_Query $query ): mixed {
		$date    = $query->query_vars[ Occurrence_Link::QUERY_VAR ] ?? '';
		$post_id = (int) ( $query->query_vars['post_id'] ?? 0 );

		$known = is_string( $date ) && '' !== $date && Occurrence_Link::get_instance()->has_dates( $post_id );
		$site  = get_current_blog_id();

		foreach ( (array) $comments as $comment ) {
			if ( ! $comment instanceof WP_Comment ) {
				continue;
			}

			$comment_id = (int) $comment->comment_ID;

			if ( $known ) {
				$this->dates[ $site ][ $comment_id ] = $date;
			} elseif ( ! $this->is_rsvp( $comment->comment_type ) && ! $this->is_editorial( $comment->comment_type ) ) {
				$this->unread[ $site ][ $comment_id ] = (int) $comment->comment_post_ID;
			}
		}

		return $comments;
	}

	/**
	 * Forget a comment's date, which may have changed.
	 *
	 * Hooked to `clean_comment_cache`, which linking a comment to a date runs.
	 *
	 * @since TBD
	 *
	 * @param int|string $comment_id The comment ID.
	 *
	 * @return void
	 */
	public function forget_date( int|string $comment_id ): void {
		$site = get_current_blog_id();

		unset( $this->dates[ $site ][ (int) $comment_id ], $this->unread[ $site ][ (int) $comment_id ] );
	}

	/**
	 * Forget the dates read so far, after a schedule change moved them.
	 *
	 * Hooked to `gatherpress_event_dates_carried`.
	 *
	 * @since TBD
	 *
	 * @param mixed $carried Whether everything followed its date.
	 *
	 * @return mixed The value, unchanged.
	 */
	public function forget_dates( mixed $carried ): mixed {
		$this->dates = array();

		return $carried;
	}

	/**
	 * How many comments the date an event shows has.
	 *
	 * Hooked to `get_comments_number`. An event with RSVPs is counted by
	 * `Rsvp\Setup::adjust_comments_number()`, whose query is narrowed here too.
	 *
	 * @since TBD
	 *
	 * @param int|string $number  The post's number of comments.
	 * @param int        $post_id The post ID.
	 *
	 * @return int|string The number, the date's own on a repeating event.
	 */
	public function count( int|string $number, int $post_id ): int|string {
		if (
			post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			|| null === $this->shown( $post_id )
		) {
			return $number;
		}

		return get_comment_count( $post_id )['approved'];
	}

	/**
	 * Link a comment on its date's page.
	 *
	 * Hooked to `get_comment_link`. Built again with the date shown, since
	 * both the event's link and the comment's page number are the date's.
	 *
	 * @since TBD
	 *
	 * @param string               $url     The comment's link.
	 * @param WP_Comment           $comment The comment.
	 * @param array<string, mixed> $args    The link's args.
	 *
	 * @return string The link, on its date's page for a repeating event.
	 */
	public function comment_link( string $url, WP_Comment $comment, array $args ): string {
		$post_id = (int) $comment->comment_post_ID;
		$date    = $this->linking || $this->is_rsvp( $comment->comment_type )
			? null
			: $this->date_of( (int) $comment->comment_ID );

		if ( null === $date || $this->shown( $post_id ) === $date ) {
			return $url;
		}

		$this->linking = true;

		try {
			return (string) Occurrence_Link::get_instance()->with_date(
				$post_id,
				$date,
				static fn(): string => get_comment_link( $comment, $args )
			);
		} finally {
			$this->linking = false;
		}
	}

	/**
	 * Join the comments of a date's feed to their dates.
	 *
	 * Hooked to `comment_feed_join`. Core builds this feed's query itself,
	 * rather than with `WP_Comment_Query`.
	 *
	 * @since TBD
	 *
	 * @param string   $join  The join.
	 * @param WP_Query $query The page's query.
	 *
	 * @return string The join.
	 */
	public function feed_join( string $join, WP_Query $query ): string {
		return $join . $this->feed_scope( $query )['join'];
	}

	/**
	 * Narrow a date's comments feed to that date.
	 *
	 * Hooked to `comment_feed_where`.
	 *
	 * @since TBD
	 *
	 * @param string   $where The condition.
	 * @param WP_Query $query The page's query.
	 *
	 * @return string The condition.
	 */
	public function feed_where( string $where, WP_Query $query ): string {
		return $where . $this->feed_scope( $query )['where'];
	}

	/**
	 * Let a REST request for an event's comments name a date.
	 *
	 * Hooked to `rest_comment_collection_params`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $params The params.
	 *
	 * @return array<string, mixed> The params, with the date.
	 */
	public function add_rest_param( array $params ): array {
		$params[ Occurrence_Link::QUERY_VAR ] = array(
			'description' => __(
				'Limit the comments of one repeating event, given in post, to one of its dates.',
				'gatherpress'
			),
			'type'        => 'string',
			'pattern'     => '^' . Date_Pages::KEY_PATTERN . '$',
		);

		return $params;
	}

	/**
	 * Narrow a REST request for one event's comments to the date it names.
	 *
	 * Hooked to `rest_comment_query`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args    The query args.
	 * @param WP_REST_Request      $request The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> The args.
	 */
	public function scope_rest_query( array $args, WP_REST_Request $request ): array {
		$date  = $request[ Occurrence_Link::QUERY_VAR ];
		$posts = (array) $request['post'];

		if ( ! is_string( $date ) || 1 !== count( $posts ) ) {
			return $args;
		}

		$post_id                            = (int) reset( $posts );
		$args['post_id']                    = $post_id;
		$args[ Occurrence_Link::QUERY_VAR ] = Occurrence_Link::get_instance()->current_id( $post_id, $date );

		return $args;
	}

	/**
	 * Read the dates of a listed comment and those listed around it.
	 *
	 * By fixed blocks of the list, so it takes the same queries read in either order.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return void
	 */
	protected function read_dates( int $comment_id ): void {
		$site   = get_current_blog_id();
		$unread = $this->unread[ $site ] ?? array();

		if ( ! isset( $unread[ $comment_id ] ) ) {
			return;
		}

		$position = (int) array_search( $comment_id, array_keys( $unread ), true );
		$batch    = array_slice( $unread, $position - $position % self::BATCH, self::BATCH, true );

		$this->unread[ $site ] = array_diff_key( $unread, $batch );

		// Whether each event repeats is in its meta.
		_prime_post_caches( array_values( array_unique( $batch ) ), false );

		$link  = Occurrence_Link::get_instance();
		$batch = array_filter( $batch, array( $link, 'has_dates' ) );

		if ( ! $batch ) {
			return;
		}

		$linked = $link->linked_dates( array_keys( $batch ) );

		foreach ( $batch as $id => $post_id ) {
			$this->dates[ $site ][ $id ] = $linked[ $id ] ?? $link->first_date( $post_id );
		}
	}

	/**
	 * The date a new comment on a repeating event is for.
	 *
	 * A reply's is its parent's, so a conversation stays together. Otherwise
	 * the first of these that the event has: the date its form names, the one
	 * being shown, or the one in the URL it's about. Without any, it's the
	 * date the event's plain URL goes to.
	 *
	 * @since TBD
	 *
	 * @param int $post_id   The event post ID.
	 * @param int $parent_id The comment it replies to, if any.
	 *
	 * @return string|null The recurrence ID, or null for an event without dates.
	 */
	protected function date_for( int $post_id, int $parent_id = 0 ): ?string {
		$parent = $parent_id ? get_comment( $parent_id ) : null;

		if ( $parent && (int) $parent->comment_post_ID === $post_id ) {
			return $this->date_of( $parent_id );
		}

		$link  = Occurrence_Link::get_instance();
		$dates = array(
			$this->posted_date( $post_id ),
			(string) $this->shown( $post_id ),
			$this->looked_up_date( $post_id ),
		);

		foreach ( array_filter( $dates ) as $date ) {
			$date = $link->current_id( $post_id, $date );

			if ( $link->has_date( $post_id, $date ) ) {
				return $date;
			}
		}

		return ( new Event( $post_id ) )->occurrences()->primary()?->recurrence_id;
	}

	/**
	 * The date an event's comment form was posted with.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The recurrence ID, or an empty string.
	 */
	protected function posted_date( int $post_id ): string {
		return (int) Utility::get_http_input( INPUT_POST, 'comment_post_ID' ) === $post_id
			? Utility::get_http_input( INPUT_POST, Occurrence_Link::FORM_FIELD )
			: '';
	}

	/**
	 * The date in the last URL looked up for an event.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The recurrence ID, or an empty string when that URL names none.
	 */
	protected function looked_up_date( int $post_id ): string {
		$urls = array_reverse( $this->urls );

		foreach ( $urls as $url ) {
			if ( url_to_postid( $url ) === $post_id ) {
				$args = array();

				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );

				$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
				$match = array();

				preg_match( '#/(' . Date_Pages::KEY_PATTERN . ')(?:/|$)#', $path, $match );

				$key = $args[ Date_Pages::QUERY_VAR ] ?? $match[1] ?? '';

				return is_string( $key ) ? $key : '';
			}
		}

		return '';
	}

	/**
	 * The date an event shows, for an event that repeats.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string|null The recurrence ID, or null when it shows none.
	 */
	protected function shown( int $post_id ): ?string {
		$shown = $post_id ? Current_Occurrence::get_instance()->get( $post_id ) : null;

		return $shown && Occurrence_Link::get_instance()->has_dates( $post_id ) ? $shown['recurrence_id'] : null;
	}

	/**
	 * SQL narrowing a comments feed to the date its URL names.
	 *
	 * The feed's comments are read before the page has its date, so it comes
	 * from the query.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The page's query.
	 *
	 * @return array{join: string, where: string} The SQL, empty for any other feed.
	 */
	protected function feed_scope( WP_Query $query ): array {
		$link    = Occurrence_Link::get_instance();
		$date    = (string) $query->get( Date_Pages::QUERY_VAR );
		$post_id = $query->is_singular() ? (int) ( $query->posts[0]->ID ?? 0 ) : 0;

		return '' !== $date && $link->has_dates( $post_id )
			? $link->scope_sql( $post_id, $link->current_id( $post_id, $date ) )
			: array(
				'join'  => '',
				'where' => '',
			);
	}

	/**
	 * Whether a comment type is about editing the event.
	 *
	 * @since TBD
	 *
	 * @param string $type The comment type.
	 *
	 * @return bool True for a type that belongs to no date.
	 */
	protected function is_editorial( string $type ): bool {
		return in_array( $type, self::EDITORIAL_TYPES, true );
	}

	/**
	 * Whether a comment type is an RSVP, whose date is kept by `Rsvp\Occurrence_Link`.
	 *
	 * @since TBD
	 *
	 * @param string $type The comment type.
	 *
	 * @return bool True for an RSVP.
	 */
	protected function is_rsvp( string $type ): bool {
		return Rsvp::COMMENT_TYPE === $type;
	}
}
