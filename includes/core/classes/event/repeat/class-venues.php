<?php
/**
 * The venues an event's repeat rules set.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Core\Venue\Visibility;
use WP_Error;
use WP_REST_Request;
use WP_Term;

/**
 * Class Venues.
 *
 * A repeat rule can hold its occurrences at another venue than the event's, such as
 * after a series moves. The rule names the venue's term by its ID, so renaming,
 * trashing or restoring a venue leaves its events alone, however many it has. The
 * event also carries that term beside its own, so a list filtered by the venue
 * finds it, and its meta says which terms it only carries. Everywhere else those
 * are left out: an occurrence shows its rule's venue, and the event its own.
 *
 * @since TBD
 */
final class Venues {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Post meta key holding the ID of each venue term an event has only for its repeat rules, a row for each.
	 *
	 * @since TBD
	 * @var string
	 */
	const META_KEY = '_gatherpress_rule_venue';

	/**
	 * What an import gives a rule whose venue isn't on this site, so it isn't taken for the event's venue.
	 *
	 * @since TBD
	 * @var int
	 */
	const MISSING = -1;

	/**
	 * Whether this class is writing an event's terms itself.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $writing = false;

	/**
	 * Whether a term is being deleted, which core takes off each event by setting the terms left.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $deleting = false;

	/**
	 * The venues found for each event's occurrences, with the rule rows they were found in, by post ID.
	 *
	 * @since TBD
	 * @var array<int, array{rows: mixed, venues: array<string, int>}>
	 */
	protected array $found = array();

	/**
	 * The venue terms this request gave each event or took off it, by post ID.
	 *
	 * @since TBD
	 * @var array<int, int[]>
	 */
	protected array $changed = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the hooks that show each occurrence's venue, and keep the event's terms in step with its rules.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Before an occurrence's own terms replace these at 10.
		add_filter( 'get_the_terms', array( $this, 'terms' ), 9, 3 );
		add_action( 'set_object_terms', array( $this, 'keep_carried' ), 10, 4 );
		add_filter( 'gatherpress_event_rules_write_result', array( $this, 'follow_rules' ), 10, 2 );
		add_action( 'pre_delete_term', array( $this, 'start_deleting' ) );
		add_action( 'delete_term', array( $this, 'stop_deleting' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ) );
		add_filter( 'wxr_export_skip_postmeta', array( $this, 'export' ), 10, 3 );
	}

	/**
	 * Leave the carried terms out of each venue taxonomy's list of one event's terms.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_rest_hooks(): void {
		foreach ( self::taxonomies() as $taxonomy ) {
			add_filter( "rest_{$taxonomy}_query", array( $this, 'exclude_carried' ), 10, 2 );
		}
	}

	/**
	 * Show an occurrence at its rule's venue, and an event only at its own.
	 *
	 * Hooked to `get_the_terms`.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[]|WP_Error|false $terms    The terms.
	 * @param int                      $post_id  The post ID.
	 * @param string                   $taxonomy The taxonomy.
	 *
	 * @return WP_Term[]|WP_Error|false The terms.
	 */
	public function terms( array|WP_Error|false $terms, int $post_id, string $taxonomy ): array|WP_Error|false {
		if ( is_wp_error( $terms ) || ! $this->has_venues( $post_id, $taxonomy ) ) {
			return $terms;
		}

		$occurrence = Current::get_instance()->get( $post_id );

		return $this->resolve(
			$terms ? $terms : array(),
			$post_id,
			$this->venue_of( $post_id, $occurrence['recurrence_id'] ?? '' )
		);
	}

	/**
	 * The venue terms one of an event's occurrences has when it sets none itself.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return WP_Term[] The terms.
	 */
	public function terms_of( int $post_id, string $recurrence_id ): array {
		// A list has read its events' terms already.
		$terms = get_object_term_cache( $post_id, self::taxonomy_of( $post_id ) );

		return $this->resolve(
			is_array( $terms ) ? $terms : self::stored( $post_id ),
			$post_id,
			$this->venue_of( $post_id, $recurrence_id )
		);
	}

	/**
	 * The IDs of the terms one of an event's occurrences has in a taxonomy when it sets none itself, sorted.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID, in either case, as an override's slug has it.
	 * @param string $taxonomy      The taxonomy.
	 *
	 * @return int[] The term IDs: the event's, or for a venue those its repeat rule gives the occurrence.
	 */
	public function term_ids_of( int $post_id, string $recurrence_id, string $taxonomy ): array {
		$terms = $this->has_venues( $post_id, $taxonomy )
			? $this->terms_of( $post_id, strtoupper( $recurrence_id ) )
			: wp_get_object_terms( $post_id, $taxonomy );
		$ids   = is_array( $terms ) ? array_map( static fn( WP_Term $term ): int => $term->term_id, $terms ) : array();

		sort( $ids );

		return $ids;
	}

	/**
	 * The venue the repeat rule of an event's occurrence sets.
	 *
	 * Kept for as long as the event's rules stay the same, since a page asks for
	 * an occurrence's terms many times.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return int The venue's term ID, or 0 when the rule follows the event's venue.
	 */
	public function venue_of( int $post_id, string $recurrence_id ): int {
		if ( '' === $recurrence_id || ! self::rule_venues( $post_id ) ) {
			return 0;
		}

		$rows = get_post_meta( $post_id, Rules::META_KEY, false );

		if ( ( $this->found[ $post_id ]['rows'] ?? null ) !== $rows ) {
			$this->found[ $post_id ] = array(
				'rows'   => $rows,
				'venues' => array(),
			);
		}

		$this->found[ $post_id ]['venues'][ $recurrence_id ] ??= $this->find_venue( $post_id, $recurrence_id );

		return $this->found[ $post_id ]['venues'][ $recurrence_id ];
	}

	/**
	 * Whether a taxonomy is an event's venue taxonomy, and its repeat rules set venues in it.
	 *
	 * Also while the event still carries a venue none of its rules has any more.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event's post ID.
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return bool True if they do.
	 */
	public function has_venues( int $post_id, string $taxonomy ): bool {
		return self::taxonomy_of( $post_id ) === $taxonomy
			&& ( self::rule_venues( $post_id ) || self::carried( $post_id ) );
	}

	/**
	 * Whether a repeat rule of an event can have a venue.
	 *
	 * One the event's rules already have is allowed even once it's deleted, so
	 * the schedule can still be saved. One the current user can't open isn't, since
	 * the schedule would tell them its name.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID, or 0 for a post not created yet.
	 * @param int $term_id The venue's term ID, or 0 for the event's venue.
	 *
	 * @return bool True if it can.
	 */
	public function is_allowed( int $post_id, int $term_id ): bool {
		if ( 0 === $term_id || in_array( $term_id, self::rule_venues( $post_id ), true ) ) {
			return true;
		}

		// The type of an event not created yet isn't known here, so its venue can be of any type.
		$taxonomies = $post_id ? array( self::taxonomy_of( $post_id ) ) : self::taxonomies();
		$term       = get_term( $term_id );

		return $term instanceof WP_Term
			&& in_array( $term->taxonomy, $taxonomies, true )
			&& Venue_Setup::get_instance()->is_venue_term_slug( $term->slug )
			&& ! Visibility::get_instance()->is_venue_term_hidden_from_viewer( $term );
	}

	/**
	 * Drop the cached terms and counts of a schedule change that was undone.
	 *
	 * They were read back before the change was undone, so a persistent object
	 * cache would keep saying the event has them.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return void
	 */
	public function forget_undone( int $post_id ): void {
		$term_ids = $this->changed[ $post_id ] ?? array();

		unset( $this->changed[ $post_id ] );

		if ( $term_ids ) {
			clean_term_cache( $term_ids, self::taxonomy_of( $post_id ) );
		}
	}

	/**
	 * The venue term a repeat rule of an event names.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 * @param int $term_id The term's ID.
	 *
	 * @return WP_Term|null The term, or null without an ID or when the venue no longer exists.
	 */
	public function term( int $post_id, int $term_id ): ?WP_Term {
		$term = 0 < $term_id ? get_term( $term_id ) : null;

		return $term instanceof WP_Term && self::taxonomy_of( $post_id ) === $term->taxonomy ? $term : null;
	}

	/**
	 * The events that have any of some venue terms only for their repeat rules, and none as their own.
	 *
	 * @since TBD
	 *
	 * @param int[] $term_ids The venue terms' IDs.
	 *
	 * @return int[] The events' post IDs.
	 */
	public static function only_carrying( array $term_ids ): array {
		global $wpdb;

		if ( ! $term_ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared in the method.
		return array_map( 'intval', $wpdb->get_col( self::only_carrying_sql( $term_ids ) ) );
	}

	/**
	 * SQL for the IDs of the events `only_carrying()` finds, to use inside a list's query.
	 *
	 * Starts from the meta, which only events with a rule at another venue have,
	 * rather than from the venue's terms, which every event there has.
	 *
	 * @since TBD
	 *
	 * @param int[] $term_ids The venue terms' IDs, at least one.
	 *
	 * @return string The query.
	 */
	public static function only_carrying_sql( array $term_ids ): string {
		global $wpdb;

		$term_ids = array_map( 'intval', $term_ids );
		$ids      = implode( ', ', $term_ids );
		// Quoted, as meta values are strings.
		$values = "'" . implode( "', '", $term_ids ) . "'";

		// An event that has more of the terms than its meta names has one of them as its own venue.
		return $wpdb->prepare(
			'SELECT m.post_id FROM %i m WHERE m.meta_key = %s',
			$wpdb->postmeta,
			self::META_KEY
		)
			. " AND m.meta_value IN ( {$values} ) GROUP BY m.post_id HAVING COUNT( DISTINCT m.meta_value ) >= ( "
			. $wpdb->prepare(
				'SELECT COUNT(*) FROM %i r INNER JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy
			)
			. " WHERE r.object_id = m.post_id AND x.term_id IN ( {$ids} ) )";
	}

	/**
	 * Keep an event's rules' venues when its venue is set, which replaces every term it has.
	 *
	 * Hooked to `set_object_terms`. The terms set are the event's own. One it
	 * carried until now becomes its own when it is set by itself, as the
	 * editor does. Beside another venue, it is still carried, as when the terms
	 * are read and written back. When a term is deleted, the ones left are
	 * already right, and carrying it again here would keep it on the event.
	 *
	 * @since TBD
	 *
	 * @param int               $object_id The post ID.
	 * @param array<int|string> $terms     The terms as they were passed. Required by the hook's signature.
	 * @param array<int|string> $tt_ids    The term taxonomy IDs now set.
	 * @param string            $taxonomy  The taxonomy.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @return void
	 */
	public function keep_carried( int $object_id, array $terms, array $tt_ids, string $taxonomy ): void {
		if ( $this->writing || $this->deleting || ! $this->has_venues( $object_id, $taxonomy ) ) {
			return;
		}

		$own = $this->own( $object_id );

		if ( ! $own ) {
			$tt_ids = array_map( 'intval', $tt_ids );
			$own    = self::venue_ids(
				array_filter(
					self::stored( $object_id ),
					static fn( WP_Term $term ): bool => in_array( $term->term_taxonomy_id, $tt_ids, true )
				)
			);
		}

		$this->carry( $object_id, $own );
	}

	/**
	 * Carry the venues of an event's rules once they're written.
	 *
	 * Hooked to `gatherpress_event_rules_write_result`, so it's undone with the write.
	 *
	 * @since TBD
	 *
	 * @param mixed $carried Whether everything so far followed the write.
	 * @param int   $post_id The event's post ID.
	 *
	 * @return mixed False when the terms couldn't be written, which undoes the write, otherwise `$carried` unchanged.
	 */
	public function follow_rules( mixed $carried, int $post_id ): mixed {
		$taxonomy = self::taxonomy_of( $post_id );

		$is_written = '' === $taxonomy
			|| ! $this->has_venues( $post_id, $taxonomy )
			|| $this->carry( $post_id, $this->own( $post_id ) );

		return $is_written ? $carried : false;
	}

	/**
	 * Note that a term is being deleted, so the terms core then sets aren't taken for the event's own.
	 *
	 * Hooked to `pre_delete_term`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function start_deleting(): void {
		$this->deleting = true;
	}

	/**
	 * Note that the term is deleted.
	 *
	 * Hooked to `delete_term`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function stop_deleting(): void {
		$this->deleting = false;
	}

	/**
	 * Leave the terms an event only carries out of a REST list of its venue terms.
	 *
	 * Hooked to `rest_{taxonomy}_query`. `/wp/v2/<venue taxonomy>?post=<id>` reads
	 * the terms as stored, and the editor takes the first for the event's venue.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $prepared_args The term query arguments.
	 * @param WP_REST_Request      $request       The terms request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> The arguments.
	 */
	public function exclude_carried( array $prepared_args, WP_REST_Request $request ): array {
		$post_id  = (int) $request->get_param( 'post' );
		$excluded = $post_id ? self::carried( $post_id ) : array();

		if ( $excluded ) {
			$prepared_args['exclude'] = array_merge(
				wp_parse_id_list( $prepared_args['exclude'] ?? array() ),
				$excluded
			);
		}

		return $prepared_args;
	}

	/**
	 * Name venues by their slugs in an export, since the same venue has another ID on another site.
	 *
	 * Hooked to `wxr_export_skip_postmeta`. The filter is given the row before
	 * it's written, and an object, so changing it changes the file.
	 *
	 * @since TBD
	 *
	 * @param mixed  $skip     Whether to leave the row out. Passed on as it is.
	 * @param string $meta_key The row's key.
	 * @param object $meta     The row, with its `meta_value` as stored.
	 * @phpstan-param \stdClass $meta
	 *
	 * @return mixed `$skip`, unchanged.
	 */
	public function export( mixed $skip, string $meta_key, object $meta ): mixed {
		if ( ! in_array( $meta_key, array( Rules::META_KEY, self::META_KEY ), true ) ) {
			return $skip;
		}

		$value = maybe_unserialize( $meta->meta_value );
		$name  = static function ( mixed $term_id ): string {
			$term = get_term( (int) $term_id );

			return $term instanceof WP_Term ? $term->slug : (string) self::MISSING;
		};

		if ( is_array( $value ) && isset( $value['venue'] ) ) {
			$value['venue']   = $name( $value['venue'] );
			$meta->meta_value = maybe_serialize( $value );
		} elseif ( self::META_KEY === $meta_key ) {
			$meta->meta_value = $name( $value );
		}

		return $skip;
	}

	/**
	 * The ID on this site of the venue an imported row names by its slug.
	 *
	 * Sanitizes both meta keys. Everything else saves an ID, which is left as it
	 * is. The importer adds an event's terms before its meta.
	 *
	 * @since TBD
	 *
	 * @param mixed  $value     A repeat rule's row, or the venue of a row of `META_KEY`.
	 * @param string $meta_key  The meta key. Required by the filter's signature.
	 * @param string $type      The object type. Required by the filter's signature.
	 * @param string $post_type The event's post type.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @return mixed The value, with the venue's term ID, or `MISSING` for a venue this site doesn't have.
	 */
	public static function sanitize( mixed $value, string $meta_key, string $type, string $post_type ): mixed {
		$slug = is_array( $value ) ? ( $value['venue'] ?? null ) : $value;

		if ( ! is_string( $slug ) ) {
			return $value;
		}

		// Meta is read back as a string, so a plugin that copies an event's meta saves an ID as one. A venue's slug
		// starts with an underscore.
		$term    = is_numeric( $slug ) ? null : get_term_by( 'slug', $slug, self::taxonomy_for( $post_type ) );
		$missing = is_numeric( $slug ) ? (int) $slug : self::MISSING;
		$term_id = $term instanceof WP_Term ? $term->term_id : $missing;

		return is_array( $value ) ? array_merge( $value, array( 'venue' => $term_id ) ) : $term_id;
	}

	/**
	 * Find the venue the repeat rule of an event's occurrence sets, for `venue_of()`.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return int The venue's term ID, or 0 when the rule follows the event's venue or there is no such occurrence.
	 */
	protected function find_venue( int $post_id, string $recurrence_id ): int {
		foreach ( ( new Event( $post_id ) )->rules()->all() as $rule ) {
			if ( $rule->find( $recurrence_id, $post_id, '' ) ) {
				return $rule->venue;
			}
		}

		return 0;
	}

	/**
	 * An event's stored terms as one of its occurrences, or the event itself, has them.
	 *
	 * A rule's venue replaces the event's. The term for an online event stays. The
	 * event has the term of each of its rules' venues, so one it doesn't have was
	 * deleted, and a list filtered by it wouldn't find the event either.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[] $terms   The event's terms, as stored.
	 * @param int       $post_id The event's post ID.
	 * @param int       $venue   The ID of the venue term the occurrence's rule sets, or 0 for the event's.
	 *
	 * @return WP_Term[] The terms.
	 */
	protected function resolve( array $terms, int $post_id, int $venue ): array {
		$carried = self::carried( $post_id );
		$setup   = Venue_Setup::get_instance();
		$first   = array();
		$kept    = array();

		foreach ( $terms as $term ) {
			if ( $venue === $term->term_id ) {
				$first[] = $term;
				continue;
			}

			$is_kept = $venue
				? ! $setup->is_venue_term_slug( $term->slug )
				: ! in_array( $term->term_id, $carried, true );

			if ( $is_kept ) {
				$kept[] = $term;
			}
		}

		return array_merge( $first, $kept );
	}

	/**
	 * Give an event the terms of its rules' venues that aren't its own, and take off those no rule has any more.
	 *
	 * @since TBD
	 *
	 * @param int   $post_id The event's post ID.
	 * @param int[] $own     The IDs of the event's own venue terms.
	 *
	 * @return bool False if any of it couldn't be written.
	 */
	protected function carry( int $post_id, array $own ): bool {
		$taxonomy = self::taxonomy_of( $post_id );
		$before   = self::carried( $post_id );
		// A rule can still name a venue that was deleted.
		$venues = array_filter(
			array_diff( self::rule_venues( $post_id ), $own ),
			fn( int $term_id ): bool => null !== $this->term( $post_id, $term_id )
		);
		$gone   = array_diff( $before, $venues );
		// Only those the event has, since the term of a deleted venue is already gone.
		$removed = array_intersect( array_diff( $gone, $own ), array_column( self::stored( $post_id ), 'term_id' ) );

		$this->changed[ $post_id ] = array_merge( $this->changed[ $post_id ] ?? array(), $venues, $removed );

		$is_written    = true;
		$this->writing = true;

		try {
			// The meta covers a term for as long as the event has it, so it's never read as the event's own.
			foreach ( array_diff( $venues, $before ) as $term_id ) {
				$is_written = add_post_meta( $post_id, self::META_KEY, $term_id ) && $is_written;
			}

			if ( $is_written ) {
				wp_set_object_terms( $post_id, $venues, $taxonomy, true );
				wp_remove_object_terms( $post_id, $removed, $taxonomy );

				// Read back, since core doesn't report a term it couldn't insert or delete.
				$stored     = array_column( self::stored( $post_id ), 'term_id' );
				$is_written = ! array_diff( $venues, $stored ) && ! array_intersect( $removed, $stored );
			}

			// Kept for a term that is still there, which would otherwise be the event's own.
			foreach ( $is_written ? $gone : array() as $term_id ) {
				$is_written = delete_post_meta( $post_id, self::META_KEY, $term_id ) && $is_written;
			}
		} finally {
			$this->writing = false;
		}

		return $is_written;
	}

	/**
	 * The IDs of an event's own venue terms: those stored that it doesn't only carry.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return int[] The term IDs.
	 */
	protected function own( int $post_id ): array {
		return array_values( array_diff( self::venue_ids( self::stored( $post_id ) ), self::carried( $post_id ) ) );
	}

	/**
	 * The IDs of the terms that are venues, unlike the one for an online event.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[] $terms The terms.
	 *
	 * @return int[] The term IDs.
	 */
	protected static function venue_ids( array $terms ): array {
		$setup = Venue_Setup::get_instance();

		return array_column(
			array_filter( $terms, static fn( WP_Term $term ): bool => $setup->is_venue_term_slug( $term->slug ) ),
			'term_id'
		);
	}

	/**
	 * An event's venue terms as they are stored.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return WP_Term[] The terms.
	 */
	protected static function stored( int $post_id ): array {
		$terms = wp_get_object_terms( $post_id, self::taxonomy_of( $post_id ) );

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * The IDs of the venue terms an event has only for its repeat rules.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return int[] The term IDs.
	 */
	protected static function carried( int $post_id ): array {
		return array_map( 'intval', (array) get_post_meta( $post_id, self::META_KEY, false ) );
	}

	/**
	 * The IDs of the venue terms an event's repeat rules set, each once.
	 *
	 * Read from the rows without building the rules, as every read of an event's
	 * terms asks.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID, or 0 for a post not created yet.
	 *
	 * @return int[] The term IDs.
	 */
	protected static function rule_venues( int $post_id ): array {
		$venues = array();

		foreach ( $post_id ? (array) get_post_meta( $post_id, Rules::META_KEY, false ) : array() as $row ) {
			$venue = is_array( $row ) ? ( $row['venue'] ?? 0 ) : 0;

			if ( is_int( $venue ) && 0 !== $venue ) {
				$venues[ $venue ] = $venue;
			}
		}

		return array_values( $venues );
	}

	/**
	 * The taxonomy an event's venues are in.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string The taxonomy, or empty for a post that isn't an event with a venue.
	 */
	protected static function taxonomy_of( int $post_id ): string {
		return self::taxonomy_for( (string) get_post_type( $post_id ) );
	}

	/**
	 * The taxonomy the venues of an event type are in.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The post type.
	 *
	 * @return string The taxonomy, or empty for a type that isn't an event with a venue.
	 */
	protected static function taxonomy_for( string $post_type ): string {
		return post_type_supports( $post_type, Event::SUPPORT )
			&& post_type_supports( $post_type, Venue::ASSIGNMENT_SUPPORT )
				? Venue_Setup::get_instance()->taxonomy_for_event_post_type( $post_type )
				: '';
	}

	/**
	 * The taxonomies venues are in, one for each venue post type, also one that no event type uses.
	 *
	 * @since TBD
	 *
	 * @return string[] The taxonomies.
	 */
	public static function taxonomies(): array {
		return array_map(
			array( Venue_Setup::get_instance(), 'get_taxonomy' ),
			array_values( get_post_types_by_support( Venue::SUPPORT ) )
		);
	}
}
