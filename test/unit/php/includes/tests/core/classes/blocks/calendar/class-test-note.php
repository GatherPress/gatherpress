<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Calendar\Note.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks\Calendar;

use GatherPress\Core\Blocks\Calendar\Note;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Note.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Calendar\Note
 */
class Test_Note extends Base {

	/**
	 * An RSVP block goes, a block that opens a modal loses the event's link, and other blocks stay as they are.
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
			Note::block( $html, $trigger )
		);
		$this->assertSame( $html, Note::block( $html, array( 'blockName' => 'core/group' ) ) );
		$this->assertSame( '<p>Text</p>', Note::block( '<p>Text</p>', array() ) );
		$this->assertSame( '', Note::block( '<div>RSVP</div>', array( 'blockName' => 'gatherpress/rsvp' ) ) );
		$this->assertSame( '', Note::block( '<form></form>', array( 'blockName' => 'gatherpress/rsvp-form' ) ) );
		$this->assertSame(
			'<div>Who is going</div>',
			Note::block( '<div>Who is going</div>', array( 'blockName' => 'gatherpress/rsvp-response' ) ),
			'Who has responded is a detail.'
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
			Note::without_links(
				'<p><a class="one" href="/one/" target="_blank">One</a> and '
				. '<A rel="nofollow" href=\'/two/\'><em>two</em></A ></p>'
			)
		);
		$this->assertSame( '<p>No links</p>', Note::without_links( '<p>No links</p>' ) );
		$this->assertSame( '', Note::without_links( '' ) );
		$this->assertSame(
			'<h2>Title</h2>',
			Note::without_links( '<h2><a title="a > b" href="/event/">Title</a></h2>' ),
			'An attribute can hold a closing bracket.'
		);

		$trigger = '<a data-wp-on--click="actions.openModal" role="button" tabindex="0">Title</a>';

		$this->assertSame(
			$trigger . 'Event',
			Note::without_links( $trigger . '<a href="/event/">Event</a>' ),
			'A link that opens a modal stays.'
		);

		$_SERVER['REQUEST_URI'] = '/calendar/?query-0-page=14';

		$open = '<a href="' . home_url( '/calendar/?gatherpress_modal=6-1#modal' ) . '">Open</a>';

		$this->assertSame(
			$open . 'Event',
			Note::without_links( $open . '<a href="' . home_url( '/event/weekly/' ) . '">Event</a>' ),
			'A link that stays on this page, as the modal manager\'s do, leads to no event.'
		);

		unset( $_SERVER['REQUEST_URI'] );

		$calendar = '<div class="wp-block-gatherpress-calendar"><div><span><a href="/in/">In</a></span></div>'
			. '<div><a href="/in-too/">In too</a></div></div>';

		$this->assertSame(
			'Before' . $calendar . '<div>After</div>',
			Note::without_links(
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
			Utility::invoke_hidden_method( new Note(), 'unwrap', array( $html, array( true ) ) )
		);
		$this->assertSame(
			'One<a >Two</a>',
			Utility::invoke_hidden_method( new Note(), 'unwrap', array( $html, array( true, false ) ) )
		);
	}
}
