/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import NotifyMembersPanel from '@src/panels/event-settings/notify-members';
import { hasEventPast } from '@src/helpers/event';

const editor = {
	status: 'publish',
};

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { openModal: jest.fn() } ),
	useSelect: ( callback ) =>
		callback( ( store ) =>
			'gatherpress/email-modal' === store
				? { isSaving: () => false }
				: {
					getEditedPostAttribute: () => editor.status,
					isSavingPost: () => false,
					isEditedPostDirty: () => false,
				},
		),
} ) );

jest.mock( '@wordpress/components', () => ( {
	Button: ( { children } ) => <button>{ children }</button>,
} ) );

jest.mock( '@src/helpers/event', () => ( {
	hasEventPast: jest.fn(),
	usePostTypeSupports: () => true,
} ) );

describe( 'NotifyMembersPanel', () => {
	beforeEach( () => {
		editor.status = 'publish';
	} );

	it( 'shows and hides as the event starts or stops counting as past, without remounting', () => {
		// A past one-off event.
		hasEventPast.mockReturnValue( true );

		const { rerender } = render( <NotifyMembersPanel /> );

		expect( screen.queryByText( 'Send an event update via email' ) ).not.toBeInTheDocument();

		// A save makes it repeat with occurrences to come.
		hasEventPast.mockReturnValue( false );
		rerender( <NotifyMembersPanel /> );

		expect( screen.getByText( 'Send an event update via email' ) ).toBeInTheDocument();

		// A save stops it repeating, so it goes by its past occurrence again.
		hasEventPast.mockReturnValue( true );
		rerender( <NotifyMembersPanel /> );

		expect( screen.queryByText( 'Send an event update via email' ) ).not.toBeInTheDocument();
	} );
} );
