/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { DateOverridePanel } from '@src/panels/date-override';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () => ( { useDispatch: jest.fn(), useSelect: jest.fn() } ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
// The helpers read the editor's stores as they load.
jest.mock( '@src/helpers/event', () => ( { DATE_POST_TYPE: 'gatherpress_date' } ) );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );
jest.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { title, children } ) => <section aria-label={ title }>{ children }</section>,
} ) );
jest.mock( '@wordpress/components', () => {
	const { useLayoutEffect, useRef } = jest.requireActual( 'react' );

	// Takes focus when it opens and gives it back to what had it when it closes, as the real dialog does.
	const ConfirmDialog = ( { isOpen, onConfirm, onCancel, contentLabel, confirmButtonText, children } ) => {
		const opener = useRef( null );
		const dialog = useRef( null );

		useLayoutEffect( () => {
			if ( isOpen ) {
				opener.current = opener.current ?? globalThis.document.activeElement;
				dialog.current?.focus();
				return;
			}

			opener.current?.focus();
			opener.current = null;
		}, [ isOpen ] );

		return isOpen ? (
			<div role="dialog" aria-label={ contentLabel } tabIndex={ -1 } ref={ dialog }>
				{ children }
				<button type="button" onClick={ onConfirm }>
					{ confirmButtonText }
				</button>
				<button type="button" onClick={ onCancel }>
					Cancel
				</button>
			</div>
		) : null;
	};

	return {
		// Disabled as the real button is: natively, or with `aria-disabled` and clicks ignored,
		// so it can keep focus, when `accessibleWhenDisabled` is set.
		Button: ( { children, href, onClick, disabled, accessibleWhenDisabled } ) => {
			if ( href ) {
				return <a href={ href }>{ children }</a>;
			}

			const focusable = disabled && accessibleWhenDisabled;

			return (
				<button
					type="button"
					onClick={ focusable ? undefined : onClick }
					disabled={ disabled && ! accessibleWhenDisabled }
					aria-disabled={ focusable || undefined }
				>
					{ children }
				</button>
			);
		},
		ExternalLink: ( { children, href } ) => <a href={ href }>{ children }</a>,
		Notice: ( { children, status } ) => <div role="note" data-status={ status }>{ children }</div>,
		__experimentalConfirmDialog: ConfirmDialog,
		__experimentalVStack: ( { children } ) => <div>{ children }</div>,
	};
} );

/**
 * The date's event, as the editor holds it. Its page is a hash of the test page, which jsdom can go to.
 *
 * @since TBD
 * @type {Object}
 */
const SERIES = {
	id: 10,
	title: 'Weekly Huddle',
	date: 'January 5, 2099 7:00 pm',
	url: 'http://localhost/#this-date',
	edit_link: 'https://example.org/wp-admin/post.php?post=10&action=edit',
};

/**
 * Have the editor hold a post.
 *
 * @since TBD
 *
 * @param {Object} post          The post.
 * @param {string} post.postType Its post type.
 * @param {Object} post.series   Its event, as `gatherpress_series`.
 * @param {string} post.status   Its status.
 * @param {number} post.imageId  The featured image picked in the editor.
 *
 * @return {void}
 */
const editing = ( { postType = 'gatherpress_date', series = SERIES, status = 'publish', imageId } = {} ) => {
	const select = () => ( {
		getCurrentPostType: () => postType,
		getCurrentPostId: () => 55,
		getCurrentPostAttribute: ( name ) => ( 'status' === name ? status : series ),
		getEditedPostAttribute: () => imageId,
	} );

	useSelect.mockImplementation( ( callback ) => callback( select ) );
};

/**
 * The reset button.
 *
 * @since TBD
 *
 * @return {HTMLElement} The button.
 */
const resetButton = () => screen.getByRole( 'button', { name: /^Use the details of the / } );

/**
 * Ask to reset the date, and confirm.
 *
 * @since TBD
 *
 * @return {Promise<void>} Once the request has settled.
 */
const confirmReset = async () => {
	fireEvent.click( resetButton() );
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Reset' } ) );
	} );
};

describe( 'DateOverridePanel', () => {
	const clearEntityRecordEdits = jest.fn();
	const editPost = jest.fn();
	const WITH_IMAGE = { ...SERIES, featured_media: 42 };
	const imageButton = () => screen.queryByRole( 'button', { name: 'Use the featured image of the event' } );

	beforeEach( () => {
		apiFetch.mockReset();
		clearEntityRecordEdits.mockReset();
		editPost.mockReset();
		useDispatch.mockReturnValue( { clearEntityRecordEdits, editPost } );
		editing();
	} );

	it( 'shows nothing outside a date, or for a date without its event', () => {
		editing( { postType: 'gatherpress_event' } );

		expect( render( <DateOverridePanel /> ).container ).toBeEmptyDOMElement();

		editing( { series: null } );

		expect( render( <DateOverridePanel /> ).container ).toBeEmptyDOMElement();
	} );

	it( 'names the date and its event, and links to both', () => {
		render( <DateOverridePanel /> );

		expect( screen.getByRole( 'region', { name: 'This date' } ) ).toHaveTextContent(
			'Editing January 5, 2099 7:00 pm of Weekly Huddle.',
		);
		expect( screen.getByRole( 'link', { name: 'View this date' } ) ).toHaveAttribute( 'href', SERIES.url );
		expect( screen.getByRole( 'link', { name: 'Edit all dates of this event' } ) ).toHaveAttribute(
			'href',
			SERIES.edit_link,
		);
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );

	it( 'shows the event\'s title as text, without entities', () => {
		editing( { series: { ...SERIES, title: 'Tom &amp; Jerry&#8217;s Night' } } );
		render( <DateOverridePanel /> );

		expect( screen.getByRole( 'region', { name: 'This date' } ) ).toHaveTextContent(
			'Editing January 5, 2099 7:00 pm of Tom & Jerry\u2019s Night.',
		);
	} );

	it( 'says a draft shows the event until it is published', () => {
		editing( { status: 'draft' } );
		render( <DateOverridePanel /> );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'This date shows the details of the event until you publish' );
	} );

	it( 'names the event by its own post type', () => {
		editing( { series: { ...SERIES, singular_name: 'Production' }, status: 'draft' } );
		render( <DateOverridePanel /> );

		const panel = screen.getByRole( 'region', { name: 'This date' } );

		expect( panel ).toHaveTextContent( 'Anything left as the production has it keeps following the production.' );
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'This date shows the details of the production until' );
		expect( screen.getByRole( 'link', { name: 'Edit all dates of this production' } ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Use the details of the production' } ) );

		expect( screen.getByRole( 'dialog', { name: 'Use the details of the production?' } ) ).toHaveTextContent(
			'and it shows those of the production again.',
		);
		expect( panel ).not.toHaveTextContent( /\bevent\b/i );
	} );

	it( 'calls the post type an event when the date does not name it', () => {
		render( <DateOverridePanel /> );

		expect( screen.getByRole( 'region', { name: 'This date' } ) ).toHaveTextContent(
			'Anything left as the event has it keeps following the event.',
		);
		expect( screen.getByRole( 'button', { name: 'Use the details of the event' } ) ).toBeInTheDocument();
	} );

	it.each( [
		[ 'removed the image', 0 ],
		[ 'has its own image', 7 ],
	] )( "brings back the event's image on a date that %s, and keeps focus on the button", ( _, imageId ) => {
		editing( { series: WITH_IMAGE, imageId } );

		const { rerender } = render( <DateOverridePanel /> );

		imageButton().focus();
		fireEvent.click( imageButton() );

		expect( editPost ).toHaveBeenCalledWith( { featured_media: 42 } );

		editing( { series: WITH_IMAGE, imageId: 42 } );
		rerender( <DateOverridePanel /> );

		expect( imageButton() ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( imageButton() ).toHaveFocus();
	} );

	it.each( [
		[ "the date shows the event's image", { series: WITH_IMAGE, imageId: 42 } ],
		[ 'the event has no image', { series: { ...SERIES, featured_media: 0 }, imageId: 7 } ],
		[ 'the theme has no featured images', { series: WITH_IMAGE } ],
	] )( "does not offer the event's image when %s", ( _, post ) => {
		editing( post );
		render( <DateOverridePanel /> );

		expect( imageButton() ).toBeNull();
	} );

	it( "does not offer the event's image once the date is reset", async () => {
		apiFetch.mockResolvedValue( {} );
		editing( { series: WITH_IMAGE, imageId: 0 } );
		render( <DateOverridePanel /> );

		expect( imageButton() ).toBeInTheDocument();

		await confirmReset();

		expect( imageButton() ).toBeNull();
	} );

	it( 'names the reset dialog for screen readers', () => {
		render( <DateOverridePanel /> );

		fireEvent.click( resetButton() );

		expect( screen.getByRole( 'dialog', { name: 'Use the details of the event?' } ) ).toBeInTheDocument();
	} );

	it( 'resets nothing when the confirmation is cancelled', () => {
		render( <DateOverridePanel /> );

		fireEvent.click( resetButton() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( "deletes the date's own details and goes to the date's page", async () => {
		apiFetch.mockResolvedValue( {} );
		render( <DateOverridePanel /> );

		await confirmReset();

		expect( apiFetch ).toHaveBeenCalledWith( { path: '/wp/v2/gatherpress_date/55?force=true', method: 'DELETE' } );
		expect( clearEntityRecordEdits ).toHaveBeenCalledWith( 'postType', 'gatherpress_date', 55 );
		expect( window.location.href ).toBe( SERIES.url );
	} );

	it( 'says the date was reset, and offers no reset of a deleted date, if the page stays', async () => {
		apiFetch.mockResolvedValue( {} );
		render( <DateOverridePanel /> );

		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'This date shows the details of the event again.' );
		expect( screen.getByRole( 'note' ) ).toHaveAttribute( 'data-status', 'success' );
		expect( screen.queryByRole( 'button', { name: /^Use the details of the / } ) ).not.toBeInTheDocument();
	} );

	it( 'shows why a reset failed, and offers it again', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'Sorry, you are not allowed to delete this post.' } );
		render( <DateOverridePanel /> );

		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Sorry, you are not allowed to delete this post.' );
		expect( resetButton() ).toBeEnabled();

		apiFetch.mockRejectedValueOnce( new Error() );
		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The date could not be reset.' );
		expect( resetButton() ).toBeEnabled();
	} );

	it.each( [ null, undefined ] )( 'shows the default message when a reset fails with %s', async ( reason ) => {
		apiFetch.mockRejectedValueOnce( reason );
		render( <DateOverridePanel /> );

		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The date could not be reset.' );
		expect( resetButton() ).toBeEnabled();
		expect( clearEntityRecordEdits ).not.toHaveBeenCalled();
	} );

	it( 'disables the reset while it runs, and keeps it focusable', async () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		render( <DateOverridePanel /> );

		await confirmReset();

		expect( resetButton() ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( resetButton() ).toBeEnabled();

		fireEvent.click( resetButton() );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps focus on the reset button when a reset fails', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'Sorry, you are not allowed to delete this post.' } );
		render( <DateOverridePanel /> );

		resetButton().focus();
		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Sorry, you are not allowed to delete this post.' );
		expect( resetButton() ).toHaveFocus();
	} );
} );
