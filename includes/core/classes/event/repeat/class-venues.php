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
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Index;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use WP_Error;
use WP_REST_Request;
use WP_Term;

/**
 * Class Venues.
 *
 * A repeat rule can hold its occurrences at another venue than the event's, such as
 * after a series moves. The rule names the venue's term by its slug. The event
 * also carries that term beside its own, so a list filtered by the venue finds
 * it, and its meta says which terms it only carries. Everywhere else those are
 * left out: an occurrence shows its rule's venue, and the event its own.
 *
 * @since TBD
 */
final class Venues {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Post meta key holding the slug of each venue term an event has only for its repeat rules, a row for each.
	 *
	 * @since TBD
	 * @var string
	 */
	const META_KEY = '_gatherpress_rule_venue';

	/**
	 * The term ID the occurrence index holds for a rule's venue that no longer exists.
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
	 * The slugs of venue terms about to be updated, by term ID.
	 *
	 * @since TBD
	 * @var array<int, string>
	 */
	protected array $slugs = array();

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
		add_filter( 'gatherpress_event_rules_written', array( $this, 'follow_rules' ), 10, 2 );
		add_action( 'pre_delete_term', array( $this, 'start_deleting' ) );
		add_action( 'delete_term', array( $this, 'stop_deleting' ) );
		add_action( 'created_term', array( $this, 'follow_created' ), 10, 3 );
		add_action( 'edit_terms', array( $this, 'note_slug' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'follow_slug' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ) );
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
		return $this->resolve(
			self::stored( $post_id ),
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
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The venue term's slug, or empty when the rule follows the event's venue.
	 */
	public function venue_of( int $post_id, string $recurrence_id ): string {
		if ( '' === $recurrence_id || ! self::rule_venues( $post_id ) ) {
			return '';
		}

		foreach ( ( new Event( $post_id ) )->rules()->all() as $rule ) {
			if ( $rule->find( $recurrence_id, $post_id, '' ) ) {
				return $rule->venue;
			}
		}

		return '';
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
	 * the schedule can still be saved.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event's post ID, or 0 for a post not created yet.
	 * @param string $slug    The venue term's slug, or empty for the event's venue.
	 *
	 * @return bool True if it can.
	 */
	public function is_allowed( int $post_id, string $slug ): bool {
		if ( '' === $slug || in_array( $slug, self::rule_venues( $post_id ), true ) ) {
			return true;
		}

		// The type of an event not created yet isn't known here, so its venue can be of any type.
		$taxonomies = $post_id ? array_filter( array( self::taxonomy_of( $post_id ) ) ) : self::taxonomies();
		$found      = array_filter(
			$taxonomies,
			static fn( string $taxonomy ): bool => get_term_by( 'slug', $slug, $taxonomy ) instanceof WP_Term
		);

		return $found && Venue_Setup::get_instance()->is_venue_term_slug( $slug );
	}

	/**
	 * The terms of the venues planned rules name, read again from the database.
	 *
	 * Another request can rename a venue after a schedule was checked. The IDs
	 * let `follow_planned()` find one renamed while the rules are written.
	 *
	 * @since TBD
	 *
	 * @param int                              $post_id The event's post ID.
	 * @param array<int, array<string, mixed>> $rows    The planned rules' rows.
	 *
	 * @return array<string, int>|null Term IDs by slug, or null if a rule can't have its venue any more.
	 */
	public function planned( int $post_id, array $rows ): ?array {
		$slugs = array_unique( array_filter( array_map( 'strval', array_column( $rows, 'venue' ) ) ) );
		$ids   = array();

		if ( $slugs ) {
			// This request has looked the terms up before, and would get the same answer from its cache.
			wp_cache_set_terms_last_changed();
		}

		foreach ( $slugs as $slug ) {
			if ( ! $this->is_allowed( $post_id, $slug ) ) {
				return null;
			}

			$term = $this->term( $post_id, $slug );

			// A deleted venue a rule keeps has no term.
			if ( $term ) {
				$ids[ $slug ] = $term->term_id;
			}
		}

		return $ids;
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
	 * Follow venues renamed while the rules that name them were being written.
	 *
	 * Runs once the rules are committed. A rename that looked for events before
	 * then missed this one, but had changed the term already, so it shows here.
	 *
	 * @since TBD
	 *
	 * @param int                $post_id The event's post ID.
	 * @param array<string, int> $planned Term IDs by slug, from `planned()`.
	 *
	 * @return void
	 */
	public function follow_planned( int $post_id, array $planned ): void {
		foreach ( $planned as $slug => $term_id ) {
			clean_term_cache( $term_id, self::taxonomy_of( $post_id ) );

			$term = get_term( $term_id );

			if ( $term instanceof WP_Term && $slug !== $term->slug ) {
				$this->rename( $post_id, $slug, $term->slug );
			}
		}
	}

	/**
	 * The venue term a repeat rule of an event names.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event's post ID.
	 * @param string $slug    The term's slug.
	 *
	 * @return WP_Term|null The term, or null without a slug or when the venue no longer exists.
	 */
	public function term( int $post_id, string $slug ): ?WP_Term {
		$taxonomy = '' === $slug ? '' : self::taxonomy_of( $post_id );
		$term     = '' === $taxonomy ? null : get_term_by( 'slug', $slug, $taxonomy );

		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * What the occurrence index holds for the venue of an occurrence's repeat rule.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return int The venue's term ID, 0 for the event's venue, or `MISSING` for one that no longer exists.
	 */
	public static function term_id( Occurrence $occurrence ): int {
		if ( '' === $occurrence->venue || '' === self::taxonomy_of( $occurrence->series_post_id ) ) {
			return 0;
		}

		$term = self::get_instance()->term( $occurrence->series_post_id, $occurrence->venue );

		return $term->term_id ?? self::MISSING;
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

		$ids = implode( ', ', array_map( 'intval', $term_ids ) );

		if ( '' === $ids ) {
			return array();
		}

		// An event that has a term without the meta row for it has it as its own venue.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IDs are integers, and few events have the meta.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT r.object_id
				FROM %i m
				INNER JOIN %i r ON r.object_id = m.post_id
				INNER JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id AND x.term_id IN ( {$ids} )
				INNER JOIN %i t ON t.term_id = x.term_id
				WHERE m.meta_key = %s
				GROUP BY r.object_id
				HAVING COUNT( DISTINCT t.term_id )
					= COUNT( DISTINCT CASE WHEN m.meta_value = t.slug THEN t.term_id END )",
				$wpdb->postmeta,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				self::META_KEY
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', $post_ids );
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
			$own    = self::venue_slugs(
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
	 * Hooked to `gatherpress_event_rules_written`, so it's undone with the write.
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
	 * Bring events back to a venue their rules name, when one is created again with the slug of a deleted one.
	 *
	 * Hooked to `created_term`. The occurrences show it at once, so lists have
	 * to find them there too.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int    $term_id  The term ID.
	 * @param int    $tt_id    The term taxonomy ID. Required by the hook's signature.
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return void
	 */
	public function follow_created( int $term_id, int $tt_id, string $taxonomy ): void {
		$term = in_array( $taxonomy, self::taxonomies(), true ) ? get_term( $term_id, $taxonomy ) : null;

		if ( ! $term instanceof WP_Term ) {
			return;
		}

		// By the rules themselves, since an event whose own venue it was too has no meta for it. The rows are
		// serialized, and this is how one holds its venue.
		$post_ids = get_posts(
			array(
				'post_type'        => get_post_types_by_support( Event::SUPPORT ),
				'post_status'      => array_keys( get_post_stati() ),
				'fields'           => 'ids',
				'posts_per_page'   => -1,
				'suppress_filters' => true,
				// phpcs:disable WordPress.DB.SlowDBQuery -- Few events have the meta, and venues are seldom created.
				'meta_key'         => Rules::META_KEY,
				'meta_value'       => trim( maybe_serialize( array( 'venue' => $term->slug ) ), 'a:1{}' ),
				'meta_compare'     => 'LIKE',
				// phpcs:enable WordPress.DB.SlowDBQuery
			)
		);

		foreach ( $post_ids as $post_id ) {
			if ( self::taxonomy_of( $post_id ) === $taxonomy ) {
				$this->carry( $post_id, $this->own( $post_id ) );
				// Without its rows the event is indexed in full, so past occurrences are at the venue again too.
				Index::get_instance()->delete( $post_id );
				Index::get_instance()->rebuild( $post_id );
			}
		}
	}

	/**
	 * Note a venue term's slug before it's updated.
	 *
	 * Hooked to `edit_terms`.
	 *
	 * @since TBD
	 *
	 * @param int    $term_id  The term ID.
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return void
	 */
	public function note_slug( int $term_id, string $taxonomy ): void {
		$term = in_array( $taxonomy, self::taxonomies(), true ) ? get_term( $term_id, $taxonomy ) : null;

		if ( $term instanceof WP_Term ) {
			$this->slugs[ $term_id ] = $term->slug;
		}
	}

	/**
	 * Give the rules of a venue's events its term's new slug.
	 *
	 * Hooked to `edited_term`. The term is renamed with its venue.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int    $term_id  The term ID.
	 * @param int    $tt_id    The term taxonomy ID. Required by the hook's signature.
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return void
	 */
	public function follow_slug( int $term_id, int $tt_id, string $taxonomy ): void {
		$before = $this->slugs[ $term_id ] ?? '';
		$term   = '' === $before ? null : get_term( $term_id, $taxonomy );

		unset( $this->slugs[ $term_id ] );

		if ( ! $term instanceof WP_Term || $before === $term->slug ) {
			return;
		}

		// An event has the terms of all of its rules' venues.
		$post_ids = get_objects_in_term( $term_id, $taxonomy );
		$post_ids = is_array( $post_ids ) ? array_map( 'intval', $post_ids ) : array();

		update_meta_cache( 'post', $post_ids );

		foreach ( $post_ids as $post_id ) {
			$this->rename( $post_id, $before, $term->slug );
		}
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
		$excluded = array();

		foreach ( $post_id ? self::carried( $post_id ) : array() as $slug ) {
			$excluded[] = $this->term( $post_id, $slug )->term_id ?? 0;
		}

		if ( $excluded ) {
			$prepared_args['exclude'] = array_merge(
				wp_parse_id_list( $prepared_args['exclude'] ?? array() ),
				$excluded
			);
		}

		return $prepared_args;
	}

	/**
	 * An event's stored terms as one of its occurrences, or the event itself, has them.
	 *
	 * A rule's venue replaces the event's. The term for an online event stays.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[] $terms   The event's terms, as stored.
	 * @param int       $post_id The event's post ID.
	 * @param string    $venue   The slug of the venue term the occurrence's rule sets, or empty for the event's.
	 *
	 * @return WP_Term[] The terms.
	 */
	protected function resolve( array $terms, int $post_id, string $venue ): array {
		$carried = self::carried( $post_id );
		$setup   = Venue_Setup::get_instance();
		$kept    = array_filter(
			$terms,
			static fn( WP_Term $term ): bool => '' === $venue
				? ! in_array( $term->slug, $carried, true )
				: ! $setup->is_venue_term_slug( $term->slug )
		);
		$term    = $this->term( $post_id, $venue );

		return array_values( $term ? array_merge( array( $term ), $kept ) : $kept );
	}

	/**
	 * Give an event's rules, and the meta that marks their terms, a venue's new slug.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event's post ID.
	 * @param string $before  The slug the venue had.
	 * @param string $after   The slug it has.
	 *
	 * @return void
	 */
	protected function rename( int $post_id, string $before, string $after ): void {
		if ( in_array( $before, self::rule_venues( $post_id ), true ) ) {
			( new Event( $post_id ) )->rules()->rename_venue( $before, $after );
		}

		if ( in_array( $before, self::carried( $post_id ), true ) ) {
			update_post_meta( $post_id, self::META_KEY, $after, $before );
		}
	}

	/**
	 * Give an event the terms of its rules' venues that aren't its own, and take off those no rule has any more.
	 *
	 * The meta also names a venue that was deleted, for as long as a rule does.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param string[] $own     The slugs of the event's own venue terms.
	 *
	 * @return bool False if any of it couldn't be written.
	 */
	protected function carry( int $post_id, array $own ): bool {
		$taxonomy = self::taxonomy_of( $post_id );
		$before   = self::carried( $post_id );
		$venues   = array_values( array_diff( self::rule_venues( $post_id ), $own ) );
		$ids      = array();
		$removed  = array();

		foreach ( $venues as $slug ) {
			$term = $this->term( $post_id, $slug );

			if ( $term ) {
				$ids[] = $term->term_id;
			}
		}

		// By ID, and only those the event has, since the term of a deleted venue is already gone.
		foreach ( self::stored( $post_id ) as $term ) {
			if ( in_array( $term->slug, array_diff( $before, $venues, $own ), true ) ) {
				$removed[] = $term->term_id;
			}
		}

		$this->changed[ $post_id ] = array_merge( $this->changed[ $post_id ] ?? array(), $ids, $removed );

		$gone          = array_diff( $before, $venues );
		$is_written    = true;
		$this->writing = true;

		try {
			// The meta covers a term for as long as the event has it, so it's never read as the event's own.
			foreach ( array_diff( $venues, $before ) as $slug ) {
				$is_written = add_post_meta( $post_id, self::META_KEY, $slug ) && $is_written;
			}

			if ( $is_written ) {
				wp_set_object_terms( $post_id, $ids, $taxonomy, true );
				wp_remove_object_terms( $post_id, $removed, $taxonomy );

				// Read back, since core doesn't report a term it couldn't insert or delete.
				$stored     = array_column( self::stored( $post_id ), 'term_id' );
				$is_written = ! array_diff( $ids, $stored ) && ! array_intersect( $removed, $stored );
			}

			// Kept for a term that is still there, which would otherwise be the event's own.
			foreach ( $is_written ? $gone : array() as $slug ) {
				$is_written = delete_post_meta( $post_id, self::META_KEY, $slug ) && $is_written;
			}
		} finally {
			$this->writing = false;
		}

		return $is_written;
	}

	/**
	 * The slugs of an event's own venue terms: those stored that it doesn't only carry.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string[] The slugs.
	 */
	protected function own( int $post_id ): array {
		return array_values( array_diff( self::venue_slugs( self::stored( $post_id ) ), self::carried( $post_id ) ) );
	}

	/**
	 * The slugs of the terms that are venues, unlike the one for an online event.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[] $terms The terms.
	 *
	 * @return string[] The slugs.
	 */
	protected static function venue_slugs( array $terms ): array {
		return array_values(
			array_filter(
				array_map( static fn( WP_Term $term ): string => $term->slug, $terms ),
				array( Venue_Setup::get_instance(), 'is_venue_term_slug' )
			)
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
	 * The slugs of the venue terms an event has only for its repeat rules.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string[] The slugs.
	 */
	protected static function carried( int $post_id ): array {
		return array_map( 'strval', (array) get_post_meta( $post_id, self::META_KEY, false ) );
	}

	/**
	 * The slugs of the venues an event's repeat rules set, each once.
	 *
	 * Read from the rows without building the rules, as every read of an event's
	 * terms asks.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID, or 0 for a post not created yet.
	 *
	 * @return string[] The slugs.
	 */
	protected static function rule_venues( int $post_id ): array {
		$venues = array();

		foreach ( $post_id ? (array) get_post_meta( $post_id, Rules::META_KEY, false ) : array() as $row ) {
			$venue = is_array( $row ) ? ( $row['venue'] ?? '' ) : '';

			if ( is_string( $venue ) && '' !== $venue ) {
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
		$post_type = (string) get_post_type( $post_id );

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
