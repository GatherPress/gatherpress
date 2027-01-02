# Recurring events in iCal output

This page describes the shape a repeating event
([#80](https://github.com/GatherPress/gatherpress/issues/80)) takes in the iCal
downloads and the subscribable feeds. For how repeating events work in core, and for
terms such as series, occurrence and recurrence ID, see
[Recurring events](../recurring-events/README.md).

## The iCal shape

Each rule becomes **one repeating `VEVENT` per time of day**, not one `VEVENT`
per occurrence. A subscriber then sees "every Tuesday at 7pm" as a single series in
their calendar app, and the feed stays the same size however far ahead the
series runs. Most series have one rule with one time, so they are one `VEVENT`.
`Calendar\External\Rule_Vevent` is one of these entries, and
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
| An occurrence that two rules make | `EXDATE` | In each `VEVENT` but the first that has it. Written as far ahead as the occurrence index goes, 12 months by default, and for at least the first year both rules run. When the site shows it with a different length or venue than the first `VEVENT` has, it also gets a `VEVENT` with a `RECURRENCE-ID`. |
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
  `Rule_Vevent::instance()` has the value for a recurrence ID.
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
  GatherPress shows it once, and so does a calendar app, as far ahead as the table
  above says. After that, the app shows one for each rule until it reads the feed
  again. A downloaded file isn't read again, so its later dates stay doubled.
- **Times a clock change puts together.** A rule with times such as 2:30 and 3:30 am
  has one occurrence on the night the clocks skip the first, and a calendar app shows two.
- **Venue feeds.** A venue's feed has the whole series, also when some of its rules
  are at another venue. `LOCATION` says where each is.

## Related

- [Recurring events](../recurring-events/README.md)
- [#80: Recurring events](https://github.com/GatherPress/gatherpress/issues/80)
- [#2602: Datetimes-saved action and timezone normalization](https://github.com/GatherPress/gatherpress/pull/2602), with the design discussion
- [#2612: Occurrence API](https://github.com/GatherPress/gatherpress/pull/2612)
- [#1684: Reserve ICS shape for future RRULE support](https://github.com/GatherPress/gatherpress/issues/1684)
- [#2729: Per-occurrence calendar links and iCal export for repeating events](https://github.com/GatherPress/gatherpress/issues/2729)
- [RFC 5545: Internet Calendaring and Scheduling (iCalendar)](https://www.rfc-editor.org/rfc/rfc5545)
- [Custom URL endpoints](README.md)
