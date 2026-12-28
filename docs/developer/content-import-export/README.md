# Importing and exporting events, venues and topics

GatherPress does not ship an importer. It teaches **WordPress's own** import and export tools about the data that does not live in post meta, so Tools → Export and Tools → Import work on events the way they already work on posts.

> [!NOTE]
> This is about *content*. Exporting the plugin's **settings** is a separate thing with its own file format and WP-CLI commands. See [settings import and export](../settings/README.md).

## What round-trips, and what does not

Everything WordPress already handles comes along for free, because events and venues are ordinary post types:

- Event and venue posts, with their titles, content, status, slug and dates
- Topics and the hidden venue taxonomy, as term assignments
- What single occurrences of a repeating event change, when you export **All content**. An export of only events leaves them out. See [Per-occurrence overrides](../data-model/README.md#per-occurrence-overrides)
- All the post meta listed in the [data model](../data-model/README.md): RSVP limits, the online-event link, venue address and coordinates

**RSVPs do too.** They are comments, so WordPress carries the comment and its meta. GatherPress adds the rest: the occurrence of a repeating event it's for, the attendee's response, how they identified themselves, markers such as a check-in, and the attendee's account. See [What GatherPress adds to a comment](#what-gatherpress-adds-to-a-comment).

The interesting case is the one in between: an event's dates.

## Why dates need special handling

Event dates live in the [`gatherpress_events` table](../data-model/README.md#the-events-table), not in post meta. WXR, the XML format WordPress exports, has no concept of a custom table. A plain export would carry the event and lose its date, which is the one thing an event cannot be without.

So GatherPress writes the dates into the export **as if** they were post meta, under a key that does not exist in the database: `gatherpress_datetimes`. On import it intercepts that key before WordPress can store it, unpacks it, and writes the real row into the events table. Nothing named `gatherpress_datetimes` is ever stored on either side.

Internally these are called *pseudo post metas*: a name, an export callback that produces a value, and an import callback that consumes one.

## How it hangs together

**Exporting** (`Core\Export`):

1. On `export_wp`, GatherPress hooks into the export that is starting.
2. On `the_post`, each event gets a temporary real meta marker, `gatherpress_extend_export`. Its value says which export it's for, so two exports at once each write the event's dates once.
3. The `wxr_export_skip_postmeta` filter fires for that marker. GatherPress uses it as its entry point, echoes a `<wp:postmeta>` element for every registered pseudo post meta, and then returns `true` so the marker itself is skipped.

The marker exists because WordPress's exporter has no per-post action to hook. Writing a meta key purely to get called back is a workaround, and the code says so plainly.

`wp export` has its own exporter and doesn't fire `export_wp`. It fires `the_post` with everything it's about to write for a post on the global post, so on WP-CLI's `before_invoke:export` GatherPress hooks that instead, and adds the pseudo post metas there. It needs no marker.

**Importing** (`Core\Import`):

1. GatherPress hooks whichever importer is installed: `wxr_importer.pre_process.post` for the v2 importer, `wp_import_post_data_raw` for the classic one.
2. Posts whose type declares `gatherpress-event-date` fire the `gatherpress_import` action.
3. That adds a short-circuiting `add_post_metadata` filter. When a pseudo-post-meta key comes past, its import callback runs and the filter returns early, so WordPress never writes the fake key to `wp_postmeta`.

Both sides gate on **post type support**, not on the `gatherpress_event` slug. A companion plugin's own event post type round-trips its dates too, as long as it declares `gatherpress-event-date`.

An event, occurrence or venue that is already on the site keeps its own dates, repeat rules and settings, as the importer leaves its title and content alone too. The importer adds an existing post's meta again, which would otherwise store each setting twice and put back the dates in the file. So on `wp_import_post_meta`, `Core\Import` leaves out every key registered for the post type and every key that starts with `gatherpress_` or `_gatherpress_`. Meta of other plugins that isn't registered, and other plugins' pseudo post metas, are still added.

## What GatherPress adds to a comment

`Core\Rsvp\Transfer` decides what travels and how it's restored. Each of these is in the file as if it were comment meta:

| Key | What it is | For |
| --- | --- | --- |
| `_gatherpress_recurrence_id` | The occurrence, from the [`gatherpress_occurrence_comments` table](../data-model/README.md#comment-occurrences) | Every comment on a repeating event |
| `_gatherpress_rsvp_account_email` | The email address of the attendee's account | RSVPs |
| `_gatherpress_rsvp_status`, `_gatherpress_rsvp_provider`, `_gatherpress_rsvp_flag` | The slug of a term in that taxonomy | RSVPs |

The file has the attendees' email addresses, and their names even if they answered anonymously, so treat it as private. For someone who can export but not manage RSVPs, **Tools > Export** leaves out who sent an anonymous RSVP. The tokens that let someone without an account confirm and change their RSVP never leave the site, and an import ignores any in the file.

**Exporting.** `wxr_export_skip_commentmeta` only fires for a comment that has meta, so there is nothing to hook for one without. Instead, `Core\Export` saves these as real comment meta on `the_post`, just before WordPress reads the event's comments. It does so under keys only that export uses, so two exports at once don't disturb each other, and the filter gives them their real keys as they're written to the file. The meta is deleted before the next event, and on `shutdown`. If the server stops before that, an export a day or more later deletes it. An RSVP is written as it's stored, not as it's shown on the site.

`wp export` saves nothing, as it can be given the values directly. Before version 3.0.3 of its export command, WP-CLI reads each comment's meta again as it writes it, with no filter, so `Core\Export` adds the values to that query instead.

**Importing.** `Core\Import` hooks `add_comment_metadata`, restores each one, and stops WordPress from saving the meta. If one can't be saved, the comment keeps the meta, so it isn't lost and the site's next export carries it.

- **Occurrence.** The importer adds an event's comments before its repeat rules, so the occurrence can't be checked against them. A link to an occurrence the event doesn't have is kept, as it is on the original site. A comment without a link has no meta in the file, and belongs to the event's first occurrence on both sites.
- **Account.** The RSVP goes to the account with the same email address, whatever account the importer gives that person's posts to. Import only files you trust: a file can give an RSVP to any account on the site by its address. If the site has none, it becomes an RSVP by email. That person didn't ask this site for emails, so they are opted out of event updates unless the RSVP says they opted in.
- **Someone who already has an RSVP** to that event, or that occurrence of it, keeps it. The imported one goes to the trash, and the importer says so. As on the site itself, an RSVP by email and one by an account with the same address are two people's.

The hooks are removed on `import_end`, so what a script saves after the import is left alone.

The importer passes over comments that are already on the site. So if an import stops halfway, delete the event it stopped at and import the file again, or an RSVP it had just added can stay without its response.

## Carrying your own data

Register a pseudo post meta with the `gatherpress_pseudo_post_metas` filter and your data travels in the same WXR file, through the same mechanism:

```php
add_filter(
	'gatherpress_pseudo_post_metas',
	function ( array $pseudopostmetas ): array {
		$pseudopostmetas['my_plugin_seating_chart'] = array(
			'export_callback' => function ( WP_Post $post ): string {
				return maybe_serialize( my_plugin_get_seating_chart( $post->ID ) );
			},
			'import_callback' => function ( int $post_id, $meta_value ): void {
				my_plugin_save_seating_chart( $post_id, maybe_unserialize( $meta_value ) );
			},
		);

		return $pseudopostmetas;
	}
);
```

- **`export_callback( WP_Post $post ): string`** returns the value to write. It has to be a string, so serialize anything structured. It runs inside the export request, so keep it cheap.
- **`import_callback( int $post_id, $meta_value ): void`** stores it wherever it belongs. Returning nothing is the point, because the filter has already stopped WordPress from writing the key itself.

The default registration is a good model, because it is the same shape:

```php
protected array $pseudopostmetas = array(
	'gatherpress_datetimes' => array(
		'export_callback' => array( Export::class, 'datetimes_callback' ),
		'import_callback' => array( Import::class, 'datetimes_callback' ),
	),
);
```

Two things to watch:

- **Pick a key nothing will collide with.** It shares a namespace with real post meta for the length of the import, so prefix it with your plugin.
- **The export callback must not leak the current user.** `Export::datetimes_callback()` calls `remove_all_filters( 'gatherpress_timezone' )` before reading the event, because the site's export should not be shaped by whichever administrator happened to run it.

## Migrating from another events plugin

The same filter is the migration path. An importer for another plugin's format registers an `import_callback` for the key that plugin's export uses, and writes the values into GatherPress's own storage. Nothing has to touch GatherPress's tables directly, and nothing has to run after the import as a repair pass.

## See also

- [Data model](../data-model/README.md): what lives in meta, what lives in the table
- [Settings import and export](../settings/README.md): the separate, settings-only mechanism
- [Post type supports](../post-type-supports/README.md): why both sides gate on support rather than post type
