# Release Notes for Rumbo Maps

## 1.0.1 - 2026-12-26

Tested with Maps 5.2.0.

### Added
- Three address parts in Twig, GraphQL and the editor: `name`, `address2` and `stateCode`.
- The move report now names the plugin settings that work differently in Rumbo: map tiles, the address service and your own Nominatim address.

### Fixed
- Locations saved with Maps 5.2 keep their street, name, second address line, state code and country code. If you already moved with 1.0.0, those locations show them again after updating, unless you have saved the entry since.
- The move report counts the country codes that can't be kept, because they aren't two letters and there's no country name to work them out from.
- A location search with an endless radius, such as `1e999` in the page address, no longer breaks the page.

## 1.0.0 - 2026-11-13

### Added
- Location field with address search, a draggable pin and address parts, working in Matrix and slideouts.
- Maps for one location or many, on OpenFreeMap with no API key, or Google, Mapbox, MapTiler, HERE and Apple with your own key.
- Move from Maps by Ether Creative: every location and field setting in one go, with a dry run, a report and a template check.
- The old Maps Twig values keep working in Lite. Distance queries, `orderBy('distance')`, `.embed()`, `.img()` and `craft.maps.*` keep working in Pro.
- Pro: a store finder with search, "near me", filters and a list, rendered on the server and updated without page reloads.
- Pro: distance search on element queries and GraphQL, on MySQL, MariaDB and PostgreSQL.
- Pro: search insights, with no personal data.
- Privacy mode that loads maps only after consent, with snippets for Cookiebot, CookieYes and Klaro.
- English and Spanish.
