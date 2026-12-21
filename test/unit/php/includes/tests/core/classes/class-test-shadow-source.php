<?php
/**
 * Class handles unit tests for GatherPress\Core\Shadow_Source.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Event;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block_Type_Registry;
use WP_Post;
use WP_Term;

/**
 * Class Test_Shadow_Source.
 *
 * Exercises the per-post-type shadow taxonomy primitive against the
 * `gatherpress_venue` post type, which declares `gatherpress-shadow-source`
 * support out of the box.
 *
 * @coversDefaultClass \GatherPress\Core\Shadow_Source
 */
class Test_Shadow_Source extends Base {

	/**
	 * Wires the venue taxonomy back onto the event post types.
	 *
	 * Some tests detach it or register it again from scratch, and later test
	 * classes need venues to stay attached to events.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();
		Shadow_Source::get_instance()->attach_taxonomies_to_object_types();
	}

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Shadow_Source::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'registered_post_type',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_register_post_type_hooks' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'register_taxonomies' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 12,
				'callback' => array( $instance, 'attach_taxonomies_to_object_types' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'post_updated',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_update_term_slug' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'wp_insert_post_data',
				'priority' => 10,
				'callback' => array( $instance, 'keep_unpublished_slug_unique' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_block_type_variations',
				'priority' => 10,
				'callback' => array( $instance, 'remove_post_terms_variations' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Asserts that the class constants are correctly defined.
	 *
	 * @return void
	 */
	public function test_constants(): void {
		$this->assertSame( 'gatherpress-shadow-source', Shadow_Source::SUPPORT );
		$this->assertSame( array( 'draft', 'pending', 'auto-draft' ), Shadow_Source::SLUG_SHARING_STATUSES );
	}

	/**
	 * Coverage for remove_post_terms_variations.
	 *
	 * @covers ::remove_post_terms_variations
	 *
	 * @return void
	 */
	public function test_remove_post_terms_variations(): void {
		$post_terms = WP_Block_Type_Registry::get_instance()->get_registered( 'core/post-terms' );
		$terms      = wp_list_pluck( wp_list_pluck( $post_terms->get_variations(), 'attributes' ), 'term' );

		$this->assertNotContains(
			Venue::TAXONOMY,
			$terms,
			'Failed to assert the venue shadow taxonomy has no Post Terms variation.'
		);
		$this->assertContains(
			'category',
			$terms,
			'Failed to assert other taxonomies keep their Post Terms variation.'
		);

		$variations = array(
			array(
				'name'       => 'venue',
				'attributes' => array( 'term' => Venue::TAXONOMY ),
			),
			array( 'name' => 'plain' ),
		);
		$other      = WP_Block_Type_Registry::get_instance()->get_registered( 'core/paragraph' );

		$this->assertSame(
			$variations,
			Shadow_Source::get_instance()->remove_post_terms_variations( $variations, $other ),
			'Failed to assert other blocks keep every variation.'
		);
		$this->assertSame(
			array( array( 'name' => 'plain' ) ),
			Shadow_Source::get_instance()->remove_post_terms_variations( $variations, $post_terms ),
			'Failed to assert the shadow taxonomy variation is dropped and one without a term kept.'
		);
	}

	/**
	 * Coverage for maybe_register_post_type_hooks — wires per-post-type
	 * save and delete actions when the given post type declares
	 * `gatherpress-shadow-source` support.
	 *
	 * @covers ::maybe_register_post_type_hooks
	 *
	 * @return void
	 */
	public function test_maybe_register_post_type_hooks(): void {
		$instance = Shadow_Source::get_instance();

		foreach ( get_post_types_by_support( 'gatherpress-shadow-source' ) as $post_type ) {
			$instance->maybe_register_post_type_hooks( $post_type );
			$this->assertSame(
				10,
				has_action(
					sprintf( 'save_post_%s', $post_type ),
					array( $instance, 'add_term' )
				),
				sprintf( 'Failed to assert that save_post_%s has the add_term action.', $post_type )
			);
			$this->assertSame(
				10,
				has_action(
					sprintf( 'delete_post_%s', $post_type ),
					array( $instance, 'delete_term' )
				),
				sprintf( 'Failed to assert that delete_post_%s has the delete_term action.', $post_type )
			);
			$this->assertSame(
				10,
				has_filter(
					sprintf( 'rest_%s_query', $post_type ),
					array( $instance, 'rest_query' )
				),
				sprintf( 'Failed to assert that rest_%s_query has the rest_query filter.', $post_type )
			);
			$this->assertSame(
				10,
				has_filter(
					sprintf( 'rest_%s_collection_params', $post_type ),
					array( $instance, 'rest_collection_params' )
				),
				sprintf(
					'Failed to assert that rest_%s_collection_params has the rest_collection_params filter.',
					$post_type
				)
			);
		}
	}

	/**
	 * Bails when the post type does not declare `gatherpress-shadow-source`.
	 *
	 * @covers ::maybe_register_post_type_hooks
	 *
	 * @return void
	 */
	public function test_maybe_register_post_type_hooks_skips_unsupported_post_type(): void {
		$instance = Shadow_Source::get_instance();

		$instance->maybe_register_post_type_hooks( 'post' );

		$this->assertFalse(
			has_action( 'save_post_post', array( $instance, 'add_term' ) ),
			'Failed to assert no save hook is registered for a post type without gatherpress-shadow-source support.'
		);
		$this->assertFalse(
			has_action( 'delete_post_post', array( $instance, 'delete_term' ) ),
			'Failed to assert no delete hook is registered for a post type without gatherpress-shadow-source support.'
		);
		$this->assertFalse(
			has_filter( 'rest_post_query', array( $instance, 'rest_query' ) ),
			'Failed to assert no REST query filter is registered for an unsupported post type.'
		);
		$this->assertFalse(
			has_filter( 'rest_post_collection_params', array( $instance, 'rest_collection_params' ) ),
			'Failed to assert no REST collection params filter is registered for an unsupported post type.'
		);
	}

	/**
	 * Passes the shadow-source activity and context params through rest_query.
	 *
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_passes_activity_params(): void {
		$instance = Shadow_Source::get_instance();

		$request = $this->createMock( \WP_REST_Request::class );

		$request->method( 'get_param' )
			->willReturnMap(
				array(
					array( 'gatherpress_has_events_filter', 1 ),
					array( 'gatherpress_upcoming_events_only', 0 ),
					array( 'gatherpress_shadow_source_post_id', 42 ),
					array( 'gatherpress_shadow_source_post_type', 'production' ),
				)
			);

		$result = $instance->rest_query( array( 'post_type' => 'gatherpress_venue' ), $request );

		$this->assertSame( 1, $result['gatherpress_has_events_filter'], 'Should pass the events filter through.' );
		$this->assertSame( 0, $result['gatherpress_upcoming_events_only'], 'Should pass upcoming-only through.' );
		$this->assertSame( 42, $result['gatherpress_shadow_source_post_id'], 'Should int-cast the context post id.' );
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should string-cast the context post type.'
		);
	}

	/**
	 * Runs the Query Loop vars filter, so the editor preview matches the front end.
	 *
	 * @since 0.37.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_applies_query_loop_vars_filter(): void {
		$instance = Shadow_Source::get_instance();
		$request  = $this->createMock( \WP_REST_Request::class );

		$request->method( 'get_param' )->willReturn( null );
		$request->method( 'get_params' )->willReturn( array( 'per_page' => 3 ) );

		$callback = static function ( array $query_args, array $block_query, bool $inherited ): array {
			$query_args['post__in']  = array( 7 );
			$query_args['per_page']  = $block_query['per_page'];
			$query_args['inherited'] = $inherited;

			return $query_args;
		};

		add_filter( 'gatherpress_query_loop_vars', $callback, 10, 3 );

		$result = $instance->rest_query( array( 'post_type' => 'gatherpress_venue' ), $request );

		remove_filter( 'gatherpress_query_loop_vars', $callback );

		$this->assertSame(
			array(
				'post_type' => 'gatherpress_venue',
				'post__in'  => array( 7 ),
				'per_page'  => 3,
				'inherited' => false,
			),
			$result,
			'Should merge the filtered query vars into the REST query args.'
		);
	}

	/**
	 * Leaves args untouched when the activity and context params are absent.
	 *
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_without_params_leaves_args_unchanged(): void {
		$instance = Shadow_Source::get_instance();

		$request = $this->createMock( \WP_REST_Request::class );

		$request->method( 'get_param' )->willReturn( null );

		$args = array( 'post_type' => 'gatherpress_venue' );

		$this->assertSame( $args, $instance->rest_query( $args, $request ) );
	}

	/**
	 * Adds the activity and context params to the REST collection schema.
	 *
	 * @covers ::rest_collection_params
	 *
	 * @return void
	 */
	public function test_rest_collection_params_adds_activity_params(): void {
		$instance = Shadow_Source::get_instance();

		$result = $instance->rest_collection_params( array( 'orderby' => array( 'enum' => array( 'date' ) ) ) );

		$this->assertSame( 'integer', $result['gatherpress_has_events_filter']['type'] );
		$this->assertSame( array( 0, 1 ), $result['gatherpress_has_events_filter']['enum'] );

		$this->assertSame( 'integer', $result['gatherpress_upcoming_events_only']['type'] );
		$this->assertSame( array( 0, 1 ), $result['gatherpress_upcoming_events_only']['enum'] );
		$this->assertSame( 1, $result['gatherpress_upcoming_events_only']['default'], 'Should default to on.' );

		$this->assertSame( 'integer', $result['gatherpress_shadow_source_post_id']['type'] );
		$this->assertSame( '__return_true', $result['gatherpress_shadow_source_post_id']['validate_callback'] );
		$this->assertSame( 'absint', $result['gatherpress_shadow_source_post_id']['sanitize_callback'] );

		$this->assertSame( 'string', $result['gatherpress_shadow_source_post_type']['type'] );

		// Pre-existing params should survive untouched.
		$this->assertSame( array( 'enum' => array( 'date' ) ), $result['orderby'] );
	}

	/**
	 * Coverage for register_taxonomies method — registers a hidden taxonomy
	 * per shadow-source post type.
	 *
	 * @covers ::register_taxonomies
	 * @covers ::get_taxonomy_args
	 *
	 * @return void
	 */
	public function test_register_taxonomies(): void {
		$instance = Shadow_Source::get_instance();

		unregister_taxonomy( Venue::TAXONOMY );

		$this->assertFalse( taxonomy_exists( Venue::TAXONOMY ), 'Failed to assert that taxonomy does not exist.' );

		$instance->register_taxonomies();

		$this->assertTrue( taxonomy_exists( Venue::TAXONOMY ), 'Failed to assert that taxonomy exists.' );

		// Verify taxonomy properties needed for Query Loop block integration.
		$taxonomy = get_taxonomy( Venue::TAXONOMY );

		$this->assertTrue(
			$taxonomy->publicly_queryable,
			'Taxonomy should be publicly queryable for Query Loop block taxonomy filters.'
		);
		$this->assertFalse(
			$taxonomy->rewrite,
			'Taxonomy rewrite should be disabled to prevent public archive URLs.'
		);
		$this->assertTrue(
			$taxonomy->show_in_rest,
			'Taxonomy should be available in REST API.'
		);
		$this->assertFalse(
			$taxonomy->show_ui,
			'Taxonomy should remain hidden from admin UI as a shadow taxonomy.'
		);
		$this->assertSame(
			get_post_type_object( Venue::POST_TYPE )->labels->not_found,
			$taxonomy->labels->no_terms,
			'Taxonomy should inherit its no-terms label from the post type.'
		);
	}

	/**
	 * Coverage for the gatherpress_shadow_taxonomy_args filter.
	 *
	 * @covers ::register_taxonomies
	 * @covers ::get_taxonomy_args
	 *
	 * @return void
	 */
	public function test_register_taxonomies_applies_filter(): void {
		$instance = Shadow_Source::get_instance();

		unregister_taxonomy( Venue::TAXONOMY );

		$filter = static function ( array $args ): array {
			$args['labels']['name'] = 'Filtered Label';
			return $args;
		};

		add_filter( 'gatherpress_shadow_taxonomy_args', $filter );

		$instance->register_taxonomies();

		remove_filter( 'gatherpress_shadow_taxonomy_args', $filter );

		$taxonomy = get_taxonomy( Venue::TAXONOMY );

		$this->assertSame(
			'Filtered Label',
			$taxonomy->labels->name,
			'Filter should be able to override the taxonomy labels.'
		);
	}

	/**
	 * Coverage for attach_taxonomies_to_object_types — walks shadow-source
	 * CPTs and registers each shadow taxonomy on the event CPTs returned by
	 * the `gatherpress_shadow_taxonomy_object_types` filter.
	 *
	 * @covers ::attach_taxonomies_to_object_types
	 *
	 * @return void
	 */
	public function test_attach_taxonomies_to_object_types_uses_filter(): void {
		$instance = Shadow_Source::get_instance();

		// Detach gatherpress_event from the venue taxonomy so we can assert
		// the filter callback re-attaches it.
		unregister_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );
		$this->assertFalse(
			is_object_in_taxonomy( 'gatherpress_event', Venue::TAXONOMY ),
			'Precondition: venue taxonomy should be detached from gatherpress_event before running.'
		);

		$filter = static function ( array $object_types, string $source_post_type ): array {
			if ( Venue::POST_TYPE === $source_post_type ) {
				$object_types[] = 'gatherpress_event';
			}
			return $object_types;
		};
		add_filter( 'gatherpress_shadow_taxonomy_object_types', $filter, 10, 2 );

		$instance->attach_taxonomies_to_object_types();

		remove_filter( 'gatherpress_shadow_taxonomy_object_types', $filter, 10 );

		$this->assertTrue(
			is_object_in_taxonomy( 'gatherpress_event', Venue::TAXONOMY ),
			'Filter callback should have wired the venue taxonomy onto gatherpress_event.'
		);
	}

	/**
	 * Coverage for attach_taxonomies_to_object_types — empty filter
	 * default attaches the taxonomy to nothing.
	 *
	 * @covers ::attach_taxonomies_to_object_types
	 *
	 * @return void
	 */
	public function test_attach_taxonomies_to_object_types_default_is_empty(): void {
		$instance = Shadow_Source::get_instance();

		// Stub the filter to short-circuit to an empty list regardless of
		// other registered callbacks (the venue subsystem registers one in
		// its own setup_hooks). High-priority callback wins on the chain.
		$short_circuit = static function (): array {
			return array();
		};
		add_filter( 'gatherpress_shadow_taxonomy_object_types', $short_circuit, PHP_INT_MAX );

		unregister_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );

		try {
			$instance->attach_taxonomies_to_object_types();

			$this->assertFalse(
				is_object_in_taxonomy( 'gatherpress_event', Venue::TAXONOMY ),
				'When the filter resolves to an empty list, no event CPTs should be wired.'
			);
		} finally {
			remove_filter( 'gatherpress_shadow_taxonomy_object_types', $short_circuit, PHP_INT_MAX );

			// Restore the venue taxonomy onto gatherpress_event so the activity
			// filter tests below still resolve source posts.
			register_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );
		}
	}

	/**
	 * Coverage for add_term — inserts a term on initial publish, idempotent
	 * on $update=true, no-op on unsupported post types.
	 *
	 * @covers ::add_term
	 *
	 * @return void
	 */
	public function test_add_term(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$term     = term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );

		$this->assertIsArray(
			$term,
			'Failed to assert that term exists.'
		);

		// Delete term to ensure add_term re-creates it.
		wp_delete_term( $term['term_id'], Venue::TAXONOMY );

		$this->assertNull(
			term_exists( $term['term_id'], Venue::TAXONOMY ),
			'Failed to assert that term does not exist after being deleted.'
		);

		$instance->add_term( $venue->ID, $venue, true );

		$term = term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );

		$this->assertNull(
			$term,
			'Failed to assert that term does not exist when $update is true.'
		);

		$instance->add_term( $venue->ID, $venue, false );

		$term = term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );

		$this->assertIsArray(
			$term,
			'Failed to assert that term exists after add_term on first publish.'
		);
	}

	/**
	 * Coverage for add_term when post type does not support gatherpress-shadow-source.
	 *
	 * @covers ::add_term
	 *
	 * @return void
	 */
	public function test_add_term_unsupported_post_type(): void {
		$instance = Shadow_Source::get_instance();
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();

		// Calling add_term on a standard 'post' should return early and create no term.
		$instance->add_term( $post->ID, $post, false );

		$this->assertNull(
			term_exists( $instance->term_slug_from_post_name( $post->post_name ), Venue::TAXONOMY ),
			'Failed to assert that no shadow term was created without shadow-source support.'
		);
	}

	/**
	 * Coverage for maybe_update_term_slug — renames the term when post_name
	 * or post_title change, recreates the term if missing, ignores the call
	 * for unsupported post types and non-publish/trash transitions.
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_maybe_update_term_slug(): void {
		$instance    = Shadow_Source::get_instance();
		$post_before = $this->mock->post()->get();
		$post_after  = clone $post_before;

		$post_after->post_name .= '-after';

		// Unsupported post type: nothing should happen.
		$instance->maybe_update_term_slug( $post_before->ID, $post_after, $post_before );
		$this->assertNull(
			term_exists( $instance->term_slug_from_post_name( $post_before->post_name ), Venue::TAXONOMY ),
			'Failed to assert that term does not exist for an unsupported post type.'
		);
		$this->assertNull(
			term_exists( $instance->term_slug_from_post_name( $post_after->post_name ), Venue::TAXONOMY ),
			'Failed to assert that term does not exist for an unsupported post type.'
		);

		$venue_before = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$venue_after  = clone $venue_before;

		$venue_after->post_name .= '-first';

		$instance->maybe_update_term_slug( $venue_before->ID, $venue_after, $venue_before );

		$term = term_exists( $instance->term_slug_from_post_name( $venue_after->post_name ), Venue::TAXONOMY );

		$this->assertIsArray(
			$term,
			'Failed to assert that term exists after rename.'
		);

		$term_object = get_term( $term['term_id'] );

		$this->assertSame(
			$term_object->slug,
			$instance->term_slug_from_post_name( $venue_after->post_name ),
			'Failed to assert that slugs match after rename.'
		);

		$venue_before = clone $venue_after;
		$venue_after  = clone $venue_before;

		// Delete term to ensure maybe_update_term_slug re-creates it.
		wp_delete_term( $term['term_id'], Venue::TAXONOMY );

		$this->assertNull(
			term_exists( $term['term_id'], Venue::TAXONOMY ),
			'Failed to assert that term does not exist after being deleted.'
		);

		$venue_after->post_name .= '-second';

		$instance->maybe_update_term_slug( $venue_before->ID, $venue_after, $venue_before );

		$term = term_exists( $instance->term_slug_from_post_name( $venue_after->post_name ), Venue::TAXONOMY );

		$this->assertIsArray(
			$term,
			'Failed to assert that term was recreated when missing.'
		);

		$term_object = get_term( $term['term_id'] );

		$this->assertSame(
			$term_object->slug,
			$instance->term_slug_from_post_name( $venue_after->post_name ),
			'Failed to assert that recreated term has the new slug.'
		);

		$venue_before = clone $venue_after;

		$venue_after->post_name .= '-third';

		// A draft keeps the term it already has in step, so an unpublished venue stays matched to it.
		$venue_after->post_status = 'draft';
		$instance->maybe_update_term_slug( $venue_before->ID, $venue_after, $venue_before );

		$term_object = get_term( $term['term_id'] );

		$this->assertSame(
			$term_object->slug,
			$instance->term_slug_from_post_name( $venue_after->post_name ),
			'Failed to assert that a draft keeps its existing term in step.'
		);

		$venue_before = clone $venue_after;

		$venue_after->post_name .= '-fourth';

		// Setting to trash should update the term.
		$venue_after->post_status = 'trash';
		$instance->maybe_update_term_slug( $venue_before->ID, $venue_after, $venue_before );

		$term_object = get_term( $term['term_id'] );

		$this->assertSame(
			$term_object->slug,
			$instance->term_slug_from_post_name( $venue_after->post_name ),
			'Failed to assert that trash transitions update the term.'
		);

		$venue_before = clone $venue_after;

		$venue_after->post_name .= '-fifth';

		// Setting to publish should update the term.
		$venue_after->post_status = 'publish';
		$instance->maybe_update_term_slug( $venue_before->ID, $venue_after, $venue_before );

		$term_object = get_term( $term['term_id'] );

		$this->assertSame(
			$term_object->slug,
			$instance->term_slug_from_post_name( $venue_after->post_name ),
			'Failed to assert that publish transitions update the term.'
		);
	}

	/**
	 * A draft venue that was never published gets no term when it is trashed
	 * (core gives it the slug `__trashed`) or restored.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_trashing_a_never_published_venue_gives_it_no_term(): void {
		$venue_id = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Unnamed Draft Hall',
			)
		);
		$named    = static fn(): array => get_terms(
			array(
				'taxonomy'   => Venue::TAXONOMY,
				'hide_empty' => false,
				'name'       => 'Unnamed Draft Hall',
				'fields'     => 'ids',
			)
		);

		$this->assertSame( '', get_post( $venue_id )->post_name, 'A draft that was never published has no slug.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		wp_trash_post( $venue_id );

		$this->assertSame( '__trashed', get_post( $venue_id )->post_name, 'Core gives the trashed draft a slug.' );
		$this->assertSame( array(), $named(), 'Trashing it creates no term.' );

		wp_untrash_post( $venue_id );

		$this->assertSame( array(), $named(), 'Restoring it creates no term either.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A draft that shares a published venue's slug leaves that venue's term
	 * alone, and the term keeps resolving to the published venue.
	 *
	 * A draft skips core's unique-slug check, so it can be given a slug that a
	 * published venue has.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_a_draft_sharing_a_published_slug_leaves_its_term_alone(): void {
		$instance = Shadow_Source::get_instance();
		$create   = fn(): int => $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Hall',
				'post_name'   => 'hall',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$draft = $create();

		wp_trash_post( $draft );

		$published = $create();

		wp_untrash_post( $draft );

		// A draft saved before slugs were kept unique could take a slug in use.
		$this->give_slug( $draft, 'hall' );

		$this->assertSame( 'hall', get_post( $draft )->post_name, 'The draft shares the slug.' );
		$this->assertSame( 'hall', get_post( $published )->post_name, 'The published venue keeps its slug.' );
		$this->assertSame(
			$published,
			$instance->get_post_from_term_slug( '_hall', Venue::POST_TYPE )->ID,
			'The term resolves to the published venue, not the older draft.'
		);

		$public_term = get_term_by( 'slug', '_hall', Venue::TAXONOMY )->term_id;

		wp_update_post(
			array(
				'ID'         => $draft,
				'post_title' => 'Secret Hall',
			)
		);

		$this->assertSame( 'Hall', get_term( $public_term )->name, 'A draft retitle leaves its name.' );

		wp_update_post(
			array(
				'ID'        => $draft,
				'post_name' => 'hall-old',
			)
		);

		$this->assertSame( '_hall', get_term( $public_term )->slug, 'A draft rename leaves its slug.' );
		$this->assertSame( 'Hall', get_term( $public_term )->name, 'And its name.' );
		$this->assertSame(
			array(),
			get_terms(
				array(
					'taxonomy'   => Venue::TAXONOMY,
					'hide_empty' => false,
					'name'       => 'Secret Hall',
					'fields'     => 'ids',
				)
			),
			'No term carries the draft\'s new title.'
		);

		wp_update_post(
			array(
				'ID'         => $published,
				'post_title' => 'Grand Hall',
			)
		);

		$this->assertSame( 'Grand Hall', get_term( $public_term )->name, 'The owner still updates it.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Resolves a shared slug to the venue that isn't a draft, whatever order the database returns.
	 *
	 * WordPress before 7.2 has no ORDER BY in get_page_by_path(), so it
	 * takes the first row, usually the older draft. The query is rewritten
	 * to return the draft first, as those versions do.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_post_from_term_slug
	 *
	 * @return void
	 */
	public function test_get_post_from_term_slug_prefers_the_venue_that_is_not_a_draft(): void {
		$instance = Shadow_Source::get_instance();
		$create   = fn(): int => $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Hall',
				'post_name'   => 'hall',
			)
		);

		$draft = $create();

		wp_trash_post( $draft );

		$published = $create();

		wp_untrash_post( $draft );

		// A draft saved before slugs were kept unique could take a slug in use.
		$this->give_slug( $draft, 'hall' );

		// Return the rows in ID order, as WordPress before 7.2 usually does.
		$draft_first = static fn( string $query ): string => str_contains( $query, 'SELECT ID, post_name, post_parent' )
			? (string) preg_replace( '/ORDER BY.*$/s', 'ORDER BY ID ASC', $query )
			: $query;

		add_filter( 'query', $draft_first );
		wp_cache_flush();

		$this->assertSame(
			$draft,
			get_page_by_path( 'hall', OBJECT, Venue::POST_TYPE )->ID,
			'The rewritten query returns the draft first.'
		);
		$this->assertSame(
			$published,
			$instance->get_post_from_term_slug( '_hall', Venue::POST_TYPE )->ID,
			'The term resolves to the published venue.'
		);

		remove_filter( 'query', $draft_first );

		wp_delete_post( $published, true );

		$this->assertSame(
			$draft,
			$instance->get_post_from_term_slug( '_hall', Venue::POST_TYPE )->ID,
			'With no other venue, the draft is the one the slug names.'
		);
	}

	/**
	 * A draft that shares a published venue's slug gets a term of its own when
	 * it is published, since core gives it a slug of its own then.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_publishing_a_draft_that_shares_a_slug_gives_it_a_term(): void {
		$venue = array(
			'post_type'  => Venue::POST_TYPE,
			'post_title' => 'Hall',
			'post_name'  => 'hall',
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$published = $this->factory->post->create( array_merge( $venue, array( 'post_status' => 'publish' ) ) );
		$term_id   = get_term_by( 'slug', '_hall', Venue::TAXONOMY )->term_id;
		$draft     = $this->factory->post->create(
			array_merge(
				$venue,
				array(
					'post_status' => 'draft',
					'post_title'  => 'Other Hall',
				)
			)
		);

		// A draft saved before slugs were kept unique could take a slug in use.
		$this->give_slug( $draft, 'hall' );

		$this->assertSame( 'hall', get_post( $draft )->post_name, 'The draft shares the slug.' );

		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
			)
		);

		$this->assertSame( 'hall-2', get_post( $draft )->post_name, 'Core gives it a slug of its own.' );

		$own_term = get_term_by( 'slug', '_hall-2', Venue::TAXONOMY );

		$this->assertInstanceOf( WP_Term::class, $own_term, 'It gets a term.' );
		$this->assertSame( 'Other Hall', $own_term->name, 'With its title.' );
		$this->assertSame( '_hall', get_term( $term_id )->slug, 'The other venue keeps its term.' );
		$this->assertSame( 'Hall', get_term( $term_id )->name, 'And its name.' );
		$this->assertSame( 'hall', get_post( $published )->post_name, 'And its slug.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A venue restored after another took its slug gets a slug of its own, and
	 * its term follows, so the term still resolves to it.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::keep_unpublished_slug_unique
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_a_restored_venue_gets_its_own_slug(): void {
		$instance = Shadow_Source::get_instance();
		$create   = fn( string $post_type ): int => $this->factory->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'post_title'  => 'Hall',
				'post_name'   => 'hall',
			)
		);
		$restored = $create( Venue::POST_TYPE );
		$term_id  = get_term_by( 'slug', '_hall', Venue::TAXONOMY )->term_id;

		wp_trash_post( $restored );
		wp_untrash_post( $restored );

		$this->assertSame( 'hall', get_post( $restored )->post_name, 'A slug nobody took comes back.' );

		wp_trash_post( $restored );

		$replacement = $create( Venue::POST_TYPE );

		wp_untrash_post( $restored );

		$this->assertSame( 'draft', get_post_status( $restored ), 'Core restores it as a draft.' );
		$this->assertSame( 'hall-2', get_post( $restored )->post_name, 'The restored venue gets its own slug.' );
		$this->assertSame( 'hall', get_post( $replacement )->post_name, 'The new venue keeps its slug.' );
		$this->assertSame( '_hall-2', get_term( $term_id )->slug, 'The restored venue keeps its term, in step.' );
		$this->assertSame(
			$restored,
			$instance->get_post_from_term_slug( '_hall-2', Venue::POST_TYPE )->ID,
			'The term resolves to the restored venue.'
		);

		$page = $create( 'page' );

		wp_trash_post( $page );
		$create( 'page' );
		wp_untrash_post( $page );

		$this->assertSame( 'hall', get_post( $page )->post_name, 'Other post types are left to core.' );
	}

	/**
	 * A published venue keeps its term in step when a draft shares its slug.
	 *
	 * Once the published venue is renamed, its old slug resolves to the draft,
	 * but the term is still the published venue's.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_a_published_venue_keeps_its_term_when_a_draft_shares_its_slug(): void {
		$instance  = Shadow_Source::get_instance();
		$published = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Hall',
				'post_name'   => 'hall',
			)
		);
		$term_id   = (int) term_exists( '_hall', Venue::TAXONOMY )['term_id'];
		$draft     = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Other Hall',
			)
		);

		// A draft saved before slugs were kept unique could take a slug in use.
		$this->give_slug( $draft, 'hall' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 'hall', get_post( $draft )->post_name, 'The draft shares the slug.' );

		wp_update_post(
			array(
				'ID'         => $published,
				'post_title' => 'Grand Hall',
			)
		);

		// Core's unique-slug check now sees the draft, so the save also moves the published venue to `hall-2`.
		$this->assertSame( 'Grand Hall', get_term( $term_id )->name, 'A retitle reaches the published venue\'s term.' );
		$this->assertSame(
			$published,
			$instance->get_post_from_term_slug( get_term( $term_id )->slug, Venue::POST_TYPE )->ID,
			'The term follows the published venue\'s slug.'
		);

		wp_update_post(
			array(
				'ID'        => $published,
				'post_name' => 'hall2',
			)
		);

		$this->assertSame( '_hall2', get_term( $term_id )->slug, 'A rename reaches the published venue\'s term.' );
		$this->assertSame(
			$published,
			$instance->get_post_from_term_slug( '_hall2', Venue::POST_TYPE )->ID,
			'The term still resolves to the published venue.'
		);
		$this->assertNull( term_exists( '_hall', Venue::TAXONOMY ), 'The draft gains no term.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Only the one leading underscore of a term slug is stripped, since a post
	 * name can start with one too.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_post_from_term_slug
	 *
	 * @return void
	 */
	public function test_get_post_from_term_slug_strips_one_underscore(): void {
		$venue_id = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_name'   => '_lead-hall',
			)
		);

		$this->assertSame( '_lead-hall', get_post( $venue_id )->post_name, 'Core keeps the leading underscore.' );
		$this->assertSame(
			$venue_id,
			Shadow_Source::get_instance()->get_post_from_term_slug( '__lead-hall', Venue::POST_TYPE )->ID,
			'The term slug resolves to the post whose name starts with an underscore.'
		);
	}

	/**
	 * An unpublished venue's term follows its slug, through a slug change on a
	 * draft and through trash and restore; a venue that was never published
	 * gets no term; an auto-draft or a post without a slug is left alone.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_maybe_update_term_slug_follows_an_unpublished_venue(): void {
		$instance  = Shadow_Source::get_instance();
		$venue_id  = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Restored Barn',
				'post_name'   => 'restored-barn',
			)
		);
		$term_id   = (int) term_exists( '_restored-barn', Venue::TAXONOMY )['term_id'];
		$term_slug = static fn(): string => get_term( $term_id )->slug;

		// Core empties the slug of a post moved to pending by someone who can't publish it.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		wp_update_post(
			array(
				'ID'          => $venue_id,
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'        => $venue_id,
				'post_name' => 'renamed-barn',
			)
		);

		$this->assertSame( '_renamed-barn', $term_slug(), 'A draft\'s new slug reaches its term.' );

		wp_trash_post( $venue_id );

		$this->assertSame( '_renamed-barn__trashed', $term_slug(), 'Trashing renames the term, as before.' );

		wp_untrash_post( $venue_id );

		$this->assertSame( 'draft', get_post_status( $venue_id ), 'Core restores the venue as a draft.' );
		$this->assertSame( '_renamed-barn', $term_slug(), 'Restoring gives the term its slug back.' );

		$never_published = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Planned Barn',
				'post_name'   => 'planned-barn',
			)
		);

		wp_update_post(
			array(
				'ID'        => $never_published,
				'post_name' => 'still-planned-barn',
			)
		);

		$this->assertNull( term_exists( '_still-planned-barn', Venue::TAXONOMY ), 'A never-published venue has none.' );

		$venue      = get_post( $venue_id );
		$auto_draft = clone $venue;
		$no_slug    = clone $venue;

		$auto_draft->post_status = 'auto-draft';
		$auto_draft->post_name   = 'auto-barn';
		$no_slug->post_name      = '';

		$instance->maybe_update_term_slug( $venue_id, $auto_draft, $venue );
		$instance->maybe_update_term_slug( $venue_id, $no_slug, $venue );

		$this->assertSame( '_renamed-barn', $term_slug(), 'An auto-draft or an empty slug leaves the term alone.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Coverage for add_term's early return when the term already exists.
	 *
	 * @covers ::add_term
	 *
	 * @return void
	 */
	public function test_add_term_skips_when_term_already_exists(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();

		// First save (via factory) creates the term.
		$term = term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );

		$this->assertIsArray( $term, 'Expected term to be created on first save.' );

		$term_id = $term['term_id'];

		// Second call with $update=false should detect the existing term and bail.
		$instance->add_term( $venue->ID, $venue, false );

		$term_after = term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );

		$this->assertSame(
			$term_id,
			$term_after['term_id'],
			'Expected the existing term to be untouched rather than replaced.'
		);
	}

	/**
	 * Coverage for maybe_update_term_slug's no-change early return.
	 *
	 * @covers ::maybe_update_term_slug
	 *
	 * @return void
	 */
	public function test_maybe_update_term_slug_no_changes(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();

		// Call with identical before/after — neither slug nor title changed.
		$instance->maybe_update_term_slug( $venue->ID, $venue, $venue );

		$term = term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );

		$this->assertIsArray(
			$term,
			'Expected the original term to still exist — no-change path should leave terms untouched.'
		);
	}

	/**
	 * Coverage for delete_term — removes the term when its source post is deleted,
	 * no-op for unsupported post types or posts with empty post_name.
	 *
	 * @covers ::delete_term
	 *
	 * @return void
	 */
	public function test_delete_term(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();

		$this->assertIsArray(
			term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY ),
			'Failed to assert that term exists before deletion.'
		);

		$instance->delete_term( $venue->ID );

		$this->assertNull(
			term_exists( $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY ),
			'Failed to assert that term was deleted.'
		);

		// Unsupported post type: should bail, not throw.
		$post = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$instance->delete_term( $post->ID );

		$this->assertNull(
			term_exists( $instance->term_slug_from_post_name( $post->post_name ), Venue::TAXONOMY ),
			'Failed to assert that delete_term is a no-op for unsupported post types.'
		);
	}

	/**
	 * Deleting a draft or pending venue that shares a published venue's slug keeps that venue's term.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::delete_term
	 * @covers ::shares_slug
	 *
	 * @dataProvider data_unpublished_statuses
	 *
	 * @param string $status The status of the post that shares the slug.
	 *
	 * @return void
	 */
	public function test_delete_term_keeps_the_term_of_another_post_with_the_slug( string $status ): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$slug     = $instance->term_slug_from_post_name( $venue->post_name );
		$event_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_object_terms( $event_id, $slug, Venue::TAXONOMY );

		// Core saves a pending post without a slug unless its author can publish.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$twin = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => $status,
			)
		);

		$this->give_slug( $twin, $venue->post_name );

		$this->assertSame( $venue->post_name, get_post( $twin )->post_name, 'The other post shares the slug.' );

		wp_delete_post( $twin, true );

		$this->assertIsArray( term_exists( $slug, Venue::TAXONOMY ), 'The published venue keeps its term.' );
		$this->assertTrue( has_term( $slug, Venue::TAXONOMY, $event_id ), 'The event keeps its venue.' );
	}

	/**
	 * The statuses a post can share another's slug in.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{string}> Each status.
	 */
	public function data_unpublished_statuses(): array {
		return array(
			'draft'      => array( 'draft' ),
			'pending'    => array( 'pending' ),
			'auto-draft' => array( 'auto-draft' ),
		);
	}

	/**
	 * Deleting a venue that owns its term removes the term, whatever its status or whoever shares its slug.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::delete_term
	 * @covers ::shares_slug
	 *
	 * @return void
	 */
	public function test_delete_term_removes_the_term_of_its_owner(): void {
		$instance = Shadow_Source::get_instance();

		// Published first and a draft now, with a slug no other post has.
		$unpublished = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$slug        = $instance->term_slug_from_post_name( $unpublished->post_name );

		wp_update_post(
			array(
				'ID'          => $unpublished->ID,
				'post_status' => 'draft',
			)
		);
		wp_delete_post( $unpublished->ID, true );

		$this->assertNull( term_exists( $slug, Venue::TAXONOMY ), 'A draft that owns its term takes it along.' );

		// Published, with a draft sharing its slug.
		$published = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$slug      = $instance->term_slug_from_post_name( $published->post_name );

		$this->give_slug(
			$this->factory()->post->create(
				array(
					'post_type'   => Venue::POST_TYPE,
					'post_status' => 'draft',
				)
			),
			$published->post_name
		);
		wp_delete_post( $published->ID, true );

		$this->assertNull( term_exists( $slug, Venue::TAXONOMY ), 'A published venue takes its term along.' );
	}

	/**
	 * Tells whether another post of the same post type has a post's slug.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::shares_slug
	 *
	 * @return void
	 */
	public function test_shares_slug(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$shares   = static fn(): bool => Utility::invoke_hidden_method( $instance, 'shares_slug', array( $venue ) );

		$this->assertFalse( $shares(), 'The post itself does not count.' );

		$this->factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
				'post_name'   => $venue->post_name,
			)
		);

		$this->assertFalse( $shares(), 'A post of another post type does not count.' );

		$twin = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'trash',
			)
		);

		$this->give_slug( $twin, $venue->post_name );

		$this->assertTrue( $shares(), 'Another post of the post type with the slug counts, even in the trash.' );
	}

	/**
	 * Deleting a draft named like a trashed venue keeps the trashed venue's term.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::delete_term
	 * @covers ::shares_slug
	 *
	 * @return void
	 */
	public function test_delete_term_keeps_the_term_of_a_trashed_venue(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$event_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_object_terms( $event_id, $instance->term_slug_from_post_name( $venue->post_name ), Venue::TAXONOMY );
		wp_trash_post( $venue->ID );

		$trashed_name = get_post( $venue->ID )->post_name;
		$slug         = $instance->term_slug_from_post_name( $trashed_name );
		$twin         = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		$this->give_slug( $twin, $trashed_name );
		wp_delete_post( $twin, true );

		$this->assertIsArray( term_exists( $slug, Venue::TAXONOMY ), 'The trashed venue keeps its term.' );
		$this->assertTrue( has_term( $slug, Venue::TAXONOMY, $event_id ), 'The event keeps its venue.' );
	}

	/**
	 * An unpublished venue can't take a slug another venue has.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::keep_unpublished_slug_unique
	 *
	 * @dataProvider data_unpublished_statuses
	 *
	 * @param string $status The status of the new post.
	 *
	 * @return void
	 */
	public function test_keep_unpublished_slug_unique( string $status ): void {
		$venue = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();

		// Core saves a pending post without a slug unless its author can publish.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$twin = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => $status,
				'post_name'   => $venue->post_name,
			)
		);

		$this->assertNotSame( $venue->post_name, get_post( $twin )->post_name, 'A new post gets its own slug.' );

		$draft = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => $status,
			)
		);

		wp_update_post(
			array(
				'ID'        => $draft,
				'post_name' => $venue->post_name,
			)
		);

		$this->assertNotSame( $venue->post_name, get_post( $draft )->post_name, 'A changed slug is made unique.' );
	}

	/**
	 * Slugs the uniqueness filter leaves alone.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::keep_unpublished_slug_unique
	 *
	 * @return void
	 */
	public function test_keep_unpublished_slug_unique_leaves_other_slugs_alone(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$data     = array(
			'post_type'   => Venue::POST_TYPE,
			'post_status' => 'draft',
			'post_name'   => $venue->post_name,
			'post_parent' => 0,
		);

		$this->assertSame(
			array( 'post_type' => 'post' ) + $data,
			$instance->keep_unpublished_slug_unique( array( 'post_type' => 'post' ) + $data, array() ),
			'A post type without the support is left alone.'
		);
		$this->assertSame(
			array( 'post_status' => 'publish' ) + $data,
			$instance->keep_unpublished_slug_unique( array( 'post_status' => 'publish' ) + $data, array() ),
			'A published post is left to core.'
		);
		$this->assertSame(
			array( 'post_name' => '' ) + $data,
			$instance->keep_unpublished_slug_unique( array( 'post_name' => '' ) + $data, array() ),
			'A post without a slug is left alone.'
		);
		$this->assertSame(
			$data,
			$instance->keep_unpublished_slug_unique( $data, array( 'ID' => $venue->ID ) ),
			'A post keeps the slug it already has.'
		);
	}

	/**
	 * A venue moved back to draft keeps its slug, and so its term, even when an older draft shares the slug.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::keep_unpublished_slug_unique
	 *
	 * @return void
	 */
	public function test_unpublished_venue_keeps_its_slug_and_term(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$slug     = $instance->term_slug_from_post_name( $venue->post_name );

		$this->give_slug(
			$this->factory()->post->create(
				array(
					'post_type'   => Venue::POST_TYPE,
					'post_status' => 'draft',
				)
			),
			$venue->post_name
		);

		wp_update_post(
			array(
				'ID'          => $venue->ID,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( $venue->post_name, get_post( $venue->ID )->post_name, 'The venue keeps its slug.' );
		$this->assertIsArray( term_exists( $slug, Venue::TAXONOMY ), 'The term still matches the venue.' );
	}

	/**
	 * A draft given a venue's slug, trashed and then deleted, leaves the venue's term alone.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::keep_unpublished_slug_unique
	 *
	 * @return void
	 */
	public function test_trashing_and_deleting_a_draft_keeps_the_venue_term(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$slug     = $instance->term_slug_from_post_name( $venue->post_name );
		$event_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_object_terms( $event_id, $slug, Venue::TAXONOMY );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'contributor' ) ) );

		$draft = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
				'post_name'   => $venue->post_name,
			)
		);

		wp_trash_post( $draft );
		wp_delete_post( $draft, true );

		$this->assertIsArray( term_exists( $slug, Venue::TAXONOMY ), 'The venue keeps its term.' );
		$this->assertTrue( has_term( $slug, Venue::TAXONOMY, $event_id ), 'The event keeps its venue.' );
	}

	/**
	 * A post restored from the trash gets a new slug when another post took its old one.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::keep_unpublished_slug_unique
	 *
	 * @return void
	 */
	public function test_restored_post_gets_a_unique_slug(): void {
		$venue = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$name  = $venue->post_name;

		wp_trash_post( $venue->ID );

		$other = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => $name,
			)
		)->get();

		$this->assertSame( $name, $other->post_name, 'The new venue takes the freed slug.' );

		wp_untrash_post( $venue->ID );

		$this->assertNotSame( $name, get_post( $venue->ID )->post_name, 'The restored venue gets its own slug.' );
	}

	/**
	 * Gives a post a slug in the database, as a post saved before slugs were kept unique could have.
	 *
	 * @since 0.37.3
	 *
	 * @param int    $post_id   The post ID.
	 * @param string $post_name The slug.
	 *
	 * @return void
	 */
	private function give_slug( int $post_id, string $post_name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypasses the slug filter on purpose.
		$wpdb->update( $wpdb->posts, array( 'post_name' => $post_name ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/**
	 * Coverage for delete_term's empty-post_name early return.
	 *
	 * Auto-drafts and similar transient states can leave `post_name` blank.
	 * The delete hook still fires for those, so the method must bail before
	 * dereferencing an empty slug to avoid attempting to resolve a `_` term.
	 *
	 * @covers ::delete_term
	 *
	 * @return void
	 */
	public function test_delete_term_skips_when_post_has_empty_post_name(): void {
		$instance = Shadow_Source::get_instance();

		// Auto-draft + empty title leaves post_name blank — wp_insert_post
		// only generates a slug when there's a title to derive one from.
		$post_id = wp_insert_post(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'auto-draft',
				'post_title'  => '',
			)
		);

		$post = get_post( $post_id );

		$this->assertNotEmpty( $post_id, 'Failed to create the auto-draft test post.' );
		$this->assertEmpty( $post->post_name, 'Expected the auto-draft to have a blank post_name.' );

		// Seed a sentinel term so we can prove the early return didn't touch it.
		if ( ! term_exists( 'online-event', Venue::TAXONOMY ) ) {
			wp_insert_term( 'Online event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}

		$instance->delete_term( $post_id );

		$this->assertNotNull(
			term_exists( 'online-event', Venue::TAXONOMY ),
			'Failed to assert that delete_term bails on empty post_name without touching unrelated terms.'
		);
	}

	/**
	 * Coverage for get_taxonomy — pure formatter prepends an underscore.
	 *
	 * @covers ::get_taxonomy
	 *
	 * @return void
	 */
	public function test_get_taxonomy(): void {
		$this->assertSame(
			'_my-post-type',
			Shadow_Source::get_instance()->get_taxonomy( 'my-post-type' ),
			'Failed to assert that get_taxonomy prepends an underscore to the post type slug.'
		);
	}

	/**
	 * Coverage for term_slug_from_post_name — pure formatter prepends an underscore.
	 *
	 * @covers ::term_slug_from_post_name
	 *
	 * @return void
	 */
	public function test_term_slug_from_post_name(): void {
		$this->assertSame(
			'_unit-test',
			Shadow_Source::get_instance()->term_slug_from_post_name( 'unit-test' ),
			'Failed to assert that term_slug_from_post_name prepends an underscore.'
		);
	}

	/**
	 * Coverage for is_shadow_term_slug — sentinel slugs (no underscore prefix)
	 * are filtered out so resolution logic doesn't treat them as real source posts.
	 *
	 * @covers ::is_shadow_term_slug
	 *
	 * @return void
	 */
	public function test_is_shadow_term_slug(): void {
		$instance = Shadow_Source::get_instance();

		$this->assertTrue(
			$instance->is_shadow_term_slug( '_my-venue' ),
			'Failed to assert that an underscore-prefixed slug is a shadow term slug.'
		);
		$this->assertFalse(
			$instance->is_shadow_term_slug( 'online-event' ),
			'Failed to assert that a non-underscore slug is treated as a sentinel.'
		);
	}

	/**
	 * Coverage for get_post_from_term_slug — strips the underscore and
	 * resolves the post via get_page_by_path against the given post type.
	 *
	 * @covers ::get_post_from_term_slug
	 *
	 * @return void
	 */
	public function test_get_post_from_term_slug(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'unit-test',
			)
		)->get();

		$result = $instance->get_post_from_term_slug( '_unit-test', Venue::POST_TYPE );

		$this->assertEquals(
			$venue->ID,
			$result->ID,
			'Failed to assert that get_post_from_term_slug returns the matching post.'
		);

		$this->assertNull(
			$instance->get_post_from_term_slug( '_does-not-exist', Venue::POST_TYPE ),
			'Failed to assert that get_post_from_term_slug returns null for missing slugs.'
		);
	}

	/**
	 * Coverage for get_source_post_from_event_post_id — walks the event's
	 * shadow taxonomy terms for the given source post type and resolves the
	 * first underscore-prefixed slug to its source post.
	 *
	 * @covers ::get_source_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_source_post_from_event_post_id_resolves_linked_source(): void {
		$instance = Shadow_Source::get_instance();
		$venue    = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'unit-test-source-resolve',
			)
		)->get();
		$event    = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();

		wp_set_post_terms( $event->ID, '_unit-test-source-resolve', Venue::TAXONOMY );

		$resolved = $instance->get_source_post_from_event_post_id( $event->ID, Venue::POST_TYPE );

		$this->assertInstanceOf( \WP_Post::class, $resolved, 'Expected a WP_Post for the linked source.' );
		$this->assertSame( $venue->ID, $resolved->ID, 'Expected the venue post ID to match the linked source.' );
	}

	/**
	 * Coverage for get_source_post_from_event_post_id — sentinel terms
	 * (slugs without a leading underscore, e.g. `online-event`) are skipped.
	 *
	 * @covers ::get_source_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_source_post_from_event_post_id_skips_sentinel_terms(): void {
		$instance = Shadow_Source::get_instance();
		$event    = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();

		// Insert a sentinel term (no underscore prefix) and attach it to the event.
		$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => 'online-event-sentinel' ) );
		wp_set_post_terms( $event->ID, array( (int) $term['term_id'] ), Venue::TAXONOMY );

		$this->assertNull(
			$instance->get_source_post_from_event_post_id( $event->ID, Venue::POST_TYPE ),
			'Sentinel terms should be skipped during source resolution.'
		);
	}

	/**
	 * Coverage for get_source_post_from_event_post_id — returns null when
	 * the event has no terms in the source's shadow taxonomy.
	 *
	 * @covers ::get_source_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_source_post_from_event_post_id_returns_null_without_terms(): void {
		$instance = Shadow_Source::get_instance();
		$event    = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();

		$this->assertNull(
			$instance->get_source_post_from_event_post_id( $event->ID, Venue::POST_TYPE ),
			'Should return null when no terms link the event to any source post.'
		);
	}

	/**
	 * Resolves the queried object on the frontend singular path.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_returns_queried_object_on_singular(): void {
		$instance = Shadow_Source::get_instance();

		$venue_post_id = $this->factory->post->create(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'singular-resolve-venue',
			)
		);

		// Navigate to the venue page so is_singular() and get_queried_object() work correctly.
		$this->go_to( get_permalink( $venue_post_id ) );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturn( null );

		$resolved = $instance->resolve_post_from_query_context( $query );

		$this->assertInstanceOf( WP_Post::class, $resolved, 'Singular venue page should resolve to a WP_Post.' );
		$this->assertSame( $venue_post_id, $resolved->ID, 'Resolved post should be the queried venue.' );

		wp_delete_post( $venue_post_id, true );
	}

	/**
	 * Returns null when there is no singular context and no REST fallback params.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_returns_null_without_context(): void {
		$instance = Shadow_Source::get_instance();
		$this->go_to( '/' );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturn( null );

		$this->assertNull(
			$instance->resolve_post_from_query_context( $query ),
			'No singular and no REST context should resolve to null.'
		);
	}

	/**
	 * Resolves the source post via the REST context fallback when is_singular() is false.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_resolves_via_rest_context(): void {
		$instance = Shadow_Source::get_instance();
		$this->go_to( '/' );

		$venue_post_id = $this->factory->post->create(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'rest-context-venue',
			)
		);

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) use ( $venue_post_id ) {
					if ( 'gatherpress_shadow_source_post_id' === $key ) {
						return $venue_post_id;
					}
					if ( 'gatherpress_shadow_source_post_type' === $key ) {
						return Venue::POST_TYPE;
					}
					return null;
				}
			);

		$resolved = $instance->resolve_post_from_query_context( $query );

		$this->assertInstanceOf( WP_Post::class, $resolved, 'REST context should resolve to the venue post.' );
		$this->assertSame( $venue_post_id, $resolved->ID, 'Resolved post ID should match the venue post.' );

		wp_delete_post( $venue_post_id, true );
	}

	/**
	 * Returns null when the REST context post type does not support shadow-source.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_rejects_non_shadow_post_type(): void {
		$instance = Shadow_Source::get_instance();
		$this->go_to( '/' );

		$page_id = $this->factory->post->create( array( 'post_type' => 'page' ) );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) use ( $page_id ) {
					if ( 'gatherpress_shadow_source_post_id' === $key ) {
						return $page_id;
					}
					if ( 'gatherpress_shadow_source_post_type' === $key ) {
						return 'page';
					}
					return null;
				}
			);

		$this->assertNull(
			$instance->resolve_post_from_query_context( $query ),
			'A non-shadow-source post type must not resolve.'
		);

		wp_delete_post( $page_id, true );
	}

	/**
	 * Returns null when the REST context post id exists but its post type
	 * does not match the post type the context declared.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_rejects_post_type_mismatch(): void {
		$instance = Shadow_Source::get_instance();
		$this->go_to( '/' );

		// A real post that exists but isn't a venue, even though the context says venue.
		$post_id = $this->factory->post->create( array( 'post_type' => 'post' ) );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) use ( $post_id ) {
					if ( 'gatherpress_shadow_source_post_id' === $key ) {
						return $post_id;
					}
					if ( 'gatherpress_shadow_source_post_type' === $key ) {
						return Venue::POST_TYPE;
					}
					return null;
				}
			);

		$this->assertNull(
			$instance->resolve_post_from_query_context( $query ),
			'Mismatch between context post type and the post itself must not resolve.'
		);

		wp_delete_post( $post_id, true );
	}

	/**
	 * Returns null when the REST context post id resolves to a non-existent post.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_returns_null_for_missing_post(): void {
		$instance = Shadow_Source::get_instance();
		$this->go_to( '/' );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) {
					if ( 'gatherpress_shadow_source_post_id' === $key ) {
						return 999999;
					}
					if ( 'gatherpress_shadow_source_post_type' === $key ) {
						return Venue::POST_TYPE;
					}
					return null;
				}
			);

		$this->assertNull(
			$instance->resolve_post_from_query_context( $query ),
			'Missing post id should resolve to null.'
		);
	}

	/**
	 * Returns null when the singular queried object is not a shadow-source post type
	 * AND no REST fallback context is supplied — covers the fall-through branch.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_singular_non_shadow_falls_through(): void {
		$instance = Shadow_Source::get_instance();

		$page_id = $this->factory->post->create( array( 'post_type' => 'page' ) );
		$this->go_to( get_permalink( $page_id ) );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturn( null );

		$this->assertNull(
			$instance->resolve_post_from_query_context( $query ),
			'Singular non-shadow-source post should fall through and resolve to null.'
		);

		wp_delete_post( $page_id, true );
	}

	/**
	 * Resolves the related source post from a singular event when the block
	 * supplies a source post type but the context id is the baked template
	 * identifier. This is the #1753 frontend template-context path: a
	 * contextual Event Query in a Single Event template must filter by the
	 * season/venue of the event being viewed.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_resolves_source_from_singular_event(): void {
		$instance = Shadow_Source::get_instance();

		$venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'template-context-venue',
			)
		)->get();
		$event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();

		wp_set_post_terms( $event->ID, '_template-context-venue', Venue::TAXONOMY );

		// Navigate to the single event so is_singular() is true and the queried
		// object is the event (not a shadow source).
		$this->go_to( get_permalink( $event->ID ) );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		// The block bakes the template identifier into the context id, so only
		// the source post type is usable; resolution must come from the event.
		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) {
					if ( 'gatherpress_shadow_source_post_type' === $key ) {
						return Venue::POST_TYPE;
					}
					if ( 'gatherpress_shadow_source_post_id' === $key ) {
						return 'twentytwentyfive//single-gatherpress_event';
					}
					return null;
				}
			);

		$resolved = $instance->resolve_post_from_query_context( $query );

		$this->assertInstanceOf( WP_Post::class, $resolved, 'Singular event should resolve to a related source post.' );
		$this->assertSame( $venue->ID, $resolved->ID, 'Resolved post should be the venue linked to the event.' );
	}

	/**
	 * Returns null on a singular event that has no relationship to the
	 * requested source type — the event-relationship branch finds no term and
	 * the unusable baked context id cannot rescue it.
	 *
	 * @covers ::resolve_post_from_query_context
	 *
	 * @return void
	 */
	public function test_resolve_post_from_query_context_singular_event_without_relationship(): void {
		$instance = Shadow_Source::get_instance();

		$event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();

		$this->go_to( get_permalink( $event->ID ) );

		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'get' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) {
					if ( 'gatherpress_shadow_source_post_type' === $key ) {
						return Venue::POST_TYPE;
					}
					if ( 'gatherpress_shadow_source_post_id' === $key ) {
						return 'twentytwentyfive//single-gatherpress_event';
					}
					return null;
				}
			);

		$this->assertNull(
			$instance->resolve_post_from_query_context( $query ),
			'A singular event with no related source post should resolve to null.'
		);
	}

	/**
	 * Builds the correct tax_query clause shape from a venue post.
	 *
	 * @covers ::build_tax_query_clause
	 *
	 * @return void
	 */
	public function test_build_tax_query_clause(): void {
		$instance = Shadow_Source::get_instance();

		$venue_post_id = $this->factory->post->create(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'clause-venue',
			)
		);
		$venue_post    = get_post( $venue_post_id );

		$clause = $instance->build_tax_query_clause( $venue_post );

		$this->assertSame( Venue::TAXONOMY, $clause['taxonomy'], 'Clause taxonomy should be the shadow taxonomy.' );
		$this->assertSame( 'slug', $clause['field'], 'Clause field should be slug.' );
		$this->assertSame(
			array( '_clause-venue' ),
			$clause['terms'],
			'Clause terms should be the prefixed post_name.'
		);

		wp_delete_post( $venue_post_id, true );
	}

	/**
	 * Resolves shadow-source posts that have at least one upcoming event
	 * attached, dropping those whose events are all past.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_splits_upcoming_and_past(): void {
		$instance = Shadow_Source::get_instance();

		$active_venue  = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'activity-active-venue',
			)
		)->get();
		$archive_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'activity-archive-venue',
			)
		)->get();

		$this->create_activity_event( 'activity-active-venue', 'upcoming' );
		$this->create_activity_event( 'activity-archive-venue', 'past' );

		$upcoming_ids = $instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, true );

		$this->assertContains(
			$active_venue->ID,
			$upcoming_ids,
			'A venue with an upcoming event should resolve.'
		);
		$this->assertNotContains(
			$archive_venue->ID,
			$upcoming_ids,
			'A venue with only past events should not resolve for upcoming.'
		);

		$past_ids = $instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, false );

		$this->assertContains(
			$archive_venue->ID,
			$past_ids,
			'A venue with a past event should resolve for the past state.'
		);
		$this->assertNotContains(
			$active_venue->ID,
			$past_ids,
			'A venue with an upcoming event should not resolve for the past state.'
		);
	}

	/**
	 * A source post tagged by two events with the same activity resolves once —
	 * the returned ID list is deduplicated.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_deduplicates_multiple_events(): void {
		$instance = Shadow_Source::get_instance();

		$venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'activity-multi-venue',
			)
		)->get();

		$this->create_activity_event( 'activity-multi-venue', 'upcoming' );
		$this->create_activity_event( 'activity-multi-venue', 'upcoming' );

		$ids = $instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, true );

		$this->assertCount( 1, $ids, 'A venue with multiple matching events should resolve exactly once.' );
		$this->assertSame( array( $venue->ID ), $ids, 'Expected the deduplicated source ID.' );
	}

	/**
	 * Sentinel terms (slugs without a leading underscore, e.g. `online-event`)
	 * are skipped when resolving source posts from event activity.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_skips_sentinel_term(): void {
		$instance = Shadow_Source::get_instance();

		// An event tagged only with the sentinel (which is not a real source).
		$event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $event->ID, 'online-event', Venue::TAXONOMY );
		$this->set_event_datetime( $event->ID, 'upcoming' );

		$ids = $instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, true );

		$this->assertSame( array(), $ids, 'A sentinel-only event should not resolve to a source post.' );
	}

	/**
	 * A taxonomy that does not tag an event post type makes the activity filter
	 * inapplicable; the method bails with null so callers skip the filter.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_bails_when_taxonomy_not_on_events(): void {
		$instance = Shadow_Source::get_instance();

		// 'category' is a built-in taxonomy that is not attached to events and
		// is not a valid shadow taxonomy for the venue type.
		$ids = $instance->get_source_post_ids_by_event_activity( 'category', true );

		$this->assertNull( $ids, 'An uninvolved taxonomy should bail to null.' );
	}

	/**
	 * A real shadow taxonomy that is not wired onto the event post type bails:
	 * the venue taxonomy resolves, but its object_type does not include events.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_bails_when_taxonomy_has_no_events(): void {
		$instance = Shadow_Source::get_instance();

		// A real shadow taxonomy still exists, but without the event wiring it
		// cannot drive the activity filter, so the method bails to null.
		unregister_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );
		$this->assertFalse(
			is_object_in_taxonomy( 'gatherpress_event', Venue::TAXONOMY ),
			'Precondition: the venue taxonomy should not tag events for this test.'
		);

		$ids = $instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, true );

		$this->assertNull( $ids, 'A shadow taxonomy not wired to events should bail to null.' );

		// Restore the wiring so the setUp baseline does not leak into later tests.
		register_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );
	}

	/**
	 * A source post whose shadow term exists but whose events carry no terms
	 * of that taxonomy resolves to nothing.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_returns_empty_for_untagged_events(): void {
		$instance = Shadow_Source::get_instance();

		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'activity-untagged-venue',
			)
		)->get();

		// An upcoming event at no venue.
		$event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		$this->set_event_datetime( $event->ID, 'upcoming' );

		$this->assertSame(
			array(),
			$instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, true ),
			'Source posts should not resolve when no event references them.'
		);
	}

	/**
	 * Hits the zero-events early-bail in get_source_post_ids_by_event_activity
	 * (line 664 `return array()`). Unlike the untagged test, the query matches
	 * **no** events at all, so the empty check fires before any term walk.
	 *
	 * @covers ::get_source_post_ids_by_event_activity
	 *
	 * @return void
	 */
	public function test_get_source_post_ids_by_event_activity_returns_empty_when_no_events(): void {
		$instance = Shadow_Source::get_instance();

		$this->assertSame(
			array(),
			$instance->get_source_post_ids_by_event_activity( Venue::POST_TYPE, true ),
			'No matching events should resolve to an empty array.'
		);
	}

	/**
	 * Creates an event at the given venue slug with upcoming or past datetime.
	 *
	 * @param string $post_name Venue post_name to tag the event with.
	 * @param string $state     'upcoming' or 'past'.
	 *
	 * @return int Event post ID.
	 */
	protected function create_activity_event( string $post_name, string $state ): int {
		$event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $event->ID, '_' . $post_name, Venue::TAXONOMY );
		$this->set_event_datetime( $event->ID, $state );

		return $event->ID;
	}

	/**
	 * Writes an upcoming or past datetime pair onto an event post.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $state    'upcoming' or 'past'.
	 *
	 * @return void
	 */
	protected function set_event_datetime( int $event_id, string $state ): void {
		$event  = new Event( $event_id );
		$start  = new \DateTime( 'upcoming' === $state ? 'tomorrow' : 'yesterday' );
		$format = 'Y-m-d H:i:s';

		$event->save_datetimes(
			array(
				'datetime_start' => $start->format( $format ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( $format ),
				'timezone'       => 'America/New_York',
			)
		);
	}

	/**
	 * A protected or private source's term is named without the "Protected: "
	 * or "Private: " prefix get_the_title() adds outside the admin.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::add_term
	 * @covers ::maybe_update_term_slug
	 * @covers ::get_term_name
	 *
	 * @return void
	 */
	public function test_term_name_leaves_out_the_title_prefix(): void {
		$instance = Shadow_Source::get_instance();
		$venue_id = $this->factory->post->create(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => 'Hidden Hall',
				'post_name'     => 'hidden-hall',
				'post_password' => 'secret',
			)
		);
		$name     = static function () use ( $instance ): string {
			$term = get_term_by( 'slug', $instance->term_slug_from_post_name( 'hidden-hall' ), Venue::TAXONOMY );

			return $term ? $term->name : '';
		};

		$this->assertSame( 'Hidden Hall', $name(), 'The new term has no prefix.' );

		wp_update_post(
			array(
				'ID'         => $venue_id,
				'post_title' => 'Hidden Hall East',
			)
		);

		$this->assertSame( 'Hidden Hall East', $name(), 'The renamed term has no prefix.' );
	}
}
