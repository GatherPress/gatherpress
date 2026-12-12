# gatherpress_rsvp_waiting_list_promoted


This action is documented in includes/core/classes/rsvp/class-rsvp.php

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

- [includes/core/classes/rsvp/class-rsvp.php:535](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-rsvp.php#L535)
```php
do_action( 'gatherpress_rsvp_waiting_list_promoted', $post_id, $state )
```

- [includes/core/classes/rsvp/class-rsvp.php:578](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-rsvp.php#L578)
```php
do_action( 'gatherpress_rsvp_waiting_list_promoted', $post_id, $state )
```



[← All Hooks](Hooks.md)
