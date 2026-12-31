<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Venues.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Editor;
use GatherPress\Core\Event\Occurrence\Index;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Fields;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Repeat\Venues;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/**
 * Class Test_Venues.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Venues
 */
class Test_Venues extends Base {

	/**
	 * An occurrence of the first rule, which follows the event's venue.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIRST = '20990105T190000';

	/**
	 * An occurrence of the second rule, which has a venue of its own.
	 *
	 * @since TBD
	 * @var string
	 */
	const SECOND = '20990202T190000';

	/**
	 * The venue taxonomy.
	 *
	 * @since TBD
	 * @var string
	 */
	const TAXONOMY = '_gatherpress_venue';

	/**
	 * Create a venue.
	 *
	 * @since TBD
	 *
	 * @param string $name The venue's slug, and its title.
	 *
	 * @return WP_Term The venue's term.
	 */
	protected function venue( string $name ): WP_Term {
		$this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $name,
				'post_name'   => $name,
			)
		);

		return get_term_by( 'slug', "_{$name}", self::TAXONOMY );
	}

	/**
	 * A venue's term ID.
	 *
	 * @since TBD
	 *
	 * @param string $slug The term's slug, or empty for none.
	 *
	 * @return int The ID, or 0 without a term.
	 */
	protected function id( string $slug ): int {
		$term = '' === $slug ? null : get_term_by( 'slug', $slug, self::TAXONOMY );

		return $term->term_id ?? 0;
	}

	/**
	 * The rows of a weekly schedule that moves to another venue in February.
	 *
	 * @since TBD
	 *
	 * @param string $venue The second rule's venue slug, or empty for the event's venue.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	protected function rows( string $venue ): array {
		$row = array(
			'starts_on' => '2099-01-05',
			'ends_on'   => '2099-02-01',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
			'times'     => array( '19:00' ),
			'timezone'  => 'UTC',
			'duration'  => 60,
		);

		return array(
			$row,
			array_merge(
				$row,
				array(
					'starts_on' => '2099-02-02',
					'ends_on'   => null,
					'venue'     => $this->id( $venue ),
				)
			),
		);
	}

	/**
	 * Create an event held at the hall, whose schedule moves to another venue.
	 *
	 * @since TBD
	 *
	 * @param string $venue The second rule's venue slug.
	 *
	 * @return int The post ID.
	 */
	protected function series( string $venue = '_park' ): int {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_object_terms( $post_id, '_hall', self::TAXONOMY );
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $this->rows( $venue ) ) );

		return $post_id;
	}

	/**
	 * The slugs of an event's stored venue terms.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string[] The slugs, sorted.
	 */
	protected function stored( int $post_id ): array {
		return wp_get_object_terms(
			$post_id,
			self::TAXONOMY,
			array(
				'fields'  => 'slugs',
				'orderby' => 'slug',
			)
		);
	}

	/**
	 * The slugs of the terms an event only carries for its rules.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string[] The slugs.
	 */
	protected function carried( int $post_id ): array {
		return array_map(
			static fn( string $term_id ): string => get_term( (int) $term_id )->slug ?? 'deleted',
			get_post_meta( $post_id, Venues::META_KEY, false )
		);
	}

	/**
	 * The slugs of terms.
	 *
	 * @since TBD
	 *
	 * @param WP_Term[]|false $terms The terms.
	 *
	 * @return string[] The slugs.
	 */
	protected function slugs( $terms ): array {
		return $terms ? wp_list_pluck( $terms, 'slug' ) : array();
	}

	/**
	 * The slugs of the venue terms an event has while one of its occurrences is shown.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string[] The slugs.
	 */
	protected function shown( int $post_id, string $recurrence_id ): array {
		return Current::get_instance()->with(
			$post_id,
			( new Event( $post_id ) )->occurrences()->find( $recurrence_id ),
			fn(): array => $this->slugs( get_the_terms( $post_id, self::TAXONOMY ) )
		);
	}

	/**
	 * The hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Venues::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'get_the_terms',
					'priority' => 9,
					'callback' => array( $instance, 'terms' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'set_object_terms',
					'priority' => 10,
					'callback' => array( $instance, 'keep_carried' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'gatherpress_event_rules_write_result',
					'priority' => 10,
					'callback' => array( $instance, 'follow_rules' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'pre_delete_term',
					'priority' => 10,
					'callback' => array( $instance, 'start_deleting' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'delete_term',
					'priority' => 10,
					'callback' => array( $instance, 'stop_deleting' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wxr_export_skip_postmeta',
					'priority' => 10,
					'callback' => array( $instance, 'export' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'rest_api_init',
					'priority' => 10,
					'callback' => array( $instance, 'register_rest_hooks' ),
				),
			),
			$instance
		);
	}

	/**
	 * The event shows its own venue, and each occurrence its rule's, beside an online event's term.
	 *
	 * @since TBD
	 *
	 * @covers ::terms
	 * @covers ::terms_of
	 * @covers ::venue_of
	 * @covers ::find_venue
	 * @covers ::has_venues
	 * @covers ::resolve
	 *
	 * @return void
	 */
	public function test_terms_follow_the_occurrence(): void {
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$venues  = Venues::get_instance();

		$this->assertSame( array( '_hall', '_park' ), $this->stored( $post_id ), 'Carried for venue lists.' );
		$this->assertSame( array( '_hall' ), $this->slugs( get_the_terms( $post_id, self::TAXONOMY ) ) );

		$this->assertSame( array( '_park' ), $this->shown( $post_id, self::SECOND ) );
		$this->assertSame( array( '_hall' ), $this->shown( $post_id, self::FIRST ) );

		wp_set_object_terms( $post_id, Venue_Setup::ONLINE_EVENT_TERM_SLUG, self::TAXONOMY, true );
		$this->assertSame(
			array( '_park', Venue_Setup::ONLINE_EVENT_TERM_SLUG ),
			$this->slugs( $venues->terms_of( $post_id, self::SECOND ) ),
			'Still online too.'
		);
		$this->assertSame( 0, $venues->venue_of( $post_id, '' ) );
		$this->assertSame( 0, $venues->venue_of( $post_id, '20990106T190000' ), 'Not an occurrence.' );
		$this->assertSame( 0, $venues->venue_of( $post_id, self::FIRST ) );
		$this->assertSame( $park->term_id, $venues->venue_of( $post_id, self::SECOND ) );

		$error = new WP_Error( 'invalid' );
		$this->assertSame( $error, $venues->terms( $error, $post_id, self::TAXONOMY ) );
		$this->assertFalse( $venues->terms( false, $post_id, 'category' ), 'Another taxonomy.' );
		$this->assertSame( array(), $venues->terms( false, $post_id, self::TAXONOMY ) );

		$cafe = $this->venue( 'cafe' );
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $this->rows( '_cafe' ) ) );
		$this->assertSame( $cafe->term_id, $venues->venue_of( $post_id, self::SECOND ), 'Its rules changed.' );
	}

	/**
	 * An override's own venue is shown before its rule's.
	 *
	 * @since TBD
	 *
	 * @covers ::terms
	 * @covers ::term_ids_of
	 *
	 * @return void
	 */
	public function test_override_venue_comes_first(): void {
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );
		$cafe = $this->venue( 'cafe' );

		$post_id     = $this->series();
		$override_id = Overrides::get_instance()->save( $post_id, self::SECOND, Overrides::STATUS );

		$this->assertSame( array( '_park' ), $this->shown( $post_id, self::SECOND ) );
		$this->assertSame(
			array( $park->term_id ),
			Venues::get_instance()->term_ids_of( $post_id, strtolower( self::SECOND ), self::TAXONOMY ),
			"An override's slug is in lowercase."
		);
		$this->assertSame( array(), Venues::get_instance()->term_ids_of( $post_id, self::SECOND, 'post_tag' ) );
		$this->assertSame( array(), Venues::get_instance()->term_ids_of( $post_id, self::SECOND, 'missing' ) );

		wp_set_object_terms( $override_id, $cafe->term_id, self::TAXONOMY );
		$this->assertSame( array( '_cafe' ), $this->shown( $post_id, self::SECOND ) );
	}

	/**
	 * Setting the event's venue keeps its rules' venues, and one set by itself becomes the event's own.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_carried
	 * @covers ::carry
	 * @covers ::own
	 * @covers ::venue_ids
	 * @covers ::stored
	 * @covers ::carried
	 *
	 * @return void
	 */
	public function test_setting_the_events_venue(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );
		$this->venue( 'cafe' );

		$post_id = $this->series();

		$this->assertSame( array( '_park' ), $this->carried( $post_id ) );

		wp_set_object_terms( $post_id, '_cafe', self::TAXONOMY );
		$this->assertSame( array( '_cafe', '_park' ), $this->stored( $post_id ) );
		$this->assertSame( array( '_park' ), $this->carried( $post_id ) );

		wp_set_object_terms( $post_id, array(), self::TAXONOMY );
		$this->assertSame( array( '_park' ), $this->stored( $post_id ) );
		$this->assertSame( array( '_park' ), $this->carried( $post_id ), 'Without a venue of its own.' );
		$this->assertFalse( get_the_terms( $post_id, self::TAXONOMY ) );

		wp_set_object_terms( $post_id, '_park', self::TAXONOMY );
		$this->assertSame( array( '_park' ), $this->stored( $post_id ) );
		$this->assertSame( array(), $this->carried( $post_id ), "Now the event's own." );
		$this->assertSame( array( '_park' ), $this->slugs( get_the_terms( $post_id, self::TAXONOMY ) ) );

		wp_set_object_terms( $post_id, '_cafe', self::TAXONOMY );
		$this->assertSame( array( '_cafe', '_park' ), $this->stored( $post_id ), 'Carried again.' );
		$this->assertSame( array( '_park' ), $this->carried( $post_id ) );
	}

	/**
	 * Writing the rules takes off the venues none of them has any more.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_rules
	 * @covers ::carry
	 * @covers ::rule_venues
	 *
	 * @return void
	 */
	public function test_rules_change_the_carried_venues(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );
		$this->venue( 'cafe' );

		$post_id = $this->series();
		$rules   = ( new Event( $post_id ) )->rules();

		$this->assertTrue( $rules->replace( $this->rows( '_cafe' ) ) );
		$this->assertSame( array( '_cafe', '_hall' ), $this->stored( $post_id ) );
		$this->assertSame( array( '_cafe' ), $this->carried( $post_id ) );

		$this->assertTrue( $rules->replace( $this->rows( '_hall' ) ) );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ), "The event's own isn't carried." );
		$this->assertSame( array(), $this->carried( $post_id ) );

		$this->assertTrue( $rules->replace( $this->rows( '' ) ) );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );
		$this->assertArrayNotHasKey( 'venue', get_post_meta( $post_id, Rules::META_KEY, false )[1] );
		$this->assertSame( 'as given', Venues::get_instance()->follow_rules( 'as given', 0 ), 'Not an event.' );
	}

	/**
	 * An occurrence at a deleted venue has none, rather than the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::start_deleting
	 * @covers ::stop_deleting
	 * @covers ::keep_carried
	 * @covers ::is_allowed
	 * @covers ::term
	 * @covers ::carry
	 *
	 * @return void
	 */
	public function test_deleted_venue(): void {
		$hall = $this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$venues  = Venues::get_instance();
		$second  = ( new Event( $post_id ) )->occurrences()->find( self::SECOND );
		$first   = ( new Event( $post_id ) )->occurrences()->find( self::FIRST );

		$this->assertInstanceOf( Occurrence::class, $second );
		$this->assertSame( $park->term_id, $second->with_status( Status::STATUS_CANCELED )->venue );
		$this->assertSame( $park->term_id, $second->with_dates( $second->start, $second->end )->venue );
		$this->assertSame( 0, $first->venue );

		wp_delete_term( $park->term_id, self::TAXONOMY );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );
		$this->assertSame( array(), get_objects_in_term( $park->term_id, self::TAXONOMY ), 'Nothing is left behind.' );
		$this->assertSame( array(), $venues->terms_of( $post_id, self::SECOND ) );
		$this->assertTrue( $venues->is_allowed( $post_id, $park->term_id ), 'The schedule can still be saved.' );
		$this->assertNull( $venues->term( $post_id, $park->term_id ) );

		$rows             = $this->rows( '' );
		$rows[1]['venue'] = $park->term_id;
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $rows ) );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ), "A venue that doesn't exist isn't carried." );
		$this->assertSame( array(), $this->carried( $post_id ) );

		$again = $this->venue( 'park-2' );
		wp_update_term( $again->term_id, self::TAXONOMY, array( 'slug' => '_park' ) );
		$this->assertSame( array(), $venues->terms_of( $post_id, self::SECOND ), 'Another venue with its name.' );
		$this->assertSame( array(), get_objects_in_term( $again->term_id, self::TAXONOMY ), 'As its lists say.' );

		$cafe = $this->venue( 'cafe' );
		$both = $this->series( '_cafe' );
		wp_delete_term( $hall->term_id, self::TAXONOMY );
		$this->assertSame( array( '_cafe' ), $this->stored( $both ) );
		$this->assertSame( array( '_cafe' ), $this->carried( $both ), "The rule's venue doesn't become the event's." );
		$this->assertSame( array( $both ), Venues::only_carrying( array( $cafe->term_id ) ) );
	}

	/**
	 * Creating, renaming, trashing or restoring a venue leaves its events alone, however many it has.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers ::venue_of
	 *
	 * @return void
	 */
	public function test_changing_a_venue_leaves_its_events_alone(): void {
		$this->venue( 'hall' );

		$park     = $this->venue( 'park' );
		$post_id  = $this->series();
		$venue_id = get_page_by_path( 'park', OBJECT, Venue::POST_TYPE )->ID;
		$rules    = get_post_meta( $post_id, Rules::META_KEY, false );
		$found    = array();
		$note     = static function ( string $query ) use ( &$found ): string {
			// `Geo_Sync` reads which events only carry a venue as it's trashed, in one query that starts from few rows.
			if (
				str_contains( $query, "'" . Rules::META_KEY . "'" )
				|| ( str_contains( $query, Venues::META_KEY ) && ! str_starts_with( $query, 'SELECT' ) )
			) {
				$found[] = $query;
			}

			return $query;
		};
		$changes  = array(
			'_cafe'     => fn() => $this->venue( 'cafe' ),
			'_big-park' => static fn() => wp_update_post(
				array(
					'ID'        => $venue_id,
					'post_name' => 'big-park',
				)
			),
			'_trashed'  => static fn() => wp_trash_post( $venue_id ),
			'_restored' => static function () use ( $venue_id ): void {
				wp_untrash_post( $venue_id );
				wp_publish_post( $venue_id );
			},
		);

		foreach ( $changes as $name => $change ) {
			wp_cache_delete( $post_id, 'post_meta' );
			add_filter( 'query', $note );
			$change();
			remove_filter( 'query', $note );

			$this->assertSame( array(), $found, "{$name}: No search of the site's rules, and no write to them." );
			$this->assertFalse( wp_cache_get( $post_id, 'post_meta' ), "{$name}: The event isn't loaded." );
			$this->assertSame(
				array( $park->term_id ),
				array_column( Venues::get_instance()->terms_of( $post_id, self::SECOND ), 'term_id' ),
				$name
			);
		}

		$this->assertSame( $rules, get_post_meta( $post_id, Rules::META_KEY, false ) );
	}

	/**
	 * A row saved with a venue the event hasn't the term of shows none, as lists don't find it there.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers ::terms_of
	 *
	 * @return void
	 */
	public function test_venue_without_its_term(): void {
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$venues  = Venues::get_instance();

		get_the_terms( $post_id, self::TAXONOMY );
		$queries = get_num_queries();
		$this->assertCount( 1, $venues->terms_of( $post_id, self::SECOND ) );
		$this->assertSame( $queries, get_num_queries(), 'A list has read the terms already.' );

		wp_delete_object_term_relationships( $post_id, self::TAXONOMY );
		$this->assertSame( $park->term_id, $venues->venue_of( $post_id, self::SECOND ) );
		$this->assertSame( array(), $venues->terms_of( $post_id, self::SECOND ) );
	}

	/**
	 * An export names venues by slug, and an import finds their IDs on this site.
	 *
	 * @since TBD
	 *
	 * @covers ::export
	 * @covers ::sanitize
	 * @covers ::taxonomy_for
	 *
	 * @return void
	 */
	public function test_export_and_import(): void {
		// Another test can leave the keys unregistered, and registrations persist between tests.
		Meta::get_instance()->register( Event::POST_TYPE );
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$export  = static function ( string $key, mixed $value ): mixed {
			$meta = (object) array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A row, not a query.
				'meta_value' => maybe_serialize( $value ),
			);

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
			self::assertFalse( apply_filters( 'wxr_export_skip_postmeta', false, $key, $meta ) );

			return maybe_unserialize( $meta->meta_value );
		};
		$rules   = get_post_meta( $post_id, Rules::META_KEY, false );
		$file    = array(
			array( Rules::META_KEY, $export( Rules::META_KEY, $rules[0] ) ),
			array( Rules::META_KEY, $export( Rules::META_KEY, $rules[1] ) ),
			array( Venues::META_KEY, $export( Venues::META_KEY, (string) $park->term_id ) ),
		);

		$this->assertSame( $rules[0], $file[0][1], 'A rule without a venue.' );
		$this->assertSame( '_park', $file[1][1]['venue'] );
		$this->assertSame( '_park', $file[2][1] );
		$this->assertSame( '7', $export( 'other', '7' ) );

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A row, not a query.
		$broken = (object) array( 'meta_value' => 'a:1:{broken}' );
		Venues::get_instance()->export( false, Rules::META_KEY, $broken );
		$this->assertSame( 'a:1:{broken}', $broken->meta_value, 'Left as it is.' );
		$this->assertSame( (string) Venues::MISSING, $export( Venues::META_KEY, '999999' ) );

		// The same venue has another ID where the file is imported.
		wp_delete_term( $park->term_id, self::TAXONOMY );
		$here     = wp_insert_term( 'park', self::TAXONOMY, array( 'slug' => '_park' ) )['term_id'];
		$imported = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$this->assertNotSame( $park->term_id, $here );

		wp_set_object_terms( $imported, array( '_hall', '_park' ), self::TAXONOMY );
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		foreach ( $file as $row ) {
			add_post_meta( $imported, $row[0], $row[1] );
		}

		$this->assertSame( $here, get_post_meta( $imported, Rules::META_KEY, false )[1]['venue'] );
		$this->assertSame( array( '_park' ), $this->shown( $imported, self::SECOND ) );
		$this->assertSame( array( '_hall' ), $this->slugs( get_the_terms( $imported, self::TAXONOMY ) ) );
		$this->assertSame(
			Venues::MISSING,
			Venues::sanitize( '_gone', Venues::META_KEY, 'post', Event::POST_TYPE ),
			"Not the event's venue."
		);

		$copy = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		add_post_meta( $copy, Venues::META_KEY, (string) $here );
		$this->assertSame( array( '_park' ), $this->carried( $copy ), 'Copied by another plugin, as it was read.' );
	}

	/**
	 * A schedule change whose venue can't be carried is undone.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_rules
	 * @covers ::carry
	 *
	 * @return void
	 */
	public function test_failed_writes_undo_the_change(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );

		$post_id = $this->series( '' );
		$rules   = ( new Event( $post_id ) )->rules();
		$refuse  = static fn( $check, $id, $key ) => Venues::META_KEY === $key ? false : $check;

		add_filter( 'add_post_metadata', $refuse, 10, 3 );
		$refused = $rules->replace( $this->rows( '_park' ) );
		remove_filter( 'add_post_metadata', $refuse );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'gatherpress_rules_not_carried', $refused->get_error_code() );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );
		$this->assertSame( 'as given', Venues::get_instance()->follow_rules( 'as given', $post_id ) );
	}

	/**
	 * A schedule change undone after its venue was written leaves nothing of it in the cache.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::forget_undone
	 * @covers \GatherPress\Core\Event\Schedule_Transaction::forget_undone
	 *
	 * @return void
	 */
	public function test_undone_change_is_forgotten(): void {
		$this->venue( 'hall' );

		$park    = $this->venue( 'park' );
		$post_id = $this->series( '' );
		$counts  = array();
		$refuse  = function () use ( $park, $post_id, &$counts ): bool {
			// Read as another listener would, which caches them.
			$counts = array( get_term( $park->term_id )->count, $this->stored( $post_id ) );

			return false;
		};

		add_filter( 'gatherpress_event_rules_write_result', $refuse, 99 );
		$undone = ( new Event( $post_id ) )->rules()->replace( $this->rows( '_park' ) );
		$this->assertInstanceOf( WP_Error::class, $undone );
		remove_filter( 'gatherpress_event_rules_write_result', $refuse, 99 );

		$this->assertSame( array( 1, array( '_hall', '_park' ) ), $counts, 'Written before it was undone.' );
		$this->assertSame( 0, get_term( $park->term_id )->count );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );
	}

	/**
	 * The location copied onto an event is its own venue's, whatever its rules' venues are.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Geo_Sync::maybe_refresh
	 * @covers \GatherPress\Core\Geo_Sync::clear_event_copies
	 *
	 * @return void
	 */
	public function test_event_location_is_its_own_venues(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );

		$post_id = $this->series();
		$places  = array();

		foreach ( array( 'hall', 'park' ) as $name ) {
			$places[ $name ] = get_page_by_path( $name, OBJECT, Venue::POST_TYPE );

			update_post_meta( $places[ $name ]->ID, 'gatherpress_address', "The {$name}" );
		}

		Current::get_instance()->with(
			$post_id,
			( new Event( $post_id ) )->occurrences()->find( self::SECOND ),
			function () use ( $post_id ): void {
				Geo_Sync::get_instance()->maybe_refresh( $post_id );
				$this->assertSame(
					'_park',
					get_the_terms( $post_id, self::TAXONOMY )[0]->slug,
					'The occurrence is still the one shown.'
				);
			}
		);
		$this->assertSame( 'The hall', get_post_meta( $post_id, 'geo_address', true ) );

		Utility::invoke_hidden_method( Geo_Sync::get_instance(), 'clear_event_copies', array( $places['park'] ) );
		$this->assertSame( 'The hall', get_post_meta( $post_id, 'geo_address', true ), "Only a rule's venue." );

		Utility::invoke_hidden_method( Geo_Sync::get_instance(), 'clear_event_copies', array( $places['hall'] ) );
		$this->assertSame( '', get_post_meta( $post_id, 'geo_address', true ) );
	}

	/**
	 * A venue term that can't be taken off undoes the change, rather than becoming the event's own.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 *
	 * @return void
	 */
	public function test_failed_removal_undoes_the_change(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );

		global $wpdb;

		$post_id = $this->series();
		$keep    = static fn( string $sql ): string =>
			str_starts_with( $sql, "DELETE FROM $wpdb->term_relationships" ) ? 'DO 0' : $sql;

		add_filter( 'query', $keep );
		$refused = ( new Event( $post_id ) )->rules()->replace( $this->rows( '' ) );
		remove_filter( 'query', $keep );
		clean_object_term_cache( $post_id, Event::POST_TYPE );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( array( '_park' ), $this->carried( $post_id ), "Still marked as a rule's." );
		$this->assertSame( array( '_hall', '_park' ), $this->stored( $post_id ) );
	}

	/**
	 * A schedule can leave a venue that was deleted.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 *
	 * @return void
	 */
	public function test_leaving_a_deleted_venue(): void {
		$this->venue( 'hall' );

		$park    = $this->venue( 'park' );
		$post_id = $this->series();

		wp_delete_term( $park->term_id, self::TAXONOMY );

		$removals = did_action( 'delete_term_relationships' );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $this->rows( '' ) ) );
		$this->assertSame(
			$removals,
			did_action( 'delete_term_relationships' ),
			"Core isn't asked to remove a term that no longer exists, which raises a PHP warning."
		);
		$this->assertSame( array(), $this->carried( $post_id ) );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );
	}

	/**
	 * An event's REST response names its own venue only, not those of its rules, which can be drafts.
	 *
	 * @since TBD
	 *
	 * @covers ::terms
	 *
	 * @return void
	 */
	public function test_rest_response_leaves_out_carried_venues(): void {
		$hall = $this->venue( 'hall' );
		$this->venue( 'park' );

		$post_id  = $this->series();
		$response = rest_do_request( new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $hall->term_id ), $response->get_data()[ self::TAXONOMY ] );
	}

	/**
	 * An occurrence's editor starts from its rule's venue, and saving that venue isn't a change of its own.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::prefill
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::keep_term_changes
	 *
	 * @return void
	 */
	public function test_occurrence_editor(): void {
		$hall = $this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$editor   = Editor::get_instance();
		$override = get_post( Overrides::get_instance()->save( $this->series(), self::SECOND, Overrides::STATUS ) );
		$request  = new WP_REST_Request( 'GET', '/wp/v2/' . Overrides::POST_TYPE );
		$request->set_param( 'context', 'edit' );
		Overrides::get_instance()->register_taxonomies();

		$filled = $editor->prefill( new WP_REST_Response( array( self::TAXONOMY => array() ) ), $override, $request );
		$this->assertSame( array( $park->term_id ), $filled->get_data()[ self::TAXONOMY ] );

		wp_set_object_terms( $override->ID, $hall->term_id, self::TAXONOMY );
		$editor->keep_term_changes( $override );
		$this->assertSame( array( '_hall' ), $this->stored( $override->ID ), "The event's venue is a change here." );

		wp_set_object_terms( $override->ID, $park->term_id, self::TAXONOMY );
		$editor->keep_term_changes( $override );
		$this->assertSame( array(), $this->stored( $override->ID ), "The rule's venue is followed." );
	}

	/**
	 * Which venues a rule can have.
	 *
	 * @since TBD
	 *
	 * @covers ::is_allowed
	 * @covers ::taxonomy_of
	 * @covers ::taxonomies
	 *
	 * @return void
	 */
	public function test_is_allowed(): void {
		$this->venue( 'hall' );

		$park    = $this->venue( 'park' )->term_id;
		$post_id = $this->series( '' );
		$post    = $this->factory()->post->create();
		$venues  = Venues::get_instance();
		$online  = wp_insert_term( 'Online', self::TAXONOMY, array( 'slug' => Venue_Setup::ONLINE_EVENT_TERM_SLUG ) );

		$this->assertTrue( $venues->is_allowed( $post_id, 0 ) );
		$this->assertTrue( $venues->is_allowed( $post_id, $park ) );
		$this->assertTrue( $venues->is_allowed( 0, $park ), 'A post not created yet.' );
		$this->assertFalse( $venues->is_allowed( $post_id, 999999 ) );
		$this->assertFalse( $venues->is_allowed( $post_id, $online['term_id'] ), 'Not a venue.' );
		$this->assertFalse( $venues->is_allowed( $post_id, $this->factory()->category->create() ), 'A category.' );
		$this->assertFalse( $venues->is_allowed( $post, $park ), 'Not an event.' );

		wp_update_post(
			array(
				'ID'          => get_page_by_path( 'park', OBJECT, Venue::POST_TYPE )->ID,
				'post_status' => 'private',
			)
		);
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( $venues->is_allowed( $post_id, $park ), "A venue the author can't open." );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $venues->is_allowed( $post_id, $park ) );
		$this->assertNull( $venues->term( $post, $park ) );
		$this->assertSame( array( self::TAXONOMY ), Venues::taxonomies() );
	}

	/**
	 * Only events without the venue as their own are only carrying it.
	 *
	 * @since TBD
	 *
	 * @covers ::only_carrying
	 * @covers ::only_carrying_sql
	 *
	 * @return void
	 */
	public function test_only_carrying(): void {
		$hall = $this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$own     = $this->series( '_hall' );

		$this->assertSame( array(), Venues::only_carrying( array() ) );
		$this->assertSame( array( $post_id ), Venues::only_carrying( array( $park->term_id ) ) );
		$this->assertSame( array(), Venues::only_carrying( array( $hall->term_id ) ) );
		$this->assertSame(
			array(),
			Venues::only_carrying( array( $hall->term_id, $park->term_id ) ),
			'The hall is its own.'
		);
		$this->assertNotSame( $post_id, $own );
	}

	/**
	 * The editor's list of an event's venue terms leaves out the carried ones.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rest_hooks
	 * @covers ::exclude_carried
	 *
	 * @return void
	 */
	public function test_exclude_carried(): void {
		$hall = $this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$venues  = Venues::get_instance();
		$request = new WP_REST_Request( 'GET', '/wp/v2/' . self::TAXONOMY );

		$venues->register_rest_hooks();
		$this->assertSame( 10, has_filter( 'rest_' . self::TAXONOMY . '_query', array( $venues, 'exclude_carried' ) ) );
		$this->assertSame( array(), $venues->exclude_carried( array(), $request ), 'Every venue.' );

		$request->set_param( 'post', $post_id );
		$this->assertSame(
			array( 'exclude' => array( $hall->term_id, $park->term_id ) ),
			$venues->exclude_carried( array( 'exclude' => array( $hall->term_id ) ), $request )
		);
	}

	/**
	 * A list row's REST terms have its rule's venue, unless its override has one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rule_venue
	 *
	 * @return void
	 */
	public function test_rest_fields(): void {
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );
		$cafe = $this->venue( 'cafe' );

		$post_id = $this->series();
		$post    = clone get_post( $post_id );
		$fields  = Rest_Fields::get_instance();
		$first   = array( 'recurrence_id' => self::FIRST );
		$second  = array( 'recurrence_id' => self::SECOND );
		$invoke  = static fn( array $occurrence, $override = null ): array => Utility::invoke_hidden_method(
			$fields,
			'rule_venue',
			array( $post, $occurrence, $override, null )
		);

		$this->assertSame( array(), $invoke( $first ) );
		$this->assertSame( array(), $invoke( array() ) );
		$this->assertSame( array( self::TAXONOMY => array( $park->term_id ) ), $invoke( $second ) );

		$occurrence = ( new Event( $post_id ) )->occurrences()->find( self::SECOND );
		foreach ( Current::from_occurrence( $occurrence ) as $field => $value ) {
			$post->{Current::PROPERTY_PREFIX . $field} = $value;
		}
		$this->assertSame(
			array( 'terms' => array( self::TAXONOMY => array( $park->term_id ) ) ),
			$fields->rest_fields( $post ),
			'A list row without an override.'
		);

		$override = get_post( Overrides::get_instance()->save( $post_id, self::SECOND, Overrides::STATUS ) );
		$this->assertSame( array( self::TAXONOMY => array( $park->term_id ) ), $invoke( $second, $override ) );
		wp_set_object_terms( $override->ID, $cafe->term_id, self::TAXONOMY );
		$this->assertSame( array(), $invoke( $second, $override ), "The override's own is used." );
	}

	/**
	 * The index has each occurrence's venue.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows
	 *
	 * @return void
	 */
	public function test_index_rows(): void {
		global $wpdb;

		update_option( Index::SCHEMA_OPTION, Index::SCHEMA_VERSION );
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );
		$row  = array_merge(
			$this->rows( '_park' )[1],
			array(
				'starts_on' => gmdate( 'Y-m-d', strtotime( '+2 days' ) ),
				'ends_on'   => gmdate( 'Y-m-d', strtotime( '+10 days' ) ),
				'rrule'     => 'FREQ=WEEKLY',
			)
		);
		$post = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertTrue( ( new Event( $post ) )->rules()->replace( array( $row ) ) );
		$this->assertSame(
			array( (string) $park->term_id, (string) $park->term_id ),
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_col(
				$wpdb->prepare( 'SELECT venue_term_id FROM %i WHERE post_id = %d', Index::table(), $post )
			)
		);
	}
}
