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
	repeat: null,
};

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { openModal: jest.fn() } ),
	useSelect: ( callback ) =>
		callback( ( store ) =>
			'gatherpress/email-modal' === store
				? { isSaving: () => false }
				: {
					getEditedPostAttribute: () => editor.status,
					getCurrentPostAttribute: () => editor.repeat,
					isSavingPost: () => false,
					isEditedPostDirty: () => false,
				},
		),
} ) );

jest.mock( '@wordpress/components', () => ( {
	Button: ( { children } ) => <button>{ children }</button>,
} ) );

jest.mock( '@src/helpers/repeat', () => ( { REPEAT_FIELD: 'gatherpress_repeat' } ) );

jest.mock( '@src/helpers/event', () => ( {
	hasEventPast: jest.fn(),
	usePostTypeSupports: () => true,
} ) );

describe( 'NotifyMembersPanel', () => {
	beforeEach( () => {
		editor.status = 'publish';
		editor.repeat = null;
	} );

	it( 'shows and hides as a save changes the schedule, without remounting', () => {
		// A past one-off event.
		hasEventPast.mockReturnValue( true );

		const { rerender } = render( <NotifyMembersPanel /> );

		expect( screen.queryByText( 'Send an event update via email' ) ).not.toBeInTheDocument();

		// A save makes it repeat with dates to come.
		editor.repeat = { pattern: { frequency: 'weekly' }, ended: false };
		hasEventPast.mockReturnValue( false );
		rerender( <NotifyMembersPanel /> );

		expect( screen.getByText( 'Send an event update via email' ) ).toBeInTheDocument();

		// A save stops it repeating, so it goes by its past date again.
		editor.repeat = { pattern: null, ended: false };
		hasEventPast.mockReturnValue( true );
		rerender( <NotifyMembersPanel /> );

		expect( screen.queryByText( 'Send an event update via email' ) ).not.toBeInTheDocument();
	} );
} );
