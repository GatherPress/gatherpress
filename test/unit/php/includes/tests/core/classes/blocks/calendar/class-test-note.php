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

/**
 * Class Test_Note.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Calendar\Note
 */
class Test_Note extends Base {

	/**
	 * A block that opens a modal loses the event's link, and other blocks are left for the entry's last pass.
	 *
	 * @since TBD
	 *
	 * @covers ::without_trigger_link
	 *
	 * @return void
	 */
	public function test_without_trigger_link(): void {
		$trigger = array(
			'blockName' => 'core/post-title',
			'attrs'     => array( 'className' => 'is-style-x gatherpress-modal--trigger-open' ),
		);
		$html    = '<h2 class="is-style-x gatherpress-modal--trigger-open"><a href="/event/">Title</a></h2>';

		$this->assertSame(
			'<h2 class="is-style-x gatherpress-modal--trigger-open"><a >Title</a></h2>',
			Note::without_trigger_link( $html, $trigger )
		);
		$this->assertSame( $html, Note::without_trigger_link( $html, array( 'blockName' => 'core/group' ) ) );
		$this->assertSame( '<p>Text</p>', Note::without_trigger_link( '<p>Text</p>', array() ) );
	}

	/**
	 * Links lose where they go, except those of a calendar inside the entry.
	 *
	 * @since TBD
	 *
	 * @covers ::without_links
	 * @covers ::stays_on_page
	 *
	 * @return void
	 */
	public function test_without_links(): void {
		$this->assertSame(
			'<p><a class="one"  >One</a> and <a  >two</a></p>',
			Note::without_links(
				'<p><a class="one" href="/one/" target="_blank">One</a> and <a rel="nofollow" href="/two/">two</a></p>'
			)
		);
		$this->assertSame( '<p>No links</p>', Note::without_links( '<p>No links</p>' ) );
		$this->assertSame( '', Note::without_links( '' ) );

		$_SERVER['REQUEST_URI'] = '/calendar/?query-0-page=14';

		$open = '<a href="' . home_url( '/calendar/?gatherpress_modal=6-1#modal' ) . '">Open</a>';

		$this->assertSame(
			$open . '<a >Event</a>',
			Note::without_links( $open . '<a href="' . home_url( '/event/weekly/' ) . '">Event</a>' ),
			'A link that stays on this page, as the modal manager\'s do, leads to no event.'
		);

		unset( $_SERVER['REQUEST_URI'] );

		$calendar = '<div class="wp-block-gatherpress-calendar"><div><span><a href="/in/">In</a></span></div>'
			. '<div><a href="/in-too/">In too</a></div></div>';

		$this->assertSame(
			'<a >Before</a>' . $calendar . '<div><a >After</a></div>',
			Note::without_links(
				'<a href="/before/">Before</a>' . $calendar . '<div><a href="/after/">After</a></div>'
			),
			'A calendar inside the entry keeps its links, and the entry\'s own links after it still go.'
		);
	}
}
