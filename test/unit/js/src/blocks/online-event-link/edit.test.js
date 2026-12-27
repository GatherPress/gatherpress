/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/online-event-link/edit';

/**
 * The online link each post has, by its type and ID.
 *
 * @since TBD
 * @type {Object<string, string>}
 */
const mockLinks = {
	'gatherpress_event/10': 'https://example.org/event',
	'gatherpress_event/20': 'https://example.org/other',
	'gatherpress_override/55': 'https://example.org/occurrence',
	'post/30': 'https://example.org/post',
};

/**
 * What the editor is editing.
 *
 * @since TBD
 * @type {Object}
 */
let mockEditor;

/**
 * The post types that can be online.
 *
 * @since TBD
 * @type {Object[]}
 */
let mockPostTypes;

jest.mock( '@wordpress/data', () => {
	const select = ( store ) =>
		'core/editor' === store
			? {
				getCurrentPostId: () => mockEditor.postId,
				getCurrentPostType: () => mockEditor.postType,
				getCurrentPostAttribute: () => mockEditor.series,
			}
			: {
				getPostType: ( slug ) => mockPostTypes.find( ( type ) => type.slug === slug ),
				getPostTypes: () => mockPostTypes,
				getEntityRecords: ( kind, type, { include: [ id ] } ) =>
					mockLinks[ `${ type }/${ id }` ] ? [ { id, type, status: 'publish' } ] : [],
				getEditedEntityRecord: ( kind, type, id ) =>
					mockLinks[ `${ type }/${ id }` ]
						? { meta: { gatherpress_online_event_link: mockLinks[ `${ type }/${ id }` ] } }
						: false,
			};

	return { select, useSelect: ( callback ) => callback( select ) };
} );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	RichText: ( { tagName: TagName, href, value, onChange } ) => (
		<>
			<TagName href={ href }>{ value }</TagName>
			<input aria-label="Link text" value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
		</>
	),
	useBlockProps: ( props ) => props,
} ) );

/**
 * The link the block shows.
 *
 * @since TBD
 *
 * @param {Object} context The block's context.
 *
 * @return {string|null} The link's address, or null when the block shows no link.
 */
const linkIn = ( context ) => {
	const { container, unmount } = render(
		<Edit attributes={ { linkText: 'Join' } } setAttributes={ jest.fn() } context={ context } />,
	);
	const link = container.querySelector( 'a' )?.getAttribute( 'href' ) ?? null;

	unmount();

	return link;
};

beforeEach( () => {
	mockEditor = { postId: 1, postType: 'page' };
	mockPostTypes = [
		{ slug: 'page', supports: {} },
		{ slug: 'post', supports: { 'gatherpress-event-date': true } },
		{
			slug: 'gatherpress_event',
			supports: { 'gatherpress-event-date': true, 'gatherpress-online-event': true },
		},
	];
} );

describe( 'Online Event Link block in a list of each occurrence', () => {
	const row = ( override ) => ( {
		postId: 10,
		postType: 'gatherpress_event',
		queryId: 1,
		'gatherpress/occurrence': { post_id: 10, override },
	} );

	it( "shows an occurrence's own link", () => {
		expect( linkIn( row( { meta: { gatherpress_online_event_link: 'https://example.org/date' } } ) ) ).toBe(
			'https://example.org/date',
		);
	} );

	it( 'shows no link for an occurrence whose own link is empty, as for a viewer who may not see it', () => {
		expect( linkIn( row( { meta: { gatherpress_online_event_link: '' } } ) ) ).toBeNull();
	} );

	it( "shows the event's link for an occurrence without one of its own", () => {
		expect( linkIn( row( { title: 'Special night' } ) ) ).toBe( 'https://example.org/event' );
		expect( linkIn( row( null ) ) ).toBe( 'https://example.org/event' );
	} );
} );

describe( 'The event whose link the Online Event Link block shows', () => {
	it( "is a Query Loop row's, on a page and in another event", () => {
		const row = { postId: 20, postType: 'gatherpress_event', queryId: 1 };

		expect( linkIn( row ) ).toBe( 'https://example.org/other' );

		mockEditor = { postId: 10, postType: 'gatherpress_event' };
		expect( linkIn( row ) ).toBe( 'https://example.org/other' );
	} );

	it( 'is the one the Online Event block around it is set to, on a page', () => {
		expect( linkIn( { postId: 20, postType: 'page' } ) ).toBe( 'https://example.org/other' );
	} );

	it( 'is the one being edited, with or without a context', () => {
		mockEditor = { postId: 10, postType: 'gatherpress_event' };

		expect( linkIn( { postId: 10, postType: 'gatherpress_event' } ) ).toBe( 'https://example.org/event' );
		expect( linkIn( undefined ) ).toBe( 'https://example.org/event' );
	} );

	it( 'is the occurrence in its own editor', () => {
		mockEditor = {
			postId: 55,
			postType: 'gatherpress_override',
			series: { id: 10, post_type: 'gatherpress_event', recurrence_id: '20990105T190000' },
		};

		expect( linkIn( { postId: 10, postType: 'gatherpress_event' } ) ).toBe( 'https://example.org/occurrence' );
	} );

	it( "isn't a post that can't be online or doesn't exist", () => {
		expect( linkIn( { postId: 30, postType: 'page' } ) ).toBeNull();
		expect( linkIn( { postId: 404, postType: 'page' } ) ).toBeNull();
		expect( linkIn( { postId: 404, postType: 'gatherpress_event' } ) ).toBeNull();
		expect( linkIn( {} ) ).toBeNull();
	} );

	it( 'is none until the editor knows its post', () => {
		mockEditor = {};

		expect( linkIn( {} ) ).toBeNull();
	} );
} );

it( 'saves the text of the link, and shows a default without one', () => {
	const setAttributes = jest.fn();

	render( <Edit attributes={ { linkText: '' } } setAttributes={ setAttributes } context={ {} } /> );
	expect( screen.getByText( 'Online event' ) ).toBeTruthy();

	fireEvent.change( screen.getByLabelText( 'Link text' ), { target: { value: 'Join us' } } );
	expect( setAttributes ).toHaveBeenCalledWith( { linkText: 'Join us' } );
} );
