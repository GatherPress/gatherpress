# AGENTS.md

This file is the canonical project guide for AI coding agents (Claude Code, Cursor, Codex, Aider, etc.). The legacy `CLAUDE.md` path is a symlink to this file so Claude Code's auto-load picks up the same content other agents read. Keep all guidance in `AGENTS.md`, never edit through the symlink.

## Language

Always use **US English** spelling in all code, comments, and documentation. When in doubt, use the spelling WordPress core uses.

### Terminology for People

When referring to people who interact with a GatherPress site, use these terms consistently:

- **`viewer`**: Anyone looking at a page, whether logged in or not. This is the general default term across the codebase, tests, and user-facing copy (`Event::is_viewable()`, event dates, maps, etc.) because it makes no assumptions about whether someone has an account.
- **`visitor`**: Reserved strictly for contexts where "without a site account" is the specific point (e.g., Open RSVP, anonymous fallbacks, or strings explaining features for people without an account). Not a general synonym for viewer. When it reads more clearly, say "people without an account" instead.
- **`attendee`**: Someone who has submitted an RSVP to an event (e.g., `%d attendees.`, the Attendee column in the RSVP list table). Never use it for someone merely looking at an event.
- **`guest`**: Additional people an attendee brings (e.g., `Maximum Number of Guests`, `+%d guest`). Never use it for viewers or attendees.
- **`member`**: A role, not an audience: the site role (`Settings\Roles`) and the RSVP roles list. Leave those uses as they are.
- **`reader`**: Reserved strictly for assistive technology ("screen reader"). Never use it for a human viewing or reading a page. In `Rsvp\Query` and `Rsvp\Storage`, "every reader of a comment" means a code path rather than a person, and can stay.

## Development Commands

### PHP Development

- `npm run lint:php` - Run PHP CodeSniffer linting
- `npm run lint:php:fix` - Auto-fix PHP coding standards issues
- `npm run lint:phpstan` - Run PHPStan static analysis

### JavaScript Development

- `npm run build` - Build production assets
- `npm run start` - Start development server with hot reload
- `npm run lint:js` - Lint JavaScript files
- `npm run lint:js:fix` - Fix JavaScript linting issues
- `npm run lint:css` - Lint CSS/SCSS files
- `npm run lint:css:fix` - Fix CSS linting issues
- `npm run test:unit:js` - Run JavaScript unit tests with coverage

### Testing

- `npm run test:e2e` - Run Playwright end-to-end tests
- `npm run test:unit:php` - Run PHP unit tests with coverage (requires wp-env)
- `npm run test:unit:js` - Run JavaScript unit tests with coverage

### WordPress Environment

- `npm run wp-env` - Manage local WordPress environment
- `npm run playground` - Start WordPress Playground server
- `npm run playground:mount` - Start WordPress Playground with plugin mounted
- `npm run plugin-zip` - Create distributable plugin zip

### Documentation & Linting

- `npm run lint:md:docs` - Lint markdown documentation files
- `npm run lint:md:js` - Lint markdown in JavaScript files
- `npm run lint:pkg-json` - Lint package.json format
- `npm run format` - Format code using wp-scripts formatter

### Utilities

- `npm run check-engines` - Check Node.js and npm version compatibility
- `npm run check-licenses` - Check package licenses
- `npm run packages-update` - Update WordPress packages

## Architecture Overview

GatherPress is a WordPress event management plugin with a block-based architecture:

### Core PHP Structure

- **Namespace**: `GatherPress\Core`
- **Main classes** in `includes/core/classes/`:
    - `Event` - Core event management and data handling
    - `Rsvp` - RSVP functionality and attendee management
    - `Venue` - Location and venue management
    - `Block` - Base class for Gutenberg blocks
    - `Assets` - Asset loading and management
    - `Settings` - Plugin configuration management

### Block Architecture

- **Block definitions** in `src/blocks/[block-name]/`:
    - `block.json` - Block registration and metadata
    - `edit.js` - Block editor interface
    - `render.php` - Server-side rendering (for dynamic blocks)
    - `style.scss` - Block styling
    - `view.js` - Frontend interactivity

### Key Blocks

- `rsvp` - Event RSVP management with templating system
- `event-date` - Date and time display
- `online-event` - Online event link management
- `venue` - Location and map integration
- `add-to-calendar` - Calendar integration

### Frontend Architecture

- Uses WordPress Block Editor (Gutenberg) patterns
- React components in `src/components/`
- Shared helpers in `src/helpers/`
- State management via WordPress data stores in `src/stores/`

### Template System

The RSVP block uses a sophisticated template system (`src/blocks/rsvp/templates/`) with different states:

- `attending.js`
- `not-attending.js` 
- `waiting-list.js`
- `past.js`
- `no-status.js`

### Post Type Supports (Extensibility)

GatherPress uses custom `post_type_supports` to decouple features from specific post types. This allows developers to enable GatherPress features on their own custom post types.

**Event post type supports** (declared on post types that act as events):

- `gatherpress-event-date`: **Core event identifier.** Datetime storage, the `gatherpress_events` DB table, date-based queries, timezone handling, related blocks (event-date, add-to-calendar), and the Topics taxonomy, which `Topic::register_taxonomy()` attaches to every post type declaring this support at `init` priority 11 (with a `registered_post_type` listener for anything registered later). Also repeating events, with no separate support: repeat rules, a page per occurrence, `gatherpress_override` posts, and per-occurrence RSVPs with `gatherpress-rsvp` (`docs/developer/recurring-events/README.md`)
- `gatherpress-rsvp`: Comment-based RSVP system, the RSVP settings meta (capacity, guest limit, anonymous and open RSVP, RSVP window), attendee management, waiting list, RSVP blocks (rsvp, rsvp-form, rsvp-response, rsvp-template)
- `gatherpress-venue`: Association with a venue post type via the `_gatherpress_venue` taxonomy, venue selector in the editor, and venue block rendering
- `gatherpress-online-event`: Online event link meta (stored on the event), online-event term in the taxonomy, and online-event block rendering. Attendees only get the link when the post type also declares `gatherpress-event-date` and `gatherpress-rsvp`

**Venue post type supports** (declared on post types that act as venues):

- `gatherpress-venue-information`: **Core venue identifier.** Registers five individual editor-writable post meta keys (`gatherpress_address`, `gatherpress_latitude`, `gatherpress_longitude`, `gatherpress_phone`, `gatherpress_website`), all `show_in_rest`, so venue fields can be bound to blocks via `core/post-meta` block bindings. Also registers eight server-populated structured-address meta keys (`gatherpress_house_number`, `gatherpress_street`, `gatherpress_city`, `gatherpress_county`, `gatherpress_state`, `gatherpress_postcode`, `gatherpress_country`, `gatherpress_country_code`) derived from `gatherpress_address` by an async geocode cron handler. These are `show_in_rest` for read access only; REST writes are silently stripped. The unprefixed field list is the `Venue\Meta::STRUCTURED_ADDRESS_FIELDS` constant, single source of truth for registration, REST stripping, the cron write loop, and `Venue::get_information()`. (The companion editor-writable list lives at `Venue\Meta::EDITOR_WRITABLE_FIELDS`.) Meta registration itself lives on `Venue\Meta::register()`, hooked on `registered_post_type` so it fires once per supported post type; `Event\Meta::register()` mirrors the shape for event-date, venue-geo, RSVP and online event meta. The cron is gated by `gatherpress_geocode_on_save_enabled` (opt-out) and `gatherpress_async_geocode_pre_enqueue_job` (Action Scheduler short-circuit). Wires up the venue detail blocks. Meta revisions (`revisions_enabled`) are opted-in per post type and only applied when the post type declares `revisions` in its `supports` array. Declaring this support is what makes a post type a venue source. Implicitly declares `gatherpress-shadow-source` via `Venue\Setup::maybe_link_shadow_source_support()` (priority 9 on `registered_post_type`), so the venue's `_gatherpress_venue` taxonomy and term lifecycle wire up automatically without companion plugins having to declare both.
- `gatherpress-venue-map`: Map display meta (show/zoom/height) and the venue map block

**Shared primitives** (not specific to events or venues):

- `gatherpress-shadow-source`: Owned by `GatherPress\Core\Shadow_Source` (singleton at `includes/core/classes/class-shadow-source.php`). Registers a hidden `_<post_type>` taxonomy for any post type that declares the support and keeps one term per published post in lockstep with the post slug and title. Three lifecycle hooks: `save_post_<post_type>` inserts the term on first publish, the global `post_updated` action renames it when post_name/post_title change, and `delete_post_<post_type>` removes it. Term slugs are derived from `post_name` prefixed with an underscore (e.g. `my-venue` → `_my-venue`). The leading underscore is the canonical signal that distinguishes real shadow terms from sentinel terms like the venue subsystem's `online-event`. Taxonomy labels are inherited from the source post type's labels (filterable via `gatherpress_shadow_taxonomy_args`). The shadow source primitive is what powers `gatherpress_venue` ⇄ event tagging; companion plugins can declare it directly on their own post types (productions, organizers, sponsors) to get the same behavior with no venue-specific baggage. Wiring the taxonomy onto consumer post types (events, sessions, etc.) is the developer's responsibility, pass it via `register_post_type`'s `taxonomies` arg or call `register_taxonomy_for_object_type()`. The venue subsystem performs that wiring for `gatherpress-venue` post types via `Venue\Setup::register_taxonomy()`.

**How it works:**

- `gatherpress_event` registers all event supports during `register_post_type()`
- `gatherpress_venue` registers all venue supports during `register_post_type()`
- PHP checks use `post_type_supports( $post_type, 'gatherpress-event-date' )` instead of `Event::POST_TYPE === $post_type`
- PHP checks use `post_type_supports( $post_type, 'gatherpress-venue-information' )` instead of `Venue::POST_TYPE === $post_type`
- Queries use `get_post_types_by_support( 'gatherpress-event-date' )` or `get_post_types_by_support( 'gatherpress-venue-information' )` instead of hardcoded post type slugs
- JS checks go through helpers in `src/helpers/event.js`: `isPostTypeSupporting( support, postType )` for imperative use, `usePostTypeSupports( support, postType )` (a `useSelect`-backed hook) when the result drives rendering. The non-reactive variant misses the post-type registry's first-render cache miss and leaves dim-gated blocks permanently dimmed in Query Loops, always reach for `usePostTypeSupports` inside React components. `usePostTypeSupports` is also `false` while the post type is still loading, so an effect that changes block attributes when a support is missing must first wait for `useIsPostTypeLoaded( postType )`, or it rewrites the block when the editor opens (#2495)
- JS venue post type resolution uses `select('core/editor').getEditorSettings()?.gatherpress?.config?.venuePostTypes` (exposed via `block_editor_settings_all` filter)
- Post-type-specific hooks are registered inside `register_post_meta()` or similar `init` callbacks that loop over supported post types at priority 11

**Developer usage:**

```php
// Enable event dates on a custom event post type.
add_post_type_support( 'my_custom_event', 'gatherpress-event-date' );

// Create a custom venue post type.
register_post_type( 'my_custom_venue', array(
    'supports' => array( 'title', 'editor', 'gatherpress-venue-information', 'gatherpress-venue-map' ),
) );

// Map a custom event post type to a custom venue post type.
add_filter( 'gatherpress_venue_post_type', function( $post_type, $event_post_type ) {
    if ( 'my_custom_event' === $event_post_type ) {
        return 'my_custom_venue';
    }
    return $post_type;
}, 10, 2 );
```

**When adding new post_type_supports:**

1. Use kebab-case with `gatherpress-` prefix (e.g., `gatherpress-venue-map`)
2. Add the support to the `supports` array in the relevant `register_post_type()` call
3. Replace `Event::POST_TYPE === get_post_type()` checks with `post_type_supports( ..., 'gatherpress-event-date' )`
4. Replace `Venue::POST_TYPE === get_post_type()` checks with `post_type_supports( ..., 'gatherpress-venue-information' )`
5. Replace `'post_type' => Event::POST_TYPE` in queries with `get_post_types_by_support( 'gatherpress-event-date' )`
6. Register post-type-specific hooks inside `register_post_meta()` or similar `init` callbacks at priority 11 that loop over supported post types
7. Update JS helpers to check supports via `isPostTypeSupporting` (imperative) or `usePostTypeSupports` (reactive, required when the check drives render output, including dim/opacity gates)
8. Update corresponding unit tests (PHP and JS mocks)

### Database Schema

- Custom post types: `gatherpress_event`, `gatherpress_venue`
- Custom taxonomies on RSVP comments:
    - `_gatherpress_rsvp_status`: the response status, one of the `Rsvp\Response\Status` enum cases
    - `_gatherpress_rsvp_provider`: the identity source, one per `Rsvp\Response\Provider\Base` subclass
    - `_gatherpress_rsvp_flag`: yes/no markers, one per `Rsvp\Flag\Base` subclass (see `docs/developer/rsvp/README.md`)
- Uses WordPress comments system for RSVP storage
- Venue data stored as post meta

### Testing Structure

- **PHP tests**: `test/unit/php/` using PHPUnit
- **JavaScript tests**: `test/unit/js/` using Jest
- **E2E tests**: `test/e2e/` using Playwright
- Test configuration: `phpunit.xml.dist`, `jest.config.js`, `playwright.config.js`

### Dependencies

- **PHP**: Requires WordPress core, uses PMC Unit Test framework
- **JavaScript**: WordPress block editor packages, React components
- **External**: Leaflet for maps, React-Modal (being phased out)

### Development Workflow

- Uses `wp-env` for local WordPress development
- Webpack build system via `@wordpress/scripts`
- PHP CodeSniffer with WordPress coding standards
- PHPStan for static analysis
- SonarCloud integration for code quality

## Coding Guidelines

When working with this codebase:

1. Always run linting before committing
2. Use existing WordPress hooks and filters patterns
3. Follow WordPress coding standards
4. Test both PHP and JavaScript components
5. Consider block editor compatibility when making changes

### Auto-generated developer hook docs

`docs/developer/hooks/` is regenerated automatically by CI. The `extract-wp-hooks-as-docs.yml` workflow runs on every push to `develop` that touches a `.php` file, runs `vendor/bin/extract-wp-hooks.php`, and opens a dedicated `fix/extract-wp-hooks-{sha}` PR titled "Hook docs updated!" with the regen.

- **Do not commit changes under `docs/developer/hooks/` in feature PRs.** Add the new filter/action with a correct `@since` / `@param` / description docblock, and let CI regenerate the markdown on merge. Committing regen in a feature PR just creates duplicate diffs and churn when the auto-PR lands.
- If you regenerated locally to sanity-check a docblock, revert before committing: `git checkout -- docs/developer/hooks/` and `rm` any newly-created hook markdown files.
- The exception is a `fix/extract-wp-hooks-{sha}` branch itself: regen is the point of that branch. Merge-conflict resolution there is also fair game (take develop's version for any conflict, then re-run `vendor/bin/extract-wp-hooks.php` against the merged state).
- This applies only to `docs/developer/hooks/`. `docs/user/` and the rest of `docs/developer/` are hand-maintained.

### Docblock conventions

Apply to PHP PHPDoc blocks and JS JSDoc blocks alike.

- **A new symbol gets `@since TBD`.** Which release it ships in is not knowable while the work is in flight: a fix written on `develop` may go out in the next minor, or be cherry-picked into a patch release first. `npm run version:bump` resolves every `TBD` to the version being released, on the branch that is releasing it, so the patch case is right without anyone editing docblocks by hand. Pre-release bumps leave `TBD` alone, because an alpha is not the version a symbol shipped in.
    - ✅ Good: `@since TBD` for anything new, on `develop` or on a patch branch. This covers every PHP and JS file the plugin owns, tests included, not just `includes/` and `src/`.
    - ✅ Good: `@since 0.33.0` on an existing symbol that shipped in 0.33.0 stable.
    - ❌ Bad: `@since 1.0.0`, `@since unreleased`, and any hand-written version on a symbol that has not shipped.
    - The `@since tags` workflow fails a pull request into `develop` that adds a literal version. Correcting an existing tag is fine when the old line goes in the same change; the `Skip Since Check` label is the way out when a literal version is genuinely right.
- **Every other `@since` must resolve to a tag that exists in `git tag`.** The tag floor is `0.27.0`.
- **Derive `@since` from git history, not memory.** When touching an existing symbol whose `@since` looks wrong, verify against history before fixing:
    - Find the introducing commit: `git log --all --reverse -G "['\"]hook_name['\"]" --format=%H | head -1` for hooks, `git log --all --reverse -G "function method_name" -- path/to/file.php --format=%H | head -1` for methods.
    - Resolve to the first containing tag: `git describe --contains <sha>`.
    - Strip pre-release suffixes: `0.33.0-alpha.1` → `@since 0.33.0`. The `@since` tag tracks the **stable base version**, not the alpha/beta/rc the symbol first landed on.
    - Floor anything older than `0.27.0` to `0.27.0`.
    - A commit not yet in any tag has no answer to give: that is what `TBD` is for.
- **Signature changes after introduction don't move `@since`.** If a filter shipped in 0.30.0 and grew a third `@param` in 0.31.0, the docblock stays `@since 0.30.0`. Document the parameter evolution in a separate sentence or `@since` note inside the param's description, matches WordPress core convention.
- **Hook-name search must require quotes.** A PHP variable named `$gatherpress_template_path` shares a token with the filter `'gatherpress_template_path'`. When dating a hook from history, the search pattern needs the quote chars: `-G "['\"]hook_name['\"]"`. Bare-word matching picks up unrelated commits and dates the hook too early.
- **Canonical docblock shape**: short description first, then `@since` separated by a blank `* ` line, then the `@param` group separated by another blank `* ` line, then `@return` separated by another blank `* ` line:

    ```php
    /**
     * Method description.
     *
     * @since 0.30.0
     *
     * @param int[] $param_1 Param description.
     * @param int[] $param_2 Param description.
     *
     * @return int[] Description.
     */
    ```

    Rules:
    - Blank `* ` line between the short description and `@since`.
    - Blank `* ` line between `@since` and the `@param` group.
    - Blank `* ` line between the `@param` group and `@return`.
    - **No blank lines inside the `@param` group**: `@param` lines run consecutively.
    - Same shape for JS JSDoc (`@since`, `@param`, `@return`).
- **`@since` lives below the short description, not next to it.** ❌ Bad: `* Method description. @since 0.33.0` on one line. ✅ Good: description on its own line(s), blank `* ` separator, then `@since` on its own line.

### JavaScript/TypeScript Guidelines

- **No console.log statements**: JavaScript linting will fail if `console.log()` statements are present in the code. For debugging purposes, use proper debugging tools or remove all console statements before committing.
- **E2E Tests**: See [End-to-End Tests](#end-to-end-tests) for when a pull request needs one and what it should test.

### PHP Coding Standards

- **Use statements**: Always use `use` statements at the top of files for classes and functions instead of fully qualified namespace calls
    - ✅ Good: `use GatherPress\Core\Event;` then `new Event( $post_id )`
    - ❌ Bad: `new \GatherPress\Core\Event( $post_id )`
    - For functions: `use function GatherPress\Core\filter_input;` then `filter_input( $value )`
- **Namespace resolution**: When moving code between namespaces, ensure proper imports are updated
- **Cross-subsystem use aliases**: When importing a class from another subsystem that shares a name with a local one (every subsystem has its own `Setup`, for example), alias it. Keeps the bare token unambiguously referring to the local same-namespace class and makes the cross-subsystem import announce itself at every call site.
    - ✅ Good (in `GatherPress\Core\Event\Admin_List`): `use GatherPress\Core\Venue\Setup as Venue_Setup;` → `Venue_Setup::get_instance()`
    - ❌ Bad (silently shadows the local `Event\Setup`): `use GatherPress\Core\Venue\Setup;` → `Setup::get_instance()`
    - Within one subsystem (e.g. `Event\Admin_List` referencing `Event\Query`), no alias needed.
- **Class body opens with a blank line**: Every `class|trait|interface Foo {` declaration is followed by an empty line before the first member, matching WordPress core's house style. Don't let the first docblock or `use` statement sit flush against the opening brace. This applies to test classes under `test/` too. PHPCS does not flag a missing blank line, so check new classes by eye.
    - ✅ Good:

        ```php
        class Setup {

            /**
             * Enforces a single instance of this class.
             */
            use Singleton;
        ```

    - ❌ Bad: `class Setup {` immediately followed by `\t/**` on the next line.
- **Prefer `str_contains` / `str_starts_with` / `str_ends_with` over `strpos`**: native in PHP 8 (the plugin's floor is 8.1). They read better than the `false ===` / `0 ===` dance and SonarCloud flags the legacy form.
    - ✅ Good: `if ( str_contains( $haystack, $needle ) )` / `if ( str_starts_with( $key, 'gatherpress_' ) )` / `if ( ! str_contains( $content, $token ) )`
    - ❌ Bad: `if ( false !== strpos( $haystack, $needle ) )` / `if ( 0 === strpos( $key, 'gatherpress_' ) )` / `if ( false === strpos( $content, $token ) )`
- **Prefer `match` when a `switch` exists only to produce one value.** `match` is an expression, so the assignment appears once instead of in every arm, and it is exhaustive, which retires the `default:`-arm boilerplate `php:S131` otherwise demands. Two things to check before converting, because they are behavior changes rather than style:
    1. **`match` compares with `===`, `switch` with `==`.** Equivalent when dispatching on strings or enum cases (what we do everywhere today); not equivalent if the subject can be an int compared against string cases.
    2. **`match` throws `UnhandledMatchError` when nothing matches**, where `switch` silently falls through. Keep a `default =>` arm unless an unmatched value genuinely is a bug worth surfacing.
    - ✅ Good: `$multiplier = match ( $frequency ) { 'daily' => DAY_IN_SECONDS, ..., default => HOUR_IN_SECONDS };`
    - ❌ Not a candidate: arms with side effects (`add_filter`), arms assigning *different* targets, arms with intermediate variables, or a `default` that deliberately does nothing. Leave those as `switch`. Most of ours are this shape.
- **Every remaining `switch` needs a `default` case**: SonarCloud (`php:S131`) flags any switch missing a `default` branch, even when the listed cases cover the expected values. Add `default: break;` with a one-line comment explaining what falls through (e.g. "Field types without extra params render with the base $params."). That way the reader sees the intent rather than wondering whether a case was forgotten.
    - ✅ Good:

        ```php
        switch ( $type ) {
            case 'text':
                // ...
                break;
            default:
                // Other field types use the base $params unchanged.
                break;
        }
        ```

    - ❌ Bad: closing the switch with the last `break;` and no `default:` arm.
- **Merge nested `if` statements when the outer body has nothing else** (`php:S1066`, "Mergeable 'if' statements should be combined"). If the inner `if` is the *only* statement in the outer block, hoist its condition with `&&`. Short-circuit semantics are identical, the indentation flattens, and SonarCloud stops nagging.
    - ✅ Good: `if ( 'on' === $switch && ! wp_next_scheduled( 'gatherpress_rsvp_cleanup' ) ) { ... }`
    - ❌ Bad: `if ( 'on' === $switch ) { if ( ! wp_next_scheduled( 'gatherpress_rsvp_cleanup' ) ) { ... } }`
    - Doesn't apply when the outer block has additional statements: keep them separate then.
- **Collapse duplicate `if`/`elseif` bodies into one conditional with `||`** (`php:S1871`, "Two branches in a conditional structure should not have exactly the same implementation"). When two arms run the same body, fold the conditions and add a comment if the original was preserving a non-obvious fallback.
    - ✅ Good (preserves the `Validate::datetime` fallback for the `timezone` key that the original `elseif` arm gave it):

        ```php
        // Timezone field validates as a tz string; datetime fields validate as a datetime.
        // The trailing datetime check still runs for the timezone key so a mistyped value
        // can fall back to datetime parsing, matching the prior elseif behavior.
        if (
            ( 'timezone' === $key && Validate::timezone( $result ) )
            || Validate::datetime( $result )
        ) {
            $data[ $key ] = $result;
        }
        ```

    - ❌ Bad: `if ( ... ) { $data[ $key ] = $result; } elseif ( ... ) { $data[ $key ] = $result; }`, same body twice.
    - Build a truth table before the merge: short-circuit-with-`||` doesn't always preserve the `if/elseif` chain's fallback semantics, especially when the second condition can re-evaluate after the first fails.
- **Drop dead `@SuppressWarnings(PHPMD.UnusedFormalParameter)` and inline `phpcs:ignore` comments when the parameter becomes used.** Suppressions are commitments to a known-bad state; once the underlying issue is fixed (e.g. the unused param is removed or starts being read), the suppression must go too. Leaving stale suppressions around hides future regressions of the same rule.
    - ✅ Good: `public function aql_query_vars( array $query_args, array $block_query ): array { ... }`: both params used, no annotation needed.
    - ❌ Bad: keeping `@SuppressWarnings(PHPMD.UnusedFormalParameter)` and `// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed` after the unused parameter has been removed.
- **Methods should have ≤3 `return` statements** (`php:S1142`, "This method has N returns, which is more than the 3 allowed"). Two patterns work depending on the shape of the function:
    - **Switch dispatches**: assign to a `$result` variable and return once at the end. Each `case` body sets `$result` and `break;` instead of returning.
    - **Guard chains**: combine multiple early bails into one `if (... || ... || ...)` with a single `return`. The `Why:` for each guard moves into a single explanatory comment above the merged condition rather than one comment per arm.
    - ✅ Good (switch dispatch with one trailing return):

        ```php
        $result = false;
        switch ( $config['type'] ) {
            case 'email':
                $sanitized = sanitize_email( $value );
                $result    = is_email( $sanitized ) ? $sanitized : false;
                break;
            // ... other cases
            default:
                $result = sanitize_text_field( $value );
                break;
        }
        return $result;
        ```

    - ✅ Good (combined guard):

        ```php
        // Skip non-shadow-source post types, updates, un-named or non-published
        // posts in one guard so the function reads top-down rather than as a
        // return chain.
        if ( ! post_type_supports( $post->post_type, 'gatherpress-shadow-source' )
            || $update
            || empty( $post->post_name )
            || 'publish' !== $post->post_status
        ) {
            return;
        }
        ```

    - ❌ Bad: a four-arm `if (X) return; if (Y) return; if (Z) return; if (W) return;` chain when nothing else lives between them, that's the shape S1142 flags.
    - **When NOT to merge:** if the bails surround `apply_filters` calls whose docblocks document the shape of each filter and matter to extension authors (e.g. `Geocoding::maybe_schedule_geocode`), keeping per-guard structure preserves the docs. Mark those instances won't-fix in SonarCloud rather than collapsing.
- **Reduce function cognitive complexity by extracting helpers from tight loops or repeated branches** (`php:S3776`, "Refactor this function to reduce its Cognitive Complexity from N to the 15 allowed"). Each `if`, `for`, `while`, or logical operator inside a loop costs more cognitive points the deeper it nests, so the cheapest reductions are the ones that pull a nested-2-deep block up to a helper called once.
    - ✅ Good (loop body extracted): the inner per-tile `fetch → decode → imagecopy` block in `Osm::render` moved into `paint_tile()`, dropping `render`'s complexity from 16 → ~10.
    - **Critical follow-up:** extracting a helper from a tight loop in the same class hits a known xdebug coverage gap. See the "Extracted same-class helpers and xdebug coverage tracing" rule in **Test Coverage** below. You must add a direct reflection-invoke test for every helper you extract.
- **WP callback signatures with required-but-unused params: mark won't-fix in SonarCloud, don't paper over with `unset()`** (`php:S1172`). When a parameter exists only to satisfy a WordPress hook signature (`auth_callback`, `added_post_meta` action, `register_meta` callbacks), the right answer is to mark the Sonar finding as a false positive in the Sonar UI. Do *not* add `unset( $allowed, $meta_key );` lines or rename to `$_allowed` to silence. Those add noise without communicating the constraint, and reviewers don't know whether the workaround can be removed later. The existing `@SuppressWarnings(PHPMD.UnusedFormalParameter)` docblock plus a one-line "required by WP's X signature" comment is enough; the won't-fix in Sonar carries the rest.
    - ✅ Good: `public static function can_edit_post_meta( bool $allowed, string $meta_key, int $object_id, int $user_id ): bool { return user_can( $user_id, 'edit_post', $object_id ); }` plus a `@SuppressWarnings` docblock noting WP's contract, Sonar finding marked won't-fix.
    - ❌ Bad: `unset( $allowed, $meta_key );` as the first line of the function body.
- **Read request input through `Utility::get_http_input()`**, not `$_GET`, `$_POST` or `$_COOKIE`. It wraps `filter_input()`, sanitizes the value (`sanitize_text_field()` unless you pass a sanitizer), and returns `''` for a missing or non-string value. Tests fake input through the `gatherpress_pre_get_http_input` filter, using `set_url_params()` / `set_post_params()` in the test `Base`, rather than writing to superglobals. For a value that can arrive by GET or POST, which is what `$_REQUEST` covered, use `Utility::get_request_input()`: it reads POST first, then GET.
    - ✅ Good: `$tab = Utility::get_http_input( INPUT_GET, 'tab', 'sanitize_key' );`
    - ❌ Bad: `$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';`
    - For `$_SERVER`, use `Utility::get_server_input()`, such as `Utility::get_server_input( 'REQUEST_METHOD' )`. It reads the superglobal, because `INPUT_SERVER` is unreliable under FastCGI and `filter_input()` misses runtime changes, so tests can set `$_SERVER` directly.
    - Read the superglobal directly only where neither helper can work, and say why in a short comment: array values such as bulk-action IDs, and loops over every key.
- **Check `Core\Utility` before writing a check or helper.** It already covers many request and data checks. For example, `Utility::is_page_request()` is false for admin, REST, AJAX and feed requests.
    - ✅ Good: `return Utility::is_page_request() && ! $query->is_singular();`
    - ❌ Bad: `return ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! $query->is_feed();`. Besides repeating the helper, `$query->is_feed()` is true only for the main query, so a secondary query run while a feed is served slips through.
- **Hook priorities stay as close to the default as the ordering needs.** Leave a callback at 10 unless its order matters. Then move only as far as needed: 9 or 11 to run just before or after the default, 12 to run after something hooked at 11, and `PHP_INT_MIN` or `PHP_INT_MAX` only for truly first or last. Every non-default priority gets a one-line comment naming what it runs before or after.
    - ✅ Good: `// After the date index is joined at 11, so its columns are there to order by.` above `add_filter( 'posts_clauses', array( $this, 'select_entries' ), 12, 2 );`
    - ❌ Bad: an unexplained `5` or `20`.
- **Refactor rather than add a suppression a refactor avoids.** For example, `WordPress.DB.PreparedSQL.NotPrepared` fires on a format string built by concatenation. Pass a literal to each `$wpdb->prepare()` and concatenate the prepared pieces instead of adding a `phpcs:ignore`. The same goes for PHPMD and SonarCloud limits: never raise or suppress one, refactor the code. The number of methods on a class is not limited: PHPMD's `TooManyMethods` and `TooManyPublicMethods` are off, since a count says little about how well a class is organized.
- **The global post and nested loops in blocks**: `WP_Block::render()` saves the global `$post` before each dynamic block's render callback and restores it afterward. So a nested Query Loop's `wp_reset_postdata()` does not leak past its block, and the blocks after it see the outer loop's post. A nested loop run outside a block callback, such as in a classic PHP template, or a block that runs its own loop and renders inner blocks within one callback, does leave the post changed.
- **Method organization**: Place related methods in logically grouped classes (e.g., form-related methods in `Rsvp_Form`)
- **Singleton pattern**: Many GatherPress classes use the Singleton trait - check if a class has `use Singleton;`
    - **Singleton classes** (Blocks, Settings, Setup classes): Use `ClassName::get_instance()`
        - ✅ Good: `$instance = Blocks\Rsvp::get_instance(); $instance->method();`
        - ❌ Bad: `new Blocks\Rsvp()` (will fail - constructor is protected)
    - **Regular classes** (Event, Rsvp, Venue): Use normal instantiation with parameters
        - ✅ Good: `$event = new Event( $post_id ); $event->method();`
        - ❌ Bad: `Event::get_instance()` (doesn't exist for these classes)
    - In tests, always check the class structure before deciding instantiation method
    - Look for `use Singleton;` trait to determine if `::get_instance()` should be used
- **`readonly` where a property is genuinely write-once** (#1961), which lets the type system enforce immutability instead of convention. The surface is far smaller than it looks, four conditions each disqualify a property, and three of them are invisible in the class itself:
    1. **It cannot have a default value.** `protected ?WP_Post $event = null;` is out; `readonly` forbids defaults, and dropping the default only works if the constructor always assigns.
    2. **It must be assigned unconditionally.** `Calendar\External\Endpoint` assigns inside `if ( $this->is_valid_registration() )`, so on the failing branch the property stays uninitialized forever, PHPStan flags this as `property.uninitializedReadonly`.
    3. **Nothing may write it from outside the declaring class**: including tests writing to a mock, e.g. `$template->slug = '…';`. That is a fatal `Cannot initialize readonly property … from scope`.
    4. **The PMC test helpers must not touch it.** `Utility::set_and_get_hidden_property()` writes through reflection, which PHP 8.1 forbids on an initialized readonly property, and `assert_hooks()` re-invokes the constructor on an existing instance, which throws on the *second* assignment. This is what keeps `Settings\Base::$priority` and `Rsvp::$capacity` mutable.
    - Before adding the keyword, grep for external writes with POSIX classes, not `\s`: **BSD grep on macOS silently matches nothing for `\s`**, which will tell you a property is safe when it is not: `grep -rnE -- "->[[:space:]]*prop[[:space:]]*=[^=>]" includes test`.
- **Classes are `final` by default** (#1961). Extensibility flows through hooks, `post_type_supports`, and the abstract provider bases, not through subclassing concrete classes. A new class gets `final` unless it is deliberately an extension point.
    - ✅ Good: `final class Token {`: a leaf class nothing extends.
    - ✅ Good: `abstract class Base {`: the documented extension point for settings pages / RSVP response providers / venue map providers.
    - ❌ Bad: a plain `class Foo {` that nothing extends and that isn't meant to be extended.
    - **Four things must stay non-final**, and the reasons are worth knowing before you add the keyword:
        1. Abstract bases (`Settings\Base`, `Calendar\External\Endpoint_Type`, `Rsvp\Response\Provider\Base`, `Venue\Map\Provider\Base`).
        2. Anything actually extended in `includes/`: currently `Calendar\External\Endpoint` and `Migrate`.
        3. **Anything mocked in tests.** PHPUnit cannot mock a `final` class, so `createMock( Foo::class )` / `getMockBuilder( Foo::class )` and `final` are mutually exclusive. This is what keeps `Event`, `Settings`, `Template`, and `Endpoint` non-final. Check `grep -rn "createMock\|getMockBuilder" test/unit/php` before finalizing.
        4. Anything a test subclasses, including anonymous `new class() extends Foo` doubles.
    - `final` makes PHPStan's inference precise: it can prove a return type is never returned, where before a hypothetical subclass kept the union alive. Expect the analyzer to surface dead types when you add the keyword, fix them rather than widening the signature back.
    - In a `final` class, use `self::` rather than `static::`: late static binding has no meaning once nothing can subclass, and PHPCS enforces it (`Universal.CodeAnalysis.StaticInFinalClass`).

### PHP Linting Requirements

Based on WordPress Coding Standards (WPCS), always ensure:

- **Inline comments**: All inline comments must end with proper punctuation (periods)
    - ✅ Good: `// Process the data and return results.`
    - ❌ Bad: `// Process the data and return results`
- **PHPDoc blocks**: Multi-line variable declarations require proper PHPDoc format with short descriptions
    - ✅ Good:

        ```php
        /**
         * WordPress comment insertion result.
         *
         * @var int|false|\WP_Error $result WordPress may return WP_Error via filters.
         */
        ```

    - ❌ Bad: `/** @var int|false|\WP_Error $result - WordPress may return WP_Error via filters. */`
- **PHPDoc short description must start with a capital letter** (`Generic.Commenting.DocComment.ShortNotCapital`). This trips most often when a test/method docblock starts with the bare method name being described, since method names are lowercase, the line starts lowercase and lint fails. Reword as a proper sentence.
    - ✅ Good: `Returns '' from get_taxonomy when wrapping a non-venue post.`
    - ❌ Bad: `get_taxonomy returns '' when wrapping a non-venue post.`
- **Type handling**: WordPress functions may return multiple types; handle all cases with proper type checking
    - Use `is_wp_error()`, `is_numeric()`, and similar WordPress/PHP functions
    - Cast types explicitly when needed: `(int) $comment->comment_post_ID`
- **PHPCS warnings count as failures**: `npm run lint:php` exits non-zero on warnings, not just errors. The most common one is `Generic.Files.LineLength.TooLong` (120-char limit). Don't dismiss warnings as cosmetic, fix them before declaring lint passes.
    - Long `@return array<string, array<...>>` PHPDoc types: extract the array shape into a `@phpstan-type` alias at the top of the class, then reference the alias.
    - Long expression lines: break at logical points (after `return`, after `=`, around operators) and indent the continuation with one tab beyond the statement start.
    - Long `sprintf()` / translator string args: split the format string across `__()` calls with concatenation, or store the format in a variable on its own line.

### Test Coverage

**Full coverage is the bar. Partial branch coverage does not count.** When you add or touch code, cover every branch: each side of a ternary, each arm of `||` / `??` fallbacks, each `if` / `else`, each optional-chain short-circuit, each falsy-default spread. If a line like `error?.message || __( 'fallback' )` has a test for the truthy side but not the falsy side, the PR is incomplete. Add the missing case.

- ✅ Good: a test for `error?.message` present *and* a test where `.message` is absent so the `__( 'fallback' )` branch executes.
- ✅ Good: a test for `current.meta` being populated *and* a test where it's undefined so `( current.meta || {} )` spreads the empty default.
- ✅ Good: a test where `response.descriptors` arrives *and* a test where it's missing so `response?.descriptors || {}` falls through.
- ❌ Bad: shipping with the coverage tool reporting "1/2" on a branch and calling it done.

Coverage gaps flagged by SonarCloud or the `test:unit:js` / `test:unit:php` coverage reports must be closed before merging. Add the tests, don't suppress. `@codeCoverageIgnore` is reserved for genuinely unreachable/untestable code (the existing uses on missing-GD branches, unwritable filesystem branches) and is not a shortcut for "I didn't write the test yet."

**Every file in `src/` counts, including `edit.js`, `view.js` and components.** The pull request check asks for 100% of the lines and branches in all of our JavaScript, not only the files you change, and SonarCloud counts the same files on `develop`. To get a pull request through, write the test. Don't add the file to `excludePatterns` in `.github/coverage-config.json`, and don't add an `istanbul ignore` comment, which has the same rule as `@codeCoverageIgnore` above.

**Every bug fix comes with a test that fails without the fix.** Coverage shows that a line ran, not that it did the right thing, so a bug can sit in a fully covered file. Write the test from what was reported, take the fix out to see it fail, then put the fix back. That keeps the bug from coming back unnoticed.

- ✅ Good: a test named for what went wrong, such as an anonymous attendee's name showing in the list, that fails on `develop` and passes on the branch.
- ❌ Bad: a test that only calls the changed function and passes with or without the fix.

**Multisite test group**: GatherPress runs two separate PHPUnit test suites in CI. A standard single-site run and a multisite run. Tests that require a multisite WordPress environment are annotated with `@group multisite`. The standard `phpunit.xml.dist` excludes this group so it does not run locally via `npm run test:unit:php`, but CI runs it separately and merges the coverage data before the PR coverage check.

- **Never remove `@group multisite`** from test classes that carry it: those tests exist and run in CI.
- **Never add `@codeCoverageIgnore`** to multisite-only code paths (e.g., `switch_to_blog`, `get_sites`, `is_plugin_active_for_network` branches). Those lines are covered by the multisite test run.
- If the PR coverage check shows 0% for a class whose tests are in `@group multisite`, the most likely cause is that the multisite test suite is **failing** (e.g., a `test_setup_hooks` assertion no longer matches after a hook was changed). Fix the failing test rather than suppressing coverage.

**Extracted same-class helpers and xdebug coverage tracing:** xdebug doesn't reliably trace lines inside `private` / `protected` methods that are called from a tight loop or short delegation in the same class. The method body executes (you can confirm with a `file_put_contents( '/tmp/probe.log', ... )` inside it) but `coverage.xml` reports the body as `count=0`. This bites every time you extract a helper for `php:S3776` cognitive-complexity reduction, and once for the inlined `current_screen_post_type()` helper in `Admin_List` before that: same shape, same gap.

- **The fix:** add a direct test that invokes the helper via `Utility::invoke_hidden_method( $instance, 'helper_name', array( ... ) )`. xdebug traces through that call cleanly even when it doesn't trace the same call from inside the parent function. Cover each branch of the helper this way (one test per `return` path).
- ✅ Good (after extracting `Osm::paint_tile` from `Osm::render`'s loop):

    ```php
    public function test_paint_tile_skips_when_fetch_returns_null(): void {
        // ... install pre_http_request filter that returns WP_Error
        $canvas = imagecreatetruecolor( 256, 256 );
        Utility::invoke_hidden_method(
            new OSM(),
            'paint_tile',
            array( $canvas, 0, 0, 1, 0, 0, 'https://example.test/{z}/{x}/{y}.png' )
        );
        $this->assertInstanceOf( GdImage::class, $canvas );
    }
    ```

- ❌ Bad: relying on the existing `test_render_*` tests to cover `paint_tile` transitively. They exercise the code path (the helper IS called) but xdebug records the helper body as uncovered, and the PR coverage gate fails.
- **Apply this proactively**, not just when the gate fails: any time you extract a helper for cognitive-complexity reduction, add the direct invokes in the same PR.
- **Two cases that genuinely need `@codeCoverageIgnore`** even after adding direct invokes: (1) WP-locale-switcher cleanup branches like `if ( $switched_locale ) { restore_previous_locale(); }`. `Switch_to_user_locale()` returns false in the test runner regardless of `get_user_locale` filters because the test env's `WP_Locale_Switcher` is stubbed; (2) classic-theme guards like `if ( ! function_exists( 'get_block_templates' ) ) { return; }`. The function always exists in the WP test bootstrap. Mark these with a short comment explaining what's untestable.

**Put back any global state a test changes that WordPress doesn't reset.** Between tests, WordPress rolls back the database and restores hooks, `$wp_query` and the post globals, but not singletons or static properties, such as the block type registry or a GatherPress class's instance. A test that, for example, empties `WP_Block_Type_Registry` to check which blocks GatherPress registers must restore it, or every later test renders core blocks such as `core/query` as their raw saved HTML. The failure shows up only in the full suite, far from its cause. Restore in `tear_down()` when an assertion failure could skip the cleanup.

When writing PHPUnit tests that need WordPress post context:

- **Global variable override**: Never directly assign to `$GLOBALS['post']` - WordPress Coding Standards prohibit this
    - ❌ Bad: `$GLOBALS['post'] = get_post( $post_id );`
    - ✅ Good: `$this->go_to( get_permalink( $post_id ) );` (sets up proper WordPress query context)
- **Post context setup**: Use `$this->go_to()` method to set up WordPress global query and post context
    - This properly initializes `get_the_ID()`, `get_queried_object()`, and other WordPress globals
    - Example: `$this->go_to( get_permalink( $post_id ) );` before calling methods that use `get_the_ID()`
- **Meta data setup**: Use `add_post_meta()` instead of factory meta parameter for better test clarity
    - ✅ Good: `add_post_meta( $post_id, 'meta_key', 'value' );`
    - Works better with WordPress testing framework than factory meta arrays

#### End-to-End Tests

Unit tests can all pass while the feature is broken for the person using it. **Add or extend an E2E test in `test/e2e/` when a pull request:**

- changes what an attendee, a visitor or an organizer can do or see,
- fixes a bug that only shows when the editor, the saved data and the public page work together, or
- changes who gets an email, or when.

It isn't needed for a refactor, styling, docs, tooling, or logic that unit tests cover fully.

**The `E2E test` workflow checks this.** It fails a pull request into `develop` that changes code in `src/`, `includes/` or `uninstall.php` without adding to a spec in `test/e2e/`. Changes to only styles or comments pass. When a change doesn't need a test, say why in the pull request and add the `Skip E2E` label. Don't add the label because a test is hard to write, and don't make an empty edit to a spec to get through.

- **Test what GatherPress does, never WordPress core or the browser.** If the test would still pass with GatherPress's code broken, it doesn't belong.
- **Extend the spec that covers the area** before adding a file. `test/e2e/README.md` says what each one covers.
- **Use the helpers in `test/e2e/helpers/`** to seed events and members, RSVP, edit a schedule and read emails.
- **Check that the test can fail.** Take the fix out, or break the code on purpose, and see it fail. Rebuild first if the change is in `src/`, and wait a few seconds after changing PHP, because the test site caches it.
- Run only the specs your change affects: `npm run test:e2e -- rsvp-flows`. CI runs them all.
- ✅ Good: a member RSVPs to a full event, and sees that they are on the waiting list.
- ❌ Bad: the login form works, or the event editor loads.

### JavaScript Coding Standards

When working with JavaScript code:

- **Inline comments**: All inline comments must end with proper punctuation (periods)
    - ✅ Good: `// Check if this is a form-field block with guest count field name.`
    - ❌ Bad: `// Check if this is a form-field block with guest count field name`
- **Comment consistency**: Apply the same punctuation standards across PHP and JavaScript for consistency
- **Block comments**: Multi-line JSDoc comments should follow proper formatting with periods in descriptions
- **Dependency-section docblocks have no trailing period**: The `WordPress dependencies` / `Internal dependencies` / `External dependencies` (and `Mock …` test variants) section headers above import groups are labels, not sentences, leave the period off.
    - ✅ Good:

        ```js
        /**
         * WordPress dependencies
         */
        import { __ } from '@wordpress/i18n';
        ```

    - ❌ Bad: `* WordPress dependencies.` (with the period)
- **Optional chaining over `&&` / `||` guard chains**: SonarCloud (`javascript:S6582`) flags multi-step nullable property access dressed up as `a && a.b && a.b.c` (positive guard) or `! a || ! a.b` (negated guard). Use `?.` instead.
    - ✅ Good: `if ( ! window.wp?.date ) { return; }` / `if ( ! settings?.timezone?.string ) { return; }` / `if ( 'TEXTAREA' !== el?.nodeName ) { return; }` / `if ( 'publish' === post?.status ) { ... }` / `if ( ! terms?.length ) { return 'in-person'; }`
    - ❌ Bad: `if ( ! window.wp || ! window.wp.date )` / `if ( ! settings || ! settings.timezone || ! settings.timezone.string )` / `if ( ! el || 'TEXTAREA' !== el.nodeName )` / `if ( post && 'publish' === post.status )` / `if ( ! terms || ! terms.length )`
- **No empty-object-spread fallback** (`javascript:S6661`, "The empty object is useless"). Spreading `null` or `undefined` is already a no-op in modern JS, `{ ...maybeObj }` works whether `maybeObj` is `undefined`, `null`, or an object. Drop the `|| {}`.
    - ✅ Good: `const next = { ...attributes.metadata }` / `meta: { ...current.meta, gatherpress_static_map: response?.descriptors || {} }`
    - ❌ Bad: `const next = { ...( attributes.metadata || {} ) }` / `meta: { ...( current.meta || {} ), ... }`
    - The `|| {}` / `|| []` is still load-bearing for *array spreads* into a non-spread context (`Array.from(maybeArr || [])`), or when you actually need the empty object as a return value, only the spread-followed-by-`|| {}` form is dead.
- **Prefer `Array.prototype.at(-1)` over `arr[ arr.length - 1 ]`** (`javascript:S6582`). Cleaner and avoids the manual length math. Same for `at( -2 )`, etc.
    - ✅ Good: `return parents.at( -1 );`
    - ❌ Bad: `return parents[ parents.length - 1 ];`
- **Use `RegExp.exec()` over `String.match()` when capturing groups from a non-global pattern** (`javascript:S6594`). Same return shape (match array or `null`), but the static-analyzer reads the intent better and SonarCloud stops flagging.
    - ✅ Good: `const match = /^(\d+)\s*[/:]\s*(\d+)$/.exec( ratio.trim() );`
    - ❌ Bad: `const match = ratio.trim().match( /^(\d+)\s*[/:]\s*(\d+)$/ );`
- **Optional catch binding for intentionally swallowed exceptions** (`javascript:S2486`, "Either log this exception or rethrow it"). Drop the unused `( e )` and use the bare `catch { ... }` form (ES2019). The no-binding form is the canonical "this is intentional" signal. ESLint won't complain and SonarCloud accepts it because there's no captured exception that gets ignored. The project's no-console policy means logging from inside the catch is usually off the table, so this is the standard fix.
    - ✅ Good:

        ```js
        try {
            attrs = JSON.parse( container.dataset.gatherpress_block_attrs );
        } catch {
            // Malformed JSON, leave the static baseline in place.
            continue;
        }
        ```

    - ❌ Bad: `} catch ( e ) { /* swallow */ continue; }`: captured exception that's then ignored.
- **`element.dataset.foo` over `element.setAttribute( 'data-foo', ... )`** (`javascript:S6747`, "Prefer `.dataset` over `setAttribute`"). The `dataset` accessor is faster, type-coerces consistently, and reads better. Only use `setAttribute` for non-`data-*` attributes (`autocomplete`, ARIA attrs, `role`, etc.).
    - ✅ Good: `el.dataset.lpignore = 'true';` / `el.dataset.formType = 'other';` / `el.dataset[ '1pIgnore' ] = 'true';`
    - ❌ Bad: `el.setAttribute( 'data-lpignore', 'true' );` / `el.setAttribute( 'data-form-type', 'other' );`
    - Bracket notation is required when the dataset key starts with a digit (e.g. `data-1p-ignore` exposes as `1pIgnore`, which isn't a valid identifier for dot access).
- **No useless `try { ... } catch ( e ) { throw e; }` wrappers** (`javascript:S2737`, "Catch clauses should do more than rethrow"). If the catch only re-throws the same error with no logging, transformation, or cleanup, delete the entire `try`/`catch` and let the exception propagate naturally. Same control flow, less code.
    - ✅ Good: `return apiFetch( { path: ..., method: 'POST', data: ... } );`
    - ❌ Bad: `try { return await apiFetch( ... ); } catch ( error ) { throw error; }`
    - If you remove a try/catch wrapper that only existed for a now-deleted log statement, also drop the `async` keyword if the function no longer has an internal `await`. See the "no redundant `async`" rule below.
- **`javascript:S4123` ("`await` of a non-Thenable") needs a per-case decision**: Sonar's flow analysis is finicky about whether it can prove a function returns a Promise. Two sub-cases, and the right fix is different for each:
    - **(a) Function is `async` with no internal `await`** (e.g. `async (a, b) => { return apiFetch({...}); }`): drop the `async`. The function still returns a Promise (via `apiFetch`) so callers' `await fn()` keeps working, and Sonar accepts the await on the Promise return type.
        - ✅ Good: `const createNewVenuePost = ( a, b ) => apiFetch( { ... } );`
        - ❌ Bad: `const createNewVenuePost = async ( a, b ) => { return apiFetch( { ... } ); }`
    - **(b) Function is non-`async` and explicitly returns a Promise-returning call** (e.g. `(a, b) => apiFetch({...})`) **and Sonar still flags the await at the call site**: the JSDoc `@return {Object}` (or no `@return` at all) isn't enough for Sonar to infer Promise. Add the `async` keyword back. The "no redundant async" intuition fails here because Sonar is reading the type from the function signature, not the body. Update `@return` to `{Promise<Object>}` while you're there.
        - ✅ Good: `const createNewVenuePost = async ( a, b ) => apiFetch( { ... } );` with `@return {Promise<Object>}`
        - ❌ Bad: leaving the function non-`async` with `@return {Object}` while Sonar still flags two `await createNewVenuePost(...)` call sites.
    - **Compare against a peer** before deciding which sub-case applies: if `geocodeAddress` (declared `async function`) is awaited next to `createNewVenuePost` and only the latter trips S4123, you're in case (b).
- **No fragments with a single child** (`javascript:S6749`). Just return the child directly.
    - ✅ Good: `return ( <ComboboxControl ... /> );`
    - ❌ Bad: `return ( <><ComboboxControl ... /></> );`
- **Flip negated `if`/`else` conditions so the positive arm comes first** (`javascript:S2310`, "Unexpected negated condition"). Easier to read and SonarCloud stops flagging. For two-branch ternaries, swap the arms; for `if/else` blocks, flip the condition and swap the bodies. For pure boolean choices a ternary is often cleaner than nested `if/else` (e.g. `newTerms = hasTermAlready ? currentTerms : [ ...currentTerms, termId ];` instead of `if ( ! hasTermAlready ) { ... } else { ... }`).
    - ✅ Good: `if ( 'loading' === document.readyState ) { document.addEventListener( ... ); } else { initTooltips(); }`
    - ❌ Bad: `if ( 'loading' !== document.readyState ) { initTooltips(); } else { document.addEventListener( ... ); }`
- **Every arm of a callback (`useSelect`, reducers, mappers) must return the same shape** (`javascript:S3801`, "Refactor this function to always return the same type"). When the early-bail arm returns `[]` and the happy-path arm returns `{ key: value }`, downstream destructures (`const { key } = useSelect( ... )`) silently yield `undefined` from the `[]` arm: that's a latent bug, not a stylistic issue. Unify both arms to the object shape.
    - ✅ Good:

        ```js
        useSelect( ( select ) => {
            if ( null === id ) {
                return { venuePost: undefined };
            }
            return { venuePost: select( 'core' ).getEntityRecords( ... ) };
        }, [ id ] );
        ```

    - ❌ Bad: `if ( null === id ) { return []; } return { venuePost: ... };`: destructure of `[]` gives `undefined`, accidentally matching the intent but for the wrong reason.
- **Hooks must start with `use`: never PascalCase** (`react-hooks/rules-of-hooks`). Any function calling `useSelect` / `useState` / `useEffect` / etc. is a hook and the linter only enforces the rules-of-hooks invariants when the name starts with `use`. PascalCase names like `GetVenuePostFromTermId` (which uses `useSelect` internally) are silently exempted from the linter and risk hook-order violations going undetected.
    - ✅ Good: `export function useVenuePostFromTermId( termId, ... ) { const { venuePost } = useSelect( ... ); ... }`
    - ❌ Bad: `export function GetVenuePostFromTermId( termId, ... ) { const { venuePost } = useSelect( ... ); ... }`. Looks like a regular helper, isn't.
    - When renaming, also update *every* call site (block edits, slotfills, tests): and check tests for `renderHook( () => OldName( ... ) )` patterns.
- **Drop deprecated `__nextHasNoMarginBottom` from `@wordpress/components` 32+**: The "no margin bottom" behavior became the default in v29, and the prop is now a deprecated no-op. Just remove the line. If SonarCloud flags `'__nextHasNoMarginBottom' is deprecated`, the fix is one-line. The same will eventually apply to other `__next*` opt-in flags (`__next40pxDefaultSize`, `__nextHasNoMarginTop`, etc.), only remove what Sonar / the WP changelog actually marks deprecated, since some are still opt-ins on this version.
    - ✅ Good: `<ToggleGroupControl label={ ... } isBlock __next40pxDefaultSize onChange={ ... }>`
    - ❌ Bad: `<ToggleGroupControl label={ ... } isBlock __nextHasNoMarginBottom __next40pxDefaultSize onChange={ ... }>`
- **Stable `Navigator` over `__experimentalNavigatorProvider`** (and the rest of the `__experimentalNavigator*` family). The stable API ships under `Navigator` with the same props (`initialPath`, etc.) and exposes subcomponents as `Navigator.Screen`, `Navigator.Button`, `Navigator.BackButton`. If a file imports both the stable `Navigator` and the experimental `__experimentalNavigatorProvider as NavigatorProvider`, the migration is half-done, drop the experimental import and rename the wrapper.
    - ✅ Good: `import { Navigator } from '@wordpress/components';` then `<Navigator initialPath="/">...</Navigator>`
    - ❌ Bad: `import { __experimentalNavigatorProvider as NavigatorProvider, Navigator } from '@wordpress/components';` then `<NavigatorProvider initialPath="/">...</NavigatorProvider>`

#### Public JavaScript surfaces

Editor code published for companion plugins follows one naming rule, set out in [`docs/developer/hooks-naming-convention.md`](docs/developer/hooks-naming-convention.md#public-javascript-surfaces): a kebab-case surface name `<surface>` appears as the import path `@gatherpress/<surface>`, the global `window.gatherpress.<surfaceInCamelCase>`, and the script handle `gatherpress-<surface>`.

- Publish with `window.gatherpress ??= {};` so other surfaces on the namespace survive.
- If the publishing script's handle does not already match, add the conventional handle to `Assets::PUBLIC_SCRIPT_HANDLES` as an alias of it, and document only the conventional handle.
- Add the surface to the table in the naming convention doc.
- ✅ Good: `window.gatherpress.queryControls`, depended on as `gatherpress-query-controls`.
- ❌ Bad: telling companion plugins to depend on `gatherpress-query`, which is whatever bundle happens to publish the global today.

### CSS and SCSS Coding Standards

#### Units

Three units, picked by what the value has to track. The split holds across `src/`: the front-end block stylesheets and the admin stylesheets use `rem`, the editor stylesheets are `px`-dominant, and `em` shows up only where a value belongs with its text.

- **`rem` for layout and spacing on the front end and in admin screens**: gaps, margins, padding, widths, max-widths, and font sizes in admin. It does not compound through nesting, so a field wrapper's `margin-bottom` means the same thing wherever the block lands. The admin stylesheets are `src/admin.scss`, `src/settings/style.scss` and `src/profile/style.scss`.
    - ✅ Good: `gap: 0.5rem;` / `margin-bottom: 1rem;` / `max-width: 28rem;`
    - ❌ Bad: `gap: 8px;` in a front-end block stylesheet or an admin stylesheet.
- **`em` for values that have to track the text they sit with**: `font-size`, and the tight gap between a control and the caption under it.
    - ✅ Good: `font-size: 0.875em;` on a caption, and `margin: 0.25em 0 0;` shared by `.gatherpress-help-text` and the validation message that occupies the same slot.
    - **Know what `em` resolves against before reaching for it.** `font-size` in `em` resolves against the *parent's* font size; every other property resolves against the element's *own*. The Form Field block applies `inputFontSize` as an inline style on the `<input>`, so an `em` on a sibling caption tracks the field wrapper, not the input. It follows the surrounding content, which is usually what you want, but it is not "scales with the field".
- **`px` for hairlines, chrome, and breakpoints**: borders, `box-shadow`, `outline`, `outline-offset`, small `border-radius`, arrow and caret sizes, media queries, and the `1px` / `-1px` of the screen-reader clip rectangle in `src/utility.scss`.
    - ✅ Good: `border: 1px solid;` / `box-shadow: 0 2px 8px rgb(0 0 0 / 15%);` / `@media screen and (width <= 782px)`
    - Also `px` when the number is an asset's intrinsic size rather than a layout measurement, such as capping a Gravatar requested at 96 with `max-width: 96px`. Say so in a comment, because it reads like a layout value otherwise.
- **`px` throughout editor stylesheets**, matching the block editor's own pixel grid: every `editor.scss` and `src/components/PatternPicker/index.scss`. A `rem` in one of those files is out of place rather than a modernization.
- **A value copied from core keeps core's unit, in any stylesheet**, so the two keep lining up, and a comment says so. `src/admin.scss` gives the plugin-row warning `margin-top: 1em` because core's `.requires` uses `1em`, and keeps the RSVP filters' 32px control heights and the Welcome notice's dismiss offsets in `px` to match core's controls and notice padding.

#### CSS custom properties

Two shapes, and the dash count is the whole distinction:

- **`--gatherpress--{component}--{property}`, two dashes between segments, is the public API.** Themes set these. Every one belongs in [`docs/developer/theme-customizations/README.md`](docs/developer/theme-customizations/README.md); one added without a row in that table is one no theme author will ever find. The shape follows WordPress's own `--wp--preset--color--primary`.
- **`--gatherpress-{component}-{property}`, single dashes, is internal.** A component defines these for itself, usually to resolve a fallback chain once and then reuse it. Nothing outside the component reads one, and a theme that sets one is leaning on an implementation detail.

The chain runs public property, then WordPress global style, then a hard-coded default:

```scss
--gatherpress-tooltip-text-color: var(
	--gatherpress--tooltip--text-color,
	var(--wp--preset--color--base, var(--wp--preset--color--background, #fff))
);
```

Reach for the internal alias only when the value is composed or reused across a lot of rules. A single color read in two or three places should read the public property directly.

- ✅ Good: `color: var(--gatherpress--rsvp-form--error-color, #b32d2e);`
- ❌ Bad: `color: var(--gatherpress-field-error-color, #b32d2e);`, which invites a theme to set an internal name that is documented nowhere.

### Admin pages

Admin templates under `includes/templates/admin/` hold markup only. The Email page (`includes/templates/admin/email.php`, `src/email/index.js`, `src/helpers/send-email.js`) is the reference. The email templates under `includes/templates/admin/emails/` are the exception: an email has no stylesheet, so its styles stay inline.

- **No `<style>` blocks or `style="…"` attributes.** Settings tab styles go in `src/settings/style.scss`, which loads on the GatherPress settings tabs, and styles for other admin screens go in `src/admin.scss`. Show and hide elements with the `gatherpress--is-hidden` utility class, not `style.display`.
- **No `<script>` blocks.** A page's behavior is a `src/helpers/` module that exports an `init*()` function for the page's bundle to call: `src/settings/index.js` for a settings tab, or the page's own entry, enqueued from its `load-` action, for anything else. It finds its markup through a `data-gatherpress_component_name` attribute and returns early on pages without it. Pass config through data attributes, and translate strings with `@wordpress/i18n` rather than echoing them through `esc_js( __() )`.
- **Server calls go through a REST route, not admin-ajax.** Register it under `GATHERPRESS_REST_NAMESPACE` with the capability check in `permission_callback`, and call it with `@wordpress/api-fetch`, which sends the REST nonce for you. Return a `WP_Error` with a `status` when the request fails, and show its `message`.
    - ✅ Good: `register_rest_route( GATHERPRESS_REST_NAMESPACE, '/site-message', … )` called with `apiFetch( { path, method: 'POST', data } )`.
    - ❌ Bad: `add_action( 'wp_ajax_…' )` with `check_ajax_referer()` and `wp_send_json_*()`, called with `fetch( window.ajaxurl )`.

### Accessibility

A11y rules that fire frequently and have known-good fixes specific to this codebase:

- **`<output>` over `<div role="status">`** (`Web:S6850`). `<output>` has implicit `role="status"`, so the swap is semantically equivalent and shorter markup. Same `aria-live="polite"` behavior for assistive tech.
    - ✅ Good: `<output className="...">{ message }</output>`
    - ❌ Bad: `<div className="..." role="status">{ message }</div>`
- **Layout `<table>` → CSS grid (`gatherpress-settings-form` BEM pattern)** (`Web:S5257`, "HTML `<table>` should not be used for layout purposes"). Even with `role="presentation"`, SonarCloud still flags layout tables. Replace with the established BEM pattern in `includes/templates/admin/settings/`:

    ```html
    <div class="gatherpress-settings-form">
        <div class="gatherpress-settings-form__row">
            <div class="gatherpress-settings-form__label">Label</div>
            <div class="gatherpress-settings-form__field">Field</div>
        </div>
        <!-- For colspan="2" rows that should span both columns: -->
        <div class="gatherpress-settings-form__row gatherpress-settings-form__row--full">
            <fieldset>...</fieldset>
        </div>
    </div>
    ```

    The CSS is class-based (`display: grid; grid-template-columns: 12.5rem 1fr;` with a 782px mobile breakpoint that stacks) and lives in `src/admin.scss`, which loads on every admin screen, so a template only needs the markup. Tables emitted by `do_settings_sections()` (WP core) are out of scope. Those need custom section/field renderers to reshape, which isn't worth doing for a Sonar finding.
- **ARIA combobox-with-listbox-popup pattern is correct for autocomplete: file Sonar's `<select>`/`<datalist>` suggestion as won't-fix** (`Web:S6817` and friends). Sonar's recommendations don't fit free-text autocomplete with custom-rendered items. The W3C ARIA Authoring Practices Guide combobox pattern is what this codebase uses and what AT expects. Required wiring on the input element:
    - `role="combobox"`, `aria-autocomplete="list"`, `aria-expanded={ panelOpen }`, `aria-controls={ panelOpen ? listboxId : undefined }`, `aria-activedescendant={ activeId }`, plus an accessible name (`aria-label` or wrapped `<label>`).
    - The popup uses `<div role="listbox" id={ listboxId } aria-label="...">` (use a `<div>`, not `<ul>`. See next bullet) with each option as `<button role="option" id={ optionId } aria-selected={ isActive } tabIndex={ -1 }>`.
    - When marking won't-fix in SonarCloud, paste the rationale: *"ARIA combobox-with-listbox-popup pattern (W3C APG). Native `<input list>`/`<datalist>` are single-line and can't render custom items; `<select multiple>` is for static-options selection, not free-text autocomplete."*
- **Use `<div role="listbox">` rather than `<ul role="listbox">`** (`jsx-a11y/no-noninteractive-element-to-interactive-role`). The lint rule fires on the implicit-role-of-`<ul>`-being-overridden, not on the listbox role itself. Switching to a `<div>` with `<button role="option">` children (no wrapping `<li role="none">` needed) avoids the rule entirely. CSS targeting class names rather than tags makes this a free swap. Verify before touching markup that styles aren't `ul.foo` / `li`-scoped.
- **Don't slap `role="listbox"` on a plain list of standalone clickable items**. If the children aren't `role="option"` and there's no combobox driving the list (no `aria-controls`/`aria-activedescendant` from an input), the role is incomplete-and-cosmetic, just delete it. A `<ul>`/`<li>`/`<button>` markup is already correct, accessible "list of clickable items," and users navigate with Tab. Don't add ARIA you don't intend to wire up fully.

## Release Process and Branch Model

The full release runbook lives at [`docs/contributor/release-process.md`](docs/contributor/release-process.md). The rules below are the invariants agents must respect in day-to-day work:

- **`develop` is the trunk; `main` is the released state.** All feature/fix PRs target `develop` and get **squash-merged** (branch protection enforces linear history and signed commits). Only release-train PRs target `main` (the develop→main release merge, patch `version-X.Y.N` branches, changelog parity syncs).
- **Never squash a develop→main release PR**: it must merge with a merge commit or the branch histories permanently diverge. Conversely, PRs into `develop` are always squashed.
- **Every PR into `develop` needs changelog handling**: either a `.github/changelog/` entry file (Significance/Type header + one-line message; generate one with `composer changelog:add`, or copy the format from entries in git history. The directory is empty right after a release) or the `Skip Changelog` label. Convention: user-visible changes get an entry; docs-only, CI-only, dev-dependency, and version-bump PRs get the label. The gate only enforces on PRs based on `develop`.
- **Know which release files are generated and which are only patched.** #1827 moved the release tooling into `.github/scripts/release/generate-version.php`, and it changed this materially. The old gatherpress-develop `parts/` pipeline that assembled the readmes is no longer in use, so editing `parts/shared/*.md` there does nothing.
    - **Fully regenerated, never hand-edit**: `includes/data/credits.php`, and `docs/developer/hooks/` (regenerated by CI. See above).
    - **Hand-edited, with individual lines patched in place**: `README.md` (only its version badge is rewritten), `readme.txt` (only `Stable tag:` and `Contributors:`), and `SECURITY.md` (only the supported-versions table). Improve the surrounding copy in these like any other file. That is the point of the change. `README.md` says as much in a comment at the top of the file.
    - **Version strings patched in place**: `gatherpress.php`, `package.json` (refresh the lockfile after with `npm i --package-lock-only`), and gatherpress-alpha's `Version:` header.
    - Feature-list changes go in `docs/features.md`. The short lists in `README.md` and `readme.txt` are now maintained by hand, so update them there too if they should stay in step.
- **Credits files are per release line.** In `.github/scripts/release/credits/X.Y.Z.json`:
    - **A new minor or major cycle** (`X.Y+1.0-alpha.0`) carries over only `leads` and `noteworthy`; its `contributors` starts empty and fills from `credits/unreleased.json` at each bump. This is the only time contributors are removed.
    - **Pre-releases** of one version carry their contributors into that version's stable file.
    - **A patch** (`X.Y.1`, `X.Y.2`, …) is a copy of the previous version's file, contributors included. Add anyone who contributed to the patch; never remove anyone.
- **Distribution has two allowlists**: the GitHub release zip uses `package.json`'s `files` field; the wp.org deploy uses `.distignore`. A new dev/config/tooling file at the repo root must be added to `.distignore` or it ships to wp.org (see #1920 for the precedent).
- **Patch fixes are born on `develop`** and cherry-picked (`git cherry-pick -x`) to the `version-X.Y.N` branch off `main`. Don't write original fixes on a patch branch unless the bug no longer exists on develop.
- **Security releases start in a private repository**, which runs no CI. Follow [Security release flow](docs/contributor/release-process.md#security-release-flow): run every check yourself, open the public release PR before the version bump, and stamp each changelog entry with its public PR before the tag. Security patches ship on a Monday.
- **Workflow changes reach `main` by backport.** Release tags run `main`'s copy of `.github/workflows`. Label a `develop` PR `Backport to main` and `backport-to-main.yml` opens a draft cherry-pick PR to `main` when it merges; merge it with a merge commit. Dependabot's GitHub Actions updates carry the label.
- **After any release, two loop-closing steps are mandatory**: confirm the auto-opened `release/X.Y.Z` rollup PR auto-merged into develop (its commit is API-signed and auto-merge is pre-enabled; intervene only if it's stuck), and cherry-pick that rollup onto `main` for changelog parity. The release workflow refuses to run a stable tag while a `release/*` PR is still open, so an unmerged rollup blocks the next release instead of double-rolling its changelog.
- **Agents must not push release tags.** A stable tag push deploys to WordPress.org; that call belongs to the release manager.
- **GatherPress Alpha** (sibling repo/checkout `../gatherpress-alpha`) is version-locked to core and refuses to run on mismatch. Every core version bump needs its lockstep sync PR.

## Known Issues / Technical Debt

### @wordpress/env Patched via patch-package

**State**: `@wordpress/env` is on `^11.13.0` with a local patch at `patches/@wordpress+env+11.13.0.patch` applied during `npm install` via the `postinstall` hook (uses [`patch-package`](https://www.npmjs.com/package/patch-package)). The patch adds two `composer global config` lines before the wp-env Docker image's `composer global require phpunit` step so Composer's audit does not block install on advisories `PKSA-5jz8-6tcw-pbk4` / `PKSA-z3gr-8qht-p93v`.

**Why it's needed**: Without the patch, the wp-env Docker build fails before the test container is ready, which breaks `npm run test:unit:php` and the CI workflows that use it (`tests.yml`, `e2e-tests.yml`).

**Action Required**:

- Monitor [@wordpress/env releases](https://www.npmjs.com/package/@wordpress/env) for an upstream fix that disables / configures Composer audit, or a PHPUnit pin that no longer trips the advisories.
- When such a release lands, bump `@wordpress/env`, delete `patches/@wordpress+env+*.patch`, and remove the `postinstall` hook + `patch-package` dependency from `package.json` if no other patches remain.
- Removal procedure and full rationale live in [`patches/README.md`](patches/README.md). Keep that file in sync with whatever lives under `patches/`.

## Planned Improvements for v0.34.0

### JavaScript Test Coverage Improvements

**Goal**: Increase unit test coverage by extracting business logic from UI components into testable helper functions.

#### High Priority - Extract & Test

1. **Extract DOM utilities from `src/helpers/interactivity.js`**

   Create new file: `src/helpers/dom-utils.js`

   Extract the following for better testability:

   ```javascript
   /**
    * Checks if a DOM element is visible.
    *
    * @param {HTMLElement} element - The element to check.
    * @return {boolean} True if the element is visible, false otherwise.
    */
   export function isElementVisible(element) {
       return (
           null !== element.offsetParent &&
           'hidden' !== window.getComputedStyle(element).visibility &&
           '0' !== window.getComputedStyle(element).opacity
       );
   }

   /**
    * Filters an array of elements to only visible ones.
    *
    * @param {HTMLElement[]} elements - Array of elements to filter.
    * @return {HTMLElement[]} Array of visible elements.
    */
   export function getVisibleElements(elements) {
       return Array.from(elements).filter(isElementVisible);
   }
   ```

   Then update `manageFocusTrap()` in `interactivity.js` to use the extracted function.

2. **Extract RSVP utilities from `src/blocks/rsvp-response/rsvp-manager.js`**

   Create new file: `src/helpers/rsvp-utils.js`

   Extract the following business logic:

   ```javascript
   /**
    * Maps user list to username-keyed object for suggestions.
    *
    * @param {Object[]} userList - Array of user objects.
    * @return {Object} Object mapping usernames to user objects.
    */
   export function mapUsersToSuggestions(userList) {
       return userList?.reduce(
           (accumulator, user) => ({
               ...accumulator,
               [user.username]: user,
           }),
           {},
       ) ?? {};
   }

   /**
    * Gets attendees that have been removed from the list.
    *
    * @param {Object[]} currentAttendees - Current list of attendees.
    * @param {Object[]} newTokens        - New token list.
    * @return {Object[]} Array of removed attendees.
    */
   export function getRemovedAttendees(currentAttendees, newTokens) {
       return currentAttendees.filter(
           (attendee) => !newTokens.some((item) => item.id === attendee.userId)
       );
   }

   /**
    * Gets users that have been added to the list.
    *
    * @param {string[]} tokens          - Array of username tokens.
    * @param {Object}   userSuggestions - Mapping of usernames to user objects.
    * @return {Object[]} Array of added user objects.
    */
   export function getAddedUsers(tokens, userSuggestions) {
       return tokens
           .filter((token) => userSuggestions[token])
           .map((token) => userSuggestions[token]);
   }
   ```

#### Medium Priority

1. **Add unit tests for existing `interactivity.js` functions**

   Create: `test/unit/js/src/helpers/interactivity.test.js`

   Test these already well-structured functions:

   - `initPostContext()` - Pure state transformation
   - `getNonce()` - Async with caching (test with mocks)
   - `sendRsvpApiRequest()` - Complex API logic
   - `manageFocusTrap()` - Focus management
   - `setupCloseHandlers()` - Event handler setup

2. **Extract validation logic from components**

   Components with extractable business logic:

   - `src/components/Duration.js` - Duration calculation logic
   - `src/components/GuestLimit.js` - Limit validation
   - `src/components/MaxAttendanceLimit.js` - Attendance calculations

#### Components Without Tests (16 total)

Most of these are UI-heavy React components that rely on WordPress hooks/state, making them harder to test. Focus on extracting pure functions from them rather than testing the components directly:

- AnonymousRsvp.js
- Autocomplete.js
- DateTimeEnd.js
- DateTimeRange.js
- DateTimeStart.js
- Duration.js
- EmailNotificationManager.js
- GoogleMap.js
- GuestLimit.js
- MaxAttendanceLimit.js
- OnlineEventLink.js
- OpenStreetMap.js
- Timezone.js
- UrlRewritePreview.js
- VenueInformation.js
- VenueSelector.js

#### Testing Strategy

**Philosophy**: Extract pure business logic into helper functions that can be easily unit tested. Leave UI components for integration/E2E testing.

**Benefits**:

- Easier to test complex logic in isolation
- Better separation of concerns
- Improved code reusability
- Higher test coverage with less test complexity

**Reference**: `src/blocks/form-field/helpers.js` is a good example - it has comprehensive tests at `test/unit/js/src/blocks/form-field/helpers.test.js`.
