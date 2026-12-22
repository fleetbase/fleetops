> v0.7.10 ~ "libphonenumber 9.0.46: earlier versions have a security advisory"

---
## Security

- **`giggsey/libphonenumber-for-php` is now `^9.0.46`.** Every earlier version, 8.x included, is affected by [GHSA-3cvc-gvcf-v335](https://github.com/giggsey/libphonenumber-for-php/security/advisories/GHSA-3cvc-gvcf-v335) (quadratic run time in `findNumbers()`, medium), so Composer refuses to install them and FleetOps 0.7.9 or earlier no longer resolves.
  - FleetOps' own use (`ParsePhone`) passes `PhoneNumberFormat` cases and works unchanged with libphonenumber 9, where they are enums.

---
## Upgrading

- No migrations and no new settings.
- Requires core-api `^2.0.14`, which takes the same libphonenumber version.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
