<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Calendar\Projected_Entry.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks\Calendar;

use GatherPress\Core\Blocks\Calendar\Projected_Entry;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block_Type_Registry;

/**
 * Class Test_Projected_Entry.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Calendar\Projected_Entry
 */
class Test_Projected_Entry extends Base {

	/**
	 * The request URI before a test set its own.
	 *
	 * @since TBD
	 *
	 * @var string|null|false
	 */
	private $request_uri = false;

	/**
	 * Give the request an address, and remember the one it had.
	 *
	 * @since TBD
	 *
	 * @param string $uri The path and query.
	 *
	 * @return void
	 */
	private function set_request_uri( string $uri ): void {
		if ( false === $this->request_uri ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept as it is, to put back.
			$this->request_uri = $_SERVER['REQUEST_URI'] ?? null;
		}

		$_SERVER['REQUEST_URI'] = $uri;
	}

	/**
	 * Put back the request URI a test changed, whether or not it passed.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( is_string( $this->request_uri ) ) {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		} elseif ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		}

		$this->request_uri = false;

		parent::tear_down();
	}

	/**
	 * A block to act with goes, a block that opens a modal loses the event's link, and other blocks stay.
	 *
	 * @since TBD
	 *
	 * @covers ::block
	 * @covers ::remove_destination
	 *
	 * @return void
	 */
	public function test_block(): void {
		$trigger = array(
			'blockName' => 'core/post-title',
			'attrs'     => array( 'className' => 'is-style-x gatherpress-modal--trigger-open' ),
		);
		$html    = '<h2 class="is-style-x gatherpress-modal--trigger-open"><a href="/event/">Title</a></h2>';

		$this->assertSame(
			'<h2 class="is-style-x gatherpress-modal--trigger-open"><a >Title</a></h2>',
			Projected_Entry::block( $html, $trigger )
		);
		$this->assertSame( $html, Projected_Entry::block( $html, array( 'blockName' => 'core/group' ) ) );
		$this->assertSame( '<p>Text</p>', Projected_Entry::block( '<p>Text</p>', array() ) );

		foreach ( Projected_Entry::ACTION_BLOCKS as $name ) {
			$this->assertSame( '', Projected_Entry::block( '<div>Act</div>', array( 'blockName' => $name ) ), $name );
			$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( $name ), $name );
		}

		$this->assertContains( 'gatherpress/rsvp', Projected_Entry::ACTION_BLOCKS );
		$this->assertContains( 'gatherpress/add-to-calendar', Projected_Entry::ACTION_BLOCKS );
		$this->assertSame(
			'<div>When</div>',
			Projected_Entry::block( '<div>When</div>', array( 'blockName' => 'gatherpress/event-date' ) ),
			'A block that describes the event stays.'
		);
	}

	/**
	 * A companion plugin adds its own block to those a projected entry leaves out, or takes one away.
	 *
	 * @since TBD
	 *
	 * @covers ::action_blocks
	 * @covers ::block
	 *
	 * @return void
	 */
	public function test_action_blocks(): void {
		$this->assertSame( Projected_Entry::ACTION_BLOCKS, Projected_Entry::action_blocks() );

		$add = static fn( array $blocks ): array => array_merge(
			array_diff( $blocks, array( 'gatherpress/add-to-calendar' ) ),
			array( 'my-plugin/tickets', 5 )
		);

		add_filter( 'gatherpress_calendar_projection_action_blocks', $add );

		$blocks = Projected_Entry::action_blocks();

		$this->assertContains( 'my-plugin/tickets', $blocks );
		$this->assertNotContains( 'gatherpress/add-to-calendar', $blocks );
		$this->assertNotContains( 5, $blocks, 'Only names are kept.' );
		$this->assertSame( array_values( $blocks ), $blocks );
		$this->assertSame(
			'',
			Projected_Entry::block( '<div>Buy</div>', array( 'blockName' => 'my-plugin/tickets' ) )
		);
		$this->assertSame(
			'<div>Save</div>',
			Projected_Entry::block( '<div>Save</div>', array( 'blockName' => 'gatherpress/add-to-calendar' ) )
		);

		remove_filter( 'gatherpress_calendar_projection_action_blocks', $add );
		add_filter( 'gatherpress_calendar_projection_action_blocks', '__return_empty_array' );

		$this->assertSame( array(), Projected_Entry::action_blocks(), 'An empty list leaves every block in.' );
		$this->assertSame(
			'<div>RSVP</div>',
			Projected_Entry::block( '<div>RSVP</div>', array( 'blockName' => 'gatherpress/rsvp' ) )
		);
	}

	/**
	 * Links to the event go, text and all else staying, except those that open a modal or belong to a calendar inside.
	 *
	 * @since TBD
	 *
	 * @covers ::without_links
	 * @covers ::leads_to_event
	 * @covers ::remove_destination
	 * @covers ::unwrap
	 *
	 * @return void
	 */
	public function test_without_links(): void {
		$this->assertSame(
			'<p>One and <em>two</em></p>',
			Projected_Entry::without_links(
				'<p><a class="one" href="/one/" target="_blank">One</a> and '
				. '<A rel="nofollow" href=\'/two/\'><em>two</em></A ></p>'
			)
		);
		$this->assertSame( '<p>No links</p>', Projected_Entry::without_links( '<p>No links</p>' ) );
		$this->assertSame( '', Projected_Entry::without_links( '' ) );
		$this->assertSame(
			'<h2>Title</h2>',
			Projected_Entry::without_links( '<h2><a title="a > b" href="/event/">Title</a></h2>' ),
			'An attribute can hold a closing bracket.'
		);

		$trigger = '<a data-wp-on--click="actions.openModal" role="button" tabindex="0">Title</a>';

		$this->assertSame(
			$trigger . 'Event',
			Projected_Entry::without_links( $trigger . '<a href="/event/">Event</a>' ),
			'A link that opens a modal stays.'
		);

		$this->set_request_uri( '/calendar/?query-0-page=14' );

		$link  = static fn( string $path, string $text ): string => sprintf(
			'<a href="%s">%s</a>',
			esc_url( home_url( $path ) ),
			$text
		);
		$open  = $link( '/calendar/?query-0-page=14&gatherpress_modal=6-1#modal', 'Open' );
		$close = $link( '/calendar/?query-0-page=14#modal', 'Close' );

		$this->assertSame(
			$open . $close . 'Event',
			Projected_Entry::without_links( $open . $close . $link( '/event/weekly/', 'Event' ) ),
			'The modal manager\'s own links, which open and close a modal on this page, stay.'
		);
		$this->assertSame(
			'Other page of this calendar',
			Projected_Entry::without_links( $link( '/calendar/?query-0-page=15', 'Other page of this calendar' ) ),
			'A link with another query isn\'t one of them.'
		);

		$this->set_request_uri( '/calendar/?query-0-page=14&gatherpress_rsvp_confirmed=5' );

		$this->assertSame(
			$open . $close,
			Projected_Entry::without_links( $open . $close ),
			'The modal manager\'s links stay after a magic link, though they drop its confirmation.'
		);

		$this->set_request_uri( '/calendar/?query-0-page=14&gatherpress_dropdown=7-1' );

		$this->assertSame(
			$open . $close,
			Projected_Entry::without_links( $open . $close ),
			'The modal manager\'s links stay while a dropdown is open, though they close it.'
		);

		// With plain permalinks every address has the same path, and only the query tells them apart.
		$this->set_request_uri( '/?page_id=7' );

		$this->assertSame( 'Event', Projected_Entry::without_links( $link( '/?gatherpress_event=weekly', 'Event' ) ) );

		$calendar = '<div class="wp-block-gatherpress-calendar"><div><span><a href="/in/">In</a></span></div>'
			. '<div><a href="/in-too/">In too</a></div></div>';

		$this->assertSame(
			'Before' . $calendar . '<div>After</div>',
			Projected_Entry::without_links(
				'<a href="/before/">Before</a>' . $calendar . '<div><a href="/after/">After</a></div>'
			),
			'A calendar inside the entry keeps its links, and the entry\'s own links after it still go.'
		);
	}

	/**
	 * Links that can't be matched to the ones chosen are left in place.
	 *
	 * @since TBD
	 *
	 * @covers ::unwrap
	 *
	 * @return void
	 */
	public function test_unwrap_leaves_unmatched_links(): void {
		$html = '<a >One</a><a >Two</a>';

		$this->assertSame(
			$html,
			Utility::invoke_hidden_method( new Projected_Entry(), 'unwrap', array( $html, array( true ) ) )
		);
		$this->assertSame(
			'One<a >Two</a>',
			Utility::invoke_hidden_method( new Projected_Entry(), 'unwrap', array( $html, array( true, false ) ) )
		);
	}
}
