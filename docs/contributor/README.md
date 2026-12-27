# Contributing to GatherPress

Everything you need to work on GatherPress itself: the environment, the test suites, the branch model, and the ways to help that involve no code at all.

If you are building *with* GatherPress rather than *on* it, you want the [developer docs](../developer/README.md) instead.

## Before anything else

Read the [Code of Conduct](../../CODE_OF_CONDUCT.md). It applies in the repository, in Slack, and at events, and it is the one thing here that is not optional.

## Finding something to work on

Every issue is filed against a **release milestone**, so the fastest way to contribute something that lands soon is to work from the [milestone we are currently focused on](https://github.com/GatherPress/gatherpress/milestones) rather than from the full issue list. Anything outside the current milestone may be a while off, however good it is.

Once something catches your eye, **read the activity on it before you start**. Check whether it is already assigned, whether somebody has left comments that change the shape of it, and whether a pull request is already open. That is a minute of reading that saves you from rebuilding work somebody has already done.

If it is unclaimed and you think you can finish it in a reasonable amount of time, **say so in a comment**. A maintainer will assign it to you, which tells everyone else it is taken.

You do not have to write code to be useful on an issue. Commenting on an idea, pointing out a case nobody considered, or reviewing an open pull request all move an issue forward, and all of it is welcome.

Stuck, or not sure whether something is a good first issue? Ask. The maintainers and other contributors are in Slack:

- **[#gatherpress in the Make WordPress Slack](https://wordpress.slack.com/archives/C07NB4N0ESJ)**, which is open to anyone with a WordPress.org account. Start here.
- **[The GatherPress Slack](https://join.slack.com/t/gatherpress/shared_invite/zt-2luaqcruf-iQm_o2UuKBpnX7zfRCxMAg)**, where the day-to-day work happens, including a weekly huddle. Ask if you would like to join.

## Contributing code

### Set up

[Developer docs → Local Development](../developer/README.md) covers forking, cloning, installing dependencies and starting `wp-env`. The short version:

```bash
git clone git@github.com:YourGitHubUsername/gatherpress.git
cd gatherpress
npm install
composer install
npm run build
npm run wp-env start
```

### Branches and pull requests

- **`develop` is the trunk.** Branch from it, and target it with your pull request. `main` reflects what has been released and only receives release-train PRs.
- **Pull requests into `develop` are squash-merged.** Branch protection enforces linear history and signed commits, so one tidy commit is what lands however many you pushed.
- **Fixes are born on `develop`**, even when they are destined for a patch release. Patch branches receive them as cherry-picks.
- **Every pull request needs changelog handling**: either a file in `.github/changelog/` (`composer changelog:add` writes one) or the `Skip Changelog` label for changes nobody would read about, such as CI tweaks or docs.
- **A change to the plugin's code needs an end-to-end test**, or the `Skip E2E` label and a line on why it doesn't need one. See [Does my pull request need one?](e2e-tests/README.md#does-my-pull-request-need-one)
- **Leave "Allow edits by maintainers" ticked** when you open a pull request from a fork. GitHub ticks it by default, so this is mostly about not unticking it.

That last one matters more than it looks. A pull request often needs a rebase, a conflict resolved, a changelog entry, or a small change to get it over the line, and it is usually faster for a maintainer to push that commit than to describe it and wait. Without that box ticked nobody can push to your branch, so a change that was minutes from merging can sit for days instead. You keep authorship and you keep the credit either way.

The full picture, including how releases are cut, is in the [release process](release-process.md).

### Conventions

`AGENTS.md` in the repository root is the house style: US English, WordPress Coding Standards, `@since TBD` on anything new, which CSS unit belongs where, and a long list of other patterns this codebase has settled on. It is written for AI coding agents and is just as useful to people.

Read request input through `Utility::get_http_input()` rather than `$_GET`, `$_POST` or `$_COOKIE`. It sanitizes the value with `sanitize_text_field()` unless you pass another sanitizer, and returns `''` when the value is missing or not a string:

```php
$tab = Utility::get_http_input( INPUT_GET, 'tab', 'sanitize_key' );
```

For a value that can come by GET or POST, which is what `$_REQUEST` covered, use `Utility::get_request_input( 'status' )`. It reads POST first, then GET. Read a superglobal directly only where the helper cannot work: `$_SERVER`, array values such as bulk-action IDs, and loops over every key. The [unit test guide](unit-tests/README.md#faking-request-input) covers faking input in tests.

Run the linters before you push, because CI will:

```bash
npm run lint:php
npm run lint:js
npm run lint:css
npm run lint:md:docs
```

### Using AI tools

Plenty of contributors use AI assistants. So do we, and we are not going to pretend otherwise or ask you to.

What matters is that **you are steering it**, and that what you open a pull request with represents the quality of code you would expect from yourself. An agent will happily produce something plausible that does not work, and it cannot tell you which of its guesses it is least sure about. You can.

In practice that means three habits:

- **Review your own code before you ask anyone else to.** Read the whole diff as though somebody else wrote it. If there is a line you cannot explain, that line is not ready.
- **Test that it does what it claims.** Run it. Click the thing. Check the case the change was supposed to fix, and the nearby case it might have broken.
- **Check it is safe.** Generated code can look right and still trust input it should not. Make sure input is sanitized, output is escaped, capabilities and nonces are checked, and SQL goes through `$wpdb->prepare()`.

The pull request template has an optional **AI assistance** section. If a tool wrote a significant part of your change, tick the box and say briefly what it wrote and how you checked it, including those security points. It gives reviewers context on where to look closer, and it is not a judgment of the pull request.

If you use a coding agent, point it at [`AGENTS.md`](../../AGENTS.md), the house style written for agents. `CLAUDE.md` links to the same file, so Claude Code picks it up on its own.

If you are new to coding, that is genuinely fine and you are welcome here. We like helping people level up on this project, and asking a question in Slack is never the wrong move. The reason we are direct about this is that people run real websites on GatherPress, [WordPress.org](https://wordpress.org/) among them, and a bug that ships is somebody's event page on the day of their event.

None of this is a bar to clear before you are allowed to contribute. It is the same standard the maintainers hold themselves to, and the more of us reviewing and testing, the better it gets for everyone.

### Tests

| Suite | Command | Guide |
|---|---|---|
| PHP unit | `npm run test:unit:php` | [unit-tests](unit-tests/README.md) |
| PHP unit, multisite | `npm run test:unit:php:multisite` | [unit-tests](unit-tests/README.md) |
| JavaScript unit | `npm run test:unit:js` | none |
| End-to-end | `npm run test:e2e` | [e2e-tests](e2e-tests/README.md) |

New code is expected to be covered on every branch, not just the happy path. `AGENTS.md` is specific about what that means.

### Tooling

- [Screenshot generator](screenshot-generator/README.md): regenerates the WordPress.org screenshots, in every locale
- [Playground PR previews](playground-pr-preview/README.md): the live preview attached to each pull request
- [Release process](release-process.md): the version bump, the credits script, and the whole release train

## Contributing without writing code

Code is one contribution among several, and the others are genuinely short-handed.

### Test a pull request

Every pull request gets a Playground preview link: a real WordPress with the branch installed, seeded with demo data, that you can click through in a browser tab. No checkout, no local setup.

Open one, try the thing the PR claims to fix, and say what happened. "Works on my phone too" and "the modal closes but the count does not update" are both more valuable than silence. [Playground PR previews](playground-pr-preview/README.md) explains how to shape the preview when a PR needs a particular setup.

### Triage issues

New issues need someone to reproduce them, add the version and environment, and say whether they are still happening. A confirmed bug with clear steps is most of the way to a fix; an unconfirmed report is a question nobody can act on.

Browse [open issues](https://github.com/GatherPress/gatherpress/issues) and start with the ones nobody has answered, or work through the [current milestone](https://github.com/GatherPress/gatherpress/milestones) if you would rather help with what is shipping next.

### Translate

GatherPress is translated on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/gatherpress/). Suggestions are open to anyone with a WordPress.org account, and locale teams review them.

Strings for a release reach translators when its beta is tagged, so translating early in a cycle means the release ships with your locale complete.

### Add to the demo data

The demo content behind every Playground preview and screenshot lives in [gatherpress-demo-data](https://github.com/GatherPress/gatherpress-demo-data). Real meetups make better demos than filler, so adding your own events is a contribution to every preview anyone opens.

### Talk about it

Write about how your group uses it, answer a question in the [support forum](https://wordpress.org/support/plugin/gatherpress/), post a screenshot of your events page. Most people find GatherPress because somebody they follow mentioned it.

### Show up

- **[#gatherpress in the Make WordPress Slack](https://wordpress.slack.com/archives/C07NB4N0ESJ)**: open to anyone with a WordPress.org account
- **[GatherPress Slack](https://join.slack.com/t/gatherpress/shared_invite/zt-2luaqcruf-iQm_o2UuKBpnX7zfRCxMAg)**: where the day-to-day work is discussed, including a weekly huddle. Ask if you would like to join
- **[gatherpress.org/get-involved](https://gatherpress.org/get-involved)**: the current list of ways to help

## Credits and access

Contributors are credited by their **WordPress.org username**, on the in-plugin Credits screen and on WordPress.org. Link your GitHub account on your [profiles.wordpress.org](https://profiles.wordpress.org/) profile and the automation resolves you without anyone having to do it by hand.

[Contributing](../contributing.md) covers how credits are grouped, how someone moves between groups, and who to ask for repository or infrastructure access.
