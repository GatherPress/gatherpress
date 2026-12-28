/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import TEMPLATE from '@src/blocks/add-to-calendar/template';

/**
 * Gets the dropdown items from the Add to Calendar template.
 *
 * @since TBD
 *
 * @return {Array} The `gatherpress/dropdown-item` entries, in order.
 */
const getDropdownItems = () => {
	const [ , , groupInner ] = TEMPLATE[ 0 ];
	const dropdown = groupInner.find(
		( [ name ] ) => 'gatherpress/dropdown' === name,
	);

	return dropdown[ 2 ];
};

describe( 'Add to Calendar template', () => {
	it( 'lists the per-event services, then the private feed', () => {
		const hrefs = getDropdownItems().map(
			( [ , attributes ] ) => /href="([^"]+)"/.exec( attributes.text )[ 1 ],
		);

		expect( hrefs ).toEqual( [
			'#gatherpress-google-calendar',
			'#gatherpress-ical-calendar',
			'#gatherpress-outlook-calendar',
			'#gatherpress-yahoo-calendar',
			'#gatherpress-calendar-subscribe-private-url',
		] );
	} );

	it( 'labels the private feed item', () => {
		const [ name, attributes ] = getDropdownItems().at( -1 );

		expect( name ).toBe( 'gatherpress/dropdown-item' );
		expect( attributes.text ).toContain( 'Subscribe to all events' );
		expect( attributes.text ).not.toContain( 'target=' );
		expect( attributes.metadata.name ).toBe( 'Private calendar feed' );
	} );
} );
