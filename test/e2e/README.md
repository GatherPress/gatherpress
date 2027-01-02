# GatherPress E2E tests

End-to-end tests for GatherPress, using [Playwright](https://playwright.dev/) against a real WordPress install.

This file covers the suite's internals. For getting it running (installing, starting `wp-env`, running a single spec, reading a failure), see the [contributor guide](../../docs/contributor/e2e-tests/README.md).

## Layout

```text
test/e2e/
├── global-setup.js        Logs in once over REST, writes storageState.json
├── storageState.json      The saved session every test reuses
├── event-tests/           What visitors see of an event, editor regressions
├── rsvp-tests/            RSVPs, as attendees and organizers make and see them
├── plugins/               WordPress plugins only the tests use
├── coverage-report/       Reports which lines of GatherPress the tests run
└── helpers/               Seeding and editor steps the specs share
```

Every spec is a plain Playwright file that talks to the page directly. Each takes `test` and `expect` from `helpers/playwright.js`:

```javascript
const { test, expect } = require( '../helpers/playwright' );
```

They are Playwright's own. When the [coverage report](../../docs/contributor/e2e-tests/README.md#seeing-what-the-tests-dont-cover) runs, that `test` also records the JavaScript each page runs, so a spec that takes it from `@playwright/test` wouldn't count. The linter checks this.

There is no page-object layer and no fixture factory. A spec that seeds a lot of data over REST can also use `RequestUtils` from `@wordpress/e2e-test-utils-playwright`, as `rsvp-tests/removed-occurrences.spec.js` does.

## Authentication

`global-setup.js` runs once before the suite. It uses `RequestUtils` from `@wordpress/e2e-test-utils-playwright` to authenticate over the REST API and save the session to `storageState.json`; `playwright.config.js` then hands that state to every test. Tests start already logged in as `admin`, and no test walks the login form.

If authentication fails for every test at once, delete `storageState.json` and run again. Global setup rebuilds it.

## What belongs here

Test what GatherPress does for the people who use it: attendees, visitors and organizers. Don't test WordPress core or the browser, such as whether the login works, an admin screen loads, or an email field refuses an invalid address. If a test would still pass with GatherPress's code broken, it doesn't belong here.

## The suites

### `event-tests/`

`event-display.spec.js` checks that a visitor sees an event's date and time in its own time zone, and that its calendar file has them too. It also checks that a custom date format with the time zone in brackets leaves none empty, in the editor and on the event's page. On a site that shows event dates instead of publish dates, a list on a page shows them in both places, and a repeating event shows each occurrence's own date. A date an organizer picks by hand stays as picked. A list of events that leaves out the current one still does after it's copied to another event. It also checks that a password-protected venue's calendar feed opens only with the password.

`add-to-calendar.spec.js` covers the Add to calendar menu, with and without JavaScript ([#3006](https://github.com/GatherPress/gatherpress/issues/3006)), and what a visitor's calendar gets ([#3005](https://github.com/GatherPress/gatherpress/issues/3005)): names as the site shows them, and a feed with every change. An author writes those events, since WordPress stores an author's `&` and `>` as HTML entities. It also downloads the iCal and Outlook files while another plugin prints text, which has to stay out of them ([#3004](https://github.com/GatherPress/gatherpress/issues/3004)). `plugins/print-output/` prints that text. It's mapped into the test site the same way as the mail log below, and the spec activates it only for those tests. It checks the links and feeds of event types that rename or turn off their query var ([#2926](https://github.com/GatherPress/gatherpress/issues/2926)), and the links of a child event ([#3074](https://github.com/GatherPress/gatherpress/issues/3074)).

`recurring-events.spec.js` covers what organizers do with a repeating event, and what viewers then see. Organizers make an event repeat until a date, are told why an event dated after the year 9000 can't repeat ([#3220](https://github.com/GatherPress/gatherpress/issues/3220)), change, move or cancel one occurrence, change the event while an occurrence is open ([#2914](https://github.com/GatherPress/gatherpress/issues/2914)), click below an occurrence's content without changing it, give one occurrence its own value of a field another plugin adds to events ([#2727](https://github.com/GatherPress/gatherpress/issues/2727)), change the schedule, also of a series under way ([#2897](https://github.com/GatherPress/gatherpress/issues/2897)), read the one it had before ([#3122](https://github.com/GatherPress/gatherpress/issues/3122)), rename a series under way with or without its past occurrences ([#2734](https://github.com/GatherPress/gatherpress/issues/2734)), move a series to another venue from a date on ([#2733](https://github.com/GatherPress/gatherpress/issues/2733)), draft a venue for one occurrence that members can't read through the REST API ([#3219](https://github.com/GatherPress/gatherpress/issues/3219)), bring a removed date back, set when RSVPs open, see each event's and occurrence's RSVPs apart in the admin lists ([#3003](https://github.com/GatherPress/gatherpress/issues/3003)), and sort the events by them ([#2958](https://github.com/GatherPress/gatherpress/issues/2958)). Viewers move between occurrences with the Occurrence Selector, find them in event lists, with each one's own RSVP count also after paging without a reload ([#3239](https://github.com/GatherPress/gatherpress/issues/3239)), on their map at each occurrence's own venue ([#3191](https://github.com/GatherPress/gatherpress/issues/3191)), and in the Event Calendar, also when the event's title starts with a `<`, or when another event's dates can't be stored ([#3189](https://github.com/GatherPress/gatherpress/issues/3189)), see an event that stopped repeating under its own title in a list, not the one its first occurrence had ([#3203](https://github.com/GatherPress/gatherpress/issues/3203)), get the whole series or one occurrence for their own calendar ([#2729](https://github.com/GatherPress/gatherpress/issues/2729)), tell embedded occurrences apart by the titles of their frames ([#3034](https://github.com/GatherPress/gatherpress/issues/3034)), and RSVP to and comment on one occurrence without affecting the others. Apps that read the upcoming events ability get the next occurrence with its own title ([#3056](https://github.com/GatherPress/gatherpress/pull/3056)). What a schedule change does to RSVPs, and its emails, are in `rsvp-tests/`.

`venues.spec.js` covers where an event is. An organizer adds a new venue from the event, moves the event to another venue, and changes a venue's details, and a visitor sees it on the event's page and in its calendar file. A venue that is a draft or has a password stays hidden in both. A page that lists an event's occurrences doesn't offer to change that event's venue. On the map of an event list, a visitor finds an event by its full title. `answerAddressLookups()` in `helpers/venue.js` answers the editor's address lookups, so the tests don't depend on the outside service.

`datetime-picker-regression.spec.js` guards [#1607](https://github.com/GatherPress/gatherpress/issues/1607): stepping the year *down* in the datetime picker crashed the editor. The test exists because unit tests could not see it. The crash only happened in a real editor with a real picker.

### `rsvp-tests/`

`removed-occurrences.spec.js` covers what happens to RSVPs when a schedule change removes their occurrences ([#2724](https://github.com/GatherPress/gatherpress/issues/2724)): moving them, canceling one occurrence's, keeping them by default, a full occurrence's waiting list, occurrences that keep their week, a removed date that comes back with its own RSVPs ([#3024](https://github.com/GatherPress/gatherpress/issues/3024)), RSVPs that can't be saved at first ([#3088](https://github.com/GatherPress/gatherpress/issues/3088)), a save that is interrupted ([#3041](https://github.com/GatherPress/gatherpress/issues/3041)), and the emails when a second change removes the new date too ([#3159](https://github.com/GatherPress/gatherpress/issues/3159)). It makes the choice in the editor, then checks the RSVPs screen and the emails. It seeds its own data with `helpers/repeating-event.js`, so it runs in CI.

`schedule-change-emails.spec.js` covers the emails people get when a schedule change moves or removes their date ([#3023](https://github.com/GatherPress/gatherpress/issues/3023)), or brings it back ([#3087](https://github.com/GatherPress/gatherpress/issues/3087)): one email with all of a person's dates, no second email about an RSVP the organizer canceled, none when the change is put back or the setting is off, one to the attendees of a private event ([#3236](https://github.com/GatherPress/gatherpress/issues/3236)), and one with the new date when the organizer moves one occurrence ([#2726](https://github.com/GatherPress/gatherpress/issues/2726)). It seeds its own data the same way, and it runs in CI.

`event-reminders.spec.js` covers the reminder attendees get a day before an event starts: only the attendees of the occurrence that is about to start, once each, none for a canceled occurrence or to a member who turned reminders off, and another when the event moves. Whether a reminder is due depends on the time now, so its events start about 20 hours after the test runs.

`rsvp-flows.spec.js` covers RSVPs from both sides. An organizer publishes an event from the "Event with RSVP" pattern, renames a dropdown item in the RSVP Form, sees who an anonymous attendee is, approves a visitor's RSVP, and takes attendees off a full event, which moves up and emails the next in line ([#2997](https://github.com/GatherPress/gatherpress/issues/2997)), unless the event becomes a draft just then ([#3046](https://github.com/GatherPress/gatherpress/issues/3046)). Someone they take off the waiting list while it moves up stays off, and the next in line gets the spot ([#3258](https://github.com/GatherPress/gatherpress/issues/3258)). Members attend, change their mind, bring guests, become anonymous while they wait for a spot, move up from the waiting list, see their own name when they are anonymous, and see an RSVP they make before the page has fully started, which keeps their anonymous choice. Their RSVP also shows when a script is slow to load ([#3125](https://github.com/GatherPress/gatherpress/issues/3125)). One uses a plain RSVP button on a page without a modal. One asks to be anonymous after the organizer stopped allowing it, and is told so instead of being listed by name ([#3097](https://github.com/GatherPress/gatherpress/issues/3097)). A visitor shows every attendee of a list that starts with only some, and the list stays that way when it refreshes. A visitor without an account is asked to log in, or RSVPs by email and confirms on a page with the event's full title, unless the organizer removed or canceled the date meanwhile ([#3204](https://github.com/GatherPress/gatherpress/issues/3204)). Without JavaScript, they see only the RSVP Form's message that applies. `helpers/rsvp-event.js` gets the event's blocks from the editor and seeds each test's event.

`online-events.spec.js` covers who gets the link to join an online event: only its attendees, until it ends. An organizer adds the link in the editor. In a list of events on a page, the editor shows each event's own link. A visitor, someone on the waiting list, and an attendee of another occurrence don't get it, and an attendee loses it by changing to not attending. `expectNoJoinLink()` in `helpers/online-event.js` also looks for the link in the page's source, the REST API and the calendar file, where it could leak without showing. `rsvp-flows.spec.js` checks the same for a visitor who RSVPs by email.

`custom-event-type.spec.js` covers an event type another plugin registers ([#3007](https://github.com/GatherPress/gatherpress/issues/3007)). An organizer sets a capacity and an online event link in the editor. Both are still there after a reload, the event fills up, and only its attendee gets the link. An organizer who can publish a type with capabilities of its own, but not posts, publishes changes to one of its occurrences ([#3197](https://github.com/GatherPress/gatherpress/issues/3197)). `plugins/event-type/` registers the types, and a Meetup Manager role for that one. The spec activates it in `beforeAll` and deactivates it in `afterAll`.

`export-import.spec.js` moves a repeating event with WordPress's **Tools > Export** and **Tools > Import** screens, and checks on the RSVPs screen that each RSVP still has its occurrence, response and attendee, including one whose account was deleted. It then imports the file again, which must change nothing ([#2940](https://github.com/GatherPress/gatherpress/issues/2940)). An event that moved since it was exported keeps its new date when the file is imported. `.wp-env.test.json` installs the WordPress Importer, inactive, and the spec activates it in `beforeAll` and deactivates it in `afterAll`.

The RSVP Form takes one RSVP every 15 seconds from an IP address, and every test has the same one, so a test that sends the form may wait for the one before it.

## Reading emails

`plugins/mail-log/` keeps outgoing emails instead of sending them. `.wp-env.test.json` maps it into the test site as `gatherpress-e2e-mail-log`, inactive, because PHPUnit runs in the same site and tests real mail calls. A spec that needs it activates it in `beforeAll` and deactivates it in `afterAll`, with `setMailLog()` from `helpers/mail-log.js`, which also deletes the emails.

`GET /gatherpress-e2e/v1/mail?search=<text>` first runs the queued email jobs, and those that finish moving RSVPs, since WP-Cron can't reach the site from inside its container, and then returns the emails with that text in them. It doesn't wait for a job's time, so emails about a schedule change, sent minutes after it, are there right away. Search for the event's unique title. With `reminders=1`, it runs GatherPress's hourly check for reminders first.

## Changing an event while an RSVP waits

`plugins/rsvp-lock/` makes two requests overlap, which a test can't time by hand. `draftDuring()` from `helpers/rsvp-lock.js` activates it, holds the event's RSVP lock until the change it is given waits for it, switches the event to a draft, and lets the change go on. `hideNameDuring()` does the same, but makes an attending member anonymous. `moderateDuringPromotion()` stops an event's waiting list after the first person moves up, until the test has taken an RSVP off the event. It goes on after 20 seconds without that, so check what became of the RSVP.

## Making RSVP changes fail

`plugins/rsvp-failure/` makes the database refuse to move or cancel the RSVPs of removed occurrences while it's active. `setRsvpFailure()` from `helpers/rsvp-failure.js` turns it on and off.

`plugins/rsvp-interruption/` ends the request after the first of them, as when the server stops it. `setRsvpInterruption()` turns it on and off.

`plugins/mail-failure/` keeps GatherPress emails from being queued, and `setMailFailure()` from the same file turns that on and off.

## Making an event's dates fail to be listed

`plugins/index-failure/` makes the database refuse new rows in the occurrence index, which event lists read, while it's active. `setIndexFailure()` from `helpers/rsvp-failure.js` turns it on and off.

## Post types with their own query var

`plugins/query-vars/` registers two event types, a host type (hosts work as venues do) and a taxonomy, each of which renames its query var or turns it off, an event type with child events, and a taxonomy without rewrites. The calendar links and feeds have to work for those too. A spec activates it in `beforeAll` and deactivates it in `afterAll`.

## A field of another plugin

`plugins/event-field/` registers a **Speaker** field for events, the way another plugin would, for a block to be bound to. A test activates it and deactivates it again when it's done.

## Conventions

**Select the way a person would.** Role, label and visible text survive a markup refactor; generated class names do not.

```javascript
// Good.
page.getByRole( 'button', { name: 'RSVP' } );

// Fragile.
page.locator( '.css-1a2b3c' );
page.locator( 'div > span:nth-child(3)' );
```

**Wait for a condition, not a duration.** Playwright's assertions retry until they time out, which is both faster and steadier than sleeping.

```javascript
// Good.
await expect( modal ).toBeVisible();

// Bad.
await page.waitForTimeout( 5000 );
```

**Make the data unique.** Two tests that both publish "Test Event" will collide as soon as they run in the same database. Add a timestamp.

**Clean up what you create**, so the next test starts from a known state.

**Fail with a message that names the problem.** `Expected title "Team standup", got "Auto Draft"` points at the bug; `Something went wrong` starts an investigation.

**Group long tests into steps**, so the report shows where it stopped:

```javascript
await test.step( 'publish the event', async () => { /* … */ } );
await test.step( 'RSVP as a logged-out visitor', async () => { /* … */ } );
```

**Name the test after the behavior.** "should show the waiting list once the event is full" tells you what broke. "test rsvp 3" does not.

## Constraints worth knowing

These are set in [`playwright.config.js`](../../playwright.config.js) and are deliberate:

- **One worker, no parallelism.** The tests share a single WordPress database and fought over it when run in parallel.
- **Generous timeouts** (180s per test, 30s navigation, 15s per action). WordPress admin is slow enough that Playwright's defaults produce false failures.
- **Artifacts on failure**: a screenshot always, plus a trace and video on the first retry.

## Still to do

- [ ] Front-end coverage of event lists
- [ ] REST API tests
- [ ] Accessibility assertions
- [ ] Visual regression testing
- [ ] A cross-browser matrix. The suite is Chromium-only today
