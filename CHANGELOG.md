# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [1.1.1]

### Fixed
- **Sync:** two lock refreshes within the same second looked like a lost lock. Stocks of exactly 20, 40, 60 … vehicles could never be synchronized, and small stocks failed on fast connections ("Another synchronization took over").
- **Sync:** an answer without a listing array (empty body, maintenance message) counted as "no vehicles" and hid the whole stock. It is now an error, and nothing is hidden. The same applies when the database refuses a write.
- **Sync:** all pages are read when the API does not send the `last` flag.
- **Sync:** vehicles whose details cannot be loaded are tried again after one day instead of blocking the others in every run. The vehicle list is published before the details are downloaded.
- Vehicles with characters such as ★ or ✔ in the title had a detail page that redirected forever. Slugs are now plain ASCII; other URLs do not change.
- Fatal error on servers without the PHP `intl` extension.
- Filters, sorting and paging failed with plain permalinks, and with language plugins that add a parameter to the REST URL.
- "Try again" after a failed "Show more" replaced the list and removed vehicles from the page.
- "Škoda" was sorted after "VW".
- Detail page URLs keep working when a script or WP-CLI changes the permalink structure.
- Dealer name, address and phone number of the previous dealer stayed visible after the Seller ID was changed.

### Responsive and design
- Detail pages were up to 1200px wide on phones, because hidden labels in the photo strip widened the page.
- The table layout lost the photo column and cut off the price on tablets and in narrow theme columns. It now stacks by the available width.
- Cards and the detail page adapt to the width of the content column, not only to the screen.
- The smaller side padding for phones was always overridden by the Design settings.
- Form fields use 16px text on small screens, so iPhones no longer zoom in. The arrow links in the table are large enough to tap.
- The dropdown of the make/model search, the photo strip and the key data got their spacing and borders back.
- The Display, Design and Help screens fit on phones.

### Performance
- Gallery thumbnails requested 768px images for 96px previews; they now use 256px. Table photos have a `srcset`.
- Pages without an inventory no longer run the block parser.

### Security and privacy
- `dinv_price_from=1e309` and similar values caused a database error that any visitor could trigger. Array parameters no longer cause PHP warnings.
- The stored Client Secret can be deleted under **Connection**, for example after moving it to `wp-config.php`. If the server cannot encrypt it, the screen says so instead of reporting success.
- The sample text of `wp-config-sample.php` is never used as an encryption key. Existing secrets stay readable.
- The public inventory version is no longer derived from the stored credentials.
- Hidden (sold) vehicles are deleted after 90 days (filter `dinv_prune_inactive_days`, `0` keeps them).
- The admin preview can only be framed by the same site and sends no referrer to other sites.
- Removed the IDE folder and an old repository name from the published files.

## [1.1.0]

### Added
- Layouts: cards, compact grid, list and table, with columns set separately for desktop, tablet and phone. Visitors can switch between grid and list, and the browser remembers their choice.
- Choice filters (fuel, body type, transmission, drive, condition, category) show counts for the other active filters. Choices without vehicles are disabled, or hidden when "Hide empty" is on.
- Make and model filter modes: two dropdowns, one combined picker, a searchable field (ARIA combobox), or hidden. Counts can be shown and empty entries hidden.
- Filter selection and order (drag and drop), sidebar or top position, collapsed start, mobile off-canvas panel, and sliders for ranges.
- Visitor page-size selector, "Load more" and infinite scrolling (with crawlable links), and a choice of which sort options are offered.
- Card parts, badges (new, warranty, price reduced), monthly rate, image ratio, mini-gallery and hover effects.
- Vehicle detail pages on the site: gallery, specifications, equipment, dealer box, SEO title and description, canonical URL, Open Graph tags, schema.org `Car` JSON-LD and an XML sitemap.
- Optional download of descriptions and equipment during sync.
- Design presets (Classic, Minimal, Premium dark, Compact), "Use theme styles", shadows, and a live preview on the Design screen and in the shortcode builder.
- Gutenberg block and Elementor widget, both generated from the settings schema.
- Template overrides (`yourtheme/dealer-inventory/`) and new filters and actions.
- Setting for what happens when the plugin is deleted: keep the data (default) or remove everything.
- PHPUnit tests, a JavaScript smoke test, and GitHub Actions for phpcs, PHPUnit (PHP 8.1–8.4) and Plugin Check.

### Changed
- Filters set by a shortcode or block can no longer be widened by visitors. Range filters use the stricter value.
- The mobile filter panel is now a labelled modal dialog that traps focus and closes with Escape.
- Deleting the plugin keeps its data unless "Remove everything" is selected.

### Security
- Vehicle descriptions now keep only text formatting (paragraphs, lists, bold, italic). Links, images, forms and inline styles from the marketplace are removed.
- The access-token request no longer follows redirects, so the Client Secret can only be sent to the API host.
- Photos are loaded only from AutoScout24 hosts.
- The Elementor HTML widget now runs only the inventory shortcode, not every shortcode in the widget.
- A sync that is still running keeps its lock. A run whose lock was taken over stops without hiding vehicles.
- A sync that stops at the page limit reports an error instead of hiding the vehicles it did not reach.
- Vehicle detail URLs on other pages redirect to the configured detail page.

### Fixed
- After the settings were changed, clearing a filter could show results rendered with the old settings, because the browser or CDN still had a cached response.
- The currency and date format options CHF, EUR, m/Y, m.Y and Y could not be saved.
- A filter with fewer than two choices could leave an output buffer open.
- Template rendering now closes its output buffer when a template throws an error.
- The plugin header now links to the current repository.

### Migration
- 1.0 settings are mapped automatically:
  - `show_*` options become the ordered filter list;
  - card toggles become `card_fields`;
  - the image ratio moves to `image_ratio`;
  - old preset names map to the new presets.

## [1.0.0]

### Added
- First public release, based on a single-dealer build and rebuilt as a configurable, translatable plugin.
- Settings schema with site-wide defaults and per-shortcode overrides; Display screen; generated shortcode builder.
- Provider layer (AutoScout24 Switzerland) and storage that knows which connection each vehicle came from.
- Crawlable pagination, canonical and robots handling.
- German (DE, AT, CH), French and Italian translations.

### Fixed
- The "Newest" sort.
- Old vehicles stayed visible after the Seller ID changed.
- Settings broke when the secret contained quotes.
