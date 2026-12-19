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
	 * A note drops its modal and its trigger's class.
	 *
	 * @since TBD
	 *
	 * @covers ::without_modal
	 *
	 * @return void
	 */
	public function test_without_modal(): void {
		$trigger = array(
			'blockName' => 'core/post-title',
			'attrs'     => array( 'className' => 'is-style-x gatherpress-modal--trigger-open' ),
		);
		$html    = '<h2 class="is-style-x gatherpress-modal--trigger-open"><a>Title</a></h2>';

		$this->assertSame( '', Note::without_modal( '<div>Modal</div>', array( 'blockName' => 'gatherpress/modal' ) ) );
		$this->assertSame(
			'<h2 class="is-style-x"><a>Title</a></h2>',
			Note::without_modal( $html, $trigger ),
			'The trigger is plain content.'
		);
		$this->assertSame(
			$html,
			Note::without_modal( $html, array( 'blockName' => 'core/group' ) ),
			'A block around the trigger leaves it to the trigger\'s own block.'
		);
		$this->assertSame( '<p>Text</p>', Note::without_modal( '<p>Text</p>', array() ) );
	}

	/**
	 * Links lose where they go, except those of a calendar inside the entry.
	 *
	 * @since TBD
	 *
	 * @covers ::without_links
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
