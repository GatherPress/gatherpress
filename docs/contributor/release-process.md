# Release Process

This page is the single source of truth for release managers cutting a stable release, a patch release, or a pre-release of GatherPress. The tag-driven mechanics are automated by [`.github/workflows/release.yml`](../../.github/workflows/release.yml); this doc covers the full release train around them (what to do before the tag, what the tag automates, and what must happen after), based on how the 0.34.0 release actually shipped. Automation of the remaining manual steps is tracked in [#1921](https://github.com/GatherPress/gatherpress/issues/1921).

## Branch model

- **`develop`** is the trunk. All feature and fix PRs target it, every PR is
  **squash-merged** (branch protection enforces linear history and signed
  commits), and every PR carries either a `.github/changelog/` entry file or
  the `Skip Changelog` label. A PR that changes the plugin's code also adds to
  the end-to-end tests or carries the `Skip E2E` label. One that brings released
  fixes back to develop usually needs that label.
- **`main`** reflects the released state. Only release-train PRs target it: the develop→main release merge, patch release branches, changelog parity syncs, and backports of workflow changes. Release merges into main use **merge commits: never squash** a develop→main PR (squashing 1,000+ commits into one guarantees the branches permanently diverge). If main's protection has "Require linear history" enabled, it must be unchecked for the release merge to land.
- **Fixes are born on `develop`.** Patch releases receive them as
  cherry-picks (see [Patch release flow](#patch-release-flow)); nothing
  original should be written on a patch branch unless the bug doesn't exist
  on develop.
- **Workflow changes reach `main` by backport.** Release tags run `main`'s copy of `.github/workflows`, so a workflow fix or an action update on `develop` does nothing for a release until it reaches `main`. Label the `develop` PR `Backport to main`: when it merges, [`backport-to-main.yml`](../../.github/workflows/backport-to-main.yml) cherry-picks it onto a branch off `main` and opens a draft PR. Merge that PR with a merge commit. If the cherry-pick conflicts, the workflow comments on the `develop` PR with the commands to do it by hand. To backport a PR labeled after it merged, run the workflow from the Actions tab with its number. Dependabot's GitHub Actions updates carry the label.
- **GatherPress Alpha is versioned in lockstep.** It refuses to run when its version differs from core's, so every core release (stable or patch) needs a matching version sync and release in [gatherpress-alpha](https://github.com/GatherPress/gatherpress-alpha). Alpha mirrors this branch model for exactly that reason: its `develop` carries whatever core's `develop` carries and is where pre-releases are tagged, its `main` is the released state. The pairing is one rule (core develop with alpha develop, core main with alpha main), and because the version check is exact string equality, mixing them across branches makes Alpha inert.

## What gets automated

Pushing a tag of the form `X.Y.Z` (stable) or `X.Y.Z-alpha.N` / `-beta.N`
(pre-release) triggers `release.yml`. The workflow:

| Tag pattern             | Distro zip                  | GitHub Release entry | Changelog body source                       | wp.org deploy |
| ----------------------- | --------------------------- | -------------------- | ------------------------------------------- | ------------- |
| `0.34.0`                | `gatherpress.0.34.0.zip`    | Release (latest)     | Rolled-up `[0.34.0]` section, committed back to `CHANGELOG.md` via auto-PR | Yes |
| `0.34.0-alpha.1`        | `gatherpress.0.34.0-alpha.1.zip` | Pre-Release    | Rolled-up `[0.34.0-alpha.1]` section computed in an ephemeral checkout (no commit) | No |
| `0.34.0-beta.1`         | Same shape as alpha         | Pre-Release          | Same shape as alpha                         | SVN trunk sync and `tags/0.34.0-beta.1` only; `Stable tag:` stays pinned, so the served version doesn't change |

The distro zip's outer filename carries the version; the inner layout is
always `gatherpress/...` so it installs cleanly under the right slug.
Stable tags are cut from `main`; pre-release tags are cut from `develop`.

## Version bump generation

Version bumps are never hand-edited. The generator lives in-repo at
`.github/scripts/release/generate-version.php`
([#1827](https://github.com/GatherPress/gatherpress/issues/1827) retired the
old `wp gatherpress develop generate_version` WP-CLI command in the
[gatherpress-develop](https://github.com/GatherPress/gatherpress-develop)
plugin). Run it via the **Version Bump** workflow (Actions → Version Bump →
enter the version, and the branch: `develop`, or `version-X.Y.Z` for a
patch), or locally:

```bash
npm run version:bump -- --version=X.Y.Z
npm i --package-lock-only
```

It reads the target version's credits file at
`.github/scripts/release/credits/X.Y.Z.json` (hand-added first via a normal
PR; new contributors accumulate in `credits/unreleased.json` and fold in
automatically at bump time). A patch version with no file starts as a copy
of the previous patch's file, so `X.Y.1` starts from `X.Y.0`, contributors
included: a patch keeps everyone credited for the release it patches and only
adds to them. Only a new minor or major cycle starts `contributors` empty (see
"Open the next cycle" below). It then writes:

- `gatherpress.php` `Version:` header, `package.json` version, `readme.txt`
  `Stable tag:`, the version badge in `README.md`, and the regenerated
  `includes/data/credits.php`.
- The GatherPress Alpha `Version:` header in the sibling `../gatherpress-alpha` checkout, when present. The Version Bump workflow runs with no sibling checkout and skips it, so alpha's version PR is opened separately (see the release-train PR list below).
- `SECURITY.md` supported-versions tables in both plugins.

`README.md`, `readme.txt`, `includes/data/credits.php`, and `SECURITY.md` are generated output, never edit them by hand. The `npm i --package-lock-only` step above refreshes the lockfile to match the new `package.json` version.

## Pre-release flow

**Use case.** You want testers to be able to download a build of the
in-progress release and see what's queued for it, without touching wp.org.

**Prepare the version PRs** (one release train, three PRs, in merge order):

1. **Credits file** → this repo's
   `.github/scripts/release/credits/X.Y.Z-suffix.N.json`, added via a normal
   PR to `develop`. Usually the leads/team roster copied forward; new
   contributors accumulate in `credits/unreleased.json` and the bump folds
   them in automatically.

   **On the cycle's first alpha**, copy forward from the `-alpha.0` marker
   file and delete it in the same PR. The marker only exists between one
   release and the next, so it should not outlive the cycle it opened.
   Copy before deleting, in that order: the alpha.0 bump folded
   `credits/unreleased.json` into that file and emptied it, so deleting
   first drops every contributor who landed work during the window.
2. `version-X.Y.Z-suffix.N` → gatherpress-alpha `develop`: the synced version header (`Skip Changelog` label). Opened by that repo's **Version Bump** workflow, core's Version Bump workflow dispatches it automatically when the `GATHERPRESS_ALPHA_TOKEN` secret is configured, and otherwise prints the `gh workflow run` one-liner in its run summary.
3. `version-X.Y.Z-suffix.N` → core `develop`: the generated bump
   (`Skip Changelog` label). Opened by core's **Version Bump** workflow.

After the core release workflow finishes, its `alpha-handoff` job likewise dispatches (or documents, without the token) the matching gatherpress-alpha release, alpha's workflow refuses to cut a release until its version PR has merged, so triggering it early fails loudly rather than shipping a mismatch.

**Cut it:**

```bash
git checkout develop
git pull origin develop
git tag 0.34.0-alpha.1
git push origin 0.34.0-alpha.1
```

**What the workflow does:**

1. Detects the tag is a pre-release (the `-alpha.` / `-beta.` suffix).
2. Builds `gatherpress.0.34.0-alpha.1.zip` via `npm run plugin-zip`.
3. Runs the changelog rollup in an ephemeral working copy and extracts the resulting `[0.34.0-alpha.1]` section as the release body. The changes never get committed anywhere, they evaporate when the job ends.
4. Creates a GitHub **Pre-Release** with the zip attached and the rolled-up body. The Pre-Release is **not** marked as the latest release.
5. **`.github/changelog/*` entries are left in place** in the repository so the eventual stable release still has them.
6. Skips the wp.org deploy for alpha tags. Beta tags sync SVN trunk and create a matching SVN tag instead, without changing the served version (see the beta check below).

Testers downloading the pre-release zip see the same changelog body they'd see at stable release time, minus any further entries that land between now and then.

A pre-release zip also carries `@since TBD` in the docblocks of anything new, and that is intended rather than a bug. Only a stable bump resolves those tags, because a fix on `develop` can still be cherry-picked into a patch release and ship there first. Stamping the alpha's base version would claim a release the symbol may never appear in.

**Verify after the workflow lands:**

- [GitHub Releases page](https://github.com/GatherPress/gatherpress/releases) shows the new tag with a "Pre-release" badge.
- The release body matches the queued `.github/changelog/` entries.
- PR numbers in the release body are **links**, not literal `[#1234]` text. See the troubleshooting entry below if they are bare.
- The attached zip downloads as `gatherpress.X.Y.Z-alpha.N.zip` and unzips with a `gatherpress/` top-level directory.
- wp.org listing at <https://wordpress.org/plugins/gatherpress/> is **unchanged**: the served version comes from trunk's `Stable tag:`, which the trunk sync deliberately preserves.
- For **beta** tags only: SVN trunk is synced to the beta so [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/gatherpress/) picks up new strings in its Development project (check they appear there), and a matching SVN tag is created so the beta shows as a named download in the plugin page's [Advanced view](https://wordpress.org/plugins/gatherpress/advanced/). The new tag may need a release-confirmation click first.
- Tag and release GatherPress Alpha at the same version (its own tag-driven `release.yml`, GitHub-only).

## Stable release flow

**Use case.** Cutting a real release that ships to end users via wp.org.

### 1. Pre-flight

- [ ] All issues in the release's milestone are closed or moved.
- [ ] Queued `.github/changelog/` entries read correctly (skim, fix anything off).
- [ ] Read the **Release preview** comment on the `version-X.Y.Z` PR into main. The `release-preview.yml` check rehearses the tag's rollup on the PR merged into main, and comments the rolled `## [X.Y.Z]` section and the `@since` tags the rollup will carry back to develop or leave for a human. It fails when the tag would, for example on a missing link line under the previous version's heading, which the parser refuses (see Troubleshooting). It runs again on each push, so fix the branch and let it rerun.
- [ ] Credits file for `X.Y.Z` added at `.github/scripts/release/credits/X.Y.Z.json`: by convention a copy of the latest pre-release file, roster corrections applied to the pre-release file first.
- [ ] `npm run version:bump -- --version=X.Y.Z` (or the Version Bump workflow) + `npm i --package-lock-only`; version PRs opened and merged in order: credits file, alpha sync, core `version-X.Y.Z` → develop.

### 2. Release merge (develop → main)

`main` lags develop by a whole cycle and carries release-line commits of its
own, so this is a real merge, not a fast-forward. The release ships exactly
what develop has, so **first check that develop has every fix on `main`**.
The merge drops anything that exists only on `main`, without a warning. List
what reached `main` since the last minor or major release:

```bash
git fetch origin --tags
git log --no-merges --oneline X.Y.0..origin/main    # X.Y.0: the last minor or major
```

Skip the version bumps, changelogs and credits. For each of the rest, find the
change on develop. A cherry-pick names its develop commit in its message. A
security fix names a private commit instead, so look for the public PR that
brought it to develop. Bring anything missing to develop first, in its own PR.

Then merge:

```bash
git checkout develop && git pull origin develop
git checkout -b version-X.Y.Z          # reuse the name after its develop PR merged
git merge -s ours origin/main          # records main as merged, keeps develop's files
git diff origin/develop                # MUST be empty, tree identical to develop
git push -u origin version-X.Y.Z
gh pr create --base main --title "Release X.Y.Z"
```

`-s ours` keeps every file as it is on the branch, so there are no conflicts to resolve. Don't use `-X ours`, which still takes `main`'s changes wherever they don't conflict. A plain `git merge origin/main` conflicts in dozens of files, because Git can't tell that the patch commits on `main` are copies of develop's.

If `main` moves before the PR merges, check the new commits the same way and run the merge again.

**Merge the PR with a merge commit** (toggle "Require linear history" off on
main first if enabled). Never squash it.

### 3. Tag it

```bash
git checkout main && git pull origin main
git tag X.Y.Z
git push origin X.Y.Z
```

**What the workflow does:**

1. Detects the tag is stable (no `-alpha.` / `-beta.` suffix).
2. Aggregates every entry file in `.github/changelog/` into a new `## [X.Y.Z] - YYYY-MM-DD` section at the top of `CHANGELOG.md`, appending `[#NNNN]` PR references, and **deletes** the entry files (dotfiles like `.gitkeep` survive, which is why the directory persists in git).
3. Commits that rollup to a new `release/X.Y.Z` branch and **opens an auto-PR back to `develop`** (with the `Skip Changelog` label), carrying the version's credits file along when develop does not have it. On a stable tag it also opens **`sync/X.Y.Z-changelog-parity` against `main`** with the same changelog changes, which is not on auto-merge.
4. Builds `gatherpress.X.Y.Z.zip` with the rolled-up `CHANGELOG.md` from step 2 in it. The tag commit's own copy predates the rollup, so the build and the wp.org deploy take the rolled file from the rollup job rather than the checkout; before this, every shipped changelog was one release behind.
5. Creates a GitHub **Release** with the zip attached, marked as **latest**, with the `[X.Y.Z]` section as the body.
6. Deploys to wordpress.org via the `10up/action-wordpress-plugin-deploy` action using the `SVN_USERNAME` / `SVN_PASSWORD` secrets.

### 4. After the tag: closing the loop

Every one of these is required; skipping any of them bites the next release:

- [ ] **Confirm the wp.org release.** wp.org emails committers a release
  confirmation link; the new version is not live in the plugin directory
  until a committer clicks it.
- [ ] **Confirm the `release/X.Y.Z` rollup PR auto-merged into develop.** The workflow creates its commit via the API (GitHub-signed) and enables auto-merge (squash), so it lands on its own once checks pass, this brings the rolled-up `CHANGELOG.md` to develop and removes the consumed entry files. It does not auto-merge when it lists `@since` tags needing a look (see the next steps). If it's still open for another reason, see Troubleshooting.

  Know what that PR is before you touch it: the workflow branches
  `release/X.Y.Z` **off `develop`** and commits only the rollup onto it:
  the new section and its link line, the deleted entry files, any `@since`
  tags it carries back, and the credits file when develop lacks it. That
  needs develop's `CHANGELOG.md` to match the tag's, which the previous
  release's parity step keeps true. If it doesn't, the run warns and
  branches off the tag instead, and the PR can go `DIRTY`. Do **not**
  resolve that by merging `main`'s state into `develop`; see "The rollup PR
  is DIRTY" below.
- [ ] **Check `CHANGELOG.md` on both branches has exactly one `## [X.Y.Z]`
  heading and a matching `[X.Y.Z]:` link line**, and that `main` has no
  duplicate headings. A re-run of the tag after the entries were consumed
  writes a second, empty heading (see "I need to move the tag" below).
- [ ] **Check the PR numbers in the new changelog section are links.** `changelogger --add-pr-num` only emits bare `[#1234]` markers; the rollup job runs `.github/scripts/link-changelog-prs.php` immediately afterward to turn them into inline links. Bare markers mean that step did not run. See Troubleshooting.
- [ ] **Merge the changelog parity PR to main** (`sync/X.Y.Z-changelog-parity`,
  "Carry the X.Y.Z changelog to main"). The tag opens it alongside the
  rollup, with the same file changes applied to main: the rolled section and
  the consumed entry files removed. It is deliberately **not** on auto-merge,
  because main is the released state. Merge it with a merge commit, never a
  squash. Without it, the next patch release cut from main re-rolls every
  already-released entry into its changelog.

  If the commit step failed because main moved between the tag and the run,
  the job says so rather than committing onto a stale branch. Rebuild it the
  way a DIRTY rollup is rebuilt, below.
- [ ] **Check the rollup PR for an `@since` note.** A patch stamps `@since`
  on its own branch, so develop still says `TBD` for the same symbols. The
  rollup carries back every docblock that is byte-identical apart from the
  tag, and lists anything it could not match with certainty in the PR body.
  The release preview comment listed the same ones before the tag. The PR
  is not set to auto-merge when there are any: resolve them on its branch,
  then merge it, or the next minor claims them.
- [ ] **Check develop has the version's credits file** at
  `.github/scripts/release/credits/X.Y.Z.json`. A patch's file is written on
  the `version-X.Y.Z` branch, so it only reaches main; the rollup PR carries
  it back when develop is missing it. For a minor it is already there from
  the bump.
- [ ] **Release GatherPress Alpha**: merge its `version-X.Y.Z` sync PR if not already done, **and make sure alpha has a changelog entry file for `X.Y.Z` on the branch it releases from**. Alpha's rollup has nothing to write without one and its release fails at "Extract release body" before tagging; 0.35.3 needed a second PR for exactly this. A local `npm run version:bump` for a stable version adds `.github/changelog/sync-X-Y-Z` to the sibling `../gatherpress-alpha` checkout when it has no entries, so commit that file with the header change. The Version Bump workflow has no sibling checkout, so after it, add the entry by hand ("Track the GatherPress X.Y.Z release, which the plugin is version-locked to.", or "patch release" for a patch). Then let the core release workflow's `alpha-handoff` job dispatch alpha's release (automatic with the `GATHERPRESS_ALPHA_TOKEN` secret; otherwise run the `gh workflow run release.yml` one-liner from the job summary, a manual `git tag X.Y.Z && git push origin X.Y.Z` on alpha still works too, tagged on the branch that version lives on: `main` for a stable, `develop` for a pre-release). Alpha's release train mirrors core's, so its stable releases also want a develop→main merge before the tag. Merge alpha's own rollup PR afterward (unlike core's, it is not on auto-merge; if it is `DIRTY`, rebuild it on `develop` as alpha's runbook describes under "The rollup PR is DIRTY" rather than merging it), then alpha's **changelog parity PR** too: on a stable tag its workflow opens `sync/X.Y.Z-changelog-parity` against `main`, not on auto-merge, and like core's it takes a merge commit, never a squash. That step arrived in alpha #122, so a release whose alpha `main` doesn't have it yet still needs the rollup squash cherry-picked across by hand. Alpha's `main` also runs whatever copy of the workflow it has, which lags `develop` until alpha's next release merge; if a dispatch from the Actions tab builds the wrong branch, dispatch with `--ref main` (alpha #79 makes the checkout follow the version instead).
- [ ] **Bring the demo data in line with the new version** (minor and major
  releases only, not patches): follow the
  "Preparing demo-data for a new version of GatherPress" steps in the
  [gatherpress-demo-data README](https://github.com/GatherPress/gatherpress-demo-data#readme)
  so the Playground demo content matches the release. The demo data has one
  file per minor, and a patch keeps the `X.Y.0` file and its blueprint, as
  0.36.1 and 0.36.2 did.
- [ ] **Open the next cycle** (minor and major releases only, not patches): bump develop to `X.Y+1.0-alpha.0` via the **Version Bump** workflow and merge its PR. Add the `credits/X.Y+1.0-alpha.0.json` file first (the workflow refuses a version with no credits file), with `leads` and `noteworthy` copied from the most recent release's file (for a line that took patches, the `X.Y.N` file that landed on main rather than the `X.Y.0` one on develop) and `contributors` left empty. Contributors are credited for the version they worked on, so each cycle's list starts fresh and fills from `credits/unreleased.json`.

  This is a marker, not a release. Nothing is tagged, and only tags deploy,
  so merging it ships nothing. What it buys is that develop stops
  advertising the version that just went out: before this step develop's
  headers and README badge still read `X.Y.0` while the branch holds
  `X.Y+1` work, which is what
  [#2166](https://github.com/GatherPress/gatherpress/issues/2166) reported.

  The marker lives only until the cycle's first real alpha: `-alpha.1`
  copies its credits file forward and deletes it, per the pre-release flow.
  Alpha's Version Bump is dispatched by core's, so its `develop` picks up
  the same marker automatically; both repos' release workflows refuse to
  build anything from an `-alpha.0` tag.

  Known gap: the generator also moves `SECURITY.md`'s supported-versions
  table to `X.Y+1.x`, which overstates support while `X.Y.N` is the released
  line. Correct that row by hand until `patch_security_table()` learns to
  skip pre-release versions.
- [ ] **Check the spent branches are gone** in both core and alpha:
  `version-X.Y.Z`, `release/X.Y.Z`, `sync/X.Y.Z-changelog-parity`, any
  hand-built `rollup/X.Y.Z`, and the credits-file PR branch. Both
  repositories delete a branch when its PR merges, so only the branch of a
  PR closed without merging, such as a `DIRTY` alpha rollup that was
  rebuilt, needs deleting by hand.

**Verify:**

- [GitHub Releases page](https://github.com/GatherPress/gatherpress/releases) shows the new tag as "Latest release" with the zip attached.
- The shipped changelog is the rolled one: `unzip -p gatherpress.X.Y.Z.zip gatherpress/CHANGELOG.md | head -20` opens with `## [X.Y.Z]`, and so does <https://plugins.svn.wordpress.org/gatherpress/tags/X.Y.Z/CHANGELOG.md>. Every release before 0.35.3 shipped the previous version's changelog here, because the build and deploy jobs checked out the tag commit while the rollup wrote the section in its own job; the workflow now hands the rolled file to both. If a shipped copy is wrong anyway, see "The shipped CHANGELOG.md is one release behind" below.
- wp.org listing at <https://wordpress.org/plugins/gatherpress/> shows the new version (after the confirmation click; the directory can lag a few minutes).
- `develop` and `main` both have the `[X.Y.Z]` CHANGELOG section, and none of the release's entry files are left on either. After a minor, `.github/changelog/` is empty on both. After a patch, only `main`'s is: `develop` keeps the entries queued for the next minor, and only the ones the patch cherry-picked are gone.

## Patch release flow

**Use case.** Shipping `X.Y.1` for the released line while develop has moved
on to the next minor.

1. **Fixes land on develop first** via normal PRs (with changelog entry
   files), milestoned `X.Y.1`. Create that milestone when the first patch
   fix appears; it does not exist until someone makes it. Only fix directly on the patch branch when
   the bug doesn't exist on develop anymore.
2. **Cut the patch branch from main**: this is why the changelog parity
   step above matters; main must start with a clean `.github/changelog/`:

    ```bash
    git checkout main && git pull origin main
    git checkout -b version-X.Y.1
    git cherry-pick -x <sha-from-develop> [...]
    ```

    The `-x` records the source commit; the cherry-picks bring their
    changelog entry files along. Expect a conflict wherever `develop` has
    since touched the same lines (a docblock, a test's neighbor); resolve
    to the fix's own lines only, never to `develop`-only additions, and
    check the result is still the same patch:

    ```bash
    git range-diff DEVELOP_SHA^..DEVELOP_SHA MAIN_SHA^..MAIN_SHA
    ```

    **The tag runs whatever `.github/workflows/release.yml` is on `main`.**
    If `develop` changed the release workflow since the last release merge,
    cherry-pick those commits onto the patch branch too, or the patch ships
    with the old behavior (0.35.3 shipped a changelog one release behind
    for exactly this reason).

    Add files by path when committing on a patch branch. `git add -A`
    sweeps in anything untracked that happens to be in the working tree; an
    editor swap file rode into 0.35.3 that way and needed two PRs to take
    back out.
3. **Version bump on the patch branch**: push `version-X.Y.1`, then run the
   **Version Bump** workflow with version `X.Y.1` and branch
   `version-X.Y.1`. It starts the `X.Y.1` credits file from `X.Y.0`'s when
   there is none, folds in `credits/unreleased.json`, refreshes the lockfile,
   commits the bump onto the branch, and opens the release PR to `main` if the
   branch has none. Add any other contributors to the credits file first.
   Its run summary is the reminder to open alpha's `version-X.Y.1` PR against
   alpha's `main` by hand (it is a one-line header change); alpha's own
   Version Bump workflow only targets its `develop`.

   To bump locally instead, run `npm run version:bump -- --version=X.Y.1`
   and `npm i --package-lock-only` on the patch branch. The local bump also
   rewrites the Version header in a sibling `../gatherpress-alpha` checkout
   **on whichever branch it has checked out**. For a patch that must be
   alpha's `main`; if alpha is on `develop`, revert that file there.
4. **PR `version-X.Y.1` → main, merge, tag `X.Y.1` on main.** The workflow
   ships it exactly like a stable release (it is one), and opens
   `release/X.Y.1` → develop.
5. **Close the loop** exactly as in the stable flow: merge the rollup PR into develop promptly, because the fixes originated on develop, the rollup deletes those same entry files there, so the next minor's changelog won't re-list them: then parity-sync main, release alpha at `X.Y.1`, delete spent branches. Skip the "open the next cycle" step: develop is already on `X.Y+1.0-alpha.N` and a patch doesn't start a new line.

The next minor's [release merge](#2-release-merge-develop--main) keeps only
develop's files, so every fix in the patch has to be on develop too. When a
patch ships a smaller version of a fix, check that develop's version covers
everything the smaller one does.

## Security release flow

**Use case.** Shipping fixes for vulnerabilities that were found and fixed
in a private repository, so they stay out of public view until they ship.
It is a patch release whose fixes are born in the private repository
instead of on `develop`, and it differs from the patch flow in four ways.
0.37.3, the first full security audit, ran into each of them.

- **Ship on a Monday.** The WordPress.org Meta team, which runs
  events.wordpress.org on GatherPress, asks that security patches go out
  on a working day, so they can deal with any fallout. Other releases can
  still go out on a Friday.
- **The private repository runs no CI.** Its pull requests get no Actions runs,
  so a fix there has only been tested locally. Run the full PHP suites,
  single-site and multisite, with the coverage check on every branch you
  carry the fixes to. Then open the public release PR
  (`version-X.Y.N` → `main`) as soon as that branch is pushed, before the
  Version Bump, so every other check (spell check, PHPMD, `@since` tags)
  runs while there is still time to fix what it finds.
- **The patch branch lacks what `develop` has.** A fix written against
  `develop` can depend on configuration that came with work the release
  line doesn't have. In 0.37.3 the spell check rejected WordPress's
  `get_post_stati()` on the patch branch because `develop` had allowed it
  in `.typos.toml` with a feature that never reached 0.37. Fix that on the
  patch branch directly.
- **Changelog entries name private PRs.** The rollup stamps each entry with
  the PR number in the subject of the commit that added it, and on the
  patch branch those commits are cherry-picks of private PRs. Their numbers
  then link to unrelated public PRs. Before the tag, end each such entry
  with the public PR that brought the fixes to `develop`, for example
  ` [#2916]`; `add-changelog-pr-nums.php` leaves an entry that already ends
  in a marker alone. Check the Release preview comment for the result.

The fixes reach public `develop` through one PR from a branch that merges
the private fixes with current `develop`. Merge it before the tag, so the
tag's rollup deletes its entry files from `develop` instead of leaving them
for the next minor. Write the changelog entries and the public PR
descriptions in terms of what each fix protects, not how the vulnerability
could be exploited.

## Troubleshooting

### "Rolled-up CHANGELOG.md does not contain a `[X.Y.Z]` section"

The rollup job failed. Almost always means `.github/changelog/`
was empty at tag time. Confirm by checking out the tag locally and looking:

```bash
git checkout 0.34.0
ls .github/changelog/
```

If it's truly empty, the release shouldn't go out. There's nothing to ship. If there are entries but the rollup still failed, run the same command locally to reproduce:

```bash
vendor/bin/changelogger write \
  --use-version=0.34.0 \
  --release-date="$(date +%Y-%m-%d)" \
  --add-pr-num \
  --deduplicate=-1 \
  --yes
```

### "Heading seems to have a linked version, but link was not found"

The rollup job fails before anything ships, with changelogger naming the
previous release's heading (`## [X.Y.Z-1] - ...`). That heading has no
matching `[X.Y.Z-1]: https://github.com/GatherPress/gatherpress/compare/...`
line at the bottom of `CHANGELOG.md`; changelogger validates the heading it
is about to push down, so a rollup that wrote a heading without its link
only fails on the *next* release. The 0.35.2 rollup did this and 0.35.3's
first tag run caught it.

Add the missing link line on `main` (PR, merge commit) and on `develop`
(PR, squash) so parity holds, then delete and re-push the tag. The
pre-flight rehearsal above catches it before tagging.

### The changelog contains entries from the previous release

The tag was cut from a `main` that never got the previous release's parity
sync, so already-released entry files were still present and got rolled up
again. Fix main first (cherry-pick the previous rollup commit onto main),
delete the bad tag and GitHub Release, and re-tag.

### PR numbers in the changelog render as literal `[#1234]` text

`changelogger write --add-pr-num` appends bare markers and never links them.
`.github/scripts/link-changelog-prs.php` rewrites each one as an inline link
and runs as the last part of the rollup job, and again as the last step of
`composer changelog:write`. Inline links (rather than reference-style
definitions at the bottom of the file) are deliberate: the workflow extracts
a version's section out of `CHANGELOG.md` to use as the GitHub Release body,
and a definition living elsewhere in the file would not survive that.

Bare markers mean the script did not run. Repair the committed file by
running `php .github/scripts/link-changelog-prs.php` on develop and PRing the
result (it is idempotent, so it only touches unlinked markers), then check
that the workflow still calls it. This exact gap shipped in 0.34.0 and
0.34.1: the script was added in #1900 and wired into `composer
changelog:write`, but the rollup job calls `vendor/bin/changelogger` directly
and was never updated to match (#2035).

### The merge button is disabled for an admin

`develop`'s protection rule has "Do not allow bypassing the above settings"
on, so admins are held to the same rules. A review in the **Changes
requested** state blocks the merge even with zero required approvals, and
"dismiss stale reviews on push" only clears *approvals*, never change
requests. Either the reviewer re-reviews, or dismiss that review from the
PR page with a note pointing at the commit that addressed it. Toggling the
bypass setting works too but changes the standing policy.

### The release merge PR can't be merged with a merge commit

`main`'s branch protection has "Require linear history" enabled. GitHub reports "Merge commits are not allowed on this repository" even when the repo-level merge settings allow them, and a direct push of a merge commit is rejected with "This branch must not contain merge commits." Uncheck *Require linear history* in the `main` protection rule for the merge, and re-enable afterward if that's the standing policy.

### The rollup PR is DIRTY (or shows hundreds of files)

The workflow branches `release/X.Y.Z` off `develop`, but falls back to the
tag commit, with a warning in the run, when develop's `CHANGELOG.md` differs
from the tag's. A branch off the tag carries `main`'s whole state, so once
`develop` has moved past the release (`X.Y+1.0-alpha.0`, or any develop-only
change to a file the release touched), the PR goes `DIRTY` and auto-merge
cannot fire. Before #2528 every rollup branched off the tag.

Rebuild the branch as `develop` plus the rollup's changes. Don't cherry-pick
the rollup commit: the `@since` files it carries are develop's whole
contents, so its diff is against `main` and conflicts throughout. Start from
develop:

```bash
git fetch origin
git checkout -B release/X.Y.Z origin/develop
```

Then apply the rollup by hand:

1. Add the rollup commit's `## [X.Y.Z]` section and its `[X.Y.Z]:` link line
   to develop's `CHANGELOG.md`.
2. Delete the consumed entry files the rollup commit deletes.
3. Carry the `@since` tags. In a separate checkout of the tag, with
   develop fetched, run
   `php .github/scripts/release/carry-since.php --version=X.Y.Z > carry.json`.
   Base64-decode each `additions[].contents` and write it to its `path` in
   the rebuilt branch's worktree, not in the tag checkout. Don't take these
   from the rollup commit's diff: a file whose carried copy matches `main`'s
   shows no change there, which is how 0.36.1 lost 94 tags (#2527).
4. Copy `.github/scripts/release/credits/X.Y.Z.json` from `main` if develop
   lacks it.

Commit the result, and check that `git diff origin/develop` holds only those
changes. Then confirm every carried file landed. Run this in the rebuilt
branch's worktree; it should print nothing:

```bash
jq -r '.additions[].path' carry.json | while read -r file; do
	jq -r --arg file "$file" '.additions[] | select(.path == $file) | .contents' carry.json \
		| base64 --decode | cmp -s - "$file" || echo "not carried: $file"
done
```

Then `git push --force-with-lease origin release/X.Y.Z`, and auto-merge
takes it from there.

Never resolve it by merging `main` into `develop` through this PR: that would
carry the release's version strings, credits, and rollups onto `develop`.

### I need to move the tag after the rollup ran

Re-pushing `X.Y.Z` re-runs the whole workflow with the entry files already
consumed. changelogger then writes a second, empty `## [X.Y.Z]` heading and
the rollup job opens another `release/X.Y.Z` PR whose only real change is
that heading. Close that PR and delete its branch (nothing was consumed, so
the double-roll guard is satisfied). The zip is rebuilt from the new tag
commit, which is the point of moving it; the wp.org deploy sees
`tags/X.Y.Z` already exists and bails without touching SVN; the alpha
handoff dispatches again. Move the tag only after the parity cherry-pick,
so the new tree carries its own section.

### The shipped CHANGELOG.md is one release behind

The zip and the wp.org tag carried the tag commit's `CHANGELOG.md`, which
predates the rollup, on every release up to 0.35.3. The workflow now ships
the rolled file. If it happens anyway, fix the copies that shipped:

- **wp.org**: commit the rolled file into both the tag and trunk. Sparse
  checkouts keep it to one file each:

  ```bash
  svn checkout --depth empty https://plugins.svn.wordpress.org/gatherpress/tags/X.Y.Z t && svn update t/CHANGELOG.md
  svn checkout --depth empty https://plugins.svn.wordpress.org/gatherpress/trunk trunk && svn update trunk/CHANGELOG.md
  git show main:CHANGELOG.md > t/CHANGELOG.md && git show main:CHANGELOG.md > trunk/CHANGELOG.md
  svn diff t trunk        # must be the new section and its link line, nothing else
  svn commit --username gatherpress -m "Add the X.Y.Z changelog section" t/CHANGELOG.md trunk/CHANGELOG.md
  ```

  Do this before clicking the wp.org release confirmation and nobody
  downloads the stale copy.
- **GitHub Release asset**: replace only `CHANGELOG.md` *inside CI's own
  zip*, never a local rebuild (compiled chunk hashes differ from CI's), then
  `gh release upload X.Y.Z gatherpress.X.Y.Z.zip --clobber` and confirm
  every other entry's hash is unchanged. Re-tagging after parity has the
  same effect through the workflow, with the caveats in the entry above.

### The rollup auto-PR didn't merge on its own

The workflow signs its commit via the API and enables auto-merge, so the PR normally lands once checks pass. If it's stuck, merge it manually with squash (`gh pr merge --squash`, `--admin` if protection complains). Do not close the PR: unmerged, it leaves consumed entry files on develop and the next release double-rolls them. The release workflow now refuses to run a stable tag while a `release/*` PR is open, so an ignored rollup PR blocks the next release rather than corrupting its changelog.

### wp.org deploy failed

Usually means the `SVN_USERNAME` / `SVN_PASSWORD` secrets are stale or the
SVN repo state diverged. Quickest recovery:

1. Manually run `npm run plugin-zip` locally on the tag's commit.
2. Upload the zip to <https://wordpress.org/plugins/developers/add/> as the new version, or use `svn` to push it through the wp.org SVN flow manually.
3. File an issue to rotate the secrets if that's the root cause.

The GitHub Release stays correct regardless. It has already attached the zip and the release body. Note that if the SVN tag already exists, the deploy action **exits successfully without pushing anything** ("Version X.Y.Z ... was already published"). A re-run after a partial deploy silently no-ops with a green check. Clean up the bad SVN tag manually before re-running.

### Auto-PR for the changelog rollup didn't open

The rollup job failed late (after the rollup commit pushed but
before `gh pr create` ran). Check the job log; if the branch
`release/X.Y.Z` exists on `origin` with the rollup commit, open the PR
manually:

```bash
gh pr create \
  --base develop \
  --head release/0.34.0 \
  --title "Roll up changelog for 0.34.0" \
  --body "Automated rollup of .github/changelog/* entries." \
  --label "Skip Changelog"
```

### I tagged the wrong commit

Delete the tag locally and on origin, then re-tag:

```bash
git tag -d 0.34.0
git push --delete origin 0.34.0
# fix up the branch, then re-tag
git tag 0.34.0
git push origin 0.34.0
```

If the release workflow already ran against the bad tag, also:

- Delete the GitHub Release entry (it'll auto-recreate on the new tag push).
- Close the bogus auto-PR and delete its `release/X.Y.Z` branch.
- Revert the wp.org deploy if it shipped. Contact the wp.org plugin team if you can't.

## Secrets and permissions required

The workflow uses these secrets from the repo / org settings:

- `SVN_USERNAME`: wp.org SVN username (used by the wp.org deploy step only).
- `SVN_PASSWORD`: wp.org SVN password (used by the wp.org deploy step only).
- `GITHUB_TOKEN`: auto-provisioned; the workflow declares least-privilege scopes per job (`contents: write` for the rollup commit + Release creation, `pull-requests: write` for the auto-PR).
- `BACKPORT_TOKEN`: used by `backport-to-main.yml` only. A fine-grained personal access token for this repository with Contents, Pull requests and Workflows set to read and write. `GITHUB_TOKEN` can't push commits that change `.github/workflows`, and PRs it opens don't start CI.

If the `permissions:` block on `release.yml` is ever loosened, double-check
that no job ends up with broader scopes than it needs.

## Versioning conventions

- **Stable**: `0.34.0`, `0.35.0`, `1.0.0`. Three numeric components, no suffix. These ship to wp.org and are tagged on `main`.
- **Patch**: `0.34.1`. Same shape as stable; cut from a `version-X.Y.1` branch off `main` per the patch flow.
- **Cycle marker**: `0.36.0-alpha.0`. Never tagged, never released. Set on `develop` immediately after a stable ships so the branch names the line being worked on instead of the one that just went out, and retired when `-alpha.1` supersedes it. The `.0` is what distinguishes it from a real build.
- **Alpha**: `0.34.0-alpha.1`, `0.34.0-alpha.2`. Use for early in-cycle builds; tagged on `develop`. Numbering starts at `.1` because `.0` is the cycle marker above.
- **Beta**: `0.34.0-beta.1`. Use for feature-complete in-cycle builds where the team is still smoke-testing; tagged on `develop`.

The pre-release suffix matches the SemVer spec. The workflow's classifier only recognizes `-alpha.N` and `-beta.N`, and fails on any other suffix rather than treating the tag as stable. Don't get creative with the suffix.
