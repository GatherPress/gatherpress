<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Taxonomy_Feed.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Taxonomy_Feed;
use GatherPress\Core\Calendar\External\Template;
use GatherPress\Core\Event\Event;
use GatherPress\Tests\Base;

/**
 * Class Test_Taxonomy_Feed.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Taxonomy_Feed
 * @group              endpoints
 */
class Test_Taxonomy_Feed extends Base {

	/**
	 * Coverage for __construct method.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct(): void {
		$query_var = 'gatherpress_ext_calendar';
		$taxonomy  = 'gatherpress_topic';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		// Default taxonomy defaults to gatherpress_topic when not supplied.
		$instance = new Taxonomy_Feed( $types, $query_var );

		$this->assertSame(
			$query_var,
			$instance->query_var,
			'Failed to assert that query_var is persisted.'
		);
		$this->assertSame(
			get_taxonomy( $taxonomy ),
			$instance->type_object,
			'Failed to assert that type_object defaults to gatherpress_topic.'
		);
		$this->assertSame(
			array( $instance, 'is_valid' ),
			$instance->validation_callback,
			'Failed to assert that validation_callback points to is_valid.'
		);
		$this->assertSame(
			$types,
			$instance->types,
			'Failed to assert that endpoint types are persisted.'
		);
		$this->assertSame(
			'%s/([^/]+)/feed/(%s)/?$',
			$instance->reg_ex,
			'Failed to assert that reg_ex matches the taxonomy feed pattern.'
		);
		$this->assertSame(
			'taxonomy',
			$instance->object_type,
			'Failed to assert that object_type is set to taxonomy.'
		);
	}

	/**
	 * Coverage for is_valid method.
	 *
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid(): void {
		$query_var = 'gatherpress_ext_calendar';
		$taxonomy  = 'gatherpress_topic';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Taxonomy_Feed( $types, $query_var, $taxonomy );

		// Positive branch: taxonomy term archive in feed mode. `is_tax()`
		// inspects the queried object, so we have to materialize a real term
		// and set the matching query vars + flags rather than just flipping
		// `is_tax = true` (which doesn't carry the taxonomy name).
		$term_id  = $this->factory->term->create( array( 'taxonomy' => $taxonomy ) );
		$term     = get_term( $term_id, $taxonomy );
		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->is_tax            = true;
		$wp_query->is_feed           = true;
		$wp_query->queried_object    = $term;
		$wp_query->queried_object_id = $term->term_id;
		$wp_query->set( 'taxonomy', $taxonomy );
		$wp_query->set( $taxonomy, $term->slug );

		$this->assertTrue(
			$instance->is_valid(),
			'Failed to assert that is_valid returns true for a taxonomy feed request.'
		);

		// Negative branch: home page.
		$this->go_to( home_url( '/' ) );

		$this->assertFalse(
			$instance->is_valid(),
			'Failed to assert that is_valid returns false outside a taxonomy feed request.'
		);

		// Negative branch: the sitewide feed, which has no queried term.
		$GLOBALS['wp_query']->is_feed = true;

		$this->assertFalse(
			$instance->is_valid(),
			'Failed to assert that is_valid returns false for the sitewide feed.'
		);
	}

	/**
	 * A nested term's feed is found by the term's own slug, with its parents' slugs before it.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_nested_term(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		$this->set_permalink_structure( '/%postname%/' );
		register_taxonomy(
			'gp_nested',
			Event::POST_TYPE,
			array(
				'hierarchical' => true,
				'rewrite'      => array(
					'slug'         => 'nested',
					'hierarchical' => true,
				),
			)
		);

		try {
			$types    = array( new Template( 'ical', static fn(): array => array() ) );
			$instance = ( new Taxonomy_Feed( $types, 'gatherpress_ext_calendar', 'gp_nested' ) )->init();
			$parent   = $this->factory->term->create( array( 'taxonomy' => 'gp_nested' ) );
			$child    = $this->factory->term->create(
				array(
					'taxonomy' => 'gp_nested',
					'parent'   => $parent,
				)
			);

			$wp_rewrite->flush_rules( false );

			foreach ( array( $parent, $child ) as $term_id ) {
				$this->go_to( get_term_feed_link( $term_id, 'gp_nested', 'ical' ) );

				$this->assertSame( $term_id, get_queried_object_id() );
				$this->assertTrue( $instance->is_valid_query() );
			}
		} finally {
			unregister_taxonomy( 'gp_nested' );

			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * A taxonomy that isn't registered gets no endpoint and no fatal error.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_unregistered_taxonomy(): void {
		$types = array( new Template( 'ical', static fn(): array => array() ) );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The warning is expected.
		$instance = @new Taxonomy_Feed( $types, 'gatherpress_ext_calendar', 'gp_missing' );

		$this->assertFalse( $instance->type_object );
		$this->assertSame( $instance, $instance->init() );
		$this->assertFalse( has_action( 'template_redirect', array( $instance, 'template_redirect' ) ) );
	}

	/**
	 * WordPress's own categories and tags are valid too, each only for its own endpoint.
	 *
	 * @since TBD
	 *
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid_for_categories_and_tags(): void {
		$types    = array( new Template( 'ical', static fn(): array => array() ) );
		$category = new Taxonomy_Feed( $types, 'gatherpress_ext_calendar', 'category' );
		$tag      = new Taxonomy_Feed( $types, 'gatherpress_ext_calendar', 'post_tag' );

		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			$term = $this->factory->term->create_and_get( array( 'taxonomy' => $taxonomy ) );

			$this->go_to(
				add_query_arg(
					array(
						'taxonomy' => $taxonomy,
						'term'     => $term->slug,
					),
					home_url( '/' )
				)
			);

			$this->assertFalse( $category->is_valid() || $tag->is_valid(), 'An archive page is not a feed.' );

			$GLOBALS['wp_query']->is_feed = true;

			$this->assertSame( 'category' === $taxonomy, $category->is_valid(), $taxonomy );
			$this->assertSame( 'post_tag' === $taxonomy, $tag->is_valid(), $taxonomy );
		}
	}

	/**
	 * Coverage for get_rewrite_atts method.
	 *
	 * @covers ::get_rewrite_atts
	 *
	 * @return void
	 */
	public function test_get_rewrite_atts(): void {
		$query_var = 'gatherpress_ext_calendar';
		$taxonomy  = 'gatherpress_topic';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Taxonomy_Feed( $types, $query_var, $taxonomy );

		$this->assertSame(
			array(
				'taxonomy' => 'gatherpress_topic',
				'term'     => '$matches[1]',
				'feed'     => '$matches[2]',
				$query_var => '$matches[2]',
			),
			$instance->get_rewrite_atts(),
			'Failed to assert that rewrite attributes match the taxonomy feed shape.'
		);
	}
}
