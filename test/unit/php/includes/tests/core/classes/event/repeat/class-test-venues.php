<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Venues.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Editor;
use GatherPress\Core\Event\Occurrence\Index;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Fields;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Repeat\Field;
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
	 * The rows of a weekly schedule that moves to another venue in February.
	 *
	 * @since TBD
	 *
	 * @param string $venue The second rule's venue slug.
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
					'venue'     => $venue,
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
		return get_post_meta( $post_id, Venues::META_KEY, false );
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
					'name'     => 'gatherpress_event_rules_written',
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
					'type'     => 'action',
					'name'     => 'created_term',
					'priority' => 10,
					'callback' => array( $instance, 'follow_created' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'edit_terms',
					'priority' => 10,
					'callback' => array( $instance, 'note_slug' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'edited_term',
					'priority' => 10,
					'callback' => array( $instance, 'follow_slug' ),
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
	 * @covers ::has_venues
	 * @covers ::resolve
	 *
	 * @return void
	 */
	public function test_terms_follow_the_occurrence(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );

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
		$this->assertSame( '', $venues->venue_of( $post_id, '' ) );
		$this->assertSame( '', $venues->venue_of( $post_id, '20990106T190000' ), 'Not an occurrence.' );
		$this->assertSame( '', $venues->venue_of( $post_id, self::FIRST ) );
		$this->assertSame( '_park', $venues->venue_of( $post_id, self::SECOND ) );

		$error = new WP_Error( 'invalid' );
		$this->assertSame( $error, $venues->terms( $error, $post_id, self::TAXONOMY ) );
		$this->assertFalse( $venues->terms( false, $post_id, 'category' ), 'Another taxonomy.' );
		$this->assertSame( array(), $venues->terms( false, $post_id, self::TAXONOMY ) );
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
	 * @covers ::venue_slugs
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
	 * A renamed venue is followed by the rules and by what the event carries.
	 *
	 * @since TBD
	 *
	 * @covers ::note_slug
	 * @covers ::follow_slug
	 * @covers \GatherPress\Core\Event\Repeat\Rules::rename_venue
	 *
	 * @return void
	 */
	public function test_renamed_venue(): void {
		$this->venue( 'hall' );
		$park = $this->venue( 'park' );

		$post_id = $this->series();
		$other   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		wp_set_object_terms( $other, '_park', self::TAXONOMY );

		wp_update_post(
			array(
				'ID'        => get_page_by_path( 'park', OBJECT, Venue::POST_TYPE )->ID,
				'post_name' => 'big-park',
			)
		);

		$this->assertSame( '_big-park', get_term( $park->term_id )->slug );
		$this->assertSame( '_big-park', Venues::get_instance()->venue_of( $post_id, self::SECOND ) );
		$this->assertSame( array( '_big-park' ), $this->carried( $post_id ) );
		$this->assertSame( array(), $this->carried( $other ), 'An event of its own there is left alone.' );

		$category = $this->factory()->category->create();
		wp_update_term( $category, 'category', array( 'slug' => 'renamed' ) );
		wp_update_term( $park->term_id, self::TAXONOMY, array( 'name' => 'Same slug' ) );
		$this->assertSame( array( '_big-park' ), $this->carried( $post_id ) );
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
	 * @covers ::term_id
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
		$this->assertSame( '_park', $second->with_status( Status::STATUS_CANCELED )->venue );
		$this->assertSame( '_park', $second->with_dates( $second->start, $second->end )->venue );
		$this->assertSame( $park->term_id, Venues::term_id( $second ) );
		$this->assertSame( 0, Venues::term_id( $first ) );

		wp_delete_term( $park->term_id, self::TAXONOMY );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );
		$this->assertSame( array(), get_objects_in_term( $park->term_id, self::TAXONOMY ), 'Nothing is left behind.' );
		$this->assertSame( array(), $venues->terms_of( $post_id, self::SECOND ) );
		$this->assertSame( Venues::MISSING, Venues::term_id( $second ) );
		$this->assertTrue( $venues->is_allowed( $post_id, '_park' ), 'The schedule can still be saved.' );
		$this->assertNull( $venues->term( $post_id, '_park' ) );

		$other = $this->series( '_cafe' );
		$this->assertSame( array( '_hall' ), $this->stored( $other ), "A venue that doesn't exist isn't carried." );

		$cafe = $this->venue( 'cafe' );
		$both = $this->series( '_cafe' );
		wp_delete_term( $hall->term_id, self::TAXONOMY );
		$this->assertSame( array( '_cafe' ), $this->stored( $both ) );
		$this->assertSame( array( '_cafe' ), $this->carried( $both ), "The rule's venue doesn't become the event's." );
		$this->assertEqualsCanonicalizing( array( $other, $both ), Venues::only_carrying( array( $cafe->term_id ) ) );
	}

	/**
	 * A venue created again with a deleted one's slug has the occurrences back, in lists too.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_created
	 *
	 * @return void
	 */
	public function test_venue_created_again(): void {
		global $wpdb;

		update_option( Index::SCHEMA_OPTION, Index::SCHEMA_VERSION );
		$this->venue( 'hall' );

		$park    = $this->venue( 'park' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$row     = $this->rows( '_park' )[1];

		// Under way, so past occurrences are indexed too.
		$row['starts_on'] = gmdate( 'Y-m-d', strtotime( '-20 days' ) );

		wp_set_object_terms( $post_id, '_hall', self::TAXONOMY );
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array( $row ), true ) );

		// The event's own venue is its rule's too.
		$same = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_object_terms( $same, '_park', self::TAXONOMY );
		$this->assertTrue( ( new Event( $same ) )->rules()->replace( array( $row ), true ) );
		$this->assertSame( array(), $this->carried( $same ) );
		wp_delete_post( get_page_by_path( 'park', OBJECT, Venue::POST_TYPE )->ID, true );
		wp_delete_term( $park->term_id, self::TAXONOMY );
		$this->assertSame( array( '_hall' ), $this->stored( $post_id ) );

		$again = $this->venue( 'park' );
		$this->assertNotSame( $park->term_id, $again->term_id );
		$this->assertSame( array( '_hall', '_park' ), $this->stored( $post_id ) );
		$this->assertSame( array( '_park' ), $this->stored( $same ) );

		foreach ( array( $post_id, $same ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT MIN( venue_term_id ) AS lowest, MAX( venue_term_id ) AS highest,
						MIN( datetime_start ) AS first
					FROM %i WHERE post_id = %d',
					Index::table(),
					$id
				)
			);

			$this->assertSame( (string) $again->term_id, $rows->lowest, 'Past occurrences too.' );
			$this->assertSame( (string) $again->term_id, $rows->highest );
			$this->assertLessThan( gmdate( 'Y-m-d' ), $rows->first );
		}

		Venues::get_instance()->follow_created( $this->factory()->category->create(), 0, 'category' );
		$this->assertSame( array( '_hall', '_park' ), $this->stored( $post_id ), 'Another taxonomy.' );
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

		add_filter( 'gatherpress_event_rules_written', $refuse, 99 );
		$undone = ( new Event( $post_id ) )->rules()->replace( $this->rows( '_park' ) );
		$this->assertInstanceOf( WP_Error::class, $undone );
		remove_filter( 'gatherpress_event_rules_written', $refuse, 99 );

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
	 * A schedule that chooses a venue another request renames meanwhile never keeps the old slug.
	 *
	 * @since TBD
	 *
	 * @covers ::planned
	 * @covers ::follow_planned
	 * @covers ::rename
	 * @covers \GatherPress\Core\Event\Repeat\Field::apply
	 * @covers \GatherPress\Core\Event\Repeat\Field::changed
	 *
	 * @return void
	 */
	public function test_rename_while_choosing_a_venue(): void {
		global $wpdb;

		$this->venue( 'hall' );

		$park    = $this->venue( 'park' );
		$post_id = $this->series( '' );
		$plan    = array(
			'action' => 'replace',
			'rows'   => $this->rows( '_park' ),
		);
		$field   = Field::get_instance();
		$apply   = static fn(): mixed => Utility::invoke_hidden_method( $field, 'apply', array( $post_id, $plan ) );
		// Another request's rename, which finds no event with the venue yet and skips this request's cache.
		$rename = static fn( string $slug ) => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->terms,
			array( 'slug' => $slug ),
			array( 'term_id' => $park->term_id )
		);

		get_term_by( 'slug', '_park', self::TAXONOMY );
		$rename( '_garden' );
		$refused = $apply();
		$this->assertInstanceOf( WP_Error::class, $refused, 'Renamed before the write.' );
		$this->assertSame( 'gatherpress_repeat_changed', $refused->get_error_code() );

		$rename( '_park' );

		$during = static function ( mixed $carried ) use ( $rename ): mixed {
			$rename( '_garden' );

			return $carried;
		};

		add_filter( 'gatherpress_event_rules_written', $during, 99 );
		$this->assertTrue( $apply() );
		remove_filter( 'gatherpress_event_rules_written', $during, 99 );

		$rules = ( new Event( $post_id ) )->rules()->all();
		$this->assertSame( '_garden', $rules[1]->venue, 'Renamed during the write.' );
		$this->assertSame( array( '_garden' ), $this->carried( $post_id ) );

		wp_delete_term( $park->term_id, self::TAXONOMY );
		$this->assertSame(
			array(),
			Venues::get_instance()->planned( $post_id, $this->rows( '_garden' ) ),
			'A deleted venue a rule keeps.'
		);
	}

	/**
	 * A renamed venue is followed even while another save keeps the rules' lock.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::rename_venue
	 * @covers \GatherPress\Core\Event\Repeat\Rules::write_venue
	 *
	 * @return void
	 */
	public function test_rename_without_the_lock(): void {
		$this->venue( 'hall' );
		$this->venue( 'park' );

		$post_id = $this->series();
		$rules   = ( new Event( $post_id ) )->rules();
		$busy    = static fn( string $sql ): string => str_contains( $sql, 'GET_LOCK' ) ? 'SELECT 0' : $sql;

		add_filter( 'query', $busy );
		$rules->rename_venue( '_park', '_garden' );
		remove_filter( 'query', $busy );
		$this->assertSame( '_garden', $rules->all()[1]->venue );

		Utility::invoke_hidden_method( $rules, 'write_venue', array( '_garden', '_park' ) );
		$this->assertSame( '_park', ( new Event( $post_id ) )->rules()->all()[1]->venue );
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
		$this->venue( 'park' );

		$post_id = $this->series( '' );
		$post    = $this->factory()->post->create();
		$venues  = Venues::get_instance();

		wp_insert_term( 'Online', self::TAXONOMY, array( 'slug' => Venue_Setup::ONLINE_EVENT_TERM_SLUG ) );

		$this->assertTrue( $venues->is_allowed( $post_id, '' ) );
		$this->assertTrue( $venues->is_allowed( $post_id, '_park' ) );
		$this->assertTrue( $venues->is_allowed( 0, '_park' ), 'A post not created yet.' );
		$this->assertFalse( $venues->is_allowed( $post_id, '_missing' ) );
		$this->assertFalse( $venues->is_allowed( $post_id, Venue_Setup::ONLINE_EVENT_TERM_SLUG ), 'Not a venue.' );
		$this->assertFalse( $venues->is_allowed( $post, '_park' ), 'Not an event.' );
		$this->assertNull( $venues->term( $post, '_park' ) );
		$this->assertSame( array( self::TAXONOMY ), Venues::taxonomies() );
	}

	/**
	 * Only events without the venue as their own are only carrying it.
	 *
	 * @since TBD
	 *
	 * @covers ::only_carrying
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

		add_post_meta( $post_id, Venues::META_KEY, '_missing' );
		$this->assertSame(
			array( 'exclude' => array( $park->term_id, 0 ) ),
			$venues->exclude_carried( array(), $request )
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
