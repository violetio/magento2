# Notes from INT-810 (fold into CLAUDE.md later)

## How Violet's routes price an order

- Violet's direct-order sequence (EcomSyncService `MagentoOrderSyncService.writeOrder`): standard `POST /V1/guest-carts`, the standard items route for every SKU, optional coupon, `POST /V1/violet/guest-carts/{id}/billing-address`, standard `estimate-shipping-methods`, `POST /V1/violet/guest-carts/{id}/shipping-information` (with `shipping_method_price`), `PUT /V1/violet/guest-carts/{id}/order`.
- Violet's checkout flow (`createCart`, `addProductToCart`, `applyShippingMethod`, `getCartTotal`, ...) uses `POST /V1/violet/guest-carts/{id}/items` for custom SKUs (with Violet's price) and the standard routes otherwise, in any order. Cart totals come from `GET /V1/violet/guest-carts/{id}/totals`. Violet prices Magento shipping methods from `price_incl_tax`, and that is the price it sends back.
- Since 1.4.7 the shipping-information route stores Violet's price and method in `ext_shipping_info` (`violet_rate_code`, `violet_rate_price`; `Model/Quote/VioletShippingRate`). The `Plugin/Quote/Address/ApplyVioletShippingPrice` before-plugin on `Quote\Address::addShippingRate()` gives that price to the method's rate every time `requestShippingRates()` builds rates. Magento's `Shipping` total collector reads `shipping_amount` from the selected rate, so Violet's price survives every rebuild. Rebuilds happen whenever `collect_shipping_rates` is turned on: coupon routes, quote saves through the cart repository (`ShippingAddressManagement::assign`), and `SalesRule\Helper\CartFixedDiscount` for fixed-amount rules applied to shipping, which rebuilds rates mid-collection. Setting the price on the rate once was not enough.
- `ext_shipping_info` is a core Magento `quote` column. Since 1.4.7 the shipping-information route stores `violet_rate_code`, `violet_rate_price` and `shipping_description` there, not `shipping_price`. `POST /V1/violet/orders` and `POST /V1/violet/guest-carts` (`VioletOrderRepository`) still store `shipping_price` and `tax_amount`, and the `sales_order_place_before` observer still overrides order totals from them. EcomSyncService `main` (Dec 2026) calls neither route.
- Magento's tax collector (`CommonTaxCollector::updateItemTaxInfo`) leaves the tax-exclusive unit price in `quote_item.price` and rewrites `custom_price` to it on every totals pass. A custom price is read in the catalog's price basis, and `original_custom_price` is the stored input. Never copy `price` or `custom_price` into a custom price. That was the item bug fixed in 1.4.7.
- A product price set in memory (`$product->setPrice()`) lasts only for the current request. To keep a Violet price, store it as a custom price on the quote item (`Model/Quote/VioletItemPrice::apply`).

## Local store

- Magento Open Source 2.4.9 from the GitHub source tag at `~/Sites/magento2`. MySQL 8.0 and OpenSearch 2.19 run in Docker (`int810-mysql` on 127.0.0.1:3307, `int810-opensearch` on 127.0.0.1:9201). The web server is PHP 8.3's built-in server on 127.0.0.1:8082: `php -S 127.0.0.1:8082 -t pub phpserver/router.php`. The GitHub source has no 2FA modules, so the admin token endpoint works directly.
- Use Homebrew `php@8.3` (`/opt/homebrew/opt/php@8.3/bin/php`), not the default PHP 8.4. On 8.4, Magento's error handler turns the implicitly-nullable `$paymentMethod` parameter in `Api/VioletGuestCartRepositoryInterface::placeOrder` into a fatal error. `composer.json` declares PHP up to 8.3.
- The module lives in `app/code/Violet/VioletConnect`, synced with `rsync -a --delete --exclude=.git --exclude=.context <repo>/ ~/Sites/magento2/app/code/Violet/VioletConnect/`. Then run `setup:upgrade --keep-generated`, `setup:di:compile` and `cache:flush`, each with `-d memory_limit=-1`.
- Set the indexers to realtime (`indexer:set-mode realtime`). On "Update by Schedule" with no cron, new products are "not available" to carts.
- `.context/int810/harness.py` (gitignored) runs the oracle and Violet orders and records totals. `compare.py` diffs them.

## Checks

- No test suite. Run `php -l` on changed files under PHP 8.3 and 8.4, `bin/magento setup:di:compile` on the local store, and the harness matrix.
