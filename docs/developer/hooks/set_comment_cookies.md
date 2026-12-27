# set_comment_cookies

## Auto-generated Example

```php
add_action(
   'set_comment_cookies',
    function(
        $comment,
        $wp_get_current_user,
        $consent
    ) {
        // Your code here.
    },
    10,
    3
);
```

## Parameters

- `$comment`
- `$wp_get_current_user`
- `$consent`

## Files

- [includes/core/classes/rsvp/class-form.php:541](https://github.com/GatherPress/gatherpress/blob/develop/includes/core/classes/rsvp/class-form.php#L541)
```php
do_action( 'set_comment_cookies', $comment, wp_get_current_user(), $consent )
```



[← All Hooks](Hooks.md)
