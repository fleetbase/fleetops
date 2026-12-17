> v0.7.9 ~ "Customers can follow their assigned driver live"

---
## Changed

- **Customers can follow their assigned driver live.** With realtime authentication on, a customer's socket token may now subscribe to `driver.<id>` (and `driverAssigned.<id>`) while that driver is assigned to one of the customer's active orders, directly or through one of the order's payload entities.
  - Access ends when the order is completed or canceled. A customer never gets the channel of a driver who isn't on one of their active orders.
  - The customer already sees this driver's name, photo and phone number on the order and can chat with and call them, so the channel shows them nothing new beyond the live position.
  - Before, customers followed only the order and its vehicle, and a customer app subscribing to the driver's channel was refused.

---
## Upgrading

- No migrations and no new settings.
- Requires core-api `^2.0.10`.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
