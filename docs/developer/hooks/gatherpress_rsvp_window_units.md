# gatherpress_rsvp_window_units


Filters the units of the RSVP window, for sites that plan in others, such as fortnights.

A unit is a number and a name: its length in hours, and its plural.
One made of whole days, such as 336, opens RSVPs at the beginning of
a day and closes them at the end of one. Any other does so at a time
of day. Taking a unit out doesn't change the window of an event using it.

Hours are always there, since any length can be shown in them.

## Example

add_filter(
'gatherpress_rsvp_window_units',
function ( array $units ): array {
$units[336] = __( 'Fortnights', 'my-plugin' );

return $units;
}
);

## Parameters

- `array<int,` string> $units Names, keyed by the unit's length in hours, up to 8760. Other variable names: `$hours_self_week_>__`

## Returns

`array<int,` string> The units to offer.

## Files

- [includes/core/classes/rsvp/class-window-offset.php:117](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-window-offset.php#L117)
```php
apply_filters(
			'gatherpress_rsvp_window_units',
			$hours + array(
				self::DAY  => __( 'Days', 'gatherpress' ),
				self::WEEK => __( 'Weeks', 'gatherpress' ),
			)
		)
```



[← All Hooks](Hooks.md)
