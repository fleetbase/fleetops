> v0.8.0 ~ "Fleet-Ops in the window UI: new order form and details, carriers, hover cards and route planning"

---
## New

**Fleet-Ops in the window UI.** The live map is the backdrop of every workspace and the Orders map is each workspace's home tab. Pages open as windows over it, records as sheets with a section rail, and lists use the console's shared table.
- **Map controls.** A control column toggles Active orders (grouped All, Late, Unassigned, En route), Scope (a bottom sheet with Routes, Orders and more, with counts, filters and search) and Layers.
- **Hover cards.** Pointing at a driver, vehicle or place names it; a click, or resting on it for a second, opens its card: speed, heading or how long it has stood still, the age of the position, its order and actions. Every marker on an operator's map uses the new labels and cards: stops, past positions, zones, service areas and route lines.
- **Map style.** In Layers each user picks the map's theme (auto, light, dark), its provider (Leaflet, or Google Maps when the company has a key) and its Leaflet tiles. In settings the company chooses a theme and a tile style (OpenStreetMap, recoloured when dark; Stadia Maps or MapTiler with its own keys; or a custom URL). Every map follows the theme.
- **Locate from a window.** Locating a driver, vehicle, place or trailer moves the map so the record lands in the widest stretch the windows leave in view.
- **Places** pick their marker: a tile or a badge, in any colour, with an icon for their type.
- **Live operations** is back in the Fleet-Ops menu: fleets, drivers and vehicles with who is online. Record counts for every page come from one cached request.

**New order form.** One sheet beside the live map with the route drawn on it and a section index that says what is done or missing.
- Fly-outs beside the sheet for each stop, items, chat, activity, proof and the Service Quote; stops keep their time window, time at stop, proof, note and customer.
- One customer for the whole order or one per stop. A customer, facilitator or place is made beside the order, from the input when nothing matches; a new place shows its pin on the map.
- Assign a driver, vehicle or facilitator beside the order, with drive time, load, hours and what does not fit; offer to nearby drivers from there. Driver cards show vehicle, skills and when they are free.
- Copy from another order, a priority scale, vehicle types to choose from, and metadata and files as tables.
- **Edit a whole order** in the same form: what changed and what it was, undo one change at a time, one save. Status locks say why; a finished order can be read, corrected or duplicated.
- Order types with a presentation profile are created and edited in their own profile form, which can leave sections out of a new order.

**Order details.** The order as a story beside its facts: route progress along the top, the timeline with comments and proofs next to their stops, people, service rate and custom fields.
- Edit the route where its stops are listed, with the map and every time following, and a better stop order offered when there is one.
- Update activity for any stop, at an earlier time, with proof, as a failed attempt; correct a finished order.
- Proof stop by stop (added later with who and when), labels for every stop and item in one file, codes on labels for items without a tracking number.
- Comments redesigned (customers see their own comments and replies to them) and messages on an order with the customer, the driver and everyone.
- The order menu has Edit route, Optimize route, Reassign driver, Ping app and Copy tracking link.

**Manifests and routes.**
- Add an order to a driver's manifest from its sheet: every open manifest of the day with the detour it costs and the old and new times, or a new draft.
- Manifests go draft → published → active → completed, and can be published now or at a booked time. Drivers only receive published routes.
- One reassignment moves an order's unfinished stops between routes and tells both drivers; orders can be inserted into a route at a position, with a best-fit suggestion per driver.
- **Routes** page on the live map with a rail of the day's routes, the chosen route in a sheet, any day, and the route's driver moving live in the route's colour.

**Orchestrator.** A window over the map with numbered steps (Pool, Resources, Plan, Review, Commit).
- The pool loads by day, with a To fix tab and imports grouped by batch. Spreadsheet import is checked row by row on the server before anything is created.
- Resources show capacity, skills, shift and home hub. Plans can do all pickups first and start at a vehicle's home hub; the greedy planner places several orders per vehicle and says why each unplaced order did not fit.
- Plans list their figures and drivers; review has a board, and the plan reads clearly on the map with numbered drop-offs.

**Carriers.** Built on core-api's carrier framework; carriers themselves come from extensions.
- A new order goes to a carrier from a switch among its options, with prices from every connected account in a window beside the form. The facilitator, the driver offer and the driver are locked while a carrier has the order.
- Book at the carrier's own price; a price that went up is asked about again. The booking sits in the order's Assigned to with its reference, driver and live status (checked every 30 s while the sheet is open). Drivers sent by a carrier appear on the live map.
- **Overflow rules** send orders nobody took to a carrier: within the rule's limit and the day's budget they are booked, above it they wait for a dispatcher's yes or no.
- A **Carriers** page lists bookings, what waits for approval, accounts and overflow rules. Accounts can be connected from the new order's carrier window.
- The orders table has a Carrier column and Send to a carrier in each row's menu.

**Scheduler** in a window with Orders and Fleet schedule views; an order opens as a schedule sheet with the day's load and warnings. All dates follow the user's chosen time zone, and hours read 00–23.

**More.**
- **Customers** is its own page beside Contacts, and customers and contacts have redesigned details and forms with Orders tabs.
- **Dashboard** with a KPI strip, needs attention, orders by status, today's schedule and activity, following Today / Week / Month.
- **Onboarding for new organizations**: a welcome card, a first-delivery walkthrough (with back steps), a set-up list, and an optional **sample fleet** that drives around one depot. Settings › Sample data adds or removes it.
- **Geocoding**: System admin chooses the geocoder (extensions can add providers), and an organization can use its own when allowed.
- **Events**: `OrderRunningLate` and `OrderDriverApproaching` fire once per order (and stop), and imported orders are marked with their batch.
- **System admin**: Fleet-Ops joins its groups: the Navigator app under Platform, and maps, routing, the tracking page and telematics as sections of rows.
- **Telematics**: connecting a provider is a sheet with a stepper; Samsara syncs positions, accepts both webhook formats and alerts, checks its signature and reaches the EU region.
- Service areas and zones have a ⋯ menu to edit, reshape, add a zone or delete, and draw again on Google Maps.
- Grids for drivers, vehicles, trailers, vendors, parts and equipment keep the table's views and filters; devices, schedules, connectivity events, payments and vehicle papers move to sheets and settings pages.

---
## Faster

- Lists, the live map and the order window ask for much less; a record opened from its list shows at once and refreshes in the background.
- Live endpoints cache their answers per company and invalidate by version; metrics are cached for a minute.
- The drivers list loads what it shows in one go and counts orders in SQL.
- The backdrop map loads once; routing engines, JointJS and the Excel reader download when first used; the tracking page no longer loads a whole icon pack.

---
## Fixed

- Typed names, addresses and other text can no longer reach the live map as markup.
- Money: every amount is kept in minor units (items' declared value, price and sale price, spreadsheet imports where "30" had become 30 cents), and currencies without decimals (JPY, KRW, MNT) are whole units.
- Stops keep their time window, time at stop, proof, note and customer when an order is created.
- Order dispatched and canceled events run as queued jobs that reload the order.
- A plan for chosen drivers uses only their vehicles; the greedy planner honours balance workload; Postal Code columns are no longer imported as cash on delivery.
- An open order's driver is drawn large enough to see; the map's Layers switches work on Google Maps; Google's dark style no longer draws seams along tile edges.
- Cancelling a new service area or zone leaves nothing behind; an extension's tabs and settings pages open again.
- Many layout fixes for sheets, windows, the scheduler and the dark theme.

---
## Upgrading

- **Run the migrations** (`php artisan migrate`):
  - `add_dispatch_workspace_lifecycle` — manifest status, publishing and the plan run records
  - `add_home_place_uuid_to_vehicles_table` — a vehicle's home hub
  - `add_manifest_ids_to_orchestration_runs_table`
  - `create_carrier_bookings_table` and `create_carrier_rules_table` — carrier bookings and overflow rules
  - `drop_integrated_vendors` — **integrated vendors are removed** in favour of carriers. Nothing migrates; the built-in Lalamove integration is now the Lalamove carrier extension.
- **Removed**: Radar, the Maintenance Hub and the Settings Hub. Their section indexes open the section's first page; a part's low-stock threshold moves onto the part.
- **Drivers only receive published routes.** The migration publishes the routes built from a driver's own assignments; other existing drafts (Orchestrator commits) stay drafts, hidden from drivers until a dispatcher publishes them.
- **New settings**: the company's map theme, tile style and Stadia Maps / MapTiler keys; the organization geocoder (when System admin allows it); sample data. New permissions (`carrier`: see, list, view, book-with; `geocoder-settings`) replace `integrated-vendor` and are installed by `php artisan fleetbase:create-permissions`, which deploys already run.
- The sample fleet moves with `fleetops:move-sample-fleet`, scheduled every minute.
- **Requires** fleetbase/core-api **^2.1.0** (the carrier framework), `@fleetbase/ember-core` and `@fleetbase/ember-ui` **^0.5.0**, and console **>=0.10.0**.
- API changes for dispatch (plan runs, manifests, reassignment, import) are listed in `docs/DISPATCH_WORKSPACE_API.md`; the carrier contract in `docs/CARRIERS.md`.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
