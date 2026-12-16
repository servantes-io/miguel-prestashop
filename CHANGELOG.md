# CHANGELOG

## v1.6.0

Added:

- Refunded and cancelled orders leave Miguel, so the reader loses the e-books: an order reaching one of the new setting's "Order states that remove the order from Miguel" (by default cancelled, refunded and payment error), or whose every line was refunded by credit slips, is sent as `DELETE /v2/orders/{reference}` — Miguel's app orders too — and flagged `deleted` (and sent unpaid, so a Miguel that predates the flag never processes it again) in the `orders` feed. Lines refunded in full (every piece and its whole price; a partial refund of part of the price keeps the book) are no longer sent; the feed lists them as `refunded_products`, which is how Miguel takes them from an app order too. A credit slip now syncs the order (new hook `actionOrderSlipAdd`, registered by the `1.6.0` upgrade).

Changed:

- The settings form is tidier: all fields share one width, and labels sit left-aligned above their fields on narrower screens.

## v1.5.0

Added:

- Caught errors (failed Miguel calls, order sync, product export) are reported to Miguel (`POST /v2/eshop/errors`). Reports are buffered and sent by the "Cron tasks manager" module (`actionCronJob`) or after the next successful back-office call to Miguel, and carry ids only, no customer data.
- `delivery-methods` endpoint listing active carriers and zones with their PrestaShop price rules.
- Idempotent `order-create` endpoint through which Miguel creates native PrestaShop orders. Retries replay or finish an interrupted create, and the response carries the order's `reference` and `created_at`.
- Idempotent `order-payment` endpoint that marks a Miguel-created order as paid (`PS_OS_PAYMENT`).
- `order-lookup` endpoint that tells Miguel whether an order exists for an idempotency key, without creating one.
- `order-cancel` endpoint that cancels an unpaid Miguel-created order without e-mailing the customer.
- Pickup points from Miguel orders are saved to Packetery (when installed) and shown on the order in the back office.

Changed:

- An error while sending an order to Miguel no longer breaks the order status change; it is reported instead.
- Orders created by Miguel are not sent back to Miguel.
- PrestaShop 9 compatibility for outbound orders and payments.

## v1.4.0

Added:

- On module upgrade, the module now calls the Miguel connect endpoint (`POST /v2/eshop/prestashop/connect`) once via PrestaShop's upgrade mechanism, so Miguel learns the new module version and endpoint URLs without waiting for an admin to open the module configuration page.

Changed:

- Outbound order sync now uses the Miguel API **v2** order endpoint: orders are sent with `POST /v2/orders` (v2 `OrderCreate` shape) instead of `POST /v1/orders`.
- The customer "purchased e-books" page now reads from the paginated `GET /v2/orders?userEmail=` list instead of `GET /v1/orders`.
- Order items sent to Miguel no longer include a regular/list price — v2 `OrderCreateItem` carries only the sold `unitPrice` (`withoutVat`). Unpaid orders now send `purchasedAt: null` (v2 derives paid state from `purchasedAt`).

The module's own inbound API (the `orders`, `order`, `products`, and `order-state-callback` resources) is unchanged.

## v1.3.0

Added:

- Native PrestaShop API endpoint via a module front controller (`index.php?fc=module&module=miguel&controller=api&resource=…`), routed through the shop's `index.php` so it is no longer blocked by Cloudflare/Apache rules against direct PHP access in `/modules/`.
- The module now reports its endpoint URLs to Miguel on connect (`endpoints` in the connect payload).
- Fallback API-token transport via the `X-Miguel-Token` header for environments that strip `Authorization`.
- New `order` API resource: fetch a single order by its reference (`resource=order&code=…`), returning the order or an `order.not_found` error. Front-controller only.
- Order payloads now include the PrestaShop order `id`.
- Order payloads now include structured `billing_address` and `shipping_address` objects (full name, company, street, city, state, zip, country code, phone).
- Order product lines now include `quantity`.
- Order payloads now include `created_date` (the order creation date, PrestaShop `date_add`).

Changed:

- The legacy `orders.php`, `products.php`, and `order-state-callback.php` scripts now delegate to the shared dispatcher and are deprecated (kept for backward compatibility).

## v1.2.3

Added:

- Switched communication to the new **Miguel API v2**.
- Enhanced product data in `getAllProducts` endpoint:
  - Added `price` (tax included) and `price_without_tax`.
  - Added `tax_rate` for each product and combination.
  - Added `currency` ISO code to the response.
- Improved context initialization (Shop, Language, Currency) to ensure accurate price calculation via `getPriceStatic`.
- Support for product combinations: individual prices and references for variants are now correctly handled.

## v1.2.2

Fixed:

- detection of paid state by getting info from Prestashop instead of calculating it in module

## v1.2.0

Added:

- Support for PrestaShop v9.0

## v1.1.1

Added:

- User-Agent header to every request to or from Miguel backend

## v1.1.0

Added:

- Proper support for bundles (aka Pack of products)

## v1.0.5

Fixes:

- Communication from our backend to Prestshop module: when trying to fetch missed orders

## v1.0.4

Fixes:

- Communication with our backend server: better handling of empty product references in orders

## v1.0.3

Fixes:

- Communication with our backend server

## v1.0.2

Fixes:

- Syntax error when there is some error in orders.php, products.php and order-state-callback.php endpoints

Refactorings:

- Add more automated tests
- Introduce namespaces

## v1.0.1

- Refactoring for better future support
- Changes for Prestashop Marketplace
- Refactor API endpoints to remove duplicate code
- Add some unit tests

## v1.0.0

Init version.
