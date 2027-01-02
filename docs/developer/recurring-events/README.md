# Recurring events

This page describes how repeating events
([#80](https://github.com/GatherPress/gatherpress/issues/80)) work in core: the
vocabulary, the rules, the occurrence index, per-occurrence pages and RSVPs, and the
occurrence API. Every post type that declares the `gatherpress-event-date` support gets
them. There is no separate support for repeating.

For the meta keys, tables, options and REST routes behind this, see the
[data model](../data-model/README.md). For the shape a series takes in calendar files, see
[Recurring events in iCal output](../custom-url-endpoints/recurring-events.md).

The model comes from the design discussion on
[#2602](https://github.com/GatherPress/gatherpress/pull/2602#issuecomment-6731427102)
and the
[reply to it](https://github.com/GatherPress/gatherpress/pull/2602#issuecomment-6742119503).
Code should read occurrences through the occurrence API below, not the tables, so
table names stay internal.

## Vocabulary

- **Series**: an event post, of any post type that declares
  [`gatherpress-event-date`](../post-type-supports/README.md#gatherpress-event-date).
  Its ID, slug and URL never change, whatever happens to its schedule. It holds the
  shared content: title, description and venue.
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

## Rules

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

## Occurrences and the index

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

## Per-occurrence pages

Each occurrence has its own URL, the event's link plus the key, such as
`/event/weekly-meetup/20261218T190000/`. A date-only URL goes to that day's
occurrence, and the plain event URL redirects to the series' next occurrence, or its last
once all have ended. Lists and the calendar link each occurrence to its own page.

## RSVPs

RSVPs stay comments. For a repeating event,
`{prefix}gatherpress_occurrence_comments` links an RSVP comment to its
`recurrence_id`, so someone can attend one occurrence and not another. An RSVP
without a row belongs to the series' first occurrence, so existing RSVPs need no
migration, and someone can RSVP a year out with nothing stored but the RSVP
and its link row.

## The occurrence API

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

## Related

- [Data model: Occurrences](../data-model/README.md#occurrences)
- [Recurring events in iCal output](../custom-url-endpoints/recurring-events.md)
- [#80: Recurring events](https://github.com/GatherPress/gatherpress/issues/80)
- [#2602: Datetimes-saved action and timezone normalization](https://github.com/GatherPress/gatherpress/pull/2602), with the design discussion
- [#2612: Occurrence API](https://github.com/GatherPress/gatherpress/pull/2612)
