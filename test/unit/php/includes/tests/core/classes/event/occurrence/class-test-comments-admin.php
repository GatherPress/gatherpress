<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Comments_Admin.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Comments_Admin as Occurrence_Comments_Admin;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Comments_Admin.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Comments_Admin
 */
class Test_Comments_Admin extends Base {

	/**
	 * Create the table and forget shown occurrences.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Occurrence_Link::get_instance()->maybe_install();
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * An event repeating every Monday at 19:00 UTC from January 5, 2099, with a comment on its second occurrence.
	 *
	 * @since TBD
	 *
	 * @return array{0: int, 1: int} The event and comment IDs.
	 */
	protected function series(): array {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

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

		$comment_id = $this->factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );

		return array( $post_id, $comment_id );
	}

	/**
	 * What a callback prints.
	 *
	 * @since TBD
	 *
	 * @param callable $callback The callback.
	 *
	 * @return string The output.
	 */
	protected function printed( callable $callback ): string {
		ob_start();
		$callback();

		return (string) ob_get_clean();
	}

	/**
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Comments_Admin::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'manage_edit-comments_columns',
					'priority' => 10,
					'callback' => array( $instance, 'add_column' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'manage_comments_custom_column',
					'priority' => 10,
					'callback' => array( $instance, 'render_column' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'restrict_manage_comments',
					'priority' => 10,
					'callback' => array( $instance, 'render_filter' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'comments_list_table_query_args',
					'priority' => 10,
					'callback' => array( $instance, 'filter_query' ),
				),
			),
			$instance
		);
	}

	/**
	 * The column shows each comment's occurrence, on a site with a repeating event.
	 *
	 * @since TBD
	 *
	 * @covers ::add_column
	 * @covers ::render_column
	 *
	 * @return void
	 */
	public function test_column(): void {
		$instance = Occurrence_Comments_Admin::get_instance();

		$this->assertSame( array(), $instance->add_column( array() ), 'No repeating event.' );

		list( , $comment_id ) = $this->series();
		$other                = $this->factory()->comment->create(
			array( 'comment_post_ID' => $this->factory()->post->create() )
		);

		$this->assertArrayHasKey( Occurrence_Comments_Admin::COLUMN, $instance->add_column( array() ) );

		$cell = fn( string $column, int $id ): string => $this->printed(
			static fn() => $instance->render_column( $column, $id )
		);

		$this->assertStringContainsString( '2099', $cell( Occurrence_Comments_Admin::COLUMN, $comment_id ) );
		$this->assertSame( '-', $cell( Occurrence_Comments_Admin::COLUMN, $other ) );
		$this->assertSame( '', $cell( 'author', $comment_id ) );
	}

	/**
	 * The filter lists one repeating event's occurrences and narrows the screen to the chosen one.
	 *
	 * @since TBD
	 *
	 * @covers ::render_filter
	 * @covers ::filter_query
	 * @covers ::chosen_occurrence
	 *
	 * @return void
	 */
	public function test_filter(): void {
		$instance = Occurrence_Comments_Admin::get_instance();

		list( $post_id ) = $this->series();

		$args = array( 'post_id' => $post_id );

		$this->assertSame( '', $this->printed( array( $instance, 'render_filter' ) ), 'Not one event.' );
		$this->assertSame( $args, $instance->filter_query( $args ), 'No occurrence chosen.' );

		$this->set_url_params(
			array(
				'p'                        => (string) $post_id,
				Occurrence_Link::QUERY_VAR => '20990112T190000',
			)
		);

		$html = $this->printed( array( $instance, 'render_filter' ) );

		$this->assertMatchesRegularExpression( '/value="20990112T190000"\s+selected=/', $html );
		$this->assertStringContainsString( 'value="20990105T190000">', $html );
		$this->assertSame(
			'20990112T190000',
			$instance->filter_query( $args )[ Occurrence_Link::QUERY_VAR ]
		);
		$this->assertSame( array(), $instance->filter_query( array() ), 'Every event.' );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params( array( Occurrence_Link::QUERY_VAR => '20990301T190000' ) );
		$this->assertSame( $args, $instance->filter_query( $args ), 'An occurrence without comments.' );
	}
}
