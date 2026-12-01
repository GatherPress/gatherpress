/**
 * WordPress dependencies
 */
import { useState, useEffect } from '@wordpress/element';
import {
SelectControl,
CheckboxControl,
TextareaControl,
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
__experimentalVStack as VStack,
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
__experimentalText as Text,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';

const MEAL_OPTIONS = [
{ value: 'breakfast', label: __( 'Breakfast', 'gatherpress' ) },
{ value: 'lunch', label: __( 'Lunch', 'gatherpress' ) },
{ value: 'dinner', label: __( 'Dinner', 'gatherpress' ) },
{ value: 'snacks', label: __( 'Snacks', 'gatherpress' ) },
{ value: 'tea_coffee', label: __( 'Tea/Coffee', 'gatherpress' ) },
{ value: 'other', label: __( 'Other', 'gatherpress' ) },
];

const DEFAULT_DATA = {
availability: 'not_specified',
mealTypes: [],
notes: '',
};

const parseFoodMeta = ( rawMeta ) => {
if ( ! rawMeta ) {
return { ...DEFAULT_DATA };
}

try {
const parsed = JSON.parse( rawMeta );
return {
availability: parsed.availability || 'not_specified',
mealTypes: Array.isArray( parsed.mealTypes ) ? parsed.mealTypes : [],
notes: parsed.notes || '',
};
} catch ( e ) {
return { ...DEFAULT_DATA };
}
};

const FoodRefreshments = () => {
const { editPost, unlockPostSaving } = useDispatch( 'core/editor' );

const rawMeta = useSelect(
( select ) =>
select( 'core/editor' ).getEditedPostAttribute( 'meta' )
?.gatherpress_food_refreshments,
[],
);

const [ data, setData ] = useState( () => parseFoodMeta( rawMeta ) );

useEffect( () => {
setData( parseFoodMeta( rawMeta ) );
}, [ rawMeta ] );

const saveMeta = ( nextData ) => {
setData( nextData );
const serialized =
'not_specified' === nextData.availability &&
0 === nextData.mealTypes.length &&
! nextData.notes.trim()
? ''
: JSON.stringify( nextData );

editPost( {
meta: {
gatherpress_food_refreshments: serialized,
},
} );
unlockPostSaving();
};

const handleAvailabilityChange = ( availability ) => {
const nextData = {
...data,
availability,
mealTypes: 'provided' === availability ? data.mealTypes : [],
};
saveMeta( nextData );
};

const handleMealToggle = ( mealValue, isChecked ) => {
const nextMeals = isChecked
? [ ...data.mealTypes, mealValue ]
: data.mealTypes.filter( ( item ) => item !== mealValue );

saveMeta( {
...data,
mealTypes: nextMeals,
} );
};

const handleNotesChange = ( notes ) => {
saveMeta( {
...data,
notes,
} );
};

return (
<VStack spacing={ 3 }>
<SelectControl
__next40pxDefaultSize
__nextHasNoMarginBottom
label={ __( 'Food and refreshments', 'gatherpress' ) }
value={ data.availability }
options={ [
{
label: __( 'Not specified', 'gatherpress' ),
value: 'not_specified',
},
{
label: __( 'Not provided', 'gatherpress' ),
value: 'not_provided',
},
{
label: __( 'Provided', 'gatherpress' ),
value: 'provided',
},
] }
onChange={ handleAvailabilityChange }
/>

{ 'provided' === data.availability && (
<VStack spacing={ 2 }>
<Text weight={ 500 }>
{ __( 'Meal types', 'gatherpress' ) }
</Text>
{ MEAL_OPTIONS.map( ( option ) => (
<CheckboxControl
__nextHasNoMarginBottom
key={ option.value }
label={ option.label }
checked={ data.mealTypes.includes( option.value ) }
onChange={ ( isChecked ) =>
handleMealToggle( option.value, isChecked )
}
/>
) ) }
</VStack>
) }

{ 'not_specified' !== data.availability && (
<TextareaControl
__nextHasNoMarginBottom
label={ __( 'Food and refreshments notes', 'gatherpress' ) }
help={ __(
'Optional details such as dietary options or menus.',
'gatherpress',
) }
value={ data.notes }
onChange={ handleNotesChange }
/>
) }
</VStack>
);
};

export default FoodRefreshments;
