# gatherpress_event_occurrence_by_recurrence_id


Lets repeat rules supply the occurrence for a recurrence ID.

Per-occurrence pages and RSVPs look an occurrence up by its recurrence ID, so a plugin
that expands repeat rules returns the occurrence that ID names. For an occurrence moved
on its own, that is the start its schedule gives it, not the new start its URL key has.
A URL key is tried as a recurrence ID first, so return the value unchanged for an ID
the plugin doesn't know.


occurrence if its recurrence ID matches.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_occurrence_by_recurrence_id',
    function(
        Occurrence|null,
        int $post_id,
        string
    ) {
        // Your code here.
        return Occurrence|null;
    },
    10,
    3
);
```

## Parameters

- `Occurrence|null` $occurrence    The occurrence. Without repeat rules, the event's one Other variable names: `$occurrence`
- *`int`* `$post_id` The event post ID.
- `string` $recurrence_id The occurrence's recurrence ID. Other variable names: `$recurrence_id`

## Returns

`GatherPress\Occurrence|null` The occurrence, or null if the event has none with that recurrence ID.

## Files

- [includes/core/classes/event/occurrence/class-occurrences.php:355](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-occurrences.php#L355)
```php
apply_filters(
				'gatherpress_event_occurrence_by_recurrence_id',
				$occurrence,
				$this->post_id(),
				$recurrence_id
			)
```



[← All Hooks](Hooks.md)
