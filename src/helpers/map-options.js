/**
 * Internal dependencies
 */
import { getConfig } from './config';

/**
 * The shape of a map without its own, as the server sends it from `Options::DEFAULT_ASPECT_RATIO`.
 *
 * @since TBD
 *
 * @return {string} The aspect ratio.
 */
export const defaultAspectRatio = () => getConfig( 'mapDefaultAspectRatio', '2/1' );

/**
 * The height, in pixels, of a map without its own, as the server sends it from `Options::DEFAULT_HEIGHT`.
 *
 * @since TBD
 *
 * @return {number} The height.
 */
export const defaultHeight = () => getConfig( 'mapDefaultHeight', 300 );

/**
 * How a static map's image fills its space by default, as the server sends it from `Options::DEFAULT_SCALE`.
 *
 * @since TBD
 *
 * @return {string} One of `scaleOptions()`.
 */
export const defaultScale = () => getConfig( 'mapDefaultScale', 'cover' );

/**
 * The type of a map without its own, as the server sends it from `Options::DEFAULT_MAP_TYPE`.
 *
 * @since TBD
 *
 * @return {string} The map type's slug.
 */
export const defaultMapType = () => getConfig( 'mapDefaultType', 'roadmap' );

/**
 * The ways a static map's image can fill its space, as the server sends them from `Options::SCALE_OPTIONS`.
 *
 * @since TBD
 *
 * @return {string[]} The `object-fit` keywords.
 */
export const scaleOptions = () => getConfig( 'mapScaleOptions', [ 'cover', 'contain', 'fill' ] );

/**
 * The heights a map can have, in pixels, as the server sends them from `Map::HEIGHT_MIN` and `Map::HEIGHT_MAX`.
 *
 * @since TBD
 *
 * @return {{min: number, max: number}} The limits.
 */
export const heightRange = () => getConfig( 'mapHeightRange', { min: 100, max: 4000 } );

/**
 * The widths a map can have, in pixels, as the server sends them from `Map::WIDTH_MIN` and `Map::WIDTH_MAX`.
 *
 * @since TBD
 *
 * @return {{min: number, max: number}} The limits.
 */
export const widthRange = () => getConfig( 'mapWidthRange', { min: 100, max: 4000 } );

/**
 * The zoom levels a map can have, as the server sends them from `Options::ZOOM_MIN` and `Options::ZOOM_MAX`.
 *
 * @since TBD
 *
 * @return {{min: number, max: number}} The limits.
 */
export const zoomRange = () => getConfig( 'mapZoomRange', { min: 1, max: 20 } );

/**
 * Keeps a number within limits.
 *
 * @since TBD
 *
 * @param {number} value     The number.
 * @param {Object} range     The limits.
 * @param {number} range.min The smallest.
 * @param {number} range.max The largest.
 *
 * @return {number} The number, or the limit it passed.
 */
export const clamp = ( value, { min, max } ) => Math.max( min, Math.min( max, value ) );
