<?php
/**
 * Links RSVPs, and other comments, to the occurrence of a repeating event they're for.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Aliases as Occurrence_Aliases;
use GatherPress\Core\Event\Occurrence\Comments as Occurrence_Comments;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Comment;
use WP_Comment_Query;
use WP_Error;

/**
 * Class Occurrence_Link.
 *
 * An RSVP stays a comment on the event. For an event that repeats, a row in
 * `{prefix}gatherpress_occurrence_comments` says which occurrence it's for, keyed
 * by the comment and the occurrence's recurrence ID, so someone can attend one
 * occurrence and not another.
 *
 * - Only events whose post type supports both RSVPs and event dates, and
 *   that have repeat rules, get rows. Other events work as before.
 * - An RSVP without a row belongs to the event's first occurrence, so RSVPs made
 *   before an event started repeating need no migration.
 * - The table has the same name and schema as the one the Recurring Events
 *   plugin on events.wordpress.org already uses, so its rows carry over.
 * - Every other comment on a repeating event has a row here too, which
 *   `Event\Occurrence\Comments` writes and reads.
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
	 * Transient set when creating the table fails, so it isn't tried again on every request.
	 *
	 * @since TBD
	 * @var string
	 */
	const INSTALL_FAILED_TRANSIENT = 'gatherpress_occurrence_comments_install_failed';

	/**
	 * Comment query var narrowing RSVPs to one occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_recurrence_id';

	/**
	 * Form field naming the occurrence of a repeating event an RSVP form is for.
	 *
	 * Prefixed, so it can't share a name with a custom field of the form.
	 *
	 * @since TBD
	 * @var string
	 */
	const FORM_FIELD = 'gatherpress_recurrence_id';

	/**
	 * Comment meta a comment's occurrence travels under in a WordPress export.
	 *
	 * Only in the file, unless an import can't save the link. The comment then
	 * keeps it as meta, so its occurrence isn't lost and the next export has it.
	 *
	 * @since TBD
	 * @var string
	 */
	const EXPORT_META = '_gatherpress_recurrence_id';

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
		add_filter( 'gatherpress_event_occurrences_carried', array( $this, 'carry' ), 10, 4 );
		add_filter( 'gatherpress_event_rules_refusal', array( $this, 'refuse_merging_occurrences' ), 10, 3 );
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
	 * A failed attempt waits an hour, so a database that refuses doesn't
	 * load the upgrade code on every request.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( $this->is_ready() || get_transient( self::INSTALL_FAILED_TRANSIENT ) ) {
			return;
		}

		$this->create_table();

		if ( ! $this->is_ready() ) {
			set_transient( self::INSTALL_FAILED_TRANSIENT, 1, HOUR_IN_SECONDS );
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

			// RSVPs counted without this table have no occurrence.
			Counts::get_instance()->invalidate();
		}
	}

	/**
	 * Whether an event's RSVPs are kept per occurrence.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True for a repeating event whose post type supports RSVPs and event dates.
	 */
	public function applies_to( int $post_id ): bool {
		return $this->is_ready()
			&& post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			&& $this->repeats( $post_id );
	}

	/**
	 * Whether an event's comments can be linked to its occurrences.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True for a repeating event, whether or not its post type supports RSVPs.
	 */
	public function has_occurrences( int $post_id ): bool {
		return $this->is_ready() && $this->repeats( $post_id );
	}

	/**
	 * The occurrence an event's RSVPs are read and written for.
	 *
	 * The occurrence asked for, as the event has it now. Otherwise the occurrence being
	 * shown: an occurrence page's or a list row's, or the event's first occurrence. A
	 * occurrence asked for that the event doesn't have, or that two moments share,
	 * is returned as asked, and `Storage` then refuses it rather than another
	 * occurrence standing in. So does every occurrence while the table isn't there.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The occurrence asked for, if any.
	 *
	 * @return string|null The recurrence ID, or null without RSVPs, or without an occurrence asked for on an event
	 *                     whose RSVPs aren't kept per occurrence.
	 */
	public function resolve( int $post_id, ?string $recurrence_id = null ): ?string {
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
			return null;
		}

		// Kept as asked even once the event stops repeating, so storage refuses it rather than the event's one
		// occurrence.
		if ( null !== $recurrence_id ) {
			return $this->current_id( $post_id, $recurrence_id );
		}

		if ( ! $this->repeats( $post_id ) ) {
			return null;
		}

		$shown = Current_Occurrence::get_instance()->get( $post_id );

		return $shown['recurrence_id'] ?? $this->first_occurrence( $post_id );
	}

	/**
	 * The interactivity context an RSVP block gives its event: its post ID, and the occurrence for a repeating event.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, int|string> The context.
	 */
	public function context( int $post_id ): array {
		$recurrence_id = $this->resolve( $post_id );

		return null === $recurrence_id ? array( 'postId' => $post_id ) : array(
			'postId'       => $post_id,
			'recurrenceId' => $recurrence_id,
		);
	}

	/**
	 * Make an occurrence the one the event shows for the rest of the request.
	 *
	 * Used where a request names the occurrence, such as an RSVP request or form,
	 * so the event's occurrences, whether it has passed, and every RSVP read in the
	 * request are that occurrence's.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return bool True if the event has the occurrence.
	 */
	public function show( int $post_id, string $recurrence_id ): bool {
		$recurrence_id = $this->current_id( $post_id, $recurrence_id );
		$occurrence    = $this->is_ambiguous( $post_id, $recurrence_id )
			? null
			: ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		if ( null !== $occurrence ) {
			Current_Occurrence::get_instance()->set( $post_id, Current_Occurrence::from_occurrence( $occurrence ) );
		}

		return null !== $occurrence;
	}

	/**
	 * Run a callback with an occurrence as the one its event shows, then put back what was shown before.
	 *
	 * For work outside a page request that reads the event's date or link,
	 * such as composing a queued email about one occurrence. An occurrence a schedule
	 * change moved since it was queued is followed to where it went.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The occurrence, or null to run the callback as is.
	 * @param callable    $callback      The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	public function with_occurrence( int $post_id, ?string $recurrence_id, callable $callback ): mixed {
		$current_id = null === $recurrence_id ? null : $this->current_id( $post_id, $recurrence_id );
		$occurrence = null === $current_id ? null : $this->occurrence_for( $post_id, $current_id );

		return Current_Occurrence::get_instance()->with( $post_id, $occurrence, $callback );
	}

	/**
	 * The occurrence an occurrence names, including one the event no longer has.
	 *
	 * An occurrence a shortened series dropped still has RSVPs, and what describes
	 * them, such as an email, shows that occurrence rather than another. It is
	 * read from its ID, which holds its local start, and lasts as long as
	 * the event's occurrences do.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return Occurrence|null The occurrence, or null for an ID that isn't an occurrence.
	 */
	public function occurrence_for( int $post_id, string $recurrence_id ): ?Occurrence {
		$event      = new Event( $post_id );
		$occurrence = $event->occurrences()->find( $recurrence_id );

		if ( null !== $occurrence ) {
			return $occurrence;
		}

		$all_day = 8 === strlen( $recurrence_id );
		$zone    = new DateTimeZone( Utility::normalize_timezone_string( $event->get_timezone() ) );
		$format  = $all_day ? Occurrences::ALL_DAY_KEY_FORMAT : Occurrences::KEY_FORMAT;
		$start   = DateTimeImmutable::createFromFormat( '!' . $format, $recurrence_id, $zone );

		// A day or time that isn't one, such as T996099, rolls over, so it doesn't read back the same.
		if ( ! $start || $start->format( $format ) !== $recurrence_id ) {
			return null;
		}

		$primary = $event->occurrences()->primary();
		$length  = $primary ? $primary->end->getTimestamp() - $primary->start->getTimestamp() : 0;

		return new Occurrence( $post_id, $recurrence_id, $start, $start->modify( "+{$length} seconds" ), $all_day );
	}

	/**
	 * Whether an event has an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return bool True if the event produces it.
	 */
	public function has_occurrence( int $post_id, string $recurrence_id ): bool {
		return $this->is_ready()
			&& $this->repeats( $post_id )
			&& 1 === preg_match( '/^\d{8}(T\d{6})?$/', $recurrence_id )
			&& null !== ( new Event( $post_id ) )->occurrences()->find( $recurrence_id )
			&& ! $this->is_ambiguous( $post_id, $recurrence_id );
	}

	/**
	 * An occurrence ID as the event has it now: the ID a schedule change carried it to, or itself.
	 *
	 * A page or form left open across a change still names the occurrence's old ID.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence ID.
	 *
	 * @return string The current ID.
	 */
	public function current_id( int $post_id, string $recurrence_id ): string {
		if ( $this->has_occurrence( $post_id, $recurrence_id ) ) {
			return $recurrence_id;
		}

		return Occurrence_Aliases::get_instance()->follow( $post_id, $recurrence_id ) ?? $recurrence_id;
	}

	/**
	 * Move RSVPs and other comments with the occurrences a schedule change carried over.
	 *
	 * Hooked to `gatherpress_event_occurrences_carried`. A comment belongs to its
	 * occurrence, whatever its date and time become. Those without a row are
	 * the first occurrence's, so when the first occurrence changes they're bound to the
	 * old one first, and move with it. An event that stopped repeating drops
	 * its rows, since `refuse_merging_occurrences()` kept any for a later occurrence. Part
	 * of the schedule's write, so a failed write here undoes it.
	 *
	 * @since TBD
	 *
	 * @param mixed                 $carried  True so far, or why something couldn't follow.
	 * @param int                   $post_id  The event post ID.
	 * @param array<string, string> $map      Each carried occurrence's old ID to its new one.
	 * @param string|null           $previous The first occurrence's ID before the change.
	 *
	 * @return mixed True once the comments followed their occurrences, false if a write failed, or the earlier failure.
	 */
	public function carry( mixed $carried, int $post_id, array $map, ?string $previous ): mixed {
		if ( false === $carried || is_wp_error( $carried ) || ! $this->is_ready() ) {
			return $carried;
		}

		// Without rules, every RSVP is the one occurrence's, so rows would only name occurrences it no longer has.
		if ( ! get_post_meta( $post_id, Rules::META_KEY, false ) ) {
			return $this->unlink_event( $post_id );
		}

		// Kept up while RSVPs are turned off, so the links still name the right occurrences when they're back on.
		if ( ! $this->repeats( $post_id ) ) {
			return true;
		}

		$moved_first = null !== $previous && $previous !== $this->first_occurrence( $post_id );
		$pinned      = ! $moved_first || $this->pin_unlinked( $post_id, $previous );
		$relinked    = $pinned && ( ! $map || $this->relink( $post_id, $map ) );

		Cache::delete( $post_id );
		Counts::get_instance()->mark( $post_id );
		wp_cache_set_last_changed( 'comment' );

		return $relinked;
	}

	/**
	 * Refuse to stop a series repeating while an occurrence after its first has RSVPs.
	 *
	 * Hooked to `gatherpress_event_rules_refusal`. Without rules, every RSVP
	 * would count for the one occurrence left, so one person could hold several and
	 * the count could pass the event's capacity.
	 *
	 * @since TBD
	 *
	 * @param mixed                            $refusal Why the rules can't be saved, or null when they can.
	 * @param int                              $post_id The event post ID.
	 * @param array<int, array<string, mixed>> $rows    The rules to save, as meta rows.
	 *
	 * @return mixed The refusal, or why the event can't stop repeating.
	 */
	public function refuse_merging_occurrences( mixed $refusal, int $post_id, array $rows ): mixed {
		if ( null !== $refusal || array() !== $rows ) {
			return $refusal;
		}

		// RSVPs a schedule change moved or canceled are records, so they can't merge into the one occurrence left.
		$later = array_diff(
			$this->occurrences_with_rsvps( $post_id, false ),
			array( $this->first_occurrence( $post_id ) )
		);

		return array() === $later ? null : new WP_Error(
			'gatherpress_rules_occurrence_rsvps',
			__( "People have RSVPed to this event's later occurrences, so it can't stop repeating.", 'gatherpress' )
		);
	}

	/**
	 * The recurrence ID of an event's first occurrence, which RSVPs without a row belong to.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The recurrence ID, or an empty string for an event without a saved date.
	 */
	public function first_occurrence( int $post_id ): string {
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
	 * The occurrence an RSVP is for.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return string|null The recurrence ID, or null for an RSVP whose event isn't kept per occurrence.
	 */
	public function occurrence_of( int $comment_id ): ?string {
		$comment = get_comment( $comment_id );
		$post_id = $comment instanceof WP_Comment ? (int) $comment->comment_post_ID : 0;

		return $this->applies_to( $post_id ) ? $this->linked_occurrence( $comment_id, $post_id ) : null;
	}

	/**
	 * The occurrences RSVPs are for, read together.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed> $comments The RSVP comments.
	 *
	 * @return array<int, string|null> The recurrence IDs, by comment ID, with null for an RSVP whose event isn't kept
	 *                                 per occurrence.
	 */
	public function occurrences_of( array $comments ): array {
		$found = array();
		$dated = array();

		foreach ( $comments as $comment ) {
			if ( ! $comment instanceof WP_Comment ) {
				continue;
			}

			$comment_id           = (int) $comment->comment_ID;
			$post_id              = (int) $comment->comment_post_ID;
			$found[ $comment_id ] = null;

			if ( $this->applies_to( $post_id ) ) {
				$dated[ $comment_id ] = $post_id;
			}
		}

		$linked = $dated ? $this->linked_occurrences( array_keys( $dated ) ) : array();

		foreach ( $dated as $comment_id => $post_id ) {
			$found[ $comment_id ] = $linked[ $comment_id ] ?? $this->first_occurrence( $post_id );
		}

		return $found;
	}

	/**
	 * The occurrence a comment on a repeating event is linked to, or the event's first occurrence without a row.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 * @param int $post_id    The event post ID.
	 *
	 * @return string The recurrence ID.
	 */
	public function linked_occurrence( int $comment_id, int $post_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row by primary key.
		$linked = $wpdb->get_var(
			$wpdb->prepare( 'SELECT recurrence_id FROM %i WHERE comment_id = %d', self::table(), $comment_id )
		);

		return is_string( $linked ) ? $linked : $this->first_occurrence( $post_id );
	}

	/**
	 * The occurrences comments are linked to, read together.
	 *
	 * @since TBD
	 *
	 * @param int[] $comment_ids The comment IDs, at least one.
	 *
	 * @return array<int, string> The recurrence IDs, by comment ID. A comment without a row is left out.
	 */
	public function linked_occurrences( array $comment_ids ): array {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $comment_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Rows by primary key, with a placeholder for each.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT comment_id, recurrence_id FROM %i WHERE comment_id IN ( {$placeholders} )",
				self::table(),
				...$comment_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return array_map( 'strval', array_column( (array) $rows, 'recurrence_id', 'comment_id' ) );
	}

	/**
	 * Run a callback while an RSVP's event shows the RSVP's occurrence, then put back what it showed before.
	 *
	 * For what describes an RSVP outside a request for its occurrence, such as an
	 * email, so its event's occurrences, link and RSVPs are that occurrence's.
	 *
	 * @since TBD
	 *
	 * @param int      $comment_id The RSVP's comment ID.
	 * @param callable $callback   The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	public function with_occurrence_of( int $comment_id, callable $callback ): mixed {
		$post_id = (int) ( get_comment( $comment_id )->comment_post_ID ?? 0 );

		return $this->with_occurrence( $post_id, $this->occurrence_of( $comment_id ), $callback );
	}

	/**
	 * The occurrences of an event that have RSVPs: its first occurrence, and every occurrence an RSVP is linked to.
	 *
	 * @since TBD
	 *
	 * @param int  $post_id The event post ID.
	 * @param bool $records Whether to count RSVPs a schedule change moved or canceled.
	 *
	 * @return string[] The recurrence IDs, or none for an event whose RSVPs aren't kept per occurrence.
	 */
	public function occurrences_with_rsvps( int $post_id, bool $records = true ): array {
		global $wpdb;

		// By the rows stored, so it holds while RSVPs are turned off.
		if ( ! $this->is_ready() || ! $this->repeats( $post_id ) ) {
			return array();
		}

		// RSVPs only, since the table can also link other comments to their occurrences.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table.
		$linked = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT l.recurrence_id FROM %i AS l
				INNER JOIN %i AS c ON c.comment_ID = l.comment_id AND c.comment_type = %s
				WHERE l.series_post_id = %d AND ( 1 = %d OR c.comment_approved NOT IN ( %s, %s ) )',
				self::table(),
				$wpdb->comments,
				Rsvp::COMMENT_TYPE,
				$post_id,
				(int) $records,
				Schedule_Change::MOVED,
				Schedule_Change::CANCELED
			)
		);

		$occurrences = array_values(
			array_unique( array_filter( array( $this->first_occurrence( $post_id ), ...$linked ) ) )
		);

		// In occurrence order, since an ID starts with its day.
		sort( $occurrences, SORT_STRING );

		return $occurrences;
	}

	/**
	 * The occurrences an event's RSVPs and other comments are linked to.
	 *
	 * Without spam and trash, the editor's notes, and RSVPs a schedule change moved or
	 * canceled, which are only records. Comments without a row, the first occurrence's, aren't looked at.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[]|null The recurrence IDs, including those of occurrences the event no longer has, or null when
	 *                       they couldn't be read.
	 */
	public function occurrences_in_use( int $post_id ): ?array {
		global $wpdb;

		if ( ! $this->has_occurrences( $post_id ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table.
		$read = $wpdb->query(
			$wpdb->prepare(
				"SELECT DISTINCT l.recurrence_id FROM %i AS l
				INNER JOIN %i AS c ON c.comment_ID = l.comment_id AND c.comment_approved IN ( '0', '1' )
					AND c.comment_type NOT IN ( %s, %s )
				WHERE l.series_post_id = %d",
				self::table(),
				$wpdb->comments,
				Occurrence_Comments::EDITORIAL_TYPES[0],
				Occurrence_Comments::EDITORIAL_TYPES[1],
				$post_id
			)
		);

		// Not get_col(), which gives no rows for a failed query, as if every occurrence were free.
		return false === $read ? null : array_map( 'strval', wp_list_pluck( $wpdb->last_result, 'recurrence_id' ) );
	}

	/**
	 * How many approved RSVPs each occurrence of an event has, read in one query.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id  The event post ID.
	 * @param Status[] $statuses The statuses to count as `matching`.
	 *
	 * @return array<string, array{total: int, matching: int}>|null The counts by recurrence ID, for occurrences that
	 *                                                              have any, or null when they couldn't be read.
	 */
	public function count_rsvps( int $post_id, array $statuses ): ?array {
		global $wpdb;

		if ( ! $this->is_ready() || ! $this->repeats( $post_id ) ) {
			return array();
		}

		// Looked up in the count's own query, so a status that can't be read isn't taken for one nobody has.
		$slugs = array( '', ...array_map( static fn( Status $status ): string => $status->value, $statuses ) );
		$match = implode( ', ', array_fill( 0, count( $slugs ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One event's RSVPs, counted together. Only placeholders are interpolated.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( l.recurrence_id, %s ) AS id, COUNT(*) AS total, COUNT( r.object_id ) AS matching
				FROM %i AS c
				LEFT JOIN %i AS l ON l.comment_id = c.comment_ID AND l.series_post_id = %d
				LEFT JOIN %i AS r ON r.object_id = c.comment_ID AND r.term_taxonomy_id IN (
					SELECT tt.term_taxonomy_id
					FROM %i AS tt
					INNER JOIN %i AS t ON t.term_id = tt.term_id
					WHERE tt.taxonomy = %s AND t.slug IN ( {$match} )
				)
				WHERE c.comment_post_ID = %d AND c.comment_type = %s AND c.comment_approved = '1'
				GROUP BY id",
				// The first occurrence takes RSVPs without a row.
				$this->first_occurrence( $post_id ),
				$wpdb->comments,
				self::table(),
				$post_id,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				Status::TAXONOMY,
				...$slugs,
				...array( $post_id, Rsvp::COMMENT_TYPE )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A failed query gives no rows, as if there were no RSVPs.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['id'] ] = array(
				'total'    => (int) $row['total'],
				'matching' => (int) $row['matching'],
			);
		}

		return $counts;
	}

	/**
	 * An occurrence of an event, as people read it.
	 *
	 * As the event's date blocks show it, without a time for an all-day occurrence.
	 * An occurrence the event no longer has, such as one a shortened series dropped,
	 * still has RSVPs, so it reads from its ID, which holds its local start,
	 * and says it was removed.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The occurrence, or the ID for one that isn't an occurrence.
	 */
	public function occurrence_label( int $post_id, string $recurrence_id ): string {
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		if ( null !== $occurrence ) {
			return $occurrence->label();
		}

		$removed = $this->occurrence_for( $post_id, $recurrence_id );

		// An occurrence the event no longer has says so.
		return null === $removed
			? $recurrence_id
			/* translators: %s: An occurrence the event no longer has, with RSVPs still kept for it. */
			: sprintf( __( '%s (removed)', 'gatherpress' ), $removed->label() );
	}

	/**
	 * The occurrences of an event that have RSVPs, as options to choose from.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, array{value: string, label: string}> The options, or none for an event not kept per
	 *                                                         occurrence.
	 */
	public function occurrence_options( int $post_id ): array {
		return array_map(
			fn( string $occurrence ): array => array(
				'value' => $occurrence,
				'label' => $this->occurrence_label( $post_id, $occurrence ),
			),
			$this->occurrences_with_rsvps( $post_id )
		);
	}

	/**
	 * Record which occurrence an RSVP is for.
	 *
	 * Clears the comment caches, so a query made between the comment's insert
	 * and this row, such as by a `wp_insert_comment` callback, isn't reused.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id    The RSVP's comment ID.
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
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
		Counts::get_instance()->mark( $post_id );

		return false !== $linked;
	}

	/**
	 * Save the occurrence of each of an event's comments as comment meta, for an export to read.
	 *
	 * `Export` removes them once they're in the file. A comment without a row
	 * gets none, and belongs to the event's first occurrence there too. Spam is
	 * left out, as WordPress doesn't export it.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event post ID.
	 * @param string $meta_key The export's own meta key.
	 *
	 * @return bool True if any were saved.
	 */
	public function add_export_meta( int $post_id, string $meta_key ): bool {
		global $wpdb;

		if ( ! $this->has_occurrences( $post_id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One write for all of an event's comments, read back by the export's own query.
		return 0 < (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (comment_id, meta_key, meta_value)
				SELECT l.comment_id, %s, l.recurrence_id FROM %i AS l
				INNER JOIN %i AS c ON c.comment_ID = l.comment_id AND c.comment_post_ID = l.series_post_id
				WHERE l.series_post_id = %d AND c.comment_approved <> 'spam'",
				$wpdb->commentmeta,
				$meta_key,
				self::table(),
				$wpdb->comments,
				$post_id
			)
		);
	}

	/**
	 * Link a new RSVP to the occurrence its event shows.
	 *
	 * For RSVPs created outside `Storage`, such as by the RSVP form. Call it
	 * before the RSVP's status term is written.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return bool False if the occurrence couldn't be linked, true otherwise, including for an event not kept per
	 *              occurrence.
	 */
	public function link_to_shown_occurrence( int $comment_id ): bool {
		$post_id = (int) get_comment( $comment_id )?->comment_post_ID;
		$shown   = Current_Occurrence::get_instance()->get( $post_id )['recurrence_id'] ?? null;

		if ( null === $shown && null === $this->resolve( $post_id ) ) {
			return true;
		}

		// Under the schedule's lock and read fresh, so a change made meanwhile is followed, or moves this link.
		return (bool) ( new Lock( $post_id, 'rules' ) )->run(
			function () use ( $comment_id, $post_id, $shown ): bool {
				wp_cache_delete( $post_id, 'post_meta' );

				$recurrence_id = $this->resolve( $post_id, $shown );

				// An event that stopped repeating without an occurrence chosen has nothing to link. A chosen occurrence
				// it no longer has, or that two moments share, can't hold the RSVP apart from another's.
				return null === $recurrence_id
					|| (
						$this->has_occurrence( $post_id, $recurrence_id )
						&& $this->link( $comment_id, $post_id, $recurrence_id )
					);
			}
		);
	}

	/**
	 * Prepare a request posting the RSVP form through the comments system.
	 *
	 * Shows the posted occurrence, so the RSVP is checked and saved for it, and
	 * stops core's duplicate check, which can't tell occurrences apart, from
	 * refusing someone's RSVP to a second occurrence. The form's own duplicate
	 * check runs per occurrence instead.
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
		$recurrence_id = Utility::get_http_input( INPUT_POST, self::FORM_FIELD );

		// Sent but not an occurrence the event has, such as from a form left open across a schedule change, or not a
		// string at all. Only a repeating event's form sends one, so one that stopped repeating refuses it too.
		// Without the field, the event's usual occurrence.
		$sent    = '' !== $recurrence_id || filter_has_var( INPUT_POST, self::FORM_FIELD );
		$repeats = $this->applies_to( $post_id );

		if ( ! $sent && ! $repeats ) {
			return;
		}

		if ( $sent && ! ( $repeats && $this->show( $post_id, $recurrence_id ) ) ) {
			wp_die(
				esc_html__( 'That occurrence is no longer on the schedule. Reload to choose another.', 'gatherpress' ),
				esc_html__( 'Occurrence not available', 'gatherpress' ),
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
	 * Narrow a comment query on one event to one occurrence.
	 *
	 * Hooked to `comments_clauses`. Applies when the query sets `post_id` and
	 * `gatherpress_recurrence_id`. The first occurrence also takes comments without a row.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $clauses The query's clauses.
	 * @param WP_Comment_Query      $query   The query.
	 *
	 * @return array<string, string> The clauses, narrowed to the occurrence.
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
	 * SQL narrowing a query on the comments table to one occurrence.
	 *
	 * The first occurrence also takes comments without a row.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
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

		$on_occurrence = $wpdb->prepare( '%i.recurrence_id = %s', 'gatherpress_oc', $recurrence_id );
		$unlinked      = $wpdb->prepare( '%i.comment_id IS NULL', 'gatherpress_oc' );

		return array(
			'join'  => $wpdb->prepare( ' LEFT JOIN %i AS %i ON', self::table(), 'gatherpress_oc' ) . $on,
			'where' => $this->first_occurrence( $post_id ) === $recurrence_id
				? " AND ( {$on_occurrence} OR {$unlinked} )"
				: " AND {$on_occurrence}",
		);
	}

	/**
	 * Give each occurrence's comment query its own cache key.
	 *
	 * Hooked to `pre_get_comments`. Core builds the key from its own query
	 * vars only, so without this two occurrences of one event share a cached result.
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
			// The first occurrence takes unlinked comments, so a schedule change that moves it changes the key too.
			$first = $this->first_occurrence( (int) ( $query->query_vars['post_id'] ?? 0 ) );

			$query->query_vars['cache_domain'] = ( $query->query_vars['cache_domain'] ?? 'core' )
				. ':gatherpress_occurrence_' . $recurrence_id . ':' . $first;
		}
	}

	/**
	 * Whether an event repeats, with a post type that has event dates, so RSVPs to it belong to occurrences.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True for a repeating event.
	 */
	protected function repeats( int $post_id ): bool {
		return post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT )
			&& (bool) get_post_meta( $post_id, Rules::META_KEY, false );
	}

	/**
	 * Give an event's RSVPs and other comments without a row a row for an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence.
	 *
	 * @return bool True once written.
	 */
	protected function pin_unlinked( int $post_id, string $recurrence_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		return false !== $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (comment_id, series_post_id, recurrence_id)
				SELECT c.comment_ID, %d, %s FROM %i AS c
				LEFT JOIN %i AS l ON l.comment_id = c.comment_ID
				WHERE c.comment_post_ID = %d AND l.comment_id IS NULL',
				self::table(),
				$post_id,
				$recurrence_id,
				$wpdb->comments,
				self::table(),
				$post_id
			)
		);
	}

	/**
	 * Remove every row of an event.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True once removed.
	 */
	protected function unlink_event( int $post_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned table.
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE series_post_id = %d', self::table(), $post_id )
		);

		Cache::delete( $post_id );
		Counts::get_instance()->mark( $post_id );
		wp_cache_set_last_changed( 'comment' );

		return false !== $deleted;
	}

	/**
	 * Move an event's rows from old occurrence IDs to new ones, all at once.
	 *
	 * One statement, so an occurrence that is both moved from and moved to, as when
	 * every occurrence shifts along, moves each row once.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Old IDs to new ones.
	 *
	 * @return bool True once moved.
	 */
	protected function relink( int $post_id, array $map ): bool {
		global $wpdb;

		$cases = implode( ' ', array_fill( 0, count( $map ), 'WHEN %s THEN %s' ) );
		$ids   = implode( ', ', array_fill( 0, count( $map ), '%s' ) );
		$pairs = array();

		foreach ( $map as $old => $new ) {
			array_push( $pairs, (string) $old, $new );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to the map's size.
		$moved = $wpdb->query(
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

		return false !== $moved;
	}

	/**
	 * Whether an occurrence ID names more than one moment, so RSVPs to it can't be told apart.
	 *
	 * Rules in different timezones in effect together can give two occurrences one
	 * ID. Saving refuses such rules, but imported meta can still hold them.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's ID.
	 *
	 * @return bool True if two of the event's rules have an occurrence with that ID at different times.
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
}
