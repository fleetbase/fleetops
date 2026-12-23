# Dispatch workspace: server API (track D1)

Server changes that let a dispatcher plan a day, review it, publish it and
manage the routes once they are running. In the console a Manifest is called a
**Route**; this note uses "manifest" for the record and "route" for what a
driver drives.

All internal endpoints are under `/int/v1/fleet-ops/`. Dates are `Y-m-d` and
are checked strictly (`2026-02-30` and `tomorrow` are refused with 422). Times
(`publish_at`) are ISO 8601.

## Manifest lifecycle

```
draft ─publish─▶ published ─driver opens it / goes online─▶ active ─works a stop─▶ in_progress ─last stop done─▶ completed
  └────────────── cancelled (any status before completed) ◀──────────────────────────────────────────────┘
```

| Status | Meaning | Driver sees it |
| --- | --- | --- |
| `draft` | An Orchestrator plan not yet released; dispatcher only | No |
| `published` | Released to the driver; `published_at` set. Routes `ManifestBuilder` makes from a driver's own assignments start here | Yes |
| `active` | The driver went online or opened it | Yes |
| `in_progress` | The driver arrived at, completed or skipped a stop | Yes |
| `completed` | Every stop completed or skipped | Yes |
| `cancelled` | Called off | Only if it had been published |

`active` and `in_progress` are the route-optimisation statuses from `main`
(`ManifestBuilder::activate`, `Manifest::markStarted`); they now start from
`published`, and a draft is never activated or started by the driver.

New columns on `manifests`: `published_at`, `publish_at` (a publish booked for
later). Migration `2026_11_27_000001_add_dispatch_workspace_lifecycle`.

**Existing drafts.** Routes `ManifestBuilder` made from a driver's own
assignments (`meta.origin = auto`) were the driver's working routes, so the
migration publishes them (`published_at` = when they were made). Any other
draft is an Orchestrator commit and stays a draft: drivers no longer see it
until a dispatcher publishes it. There is no record of which of those a
dispatcher meant a driver to run, so the migration does not guess.

### Driver (Navigator) endpoints

`GET /v1/drivers/{id}/manifests`, `GET /v1/manifests/{id}` and the other
`/v1/manifests/…` and `/v1/manifest-stops/…` endpoints, called with a
driver's own token (Navigator), see only manifests a driver may see (table
above): a draft answers 404, as if it did not exist. The organisation's own
API key (dispatch, integrations, the `/v1/orchestrator/commit` that made the
draft) sees every status.

### Publish

`POST manifests/{id}/publish` — body `{ publish_at? }`.
Without `publish_at`, or with a time already past, it publishes now. With a
future time it stores `publish_at` and queues `PublishScheduledManifest` for
that time; booking again replaces the time (the earlier job does nothing).
200 `{ manifest }`; 422 when the manifest is not a draft.

`POST manifests/publish` — body `{ ids?: [public ids], scheduled_date?, publish_at? }`.
With `ids`, those manifests; otherwise every draft of `scheduled_date`.
200 `{ published: [ids], scheduled: [ids], skipped: [{ id, status }] }`.

Publishing tells the driver:
- a `status` history row (draft → published), which sends the route's `manifest.changed` (`ManifestBroadcasts`, from `main`)
- push `manifest_published` (`{ type, id, scheduled_date }`) — `Notifications\ManifestPublished`
- the per-order `order.driver_assigned` notices older Navigator builds load orders from (queued, `NotifyBulkAssignedDriver`)

A draft's `manifest.changed` goes to the company channel only, never to the
driver's channels.

## Orchestrator

### `POST orchestrator/run`

New and changed request fields:

| Field | |
| --- | --- |
| `order_ids` | Plan these orders. |
| `scheduled_date` | Without `order_ids`: plan the orders whose `scheduled_at` is on this day. |
| `order_statuses` | Now honoured: any of `created`, `dispatched`, `started` (all three when omitted). Anything else is 422. |

One of `order_ids` or `scheduled_date` is required (422 otherwise). A run no
longer falls back to every unassigned order on every date.

New response fields:

```json
{
  "assignments": [...], "unassigned": ["order_x"], "summary": {...},
  "unassigned_reasons": { "order_x": { "reason": "no_available_vehicle", "message": "No vehicle was available for this order." } },
  "plan_run_id": "plan_...",
  "scheduled_date": "2026-11-28"
}
```

`unassigned_reasons` has an entry for every id in `unassigned` (an empty map is
`{}`). Codes: `no_available_vehicle`, `no_available_driver`,
`no_matching_driver`, `no_vehicle_assigned`, `capacity_exceeded`,
`missing_required_skills`, `max_tasks_exceeded`, `not_feasible`,
`invalid_order` (the message says what is missing), `not_placed`. An order an
engine did not explain gets that engine's usual cause. See
`Orchestration\Support\UnassignedReasons`.

Each run is stored in `orchestration_runs` (scope, mode, engine, assignments,
unassigned, reasons, summary, `committed_at`). The driver-assignment engine
now reports unplaced **orders** (it used to list vehicle ids) with reasons.

### `POST orchestrator/commit`

New request fields:

| Field | |
| --- | --- |
| `scheduled_date` | The day the routes are for (today when omitted). Manifests are dated by it, and each order's `scheduled_at` moves to that day, keeping its time of day; an order with no time takes its planned arrival when that is on the day, else the start of the day. |
| `plan_run_id` | Marks that run committed. |
| `publish` | `true` publishes the new routes at once. |
| `publish_at` | Books the publish for that time instead. |

One manifest per driver-day (from `main`): a driver who already has an open
route that day gets the plan on it, its stops replaced for the committed
orders; otherwise a draft is made. Orders committed onto a draft are saved
without telling the driver; they hear about them when it is published. An
order that changes driver leaves its old route through the manifest order
observer, so a re-plan never leaves an order on two drivers' routes.

New response fields: `scheduled_date`, `published` (ids published by this
call), `scheduled` (ids booked). A plan that lands on a route the driver
already sees is live at once and is in neither list.

The current Orchestrator workbench sends `publish: true`, so its routes keep
reaching drivers as soon as they are committed.

### `POST orchestrator/import-orders`

Request: `rows`, plus `validate_only` (check, create nothing) and
`import_batch_id` (join an earlier batch when re-submitting fixed rows; a new
uuid otherwise).

Response:

```json
{
  "import_batch_id": "…",
  "validate_only": false,
  "rows": [
    { "row": 3, "status": "created", "order_id": "order_…" },
    { "row": 4, "status": "failed", "reason": "priority must be a whole number.", "errors": { "priority": "…" } },
    { "row": 5, "status": "valid" }
  ],
  "summary": { "created": 1, "failed": 1, "valid": 0 },
  "created": ["order_…"],
  "failed": [{ "row": 4, "error": "…" }]
}
```

`row` is the row's `_rowIndex`, or its position in `rows`. Every row gets an
outcome, in the order sent. Rows of one multi-waypoint order (same
`order_ref`) share an outcome: one bad row fails the whole order, and the
others say "Another row of this order is invalid." Checked: a drop-off
(street, or coordinates), `order_type`, dates (`scheduled_at`,
`time_window_start/end`), whole numbers (`priority`, `parcels`), numbers
(weights, volume, COD, entity values), coordinate ranges, and
`customer_type` / `facilitator_type`. A row with drop-off coordinates and no
street now gets its drop-off (it used to be dropped silently).

Created orders carry `meta.imported_via_orchestrator: true` and
`meta.import_batch_id`. `created` and `failed` are kept for older clients.

## Reassignment

The stops themselves are `main`'s `ManifestBuilder`: an order saved with a new
driver or a new day has its stops still to do taken off the old route (which
closes up) and its points (pickup, waypoints, drop-off) put on the new
driver's route for the order's day, made when there is none. Each change is
written to the route's history, which sends `manifest.changed`. The order
observer sends `order.driver_unassigned` to the driver who lost the order and
`order.driver_assigned` to the one who got it.

`Support\Dispatch\RouteReassignment` is the console's way in. On top of the
builder it:
- moves the order's vehicle with it (the route's, else the new driver's);
- with `date`, moves the order and its stops to the driver's route for that day;
- with `manifest`, puts the stops on that route even when it is not the
  driver's first open route of the day, and with `position` at an index among
  the stops still to do, never ahead of stops locked at the head;
- points `orders.manifest_uuid` at the route the stops are on (the builder
  only sets it when it was empty).

Finished stops stay on the route they were driven on.

| Entry point | Behaviour |
| --- | --- |
| `PUT orders/{id}` (order detail) | The manifest order observer from `main` moves the stops on save. |
| `PATCH orders/bulk-assign-driver` | Each order goes through the service (silently; the bulk job still sends the new driver's notices). This path used to write the column directly, so routes did not follow. Orders already with that driver are skipped. |
| `PATCH orders/schedule` (Scheduler drag) | A new driver, or a new day for a routed order, goes through the service; a time change on the same day stays a quiet save. |
| `orchestrator/commit` (plan overrides) | Main's commit replaces the orders' stops on the day's route; the observer takes them off another driver's. |

The public `v1` order update follows routes through the same observer.

## Insert into a route

`POST manifests/{id}/orders` — body `{ order: public id or uuid, position?: int >= 0, after_stop_id?: stop public id }`.
Puts the order on the route: it takes the route's driver, vehicle and day,
leaves any other route, and its stops still to do go to `position`.
Positions count the stops still to do (0 = next), the same way `main`'s
`POST manifests/{id}/stops` places a stop of no order (that path stays
`main`'s). A position ahead of the stops locked at the head of the route moves
to just after them. Without `position` or `after_stop_id` the order goes to
its best fit (below), or the end when it has no coordinates.
200 `{ manifest, order, position }`; 422 for a completed or cancelled route, a
completed or canceled order, a bad position or an `after_stop_id` not on the
route.

`GET manifests/best-fit?order={id}&scheduled_date=` — the cheapest insertion
on each driver's open route that day (default: the order's scheduled day, then
today), one entry per driver, on-time routes first, then by drive time added:

```json
{ "order": "order_…", "scheduled_date": "2026-11-28", "candidates": [
  { "manifest_id": "manifest_…", "driver_id": "driver_…", "driver_name": "…", "vehicle_id": "vehicle_…",
    "status": "in_progress", "position": 3, "after_stop_id": "mstop_…",
    "added_duration_s": 140, "added_distance_m": 1250, "added_late_s": 0,
    "extra_km": 1.25, "extra_minutes": 2.3, "measured": "road", "stop_count": 12 }
] }
```

Each route is priced by `main`'s `ManifestStops::fit` on the organisation's
road matrix (`measured: straight_line` when it has none), with locks and
time windows respected. The order is priced at its drop-off. `position` can
be sent straight to `manifests/{id}/orders`. 422 when the order has no
drop-off coordinates.

## Permissions

| Endpoint | Permission |
| --- | --- |
| `manifests/{id}/publish`, `manifests/publish` | `fleet-ops dispatch order` |
| `manifests/{id}/orders` | `fleet-ops assign-driver-for order` |
| `manifests/best-fit` | `fleet-ops list order` |
