/**
 * External dependencies
 */
import { beforeAll, describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import {
	createBlock,
	parse,
	serialize,
	setCategories,
	unstable__bootstrapServerSideBlockDefinitions as bootstrap,
} from '@wordpress/blocks';
import { dispatch } from '@wordpress/data';
import { applyFilters } from '@wordpress/hooks';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

describe( 'the calendar blocks', () => {
	beforeAll( () => {
		setCategories( [ { slug: 'gatherpress', title: 'GatherPress' } ] );
		// As the server gives the editor each block's `block.json`.
		bootstrap(
			Object.fromEntries(
				[ 'calendar', 'calendar-week', 'calendar-day', 'calendar-entries' ].map( ( name ) => {
					const metadata = require( `@src/blocks/${ name }/block.json` );

					return [ metadata.name, metadata ];
				} ),
			),
		);
		require( '@src/blocks/calendar' );
		require( '@src/blocks/calendar-week' );
		require( '@src/blocks/calendar-day' );
		require( '@src/blocks/calendar-entries' );
	} );

	const nest = ( ...names ) =>
		names.reduceRight( ( inner, name ) => [ createBlock( `gatherpress/${ name }`, {}, inner ) ], [] );
	const namesIn = ( [ block ] ) => ( block ? [ block.name, ...namesIn( block.innerBlocks ) ] : [] );

	it( 'keep the blocks in them when saved and opened again', () => {
		const saved = serialize( nest( 'calendar', 'calendar-week', 'calendar-day', 'calendar-entries' ) );
		const opened = parse( saved );

		expect( namesIn( opened ) ).toEqual( [
			'gatherpress/calendar',
			'gatherpress/calendar-week',
			'gatherpress/calendar-day',
			'gatherpress/calendar-entries',
		] );
		expect( opened[ 0 ].isValid ).toBe( true );
		expect( saved ).not.toContain( '<div' );
	} );

	it( 'open a calendar saved by the GatherPress Calendar plugin, and save it without its wrapper', () => {
		const [ block ] = parse(
			'<!-- wp:gatherpress/calendar --><div class="wp-block-gatherpress-calendar gatherpress-calendar-block"><!-- wp:gatherpress/calendar-week /--></div><!-- /wp:gatherpress/calendar -->',
		);

		expect( block.isValid ).toBe( true );
		expect( namesIn( [ block ] ) ).toEqual( [ 'gatherpress/calendar', 'gatherpress/calendar-week' ] );
		expect( serialize( block ) ).not.toContain( '<div' );
		expect( console ).toHaveInformed();
	} );

	it( 'leave out the Event Query controls a calendar has no use for', () => {
		const controls = [ 'listType', 'includeUnfinished', 'offset', 'count', 'order' ].map( ( name ) => ( { name } ) );
		const shown = ( clientId ) =>
			applyFilters( 'gatherpress.eventQueryControls', controls, { clientId } ).map( ( { name } ) => name );
		const withCalendar = createBlock( 'gatherpress/calendar', {}, nest( 'calendar' ) );
		const without = createBlock( 'gatherpress/calendar', {}, nest( 'calendar-week' ) );

		dispatch( blockEditorStore ).resetBlocks( [ withCalendar, without ] );

		expect( shown( withCalendar.clientId ) ).toEqual( [ 'order' ] );
		expect( shown( without.clientId ) ).toHaveLength( 5 );
		expect( shown( 'gone' ) ).toHaveLength( 5 );
	} );
} );
