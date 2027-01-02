# RSVP

GatherPress stores RSVPs as WordPress comments with a custom `comment_type` of `gatherpress_rsvp`. The comment row is the canonical record: status changes (`attending`, `not_attending`, `waiting_list`), guest counts, and anonymous / authenticated state all live on the comment and its meta. Reusing the comments table means RSVPs inherit WordPress's moderation, capability, and i18n infrastructure for free.

## Comment-query coexistence

Because RSVPs live in `wp_comments`, generic comment queries (sidebar widgets,
admin moderation lists, REST endpoints, federation plugins) would surface them
alongside real comments unless filtered out. GatherPress hooks
`pre_get_comments` in `Rsvp\Query::exclude_rsvp_from_comment_query()`
([`includes/core/classes/rsvp/class-query.php`](../../../includes/core/classes/rsvp/class-query.php)),
which adds the `gatherpress_rsvp` type to `type__not_in` and leaves `type` /
`type__in` as the caller wrote them. Core turns that into
`comment_type NOT IN ('gatherpress_rsvp')` on top of any allow-list, so the
exclusion holds whatever else is stored: a site whose only comments are RSVPs,
a caller asking for `all`, and a query that only sets `type__in` all stay
RSVP-free, and an allow-list naming only the RSVP type returns nothing while
the exclusion is active.

The `comment_type` column is not indexed in WordPress core (see
[Trac #59488](https://core.trac.wordpress.org/ticket/59488)), so the type
condition is evaluated per row after the post ID or approval index has
narrowed the query. Sites with large comment volumes can add a `comment_type`
index themselves; once one exists, whether core adds it or the site does, the
`NOT IN` becomes a range scan on that index.

### When the default exclusion gets in the way

The exclusion touches shared query vars, which can conflict with other plugins that read or write the same vars on `pre_get_comments`. The canonical example is the [ActivityPub plugin](https://github.com/Automattic/wordpress-activitypub): federation interactions (likes, boosts, quotes) flow through `wp_comments` with their own types, and ActivityPub's own `pre_get_comments` callback assumes the caller's `type__in` reflects the original query.

To opt out of GatherPress's default exclusion for a specific query, return
false from the `gatherpress_rsvp_comment_query_exclusion` filter. The filter
receives the live `WP_Comment_Query`, so the opt-out can be scoped to the
queries an integration actually owns:

```php
add_filter(
    'gatherpress_rsvp_comment_query_exclusion',
    function ( bool $exclude, WP_Comment_Query $query ): bool {
        // Only short-circuit when the caller is asking for federation
        // interaction types. Leave every other comment query alone so
        // GatherPress's default RSVP exclusion continues to apply.
        $types = (array) ( $query->query_vars['type__in'] ?? array() );

        if ( array_intersect( $types, array( 'like', 'announce' ) ) ) {
            return false;
        }

        return $exclude;
    },
    10,
    2
);
```

A scoped opt-out is preferred over a global `remove_action()` against
`Rsvp\Query::exclude_rsvp_from_comment_query`: it leaves the exclusion in
effect for unrelated comment lists on the same site, and it has no coupling to
GatherPress's class names or singleton accessors, so it survives internal
refactors without code changes on the integration side.

## RSVPs per occurrence of a repeating event

An RSVP to a repeating event is for one of its occurrences, so someone can attend one occurrence and not another. It stays a comment on the event: a row in `{prefix}gatherpress_occurrence_comments` names its occurrence, keyed by the comment ID with the event's ID and the occurrence's recurrence ID (`Ymd\THis`, or `Ymd` all day). `Rsvp\Occurrence_Link` owns the table.

- **Which events.** Only an event whose post type declares both `gatherpress-rsvp` and `gatherpress-event-date`, and that has repeat rules. Every other event works as before and gets no rows.
- **RSVPs without a row** belong to the event's first occurrence, so RSVPs made before an event started repeating need no migration.
- **Which occurrence.** `new Rsvp( $post_id, $recurrence_id )` reads and writes that occurrence's RSVPs. Without an occurrence it uses the one the event shows: an occurrence page's or a list row's, or else its first occurrence. `Rsvp::recurrence_id()` says which. Counts, capacity, the waiting list and the cached responses are each occurrence's.
- **Querying.** Add `gatherpress_recurrence_id` to an RSVP query on one event (`post_id`) to narrow it to that occurrence. Without it, a query returns every occurrence's RSVPs.
- **REST and forms.** The `rsvp`, `rsvp-form`, `rsvp-status-html` and `rsvp-responses` endpoints, and the RSVP form posted through `wp-comments-post.php`, take a `recurrence_id`. An occurrence the event doesn't have is refused. The RSVP blocks carry the occurrence they show as `recurrenceId` in their interactivity context and as a hidden field in their forms.
- **Integrations.** A new RSVP's row is written straight after its comment, before its status term, so a `set_object_terms` callback can read the occurrence with `Occurrence_Link::occurrence_of( $comment_id )`.
- **Emails.** Reminders go out before each occurrence to that occurrence's attendees, with what was sent recorded per occurrence in `gatherpress_event_reminder_sent_occurrences`. Waiting-list promotion and RSVP confirmation emails show the RSVP's occurrence and link to its page. An email to attendees (`/event/email`) is about one occurrence: for a repeating event, RSVP recipients need a `recurrence_id`, which the editor's Email attendees dialog sends from its Occurrence select, and the route refuses them without one (400 `gatherpress_email_needs_occurrence`). All Members needs no occurrence. `Occurrence_Link::with_occurrence()` runs code, such as composing an email, with an occurrence shown.
- **Removed occurrences.** RSVPs to an occurrence a schedule change removes stay linked to it, unless the save says otherwise in the `rsvps` property of `gatherpress_repeat`: `{ "default": "next", "occurrences": { "20261218T190000": "cancel" } }`, each `keep`, `next`, `same_month` or `cancel`. `Rsvp\Schedule_Change` carries it out once the rules are written. It never links an RSVP to another occurrence. A moved one gets a new RSVP on the new occurrence, and the old one loses its status term and becomes a record: its `comment_approved` is `gatherpress-moved` or `gatherpress-canceled` (`Schedule_Change::RECORDS`), with the new RSVP's comment ID in `gatherpress_rsvp_moved_to` comment meta. Reading approved RSVPs leaves records out without a join, so they aren't anyone's response if the occurrence comes back. `gatherpress_rsvp_schedule_changed` fires for each, and `Rsvp\Schedule_Change_Email` tells the attendees.
- **RSVPs that couldn't be moved or canceled.** The choices are saved with the rules, in the same transaction, as `_gatherpress_pending_rsvp_choices` post meta, and each is dropped once its occurrence has no RSVPs left to change. Each RSVP changes in a transaction of its own, with its new RSVP and the link to it, so one that can't be saved stays as it was, without the action or the email. WordPress's own hooks, such as `wp_insert_comment`, have run by then, for a new RSVP that no longer exists. One that nobody can be found for, as from a deleted account, stays too, but isn't reported once a pass has come across it, since a retry couldn't change it. `unfinished_rsvps` in `gatherpress_repeat` says how many are left, to someone who can edit the event and as `0` to anyone else. `POST /gatherpress/v1/event/repeat-rsvps-retry` with the event's `post_id` tries them again and answers with the new `unfinished_rsvps` and `unsent_rsvp_emails`, and so does the next schedule change. A retry uses the schedule as it is by then, and leaves alone an occurrence that is back on it or has passed.
- **Many RSVPs, or a request cut short.** One request moves and cancels RSVPs for `Schedule_Change::TIME_LIMIT` seconds, so people who respond meanwhile don't wait long for the event's lock, and leaves the rest to `Schedule_Change_Job`, a WP-Cron job (`gatherpress_rsvp_schedule_change_finish`). RSVPs are loaded `Schedule_Change::BATCH_SIZE` at a time, those attending before any on a waiting list. Each choice notes, by comment ID, the RSVPs the pass stepped past because they stay where they are (`skip`) and those it couldn't read (`unreadable`), so the next run carries on past them, and counting what is left loads no RSVPs. A retry before the pass is done carries on from there too, and the RSVPs it stepped past are tried again on the pass after. The job is also scheduled before the first RSVP changes and cleared after the last, so it carries on when a request is killed. After `Schedule_Change_Job::MAX_RETRIES` runs in a row that are killed before they get further, the rest waits for a retry by the organizer. It leaves an event in the trash alone, and carries on once the event is restored. The email to each attendee waits until all of them are done, and so does the one about the schedule. An email about an earlier change can still go out meanwhile. For an RSVP that is left to change, it says that the RSVP is still being updated, not that it was canceled. For one that the later change kept on a date it removed, it says that the date is no longer on the schedule. While the job is scheduled, `finishing_rsvps`, in `gatherpress_repeat` and in the retry's answer, is `true`. RSVPs that couldn't be saved don't keep the job going: they wait for a retry.
- **Emails that couldn't be queued.** The RSVPs they are about are kept as `_gatherpress_unsent_rsvp_changes` post meta until a retry or the next schedule change queues their email. `unsent_rsvp_emails`, in `gatherpress_repeat` and in the retry's answer, says how many are left. An RSVP isn't counted when it has nobody to email, or once the occurrence it was for and the one it moved to have started.
- **When the schedule email is sent.** The email about a schedule change is prepared by a WP-Cron job of its own (`gatherpress_event_schedule_change_notify`, with the event's post ID), `Event\Schedule_Notifier::DELAY` seconds after the last change. Another change in that time puts it off again, so several saves give one email, and a change that was put back gives none.
- **Admin.** The RSVPs screen has an Occurrence column, and once it's filtered to a repeating event, an occurrence filter (`recurrence_id`) that narrows the list and its counts.

The table has the same name and schema as the one the Recurring Events plugin on events.wordpress.org uses, so the rows it has already written carry over. Removing RSVPs on uninstall deletes only the rows of comments that are gone, and drops the table once it's empty.

## Comments per occurrence of a repeating event

Comments other than RSVPs belong to an occurrence too: discussion, pingbacks, webmentions, and fediverse replies and likes. `Event\Occurrence\Comments` hooks WordPress's own comment hooks, so a comment type or plugin doesn't have to opt in. The rows are in the same table.

- **Which occurrence a new comment gets.** A reply gets its parent's. Otherwise it's the first of these that the event has: the `gatherpress_recurrence_id` its form was posted with, the occurrence being shown, and the occurrence in the last URL looked up for the event with `url_to_postid()`, which is how pingbacks, webmentions and ActivityPub find the post. Without any, it's the event's next occurrence, where its plain URL goes.
- **Comments without a row** belong to the event's first occurrence.
- **Reading.** While an event shows an occurrence, a comment query on it (`post_id`) and `get_comments_number()` are that occurrence's. Pass `gatherpress_recurrence_id` to ask for another occurrence, or an empty string for every occurrence. Outside an occurrence, a query returns every occurrence's comments.
- **REST.** `/wp/v2/comments` takes `gatherpress_recurrence_id` along with one `post`.
- **Links and feeds.** `get_comment_link()` goes to the comment's occurrence's page, and an occurrence page's comments feed has only its comments.
- **From code.** `Occurrence\Comments::occurrence_of( $comment_id )` says which occurrence a comment is for. Its row is written first thing on `wp_insert_comment`, so callbacks at any other priority can read it.
- **Admin.** The Comments screen has an Occurrence column, and once it shows one repeating event's comments, an occurrence filter.

## RSVP providers (identity sources)

Since 0.35.0 an RSVP response is attributed to a **provider**, the source of the responder's identity. GatherPress ships two: `user` (a logged-in WordPress account) and `email` (an address supplied through the open RSVP form). Companion plugins can add their own (a membership system, an external ticketing platform, an SSO directory), so responses from those sources are stored, displayed, and de-duplicated alongside the built-in ones.

### The pieces

- **`GatherPress\Core\Rsvp\Response\Identity`**: a value object pairing an
  `Identity_Type` with its value (a user ID, an email address, a URL, or an
  external ID). It validates on construction, so an invalid email or a
  non-existent user ID throws rather than persisting a bad row.
- **`GatherPress\Core\Rsvp\Response\Identity_Type`**: the enum of identity
  kinds: `WP_USER_ID`, `EMAIL`, `URL`, `EXTERNAL_ID`.
- **`GatherPress\Core\Rsvp\Response\Provider\Base`**: the abstract a provider
  extends. It declares what an identity *is* and how to present it; it does not
  touch storage (the repository owns that).
- **`GatherPress\Core\Rsvp\Response\Provider_Registry`**: the singleton that
  holds registered providers and fires the registration hook.

### The provider contract

A provider extends `Base`, implements its three abstract methods, and usually
overrides `get_display_name()`, which returns an empty string by default:

| Method | Returns | Purpose |
|---|---|---|
| `get_slug()` (static) | `string` | Stable identifier, **4+ characters**. Stored as the provider taxonomy term and used as the registry key. |
| `get_identity_type()` (static) | `Identity_Type` | Which identity kind this provider issues. |
| `get_label()` (static) | `string` | Human-readable name shown in the RSVPs admin Type column. |
| `get_display_name( Identity $identity )` | `string` | The best name to show for a given identity (see the WordPress-style "display name" note on `Base`). |

`Base` also provides two overridable helpers with sensible defaults:
`get_avatar_url( Identity $identity )` and `get_url( Identity $identity )`
(profile link), each returning `?string`.

### Notifying attendees

Event updates, change notices, waiting list promotions and reminders are
delivered through the provider that issued each RSVP. `Base` gives two
overridable methods, which both receive a `GatherPress\Core\Notification`:

| Method | Default | Purpose |
|---|---|---|
| `handles_notification( Notification $notification )` | True for a valid email address. | Whether the provider handles this notification. When it returns false, the notification is not sent, composed, or included in recipient counts, and the `gatherpress_email_recipient_consent` filter can't override that. Return false for a mail type you leave to another channel. |
| `notify( Notification $notification )` | Emails it with `Mailer::get_instance()->email( $notification )`. | Delivers the notification. Returns true once it is delivered, or queued for delivery by a provider that sends later, and false when it can't be. Mailer doesn't retry a false return. |

A `Notification` carries:

- `recipient`: the recipient row. `comment_id` is the RSVP comment, which
  holds the identity, such as the author URL for a URL identity. It is 0 for
  a user reached without an RSVP. Read the identity with
  `Rsvp\Storage::get_identity_from_comment()`, not from `get_comment()`:
  `get_comment()` withholds an anonymous RSVP's name, email and URL from
  most readers, WP-Cron included, which is where notifications are sent.
- `type`: the mail type, one of the `GatherPress\Core\Event\Email`
  constants. Compare against the constants rather than the strings:

  | Constant | Value | Sent for |
  |---|---|---|
  | `Email::EVENT_TYPE` | `event` | A message an organizer sends to attendees. |
  | `Email::CHANGE_TYPE` | `event_change` | A change to the date, venue or status, to attending and waiting list. |
  | `Email::PROMOTION_TYPE` | `waiting_list_promotion` | A promotion off the waiting list. |
  | `Schedule_Notifier::MAIL_TYPE` | `event_schedule_change` | A schedule change that moved, removed or brought back the attendee's occurrence, to attending and waiting list. |
  | `Email::REMINDER_TYPE` | `event_reminder` | A reminder before the event starts. |

  When a change to the occurrence also offers to tell people who aren't
  attending, that part goes out as `event`, with `every_occurrence` set in its
  payload, because those people get it under their opt-in.
- `payload`: the plain data the mail type was queued with, such as `post_id`.
- `email()`: the composed email (`subject`, `body`, optional `headers`). It
  is composed only when called, so a provider that builds its own message
  never renders the email template. Call it from `notify()`, not from
  `handles_notification()`: Mailer also asks `handles_notification()` when
  it counts recipients, outside the recipient's context, and the email is
  kept once it is composed.

Mailer calls `notify()` in the recipient's context: their locale, for an
attendee with a user account, and otherwise the site's. A notification the
provider skips is not counted as delivered.

**Consent is the provider's to record.** Mailer asks
`handles_notification()` first, for every attendee, including those who
opted out and when it only counts recipients. Then it checks the
attendee's opt-in for the kinds of mail that need one:
`event` follows the event updates opt-in, and `event_reminder` follows it
too for an attendee without an account. `event_change`,
`event_schedule_change` and `waiting_list_promotion` are about the attendee's own RSVP, so they skip
it. For an RSVP without a user account the opt-in is the
`gatherpress_event_updates_opt_in` comment meta, and a missing value means
opted in, the same as an open RSVP saved without the checkbox. The site's
`gatherpress_event_updates_default_opt_in` filter applies to user accounts
only. So a provider that asks its attendees for consent should store
`1` or `0` in that comment meta when it saves the RSVP, and one that
shouldn't send a kind of mail at all should decline it in `handles_notification()`.

**Site settings still apply.** Nothing is queued for a type the site has
turned off: waiting list promotions follow the waiting list email setting,
and reminders follow the reminder settings. A provider receives only what
would otherwise have been emailed.

**Register on every request, cron included.** Notifications are sent from
WP-Cron. A provider that isn't registered in that request can't be
resolved, and its attendees without an email address are skipped.

```php
use GatherPress\Core\Event\Email;
use GatherPress\Core\Notification;
use GatherPress\Core\Rsvp\Response\Provider\Base;
use GatherPress\Core\Rsvp\Storage;
use WP_Comment;

final class Fediverse_Provider extends Base {

	// ...get_slug(), get_identity_type(), get_label().

	public function handles_notification( Notification $notification ): bool {
		// The remote application already announces changes to the event.
		return Email::CHANGE_TYPE !== $notification->type;
	}

	public function notify( Notification $notification ): bool {
		$comment = get_comment( $notification->recipient['comment_id'] );

		// Read as stored: get_comment() hides an anonymous RSVP's URL in cron.
		$actor = $comment instanceof WP_Comment
			? Storage::get_identity_from_comment( $comment, self::get_identity_type() )?->value
			: null;

		if ( ! is_string( $actor ) ) {
			return false;
		}

		return my_plugin_send_private_note(
			$actor,
			(int) $notification->payload['post_id'],
			$notification->email()['body']
		);
	}
}
```

The open RSVP confirmation is not delivered through the provider. Its
confirmation link is always sent by email.

A recipient row is kept whenever its RSVP's provider resolves, so a row's
`email` can be empty or not a valid address: an attendee from a provider
like this one, or a core RSVP whose address was cleared. Mailer skips rows
it can't reach, but code that
reads rows through `gatherpress_email_recipients`,
`gatherpress_email_recipient_consent` or `Event\Email::get_recipients()`
should check the address, or the row's `provider`, before using it.

### Registering a provider

Hook `gatherpress_register_rsvp_types` and call `register()` with an instance.
The action fires on `gatherpress_loaded` after the core providers register, so a
plugin loaded normally is in time. `register()` returns `false` for a duplicate
slug and throws `InvalidArgumentException` for a slug shorter than four
characters.

```php
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Provider\Base;

final class Membership_Provider extends Base {

	public static function get_slug(): string {
		return 'membership';
	}

	public static function get_identity_type(): Identity_Type {
		return Identity_Type::EXTERNAL_ID;
	}

	public static function get_label(): string {
		return __( 'Member', 'my-plugin' );
	}

	public function get_display_name( Identity $identity ): string {
		$member = my_plugin_get_member( (int) $identity->value );

		return $member ? $member->name : '';
	}
}

add_action( 'gatherpress_register_rsvp_types', function ( $registry ) {
	$registry->register( new Membership_Provider() );
} );
```

### How an external ID is looked up

An RSVP with an `EXTERNAL_ID` identity is found by its provider and ID together, through [a table of its own](../data-model/README.md#rsvp-external-ids), so two providers can use the same ID for different people. Pass the provider to `Storage::get()`: without it, an external ID finds no RSVP.

### What the provider term is (and isn't) for

On save, GatherPress stamps the provider's slug as a `_gatherpress_rsvp_provider` taxonomy term on the RSVP comment. That term is the authoritative record of which provider issued a response, and for a custom identity type such as `EXTERNAL_ID` it is the **only** way to resolve the provider later, since it can't be inferred from a user ID or email. For the two core providers the term is an optimization: the admin Type column and hydration both fall back to inferring `user` from a real user ID and `email` from a valid author email when no term is present, so responses written by paths that don't stamp it (the open RSVP form) still resolve.

## RSVP flags

Since 0.36.0 an RSVP can carry **flags**: yes/no markers such as "this person
checked in" or "this person walked in without an RSVP". A flag is a term in the
`_gatherpress_rsvp_flag` taxonomy attached to the RSVP comment. Its presence
means yes and its absence means no, so existing RSVPs need no backfill.

Each flag is a class that extends `GatherPress\Core\Rsvp\Flag\Base` and
declares its slug, much as a settings tab extends `GatherPress\Core\Settings\Base`.
An instance wraps one RSVP, the way `new Token( $comment_id )` does. GatherPress
and companion plugins share the one taxonomy, so anything that needs yes/no
state on an RSVP should define a flag rather than register a taxonomy of its
own.

### The flag classes

- **`GatherPress\Core\Rsvp\Flag\Base`**: the abstract class a flag extends. It
  stores, reads, and counts the flag, and fires the flag hooks.
- **`GatherPress\Core\Rsvp\Flag\Check_In_State`**: the abstract class a
  check-in state extends. See [Check-in](#check-in).
- **`GatherPress\Core\Rsvp\Flag\Check_In`**: the `checked-in` state, the
  first flag GatherPress shipped.
- **`GatherPress\Core\Rsvp\Flag\No_Show`**: the `no-show` state, for an RSVP
  that did not turn up.
- **`GatherPress\Core\Rsvp\Flag\Check_In_Registry`**: the check-in states
  the RSVP screen offers.
- **`GatherPress\Core\Rsvp\Flag\Setup`**: what belongs to every flag rather
  than one. It registers the taxonomy, reads all flags on an RSVP, and sweeps
  them when the RSVP is deleted.

### Check-in

A check-in state records what happened when the event took place. Core has two:

| State | Flag | Attended |
| --- | --- | --- |
| Checked in | `checked-in` | Yes |
| No-show | `no-show` | No |

An RSVP has at most one check-in state: adding one removes the others. An RSVP
with none is **not recorded**, which is where every RSVP starts, so RSVPs from
before the no-show state need no backfill. A report of who turns up should
count the states whose `attended()` is true as present and the others as
absent, and leave not recorded RSVPs out.

```php
use GatherPress\Core\Rsvp\Flag\Check_In_Registry;
use GatherPress\Core\Rsvp\Flag\No_Show;

( new No_Show( $rsvp_id ) )->add();

$state = Check_In_Registry::get_instance()->get_state( $rsvp_id );

if ( null === $state ) {
	// Nobody recorded whether this person came.
} elseif ( $state->attended() ) {
	// The person came.
}
```

### Adding a check-in state

A check-in state is a flag that extends `Check_In_State`. Beyond its slug, it
names itself, names the action that sets it, says whether the person attended,
and has an icon. Register it on `gatherpress_register_rsvp_check_in_states`,
and the Events > RSVPs screen offers it in the Check-in column's dropdown, the
bulk actions, and the check-in filter.

The icon is a [Dashicon](https://developer.wordpress.org/resource/dashicons/)
name without its `dashicons-` prefix, as core's states use: `yes` for checked
in and `no-alt` for a no-show.

```php
<?php

namespace My_Plugin\Flag;

use GatherPress\Core\Rsvp\Flag\Check_In_State;

class Checked_In_Online extends Check_In_State {
	public const SLUG = 'my-plugin-checked-in-online';

	public function label(): string {
		return __( 'Checked in online', 'my-plugin' );
	}

	public function action_label(): string {
		return __( 'Check in online', 'my-plugin' );
	}

	public function attended(): bool {
		return true;
	}

	public function icon(): string {
		return 'laptop';
	}
}

add_action(
	'gatherpress_register_rsvp_check_in_states',
	function ( $registry ) {
		$registry->register( Checked_In_Online::class );
	}
);
```

Adding this state removes any other check-in state on the RSVP, and adding
another one removes it. The slug follows the same rules as any flag, and
cannot be `not-recorded`, which the RSVP screen's filter uses for an RSVP with
no state.

### Adding a flag

Create a class that extends `Base` and declares the slug in its `SLUG`
constant:

```php
<?php

namespace My_Plugin\Flag;

use GatherPress\Core\Rsvp\Flag\Base;

class Walk_In extends Base {
	public const SLUG = 'my-plugin-walk-in';
}
```

That is the whole flag. It has no hooks of its own, so it needs no
bootstrapping. Build one around an RSVP wherever you need it:

```php
use My_Plugin\Flag\Walk_In;

$walk_in = new Walk_In( $rsvp_id );

$walk_in->add();    // true once the RSVP carries the flag.
$walk_in->has();    // true.
$walk_in->remove(); // true once the RSVP no longer carries it.

Walk_In::count( $event_id ); // Approved RSVPs on the event with the flag.
```

### The methods

| Method | Returns | Purpose |
|---|---|---|
| `new Flag( int $rsvp_id )` | | Wraps one RSVP. An ID that is not an RSVP comment gives a flag that refuses every write. |
| `add()` | `bool` | Adds the flag, leaving every other flag on the RSVP in place. |
| `remove()` | `bool` | Removes the flag, leaving every other flag in place. |
| `has()` | `bool` | Whether the RSVP carries the flag. |
| `Flag::count( int $post_id )` | `int` | How many approved RSVPs on the event carry the flag. Static, since it spans an event. |

`add()` and `remove()` are idempotent. They return `true` when the RSVP ends up
in the requested state, including when it was already there, and `false` when
the comment is not an RSVP, the slug is invalid, the write failed, or the
taxonomy is not registered yet. It registers on `init`, so write flags from
`init` or later.

`count()` includes approved RSVPs only, matching the attendee list: a held or
spammed RSVP is not part of the event's audience even if it was flagged before
it was moderated.

To read every flag on an RSVP at once, use
`Setup::get_instance()->get_flags( $rsvp_id )`. It returns the slugs and reads
through the object term cache, so checking several flags on one RSVP queries
once.

### Reacting to a change

Every flag fires `gatherpress_rsvp_flag_added` and `gatherpress_rsvp_flag_removed`
with the RSVP ID and the flag slug. To react to one flag, compare the slug with
that flag class's `SLUG`. Neither action fires on a repeat or a failed write,
and when two requests add the same flag at once, only the one that stored it
announces it. Changing a check-in state fires `gatherpress_rsvp_flag_removed`
for the old state before `gatherpress_rsvp_flag_added` for the new one, so a
listener on the added action reads the new state alone.

```php
use My_Plugin\Flag\Walk_In;

function my_plugin_on_flag_added( int $rsvp_id, string $flag ): void {
	if ( Walk_In::SLUG === $flag ) {
		my_plugin_notify_door_staff( $rsvp_id );
	}
}
add_action( 'gatherpress_rsvp_flag_added', 'my_plugin_on_flag_added', 10, 2 );
```

The same pattern reacts to a check-in, with `Check_In::SLUG`, or to a no-show,
with `No_Show::SLUG`.

### Slugs

A slug needs no registration, so a companion plugin can add one without
coordinating with GatherPress. It must already be in the shape `sanitize_key()`
produces: lowercase letters, digits, hyphens and underscores. `walk-in` and
`first_timer` are accepted; `Walk In` and `HOST` are refused rather than
silently rewritten, so the flag stored is always the one the class declares. A
class that leaves `SLUG` empty is refused too.

Prefix slugs your plugin owns, for example `my-plugin-vip`, to stay clear of
any flag GatherPress adds later.

### Write through a flag class

Never call `wp_set_object_terms()` on `_gatherpress_rsvp_flag` directly. Without
`$append = true` it replaces every flag on the RSVP, wiping state other code
stored there. `add()` always appends.

Reads have a similar trap: `is_object_in_term()` matches term names as well as
slugs, and treats a numeric string as a term ID. `has()` compares slugs only.

### Hooks

| Action | Arguments | Fires |
|---|---|---|
| `gatherpress_rsvp_flag_added` | `int $rsvp_id`, `string $flag` | After any flag is added to an RSVP that did not carry it. |
| `gatherpress_rsvp_flag_removed` | `int $rsvp_id`, `string $flag` | After any flag is removed from an RSVP that carried it. |

None fires when the RSVP was already in the requested state, or when the write
failed. Deleting an RSVP sweeps every flag on it without firing the removal
actions, since the RSVP itself is gone.

### What belongs in a flag

- **Yes/no state only.** Anything carrying a value, such as a guest count or a
  timestamp, belongs in comment meta.
- **Not one-of-N choices.** RSVP status and provider are dimensions, each with
  its own taxonomy, and should not be folded in.
- **Nothing private.** `public` and `show_in_rest` apply to the whole taxonomy,
  so a flag that must not be exposed, such as a moderation note, needs its own
  taxonomy.

## Sitewide gating (RSVP Mode and Open RSVP)

Since 0.34.0 the `rsvp_mode` setting is the master switch for the whole RSVP
subsystem. When it is set to `disabled`, GatherPress removes the
`gatherpress-rsvp` post type support from every post type that declares it
(`Rsvp\Setup::maybe_disable_rsvp()`), so every `post_type_supports()` guard in
the plugin (and in companion plugins following the same pattern) returns
false without needing its own setting check. The `gatherpress/rsvp*` blocks are
also filtered out of the block inserter, and the RSVPs admin page is not
registered.

Open RSVP has two gates: the sitewide `enable_open_rsvp` setting and a
per-event `gatherpress_enable_open_rsvp` post meta (unset means enabled).
`Rsvp::allows_open_rsvp()` resolves both; when it returns false the RSVP Form
block renders nothing and form or REST submissions are rejected with a 403.

A submission must also come from an RSVP Form shown for the event. The form
carries `Rsvp_Form::sign_form()` for its event in the
`gatherpress_rsvp_form_signature` hidden field, wherever the form is placed: in
the event's content, on another page with the event ID set, in a Query Loop,
or in a template or pattern. `Rsvp_Form::accepts_submission()` checks it, and
both ways of sending the form reject a submission without it with the same
403. A client that shows its own form, such as a headless front end, can use
the `gatherpress_rsvp_form_accepts_submission` filter.

Since 0.37.2 both ways of sending the form (the `rsvp-form` REST endpoint and the
post to `wp-comments-post.php`) give the same answer for every submission. A
submission from an address that already has an RSVP for the event and occurrence
saves nothing new and gets the same status, message and redirect as a first
one. When the RSVP has no working link, because its link has expired or was
never issued, the address gets the confirmation email again, with a new
24-hour link. While a link still works, nothing is sent, and the link and any
session opened with it keep working. No email goes out for an RSVP made with
a site account, or for one that is neither pending nor approved. The REST
success body is `success`, `message` and `responses`; it no longer carries
`comment_id`. Both ways have the comment form's 15-second limit
(`comment_flood_filter`), counted per IP across every submission, repeats and
logged-in users included, so the wait tells nothing about an address. A
submission that comes too soon gets a 429. Moderators are not limited. Only a
logged-in user's own email address links the RSVP to their account; any other
address keeps the typed name and no account, even when a site account has that
address.

## When RSVPs open and close

An event can open for RSVPs a while before it, or each of its occurrences, starts, and
close a while before it too. `gatherpress_rsvp_opens_before` and
`gatherpress_rsvp_closes_before` each hold an amount and a unit, both numbers,
where the unit is its length in hours: `2*168` is 2 weeks. `Rsvp\Window_Offset`
reads them, and `Rsvp::window()` returns a `Rsvp\Window`. Its `state()` is
`not_open_yet`, `closed`, or empty when neither holds RSVPs back, and
`moment()` and `message()` say when they open or closed.

A unit made of whole days opens RSVPs at the beginning of a day and closes them
at the end of one, in the event's timezone. Any other unit, such as hours, does
both at a time of day. An empty closing takes RSVPs until the event ends, and
`0` of any unit closes them when it starts.

The window only holds back new RSVPs. When it is set or moved after
people have responded, what they started goes on: someone attending or on the
waiting list can change or cancel, and people still move up from the waiting
list. An RSVP waiting for email confirmation can be confirmed until RSVPs
close, since it counts from when it is confirmed. Someone who
cancels gives up their place, and can't RSVP again until RSVPs open. After they
close, an attendee can bring fewer guests but not more.

An organizer can add someone outside the window from the RSVP Response block or
with WP-CLI. Code that has checked the person may do so calls
`Rsvp::as_organizer()` before `save()`.

Meanwhile the RSVP block shows its **Not Open Yet** or **Closed** status, and the
RSVP Form shows its blocks whose `whenNotOpenYet` or `whenClosed` rule is `show`.
The editor offers each only while the event has an opening or a closing set (or
there's no event to ask, as in a template). A block saved without them shows a
message saying when RSVPs open or closed. A closed event that ends is past.

In both, a PHP date format in brackets becomes the opening or closing date, wherever it is
in the text:

```html
<!-- wp:paragraph -->
<p>RSVPs open on [F j, Y g:i a]. See you there!</p>
<!-- /wp:paragraph -->
```

`Blocks\Rsvp\Window_Date::fill()` replaces it on the page, and
`src/supports/window-date.js` shows the date in the editor while the paragraph
isn't selected. When RSVPs open or close with the day, a format with a time shows only
the date. At a time of day, the time zone follows the time if
the event's date shows one. Words in brackets, such as `[more info]`, stay as
they are. Text counts as a format only when every letter is a date code, at least
one is for a day, month, year or hour, and no three are together, so write
`[Y-m-d]`, not `[Ymd]`. In an RSVP Form, only blocks whose rule for the state is
`show`, and what's inside them, are filled in.

Text can hold several, as in `[F j, Y] at [g:i a]`. A time in its own brackets
always shows, so that reads "at 12:00 am" when RSVPs open with the day.

`gatherpress_rsvp_window_units` changes the units to choose from, in the
editor and in the settings:

```php
add_filter(
    'gatherpress_rsvp_window_units',
    function ( array $units ): array {
        $units[336] = __( 'Fortnights', 'my-plugin' );

        return $units;
    }
);
```

An event keeps opening and closing at the same time when its unit is no longer offered. Its
field then shows the same length in the longest unit that fits it.

## Visibility and anonymous RSVPs

Who can see what about a responder comes down to one capability,
`Rsvp::CAPABILITY` (`moderate_comments`). Being able to edit the event does
not grant it, and there is no separate rule for site admins: anyone with the
capability sees everything, anyone without it sees the masked version. The one
exception is someone's own anonymous RSVP, below.

Without the capability, a viewer gets:

- **Anonymous response**: name "Anonymous", no email, no profile URL, and the
  default avatar. This applies to `get_comment()` readers
  (`Rsvp\Comment_Access::prepare_rsvp_comment()`), the comments REST `author`
  field (`Rsvp\Comment_Access::mask_anonymous_rsvp_rest_author()`), the RSVP
  response record (`Rsvp\Response\Serializer::to_array()`), and avatars
  (`Blocks\Rsvp_Response::modify_avatar_for_gatherpress_rsvp()`). The REST
  `author` field and the response record also withhold the user ID, but a
  `get_comment()` reader still gets the stored `user_id`. Code that acts on an
  RSVP rather than showing it, such as sending the attendee an email, reads the
  real values with `Rsvp\Comment_Access::get_stored_comment()`. Never show
  anyone what that returns.
  Someone logged in sees their own name and avatar on their own anonymous RSVP
  (`Rsvp\Comment_Access::is_hidden_from_viewer()`). A tooltip on the name in the
  attendee list says that others don't, from
  `Blocks\Rsvp_Template::add_anonymous_tooltip()`. The response record stays
  masked for them too, because `Rsvp::responses()` keeps one cached copy for
  everyone without the capability.
- **Response identified only by email**: name "Attendee" and no identifier, so
  the address is not published.
- **The core comment route**: `/wp/v2/comments/<id>` answers an RSVP with the
  404 core gives an unknown ID, on read, update and delete, unless the viewer
  has the capability or sent the RSVP
  (`Rsvp\Comment_Access::hide_rsvp_from_comment_route()`). Editing an RSVP
  through that route or core's comment screens takes the capability too, even
  for the event's author (`Rsvp\Comment_Access::require_rsvp_capability_to_edit()`).
- **The RSVP routes**: unless the viewer can edit the event or has the
  capability, the `rsvp-responses`, `rsvp-status-html` and `rsvp` routes
  leave the comment and user IDs, the response time, the provider and the
  identifier out of each record (`Rsvp\Rest_Api::roster_for_viewer()`).
  The attendee list on the page needs none of them.

Avatars for RSVPs are resolved by core, because GatherPress adds
`gatherpress_rsvp` to the `get_avatar_comment_types` filter. An avatar another
plugin supplies through `pre_get_avatar_data` is kept. The only override is
for an anonymous response shown to someone else without the capability, which
always gets the default avatar.

Anonymity also needs the event to allow it. When the event's
`gatherpress_enable_anonymous_rsvp` meta is off, `Rsvp::process()` refuses a
request to be anonymous: it saves nothing and returns `null`, since saving it
would publish a name the responder wanted hidden. Removing an RSVP is never
refused, and an occurrence with its own setting uses that. Someone who is anonymous
already stays anonymous when they change their RSVP (`Rsvp\Anonymity`).

An organizer's change keeps what the person chose unless it says otherwise: a
request to `/event/rsvp` with a `user_id` and no `anonymous`, or the WP-CLI
command without `--anonymous`. `Rsvp::save()` doesn't do this by default, so code
that changes someone's RSVP passes it `null` for `$anonymous`, or passes
`Rsvp::process()` an `Intent` with `keeps_anonymity`. The choice is then read once
the save holds the event's lock, so one the person makes meanwhile is kept too.

## Custom fields and the form schema

An RSVP Form can carry fields beyond name and email: dietary needs, a t-shirt size, an accessibility request. Those are defined with Form Field blocks inside the form, and what a submission is validated against is not the blocks themselves but a **schema stored in post meta**.

### The schema

`gatherpress_rsvp_form_schemas` on the event post, keyed by form id:

```php
array(
    'form_0' => array(
        'fields' => array(
            'dietary' => array(
                'name'        => 'dietary',
                'type'        => 'text',
                'required'    => true,
                'label'       => 'Dietary needs',
                'placeholder' => '',
            ),
            'tshirt'  => array(
                'name'        => 'tshirt',
                'type'        => 'select',
                'required'    => false,
                'label'       => 'T-shirt size',
                'placeholder' => '',
                'options'     => array( 'S', 'M', 'L' ),
            ),
        ),
        'hash'   => '…',
    ),
)
```

Every field carries `name`, `type`, `required`, `label` and `placeholder`. Three keys are added by type: `options` for `select` and `radio`, `max_length` for `textarea`, and `validation` for `email`. A fourth, `input_id`, appears only when the author pinned a fixed id on the field, so generated ids never end up stored.

The form id is `form_<index>`, the index of the RSVP Form block in the post's top-level block list, and a nested form is prefixed with its parent's index. The `hash` is a hash of the field definitions, so a change to the fields changes it.

**This meta is the read surface.** Both submission paths and the REST handler resolve fields from it, not from the post content, so anything present in it is validated and stored like any other field.

### Supplying a schema from elsewhere

The block editor is the default producer, but it is not the only possible one. Group organizers who never open the editor still need registration questions, so a companion plugin may want to define the fields itself.

The obstacle used to be that saving a post asserted sole ownership of the meta: a post with no RSVP Form block produced an empty set and deleted whatever was stored. The `gatherpress_rsvp_form_schemas` filter runs on the derived set before it is written, so a consumer can keep its own:

```php
add_filter(
    'gatherpress_rsvp_form_schemas',
    function ( array $schemas, int $post_id ): array {
        $mine = my_plugin_get_registration_schema( $post_id );

        return $mine ? array_merge( $schemas, $mine ) : $schemas;
    },
    10,
    2
);
```

The meta is only deleted when the filtered result is still empty, so returning anything non-empty keeps it. Two things to know:

- **The filter runs on every save**, so a consumer has to return its schemas each time rather than writing the meta once and expecting it to persist.
- **Whether to merge or replace is yours.** Returning `$schemas` plus your own keeps an editor-composed form alongside yours. Returning only your own replaces it.

### How a submission is validated

Validation runs **before the RSVP is created**, on both the REST and traditional paths, so a submission that fails is rejected rather than stored with answers missing:

| Type | Accepted |
|---|---|
| `text` | Any string, sanitized |
| `email` | A valid address |
| `url` | A valid URL |
| `number` | Anything numeric |
| `select`, `radio` | A value present in `options` |
| `textarea` | Up to `max_length`, defaulting to 1000 |
| `checkbox` | Anything, stored as `1` or `0` |

A required field must be answered. Whitespace does not count, because it sanitizes to nothing. An explicit `"0"` does count, since it is a real option value.

Failures come back one per field. REST answers 400 with a summary `message` and an `errors` map keyed by field name; the traditional path stops the submission with the same messages. Nothing partial is stored and no confirmation email is sent.

### Reading the answers

Each answer is comment meta on the RSVP, prefixed to avoid collisions:

```php
get_comment_meta( $comment_id, 'gatherpress_custom_dietary', true );
```

A field the submitter left blank has no meta row, rather than an empty one.

## Acting on an RSVP

GatherPress fires no action of its own when somebody RSVPs or changes their
answer. It does not need to: an RSVP is a comment, so core's comment and
term hooks are the integration surface, and pushing a signup to a CRM or a
mailing list is a matter of listening to the right one.

Which one is the whole question, because a signup and a change are stored
differently.

### A new RSVP

A first response inserts a comment, so `wp_insert_comment` fires. Filter on
the comment type, since every comment on the site comes through here:

```php
use GatherPress\Core\Rsvp;

function my_plugin_on_rsvp_created( int $comment_id, WP_Comment $comment ): void {
	if ( Rsvp::COMMENT_TYPE !== $comment->comment_type ) {
		return;
	}

	my_plugin_push_to_crm( $comment_id );
}
add_action( 'wp_insert_comment', 'my_plugin_on_rsvp_created', 10, 2 );
```

**The RSVP has no status yet at this point.** The comment is inserted first
and the status term is written immediately afterwards
(`Rsvp\Storage::save()`), so anything reading the response inside this hook
gets nothing back. If you need to know what the person answered, use the
term hook below, which fires for a new RSVP as well.

### A change of answer

Moving from attending to not attending does **not** insert a comment. The
status is a term on the comment that already exists, so nothing in the
comment hooks fires at all. An integration built only on
`wp_insert_comment` records every signup and silently misses every
cancellation, which is the one failure a CRM sync cannot afford.

The status is written with `wp_set_object_terms()`, so core's
`set_object_terms` fires:

```php
use GatherPress\Core\Rsvp\Response\Status;

function my_plugin_on_rsvp_status( int $comment_id, $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
	if ( Status::TAXONOMY !== $taxonomy ) {
		return;
	}

	// Fires on every save, including one that stores the status the RSVP
	// already had, so compare before treating it as a change. Cast both
	// sides: core hands back the new IDs as strings and the old ones as
	// integers, so a strict comparison never matches.
	if ( array_map( 'intval', $tt_ids ) === array_map( 'intval', $old_tt_ids ) ) {
		return;
	}

	$status = (string) ( (array) $terms )[0];

	my_plugin_sync_to_crm( $comment_id, $status );
}
add_action( 'set_object_terms', 'my_plugin_on_rsvp_status', 10, 6 );
```

This one hook covers both events. The status term is written on the same
line whether the comment was just inserted or already existed, so a new RSVP
reaches it too, with `$old_tt_ids` empty.

### Which hook to use

| You need | Hook |
|---|---|
| Signups only, and nothing about the answer | `wp_insert_comment`, filtered to `Rsvp::COMMENT_TYPE` |
| The answer, or cancellations, or both | `set_object_terms`, filtered to `Status::TAXONOMY` |

Reach for the second unless you are certain you only care that a comment
appeared. Starting with the first and adding the second later means going
back through whatever you already synced.

### The statuses

`attending`, `not_attending` and `waiting_list`, plus `no_status` for a
response that has none. They are the cases of the `Rsvp\Response\Status`
enum, so compare against `Status::ATTENDING->value` rather than retyping the
string.

A waiting-list entry becoming `attending` because a place opened up arrives
as an ordinary status change, indistinguishable from the person changing
their own answer. If that distinction matters, read the flags on the RSVP.

### Reading the rest of the response

The comment ID is the RSVP ID everywhere else in this document. Guest counts
and anonymous state live in comment meta, the identity source is a term
(see [RSVP providers](#rsvp-providers-identity-sources)), and yes/no markers
are flags (see [RSVP flags](#rsvp-flags)). Querying alongside ordinary
comments has its own rules, covered in
[Comment-query coexistence](#comment-query-coexistence).

## Further reading

- Per-hook reference: [`docs/developer/hooks/`](../hooks/) (auto-regenerated by
  CI from the docblock above each `apply_filters()` / `do_action()` call).
- Hook naming conventions:
  [`docs/developer/hooks-naming-convention.md`](../hooks-naming-convention.md).
