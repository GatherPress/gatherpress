<?php
/**
 * Class handles unit tests for the Venue Map block's render.
 *
 * @package GatherPress\Core
 * @since 0.37.3
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Event;
use GatherPress\Core\Settings;
use GatherPress\Core\Venue\Map\Map;
use GatherPress\Core\Venue\Venue;
use GatherPress\Tests\Base;
use WP_Error;

/**
 * Class Test_Venue_Map.
 *
 * @coversNothing
 */
class Test_Venue_Map extends Base {

	/**
	 * Removes any static map image a render left behind.
	 *
	 * A leftover image would count as orphaned for the map cleanup tests in a
	 * later class.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$static_dir = trailingslashit( wp_get_upload_dir()['basedir'] ) . Map::UPLOADS_SUBDIR;

		foreach ( (array) glob( $static_dir . '/*.png' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $file );
			}
		}

		parent::tear_down();
	}

	/**
	 * Renders an interactive Venue Map for a new venue and returns its context
	 * as the view script reads it.
	 *
	 * The browser decodes the attribute's character references before the
	 * script parses the JSON, so this decodes them the same way.
	 *
	 * @since 0.37.3
	 *
	 * @return array{attribute: string, context: array<string, mixed>} The raw attribute and the decoded context.
	 */
	private function render_venue_map_context(): array {
		$venue = $this->mock->post( array( 'post_type' => 'gatherpress_venue' ) )->get();

		update_post_meta( $venue->ID, 'gatherpress_address', '1 Main Street' );
		update_post_meta( $venue->ID, 'gatherpress_latitude', '52.5' );
		update_post_meta( $venue->ID, 'gatherpress_longitude', '13.4' );

		$this->go_to( get_permalink( $venue->ID ) );

		$html = do_blocks( '<!-- wp:gatherpress/venue-map {"renderMode":"interactive"} /-->' );

		preg_match( '/data-wp-context="([^"]*)"/', $html, $match );

		$attribute = $match[1] ?? '';

		return array(
			'attribute' => $attribute,
			'context'   => (array) json_decode( html_entity_decode( $attribute, ENT_QUOTES | ENT_HTML5 ), true ),
		);
	}

	/**
	 * The map's context reaches the script as the exact strings PHP made.
	 *
	 * A custom attribution saved as `&lt;img …&gt;` must stay that text, not
	 * become a tag when the browser decodes the attribute. The default
	 * attribution, real links built in PHP, still reaches the script as links.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function test_render_context_keeps_the_attribution_as_made(): void {
		$settings = Settings::get_instance();

		$settings->set(
			'custom_map_tile_attribution',
			sanitize_text_field( 'Tiles &lt;img src=x onerror=alert(1)&gt;' )
		);

		$custom = $this->render_venue_map_context();

		$settings->set( 'custom_map_tile_attribution', '' );

		$this->assertStringNotContainsString(
			'&lt;img',
			$custom['attribute'],
			'Failed to assert the attribute holds no entity for the browser to decode.'
		);
		// The JSON escape of the ampersand: a backslash, then u0026.
		$this->assertStringContainsString(
			chr( 92 ) . 'u0026lt;img',
			$custom['attribute'],
			'Failed to assert the attribute carries the ampersand as a JSON escape.'
		);
		$this->assertSame(
			'Tiles &lt;img src=x onerror=alert(1)&gt;',
			$custom['context']['mapTileAttribution'],
			'Failed to assert the script gets the custom attribution as text.'
		);

		$default = $this->render_venue_map_context();

		$this->assertSame(
			Settings::get_map_tile_attribution(),
			$default['context']['mapTileAttribution'],
			'Failed to assert the script gets the default attribution as PHP made it.'
		);
		$this->assertSame(
			2,
			substr_count( $default['context']['mapTileAttribution'], '<a href=' ),
			'Failed to assert the default attribution still carries its two links.'
		);
	}

	/**
	 * The map on an event's page shows nothing of a venue made private or a
	 * draft to a logged-out viewer.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function test_render_leaves_out_an_unpublished_venue(): void {
		$venue_id = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Hidden Hall',
			)
		);
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$render   = function () use ( $event_id ): string {
			$this->go_to( get_permalink( $event_id ) );
			the_post();

			return do_blocks( '<!-- wp:gatherpress/venue-map {"renderMode":"interactive"} /-->' );
		};
		// A render can fetch map tiles. The test needs no network.
		$no_http = static fn(): WP_Error => new WP_Error( 'http_request_blocked', 'No network in this test.' );

		update_post_meta( $venue_id, 'gatherpress_address', '1 Main Street' );
		update_post_meta( $venue_id, 'gatherpress_latitude', '52.5' );
		update_post_meta( $venue_id, 'gatherpress_longitude', '13.4' );
		wp_set_post_terms( $event_id, ( new Venue( $venue_id ) )->get_term_slug(), Venue::TAXONOMY );

		add_filter( 'pre_http_request', $no_http, 1 );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( '1 Main Street', $render(), 'A published venue is on the map.' );

		foreach ( array( 'draft', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $venue_id,
					'post_status' => $status,
				)
			);

			$this->assertSame( '', trim( $render() ), sprintf( 'A %s venue is not on the map.', $status ) );
		}
	}
}
