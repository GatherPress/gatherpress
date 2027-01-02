<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Overrides.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Blocks\Event_Query;
use GatherPress\Core\Calendar\External\External;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Move as Occurrence_Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Occurrence\Rest_Controller as Occurrence_Rest_Controller;
use GatherPress\Core\Event\Occurrence\Rest_Fields as Occurrence_Rest_Fields;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionProperty;
use WP_Block;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Overrides.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Overrides
 */
class Test_Overrides extends Base {

	/**
	 * The series' first occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIRST = '20990105T190000';

	/**
	 * The series' second occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const SECOND = '20990112T190000';

	/**
	 * The series' third occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const THIRD = '20990119T190000';

	/**
	 * Start each test without an occurrence shown.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * Leave no occurrence shown for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		parent::tear_down();
	}

	/**
	 * A published event titled "Weekly Huddle", repeating every Monday at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function series(): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => 'Weekly Huddle',
				'post_content' => 'Series content.',
				'post_excerpt' => 'Series excerpt.',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * Show one of a series' occurrences for the rest of the test.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return void
	 */
	protected function show( int $post_id, string $recurrence_id ): void {
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		$this->assertNotNull( $occurrence, 'The series has the occurrence.' );
		Current_Occurrence::get_instance()->set( $post_id, Current_Occurrence::from_occurrence( $occurrence ) );
	}

	/**
	 * A copy of a series carrying one of its occurrences, as a list row of each occurrence does.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return WP_Post The row.
	 */
	protected function row( int $post_id, string $recurrence_id ): WP_Post {
		$post       = clone get_post( $post_id );
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
			$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		return $post;
	}

	/**
	 * An occurrence's override, with the given post fields.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id       The event post ID.
	 * @param string               $recurrence_id The occurrence's recurrence ID.
	 * @param array<string, mixed> $fields        Post fields to set.
	 *
	 * @return int The override's post ID.
	 */
	protected function override( int $post_id, string $recurrence_id, array $fields = array() ): int {
		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, $recurrence_id );

		$this->assertIsInt( $override_id );

		if ( $fields ) {
			wp_update_post( array_merge( array( 'ID' => $override_id ), $fields ) );
		}

		return $override_id;
	}

	/**
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Overrides::get_instance();
		$hooks    = array(
			array( 'action', 'init', 10, 'register_post_type' ),
			array( 'action', 'init', 13, 'register_taxonomies' ),
			array( 'filter', 'wp_insert_post_empty_content', 10, 'allow_empty' ),
			array( 'filter', 'wp_insert_post_data', 10, 'drop_password' ),
			array( 'filter', 'wp_insert_post_data', 10, 'keep_with_occurrence' ),
			array( 'filter', 'wp_insert_post_data', 10, 'keep_status' ),
			array( 'filter', 'wp_unique_post_slug', 10, 'keep_slug' ),
			array( 'filter', 'pre_trash_post', 10, 'refuse_trash' ),
			array( 'action', 'clean_post_cache', 10, 'flush' ),
			array( 'filter', 'the_posts', 10, 'prime' ),
			array( 'action', 'before_delete_post', 10, 'delete_for_series' ),
			array( 'action', 'after_delete_post', 10, 'touch_series' ),
			array( 'filter', 'gatherpress_event_occurrences_carry_result', 10, 'carry' ),
			array( 'filter', 'the_title', PHP_INT_MAX, 'title' ),
			array( 'filter', 'single_post_title', 9, 'single_title' ),
			array( 'filter', 'content_pagination', 10, 'content' ),
			array( 'filter', 'pre_handle_404', 10, 'check_page' ),
			array( 'filter', 'render_block_core/post-content', 10, 'page_links' ),
			array( 'filter', 'get_the_excerpt', 9, 'excerpt' ),
			array( 'filter', 'get_the_terms', 10, 'terms' ),
			array( 'filter', 'get_post_metadata', 10, 'meta' ),
		);

		$hooks = array_map(
			static fn( array $hook ): array => array(
				'type'     => $hook[0],
				'name'     => $hook[1],
				'priority' => $hook[2],
				'callback' => array( $instance, $hook[3] ),
			),
			$hooks
		);

		// Answered by the REST controller, not by this class.
		$hooks[] = array(
			'type'     => 'filter',
			'name'     => 'map_meta_cap',
			'priority' => 10,
			'callback' => array( Occurrence_Rest_Controller::class, 'map_type_caps' ),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The post type is hidden, hierarchical, and has the event post types' taxonomies.
	 *
	 * @since TBD
	 *
	 * @covers ::register_post_type
	 * @covers ::labels
	 * @covers ::register_taxonomies
	 *
	 * @return void
	 */
	public function test_post_type(): void {
		$this->assertTrue(
			is_object_in_taxonomy( Occurrence_Overrides::POST_TYPE, Venue::TAXONOMY ),
			'Copied on init after the venue taxonomy is attached to event post types.'
		);

		// Registered on init before any test runs, so register it again here.
		unregister_post_type( Occurrence_Overrides::POST_TYPE );
		Occurrence_Overrides::get_instance()->register_post_type();

		$post_type = get_post_type_object( Occurrence_Overrides::POST_TYPE );

		$this->assertNotNull( $post_type );
		$this->assertFalse( $post_type->public );
		$this->assertTrue( $post_type->show_ui, 'Edited in the block editor.' );
		$this->assertFalse( $post_type->show_in_menu );
		$this->assertTrue( $post_type->show_in_rest );
		$this->assertSame(
			'do_not_allow',
			$post_type->cap->create_posts,
			'Only created for an occurrence its event has.'
		);
		$this->assertTrue( $post_type->hierarchical );
		$this->assertTrue( $post_type->can_export );
		$this->assertSame( 'Occurrences', $post_type->label );
		$this->assertSame( 'Edit Occurrence', $post_type->labels->edit_item );
		$this->assertSame( 'Occurrence updated.', $post_type->labels->item_updated );
		$this->assertFalse(
			post_type_supports( Occurrence_Overrides::POST_TYPE, Event::SUPPORT ),
			'An override never gets occurrences of its own.'
		);

		Occurrence_Overrides::get_instance()->register_taxonomies();

		$taxonomies = get_object_taxonomies( Occurrence_Overrides::POST_TYPE );

		$this->assertContains( Venue::TAXONOMY, $taxonomies );
		$this->assertContains( Topic::TAXONOMY, $taxonomies );
		$this->assertContains( Event::TAXONOMY_STATUS, $taxonomies );
	}

	/**
	 * An occurrence of a canceled series stays canceled, though an administrator created its override.
	 *
	 * @since TBD
	 *
	 * @covers ::register_taxonomies
	 *
	 * @return void
	 */
	public function test_an_occurrences_status_is_its_series(): void {
		$default = term_exists( Status::default_slug(), Event::TAXONOMY_STATUS )
			?? wp_insert_term( 'Scheduled', Event::TAXONOMY_STATUS, array( 'slug' => Status::default_slug() ) );

		// The status taxonomy's default term, as registering it saves on a site.
		update_option( 'default_term_' . Event::TAXONOMY_STATUS, (int) $default['term_id'] );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Occurrence_Overrides::get_instance()->register_taxonomies();

		$series = $this->series();

		$this->assertTrue( ( new Status( $series ) )->set( 'canceled' ) );

		$this->override( $series, self::SECOND, array( 'post_title' => 'Huddle with Nilo' ) );
		$this->show( $series, self::SECOND );

		$this->assertSame(
			array( 'canceled' ),
			( new Status( $series ) )->get_all(),
			'Failed to assert the occurrence canceled with its series.'
		);
	}

	/**
	 * An occurrence's override is created once, found by its occurrence, and removed.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 * @covers ::find
	 * @covers ::lookup
	 * @covers ::delete
	 * @covers ::flush
	 *
	 * @return void
	 */
	public function test_save_find_and_delete(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();

		$this->assertNull( $instance->find( $series, self::FIRST ) );

		$override_id = $instance->save( $series, self::FIRST );
		$override    = get_post( $override_id );

		$this->assertSame( Occurrence_Overrides::POST_TYPE, $override->post_type );
		$this->assertSame( Occurrence_Overrides::STATUS, $override->post_status );
		$this->assertSame( $series, $override->post_parent );
		$this->assertSame( strtolower( self::FIRST ), $override->post_name );
		$this->assertSame( (int) get_post_field( 'post_author', $series ), (int) $override->post_author );

		$this->assertSame( $override_id, $instance->find( $series, self::FIRST )->ID, 'Found once created.' );
		$this->assertSame( $override_id, $instance->save( $series, self::FIRST ), 'Saved again, it is the same post.' );
		$this->assertNull( $instance->find( $series, self::SECOND ), 'Another occurrence has none.' );

		$other = $this->series();
		$this->assertNotSame(
			$override_id,
			$instance->save( $other, self::FIRST ),
			'Another series has its own for the same occurrence.'
		);

		$this->assertTrue( $instance->delete( $series, self::FIRST ) );
		$this->assertNull( $instance->find( $series, self::FIRST ), 'Gone once deleted.' );
		$this->assertFalse( $instance->delete( $series, self::FIRST ), 'Nothing left to delete.' );
	}

	/**
	 * Only an occurrence the event has, of an event, gets an override.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_refuses_an_occurrence_the_event_lacks(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$page     = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$missing  = $instance->save( $series, '20990106T190000' );

		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 'gatherpress_occurrence_not_found', $missing->get_error_code() );
		$this->assertSame( 'The event has no such occurrence.', $missing->get_error_message() );

		$not_an_event = $instance->save( $page, self::FIRST );

		$this->assertInstanceOf( WP_Error::class, $not_an_event, 'Not an event.' );
		$this->assertSame(
			'The page has no such occurrence.',
			$not_an_event->get_error_message(),
			'Failed to assert the message names the post\'s own type.'
		);
		$this->assertSame(
			'The event has no such occurrence.',
			$instance->save( PHP_INT_MAX, self::FIRST )->get_error_message(),
			'Failed to assert a missing post falls back to "event".'
		);

		// An occurrence a schedule change removed keeps its override, but it isn't opened again.
		$kept = $this->raw_override( $series, '20990106t190000' );

		$this->assertInstanceOf(
			WP_Error::class,
			$instance->save( $series, '20990106T190000' ),
			'Failed to assert a removed occurrence is refused, though its override is kept.'
		);
		$this->assertSame( $kept, $instance->find( $series, '20990106T190000' )->ID, 'Still kept.' );
	}

	/**
	 * An override can't be trashed, so its occurrence never gets a second; other posts can.
	 *
	 * @since TBD
	 *
	 * @covers ::refuse_trash
	 *
	 * @return void
	 */
	public function test_refuse_trash(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );

		$this->assertFalse( wp_trash_post( $override_id ), 'Failed to assert an override is refused.' );
		$this->assertSame( Occurrence_Overrides::STATUS, get_post_status( $override_id ) );
		$this->assertSame( $override_id, Occurrence_Overrides::get_instance()->save( $series, self::SECOND ) );
		$this->assertInstanceOf( WP_Post::class, wp_trash_post( $series ), 'Another post is trashed.' );
	}

	/**
	 * Empty overrides can be saved, and only overrides.
	 *
	 * @since TBD
	 *
	 * @covers ::allow_empty
	 *
	 * @return void
	 */
	public function test_allow_empty(): void {
		$instance = Occurrence_Overrides::get_instance();

		$this->assertFalse( $instance->allow_empty( true, array( 'post_type' => Occurrence_Overrides::POST_TYPE ) ) );
		$this->assertTrue( $instance->allow_empty( true, array( 'post_type' => 'post' ) ) );
		$this->assertTrue( $instance->allow_empty( true, array() ) );
		$this->assertFalse( $instance->allow_empty( false, array( 'post_type' => 'post' ) ) );
	}

	/**
	 * A save leaves an existing override with its event and occurrence, and other posts as sent.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_with_occurrence
	 *
	 * @return void
	 */
	public function test_keep_with_occurrence(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$series      = $this->series();
		$other       = $this->series();
		$override_id = $this->override( $series, self::FIRST );
		$sent        = array(
			'post_type'   => Occurrence_Overrides::POST_TYPE,
			'post_parent' => $other,
			'post_name'   => strtolower( self::SECOND ),
		);

		$this->assertSame(
			$sent,
			$instance->keep_with_occurrence( $sent, array() ),
			'A new override is saved as sent.'
		);
		$this->assertSame(
			$sent,
			$instance->keep_with_occurrence( $sent, array( 'ID' => $series ) ),
			'A post that is not an override yet is saved as sent.'
		);

		$page = array_merge( $sent, array( 'post_type' => 'page' ) );

		$this->assertSame(
			$page,
			$instance->keep_with_occurrence( $page, array( 'ID' => $override_id ) ),
			'A save as another post type is left alone.'
		);
		$this->assertSame(
			array( 'post_title' => 'No type' ),
			$instance->keep_with_occurrence( array( 'post_title' => 'No type' ), array( 'ID' => $override_id ) ),
			'Data without a post type is left alone.'
		);

		$kept = $instance->keep_with_occurrence( $sent, array( 'ID' => $override_id ) );

		$this->assertSame( $series, $kept['post_parent'], 'The override stays with its event.' );
		$this->assertSame( strtolower( self::FIRST ), $kept['post_name'], 'The override stays with its occurrence.' );

		Utility::set_and_get_hidden_property( $instance, 'carrying', true );

		$carried = $instance->keep_with_occurrence( $sent, array( 'ID' => $override_id ) );

		Utility::set_and_get_hidden_property( $instance, 'carrying', false );

		$this->assertSame( $series, $carried['post_parent'], 'A schedule change keeps the override with its event.' );
		$this->assertSame( strtolower( self::SECOND ), $carried['post_name'], 'A schedule change renames it.' );
	}

	/**
	 * A save that sends another parent and slug, as the classic edit screen can, leaves the override where it was.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_with_occurrence
	 *
	 * @return void
	 */
	public function test_keep_with_occurrence_on_save(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$series      = $this->series();
		$other       = $this->series();
		$override_id = $this->override( $series, self::FIRST, array( 'post_title' => 'Guest night' ) );

		wp_update_post(
			array(
				'ID'          => $override_id,
				'post_parent' => $other,
				'post_name'   => strtolower( self::SECOND ),
				'post_title'  => 'Moved night',
			)
		);
		wp_cache_delete( $series, Occurrence_Overrides::CACHE_GROUP );
		wp_cache_delete( $other, Occurrence_Overrides::CACHE_GROUP );

		$this->assertSame( 'Moved night', get_post( $override_id )->post_title, 'The rest of the save is stored.' );
		$this->assertSame( $override_id, $instance->find( $series, self::FIRST )?->ID, 'Still its own occurrence.' );
		$this->assertNull( $instance->find( $other, self::FIRST ), 'Another event did not get it.' );
		$this->assertNull( $instance->find( $other, self::SECOND ), 'Nor at the occurrence sent.' );
		$this->assertNull( $instance->find( $series, self::SECOND ), 'Nor did another occurrence of its own event.' );
	}

	/**
	 * An override is stored published or as a draft, whatever status is sent, and other posts as sent.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_status
	 *
	 * @return void
	 */
	public function test_keep_status(): void {
		$instance = Occurrence_Overrides::get_instance();
		$statuses = array(
			'publish'                    => Occurrence_Overrides::STATUS,
			Occurrence_Overrides::STATUS => Occurrence_Overrides::STATUS,
			Occurrence_Overrides::DRAFT  => Occurrence_Overrides::DRAFT,
			'pending'                    => Occurrence_Overrides::DRAFT,
			'private'                    => Occurrence_Overrides::DRAFT,
			'future'                     => Occurrence_Overrides::DRAFT,
			'trash'                      => Occurrence_Overrides::DRAFT,
		);

		foreach ( $statuses as $sent => $stored ) {
			$data = array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_status' => $sent,
			);

			$this->assertSame( $stored, $instance->keep_status( $data )['post_status'], "Sent {$sent}." );

			$data['post_type'] = 'post';

			$this->assertSame( $data, $instance->keep_status( $data ), "Another post keeps {$sent}." );
		}

		$this->assertSame(
			Occurrence_Overrides::DRAFT,
			$instance->keep_status( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) )['post_status'],
			'An override without a status is a draft.'
		);
		$this->assertSame(
			array( 'post_title' => 'No type' ),
			$instance->keep_status( array( 'post_title' => 'No type' ) ),
			'Data without a post type is left alone.'
		);
	}

	/**
	 * A save under a status the lookup doesn't read, as the classic edit screen can send, keeps the occurrence's
	 * override.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_status
	 * @covers ::keep_with_occurrence
	 *
	 * @return void
	 */
	public function test_keep_status_on_save(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$series      = $this->series();
		$override_id = $this->override( $series, self::FIRST );

		foreach ( array( 'trash', 'private', 'pending', 'publish' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $override_id,
					'post_status' => $status,
				)
			);
			wp_cache_delete( $series, Occurrence_Overrides::CACHE_GROUP );

			$this->assertSame(
				'publish' === $status ? Occurrence_Overrides::STATUS : Occurrence_Overrides::DRAFT,
				get_post_status( $override_id ),
				"Sent {$status}."
			);
			$this->assertSame( strtolower( self::FIRST ), get_post_field( 'post_name', $override_id ) );
			$this->assertSame(
				$override_id,
				$instance->find( $series, self::FIRST )?->ID,
				"Its occurrence still finds it after {$status}."
			);
		}
	}

	/**
	 * No save stores a password on an override, and other posts keep theirs.
	 *
	 * @since TBD
	 *
	 * @covers ::drop_password
	 *
	 * @return void
	 */
	public function test_drop_password(): void {
		$instance = Occurrence_Overrides::get_instance();
		$data     = array(
			'post_type'     => 'post',
			'post_password' => 'secret',
		);

		$this->assertSame( $data, $instance->drop_password( $data ), 'Another post type keeps its password.' );
		$this->assertSame( array(), $instance->drop_password( array() ), 'Data without a post type is left alone.' );

		$data['post_type'] = Occurrence_Overrides::POST_TYPE;

		$this->assertSame( '', $instance->drop_password( $data )['post_password'] );

		$series      = $this->series();
		$override_id = $this->override(
			$series,
			self::SECOND,
			array(
				'post_title'    => 'Guest night',
				'post_password' => 'secret',
			)
		);

		$this->assertSame( 'Guest night', get_post( $override_id )->post_title, 'The rest of the save is stored.' );
		$this->assertSame( '', get_post( $override_id )->post_password, 'A save from code stores no password.' );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'event',
			)
		);

		$this->assertSame( 'event', get_post( $series )->post_password, 'The event keeps its password.' );
	}

	/**
	 * An override keeps its occurrence as its slug, even an all-digit all-day one.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_slug
	 *
	 * @return void
	 */
	public function test_keep_slug(): void {
		$instance = Occurrence_Overrides::get_instance();

		$this->assertSame(
			'20990105',
			$instance->keep_slug(
				'20990105-2',
				1,
				Occurrence_Overrides::STATUS,
				Occurrence_Overrides::POST_TYPE,
				2,
				'20990105'
			)
		);
		$this->assertSame( 'hello-2', $instance->keep_slug( 'hello-2', 1, 'publish', 'post', 0, 'hello' ) );
	}

	/**
	 * A post carrying an occurrence, as a list row does, reads that occurrence's override.
	 *
	 * @since TBD
	 *
	 * @covers ::current
	 *
	 * @return void
	 */
	public function test_current(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$row         = get_post( $series );
		$occurrence  = ( new Event( $series ) )->occurrences()->find( self::SECOND );

		$this->assertNull( $instance->current( $series ), 'No occurrence shown.' );
		$this->assertNull( $instance->current( $override_id ), 'An override is not an event.' );

		foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		$this->assertSame( $override_id, $instance->current( $row )->ID );

		$this->show( $series, self::FIRST );
		$this->assertNull( $instance->current( $series ), 'The first occurrence has none.' );
		$this->assertSame( $override_id, $instance->current( $row )->ID, "The row's own occurrence wins." );

		$draft = $instance->save( $series, self::FIRST, Occurrence_Overrides::DRAFT );

		$this->assertSame( Occurrence_Overrides::DRAFT, get_post_status( $draft ) );
		$this->assertNull( $instance->current( $series ), "A draft doesn't change its occurrence." );
		$this->assertSame( $draft, $instance->save( $series, self::FIRST ), 'A draft is found, so no second is made.' );
	}

	/**
	 * An event that stopped repeating shows its own title, content, status and meta in a list, as on its page.
	 *
	 * Its one occurrence has the key its first one had, whose changes are kept
	 * for when it repeats again.
	 *
	 * @since TBD
	 *
	 * @covers ::current
	 * @covers ::repeats
	 *
	 * @return void
	 */
	public function test_an_event_that_stopped_repeating_ignores_overrides(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$override = $this->override(
			$series,
			self::FIRST,
			array(
				'post_title'   => 'Kickoff night',
				'post_content' => 'Kickoff content.',
			)
		);

		update_post_meta( $series, 'gatherpress_online_event_link', 'https://example.org/series' );
		update_post_meta( $override, 'gatherpress_online_event_link', 'https://example.org/kickoff' );
		Occurrence_Status::set( get_post( $override ), Status::STATUS_CANCELED );

		$shown = function () use ( $series, $instance ): array {
			$row = $this->row( $series, self::FIRST );

			$GLOBALS['post'] = $row; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

			$found = array(
				$instance->current( $row )?->ID,
				get_the_title( $row ),
				$instance->single_title( $row->post_title, $row ),
				$instance->content( array( $row->post_content ), $row ),
				( new Status( $series ) )->get(),
				get_post_meta( $series, 'gatherpress_online_event_link', true ),
			);

			unset( $GLOBALS['post'] );

			return $found;
		};
		$rules = get_post_meta( $series, Rules::META_KEY, false );
		$own   = array(
			$override,
			'Kickoff night',
			'Kickoff night',
			array( 'Kickoff content.' ),
			Status::STATUS_CANCELED,
			'https://example.org/kickoff',
		);

		$this->assertSame( $own, $shown(), 'While it repeats.' );

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( array() ) );
		$this->assertSame(
			array(
				null,
				'Weekly Huddle',
				'Weekly Huddle',
				array( 'Series content.' ),
				Status::STATUS_SCHEDULED,
				'https://example.org/series',
			),
			$shown(),
			'Once it stopped.'
		);
		$this->assertSame( $override, $instance->find( $series, self::FIRST )?->ID, 'The changes are kept.' );

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( $rules ) );
		$this->assertSame( $own, $shown(), 'Once it repeats again.' );
	}

	/**
	 * An occurrence with its own title shows it, and one without shows the series'.
	 *
	 * @since TBD
	 *
	 * @covers ::title
	 * @covers ::single_title
	 *
	 * @return void
	 */
	public function test_title(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();

		$this->override( $series, self::SECOND, array( 'post_title' => 'Huddle with Nilo' ) );
		$this->override( $series, self::THIRD );

		$this->assertSame( 'Weekly Huddle', get_the_title( $series ), 'No occurrence shown.' );

		$this->show( $series, self::SECOND );
		$this->assertSame( 'Huddle with Nilo', get_the_title( $series ) );
		$this->assertSame( 'Huddle with Nilo', $instance->single_title( 'Weekly Huddle', get_post( $series ) ) );
		$this->assertSame( 'Weekly Huddle', $instance->title( 'Weekly Huddle' ), 'No post ID.' );
		$this->assertSame( 'Weekly Huddle', $instance->title( 'Weekly Huddle', null ), 'A null post ID.' );

		$this->show( $series, self::THIRD );
		$this->assertSame( 'Weekly Huddle', get_the_title( $series ), 'An override without a title.' );
		$this->assertSame( 'Weekly Huddle', $instance->single_title( 'Weekly Huddle', get_post( $series ) ) );

		$this->show( $series, self::FIRST );
		$this->assertSame( 'Weekly Huddle', get_the_title( $series ), 'An occurrence without an override.' );
	}

	/**
	 * An occurrence's own title gets the event's Protected or Private label and the title formatting.
	 *
	 * @since TBD
	 *
	 * @covers ::title
	 * @covers ::single_title
	 *
	 * @return void
	 */
	public function test_title_is_labeled_and_formatted(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND, array( 'post_title' => "Nilo's <b>night</b>" ) );
		$this->show( $series, self::SECOND );

		$this->assertSame( 'Nilo&#8217;s <b>night</b>', get_the_title( $series ), 'Formatted as a title.' );
		$this->assertSame(
			'Nilo&#8217;s night',
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
			apply_filters( 'single_post_title', 'Weekly Huddle', get_post( $series ) ),
			'Formatted, without tags, as a page title.'
		);

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);
		// The viewer entered the password, so the occurrence's title shows.
		add_filter( 'post_password_required', '__return_false' );
		$this->assertSame( 'Protected: Nilo&#8217;s <b>night</b>', get_the_title( $series ) );
		remove_filter( 'post_password_required', '__return_false' );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => '',
				'post_status'   => 'private',
			)
		);
		$this->assertSame( 'Private: Nilo&#8217;s <b>night</b>', get_the_title( $series ) );
	}

	/**
	 * A password-protected event shows its own title until the viewer enters the password.
	 *
	 * The event feed reads the next occurrence's title outside the occurrence's page, so
	 * the title filters check the password themselves.
	 *
	 * @since TBD
	 *
	 * @covers ::title
	 * @covers ::single_title
	 *
	 * @return void
	 */
	public function test_title_of_protected_event(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();

		$this->override( $series, self::SECOND, array( 'post_title' => 'Huddle with Nilo' ) );
		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);
		$this->show( $series, self::SECOND );

		$this->assertSame( 'Protected: Weekly Huddle', get_the_title( $series ), 'No password entered.' );
		$this->assertSame(
			'Weekly Huddle',
			$instance->single_title( 'Weekly Huddle', get_post( $series ) ),
			'No password entered, as a page title.'
		);

		add_filter( 'post_password_required', '__return_false' );
		$this->assertSame( 'Protected: Huddle with Nilo', get_the_title( $series ), 'Password entered.' );
		$this->assertSame(
			'Huddle with Nilo',
			$instance->single_title( 'Weekly Huddle', get_post( $series ) ),
			'Password entered, as a page title.'
		);
		remove_filter( 'post_password_required', '__return_false' );
	}

	/**
	 * The event feed names a protected event's next occurrence by the event's title until the password is entered.
	 *
	 * @since TBD
	 *
	 * @covers ::title
	 *
	 * @return void
	 */
	public function test_feed_title_of_protected_event(): void {
		$series = $this->series();

		$this->override( $series, self::FIRST, array( 'post_title' => 'Huddle with Nilo' ) );
		// Tests register the post type before pretty permalinks are on, so it has no feed rule of its own.
		add_filter(
			'rewrite_rules_array',
			static fn( array $rules ): array => array_merge(
				array( 'event/feed/?$' => 'index.php?post_type=' . Event::POST_TYPE . '&feed=feed' ),
				$rules
			)
		);
		flush_rewrite_rules( false );

		$titles = function (): array {
			$this->go_to( home_url( '/event/feed/' ) );
			$this->assertTrue( is_feed(), 'The request is for a feed.' );
			$this->assertTrue( is_post_type_archive( Event::POST_TYPE ), 'The feed is the event feed.' );

			$titles = array();

			while ( have_posts() ) {
				the_post();
				$titles[] = get_the_title_rss();
			}

			return $titles;
		};

		$this->assertSame( array( 'Huddle with Nilo' ), $titles(), 'Without a password.' );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);
		$this->assertSame( array( 'Protected: Weekly Huddle' ), $titles(), 'No password entered.' );

		add_filter( 'post_password_required', '__return_false' );
		$this->assertSame( array( 'Protected: Huddle with Nilo' ), $titles(), 'Password entered.' );
		remove_filter( 'post_password_required', '__return_false' );
	}

	/**
	 * Set when a post was last modified.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The post ID.
	 * @param string $modified The GMT date and time.
	 *
	 * @return void
	 */
	private function modified( int $post_id, string $modified ): void {
		$set = static fn( array $data ): array => array_merge( $data, array( 'post_modified_gmt' => $modified ) );

		add_filter( 'wp_insert_post_data', $set );
		wp_update_post( array( 'ID' => $post_id ) );
		remove_filter( 'wp_insert_post_data', $set );
	}

	/**
	 * The calendar entry of one of a series' occurrences.
	 *
	 * @since TBD
	 *
	 * @param int    $series        The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The VEVENT block.
	 */
	private function vevent( int $series, string $recurrence_id ): string {
		$this->show( $series, $recurrence_id );

		return ( new External( $series ) )->get_ical_event_string();
	}

	/**
	 * An occurrence's own title is the one calendars get.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\External\External::get_ical_event_string
	 * @covers \GatherPress\Core\Calendar\External\External::get_google_destination_url
	 * @covers \GatherPress\Core\Calendar\External\External::get_yahoo_destination_url
	 *
	 * @return void
	 */
	public function test_calendar_title(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND, array( 'post_title' => 'Huddle with Nilo' ) );

		$this->assertStringContainsString( 'SUMMARY:Huddle with Nilo', $this->vevent( $series, self::SECOND ) );
		$this->assertStringContainsString(
			'text=Huddle%20with%20Nilo',
			( new External( $series ) )->get_google_destination_url()
		);
		$this->assertStringContainsString(
			'title=Huddle%20with%20Nilo',
			( new External( $series ) )->get_yahoo_destination_url()
		);
		$this->assertStringContainsString( 'SUMMARY:Weekly Huddle', $this->vevent( $series, self::FIRST ) );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);

		$this->assertStringContainsString(
			'SUMMARY:Weekly Huddle',
			$this->vevent( $series, self::SECOND ),
			'A protected event keeps its own title until the password is entered.'
		);
	}

	/**
	 * A change to an occurrence raises the sequence of all of its series' entries, which share a UID.
	 *
	 * @since TBD
	 *
	 * @covers ::latest_change
	 * @covers ::overrides_of
	 * @covers \GatherPress\Core\Calendar\External\External::get_title
	 * @covers \GatherPress\Core\Calendar\External\External::get_sequence
	 * @covers \GatherPress\Core\Calendar\External\External::get_modified_gmt
	 *
	 * @return void
	 */
	public function test_calendar_sequence(): void {
		$series    = $this->series();
		$overrides = Occurrence_Overrides::get_instance();

		$this->modified( $series, '2030-01-01 10:00:00' );
		$this->assertSame( '', $overrides->latest_change( $series ), 'No occurrence has changes.' );

		$override = $this->override( $series, self::SECOND );

		$this->modified( $override, '2030-02-01 10:00:00' );

		$sequence = sprintf( "SEQUENCE:%d\r\n", strtotime( '2030-02-01 10:00:00 UTC' ) - 1577836800 );

		foreach ( array( self::FIRST, self::SECOND, self::THIRD ) as $date ) {
			$vevent = $this->vevent( $series, $date );

			$this->assertStringContainsString( 'LAST-MODIFIED:20300201T100000Z', $vevent );
			$this->assertStringContainsString( $sequence, $vevent );
		}

		Current_Occurrence::get_instance()->set( $series, array() );
		$this->assertSame(
			2,
			substr_count( ( new External( $series ) )->get_ical_event_string(), $sequence ),
			'So do the whole series and the changed occurrence in it.'
		);

		$this->modified( $series, '2030-03-01 10:00:00' );

		$this->assertStringContainsString(
			'LAST-MODIFIED:20300301T100000Z',
			$this->vevent( $series, self::SECOND ),
			'A later change to the event wins.'
		);
		$this->assertSame(
			'2030-03-01 10:00:00',
			Utility::invoke_hidden_method( new External( $series ), 'get_modified_gmt' )
		);
		$this->assertSame( '', Utility::invoke_hidden_method( new External( 0 ), 'get_modified_gmt' ) );
		$this->assertSame( '', Utility::invoke_hidden_method( new External( 0 ), 'get_title' ) );
		$this->assertSame( 'Weekly Huddle', Utility::invoke_hidden_method( new External( $series ), 'get_title' ) );

		// The first occurrence's changes are the newest, so the order they're looked up in doesn't decide.
		$this->modified( $this->override( $series, self::FIRST ), '2030-05-01 10:00:00' );
		$this->assertSame( '2030-05-01 10:00:00', $overrides->latest_change( $series ) );

		// Unpublishing an occurrence's changes still counts.
		wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => Occurrence_Overrides::DRAFT,
			)
		);
		$this->modified( $override, '2030-07-01 10:00:00' );
		$this->assertStringContainsString( 'LAST-MODIFIED:20300701T100000Z', $this->vevent( $series, self::SECOND ) );
	}

	/**
	 * Removing an occurrence's changes marks the event modified, so the sequence never drops.
	 *
	 * @since TBD
	 *
	 * @covers ::delete
	 * @covers ::touch_series
	 *
	 * @return void
	 */
	public function test_delete_marks_the_series_modified(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND );
		$this->modified( $series, '2000-01-01 00:00:00' );

		$this->assertFalse( Occurrence_Overrides::get_instance()->delete( $series, self::THIRD ) );
		$this->assertSame( '2000-01-01 00:00:00', get_post( $series )->post_modified_gmt );

		$this->assertTrue( Occurrence_Overrides::get_instance()->delete( $series, self::SECOND ) );
		$this->assertGreaterThan( '2000-01-01 00:00:00', get_post( $series )->post_modified_gmt );
	}

	/**
	 * Resetting an occurrence in the editor gives its entry the event's title without lowering its sequence.
	 *
	 * @since TBD
	 *
	 * @covers ::touch_series
	 *
	 * @return void
	 */
	public function test_reset_keeps_the_calendar_sequence(): void {
		$series   = $this->series();
		$override = $this->override( $series, self::SECOND, array( 'post_title' => 'Huddle with Nilo' ) );
		$sequence = static fn( string $vevent ): int => (int) preg_replace( '/^.*SEQUENCE:(\d+).*$/s', '$1', $vevent );
		$request  = new WP_REST_Request( 'DELETE', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override );

		$this->modified( $series, '2021-01-01 10:00:00' );
		$this->modified( $override, '2022-01-01 10:00:00' );

		$before = $this->vevent( $series, self::SECOND );

		$this->assertStringContainsString( 'SUMMARY:Huddle with Nilo', $before );
		$this->assertStringContainsString( 'LAST-MODIFIED:20220101T100000Z', $before );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request->set_param( 'force', true );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$after = $this->vevent( $series, self::SECOND );

		$this->assertStringContainsString( 'SUMMARY:Weekly Huddle', $after );
		$this->assertGreaterThan( $sequence( $before ), $sequence( $after ) );
	}

	/**
	 * Deleting a series doesn't save it again for each override deleted with it, nor does deleting another post.
	 *
	 * @since TBD
	 *
	 * @covers ::touch_series
	 *
	 * @return void
	 */
	public function test_deleting_a_series_does_not_save_it(): void {
		$series = $this->series();
		$saved  = array();
		$record = static function ( int $post_id ) use ( &$saved ): void {
			$saved[] = $post_id;
		};
		$page   = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		$this->override( $series, self::SECOND );

		add_action( 'save_post', $record );
		wp_delete_post( $page, true );
		wp_delete_post( $series, true );
		remove_action( 'save_post', $record );

		$this->assertNull( get_post( $series ) );
		$this->assertSame( array(), $saved );
	}

	/**
	 * An occurrence with its own content renders it, split at its own page breaks.
	 *
	 * @since TBD
	 *
	 * @covers ::content
	 * @covers ::paginate
	 *
	 * @return void
	 */
	public function test_content(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$post     = get_post( $series );

		$this->override( $series, self::SECOND, array( 'post_content' => 'Occurrence content.' ) );
		$this->override( $series, self::THIRD, array( 'post_title' => 'Title only' ) );

		$this->show( $series, self::SECOND );
		$this->assertSame( 'Occurrence content.', get_the_content( null, false, $post ) );

		$this->show( $series, self::THIRD );
		$this->assertSame( 'Series content.', get_the_content( null, false, $post ), 'An override without content.' );

		$this->assertSame(
			array( "One\n", "\nTwo" ),
			Utility::invoke_hidden_method(
				$instance,
				'paginate',
				array( "<!--nextpage-->\nOne\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\nTwo" )
			),
			'Split at each break as core splits a page break block, ignoring one at the start.'
		);
		$this->assertSame( array( 'Whole' ), Utility::invoke_hidden_method( $instance, 'paginate', array( 'Whole' ) ) );
		$this->assertSame(
			array( 'One', 'Two' ),
			Utility::invoke_hidden_method( $instance, 'paginate', array( 'One<!--nextpage-->Two' ) ),
			'A break after text.'
		);
	}

	/**
	 * The Post Content block links an occurrence's own pages when only the occurrence's content has page breaks.
	 *
	 * @since TBD
	 *
	 * @covers ::page_links
	 *
	 * @return void
	 */
	public function test_page_links(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$paged    = '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->'
			. "\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n"
			. '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->';
		$render   = static function ( string $tag ) use ( $series ): string {
			$parsed = parse_blocks( sprintf( '<!-- wp:post-content {"tagName":"%s"} /-->', $tag ) )[0];

			return ( new WP_Block( $parsed, array( 'postId' => $series ) ) )->render();
		};
		$wrapped  = static fn( mixed $tag ): string => $instance->page_links(
			'<div class="wrapped"><p>One</p></div>',
			array( 'attrs' => array( 'tagName' => $tag ) ),
			new WP_Block( array( 'blockName' => 'core/post-content' ), array( 'postId' => $series ) )
		);
		$show     = function ( string $recurrence_id ) use ( $series ): void {
			$this->show( $series, $recurrence_id );
			setup_postdata( get_post( $series ) );
		};

		$this->override( $series, self::SECOND, array( 'post_content' => $paged ) );
		$this->override( $series, self::THIRD, array( 'post_content' => 'One page.' ) );

		$this->go_to( get_permalink( $series ) );
		the_post();

		$show( self::SECOND );
		$in_div   = $render( 'div' );
		$in_main  = $render( 'main' );
		$fallback = array( $wrapped( '' ), $wrapped( 5 ), $wrapped( 'main><script' ) );

		$show( self::THIRD );
		$one_page = $render( 'div' );

		wp_update_post(
			array(
				'ID'           => $series,
				'post_content' => $paged,
			)
		);
		$this->go_to( get_permalink( $series ) );
		the_post();
		$show( self::SECOND );
		$both = $render( 'div' );

		wp_reset_postdata();

		$this->assertMatchesRegularExpression( '#>One</p>.*post-page-numbers.*</p></div>$#s', $in_div );
		$this->assertMatchesRegularExpression(
			'#^<main .*post-page-numbers.*</p></main>$#s',
			$in_main,
			"Inside the block's own wrapper, whatever its tag."
		);

		foreach ( $fallback as $content ) {
			$this->assertMatchesRegularExpression(
				'#<p>One</p>.*post-page-numbers.*</p></div>$#s',
				$content,
				'An empty, non-string or unsafe tag is a div, as the block makes it.'
			);
		}

		$this->assertStringNotContainsString( 'post-page-numbers', $one_page, 'An occurrence without page breaks.' );
		$this->assertSame(
			1,
			substr_count( $both, 'post-nav-links' ),
			'Failed to assert one set of links when the series has page breaks too.'
		);
		$this->assertSame(
			'No wrapper',
			$instance->page_links( 'No wrapper', array(), new WP_Block( array( 'blockName' => 'core/post-content' ) ) )
		);
	}

	/**
	 * A save checks the occurrence once it holds the schedule's lock, so an occurrence removed meanwhile gets no
	 * override.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 * @covers ::has_occurrence
	 * @covers ::no_such_occurrence
	 *
	 * @return void
	 */
	public function test_save_checks_the_occurrence_under_the_schedule_lock(): void {
		$series  = $this->series();
		$changed = false;

		// The schedule moves to Tuesdays just as the save asks for the lock.
		$change = static function ( string $query ) use ( $series, &$changed ): string {
			if ( ! $changed && str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
				$changed = true;

				( new Event( $series ) )->rules()->replace(
					array(
						array(
							'starts_on' => '2099-01-06',
							'rrule'     => 'FREQ=WEEKLY;BYDAY=TU',
							'times'     => array( '19:00' ),
							'timezone'  => 'UTC',
							'duration'  => 60,
						),
					)
				);
			}

			return $query;
		};

		add_filter( 'query', $change );
		$result = Occurrence_Overrides::get_instance()->save( $series, self::SECOND );
		remove_filter( 'query', $change );

		$this->assertTrue( $changed );
		$this->assertWPError( $result, 'Failed to assert the removed occurrence is refused.' );
		$this->assertSame( 'gatherpress_occurrence_not_found', $result->get_error_code() );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'   => Occurrence_Overrides::POST_TYPE,
					'post_status' => 'any',
					'post_parent' => $series,
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * A delete finds and removes the override while holding the schedule's lock, and removes nothing without it.
	 *
	 * @since TBD
	 *
	 * @covers ::delete
	 *
	 * @return void
	 */
	public function test_delete_holds_the_schedule_lock(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$held        = new ReflectionProperty( Lock::class, 'held' );
		$lock        = ( new Lock( $series, 'rules' ) )->name;
		$busy        = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;

		add_filter( 'query', $busy );
		$refused = Occurrence_Overrides::get_instance()->delete( $series, self::SECOND );
		remove_filter( 'query', $busy );

		$this->assertFalse( $refused, 'Failed to assert a busy lock removes nothing.' );
		$this->assertInstanceOf( WP_Post::class, get_post( $override_id ) );

		$locked = array();
		$record = static function ( string $query ) use ( $held, $lock, &$locked ): string {
			if ( preg_match( '/^DELETE FROM `?\w*posts`? /', $query ) ) {
				$locked[] = isset( $held->getValue()[ $lock ] );
			}

			return $query;
		};

		add_filter( 'query', $record );
		$deleted = Occurrence_Overrides::get_instance()->delete( $series, self::SECOND );
		remove_filter( 'query', $record );

		$this->assertTrue( $deleted );
		$this->assertSame( array( true ), $locked, 'Failed to assert the delete holds the schedule lock.' );
	}

	/**
	 * The second page of an occurrence keeps its occurrence through core's canonical redirect.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::setup_hooks
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::resolve
	 *
	 * @return void
	 */
	public function test_occurrence_page_two_keeps_its_occurrence(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND, array( 'post_content' => self::two_pages() ) );

		$this->with_pretty_permalinks(
			function () use ( $series ): void {
				$url        = Occurrence_Pages::url( get_permalink( $series ), self::SECOND ) . '2/';
				$redirected = array();
				$capture    = static function ( $to ) use ( &$redirected ) {
					$redirected[] = $to;

					return false;
				};

				$this->go_to( $url );
				add_filter( 'redirect_canonical', $capture );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, not a GatherPress one.
				do_action( 'template_redirect' );
				remove_filter( 'redirect_canonical', $capture );

				$this->assertSame( array(), array_diff( $redirected, array( $url ) ), 'Failed to assert it stays.' );
				$this->assertFalse( is_404() );
			}
		);
	}

	/**
	 * A repeating event's plain URL counts the pages of its next occurrence, and a page of it goes to that occurrence's
	 * page.
	 *
	 * @since TBD
	 *
	 * @covers ::check_page
	 *
	 * @return void
	 */
	public function test_check_page_on_the_plain_url(): void {
		$series = $this->series();

		// The next occurrence, which the plain URL goes to.
		$this->override( $series, self::FIRST, array( 'post_content' => self::two_pages() ) );

		$this->with_pretty_permalinks(
			function () use ( $series ): void {
				$redirected = null;
				$capture    = static function ( $to ) use ( &$redirected ) {
					$redirected = $to;

					return false;
				};

				$this->go_to( get_permalink( $series ) . '2/' );
				$this->assertFalse( is_404(), "Failed to assert the plain URL's second page is found." );

				add_filter( 'wp_redirect', $capture );
				Occurrence_Pages::get_instance()->resolve();
				remove_filter( 'wp_redirect', $capture );

				$this->assertSame( Occurrence_Pages::url( get_permalink( $series ), self::FIRST ) . '2/', $redirected );

				$this->go_to( get_permalink( $series ) . '3/' );
				$this->assertTrue( is_404(), 'A page the occurrence does not have.' );
			}
		);
	}

	/**
	 * An event behind its password has its pages counted by core, so its occurrences' page counts aren't revealed.
	 *
	 * @since TBD
	 *
	 * @covers ::check_page
	 *
	 * @return void
	 */
	public function test_check_page_behind_a_password(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND, array( 'post_content' => self::two_pages() ) );
		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);

		$this->with_pretty_permalinks(
			function () use ( $series ): void {
				$this->go_to( Occurrence_Pages::url( get_permalink( $series ), self::SECOND ) . '2/' );

				$this->assertTrue( is_404(), "Failed to assert the event's own page count answers." );
			}
		);
	}

	/**
	 * An occurrence can set its own value for an ordinary key, not for one always read from its series.
	 *
	 * @since TBD
	 *
	 * @covers ::overridable
	 *
	 * @return void
	 */
	public function test_overridable(): void {
		$overridable = static fn( string $key ): bool => Utility::invoke_hidden_method(
			Occurrence_Overrides::get_instance(),
			'overridable',
			array( $key )
		);

		$this->assertTrue( $overridable( 'gatherpress_capacity' ), 'An ordinary key.' );
		$this->assertFalse( $overridable( 'gatherpress_timezone' ), 'A series-only key.' );
		$this->assertFalse( $overridable( '_edit_lock' ), 'An editing key.' );
		$this->assertFalse( $overridable( '_wp_old_slug' ), "A key of WordPress's own." );
	}

	/**
	 * An occurrence's page is found by its own page count, with pretty and plain permalinks.
	 *
	 * @since TBD
	 *
	 * @covers ::check_page
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::add_rewrite_rules
	 *
	 * @return void
	 */
	public function test_check_page(): void {
		global $wp_rewrite;

		$series = $this->series();
		$paged  = '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->'
			. "\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n"
			. '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->';

		$this->override( $series, self::SECOND, array( 'post_content' => $paged ) );
		$this->override( $series, self::THIRD, array( 'post_title' => 'Title only' ) );

		$this->set_permalink_structure( '/%postname%/' );

		try {
			// Registered while permalinks were plain, so the event type gets its pretty link now.
			get_post_type_object( Event::POST_TYPE )->add_rewrite_rules();
			Occurrence_Pages::get_instance()->add_rewrite_rules();
			$wp_rewrite->flush_rules( false );

			$date = Occurrence_Pages::url( get_permalink( $series ), self::SECOND );

			$this->go_to( $date . '2/' );
			$this->assertFalse( is_404(), "Failed to assert the occurrence's second page is found." );
			$this->assertSame( 2, (int) get_query_var( 'page' ) );

			$this->go_to( $date . '3/' );
			$this->assertTrue( is_404(), 'A page the occurrence does not have.' );

			$this->go_to( Occurrence_Pages::url( get_permalink( $series ), self::THIRD ) . '2/' );
			$this->assertTrue( is_404(), "An occurrence without content of its own has the series' pages." );
		} finally {
			$wp_rewrite->remove_permastruct( Event::POST_TYPE );
			$this->set_permalink_structure( '' );
		}

		$this->go_to( add_query_arg( 'page', 2, Occurrence_Pages::url( get_permalink( $series ), self::SECOND ) ) );
		$this->assertFalse( is_404(), 'And with plain permalinks.' );

		$instance = Occurrence_Overrides::get_instance();
		$query    = new WP_Query( array( 'p' => $this->factory()->post->create() ) );

		$query->set( 'page', 2 );
		$query->set( Occurrence_Pages::QUERY_VAR, self::SECOND );

		$this->assertTrue( $instance->check_page( true, $query ), 'Handled already.' );
		$this->assertFalse( $instance->check_page( false, $query ), 'A post that is not an event.' );

		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$query   = new WP_Query(
			array(
				'p'         => $one_off,
				'post_type' => Event::POST_TYPE,
			)
		);

		$query->set( 'page', 2 );
		$this->assertFalse( $instance->check_page( false, $query ), 'An event without repeat rules.' );

		$query = new WP_Query(
			array(
				'p'         => $series,
				'post_type' => Event::POST_TYPE,
			)
		);

		$query->set( 'page', 2 );
		$query->set( Occurrence_Pages::QUERY_VAR, '20990101T000000' );
		$this->assertFalse( $instance->check_page( false, $query ), 'An occurrence not on the schedule.' );
	}

	/**
	 * An occurrence with its own excerpt shows it, and one without shows the series'.
	 *
	 * @since TBD
	 *
	 * @covers ::excerpt
	 *
	 * @return void
	 */
	public function test_excerpt(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND, array( 'post_excerpt' => 'Occurrence excerpt.' ) );
		$this->override( $series, self::THIRD, array( 'post_title' => 'Title only' ) );

		$this->show( $series, self::SECOND );
		$this->assertSame( 'Occurrence excerpt.', get_the_excerpt( $series ) );

		$this->show( $series, self::THIRD );
		$this->assertSame( 'Series excerpt.', get_the_excerpt( $series ), 'An override without an excerpt.' );
	}

	/**
	 * The excerpt filter takes what older callers pass: no post, a post ID or a missing excerpt.
	 *
	 * @since TBD
	 *
	 * @covers ::excerpt
	 *
	 * @return void
	 */
	public function test_excerpt_from_older_callers(): void {
		$series = $this->series();

		$this->override( $series, self::SECOND, array( 'post_excerpt' => 'Occurrence excerpt.' ) );
		$this->show( $series, self::SECOND );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertSame( 'Theme text.', apply_filters( 'get_the_excerpt', 'Theme text.' ), 'No post.' );
		$this->assertSame(
			'Occurrence excerpt.',
			apply_filters( 'get_the_excerpt', 'Theme text.', $series ),
			'A post ID.'
		);
		$this->assertSame(
			'Occurrence excerpt.',
			apply_filters( 'get_the_excerpt', null, (string) $series ),
			'No excerpt.'
		);
		$this->assertSame(
			'Theme text.',
			apply_filters( 'get_the_excerpt', 'Theme text.', array( $series ) ),
			'Not a post.'
		);
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * An occurrence with its own venue shows it, and one without shows the series'.
	 *
	 * @since TBD
	 *
	 * @covers ::terms
	 *
	 * @return void
	 */
	public function test_terms(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$hall        = wp_insert_term( 'Hall', Venue::TAXONOMY, array( 'slug' => '_hall' ) );
		$park        = wp_insert_term( 'Park', Venue::TAXONOMY, array( 'slug' => '_park' ) );
		$names       = static fn( int $post_id ): array => wp_list_pluck(
			(array) get_the_terms( $post_id, Venue::TAXONOMY ),
			'name'
		);

		Occurrence_Overrides::get_instance()->register_taxonomies();
		wp_set_object_terms( $series, array( $hall['term_id'] ), Venue::TAXONOMY );
		wp_set_object_terms( $override_id, array( $park['term_id'] ), Venue::TAXONOMY );

		$this->assertSame( array( 'Hall' ), $names( $series ), 'No occurrence shown.' );

		$this->show( $series, self::SECOND );
		$this->assertSame( array( 'Park' ), $names( $series ) );
		$this->assertFalse( get_the_terms( $series, Topic::TAXONOMY ), 'No topics on either.' );

		$this->show( $series, self::FIRST );
		$this->assertSame( array( 'Hall' ), $names( $series ), 'An occurrence without an override.' );
	}

	/**
	 * An occurrence at a venue that isn't published hides that venue, as the event's own venue would be.
	 *
	 * The occurrence's venue reaches the venue checks through the same terms as the
	 * event's, so a venue moved back to draft is hidden on the occurrence that uses
	 * it, and the series' published venue still shows on the other occurrences.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Venue\Setup::is_event_venue_hidden
	 *
	 * @return void
	 */
	public function test_an_occurrence_at_an_unpublished_venue_hides_it(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$setup       = Venue_Setup::get_instance();
		$venue       = function ( string $name ): int {
			return $this->factory()->post->create(
				array(
					'post_type'   => Venue::POST_TYPE,
					'post_title'  => ucfirst( $name ),
					'post_name'   => $name,
					'post_status' => 'publish',
				)
			);
		};

		$venue( 'hall' );
		$park = $venue( 'park' );

		Occurrence_Overrides::get_instance()->register_taxonomies();
		wp_set_object_terms( $series, '_hall', Venue::TAXONOMY );
		wp_set_object_terms( $override_id, '_park', Venue::TAXONOMY );
		wp_update_post(
			array(
				'ID'          => $park,
				'post_status' => 'draft',
			)
		);
		wp_set_current_user( 0 );

		$this->show( $series, self::SECOND );
		$this->assertTrue(
			$setup->is_event_venue_hidden( get_post( $series ) ),
			'The occurrence\'s draft venue is hidden.'
		);

		$this->show( $series, self::FIRST );
		$this->assertFalse( $setup->is_event_venue_hidden( get_post( $series ) ), 'The series\' venue still shows.' );
	}

	/**
	 * A list row's occurrence hides what the event's own response hides, and keeps a title of "0".
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_content
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_excerpt
	 *
	 * @return void
	 */
	public function test_rest_fields_hides_what_the_event_hides(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$rest        = Occurrence_Rest_Fields::get_instance();
		$series      = $this->series();
		$override_id = $this->override(
			$series,
			self::SECOND,
			array(
				'post_title'   => '0',
				'post_content' => 'Nilo brings cake.',
				'post_excerpt' => 'Nilo hosts.',
			)
		);
		$row         = static function () use ( $series ): WP_Post {
			$post       = clone get_post( $series );
			$occurrence = ( new Event( $series ) )->occurrences()->find( self::SECOND );

			foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
				$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
			}

			return $post;
		};

		// A published venue, since a venue term with no venue behind it is hidden from viewers.
		$this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_title'  => 'Hall',
				'post_name'   => 'hall',
				'post_status' => 'publish',
			)
		);

		$hall = array( 'term_id' => (int) get_term_by( 'slug', '_hall', Venue::TAXONOMY )->term_id );

		register_taxonomy( 'gp_not_in_rest', Event::POST_TYPE, array( 'show_in_rest' => false ) );
		$instance->register_taxonomies();
		$tag = wp_insert_term( 'Hidden', 'gp_not_in_rest' );
		wp_set_object_terms( $override_id, array( $hall['term_id'] ), Venue::TAXONOMY );
		wp_set_object_terms( $override_id, array( $tag['term_id'] ), 'gp_not_in_rest' );

		$open = $rest->rest_fields( $row() );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);
		wp_set_current_user( 0 );

		$locked  = $rest->rest_fields( $row() );
		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( 'password', 'secret' );
		$unlocked = $rest->rest_fields( $row(), $request );

		unregister_taxonomy( 'gp_not_in_rest' );

		$this->assertSame( '0', $open['title'], 'A title of "0" is the occurrence\'s own, as on the front end.' );
		$this->assertSame( 'Nilo hosts.', $open['excerpt'] );
		$this->assertSame(
			array( Venue::TAXONOMY => array( $hall['term_id'] ) ),
			$open['terms'],
			'Only taxonomies in REST.'
		);
		$this->assertStringContainsString( 'Nilo brings cake.', $open['content'] );
		$this->assertArrayNotHasKey( 'content', $locked, "The event's password hides the content." );
		$this->assertStringContainsString( 'Nilo brings cake.', $unlocked['content'], 'The password unlocks it.' );
		$this->assertArrayNotHasKey( 'excerpt', $locked, "The event's password hides the excerpt." );
		$this->assertArrayNotHasKey( 'terms', $locked, "The event's password hides the venue." );
		$this->assertArrayNotHasKey( 'title', $locked, "The event's password hides the title." );
		$this->assertSame( '0', $unlocked['title'], 'The password unlocks the title.' );
		$this->assertSame( 'Nilo hosts.', $unlocked['excerpt'], 'The password unlocks the excerpt.' );
		$this->assertSame( array( Venue::TAXONOMY => array( $hall['term_id'] ) ), $unlocked['terms'] );
	}

	/**
	 * A post type outside the REST API has no response, so it has no fields of its own to give.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::own_rest_fields
	 *
	 * @return void
	 */
	public function test_own_rest_fields_without_a_rest_controller(): void {
		register_post_type( 'gp_hidden_event', array( 'show_in_rest' => false ) );

		try {
			$post = get_post( $this->factory()->post->create( array( 'post_type' => 'gp_hidden_event' ) ) );

			$this->assertSame(
				array(),
				Occurrence_Rest_Fields::get_instance()->own_rest_fields( $post, new WP_REST_Request( 'GET', '/' ) )
			);
		} finally {
			unregister_post_type( 'gp_hidden_event' );
		}
	}

	/**
	 * A list row's occurrence sends only what its override sets, for the editor's blocks.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_content
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_excerpt
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 *
	 * @return void
	 */
	public function test_rest_fields(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$rest        = Occurrence_Rest_Fields::get_instance();
		$series      = $this->series();
		$override_id = $this->override(
			$series,
			self::SECOND,
			array(
				'post_title'   => 'Huddle with Nilo',
				'post_content' => 'Nilo brings <em>cake</em>.<!--nextpage-->Page two.',
				'post_excerpt' => 'Nilo hosts.',
			)
		);
		$park        = wp_insert_term( 'Park', Venue::TAXONOMY, array( 'slug' => '_park' ) );
		$row         = static function ( string $recurrence_id ) use ( $series ): WP_Post {
			$post       = clone get_post( $series );
			$occurrence = ( new Event( $series ) )->occurrences()->find( $recurrence_id );

			foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
				$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
			}

			return $post;
		};

		// Someone who can edit the event, who gets its online link.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->override( $series, self::THIRD );
		$instance->register_taxonomies();
		wp_set_object_terms( $override_id, array( $park['term_id'] ), Venue::TAXONOMY );
		update_post_meta( $override_id, '_thumbnail_id', 42 );
		// Core's test case unregisters meta between tests.
		Meta::get_instance()->register( Event::POST_TYPE );
		update_post_meta( $series, 'gatherpress_guest_limit', 1 );
		update_post_meta( $override_id, 'gatherpress_guest_limit', '3' );
		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.org/nilo' );
		// Not the occurrence's to set, hidden behind a password, and not in the REST API.
		update_post_meta( $override_id, 'gatherpress_timezone', 'Europe/Paris' );
		update_post_meta( $override_id, 'geo_address', 'Somewhere' );
		update_post_meta( $override_id, 'gp_not_in_rest', 'private' );

		$this->assertSame( array(), $rest->rest_fields( get_post( $series ) ), 'No occurrence.' );
		$this->assertSame( array(), $rest->rest_fields( $row( self::FIRST ) ), 'An occurrence without an override.' );
		$this->assertSame( array(), $rest->rest_fields( $row( self::THIRD ) ), 'An override that sets nothing.' );

		$fields  = $rest->rest_fields( $row( self::SECOND ) );
		$content = $fields['content'] ?? '';

		unset( $fields['content'] );

		$this->assertSame(
			array(
				'title'          => 'Huddle with Nilo',
				'excerpt'        => 'Nilo hosts.',
				'featured_media' => 42,
				'terms'          => array( Venue::TAXONOMY => array( $park['term_id'] ) ),
				'meta'           => array(
					'gatherpress_guest_limit'       => 3,
					'gatherpress_online_event_link' => 'https://example.org/nilo',
				),
			),
			$fields,
			"Only the meta the occurrence sets, typed as the event's response types it."
		);
		$this->assertSame( '<p>Nilo brings <em>cake</em>.</p>', trim( $content ), 'The first page, rendered.' );
		$this->assertNull(
			Current_Occurrence::get_instance()->get( $series ),
			'The event shows no occurrence once its meta is read.'
		);

		// An occurrence shown without a row, as on its own page, sends the same meta.
		$this->show( $series, self::SECOND );
		$this->assertSame( 3, $rest->rest_fields( get_post( $series ) )['meta']['gatherpress_guest_limit'] );
		$this->assertSame(
			self::SECOND,
			Current_Occurrence::get_instance()->get( $series )['recurrence_id'] ?? '',
			'The occurrence shown before is shown again.'
		);
	}

	/**
	 * A list row's online event link is only given to an editor, or to whoever may see it on the occurrence's page.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 *
	 * @return void
	 */
	public function test_rest_fields_hides_the_online_event_link(): void {
		$instance    = Occurrence_Rest_Fields::get_instance();
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$row         = static function () use ( $series ): WP_Post {
			$post       = clone get_post( $series );
			$occurrence = ( new Event( $series ) )->occurrences()->find( self::SECOND );

			foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
				$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
			}

			return $post;
		};
		$link        = static fn(): string => $instance->rest_fields( $row() )['meta']['gatherpress_online_event_link'];

		// Core's test case unregisters meta between tests.
		Meta::get_instance()->register( Event::POST_TYPE );
		update_post_meta( $series, 'gatherpress_online_event_link', 'https://example.org/series' );
		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.org/nilo' );

		wp_set_current_user( 0 );
		$this->assertSame( '', $link(), 'Failed to assert a visitor who is not attending gets no link.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', $link(), 'Nor does a member who is not attending.' );

		add_filter( 'gatherpress_force_online_event_link', '__return_true' );
		$this->assertSame(
			'https://example.org/nilo',
			$link(),
			"Shown on the occurrence's terms, with the occurrence's link."
		);
		remove_filter( 'gatherpress_force_online_event_link', '__return_true' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'https://example.org/nilo', $link(), 'An editor gets the link to edit.' );
	}

	/**
	 * A list row's online event link follows the viewer's RSVP to that occurrence, not to another.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::occurrence_rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 *
	 * @return void
	 */
	public function test_rest_fields_gives_the_link_of_the_occurrence_attended(): void {
		$this->extend_index_horizon();

		$instance = Occurrence_Rest_Fields::get_instance();
		$series   = $this->series();
		$second   = $this->override( $series, self::SECOND );
		$third    = $this->override( $series, self::THIRD );
		$member   = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$link     = fn( string $date ): string => $instance->rest_fields( $this->row( $series, $date ) )['meta']
			['gatherpress_online_event_link'] ?? 'missing';

		// Core's test case unregisters meta between tests.
		Meta::get_instance()->register( Event::POST_TYPE );
		update_post_meta( $second, 'gatherpress_online_event_link', 'https://example.org/second' );
		update_post_meta( $third, 'gatherpress_online_event_link', 'https://example.org/third' );
		( new Rsvp( $series, self::SECOND ) )->save( $member, 'attending' );
		wp_set_current_user( $member );

		$this->assertSame(
			'https://example.org/second',
			$link( self::SECOND ),
			'Failed to assert the occurrence attended gives its link.'
		);
		$this->assertSame( '', $link( self::THIRD ), 'Failed to assert a date not attended gives none.' );
	}

	/**
	 * An occurrence's content renders as its own occurrence, so a block showing the occurrence shows the row's.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::occurrence_rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_content
	 *
	 * @return void
	 */
	public function test_rest_fields_renders_content_as_the_rows_occurrence(): void {
		$instance = Occurrence_Rest_Fields::get_instance();
		$series   = $this->series();
		$block    = '<!-- wp:gatherpress/event-date {"displayType":"start"} /-->';
		$global   = $GLOBALS['post'] ?? null;

		$this->override( $series, self::SECOND, array( 'post_content' => $block ) );
		$this->override( $series, self::THIRD, array( 'post_content' => $block ) );
		$this->show( $series, self::FIRST );

		$second = $instance->rest_fields( $this->row( $series, self::SECOND ) )['content'] ?? '';
		$third  = $instance->rest_fields( $this->row( $series, self::THIRD ) )['content'] ?? '';

		$this->assertStringContainsString(
			'January 12, 2099',
			$second,
			"Failed to assert the second occurrence's own day."
		);
		$this->assertStringContainsString(
			'January 19, 2099',
			$third,
			"Failed to assert the third occurrence's own day."
		);
		$this->assertSame(
			self::FIRST,
			Current_Occurrence::get_instance()->get( $series )['recurrence_id'] ?? '',
			'The occurrence shown before is shown again.'
		);
		$this->assertSame( $global, $GLOBALS['post'] ?? null, 'So is the global post.' );
	}

	/**
	 * An excerpt made from an occurrence's content is long enough for the Excerpt block's longest setting.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_excerpt
	 *
	 * @return void
	 */
	public function test_rest_fields_makes_an_excerpt_the_block_can_trim(): void {
		$instance = Occurrence_Rest_Fields::get_instance();
		$series   = $this->series();
		$words    = static fn( int $count ): string => implode( ' ', array_fill( 0, $count, 'word' ) );

		wp_update_post(
			array(
				'ID'           => $series,
				'post_excerpt' => '',
			)
		);
		$override_id = $this->override( $series, self::SECOND, array( 'post_content' => $words( 70 ) ) );
		$excerpt     = fn(): string => $instance->rest_fields( $this->row( $series, self::SECOND ) )['excerpt'] ?? '';

		$this->assertSame( $words( 70 ), $excerpt(), "Failed to assert it isn't cut at WordPress's 55 words." );

		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_content' => $words( 120 ),
			)
		);

		$this->assertSame( 100, substr_count( $excerpt(), 'word' ), "Failed to assert it's cut at the block's most." );
		$this->assertFalse( has_filter( 'excerpt_length' ), 'The length is put back.' );
	}

	/**
	 * An occurrence's meta keeps the name its key has in the REST API.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_names
	 *
	 * @return void
	 */
	public function test_rest_fields_keeps_a_meta_keys_rest_name(): void {
		$instance = Occurrence_Rest_Fields::get_instance();
		$series   = $this->series();

		register_post_meta(
			Event::POST_TYPE,
			'meetup_note',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => array( 'name' => 'meetupNote' ),
			)
		);
		register_post_meta(
			Event::POST_TYPE,
			'meetup_room',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);

		$override_id = $this->override( $series, self::SECOND );

		update_post_meta( $override_id, 'meetup_note', 'Bring cake.' );
		update_post_meta( $override_id, 'meetup_room', 'Room 2' );

		$meta = $instance->rest_fields( $this->row( $series, self::SECOND ) )['meta'] ?? array();

		unregister_post_meta( Event::POST_TYPE, 'meetup_note' );
		unregister_post_meta( Event::POST_TYPE, 'meetup_room' );

		$this->assertSame(
			array(
				'meetupNote'  => 'Bring cake.',
				'meetup_room' => 'Room 2',
			),
			$meta,
			'Failed to assert a renamed key is given by its REST name.'
		);
	}

	/**
	 * An occurrence's meta keeps to the request's context, as the event's own does.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 *
	 * @return void
	 */
	public function test_rest_meta_follows_the_requests_context(): void {
		$series = $this->series();

		register_post_meta(
			Event::POST_TYPE,
			'meetup_secret',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => array( 'schema' => array( 'context' => array( 'edit' ) ) ),
			)
		);
		register_post_meta(
			Event::POST_TYPE,
			'meetup_room',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);

		$override_id = $this->override( $series, self::SECOND );

		update_post_meta( $override_id, 'meetup_secret', 'Door code 1234.' );
		update_post_meta( $override_id, 'meetup_room', 'Room 2' );
		$this->show( $series, self::SECOND );

		$meta = function ( string $context ) use ( $series, $override_id ): array {
			$request = null;

			if ( '' !== $context ) {
				$request = new WP_REST_Request( 'GET' );
				$request->set_param( 'context', $context );
			}

			return Utility::invoke_hidden_method(
				Occurrence_Rest_Fields::get_instance(),
				'rest_meta',
				array( get_post( $series ), get_post( $override_id ), $request )
			);
		};

		$view = $meta( 'view' );
		$edit = $meta( 'edit' );
		$none = $meta( '' );

		unregister_post_meta( Event::POST_TYPE, 'meetup_secret' );
		unregister_post_meta( Event::POST_TYPE, 'meetup_room' );

		$this->assertSame( array( 'meetup_room' => 'Room 2' ), $view, 'Failed to assert an edit-only key is hidden.' );
		$this->assertSame( 'Door code 1234.', $edit['meetup_secret'] ?? null, 'Given for an edit request.' );
		$this->assertSame( $view, $none, 'Without a request, read as a view.' );
	}

	/**
	 * An occurrence's online event link is hidden under the name a plugin gives it in the REST API too.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_names
	 *
	 * @return void
	 */
	public function test_rest_meta_hides_a_renamed_online_event_link(): void {
		$series = $this->series();

		unregister_post_meta( Event::POST_TYPE, 'gatherpress_online_event_link' );
		register_post_meta(
			Event::POST_TYPE,
			'gatherpress_online_event_link',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => array( 'name' => 'joinUrl' ),
			)
		);

		$override_id = $this->override( $series, self::SECOND );

		update_post_meta( $series, 'gatherpress_online_event_link', 'https://example.org/series' );
		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.org/nilo' );
		$this->show( $series, self::SECOND );

		$link = static fn(): ?string => Utility::invoke_hidden_method(
			Occurrence_Rest_Fields::get_instance(),
			'rest_meta',
			array( get_post( $series ), get_post( $override_id ), null )
		)['joinUrl'] ?? null;

		wp_set_current_user( 0 );
		$hidden = $link();
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$shown = $link();

		unregister_post_meta( Event::POST_TYPE, 'gatherpress_online_event_link' );

		$this->assertSame( '', $hidden, 'Failed to assert a visitor gets no link under its REST name.' );
		$this->assertSame( 'https://example.org/nilo', $shown, 'An editor gets the link to edit.' );
	}

	/**
	 * An occurrence's meta is empty when it sets none of the keys it may.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 *
	 * @return void
	 */
	public function test_rest_meta_without_own_meta(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Occurrence_Rest_Fields::get_instance(),
				'rest_meta',
				array( get_post( $series ), get_post( $override_id ), null )
			)
		);
	}

	/**
	 * Meta keys go by their REST names, or their own where they have none.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_names
	 *
	 * @return void
	 */
	public function test_rest_names(): void {
		register_post_meta(
			Event::POST_TYPE,
			'meetup_note',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => array( 'name' => 'meetupNote' ),
			)
		);
		register_post_meta(
			Event::POST_TYPE,
			'meetup_room',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => array( 'name' => '' ),
			)
		);

		$names = Utility::invoke_hidden_method(
			Occurrence_Rest_Fields::get_instance(),
			'rest_names',
			array( Event::POST_TYPE, array( 'meetup_note', 'meetup_room', 'meetup_unregistered' ) )
		);

		unregister_post_meta( Event::POST_TYPE, 'meetup_note' );
		unregister_post_meta( Event::POST_TYPE, 'meetup_room' );

		$this->assertSame( array( 'meetupNote', 'meetup_room', 'meetup_unregistered' ), $names );
	}

	/**
	 * A row's venue terms are hidden when any venue its occurrence sets has a password, not only the first.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::is_venue_hidden
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::occurrence_rest_fields
	 *
	 * @return void
	 */
	public function test_is_venue_hidden(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$owner       = $this->factory()->user->create( array( 'role' => 'editor' ) );
		$venue       = function ( string $title, string $password ) use ( $owner ): string {
			$venue_id = $this->factory()->post->create(
				array(
					'post_type'     => Venue::POST_TYPE,
					'post_status'   => 'publish',
					'post_title'    => $title,
					'post_password' => $password,
					'post_author'   => $owner,
				)
			);

			return ( new Venue( $venue_id ) )->get_term_slug();
		};
		$hidden      = static fn( ?int $id = null ): bool => Utility::invoke_hidden_method(
			Occurrence_Rest_Fields::get_instance(),
			'is_venue_hidden',
			array( get_post( $series ), get_post( $id ?? $override_id ), null )
		);

		Occurrence_Overrides::get_instance()->register_taxonomies();
		wp_update_post(
			array(
				'ID'          => $series,
				'post_author' => $owner,
			)
		);
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		$this->show( $series, self::SECOND );

		$open = $venue( 'Avenue Hall', '' );

		wp_set_post_terms( $override_id, array( $open ), Venue::TAXONOMY );
		$this->assertFalse( $hidden(), 'Failed to assert an open venue shows.' );

		// The protected venue sorts after the open one, so only checking the first would miss it.
		wp_set_post_terms( $override_id, array( $open, $venue( 'Zed Hall', 'secret' ) ), Venue::TAXONOMY );
		$this->assertTrue( $hidden(), 'Failed to assert any protected venue hides the terms.' );
		$this->assertArrayNotHasKey(
			Venue::TAXONOMY,
			Utility::invoke_hidden_method(
				Occurrence_Rest_Fields::get_instance(),
				'occurrence_rest_fields',
				array( get_post( $series ), get_post( $override_id ), null )
			)['terms'] ?? array(),
			"Failed to assert the row leaves the occurrence's venue terms out."
		);

		wp_set_current_user( $owner );
		$this->assertFalse( $hidden(), 'Someone who can edit the event sees them.' );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'event',
			)
		);
		wp_set_current_user( 0 );
		$this->assertTrue( $hidden(), "The event's own password hides them, as for its venue." );
	}

	/**
	 * An occurrence's content is rendered from its first page, and left to the event when it has none.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_content
	 *
	 * @return void
	 */
	public function test_rest_content(): void {
		$series  = $this->series();
		$content = static fn( int $override_id ): string => Utility::invoke_hidden_method(
			Occurrence_Rest_Fields::get_instance(),
			'rest_content',
			array( get_post( $override_id ) )
		);
		$empty   = $this->override( $series, self::SECOND );
		$paged   = $this->override(
			$series,
			self::FIRST,
			array( 'post_content' => "First ]]> page.\n<!--nextpage-->\nSecond page." )
		);

		$this->assertSame(
			'',
			$content( $empty ),
			"Failed to assert an occurrence without content shows the event's."
		);
		$this->assertStringContainsString( 'First ]]&gt; page.', $content( $paged ) );
		$this->assertStringNotContainsString( 'Second page.', $content( $paged ), 'Only its first page.' );
	}

	/**
	 * An occurrence's excerpt is its own, nothing, or one made from its content where neither it nor the event has one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_excerpt
	 *
	 * @return void
	 */
	public function test_rest_excerpt(): void {
		$series  = $this->series();
		$excerpt = fn( array $fields ): string => Utility::invoke_hidden_method(
			Occurrence_Rest_Fields::get_instance(),
			'rest_excerpt',
			array( $this->row( $series, self::SECOND ), get_post( $this->override( $series, self::SECOND, $fields ) ) )
		);

		$this->assertSame( 'Own.', $excerpt( array( 'post_excerpt' => 'Own.' ) ), 'Its own excerpt.' );
		$this->assertSame( '', $excerpt( array( 'post_excerpt' => '' ) ), 'Without content, the event shows its own.' );
		$this->assertSame(
			'',
			$excerpt( array( 'post_content' => 'Occurrence body.' ) ),
			"Failed to assert the event's own excerpt comes before one made from the occurrence's content."
		);

		wp_update_post(
			array(
				'ID'           => $series,
				'post_excerpt' => '',
			)
		);
		$this->show( $series, self::SECOND );

		$made = $excerpt( array( 'post_content' => 'Occurrence body.' ) );

		$this->assertSame( 'Occurrence body.', $made, "Made from the occurrence's content." );
	}

	/**
	 * The fields an occurrence gives its list row: only what it sets, and not what the event's password hides.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::occurrence_rest_fields
	 *
	 * @return void
	 */
	public function test_occurrence_rest_fields(): void {
		$series      = $this->series();
		$override_id = $this->override(
			$series,
			self::SECOND,
			array(
				'post_title'   => 'Huddle with Nilo',
				'post_content' => 'Occurrence body.',
				'post_excerpt' => 'Occurrence summary.',
			)
		);
		$bare_id     = $this->override( $series, self::FIRST );
		$image_id    = $this->factory()->attachment->create();
		$topic       = wp_insert_term( 'Book club', Topic::TAXONOMY );
		$fields      = static fn( int $id ): array => Utility::invoke_hidden_method(
			Occurrence_Rest_Fields::get_instance(),
			'occurrence_rest_fields',
			array( get_post( $series ), get_post( $id ), null )
		);

		wp_set_object_terms( $override_id, array( $topic['term_id'] ), Topic::TAXONOMY );
		Meta::get_instance()->register( Event::POST_TYPE );
		update_post_meta( $override_id, 'gatherpress_guest_limit', 3 );
		update_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, $image_id );
		$this->show( $series, self::SECOND );

		$own = $fields( $override_id );

		$this->assertSame(
			'Occurrence summary.',
			$own['excerpt'] ?? null,
			"Failed to assert the occurrence's own excerpt."
		);
		$this->assertSame( $image_id, $own['featured_media'] ?? null, "The occurrence's own featured image." );

		update_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, Occurrence_Editor::NO_THUMBNAIL );

		$this->assertSame(
			Occurrence_Editor::NO_THUMBNAIL,
			$fields( $override_id )['featured_media'] ?? null,
			"A removed image is sent, so the editor's list doesn't show the event's."
		);

		update_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, $image_id );

		$this->assertSame( 'Huddle with Nilo', $own['title'] );
		$this->assertStringContainsString( 'Occurrence body.', $own['content'] );
		$this->assertSame( array( $topic['term_id'] ), $own['terms'][ Topic::TAXONOMY ] ?? null );
		$this->assertSame( 3, $own['meta']['gatherpress_guest_limit'] ?? null );
		$this->assertSame(
			array(),
			$fields( $bare_id ),
			'Failed to assert an occurrence that sets nothing gives nothing.'
		);

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);
		wp_set_current_user( 0 );

		$hidden = $fields( $override_id );

		$this->assertArrayNotHasKey( 'content', $hidden, "Failed to assert the event's password hides the content." );
		$this->assertArrayNotHasKey( 'excerpt', $hidden, "Failed to assert the event's password hides the excerpt." );
		$this->assertSame( $image_id, $hidden['featured_media'] ?? null, 'Its image still shows.' );
		$this->assertArrayNotHasKey( 'title', $hidden, "Failed to assert the event's password hides the title." );
	}

	/**
	 * A list row's occurrence sends an excerpt made from its own content only where the front end makes one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_excerpt
	 *
	 * @return void
	 */
	public function test_rest_fields_makes_an_excerpt_from_the_occurrences_content(): void {
		$instance    = Occurrence_Rest_Fields::get_instance();
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND, array( 'post_content' => 'Nilo brings cake.' ) );
		$row         = static function () use ( $series ): WP_Post {
			$post       = clone get_post( $series );
			$occurrence = ( new Event( $series ) )->occurrences()->find( self::SECOND );

			foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
				$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
			}

			return $post;
		};

		$this->assertArrayNotHasKey( 'excerpt', $instance->rest_fields( $row() ), "The series' excerpt shows." );

		wp_update_post(
			array(
				'ID'           => $series,
				'post_excerpt' => '',
			)
		);

		$this->assertSame(
			'Nilo brings cake.',
			$instance->rest_fields( $row() )['excerpt'] ?? '',
			"Made from the occurrence's content when neither has an excerpt."
		);

		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_excerpt' => 'Nilo hosts.',
			)
		);

		$this->assertSame( 'Nilo hosts.', $instance->rest_fields( $row() )['excerpt'] ?? '' );

		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_content' => '',
				'post_excerpt' => '',
			)
		);

		$fields = $instance->rest_fields( $row() );

		$this->assertArrayNotHasKey(
			'excerpt',
			$fields,
			'An occurrence without content or excerpt shows the series\'.'
		);
		$this->assertArrayNotHasKey( 'content', $fields );
	}

	/**
	 * Whether an occurrence is online follows its own venue terms.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Event::is_online
	 * @covers ::terms
	 *
	 * @return void
	 */
	public function test_is_online_reads_an_occurrences_terms(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$slug        = Venue_Setup::ONLINE_EVENT_TERM_SLUG;
		$online      = term_exists( $slug, Venue::TAXONOMY )
			?? wp_insert_term( 'Online', Venue::TAXONOMY, array( 'slug' => $slug ) );
		$hall        = wp_insert_term( 'Hall', Venue::TAXONOMY, array( 'slug' => '_hall' ) );

		Occurrence_Overrides::get_instance()->register_taxonomies();
		wp_set_object_terms( $series, array( (int) $hall['term_id'] ), Venue::TAXONOMY );
		wp_set_object_terms( $override_id, array( (int) $online['term_id'] ), Venue::TAXONOMY );

		$this->assertFalse( ( new Event( $series ) )->is_online(), 'The series is in person.' );

		$this->show( $series, self::SECOND );
		$this->assertTrue(
			( new Event( $series ) )->is_online(),
			'Failed to assert the occurrence online on its own.'
		);

		$this->show( $series, self::FIRST );
		$this->assertFalse(
			( new Event( $series ) )->is_online(),
			'An occurrence without an override follows the series.'
		);
	}

	/**
	 * An occurrence's own meta is read for keys it has, except the series' occurrences, and the series' for the rest.
	 *
	 * @since TBD
	 *
	 * @covers ::meta
	 * @covers ::overridable
	 * @covers ::raw_meta
	 *
	 * @return void
	 */
	public function test_meta(): void {
		$instance    = Occurrence_Overrides::get_instance();
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$timezone    = get_post_meta( $series, 'gatherpress_timezone', true );

		update_post_meta( $series, 'gatherpress_online_event_link', 'https://example.com/series' );
		update_post_meta( $series, 'gatherpress_guest_limit', 2 );
		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.com/date' );
		update_post_meta( $override_id, 'gatherpress_timezone', 'Europe/Paris' );
		update_post_meta( $override_id, '_edit_lock', '1:1' );
		update_post_meta( $series, '_wp_page_template', 'series-template' );
		update_post_meta( $override_id, '_wp_page_template', 'occurrence-template' );
		update_post_meta( $override_id, 'gatherpress_test_list', array( 'a', 'b' ) );

		$this->show( $series, self::SECOND );
		wp_cache_delete( $override_id, 'post_meta' );

		$link = 'gatherpress_online_event_link';

		$this->assertSame( 'https://example.com/date', get_post_meta( $series, $link, true ) );
		$this->assertSame( array( 'https://example.com/date' ), get_post_meta( $series, $link, false ) );
		$this->assertSame( array( 'a', 'b' ), get_post_meta( $series, 'gatherpress_test_list', true ), 'Unserialized' );
		$this->assertSame(
			'2',
			get_post_meta( $series, 'gatherpress_guest_limit', true ),
			"A key the occurrence doesn't set."
		);
		$this->assertSame(
			$timezone,
			get_post_meta( $series, 'gatherpress_timezone', true ),
			"The series' occurrences stay."
		);
		$this->assertFalse( metadata_exists( 'post', $series, '_edit_lock' ), "WordPress's bookkeeping stays." );
		$this->assertSame(
			'series-template',
			get_post_meta( $series, '_wp_page_template', true ),
			"WordPress's own _wp_ meta stays the series'."
		);

		$all = get_post_meta( $series );

		$this->assertSame( array( 'https://example.com/date' ), $all['gatherpress_online_event_link'] );
		$this->assertSame( array( '2' ), $all['gatherpress_guest_limit'] );
		$this->assertArrayNotHasKey( '_edit_lock', $all );
		$this->assertSame(
			'short',
			$instance->meta( 'short', $series, 'gatherpress_online_event_link' ),
			'Something else already answered.'
		);

		$this->show( $series, self::FIRST );
		$this->assertSame(
			'https://example.com/series',
			get_post_meta( $series, 'gatherpress_online_event_link', true ),
			'An occurrence without an override.'
		);
	}

	/**
	 * Raw meta loads the meta cache when it is empty, and reads it when it is primed.
	 *
	 * @since TBD
	 *
	 * @covers ::raw_meta
	 *
	 * @return void
	 */
	public function test_raw_meta(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );

		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.com/date' );
		wp_cache_delete( $override_id, 'post_meta' );

		$loaded = Utility::invoke_hidden_method(
			Occurrence_Overrides::get_instance(),
			'raw_meta',
			array( $override_id )
		);

		$this->assertSame( array( 'https://example.com/date' ), $loaded['gatherpress_online_event_link'] );
		$this->assertIsArray( wp_cache_get( $override_id, 'post_meta' ), 'Failed to assert the cache was loaded.' );

		$cached = Utility::invoke_hidden_method(
			Occurrence_Overrides::get_instance(),
			'raw_meta',
			array( $override_id )
		);

		$this->assertSame( $loaded, $cached );
	}

	/**
	 * Deleting a series deletes its overrides, and deleting anything else leaves them.
	 *
	 * @since TBD
	 *
	 * @covers ::delete_for_series
	 *
	 * @return void
	 */
	public function test_delete_for_series(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::SECOND );
		$draft       = Occurrence_Overrides::get_instance()->save( $series, self::THIRD, Occurrence_Overrides::DRAFT );
		$page        = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		wp_delete_post( $page, true );
		$this->assertInstanceOf( WP_Post::class, get_post( $override_id ) );

		wp_delete_post( $series, true );
		$this->assertNull( get_post( $override_id ) );
		$this->assertNull( get_post( $draft ), 'Drafts go too.' );
	}

	/**
	 * Deleting a series deletes its overrides in batches, and stops when a delete fails.
	 *
	 * @since TBD
	 *
	 * @covers ::delete_for_series
	 *
	 * @return void
	 */
	public function test_delete_for_series_in_batches(): void {
		$series = $this->series();
		$ids    = array();

		for ( $i = 0; $i <= Occurrence_Overrides::BATCH_SIZE; $i++ ) {
			$ids[] = $this->raw_override( $series, 'date-' . $i );
		}

		// A delete that fails stops the loop rather than finding the same overrides forever.
		add_filter( 'pre_delete_post', '__return_false' );
		Occurrence_Overrides::get_instance()->delete_for_series( $series, get_post( $series ) );
		remove_filter( 'pre_delete_post', '__return_false' );

		$this->assertInstanceOf( WP_Post::class, get_post( $ids[0] ) );

		Occurrence_Overrides::get_instance()->delete_for_series( $series, get_post( $series ) );

		$this->assertSame( array(), array_filter( array_map( 'get_post', $ids ) ), 'Every batch is deleted.' );
	}

	/**
	 * A series' overrides are looked up at once, by slug, the first created winning, and remembered.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 * @covers ::lookup
	 *
	 * @return void
	 */
	public function test_lookup(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$key      = strtolower( self::SECOND );

		$this->assertSame(
			array( $series => array() ),
			Utility::invoke_hidden_method( $instance, 'lookup', array( array( $series ) ) )
		);

		$first = $this->raw_override( $series, $key );
		$this->raw_override( $series, $key );
		$third = $this->raw_override( $series, strtolower( self::THIRD ) );
		$this->raw_override( $this->series(), $key );

		$this->assertSame(
			array(
				$key                      => $first,
				strtolower( self::THIRD ) => $third,
			),
			Utility::invoke_hidden_method( $instance, 'lookup', array( array( $series ) ) )[ $series ],
			"The first created wins, and another series' override is left out."
		);

		wp_cache_delete( $series, Occurrence_Overrides::CACHE_GROUP );

		$this->assertSame( $first, $instance->find( $series, self::SECOND )->ID );

		$queries = get_num_queries();

		$this->assertSame( $third, $instance->find( $series, self::THIRD )->ID );
		$this->assertNull( $instance->find( $series, '20990202T190000' ) );
		$this->assertNull( $instance->find( $series, '20990209T190000' ) );
		$this->assertSame(
			$queries,
			get_num_queries(),
			'Failed to assert one lookup answers for every occurrence of the series.'
		);
	}

	/**
	 * A save looks again once it has the lock, so an occurrence another request just gave an override gets no second.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_looks_again_under_the_lock(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$other    = $this->raw_override( $series, strtolower( self::SECOND ) );

		// This request looked before the other request's insert.
		wp_cache_set( $series, array(), Occurrence_Overrides::CACHE_GROUP );

		$this->assertSame( $other, $instance->save( $series, self::SECOND ), 'Failed to assert the same override.' );
		$this->assertCount(
			1,
			get_posts(
				array(
					'post_type'   => Occurrence_Overrides::POST_TYPE,
					'post_status' => 'any',
					'post_parent' => $series,
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * A save that can't get the lock creates nothing and says why.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_while_another_request_holds_the_lock(): void {
		$series = $this->series();
		// Another request holds the lock: GET_LOCK times out.
		$busy = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;

		add_filter( 'query', $busy );
		$result = Occurrence_Overrides::get_instance()->save( $series, self::SECOND );
		remove_filter( 'query', $busy );

		$this->assertWPError( $result );
		$this->assertSame( 'gatherpress_occurrence_busy', $result->get_error_code() );
		$this->assertNull( Occurrence_Overrides::get_instance()->find( $series, self::SECOND ) );
	}

	/**
	 * Content with two pages.
	 *
	 * @since TBD
	 *
	 * @return string The content.
	 */
	private static function two_pages(): string {
		return '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->'
			. "\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n"
			. '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->';
	}

	/**
	 * Run a test with pretty permalinks, the event type's and its occurrences' rules registered.
	 *
	 * @since TBD
	 *
	 * @param callable $test The test.
	 *
	 * @return void
	 */
	private function with_pretty_permalinks( callable $test ): void {
		global $wp_rewrite;

		$this->set_permalink_structure( '/%postname%/' );

		try {
			// Registered while permalinks were plain, so the event type gets its pretty link now.
			get_post_type_object( Event::POST_TYPE )->add_rewrite_rules();
			Occurrence_Pages::get_instance()->add_rewrite_rules();
			$wp_rewrite->flush_rules( false );

			$test();
		} finally {
			$wp_rewrite->remove_permastruct( Event::POST_TYPE );
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * Insert an override directly, without `save()`'s check that the event has the occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $series The series post ID.
	 * @param string $slug   The override's slug.
	 *
	 * @return int The override's post ID.
	 */
	private function raw_override( int $series, string $slug ): int {
		return (int) wp_insert_post(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_status' => Occurrence_Overrides::STATUS,
				'post_parent' => $series,
				'post_name'   => $slug,
			)
		);
	}

	/**
	 * A schedule change that a save's listener starts for another event leaves the first one's renames going.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::keep_with_occurrence
	 *
	 * @return void
	 */
	public function test_carry_goes_on_after_a_nested_carry(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$other    = $this->series();
		$first    = $this->override( $series, self::FIRST );
		$second   = $this->override( $series, self::SECOND );
		$nested   = $this->override( $other, self::FIRST );
		$done     = false;
		$listener = static function () use ( $instance, $other, &$done ): void {
			if ( ! $done ) {
				$done = true;

				$instance->carry( true, $other, array( self::FIRST => '20990216T190000' ) );
			}
		};

		add_action( 'post_updated', $listener );

		$carried = $instance->carry(
			true,
			$series,
			array(
				self::FIRST  => '20990202T190000',
				self::SECOND => '20990209T190000',
			)
		);

		remove_action( 'post_updated', $listener );

		$this->assertTrue( $carried );
		$this->assertTrue( $done, 'The nested schedule change ran.' );
		$this->assertSame( '20990216t190000', get_post_field( 'post_name', $nested ), 'The nested rename is stored.' );
		$this->assertSame( '20990202t190000', get_post_field( 'post_name', $first ) );
		$this->assertSame(
			'20990209t190000',
			get_post_field( 'post_name', $second ),
			'A rename after the nested change is stored too.'
		);
		$this->assertFalse(
			Utility::get_hidden_property( $instance, 'carrying' ),
			'Once done, a save can no longer rename an override.'
		);
	}

	/**
	 * A schedule change that fails after renaming an override leaves it at its old occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::flush
	 *
	 * @return void
	 */
	public function test_an_undone_carry_drops_the_renamed_overrides(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$carried  = $this->override( $series, self::SECOND );
		$moved    = '20990112T200000';
		$fail     = static fn(): bool => false;

		// A listener after the overrides' that can't follow, so the write is rolled back.
		add_filter( 'gatherpress_event_occurrences_carry_result', $fail, 20 );
		$refused = ( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		remove_filter( 'gatherpress_event_occurrences_carry_result', $fail, 20 );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'gatherpress_rules_not_carried', $refused->get_error_code() );
		$this->assertSame(
			strtolower( self::SECOND ),
			get_post_field( 'post_name', $carried ),
			'Failed to assert the override has its old slug.'
		);
		$this->assertSame(
			$carried,
			$instance->find( $series, self::SECOND )?->ID,
			'Failed to assert the occurrence has it again.'
		);
		$this->assertNull( $instance->find( $series, $moved ), 'Failed to assert the new occurrence has none.' );
	}

	/**
	 * Overrides follow the occurrences a schedule change carries over.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 *
	 * @return void
	 */
	public function test_carry(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$first    = $this->override( $series, self::FIRST );
		$second   = $this->override( $series, self::SECOND );
		$error    = new WP_Error( 'earlier' );
		$refuse   = static fn(): bool => true;

		$this->assertSame( $error, $instance->carry( $error, $series, array() ), 'An earlier failure stands.' );
		$this->assertFalse( $instance->carry( false, $series, array() ) );

		// Swapped, so neither rename can take the other's occurrence first. An occurrence without an override is
		// skipped.
		$this->assertTrue(
			$instance->carry(
				true,
				$series,
				array(
					self::FIRST  => self::SECOND,
					self::SECOND => self::FIRST,
					self::THIRD  => '20990120T190000',
				)
			)
		);
		$this->assertSame( strtolower( self::SECOND ), get_post_field( 'post_name', $first ) );
		$this->assertSame( strtolower( self::FIRST ), get_post_field( 'post_name', $second ) );

		// Hooked after allow_empty(), so the rename is refused.
		add_filter( 'wp_insert_post_empty_content', $refuse, 11 );
		$this->assertFalse( $instance->carry( true, $series, array( self::FIRST => self::THIRD ) ) );
		remove_filter( 'wp_insert_post_empty_content', $refuse, 11 );
	}

	/**
	 * A canceled occurrence shows as canceled, and the series' other ones and the series itself don't.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Status::set
	 * @covers \GatherPress\Core\Event\Occurrence\Status::own
	 * @covers \GatherPress\Core\Event\Occurrence\Status::of_occurrences
	 * @covers \GatherPress\Core\Event\Occurrence\Status::of_series
	 * @covers ::terms
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrence::with_status
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::with_own_statuses
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::status
	 *
	 * @return void
	 */
	public function test_cancel_one_occurrence(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$override = get_post( $this->override( $series, self::SECOND ) );

		$this->assertSame( '', Occurrence_Status::own( null ) );
		$this->assertSame( '', Occurrence_Status::own( $override ), 'A new override follows its event.' );
		$this->assertSame( array(), Occurrence_Status::of_occurrences( $series ) );
		$this->assertTrue( Occurrence_Status::set( $override, 'canceled' ) );
		$this->assertSame( 'canceled', Occurrence_Status::own( $override ) );
		$this->assertSame(
			array( strtolower( self::SECOND ) => 'canceled' ),
			Occurrence_Status::of_occurrences( $series )
		);
		$this->assertFalse( ( new Status( $series ) )->is_canceled(), 'The series goes ahead.' );

		$dates = static fn(): array => array_map(
			static fn( string $key ): bool => ( new Event( $series ) )->occurrences()->find( $key )->is_canceled(),
			array( self::FIRST, self::SECOND, self::THIRD )
		);

		$this->assertSame( array( false, true, false ), $dates() );

		$this->show( $series, self::SECOND );

		$this->assertTrue( ( new Status( $series ) )->is_canceled(), 'The occurrence shown is canceled.' );
		$this->assertSame( 'scheduled', Occurrence_Status::of_series( $series ) );
		$this->assertSame( array( false, true, false ), $dates(), "The occurrence shown doesn't change the others." );
		$this->assertStringContainsString(
			'STATUS:CANCELLED',
			( new External( $series ) )->get_ical_event_string(),
			'Its calendar download says so.'
		);

		$this->show( $series, self::THIRD );

		$this->assertFalse( ( new Status( $series ) )->is_canceled(), 'Another occurrence goes ahead.' );

		$listed = ( new Event( $series ) )->occurrences()->in_range(
			new DateTimeImmutable( '2099-01-01' ),
			new DateTimeImmutable( '2099-01-20' )
		);

		$this->assertSame(
			array( 'scheduled', 'canceled', 'scheduled' ),
			array_column( $listed, 'status' ),
			'The canceled occurrence stays listed.'
		);

		// A draft shows nothing, so the occurrence goes ahead until it's published.
		wp_update_post(
			array(
				'ID'          => $override->ID,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array( false, false, false ), $dates() );
	}

	/**
	 * A series' published overrides, by slug, without its drafts.
	 *
	 * @since TBD
	 *
	 * @covers ::published
	 *
	 * @return void
	 */
	public function test_published(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();

		$this->assertSame( array(), $instance->published( $series ) );

		$override = $this->override( $series, self::SECOND );
		$instance->save( $series, self::THIRD, Occurrence_Overrides::DRAFT );

		$this->assertSame(
			array( strtolower( self::SECOND ) => $override ),
			wp_list_pluck( $instance->published( $series ), 'ID' )
		);
	}

	/**
	 * Every override is found when there are more than one query reads.
	 *
	 * @since TBD
	 *
	 * @covers ::lookup
	 *
	 * @return void
	 */
	public function test_lookup_reads_every_batch(): void {
		$series = $this->series();
		$other  = $this->series();
		$count  = Occurrence_Overrides::BATCH_SIZE + 1;

		for ( $i = 0; $i < $count; $i++ ) {
			$this->factory()->post->create(
				array(
					'post_type'   => Occurrence_Overrides::POST_TYPE,
					'post_status' => Occurrence_Overrides::STATUS,
					'post_parent' => $series,
					'post_name'   => 'occurrence-' . $i,
				)
			);
		}

		$last   = $this->override( $other, self::SECOND );
		$lookup = Utility::invoke_hidden_method(
			Occurrence_Overrides::get_instance(),
			'lookup',
			array( array( $series, $other ) )
		);

		$this->assertCount( $count, $lookup[ $series ] );
		$this->assertSame( array( strtolower( self::SECOND ) => $last ), $lookup[ $other ] );
	}

	/**
	 * A list's events have their overrides loaded together, and other posts are left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::prime
	 * @covers ::lookup
	 * @covers ::overrides_of
	 *
	 * @return void
	 */
	public function test_prime(): void {
		global $wpdb;

		$instance = Occurrence_Overrides::get_instance();
		$edited   = $this->series();
		$plain    = $this->series();
		$page     = $this->factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		$override = $this->override( $edited, self::SECOND );

		Occurrence_Status::set( get_post( $override ), 'canceled' );
		wp_cache_flush();

		$posts = array( get_post( $edited ), get_post( $plain ), $page );

		$this->assertSame( $posts, $instance->prime( $posts ) );

		$before = $wpdb->num_queries;

		$this->assertSame( $override, $instance->find( $edited, self::SECOND )->ID );
		$this->assertNull( $instance->find( $plain, self::SECOND ) );
		$this->assertSame( $before, $wpdb->num_queries, 'Nothing left to look up.' );

		$instance->prime( $posts );

		$this->assertSame( $before, $wpdb->num_queries, 'Not loaded twice.' );
		$this->assertNull( $instance->prime( null ), "A plugin's filter can return anything." );
	}

	/**
	 * Start a new request on a site whose object cache kept only the series' override IDs.
	 *
	 * @since TBD
	 *
	 * @param int ...$series The series post IDs.
	 *
	 * @return void
	 */
	private function keep_only_override_ids( int ...$series ): void {
		$instance = Occurrence_Overrides::get_instance();

		foreach ( $series as $series_id ) {
			$instance->published( $series_id );
		}

		$lookups = wp_cache_get_multiple( $series, Occurrence_Overrides::CACHE_GROUP );

		wp_cache_flush();

		foreach ( $lookups as $series_id => $lookup ) {
			$this->assertIsArray( $lookup, 'The override IDs were cached.' );
			wp_cache_set( $series_id, $lookup, Occurrence_Overrides::CACHE_GROUP );
		}

		Utility::set_and_get_hidden_property( $instance, 'primed', array() );
	}

	/**
	 * Assert that overrides' posts, meta and terms are all in the object cache.
	 *
	 * @since TBD
	 *
	 * @param int[] $override_ids The override post IDs.
	 *
	 * @return void
	 */
	private function assert_primed( array $override_ids ): void {
		foreach ( $override_ids as $override_id ) {
			$this->assertIsObject( wp_cache_get( $override_id, 'posts' ), 'The post is loaded.' );
			$this->assertIsArray( wp_cache_get( $override_id, 'post_meta' ), 'The meta is loaded.' );
			$this->assertIsArray(
				wp_cache_get( $override_id, Event::TAXONOMY_STATUS . '_relationships' ),
				'The terms are loaded.'
			);
		}
	}

	/**
	 * A series' overrides are loaded together when only their IDs were cached, and once per request.
	 *
	 * @since TBD
	 *
	 * @covers ::published
	 * @covers ::prime_posts
	 *
	 * @return void
	 */
	public function test_published_primes_override_caches_when_lookup_is_cached(): void {
		$instance  = Occurrence_Overrides::get_instance();
		$series    = $this->series();
		$overrides = array(
			$this->override( $series, self::FIRST ),
			$this->override( $series, self::SECOND ),
			$this->override( $series, self::THIRD ),
		);

		$this->keep_only_override_ids( $series );
		$this->assertFalse( wp_cache_get( $overrides[0], 'posts' ), 'Nothing is loaded yet.' );

		Utility::invoke_hidden_method(
			$instance,
			'prime_posts',
			array( array( $series => wp_cache_get( $series, Occurrence_Overrides::CACHE_GROUP ) ) )
		);
		$this->assert_primed( $overrides );

		$this->keep_only_override_ids( $series );
		$this->assertCount( 3, $instance->published( $series ) );
		$this->assert_primed( $overrides );

		wp_cache_delete( $overrides[0], 'post_meta' );
		$instance->published( $series );
		$this->assertFalse( wp_cache_get( $overrides[0], 'post_meta' ), 'Loaded once per request.' );
	}

	/**
	 * Reading a series' statuses and moves takes as many queries for ten overrides as for three.
	 *
	 * @since TBD
	 *
	 * @covers ::published
	 * @covers ::prime_posts
	 * @covers \GatherPress\Core\Event\Occurrence\Status::of_occurrences
	 * @covers \GatherPress\Core\Event\Occurrence\Move::of_occurrences
	 *
	 * @return void
	 */
	public function test_published_runs_as_many_queries_for_any_number_of_overrides(): void {
		$count = function ( int $overrides ): array {
			$series = $this->series();

			for ( $i = 0; $i < $overrides; $i++ ) {
				$override_id = $this->raw_override( $series, 'occurrence-' . $i );

				Occurrence_Status::set( get_post( $override_id ), 'canceled' );
			}

			$this->keep_only_override_ids( $series );

			$start = get_num_queries();

			$this->assertCount( $overrides, Occurrence_Overrides::get_instance()->published( $series ) );

			$published = get_num_queries() - $start;

			$this->assertCount( $overrides, Occurrence_Status::of_occurrences( $series ) );
			$this->assertSame( array(), Occurrence_Move::of_occurrences( $series ) );

			return array( $published, get_num_queries() - $start );
		};

		$few = $count( 3 );

		// WordPress reads which terms the posts have, and then any terms it hasn't loaded.
		$this->assertLessThanOrEqual( 4, $few[0], 'One for the posts, one for meta and two for terms.' );
		$this->assertSame( $few, $count( 10 ), 'More overrides take no more queries.' );
	}

	/**
	 * A list's events have their overrides loaded together when only the overrides' IDs were cached.
	 *
	 * @since TBD
	 *
	 * @covers ::prime
	 * @covers ::prime_posts
	 *
	 * @return void
	 */
	public function test_prime_loads_overrides_whose_ids_are_cached(): void {
		$instance  = Occurrence_Overrides::get_instance();
		$first     = $this->series();
		$second    = $this->series();
		$overrides = array(
			$this->override( $first, self::SECOND ),
			$this->override( $second, self::SECOND ),
			$this->override( $second, self::THIRD ),
		);

		$this->keep_only_override_ids( $first, $second );
		$instance->prime( array( get_post( $first ) ) );
		$this->assertFalse( wp_cache_get( $overrides[0], 'posts' ), 'One event is left until it is asked about.' );

		$posts = array( get_post( $first ), get_post( $second ) );
		$start = get_num_queries();

		$this->assertSame( $posts, $instance->prime( $posts ) );
		$this->assertLessThanOrEqual( 4, get_num_queries() - $start, 'Both events are loaded together.' );
		$this->assert_primed( $overrides );
	}

	/**
	 * A list of one series' occurrences, each a row of its own, has the series' overrides loaded together.
	 *
	 * @since TBD
	 *
	 * @covers ::prime
	 * @covers ::prime_posts
	 *
	 * @return void
	 */
	public function test_prime_loads_overrides_for_rows_of_one_series(): void {
		$series    = $this->series();
		$overrides = array(
			$this->override( $series, self::SECOND ),
			$this->override( $series, self::THIRD ),
		);

		// Made first, since finding an occurrence loads the overrides.
		$rows = array( $this->row( $series, self::FIRST ), $this->row( $series, self::SECOND ) );

		$this->keep_only_override_ids( $series );
		$this->assertSame( $rows, Occurrence_Overrides::get_instance()->prime( $rows ) );
		$this->assert_primed( $overrides );
	}

	/**
	 * Finding when a series' occurrences last changed loads its overrides together.
	 *
	 * @since TBD
	 *
	 * @covers ::latest_change
	 * @covers ::all_of
	 *
	 * @return void
	 */
	public function test_latest_change_loads_overrides_together(): void {
		$instance  = Occurrence_Overrides::get_instance();
		$series    = $this->series();
		$overrides = array(
			$this->override( $series, self::SECOND ),
			$this->override( $series, self::THIRD ),
		);

		$this->keep_only_override_ids( $series );

		$this->assertNotSame( '', $instance->latest_change( $series ) );
		$this->assert_primed( $overrides );

		$this->assertSame(
			$overrides,
			array_values(
				wp_list_pluck( Utility::invoke_hidden_method( $instance, 'all_of', array( $series ) ), 'ID' )
			)
		);
	}

	/**
	 * An occurrence takes any status, including the default one, and follows its series again without one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Status::set
	 * @covers \GatherPress\Core\Event\Occurrence\Status::own
	 *
	 * @return void
	 */
	public function test_set_status(): void {
		$series   = $this->series();
		$override = get_post( $this->override( $series, self::SECOND ) );
		$status   = static fn(): string => ( new Event( $series ) )->occurrences()->find( self::SECOND )->status;

		$this->assertFalse( Occurrence_Status::set( $override, 'unknown' ) );
		$this->assertFalse( Occurrence_Status::set( get_post( $series ), 'canceled' ), 'Not an override.' );

		( new Status( $series ) )->set( 'postponed' );

		$this->assertSame( 'postponed', $status(), 'It follows its event.' );

		foreach ( array( 'canceled', 'scheduled', 'tentative' ) as $slug ) {
			$this->assertTrue( Occurrence_Status::set( $override, $slug ) );
			$this->assertSame( $slug, Occurrence_Status::own( $override ) );
			$this->assertSame( $slug, $status() );
		}

		$this->assertTrue( Occurrence_Status::set( $override, 'scheduled' ) );
		$this->assertTrue( Occurrence_Status::set( $override, '' ) );
		$this->assertSame( '', Occurrence_Status::own( $override ) );
		$this->assertSame( 'postponed', $status(), 'It follows its event again.' );
	}

	/**
	 * One occurrence of a canceled series can go ahead, and is then the series' primary one.
	 *
	 * @since TBD
	 *
	 * @covers ::terms
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::with_own_statuses
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active
	 *
	 * @return void
	 */
	public function test_canceled_series_keeps_one_occurrence(): void {
		$series = $this->series();
		$second = get_post( $this->override( $series, self::SECOND ) );

		( new Status( $series ) )->set( 'canceled' );
		Occurrence_Status::set( get_post( $this->override( $series, self::FIRST ) ), 'canceled' );

		$occurrences = ( new Event( $series ) )->occurrences();

		$this->assertTrue( $occurrences->find( self::SECOND )->is_canceled(), 'It follows its event.' );
		$this->assertSame( self::FIRST, $occurrences->primary()->recurrence_id );

		Occurrence_Status::set( $second, 'scheduled' );

		$this->assertSame( self::SECOND, $occurrences->primary()->recurrence_id, 'The one going ahead.' );
		$this->assertFalse( $occurrences->primary()->is_canceled() );
		$this->assertTrue( $occurrences->find( self::THIRD )->is_canceled() );

		$this->show( $series, self::SECOND );
		$this->assertSame( array( 'scheduled' ), ( new Status( $series ) )->get_all() );

		$this->show( $series, self::THIRD );
		$this->assertTrue( ( new Status( $series ) )->is_canceled() );
	}

	/**
	 * The primary occurrence passes canceled ones, unless every one left is canceled.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::primary_from_rules
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active
	 *
	 * @return void
	 */
	public function test_primary_passes_canceled_occurrences(): void {
		$instance = Occurrence_Overrides::get_instance();
		$series   = $this->series();
		$primary  = static fn(): string => ( new Event( $series ) )->occurrences()->primary()->recurrence_id;

		$this->assertSame( self::FIRST, $primary() );

		Occurrence_Status::set( get_post( $this->override( $series, self::FIRST ) ), 'canceled' );
		Occurrence_Status::set( get_post( $this->override( $series, self::SECOND ) ), 'canceled' );

		$this->assertSame( self::THIRD, $primary() );

		( new Status( $series ) )->set( 'canceled' );

		$this->assertSame( self::FIRST, $primary(), 'Once the whole series is canceled, it stays on the first.' );

		( new Status( $series ) )->set( 'scheduled' );

		$this->assertSame( self::THIRD, $primary() );

		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'ends_on'   => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$only = ( new Event( $series ) )->occurrences();

		$this->assertSame( self::FIRST, $only->primary()->recurrence_id, 'The next occurrence once all are canceled.' );
		$this->assertTrue( $only->primary()->is_canceled() );
		$this->assertNull(
			Utility::invoke_hidden_method(
				$only,
				'next_active',
				array( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )
			)
		);
	}

	/**
	 * A canceled occurrence's row keeps the event's own status in the editor's record of the event.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::own_rest_fields
	 * @covers \GatherPress\Core\Blocks\Event_Query::rest_prepare_occurrence
	 *
	 * @return void
	 */
	public function test_row_carries_its_status(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		rest_get_server();
		Rest_Api::get_instance()->register_status_field();

		$series = $this->series();

		Occurrence_Status::set( get_post( $this->override( $series, self::SECOND ) ), 'canceled' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( 'context', 'edit' );

		$prepare = static fn( string $key, WP_Post $row ): array => Event_Query::get_instance()
			->rest_prepare_occurrence(
				new WP_REST_Response( array( 'gatherpress_status' => 'canceled' ) ),
				$row,
				$request
			)
			->get_data();

		$canceled = $prepare( self::SECOND, $this->row( $series, self::SECOND ) );

		$this->assertSame( 'canceled', $canceled['gatherpress_occurrence']['status'] );
		$this->assertSame( 'scheduled', $canceled['gatherpress_status'], "The event's own status." );
		$this->assertArrayNotHasKey(
			'status',
			$prepare( self::THIRD, $this->row( $series, self::THIRD ) )['gatherpress_occurrence']
		);
	}
}
