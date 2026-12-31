# Recurring events in iCal output

This page describes how repeating events
([#80](https://github.com/GatherPress/gatherpress/issues/80)) work, and the
shape one takes in the iCal downloads and the subscribable feeds.

## How recurring events work

The model comes from the design discussion on
[#2602](https://github.com/GatherPress/gatherpress/pull/2602#issuecomment-6731427102)
and the
[reply to it](https://github.com/GatherPress/gatherpress/pull/2602#issuecomment-6742119503).
Code should read occurrences through the occurrence API below, not the tables, so
table names stay internal.

### Vocabulary

- **Series**: the `gatherpress_event` post. Its ID, slug and URL never change,
  whatever happens to its schedule. It holds the shared content: title,
  description and venue.
- **Occurrence**: one occurrence of a series, which is what people RSVP to. A one-off
  event is a series of one.
- **Recurrence ID** (`recurrence_id`): what identifies an occurrence within its
  series, and what its RSVPs, comments and changes are kept by. It is the start its
  schedule gives it, local to the event's timezone, as `Ymd\THis`, or the local date
  as `Ymd` for an all-day event (`Occurrences::recurrence_id()`). It is stable while
  the schedule is. When a schedule change moves an occurrence, the old recurrence ID
  is kept as an alias of the new one, and its RSVPs follow. An occurrence moved on
  its own keeps its recurrence ID, so read an occurrence's dates from its start and
  end, not from its recurrence ID. It is what `RECURRENCE-ID` holds in iCalendar.
- **URL key**: what names an occurrence in its URL, such as `20260904T150000` in
  `/event/<slug>/20260904T150000/`, and in the `gatherpress_occurrence` query var. It
  is in the same form as the recurrence ID, and is the same value except for an
  occurrence moved on its own. That one's URL key is its new start, and its earlier
  URLs redirect there. An occurrence scheduled for `20260904T150000` and moved on its
  own to September 5 has the recurrence ID `20260904T150000` and the URL key
  `20260905T150000`. If the new start is already another occurrence's URL key, the
  moved one keeps its recurrence ID in its URL. `Event\Occurrence\Permalink` gives an
  occurrence's URL key and URL, and finds the occurrence a URL key names. To look one
  up with `Occurrences::find()`, use its recurrence ID.

### Rules

A series has one or more rules. Each rule has:

- a start date and an optional end date (local dates, the end inclusive)
- a date pattern in `RRULE` form, or none for a single occurrence
- one or more times of day, or all day (the editor sets one time)
- a timezone
- a duration

Times of day are kept apart from the `RRULE`, because one `RRULE` cannot say
"4:00 PM, 6:30 PM and 9:15 PM": `BYHOUR` and `BYMINUTE` produce every
combination of the two. The timezone belongs to the rule, not the series, so a
series can change timezone from a given date on.

Rules are post meta on the series, `gatherpress_rule`, one meta row per rule,
so they travel in WXR exports. The meta is read-only in the REST API. The
editor reads and saves the schedule through the `gatherpress_repeat` REST
field, and code writes rules only through `Rules::replace()`, `change_from()`
and `stop()`. Other meta writes are refused, except from revisions and
importers.

**A schedule change never rewrites the past.** Once a published series is
under way, its rules can't be replaced. A change starts tomorrow or later: it
ends the rules running then on the day before, removes rules that hadn't
started, and adds the new ones, so past occurrences keep the rules that produced
them. Nor does a rename: `Event\Occurrence\Titles` keeps the title each past
occurrence had, unless the organizer renames them too. Other content isn't
versioned, so a change to the description shows on past occurrences.

### Occurrences and the index

Occurrences are worked out from the rules. For queries,
`{prefix}gatherpress_occurrence_index` keeps one row per occurrence of every event:
past occurrences as history, and future ones up to 12 months ahead, so an
open-ended series never fills the table. The index is a cache. It can be
rebuilt from the rules at any time, and nothing keys on its rows. Front-end
event lists and the calendar join it, so a repeating event is listed once per
occurrence. The admin, REST, feeds and ID-only queries list each event once, and use
the index only to tell upcoming from past.

The event's own saved dates, and its row in `gatherpress_events`, stay on the
first occurrence the rules make, even if it moved.

The rules are the whole schedule, and moving a single occurrence doesn't change
them. What an occurrence changes, such as its title, venue, dates or status, is
stored in a `gatherpress_override` post, a child of the event.

An occurrence's own dates are the override's `_gatherpress_occurrence_dates`
meta, a local `start` and `end` in the timezone the rules give the occurrence.
`Event\Occurrence\Move::set()` moves an occurrence, or puts it back.
`Event\Occurrence\Schedule` reads the rules with the moved occurrences at their
new dates, and everything that picks occurrences by date goes through it: the
index, lists, the calendar, reminders and `Occurrences`. The index has one row
for a moved occurrence, under its recurrence ID, at its new date. A schedule change that
carries a moved occurrence along gives it a new recurrence ID and leaves its dates alone.

An occurrence's status is a term of
the event status taxonomy on that post, and wins over the event's. Without one,
it follows the event. WordPress gives every override the default term, so
`Event\Occurrence\Status::own()` tells a chosen default from one that follows.
Any status the event's post type has works, including ones added with
the `gatherpress_event_statuses` filter. `Event\Status` reads the status of the
occurrence being shown, so a status does what it does for a one-off event. The
occurrence keeps its place in the schedule, its page, and its entries in lists
and the calendar.

`Occurrences::primary()`, and lists that show each event once, pass a canceled
occurrence when a later one goes ahead. `Occurrence::is_canceled()` is true for
one canceled on its own, or with its event.

### Per-occurrence pages

Each occurrence has its own URL, the event's link plus the key, such as
`/event/weekly-meetup/20261218T190000/`. A date-only URL goes to that day's
occurrence, and the plain event URL redirects to the series' next occurrence, or its last
once all have ended. Lists and the calendar link each occurrence to its own page.

### RSVPs

RSVPs stay comments. For a repeating event,
`{prefix}gatherpress_occurrence_comments` links an RSVP comment to its
`recurrence_id`, so someone can attend one occurrence and not another. An RSVP
without a row belongs to the series' first occurrence, so existing RSVPs need no
migration, and someone can RSVP a year out with nothing stored but the RSVP
and its link row.

### The occurrence API

`Event::occurrences()` returns an `Occurrences` object with `in_range()`,
`starting_in()`, `find()`, `on_day()` and `primary()`, the occurrence the series
shows by default: its next one, or its last once all have ended. Each
`Occurrence` has its series ID, key, start and end, whether it is all day, and
whether it is canceled. `Event::rules()` returns the series' `Rules`.

`Occurrence\Current` holds the occurrence a loop row stands for, so the occurrence blocks
show that occurrence, and `Occurrence\Current::with()` runs code as of a given occurrence.
The `gatherpress_event_datetimes_saved` action fires when an event's occurrences are
saved.

The `gatherpress_event_starting` and `gatherpress_event_ended` actions fire once for
each occurrence of a series that isn't canceled, with its recurrence ID as the second argument.
A series stays in `Scheduler::get_tracked_ids()` until its last occurrence ends.

## The iCal shape

Each rule becomes **one repeating `VEVENT` per time of day**, not one `VEVENT`
per occurrence. A subscriber then sees "every Tuesday at 7pm" as a single series in
their calendar app, and the feed stays the same size however far ahead the
series runs. Most series have one rule with one time, so they are one `VEVENT`.
`Calendar\External\Repeating_Vevent` is one of these entries, and
`Calendar\External\Repeating_Vevents` writes them.

| Model | RFC 5545 | Notes |
|---|---|---|
| A rule's date pattern | `RRULE` | One per `VEVENT`. A single-date rule has none. |
| A rule's time of day | `DTSTART` | Local time with the rule's `TZID`, on the first date the pattern gives. |
| A start date the pattern doesn't give | A `VEVENT` of its own, without an `RRULE` | A rule that starts on a Wednesday and repeats on Fridays also counts the Wednesday. |
| A rule's end date | `UNTIL` in the `RRULE` | In UTC, at the end of that day. An open-ended rule has no `UNTIL`. |
| A rule's venue | `LOCATION` | The event's venue for a rule without its own. |
| A schedule change | The old `VEVENT` gains an `UNTIL`, and a new `VEVENT` starts | Past occurrences in subscribed calendars do not change. |
| An occurrence canceled on its own | `EXDATE` | In the `VEVENT` it is left out of. |
| An occurrence with other changes | A second `VEVENT` with the same `UID` and a `RECURRENCE-ID` | `RECURRENCE-ID` is the start the rules give it. `DTSTART` and `DTEND` are its own dates, which differ when it moved. |
| An occurrence that a clock change makes longer or shorter | A second `VEVENT` with the same `UID` and a `RECURRENCE-ID` | An event from 10pm to 4am lasts five hours, not six, on the night the clocks go forward, and calendars give every date of an `RRULE` the same length. Written as far ahead as the occurrence index goes, 12 months by default, and for at least the rule's first year. |
| An occurrence that starts in the second of an hour a clock change repeats | A second `VEVENT` with the same `UID` and a `RECURRENCE-ID`, and its `DTSTART` in UTC | Calendars read a repeated local time as the first of the two, and PHP picks the second in some timezones, such as Europe/Berlin. Written as far ahead as the row above. |

An event that doesn't repeat is one `VEVENT` with its times in UTC, as before.

### Which file has what

| Request | Gives |
|---|---|
| A feed | The whole series, for as long as it has an occurrence that hasn't ended |
| `/event/<slug>/ical/` and `/event/<slug>/outlook/` | The whole series |
| `/event/<slug>/<key>/ical/` and `/event/<slug>/<key>/outlook/` | That occurrence, with its series' `UID` and its `RECURRENCE-ID`. A canceled one has `STATUS:CANCELLED`. |
| `google-calendar` and `yahoo-calendar` | One occurrence, since those forms can't carry a rule. The plain URL's go to the next occurrence's. |

The Add to Calendar block on an occurrence's page links to that occurrence's files.

### `UID`

A calendar finds an entry again by its `UID`, so each has one that stays the same
for as long as its rule exists:

- The entry that starts first has `gatherpress_{post_ID}`, as an event that
  doesn't repeat has. An event that starts to repeat keeps its place in
  subscribed calendars. Past rules are never rewritten, so that entry stays first
  once the series is under way.
- The others add their first local start, such as
  `gatherpress_123_20270104T183000`, or `gatherpress_123_20270104` when all day.
  Ending a rule doesn't change it. When two rules start at the same time, the later
  one in the list also gets a number, such as `_2`.

### `SEQUENCE`

Calendars take a newer version of an entry by its `SEQUENCE`, which comes from
when the event was last modified, or any of its occurrences' changes when those are
later. All of a series' entries have the same one. Writing rules marks the event as
modified, also when code does it.

### Time zones

`Calendar\External\Timezone` writes the `VTIMEZONE` for each `TZID` in a file, from
PHP's time zone data. Clock changes that follow one yearly rule are one repeating
part. Other changes, such as Morocco's, are listed one by one up to 10 years ahead.
A fixed offset such as `+05:30` has no name in the time zone database, so its
`TZID` is `UTC+0530`, with a `VTIMEZONE` that has that one offset. UTC needs no `TZID`.

### Example

A meetup every Tuesday and Thursday at 7pm in New York, from Tuesday 27 October
to Thursday 12 November 2026. US clocks go back on 1 November, so the series
crosses a daylight saving change. `DESCRIPTION` and `LOCATION`, which GatherPress
always writes, are left out.

```text
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Example Site//GatherPress//EN
BEGIN:VTIMEZONE
TZID:America/New_York
BEGIN:DAYLIGHT
TZOFFSETFROM:-0500
TZOFFSETTO:-0400
TZNAME:EDT
DTSTART:20250309T020000
RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU
END:DAYLIGHT
BEGIN:STANDARD
TZOFFSETFROM:-0400
TZOFFSETTO:-0500
TZNAME:EST
DTSTART:20251102T020000
RRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU
END:STANDARD
END:VTIMEZONE
BEGIN:VEVENT
URL:https://example.org/event/downtown-meetup/
STATUS:CONFIRMED
DTSTART;TZID=America/New_York:20261027T190000
DTEND;TZID=America/New_York:20261027T210000
RRULE:FREQ=WEEKLY;BYDAY=TU,TH;UNTIL=20261113T045959Z
DTSTAMP:20261020T120000Z
LAST-MODIFIED:20261020T120000Z
SEQUENCE:214660800
SUMMARY:Downtown Meetup
UID:gatherpress_123
END:VEVENT
END:VCALENDAR
```

The calendar app shows 27 and 29 October, then 3, 5, 10 and 12 November, all at
7pm local time. `UNTIL` is the end of 12 November in New York, written in UTC.
The 3 November occurrence is at 00:00 UTC on 4 November, an hour later in UTC than the
October occurrences. That is correct, and it only works because the start is written
in local time with a `TZID`.

### Rules the output must follow

These come from RFC 5545. Each one is easy to break by accident.

- **Write `DTSTART` in local time with a `TZID`, not in UTC.** A recurring
  `DTSTART` should use local time and a time zone reference, so every occurrence starts
  at the same local time (§3.8.5.3). A UTC start makes every occurrence the same UTC
  time, so the local time moves by an hour after a daylight saving change.
- **Add one `VTIMEZONE` block per `TZID` used in the file** (§3.6.5). It goes in
  the `VCALENDAR`, once, however many events use that zone. A series whose rules
  use two timezones needs both.
- **Start each `VEVENT` on the first occurrence its rule produces.** `DTSTART` counts
  as the first instance, and a start the rule would not produce gives an
  undefined result (§3.8.5.3). A rule starting on a Wednesday with a pattern of
  "every Friday" starts on the first Friday.
- **Use `UNTIL` or `COUNT`, never both.** When `DTSTART` has a `TZID`, `UNTIL`
  must be a UTC date-time, not a local one (§3.3.10). Rules end on a date, so
  the generator writes `UNTIL`.
- **Match the value type of `DTSTART`** in `RECURRENCE-ID` (required, §3.8.4.4)
  and in `EXDATE` (an `EXDATE` only removes an occurrence when it equals that occurrence's
  start, so in practice it has to match too). A timed series uses
  `EXDATE;TZID=...:20261105T190000`. An all-day series uses
  `DTSTART;VALUE=DATE`, `EXDATE;VALUE=DATE` and an `UNTIL` that is a date, with no
  `TZID`. The recurrence ID is already in these forms, but isn't always the
  value to write: when a clock change skips an occurrence's time, its recurrence ID
  has the time after the gap, and the `RRULE` gives the one in it.
  `Repeating_Vevent::instance()` has the value for a recurrence ID.
- **Give each repeating `VEVENT` its own stable `UID`.** Two `VEVENT`s with the
  same `UID` and no `RECURRENCE-ID` are not allowed, so a series with two rules,
  or one rule with two times, needs one `UID` for each.
- **Fold every content line at 75 octets.** `External::fold_ical_line()` does this. An
  `EXDATE` line with many canceled occurrences goes past the limit quickly.

- **Don't end an entry at a local time that a clock change repeats.** Calendars read
  it as the first of the two (§3.3.5), which can be before the start. Near a clock
  change, `Timezone::end_line()` writes a `DURATION` in place of `DTEND`. A start at the
  second of the two is written in UTC, by `Timezone::start_line()`.

## Extending the output

`External::get_ical_event_string()` gives an event's `VEVENT` blocks: the whole
series, or the one occurrence set with `Occurrence\Current`. `Setup::get_ical_wrap()`
puts them in a `VCALENDAR` with their `VTIMEZONE`s.

The `gatherpress_calendar_external_vevent_properties` filter gets the lines of each
`VEVENT`, so a companion plugin can add, change or remove some. It runs for every
entry, so look for an `RRULE` or `RECURRENCE-ID` line to tell them apart. Lines are
folded afterwards.

```php
use GatherPress\Core\Calendar\External\External;

add_filter(
    'gatherpress_calendar_external_vevent_properties',
    static function ( array $properties, int $post_id ): array {
        $topics = get_the_terms( $post_id, 'gatherpress_topic' );

        if ( is_array( $topics ) ) {
            $names        = array_map( array( External::class, 'escape_ical_text' ), wp_list_pluck( $topics, 'name' ) );
            $properties[] = 'CATEGORIES:' . implode( ',', $names );
        }

        return $properties;
    },
    10,
    2
);
```

## Alternatives considered

- **One `VEVENT` per occurrence, worked out on the server.** Simple, but the feed grows
  with every occurrence in the horizon, an open-ended series has no natural end, and
  calendar apps show unrelated events instead of one series.
- **`RDATE` listing every occurrence.** Valid, but it is the same list of occurrences in one
  line, with the same growth, and it cannot describe an open-ended series.
- **One `RRULE` holding the times as `BYHOUR` and `BYMINUTE`.** It produces every
  combination of hours and minutes, so it cannot express showtimes like 4:00 PM
  and 6:30 PM. That is why times of day are kept apart from the pattern.

## Known limits

- **One occurrence's file.** It holds only a `RECURRENCE-ID` component, with no
  series beside it. RFC 5545 allows that, and calendar apps differ in how they
  handle it.
- **Past occurrences.** One that kept its title through a rename has the series'
  title in the series' entry. A timezone corrected with the same wall-clock time
  keeps every key, and changes the past occurrences in a subscriber's calendar.
- **Rules that overlap.** Rules written in code can give the same occurrence twice.
  GatherPress shows it once, and a calendar app shows one for each rule, unless the
  occurrence has changes of its own. The same goes for a rule with times such as 2:30
  and 3:30 am, on the night a clock change moves the first onto the second.
- **Venue feeds.** A venue's feed has the whole series, also when some of its rules
  are at another venue. `LOCATION` says where each is.

## Related

- [#80: Recurring events](https://github.com/GatherPress/gatherpress/issues/80)
- [#2602: Datetimes-saved action and timezone normalization](https://github.com/GatherPress/gatherpress/pull/2602), with the design discussion
- [#2612: Occurrence API](https://github.com/GatherPress/gatherpress/pull/2612)
- [#1684: Reserve ICS shape for future RRULE support](https://github.com/GatherPress/gatherpress/issues/1684)
- [#2729: Per-occurrence calendar links and iCal export for repeating events](https://github.com/GatherPress/gatherpress/issues/2729)
- [RFC 5545: Internet Calendaring and Scheduling (iCalendar)](https://www.rfc-editor.org/rfc/rfc5545)
- [Custom URL endpoints](README.md)
