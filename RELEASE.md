> v0.8.1 ~ "Arrival times without traffic data, finished pickups, and orders the scheduler and Orchestrator left out"

---
## Fixed

- **Arrival times for every stop, with any routing engine.** Only Google reports traffic, and without it each stop's arrival time was empty or counted no driving. The plain driving time is now used, so stops have their times and late orders are flagged on the board and the tracking page.
- **A pickup is done once the driver has left it.** On orders with one pickup and one drop-off the pickup never counted as completed, so tracking kept heading to it and never checked the drop-off for lateness.
- **Tracking page**: an order on its way without an arrival time no longer says "We'll let you know when it's on its way". It shows the delivery window when there is one.
- **Order details on the map**: when a route cannot be worked out, a message says so and the stops are still drawn. The classic order form says it too.
- **Scheduler**
  - Every open order is shown. Orders whose order type has its own statuses, or that had started, were left out.
  - Scheduled orders without a driver have an **Unassigned** lane, first in the calendar, to drag onto a driver. A driver is taken off an order in the order itself.
- **Orchestrator**: a chosen day is the day in the organization's time zone. It was a UTC day, so orders early or late in the day fell into the day before or after. This includes the public API's `orchestrator/run`.

---
## Upgrading

- No migrations and no new settings.
- The Orchestrator reads the organization's time zone, and the application's when none is set.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
