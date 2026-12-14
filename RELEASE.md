> v0.7.6 ~ "A customer account security fix, extension tabs on every details view, and integrated vendor fixes"

---
## Security

- **A contact can no longer take over another organization's customer account** ([GHSA-mjqr-96pf-rrqc](https://github.com/fleetbase/fleetops/security/advisories/GHSA-mjqr-96pf-rrqc), high).
  - The console's contact endpoints drop `user_uuid` and `user` from the request before reading it.
  - A customer contact is linked only to a customer account that belongs to its organization or to none. The exception is an account whose holder has just signed in with it: the customer API's sign-in, code sign-in and sign-up.
  - Upgrade core-api to 2.0.9 as well: it fixes the root cause, controller hooks that changed a copy of their input.

---
## Fixed

- **Registered details tabs show on every details view.**
  - The vendor, issue, fuel report, service rate, inspection form, inspection submission and report details views now list the tabs registered for them (`fleet-ops:<resource>:details:tabs`), after their own tabs.
  - The tabs show in the routed details view and in the side panel. Reports have no side panel.
  - Each view has a `virtual` child route (`<details route>.virtual`) that renders a registered tab with `@resource`, the record under its own name (`@vendor`, `@fuelReport`, …) and `@params`, like the driver and order views.
  - The trailer, contact and customer details views get the `virtual` route too.
- **Fuel transactions** declare the filter params of registered columns, like the other index views.
- **Integrated vendors:**
  - An empty `webhook_url` keeps the derived `listeners/{provider}` URL instead of being cleared.
  - Deleting an integrated vendor no longer runs Lalamove's order cancellation, which failed with no order. The order-deletion callback is now `onOrderDeleted`, run when an order is deleted.
  - A cancelled Lalamove order is cancelled with Lalamove once, not twice.
  - Callbacks set the integrated vendor on the bridge instance, as `IntegratedVendor::api()` does.

---
## Upgrading

- No migrations and no new settings.
- Requires core-api `^2.0.6`. Install 2.0.9 with it for the full security fix.
- An integrated vendor provider's order-deletion callback is now `onOrderDeleted`. `onDeleted` was renamed.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
