=== ICC Visitor Analytics ===
Contributors: indiacybercafe
Tags: analytics, visitor-tracking, reports
Requires at least: 6.0
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later

Privacy-conscious visitor analytics with new-session email notifications, daily reports and optional browser-authorized precise location.

== Installation ==
Upload and activate ICC Visitor Analytics. It bundles the shared ICC registry helper and can create the ICC PLUGINS parent menu when ICC Utility Tools is inactive. No separate Core plugin is required.

== Registry integration ==
Visitor Analytics registers through `icc_plugins_registry_register_v1()` with permanent ID `visitor-analytics`, sequence 3, and menu slug `iccva`. Existing dashboard, email and redirect links using `admin.php?page=iccva` remain unchanged. The All Visitors and Settings internal pages remain available at their existing `iccva-visitors` and `iccva-settings` slugs.

The bundled `icc-plugins-registry.php` is compatible with the copy in ICC Utility Tools. Include guards ensure only one shared registry manager is initialized when both plugins are active.

= Notes =
Precise location is collected only when enabled by an administrator and granted by the visitor's browser. If permission is denied, unavailable, or the page is not served over HTTPS, the visit is recorded without coordinates. Browser location is not guaranteed to be exact in all environments.

== Version 1.0.0 ==
* Register the existing Overview dashboard through the shared ICC registry without changing the `iccva` URL.
* Preserve All Visitors and Settings internal pages, tracking, sessions, page history, AJAX security, emails, reports, CSV export, retention, settings, and analytics tables.
* Keep existing analytics data and schema version 1.0.7 independently of the plugin release version, preventing historical timestamp migrations from running again.
