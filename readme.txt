=== Filtered Feeds ===
Contributors: ironprogrammer
Plugin URI: https://github.com/ironprogrammer/filtered-feeds
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Re-serve external RSS/Atom feeds with unwanted items removed by keyword, while
keeping each feed's original identity (title, link, icon) in your reader.

Source code, issues, and contributions: https://github.com/ironprogrammer/filtered-feeds

== What it does ==

Point it at a source feed (e.g. https://example.com/feed/rss), give it a list
of keywords to drop (e.g. "coupon", "promo code"), and subscribe your reader to
the plugin's URL instead of the original:

    https://your-site.example/filtered-feed/{slug}/

Items whose title, categories, or description match any keyword are removed. The
channel envelope passes through untouched, so NetNewsWire (or any reader) shows
the origin's name and favicon exactly as if you'd subscribed directly.

The `filtered-feed` path segment is configurable in Settings → Filtered Feeds if
you'd prefer something else (e.g. `/feeds/{slug}/`).

== How matching works ==

One keyword per line in the "Drop items matching" box:

* Case-insensitive substring match.
* `*` is a wildcard, matching any run of characters (e.g. `save *%`).
* Lines beginning with `#` are ignored (comments).
* Matches against the item's title, its categories (including media:keywords and
  dc:subject), and its description/summary excerpt.

Use "Preview filtering" in the editor to dry-run a URL + keywords against the
live feed before saving — it shows exactly which items would be dropped.

Tip: broad words like `deal` can catch legitimate headlines ("a big deal for
privacy"). Prefer more specific terms (`deals`, `promo code`, `black friday`) if
you see false positives; the preview makes this easy to check.

== Caching ==

* Upstream feeds are fetched at most once per 15 minutes (a WordPress transient),
  so many reader polls cost one origin request. Transients expire on their own —
  nothing accumulates in the database.
* A separate 24-hour "last known good" copy is kept so that if the origin is
  briefly down, your reader still gets the most recent successful feed (marked as
  served-from-cache in the admin).
* Upstream fetches use conditional GET (If-None-Match / If-Modified-Since).
* The filtered response carries an ETag and Cache-Control, and answers a reader's
  If-None-Match with 304 Not Modified.

Individual RSS items are never stored as WordPress posts.

== Diagnostics ==

Settings → Filtered Feeds shows, per feed: how many items were dropped and kept
on the last fetch, a cumulative all-time dropped count, and the titles of the
most recently dropped items — so you can confirm it's doing what you expect.

== Development ==

The admin UI is a React app built with @wordpress/scripts:

    npm install
    npm run build     # production
    npm run start     # watch mode

Feed configs are stored in the `filtered_feeds_configs` option and read/written
through the core /wp/v2/settings REST endpoint. Diagnostic stats live in
`filtered_feeds_stats`. Custom REST routes under `filtered-feeds/v1` power the
stats panel and live preview.
