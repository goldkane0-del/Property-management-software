# 0002: Money, exchange rates and dates

**Decision.** Money is an integer of minor units plus an ISO currency with 0, 2 or 3 decimals.
Exchange rates are decimal strings with a date and source. Moments are UTC instants; calendar dates
such as lease starts have no time zone.

**Why.** Floating point loses money, and a lease date must not move when viewed from another country.
