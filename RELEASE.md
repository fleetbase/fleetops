> v0.8.2 ~ "Fleet-Ops on phones, and leaving the scheduler no longer crashes"

---
## Fixed

- **Leaving the scheduler could crash the next page.** The scheduler now closes the socket channels it opened, including any still opening when the page is left.
- **Fleet-Ops fits phones.**
  - Order config and the scheduler put their list above the main area instead of beside it.
  - The headers and buttons of the Orchestrator and record sheets wrap.
  - The live trip bar on the map no longer covers the corner of the order sheet.
  - The new order and order pages no longer push panels off the screen.
- The order failed notification's title no longer reads "delivery has has failed".
- `vehicle:replay-locations` no longer uses exception classes that `phrity/websocket` 3 removed. Its error line is now always `✗ Error for event …`.

---
## New

- **Email previews.** Registers this extension's emails with the new previews in System admin › Messaging: when each is sent, who gets it, and sample data to show it with. Needs core-api 2.1.2; on an older one it does nothing.

---
## Upgrading

- No migrations and no new settings.
- Take it together with core-api 2.1.2, which can be installed again, and `@fleetbase/ember-ui` 0.5.1 for the rest of the phone layout.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
