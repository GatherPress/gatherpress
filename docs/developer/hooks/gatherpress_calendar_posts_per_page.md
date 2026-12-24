# gatherpress_calendar_posts_per_page


Filters how many entries one calendar view can show, to fit a site with more in one view.

Defaults to 500. An entry is a post, or one occurrence of a repeating event, so a series that
repeats daily takes about 30 entries in a month view. A calendar queries all entries of
its date range in one query, so entries past this number do not show: an event calendar
that reads the occurrence index lists them earliest first and loses its last occurrences, and any
other calendar, including an event calendar before the index is built, keeps its Query
block's order. Raise it for a busy calendar, such as a cinema's. Each entry is
only an ID and a date, and each post loads once. Values below 1 become 1.

## Auto-generated Example

```php
add_filter(
   'gatherpress_calendar_posts_per_page',
    function( int $posts_per_page ) {
        // Your code here.
        return $posts_per_page;
    }
);
```

## Parameters

- *`int`* `$posts_per_page` Number of entries to query.

## Returns

`int` Number of entries to query.

## Files

- [includes/core/classes/calendar/class-query-builder.php:143](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/calendar/class-query-builder.php#L143)
```php
apply_filters( 'gatherpress_calendar_posts_per_page', 500 )
```



[← All Hooks](Hooks.md)
