<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Custom_Fields.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Custom_Fields;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Custom_Fields.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Custom_Fields
 */
class Test_Custom_Fields extends Base {

	/**
	 * The series' first occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIRST = '20990105T190000';

	/**
	 * A plugin's fields, by meta key: a text one with a default, a list, one with another name in the REST API, and one
	 * the REST API doesn't have.
	 *
	 * @since TBD
	 * @var array<string, array<string, mixed>>
	 */
	const FIELDS = array(
		'acme_speaker' => array(
			'show_in_rest' => true,
			'single'       => true,
			'type'         => 'string',
			'default'      => 'To be announced',
		),
		'acme_topics'  => array(
			'show_in_rest' => array(
				'schema' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
			'single'       => true,
			'type'         => 'array',
		),
		'acme_room'    => array(
			'show_in_rest' => array( 'name' => 'room' ),
			'single'       => true,
			'type'         => 'string',
		),
		'acme_secret'  => array(
			'show_in_rest' => false,
			'single'       => true,
			'type'         => 'string',
		),
	);

	/**
	 * Register the plugin's fields, for events and then for their occurrences.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		foreach ( self::FIELDS as $meta_key => $args ) {
			register_post_meta( Event::POST_TYPE, $meta_key, $args );
		}

		Custom_Fields::get_instance()->register();
	}

	/**
	 * Unregister the plugin's fields, which WordPress keeps between tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( array_keys( self::FIELDS ) as $meta_key ) {
			unregister_post_meta( Event::POST_TYPE, $meta_key );
			unregister_post_meta( Occurrence_Overrides::POST_TYPE, $meta_key );
		}

		foreach ( array( Event::POST_TYPE, 'acme_meetup', Occurrence_Overrides::POST_TYPE ) as $post_type ) {
			unregister_post_meta( $post_type, 'acme_guarded' );
			unregister_post_meta( $post_type, 'acme_rows' );
			unregister_post_meta( $post_type, 'acme_object' );
			unregister_post_meta( $post_type, 'acme_private' );
		}

		if ( post_type_exists( 'acme_meetup' ) ) {
			unregister_post_type( 'acme_meetup' );
		}

		unregister_meta_key( 'post', 'acme_everywhere' );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		parent::tear_down();
	}

	/**
	 * A published event repeating every Monday from January 5, 2099, with a speaker and a room.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function series(): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Weekly Huddle',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'timezone'  => 'UTC',
					'times'     => array( '19:00' ),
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
		update_post_meta( $post_id, 'acme_speaker', 'Ada' );
		update_post_meta( $post_id, 'acme_room', 'Hall' );

		return $post_id;
	}

	/**
	 * Save an occurrence's meta through the REST API, as its editor does.
	 *
	 * @since TBD
	 *
	 * @param int                  $override_id The override's post ID.
	 * @param array<string, mixed> $meta        The meta to send.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function save( int $override_id, array $meta ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

		$request->set_param( 'meta', $meta );

		return rest_do_request( $request );
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Custom_Fields::get_instance();
		$type     = Occurrence_Overrides::POST_TYPE;

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'wp_loaded',
					'priority' => 10,
					'callback' => array( $instance, 'register' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'map_meta_cap',
					'priority' => 10,
					'callback' => array( $instance, 'map_meta_cap' ),
				),
				array(
					'type'     => 'filter',
					'name'     => "rest_prepare_{$type}",
					'priority' => 10,
					'callback' => array( $instance, 'prefill' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'rest_prepare_autosave',
					'priority' => 10,
					'callback' => array( $instance, 'prefill' ),
				),
				array(
					'type'     => 'action',
					'name'     => "rest_after_insert_{$type}",
					'priority' => 10,
					'callback' => array( $instance, 'keep_changes' ),
				),
			),
			$instance
		);
	}

	/**
	 * Overrides get a plugin's event fields, without their defaults, and only those in the REST API.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_register(): void {
		$registered = get_registered_meta_keys( 'post', Occurrence_Overrides::POST_TYPE );

		$this->assertSame( 'string', $registered['acme_speaker']['type'] );
		$this->assertArrayNotHasKey( 'default', $registered['acme_speaker'], 'An unset field reads the event\'s.' );
		$this->assertArrayHasKey( 'acme_topics', $registered );
		$this->assertArrayNotHasKey( 'acme_secret', $registered, 'A field the REST API does not have is left out.' );
	}

	/**
	 * A field that has revisions on events is registered for overrides, which have none, and one an override already
	 * has is left as it is.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_register_keeps_its_own_and_drops_revisions(): void {
		unregister_post_meta( Occurrence_Overrides::POST_TYPE, 'acme_room' );
		unregister_post_meta( Occurrence_Overrides::POST_TYPE, 'acme_speaker' );
		register_post_meta(
			Event::POST_TYPE,
			'acme_room',
			self::FIELDS['acme_room'] + array( 'revisions_enabled' => true )
		);
		register_post_meta(
			Occurrence_Overrides::POST_TYPE,
			'acme_speaker',
			array_merge( self::FIELDS['acme_speaker'], array( 'description' => 'Its own.' ) )
		);

		Custom_Fields::get_instance()->register();

		$registered = get_registered_meta_keys( 'post', Occurrence_Overrides::POST_TYPE );

		$this->assertFalse( $registered['acme_room']['revisions_enabled'] );
		$this->assertSame( 'Its own.', $registered['acme_speaker']['description'] );
	}

	/**
	 * GatherPress's own keys aren't offered: the ones an occurrence can set are saved by `Settings`.
	 *
	 * @since TBD
	 *
	 * @covers ::names
	 *
	 * @return void
	 */
	public function test_names(): void {
		register_meta(
			'post',
			'acme_everywhere',
			array(
				'show_in_rest' => true,
				'single'       => true,
				'type'         => 'string',
			)
		);

		$names = Custom_Fields::names( Event::POST_TYPE );

		$this->assertSame( 'acme_speaker', $names['acme_speaker'] );
		$this->assertSame( 'room', $names['acme_room'], 'A field has its name in the REST API.' );
		$this->assertArrayHasKey( 'acme_everywhere', $names, 'Meta of every post type counts.' );
		$this->assertArrayNotHasKey( 'acme_secret', $names );

		foreach ( array_keys( $names ) as $meta_key ) {
			$this->assertDoesNotMatchRegularExpression( '/^(gatherpress_|geo_)/', $meta_key );
		}
	}

	/**
	 * The editor starts from the event's value of each field the occurrence doesn't set.
	 *
	 * @since TBD
	 *
	 * @covers ::prefill
	 * @covers ::values
	 *
	 * @return void
	 */
	public function test_prefill(): void {
		$series   = $this->series();
		$override = get_post( Occurrence_Overrides::get_instance()->save( $series, self::FIRST ) );
		$instance = Custom_Fields::get_instance();
		$request  = new WP_REST_Request( 'GET' );
		$data     = array(
			'meta' => array(
				'acme_speaker' => '',
				'room'         => 'Attic',
			),
		);

		update_post_meta( $override->ID, 'acme_room', 'Attic' );

		$prefill = static fn( array $given, $post ): array =>
			$instance->prefill( new WP_REST_Response( $given ), $post, $request )->get_data();

		$this->assertSame( $data, $prefill( $data, $override ), 'Only the edit context is filled in.' );

		$request->set_param( 'context', 'edit' );
		$this->assertSame(
			array(
				'acme_speaker' => 'Ada',
				'room'         => 'Attic',
			),
			$prefill( $data, $override )['meta'],
			'The event\'s speaker, the occurrence\'s own room, and no field the response left out.'
		);
		$this->assertSame( array( 'id' => 1 ), $prefill( array( 'id' => 1 ), $override ), 'No meta was asked for.' );
		$this->assertSame( $data, $prefill( $data, get_post( $series ) ), 'An event is left alone.' );

		delete_post_meta( $series, 'acme_speaker' );
		$this->assertSame(
			'To be announced',
			$prefill( $data, $override )['meta']['acme_speaker'],
			'An event that does not set the field shows its default.'
		);
	}

	/**
	 * A field sent is kept only while it differs from the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 *
	 * @return void
	 */
	public function test_keep_changes(): void {
		$series   = $this->series();
		$override = get_post( Occurrence_Overrides::get_instance()->save( $series, self::FIRST ) );
		$instance = Custom_Fields::get_instance();
		$request  = new WP_REST_Request( 'POST' );

		update_post_meta( $override->ID, 'acme_speaker', 'Ada' );
		update_post_meta( $override->ID, 'acme_room', 'Attic' );

		$instance->keep_changes( $override, $request );
		$this->assertTrue( metadata_exists( 'post', $override->ID, 'acme_speaker' ), 'No meta was sent.' );

		$request->set_param( 'meta', array( 'room' => 'Attic' ) );
		$instance->keep_changes( $override, $request );
		$this->assertTrue( metadata_exists( 'post', $override->ID, 'acme_speaker' ), 'The speaker was not sent.' );

		$request->set_param(
			'meta',
			array(
				'acme_speaker' => 'Ada',
				'acme_topics'  => array(),
				'room'         => 'Attic',
			)
		);
		$instance->keep_changes( get_post( $series ), $request );
		$this->assertTrue( metadata_exists( 'post', $series, 'acme_speaker' ), 'An event keeps its own.' );

		$instance->keep_changes( $override, $request );
		$this->assertFalse( metadata_exists( 'post', $override->ID, 'acme_speaker' ), 'The same as the event\'s.' );
		$this->assertSame( 'Attic', get_post_meta( $override->ID, 'acme_room', true ), 'A changed one is kept.' );
	}

	/**
	 * An organizer gives one occurrence its own speaker, which only it shows, and then sets it back.
	 *
	 * @since TBD
	 *
	 * @covers ::prefill
	 * @covers ::keep_changes
	 *
	 * @return void
	 */
	public function test_save_through_rest(): void {
		$series      = $this->series();
		$override_id = Occurrence_Overrides::get_instance()->save( $series, self::FIRST );
		$occurrence  = ( new Event( $series ) )->occurrences()->find( self::FIRST );
		$shown       = static fn( string $meta_key ): mixed => Current_Occurrence::get_instance()->with(
			$series,
			$occurrence,
			static fn(): mixed => get_post_meta( $series, $meta_key, true )
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->save(
			$override_id,
			array(
				'acme_speaker' => 'Grace',
				'acme_topics'  => array( 'Compilers' ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Hall', $response->get_data()['meta']['room'], 'The response shows the event\'s room.' );
		$this->assertSame( 'Grace', $shown( 'acme_speaker' ) );
		$this->assertSame( array( 'Compilers' ), $shown( 'acme_topics' ) );
		$this->assertSame( 'Hall', $shown( 'acme_room' ) );
		$this->assertSame( 'Ada', get_post_meta( $series, 'acme_speaker', true ), 'The event keeps its own.' );

		// Empty, which is not the same as following the event.
		$this->save( $override_id, array( 'acme_speaker' => '' ) );
		$this->assertSame( '', $shown( 'acme_speaker' ) );

		$this->save(
			$override_id,
			array(
				'acme_speaker' => 'Ada',
				'acme_topics'  => array(),
			)
		);
		update_post_meta( $series, 'acme_speaker', 'Edsger' );
		$this->assertSame( 'Edsger', $shown( 'acme_speaker' ), 'Set back, it follows the event.' );
		$this->assertFalse( metadata_exists( 'post', $override_id, 'acme_topics' ) );
	}

	/**
	 * Who may set an occurrence's field is up to its event's post type, even when another registered the key first.
	 *
	 * @since TBD
	 *
	 * @covers ::map_meta_cap
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_map_meta_cap(): void {
		$series      = $this->series();
		$override_id = Occurrence_Overrides::get_instance()->save( $series, self::FIRST );
		$args        = array(
			'show_in_rest'      => true,
			'single'            => true,
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_key',
		);
		$guard       = static fn( bool $allowed, string $key, int $post_id, int $user_id ): bool =>
			user_can( $user_id, 'manage_options' );

		register_post_type( 'acme_meetup', array( 'supports' => array( Event::SUPPORT ) ) );
		// The open one first, so its arguments are the ones overrides have.
		register_post_meta( Occurrence_Overrides::POST_TYPE, 'acme_guarded', $args );
		register_post_meta( 'acme_meetup', 'acme_guarded', $args );
		register_post_meta( Event::POST_TYPE, 'acme_guarded', $args + array( 'auth_callback' => $guard ) );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		foreach ( array( 'edit_post_meta', 'add_post_meta', 'delete_post_meta' ) as $cap ) {
			$this->assertFalse( current_user_can( $cap, $series, 'acme_guarded' ) );
			$this->assertFalse( current_user_can( $cap, $override_id, 'acme_guarded' ), $cap );
			$this->assertTrue( current_user_can( $cap, $override_id, 'acme_speaker' ), $cap );
		}

		$this->assertSame( 403, $this->save( $override_id, array( 'acme_guarded' => 'Mine' ) )->get_status() );
		$this->assertFalse( metadata_exists( 'post', $override_id, 'acme_guarded' ) );

		unregister_post_meta( Event::POST_TYPE, 'acme_guarded' );
		$this->assertTrue(
			current_user_can( 'edit_post_meta', $override_id, 'acme_guarded' ),
			'A key only overrides have keeps its own rule.'
		);
		$this->assertTrue( current_user_can( 'edit_post', $override_id ), 'Other capabilities are left alone.' );

		register_post_meta( Event::POST_TYPE, 'acme_guarded', $args );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save( $override_id, array( 'acme_guarded' => 'MINE!' ) );
		$this->assertSame( 'mine', get_post_meta( $override_id, 'acme_guarded', true ), 'It is sanitized too.' );
	}

	/**
	 * Meta of every post type, and a field with several rows, are saved for one occurrence and follow the event again.
	 *
	 * @since TBD
	 *
	 * @covers ::prefill
	 * @covers ::keep_changes
	 *
	 * @return void
	 */
	public function test_save_shared_and_multiple_values(): void {
		$series      = $this->series();
		$override_id = Occurrence_Overrides::get_instance()->save( $series, self::FIRST );
		$rows        = array(
			'show_in_rest' => true,
			'single'       => false,
			'type'         => 'string',
		);

		register_meta( 'post', 'acme_everywhere', array_merge( $rows, array( 'single' => true ) ) );
		register_post_meta( Event::POST_TYPE, 'acme_rows', $rows );
		Custom_Fields::get_instance()->register();
		add_post_meta( $series, 'acme_rows', 'One' );
		add_post_meta( $series, 'acme_rows', 'Two' );
		update_post_meta( $series, 'acme_everywhere', 'Series' );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$own = array(
			'acme_everywhere' => 'Own',
			'acme_rows'       => array( 'Three' ),
		);

		$this->save( $override_id, $own );
		$this->assertSame( 'Own', get_post_meta( $override_id, 'acme_everywhere', true ) );
		$this->assertSame( array( 'Three' ), get_post_meta( $override_id, 'acme_rows', false ) );

		$theirs = array(
			'acme_everywhere' => 'Series',
			'acme_rows'       => array( 'One', 'Two' ),
		);
		$meta   = $this->save( $override_id, $theirs )->get_data()['meta'];

		$this->assertFalse( metadata_exists( 'post', $override_id, 'acme_everywhere' ) );
		$this->assertFalse( metadata_exists( 'post', $override_id, 'acme_rows' ) );
		$this->assertSame( $theirs, array_intersect_key( $meta, $theirs ), 'The editor shows the event\'s values.' );
	}

	/**
	 * The same value compares the same, whatever order an object's keys are in, and a list's order counts.
	 *
	 * @since TBD
	 *
	 * @covers ::comparable
	 *
	 * @return void
	 */
	public function test_comparable(): void {
		$comparable = static fn( mixed $value ): string => Utility::invoke_hidden_method(
			Custom_Fields::get_instance(),
			'comparable',
			array( $value )
		);
		$nested     = array(
			'a' => 1,
			'b' => array(
				'c' => 2,
				'd' => 3,
			),
		);
		$reordered  = (object) array(
			'b' => array(
				'd' => 3,
				'c' => 2,
			),
			'a' => 1,
		);

		$this->assertSame( $comparable( $nested ), $comparable( $reordered ) );
		$this->assertNotSame( $comparable( array( 1, 2 ) ), $comparable( array( 2, 1 ) ) );
		$this->assertNotSame( $comparable( '1' ), $comparable( 1 ) );
	}

	/**
	 * An object set back to the event's value follows the event, even with its keys in another order.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 *
	 * @return void
	 */
	public function test_save_an_object_in_another_order(): void {
		$series      = $this->series();
		$override_id = Occurrence_Overrides::get_instance()->save( $series, self::FIRST );

		register_post_meta(
			Event::POST_TYPE,
			'acme_object',
			array(
				'show_in_rest' => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'integer' ),
					),
				),
				'single'       => true,
				'type'         => 'object',
			)
		);
		Custom_Fields::get_instance()->register();
		update_post_meta(
			$series,
			'acme_object',
			array(
				'a' => 1,
				'b' => 2,
			)
		);
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->save( $override_id, array( 'acme_object' => array( 'b' => 3 ) ) );
		$this->assertTrue( metadata_exists( 'post', $override_id, 'acme_object' ) );

		$this->save(
			$override_id,
			array(
				'acme_object' => array(
					'b' => 2,
					'a' => 1,
				),
			)
		);
		$this->assertFalse( metadata_exists( 'post', $override_id, 'acme_object' ) );
	}

	/**
	 * A field that shows its value only in the edit context keeps the occurrence's own, and starts from the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 * @covers ::prefill
	 * @covers ::values
	 *
	 * @return void
	 */
	public function test_values_are_read_in_the_edit_context(): void {
		$series      = $this->series();
		$override_id = Occurrence_Overrides::get_instance()->save( $series, self::FIRST );

		register_post_meta(
			Event::POST_TYPE,
			'acme_private',
			array(
				'show_in_rest' => array(
					'prepare_callback' => static fn( mixed $value, WP_REST_Request $request ): mixed =>
						'edit' === $request['context'] ? $value : '',
				),
				'single'       => true,
				'type'         => 'string',
			)
		);
		Custom_Fields::get_instance()->register();
		update_post_meta( $series, 'acme_private', 'Ada' );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$meta = $this->save( $override_id, array( 'acme_speaker' => 'Grace' ) )->get_data()['meta'];
		$this->assertSame( 'Ada', $meta['acme_private'] );

		$this->save( $override_id, array( 'acme_private' => 'Grace' ) );
		$this->assertSame( 'Grace', get_post_meta( $override_id, 'acme_private', true ) );
	}
}
