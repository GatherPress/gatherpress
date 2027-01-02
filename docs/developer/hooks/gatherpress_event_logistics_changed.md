# gatherpress_event_logistics_changed


Fires after a save changes the date, venue, or status of a published or private event.

Fires once per request, for saves through the editor, the REST API,
WP-CLI, or code. A site can use it for its own rules, for example to
wait a few minutes and then send one message.

The keys cover every change since attendees were last told, not only
this save: after a venue change and then a date change, the second
save passes the venue too. Read `Change::get()` for the old and the
new values.


the ID of its `gatherpress_override` post, a child of the event.
`datetime_end`, `timezone`, `venue`, `status`.

## Auto-generated Example

```php
add_action(
   'gatherpress_event_logistics_changed',
    function(
        int,
        GatherPress\string[] $keys
    ) {
        // Your code here.
    },
    10,
    2
);
```

## Parameters

- `int` $post_id The event post ID, or for a change to one occurrence's status or dates, Other variable names: `$post_id`
- *`GatherPress\string[]`* `$keys` What changed since the last message: `datetime_start`,

## Files

- [includes/core/classes/event/class-change.php:330](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-change.php#L330)
```php
do_action( 'gatherpress_event_logistics_changed', $post_id, $keys )
```



[← All Hooks](Hooks.md)
