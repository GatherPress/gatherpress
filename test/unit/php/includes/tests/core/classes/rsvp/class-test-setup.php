<?php
/**
 * Class file for Test_Setup.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.30.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Rsvp as Rsvp_Block;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Abilities;
use GatherPress\Core\Rsvp\Cache;
use GatherPress\Core\Rsvp\Cleanup;
use GatherPress\Core\Rsvp\Counts;
use GatherPress\Core\Rsvp\Email;
use GatherPress\Core\Rsvp\Flag\Rest_Api as Flag_Rest_Api;
use GatherPress\Core\Rsvp\Flag\Setup as Flag_Setup;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp\List_Table;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Rest_Api;
use GatherPress\Core\Rsvp\Schedule_Change_Email;
use GatherPress\Core\Rsvp\Schedule_Change_Job;
use GatherPress\Core\Rsvp\Setup;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Rsvp\Waiting_List;
use GatherPress\Core\Rsvp\Window_Offset;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionProperty;
use WP_REST_Request;
use WPDieException;

/**
 * Class Test_Setup.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Setup
 */
class Test_Setup extends Base {

	/**
	 * The request's `$_SERVER` values, put back after each test.
	 *
	 * @since 0.37.2
	 *
	 * @var array<string, mixed>
	 */
	private array $saved_server = array();

	/**
	 * Saves `$_SERVER`, which tests here change to fake the request.
	 *
	 * @since 0.37.2
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->saved_server = $_SERVER;

		Occurrence_Link::get_instance()->maybe_install();
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * Puts back `$_SERVER`, also when a test fails before its own cleanup.
	 *
	 * @since 0.37.2
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_SERVER = $this->saved_server;

		// Resolve RSVP defaults a test queued for shutdown, so the shared instance is left clean.
		Setup::get_instance()->resolve_pending_rsvp_defaults();
		// The same for spots a test freed by moderating an attendee.
		Utility::set_and_get_hidden_property( Waiting_List::get_instance(), 'freed', array() );

		parent::tear_down();
	}

	/**
	 * Rsvp\Setup owns the instantiation of the Rsvp\* sibling singletons, so
	 * the outer `Setup::instantiate_classes()` can hand off with a single
	 * `Rsvp\Setup::get_instance()` call. Each sibling is proven built by a
	 * hook its `setup_hooks()` registers, which catches one silently dropping
	 * out of `Rsvp\Setup::instantiate_classes()`.
	 *
	 * @covers ::__construct
	 * @covers ::instantiate_classes
	 *
	 * @return void
	 */
	public function test_instantiate_classes_registers_siblings(): void {
		$siblings  = array(
			Abilities::class           => array( 'wp_abilities_api_init', 'register_abilities' ),
			Cleanup::class             => array( 'gatherpress_rsvp_cleanup', 'rsvp_cleanup' ),
			Counts::class              => array( 'wp_insert_comment', 'handle_comment' ),
			Flag_Rest_Api::class       => array( 'rest_api_init', 'register_endpoints' ),
			Flag_Setup::class          => array( 'deleted_comment', 'delete_flags' ),
			Form::class                => array( 'init', 'initialize_rsvp_form_handling' ),
			Occurrence_Link::class     => array( 'deleted_comment', 'unlink' ),
			Query::class               => array( 'pre_get_comments', 'exclude_rsvp_from_comment_query' ),
			Rest_Api::class            => array( 'rest_request_after_callbacks', 'restore_shown_occurrences' ),
			Schedule_Change_Job::class => array( Schedule_Change_Job::HOOK, 'run' ),
			Waiting_List::class        => array( 'wp_after_insert_post', 'process' ),
		);
		$originals = array();

		// Plugin boot already built each sibling, so clear them, or the check can't fail.
		foreach ( array_keys( $siblings ) as $class_name ) {
			$property                 = new ReflectionProperty( $class_name, 'instance' );
			$originals[ $class_name ] = $property->getValue();
			$property->setValue( null, null );
		}

		// So is its mail type, which another test or plugin boot registered.
		$mail_email = new ReflectionProperty( Schedule_Change_Email::class, 'instance' );
		$mail_built = $mail_email->getValue();
		$types      = Utility::get_hidden_property( Mailer::get_instance(), 'types' );

		$mail_email->setValue( null, null );
		Utility::set_and_get_hidden_property(
			Mailer::get_instance(),
			'types',
			array_diff_key( $types, array( Schedule_Change_Email::TYPE => true ) )
		);

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'instantiate_classes' );

			foreach ( $siblings as $class_name => $expected ) {
				list( $hook, $method ) = $expected;
				$built                 = ( new ReflectionProperty( $class_name, 'instance' ) )->getValue();

				$this->assertNotNull( $built, sprintf( '%s must be instantiated.', $class_name ) );
				$this->assertSame(
					10,
					has_action( $hook, array( $built, $method ) ),
					sprintf( '%s must be instantiated so its %s hook registers.', $class_name, $hook )
				);
			}

			$this->assertArrayHasKey(
				Email::CONFIRMATION_TYPE,
				Utility::get_hidden_property( Mailer::get_instance(), 'types' ),
				'Rsvp\\Email must be instantiated so its mail type registers.'
			);
			$this->assertArrayHasKey(
				Schedule_Change_Email::TYPE,
				Utility::get_hidden_property( Mailer::get_instance(), 'types' ),
				'Rsvp\\Schedule_Change_Email must be instantiated so its mail type registers.'
			);
		} finally {
			$mail_email->setValue( null, $mail_built );
			Utility::set_and_get_hidden_property( Mailer::get_instance(), 'types', $types );

			// Put back every singleton the plugin booted, even after a failed assertion.
			foreach ( $originals as $class_name => $original ) {
				$replacement = ( new ReflectionProperty( $class_name, 'instance' ) )->getValue();

				if ( $replacement && $replacement !== $original ) {
					$this->remove_hooks_of( $replacement );
				}

				( new ReflectionProperty( $class_name, 'instance' ) )->setValue( null, $original );
			}
		}
	}

	/**
	 * Coverage for constructor.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_constructor(): void {
		$instance = Setup::get_instance();

		// Instance should be created successfully.
		$this->assertInstanceOf( Setup::class, $instance );
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Setup::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 10,
				'callback' => array( $instance, 'register_taxonomy' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_comment',
				'priority' => 10,
				'callback' => array( $instance, 'delete_terms' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 14,
				'callback' => array( $instance, 'handle_rsvp_token' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'maybe_disable_rsvp' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'transition_comment_status',
				'priority' => 9,
				'callback' => array( $instance, 'clear_responses_cache' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'transition_comment_status',
				'priority' => 10,
				'callback' => array( $instance, 'enforce_capacity_on_approval' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'transition_comment_status',
				'priority' => 10,
				'callback' => array( $instance, 'track_unapproval' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_after_insert_post',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_set_rsvp_meta_default' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'admin_menu',
				'priority' => 10,
				'callback' => array( $instance, 'add_rsvp_submenu_page' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'allowed_block_types_all',
				'priority' => 10,
				'callback' => array( $instance, 'filter_rsvp_block_types' ),
			),
			array(
				'type'     => 'filter',
				'name'     => sprintf( 'set_screen_option_%s_per_page', Rsvp::COMMENT_TYPE ),
				'priority' => 10,
				'callback' => array( $instance, 'set_rsvp_screen_options' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'parent_file',
				'priority' => 10,
				'callback' => array( $instance, 'highlight_admin_menu' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_comments_number',
				'priority' => 10,
				'callback' => array( $instance, 'adjust_comments_number' ),
			),
			array(
				'type'     => 'filter',
				'name'     => Assets::CONFIG_FILTER,
				'priority' => 10,
				'callback' => array( $instance, 'add_script_config' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The editor gets what the RSVP window's fields share with the server, so it isn't stated twice.
	 *
	 * @since TBD
	 *
	 * @covers ::add_script_config
	 *
	 * @return void
	 */
	public function test_add_script_config(): void {
		$this->assertSame(
			array(
				'other'                => 1,
				'rsvpClosesBeforeMeta' => Rsvp::CLOSES_BEFORE_META,
				'rsvpOpensBeforeMeta'  => Rsvp::OPENS_BEFORE_META,
				'rsvpWindowMaxAmount'  => Window_Offset::MAX_AMOUNT,
			),
			Setup::get_instance()->add_script_config( array( 'other' => 1 ) )
		);
	}

	/**
	 * Coverage for register_taxonomy method.
	 *
	 * @covers ::register_taxonomy
	 *
	 * @return void
	 */
	public function test_register_taxonomy(): void {
		$instance = Setup::get_instance();
		$instance->register_taxonomy();

		$this->assertTrue( taxonomy_exists( Status::TAXONOMY ) );
		$this->assertTrue( taxonomy_exists( Provider::TAXONOMY ) );

		// Private comment taxonomies: nothing is reachable through a term URL,
		// so no rewrite rules may be generated for them (#825).
		$this->assertFalse(
			get_taxonomy( Status::TAXONOMY )->rewrite,
			'Failed to assert that the RSVP status taxonomy registers no rewrite rules.'
		);
		$this->assertFalse(
			get_taxonomy( Provider::TAXONOMY )->rewrite,
			'Failed to assert that the RSVP provider taxonomy registers no rewrite rules.'
		);

		// Nothing reads the RSVP taxonomies over REST, so core lists no routes for them.
		$this->assertFalse(
			get_taxonomy( Status::TAXONOMY )->show_in_rest,
			'Failed to assert that the RSVP status taxonomy is not in REST.'
		);
		$this->assertFalse(
			get_taxonomy( Provider::TAXONOMY )->show_in_rest,
			'Failed to assert that the RSVP provider taxonomy is not in REST.'
		);

		$listed = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/taxonomies' ) )->get_data();

		$this->assertArrayNotHasKey( Status::TAXONOMY, $listed, 'The taxonomy list leaves out the RSVP status.' );
		$this->assertArrayNotHasKey( Provider::TAXONOMY, $listed, 'The taxonomy list leaves out the RSVP provider.' );
		$this->assertSame(
			404,
			rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Status::TAXONOMY ) )->get_status(),
			'The RSVP status terms have no route.'
		);
	}

	/**
	 * Deleting an RSVP for good removes its terms and corrects their counts.
	 *
	 * @since TBD
	 *
	 * @covers ::delete_terms
	 *
	 * @return void
	 */
	public function test_deleted_rsvp_leaves_no_terms(): void {
		list( $kept, $deleted ) = $this->create_attending_rsvps( 2 );

		$this->assertSame( 2, get_term_by( 'slug', 'attending', Status::TAXONOMY )->count, 'Both RSVPs count.' );

		wp_delete_comment( $deleted, true );

		$this->assertSame( 0, $this->count_term_rows( $deleted ), 'No rows are left for the deleted RSVP.' );
		$this->assertSame( 1, get_term_by( 'slug', 'attending', Status::TAXONOMY )->count );
		$this->assertSame( 1, get_term_by( 'slug', 'user', Provider::TAXONOMY )->count );
		$this->assertSame( 2, $this->count_term_rows( $kept ), 'Another RSVP keeps its status and provider.' );
	}

	/**
	 * Deleting an event for good removes the terms of its RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers ::delete_terms
	 *
	 * @return void
	 */
	public function test_deleted_event_leaves_no_rsvp_terms(): void {
		$rsvps = $this->create_attending_rsvps( 2 );

		wp_delete_post( (int) get_comment( $rsvps[0] )->comment_post_ID, true );

		$this->assertSame( 0, $this->count_term_rows( $rsvps[0] ) + $this->count_term_rows( $rsvps[1] ) );
	}

	/**
	 * A trashed RSVP keeps its terms, so restoring it brings its status back.
	 *
	 * @since TBD
	 *
	 * @covers ::delete_terms
	 *
	 * @return void
	 */
	public function test_trashed_rsvp_keeps_its_terms(): void {
		list( $rsvp ) = $this->create_attending_rsvps( 1 );

		wp_trash_comment( $rsvp );
		wp_untrash_comment( $rsvp );

		$this->assertTrue( is_object_in_term( $rsvp, Status::TAXONOMY, 'attending' ) );
		$this->assertTrue( is_object_in_term( $rsvp, Provider::TAXONOMY, 'user' ) );
	}

	/**
	 * An ordinary comment is left alone, whatever terms something else gave it.
	 *
	 * @since TBD
	 *
	 * @covers ::delete_terms
	 *
	 * @return void
	 */
	public function test_deleted_comment_that_is_no_rsvp_is_left_alone(): void {
		$comment_id = $this->factory->comment->create( array( 'comment_post_ID' => $this->factory->post->create() ) );

		wp_set_object_terms( $comment_id, 'attending', Status::TAXONOMY );
		wp_delete_comment( $comment_id, true );

		$this->assertSame( 1, $this->count_term_rows( $comment_id ) );
	}

	/**
	 * Creates an event with attending RSVPs from new users.
	 *
	 * @since TBD
	 *
	 * @param int $count The number of RSVPs.
	 *
	 * @return int[] The RSVP comment IDs.
	 */
	private function create_attending_rsvps( int $count ): array {
		$rsvp = new Rsvp( $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		return array_map(
			static fn( int $user_id ): int => $rsvp->save( $user_id, 'attending' )['comment_id'],
			$this->factory->user->create_many( $count )
		);
	}

	/**
	 * Counts the term rows stored for a comment, whether or not the comment still exists.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return int The number of rows in the RSVP status and provider taxonomies.
	 */
	private function count_term_rows( int $comment_id ): int {
		return count(
			(array) wp_get_object_terms(
				$comment_id,
				array( Status::TAXONOMY, Provider::TAXONOMY ),
				array( 'fields' => 'ids' )
			)
		);
	}

	/**
	 * Coverage for adjust_comments_number method.
	 *
	 * @covers ::adjust_comments_number
	 *
	 * @return void
	 */
	public function test_adjust_comments_number(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$instance = Setup::get_instance();
		$result   = $instance->adjust_comments_number( 5, $post_id );

		$this->assertIsInt( $result );
	}

	/**
	 * Coverage for get_user_identifier method.
	 *
	 * @covers ::get_user_identifier
	 *
	 * @return void
	 */
	public function test_get_user_identifier(): void {
		$instance = Setup::get_instance();

		// Test with no logged in user and no token.
		$result = $instance->get_user_identifier();
		$this->assertSame( 0, $result );
	}

	/**
	 * Coverage for get_user_identifier method with logged-in user and token.
	 *
	 * @covers ::get_user_identifier
	 *
	 * @return void
	 */
	public function test_get_user_identifier_with_user_and_token(): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$instance = Setup::get_instance();
		$result   = $instance->get_user_identifier();

		$this->assertSame( $user_id, $result );

		wp_set_current_user( 0 );
	}

	/**
	 * Coverage for get_user_identifier method with a session cookie.
	 *
	 * @covers ::get_user_identifier
	 *
	 * @return void
	 */
	public function test_get_user_identifier_with_token(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'test@example.com',
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();

		$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );

		$instance = Setup::get_instance();

		$this->assertSame( 'test@example.com', $instance->get_user_identifier( $post_id ) );
		$this->assertSame(
			0,
			$instance->get_user_identifier( $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ) ),
			'Another event has no session, so nobody is identified there.'
		);

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			'test@example.com',
			$instance->get_user_identifier(),
			'Without a post ID the current post is used.'
		);
	}

	/**
	 * Coverage for handle_rsvp_token method.
	 *
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an unapproved RSVP comment.
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'test@example.com',
				'comment_approved'     => 0,
			)
		);

		// Create a proper token and mock it via filter.
		$token = new Token( $comment_id );
		$token->generate_token();
		$token_value  = $token->get_token();
		$token_string = sprintf( '%d_%s', $comment_id, $token_value );

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) use ( $token_string ) {
				if ( INPUT_GET === $type && 'gatherpress_rsvp_token' === $var_name ) {
					return $token_string;
				}
				return null;
			},
			10,
			3
		);

		// Verify comment is initially unapproved.
		$comment = get_comment( $comment_id );
		$this->assertEquals( '0', $comment->comment_approved );

		// Press the confirm button (it should process the token and approve the comment).
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$instance = Setup::get_instance();
		$instance->handle_rsvp_token();

		// Verify that the comment was approved based on the token.
		$comment = get_comment( $comment_id );
		$this->assertEquals( '1', $comment->comment_approved );

		// Clean up.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Coverage for handle_rsvp_token method with no token.
	 *
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_with_no_token(): void {
		$instance = Setup::get_instance();

		// Should not throw error when no token is present.
		$instance->handle_rsvp_token();
		$this->assertTrue( true );
	}

	/**
	 * Whenever the request carries an RSVP session cookie the handler must
	 * queue `nocache_headers()` onto WP's `send_headers` action, since the
	 * page shows that person's RSVP (#1626). The deferred dispatch is what
	 * makes this observable in tests, since `nocache_headers()` called
	 * inline early-returns under `headers_sent()`, which is always true in
	 * the PHPUnit runner.
	 *
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_defers_nocache_headers(): void {
		$cookie_name = Token::get_cookie_name( 123 );

		$_COOKIE[ $cookie_name ] = '1_token';

		// Ensure baseline: no nocache_headers wiring before the call.
		remove_action( 'send_headers', 'nocache_headers' );

		Setup::get_instance()->handle_rsvp_token();

		$has_action = has_action( 'send_headers', 'nocache_headers' );

		remove_action( 'send_headers', 'nocache_headers' );
		unset( $_COOKIE[ $cookie_name ] );

		$this->assertNotFalse(
			$has_action,
			'`send_headers` must be wired to `nocache_headers` on every request with a session cookie.'
		);
	}

	/**
	 * Builds an RSVP and feeds its magic link to the handler.
	 *
	 * @since 0.37.2
	 *
	 * @param int    $approved The RSVP's approval state.
	 * @param string $title    The event's title.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function prepare_magic_link( int $approved = 0, string $title = '<b>Gala</b> & Dinner' ): int {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $this->factory->post->create(
					array(
						'post_type'  => Event::POST_TYPE,
						'post_title' => $title,
					)
				),
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'link-check@example.com',
				'comment_approved'     => $approved,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();

		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		return $comment_id;
	}

	/**
	 * Runs the handler and returns the page it stopped on, or '' when it did not stop.
	 *
	 * @since 0.37.2
	 *
	 * @return string The page's message.
	 */
	private function run_token_handler(): string {
		try {
			Setup::get_instance()->handle_rsvp_token();
		} catch ( WPDieException $e ) {
			return $e->getMessage();
		}

		return '';
	}

	/**
	 * Opening, checking or preloading the emailed link shows the confirm
	 * button and leaves a waiting RSVP unconfirmed, whatever the request.
	 *
	 * @since 0.37.2
	 * @covers ::handle_rsvp_token
	 * @covers ::is_confirm_request
	 * @covers ::show_confirm_page
	 * @dataProvider data_requests_that_do_not_confirm
	 *
	 * @param array<string, string> $server Request values to set in $_SERVER.
	 * @param array<string, string> $post   POST fields.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_shows_confirm_page( array $server, array $post ): void {
		$comment_id = $this->prepare_magic_link();

		unset( $_SERVER['REQUEST_METHOD'] );

		foreach ( $server as $key => $value ) {
			$_SERVER[ $key ] = $value;
		}

		$this->set_post_params( $post );

		$page = $this->run_token_handler();

		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP must stay unconfirmed.' );
		$this->assertStringContainsString( '<form method="post">', $page, 'The page has the confirm button.' );
		$this->assertStringContainsString( 'name="' . Setup::CONFIRM_FIELD . '" value="1"', $page );
	}

	/**
	 * Requests that open, check or preload a link, and posts without the button's field.
	 *
	 * @since 0.37.2
	 *
	 * @return array<string, array{0: array<string, string>, 1: array<string, string>}>
	 */
	public function data_requests_that_do_not_confirm(): array {
		return array(
			'no request method'       => array( array(), array() ),
			'GET'                     => array( array( 'REQUEST_METHOD' => 'GET' ), array() ),
			'HEAD'                    => array( array( 'REQUEST_METHOD' => 'HEAD' ), array() ),
			'OPTIONS'                 => array( array( 'REQUEST_METHOD' => 'OPTIONS' ), array() ),
			'Sec-Purpose prefetch'    => array(
				array(
					'REQUEST_METHOD'   => 'GET',
					'HTTP_SEC_PURPOSE' => 'prefetch',
				),
				array(),
			),
			'prerender'               => array(
				array(
					'REQUEST_METHOD'   => 'GET',
					'HTTP_SEC_PURPOSE' => 'prefetch;prerender',
				),
				array(),
			),
			'POST without the field'  => array( array( 'REQUEST_METHOD' => 'POST' ), array() ),
			'POST with another value' => array(
				array( 'REQUEST_METHOD' => 'POST' ),
				array( Setup::CONFIRM_FIELD => '0' ),
			),
			'GET with the field'      => array(
				array( 'REQUEST_METHOD' => 'GET' ),
				array( Setup::CONFIRM_FIELD => '1' ),
			),
		);
	}

	/**
	 * Pressing the confirm button confirms the RSVP.
	 *
	 * @since 0.37.2
	 * @covers ::handle_rsvp_token
	 * @covers ::is_confirm_request
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_confirms_on_the_button(): void {
		$comment_id = $this->prepare_magic_link();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler(), 'No page, the handler goes on to the session.' );
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * Once RSVPs close, neither the link nor the button confirms a waiting RSVP, and a confirmed one keeps its session.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 * @covers ::refuse_after_closing
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_refuses_after_rsvps_close(): void {
		$close = static function ( int $comment_id ): void {
			$post_id = (int) get_comment( $comment_id )->comment_post_ID;

			( new Event( $post_id ) )->save_datetimes(
				array(
					'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
					'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ),
					'timezone'       => 'UTC',
				)
			);
			update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '2*1' );
		};

		$comment_id = $this->prepare_magic_link();

		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertStringContainsString( '<form', $this->run_token_handler(), 'It can be confirmed until then.' );

		$close( $comment_id );

		$page = $this->run_token_handler();

		$this->assertStringStartsWith( 'RSVPs closed on ', $page );
		$this->assertStringContainsString( 'confirmed in time.', $page );
		$this->assertStringNotContainsString( '<form', $page );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertStringStartsWith( 'RSVPs closed on ', $this->run_token_handler() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved );

		$close( $this->prepare_magic_link( 1 ) );
		$this->assertSame( '', $this->run_token_handler(), 'A confirmed RSVP can still be managed.' );
	}

	/**
	 * For a repeating event, the page that says RSVPs closed links to the RSVP's own occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::refuse_after_closing
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_links_a_closed_occurrence_to_its_own_page(): void {
		$first      = time() + DAY_IN_SECONDS;
		$second     = gmdate( 'Ymd', $first + DAY_IN_SECONDS ) . 'T190000';
		$post_id    = $this->create_repeating_event( gmdate( 'Y-m-d', $first ), 'FREQ=DAILY' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );
		$token      = new Token( $comment_id );
		$link_url   = '';

		Occurrence_Link::get_instance()->link( $comment_id, $post_id, $second );
		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '7*24' );
		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		add_filter(
			'wp_die_handler',
			static function () use ( &$link_url ): callable {
				return static function ( string $message, string $title, array $args ) use ( &$link_url ): void {
					$link_url = $args['link_url'];

					throw new WPDieException( esc_html( $message ) );
				};
			},
			20
		);

		$this->assertStringStartsWith( 'RSVPs for this occurrence closed on ', $this->run_token_handler() );
		$this->assertStringContainsString( $second, $link_url, 'Failed to assert the link opens the occurrence.' );
		$this->assertStringNotContainsString( Rsvp_Block::CONFIRMED_QUERY_ARG, $link_url );
	}

	/**
	 * Neither the link nor the button confirms a waiting RSVP once a schedule change removed its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 * @covers ::refuse_removed_occurrence
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_refuses_a_removed_occurrence(): void {
		$post_id    = $this->create_repeating_event( '2099-01-05', 'FREQ=WEEKLY' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );
		$token      = new Token( $comment_id );
		$link_url   = '';

		Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );
		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		add_filter(
			'wp_die_handler',
			static function () use ( &$link_url ): callable {
				return static function ( string $message, string $title, array $args ) use ( &$link_url ): void {
					$link_url = $args['link_url'] ?? '';

					throw new WPDieException( esc_html( $message ) );
				};
			},
			20
		);

		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertStringContainsString( 'Confirm RSVP', $this->run_token_handler(), 'It can be confirmed first.' );

		// Every four weeks instead leaves out January 12.
		$this->assertTrue(
			( new Event( $post_id ) )->rules()->replace(
				array(
					array(
						'starts_on' => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY;INTERVAL=4',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
				)
			)
		);
		$this->assertSame(
			'20990112T190000',
			Occurrence_Link::get_instance()->occurrence_of( $comment_id ),
			'The RSVP stays with the removed occurrence.'
		);

		$page = $this->run_token_handler();

		$this->assertStringStartsWith( 'January 12, 2099 7:00 pm is no longer on the schedule', $page );
		$this->assertStringNotContainsString( 'Confirm RSVP', $page );
		$this->assertSame( esc_url( get_permalink( $post_id ) ), $link_url, 'The page links to the event itself.' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertStringContainsString( 'is no longer on the schedule', $this->run_token_handler() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP stays unconfirmed.' );

		add_filter( 'gatherpress_datetime_format', '__return_empty_string' );

		$this->assertStringStartsWith(
			'This date is no longer on the schedule',
			$this->run_token_handler(),
			'It is a sentence without a date format too.'
		);
	}

	/**
	 * The button confirms a waiting RSVP for an occurrence that is still on the schedule.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 * @covers ::refuse_removed_occurrence
	 * @dataProvider data_occurrences_on_the_schedule
	 *
	 * @param string|null $recurrence_id The occurrence the RSVP is linked to, or null for none.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_confirms_an_occurrence_on_the_schedule( ?string $recurrence_id ): void {
		$post_id    = $this->create_repeating_event( '2099-01-05', 'FREQ=WEEKLY' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );
		$token      = new Token( $comment_id );

		if ( null !== $recurrence_id ) {
			Occurrence_Link::get_instance()->link( $comment_id, $post_id, $recurrence_id );
		}

		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler() );
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * What an RSVP to an occurrence on the schedule is linked to.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public static function data_occurrences_on_the_schedule(): array {
		return array(
			'a later occurrence'                   => array( '20990112T190000' ),
			'none, from before the event repeated' => array( null ),
		);
	}

	/**
	 * Neither the link nor the button confirms a waiting RSVP once its event, or its occurrence, is canceled.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 * @covers ::refuse_when_canceled
	 * @dataProvider data_canceled_events
	 *
	 * @param string|null $recurrence_id The RSVP's occurrence, or null for an event that doesn't repeat.
	 * @param bool        $is_own        Whether the occurrence itself is canceled, rather than the event.
	 * @param string      $message       How the page starts.
	 * @param string      $title         The page's title.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_refuses_a_canceled_event(
		?string $recurrence_id,
		bool $is_own,
		string $message,
		string $title
	): void {
		$post_id    = null === $recurrence_id
			? $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) )
			: $this->create_repeating_event( '2099-01-05', 'FREQ=WEEKLY' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );
		$token      = new Token( $comment_id );
		$link_url   = '';
		$page_title = '';

		if ( null !== $recurrence_id ) {
			Occurrence_Link::get_instance()->link( $comment_id, $post_id, $recurrence_id );
		}

		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		add_filter(
			'wp_die_handler',
			static function () use ( &$link_url, &$page_title ): callable {
				return static function (
					string $message,
					string $title,
					array $args
				) use (
					&$link_url,
					&$page_title
				): void {
					$link_url   = $args['link_url'] ?? '';
					$page_title = $title;

					throw new WPDieException( esc_html( $message ) );
				};
			},
			20
		);

		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertStringContainsString( 'Confirm RSVP', $this->run_token_handler(), 'It can be confirmed first.' );

		$canceled_id = $is_own ? Occurrence_Overrides::get_instance()->save( $post_id, $recurrence_id ) : $post_id;

		$this->assertIsInt( $canceled_id );
		Event_Status::ensure_term( Event_Status::STATUS_CANCELED );
		wp_set_object_terms( $canceled_id, Event_Status::STATUS_CANCELED, Event::TAXONOMY_STATUS );

		$this->assertStringStartsWith( $message, $this->run_token_handler() );
		$this->assertSame( $title, $page_title );

		$event_url = (string) Occurrence_Link::get_instance()->with_occurrence_of(
			$comment_id,
			static fn(): string => (string) get_permalink( $post_id )
		);

		$this->assertSame( esc_url( $event_url ), $link_url, 'The page links to the event, on its occurrence.' );
		$this->assertStringContainsString( (string) $recurrence_id, $link_url );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertStringStartsWith( $message, $this->run_token_handler() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP stays unconfirmed.' );

		wp_set_object_terms( $canceled_id, Event_Status::default_slug(), Event::TAXONOMY_STATUS );

		$this->assertSame( '', $this->run_token_handler(), 'It can be confirmed once the event is back on.' );
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * What is canceled, and what the page then says.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string|null, 1: bool, 2: string, 3: string}>
	 */
	public static function data_canceled_events(): array {
		$date = 'January 12, 2099 7:00 pm has been canceled, so your RSVP wasn';

		return array(
			'an event that does not repeat' => array(
				null,
				false,
				'This event has been canceled, so your RSVP wasn',
				'Event Has Been Canceled',
			),
			'one occurrence'                => array( '20990112T190000', true, $date, 'Date Canceled' ),
			'a whole repeating event'       => array( '20990112T190000', false, $date, 'Date Canceled' ),
		);
	}

	/**
	 * Canceling one occurrence leaves the RSVPs to the others confirmable.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 * @covers ::refuse_when_canceled
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_confirms_beside_a_canceled_occurrence(): void {
		$post_id    = $this->create_repeating_event( '2099-01-05', 'FREQ=WEEKLY' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );
		$token      = new Token( $comment_id );
		$canceled   = Occurrence_Overrides::get_instance()->save( $post_id, '20990105T190000' );

		$this->assertIsInt( $canceled );
		Event_Status::ensure_term( Event_Status::STATUS_CANCELED );
		wp_set_object_terms( $canceled, Event_Status::STATUS_CANCELED, Event::TAXONOMY_STATUS );
		Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );
		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler() );
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * An occurrence kept scheduled in a canceled event can still be confirmed.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 * @covers ::refuse_when_canceled
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_confirms_an_occurrence_kept_in_a_canceled_event(): void {
		$post_id    = $this->create_repeating_event( '2099-01-05', 'FREQ=WEEKLY' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );
		$token      = new Token( $comment_id );
		$kept       = Occurrence_Overrides::get_instance()->save( $post_id, '20990112T190000' );

		$this->assertIsInt( $kept );
		Event_Status::ensure_term( Event_Status::STATUS_CANCELED );
		wp_set_object_terms( $post_id, Event_Status::STATUS_CANCELED, Event::TAXONOMY_STATUS );
		$this->assertTrue( Occurrence_Status::set( get_post( $kept ), Event_Status::default_slug() ) );
		Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );
		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler() );
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * The button confirms nothing once RSVPs are disabled sitewide, which happens before the link is handled.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_does_nothing_while_rsvps_are_disabled(): void {
		$comment_id = $this->prepare_magic_link();
		$instance   = Setup::get_instance();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertGreaterThan(
			has_action( 'init', array( $instance, 'maybe_disable_rsvp' ) ),
			has_action( 'init', array( $instance, 'handle_rsvp_token' ) )
		);

		remove_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );

		try {
			$this->assertSame( '', $this->run_token_handler() );
		} finally {
			add_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );
		}

		$this->assertSame( '0', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * The link of a confirmed RSVP opens the session without asking again.
	 *
	 * @since 0.37.2
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_skips_the_page_for_a_confirmed_rsvp(): void {
		$comment_id = $this->prepare_magic_link( 1 );

		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertSame( '', $this->run_token_handler() );
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * A link does nothing for an RSVP a moderator marked as spam or trashed, even on the button.
	 *
	 * @since 0.37.2
	 * @covers ::handle_rsvp_token
	 * @dataProvider data_moderated_statuses
	 *
	 * @param string $status The status the moderator gave the RSVP.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_leaves_a_moderated_rsvp( string $status ): void {
		$comment_id = $this->prepare_magic_link();

		wp_set_comment_status( $comment_id, $status );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler(), 'No confirm page.' );
		$this->assertSame( $status, get_comment( $comment_id )->comment_approved, 'The status stays.' );
	}

	/**
	 * A link does nothing for an event set back to draft, even on the button.
	 *
	 * @since 0.37.4
	 * @covers ::handle_rsvp_token
	 * @covers \GatherPress\Core\Rsvp\Token::admits_session
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_leaves_an_unpublished_event(): void {
		$comment_id = $this->prepare_magic_link();

		wp_update_post(
			array(
				'ID'          => (int) get_comment( $comment_id )->comment_post_ID,
				'post_status' => 'draft',
			)
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler(), 'No confirm page.' );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP stays waiting.' );
	}

	/**
	 * A link for an event with a password says to enter it and open the link again, and confirms nothing.
	 *
	 * @since 0.37.4
	 * @covers ::handle_rsvp_token
	 * @covers ::ask_for_password
	 * @dataProvider data_password_pages
	 *
	 * @param int    $approved The RSVP's approval status.
	 * @param string $expected Text the page says.
	 * @param string $missing  Text the page leaves out.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_asks_for_the_password(
		int $approved,
		string $expected,
		string $missing
	): void {
		$comment_id = $this->prepare_magic_link( $approved );
		$post_id    = (int) get_comment( $comment_id )->comment_post_ID;

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$page = $this->run_token_handler();

		$this->assertStringContainsString( 'This event has a password.', $page );
		$this->assertStringContainsString( $expected, $page );
		$this->assertStringNotContainsString( $missing, $page );
		$this->assertSame(
			(string) $approved,
			get_comment( $comment_id )->comment_approved,
			'The RSVP stays as it was.'
		);

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( '', $this->run_token_handler(), 'A draft with a password gets no page.' );
	}

	/**
	 * Pages a link shows for an event with a password.
	 *
	 * @since 0.37.4
	 *
	 * @return array<string, array{0: int, 1: string, 2: string}>
	 */
	public static function data_password_pages(): array {
		return array(
			'a waiting RSVP'   => array( 0, 'isn&#039;t confirmed until you do', 'again.' ),
			'a confirmed RSVP' => array( 1, 'open the link in your email again.', 'confirm your RSVP' ),
		);
	}

	/**
	 * Statuses a moderator can give an RSVP that a link must not undo.
	 *
	 * @since 0.37.2
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_moderated_statuses(): array {
		return array(
			'spam'  => array( 'spam' ),
			'trash' => array( 'trash' ),
		);
	}

	/**
	 * A link does nothing for an RSVP a moderator unapproved, even on the
	 * button, and works again once a moderator approves the RSVP.
	 *
	 * @since 0.37.3
	 * @covers ::handle_rsvp_token
	 * @covers ::track_unapproval
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_leaves_an_unapproved_rsvp(): void {
		$comment_id = $this->prepare_magic_link( 1 );

		wp_set_comment_status( $comment_id, 'hold' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );

		$this->assertSame( '', $this->run_token_handler(), 'No confirm page.' );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP stays unapproved.' );

		wp_set_comment_status( $comment_id, 'approve' );

		$this->assertFalse(
			( new Token( $comment_id ) )->is_moderated(),
			'Failed to assert the link works again once a moderator approves the RSVP.'
		);
	}

	/**
	 * The stored attendee list follows what a moderator does with an RSVP.
	 *
	 * Each count is read as a visitor, whose list is the stored one.
	 *
	 * @since TBD
	 * @covers ::clear_responses_cache
	 *
	 * @return void
	 */
	public function test_clear_responses_cache(): void {
		wp_set_current_user( 0 );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory->user->create();
		$rsvp_id = (int) ( new Rsvp( $post_id ) )->save( $user_id, 'attending' )['comment_id'];
		$count   = static fn(): int => ( new Rsvp( $post_id ) )->responses()['attending']['count'];

		$this->assertSame( 1, $count(), 'Failed to assert the attendee is listed.' );

		foreach ( array( 'hold', 'spam', 'trash' ) as $status ) {
			wp_set_comment_status( $rsvp_id, $status );
			$this->assertSame( 0, $count(), "Failed to assert {$status} takes the attendee off the list." );

			wp_set_comment_status( $rsvp_id, 'approve' );
			$this->assertSame( 1, $count(), "Failed to assert approving after {$status} lists the attendee." );
		}

		wp_delete_comment( $rsvp_id, true );
		$this->assertSame( 0, $count(), 'Failed to assert deleting the RSVP takes the attendee off the list.' );
	}

	/**
	 * A comment that is no RSVP leaves the stored attendee list alone.
	 *
	 * @since TBD
	 * @covers ::clear_responses_cache
	 *
	 * @return void
	 */
	public function test_clear_responses_cache_skips_other_comments(): void {
		$post_id    = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->factory->comment->create( array( 'comment_post_ID' => $post_id ) );
		$generation = ( new Cache( $post_id ) )->generation();

		wp_set_comment_status( $comment_id, 'spam' );

		$this->assertSame( $generation, ( new Cache( $post_id ) )->generation(), 'Failed to assert the list is kept.' );
	}

	/**
	 * Coverage for track_unapproval.
	 *
	 * @since 0.37.3
	 * @covers ::track_unapproval
	 *
	 * @return void
	 */
	public function test_track_unapproval(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 0,
			)
		);
		$other   = $this->factory->comment->create( array( 'comment_post_ID' => $post_id ) );
		$marked  = static fn( int $comment_id ): string => (string) get_comment_meta(
			$comment_id,
			Token::UNAPPROVED_META_KEY,
			true
		);

		wp_set_comment_status( $other, 'hold' );
		$this->assertSame( '', $marked( $other ), 'Failed to assert a comment that is no RSVP is left alone.' );

		wp_set_comment_status( $rsvp_id, 'spam' );
		$this->assertSame( '', $marked( $rsvp_id ), 'Failed to assert an RSVP nobody confirmed is not marked.' );

		wp_set_comment_status( $rsvp_id, 'approve' );
		wp_set_comment_status( $rsvp_id, 'hold' );
		$this->assertSame( '1', $marked( $rsvp_id ), 'Failed to assert an unapproved RSVP is marked.' );

		wp_set_comment_status( $rsvp_id, 'trash' );
		$this->assertSame( '1', $marked( $rsvp_id ), 'Failed to assert the mark stays while the RSVP is trashed.' );

		wp_set_comment_status( $rsvp_id, 'approve' );
		$this->assertSame( '', $marked( $rsvp_id ), 'Failed to assert approving the RSVP removes the mark.' );

		wp_set_comment_status( $rsvp_id, 'spam' );
		wp_set_comment_status( $rsvp_id, 'hold' );
		$this->assertSame( '1', $marked( $rsvp_id ), 'Failed to assert an RSVP unapproved from spam is marked.' );
	}

	/**
	 * An RSVP a moderator moves back to unapproved from spam or trash is marked.
	 *
	 * It starts as one nobody confirmed, which has no mark. Only a moderator
	 * moves an RSVP to unapproved, so after that its link no longer confirms
	 * it; approving it is up to the moderator.
	 *
	 * @since 0.37.3
	 * @covers ::track_unapproval
	 *
	 * @dataProvider data_moves_back_to_unapproved
	 *
	 * @param callable $move_back Moves the RSVP away and back to unapproved.
	 *
	 * @return void
	 */
	public function test_track_unapproval_marks_a_move_back_to_unapproved( callable $move_back ): void {
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ),
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 0,
			)
		);

		$move_back( $rsvp_id );

		$this->assertSame( '0', get_comment( $rsvp_id )->comment_approved, 'Failed to assert the RSVP is unapproved.' );
		$this->assertSame( '1', get_comment_meta( $rsvp_id, Token::UNAPPROVED_META_KEY, true ) );
		$this->assertTrue( ( new Token( $rsvp_id ) )->is_moderated() );
	}

	/**
	 * Ways a moderator moves an RSVP back to unapproved.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function data_moves_back_to_unapproved(): array {
		return array(
			'unapproved from spam'  => array(
				static function ( int $rsvp_id ): void {
					wp_set_comment_status( $rsvp_id, 'spam' );
					wp_set_comment_status( $rsvp_id, 'hold' );
				},
			),
			'restored from trash'   => array(
				static function ( int $rsvp_id ): void {
					wp_trash_comment( $rsvp_id );
					wp_untrash_comment( $rsvp_id );
				},
			),
			'unapproved from trash' => array(
				static function ( int $rsvp_id ): void {
					wp_set_comment_status( $rsvp_id, 'trash' );
					wp_set_comment_status( $rsvp_id, 'hold' );
				},
			),
		);
	}

	/**
	 * Only a POST with the button's field is a press of the button.
	 *
	 * @since 0.37.2
	 * @covers ::is_confirm_request
	 *
	 * @return void
	 */
	public function test_is_confirm_request(): void {
		$instance = Setup::get_instance();

		$_SERVER['REQUEST_METHOD'] = 'post';
		$this->assertFalse( $instance->is_confirm_request(), 'A POST without the field.' );

		$this->set_post_params( array( Setup::CONFIRM_FIELD => '1' ) );
		$this->assertTrue( $instance->is_confirm_request(), 'A POST with the field, in any case.' );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertFalse( $instance->is_confirm_request(), 'A GET with the field.' );
	}

	/**
	 * The confirm page has one heading, links to the event as plain text, and posts back to the link.
	 *
	 * @since 0.37.2
	 * @covers ::show_confirm_page
	 *
	 * @return void
	 */
	public function test_show_confirm_page(): void {
		$comment_id = $this->prepare_magic_link();
		$post       = get_post( (int) get_comment( $comment_id )->comment_post_ID );

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'show_confirm_page', array( $post, $comment_id ) );
			$this->fail( 'The page should stop the request.' );
		} catch ( WPDieException $e ) {
			$page = $e->getMessage();
		}

		$this->assertSame( 1, substr_count( $page, '<h1>' ), 'The page has exactly one level-one heading.' );
		$this->assertStringContainsString( '<h1>Confirm your RSVP</h1>', $page );
		$this->assertLessThan(
			strpos( $page, 'Press the button' ),
			strpos( $page, '<h1>' ),
			'The heading comes before the sentence.'
		);
		$this->assertLessThan( strpos( $page, '<form' ), strpos( $page, '<h1>' ), 'The heading precedes the button.' );
		$this->assertStringContainsString(
			sprintf( '<a href="%s">Gala &amp; Dinner</a>', esc_url( get_permalink( $post ) ) ),
			$page,
			'The event title links to the event permalink.'
		);
		$this->assertStringContainsString( 'See the event before you confirm:', $page );
		$this->assertStringNotContainsString(
			'gatherpress_rsvp_token',
			get_permalink( $post ),
			'The link has no token.'
		);
		$this->assertStringContainsString( 'confirm your RSVP for Gala &amp; Dinner.', $page );
		$this->assertStringNotContainsString( '<b>', $page, 'The event title is plain text.' );
		$this->assertStringNotContainsString( 'action=', $page, 'The form posts back to the link it was opened from.' );
		$this->assertStringContainsString( '>Confirm RSVP</button>', $page );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'Showing the page does not confirm.' );
	}

	/**
	 * Following the event link does not confirm the RSVP; only the button's POST does.
	 *
	 * @since TBD
	 * @covers ::show_confirm_page
	 * @covers ::is_confirm_request
	 *
	 * @return void
	 */
	public function test_show_confirm_page_link_does_not_confirm(): void {
		$comment_id = $this->prepare_magic_link();
		$post       = get_post( (int) get_comment( $comment_id )->comment_post_ID );
		$permalink  = get_permalink( $post );

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'show_confirm_page', array( $post, $comment_id ) );
			$this->fail( 'The page should stop the request.' );
		} catch ( WPDieException $e ) {
			$page = $e->getMessage();
		}

		$this->assertStringContainsString( sprintf( '<a href="%s">', esc_url( $permalink ) ), $page );
		$this->assertStringNotContainsString( Setup::CONFIRM_FIELD, $permalink, 'The link carries no confirm field.' );

		// A GET to the link is not a press of the button, so the handler leaves the RSVP waiting.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertFalse( Setup::get_instance()->is_confirm_request() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP is still waiting.' );
	}

	/**
	 * The heading and the link label are translatable through the project's i18n functions.
	 *
	 * @since TBD
	 * @covers ::show_confirm_page
	 *
	 * @return void
	 */
	public function test_show_confirm_page_strings_are_translatable(): void {
		$comment_id = $this->prepare_magic_link();
		$post       = get_post( (int) get_comment( $comment_id )->comment_post_ID );

		$translations = array(
			'Confirm your RSVP'                 => 'Translated heading',
			'See the event before you confirm:' => 'Translated link label',
		);

		$translate = static function ( $translation, $text, $domain ) use ( $translations ) {
			return 'gatherpress' === $domain && isset( $translations[ $text ] ) ? $translations[ $text ] : $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'show_confirm_page', array( $post, $comment_id ) );
			$this->fail( 'The page should stop the request.' );
		} catch ( WPDieException $e ) {
			$page = $e->getMessage();
		} finally {
			remove_filter( 'gettext', $translate, 10 );
		}

		$this->assertStringContainsString( '<h1>Translated heading</h1>', $page );
		$this->assertStringContainsString( '<p>Translated link label <a href="', $page );
	}

	/**
	 * The event link and title follow the RSVP's own occurrence in a repeating event.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_token
	 * @covers ::show_confirm_page
	 *
	 * @return void
	 */
	public function test_show_confirm_page_follows_rsvp_occurrence_of_repeating_event(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Weekly meetup',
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

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, '20990112T190000' );
		$this->assertIsInt( $override_id );
		wp_update_post(
			array(
				'ID'         => $override_id,
				'post_title' => 'January 12 edition',
			)
		);

		$comment_id = (int) $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'later-date@example.test',
				'comment_approved'     => 0,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();
		$this->set_url_params( array( 'gatherpress_rsvp_token' => $token->get_token_string() ) );
		Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );

		$expected_url = Occurrence_Pages::url( (string) get_permalink( get_post( $post_id ) ), '20990112T190000' );
		$page         = $this->run_token_handler();

		$this->assertStringContainsString(
			sprintf( '<a href="%s">January 12 edition</a>', esc_url( $expected_url ) ),
			$page,
			'The link and title come from the RSVP occurrence.'
		);
		$this->assertStringContainsString( 'confirm your RSVP for January 12 edition.', $page );
		$this->assertStringNotContainsString( 'Weekly meetup', $page, 'The series title is not used.' );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ), 'The occurrence shown is put back.' );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved, 'The RSVP is still waiting.' );
	}

	/**
	 * The page names the event by its full title, also when it has a `<`.
	 *
	 * @since TBD
	 * @covers ::show_confirm_page
	 *
	 * @return void
	 */
	public function test_show_confirm_page_gives_the_full_title(): void {
		// As an administrator saves it. Others' titles are stored with the `<` encoded.
		kses_remove_filters();

		$comment_id = $this->prepare_magic_link( 0, 'I <3 <em>WordPress</em>' );
		$post       = get_post( (int) get_comment( $comment_id )->comment_post_ID );

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'show_confirm_page', array( $post, $comment_id ) );
			$this->fail( 'The page should stop the request.' );
		} catch ( WPDieException $e ) {
			$page = $e->getMessage();
		}

		$this->assertStringContainsString( 'confirm your RSVP for I &lt;3 WordPress.', $page );
		$this->assertStringContainsString( '>I &lt;3 WordPress</a>', $page );
	}

	/**
	 * An event without a title gets named fallback link text that is translatable.
	 *
	 * @since TBD
	 * @covers ::show_confirm_page
	 *
	 * @return void
	 */
	public function test_show_confirm_page_empty_title_uses_fallback_link_text(): void {
		$comment_id = $this->prepare_magic_link( 0, '' );
		$post       = get_post( (int) get_comment( $comment_id )->comment_post_ID );

		$translate = static function ( $translation, $text, $domain ) {
			return 'gatherpress' === $domain && 'View event' === $text ? 'Translated view event' : $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'show_confirm_page', array( $post, $comment_id ) );
			$this->fail( 'The page should stop the request.' );
		} catch ( WPDieException $e ) {
			$page = $e->getMessage();
		} finally {
			remove_filter( 'gettext', $translate, 10 );
		}

		$this->assertStringContainsString(
			sprintf( '<a href="%s">Translated view event</a>', esc_url( (string) get_permalink( $post ) ) ),
			$page,
			'The fallback link text is used when the event has no title, and it is translatable.'
		);
		$this->assertStringContainsString(
			'<p>Press the button to confirm your RSVP.</p>',
			$page,
			'The sentence is complete without a title.'
		);
	}

	/**
	 * A valid token on a post without RSVP support approves nothing.
	 *
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_skips_post_without_rsvp_support(): void {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $this->factory->post->create(),
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'test@example.com',
				'comment_approved'     => 0,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();
		$token_string = $token->get_token_string();

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $token_string ) {
				return INPUT_GET === $type && 'gatherpress_rsvp_token' === $var_name ? $token_string : $pre_value;
			},
			10,
			3
		);

		Setup::get_instance()->handle_rsvp_token();

		$this->assertSame( '0', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * Without a session cookie the handler must NOT queue no-cache headers,
	 * otherwise every page request would become uncacheable, defeating the
	 * host's page cache for the vast majority of traffic.
	 *
	 * @covers ::handle_rsvp_token
	 *
	 * @return void
	 */
	public function test_handle_rsvp_token_skips_nocache_headers_when_token_absent(): void {
		// Ensure baseline: no nocache_headers wiring before the call.
		remove_action( 'send_headers', 'nocache_headers' );

		Setup::get_instance()->handle_rsvp_token();

		$has_action = has_action( 'send_headers', 'nocache_headers' );

		$this->assertFalse(
			$has_action,
			'`send_headers` must not be wired to `nocache_headers` on requests that carry no session cookie.'
		);
	}

	/**
	 * Coverage for adjust_comments_number with non-event post.
	 *
	 * @covers ::adjust_comments_number
	 *
	 * @return void
	 */
	public function test_adjust_comments_number_non_event_post(): void {
		$post_id = $this->factory->post->create();

		$this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
			)
		);

		$instance = Setup::get_instance();
		$result   = $instance->adjust_comments_number( 5, $post_id );

		// Should return original count for non-event posts.
		$this->assertSame( 5, $result );
	}

	/**
	 * Coverage for set_rsvp_screen_options method.
	 *
	 * @covers ::set_rsvp_screen_options
	 * @covers ::get_per_page_option
	 *
	 * @return void
	 */
	public function test_set_rsvp_screen_options(): void {
		$instance = Setup::get_instance();

		// Test with correct option name.
		$result = $instance->set_rsvp_screen_options( false, sprintf( '%s_per_page', Rsvp::COMMENT_TYPE ), 20 );
		$this->assertSame( 20, $result );

		// Test with incorrect option name.
		$result = $instance->set_rsvp_screen_options( false, 'other_option', 20 );
		$this->assertSame( false, $result );
	}

	/**
	 * Coverage for highlight_admin_menu method.
	 *
	 * @covers ::highlight_admin_menu
	 *
	 * @return void
	 */
	public function test_highlight_admin_menu(): void {
		global $plugin_page;

		$instance = Setup::get_instance();

		// Test with RSVP page.
		$plugin_page = Rsvp::COMMENT_TYPE; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$result      = $instance->highlight_admin_menu( 'index.php' );

		$this->assertSame( sprintf( 'edit.php?post_type=%s', Event::POST_TYPE ), $result );
		$this->assertTrue( has_filter( 'submenu_file', array( $instance, 'set_submenu_file' ) ) !== false );

		// Clean up.
		remove_filter( 'submenu_file', array( $instance, 'set_submenu_file' ) );
		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Coverage for highlight_admin_menu method with different page.
	 *
	 * @covers ::highlight_admin_menu
	 *
	 * @return void
	 */
	public function test_highlight_admin_menu_different_page(): void {
		global $plugin_page;

		$instance = Setup::get_instance();

		// Test with different page.
		$plugin_page = 'some_other_page'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$result      = $instance->highlight_admin_menu( 'index.php' );

		$this->assertSame( 'index.php', $result );

		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * The highlighted parent follows the RSVP-supporting post type whose
	 * menu the current RSVPs page lives under (#1849).
	 *
	 * @covers ::highlight_admin_menu
	 *
	 * @return void
	 */
	public function test_highlight_admin_menu_follows_supporting_post_type(): void {
		global $plugin_page, $typenow;

		register_post_type(
			'gatherpress_probe',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-rsvp' ),
			)
		);

		$instance = Setup::get_instance();

		$plugin_page = Rsvp::COMMENT_TYPE; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$typenow     = 'gatherpress_probe'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame(
			'edit.php?post_type=gatherpress_probe',
			$instance->highlight_admin_menu( 'index.php' ),
			'Highlighted parent should follow the supporting post type.'
		);

		// A non-supporting post type falls back to the event post type.
		$typenow = 'post'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame(
			sprintf( 'edit.php?post_type=%s', Event::POST_TYPE ),
			$instance->highlight_admin_menu( 'index.php' ),
			'Highlighted parent should fall back to the event post type.'
		);

		// Clean up.
		remove_filter( 'submenu_file', array( $instance, 'set_submenu_file' ) );
		unregister_post_type( 'gatherpress_probe' );
		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$typenow     = ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Coverage for set_submenu_file method.
	 *
	 * @covers ::set_submenu_file
	 *
	 * @return void
	 */
	public function test_set_submenu_file(): void {
		$instance = Setup::get_instance();

		$result = $instance->set_submenu_file();
		$this->assertSame( Rsvp::COMMENT_TYPE, $result );
	}

	/**
	 * Test add_rsvp_submenu_page method.
	 *
	 * @covers ::add_rsvp_submenu_page
	 * @covers ::get_per_page_option
	 *
	 * @return void
	 */
	public function test_add_rsvp_submenu_page(): void {
		global $submenu;

		// Initialize submenu if not set.
		if ( ! is_array( $submenu ) ) {
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$instance = Setup::get_instance();
		$instance->add_rsvp_submenu_page();

		// Verify that the load hook was registered.
		$hook_name = sprintf( 'load-events_page_%s', Rsvp::COMMENT_TYPE );

		// Set up a proper screen context for add_screen_option to work.
		$screen_id = sprintf( 'events_page_%s', Rsvp::COMMENT_TYPE );
		set_current_screen( $screen_id );

		// Trigger the load hook to test the callback (tests target code).
		do_action( $hook_name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound

		// Verify screen option was added.
		$screen = get_current_screen();
		$this->assertNotNull( $screen, 'Screen should be set.' );

		// Clean up.
		set_current_screen( 'front' );
	}

	/**
	 * Returns whether the RSVPs submenu is registered under a post type's menu.
	 *
	 * @param string $post_type Post type slug.
	 *
	 * @return bool True when the RSVPs submenu exists for the post type.
	 */
	protected function has_rsvp_submenu_for_post_type( string $post_type ): bool {
		global $submenu;

		$parent = sprintf( 'edit.php?post_type=%s', $post_type );

		foreach ( $submenu[ $parent ] ?? array() as $item ) {
			if ( Rsvp::COMMENT_TYPE === ( $item[2] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The RSVPs submenu is not added when no post type supports
	 * `gatherpress-rsvp` — e.g. a companion plugin removed the support
	 * from the event post type (#1849).
	 *
	 * @covers ::add_rsvp_submenu_page
	 *
	 * @return void
	 */
	public function test_add_rsvp_submenu_page_bails_without_supporting_post_type(): void {
		global $submenu;

		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$instance = Setup::get_instance();

		remove_post_type_support( Event::POST_TYPE, 'gatherpress-rsvp' );

		$instance->add_rsvp_submenu_page();

		$this->assertFalse(
			$this->has_rsvp_submenu_for_post_type( Event::POST_TYPE ),
			'No RSVPs submenu should be added when no post type supports gatherpress-rsvp.'
		);

		// Restore the support for subsequent tests.
		add_post_type_support( Event::POST_TYPE, 'gatherpress-rsvp' );

		$instance->add_rsvp_submenu_page();

		$this->assertTrue(
			$this->has_rsvp_submenu_for_post_type( Event::POST_TYPE ),
			'RSVPs submenu should be added once a post type supports gatherpress-rsvp again.'
		);
	}

	/**
	 * Every post type declaring `gatherpress-rsvp` support gets its own
	 * RSVPs submenu (#1849).
	 *
	 * @covers ::add_rsvp_submenu_page
	 *
	 * @return void
	 */
	public function test_add_rsvp_submenu_page_adds_menu_for_each_supporting_post_type(): void {
		global $submenu;

		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		register_post_type(
			'gatherpress_probe',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-rsvp' ),
			)
		);

		Setup::get_instance()->add_rsvp_submenu_page();

		$this->assertTrue(
			$this->has_rsvp_submenu_for_post_type( Event::POST_TYPE ),
			'RSVPs submenu should be added under the event post type menu.'
		);
		$this->assertTrue(
			$this->has_rsvp_submenu_for_post_type( 'gatherpress_probe' ),
			'RSVPs submenu should be added under every other supporting post type menu.'
		);

		unregister_post_type( 'gatherpress_probe' );
	}

	/**
	 * The load-hook handler scopes the list table to the current screen's
	 * post type, falling back to the event post type for screens without a
	 * supporting post type (#1849).
	 *
	 * @covers ::prepare_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_admin_page_scopes_list_table_to_screen_post_type(): void {
		register_post_type(
			'gatherpress_probe',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-rsvp' ),
			)
		);

		$instance = Setup::get_instance();

		set_current_screen( sprintf( 'probes_page_%s', Rsvp::COMMENT_TYPE ) );
		get_current_screen()->post_type = 'gatherpress_probe';

		$instance->prepare_rsvp_admin_page();

		$list_table = Utility::get_hidden_property( $instance, 'list_table' );

		$this->assertSame(
			'gatherpress_probe',
			Utility::get_hidden_property( $list_table, 'post_type' ),
			'List table should be scoped to the screen post type.'
		);

		// A screen without a supporting post type falls back to the event post type.
		get_current_screen()->post_type = 'post';

		$instance->prepare_rsvp_admin_page();

		$list_table = Utility::get_hidden_property( $instance, 'list_table' );

		$this->assertSame(
			Event::POST_TYPE,
			Utility::get_hidden_property( $list_table, 'post_type' ),
			'List table should fall back to the event post type for non-supporting screens.'
		);

		unregister_post_type( 'gatherpress_probe' );
		set_current_screen( 'front' );
	}

	/**
	 * Test setup_rsvp_list_table_screen_options method.
	 *
	 * @covers ::setup_rsvp_list_table_screen_options
	 * @covers ::get_per_page_option
	 *
	 * @return void
	 */
	public function test_setup_rsvp_list_table_screen_options(): void {
		$instance = Setup::get_instance();

		// Set up list_table property.
		Utility::set_and_get_hidden_property( $instance, 'list_table', new List_Table() );

		// Set up a proper screen context for add_screen_option to work.
		$screen_id = sprintf( 'events_page_%s', Rsvp::COMMENT_TYPE );
		set_current_screen( $screen_id );

		// Call the public method.
		$instance->setup_rsvp_list_table_screen_options();

		// Verify screen option was added.
		$screen  = get_current_screen();
		$options = $screen->get_options();

		$this->assertNotEmpty( $options, 'Screen options should not be empty' );
		$this->assertArrayHasKey( 'per_page', $options, 'Per page option should be registered' );
		$this->assertEquals(
			List_Table::DEFAULT_PER_PAGE,
			$options['per_page']['default'],
			'Default per page should match List_Table::DEFAULT_PER_PAGE'
		);

		// Clean up.
		set_current_screen( 'front' );
	}

	/**
	 * Test render_rsvp_admin_page method.
	 *
	 * @covers ::render_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_render_rsvp_admin_page(): void {
		// Create admin user with proper capabilities.
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$instance = Setup::get_instance();

		ob_start();
		$instance->render_rsvp_admin_page();
		$output = ob_get_clean();

		// Should output something.
		$this->assertNotEmpty( $output );

		wp_set_current_user( 0 );
	}

	/**
	 * Test add_rsvp_screen_options method.
	 *
	 * @covers ::add_rsvp_screen_options
	 *
	 * @return void
	 */
	public function test_add_rsvp_screen_options(): void {
		$instance = Setup::get_instance();

		// Mock the screen.
		set_current_screen( 'edit-comments' );

		// Should execute without errors.
		$instance->add_rsvp_screen_options();
		$this->assertTrue( true );

		// Clean up.
		set_current_screen( 'front' );
	}

	/**
	 * Test set_rsvp_screen_options with invalid option.
	 *
	 * @covers ::set_rsvp_screen_options
	 *
	 * @return void
	 */
	public function test_set_rsvp_screen_options_invalid_option(): void {
		$instance = Setup::get_instance();

		// Test with invalid option name.
		$result = $instance->set_rsvp_screen_options( false, 'invalid_option', 10 );

		// Should return false for invalid option.
		$this->assertFalse( $result );
	}

	/**
	 * Test add_rsvp_screen_options with correct page parameter.
	 *
	 * @covers ::add_rsvp_screen_options
	 * @covers ::get_per_page_option
	 *
	 * @return void
	 */
	public function test_add_rsvp_screen_options_with_page_parameter(): void {
		// Set the page URL parameter for the RSVP page.
		$this->set_url_params( array( 'page' => Rsvp::COMMENT_TYPE ) );

		$instance = Setup::get_instance();

		// Mock the screen - use a proper admin screen.
		$screen = \WP_Screen::get( 'admin_init' );
		set_current_screen( $screen );

		// Should execute and add screen option.
		$instance->add_rsvp_screen_options();

		$screen = get_current_screen();
		$this->assertNotNull( $screen );

		// Clean up.
		set_current_screen( 'front' );
	}

	/**
	 * Test add_rsvp_screen_options without page parameter returns early.
	 *
	 * @covers ::add_rsvp_screen_options
	 *
	 * @return void
	 */
	public function test_add_rsvp_screen_options_without_page_returns_early(): void {
		$instance = Setup::get_instance();

		// Should return early without doing anything.
		$instance->add_rsvp_screen_options();

		// Should execute without errors.
		$this->assertTrue( true );
	}

	/**
	 * Test render_rsvp_admin_page with request parameters.
	 *
	 * @covers ::render_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_render_rsvp_admin_page_with_request_parameters(): void {
		// Create admin user with proper capabilities.
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		// Set up request parameters.
		$this->set_url_params(
			array(
				's'      => 'test search',
				'status' => 'attending',
			)
		);

		$instance = Setup::get_instance();

		ob_start();
		$instance->render_rsvp_admin_page();
		$output = ob_get_clean();

		// Should output something.
		$this->assertNotEmpty( $output );

		// Clean up.
		wp_set_current_user( 0 );
	}

	/**
	 * Searching from a check-in filtered screen keeps the filter.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::render_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_render_rsvp_admin_page_keeps_the_check_in_filter_in_search(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$_REQUEST['check_in'] = 'not-recorded';

		ob_start();
		Setup::get_instance()->render_rsvp_admin_page();
		$output = ob_get_clean();

		unset( $_REQUEST['check_in'] );

		$this->assertStringContainsString(
			'<input type="hidden" name="check_in" value="not-recorded" />',
			$output
		);
	}

	/**
	 * Test render_rsvp_admin_page without capability.
	 *
	 * @covers ::render_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_render_rsvp_admin_page_without_capability(): void {
		// Create subscriber user without RSVP capability.
		$user_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		$instance = Setup::get_instance();

		// Should trigger wp_die.
		$this->expectException( 'WPDieException' );
		$instance->render_rsvp_admin_page();

		wp_set_current_user( 0 );
	}

	/**
	 * Test maybe_set_rsvp_meta_default delegates to Rsvp::initialize_enabled.
	 *
	 * @covers ::maybe_set_rsvp_meta_default
	 * @covers ::resolve_pending_rsvp_defaults
	 * @covers \GatherPress\Core\Rsvp::initialize_enabled
	 *
	 * @return void
	 */
	public function test_maybe_set_rsvp_meta_default_delegates_to_rsvp(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Default mode is enabled; the delegation should write 1 at shutdown.
		$instance->maybe_set_rsvp_meta_default( $post_id );
		$instance->resolve_pending_rsvp_defaults();

		$this->assertSame(
			array( '1' ),
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', false ),
			'Delegation to Rsvp::initialize_enabled should write meta as 1 in enabled mode.'
		);
	}

	/**
	 * The RSVP default is not written during the insert, only at shutdown.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_set_rsvp_meta_default
	 * @covers ::resolve_pending_rsvp_defaults
	 * @covers \GatherPress\Core\Rsvp::initialize_enabled
	 *
	 * @return void
	 */
	public function test_maybe_set_rsvp_meta_default_waits_for_shutdown(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertFalse(
			metadata_exists( 'post', $post_id, 'gatherpress_enable_rsvp' ),
			'Failed to assert the insert left no seeded row to collide with.'
		);
		$this->assertSame(
			10,
			has_action( 'shutdown', array( Setup::get_instance(), 'resolve_pending_rsvp_defaults' ) ),
			'Failed to assert the default is queued for shutdown.'
		);

		Setup::get_instance()->resolve_pending_rsvp_defaults();

		$this->assertSame(
			array( '1' ),
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', false ),
			'Failed to assert the default was written at shutdown.'
		);
	}

	/**
	 * A duplicated event keeps the source event's RSVP setting, in a single row.
	 *
	 * Duplicate and import tools insert the post first and copy meta afterwards
	 * with add_post_meta(), which appends. A default seeded during the insert
	 * left two rows, so the copy read the default and its REST meta update
	 * failed with a 500.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_set_rsvp_meta_default
	 * @covers ::resolve_pending_rsvp_defaults
	 * @covers \GatherPress\Core\Rsvp::initialize_enabled
	 *
	 * @return void
	 */
	public function test_maybe_set_rsvp_meta_default_keeps_a_duplicated_events_setting(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// The duplicate's meta copy lands after the insert: the source had RSVP off.
		add_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		Setup::get_instance()->resolve_pending_rsvp_defaults();

		$this->assertSame(
			array( '0' ),
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', false ),
			'Failed to assert the copied setting is the only stored value.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_events/' . $post_id );

		$request->set_param( 'meta', array( 'gatherpress_enable_rsvp' => 0 ) );

		$this->assertSame(
			200,
			rest_get_server()->dispatch( $request )->get_status(),
			'Failed to assert the copy saves its unchanged setting over REST.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A post inserted inside switch_to_blog() gets its RSVP default on its own site.
	 *
	 * @since 0.37.3
	 *
	 * @group multisite
	 * @covers ::maybe_set_rsvp_meta_default
	 * @covers ::resolve_pending_rsvp_defaults
	 *
	 * @return void
	 */
	public function test_resolve_pending_rsvp_defaults_on_the_posts_site(): void {
		$current = get_current_blog_id();
		$site_id = $this->factory()->blog->create();
		$here    = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		switch_to_blog( $site_id );
		$there = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		restore_current_blog();

		Setup::get_instance()->resolve_pending_rsvp_defaults();

		$this->assertSame( $current, get_current_blog_id(), 'Failed to assert the site was restored.' );
		$this->assertSame( array( '1' ), get_post_meta( $here, 'gatherpress_enable_rsvp', false ) );

		switch_to_blog( $site_id );
		$stored = get_post_meta( $there, 'gatherpress_enable_rsvp', false );
		restore_current_blog();

		$this->assertSame( array( '1' ), $stored, 'Failed to assert the other site\'s post got its default.' );
	}

	/**
	 * A post that already has its RSVP setting is not queued.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_set_rsvp_meta_default
	 *
	 * @return void
	 */
	public function test_maybe_set_rsvp_meta_default_skips_stored_meta(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$instance->resolve_pending_rsvp_defaults();
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		$instance->maybe_set_rsvp_meta_default( $post_id );
		$instance->resolve_pending_rsvp_defaults();

		$this->assertSame(
			array( '0' ),
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', false ),
			'Failed to assert the stored setting is unchanged.'
		);
	}

	/**
	 * A post deleted before shutdown is skipped.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::resolve_pending_rsvp_defaults
	 *
	 * @return void
	 */
	public function test_resolve_pending_rsvp_defaults_skips_deleted_post(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_delete_post( $post_id, true );
		Setup::get_instance()->resolve_pending_rsvp_defaults();

		$this->assertFalse(
			metadata_exists( 'post', $post_id, 'gatherpress_enable_rsvp' ),
			'Failed to assert no meta was written for a deleted post.'
		);
	}

	/**
	 * Test maybe_set_rsvp_meta_default skips non-event post types.
	 *
	 * @covers ::maybe_set_rsvp_meta_default
	 *
	 * @return void
	 */
	public function test_maybe_set_rsvp_meta_default_skips_non_event_post_type(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => 'post' ) );

		// Standard post type does not support gatherpress-rsvp; meta should not be written.
		Setup::get_instance()->maybe_set_rsvp_meta_default( $post_id );

		$this->assertSame(
			'',
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', true ),
			'Meta should not be written for non-event post types.'
		);
	}

	/**
	 * Test maybe_disable_rsvp when rsvp_mode is not disabled.
	 *
	 * @covers ::maybe_disable_rsvp
	 *
	 * @return void
	 */
	public function test_maybe_disable_rsvp_when_enabled(): void {
		$instance = Setup::get_instance();

		// Verify that the event post type supports RSVP before the call.
		$this->assertTrue(
			post_type_supports( Event::POST_TYPE, 'gatherpress-rsvp' ),
			'Event post type should support gatherpress-rsvp before disabling.'
		);

		// With rsvp_mode defaulting to enabled, this should be a no-op.
		$instance->maybe_disable_rsvp();

		// Verify support is still present.
		$this->assertTrue(
			post_type_supports( Event::POST_TYPE, 'gatherpress-rsvp' ),
			'Event post type should still support gatherpress-rsvp when RSVP is enabled.'
		);
	}

	/**
	 * Test maybe_disable_rsvp removes post type support when setting is disabled.
	 *
	 * @covers ::maybe_disable_rsvp
	 *
	 * @return void
	 */
	public function test_maybe_disable_rsvp_when_disabled(): void {
		$instance = Setup::get_instance();

		// Temporarily set rsvp_mode to disabled via the settings option.
		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		// Ensure the event post type currently supports RSVP.
		add_post_type_support( Event::POST_TYPE, 'gatherpress-rsvp' );

		$instance->maybe_disable_rsvp();

		// Verify support has been removed.
		$this->assertFalse(
			post_type_supports( Event::POST_TYPE, 'gatherpress-rsvp' ),
			'Event post type should no longer support gatherpress-rsvp when RSVP is disabled.'
		);

		// Restore the setting and support for other tests.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
		add_post_type_support( Event::POST_TYPE, 'gatherpress-rsvp' );
	}

	/**
	 * Test filter_rsvp_block_types returns all blocks unchanged when RSVP is enabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_when_enabled(): void {
		$instance = Setup::get_instance();

		// Both rsvp_mode and enable_open_rsvp must be active for no filtering to occur.
		Settings::get_instance()->set( 'enable_open_rsvp', true );

		$initial_value = true;
		$result        = $instance->filter_rsvp_block_types( $initial_value );

		$this->assertSame(
			$initial_value,
			$result,
			'When both RSVP mode and open RSVP are enabled, block types should be returned unchanged.'
		);

		// Restore setting.
		Settings::get_instance()->set( 'enable_open_rsvp', false );
	}

	/**
	 * Test filter_rsvp_block_types removes RSVP blocks when RSVP is disabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_when_disabled(): void {
		$instance = Setup::get_instance();

		// Temporarily set rsvp_mode to disabled via the settings option.
		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		// Pass a known array containing RSVP and non-RSVP block names.
		$block_list = array(
			'core/paragraph',
			'gatherpress/rsvp',
			'gatherpress/rsvp-form',
			'gatherpress/event-date',
			'gatherpress/rsvp-response',
		);

		$result = $instance->filter_rsvp_block_types( $block_list );

		// RSVP blocks should have been removed.
		$this->assertNotContains(
			'gatherpress/rsvp',
			$result,
			'gatherpress/rsvp block should be removed when RSVP is disabled.'
		);
		$this->assertNotContains(
			'gatherpress/rsvp-form',
			$result,
			'gatherpress/rsvp-form block should be removed when RSVP is disabled.'
		);
		$this->assertNotContains(
			'gatherpress/rsvp-response',
			$result,
			'gatherpress/rsvp-response block should be removed when RSVP is disabled.'
		);

		// Non-RSVP blocks should remain.
		$this->assertContains(
			'core/paragraph',
			$result,
			'core/paragraph block should remain when RSVP is disabled.'
		);
		$this->assertContains(
			'gatherpress/event-date',
			$result,
			'gatherpress/event-date block should remain when RSVP is disabled.'
		);

		// Restore the setting for other tests.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests filter_rsvp_block_types expands true to array and removes RSVP blocks when disabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_expands_true_when_disabled(): void {
		$instance = Setup::get_instance();

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		// Pass true (all blocks allowed) — should expand and filter out RSVP blocks.
		$result = $instance->filter_rsvp_block_types( true );

		$this->assertIsArray( $result, 'Result should be an array when all blocks were allowed.' );
		$this->assertNotContains(
			'gatherpress/rsvp',
			$result,
			'gatherpress/rsvp block should be removed when RSVP is disabled.'
		);

		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests filter_rsvp_block_types returns non-array value unchanged when disabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_returns_non_array_unchanged_when_disabled(): void {
		$instance = Setup::get_instance();

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		// Pass false (not true, not array) — should be returned as-is.
		$result = $instance->filter_rsvp_block_types( false );

		$this->assertFalse( $result, 'Non-array, non-true value should be returned unchanged.' );

		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests filter_rsvp_block_types removes only rsvp-form when open RSVP is disabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_removes_rsvp_form_when_open_rsvp_disabled(): void {
		$instance = Setup::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', false );

		$block_list = array(
			'core/paragraph',
			'gatherpress/rsvp',
			'gatherpress/rsvp-form',
			'gatherpress/rsvp-response',
			'gatherpress/event-date',
		);

		$result = $instance->filter_rsvp_block_types( $block_list );

		// Only gatherpress/rsvp-form should be removed.
		$this->assertNotContains(
			'gatherpress/rsvp-form',
			$result,
			'gatherpress/rsvp-form should be removed when open RSVP is disabled.'
		);

		// Other RSVP blocks should remain.
		$this->assertContains(
			'gatherpress/rsvp',
			$result,
			'gatherpress/rsvp block should remain when only open RSVP is disabled.'
		);
		$this->assertContains(
			'gatherpress/rsvp-response',
			$result,
			'gatherpress/rsvp-response block should remain when only open RSVP is disabled.'
		);
		$this->assertContains(
			'core/paragraph',
			$result,
			'core/paragraph block should remain when only open RSVP is disabled.'
		);

		// Restore setting.
		Settings::get_instance()->set( 'enable_open_rsvp', true );
	}

	/**
	 * Tests filter_rsvp_block_types expands true to array and removes only rsvp-form when open RSVP is disabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_expands_true_when_open_rsvp_disabled(): void {
		$instance = Setup::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', false );

		$result = $instance->filter_rsvp_block_types( true );

		$this->assertIsArray( $result, 'Result should be an array when all blocks were allowed.' );
		$this->assertNotContains(
			'gatherpress/rsvp-form',
			$result,
			'gatherpress/rsvp-form should be removed when open RSVP is disabled.'
		);
		$this->assertContains(
			'gatherpress/rsvp',
			$result,
			'gatherpress/rsvp block should remain when only open RSVP is disabled.'
		);

		// Restore setting.
		Settings::get_instance()->set( 'enable_open_rsvp', true );
	}

	/**
	 * Tests filter_rsvp_block_types returns non-array value unchanged when only open RSVP is disabled.
	 *
	 * @covers ::filter_rsvp_block_types
	 *
	 * @return void
	 */
	public function test_filter_rsvp_block_types_returns_non_array_unchanged_when_open_rsvp_disabled(): void {
		$instance = Setup::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', false );

		$result = $instance->filter_rsvp_block_types( false );

		$this->assertFalse( $result, 'Non-array, non-true value should be returned unchanged.' );

		// Restore setting.
		Settings::get_instance()->set( 'enable_open_rsvp', true );
	}

	/**
	 * Tests add_rsvp_submenu_page returns early when RSVP is globally disabled.
	 *
	 * @covers ::add_rsvp_submenu_page
	 *
	 * @return void
	 */
	public function test_add_rsvp_submenu_page_skips_when_disabled(): void {
		global $submenu;

		if ( ! is_array( $submenu ) ) {
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$submenu_before = $submenu;

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		Setup::get_instance()->add_rsvp_submenu_page();

		// Submenu should be unchanged since the method returns early.
		$this->assertSame(
			$submenu_before,
			$submenu,
			'No submenu page should be added when RSVP is globally disabled.'
		);

		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * The RSVP screen loads the filter script and the components stylesheet.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::enqueue_rsvp_admin_assets
	 *
	 * @return void
	 */
	public function test_enqueue_rsvp_admin_assets(): void {
		Utility::invoke_hidden_method( Setup::get_instance(), 'enqueue_rsvp_admin_assets' );

		$this->assertTrue(
			wp_script_is( 'gatherpress-rsvp-admin', 'enqueued' ),
			'Failed to assert the RSVP screen enqueues its filter script.'
		);

		// Admin screens do not load the components stylesheet by default.
		$this->assertTrue(
			wp_style_is( 'wp-components', 'enqueued' ),
			'Failed to assert the components stylesheet is enqueued.'
		);
	}

	/**
	 * Opening the RSVP screen loads the filter assets.
	 *
	 * Runs the screen's own `load-` callback rather than the enqueue method
	 * directly, so a callback that stops being called is caught too.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::prepare_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_admin_page_loads_the_filter_assets(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );

		Setup::get_instance()->prepare_rsvp_admin_page();

		$this->assertTrue(
			wp_script_is( 'gatherpress-rsvp-admin', 'enqueued' ),
			'Failed to assert opening the screen enqueues its filter script.'
		);

		$this->assertTrue(
			wp_style_is( 'wp-components', 'enqueued' ),
			'Failed to assert opening the screen enqueues the components stylesheet.'
		);
	}

	/**
	 * Requests a row action on the RSVP screen, as its Approve link does.
	 *
	 * @since 0.37.0
	 *
	 * @param int $rsvp_id The RSVP comment ID.
	 *
	 * @return string|null The request URI before, for the test to put back.
	 */
	private function request_approve( int $rsvp_id ): ?string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );

		$nonce = wp_create_nonce( Rsvp::COMMENT_TYPE );

		$this->set_url_params( array( '_wpnonce' => $nonce ) );
		$_REQUEST['action']              = 'approve';
		$_REQUEST['gatherpress_rsvp_id'] = (string) $rsvp_id;
		$_SERVER['REQUEST_URI']          = '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp'
			. '&action=approve&gatherpress_rsvp_id=' . $rsvp_id . '&_wpnonce=' . $nonce;

		return $request_uri;
	}

	/**
	 * Creates a pending RSVP on a new event.
	 *
	 * @since 0.37.0
	 *
	 * @return int The RSVP comment ID.
	 */
	private function create_pending_rsvp(): int {
		return $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ),
				'comment_approved' => '0',
			)
		);
	}

	/**
	 * An action redirects to the list without the action, with its result.
	 *
	 * A reload of the URL it lands on cannot repeat the action.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::prepare_rsvp_admin_page
	 * @covers ::redirect_after_action
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_admin_page_redirects_after_an_action(): void {
		$rsvp_id     = $this->create_pending_rsvp();
		$request_uri = $this->request_approve( $rsvp_id );

		$redirect = array();

		// Stop at the redirect, before the exit that follows it.
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) use ( &$redirect ) {
				$redirect = array( $location, $status );

				throw new \Exception( 'gatherpress_test_redirect' );
			},
			9999,
			2
		);

		try {
			Setup::get_instance()->prepare_rsvp_admin_page();
			$this->fail( 'Failed to assert an action redirects.' );
		} catch ( \Exception $exception ) {
			$this->assertSame( 'gatherpress_test_redirect', $exception->getMessage() );
		} finally {
			unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
			$_SERVER['REQUEST_URI'] = $request_uri;
			set_current_screen( 'front' );
		}

		$this->assertSame(
			array( '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&approved=1', 303 ),
			$redirect,
			'Failed to assert the redirect drops the action and its nonce and carries the result.'
		);
		$this->assertSame( '1', get_comment( $rsvp_id )->comment_approved, 'Failed to assert the action ran once.' );
	}

	/**
	 * A cancelled redirect leaves the screen to load as before.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::prepare_rsvp_admin_page
	 * @covers ::redirect_after_action
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_admin_page_loads_when_the_redirect_is_cancelled(): void {
		$rsvp_id     = $this->create_pending_rsvp();
		$request_uri = $this->request_approve( $rsvp_id );

		add_filter( 'wp_redirect', '__return_false', 9999 );

		Setup::get_instance()->prepare_rsvp_admin_page();

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
		$_SERVER['REQUEST_URI'] = $request_uri;
		set_current_screen( 'front' );

		$this->assertSame( '1', get_comment( $rsvp_id )->comment_approved, 'Failed to assert the action ran.' );
		$this->assertTrue(
			wp_script_is( 'gatherpress-rsvp-admin', 'enqueued' ),
			'Failed to assert the screen goes on loading.'
		);
	}

	/**
	 * Without an action there is no redirect, and the result args are removable.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::prepare_rsvp_admin_page
	 * @covers ::redirect_after_action
	 * @covers ::add_removable_result_args
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_admin_page_does_not_redirect_without_an_action(): void {
		$redirected = false;

		add_filter(
			'wp_redirect',
			static function () use ( &$redirected ) {
				$redirected = true;

				return false;
			},
			9999
		);

		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		Setup::get_instance()->prepare_rsvp_admin_page();
		set_current_screen( 'front' );

		$this->assertFalse( $redirected, 'Failed to assert the screen does not redirect without an action.' );

		foreach ( List_Table::RESULT_ARGS as $result_arg ) {
			$this->assertContains(
				$result_arg,
				wp_removable_query_args(),
				sprintf( 'Failed to assert %s is removed from the address bar.', $result_arg )
			);
		}
	}

	/**
	 * The action result args are added to the query args core removes, once each.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::add_removable_result_args
	 *
	 * @return void
	 */
	public function test_add_removable_result_args(): void {
		$args = Setup::get_instance()->add_removable_result_args( array( 'message', 'approved' ) );

		$this->assertSame(
			array_values( array_unique( array_merge( array( 'message', 'approved' ), List_Table::RESULT_ARGS ) ) ),
			$args,
			'Failed to assert the result args are added after core\'s args.'
		);
		$this->assertSame(
			1,
			array_count_values( $args )['approved'],
			'Failed to assert an arg core already removes is not added twice.'
		);
	}

	/**
	 * The screen shows the result of the last action as a notice.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::render_rsvp_admin_page
	 *
	 * @return void
	 */
	public function test_render_rsvp_admin_page_shows_the_action_notice(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 'approved' => '1' ) );

		ob_start();
		Setup::get_instance()->render_rsvp_admin_page();
		$output = ob_get_clean();

		$this->assertMatchesRegularExpression(
			// WordPress 7.2 prints the notice's class before its id.
			'#<hr class="wp-header-end">\s*<div (?=[^>]*id="moderated")'
				. '(?=[^>]*class="notice notice-success is-dismissible")[^>]*><p>1 RSVP approved\.</p></div>#',
			$output,
			'Failed to assert the notice follows the header.'
		);
	}

	/**
	 * The redirect names the RSVP only when this request confirmed the RSVP.
	 *
	 * @since TBD
	 *
	 * @covers ::get_token_landing_url
	 *
	 * @return void
	 */
	public function test_get_token_landing_url_marks_a_confirmed_rsvp(): void {
		$post_id    = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		$token      = new Token( $comment_id );
		$permalink  = (string) get_permalink( $post_id );
		$landing    = static fn( bool $is_confirmed ): string => Utility::invoke_hidden_method(
			Setup::get_instance(),
			'get_token_landing_url',
			array( $token, get_post( $post_id ), $is_confirmed )
		);

		$this->assertSame(
			add_query_arg( Rsvp_Block::CONFIRMED_QUERY_ARG, $comment_id, $permalink ),
			$landing( true ),
			'Failed to assert the redirect names the confirmed RSVP.'
		);
		$this->assertSame(
			$permalink,
			$landing( false ),
			'Failed to assert a link opened again after confirming goes to the plain event page.'
		);
	}

	/**
	 * For a repeating event, the redirect goes to the page of the RSVP's own occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::get_token_landing_url
	 *
	 * @return void
	 */
	public function test_get_token_landing_url_goes_to_the_occurrence_of_the_rsvp(): void {
		$post_id    = $this->create_repeating_event( '2099-01-05', 'FREQ=WEEKLY;BYDAY=MO' );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );

		$landing = Utility::invoke_hidden_method(
			Setup::get_instance(),
			'get_token_landing_url',
			array( new Token( $comment_id ), get_post( $post_id ), true )
		);

		$this->assertStringContainsString(
			'20990112T190000',
			$landing,
			'Failed to assert the page is the occurrence\'s.'
		);
		$this->assertStringContainsString( Rsvp_Block::CONFIRMED_QUERY_ARG . '=' . $comment_id, $landing );
	}

	/**
	 * Coverage for enforce_capacity_on_approval on approval.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity_on_approval
	 *
	 * @return void
	 */
	public function test_enforce_capacity_on_approval(): void {
		$post_id    = $this->create_event_with_attendee( 1 );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );

		wp_set_comment_status( $comment_id, 'approve' );

		$this->assertTrue(
			is_object_in_term( $comment_id, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert an RSVP approved on a full event moves to the waiting list.'
		);
	}

	/**
	 * Coverage for enforce_capacity_on_approval ignoring other transitions.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity_on_approval
	 *
	 * @return void
	 */
	public function test_enforce_capacity_on_approval_skips(): void {
		$instance   = Setup::get_instance();
		$post_id    = $this->create_event_with_attendee( 1 );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		$comment    = get_comment( $comment_id );

		$instance->enforce_capacity_on_approval( 'unapproved', 'approved', $comment );
		$instance->enforce_capacity_on_approval( 'approved', 'approved', $comment );

		$this->assertTrue(
			is_object_in_term( $comment_id, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert other transitions leave the RSVP alone.'
		);

		$other_id = $this->factory->comment->create( array( 'comment_post_ID' => $post_id ) );

		wp_set_object_terms( $other_id, Status::ATTENDING->value, Status::TAXONOMY );
		$instance->enforce_capacity_on_approval( 'approved', 'unapproved', get_comment( $other_id ) );

		$this->assertTrue(
			is_object_in_term( $other_id, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert a regular comment is left alone.'
		);
	}

	/**
	 * Creates an event with a capacity and one approved attendee.
	 *
	 * @since 0.37.0
	 *
	 * @param int $capacity The event capacity.
	 *
	 * @return int The event post ID.
	 */
	private function create_event_with_attendee( int $capacity ): int {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', $capacity );

		$this->create_rsvp( $post_id, Status::ATTENDING, '1', $this->factory->user->create() );

		return $post_id;
	}

	/**
	 * Creates a published event that repeats at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @param string $starts_on The first day, as Y-m-d.
	 * @param string $rrule     The recurrence rule.
	 *
	 * @return int The event post ID.
	 */
	private function create_repeating_event( string $starts_on, string $rrule ): int {
		Occurrence_Link::get_instance()->maybe_install();

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $starts_on,
					'rrule'     => $rrule,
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
	 * Creates an RSVP comment.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $post_id  The event post ID.
	 * @param Status $status   The RSVP status.
	 * @param string $approved The comment approval value.
	 * @param int    $user_id  The user ID, or 0 for someone without an account.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function create_rsvp( int $post_id, Status $status, string $approved, int $user_id = 0 ): int {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_approved'     => $approved,
				'comment_author_email' => 'guest@example.org',
				'user_id'              => $user_id,
			)
		);

		wp_set_object_terms( $comment_id, $status->value, Status::TAXONOMY );

		return $comment_id;
	}

	/**
	 * A new event gets the site's default opening, and an existing one doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_set_rsvp_meta_default
	 * @covers ::resolve_pending_rsvp_defaults
	 *
	 * @return void
	 */
	public function test_opens_before_default_is_for_new_events(): void {
		$instance = Setup::get_instance();
		$existing = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$instance->resolve_pending_rsvp_defaults();
		delete_post_meta( $existing, 'gatherpress_enable_rsvp' );
		Settings::get_instance()->set( 'rsvp_opens_before', 2 );
		Settings::get_instance()->set( 'rsvp_opens_unit', '168' );

		$new   = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$draft = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'auto-draft',
			)
		);

		$this->assertFalse( metadata_exists( 'post', $new, Rsvp::OPENS_BEFORE_META ), 'It waits for shutdown.' );
		$this->assertSame(
			'2*168',
			get_post_meta( $draft, Rsvp::OPENS_BEFORE_META, true ),
			'The editor\'s new post has it at once.'
		);

		// Saved again in the same request, the post is still new.
		wp_update_post( array( 'ID' => $new ) );
		wp_update_post( array( 'ID' => $existing ) );
		$instance->resolve_pending_rsvp_defaults();

		$this->assertSame( '2*168', get_post_meta( $new, Rsvp::OPENS_BEFORE_META, true ) );
		$this->assertTrue( metadata_exists( 'post', $existing, 'gatherpress_enable_rsvp' ) );
		$this->assertFalse( metadata_exists( 'post', $existing, Rsvp::OPENS_BEFORE_META ) );
	}
}
