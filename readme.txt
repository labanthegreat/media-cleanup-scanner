=== Media Cleanup Scanner ===
Contributors: labanthegreat
Tags: media, cleanup, unused media, duplicate, optimization
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 3.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scan and identify unused media files to reclaim disk space and keep the media library clean.

== Description ==

Media Cleanup Scanner helps you find and remove unused, duplicate, and unregistered media files from your WordPress site. It provides bulk cleanup tools, image optimization, and scheduled background scanning.

**Unused Media Detection**

Scans post content, post meta, featured images, WooCommerce product galleries, ACF fields, customizer settings, shortcodes, and CSS background images to build a reference index. Any attachment not referenced anywhere is flagged as unused.

**Duplicate Detection**

Finds duplicate media using four methods:

* **Hash** -- exact MD5 file hash comparison
* **Size** -- same file size, verified with partial hash
* **Filename** -- normalized filename similarity (configurable threshold, default 0.85)
* **Visual** -- perceptual hash comparison for visually similar images (requires GD)

Duplicates can be merged: all references to the duplicate are rewritten to point to the original, then the duplicate is optionally deleted.

**Unregistered File Detection**

Scans the `wp-content/uploads` directory for files that exist on disk but have no corresponding attachment post in the database.

**Broken Media Detection**

Identifies four types of broken media:

* Attachments whose physical files are missing from disk
* Missing or ungenerated thumbnail sizes
* Zero-byte (corrupt) files
* Broken image/link URLs in post content pointing to the uploads directory

Missing thumbnails can be regenerated from the original file.

**Image Optimization**

Compresses images using the GD library with three quality presets (Lossless, Balanced, Aggressive). Additional options include resize to maximum dimensions, WebP conversion, and EXIF stripping. Thumbnails are regenerated after optimization.

Supported formats: JPEG, PNG, WebP. GIF files are skipped (may be animated).

**Scheduled Scanning**

Automated scans via WP-Cron with daily or weekly frequency. Configurable options include email scan reports, auto-trash for unused items older than a configurable threshold (30, 60, or 90 days), and safe mode.

**Cleanup Operations**

* Trash or permanently delete unused attachments (individually or in bulk)
* Delete unregistered files from disk
* Whitelist/ignore list to exclude specific attachments from scan results
* Undo support for the last trash operation
* Dry-run mode for previewing actions without making changes
* Export unused media list as CSV
* Reference cleanup on deletion (removes img tags, Gutenberg image blocks, featured image meta, and WooCommerce gallery references)

**Admin Interface**

Multi-tab interface with the following tabs: Dashboard, Unused Media, Duplicates, Optimizer, Unregistered, and Settings.

**WP-CLI Commands**

All commands are registered under the `wp media-cleanup` namespace:

* `wp media-cleanup scan` -- List unused attachments
* `wp media-cleanup delete --unused` -- Delete unused media
* `wp media-cleanup duplicates` -- Find duplicate files
* `wp media-cleanup optimize` -- Bulk optimize images
* `wp media-cleanup stats` -- Show media library statistics
* `wp media-cleanup unregistered` -- Find orphaned upload files

== Installation ==

1. Upload the `media-cleanup-scanner` directory to `wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Access the scanner from the **Media Cleanup** menu in the admin sidebar.

== Frequently Asked Questions ==

= Will this plugin delete my files without asking? =

No. By default, safe mode is enabled, which means the plugin will only suggest actions and never auto-delete. You must explicitly confirm any delete or trash operation. A dry-run mode is also available to preview changes before committing.

= Does it work with WooCommerce and ACF? =

Yes. The scanner checks WooCommerce product gallery meta, ACF image and gallery fields, and other common sources of media references.

= Can I undo a delete operation? =

If you used the trash action (not permanent delete), you can undo the last trash operation using the Undo button that appears after the action completes.

= Does it support WP-CLI? =

Yes. Six CLI commands are available under `wp media-cleanup`: scan, delete, duplicates, optimize, stats, and unregistered. Run `wp help media-cleanup` for full usage details.

= What image formats can be optimized? =

JPEG, PNG, and WebP. GIF files are skipped because they may be animated.

== Screenshots ==

1. Dashboard with media stats, disk usage, type breakdown chart, and monthly upload trends
2. Settings page with scheduled scans, auto-cleanup, safety mode, and duplicate detection threshold

== Changelog ==

= 3.0.0 =
* Refactored to namespaced architecture (Jestart\MediaCleanup).
* Added AJAX-driven admin interface with tabbed layout.
* Added broken media detection (missing files, missing thumbnails, zero-byte files, broken URLs).
* Separated AJAX handling into dedicated Ajax_Handler class.
* Added PSR-4 style autoloader.

= 2.1.0 =
* Added broken media detector.
* Added safe delete mode (trash instead of permanent delete).
* Added stats cache invalidation on attachment changes.

= 2.0.0 =
* Added WP-CLI commands (scan, delete, duplicates, optimize, stats, unregistered).
* Added duplicate detection (hash, size, filename, visual).
* Added smart merge for duplicates with reference rewriting.
* Added image optimization with quality presets, WebP conversion, EXIF stripping.
* Added scheduled scanning with email reports and auto-trash.
* Added whitelist/ignore list.
* Added undo support for trash operations.
* Added CSV export for unused media.
* Added retention policy settings.
* Deep scanning for WooCommerce galleries, ACF fields, customizer, shortcodes.

= 1.0.0 =
* Initial release.
* Unused media scanning with batched queries.
* Unregistered file detection.
* Trash and permanent delete support.
* Dry-run mode.
* Admin page under Media menu.

== Upgrade Notice ==

= 3.0.0 =
Major refactor with namespaced architecture, new tabbed admin UI, and broken media detection. Review your settings after upgrading.

= 2.0.0 =
Adds WP-CLI, duplicate detection, image optimization, scheduled scanning, and many new features.
