# gatherpress_event_logistics_change_recipients


Filters who gets the message about a change to an event.

Attending and waiting list skip the event updates opt-in; not
attending follows it. To change the opt-in rules themselves, use
`gatherpress_email_recipient_consent`.


occurrence's override.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_logistics_change_recipients',
    function(
        GatherPress\array{attending: bool,,
        GatherPress\string[] $keys,
        int $post_id
    ) {
        // Your code here.
        return bool,;
    },
    10,
    3
);
```

## Parameters

- *`GatherPress\array{attending:`* `bool,` waiting_list: bool, not_attending: bool} $send    The groups to send to.
- *`GatherPress\string[]`* `$keys` What changed.
- *`int`* `$post_id` The event post ID, or an

## Files

- [includes/core/classes/event/class-change.php:544](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-change.php#L544)
```php
apply_filters(
			'gatherpress_event_logistics_change_recipients',
			$send,
			$change->keys,
			$post_id
		)
```



[← All Hooks](Hooks.md)
