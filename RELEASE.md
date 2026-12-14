> v0.7.7 ~ "VROOM orchestration works with Fleetbase Hosted Routing"

---
## Fixed

- **VROOM orchestration uses Fleetbase Hosted Routing's key.** An install registered for hosted routing (the first-admin onboarding choice, Gantry, or `php artisan routing:register`) and with no VROOM key now solves on the hosted VROOM service.
  - With no VROOM host configured, the VROOM engine and the manifest optimizer use `https://vroom.routing.fleetbase.io`, as the fleetbase/vroom extension does. A host in the VROOM settings, `vroom.base_uri` or `VROOM_HOST` still wins.
  - With no VROOM key (organization or system `vroom` setting, `VROOM_API_KEY`), the hosted service gets the install's hosted routing key from the system `valhalla` setting. That key is sent only to a `routing.fleetbase.io` host, and only when it is the hosted service's key, never one for the admin's own Valhalla server.
  - With no endpoint mode set, it is `binary` for the hosted service and `saas` for any other host.
- **No more TypeError when the endpoint mode is unset.** With the fleetbase/vroom extension installed and `VROOM_ENDPOINT_MODE` unset, `vroom.endpoint_mode` is null and the engine failed with a TypeError. It now falls back to `binary` or `saas` as above.

---
## Upgrading

- No migrations and no new settings.
- Requires core-api `^2.0.6`.
- The allocation engine still defaults to `greedy`. Choose VROOM in Orchestrator Settings to use it.
