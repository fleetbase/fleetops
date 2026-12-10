> v0.7.5 ~ "Saving a driver from the Console"

---
## Fixed

- **Saving a driver from the Console no longer fails with `Column 'rating_count' cannot be null`.** The Console sent the driver's rating figures back as empty on every save, and the server wrote them. A driver's `rating_average` and `rating_count` are worked out from customers' ratings, so creating or updating a driver from the Console now leaves them alone. ([fleetbase/fleetbase#805](https://github.com/fleetbase/fleetbase/issues/805))

---
## Upgrading

- No migration and no new requirements.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
