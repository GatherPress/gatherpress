# gatherpress_rsvp_waiting_list_promoted


Fires after an RSVP moves off the waiting list to attending.

Lets a site act on the freed spot, for example to tell the
attendee. GatherPress queues a confirmation email here.

## Auto-generated Example

```php
add_action(
   'gatherpress_rsvp_waiting_list_promoted',
    function(
        int $post_id,
        GatherPress\State $state
    ) {
        // Your code here.
    },
    10,
    2
);
```

## Parameters

- *`int`* `$post_id` Event post ID.
- *`GatherPress\State`* `$state` The promoted RSVP.

## Files

- [includes/core/classes/rsvp/class-rsvp.php:641](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-rsvp.php#L641)
```php
do_action( 'gatherpress_rsvp_waiting_list_promoted', $post_id, $state )
```



[← All Hooks](Hooks.md)
