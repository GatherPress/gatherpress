<?php
/**
 * The repeat rules of an event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Utility;
use WP_Error;

/**
 * Class Rules.
 *
 * An event's repeat rules, from its `gatherpress_rule` meta, one row per rule.
 * An event without rules is a series of one, read from its saved dates.
 *
 * Rules are written only through `replace()`, `change_from()` and `stop()`,
 * which keep a published schedule's past dates and keep the event's saved
 * dates on the series' first date. Direct meta writes are refused.
 *
 * @since TBD
 */
final class Rules {

	/**
	 * Post meta key holding the rules, one row per rule.
	 *
	 * @since TBD
	 * @var string
	 */
	const META_KEY = 'gatherpress_rule';

	/**
	 * The most rules one event can have, by default.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_RULES = 100;

	/**
	 * The `FREQ` values a rule supports.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const FREQUENCIES = array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' );

	/**
	 * The weekday codes, in week order from Monday.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const WEEKDAYS = array( 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' );

	/**
	 * Post statuses whose dates people may already have seen or RSVPed to.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const PUBLISHED_STATUSES = array( 'publish', 'private' );

	/**
	 * Posts whose rules are being written, which lets their meta writes through.
	 *
	 * @since TBD
	 * @var array<int, true>
	 */
	protected static array $writing = array();

	/**
	 * The valid rules, once read.
	 *
	 * @since TBD
	 * @var Rule[]|null
	 */
	protected ?array $rules = null;

	/**
	 * Build the rules of an event.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 */
	public function __construct( protected readonly Event $event ) {}

	/**
	 * The event's valid rules, in the order they were saved.
	 *
	 * A row that is not a valid rule is left out.
	 *
	 * @since TBD
	 *
	 * @return Rule[] The rules, empty when the event doesn't repeat.
	 */
	public function all(): array {
		if ( null !== $this->rules ) {
			return $this->rules;
		}

		// Not single: the key holds one row per rule.
		$rows        = $this->event->post ? get_post_meta( $this->event->post->ID, self::META_KEY, false ) : array();
		$this->rules = array_values( array_filter( array_map( array( Rule::class, 'from_meta' ), (array) $rows ) ) );

		return $this->rules;
	}

	/**
	 * Replace all of the event's rules.
	 *
	 * For drafts and events whose dates haven't started. A published event
	 * with past dates changes its schedule with `change_from()` instead.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed> $rows           The new rules, as meta rows. An empty list removes every rule.
	 * @param bool              $before_publish Whether the caller decided before the event was published in
	 *                                          the same request, such as a REST save that publishes it, so its
	 *                                          new status doesn't count as already published.
	 *
	 * @return bool|WP_Error True once saved, or why the rules were refused.
	 */
	public function replace( array $rows, bool $before_publish = false ): bool|WP_Error {
		return $this->locked( fn(): bool|WP_Error => $this->replace_rows( $rows, $before_publish ) );
	}

	/**
	 * Change the event's schedule from a date on.
	 *
	 * Ends the current rules the day before `$date` and adds the new ones, so
	 * dates before it stay as they were. A rule that starts on or after
	 * `$date` has no past dates, so it is removed rather than ended. An event
	 * without rules keeps its saved date as a rule of one date. The new rules
	 * and the rules this change ends share one new change ID.
	 *
	 * @since TBD
	 *
	 * @param string                 $date The first local date of the new schedule, as `Y-m-d`. On a
	 *                                     published event it must be after today in the event's timezone and
	 *                                     in each current and new rule's, so nothing that has happened, or is
	 *                                     happening today, changes.
	 * @param array<int, mixed>      $rows The new rules, as meta rows, each starting on or after `$date`.
	 * @param array<int, mixed>|null $seed The event's saved date as a rule, from `seed_rows()` before the
	 *                                     request saved new dates, to keep in place of the saved date at
	 *                                     write time. Used only when the event still has no rules.
	 *
	 * @return bool|WP_Error True once saved, or why the change was refused.
	 */
	public function change_from( string $date, array $rows, ?array $seed = null ): bool|WP_Error {
		return $this->locked( fn(): bool|WP_Error => $this->change_rows( $date, $rows, $seed ) );
	}

	/**
	 * Stop the event repeating from a date on.
	 *
	 * @since TBD
	 *
	 * @param string                 $date The first local date without occurrences, as `Y-m-d`.
	 * @param array<int, mixed>|null $seed The saved date as a rule, as for `change_from()`.
	 *
	 * @return bool|WP_Error True once saved, or why the change was refused.
	 */
	public function stop( string $date, ?array $seed = null ): bool|WP_Error {
		return $this->change_from( $date, array(), $seed );
	}

	/**
	 * Move the event's saved dates back to the series' first date, for an event with rules.
	 *
	 * For a save that changes no rules but may have sent other dates, so the
	 * saved dates stay the ones the rules give.
	 *
	 * @since TBD
	 *
	 * @return true Always, since a save that changes no rules has nothing to fail.
	 */
	public function keep_saved_dates(): bool {
		// Under the lock, so the dates read match the rules written. A busy lock is left alone: the save
		// holding it moves the saved dates to its own rules when it writes them.
		$this->locked(
			function (): bool {
				if ( $this->all() ) {
					$this->sync_saved_dates( $this->event->post->ID ?? 0 );
				}

				return true;
			}
		);

		return true;
	}

	/**
	 * Whether the event is published and its first date has started.
	 *
	 * A started series' first date is fixed, as the editor shows it, so its
	 * dates come only from its rules.
	 *
	 * @since TBD
	 *
	 * @return bool True for a published series whose first date has started.
	 */
	public function has_started(): bool {
		$first = $this->is_published() ? $this->first_occurrence() : null;

		return null !== $first && $first->start <= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Whether the event is published and has dates that have begun, so its past must be kept.
	 *
	 * Reads the saved start, not a loop row's date, so a later row of a running
	 * series can't hide it, and the rules' own first date, which can start
	 * earlier today than the saved start says.
	 *
	 * @since TBD
	 *
	 * @return bool True for a published event that has begun.
	 */
	public function is_under_way(): bool {
		$start = $this->saved_datetime()['datetime_start_gmt'];

		return $this->is_published()
			&& ( ( '' !== $start && time() >= strtotime( $start ) )
				|| $this->has_started()
				|| $this->has_past_rules() );
	}

	/**
	 * The event's saved date as a rule row, for an event without rules.
	 *
	 * Read before a request saves new dates, and passed to `change_from()`
	 * or `stop()`, it keeps the date as it was when the change was planned.
	 *
	 * @since TBD
	 *
	 * @return array<int, array<string, mixed>>|WP_Error The row, none for an event with rules or no saved date,
	 *                                                   or why the saved date can't be a rule.
	 */
	public function seed_rows(): array|WP_Error {
		$seed = $this->all() ? array() : $this->seed( '' );

		return is_wp_error( $seed ) ? $seed : array_map( static fn( Rule $rule ): array => $rule->to_meta(), $seed );
	}

	/**
	 * Why a change or replacement would be refused for the rows it would leave, if it would.
	 *
	 * The same check the write makes, so a caller can refuse before saving
	 * anything else. The write checks again, for a save in between.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed>      $rows The new rules, as meta rows.
	 * @param string|null            $date The change date, as `Y-m-d`, or null for a replacement.
	 * @param array<int, mixed>|null $seed The saved date as a rule, as for `change_from()`.
	 *
	 * @return WP_Error|null The reason, or null when the rows can be saved.
	 */
	public function refusal_for( array $rows, ?string $date = null, ?array $seed = null ): ?WP_Error {
		$from = null === $date ? null : self::parse_date( $date );
		$rows = $this->prepare( $rows, '', $from );
		$kept = $from ? $this->end_before( $from, '', $seed ) : array();

		if ( is_wp_error( $rows ) || is_wp_error( $kept ) ) {
			return is_wp_error( $rows ) ? $rows : $kept;
		}

		return $this->refusal( array_merge( $kept, $rows ) );
	}

	/**
	 * Run a rules write while holding the event's rules lock.
	 *
	 * Two saves at once would otherwise both clear the old rows before
	 * either adds its own, and the event would end up with both sets. The
	 * write reads the rules again once it has the lock, so it builds on what
	 * the other save left. A caller that checks the rules before writing runs
	 * both here, so no save changes them in between. The lock is re-entrant,
	 * so the writes it calls run under it.
	 *
	 * @since TBD
	 *
	 * @param callable $write The write.
	 *
	 * @return bool|WP_Error What the write returns, or an error if the lock couldn't be had.
	 */
	public function locked( callable $write ): bool|WP_Error {
		$busy = static fn(): WP_Error => new WP_Error(
			'gatherpress_rules_busy',
			__( 'Another save of this schedule is in progress. Try again in a moment.', 'gatherpress' )
		);

		$post_id = $this->event->post->ID ?? 0;

		return ( new Lock( $post_id, 'rules' ) )->run(
			function () use ( $write, $post_id ): bool|WP_Error {
				// Read from the database, not this request's meta cache, which can predate another save's write.
				wp_cache_delete( $post_id, 'post_meta' );
				$this->rules = null;

				return $write();
			},
			$busy
		);
	}

	/**
	 * Refuse an add or update of the rule meta from outside the write methods.
	 *
	 * Hooked to `add_post_metadata` and `update_post_metadata`.
	 *
	 * @since TBD
	 *
	 * @param mixed  $check     Null to let the write run, or a value to short-circuit it.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key.
	 *
	 * @return mixed False to refuse the write, otherwise `$check` unchanged.
	 */
	public static function guard_write( mixed $check, int $object_id, string $meta_key ): mixed {
		return self::META_KEY === $meta_key && ! self::may_write( $object_id ) ? false : $check;
	}

	/**
	 * Refuse a delete of the rule meta from outside the write methods.
	 *
	 * Hooked to `delete_post_metadata`. Deleting the key from every post, as
	 * `delete_post_meta_by_key()` does, is allowed.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param mixed  $check      Null to let the delete run, or a value to short-circuit it.
	 * @param int    $object_id  The post ID.
	 * @param string $meta_key   The meta key.
	 * @param mixed  $meta_value The value to delete. Required by the filter's signature.
	 * @param bool   $delete_all Whether the key is deleted from every post.
	 *
	 * @return mixed False to refuse the delete, otherwise `$check` unchanged.
	 */
	public static function guard_delete(
		mixed $check,
		int $object_id,
		string $meta_key,
		mixed $meta_value,
		bool $delete_all
	): mixed {
		return $delete_all ? $check : self::guard_write( $check, $object_id, $meta_key );
	}

	/**
	 * Whether a local date is after today in the event's timezone and in each current and new rule's.
	 *
	 * Today can be a day further on in one rule's timezone than in another,
	 * so the date must be after the latest of them.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable                $date The local date.
	 * @param array<int, array<string, mixed>> $rows The new rules, as validated meta rows.
	 *
	 * @return bool True if the date is tomorrow or later everywhere the event happens.
	 */
	public function is_after_today( DateTimeImmutable $date, array $rows ): bool {
		$timezones = array( new DateTimeZone( Utility::normalize_timezone_string( $this->event->get_timezone() ) ) );
		$new       = array_filter( array_map( array( Rule::class, 'from_meta' ), $rows ) );

		foreach ( array_merge( $this->all(), $new ) as $rule ) {
			$timezones[] = $rule->timezone;
		}

		$latest = '';

		foreach ( $timezones as $timezone ) {
			$latest = max( $latest, ( new DateTimeImmutable( 'now', $timezone ) )->format( Rule::DATE_FORMAT ) );
		}

		return $date->format( Rule::DATE_FORMAT ) > $latest;
	}

	/**
	 * Parse a `Y-m-d` date, as rules store their dates.
	 *
	 * @since TBD
	 *
	 * @param string $date The date.
	 *
	 * @return DateTimeImmutable|null The date at midnight UTC, or null if it isn't a valid date.
	 */
	public static function parse_date( string $date ): ?DateTimeImmutable {
		$parsed = DateTimeImmutable::createFromFormat( '!' . Rule::DATE_FORMAT, $date, new DateTimeZone( 'UTC' ) );

		return $parsed && $parsed->format( Rule::DATE_FORMAT ) === $date ? $parsed : null;
	}

	/**
	 * Replace all of the event's rules, holding the event's rules lock.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed> $rows           The new rules, as meta rows.
	 * @param bool              $before_publish Whether the caller decided before the event was published.
	 *
	 * @return bool|WP_Error True once saved, or why the rules were refused.
	 */
	protected function replace_rows( array $rows, bool $before_publish ): bool|WP_Error {
		$previous = $this->all();
		$rows     = $this->prepare( $rows, wp_generate_uuid4() );

		if ( ! is_wp_error( $rows ) && ! $before_publish && $this->is_under_way() ) {
			$rows = new WP_Error(
				'gatherpress_rules_past_dates',
				__( 'This event has dates in the past. Change its schedule from a future date instead.', 'gatherpress' )
			);
		}

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		return $this->in_transaction(
			fn(): bool|WP_Error => $this->written( $previous, null, $this->write( $rows ) )
		);
	}

	/**
	 * Change the event's schedule from a date on, holding the event's rules lock.
	 *
	 * @since TBD
	 *
	 * @param string                 $date The first local date of the new schedule, as `Y-m-d`.
	 * @param array<int, mixed>      $rows The new rules, as meta rows.
	 * @param array<int, mixed>|null $seed The saved date as a rule, for an event without rules.
	 *
	 * @return bool|WP_Error True once saved, or why the change was refused.
	 */
	protected function change_rows( string $date, array $rows, ?array $seed = null ): bool|WP_Error {
		$from = self::parse_date( $date );

		if ( ! $from ) {
			return new WP_Error(
				'gatherpress_rules_invalid_date',
				__( 'The change date is not a valid date.', 'gatherpress' )
			);
		}

		$previous  = $this->all();
		$change_id = wp_generate_uuid4();
		$rows      = $this->prepare( $rows, $change_id, $from );

		if ( ! is_wp_error( $rows ) && $this->is_published() && ! $this->is_after_today( $from, $rows ) ) {
			$rows = new WP_Error(
				'gatherpress_rules_past_change',
				__( 'A published event can only change its schedule from tomorrow on.', 'gatherpress' )
			);
		}

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$kept = $this->end_before( $from, $change_id, $seed );

		// An event can't be left without dates, which a change before its first one with no new rules would do.
		if ( array() === $kept && array() === $rows ) {
			$kept = new WP_Error(
				'gatherpress_rules_no_dates',
				__(
					"The event has no dates before this one, so it can't stop here. Move it to the trash instead.",
					'gatherpress'
				)
			);
		}

		if ( is_wp_error( $kept ) ) {
			return $kept;
		}

		$merged = array_merge( $kept, $rows );

		return $this->in_transaction(
			fn(): bool|WP_Error => $this->written( $previous, $from, $this->write( $merged ) )
		);
	}

	/**
	 * Let what's bound to a written schedule's dates follow them, as part of the write.
	 *
	 * @since TBD
	 *
	 * @param Rule[]                 $previous The rules before the write.
	 * @param DateTimeImmutable|null $from     The first date the change applies to, or null for a whole schedule.
	 * @param bool|WP_Error          $result   The write's result.
	 *
	 * @return bool|WP_Error The write's result, or why what's bound to the dates couldn't follow them.
	 */
	protected function written( array $previous, ?DateTimeImmutable $from, bool|WP_Error $result ): bool|WP_Error {
		if ( true !== $result ) {
			return $result;
		}

		/**
		 * Filters whether what's bound to an event's dates followed a write of its repeat rules.
		 *
		 * Runs inside the write's transaction, so anything but true undoes the
		 * write, the rules and whatever followed them together.
		 *
		 * @since TBD
		 *
		 * @param true|WP_Error|false $carried  True so far, or why something couldn't follow.
		 * @param int                 $post_id  The event post ID.
		 * @param Rule[]              $previous The rules before the write.
		 * @param string|null         $from     The first local date the change applies to, as `Y-m-d`, or null when
		 *                                      the whole schedule was replaced.
		 *
		 * @return true|WP_Error|false True once everything followed.
		 */
		$carried = apply_filters(
			'gatherpress_event_rules_written',
			true,
			(int) ( $this->event->post->ID ?? 0 ),
			$previous,
			$from?->format( Rule::DATE_FORMAT )
		);

		if ( true === $carried || $carried instanceof WP_Error ) {
			return $carried;
		}

		return new WP_Error(
			'gatherpress_rules_not_carried',
			__(
				"The schedule couldn't be saved, because its RSVPs couldn't follow their dates. Try again.",
				'gatherpress'
			)
		);
	}

	/**
	 * Run a write and what follows it together: kept only if all of it succeeds.
	 *
	 * Inside a transaction the request already has, the write gets a
	 * savepoint, so the caller's transaction is left to it. Otherwise it gets
	 * a transaction of its own. A write that can't be made atomic, or whose
	 * end can't be confirmed, is refused or undone.
	 *
	 * @since TBD
	 *
	 * @param callable $write The write, returning true once saved.
	 *
	 * @return bool|WP_Error The write's result, or why it couldn't be kept.
	 */
	protected function in_transaction( callable $write ): bool|WP_Error {
		global $wpdb;

		$not_saved = new WP_Error(
			'gatherpress_rules_not_saved',
			__( "The schedule couldn't be saved. Try again.", 'gatherpress' )
		);
		$nested    = $this->in_open_transaction();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction, not data.
		$begun = $nested
			? false !== $wpdb->query( 'SAVEPOINT gatherpress_rules' )
			: false !== $wpdb->query( 'START TRANSACTION' );

		if ( ! $begun ) {
			return $not_saved;
		}

		$result = false;

		try {
			$result = $write();
		} finally {
			$result = $this->end_transaction( $nested, true === $result, $result, $not_saved );
		}
		// phpcs:enable

		return $result;
	}

	/**
	 * Whether the request is already in a transaction.
	 *
	 * A savepoint lasts only inside a transaction: outside one, the statement
	 * that sets it commits and ends it, so rolling back to it fails. That
	 * holds whether the caller turned autocommit off or ran START TRANSACTION.
	 *
	 * @since TBD
	 *
	 * @return bool True when a transaction is open.
	 */
	protected function in_open_transaction(): bool {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction, not data.
		$open = false !== $wpdb->query( 'SAVEPOINT gatherpress_probe' )
			&& false !== $wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_probe' );

		if ( $open ) {
			$wpdb->query( 'RELEASE SAVEPOINT gatherpress_probe' );
		}
		// phpcs:enable

		$wpdb->suppress_errors( $suppressed );

		return $open;
	}

	/**
	 * Keep or undo a write's transaction, and say whether the write was kept.
	 *
	 * @since TBD
	 *
	 * @param bool     $nested    Whether the write had a savepoint in the caller's transaction.
	 * @param bool     $keep      Whether the write succeeded.
	 * @param mixed    $result    The write's result.
	 * @param WP_Error $not_saved The error for a write whose end couldn't be confirmed.
	 *
	 * @return bool|WP_Error The write's result, or why it wasn't kept.
	 */
	protected function end_transaction( bool $nested, bool $keep, mixed $result, WP_Error $not_saved ): bool|WP_Error {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction, not data.
		if ( $keep ) {
			$kept = $nested
				? false !== $wpdb->query( 'RELEASE SAVEPOINT gatherpress_rules' )
				: false !== $wpdb->query( 'COMMIT' );

			if ( $kept ) {
				return true;
			}

			$result = $not_saved;
		}

		if ( $nested ) {
			$undone = false !== $wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_rules' );
			$wpdb->query( 'RELEASE SAVEPOINT gatherpress_rules' );
		} else {
			$undone = false !== $wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable

		// Caches can hold what was undone.
		clean_post_cache( (int) ( $this->event->post->ID ?? 0 ) );
		$this->rules = null;

		if ( ! $undone ) {
			return $not_saved;
		}

		return $result instanceof WP_Error ? $result : $not_saved;
	}
	/**
	 * Whether a rule starts before today in the event's timezone, whatever the saved dates say.
	 *
	 * The saved dates follow the rules, but other code can move them, so
	 * the rules decide whether a series has a past to keep.
	 *
	 * @since TBD
	 *
	 * @return bool True if a rule starts before today.
	 */
	protected function has_past_rules(): bool {
		$timezone = new DateTimeZone( Utility::normalize_timezone_string( $this->event->get_timezone() ) );
		$local    = ( new DateTimeImmutable( 'now', $timezone ) )->format( Rule::DATE_FORMAT );
		$today    = new DateTimeImmutable( $local, new DateTimeZone( 'UTC' ) );

		foreach ( $this->all() as $rule ) {
			if ( $rule->starts_on < $today ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the rule meta of a post may be written directly.
	 *
	 * @since TBD
	 *
	 * @param int $object_id The post ID.
	 *
	 * @return bool True while this post's rules are written, on a revision, or while importing.
	 */
	protected static function may_write( int $object_id ): bool {
		if ( isset( self::$writing[ $object_id ] ) || 'revision' === get_post_type( $object_id ) ) {
			return true;
		}

		/**
		 * Filters whether rule meta may be written directly, outside the `Rules` write methods.
		 *
		 * Rules should change through `Rules::replace()`, `change_from()` and
		 * `stop()`, which keep past dates. Importers that copy meta as it was
		 * exported, such as the WordPress Importer, are let through by default.
		 *
		 * @since TBD
		 *
		 * @param bool $allowed   Whether the write is allowed. Defaults to true while `WP_IMPORTING` is set.
		 * @param int  $object_id The post ID.
		 *
		 * @return bool Whether the write is allowed.
		 */
		return (bool) apply_filters(
			'gatherpress_event_rule_meta_write_allowed',
			defined( 'WP_IMPORTING' ) && WP_IMPORTING,
			$object_id
		);
	}

	/**
	 * Validate new rules and give them the change's ID.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed>      $rows      The new rules, as meta rows.
	 * @param string                 $change_id The change ID the rows take.
	 * @param DateTimeImmutable|null $from      The date each rule must start on or after, if any.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error The rows in canonical form, or the first problem found.
	 */
	protected function prepare( array $rows, string $change_id, ?DateTimeImmutable $from = null ): array|WP_Error {
		if ( ! $this->event->post ) {
			return new WP_Error(
				'gatherpress_rules_not_an_event',
				__( 'Repeat rules can only be saved on an event.', 'gatherpress' )
			);
		}

		$prepared = array();

		foreach ( array_values( $rows ) as $index => $row ) {
			$rule = is_array( $row )
				? Rule::from_meta( array_merge( $row, array( 'change_id' => $change_id ) ) )
				: null;

			if ( ! $rule || ( $from && $rule->starts_on < $from ) ) {
				$message = $rule
					/* translators: %d: The rule's position in the list, from 1. */
					? __( 'Rule %d starts before the date the change takes effect.', 'gatherpress' )
					/* translators: %d: The rule's position in the list, from 1. */
					: __( 'Rule %d is not a valid repeat rule.', 'gatherpress' );

				return new WP_Error(
					'gatherpress_invalid_rule',
					sprintf( $message, $index + 1 ),
					array( 'index' => $index )
				);
			}

			$prepared[] = $rule->to_meta();
		}

		return $prepared;
	}

	/**
	 * The current rules, each ended before a date, leaving out those that start on or after it.
	 *
	 * A rule this ends, and an event's saved date kept as a rule, take the
	 * change's ID, so the change records what it ended.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable      $from      The first date of the new schedule.
	 * @param string                 $change_id The change's ID.
	 * @param array<int, mixed>|null $seed      The saved date as a rule, read before the request saved new
	 *                                          dates, for an event without rules.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error The rows to keep, or an error if the event's saved
	 *                                                   date can't be kept as a rule.
	 */
	protected function end_before( DateTimeImmutable $from, string $change_id, ?array $seed = null ): array|WP_Error {
		$rules = $this->all() ? $this->all() : $this->seed( $change_id );

		// The saved date as planned, not as the request has since saved it.
		if ( ! $this->all() && null !== $seed ) {
			$rules = array_values(
				array_filter(
					array_map(
						static fn( mixed $row ): ?Rule => Rule::from_meta(
							array_merge( (array) $row, array( 'change_id' => $change_id ) )
						),
						$seed
					)
				)
			);
		}

		if ( is_wp_error( $rules ) ) {
			return $rules;
		}

		// The stored rows, in the order `all()` read them, so a kept rule keeps keys this version doesn't know.
		$stored = array_values(
			array_filter(
				(array) get_post_meta( $this->event->post->ID ?? 0, self::META_KEY, false ),
				static fn( mixed $row ): bool => null !== Rule::from_meta( $row )
			)
		);
		$rows   = array();

		foreach ( $rules as $index => $rule ) {
			if ( $rule->starts_on >= $from ) {
				continue;
			}

			$row = array_merge( (array) ( $stored[ $index ] ?? array() ), $rule->to_meta() );

			// Only a rule with dates from the change on needs ending.
			if ( null !== $rule->next_date( $from ) ) {
				$row['ends_on']   = $from->modify( '-1 day' )->format( Rule::DATE_FORMAT );
				$row['change_id'] = $change_id;
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * The event's saved date as a rule of one date, for an event without rules.
	 *
	 * @since TBD
	 *
	 * @param string $change_id The change's ID.
	 *
	 * @return Rule[]|WP_Error The rule, none when the event has no saved date, or an error if the saved
	 *                         date can't be a rule, such as one lasting longer than `Rule::MAX_DURATION`
	 *                         or one with seconds.
	 */
	protected function seed( string $change_id ): array|WP_Error {
		$data = $this->saved_datetime();

		if ( empty( $data['datetime_start'] ) || empty( $data['datetime_end'] ) ) {
			return array();
		}

		$timezone = new DateTimeZone( Utility::normalize_timezone_string( $this->event->get_timezone() ) );
		$start    = new DateTimeImmutable( $data['datetime_start'], $timezone );
		$end      = new DateTimeImmutable( $data['datetime_end'], $timezone );

		// The saved flag, as the saved dates, not the date a loop or the calendar shows.
		$is_all_day = (bool) get_post_meta( $this->event->post->ID ?? 0, 'gatherpress_is_all_day', true );
		$rule       = Rule::from_meta(
			array(
				'change_id'  => $change_id,
				'starts_on'  => $start->format( Rule::DATE_FORMAT ),
				'rrule'      => null,
				'is_all_day' => $is_all_day,
				'times'      => $is_all_day ? array() : array( $start->format( 'H:i' ) ),
				'timezone'   => $timezone->getName(),
				'duration'   => $is_all_day
					? 1440 * ( (int) $start->diff( $end )->days + 1 )
					: intdiv( $end->getTimestamp() - $start->getTimestamp(), 60 ),
			)
		);

		// A rule keeps whole minutes, so a timed date with seconds would change.
		$is_exact = $is_all_day || '0000' === $start->format( 's' ) . $end->format( 's' );

		return $rule && $is_exact ? array( $rule ) : new WP_Error(
			'gatherpress_rules_saved_date',
			__( "The event's saved date can't be kept as a repeat rule, so its schedule can't change.", 'gatherpress' )
		);
	}

	/**
	 * Save rows as the event's rules, then move its saved dates to the series' first date.
	 *
	 * Rows whose dates could share a key, or more rows than `gatherpress_event_rule_max_count` allows, are refused.
	 *
	 * Rows that aren't valid rules, which a later version may have written,
	 * are kept as they were. If the old rows can't be deleted, nothing
	 * changes. If a new row can't be saved, the rows from before are put
	 * back, and if that fails too the error says the schedule may be
	 * incomplete.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $rows The rows, already validated.
	 *
	 * @return bool|WP_Error True once saved, or an error if the rows couldn't be saved.
	 */
	protected function write( array $rows ): bool|WP_Error {
		$refusal = $this->refusal( $rows );

		if ( $refusal ) {
			return $refusal;
		}

		$post_id  = $this->event->post->ID ?? 0;
		$previous = (array) get_post_meta( $post_id, self::META_KEY, false );
		$unknown  = array_filter( $previous, static fn( mixed $row ): bool => null === Rule::from_meta( $row ) );

		self::$writing[ $post_id ] = true;
		$status                    = 'saved';

		try {
			if ( ! $this->clear_rows( $post_id ) ) {
				$status = 'not_saved';
			} elseif ( ! $this->add_rows( $post_id, array_merge( array_values( $unknown ), $rows ) ) ) {
				$restored = $this->clear_rows( $post_id ) && $this->add_rows( $post_id, $previous );
				$status   = $restored ? 'not_saved' : 'lost';
			}
		} finally {
			unset( self::$writing[ $post_id ] );
		}

		$this->rules = null;

		if ( 'saved' !== $status ) {
			return 'lost' === $status
				? new WP_Error(
					'gatherpress_rules_lost',
					__(
						'The repeat rules could not be saved or put back, so the schedule may be incomplete.',
						'gatherpress'
					)
				)
				: new WP_Error(
					'gatherpress_rules_not_saved',
					__( 'The repeat rules could not be saved, so the schedule was left as it was.', 'gatherpress' )
				);
		}

		$this->sync_saved_dates( $post_id );

		return true;
	}

	/**
	 * Why rows can't be saved, if they can't.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $rows The rows, already validated.
	 *
	 * @return WP_Error|null The reason, or null when the rows can be saved.
	 */
	protected function refusal( array $rows ): ?WP_Error {
		/**
		 * Filters the most repeat rules one event can have.
		 *
		 * Each schedule change adds rules and keeps the ones it ends, since
		 * they hold the past dates, and every read and write of the schedule
		 * handles all of them. A write that would leave more is refused.
		 *
		 * @since TBD
		 *
		 * @param int $max_rules The most rules, 100 by default.
		 *
		 * @return int The most rules.
		 */
		$max_rules = (int) apply_filters( 'gatherpress_event_rule_max_count', self::MAX_RULES );

		if ( count( $rows ) > $max_rules ) {
			return new WP_Error(
				'gatherpress_rules_too_many',
				__(
					"This event's schedule can't change again. Create a new event for the new schedule.",
					'gatherpress'
				)
			);
		}

		$refusal = $this->has_shared_keys( $rows )
			? new WP_Error(
				'gatherpress_rules_shared_keys',
				__(
					"Rules in different timezones can't overlap, because two of their dates would share a link.",
					'gatherpress'
				)
			)
			: null;

		/**
		 * Filters why an event's repeat rules can't be saved, so what's bound to its dates can refuse to lose them.
		 *
		 * @since TBD
		 *
		 * @param WP_Error|null                    $refusal Why the rules can't be saved, or null when they can.
		 * @param int                              $post_id The event post ID.
		 * @param array<int, array<string, mixed>> $rows    The rules to save, as meta rows.
		 *
		 * @return WP_Error|null Why the rules can't be saved, or null when they can.
		 */
		$post_id = (int) ( $this->event->post->ID ?? 0 );
		$refusal = apply_filters( 'gatherpress_event_rules_refusal', $refusal, $post_id, $rows );

		return $refusal instanceof WP_Error ? $refusal : null;
	}

	/**
	 * Whether two of the rows can give two different dates one key.
	 *
	 * A date's key is its link and its RSVPs' identity, so it must name one date.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $rows The rows, already validated.
	 *
	 * @return bool True when two rows can share a key.
	 */
	protected function has_shared_keys( array $rows ): bool {
		$rules = array_values( array_filter( array_map( array( Rule::class, 'from_meta' ), $rows ) ) );
		$count = count( $rules );

		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( self::can_share_key( $rules[ $i ], $rules[ $j ] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether two rules can give two different dates one key.
	 *
	 * A key is a local date and time, so it names one moment only within one
	 * timezone. Rules in different timezones can share a key when their dates
	 * overlap. When one ends the day before the other starts, as after a
	 * schedule change, only a skipped local time that moves the last date's
	 * showtimes onto the next date can, so the dates around the change are
	 * compared.
	 *
	 * @since TBD
	 *
	 * @param Rule $a One rule.
	 * @param Rule $b The other rule.
	 *
	 * @return bool True when the rules can share a key.
	 */
	protected static function can_share_key( Rule $a, Rule $b ): bool {
		if ( $a->timezone->getName() === $b->timezone->getName() ) {
			return false;
		}

		$is_first = $a->starts_on <= $b->starts_on;
		$first    = $is_first ? $a : $b;
		$second   = $is_first ? $b : $a;
		$end      = $first->ends_on ?? ( null === $first->frequency ? $first->starts_on : null );
		$last     = $end ? $first->previous_date( $end ) : null;

		if ( null === $last || $last >= $second->starts_on ) {
			return true;
		}

		$next        = $last->modify( '+1 day' )->format( Rule::DATE_FORMAT );
		$is_next_day = $next === $second->starts_on->format( Rule::DATE_FORMAT );

		return $is_next_day && self::shares_key_near( $first, $second, $last );
	}

	/**
	 * Whether two rules give a key to two different moments around a date.
	 *
	 * @since TBD
	 *
	 * @param Rule              $first  One rule.
	 * @param Rule              $second The other rule.
	 * @param DateTimeImmutable $date   The date, at midnight UTC.
	 *
	 * @return bool True when a key names two moments.
	 */
	protected static function shares_key_near( Rule $first, Rule $second, DateTimeImmutable $date ): bool {
		$from    = $date->modify( '-1 day' );
		$to      = $date->modify( '+3 days' );
		$moments = array();

		foreach ( $first->starting( $from, $to, 0, '' ) as $occurrence ) {
			$moments[ $occurrence->recurrence_id ] = $occurrence->start->getTimestamp();
		}

		foreach ( $second->starting( $from, $to, 0, '' ) as $occurrence ) {
			$moment = $moments[ $occurrence->recurrence_id ] ?? null;

			if ( null !== $moment && $moment !== $occurrence->start->getTimestamp() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete the stored rows of the rule key.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True once no rows are stored, false if rows were there and the delete failed.
	 * @phpstan-impure
	 */
	protected function clear_rows( int $post_id ): bool {
		$had_rows = (bool) get_post_meta( $post_id, self::META_KEY, false );

		// Deleting an absent key also returns false, which isn't a failure.
		return delete_post_meta( $post_id, self::META_KEY ) || ! $had_rows;
	}

	/**
	 * Store rows of the rule key, stopping at the first that fails.
	 *
	 * @since TBD
	 *
	 * @param int               $post_id The event's post ID.
	 * @param array<int, mixed> $rows    The rows to store.
	 *
	 * @return bool True if every row was saved.
	 * @phpstan-impure
	 */
	protected function add_rows( int $post_id, array $rows ): bool {
		foreach ( $rows as $row ) {
			// Slashed, since `add_post_meta()` unslashes.
			if ( false === add_post_meta( $post_id, self::META_KEY, wp_slash( $row ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The series' first date: the earliest first date of its rules.
	 *
	 * @since TBD
	 *
	 * @return Occurrence|null The first date, or null without rules.
	 */
	protected function first_occurrence(): ?Occurrence {
		$post_id = (int) ( $this->event->post->ID ?? 0 );
		$first   = null;

		foreach ( $this->all() as $rule ) {
			$occurrence = $rule->first_occurrence( $post_id, Status::STATUS_SCHEDULED );

			if ( ! $first || $occurrence->start < $first->start ) {
				$first = $occurrence;
			}
		}

		return $first;
	}

	/**
	 * Move the event's saved dates to the first occurrence of its rules.
	 *
	 * Lists, the event page and the editor still read the saved dates, so
	 * they show the series' first date. The editor's `gatherpress_datetime`
	 * moves too, since every save of the event rewrites the dates from it.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return void
	 */
	protected function sync_saved_dates( int $post_id ): void {
		$first = $this->first_occurrence();

		if ( ! $first ) {
			return;
		}

		$start    = $first->start->format( 'Y-m-d H:i:s' );
		$end      = $first->end->format( 'Y-m-d H:i:s' );
		$timezone = $first->start->getTimezone()->getName();

		update_post_meta( $post_id, 'gatherpress_is_all_day', $first->is_all_day );
		update_post_meta(
			$post_id,
			'gatherpress_datetime',
			wp_slash(
				(string) wp_json_encode(
					array(
						'dateTimeStart' => $start,
						'dateTimeEnd'   => $end,
						'timezone'      => $timezone,
					),
					JSON_UNESCAPED_SLASHES
				)
			)
		);

		$this->event->save_datetimes(
			array(
				'datetime_start' => $start,
				'datetime_end'   => $end,
				'timezone'       => $timezone,
			)
		);
	}

	/**
	 * Whether the event is published, so people may have seen its dates.
	 *
	 * @since TBD
	 *
	 * @return bool True for a published or private event.
	 */
	protected function is_published(): bool {
		// By ID, since the event's post object keeps the status it was read with.
		return in_array( get_post_status( $this->event->post->ID ?? 0 ), self::PUBLISHED_STATUSES, true );
	}

	/**
	 * The event's saved dates, read again, since the event's own copy can predate a write another save made.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The dates, as `Event::get_saved_datetime()` returns them.
	 */
	protected function saved_datetime(): array {
		$post_id = (int) ( $this->event->post->ID ?? 0 );

		// Without a post, a new `Event` would read the global one.
		return $post_id ? ( new Event( $post_id ) )->get_saved_datetime() : $this->event->get_saved_datetime();
	}
}
