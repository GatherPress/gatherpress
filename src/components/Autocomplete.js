/**
 * WordPress dependencies
 */
import { FormTokenField } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * What the field keeps of a post, a user or an earlier choice, with its name as people read it.
 *
 * REST sends a title with characters such as `&` encoded, and the field shows text.
 *
 * @since TBD
 *
 * @param {Object} item A post, a user or an earlier choice.
 *
 * @return {{id: number, slug: string, value: string}} The choice.
 */
const toChoice = ( item ) => ( {
	id: item.id,
	slug: item.slug,
	value: decodeEntities( item.title?.rendered || item.name || item.value ),
} );

/**
 * Autocomplete component for GatherPress.
 *
 * This component renders an autocomplete field for selecting posts or other entities.
 * It uses a FormTokenField for the input, allowing users to select multiple items.
 * The selected items are stored in a hidden input field as JSON data.
 *
 * @since 0.27.0
 *
 * @param {Object}  props                    - Component props.
 * @param {Object}  props.attrs              - Attributes for configuring the Autocomplete field.
 * @param {string}  props.attrs.name         - The name attribute for the input field.
 * @param {string}  props.attrs.option       - The option attribute for identifying the field.
 * @param {string}  props.attrs.value        - The value of the Autocomplete field.
 * @param {Object}  props.attrs.fieldOptions - Additional options for configuring the field.
 * @param {boolean} props.attrs.disabled     - Whether the network sets the value for this site.
 *
 * @return {JSX.Element} The rendered React component.
 */
const Autocomplete = ( props ) => {
	const { name, option, value, fieldOptions, disabled } = props.attrs;
	const showHowTo = 1 !== fieldOptions.limit;
	const [ choices, setChoices ] = useState( () => JSON.parse( value ).map( toChoice ) );
	const { contentList } = useSelect(
		( select ) => {
			const { getEntityRecords } = select( coreStore );
			const entityType =
				'user' === fieldOptions.type ? 'root' : 'postType';
			const kind = fieldOptions.type || 'post';
			return {
				contentList: getEntityRecords( entityType, kind, {
					per_page: -1,
					context: 'view',
				} ),
			};
		},
		[ fieldOptions.type ],
	);

	// By name, without posts that have none.
	const suggestions = new Map(
		( contentList ?? [] )
			.map( toChoice )
			.filter( ( choice ) => choice.value )
			.map( ( choice ) => [ choice.value, choice ] ),
	);

	/**
	 * Keep the choices, unless one was typed that matches nothing.
	 *
	 * @param {Array<Object|string>} tokens The choices so far, and the text of a new one.
	 *
	 * @return {void}
	 */
	const updateChoices = ( tokens ) => {
		const updated = tokens.map( ( token ) => ( 'string' === typeof token ? suggestions.get( token ) : token ) );

		if ( updated.every( Boolean ) ) {
			setChoices( updated );
		}
	};

	return (
		<>
			<FormTokenField
				__next40pxDefaultSize
				key={ option }
				label={ fieldOptions.label || __( 'Select Posts', 'gatherpress' ) }
				name={ name }
				value={ choices }
				suggestions={ [ ...suggestions.keys() ] }
				onChange={ updateChoices }
				disabled={ disabled }
				maxSuggestions={ fieldOptions.max_suggestions || 20 }
				maxLength={ fieldOptions.limit || 0 }
				__experimentalShowHowTo={ showHowTo }
			/>
			{ false === showHowTo && (
				<p className="description">
					{ __( 'Choose only one item.', 'gatherpress' ) }
				</p>
			) }
			<input type="hidden" id={ option } name={ name } value={ JSON.stringify( choices ) } />
		</>
	);
};

export default Autocomplete;
