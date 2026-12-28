/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { initSendEmail } from '@src/helpers/send-email';

jest.mock( '@src/helpers/send-email', () => ( { initSendEmail: jest.fn() } ) );

it( 'starts the send form on the Email page', () => {
	require( '@src/email' );

	expect( initSendEmail ).toHaveBeenCalledTimes( 1 );
} );
