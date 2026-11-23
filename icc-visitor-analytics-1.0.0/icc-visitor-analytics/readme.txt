=== visitor analatics ===
Contributors: indiacybercafe
Tags: analytics, visitor-tracking, reports
Requires at least: 6.0
Requires PHP: 8.1
Stable tag: 1.0.7
License: GPLv2 or later

Privacy-conscious visitor analytics with new-session email notifications, daily reports and optional browser-authorized precise location.

= Version 1.0.1 =
* Fixed UTC database timestamp storage and WordPress-local display.
* Added optional browser geolocation collection (requires HTTPS and visitor permission).
* Added Google Maps links to visitor dashboard and new-visitor emails when coordinates are available.
* Fixed consent-disabled behavior so no consent popup is displayed and a stale decline choice does not block tracking.
* Added database schema upgrade for latitude and longitude.

= Notes =
Precise location is collected only when enabled by an administrator and granted by the visitor's browser. If permission is denied, unavailable, or the page is not served over HTTPS, the visit is recorded without coordinates. Browser location is not guaranteed to be exact in all environments.

= 1.0.2 =
* Added clickable page-view counts in visitor session tables.
* Added a clean session page-history modal with page URL, title and local visit time.
* Added capability and nonce protection to page-history requests.


= 1.0.3 =
* Moved Visitor Analytics under the shared ICC Plugins admin menu.
* Added Overview, All Visitors and Settings tabs inside the Visitor Analytics page.
* Kept analytics tracking, database tables, email reports, visitor pages and settings behavior unchanged.


= 1.0.4 =
* Captures the visitor device's Unix timestamp and IANA timezone in the browser.
* Stores visit timestamps in UTC and displays them in the visitor's own timezone, avoiding WordPress timezone offset mismatches.
* Applies the same visitor-local time to new-session emails, dashboard session times, page-history times and CSV exports.
* Replaced the IP address column with Visitor ID in visitor session tables.
* Removed the IP address from new visitor notification emails and CSV exports.
* Added a safe database upgrade for the visitor timezone field without deleting existing analytics data.


= 1.0.5 =
* Fixed LiteSpeed/WordPress page-cache tracking failures by removing the expiring WordPress nonce from public visitor tracking.
* Visitor tracking now works when cached pages are served for longer than the WordPress nonce lifetime.
* Retained POST-only requests, visitor/session UUID validation, same-site page URL validation and bot filtering.
* Kept nonce protection for authenticated admin-only AJAX actions such as session page-history requests.

= 1.0.6 =
* Added configurable session inactivity timeout (1-1440 minutes).
* New sessions and session notification emails now follow the configured timeout.
* Added Delete All Analytics action that clears analytics tables and resets numeric IDs while preserving plugin settings.
