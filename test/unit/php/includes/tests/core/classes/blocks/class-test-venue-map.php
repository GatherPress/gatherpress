<?php
/**
 * Class handles unit tests for the Venue Map block's render.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Settings;
use GatherPress\Tests\Base;

/**
 * Class Test_Venue_Map.
 *
 * @coversNothing
 */
class Test_Venue_Map extends Base {

	/**
	 * Renders an interactive Venue Map for a new venue and returns its context
	 * as the view script reads it.
	 *
	 * The browser decodes the attribute's character references before the
	 * script parses the JSON, so this decodes them the same way.
	 *
	 * @since TBD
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
	 * @since TBD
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
}
