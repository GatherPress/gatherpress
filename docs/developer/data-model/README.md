# Data model

Where GatherPress puts things: which post types and taxonomies it registers, which meta keys it writes, the custom tables it creates, and the REST routes it exposes.

This is a reference for reading and extending the data, not a guide to any one feature. For how to put these features on *your own* post types rather than GatherPress's, see [post type supports](../post-type-supports/README.md).

## Post types

| Post type | What it is |
|---|---|
| `gatherpress_event` | An event. Declares `gatherpress-event-date`, `gatherpress-rsvp`, `gatherpress-venue` and `gatherpress-online-event` |
| `gatherpress_venue` | A place. Declares `gatherpress-venue-information` and `gatherpress-venue-map` |
| `gatherpress_override` | One date's overrides of a repeating event. Not public. Declares `title`, `editor`, `excerpt`, `thumbnail` and `custom-fields`, and no event supports, so it is never an event itself. See [Per-occurrence overrides](#per-occurrence-overrides) |

Neither slug is load-bearing. GatherPress checks `post_type_supports()` rather than comparing post types, so a companion plugin's own post type gets the same behavior by declaring the same supports. Code that hardcodes `gatherpress_event` is code that breaks for those users.

## Taxonomies

Two are public. The rest are internal plumbing, hidden from the UI, and are prefixed with an underscore to say so.

| Taxonomy | On | Public | Purpose |
|---|---|---|---|
| `gatherpress_topic` | Events | Yes | Hierarchical topics. The archive slug is the `topics_url` setting |
| `_gatherpress_venue` | Events | No | Ties an event to its venue. One term per published venue post |
| `_gatherpress_rsvp_status` | RSVP comments | No | The response: `attending`, `not_attending`, `waiting_list`, `no_status` |
| `_gatherpress_rsvp_provider` | RSVP comments | No | How the person was identified. One term per provider class |
| `_gatherpress_rsvp_flag` | RSVP comments | No | Yes/no markers such as `checked-in` and `no-show` |

The three RSVP taxonomies are on *comments*, not posts, because an RSVP is a comment. [The RSVP docs](../rsvp/README.md) cover that in full. None of the three is in the REST API: GatherPress reads them in PHP, and its own routes report each response's status.

`_gatherpress_venue` is not venue-specific machinery. It is produced by the `gatherpress-shadow-source` support, which keeps one hidden term per published post of a given type, in lockstep with its slug and title. Any post type can declare it (productions, organizers, sponsors) and get the same event-tagging behavior. The leading underscore on a term slug (`_my-venue`) is what distinguishes a real shadow term from a sentinel like `online-event`.

## Post meta

### Events

| Key | Notes |
|---|---|
| `gatherpress_datetime` | The canonical JSON blob of start, end and timezone |
| `gatherpress_datetime_start`, `gatherpress_datetime_end` | Local times |
| `gatherpress_datetime_start_gmt`, `gatherpress_datetime_end_gmt` | UTC equivalents |
| `gatherpress_timezone`, `gatherpress_show_timezone` | The event's zone, and whether to print it |
| `gatherpress_is_all_day` | All-day events skip the time entirely |
| `gatherpress_rule` | Repeat rules, one meta row per rule. See [Repeat rules](#repeat-rules) |
| `_gatherpress_rule_venue` | The ID of each venue term the event has only because a repeat rule is held there, one row per term. See [A rule's venue](#a-rules-venue) |
| `gatherpress_occurrence_url_keys` | The dates an event's occurrences moved to on their own, each with the occurrence's recurrence ID, so their earlier URLs redirect |
| `gatherpress_earlier_title` | The titles a repeating event had before, one meta row per rename, each a `title` and `until`, when it was replaced, in GMT. See [Per-occurrence overrides](#per-occurrence-overrides) |
| `_gatherpress_occurrence_dates` | On a `gatherpress_override` post, the local `start` and `end` its occurrence moved to. See [Per-occurrence overrides](#per-occurrence-overrides) |
| `_gatherpress_default_status_chosen` | On a `gatherpress_override` post, `1` when its occurrence was set to the default status, scheduled. Every override gets that status's term, so without this meta the occurrence follows its series |
| `gatherpress_occurrence_aliases` | The recurrence IDs a schedule change replaced, each with the current one, so earlier URLs still find their occurrence. Each is kept for a year after the date it replaced, up to 5,000 per event. See [Through REST](#through-rest-gatherpress_repeat) |
| `_gatherpress_logistics_change` | The change to the date, time, timezone or venue, or to a canceled, postponed, rescheduled or moved online status, that attendees haven't been told about yet, on the event, or on the `gatherpress_override` post for a change to one occurrence. The editor offers to email them about it. Dropped once the message is sent, the values are put back, or the post is no longer published |
| `_gatherpress_pending_rsvp_choices` | What a schedule change should still do with the RSVPs of occurrences it removed, by recurrence ID. Dropped once it's done |
| `_gatherpress_unsent_rsvp_changes` | The removed occurrence of each RSVP that was moved or canceled without its attendee being emailed yet, or is about to be, by the RSVP's comment ID. Dropped once the email is queued |
| `gatherpress_enable_rsvp` | Whether RSVPs are open |
| `gatherpress_enable_anonymous_rsvp` | Whether a person may hide their name |
| `gatherpress_enable_open_rsvp` | Whether logged-out visitors may RSVP by email |
| `gatherpress_capacity` | Capacity. `0` means unlimited |
| `gatherpress_guest_limit` | Guests per RSVP. `0` means none |
| `gatherpress_online_event_link` | The joining link, shown only to attendees |
| `gatherpress_rsvp_form_schemas` | The RSVP form's custom field definitions, keyed by form id |
| `gatherpress_event_reminder_sent` | For each reminder timing, the UTC start it was last queued for, so each timing reminds one start once |
| `gatherpress_event_reminder_sent_occurrences` | The same for each occurrence of a repeating event |

`gatherpress_datetime` is the canonical value the editor and REST write. The [events table](#the-events-table) is derived from it and is what queries read.

The two limit keys are enforced server-side on every write, including from WP-CLI. An RSVP asking for more guests than `gatherpress_guest_limit` allows is not rejected. It is clamped, and the caller still gets a success response.

### Venues

Five keys are editor-writable, registered `show_in_rest` so they can be bound to blocks through `core/post-meta`: `gatherpress_address`, `gatherpress_latitude`, `gatherpress_longitude`, `gatherpress_phone`, `gatherpress_website`.

`gatherpress_manual_coordinates` is an editor-writable boolean. While it is true, the coordinates are set by hand: neither the editor nor the geocode cron overwrites `gatherpress_latitude` and `gatherpress_longitude` from the address.

Eight more hold the structured address the geocoder derives from `gatherpress_address`: `gatherpress_house_number`, `gatherpress_street`, `gatherpress_city`, `gatherpress_county`, `gatherpress_state`, `gatherpress_postcode`, `gatherpress_country`, `gatherpress_country_code`. These are readable over REST but **not writable**. REST writes are silently stripped, because the geocode cron owns them. Write `gatherpress_address` and let the cron fill the rest.

Both lists exist as constants (`Venue\Meta::EDITOR_WRITABLE_FIELDS` and `::STRUCTURED_ADDRESS_FIELDS`) and are the single source of truth. Read them rather than retyping the keys.

## Comment meta

RSVPs are comments of type `gatherpress_rsvp`. Their extras live in comment meta:

| Key | Notes |
|---|---|
| `gatherpress_rsvp_guests` | Guest count. Deleted rather than set to `0` |
| `gatherpress_custom_<field>` | One row per answered custom field, named from the form schema |
| `gatherpress_rsvp_anonymous` | `1` when the person is hidden from the public list |
| `gatherpress_rsvp_external_id` | The ID of a person from a provider with `EXTERNAL_ID` identities. [Looked up through a table](#rsvp-external-ids) |
| `gatherpress_event_updates_opt_in` | Whether this response wants event email |
| `_gatherpress_schedule_heard` | The occurrence the attendee last heard of, after a schedule change moved, removed or brought it back. Dropped when the email about it is queued |
| `_gatherpress_schedule_moved` | What that queued email says about this RSVP. Dropped once it's sent |
| `_gatherpress_schedule_removed` | The occurrence the attendee was told is gone. Dropped once they're told that it's back or moved, or change their RSVP |
| `gatherpress_rsvp_moved_to` | On an RSVP that a schedule change moved to another occurrence, the comment ID of the RSVP that replaced it. See [the RSVP docs](../rsvp/README.md#rsvps-per-occurrence-of-a-repeating-event) |

Custom field answers are covered in [the RSVP docs](../rsvp/README.md#custom-fields-and-the-form-schema), including the schema they are validated against and how a companion plugin supplies one.

The status is **not** in comment meta. It is a term. Reading it with `get_comment_meta()` returns nothing.

## User meta

Four keys, all written from the user's own profile screen and all optional:

| Key | Notes |
|---|---|
| `gatherpress_timezone` | Overrides the site timezone when displaying dates to this person |
| `gatherpress_time_format` | Overrides the site time format |
| `gatherpress_event_updates_opt_in` | Whether this person receives event notification email |
| `gatherpress_event_reminders_opt_in` | Whether this person receives reminder email before events they attend |

GatherPress falls back to the site's own settings for any that are unset, so nothing needs to be seeded when a user is created.

Admin list tables also store per-user screen options under the usual `{$screen}_per_page` convention. That is core's mechanism, not GatherPress's, but it is user meta the plugin leaves behind, so uninstall accounts for it.

## The events table

GatherPress creates `{$wpdb->prefix}gatherpress_events` in `Setup::create_tables()` via `dbDelta()`, along with the [occurrence index](#the-occurrence-index):

```sql
CREATE TABLE {$prefix}gatherpress_events (
    post_id            bigint(20) unsigned NOT NULL default '0',
    datetime_start     datetime NOT NULL default '0000-00-00 00:00:00',
    datetime_start_gmt datetime NOT NULL default '0000-00-00 00:00:00',
    datetime_end       datetime NOT NULL default '0000-00-00 00:00:00',
    datetime_end_gmt   datetime NOT NULL default '0000-00-00 00:00:00',
    timezone           varchar(255) default NULL,
    PRIMARY KEY  (post_id),
    KEY datetime_start_gmt (datetime_start_gmt),
    KEY datetime_end_gmt (datetime_end_gmt)
);
```

**The table does not replace the meta, it serves a different job.** `gatherpress_datetime` post meta is the canonical value: it is what the editor and the REST API write, and it is the representation that travels with the content. The table is derived from it, and exists for querying and scale.

Every event query is a date-range query: upcoming, past, between two dates, ordered by start. `wp_postmeta` stores values as `longtext` with no useful index, so a range comparison means casting every row. Indexed `datetime` columns turn that into a normal range scan, and keep doing so as an install grows.

**The two stay in step automatically.** On `wp_after_insert_post`, `Event\Setup::set_datetimes()` reads the `gatherpress_datetime` meta and writes the table row from it. Update the meta and the table follows; nothing has to write both by hand.

`Event\Query` joins the table into `WP_Query` through the standard SQL clause filters, so the usual query API keeps working and blocks and Query Loops behave normally. Nothing reads the table directly.

The GMT columns are what queries sort and filter on. The local columns exist for display, so a listing does not have to convert every row back.

On multisite the table is per-site: every site in the network gets its own.

## The occurrence index

`{$wpdb->prefix}gatherpress_occurrence_index` holds one row per occurrence of every event: one row for an event without rules, and one per occurrence for a repeating event. It exists so queries can join on an event's occurrences like any other row. `Event\Occurrence\Index` owns it.

```sql
CREATE TABLE {$prefix}gatherpress_occurrence_index (
    post_id            bigint(20) unsigned NOT NULL default '0',
    recurrence_id      varchar(15) NOT NULL default '',
    datetime_start     datetime NOT NULL default '0000-00-00 00:00:00',
    datetime_start_gmt datetime NOT NULL default '0000-00-00 00:00:00',
    datetime_end       datetime NOT NULL default '0000-00-00 00:00:00',
    datetime_end_gmt   datetime NOT NULL default '0000-00-00 00:00:00',
    timezone           varchar(64) NOT NULL default '',
    status             varchar(200) NOT NULL default '',
    past_horizon       tinyint(1) unsigned NOT NULL default '0',
    venue_term_id      bigint(20) NOT NULL default '0',
    PRIMARY KEY  (post_id,recurrence_id,datetime_start_gmt),
    KEY datetime_start_gmt (datetime_start_gmt),
    KEY datetime_end_gmt (datetime_end_gmt)
);
```

**It is a cache.** The rules, the saved dates and the status terms are the source of truth, and any event's rows can be rebuilt from them. Nothing keys on a row: per-occurrence pages and RSVPs find an occurrence by its event and key through `Occurrences::find()`, so an occurrence beyond the index still has its page. It takes no RSVPs until the index reaches it, as described below.

**It holds each occurrence's status.** `status` is the event status slug the occurrence shows: its own, or else its event's. Most occurrences have no post, so they have no terms a query could join; the column lets a list pass canceled occurrences with a plain comparison. It is a copy. To read or change a status, use `Event\Status` and `Event\Occurrence\Status`, never the column. An event with several statuses has the one `Event\Status::get()` returns, with the highest priority. A plugin that adds or removes a status with `gatherpress_event_statuses`, or changes one's priority, sees it in an event's rows once that event is next rebuilt.

**It stays small.** Rows hold occurrences only, never post content. Past rows are kept, since they are history. Future rows reach only as far as the horizon, 12 months by default (filter `gatherpress_event_occurrence_index_horizon`), so an open-ended series never fills the table. One row can be past it: when an event's occurrences left within the horizon are all canceled, or will be within a week, the next one going ahead is stored with `past_horizon` set to 1. Only a list that shows each event once, without a month or window, reads that row. The admin list's picker of an event's occurrences offers it too, since that list shows it. **Any other query on the table must add `past_horizon = 0`.** The row holds the next occurrence the rules and statuses give, so a plugin that picks another with `gatherpress_event_occurrence_primary` changes the event's own link but not the list. A calendar that shows days past the horizon works a repeating event's occurrences out from its rules when it is viewed (`Calendar\Projection`), up to 60 months ahead by default (filter `gatherpress_calendar_projection_months`), and shows them without links to the event or blocks that act on it (RSVP, Add to Calendar, Online Event; filter `gatherpress_calendar_projection_action_blocks`), though an entry's modal still opens; its Next link stops where nothing later has an occurrence to show. An occurrence past the horizon takes no RSVPs anywhere (`Rsvp::is_enabled()` is false for it) until the horizon reaches it. A series' first occurrence is the exception to both: it has a row however far ahead it is (`Occurrences::is_indexed()`), so it shows as any stored occurrence does and takes RSVPs. Nothing more is stored, and lists and Query Loops still end at the horizon. The local columns are in each occurrence's own timezone, named in `timezone`.

**It keeps itself current:**

- Saving an event's occurrences rebuilds its rows, and every rule write saves the occurrences. A published event with rules rebuilds from today on, since its past can't change.
- Setting, changing or removing the status of an event or of one occurrence updates its rows' `status` in the same request (`Event\Occurrence\Index_Status`), past rows included, and stores or deletes the row past the horizon. Publishing, drafting, moving or deleting an occurrence's override does too.
- Rule meta written directly, such as by an import, rebuilds the event at the end of the request.
- Deleting an event deletes its rows.
- A write that fails for one event, or a plugin's `gatherpress_event_occurrences` filter that throws, affects that event only (`Occurrence\Index_Retries`). The index stays ready, and an error thrown is written to the PHP error log rather than stopping the save. The event's rows are written again in full when the request ends, then by cron, up to 50 events every 5 minutes, until 5 of an event's retries by cron have failed, and by the daily cron. Until one works, that event can be missing from lists or show old dates. After 5 failed retries by cron, the whole index is built again, except for an event whose filter throws, since a build would only meet the same error: it stays listed for the daily cron. A build that meets such an event lists it and goes on, so the index is still built for the others.
- A deleted rule, including one removed from every event at once by `delete_post_meta_by_key()`, rebuilds its event at the end of the request.
- A daily cron moves published, private and scheduled repeating events' rows forward with the horizon, 50 events per run, adding only the occurrences after each event's last row, checks whether each still needs its row past the horizon, and writes the statuses again, in case two changes at the same moment left one out of date.

**Each site schedules its own build on its first request** after updating, not on an admin visit, and cron runs it, so no viewer waits for it: one statement copies every event in from `gatherpress_events` with its post type's default status, one per event status sets `status` for the events that have it, then the events with rules are expanded 50 at a time. A page view does the work only on a site without events, where there is nothing to wait for, or where cron hasn't run the build within 10 minutes or it can't be scheduled, and then one batch at a time, each scheduled for cron first. `Occurrence\Index::is_ready()` says whether a site's index is built, and queries use it only once it is. The index only caches what the rules and the events table say, so a failure that can't be kept to known events, or an event that keeps failing, marks it unready, and it is built again from empty. The table is dropped when a site is deleted and on uninstall.

Its state lives in these options: `gatherpress_occurrence_index_schema` (the schema version, set once a build is published), `gatherpress_occurrence_index_build_cursor` (the last event a running build has expanded), `gatherpress_occurrence_index_lock` (the build lock), `gatherpress_occurrence_index_stale` (the time the whole index went stale, or empty when it hasn't since the last build started), `gatherpress_occurrence_index_extend_state` (the daily run's progress) and one `gatherpress_occurrence_index_retry_{post ID}` for each event to retry. Three cron actions do the work: `gatherpress_event_occurrence_index_build` starts a build and runs its batches, `gatherpress_event_occurrence_index_retry` retries events, and `gatherpress_event_occurrence_index_extend` runs the daily run's. A cron run works through batches of 50 repeating events, starts no more after 20 seconds, and leaves the rest to the next run, which for the daily run gets the post ID it starts after. A page view that stands in for cron runs one batch.

### Queries list each occurrence

Front-end event queries that join `gatherpress_events` join the index instead, so a repeating event comes back once per occurrence: upcoming and past lists, the month and date filters, and the calendar. Pagination counts occurrences. The index is joined under the events table's name and has its columns, so every condition on `gatherpress_events`, including one a plugin adds in a later `posts_clauses` callback, applies to each occurrence, and a query grouped by post, such as one filtering by several terms, is grouped by occurrence too. Rows that start at the same moment are ordered by post and occurrence key, in the list's direction.

A query joins the events table when it lists upcoming or past events or filters by event dates. An event query without either, such as a Query Loop listing every event, stays one row per event unless it sets `gatherpress_event_per_occurrence` to true, which joins the index itself.

An Event Query block lists each occurrence as any other list does, unless its **Show Repeating Events Once** option is on, which saves `gatherpress_event_per_occurrence` as `0` in the block's `query` attribute. A block without the setting leaves the query's default alone. The editor preview sends REST the value the page uses, so it lists what the page does.

The calendar counts entries, each post or occurrence, against `gatherpress_calendar_posts_per_page` (500 by default). It selects only each entry's ID and occurrence and loads each post once. An event calendar that reads the occurrence index lists its entries earliest first, so a view past the limit loses its last occurrences. Any other calendar, including an event calendar before the index is built, keeps its Query block's order.

These stay one row per event:

- Queries for IDs (`fields => ids`), since duplicate IDs carry no occurrences. Reminders, the iCal feed, abilities and `Event\Query::get_events_list()` query IDs.
- The admin, REST and AJAX requests, feeds (every query while one is served), and an event's own page.
- Queries for every event at once (`posts_per_page => -1` or `nopaging`), since a row per occurrence of every series can run out of memory.
- Any query that sets `gatherpress_event_per_occurrence` to false (or `0`). Setting it to true (or `1`) turns the index on where it would otherwise be off, including for a query of every event.

A one-row-per-event list still reads its upcoming or past filter, its month filter and its date window from the index, since the events table holds only a series' first occurrence: an event is upcoming while any of its occurrences is, and past once any of them is, so a running series appears in both, and it is in a month or window when any of its occurrences overlaps it. Upcoming orders by each event's next occurrence and past by its latest, and each row carries that occurrence as its `gatherpress_occurrence_*` properties, so the Event Date block shows the occurrence the list is about rather than a series' first. A list of every event filtered by a month or date window shows each event's earliest occurrence in it. Events that show the same occurrence are ordered by ID, so pages don't repeat or skip one. The admin's Upcoming and Past counts match.

Until a site's index is built, queries keep using `gatherpress_events`.

**Each row knows its occurrence.** A row selects its occurrence as `gatherpress_occurrence_*` properties on the post. While the loop's global `$post` is that row, `Event::get_datetime()` and `Event::is_all_day()` return that occurrence, so the Event Date and Add to Calendar blocks show it. A nested Query Loop block doesn't disturb that, since WordPress restores the global `$post` after each dynamic block renders. A nested loop run outside a block, such as in a PHP template, ends with `wp_reset_postdata()`, which puts back the main query's post rather than the outer loop's row. `$post` stays that post, but `Event::get_datetime()` for the outer loop's event still returns the row's occurrence, which `Occurrence\Current` keeps for each running loop. `Event::get_saved_datetime()` always returns the saved dates, the series' first occurrence. `Event\Occurrence\Current` reads the row and lets the calendar, which renders entries from plain posts, set an entry's occurrence while it renders.

## Occurrences

An event post is a series, and an occurrence is one date it takes place. Without repeat rules, an event is a series of one. `Event::occurrences()` returns the event's `Event\Occurrence\Occurrences`, which is where code asks for its occurrences:

- `in_range( $from, $to )` returns the `Event\Occurrence\Occurrence` objects that overlap a range, in start order.
- `find( $recurrence_id )` returns one occurrence by its recurrence ID, or `null`.
- `on_day( $day )` returns the first occurrence that starts on a date in the event's timezone, or `null`.
- `primary()` returns the series' primary occurrence, the one it shows by default: the first that has not ended, preferring one that is not canceled, or the last when all have ended.
- The static `Occurrences::recurrence_id( $start, $is_all_day )` builds a recurrence ID: the local start as `Ymd\THis` (the RFC 5545 `RECURRENCE-ID` form), or the local date as `Ymd` for an all-day occurrence.

Each occurrence carries its series post ID, its recurrence ID, its start and end in the event's timezone, whether it lasts all day, and its status (an event status slug, so `is_canceled()` works per occurrence). Today the one occurrence is read from the event's saved dates, in the event's own timezone rather than a viewer's preference, and takes the event's status. The `gatherpress_event_occurrences`, `gatherpress_event_occurrence_by_recurrence_id` and `gatherpress_event_occurrence_primary` filters let repeat rules supply more occurrences without callers changing.

### Repeat rules

An event can have `gatherpress_rule` meta: one row per rule, read through `Event::rules()`. Once an event has at least one valid rule, its valid rules decide its occurrences and the event's saved datetimes are not read for occurrences. A rule with no `rrule` supplies just its one occurrence. An event without valid rules is a series of one, as above.

```php
array(
	'change_id'  => 'b9e2…',                 // the schedule change that created the rule
	'starts_on'  => '2026-12-11',             // local date, always an occurrence of the series
	'ends_on'    => null,                     // local date, inclusive; null means open-ended
	'rrule'      => 'FREQ=MONTHLY;BYDAY=2FR', // the date pattern only; null means only starts_on
	'is_all_day' => false,
	'times'      => array( '20:00' ),         // local times of day; empty when all day
	'timezone'   => 'America/New_York',
	'duration'   => 120,                      // minutes; whole days of 1440 when all day
	'venue'      => 42,                       // ID of a venue term; left out when the rule follows the event's venue
)
```

`rrule` supports a strict subset of RFC 5545, listed in `Rules::FREQUENCIES` and `Rules::WEEKDAYS`:

- `FREQ`: `DAILY`, `WEEKLY`, `MONTHLY` or `YEARLY`, with an optional `INTERVAL` up to 1000. A yearly rule from February 29 has occurrences only in leap years, so it skips 2100
- `BYDAY`: for `WEEKLY`, one or more weekdays. For `MONTHLY`, one ordinal weekday, `1` to `4` or `-1` for the last, such as `2FR`
- `BYMONTHDAY`: for `MONTHLY`, `1` to `31`. A month without that day is skipped
- `WKST`: the weekday a week starts on, `MO` when left out. It changes a weekly rule's occurrences only when the `INTERVAL` is more than 1: `FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,MO` from Sunday, November 29, 2026 gives November 29 and December 7 with `WKST=MO`, and November 29 and 30 with `WKST=SU`. With `BYDAY=MO` alone, the first Monday is December 7 with `WKST=MO` and November 30 with `WKST=SU`

A rule ends on `ends_on`, so `UNTIL` and `COUNT` are not accepted, and an occurrence lasts at most 366 days. A rule has at most 24 times of day, a limit the `gatherpress_event_rule_max_times` filter can change. A part the pattern leaves out comes from `starts_on`: a weekly rule repeats on its weekday, a monthly one on its day of the month. A row that isn't a valid rule, or whose pattern can never produce an occurrence after `starts_on`, is left out. `Rule::rrule()` returns the pattern in one canonical form.

Each occurrence is built from its own local date and time in the rule's timezone, so a clock change on one occurrence never shifts the occurrences after it. A rule's `duration` is minutes by the clock, not minutes that pass: 10:00 pm to 4:00 am is `360`, also on a night the clocks change. A time in a spring-forward gap starts after the gap, and its recurrence ID uses that shifted start. The rule keeps the time as entered, so an event first at 2:30 am on that night shows 3:30 am, and its later occurrences start at 2:30 am. An all-day occurrence ends at 23:59:59 local on its last day.

#### A rule's venue

A rule can hold its occurrences at another venue than the event's, such as after a series moves. Its `venue` is the ID of a term in the event type's venue taxonomy, so renaming, trashing or restoring a venue changes nothing on its events. An occurrence shows its override's venue, then its rule's, then the event's. A rule's venue replaces the event's venue but not its `online-event` term. An occurrence whose rule names a deleted venue shows none, and a new venue with the same name is another venue. An export has the slug instead, which the import turns into the ID that venue has there.

The event has the term of each rule's venue beside its own, so a `tax_query` or a venue's page finds the series. `_gatherpress_rule_venue` meta says which terms it has only for that. `Event\Repeat\Venues` keeps both in step with the rules and with the event's own venue, and leaves those terms out of `get_the_terms()` and of `/wp/v2/_gatherpress_venue?post=<id>`. **`wp_get_object_terms()` and a direct query return them all**, so read an event's venue with `get_the_terms()`.

A list filtered by a venue leaves out the occurrences held somewhere else (`Event\Occurrence\Venue_Filter`), through the index's `venue_term_id`: the rule's venue term, or `0` for the event's own. That covers a filter with the `IN` operator on venues, not on `online-event`, alone, combined with others by `AND`, or as one of several venues joined by `OR`. Any other filter by venue, such as `NOT IN`, applies to the event as a whole.

#### Writing rules

Rules change only through three methods on `Event::rules()`, each returning `true` or a `WP_Error` that says why the change was refused:

- `replace( $rows, $before_publish = false )` replaces every rule. It is for drafts and events that haven't started, and refuses a published or private event that is under way (`is_under_way()`): its saved start has passed, its rules' first occurrence has started, or a rule starts before today. `$before_publish` is for a caller that decided before the same request published the event, such as a REST save that publishes it, so the new status doesn't count.
- `change_from( $date, $rows, $seed = null )` changes the schedule from a local `Y-m-d` date on. Rules with occurrences from `$date` on end the day before it, a rule that starts on or after `$date` is removed, and the new rules must start on or after it. An event without rules keeps its saved date as a rule of that one occurrence, and the change is refused if that occurrence can't be a rule, such as one lasting longer than 366 days. `$seed`, from `seed_rows()` read before the request saved new dates, keeps that occurrence as it was then. On a published or private event, `$date` must be after today in the event's timezone and in every rule's, so no occurrence that has happened, or is happening today, changes. Changing a single occurrence, such as cancelling tonight's, waits for the exceptions table.
- `stop( $date, $seed = null )` ends every rule the day before `$date`. A change before the event's first occurrence that adds no rules is refused, since it would leave the event without occurrences.

Each write holds a lock on the event's rules and reads them from the database once it has it, so two writes at once run in turn. A write that can't get the lock returns `gatherpress_rules_busy`. `locked()` runs a caller's own check and write under the same lock, and `refusal_for( $rows, $date, $seed )` runs the write's final check without writing, so a caller can refuse before it saves anything else.

Every write also refuses rules in different timezones whose occurrences overlap. A key is a local date and time, so two of their occurrences could share one, and a key is an occurrence's link and its RSVPs' identity. A change into another timezone ends the old rules the day before the new ones start, so it is allowed, unless a skipped local hour moves the old rules' last showtime onto a key the new rules use.

```php
$result = $event->rules()->change_from(
	'2027-03-01',
	array(
		array(
			'starts_on' => '2027-03-04',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
			'times'     => array( '19:00' ),
			'timezone'  => 'America/New_York',
			'duration'  => 90,
		),
	)
);
```

The new rows are validated, stored in canonical form, and share one new `change_id` with the rules the change ends, so a change records what it started and what it stopped. Rows that aren't valid rules, such as one written by a later version, are kept as they were, and a rule the change keeps keeps any keys this version doesn't know. An event has at most 100 rules, a limit the `gatherpress_event_rules_max_count` filter can change, and a write that would leave more is refused.

Every write marks the event as modified, so subscribed calendars take the new schedule. After it, the event's saved datetimes, timezone, all-day flag and the editor's `gatherpress_datetime` move to the series' first occurrence, so the next save of the event keeps them. Lists, calendars, the event page and the editor still read those, so they show a series by its first occurrence, and treat it as past once that occurrence has passed, until occurrences are expanded in `WP_Query`. Changing the dates of an event that has rules but hasn't started moves its rules with it, from any client: a REST save that sends new `gatherpress_datetime` without `gatherpress_repeat` sends the saved pattern for it, so the rules start on the new occurrence at its time and length. A pattern's day that came from the first occurrence, such as a weekly pattern on its weekday or a monthly one on its day, moves to the new occurrence's; a day picked apart from it stays. That holds for a pattern a save sends with new dates too: a weekly pattern on Monday sent with a start moved from a Monday to a Wednesday repeats on Wednesdays. Turning all day on or off is a date change too. A started series' first occurrence is fixed, so its occurrences stay on it, and a schedule the field reports as not `showable`, or one whose rules have all ended, is left as it is.

#### Through REST: `gatherpress_repeat`

Every event post type has a `gatherpress_repeat` REST field, which the editor reads with the post and saves with its Save button.

Reading it describes the schedule as one pattern:

- `pattern`: the first rule with occurrences from tomorrow on, the first occurrence an edit can change. When every rule is history, the last one.
- `scheduled`: a second such rule, starting after the first ends, such as a change from next month.
- `ended`: whether every rule is history.
- `continues`: whether `pattern` carries on from the rule before it, unchanged. It's true after a save that only changed when the series ends or canceled a scheduled change, which splits the rule, so `starts_on` isn't when the schedule began.
- `showable`: whether one pattern can show the schedule. It's false for more than two live rules, two that run at once, several times of day, or a rule in another timezone than the event.
- `earlier`: the schedules before `pattern`, the newest first, to someone who can edit the event and empty to anyone else. Rules that carry on one another are one schedule, and those `pattern` carries on aren't listed. `ends_on` is the last date of the schedule's pattern, not the day before the change that ended it. An occurrence moved or canceled on its own doesn't change it. `frequency` is `null` for an event that didn't repeat yet. Each also has `showable`, which is false for several times of day or a rule in another timezone than the event. It's read-only, so a save ignores it.

Each pattern has `starts_on`, `ends_on`, `frequency`, `interval`, `weekdays`, `month_day`, `ordinal_weekday`, `times`, `duration`, `is_all_day`, `timezone`, `venue` and `venue_name`. The last two are `0` and empty to anyone who can't edit the event, since the venue can be a draft. A password-protected event hides it like its occurrences.

Writing it takes `{ "pattern": { … } | null, "from": "Y-m-d", "scheduled": null }`. A bare `null` is rejected; `{ "pattern": null }` stops the event repeating. A pattern has `frequency`, and optionally `interval`, `weekdays`, `month_day` or `ordinal_weekday`, `ends_on`, `times`, `duration` and `venue`. A `venue` that isn't the ID of an existing venue term is refused, unless a rule of the event already has it, so a schedule whose venue was deleted can still be saved. One left out or `0` follows the event's venue, so send back the one that was read to keep it. Changing only the venue keeps the cycle, so every other week stays the same weeks. The field's REST schema checks each key's type and range, so a value such as `"interval": 0` or a time of `25:00` is refused with `rest_invalid_param`. When a schedule is created or replaced, the rule always takes its time of day and length from the event's dates (`meta.gatherpress_datetime`, in the same request or saved), and `times` and `duration` are ignored, so send the dates to set them. `times` and `duration` only override the event's dates in a change to a started event. A value without a `pattern` key is refused.

- An event that wasn't both published and started before the request gets its rules replaced, starting on its start date, so a first publish keeps the dates entered.
- A published event that has started changes from `from`, tomorrow in its timezone by default. A new weekly or monthly pattern must name its days, and a yearly one keeps the series' anniversary. The new rule starts on its first matching occurrence on or after `from`, so every other Thursday from a Saturday starts on the next Thursday.
- A weekly rule's week start (`WKST`) comes from the event's existing weekly rule, so a schedule keeps its occurrences when the site's "Week Starts On" setting changes. A new weekly schedule takes that setting.
- `rsvps` says what happens to the RSVPs of occurrences the save removes: `keep` (the default), `next`, `same_month` or `cancel`, as a `default` and by recurrence ID in `occurrences`. It's carried out once the rules are written, so it never undoes them, and isn't returned. See [RSVPs per occurrence](../rsvp/README.md#rsvps-per-occurrence-of-a-repeating-event).
- A pattern equal to the current rule changes nothing. Bringing its end date earlier ends it there, and extending or clearing the end continues its cycle, so every other week stays aligned.
- A scheduled change is kept through an edit to the current pattern, whether `scheduled` is left out or sent back as read, on an event that has started or not. Only `null` removes it. While a change is scheduled, the current rule ends the day before the change date. A read reports the series' end as the pattern's `ends_on` instead, the scheduled change's end, when the current pattern has no occurrence between its end and the change, so removing the change keeps the series going.
- An event without the editor's `gatherpress_datetime`, such as one imported, uses its saved dates.
- An occurrence stays the same occurrence when a schedule change gives it a new date or time. After each change to a published series, occurrences both schedules have keep their IDs, and each occurrence only the old schedule had carries over to one only the new schedule has. Occurrences on the same local day go together first. Then, when each rule in force where the schedules differ is weekly, every day or a single date, so do those in the same week. Weeks start on Monday, unless another weekday suits the change better. It has to match as many occurrences, or one fewer, and leave fewer of the first seven days' occurrences without a match, for at most a day farther on average. Or, leaving as many, it has to move occurrences both less far and less far earlier, or move them all earlier and at least two days less far on average. So Mondays and Wednesdays that become Thursdays and Fridays each stay in their week, and Sundays that become Mondays move a day later, not six days earlier. Within a day or week they pair in order, with the least time between them in all. The occurrences left of any day that keeps none of its own go to the nearest day with one to take, between the old schedule's days on either side, or the later of two as near. A dropped occurrence without one keeps its RSVPs, so a schedule with fewer or more occurrences doesn't move RSVPs weeks away, and no occurrence is carried onto one the old schedule had. Nor is one carried onto an occurrence that comes back with records of its own, kept when an earlier change removed it: an RSVP or other comment, approved or pending, or an override, even a draft. The occurrence that would have gone there becomes a removed one, and keeps its own. If those records can't be read, the save fails with `gatherpress_rules_not_carried`. The preview's `blocked` says when a change has one. An occurrence is only taken as dropped if the new schedule no longer has it, even past the occurrences compared; the rest keep their RSVPs on the dropped occurrence. The old ID becomes an alias of the new one in `gatherpress_occurrence_aliases` post meta, kept one step from the current ID, and `gatherpress_event_occurrences_carry_result` is applied with the mapping. Each change, even one that moves nothing, drops the aliases whose old date is more than a year past (`Aliases::RETENTION`), then any over 5,000 (`Aliases::MAX_ALIASES`), those from earlier changes with old dates furthest from today first. A link to a dropped alias's date no longer finds the occurrence it became. RSVPs move with their occurrence. When the new schedule has fewer occurrences, the old ones past its end carry nowhere and become removed occurrences. `Event\Occurrence\Aliases` does this on `gatherpress_event_rules_write_result`, which is applied after every rules write.
- Rules in different timezones whose occurrences overlap are refused, as described above. A schedule change ends one rule before the next starts, so it can still move a series to a new timezone.
- A schedule change and what follows its occurrences, the aliases and the RSVPs' occurrence links, are one write: they run in a savepoint, inside a transaction of their own unless the request already has one (`Event\Schedule_Transaction`), and if anything can't follow, through the `gatherpress_event_rules_write_result` and `gatherpress_event_occurrences_carry_result` filters returning `false` or a `WP_Error`, all of it is undone and the save fails with `gatherpress_rules_not_carried`. A transaction that can't begin, or whose end can't be confirmed, fails the save with `gatherpress_rules_not_saved`.
- An RSVP to an occurrence of a repeating event takes the rules lock before the RSVP lock, as everything that takes both does, and saves to its occurrence as a schedule change left it, so a change can't move the occurrence between the RSVP's check and its save.
- Two saves at once write in turn, holding a lock on the event's rules. A save whose plan was made before another save changed the rules fails with `gatherpress_repeat_changed` (409) rather than undoing that save, so the author reloads and tries again. On SQLite, such as WordPress Playground, the database has no named locks, so rule writes run without one, as RSVP status changes do.
- A save that changes no rules keeps the saved dates on the series' first occurrence, and whether a series has started is read from its rules as well as its saved dates.
- Once a published series' first occurrence has started, its saved dates always stay on that occurrence. A request that sends new dates (`meta.gatherpress_datetime`) can't move them, so change the schedule instead.
- Publishing a draft whose saved start has passed replaces its rules as a draft would, since the decision is made before the save publishes it.

The save is checked on `rest_pre_insert_{post_type}`, before anything is saved, so a schedule that can't be written fails the request with `gatherpress_invalid_repeat` and leaves the post as it was. That includes a change or replacement that would leave more rules than `gatherpress_event_rules_max_count` allows, and any save to a schedule the field reports as not `showable`, since a save could only drop the rules it can't show. `{ "pattern": null }` needs no dates, so it stops repeating even when the event has none. A write that fails after that check, such as `gatherpress_rules_busy` while another save holds the rules or `gatherpress_repeat_changed`, comes after WordPress has saved the post, so the request's other changes are already saved. A client should reload the event before retrying. Such an error is a 409 when reloading can resolve it (a busy lock, past occurrences, or `gatherpress_repeat_changed`), a 500 when the write failed, and a 400 otherwise. Autosaves don't carry the field, and rules aren't revisioned, so a preview or a restored revision doesn't change the schedule.

Direct writes of `gatherpress_rule` through `add_post_meta()`, `update_post_meta()` and `delete_post_meta()` are refused. Writes to a revision, `delete_post_meta_by_key()`, and imports that set `WP_IMPORTING`, such as the WordPress Importer, are let through, and the `gatherpress_event_rule_meta_write_allowed` filter can allow others. The meta is read-only through REST. So a copy made by a duplicate-post plugin, which writes meta with `add_post_meta()`, gets no rules: it's a single event on the original's first occurrence.

### A page for each occurrence

Each occurrence of a repeating event has a URL: the event's link plus the occurrence's recurrence ID, `/event/<slug>/<Ymd\THis>/`, or `/event/<slug>/<Ymd>/` for an all-day occurrence, the form events.wordpress.org already publishes. Without pretty permalinks it's a `gatherpress_occurrence` query arg. The page is the event's page showing that occurrence: its post carries the occurrence as a joined row does, so `Event\Occurrence\Current` reads it, and its canonical is the occurrence's URL. A loop's own rows still show their occurrences, so a Query Loop of the same series on an occurrence page shows each row's occurrence. A bookmarked occurrence a schedule change carried over redirects, with a 302, to the same occurrence's new page, and RSVP requests naming an old ID act on the occurrence it became. Lists and the calendar link each repeating row to its occurrence's page, since `post_type_link` adds the current occurrence's ID. An event without rules keeps its plain link. An occurrence page whose occurrence has ended is `noindex`, as Meetup does for past events, so search shows the occurrences still to come, except the last occurrence of a series that is over, so search still finds the series; the page still loads for links and bookmarks.

- The event's plain URL goes to the next occurrence's page, or the last one's once all have ended, so each occurrence has one URL: the event holds what its occurrences share, and isn't one of them. It's a 302, since the next occurrence changes as occurrences pass. The event's comments feed, embed, and Google and Yahoo calendar links go to that occurrence's in the same way, page numbers and query args carry over, and the sitemap lists that occurrence's URL. Its `ical` and `outlook` downloads don't redirect: they give the whole series, as [the feeds do](../custom-url-endpoints/recurring-events.md#the-ical-shape).
- An event type registered with `'rewrite' => false` names the occurrence in a query arg, `gatherpress_occurrence=<key>`. On a site with pretty permalinks, WordPress still adds a slash, comment page, feed, embed or page number to the end of that link, so `Occurrence\Pages::split_key()` takes it back out of the key.
- Embedding an occurrence's URL, on this site or another, embeds that occurrence, or the one its page redirects to. `Event\Occurrence\Embed` shows the occurrence while WordPress builds the embed. On the same site, the plain URL's embed keeps the plain URL, so it always shows the next occurrence. Another site finds an embed by loading the page, so the plain URL's redirect takes it to the next occurrence's page, and it embeds that occurrence from then on. A password-protected event's embed always keeps the plain URL, so it doesn't reveal the schedule. When the frame's URL names an occurrence, `Embed::name_date()` puts the occurrence's date in the frame's title. WordPress keeps the embeds in a post until the post is saved, so `Embed::refresh_title()` names the date again each time this site shows one, in case the occurrence moved. Another site keeps the title it got.
- Some requests stay on the plain URL: a preview by someone who can edit the event, a form sent to it, and ActivityPub requests (`Accept: application/activity+json` or `application/ld+json`), which ask for the post a server was sent. A password-protected event shows its form there, so the URL doesn't reveal the schedule.
- An ID the series has loads that occurrence, an all-day `<Ymd>` one included.
- An ID the series doesn't have, whose day still has an occurrence, goes to that day's first occurrence with a 302. That covers a `<Ymd>` URL for an occurrence with a time, and a full ID whose time moved on the same day. A `<Ymd>` URL for a day left without one goes to the occurrence a schedule change moved from it, or to the first of several that moved to the same day. A move a schedule change recorded for a full ID comes first, even when its old day still has an occurrence. Not a 301, since browsers keep those and a time change can be undone.
- Any other ID the series no longer has, within its occurrences, goes to the next occurrence after it with a 302. When none follows, it goes where the event's plain URL does: the series' next occurrence, or its last once all have ended.
- A redirect to a moved occurrence keeps the request's endpoint and query args, so an old calendar link, such as `/event/<slug>/<Ymd\THis>/ical/`, goes to the same occurrence's new one. A calendar link with a time only follows a move a schedule change recorded (`Event\Occurrence\Aliases`), and is otherwise a 404, even when its day still has an occurrence: the download would be for a different occurrence. A `<Ymd>` calendar link goes to that day's first occurrence, or to where a day left without one moved, as its page does, or is a 404 without either. The same goes for a request to the occurrence's page that prefers `text/calendar`.
- A malformed ID, or one outside the series' occurrences, is a 404.

Nothing is stored about a removed occurrence. Listing a day's several showtimes is still to come.

### Per-occurrence overrides

One occurrence of a repeating event can have its own title, content, excerpt, terms and post meta, such as a different speaker, venue or online link for one week. Anything an occurrence doesn't set comes from the series. `Event\Occurrence\Overrides` keeps them:

- **Storage.** An occurrence's overrides are a `gatherpress_override` post: a child of the series (`post_parent`), named by the occurrence's recurrence ID in lowercase (`post_name`), with the status `inherit`, as revisions have, once its changes are published, or `draft` before. The post type is hierarchical so a name only has to be unique among one series' occurrences, and an all-day occurrence's all-digit ID is kept as is rather than suffixed. It declares no event supports, so it never gets a row in the events table or the occurrence index, and its status keeps it out of term counts. It gets every taxonomy of the event post types, `_gatherpress_venue`, `gatherpress_topic` and the event status (`_gatherpress_event_status`) included. WordPress gives every override the default status, so `Event\Occurrence\Status::own()` tells one set on purpose from one that follows the series.
- **Reading.** While the series shows an occurrence, whether an occurrence's page, a list's row or a calendar entry (`Event\Occurrence\Current`), `the_title`, `single_post_title`, the content (through `content_pagination`, before its blocks render, so an occurrence's own page breaks give it pages such as `/event/book-club/20270111T190000/2/`), `get_the_excerpt`, `get_the_terms` and `get_post_metadata` read the occurrence's override wherever it sets a value. A page number is checked against the occurrence's own pages (`Occurrence\Overrides::check_page()`), and on a repeating event's plain URL against its next occurrence's, while an event behind its password is left to core's count of its own pages. `Occurrence\Pages::resolve()` runs before core's canonical redirect, so an occurrence's second page keeps its occurrence. A taxonomy the override has no terms in reads the series' terms, or for a venue [its rule's](#a-rules-venue), and `Event::is_online()` reads through `get_the_terms`, so an occurrence with its own venue is online or in person on its own. Term queries don't see an occurrence's terms: a `tax_query`, a term archive and a term's count find the series by its own terms and its rules' venues, so an occurrence whose override has another venue still lists under the venue of its rule or the series. The occurrences and schedule (`gatherpress_datetime*`, `gatherpress_timezone`, `gatherpress_is_all_day`, `gatherpress_rule`, `gatherpress_occurrence_aliases`) and WordPress's `_edit_*` and `_wp_*` meta are always the series'. The series page, the editor and REST requests without an occurrence read the series.
- **Earlier titles.** Renaming a repeating event doesn't rename its past. `Event\Occurrence\Titles` keeps the old title in the event's `gatherpress_earlier_title` meta on `post_updated`, if an occurrence ended under it, the event was published and it still has an occurrence to come, and an occurrence without a title of its own shows the first one replaced after it ended (`Titles::at()`). `Overrides::own_title()` gives the title of the occurrence being shown, whichever of the two it is, or an empty string when it's the event's. Code that reads `post_title` directly gets the event's current title, and so do search and sorting by title. In REST, an event's `gatherpress_kept_title`, in the edit context, has the `title` its last rename left on past occurrences and `until`, when it was replaced, or is null, and `POST /gatherpress/v1/event/rename-past-occurrences`, with the `post_id` and that `title` and `until`, removes it, so they show the new one.
- **Writing.** `Occurrence\Overrides::get_instance()->save( $series_id, $recurrence_id, $status )` returns the occurrence's override post ID, creating it for an occurrence the series has, or a `gatherpress_occurrence_not_found` error. A new override gets `$status`: `Occurrence\Overrides::STATUS` (the default) publishes it, and `Occurrence\Overrides::DRAFT` keeps it a draft, which the occurrence doesn't show. Set what the occurrence overrides on that post with `wp_update_post()`, `wp_set_object_terms()` and `update_post_meta()`. `delete()` removes it, so the occurrence reads everything from the series again, and `find()` looks one up. The first `find()` for a series loads all of its overrides in one query and caches them, since a list or calendar asks about many of its occurrences.
- **Upkeep.** An override follows its occurrence when a schedule change carries the occurrence over (`gatherpress_event_occurrences_carry_result`), and is deleted with its series and on uninstall with the events. One for an occurrence a schedule change removed is kept, like its RSVPs, and shows again if the occurrence comes back. An event that stops repeating keeps its overrides too, but shows none of them, in lists and in the occurrence index's `status` as on its own page, until it repeats again (`Occurrence\Overrides::repeats()`). `save()` refuses an occurrence the schedule no longer has, even one with a kept override. It checks the occurrence and creates its override, and `delete()` finds and removes one, under the event's `rules` lock, which a schedule change holds while it carries overrides, so neither acts on a schedule that changed meanwhile, and two requests at once get the same override. An override can't be trashed (`pre_trash_post`), since its occurrence could then get a second; deleting it puts the occurrence back to following the series.
- **Editing.** `Event\Occurrence\Editor` opens an override in the block editor. The `gatherpress_edit_occurrence` admin-post action (`Occurrence\Editor::link( $series_id, $recurrence_id )`, behind the **Edit Occurrence** admin bar link and the event editor's occurrence search) creates the occurrence's override as a draft and opens it, for an occurrence still on the schedule only, so a stale link to a removed occurrence doesn't open its kept override. A preview of an occurrence shows that occurrence's draft or autosave, and the event as saved rather than its own autosave, while other occurrences on the page show only their published overrides. The override is in REST at `/wp/v2/gatherpress_override` through `Event\Occurrence\Rest_Controller`, which shows one only to someone who can edit it, and editing or deleting an override takes the right to edit its event. Its `gatherpress_series` REST field describes the event and the occurrence for the editor's **Occurrence** panel. The editor starts from what the occurrence shows, and saving keeps only what differs from the event. An occurrence's changes can't be scheduled or made private, since an occurrence shows only its published changes. An occurrence can't have its own password either, since its page uses its event's password: the editor refuses one, and `Occurrence\Overrides::drop_password()` keeps every other save from storing one and clears any password already stored. The list of occurrences isn't shown, so nothing saves an occurrence around its editor: `Occurrence\Editor::leave_list()` sends it to the occurrence's event.
- **Venue and RSVP settings.** The meta of `Event\Meta::get_occurrence_meta()` (the RSVP switches, guest limit and online event link) is registered for `gatherpress_override` too, without its defaults, so an occurrence that doesn't set a key reads the event's. `Rsvp` reads an occurrence's own capacity, guest limit, anonymous RSVP, **Enable RSVP** and open RSVP (`occurrence_meta()`), so an RSVP, its approval and an occurrence's reminder follow the occurrence's settings even where the request hasn't set the occurrence. The occurrence's editor sends only the settings the organizer changed (the `editor.preSavePost` filter in `src/supports/occurrence-save.js`). `Event\Occurrence\Settings::keep_meta_changes()` marks a value set to the event's, and its write deletes the occurrence's own value instead, so nothing is deleted before the save writes. An occurrence's settings are written or deleted, and an occurrence is deleted for its reset, while holding the event's RSVP lock (`Occurrence\Settings::lock_meta_add()`, `lock_meta_update()`, `lock_meta_delete()` and `lock_reset()`), keeping the arguments WordPress was given. Writing or clearing an occurrence's capacity, publishing its changes or switching them back to a draft, or resetting the occurrence, fills the spots it freed from its waiting list at once (`Rsvp\Waiting_List::process()`), unless the occurrence has ended or left the schedule. Saving the event does the same for each of its occurrences with RSVPs, while the event is published or private. Unapproving, trashing or deleting an attending RSVP, or marking it as spam, fills its spot too, once at the end of the request, so a bulk action moves up only those it leaves in line. When another request holds the RSVP lock, the fill runs again a minute later through the `gatherpress_rsvp_waiting_list_process` cron action, up to five times. Filling the waiting list, and saving or approving an RSVP, read the capacity again under the lock, past cached meta. While another request holds the lock past its timeout, an occurrence's setting isn't written and the occurrence isn't reset, and the REST request reports the error, as an RSVP does. An RSVP session started on an occurrence open to guests signs its holder up only for occurrences whose open RSVP is on; it can still change an RSVP the holder has. In the editor, the RSVP Response and RSVP Count blocks, and the counts in the RSVP Response filter, show the RSVPs of the occurrence they show: a repeating event's Query Loop row's, or in an occurrence's editor, that occurrence's (`getShownOccurrence()` in `src/helpers/event.js`).
- **Other plugins' fields.** Meta another plugin registers for an event post type with `show_in_rest` can be set for one occurrence too, with nothing more to do. `Event\Occurrence\Custom_Fields` registers it for `gatherpress_override` on `wp_loaded`, without its default, so register yours on `init`. The occurrence's editor starts from the event's value, saves the field only when the organizer changes it, and removes it once it's set back to the event's. Block bindings, `get_post_meta()` and the REST API's list rows read the occurrence's value while it's shown. Whoever may set the field on the event may set it on its occurrences, by the event post type's own `auth_callback`. Four things to know:
    - A panel of yours that shows only for your event post type needs to show for `gatherpress_override` as well. The post's `gatherpress_series.post_type` in the editor is the event's type.
    - A field without `show_in_rest` isn't in the editor, but code can still set it on the override with `update_post_meta()`.
    - A meta query compares the event's own value, not an occurrence's.
    - A field with several rows (`'single' => false`) can't be emptied for one occurrence, since no rows means it follows the event.
- **Export and import.** Overrides are in a WordPress export of **All content**, as children of their event. An export of only events leaves them out. The importer matches posts by title and date, which overrides often share, so `Event\Occurrence\Import` imports overrides after their events and matches each by its event and occurrence instead. When a file has an override without its event, the override goes to the event with that ID, if the file is from this site (the override's `guid` has the host of the site or of that event) and the event has the occurrence. An occurrence that already has an override takes the file's only if both were created at the same moment. Otherwise it is skipped, and the importer's output says so.
- **Dates.** An occurrence can move on its own. `( new Event\Occurrence\Move( $override ) )->set( array( 'start' => $start, 'end' => $end ) )` stores its local dates, as `Y-m-d H:i:s`, in the override's `_gatherpress_occurrence_dates` meta, and `null` puts it back at the date its schedule gives it. It returns `false` for dates an occurrence can't have, and for a start another occurrence of the event has, which `Move::taken_by()` gives. An import or a schedule change can still leave two at one time. The occurrence keeps its recurrence ID, so its RSVPs and comments stay with it, and `Occurrences::find()` gives its new dates while `Occurrences::scheduled()` gives the schedule's. A `<Ymd>` URL for the day it left, or the day it moved to, goes to its page. The key in its URL is its new date, from `Event\Occurrence\Permalink::key()`, unless that key is another occurrence's, and `Permalink::find()` gives the occurrence a URL's key names, so don't read that key as a recurrence ID. Each date it moved to is kept in the series' `gatherpress_occurrence_url_keys` meta, so its earlier URLs redirect, and belongs to the first occurrence that moved there, even once that one moves on, as long as the schedule has it. A draft's dates show only in its preview. A schedule change that carries the occurrence over leaves its own dates as they are, and one that removes it keeps them with the override. `Event\Occurrence\Move_Observer` notices every move, whichever write made it, has `Event\Schedule_Notifier` email its attendees when its start changed, and marks the series modified. The editor reads and saves the dates in the `gatherpress_dates` REST field, where an empty `start` and `end` stand for the schedule's.

### Showing how an event repeats

`Event\Repeat\Summary` describes a repeating event's rule as a sentence: `Repeat\Summary::for_event( $event )?->sentence()` gives one such as "Every 2 weeks on Monday and Friday, until March 1, 2027." It describes the rule of the occurrence being shown, on an occurrence's page or a list's row, and says nothing when no repeating rule makes that occurrence, such as a one-off first occurrence. Otherwise it describes the rule running today, otherwise the last one. Its strings match the editor's `summarize()` in `src/helpers/repeat.js`, so they share translations.

- The Event Date block shows it under the occurrence by default. Setting its `showRepeat` attribute to `false` hides it. In a calendar's day cells, where every cell would repeat it, it's hidden unless the block sets `showRepeat` to `true`; the entry's modal shows it.
- The admin event list marks a repeating event "Repeating" after its title, shows the sentence under its occurrence, and has a Repeating view beside Upcoming and Past. The view is the `gatherpress_repeating` query var, kept when the list is searched or filtered, and lists events with a repeating rule, including a series that has stopped repeating.

## RSVP occurrences

`{prefix}gatherpress_occurrence_comments` links an RSVP to the occurrence of a repeating event it's for: `comment_id` (the key), `series_post_id` and `recurrence_id`, indexed on `(series_post_id, recurrence_id, comment_id)`. Only repeating events whose post type supports both RSVPs and event dates get rows, and an RSVP without one belongs to the event's first occurrence. A new RSVP whose row can't be written is deleted and reported as not saved, rather than kept on the first occurrence, and an RSVP form or request naming an occurrence the event no longer has is refused, including any occurrence for an event that has stopped repeating since the page loaded; the form's field is `gatherpress_recurrence_id`, so it can't share a custom field's name. An occurrence asked for that the event doesn't have isn't swapped for another, and while the table isn't there every occurrence's RSVPs are refused rather than kept on the first occurrence. Each site creates the table on its first request, and waits an hour before trying again after a failed attempt. The option `gatherpress_occurrence_comments_schema` holds the schema version the table was created with. Without it, the next request creates or updates the table, which keeps the rows. Schedule changes keep the rows on their occurrences while RSVPs are turned off. See [RSVPs per occurrence of a repeating event](../rsvp/README.md#rsvps-per-occurrence-of-a-repeating-event).

A series can't stop repeating, as with `{ "pattern": null }`, while an occurrence after its first has RSVPs: its rules are refused with `gatherpress_rules_occurrence_rsvps`, since every occurrence's RSVPs would then count for the one occurrence left. `Rsvp\Occurrence_Link` refuses it through the `gatherpress_event_rules_refusal` filter, which `Event\Repeat\Rules` applies to every write.

## RSVP external IDs

`{prefix}gatherpress_rsvp_external_ids` finds an RSVP by the ID its person has in another system, such as a ticketing service. It has one row per RSVP whose provider has `EXTERNAL_ID` identities: `comment_id` (the key), `provider` (the provider's slug) and `external_id`, indexed on `(external_id, provider)`. Two providers can use the same ID for different people. The event isn't in the table, as the comment has it.

The ID is also in the `gatherpress_rsvp_external_id` comment meta, which it is read from. `Rsvp\External_Id` owns the table and removes the row when the RSVP is deleted, not when it's trashed. Save RSVPs through GatherPress so both are written.

## RSVP counts

`{prefix}gatherpress_rsvp_counts` holds how many approved RSVPs each occurrence of an event has, so sorting the admin list of events by RSVPs doesn't read every RSVP on the site: `post_id`, `recurrence_id` (together the key) and `approved`. RSVPs without a recorded occurrence are counted under an empty `recurrence_id`, and the sort adds them to the event's first occurrence. An occurrence without approved RSVPs has no row.

`Rsvp\Counts` owns the table. The first sort by RSVPs creates and fills it, so a site that never sorts by them has no table. After that, an event whose RSVPs change is counted again when the request ends. The table only caches what the RSVPs say: when a count can't be written, or the plugin is activated or updated, the next sort fills it again. A sort also fills it again once it is a day old, in case a request was stopped before it counted. When it can't be filled, the sort counts the RSVPs themselves. The numbers in the list's RSVPs column are always counted from the RSVPs.

The option `gatherpress_rsvp_counts_state` holds the schema version and the time the table was filled, or a token while a request fills it. It's safe to delete: the next sort fills the table again.

RSVPs changed directly in the database aren't noticed until then. To have them counted sooner, call `Rsvp\Counts::get_instance()->mark( $post_id )` after changing an event's, or run [`wp gatherpress event recount-rsvps`](../wp-cli/README.md#wp-gatherpress-event-recount-rsvps).

## Comment occurrences

Every other comment on a repeating event has a row in the same table, whatever its type and whether or not the post type supports RSVPs. `Event\Occurrence\Comments` writes it when the comment is inserted. A comment without a row, such as one from before this, belongs to the event's first occurrence, so nothing needs migrating. A WordPress export and import [keeps the rows](../content-import-export/README.md#what-gatherpress-adds-to-a-comment). Editor notes belong to no occurrence. Unlike RSVPs, comments don't keep a series from stopping: its rows are dropped, and every comment stays on the event. See [Comments per occurrence of a repeating event](../rsvp/README.md#comments-per-occurrence-of-a-repeating-event).

## REST endpoints

Everything is under the `gatherpress/v1` namespace, defined as `GATHERPRESS_REST_NAMESPACE`.

| Route | Method | Who can call it |
|---|---|---|
| `/event/rsvp` | POST | Someone who can RSVP to that event |
| `/event/rsvp-form` | POST | Public. This is the open-RSVP path for logged-out visitors |
| `/event/rsvp-status-html` | POST | Someone who can read that event's responses |
| `/event/rsvp-responses` | GET | Someone who can read that event's responses |
| `/event/email` | POST | Someone who can send that event's notifications |
| `/event/occurrences` | GET | Someone who can edit that event. The event editor's occurrence search |
| `/event/email-occurrences` | GET | Someone who can edit that event. The occurrences with RSVPs that the editor's email modal offers |
| `/event/repeat-preview` | POST | Someone who can edit that event. Which occurrences an unsaved schedule change would add, remove and move |
| `/event/nonce` | POST | Same-origin requests only |
| `/venue/{id}/regenerate-map` | POST | Someone who can edit that venue |
| `/geocode` | GET | `edit_posts` |
| `/geocode/search` | GET | `edit_posts` |

A few notes for anyone calling these:

- **`/event/rsvp-form` is deliberately public.** Open RSVP means a visitor who is not logged in can respond, so the permission callback lets everyone through and the validation happens inside. Treat its input as untrusted, because it is.
- **`/event/rsvp` also takes a plain HTML form.** The RSVP block posts one when JavaScript is unavailable. It sends guests and anonymity as `gatherpress_rsvp_guests` and `gatherpress_rsvp_anonymous`, the block's own field names, and a `gatherpress_redirect` URL on the site. With that URL, the endpoint answers with a 303 back to it instead of JSON, adding `gatherpress_rsvp_error=<event ID>` when the RSVP was not saved, including when the nonce was stale. The value is `<event ID>-anonymous` when the event doesn't allow the anonymous RSVP asked for.
- **An anonymous RSVP the event doesn't allow is refused, not saved with the name.** `/event/rsvp` answers with `success: false`, the code `anonymous_not_allowed` and a `message` to show, and `/event/rsvp-form` with a 400 and a `message`. Someone who was already anonymous stays anonymous when they change their RSVP after the event stops allowing it.
- **`/event/nonce` is same-origin only**, checked with `Utility::is_same_origin_request()`. It exists so cached front-end pages can fetch a fresh nonce; it is not a general-purpose token endpoint.
- The routes under `/event` are registered from two arrays: `Event\Rest_Api::get_event_routes()` for the event's own routes, and `Rsvp\Rest_Api::get_rsvp_routes()` for the `/event/rsvp*` ones. Adding one means adding an entry to the array it belongs in, not another `register_rest_route()` call.
- **Only someone who can edit the event or manage RSVPs gets full attendee records.** For everyone else, logged in or not, `/event/rsvp-responses`, `/event/rsvp-status-html` and `/event/rsvp` leave `comment_id`, `commentId`, `user_id`, `userId`, `timestamp`, `identifier` and `provider` out of each record (`Rsvp\Rest_Api::roster_for_viewer()`), and keep what the attendee list shows and the counts. The editor's blocks, which read those fields, run for someone who can edit the event.

GatherPress also extends core's own REST responses rather than replacing them: venue meta is exposed through `register_post_meta( ..., 'show_in_rest' => true )`, so the ordinary `/wp/v2/gatherpress_venue` endpoints already carry it.

Core's comment routes treat RSVPs differently from other comments. The comment lists leave them out for everyone (`Rsvp\Query::exclude_rsvp_from_comment_query()`). `/wp/v2/comments/<id>` answers an RSVP with the same 404 it gives an unknown ID, on read, update and delete, unless the caller sent the RSVP or has `Rsvp::CAPABILITY` (`Rsvp\Comment_Access::hide_rsvp_from_comment_route()`). Editing an RSVP through core's comment route or comment screens also takes `Rsvp::CAPABILITY`, even for the event's author (`Rsvp\Comment_Access::require_rsvp_capability_to_edit()`).

## See also

- [Post type supports](../post-type-supports/README.md): putting these features on your own post types
- [RSVP system](../rsvp/README.md): the comment storage, statuses, providers and flags in detail
- [Settings architecture](../settings/architecture.md): where settings are stored and how they travel
- [Hook reference](../hooks/): every filter and action, generated from source
