/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => (
		<div
			data-testid="entry"
			data-post={ value.postId ?? '' }
			data-occurrence={ JSON.stringify( value[ 'gatherpress/occurrence' ] ?? null ) }
		>
			{ children }
		</div>
	),
	useBlockProps: ( props ) => props,
	useInnerBlocksProps: ( props ) => ( { ...props, 'data-editable': true } ),
	__experimentalUseColorProps: () => ( {} ),
	__experimentalUseBorderProps: () => ( {} ),
	__experimentalGetShadowClassesAndStyles: () => ( {} ),
	__experimentalUseBlockPreview: () => ( { 'data-preview': true } ),
	__experimentalGetGapCSSValue: ( value ) => value,
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/data', () => ( { select: jest.fn(), useSelect: () => [] } ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/calendar-entries/edit';

const entry = ( day ) => ( {
	id: 5,
	type: 'gatherpress_event',
	gatherpress_recurrence_id: `202612${ day }T180000`,
	meta: {
		gatherpress_datetime_start: `2026-12-${ day } 18:00:00`,
		gatherpress_datetime_end: `2026-12-${ day } 19:00:00`,
		gatherpress_is_all_day: false,
		gatherpress_timezone: 'UTC',
	},
} );

describe( 'Calendar Entries Edit', () => {
	it( 'gives the editable entry and each preview the occurrence it shows', () => {
		const { getAllByTestId } = render(
			<Edit
				attributes={ {} }
				clientId="entries"
				context={ { 'gatherpress/dayPosts': [ entry( 16 ), entry( 23 ), { id: 6, type: 'gatherpress_event' } ] } }
			/>,
		);
		const entries = getAllByTestId( 'entry' );

		expect( entries[ 0 ].querySelector( '[data-editable]' ) ).not.toBeNull();
		expect( entries[ 1 ].querySelector( '[data-preview]' ) ).not.toBeNull();
		expect( entries.map( ( item ) => JSON.parse( item.dataset.occurrence ) ) ).toEqual( [
			{
				post_id: 5,
				recurrence_id: '20261216T180000',
				start: '2026-12-16 18:00:00',
				end: '2026-12-16 19:00:00',
				is_all_day: false,
				timezone: 'UTC',
			},
			{
				post_id: 5,
				recurrence_id: '20261223T180000',
				start: '2026-12-23 18:00:00',
				end: '2026-12-23 19:00:00',
				is_all_day: false,
				timezone: 'UTC',
			},
			null,
		] );
	} );

	it( 'gives an empty day\'s placeholder no event or occurrence', () => {
		const { getAllByTestId } = render( <Edit attributes={ {} } clientId="entries" context={ {} } /> );

		expect( getAllByTestId( 'entry' ).map( ( item ) => [ item.dataset.post, item.dataset.occurrence ] ) ).toEqual( [
			[ '', 'null' ],
		] );
	} );
} );
