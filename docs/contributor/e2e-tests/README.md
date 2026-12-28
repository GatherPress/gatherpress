# End-to-end tests

GatherPress runs **end-to-end tests** with [Playwright](https://playwright.dev/), driving a real browser against a real WordPress install. Where the [PHP unit tests](../unit-tests/README.md) check a class in isolation, these check that a person can actually complete a task: publish an event, RSVP to it, get off the waiting list. They cover what GatherPress does, not what WordPress does.

The suite shares its `wp-env` setup with the [screenshot generator](../screenshot-generator/README.md), which is also Playwright-driven.

## Does my pull request need one?

Add a test, or extend one, when your change:

- changes what an attendee, a visitor or an organizer can do or see,
- fixes a bug that only shows when the editor, the saved data and the public page work together, or
- changes who gets an email, or when.

You don't need one for a refactor, styling, docs, tooling, or logic that unit tests cover fully. If you're not sure, or can't run the tests, say so in the pull request and a maintainer can help.

The *E2E test* check on a pull request into `develop` fails when it changes code in `src/`, `includes/` or `uninstall.php` without adding to a spec in `test/e2e/`. Draft pull requests, and changes to only styles or comments, pass. If your change doesn't need a test, say why in the pull request and add the `Skip E2E` label. If you can't add labels, a maintainer will do it for you.

## Automated tests

Check the results of the [*E2E Tests* workflow](https://github.com/GatherPress/gatherpress/actions/workflows/e2e-tests.yml).

It runs on every push to `main` and `develop`, and on pull requests that touch `includes/`, `src/`, `test/e2e/`, the workflow file, or any root-level PHP or JavaScript file. Runs are capped at 30 minutes and a newer push to the same branch cancels the one in progress.

> [!NOTE]
> CI runs against the Google Chrome preinstalled on the GitHub runner rather than Playwright's own Chromium download, because that download reliably stalls after reaching 100% on the runners. Local runs use the downloaded Chromium, so you do not need Chrome installed.

## Running the tests locally

### Install dependencies

```bash
npm install
```

Then install the browser Playwright drives:

```bash
npx playwright install chromium --with-deps
```

### Start the environment

You do not have to start anything by hand. `npm run test:e2e` is preceded by a `pretest:e2e` script that starts `wp-env` with [`.wp-env.test.json`](../../../.wp-env.test.json), a slim config that mounts the plugin, activates Twenty Twenty-Five, and serves on port **8889**. If an instance is already running the tests use it.

The test site is at `http://localhost:8889`, the user is `admin` and the password is `password`.

Authentication happens once, in [`test/e2e/global-setup.js`](../../../test/e2e/global-setup.js). It logs in over the REST API using `@wordpress/e2e-test-utils-playwright` and writes the session to `test/e2e/storageState.json`, which every test then reuses. No test types a password.

### Run the suite

```bash
npm run test:e2e
```

A single file:

```bash
npm run test:e2e -- event-tests/event-display.spec.js
```

Watch it happen in a visible browser:

```bash
npm run test:e2e -- --headed
```

Step through a failure interactively:

```bash
npm run test:e2e -- --debug
```

Point the suite at a different site:

```bash
WP_BASE_URL=http://localhost:8889 npm run test:e2e
```

## What the suite covers

Tests live in [`test/e2e/`](../../../test/e2e/), grouped by what they exercise:

| Directory | Covers |
|---|---|
| `event-tests/` | What a visitor sees of an event's date and time. Venues: adding one from an event, changing it, and keeping a hidden one hidden. Recurring events: making an event repeat, changing or canceling one occurrence, the Occurrence Selector, event lists and the calendar, RSVPs and comments for each occurrence, and old links after a schedule change. Also a regression guard for [#1607](https://github.com/GatherPress/gatherpress/issues/1607), where stepping the year down in the datetime picker crashed the editor |
| `rsvp-tests/` | What happens to RSVPs when a schedule change removes their occurrences, and the emails about it. The reminders attendees get before an event starts. Who gets the link to join an online event. Also the RSVP flows: publishing an event that takes RSVPs, attending and changing to not attending, the waiting list, guests, anonymous attendees, and RSVPs by email from visitors without an account |

Each spec is a plain Playwright file that talks to the page directly, and takes `test` and `expect` from `helpers/playwright.js`. There is no page-object layer or fixture factory to learn before writing one.

## Seeing what the tests don't cover

The [E2E Coverage](https://github.com/GatherPress/gatherpress/actions/workflows/e2e-coverage.yml) workflow runs every Monday, and whenever someone starts it. It runs the suite, and reports which lines of PHP and JavaScript ran. Each run's page has a summary: the files no test uses, and the ones in use that miss the most lines. Its `e2e-coverage` artifact shows every file line by line.

Use it to find what to test next, not as a score to raise:

- A line that ran isn't always checked. A page that loads runs a lot of code no test looks at.
- Not everything needs an E2E test. Unit tests cover what people never see, such as uninstalling and WP-CLI commands, and WP-CLI runs outside the site the report watches.

It's separate from SonarCloud, which counts only the unit tests, and no pull request has to reach a number.

To run it yourself, with the test site running:

```bash
E2E_COVERAGE=1 npm run build
test/e2e/coverage-report/setup.sh <container>
E2E_COVERAGE=1 npm run test:e2e
docker exec -w /var/www/html/wp-content/plugins/gatherpress <container> php -d memory_limit=2G test/e2e/coverage-report/report.php
node test/e2e/coverage-report/report.js
```

`<container>` is the name of the test site's WordPress container, from `docker ps`. The report is in `coverage/e2e/`. Afterward, run `npm run build` again, and restart the site with `npm run wp-env -- start --config .wp-env.test.json --update` to stop recording.

## Configuration

[`playwright.config.js`](../../../playwright.config.js) holds the settings worth knowing:

- **One worker, no parallelism.** WordPress tests share one database, and parallel runs fought over it.
- **Retries**: twice in CI, once locally.
- **Timeouts**: 180s per test, 30s for navigation, 15s for an action, 10s for an expectation. WordPress admin is slow enough that the defaults produce false failures.
- **On failure**: a screenshot. **On the first retry**: a trace and a video.
- **Reporters**: an HTML report, a stepped list in the terminal, and JUnit XML at `test-results/junit.xml`. In CI, a failure is also marked on the pull request, at the line that failed.

## Debugging a failure

Open the HTML report from the last run:

```bash
npx playwright show-report
```

Or replay a failing test as a trace, which gives you the DOM, console and network at every step:

```bash
npx playwright show-trace test-results/<test-name>/trace.zip
```

For more detail while the test runs:

```bash
DEBUG=pw:api npm run test:e2e
```

| Symptom | Likely cause | Fix |
|---|---|---|
| Everything fails at login | Stale or corrupt session | Delete `test/e2e/storageState.json` and re-run; global setup rebuilds it |
| One selector never resolves | Markup changed | Update the selector, and prefer a role or label over a class |
| Timeout on page load | Slow admin, not a bug | Raise `navigationTimeout` in the config |
| Passes alone, fails in the suite | Leftover data from an earlier test | Clean up what the test created |

## Writing a test

Keep it close to what a person does, and assert on what they would see.

```javascript
const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { createEvent } = require( '../helpers/rsvp-event' );
const { openAs } = require( '../helpers/people' );

test( 'a visitor sees when the event is', async ( { browser } ) => {
	const { baseURL, storageState } = test.info().project.use;
	const requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
	const eventId = await createEvent( requestUtils, {
		title: `Team standup ${ Date.now() }`,
		content: '<!-- wp:gatherpress/event-date /-->',
	} );

	try {
		const page = await openAs( browser, baseURL, `/?p=${ eventId }` );

		await expect( page.getByText( '6:00 pm to 8:00 pm' ) ).toBeVisible();
	} finally {
		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ eventId }`,
			method: 'DELETE',
			params: { force: true },
		} );
	}
} );
```

Most tests need an event, and often people. The helpers in [`test/e2e/helpers/`](../../../test/e2e/helpers/) create them, so look there before writing your own:

| Helper | What it does |
|---|---|
| `rsvp-event.js` | Creates an event a week from now, or starts one from the "Event with RSVP" pattern |
| `repeating-event.js` | Creates a repeating event, with RSVPs |
| `people.js` | Creates members, and opens a page as one of them or as a visitor |
| `rsvp-page.js` | RSVPs on an event's page, and finds the attendees |
| `schedule-editor.js` | Edits a repeating event's schedule or one occurrence, and saves |
| `venue.js` | Creates venues, answers address lookups, and reads the location in a calendar file |
| `online-event.js` | Makes an event online, and checks who gets the link to join it |
| `mail-log.js` | Checks which emails were sent, and to whom |

Once your test passes, check that it can fail: take your fix out and run it again. A test that still passes isn't testing your change. Rebuild first if the change is in `src/`, and wait a few seconds after changing PHP, because the test site caches it.

A few things that keep these tests from turning flaky:

- **Select by role, label or text**, not by generated class names. `page.getByRole( 'button', { name: 'RSVP' } )` survives a markup refactor; `.css-1a2b3c` does not.
- **Wait for a condition, never a duration.** `await expect( thing ).toBeVisible()` retries until the timeout; `waitForTimeout( 5000 )` is both slower and less reliable.
- **Make the data unique.** Two tests that both publish "Test Event" will eventually collide. Add a timestamp.
- **Clean up what you create**, so the next test starts from a known state.
- **Name the test after the behavior**, not the mechanics: "should show the waiting list when the event is full" tells you what broke; "test rsvp 3" does not.

For a longer walkthrough of the suite's internals, see [`test/e2e/README.md`](../../../test/e2e/README.md).
