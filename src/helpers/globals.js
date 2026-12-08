/**
 * Builds trusted HTML as elements, leaving out `<script>` elements and
 * `on*` event handler attributes. **Not a general-purpose HTML sanitizer.**
 *
 * The HTML is parsed in an inert template and returned as a fragment, ready
 * to put in place with `before()`, `append()` or `replaceWith()`, so nothing
 * is assigned to `innerHTML` on the page.
 *
 * What it does not remove: `javascript:` and `data:` URLs, `<iframe>`,
 * `<object>`, `<embed>`, `<form>` and `<style>` elements, and `srcdoc`,
 * `formaction` and `style` attributes all come through. Use it only on HTML
 * that is already trusted, such as the output of GatherPress's own REST
 * endpoints. For untrusted HTML reach for DOMPurify or equivalent.
 *
 * @since 0.37.1
 *
 * @param {string} html Raw HTML string.
 *
 * @return {DocumentFragment} The HTML as elements, without scripts or event handler attributes.
 */
export function buildTrustedHtml( html ) {
	// A template parses its HTML as content, so leading elements such as
	// `<style>` stay with it rather than moving to a document head, and
	// nothing in it runs or loads.
	const template = document.createElement( 'template' );

	template.innerHTML = html;

	const { content } = template;

	content.querySelectorAll( 'script' ).forEach( ( script ) => script.remove() );
	content.querySelectorAll( '*' ).forEach( ( element ) => {
		Array.from( element.attributes ).forEach( ( { name } ) => {
			if ( name.startsWith( 'on' ) ) {
				element.removeAttribute( name );
			}
		} );
	} );

	return content;
}

/**
 * Converts a snake_case string to camelCase.
 *
 * This function transforms a string in snake_case format into camelCase format by
 * removing underscores and capitalizing the first letter of each subsequent word.
 *
 * @since 0.27.0
 *
 * @param {string} snakeCaseString The snake_case string to be converted.
 *
 * @return {string} The converted string in camelCase format.
 *
 * @example
 * // Converts "not_attending" to "notAttending"
 * const camelCaseString = toCamelCase("not_attending");
 * console.log(camelCaseString); // Outputs: "notAttending"
 */
export function toCamelCase( snakeCaseString ) {
	// First replace consecutive underscores with a single one.
	const normalized = snakeCaseString.replaceAll( /__+/g, '_' );

	// Then do the camelCase conversion with a simpler regex.
	return normalized.replaceAll( /_([a-zA-Z])/g, ( _, letter ) =>
		letter.toUpperCase(),
	);
}

/**
 * Get a URL parameter value by name.
 *
 * @since 0.27.0
 *
 * @param {string} name The parameter name to retrieve.
 *
 * @return {string|null} The parameter value or null if not found.
 */
export function getUrlParam( name ) {
	const urlParams = new URLSearchParams( location.search );

	return urlParams.get( name );
}
