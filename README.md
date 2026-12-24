# wp-woo-pre-orders

Pre-orders for WooCommerce with a release date, message and quantity limit.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## Scope

- Pre-order availability with a release date and message, and a quantity limit.
- Payment taken upfront or on release.
- Orders stay marked as pre-orders until release.

## Contract

- A stable data model and a PHP API the importer writes into idempotently: an unchanged source causes zero
  writes.
- Usable on its own as a WooCommerce plugin, with an admin UI to view and edit its records.
- Requires WooCommerce; it does nothing until they are active.

## What it does

A product or variation set as a pre-order (on the Inventory tab, or in the variation's panel):

- can be bought while out of stock, up to its limit (units already on pre-orders count against it; a
  cancelled, refunded or failed order gives its units back);
- shows its message (with `{date}` replaced by the release date) instead of the stock text, and a
  "Pre-order" button;
- is paid at checkout, or on release: a pre-order paid on release has to be ordered on its own, and checkout
  takes no payment for it.

Orders holding pre-ordered items wait in the **Pre-ordered** status. When a product stops being a pre-order
(its release date passes, or it is turned off), each of its orders with nothing else to wait for moves on: a
paid one to processing (or completed, if nothing ships), one paid on release to pending payment, with
WooCommerce's invoice email asking the customer to pay. Releases run in Action Scheduler at each release date,
when such a product is saved, and in an hourly sweep. A pre-order set not to end on its release date stays a
pre-order until it is turned off.

## PHP API

```php
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WooPreOrders\Wp\PreOrders;

// Saves only when the settings differ from what the product has (returns whether it saved).
PreOrders::set($productId, new PreOrder(
    releaseDate: new DateTimeImmutable('2027-03-01T00:00:00Z'),
    message: 'Ships {date}',
    limit: 50,
    payment: Payment::Upfront,
    endsOnRelease: true,
));
PreOrders::set($productId, null);   // no longer a pre-order; its waiting orders are released

PreOrders::apply($product, $preOrder); // on the object, without saving (returns whether anything changed)
PreOrders::get($product);              // its own settings, or null
PreOrders::active($product);           // what the store enforces now: [settings, product carrying them] or null
PreOrders::ordered($product);          // units on pre-orders so far
```

`PreOrder` keeps the release date in UTC, refuses a limit below 1, and refuses payment on release without a
release date. The settings are product meta (`_wcpo_*`); a variation without its own follows its product.

## Status

Settings, storefront and cart rules, the Pre-ordered order status, the limit count and release are built, with
unit tests. It has not yet been run end to end on a real WooCommerce store.

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.
