# gatherpress_event_logistics_change_send


Filters whether the message about a change goes out without the organizer.

Off by default: the organizer reviews the message in the editor and
sends it. Turn it on for a site that changes events through the REST
API or WP-CLI, or that turned the notice off and wants its own rules.
The message is the default description of the change.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_logistics_change_send',
    function(
        bool $send,
        GatherPress\string[] $keys,
        int
    ) {
        // Your code here.
        return $send;
    },
    10,
    3
);
```

## Parameters

- *`bool`* `$send` Whether to send now. Default false.
- *`GatherPress\string[]`* `$keys` What changed.
- `int` $post_id The event post ID, or an occurrence's override, a child of the event. Other variable names: `$post_id`

## Files

- [includes/core/classes/event/class-change.php:863](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-change.php#L863)
```php
apply_filters( 'gatherpress_event_logistics_change_send', false, $keys, $post_id )
```



[← All Hooks](Hooks.md)
