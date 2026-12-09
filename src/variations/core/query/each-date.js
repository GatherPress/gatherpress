/**
 * Whether an Event Query lists its repeating events once for each date.
 *
 * It does only when its List Each Date setting is on. A block without the
 * setting, including one saved before it existed, lists each event once, as
 * `Event_Query` does on the site.
 *
 * @since TBD
 *
 * @param {Object|undefined} query The Event Query's `query` attribute, or its Post Template's `query` context.
 *
 * @return {boolean} True for a row per date.
 */
export function listsEachDate( query ) {
	// A pattern or hand-written block can save it as true or "1", which the server reads as on too.
	return [ 1, '1', true ].includes( query?.gatherpress_occurrences );
}
