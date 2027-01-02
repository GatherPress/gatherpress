# gatherpress_rsvp_schedule_changed


Fires after a schedule change moved or canceled an RSVP, because it removed the RSVP's occurrence.

## Auto-generated Example

```php
add_action(
   'gatherpress_rsvp_schedule_changed',
    function(
        int $comment_id,
        string $outcome,
        int,
        int $post_id
    ) {
        // Your code here.
    },
    10,
    4
);
```

## Parameters

- *`int`* `$comment_id` The comment ID of the RSVP to the removed occurrence.
- *`string`* `$outcome` `Schedule_Change::MOVED` or `Schedule_Change::CANCELED`.
- `int` $moved_to   The comment ID of the attendee's RSVP to the occurrence it moved to, or 0. Other variable names: `$moved_to`
- *`int`* `$post_id` The event post ID.

## Files

- [includes/core/classes/rsvp/class-schedule-change.php:1306](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-schedule-change.php#L1306)
```php
do_action( 'gatherpress_rsvp_schedule_changed', $comment_id, $outcome, $moved_to, $this->post_id )
```



[← All Hooks](Hooks.md)
