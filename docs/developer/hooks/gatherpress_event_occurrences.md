# gatherpress_event_occurrences


Lets repeat rules supply an event's occurrences within a range.

Calendars, lists and feeds ask for occurrences through here, so a plugin that
expands repeat rules returns each occurrence in the range as an occurrence.


if it overlaps the range.

## Auto-generated Example

```php
add_filter(
   'gatherpress_event_occurrences',
    function(
        Occurrence[],
        int $post_id,
        GatherPress\DateTimeInterface $from,
        GatherPress\DateTimeInterface $to
    ) {
        // Your code here.
        return Occurrence[];
    },
    10,
    4
);
```

## Parameters

- `Occurrence[]` $occurrences The occurrences. Without repeat rules, the event's one occurrence Other variable names: `$occurrences`
- *`int`* `$post_id` The event post ID.
- *`GatherPress\DateTimeInterface`* `$from` Start of the range.
- *`GatherPress\DateTimeInterface`* `$to` End of the range, exclusive.

## Returns

`GatherPress\Occurrence[]` The occurrences that overlap the range.

## Files

- [includes/core/classes/event/occurrence/class-occurrences.php:191](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/event/occurrence/class-occurrences.php#L191)
```php
apply_filters( 'gatherpress_event_occurrences', $occurrences, $this->post_id(), $from, $to )
```



[← All Hooks](Hooks.md)
