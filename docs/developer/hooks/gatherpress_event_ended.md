# gatherpress_event_ended


Fires when an event reaches its end time.

Central hook for event end processing and the transition from upcoming to past.
Triggered automatically via WP-Cron when an event reaches its scheduled end time,
or via the daily fallback tracking validator for any missed events.

A repeating event fires it once for each occurrence, except those that are
canceled, so the event can still have occurrences to come. A canceled event
that doesn't repeat still fires it.

Common use cases:
- Purging custom caches (object caches, external full-page or CDN/Varnish caches).
- Sending post-event follow-up emails, thank-you notes, or attendee surveys.
- Syncing event completion with external calendar services, CRM, or attendance trackers.
- Adjusting post metadata, archiving event assets, or updating summary statistics.


`20261211T200000`, or an empty string for an event that doesn't repeat.

## Example

```php
// Purge external cache and trigger post-event workflows when an event concludes:
add_action(
    'gatherpress_event_ended',
    static function ( int $post_id, string $recurrence_id ): void {
        wp_cache_delete( "my_custom_cache_{$post_id}_{$recurrence_id}", 'my_plugin' );
    },
    10,
    2
);
```

## Parameters

- *`int`* `$post_id` The post ID of the event that ended.
- *`string`* `$recurrence_id` The recurrence ID of the occurrence that ended, such as

## Files

- [includes/core/classes/event/class-scheduler.php:764](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/class-scheduler.php#L764)
```php
do_action( 'gatherpress_event_ended', $post_id, $recurrence_id )
```



[← All Hooks](Hooks.md)
