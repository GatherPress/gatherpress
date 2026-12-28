<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Post_Type_Single_Feed.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Post_Type_Single_Feed;
use GatherPress\Core\Calendar\External\Template;
use GatherPress\Tests\Base;

/**
 * Class Test_Post_Type_Single_Feed.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Post_Type_Single_Feed
 * @group              endpoints
 */
class Test_Post_Type_Single_Feed extends Base {

	/**
	 * Coverage for __construct method.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct(): void {
		$query_var = 'gatherpress_ext_calendar';
		$post_type = 'gatherpress_venue';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		// Default post type defaults to gatherpress_venue when not supplied.
		$instance = new Post_Type_Single_Feed( $types, $query_var );

		$this->assertSame(
			$query_var,
			$instance->query_var,
			'Failed to assert that query_var is persisted.'
		);
		$this->assertSame(
			get_post_type_object( $post_type ),
			$instance->type_object,
			'Failed to assert that type_object defaults to gatherpress_venue.'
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
			'Failed to assert that reg_ex matches the singular post-type feed pattern.'
		);
		$this->assertSame(
			'post_type',
			$instance->object_type,
			'Failed to assert that object_type defaults to post_type.'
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
		$post_type = 'gatherpress_venue';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Post_Type_Single_Feed( $types, $query_var, $post_type );

		// Positive branch: singular venue in feed mode. Set is_feed directly
		// since the test env doesn't register the custom `ical` feed.
		$venue_id = $this->mock->post(
			array( 'post_type' => $post_type )
		)->get()->ID;
		$this->go_to( get_permalink( $venue_id ) );
		$GLOBALS['wp_query']->is_feed = true;

		$this->assertTrue(
			$instance->is_valid(),
			'Failed to assert that is_valid returns true for a singular venue feed request.'
		);

		// Negative branch: home page.
		$this->go_to( home_url( '/' ) );

		$this->assertFalse(
			$instance->is_valid(),
			'Failed to assert that is_valid returns false outside a singular venue feed.'
		);
	}

	/**
	 * A password-protected venue's feed only opens once the viewer has entered its password.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::__construct
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid_for_a_password_protected_venue(): void {
		$instance = new Post_Type_Single_Feed(
			array(
				new Template(
					'ical',
					static function () {
						return array( 'file_name' => 'foo.php' );
					}
				),
			),
			'gatherpress_ext_calendar'
		);
		$venue_id = $this->mock->post(
			array(
				'post_type'     => 'gatherpress_venue',
				'post_password' => 'secret',
			)
		)->get()->ID;

		$this->go_to( get_permalink( $venue_id ) );
		$GLOBALS['wp_query']->is_feed = true;

		$this->assertFalse(
			$instance->is_valid(),
			'A viewer without the password should not get the venue feed.'
		);

		add_filter( 'post_password_required', '__return_false' );

		$entered = $instance->is_valid();

		remove_filter( 'post_password_required', '__return_false' );

		$this->assertTrue( $entered, 'A viewer who entered the password should get the venue feed.' );

		$this->go_to( home_url( '/?feed=ical&p=' . $venue_id ) );

		$this->assertTrue( is_singular( 'gatherpress_venue' ), 'The plain feed URL finds the venue.' );
		$this->assertFalse( $instance->is_valid(), 'Nor through the plain feed URL.' );
	}

	/**
	 * The feed of a child post of a hierarchical type finds that post.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_feed_of_a_child_post(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;
		$types = array( new Template( 'ical', static fn(): array => array() ) );

		$this->set_permalink_structure( '/%postname%/' );

		try {
			foreach ( array( true, false ) as $query_var ) {
				$label = wp_json_encode( $query_var );

				$wp_rewrite->extra_rules_top = $rules;

				register_post_type(
					'gp_hall',
					array(
						'public'       => true,
						'query_var'    => $query_var,
						'hierarchical' => true,
						'rewrite'      => array( 'slug' => 'hall' ),
					)
				);

				try {
					$parent   = $this->factory->post->create(
						array(
							'post_type' => 'gp_hall',
							'post_name' => 'house',
						)
					);
					$child    = $this->factory->post->create(
						array(
							'post_type'   => 'gp_hall',
							'post_name'   => 'room',
							'post_parent' => $parent,
						)
					);
					$instance = ( new Post_Type_Single_Feed( $types, 'gatherpress_calendar', 'gp_hall' ) )->init();

					$wp_rewrite->flush_rules( false );

					foreach ( array(
						'house'      => $parent,
						'house/room' => $child,
					) as $path => $post_id ) {
						$this->go_to( home_url( "/hall/{$path}/feed/ical/" ) );

						$this->assertSame( $post_id, get_queried_object_id(), $label . $path );
						$this->assertTrue( $instance->is_valid(), $label . $path );
					}

					wp_delete_post( $child, true );
					wp_delete_post( $parent, true );
				} finally {
					unregister_post_type( 'gp_hall' );
				}
			}
		} finally {
			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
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
		$post_type = 'gatherpress_venue';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Post_Type_Single_Feed( $types, $query_var, $post_type );

		$this->assertSame(
			array(
				'post_type' => 'gatherpress_venue',
				'name'      => '$matches[1]',
				'feed'      => '$matches[2]',
				$query_var  => '$matches[2]',
			),
			$instance->get_rewrite_atts(),
			'Failed to assert that rewrite attributes match the singular post-type feed shape.'
		);
	}
}
