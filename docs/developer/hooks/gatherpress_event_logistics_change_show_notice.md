# gatherpress_event_logistics_change_show_notice


Filters whether the editor offers to tell attendees about a change.

Return false to keep the notice off, for example on a site that sends
the message itself through `gatherpress_event_logistics_change_send`.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_logistics_change_show_notice',
    function(
        bool $show_notice,
        GatherPress\string[] $keys,
        int
    ) {
        // Your code here.
        return $show_notice;
    },
    10,
    3
);
```

## Parameters

- *`bool`* `$show_notice` Whether the editor shows the notice. Default true.
- *`GatherPress\string[]`* `$keys` What changed.
- `int` $post_id     The event post ID, or an occurrence's override, a child of the event. Other variable names: `$post_id`

## Files

- [includes/core/classes/event/class-change.php:809](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-change.php#L809)
```php
apply_filters( 'gatherpress_event_logistics_change_show_notice', true, $keys, $post_id )
```



[← All Hooks](Hooks.md)
