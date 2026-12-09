import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { addQueryArgs } from '@wordpress/url';
import { getSettings } from '@wordpress/date';
import { store as coreStore } from '@wordpress/core-data';

import {
	buildTaxQueryArgs,
	expandEventDates,
	getPostsPerPage,
} from '../utils/calendar-utils';

const EMPTY_ARRAY = [];

/**
 * Hook to fetch posts and site settings for calendar rendering.
 *
 * @since TBD Gives a repeating event an entry for each of its dates.
 *
 * @param {Object|null} query         Query Loop configuration.
 * @param {Object}      dateQuery     Date query parameters.
 * @param {boolean}     showScheduled Whether to include scheduled posts.
 *
 * @return {Object} Object containing:
 *   - {Array} posts - Array of post objects
 *   - {number} startOfWeek - Start of week setting
 */
export function useCalendarData( query, dateQuery, showScheduled = false ) {
	const data = useSelect(
		( select ) => {
			if ( ! query ) {
				return { posts: [], startOfWeek: 0, datesPath: null };
			}

			const { getEntityRecords, getTaxonomies } = select( coreStore );

			// Create a clean query object.
			const cleanQuery = { ...query };

			// Build REST API query arguments.
			const queryArgs = {
				per_page: getPostsPerPage(),
				_embed: 'wp:term',
			};

			// The REST API returns only published posts unless a status is given.
			if ( showScheduled ) {
				queryArgs.status = [ 'publish', 'future' ];
			}

			if ( dateQuery && dateQuery.startDate && dateQuery.endDate ) {
				queryArgs.gatherpress_calendar_query = true;
				queryArgs.start_date = dateQuery.startDate;
				queryArgs.end_date = dateQuery.endDate;
			}

			// Forward shadow source filter parameters to scope events by source.
			if ( cleanQuery.shadow_filter ) {
				queryArgs.shadow_filter = cleanQuery.shadow_filter;
			}
			if ( cleanQuery.gatherpress_shadow_source_post_id ) {
				queryArgs.gatherpress_shadow_source_post_id =
					cleanQuery.gatherpress_shadow_source_post_id;
			}
			if ( cleanQuery.gatherpress_shadow_source_post_type ) {
				queryArgs.gatherpress_shadow_source_post_type =
					cleanQuery.gatherpress_shadow_source_post_type;
			}

			// Add the taxonomy filters by their REST names, as core's Post Template does.
			if ( cleanQuery.taxQuery ) {
				Object.assign(
					queryArgs,
					buildTaxQueryArgs(
						cleanQuery.taxQuery,
						getTaxonomies( {
							type: query?.postType || 'post',
							per_page: -1,
							context: 'view',
						} ) ?? EMPTY_ARRAY,
					),
				);
			}

			// Add author query if present.
			if ( cleanQuery.author ) {
				queryArgs.author = cleanQuery.author;
			}

			// Add search query if present.
			if ( cleanQuery.search ) {
				queryArgs.search = cleanQuery.search;
			}

			if ( cleanQuery.orderBy ) {
				queryArgs.orderBy = cleanQuery.orderBy;
			}
			if ( cleanQuery.order ) {
				queryArgs.order = cleanQuery.order;
			}

			// Get site settings for start_of_week.
			const dateSettings = getSettings();
			const weekStartsOn = dateSettings?.l10n.startOfWeek || 0;

			const records = getEntityRecords(
				'postType',
				query?.postType || 'post',
				queryArgs,
			);
			const postType = select( coreStore ).getPostType( query?.postType || 'post' );

			const { _embed: embed, ...datesArgs } = queryArgs;

			// The dates depend on the range, so they come apart from the records the editor stores per post.
			const datesPath =
				queryArgs.gatherpress_calendar_query && postType?.supports?.[ 'gatherpress-event-date' ]
					? addQueryArgs( `/${ postType.rest_namespace ?? 'wp/v2' }/${ postType.rest_base }`, {
						...datesArgs,
						_fields: 'id,gatherpress_dates',
					} )
					: null;

			return {
				posts: records ?? EMPTY_ARRAY,
				startOfWeek: weekStartsOn,
				datesPath,
			};
		},
		[ query, dateQuery, showScheduled ],
	);
	const { datesPath } = data;
	const [ fetched, setFetched ] = useState( { path: null, dates: null } );

	useEffect( () => {
		if ( ! datesPath ) {
			return;
		}

		let current = true;

		apiFetch( { path: datesPath } )
			.then( ( records ) =>
				Object.fromEntries( records.map( ( record ) => [ record.id, record.gatherpress_dates ] ) ),
			)
			.catch( () => ( {} ) )
			.then( ( dates ) => current && setFetched( { path: datesPath, dates } ) );

		return () => {
			current = false;
		};
	}, [ datesPath ] );

	const dates = fetched.path === datesPath ? fetched.dates : null;
	const posts = useMemo( () => expandEventDates( data.posts, dates ), [ data.posts, dates ] );

	return { posts, startOfWeek: data.startOfWeek };
}
