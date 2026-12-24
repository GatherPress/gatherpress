/**
 * External dependencies
 */
import { beforeAll, describe, expect, it } from '@jest/globals';
import { act, screen, within } from '@testing-library/react';
import '@testing-library/jest-dom';

const STATUSES = JSON.stringify( [
	{ value: 'attending', label: 'Attending' },
	{ value: 'not_attending', label: 'Not Attending' },
	{ value: 'waiting_list', label: 'Waiting List' },
] );

const CHECK_IN_STATES = JSON.stringify( [
	{ value: 'checked-in', label: 'Checked in', icon: 'yes' },
	{ value: 'no-show', label: 'No-show', icon: 'no-alt' },
	{ value: 'not-recorded', label: 'Not recorded', icon: 'minus' },
] );

const MOUNTS = {
	full: {
		postTypes: 'gatherpress_event',
		postId: '11',
		label: 'Pick an event',
		statuses: STATUSES,
		selected: 'attending',
		checkInStates: CHECK_IN_STATES,
		checkIn: 'no-show',
		occurrences: JSON.stringify( [ { value: '20990112T190000', label: 'January 12, 2099' } ] ),
		recurrenceId: '20990112T190000',
	},
	bare: {},
	malformed: {
		postTypes: 'gatherpress_event',
		statuses: '{"attending"',
		checkInStates: '[{"value"',
		occurrences: '[{"value"',
	},
};

const nodes = {};

/**
 * Runs the entry point once against every mount point.
 *
 * The module mounts on import. Imported once with every case present, because
 * resetting the registry loads a second React whose work `act` cannot flush.
 *
 * @return {Promise<void>} Resolves once React has settled.
 */
const mountAll = async () => {
	Object.entries( MOUNTS ).forEach( ( [ name, dataset ] ) => {
		const node = document.createElement( 'div' );

		node.className = 'gatherpress-rsvp-filters';
		Object.assign( node.dataset, dataset );
		document.body.appendChild( node );

		nodes[ name ] = node;
	} );

	const cell = document.createElement( 'div' );

	cell.className = 'gatherpress-rsvp-check-in';
	cell.dataset.rsvpId = '7';
	cell.dataset.state = 'no-show';
	cell.dataset.attendee = 'Ada Lovelace';
	document.body.appendChild( cell );
	nodes.cell = cell;

	await act( async () => {
		await import( '@src/rsvp-admin' );
	} );
};

describe( 'rsvp-admin entry point', () => {
	beforeAll( mountAll );

	it( 'renders the filters from the mount point’s data', () => {
		const mount = within( nodes.full );

		expect( mount.getByLabelText( 'Pick an event' ) ).toBeInTheDocument();
		expect(
			mount.getByLabelText( 'Filter by response: Attending' ),
		).toBeInTheDocument();
	} );

	it( 'falls back to a default label when the mount point omits one', () => {
		expect(
			within( nodes.bare ).getByLabelText( 'Filter by event' ),
		).toBeInTheDocument();
	} );

	it( 'starts unfiltered when the request carried no filters', () => {
		expect(
			within( nodes.bare ).getByLabelText( 'Filter by response: all' ),
		).toBeInTheDocument();
	} );

	it( 'still renders the event picker when the statuses are malformed', () => {
		expect(
			within( nodes.malformed ).getByLabelText( 'Filter by event' ),
		).toBeInTheDocument();
	} );

	it( 'selects the occurrence carried in from the request, and offers none when the occurrences are malformed', () => {
		expect( within( nodes.full ).getByLabelText( 'Filter by occurrence' ) ).toHaveValue( '20990112T190000' );
		expect( within( nodes.malformed ).queryByLabelText( 'Filter by occurrence' ) ).not.toBeInTheDocument();
	} );

	it( 'selects the check-in state carried in from the request', () => {
		expect(
			within( nodes.full ).getByLabelText( 'Filter by check-in' ),
		).toHaveValue( 'no-show' );
	} );

	it( 'offers only all check-ins when the states are malformed', () => {
		const select = within( nodes.malformed ).getByLabelText(
			'Filter by check-in',
		);

		expect( within( select ).getAllByRole( 'option' ) ).toHaveLength( 1 );
	} );

	it( 'turns a check-in cell into a dropdown', () => {
		expect(
			within( nodes.cell ).getByRole( 'button', {
				name: 'Check-in for Ada Lovelace: No-show',
			} ),
		).toBeInTheDocument();
	} );

	it( 'leaves the check-in cells read-only without the filters', async () => {
		const { mountCheckIns } = await import( '@src/rsvp-admin' );
		const filters = [
			...document.querySelectorAll( '.gatherpress-rsvp-filters' ),
		];
		const cell = document.createElement( 'div' );

		cell.className = 'gatherpress-rsvp-check-in';
		cell.dataset.rsvpId = '8';
		cell.textContent = 'Not recorded';
		document.body.appendChild( cell );
		filters.forEach( ( node ) =>
			node.classList.remove( 'gatherpress-rsvp-filters' ),
		);

		mountCheckIns();

		filters.forEach( ( node ) =>
			node.classList.add( 'gatherpress-rsvp-filters' ),
		);
		cell.remove();

		expect( cell.textContent ).toBe( 'Not recorded' );
	} );

	it.each( [
		[ 'malformed', '{"value"' ],
		[ 'empty', '[]' ],
	] )(
		'leaves the check-in cells read-only when the states are %s',
		async ( name, payload ) => {
			const { mountCheckIns } = await import( '@src/rsvp-admin' );
			const saved = nodes.full.dataset.checkInStates;
			const cell = document.createElement( 'div' );

			cell.className = 'gatherpress-rsvp-check-in';
			cell.dataset.rsvpId = '8';
			cell.textContent = 'Not recorded';
			document.body.appendChild( cell );
			nodes.full.dataset.checkInStates = payload;

			mountCheckIns();

			nodes.full.dataset.checkInStates = saved;
			cell.remove();

			expect( cell.textContent ).toBe( 'Not recorded' );
		},
	);

	it( 'mounts every mount point on the screen', () => {
		// `extra_tablenav()` prints one above the table and one below it.
		expect( screen.getAllByRole( 'button', { name: 'Filter' } ) ).toHaveLength(
			Object.keys( MOUNTS ).length,
		);
	} );
} );
