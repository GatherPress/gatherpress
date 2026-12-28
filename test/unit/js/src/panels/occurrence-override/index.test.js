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
import { OccurrenceOverridePanel } from '@src/panels/occurrence-override';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () => ( { useDispatch: jest.fn(), useSelect: jest.fn() } ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
// The helpers read the editor's stores as they load.
jest.mock( '@src/helpers/event', () => ( { OVERRIDE_POST_TYPE: 'gatherpress_override' } ) );
jest.mock( '@src/components/EventStatus', () => () => <div>Status control</div> );
jest.mock( '@src/components/OccurrenceDates', () => () => <div>Date controls</div> );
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
 * The occurrence's event, as the editor holds it. Its page is a hash of the test page, which jsdom can go to.
 *
 * @since TBD
 * @type {Object}
 */
const SERIES = {
	id: 10,
	title: 'Weekly Huddle',
	date: 'January 5, 2099 7:00 pm',
	url: 'http://localhost/#this-occurrence',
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
 *
 * @return {void}
 */
const editing = ( { postType = 'gatherpress_override', series = SERIES, status = 'publish' } = {} ) => {
	const select = () => ( {
		getCurrentPostType: () => postType,
		getCurrentPostId: () => 55,
		getCurrentPostAttribute: ( name ) => ( 'status' === name ? status : series ),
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
 * Ask to reset the occurrence, and confirm.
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

describe( 'OccurrenceOverridePanel', () => {
	const clearEntityRecordEdits = jest.fn();

	beforeEach( () => {
		apiFetch.mockReset();
		clearEntityRecordEdits.mockReset();
		useDispatch.mockReturnValue( { clearEntityRecordEdits } );
		editing();
	} );

	it( 'shows nothing outside an occurrence, or for an occurrence without its event', () => {
		editing( { postType: 'gatherpress_event' } );

		expect( render( <OccurrenceOverridePanel /> ).container ).toBeEmptyDOMElement();

		editing( { series: null } );

		expect( render( <OccurrenceOverridePanel /> ).container ).toBeEmptyDOMElement();
	} );

	it( 'names the occurrence and its event, and links to both', () => {
		render( <OccurrenceOverridePanel /> );

		expect( screen.getByRole( 'region', { name: 'Occurrence' } ) ).toHaveTextContent(
			'Editing January 5, 2099 7:00 pm of Weekly Huddle.',
		);
		expect( screen.getByRole( 'link', { name: 'View Occurrence' } ) ).toHaveAttribute( 'href', SERIES.url );
		expect( screen.getByRole( 'link', { name: 'Edit all occurrences' } ) ).toHaveAttribute(
			'href',
			SERIES.edit_link,
		);
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Date controls' ) ).toBeInTheDocument();
	} );

	it( 'shows the event\'s title as text, without entities', () => {
		editing( { series: { ...SERIES, title: 'Tom &amp; Jerry&#8217;s Night' } } );
		render( <OccurrenceOverridePanel /> );

		expect( screen.getByRole( 'region', { name: 'Occurrence' } ) ).toHaveTextContent(
			'Editing January 5, 2099 7:00 pm of Tom & Jerry\u2019s Night.',
		);
	} );

	it( 'says a draft shows the event until it is published', () => {
		editing( { status: 'draft' } );
		render( <OccurrenceOverridePanel /> );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'This occurrence shows the details of the event until you publish' );
	} );

	it( 'names the event by its own post type', () => {
		editing( { series: { ...SERIES, singular_name: 'Production' }, status: 'draft' } );
		render( <OccurrenceOverridePanel /> );

		const panel = screen.getByRole( 'region', { name: 'Occurrence' } );

		expect( panel ).toHaveTextContent( 'Anything left as the production has it keeps following the production.' );
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'This occurrence shows the details of the production until' );
		expect( screen.getByRole( 'link', { name: 'Edit all occurrences' } ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Use the details of the production' } ) );

		expect( screen.getByRole( 'dialog', { name: 'Use the details of the production?' } ) ).toHaveTextContent(
			'and it shows those of the production again.',
		);
		expect( panel ).not.toHaveTextContent( /\bevent\b/i );
	} );

	it( 'calls the post type an event when the occurrence does not name it', () => {
		render( <OccurrenceOverridePanel /> );

		expect( screen.getByRole( 'region', { name: 'Occurrence' } ) ).toHaveTextContent(
			'Anything left as the event has it keeps following the event.',
		);
		expect( screen.getByRole( 'button', { name: 'Use the details of the event' } ) ).toBeInTheDocument();
	} );

	it( 'names the reset dialog for screen readers', () => {
		render( <OccurrenceOverridePanel /> );

		fireEvent.click( resetButton() );

		expect( screen.getByRole( 'dialog', { name: 'Use the details of the event?' } ) ).toBeInTheDocument();
	} );

	it( 'resets nothing when the confirmation is cancelled', () => {
		render( <OccurrenceOverridePanel /> );

		fireEvent.click( resetButton() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( "deletes the occurrence's own details and goes to the occurrence's page", async () => {
		apiFetch.mockResolvedValue( {} );
		render( <OccurrenceOverridePanel /> );

		await confirmReset();

		expect( apiFetch ).toHaveBeenCalledWith( { path: '/wp/v2/gatherpress_override/55?force=true', method: 'DELETE' } );
		expect( clearEntityRecordEdits ).toHaveBeenCalledWith( 'postType', 'gatherpress_override', 55 );
		expect( window.location.href ).toBe( SERIES.url );
	} );

	it( 'says the occurrence was reset, and offers no reset of a deleted occurrence, if the page stays', async () => {
		apiFetch.mockResolvedValue( {} );
		render( <OccurrenceOverridePanel /> );

		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'This occurrence shows the details of the event again.' );
		expect( screen.getByRole( 'note' ) ).toHaveAttribute( 'data-status', 'success' );
		expect( screen.queryByRole( 'button', { name: /^Use the details of the / } ) ).not.toBeInTheDocument();
	} );

	it( 'shows why a reset failed, and offers it again', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'Sorry, you are not allowed to delete this post.' } );
		render( <OccurrenceOverridePanel /> );

		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Sorry, you are not allowed to delete this post.' );
		expect( resetButton() ).toBeEnabled();

		apiFetch.mockRejectedValueOnce( new Error() );
		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The occurrence could not be reset.' );
		expect( resetButton() ).toBeEnabled();
	} );

	it.each( [ null, undefined ] )( 'shows the default message when a reset fails with %s', async ( reason ) => {
		apiFetch.mockRejectedValueOnce( reason );
		render( <OccurrenceOverridePanel /> );

		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The occurrence could not be reset.' );
		expect( resetButton() ).toBeEnabled();
		expect( clearEntityRecordEdits ).not.toHaveBeenCalled();
	} );

	it( 'disables the reset while it runs, and keeps it focusable', async () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		render( <OccurrenceOverridePanel /> );

		await confirmReset();

		expect( resetButton() ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( resetButton() ).toBeEnabled();

		fireEvent.click( resetButton() );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps focus on the reset button when a reset fails', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'Sorry, you are not allowed to delete this post.' } );
		render( <OccurrenceOverridePanel /> );

		resetButton().focus();
		await confirmReset();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Sorry, you are not allowed to delete this post.' );
		expect( resetButton() ).toHaveFocus();
	} );
} );
