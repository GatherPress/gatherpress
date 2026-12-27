/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import {
	EventCountControls,
	EventExcludeControls,
	EventIncludeUnfinishedControls,
	EventListTypeControls,
	EventOffsetControls,
	EventOrderControls,
	HasEventsFilterControls,
	ShadowSourceFilterControls,
} from '@src/variations/core/query/components';

jest.mock( '@src/helpers/event', () => ( {
	useHasEventActivityFilterSupport: jest.fn(),
	usePostTypeSupports: jest.fn(),
} ) );

// Events are called productions here, so a label that ignores the post type shows.
jest.mock( '@src/helpers/editor', () => ( {
	isInFSETemplate: jest.fn(),
	usePostTypeLabel: ( key, postType, fallback ) => {
		const labels = { name: 'Productions', singular_name: 'Production' };

		return 'production' === postType ? labels[ key ] : fallback;
	},
} ) );

// The upcoming and past buttons measure themselves, which jsdom can't do.
global.ResizeObserver = class {
	observe() {}
	unobserve() {}
	disconnect() {}
};

let query;
let setAttributes;
let editedPost;
let editedSupports;

const mockMarkNotPersistent = jest.fn( () => ( { type: 'MARK_NOT_PERSISTENT' } ) );

const addStore = ( name, selectors, actions = {} ) =>
	register( createReduxStore( name, { reducer: ( state = {} ) => state, selectors, actions } ) );

addStore( 'core/block-editor', {}, { __unstableMarkNextChangeAsNotPersistent: mockMarkNotPersistent } );

addStore( 'core/editor', {
	getCurrentPost: () => editedPost,
	getCurrentPostId: () => editedPost?.id,
	getCurrentPostType: () => editedPost?.type,
} );
addStore( 'core', {
	getPostType: () => ( editedSupports ? { supports: editedSupports } : undefined ),
} );

/**
 * Renders a control on a block that keeps what the control saves.
 *
 * @param {Function} Control      The control.
 * @param {Object}   initialQuery The block's saved query, or undefined for none.
 * @param {Object}   props        More props for the control.
 */
const renderControl = async ( Control, initialQuery, props = {} ) => {
	const Block = () => {
		const [ attributes, setState ] = useState( { query: initialQuery } );

		query = attributes.query;
		setAttributes = jest.fn( ( next ) => setState( { ...attributes, ...next } ) );

		return (
			<Control { ...props } attributes={ attributes } setAttributes={ setAttributes } />
		);
	};

	render( <Block /> );

	// The upcoming and past buttons finish setting up after they render.
	await act( async () => {} );
};

/**
 * Sets what the editor says about the post being edited.
 *
 * @param {Object|null} post     The post.
 * @param {Object}      supports What the post's type supports, or undefined while loading.
 */
const editPost = ( post, supports ) => {
	editedPost = post;
	editedSupports = supports;
};

beforeEach( () => {
	mockMarkNotPersistent.mockClear();
	editPost( { id: 7, type: 'gatherpress_event' } );
} );

describe( 'EventCountControls', () => {
	it( 'saves how many events to list, and keeps the rest of the query', async () => {
		await renderControl( EventCountControls, { postType: 'production', perPage: 5, offset: 2 } );

		fireEvent.change( screen.getByRole( 'spinbutton', { name: 'Productions Per Page' } ), {
			target: { value: '12' },
		} );

		expect( query ).toEqual( { postType: 'production', perPage: 12, offset: 2 } );
	} );

	it( 'starts from no offset on a block without a query', async () => {
		await renderControl( EventCountControls );

		fireEvent.change( screen.getByRole( 'spinbutton', { name: 'Events Per Page' } ), {
			target: { value: '3' },
		} );

		expect( query ).toEqual( { perPage: 3, offset: 0 } );
	} );
} );

describe( 'EventOffsetControls', () => {
	it( 'saves how many events to skip', async () => {
		await renderControl( EventOffsetControls, { postType: 'production', perPage: 5 } );

		const input = screen.getByRole( 'spinbutton', { name: 'Production Offset' } );

		expect( input ).toHaveValue( 0 );
		fireEvent.change( input, { target: { value: '4' } } );
		expect( query ).toEqual( { postType: 'production', perPage: 5, offset: 4 } );
	} );

	it( 'skips none on a block without a query', async () => {
		await renderControl( EventOffsetControls );

		expect( screen.getByRole( 'spinbutton', { name: 'Event Offset' } ) ).toHaveValue( 0 );
	} );
} );

describe( 'EventExcludeControls', () => {
	it( 'leaves out the event being edited, and lists it again', async () => {
		await renderControl( EventExcludeControls, { postType: 'production', perPage: 5 } );

		const toggle = screen.getByRole( 'checkbox', { name: 'Exclude Current Production' } );

		expect( toggle ).not.toBeChecked();
		fireEvent.click( toggle );
		expect( toggle ).toBeChecked();
		expect( query ).toEqual( { postType: 'production', perPage: 5, exclude_current: 7 } );
		expect( mockMarkNotPersistent ).not.toHaveBeenCalled();

		fireEvent.click( toggle );
		expect( toggle ).not.toBeChecked();
		expect( query.exclude_current ).toBe( 0 );
	} );

	it( 'switches a block copied from another event to the event being edited', async () => {
		await renderControl( EventExcludeControls, { perPage: 5, exclude_current: 3 } );

		expect( query ).toEqual( { perPage: 5, exclude_current: 7 } );
		expect( mockMarkNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'checkbox' ) ).toBeChecked();
	} );

	it.each( [
		[ 'already leaves out this event', { exclude_current: 7 } ],
		[ 'leaves out no event', { exclude_current: 0 } ],
		[ 'has no query', undefined ],
	] )( 'changes nothing by itself on a block that %s', async ( description, initialQuery ) => {
		await renderControl( EventExcludeControls, initialQuery );

		expect( setAttributes ).not.toHaveBeenCalled();
		expect( query ).toBe( initialQuery );
	} );

	it.each( [
		[ 'no post', null ],
		[ 'a post without an ID', {} ],
	] )( 'waits while the editor has %s', async ( description, post ) => {
		editPost( post );
		await renderControl( EventExcludeControls, { exclude_current: 3 } );

		expect( screen.getByText( 'Loading…' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
		expect( query.exclude_current ).toBe( 3 );
	} );
} );

describe( 'EventIncludeUnfinishedControls', () => {
	it.each( [
		[ 'upcoming events by default', { gatherpress_event_query: 'upcoming' }, true ],
		[ 'a block without a query', undefined, true ],
		[ 'past events by default', { gatherpress_event_query: 'past' }, false ],
		[ 'upcoming events when turned off', { gatherpress_event_query: 'upcoming', include_unfinished: 0 }, false ],
		[ 'past events when turned on', { gatherpress_event_query: 'past', include_unfinished: 1 }, true ],
	] )( 'shows whether events under way are listed for %s', async ( description, initialQuery, included ) => {
		await renderControl( EventIncludeUnfinishedControls, initialQuery );

		const toggle = screen.getByRole( 'checkbox', { name: 'Include Unfinished Events' } );
		const help = `${ included ? 'Shows' : 'Hides' } Events that have started but are not yet finished.`;

		expect( toggle.checked ).toBe( included );
		expect( screen.getByText( help ) ).toBeInTheDocument();
	} );

	it( 'saves the choice', async () => {
		await renderControl( EventIncludeUnfinishedControls, { postType: 'production' } );

		const toggle = screen.getByRole( 'checkbox', { name: 'Include Unfinished Productions' } );

		fireEvent.click( toggle );
		expect( query ).toEqual( { postType: 'production', include_unfinished: 0 } );

		fireEvent.click( toggle );
		expect( query.include_unfinished ).toBe( 1 );
	} );
} );

describe( 'EventListTypeControls', () => {
	it( 'lists past events latest first and upcoming events soonest first', async () => {
		await renderControl( EventListTypeControls, {
			postType: 'production',
			orderBy: 'datetime',
			order: 'asc',
		} );

		expect( screen.getByRole( 'radiogroup', { name: 'Production List Type' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'radio', { name: 'Upcoming' } ) ).toBeChecked();

		fireEvent.click( screen.getByRole( 'radio', { name: 'Past' } ) );
		expect( query ).toEqual( {
			postType: 'production',
			gatherpress_event_query: 'past',
			include_unfinished: 0,
			orderBy: 'datetime',
			order: 'desc',
		} );

		fireEvent.click( screen.getByRole( 'radio', { name: 'Upcoming' } ) );
		expect( query ).toMatchObject( {
			gatherpress_event_query: 'upcoming',
			include_unfinished: 1,
			order: 'asc',
		} );
	} );

	it( 'keeps the direction chosen for another order', async () => {
		await renderControl( EventListTypeControls, { orderBy: 'title', order: 'asc' } );

		fireEvent.click( screen.getByRole( 'radio', { name: 'Past' } ) );

		expect( query ).toMatchObject( { gatherpress_event_query: 'past', orderBy: 'title', order: 'asc' } );
	} );

	it( 'sets no direction on a block without a query', async () => {
		await renderControl( EventListTypeControls );

		fireEvent.click( screen.getByRole( 'radio', { name: 'Past' } ) );

		expect( query ).toEqual( { gatherpress_event_query: 'past', include_unfinished: 0 } );
	} );
} );

describe( 'EventOrderControls', () => {
	it( 'saves the order and the direction', async () => {
		await renderControl( EventOrderControls, {
			postType: 'production',
			orderBy: 'datetime',
			order: 'asc',
		} );

		const select = screen.getByRole( 'combobox', { name: 'Order Productions by' } );

		expect( select ).toHaveDisplayValue( 'Production Date' );

		fireEvent.change( select, { target: { value: 'title' } } );
		expect( query ).toEqual( { postType: 'production', orderBy: 'title', order: 'asc' } );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Ascending Order' } ) );
		expect( query.order ).toBe( 'desc' );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Descending Order' } ) );
		expect( query.order ).toBe( 'asc' );
	} );

	it( 'offers no direction for a random order', async () => {
		await renderControl( EventOrderControls, { orderBy: 'rand', order: 'asc' } );

		expect( screen.getByRole( 'checkbox', { name: 'Random Order' } ) ).toBeDisabled();
	} );

	it( 'shows on a block without a query', async () => {
		await renderControl( EventOrderControls );

		expect( screen.getByRole( 'combobox', { name: 'Order Events by' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'checkbox', { name: 'Descending Order' } ) ).not.toBeChecked();
	} );
} );

describe( 'ShadowSourceFilterControls', () => {
	const shadowSource = { 'gatherpress-shadow-source': true };

	it( 'limits the list to the venue being edited, and lifts the limit again', async () => {
		editPost( { id: 42, type: 'gatherpress_venue' }, shadowSource );
		await renderControl( ShadowSourceFilterControls, { perPage: 5 } );

		const toggle = screen.getByRole( 'checkbox', { name: 'Filter by Current Venue' } );

		fireEvent.click( toggle );
		expect( query ).toEqual( {
			perPage: 5,
			shadow_filter: 1,
			gatherpress_shadow_source_post_id: 42,
			gatherpress_shadow_source_post_type: 'gatherpress_venue',
		} );

		fireEvent.click( toggle );
		expect( query ).toEqual( {
			perPage: 5,
			shadow_filter: 0,
			gatherpress_shadow_source_post_id: null,
			gatherpress_shadow_source_post_type: null,
		} );
	} );

	it( 'saves no source outside a venue, so the page decides', async () => {
		editPost( { id: 'theme//single', type: 'wp_template' }, {} );
		await renderControl( ShadowSourceFilterControls, undefined, { inTemplateContext: true } );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Filter by Current Venue' } ) );

		expect( query ).toEqual( {
			shadow_filter: 1,
			gatherpress_shadow_source_post_id: null,
			gatherpress_shadow_source_post_type: null,
		} );
	} );

	it( 'changes nothing by itself when the editor knows no post yet', async () => {
		editPost( null );
		await renderControl( ShadowSourceFilterControls, { shadow_filter: 1 } );

		expect( screen.getByRole( 'checkbox' ) ).toBeChecked();
		expect( setAttributes ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'ID', { gatherpress_shadow_source_post_id: 3, gatherpress_shadow_source_post_type: 'gatherpress_venue' } ],
		[ 'type', { gatherpress_shadow_source_post_id: 42, gatherpress_shadow_source_post_type: 'production' } ],
	] )( 'switches a block saved with another source %s to the venue being edited', async ( description, source ) => {
		editPost( { id: 42, type: 'gatherpress_venue' }, shadowSource );
		await renderControl( ShadowSourceFilterControls, { shadow_filter: 1, ...source } );

		expect( query ).toEqual( {
			shadow_filter: 1,
			gatherpress_shadow_source_post_id: 42,
			gatherpress_shadow_source_post_type: 'gatherpress_venue',
		} );
	} );
} );

describe( 'HasEventsFilterControls', () => {
	it( 'is off on a block without a query', async () => {
		await renderControl( HasEventsFilterControls );

		expect( screen.getByRole( 'checkbox', { name: 'Filter by event activity' } ) ).not.toBeChecked();
		expect( screen.queryByRole( 'radio' ) ).not.toBeInTheDocument();
	} );
} );
