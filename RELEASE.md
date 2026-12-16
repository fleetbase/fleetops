> v0.7.8 ~ "Photo URLs fetched only from public addresses, and orders keep to your own drivers and vehicles"

---
## Security

- **Photo URLs no longer make the server fetch internal addresses** ([GHSA-mm7x-23j9-j243](https://github.com/fleetbase/fleetops/security/advisories/GHSA-mm7x-23j9-j243), high; core-api [GHSA-p9p7-573f-r9h8](https://github.com/fleetbase/core-api/security/advisories/GHSA-p9p7-573f-r9h8)).
  - A contact, driver or entity `photo` given as a URL was downloaded from any address, internal services and cloud metadata included, and the response could then be read back through `photo_url`.
  - The download happens in core-api, which fixes it in 2.0.10: only public http(s) addresses on ports 80 and 443, each redirect checked again (at most 3), a 10 MB cap, and only real images are stored.
  - Fleet-Ops now requires core-api `^2.0.10`.
- **An order can't be given another organization's driver or vehicle.**
  - Creating or updating an order in the console refuses a `driver_assigned_uuid` or `vehicle_assigned_uuid` from another organization, with a message to choose one of your own. Before, that driver was notified with the order's details.

---
## Upgrading

- No migrations and no new settings in Fleet-Ops.
- Requires core-api `^2.0.10`.
- Photo URLs that aren't images (SVG, PDF and others), URLs on ports other than 80 and 443, and chains of more than 3 redirects are now refused. core-api's `fleetbase.file_resolver` config can allow extra hosts or ports, or turn URL downloads off.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
