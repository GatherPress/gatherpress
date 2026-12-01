/**
 * WordPress dependencies
 */
import { PanelRow } from '@wordpress/components';

/**
 * Internal dependencies
 */
import FoodRefreshments from '../../../components/FoodRefreshments';

const FoodRefreshmentsPanel = () => {
return (
<PanelRow>
<FoodRefreshments />
</PanelRow>
);
};

export default FoodRefreshmentsPanel;
