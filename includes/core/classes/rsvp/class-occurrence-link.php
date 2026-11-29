<?php
/**
 * Links RSVPs to the date of a repeating event they're for.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Aliases;
use GatherPress\Core\Event\Date_Pages;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrences;
use GatherPress\Core\Event\Rules;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Comment;
use WP_Comment_Query;

/**
 * Class Occurrence_Link.
 *
 * An RSVP stays a comment on the event. For an event that repeats, a row in
 * `{prefix}gatherpress_occurrence_comments` says which date it's for, keyed
 * by the comment and the date's recurrence ID, so someone can attend one
 * date and not another.
 *
 * - Only events whose post type supports both RSVPs and event dates, and
 *   that have repeat rules, get rows. Other events work as before.
 * - An RSVP without a row belongs to the event's first date, so RSVPs made
 *   before an event started repeating need no migration.
 * - The table has the same name and schema as the one the Recurring Events
 *   plugin on events.wordpress.org already uses, so its rows carry over.
 *
 * @since TBD
 */
final class Occurrence_Link {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Table name format, filled with the site's table prefix.
	 *
	 * @since TBD
	 * @var string
	 */
	const TABLE_FORMAT = '%sgatherpress_occurrence_comments';

	/**
	 * Option holding the schema version the current site's table was created with.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMA_OPTION = 'gatherpress_occurrence_comments_schema';

	/**
	 * The table's schema version.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Comment query var narrowing RSVPs to one date.
	 *
	 * @since TBD
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_recurrence_id';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the install, query and cleanup hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'maybe_install' ) );
		add_filter( 'comments_clauses', array( $this, 'scope_clauses' ), 10, 2 );
		add_action( 'pre_get_comments', array( $this, 'vary_cache_key' ) );
		add_action( 'deleted_comment', array( $this, 'unlink' ) );
		add_action( 'gatherpress_event_dates_carried', array( $this, 'carry' ), 10, 3 );
	}

	/**
	 * The current site's table.
	 *
	 * @since TBD
	 *
	 * @return string The table name.
	 */
	public static function table(): string {
		global $wpdb;

		return sprintf( self::TABLE_FORMAT, $wpdb->prefix );
	}

	/**
	 * Whether the current site's table exists with the current schema.
	 *
	 * @since TBD
	 *
	 * @return bool True once created.
	 */
	public function is_ready(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION );
	}

	/**
	 * Create the current site's table if it hasn't been created yet.
	 *
	 * Runs on every request, so a site has the table before its first RSVP
	 * to a repeating event, without waiting for activation or an admin visit.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( ! $this->is_ready() ) {
			$this->create_table();
		}
	}

	/**
	 * Create or update the current site's table.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function create_table(): void {
		global $wpdb;

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
					comment_id bigint(20) unsigned NOT NULL,
					series_post_id bigint(20) unsigned NOT NULL,
					recurrence_id varchar(16) NOT NULL,
					PRIMARY KEY  (comment_id),
					KEY occurrence_comments (series_post_id,recurrence_id,comment_id)
				) {$charset_collate};";

		// Loading WordPress core file for dbDelta function, not importing a class.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // NOSONAR.

		dbDelta( $sql );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking the table now exists.
		if ( self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
		}
	}

	/**
	 * Whether an event's RSVPs are kept per date.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True for a repeating event whose post type supports RSVPs and event dates.
	 */
	public function applies_to( int $post_id ): bool {
		$post_type = (string) get_post_type( $post_id );

		return $this->is_ready()
			&& post_type_supports( $post_type, Rsvp::SUPPORT )
			&& post_type_supports( $post_type, Event::SUPPORT )
			&& (bool) get_post_meta( $post_id, Rules::META_KEY, false );
	}

	/**
	 * The date an event's RSVPs are read and written for.
	 *
	 * The date asked for, if the event has it. Otherwise the date being
	 * shown: a date page's or a list row's, or the event's first date. A
	 * date asked for that two moments share is returned as asked, and
	 * `Storage` then refuses it.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The date asked for, if any.
	 *
	 * @return string|null The recurrence ID, or null for an event whose RSVPs aren't kept per date.
	 */
	public function resolve( int $post_id, ?string $recurrence_id = null ): ?string {
		if ( ! $this->applies_to( $post_id ) ) {
			return null;
		}

		$recurrence_id = null === $recurrence_id ? null : $this->current_id( $post_id, $recurrence_id );

		// A date two moments share is kept, so storage refuses it rather than another date standing in.
		if (
			null !== $recurrence_id
			&& ( $this->has_date( $post_id, $recurrence_id ) || $this->is_ambiguous( $post_id, $recurrence_id ) )
		) {
			return $recurrence_id;
		}

		$shown = Current_Occurrence::get_instance()->get( $post_id );

		return $shown['recurrence_id'] ?? $this->first_date( $post_id );
	}

	/**
	 * The interactivity context an RSVP block gives its event: its post ID, and the date for a repeating event.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, int|string> The context.
	 */
	public function context( int $post_id ): array {
		$date = $this->resolve( $post_id );

		return null === $date ? array( 'postId' => $post_id ) : array(
			'postId'       => $post_id,
			'recurrenceId' => $date,
		);
	}

	/**
	 * Make a date the one the event shows for the rest of the request.
	 *
	 * Used where a request names the date, such as an RSVP request or form,
	 * so the event's dates, whether it has passed, and every RSVP read in the
	 * request are that date's.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return bool True if the event has the date.
	 */
	public function show( int $post_id, string $recurrence_id ): bool {
		$recurrence_id = $this->current_id( $post_id, $recurrence_id );
		$occurrence    = $this->is_ambiguous( $post_id, $recurrence_id )
			? null
			: ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		if ( null !== $occurrence ) {
			Current_Occurrence::get_instance()->set( $post_id, Date_Pages::fields( $occurrence ) );
		}

		return null !== $occurrence;
	}

	/**
	 * Run a callback with a date as the one its event shows, then put back what was shown before.
	 *
	 * For work outside a page request that reads the event's date or link,
	 * such as composing a queued email about one date.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The date, or null to run the callback as is.
	 * @param callable    $callback      The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	public function with_date( int $post_id, ?string $recurrence_id, callable $callback ): mixed {
		$occurrence = null === $recurrence_id ? null : ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		if ( null === $occurrence ) {
			return $callback();
		}

		$current  = Current_Occurrence::get_instance();
		$previous = $current->replace( $post_id, Date_Pages::fields( $occurrence ) );

		try {
			return $callback();
		} finally {
			$current->replace( $post_id, $previous );
		}
	}

	/**
	 * Whether an event has a date.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return bool True if the event produces it.
	 */
	public function has_date( int $post_id, string $recurrence_id ): bool {
		return 1 === preg_match( '/^\d{8}(T\d{6})?$/', $recurrence_id )
			&& null !== ( new Event( $post_id ) )->occurrences()->find( $recurrence_id )
			&& ! $this->is_ambiguous( $post_id, $recurrence_id );
	}

	/**
	 * A date ID as the event has it now: the ID a schedule change carried it to, or itself.
	 *
	 * A page or form left open across a change still names the occurrence's old ID.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date ID.
	 *
	 * @return string The current ID.
	 */
	public function current_id( int $post_id, string $recurrence_id ): string {
		if ( $this->has_date( $post_id, $recurrence_id ) ) {
			return $recurrence_id;
		}

		return Date_Aliases::get_instance()->follow( $post_id, $recurrence_id ) ?? $recurrence_id;
	}

	/**
	 * Move RSVPs with the dates a schedule change carried over.
	 *
	 * Hooked to `gatherpress_event_dates_carried`. An RSVP belongs to its
	 * occurrence, whatever its date and time become. RSVPs without a row are
	 * the first date's, so when the first date changes they're bound to the
	 * old one first, and move with it.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id  The event post ID.
	 * @param array<string, string> $map      Each carried date's old ID to its new one.
	 * @param string|null           $previous The first date's ID before the change.
	 *
	 * @return void
	 */
	public function carry( int $post_id, array $map, ?string $previous ): void {
		if ( ! $this->is_ready() || ! $this->applies_to( $post_id ) ) {
			return;
		}

		if ( null !== $previous && $previous !== $this->first_date( $post_id ) ) {
			$this->pin_unlinked( $post_id, $previous );
		}

		if ( $map ) {
			$this->relink( $post_id, $map );
		}

		Cache::delete( $post_id );
		wp_cache_set_last_changed( 'comment' );
	}

	/**
	 * Give an event's RSVPs without a row a row for a date.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date.
	 *
	 * @return void
	 */
	protected function pin_unlinked( int $post_id, string $recurrence_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (comment_id, series_post_id, recurrence_id)
				SELECT c.comment_ID, %d, %s FROM %i AS c
				LEFT JOIN %i AS l ON l.comment_id = c.comment_ID
				WHERE c.comment_post_ID = %d AND c.comment_type = %s AND l.comment_id IS NULL',
				self::table(),
				$post_id,
				$recurrence_id,
				$wpdb->comments,
				self::table(),
				$post_id,
				Rsvp::COMMENT_TYPE
			)
		);
	}

	/**
	 * Move an event's RSVP rows from old date IDs to new ones, all at once.
	 *
	 * One statement, so a date that is both moved from and moved to, as when
	 * every date shifts along, moves each row once.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Old IDs to new ones.
	 *
	 * @return void
	 */
	protected function relink( int $post_id, array $map ): void {
		global $wpdb;

		$cases = implode( ' ', array_fill( 0, count( $map ), 'WHEN %s THEN %s' ) );
		$ids   = implode( ', ', array_fill( 0, count( $map ), '%s' ) );
		$pairs = array();

		foreach ( $map as $old => $new ) {
			array_push( $pairs, (string) $old, $new );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to the map's size.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET recurrence_id = CASE recurrence_id {$cases} ELSE recurrence_id END
				WHERE series_post_id = %d AND recurrence_id IN ({$ids})",
				self::table(),
				...$pairs,
				...array( $post_id ),
				...array_map( 'strval', array_keys( $map ) )
			)
		);
		// phpcs:enable
	}

	/**
	 * Whether a date ID names more than one moment, so RSVPs to it can't be told apart.
	 *
	 * Rules in different timezones in effect together can give two dates one
	 * ID. Saving refuses such rules, but imported meta can still hold them.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date's ID.
	 *
	 * @return bool True if two of the event's rules have a date with that ID at different times.
	 */
	protected function is_ambiguous( int $post_id, string $recurrence_id ): bool {
		$starts = array();

		foreach ( ( new Event( $post_id ) )->rules()->all() as $rule ) {
			$found = $rule->find( $recurrence_id, $post_id, Event_Status::STATUS_SCHEDULED );

			if ( $found ) {
				$starts[ $found->start->getTimestamp() ] = true;
			}
		}

		return 1 < count( $starts );
	}

	/**
	 * The recurrence ID of an event's first date, which RSVPs without a row belong to.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The recurrence ID, or an empty string for an event without a saved date.
	 */
	public function first_date( int $post_id ): string {
		$event = new Event( $post_id );
		$saved = $event->get_saved_datetime();

		if ( empty( $saved['datetime_start'] ) ) {
			return '';
		}

		$timezone = new DateTimeZone( Utility::normalize_timezone_string( $event->get_timezone() ) );

		return Occurrences::recurrence_id(
			new DateTimeImmutable( $saved['datetime_start'], $timezone ),
			$event->is_all_day()
		);
	}

	/**
	 * The date an RSVP is for.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return string|null The recurrence ID, or null for an RSVP whose event isn't kept per date.
	 */
	public function date_of( int $comment_id ): ?string {
		global $wpdb;

		$comment = get_comment( $comment_id );
		$post_id = $comment instanceof WP_Comment ? (int) $comment->comment_post_ID : 0;

		if ( ! $this->applies_to( $post_id ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row by primary key.
		$linked = $wpdb->get_var(
			$wpdb->prepare( 'SELECT recurrence_id FROM %i WHERE comment_id = %d', self::table(), $comment_id )
		);

		return is_string( $linked ) ? $linked : $this->first_date( $post_id );
	}

	/**
	 * The dates of an event that have RSVPs: its first date, and every date an RSVP is linked to.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[] The recurrence IDs, or none for an event whose RSVPs aren't kept per date.
	 */
	public function dates_with_rsvps( int $post_id ): array {
		global $wpdb;

		if ( ! $this->applies_to( $post_id ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table.
		$linked = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT recurrence_id FROM %i WHERE series_post_id = %d',
				self::table(),
				$post_id
			)
		);

		return array_values( array_unique( array_filter( array( $this->first_date( $post_id ), ...$linked ) ) ) );
	}

	/**
	 * A date of an event, as people read it.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return string The date and time in the site's formats, or the ID for a date the event no longer has.
	 */
	public function date_label( int $post_id, string $recurrence_id ): string {
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		if ( null === $occurrence ) {
			return $recurrence_id;
		}

		$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		return (string) wp_date( $format, $occurrence->start->getTimestamp(), $occurrence->start->getTimezone() );
	}

	/**
	 * The dates of an event that have RSVPs, as options to choose from.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, array{value: string, label: string}> The options, or none for an event not kept per date.
	 */
	public function date_options( int $post_id ): array {
		return array_map(
			fn( string $date ): array => array(
				'value' => $date,
				'label' => $this->date_label( $post_id, $date ),
			),
			$this->dates_with_rsvps( $post_id )
		);
	}

	/**
	 * Record which date an RSVP is for.
	 *
	 * Clears the comment caches, so a query made between the comment's insert
	 * and this row, such as by a `wp_insert_comment` callback, isn't reused.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id    The RSVP's comment ID.
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return bool True if recorded.
	 */
	public function link( int $comment_id, int $post_id, string $recurrence_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		$linked = $wpdb->query(
			$wpdb->prepare(
				'REPLACE INTO %i (comment_id, series_post_id, recurrence_id) VALUES (%d, %d, %s)',
				self::table(),
				$comment_id,
				$post_id,
				$recurrence_id
			)
		);

		clean_comment_cache( $comment_id );

		return false !== $linked;
	}

	/**
	 * Link a new RSVP to the date its event shows.
	 *
	 * For RSVPs created outside `Storage`, such as by the RSVP form. Call it
	 * before the RSVP's status term is written.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return bool False if the date couldn't be linked, true otherwise, including for an event not kept per date.
	 */
	public function link_to_shown_date( int $comment_id ): bool {
		$post_id = (int) get_comment( $comment_id )?->comment_post_ID;
		$date    = $this->resolve( $post_id );

		// A date two moments share can't hold the RSVP apart from the other's.
		return null === $date || ( $this->has_date( $post_id, $date ) && $this->link( $comment_id, $post_id, $date ) );
	}

	/**
	 * Prepare a request posting the RSVP form through the comments system.
	 *
	 * Shows the posted date, so the RSVP is checked and saved for it, and
	 * stops core's duplicate check, which can't tell dates apart, from
	 * refusing someone's RSVP to a second date. The form's own duplicate
	 * check runs per date instead.
	 *
	 * Hooked to `pre_comment_on_post`, which runs once every post type is registered.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post the comment is for.
	 *
	 * @return void
	 */
	public function prepare_form_submission( int $post_id ): void {
		$date = Utility::get_http_input( INPUT_POST, 'recurrence_id' );

		if ( ! $this->applies_to( $post_id ) ) {
			return;
		}

		// A date the event doesn't have, such as from a form left open across a schedule change.
		if ( '' !== $date && ! $this->show( $post_id, $date ) ) {
			wp_die(
				esc_html__( 'That date is no longer on the schedule. Reload to choose another.', 'gatherpress' ),
				esc_html__( 'Date not available', 'gatherpress' ),
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}

		add_filter( 'duplicate_comment_id', '__return_zero' );
	}

	/**
	 * Remove a deleted comment's row.
	 *
	 * Hooked to `deleted_comment`.
	 *
	 * @since TBD
	 *
	 * @param int|string $comment_id The comment ID.
	 *
	 * @return void
	 */
	public function unlink( int|string $comment_id ): void {
		global $wpdb;

		if ( ! $this->is_ready() ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE comment_id = %d', self::table(), (int) $comment_id ) );
	}

	/**
	 * Narrow an RSVP query on one event to one date.
	 *
	 * Hooked to `comments_clauses`. Applies when the query sets `post_id` and
	 * `gatherpress_recurrence_id`. The first date also takes RSVPs without a row.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $clauses The query's clauses.
	 * @param WP_Comment_Query      $query   The query.
	 *
	 * @return array<string, string> The clauses, narrowed to the date.
	 */
	public function scope_clauses( array $clauses, WP_Comment_Query $query ): array {
		$recurrence_id = $query->query_vars[ self::QUERY_VAR ] ?? '';
		$post_id       = (int) ( $query->query_vars['post_id'] ?? 0 );

		if ( ! is_string( $recurrence_id ) || '' === $recurrence_id || ! $post_id || ! $this->is_ready() ) {
			return $clauses;
		}

		$scope             = $this->scope_sql( $post_id, $recurrence_id );
		$clauses['join']  .= $scope['join'];
		$clauses['where'] .= $scope['where'];

		return $clauses;
	}

	/**
	 * SQL narrowing a query on the comments table to one date's RSVPs.
	 *
	 * The first date also takes RSVPs without a row.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return array{join: string, where: string} A join to add, and a condition starting with ` AND`.
	 */
	public function scope_sql( int $post_id, string $recurrence_id ): array {
		global $wpdb;

		$on = $wpdb->prepare(
			' %i.comment_id = %i.comment_ID AND %i.series_post_id = %d',
			'gatherpress_oc',
			$wpdb->comments,
			'gatherpress_oc',
			$post_id
		);

		$on_date  = $wpdb->prepare( '%i.recurrence_id = %s', 'gatherpress_oc', $recurrence_id );
		$unlinked = $wpdb->prepare( '%i.comment_id IS NULL', 'gatherpress_oc' );

		return array(
			'join'  => $wpdb->prepare( ' LEFT JOIN %i AS %i ON', self::table(), 'gatherpress_oc' ) . $on,
			'where' => $this->first_date( $post_id ) === $recurrence_id
				? " AND ( {$on_date} OR {$unlinked} )"
				: " AND {$on_date}",
		);
	}

	/**
	 * Give each date's RSVP query its own cache key.
	 *
	 * Hooked to `pre_get_comments`. Core builds the key from its own query
	 * vars only, so without this two dates of one event share a cached result.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment_Query $query The query.
	 *
	 * @return void
	 */
	public function vary_cache_key( WP_Comment_Query $query ): void {
		$recurrence_id = $query->query_vars[ self::QUERY_VAR ] ?? '';

		if ( is_string( $recurrence_id ) && '' !== $recurrence_id ) {
			// The first date takes unlinked RSVPs, so a schedule change that moves it changes the key too.
			$first = $this->first_date( (int) ( $query->query_vars['post_id'] ?? 0 ) );

			$query->query_vars['cache_domain'] = ( $query->query_vars['cache_domain'] ?? 'core' )
				. ':gatherpress_date_' . $recurrence_id . ':' . $first;
		}
	}
}
