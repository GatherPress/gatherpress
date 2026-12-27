<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Sitewide_Feed.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Calendar\External\Sitewide_Feed;
use GatherPress\Core\Calendar\External\Template;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Sitewide_Feed.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Sitewide_Feed
 * @group              endpoints
 */
class Test_Sitewide_Feed extends Base {

	/**
	 * Coverage for __construct method.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct(): void {
		$query_var = 'gatherpress_ext_calendar';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Sitewide_Feed( $types, $query_var );

		$this->assertSame(
			$query_var,
			$instance->query_var,
			'Failed to assert that query_var is persisted.'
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
			'feed/(%s)/?$',
			$instance->reg_ex,
			'Failed to assert that reg_ex matches the sitewide feed pattern.'
		);
		$this->assertSame(
			'sitewide',
			$instance->object_type,
			'Failed to assert that object_type is set to sitewide.'
		);
	}

	/**
	 * Coverage for get_regex_pattern method.
	 *
	 * @covers ::get_regex_pattern
	 *
	 * @return void
	 */
	public function test_get_regex_pattern(): void {
		$query_var = 'gatherpress_ext_calendar';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Sitewide_Feed( $types, $query_var );

		$this->assertSame(
			'feed/(ical)/?$',
			Utility::invoke_hidden_method( $instance, 'get_regex_pattern' ),
			'Failed to assert that the generated sitewide regex pattern matches.'
		);
	}

	/**
	 * With index permalinks the sitewide feed URL reaches its own rewrite rule.
	 *
	 * @since TBD
	 *
	 * @covers ::get_regex_pattern
	 *
	 * @return void
	 */
	public function test_sitewide_feed_with_index_permalinks(): void {
		global $wp_rewrite;

		$permalink_structure = (string) $wp_rewrite->permalink_structure;
		$extra_rules_top     = $wp_rewrite->extra_rules_top;

		try {
			$wp_rewrite->set_permalink_structure( '/index.php/%postname%/' );
			Setup::get_instance()->register_endpoints();
			$wp_rewrite->flush_rules();

			$this->assertSame(
				'index.php/feed/(ical)/?$',
				Utility::invoke_hidden_method(
					new Sitewide_Feed(
						array( new Template( Setup::ICAL_SLUG, '__return_empty_array' ) ),
						Setup::QUERY_VAR
					),
					'get_regex_pattern'
				),
				'With index permalinks the pattern should start with the rewrite root.'
			);
			$this->assertSame(
				home_url( '/index.php/feed/ical/' ),
				get_feed_link( Setup::ICAL_SLUG ),
				'With index permalinks the feed URL should start with index.php.'
			);

			// Without PATH_INFO, as on many servers.
			$this->go_to( get_feed_link( Setup::ICAL_SLUG ) );

			$this->assertSame(
				'index.php/feed/(ical)/?$',
				$GLOBALS['wp']->matched_rule,
				'The feed URL should match the sitewide feed rule.'
			);
			$this->assertSame( Setup::ICAL_SLUG, get_query_var( 'feed' ), 'The request should be a feed.' );
			$this->assertSame(
				Setup::ICAL_SLUG,
				get_query_var( Setup::QUERY_VAR ),
				'The request should reach the calendar endpoint.'
			);
		} finally {
			// Drop the index.php rules register_endpoints() added, so later tests don't see them.
			$wp_rewrite->extra_rules_top = $extra_rules_top;
			$wp_rewrite->set_permalink_structure( $permalink_structure );
			$wp_rewrite->flush_rules();
		}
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
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Sitewide_Feed( $types, $query_var );

		// Positive branch: bare sitewide feed (no singular/tax/archive context).
		$this->go_to( home_url( '/' ) );
		$wp_query                       = $GLOBALS['wp_query'];
		$wp_query->is_feed              = true;
		$wp_query->is_singular          = false;
		$wp_query->is_tax               = false;
		$wp_query->is_post_type_archive = false;

		$this->assertTrue(
			$instance->is_valid(),
			'Failed to assert that is_valid returns true for a bare sitewide feed request.'
		);

		// Negative branch: singular event short-circuits sitewide validity.
		$event_id = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get()->ID;
		$this->go_to( get_permalink( $event_id ) );

		$this->assertFalse(
			$instance->is_valid(),
			'Failed to assert that is_valid returns false when the request is singular.'
		);
	}

	/**
	 * A feed requested with a query string is valid, unless it is an archive or a search.
	 *
	 * @since TBD
	 *
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid_with_a_query_string(): void {
		$instance = new Sitewide_Feed(
			array( new Template( 'ical', '__return_empty_array' ) ),
			Setup::QUERY_VAR
		);
		$term_id  = $this->factory->term->create( array( 'taxonomy' => 'category' ) );

		$this->go_to( home_url( '/?feed=ical' ) );

		$this->assertTrue( $instance->is_valid(), 'Failed to assert that ?feed=ical is valid.' );

		$this->go_to( home_url( '/?cat=' . $term_id . '&feed=ical' ) );

		$this->assertFalse( $instance->is_valid(), 'Failed to assert that a category feed is not valid.' );

		$this->go_to( home_url( '/?s=x&feed=ical' ) );

		$this->assertFalse( $instance->is_valid(), 'Failed to assert that a search feed is not valid.' );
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
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Sitewide_Feed( $types, $query_var );

		$this->assertSame(
			array(
				'feed'     => '$matches[1]',
				$query_var => '$matches[1]',
			),
			$instance->get_rewrite_atts(),
			'Failed to assert that rewrite attributes match the sitewide feed shape.'
		);
	}
}
