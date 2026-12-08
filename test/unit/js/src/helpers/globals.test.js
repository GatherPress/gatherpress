/**
 * External dependencies
 */
import { describe, expect, it, beforeEach, afterEach } from '@jest/globals';

/**
 * Internal dependencies
 */
import {
	toCamelCase,
	buildTrustedHtml,
	getUrlParam,
} from '@src/helpers/globals';

describe( 'buildTrustedHtml', () => {
	/**
	 * Serializes what `buildTrustedHtml()` returns.
	 *
	 * @since 0.37.1
	 *
	 * @param {string} html Raw HTML string.
	 *
	 * @return {string} The built elements as HTML.
	 */
	function built( html ) {
		const container = document.createElement( 'div' );
		container.append( buildTrustedHtml( html ) );

		return container.innerHTML;
	}

	it( 'returns a fragment', () => {
		expect( buildTrustedHtml( '<p>Ada</p>' ) ).toBeInstanceOf( DocumentFragment );
	} );

	it( 'keeps the markup', () => {
		const html =
			'<div class="response" data-id="rsvp-1"><a href="https://example.test/">Ada</a></div>' +
			'<div class="response" data-id="rsvp-2"><span>Grace</span></div>';

		expect( built( html ) ).toBe( html );
	} );

	it( 'leaves out scripts and event handler attributes', () => {
		expect(
			built(
				'<div data-id="rsvp-1" onclick="track()"><span onmouseover="track()">Ada</span></div><script>track()</script>',
			),
		).toBe( '<div data-id="rsvp-1"><span>Ada</span></div>' );
	} );

	it( 'keeps leading style and link elements', () => {
		const html =
			'<style>.response{color:red}</style><link rel="stylesheet" href="https://example.test/a.css"><div class="response">Ada</div>';

		expect( built( html ) ).toBe( html );
	} );

	it( 'builds nothing from empty input', () => {
		expect( buildTrustedHtml( '' ).childNodes ).toHaveLength( 0 );
	} );

	it( 'does NOT strip javascript: URLs', () => {
		expect( built( '<a href="javascript:alert(1)">x</a>' ) ).toContain(
			'href="javascript:alert(1)"',
		);
	} );

	// The following cases lock in what the helper is INTENTIONALLY NOT
	// doing. If any of them flips to "stripped", that's a behavior change
	// that needs deliberate review and a docblock update, not a quiet
	// improvement.

	it( 'does NOT strip data: URIs with executable payloads', () => {
		expect(
			built( '<iframe src="data:text/html,<script>alert(1)</script>"></iframe>' ),
		).toContain( 'data:text/html' );
	} );

	it( 'does NOT strip iframe / object / embed elements', () => {
		const html = built(
			'<iframe src="https://evil.test"></iframe><object data="x"></object><embed src="y">',
		);

		expect( html ).toContain( '<iframe' );
		expect( html ).toContain( '<object' );
		expect( html ).toContain( '<embed' );
	} );

	it( 'does NOT strip srcdoc / formaction attributes', () => {
		const html = built(
			'<iframe srcdoc="<script>alert(1)</script>"></iframe>' +
				'<button formaction="javascript:alert(1)">x</button>',
		);

		expect( html ).toContain( 'srcdoc' );
		expect( html ).toContain( 'formaction' );
	} );

	it( 'does NOT strip inline style attributes', () => {
		expect(
			built( '<div style="background:url(javascript:alert(1))">x</div>' ),
		).toContain( 'style=' );
	} );
} );

/**
 * Coverage for toCamelCase.
 */
describe( 'toCamelCase', () => {
	it( 'converts a simple snake_case string to camelCase', () => {
		expect( toCamelCase( 'hello_world' ) ).toBe( 'helloWorld' );
	} );

	it( 'converts a multi-word snake_case string to camelCase', () => {
		expect( toCamelCase( 'not_attending_the_event' ) ).toBe(
			'notAttendingTheEvent',
		);
	} );

	it( 'handles strings that are already camelCase', () => {
		expect( toCamelCase( 'helloWorld' ) ).toBe( 'helloWorld' );
	} );

	it( 'handles single word strings without underscores', () => {
		expect( toCamelCase( 'hello' ) ).toBe( 'hello' );
	} );

	it( 'handles empty strings', () => {
		expect( toCamelCase( '' ) ).toBe( '' );
	} );

	it( 'handles strings with consecutive underscores', () => {
		expect( toCamelCase( 'hello__world' ) ).toBe( 'helloWorld' );
	} );

	it( 'handles strings with three or more consecutive underscores', () => {
		expect( toCamelCase( 'hello___world' ) ).toBe( 'helloWorld' );
	} );

	it( 'preserves uppercase letters after underscores', () => {
		expect( toCamelCase( 'hello_World' ) ).toBe( 'helloWorld' );
	} );

	it( 'handles uppercase letters in the middle of words', () => {
		expect( toCamelCase( 'heLLo_world' ) ).toBe( 'heLLoWorld' );
	} );
} );

/**
 * Coverage for getUrlParam.
 */
describe( 'getUrlParam', () => {
	let OriginalURLSearchParams;

	beforeEach( () => {
		OriginalURLSearchParams = global.URLSearchParams;
	} );

	afterEach( () => {
		global.URLSearchParams = OriginalURLSearchParams;
	} );

	/**
	 * Helper to mock URLSearchParams for a given search string.
	 *
	 * @param {string} search - The search string to mock.
	 */
	function mockLocationSearch( search ) {
		global.URLSearchParams = class extends OriginalURLSearchParams {
			constructor() {
				super( search );
			}
		};
	}

	it( 'returns parameter value when parameter exists', () => {
		mockLocationSearch( '?foo=bar&baz=qux' );

		expect( getUrlParam( 'foo' ) ).toBe( 'bar' );
		expect( getUrlParam( 'baz' ) ).toBe( 'qux' );
	} );

	it( 'returns null when parameter does not exist', () => {
		mockLocationSearch( '?foo=bar' );

		expect( getUrlParam( 'missing' ) ).toBeNull();
	} );

	it( 'handles empty query string', () => {
		mockLocationSearch( '' );

		expect( getUrlParam( 'anything' ) ).toBeNull();
	} );

	it( 'handles URL-encoded values', () => {
		mockLocationSearch( '?message=hello%20world' );

		expect( getUrlParam( 'message' ) ).toBe( 'hello world' );
	} );

	it( 'handles parameters with no value', () => {
		mockLocationSearch( '?flag' );

		expect( getUrlParam( 'flag' ) ).toBe( '' );
	} );

	it( 'handles multiple parameters with same name', () => {
		mockLocationSearch( '?tag=react&tag=wordpress' );

		// URLSearchParams.get() returns the first value.
		expect( getUrlParam( 'tag' ) ).toBe( 'react' );
	} );

	it( 'handles parameters with special characters', () => {
		mockLocationSearch(
			'?email=test%40example.com&path=%2Fhome%2Fuser',
		);

		expect( getUrlParam( 'email' ) ).toBe( 'test@example.com' );
		expect( getUrlParam( 'path' ) ).toBe( '/home/user' );
	} );
} );
