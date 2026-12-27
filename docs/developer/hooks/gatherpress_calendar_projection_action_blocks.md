# gatherpress_calendar_projection_action_blocks


Filters the blocks a calendar leaves out of a repeating event's date past the occurrence index's horizon.

Such a date has no occurrence yet, so a calendar shows its details
without anything to act on it with. Add a block of your own that
responds to an event's date, saves it or joins it, so it doesn't
show for a date it can't work for. Remove one to show it again.
The default list is the RSVP blocks, Add to Calendar, and the Online
Event blocks.

## Auto-generated Example

```php
add_filter(
   'gatherpress_calendar_projection_action_blocks',
    function( GatherPress\string[] $blocks ) {
        // Your code here.
        return $blocks;
    }
);
```

## Parameters

- *`GatherPress\string[]`* `$blocks` Block names, such as `gatherpress/rsvp`.

## Returns

`GatherPress\string[]` Block names.

## Files

- [includes/core/classes/blocks/calendar/class-projected-entry.php:131](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/blocks/calendar/class-projected-entry.php#L131)
```php
apply_filters( 'gatherpress_calendar_projection_action_blocks', self::ACTION_BLOCKS )
```



[← All Hooks](Hooks.md)
