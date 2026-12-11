# Changelog

## 1.4.8

### Added

- `POST /V1/violet/orders/:orderId/comments` adds a private comment to an order and leaves the order's status and state alone. **It first ships in 1.4.8.** An extension that reports an older `plugin_version` (`GET /V1/violet/configuration/`) does not have it.
  - Body: `{"comment": "Duties: 12.34 EUR", "entityName": "violet_duties"}`. `entityName` tags the comment: at most 32 characters, and not one of Magento's own names (`order`, `invoice`, `shipment`, `creditmemo`). `entity_name` is accepted too.
  - Response: `true` when the comment was added. `false` when the order already has a comment with that entity name; nothing is added, so a retry or a resent order cannot add a second one. A retry that arrives while the first request is still running waits for it. An unknown order id answers 404, and a missing, empty or over-long `comment` or `entityName` answers 400.
  - The comment is private: it is not shown on the storefront, and no email goes to the shopper or to the store's order-comment copy-to list. It takes the order's own status at that moment. Only the comment is saved, never the order, so the order's status, state, totals and everything else stay exactly as they were, on every Magento version the extension supports.
  - Access: the same resource as Magento's own comment route, `Magento_Sales::comment` (Sales > Operations > Orders > Actions > Comment). The integration the extension creates (Violet > Manage API User) has every resource and can use it. An integration someone set up by hand needs that resource ticked.
  - Why not Magento's `POST /V1/orders/:id/comments`: before 2.4.7 it writes the comment's status onto the order, and a comment with no status sets the order's status to null (Magento AC-1342, fixed in 2.4.7 and not backported), which drops the order from the admin order grid. It also emails the store's order-comment copy-to list. And saving the whole order to add a comment, as Magento's admin does, runs Magento's order state handler, which in tests on 2.4.6-p15 and 2.4.9 moved a complete order with nothing paid to closed, and a fully shipped order still in processing to complete.

### Changed

- `plugin_version` in `GET /V1/violet/configuration/` now reads `1.4.8`. That is how to tell from outside whether a store has the endpoint above: 1.4.8 or later.

### Upgrading

No database or configuration changes: the module version moves and nothing else. `bin/magento setup:upgrade` is still needed, because `setup_version` follows the module version and Magento reports "the database needs upgrading" until it runs. The new route needs the cache flushed and, in production mode, the code compiled.

With Composer, the usual install:

```
composer require violetio/magento2:1.4.8
bin/magento setup:upgrade
bin/magento setup:di:compile      # production mode only
bin/magento cache:flush
```

With a manual install, replace `app/code/Violet/VioletConnect` with the 1.4.8 files from the GitHub release, then run the three `bin/magento` commands above.

Then check: `GET /rest/V1/violet/configuration/` with Violet's token returns `"plugin_version": "1.4.8"`.

Coming from 1.4.5 or earlier, this upgrade also brings in the 1.4.6 security changes and the 1.4.7 shipping-tax, item-price and payment-label changes below. Read those sections first.

## 1.4.7

### Fixed

- Shipping on Violet orders is now taxed the way Magento taxes its own shipping rates. When the shipping price Violet sends through the guest-cart shipping-information route is Magento's own quote for the selected method (its rate price, or its price including tax for that address, in the store's display or base currency), Magento's rate is used as it is. Any other price becomes the selected rate's price, in the store's shipping-price basis, every time Magento builds the cart's rates, so later coupon or cart changes and cart rules that discount shipping keep it. If the cart then goes through Magento's own shipping-information route, or is given another payment method through Magento's payment or place-order routes, Violet's price, including one stored by `POST /V1/violet/guest-carts`, is dropped and Magento's own rate applies. Either way Magento splits shipping into excluding and including tax, applies the store's shipping tax class and the destination's rates, and computes the order totals itself. Previously the price was copied into both the excluding- and including-tax fields when the order was placed, so stores that charge VAT on shipping recorded no VAT on shipping. On stores that tax shipping, shipping tax and shipping discounts were also calculated on Magento's own rate rather than on Violet's price, and the grand total counted the shipping tax on top. The guest-cart totals route now returns the same Magento-calculated figures.
- Item prices on stores whose catalog prices include tax. The billing-address and shipping-information routes each copied every item's tax-exclusive price into a custom price, which Magento then read as tax-inclusive, so a £35.00 item was recorded at £24.31. They no longer touch item prices. Items added from the catalog keep Magento's own pricing.
- Prices Violet sets for custom items (the Violet cart-items route and `POST /V1/violet/guest-carts`) are stored as Magento custom prices when the item is added, converted into the cart's display currency on stores that display another currency than their base. Before, a custom item reverted to its catalog price if another item was added after it.

### Added

- The label of Violet's payment method can now be set per store view, as well as at default and website scope: Stores > Configuration > Sales > Payment Methods > Other Payment Methods > Violet > Title. Each order shows the label set for its store view in the admin order and shipment views, PDFs, and order and shipment emails. The order grid's Payment Method column (hidden by default) shows a single label for all store views. With no value set it stays "Violet". Magento reads the label when a page or email is produced, so orders placed earlier show the current label too (the storefront's GraphQL order history shows the label the order was placed with).

### Changed

- Supports PHP 8.4. Three parameters are now explicitly nullable (`placeOrder`'s `$paymentMethod` in the guest-cart repository and its interface, and the payment method's `isAvailable()`). PHP 8.4 deprecates implicitly nullable parameters, and Magento's error handler turns that into a fatal error, so 1.4.6 and earlier fail on 8.4. `composer.json` now allows PHP 8.4.
- The `sales_order_place_before` observer logs failures with the quote id, order increment id and exception class and location, instead of the exception message.
- `POST /V1/violet/orders` and `POST /V1/violet/guest-carts` still apply the shipping price and tax amount they receive when the order is placed, as before.

On stores with no tax rules, orders give the same totals as in 1.4.6, with three exceptions:

- the custom-item fix above;
- cart rules that discount shipping, where the discount is now worked out on Violet's shipping price as Magento's own checkout would;
- carts changed after Violet's shipping call when Violet's price was Magento's own quote. Those now follow Magento's updated rate, for example a free-shipping coupon applied later, where 1.4.6 kept Violet's earlier price.

Orders placed before upgrading are not changed.

## 1.4.6

Not released on its own: these changes first ship in 1.4.7.

### Security

- Added `PriceGuard` bounds checks (admin-configurable under Violet → Settings → Price Override Guards) on caller-supplied item prices, shipping amounts and tax amounts, re-validated in `BeforeSalesOrderPlaced` before totals are overridden. Negative and non-finite amounts, and amounts above 999,999,999,999.9999 (well below the limit of Magento's price columns, past which MySQL silently clamps), are always rejected, and prices that round to zero count as zero prices. The item price ratio defaults to at most 1000× catalog. The shipping and tax caps are off unless configured, since an absolute amount depends on the store currency. The settings accept only plain numbers (for example 0.5).
- Products are force-reloaded before their price is overridden, so the price check compares against the stored catalog price.
- Guest billing-address and guest cart-delete endpoints now reject unknown masked IDs and customer quotes; the billing email is validated.
- The API path override must be an https URL on `*.violet.io`, without credentials, a query or a fragment (a missing trailing slash is added); outbound requests enforce TLS verification, https-only, no redirects and timeouts, and a request that fails to complete (timeout, TLS or DNS error) is logged.
- The Create API User admin page enforces its own ACL resource.

### Changed

- Replaced `ObjectManager::getInstance()` calls with constructor injection. The order-placed observer still creates its invoice service through an injected object manager.
- `composer.json` now declares PHP and Magento module requirements; `module.xml` sequence and schema references fixed. `module.xml`'s `setup_version` now follows the module version, so run `bin/magento setup:upgrade` after upgrading, or the storefront and admin report that the database needs upgrading.
- Order-totals override failures are now logged instead of silently swallowed.
- Added `can_use_for_multishipping=0` to the Violet payment configuration. This changes nothing in practice: Magento decides whether a payment method can be used with multishipping from `allow_multiple_address` in `etc/payment.xml`, which was already 0 for this method.

## 1.4.5

- `VioletGuestCartRepository::placeOrder` now repairs an existing quote billing address with the shipping country when billing has no country, while still leaving the order-level fallback to create a billing address from shipping data if the billing row is missing entirely.
- The shipping → billing fallback now logs an info message in both layers (quote-level in `placeOrder`, order-level in `BeforeSalesOrderPlaced`) so production telemetry shows when the fallback is engaged.

## 1.4.4

- The `BeforeSalesOrderPlaced` observer now copies the order's shipping address to the billing address when billing is missing or has no country, preventing `AbstractMethod::validate()` from raising a 500 during payment validation on Violet-sourced orders.

## 1.4.3

- Fixed guest billing address assignment to use `validateForCart` and persist the customer email on the quote.

## 1.4.2

- Made the `isAvailable()` override on the `Violet` payment model context-aware.

## 1.4.1

- Restricted the `violet` payment method from being available for internal use.The method is now only usable programmatically through Violet.

## 1.4.0

- Direct order submission support.

## 1.0.0

- Initial release.
