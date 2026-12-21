# Carriers in Fleet-Ops

An order can go to a carrier (a courier such as Lalamove, or a parcel carrier such as DHL Express) instead of a
driver of your own. Fleet-Ops has no carrier of its own: carriers come with extensions that register a driver with
Fleetbase's carrier framework (`Fleetbase\Carriers`, in core-api). Without such an extension nothing about carriers
is shown, apart from the Carriers page saying so.

"Integrated vendors" and the built-in Lalamove integration are gone. Nothing is migrated from them.

## What a dispatcher sees

- **Connectivity → Carriers.** Bookings (with what was paid, the Service Quote and the margin), what waits for a
  yes, the accounts, and the overflow rules. Installed carriers are in the rail, with Connect.
- **New order → Send to a carrier.** A switch among the order's options. It opens every service of every account
  in a window beside the form; "Use" keeps the one that is picked. While a carrier is chosen the Facilitator field,
  "Offer to drivers nearby" and the driver are locked: the carrier carries it. The footer says "Create and book",
  and the carrier is booked when the order is created, at the price that was seen or less. If the price went up
  meanwhile nothing is booked and the dispatcher is told. Somebody who may connect carriers can do it from the
  same window ("Connect a carrier", or "Connect another carrier" under the prices): the account form opens over
  the order, the order is kept, and the prices are asked again once the account is connected.
- **Phone numbers.** A carrier's driver calls the pickup and the drop-off. A place with no phone number of its own
  answers on the organization's (else its owner's) at the pickup, and on the order's customer's at a drop-off.
- **Order sheet → Carrier.** Who has the order, the driver the carrier sent, the carrier's own tracking page, what
  the carrier said so far; ask again, cancel, or send an order nobody has yet.
- **Orders table → More → Send to a carrier.** The same window as the order sheet's, for a selection: the order on
  top, the prices under it, one order after another. Orders with a driver, or that are over, are left out. Nothing
  is spent before Book; a price that went up is shown and booked only on another yes.
- **Live map.** The drivers carriers sent, with the carrier's name beside them.

## Rules of the booking layer

- **Nothing is booked twice.** A booking row is written before the carrier is called, under a reference that stays
  the same (`FO-<order>-<n>`). A call that got no answer is looked up at the carrier before anything is sent again,
  and given up after ten minutes.
- **Nothing is spent unseen.** A rate can only be booked as the quotes gave it (it is signed), or at today's price
  when that is not above what somebody saw.
- **The carrier's words are kept.** What a carrier reports is stored on the booking and written to the order's
  activity.

A delivered booking completes the order; a booking the carrier cancelled or returned puts the order back to waiting
for a driver. Cancelling or deleting the order calls the booking off at the carrier.

## The customer's price

Each account has, for Fleet-Ops, a markup: a percentage on top of the carrier's price, and a least amount to add.
The order's Service Quote is the carrier's price plus that; both lines are on the quote (`CARRIER`, `MARKUP`).

## Overflow rules

A rule sends orders nobody of your own took to a carrier. An order first waits for your own drivers for as long as
the rule says. The rule then asks its carrier accounts and picks the cheapest, the fastest, or the first that can.
A price within the rule's limit and its day's budget is booked at once; anything else becomes a proposal that a
dispatcher books or skips. A rule's hours are the organization's time zone. An order no carrier could take is
looked at again after ten minutes, three times, and then says so in its activity.

## Server

| | |
| --- | --- |
| Logic | `Support\CarrierDispatch`, `Support\CarrierOverflow` |
| Models | `CarrierBooking` (`carrier_bookings`), `CarrierRule` (`carrier_rules`); accounts are core's `CarrierAccount` |
| Endpoints | `int/v1/carriers/...` (`CarrierController`) |
| Commands | `fleetops:follow-carrier-bookings`, `fleetops:overflow-to-carriers`, both every minute |
| Permissions | `fleet-ops list|view|create|update|delete carrier`, `fleet-ops book-with carrier` |
| Migrations | `2026_12_21_000100_create_carrier_bookings_table`, `…000110_drop_integrated_vendors`, `…000120_create_carrier_rules_table` |

Carriers that send updates call core's webhook address; Fleet-Ops listens for its own bookings
(`Carriers::listen('fleet-ops', …)`). Carriers that do not are asked by the follow-up command.
