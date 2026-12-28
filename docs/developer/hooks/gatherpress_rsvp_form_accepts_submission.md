# gatherpress_rsvp_form_accepts_submission


Filters whether an Open RSVP submission may go on.

A submission is taken when it carries the signature of an RSVP Form
shown for the event. Return true to take submissions from a client
that shows its own form, such as a headless front end.

## Auto-generated Example

```php
add_filter(
   'gatherpress_rsvp_form_accepts_submission',
    function(
        bool $signed,
        int
    ) {
        // Your code here.
        return $signed;
    },
    10,
    2
);
```

## Parameters

- *`bool`* `$signed` Whether the submission carries a valid form signature.
- `int` $post_id The event's post ID. Other variable names: `$post_id`

## Files

- [includes/core/classes/blocks/class-rsvp-form.php:237](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/blocks/class-rsvp-form.php#L237)
```php
apply_filters( 'gatherpress_rsvp_form_accepts_submission', $signed, $post_id )
```



[← All Hooks](Hooks.md)
