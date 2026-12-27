# Developer Documentation

## Start here

- [Close to core](philosophy/README.md): the design rule behind most of the others, and why some good ideas belong in a companion plugin instead.
- [Companion plugins](companion-plugins/README.md): building on GatherPress rather than in it, starting from the GatherPress Awesome template.
- [Data model](data-model/README.md): post types, taxonomies, meta, the events table and every REST route.
- [URLs and permalinks](urls-and-permalinks/README.md): every public URL, where its slug comes from, and when rewrite rules flush.
- [Multisite](multisite/README.md): what is per site and what is network wide, from activation through uninstall.
- [GatherPress Alpha](gatherpress-alpha/README.md): the companion plugin that runs data migrations, and why it is version-locked to core.
- [Demo data and prepared playgrounds](demo-data/README.md): the blueprints, the demo content, and where both are used.

## Feature guides

Standalone guides for customizing specific GatherPress features through hooks:

- [Event duration filters](event-duration.md): customize the editor's Duration control (`gatherpress.durationOptions`, `gatherpress.durationDefault`).
- [Venue address format](venue-address-format.md): locale-aware ordering of geocoded address labels via translatable format strings, plus the `gatherpress_formatted_address` filter.
- [Plugin lifecycle](plugin-lifecycle.md): the load sequence and the `gatherpress_loaded` hook, when GatherPress's classes are ready and how load order affects catching the hook.
- [Taxonomies](taxonomies/): registering your own taxonomy across every event post type, attaching categories and tags, and renaming or detaching Topics.
- [WP-CLI commands](wp-cli/README.md): `wp gatherpress event rsvp` and `wp gatherpress settings import|export`, and how to add a command of your own.
- [Content import and export](content-import-export/README.md): how event dates survive a WXR round trip, and how to carry your own data with them.
- [Calendar blocks](blocks/calendar.md): the attributes, binding sources, CSS classes and hooks of the month, week and day calendar blocks.
- [Block API reference](blocks/README.md): every block's generated `README.md` under `src/blocks/`, covering its attributes, supports, context, relationships, block type and markup.
- [Recurring events in iCal output](custom-url-endpoints/recurring-events.md): how recurring events work in core (series, rules, the occurrence index, per-occurrence pages and RSVPs, and the occurrence API), the `RRULE` shape a series takes in iCal, and what the iCal generator needs for it (#2729).

For every hook GatherPress exposes, see the auto-generated [hook reference](hooks/) and the [hook naming convention](hooks-naming-convention.md).

## .wp-env

If you have Docker installed, you could use the `wp-env` package to load a WordPress development environment with this plugin automatically activated.

## Local Development

### Fork this repository

Although you can download a zip file of the plugin at:

```sh
https://github.com/GatherPress/gatherpress
```

If you want to help out with development, we suggest forking the code to your own GitHub repository and creating a branch from there.

### Clone this repository

Once you've forked the repo, you should now have a mirrored copy of GatherPress, but on your profile's URL, or something like this:

```sh
https://github.com/YourGitHubUsername/gatherpress
```

where `YourGitHubUsername` corresponds to your login name for GitHub.

To clone a local copy, open a terminal window and run the following command:

```sh
git clone git@github.com:YourGitHubUsername/gatherpress.git
```

if you have your SSH keys set up. If not, run:

```sh
git clone https://github.com/YourGitHubUsername/gatherpress.git
```

#### Note about customizing the URL

Once you have forked the GatherPress repo, you can also change the folder name of your version of the repository by going into your settings of your repo on GitHub's website.

```sh
https://github.com/pbrocks/gatherpress
```

![PBrocks GatherPress repo](../media/pbrocks-gatherpress.png)

## Install wp-env globally

In a terminal window, run:

```sh
npm i -g @wordpress/env
```

### Change directory and run wp-env

In your terminal window, run:

```sh
cd gatherpress
wp-env start
```

You should then see that a development site has been configured for you on localhost port 8889

![Development Site Login](../media/wp-env.json-startup.png)

### Log in to Site / Log into Site

![Development Site Login](../media/dev-login-gatherpress.png)

### Development Site Plugins/Themes

To further customize the development site using your favorite or most familiar development plugins or themes, you are able to add whatever you like because of this code added to the `.wp-env.json` file:

```json
 "mappings": {
    "wp-content/plugins": "./wp-core/plugins",
    "wp-content/themes": "./wp-core/themes"
 },
 ```

In fact, after the initial setup, you may notice that in your code editor, there is now a `wp-core` folder containing the default plugins and themes, but it is grayed out, so the contents of this folder will not be committed to the GatherPress repository.

![Development Site Plugins/Themes](../media/gitignore—gatherpress.png)

### Installing Dependencies

1. Install the version of Node in `.nvmrc` (Node.js 26). [NVM](https://github.com/nvm-sh/nvm) can be used to achieve this.
2. Install [Composer](https://getcomposer.org/doc/00-intro.md)
3. In your terminal window, `cd` to the `gatherpress` directory
4. Run `npm install` to get node dependencies
5. Run `npm run build` to compile scripts and styles
6. Run `composer install` to get PHPUnit dependencies

### To shut down your development session

Simply run:

```sh
wp-env stop
```

For more info on wp-env package, consult the [Block Handbook's page](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/).
