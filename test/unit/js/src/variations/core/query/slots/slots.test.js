/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { SlotFillProvider } from '@wordpress/components';

/**
 * Internal dependencies
 */
import EventInheritedQueryControls from '@src/variations/core/query/slots/inherited-query-controls';
import EventQueryControls from '@src/variations/core/query/slots/query-controls';

const slots = [
	[ 'EventQueryControls', EventQueryControls, EventInheritedQueryControls ],
	[ 'EventInheritedQueryControls', EventInheritedQueryControls, EventQueryControls ],
];

describe.each( slots )( '%s', ( name, Controls, OtherControls ) => {
	it( "shows the controls, with the block's props, in its own slot only", () => {
		render(
			<SlotFillProvider>
				<Controls>{ ( { perPage } ) => <p>{ `Lists ${ perPage }` }</p> }</Controls>
				<div data-testid="own">
					<Controls.Slot fillProps={ { perPage: 5 } } />
				</div>
				<div data-testid="other">
					<OtherControls.Slot fillProps={ { perPage: 9 } } />
				</div>
			</SlotFillProvider>,
		);

		expect( screen.getByTestId( 'own' ) ).toHaveTextContent( 'Lists 5' );
		expect( screen.getByTestId( 'other' ) ).toBeEmptyDOMElement();
	} );
} );
