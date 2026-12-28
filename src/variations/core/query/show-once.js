/**
 * Whether an Event Query shows each repeating event once rather than once for each occurrence.
 *
 * It does when its Show Repeating Events Once setting is on, which saves
 * `gatherpress_event_per_occurrence` as `0`. A pattern or hand-written block can
 * save it as false or "0", which the server reads as on too.
 *
 * @since TBD
 *
 * @param {Object|undefined} query The Event Query's `query` attribute, or its Post Template's `query` context.
 *
 * @return {boolean} True for a row per event.
 */
export function showsEachEventOnce( query ) {
	return [ 0, '0', false ].includes( query?.gatherpress_event_per_occurrence );
}
