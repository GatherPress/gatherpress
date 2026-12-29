# gatherpress_event_starting


Fires when an event starts, for code that acts on it then.

Runs through WP-Cron at the start time, so on a quiet site it can run
a little late. Changing the start moves the run, and unpublishing,
trashing or deleting the event cancels it. An event published after
its start does not fire it.

A repeating event fires it once for each occurrence, except those that
are canceled. A canceled event that doesn't repeat still fires it.


`20261211T200000`, or an empty string for an event that doesn't repeat.

## Example

```php
add_action(
    'gatherpress_event_starting',
    static function ( int $post_id, string $recurrence_id ): void {
        // Post the event, or its occurrence, to a chat channel.
    },
    10,
    2
);
```

## Parameters

- *`int`* `$post_id` The post ID of the event that is starting.
- *`string`* `$recurrence_id` The recurrence ID of the occurrence that is starting, such as

## Files

- [includes/core/classes/event/class-scheduler.php:460](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-scheduler.php#L460)
```php
do_action( 'gatherpress_event_starting', $post_id, $recurrence_id )
```



[← All Hooks](Hooks.md)
