# Hyamii Internals Guide

> How the code actually works, with file references. Read this alongside the other docs:
> - [`DOCUMENTATION.md`](../DOCUMENTATION.md): feature overview and setup.
> - [`DESIGN.md`](../DESIGN.md): design system.
> - [`AGENTS.md`](../AGENTS.md): ops memory and current work state.
>
> This guide only covers what those files don't, and fixes places where they disagree with the code (§12).
> Line numbers are as of December 2026 and will drift. Search for the function name if a line number no longer matches.

---

## Contents

1. [Request context and multi-tenancy](#1-request-context-and-multi-tenancy)
2. [Middleware](#2-middleware)
3. [Route map](#3-route-map)
4. [Permissions and module gating](#4-permissions-and-module-gating)
5. [Order data model and status machines](#5-order-data-model-and-status-machines)
6. [Tax and totals engine](#6-tax-and-totals-engine)
7. [POS internals](#7-pos-internals)
8. [KOT, order numbers and printing](#8-kot-order-numbers-and-printing)
9. [Customer ordering site (QR / shop)](#9-customer-ordering-site-qr--shop)
10. [Modules: RraEbm, Whatsapp, and the missing Inventory](#10-modules-rraebm-whatsapp-and-the-missing-inventory)
11. [Runtime configuration, queue, scheduler](#11-runtime-configuration-queue-scheduler)
12. [Corrections to DOCUMENTATION.md](#12-corrections-to-documentationmd)
13. [Marketing site and super-admin CMS](#13-marketing-site-and-super-admin-cms)
14. [Tenant tooling (`hyamii:*` commands)](#14-tenant-tooling-hyamii-commands)
15. [Tests](#15-tests)
16. [Known risks and tech debt](#16-known-risks-and-tech-debt)
17. [Repository map of ad-hoc files](#17-repository-map-of-ad-hoc-files)

---

## 1. Request context and multi-tenancy

Tenancy is enforced in the application, through a handful of global helpers in **`app/Helper/start.php`**. It is the only helper file. `Common.php`, `Files.php` and `Reply.php` are classes, not global helpers.

### Context helpers are session-cached

| Helper | Line | Resolves to |
|---|---|---|
| `user()` | :36 | `auth()->user()`, cached in `session('user')` |
| `restaurant()` | :79 | `session('restaurant')`; otherwise `Restaurant::with(['currency','branches'])->find(user()->restaurant_id)`. Returns **`false`** when there is no restaurant. |
| `branch()` | :114 | `session('branch')`; otherwise `user()->branch_id`; otherwise the restaurant's first branch |
| `branches()` | :479 | `session('branches')`. On a miss it stores `restaurant()->branches` but **returns null** on that first call. |
| `customer()` | :51 | `session('customer')` or null |
| `shop($hash)` | :99 | The restaurant of the customer site, looked up by `restaurants.hash` and stored in `session('shop')` |
| `shop_branch()` | :141 | `session('shop_branch')`; otherwise the shop's first branch |
| `delivery_executive()` | :60 | `session('delivery_executive')`, or loaded from `delivery_executive_id` |

These helpers are also session-cached: `currency()`, `dateFormat()`, `timeFormat()`, `timezone()`, `paymentGateway()`, `isRtl()`, `smtp_setting()` and `currency_format_setting($id)`.

> **Gotcha:** the restaurant and branch are full Eloquent models held in the session. If you change a restaurant's or branch's settings in code, a user who is already logged in keeps the old copy until `clearRestaurantContextCache()` (:732) runs or they log in again. Every settings screen that changes these models must call it.

### Platform-wide values use the cache store

These live in the cache store, which defaults to `file`. They have no TTL and are invalidated explicitly:

- `global_setting()` :407
- `landing_home_setting()` :423. If the row is missing, it creates it from `LandingHomeSetting::defaults()`.
- `languages()` :515
- `package()` :686
- `superadminPaymentGateway()` :701
- `pusherSettings()` :715
- `custom_module_plugins()` :882
- Per tenant:
  - `restaurant_modules_{restaurantId}`
  - `role_permissions_{userId}`
  - `order_number_setting_{branch}` (24 hours)
  - `rememberForever` stats keys: `restaurant_{id}_staff_stats`, `branch_{id}_order_stats`, and so on.

### Global scopes

- **`app/Scopes/RestaurantScope.php`** adds `where {table}.restaurant_id = restaurant()->id`, and **only when `auth()->hasUser()`**.
- **`BranchScope.php`** does the same for `branch_id` using `branch()`.
- **`ModuleScope.php`** hides modules that have `is_superadmin = 1` from restaurant users.
- **`AvailableMenuItemScope.php`** adds `is_available = true`.

They are applied by traits:
- `app/Traits/HasRestaurant.php`
- `app/Traits/HasBranch.php`. This one adds the scope only if `Schema::hasColumn($table, 'branch_id')`, and remembers the answer in a static array.

> **Gotcha:** **guests, console commands, and queued jobs are not scoped.** A query in an artisan command, a job, or the public shop returns rows from every tenant unless you filter it yourself. That is why the `hyamii:*` commands and `Shop\Cart` filter by IDs explicitly, and why the customer side calls `withoutGlobalScopes()`.

### Switching branch

- **Staff:** `app/Livewire/Forms/ChangeBranch.php:25` puts a new `Branch` model into `session('branch')`. It clears `today_order_count` and `active_waiter_requests_count`. It then redirects to onboarding if the branch's onboarding steps are incomplete, and reloads the page otherwise.
- **Customers:** `app/Livewire/Forms/ShopSelectBranch.php:31-36` (and `ShopSelectBranchMobile.php`):
  1. Loads the branch with `withoutGlobalScopes()`.
  2. Puts it in `session('branch')`.
  3. Redirects to the shop with `?branch=`.

---

## 2. Middleware

`bootstrap/app.php` defines **no aliases**. Routes refer to middleware by class name. That file only adds CSRF exceptions (webhooks, `*/png`, `custom-modules/*`) and appends `HandleCors`.

| Middleware | What it really does |
|---|---|
| `SuperAdmin` | Returns 403 unless `user()->restaurant_id` is null. A super admin is simply a user with no restaurant. |
| `VerifyRestaurantAccess` | Redirects unapproved restaurants to `account_unverified`. Logs out and flushes the session for inactive restaurants. |
| `CheckRestaurantPackage` | When staff, menu-item, or order counts exceed the package limit, allows only a whitelist of routes (pricing, staff, …). |
| `CountrySelector` | Picks the country for the marketing site from `?country=`, then session, then the `hy_country` cookie, then the `CF-IPCountry` / `X-Country` header. Defaults to `RW`. |
| `DisableFrontend` | Redirects to login when the super admin has turned on `disable_landing_site`. |
| `EnsureDeliveryExecutiveAuthenticated` | Session auth (`delivery_executive_id`) for `/delivery/*`. Also sets `shop_branch` and `restaurant`. |
| `DesktopUniqueKeyMiddleware` | Desktop print agent auth. The `X-TABLETRACK-KEY` header must equal `branches.unique_hash`. When `APP_ENV=development` it falls back to `Branch::first()`. |
| `LocaleMiddleware` | **Misnamed copy of `VerifyRestaurantAccess`.** Imported but unused. |
| `CustomerSiteMiddleware` | Sets the shop locale and RTL. **Imported but not applied to any route.** It also has a duplicated block that can read `$locale` before it is set. |
| `CorsMiddleware` | Unused. |

---

## 3. Route map

### `routes/web.php`

| Lines | Group | Middleware | Served by |
|---|---|---|---|
| 86–100 | Customer site: `/restaurant/{hash}`, `/restaurant/table/{hash}`, `/qr/table/{hash}`, `/restaurant/{my-orders,my-bookings,my-addresses,book-a-table,contact,about-us,profile}/{hash}`, `/restaurant/orders-success/{id}` | none | `ShopController`. `cart` / `tableOrder` render `shop.index` → `@livewire('shop.cart')`. The other routes render their own `shop.*` views. |
| 104–113 | Marketing: `/`, `/features`, `/pricing`, `/about`, `/contact`, `/change-locale/{locale}` (only registered when the `Subdomain` module is **not** enabled) | `DisableFrontend`, `CountrySelector` | `HomeController` |
| 132 | Customer OTP login | | `OtpLoginController` |
| 137–152 | Delivery executive portal `/delivery/*` | `EnsureDeliveryExecutiveAuthenticated` | `DeliveryPortalController` |
| 169–263 | Restaurant admin: menus, items, tables, orders, KOTs, customers, staff, settings, `reports/*`, `payments/*`, `pos/*`, `/customer-display`, `/customer-order-board` | `auth`, Jetstream session, `verified`, `VerifyRestaurantAccess`, `CheckRestaurantPackage` | Controllers that render Livewire pages |
| 265–293 | Super admin (`superadmin.` name prefix) | `SuperAdmin` | Restaurants, packages, invoices, settings, app-update, custom-modules, landing-sites |
| 295–360 | Payment gateway success / cancel / webhook (Stripe, Razorpay, Flutterwave, PayPal, Payfast, Paystack, Paddle, Xendit, Tap, Epay, Mollie) | No auth. URLs matching the `*webhook*` exceptions are CSRF-exempt; `/tap/plan/webhook`, `/mollie/plan/webhook` and the POST success / failed callbacks are not. | `*PaymentController`, `SuperAdmin/*WebhookController` |
| 362–372 | Print capture: GET `/kot/{id}/preview/{kotPlaceid?}` (auth, branch-scoped), POST `/kot/png`, `/order/png` (public but allowance-checked), POST `/report/png` (auth) | CSRF-exempt via `*/png` | `ViewPngController`. See §8 *Upload allowances*. |
| 370–483 | `/posvue` (Vue POS), `api/pos/*` (`PosApiController`) and `ajax/pos/*` (`PosAjaxController`) | `auth`, Jetstream session, `verified`. **No `VerifyRestaurantAccess` or `CheckRestaurantPackage`.** | |
| 486 | `POST deploy-webhook/{secret}` | secret in URL | Closure. See §16. |
| 526 | `GET /inventory-template/delicato` | **none** | Downloads the Excel template from `storage/app/inventory_templates/` |

Note on `pos/*`: when the MultiPOS module is installed and enabled, these routes add the middleware alias `pos.machine`.
- The route comment says the MultiPOS module's service provider registers that alias.
- MultiPOS is not in this repo, so the alias is not defined here.
- Installing a MultiPOS build that doesn't register it would break POS routing.

### `routes/api.php`

- **Desktop print agent** (behind `DesktopUniqueKeyMiddleware`):
  - `GET print-jobs/pull-multiple`
  - `PATCH print-jobs/{id}`
  - `printer-details`
  - `test-connection`
- `GET partner/orders/{status?}`. **This route has no auth.**
- `application-integration/partner/auth/validate-domain`

### Module routes

- RraEbm:
  - `GET /rra-ebm` for restaurants
  - `superadmin/rra-ebm/*` for super admins, including `POST {setting}/initialize`
- Whatsapp:
  - `whatsapp/webhook/{verify,handle}` (public)
  - `whatsapp/{settings,templates,mappings,logs}` (behind `CheckWhatsAppModuleEnabled`)

---

## 4. Permissions and module gating

Access is checked at **three separate layers**:

1. **Installed and enabled platform-wide.** nwidart's file activator reads `storage/app/modules_statuses.json`, which is not tracked in git. Check with `module_enabled('X')`.
2. **Included in the restaurant's package.** `restaurant_modules()` returns the package's `modules.name` list merged with the JSON in `package.additional_features`.
3. **Allowed for this user.** `user_can('Show Area')` is a plain `in_array` against `role_permissions()`, which **reads only the user's first role**. It does not go through Spatie's `can()`. Giving a user two roles does not combine their permissions.

The standard controller guard:

```php
abort_if(!in_array('Area', restaurant_modules()), 403);
abort_if(!user_can('Show Area'), 403);
```

The sidebar (`app/Livewire/Sidebar.php`) uses the same pair. Optional modules need all three checks: `module_enabled('X') && in_array('X', restaurant_modules()) && user_can(...)`.

### Where permissions and roles come from

- `database/seeders/ModuleSeeder.php` seeds 8 super-admin modules and 17 restaurant modules, `RraEbm` included.
- `PermissionSeeder.php` seeds permissions linked to a module by `module_id`.
  - Most are named `"{Create|Show|Update|Delete} {Entity}"`.
  - Exceptions: `Manage KOT`, `Manage Settings`, `Manage Waiter Request`, `Manage Superadmin Settings`, `Add Discount on POS`, `Refund Payments`, `Export Menu Item`. `Show Restaurant Open/Close` fits the Show pattern but names no entity.
  - Later permissions were added by migrations dated 2024-11-12, 2024-12-12, 2025-02-24, 2025-03-18, 2025-10-28, 2026-01-21, 2026-02-16, 2026-02-27 and 2026-03-09.
- `RoleSeeder::run($restaurant)` creates four roles for each restaurant: `Admin_{id}`, `Branch Head_{id}`, `Waiter_{id}`, `Chef_{id}`. The name carries the restaurant id; `display_name` holds the label users see.
  - Admin and Branch Head get every permission that belongs to a restaurant module (`is_superadmin = 0`).
  - Waiter gets Create/Show/Update Order, Create/Show Customer, and Add Discount on POS.
  - Chef gets `Manage KOT`.
  - Waiter and Chef got no permissions at all until commit `300bd4ab` (2026-12-10). Because that fix is in a seeder, it only applies to restaurants created afterwards. **Existing `Waiter_{id}` / `Chef_{id}` roles have to be updated by hand.**

> **Gotcha:** permissions are cached under `role_permissions_{userId}` and module lists under `restaurant_modules_{restaurantId}`, both with no TTL.
> - After changing packages in SQL, call `clearRestaurantModulesCache($restaurantId)`.
> - After changing roles or permissions, forget `role_permissions_{userId}` for each affected user.
> - Or run `php artisan cache:clear`, which covers both. `clearRestaurantModulesCache()` alone does **not** clear permissions.

---

## 5. Order data model and status machines

The core tables are created in `database/migrations/2024_07_16_103816_create_orders_table.php`: `orders`, `taxes`, `kots`, `kot_items`, `order_items`, `order_taxes`. Later migrations add columns to them.

### Money columns on `orders`

| Column(s) | Added by | Meaning |
|---|---|---|
| `sub_total`, `total`, `amount_paid` | original | In item-inclusive mode `sub_total` can be **net or gross**, depending on which code path wrote it last. See §6. |
| `discount_type`, `discount_value`, `discount_amount` | 2025_01_20 | percent or fixed |
| `tip_amount`, `tip_note` | 2025_03_10 | |
| `delivery_fee` | 2025_04_22 | Stored only for delivery orders |
| `total_tax_amount` | 2025_07_07 | Plus `order_items.tax_amount`, `tax_percentage`, `tax_breakup` (JSON), and the `menu_item_tax` pivot |
| `tax_mode` | 2025_07_30 | Nullable. Set from the restaurant's mode on save. **Overwritten with the restaurant's current mode** whenever `PosAjaxController` recalculates totals. The backfill infers it from `order_taxes` / `tax_breakup` and leaves it null when neither exists. |
| `tax_base` | 2026_01_22 | Together with `restaurants.include_charges_in_tax_base` |
| `loyalty_*`, `stamp_discount_amount` | 2025_12_19 | |
| `formatted_order_number` | 2025_07_17 | |
| `placed_via` | 2025_07_01 | Enum `pos`, `shop`. Code also checks for `kiosk`, but the `orders` column doesn't allow that value. Only `cart_sessions.placed_via` includes `kiosk`. |

Related tables:
- **Service charges:** `restaurant_charges`, with `charge_type` percent|fixed, `charge_value`, a JSON `order_types` list and `is_enabled`. Linked to orders through the `order_charges` pivot.
- **Payments:** `payments`. **A row with `payment_method = 'due'` stands for the unpaid balance.**
- **Split bills:** `split_orders` and `split_order_items`, with `orders.split_type` = even|custom|items.

### Status fields

There are **two order status fields** with different jobs:

| Field | Values | Meaning |
|---|---|---|
| `orders.status` | `draft, kot, billed, paid, canceled, payment_due, ready, out_for_delivery, delivered, pending_verification` (default `kot`) | Billing and lifecycle state |
| `orders.order_status` | `App\Enums\OrderStatus`: `placed, confirmed, preparing, food_ready, ready_for_pickup, picked_up, out_for_delivery, reached_destination, served, delivered, cancelled` | Kitchen and fulfilment progress |
| `kots.status` | `pending_confirmation, in_kitchen, food_ready, served, cancelled` | |
| `kot_items.status` | `pending, cooking, ready, cancelled` (nullable) | |
| `tables.available_status` | `available, reserved, running` | |
| `split_orders.status` | `pending, paid` | |
| `print_jobs.status` | `pending, printing, done, failed` | |
| `reservations.reservation_status` | `Pending, Confirmed, Checked_In, Cancelled, No_Show` | |

> **Spelling trap:** `status` uses **`canceled`** (one L) and `order_status` uses **`cancelled`** (two Ls). `PosAjaxController.php:1409` sets a default `$orderStatus = 'canceled'`, which matches no enum case.

### Where transitions happen

- **POS save actions** (`PosAjaxController.php:1394-1433`) set `status` and the table status:
  - `bill` → `billed`, table `running`
  - `kot` → `kot`, table `running`
  - `cancel` → `canceled`, table `available`
  - anything else → `draft`, table `available`

  The `order_status` set here (`confirmed` / `confirmed` / `'canceled'` / `placed`) is only a default. It is replaced by the `order_status` the POS UI sends, or by the existing order's value.
- **Payment** (`app/Livewire/Order/AddPayment.php:530-568`):
  1. `amount_paid` = the sum of payments that are not `due`. For item splits, it is the sum of paid `split_orders` instead.
  2. `status` becomes `paid` if `amount_paid >= total`, otherwise `payment_due`.
  3. The `due` row is recreated for the remainder.
  4. The table is freed.
- **When a KOT is created** (`KotObserver::creating`): the branch `KotSetting` (`default_status_pos` / `default_status_customer`) picks `pending_confirmation` or `in_kitchen`.
- **KOT changes roll up to the order** (`KotObserver::updated` → `determineOrderStatusFromKots`). The *lowest* KOT status across the order decides `order_status`:
  - `pending_confirmation` → `confirmed` for POS orders. Otherwise `placed`, or `confirmed` if auto-confirm is on.
  - `in_kitchen` → `preparing` if any item is cooking.
  - `food_ready` → `ready_for_pickup` for pickup orders, otherwise `food_ready`.
- **Order changes cascade down to KOTs** (`OrderObserver.php:137-162`, `cascadeOrderStatusToKots`): a manual change to `order_status` maps back onto the KOTs and their items.
- **Item changes roll up to the KOT** (`app/Livewire/Kot/KotCard.php:87-130`): the KOT status changes only when all non-cancelled items share the same status.

The roll-up (`KotObserver::updated`) and the cascade (`cascadeOrderStatusToKots`) both write with `updateQuietly`, and items are changed with a mass update. Neither direction re-fires the other observer, so they cannot loop.

A status that "jumps" usually comes from a **direct save**:
- `KotCard`'s item roll-up calls `$kot->save()`, which fires `KotObserver::updated`.
- A non-quiet save of `order_status` fires the cascade down to the KOTs.

---

## 6. Tax and totals engine

### Restaurant settings

| Setting | Values | Default |
|---|---|---|
| `restaurants.tax_mode` | `order` or `item` | `order` |
| `restaurants.tax_inclusive` | boolean | |
| `restaurants.include_charges_in_tax_base` | boolean, NOT NULL | false. Most code falls back with `?? true`, but `PosController` uses `?? false`. **It only matters in order mode.** In item mode, service charges are never taxed. |

### Item tax

`MenuItem::calculateItemTaxes($price, $taxes, $inclusive)` is in `app/Models/MenuItem.php:270`. `getTaxBreakdown` (:203) is the display variant.

```
inclusive:  base = price / (1 + Σrate/100);  tax = price − base
exclusive:  tax  = Σ (price × rate/100)
(only the per-tax entries in tax_breakdown are rounded to 2 dp;
 the returned tax_amount is unrounded — the caller rounds it)
```

On the POS, each cart line goes through `updateOrderItemTaxDetails` (`Pos.php:5321`):
- `unitPrice = round(lineAmount / qty, 2)`
- `tax_amount = round(unitTax × qty, 2)`

### Order total pipeline

The pipeline is **duplicated in many places**. The main copies:

1. `Pos.php:2517` `calculateTotal` (Livewire)
2. `window.calculateTotal` in `resources/views/pos/pos.blade.php` (about :3724–4084). This is the live POS, on the client.
3. `PosAjaxController.php` about :1816–1985: server recalculation after a KOT is added to an existing order.
4. `PosAjaxController.php` about :2116–2189 and :2395–2465: server recalculation on billing.

More copies exist in `PosApiController`, `OrderController`, `PosController`, `SplitPaymentReceiptController`, `Order/OrderDetail`, `Kot/Kots`, and other `Pos.php` methods. To find them all, `grep include_charges_in_tax_base`.

```
1. subTotal        = Σ lineAmount            (item mode + inclusive: line tax removed → NET)
2. discount        = round(subTotal × v/100, 2)  |  min(v, subTotal)   (loyalty redemption replaces manual discount)
   discountedTotal = Σ lineAmount − discount
3. serviceTotal    = Σ RestaurantCharge::getAmount(discountedTotal)
                     for charges where is_enabled and order_types ∋ current type
4. tax_base        = discountedTotal (+ serviceTotal if include_charges_in_tax_base)
5. tax             = order mode: Σ rate/100 × tax_base
                     item mode:  Σ order_items.tax_amount   (added to total only if exclusive)
6. total           = discountedTotal + serviceTotal + tax(unless item-inclusive) + tip + delivery_fee
                     rounded to 2 dp
```

**Order mode example.**
- Inputs: lines 10,000; 10% discount; 5% service charge; 18% VAT; tip 500; charges included in the tax base.
- discount = 1,000, so discountedTotal = 9,000.
- service = 450.
- tax_base = 9,450, so tax = 1,701.
- total = 9,000 + 450 + 1,701 + 500 = **11,651**.
- With charges excluded from the base: tax = 1,620 and total = 11,570.

**Item mode, tax-inclusive example.**
- Inputs: one item at 1,180 with 18% VAT.
- base = 1,000, tax = 180.
- On the Livewire / JS path: `sub_total` = 1,000, total = 1,180.

> **Net vs gross `sub_total` (item-inclusive mode):** the code paths disagree.
> - `Pos.php calculateTotal` makes `subTotal` **net**, and applies a percent discount to that net figure.
> - The `PosAjaxController` recalculations (KOT edit and billing) store `sub_total = Σ order_items.amount`. That sum is **gross** for inclusive items, and the percent discount is applied to the gross sum.
>
> So a stored `sub_total` can be either, depending on which path last wrote the order. Reports that sum `sub_total` should allow for this.

### Display convention for tax-inclusive restaurants

When a restaurant is tax-inclusive, receipts and the POS show a **gross** subtotal: `sub_total + total_tax_amount`, followed by the "(Inclusive Tax)" hint.
- This is display only. The stored `sub_total` stays net.
- The display logic is in:
  - `posState.displaySubTotal` in `pos.blade.php`
  - the POS partials `pos/order_items`, `pos/kot_items` and `pos/order_detail`
  - the views `order/print`, `print-pdf` and `print-split`

  They switch on `restaurants.tax_inclusive` alone, without checking `tax_mode`.
- The customer display still shows the net figure. See AGENTS.md for that deferred follow-up.

> **Known caveat (item mode):** item tax is calculated from the line amounts, so an order-level discount lowers `total` but **does not lower `total_tax_amount`**. In practice that over-reports VAT on discounted orders, which matters for RRA EBM submissions.

> **Rule of thumb:** a change to any totals rule has to be made in every copy listed above. Grep first. Otherwise the POS screen, the saved order and the reprinted receipt disagree. The December 2026 POS tax fixes were exactly this kind of drift.

---

## 7. POS internals

### Which POS is live

| Entry | Status |
|---|---|
| `GET /pos`, `pos/order/{id}`, `pos/kot/{id}`, `pos/draft/{id}`, all via `PosController@index` / `loadPosWithOrder` / `loadPosWithTableOrder` | **Live.** Renders `pos.index`, which `@include`s `resources/views/pos/pos.blade.php`: a large jQuery page whose state lives in `window.posState`. |
| `app/Livewire/Pos/Pos.php` | Legacy. Mostly a **reference implementation** that the AJAX controller says it keeps "parity" with. The views `pos/order|kot|show|draft.blade.php` still contain `<livewire:pos.pos>`, but no controller returns them. |
| `/posvue` → `resources/js/pos-app.js` → `PosApp.vue` (+ `resources/js/components/pos/*`, offline-mode composables) | Unfinished Vue POS, backed by `PosApiController` (`/api/pos/*`) |

### How an order is saved (live path)

1. The cart lives entirely in `window.posState` (`pos.blade.php:485`): `orderItemList`, `orderItemQty`, `orderItemAmount`, `orderItemTaxDetails`, and so on.
2. Lines are added on the client (`addCartItemClientSide` :4657). Totals are calculated in JavaScript.
3. `window.saveOrder` (:1950) builds the `orderData` payload: items, `sub_total`, `total`, `total_tax_amount`, `tax_base`, discount, tip, `extra_charges`, `taxes`, `order_item_tax_details`, and `actions[]`.
4. It posts to `ajax.pos.save-order`.
5. On the server, `PosAjaxController::saveOrder` (:3450) calls `submitOrder` (:1007), which runs in a DB transaction:
   - The server **stores the `sub_total`, `total` and `total_tax_amount` sent by the client**, both on create and on update (:1041, :1496, :1577).
   - It recalculates them from `order_items` only in two cases:
     - on the billed path (:2117, :2391);
     - when a KOT is added to an existing order (:1814), unless displayed totals are preserved.
   - New draft and KOT orders keep the client's totals.
   - `order_charges` are written with `createMany`.
6. Customer display: the POS writes the cart to `Cache::put('customer_display_cart_user_{userId}', …, 30min)`. If Pusher is on, it also broadcasts `CustomerDisplayUpdated`. `app/Livewire/CustomerDisplay.php` reads that cache key and polls every 500 ms when Pusher is off.

There are two almost identical JSON APIs, `ajax/pos/*` and `api/pos/*`. Fix bugs in `PosAjaxController` first; that is the one the live POS calls.

### Hotel room-service hook

`PosAjaxController::getHotelStays` (:685) lists checked-in guests from `Modules\Hotel\Entities\Stay`. If the Hotel module is missing, it returns an empty result. This is one example of the code base calling optional modules that are not in this repo (see §10).

---

## 8. KOT, order numbers and printing

### KOTs

KOTs are created inside `submitOrder` (`PosAjaxController.php:1647-1811`) when the action is `kot`.

- **Kitchen module enabled:** one KOT per `menu_items.kot_place_id`, plus one KOT for items with no kitchen.
- **KOT number:** `Kot::generateKotNumber` (`app/Models/Kot.php:49`) returns the branch's latest number + 1.
- **Token number:** `generateTokenNumber` (:60) applies only when the order type has `enable_token_number`. It resets every business day.
- **Quirk:** the shop cart calls `generateKotNumber(...) + 1` (`app/Livewire/Shop/Cart.php:1825`), so KOTs from the shop skip a number.

### Order numbers

`Order::generateOrderNumber` (`app/Models/Order.php:187`):

- **Formatting off:** `MAX(CAST(order_number AS UNSIGNED)) + 1` over the branch's non-draft orders.
- **`OrderNumberSetting.enable_feature` on:**
  - The counter resets per business day when `reset_daily` is set. The day boundaries come from `getBusinessDayBoundaries()`, which handles shifts that run past midnight.
  - The generator skips numbers that are already taken.
  - `formatted_order_number` (:263) = prefix + optional date (Y/m/d, Hi) + the number zero-padded to `digits`, joined with `separator`.

### Printing

The assigned printer's `printing_choice` setting decides between two methods. The default is `browserPopupPrint`.
- For receipts, the assigned printer is the order place's printer (`MultipleOrder`).
- For KOTs, it is the KOT place's printer.

- **Browser printing** (anything other than `directPrint`): the browser opens one of these pages:
  - `orders.print/{id}` (`OrderController@printOrder`)
  - `orders.print-split`
  - `kot.print/{id}/{kotPlace?}`
- **`directPrint`** (`app/Traits/PrinterSetting.php`):
  1. The receipt is rendered as HTML.
  2. The file is produced in one of two ways:
     - **PDF** (print type `pdf`, or a mobile / PWA client): the server builds it with dompdf.
     - **PNG**: the server dispatches a browser event. The browser rasterises the HTML and posts the PNG to `/order/png` or `/kot/png`. `ViewPngController` only stores the file.
  3. At the same time, the trait creates a `PrintJob` row with status `pending` (`createPrintJobRecord` :330) and fires `PrintJobCreated`. If the file hasn't arrived yet, the pull endpoint skips the job.
  4. The **Electron desktop print agent** polls `GET /api/print-jobs/pull-multiple`, sending `X-TABLETRACK-KEY: <branches.unique_hash>`.
  5. That request returns pending jobs whose file exists and marks them `printing`.
  6. The agent prints and reports back with `PATCH print-jobs/{id}` → `done` or `failed`.
  7. The scheduled task `cleanup:print-files` runs hourly and removes old files.
- **Which printer:** the order printer comes from `MultipleOrder` (table `order_places`). KOT printers come from `KotPlace.printer_id`.
- **Upload allowances** (added December 2026). `/kot/png` and `/order/png` have to stay open to guests, because shop checkout renders the kitchen ticket in the customer's browser. To make that safe:
  1. Whenever the server asks a browser to render a print image (`PrinterSetting::generateKotImage` / `generateOrderImage`, or `previewKot`), it calls `ViewPngController::allowUpload($type, $id)`. That records `type:id` in the session for 10 minutes, keeping at most 100 entries.
  2. The upload endpoints accept an id only if that allowance exists, or if a logged-in user's branch-scoped lookup finds the record. Otherwise they return 403.
  3. **Any new code path that dispatches `save*ImageFromPrint` must call `allowUpload` first**, or its uploads will be rejected.
- **Other print-route protections:**
  - `/kot/{id}/preview` and `/report/png` require login.
  - `PATCH /api/print-jobs/{id}` only accepts jobs that belong to the desktop key's branch.
  - In `development`, the desktop-key middleware still falls back to the first branch when no key matches.

---

## 9. Customer ordering site (QR / shop)

- **Entry points:**
  - `/qr/table/{hash}` (`qrTableLanding`) shows a Wi-Fi page first if the restaurant has configured one.
  - `/restaurant/table/{hash}` finds the table by `tables.hash`.
  - `/restaurant/{hash}` is the general menu and cart.
- All of them render `shop.index` → `@livewire('shop.cart')` (`app/Livewire/Shop/Cart.php`). Cart state is held in Livewire properties. `app/Services/CartSessionService.php`, which stores carts in the DB, is **not used anywhere**.
- **`Cart::placeOrder`** (:1591):
  - Sets `placed_via='shop'`.
  - If `auto_confirm_orders_before_payment` is on: `kot` / `confirmed`. Otherwise `draft` / `placed`.
  - Creates the KOT, sets the table to `running`, and stores `tax_base` and `tax_mode`.
- **Pay later:** the status is forced to `kot`, then the customer is redirected to the `order_success` route (`/restaurant/orders-success/{uuid}`).
- **Offline payment:** a Payment row is created and the order gets status `pending_verification`.
- **Online payment** (`initiate*Payment`, :2148 onward). Stripe as an example:
  1. `Cart::initiateStripePayment` (:2173) creates a `StripePayment` row.
  2. `StripeController::orderPayment` (:27-58) opens a Checkout session with `client_reference_id` set to that row.
  3. `StripeController::success` (:60) marks the row `completed`. **It does not check the session's `payment_status`**, so it depends on the redirect alone; the webhook is the safer source of truth.
  4. `Payment::updateOrCreate` turns the `due` row into a `stripe` payment.
  5. The amount is added to `amount_paid` and the order status becomes `paid`.

  The other gateways follow the same flow with their own `*Payment` model.
- **Table QR codes:** `hyamii:regen-delicato-qrs` regenerates the QR images while keeping each table's `hash`, so codes already printed keep working. Add `--new-hash` to rotate the hashes; that breaks the printed codes.

---

## 10. Modules: RraEbm, Whatsapp, and the missing Inventory

Only **two** module folders are in the repo: `Modules/RraEbm` and `Modules/Whatsapp`. On the server, `storage/app/modules_statuses.json` reads `{"Inventory": true, "Whatsapp": true, "RraEbm": true}`.

### RraEbm: Rwanda Revenue Authority fiscal integration

This module submits sales to RRA's Electronic Billing Machine (EBM). It supports a local device and **OSDC (cloud) mode**. OSDC was added on 2026-09-07 as `rra_ebm_settings.mode` (`physical_ebm` by default, or `osdc`), together with a nullable `cmc_key`.

- **Entities:**
  - `RraEbmSetting` (per branch or restaurant)
  - `RraEbmReceiptSignature`
  - `RraEbmInvoiceSequence`
  - `RraEbmEodFiling`
  - `RraEbmStockItem`
  - `RraEbmPurchase`
  - `RraEbmRefundItem`
- **Services:**
  - Sale, Batch, Cancellation, Eod, Initialization, ProductSync, Purchase, Refund, StockSync, Verification
  - Core `RraEbmService`
- **Jobs** (queued, so a queue worker must run; see §11):
  - `SubmitSaleToRraJob`
  - `BatchSubmitSalesToRraJob`
  - `CancelSaleToRraJob`
  - `EodFilingJob`
  - `RetryFailedRraSubmissionJob`
  - `SubmitCreditNoteToRraJob`
  - `SubmitPurchaseToRraJob`
  - `SyncProductToRraJob`
  - `SyncStockToRraJob`
- **Columns added to orders:** the migrations add EBM submission and cancellation columns to `orders`, for example `rra_ebm_submitted`.
- **Screens:**
  - Restaurant: `/rra-ebm` (Livewire `Restaurant/RraEbm`).
  - Tax Report: an "RRA EBM Submissions" tab.
  - Super admin: device initialization under `superadmin/rra-ebm`.
- **Packages:** sold as add-on packages, `Starter + RraEbm` and `Growth + RraEbm`. `HomeController::pricingTiers()` reads these.
- **Tests:** `tests/Unit/Modules/Rra*Test.php` (3 files, 22 tests). The module's own `tests/` folders are empty, and so is `Listeners/`.

### Whatsapp: Meta Graph API notifications

The module's own `Documentation-Md-Files/` cover the details. In short:

1. `Providers/EventServiceProvider.php` attaches 14 `Send*Listener`s to core events (`NewOrderCreated`, `OrderUpdated`, `KotUpdated`, reservation events, waiter events, and so on).
2. The listeners check that the module is enabled and that the recipient has opted in.
3. `WhatsAppNotificationService` resolves the phone number (`WhatsAppPhoneResolver`) and the template (`WhatsAppTemplateMapper`).
4. `WhatsAppService::sendTemplateMessage[WithDocument]` posts to `graph.facebook.com/v18.0`.
5. Report PDFs come from `SalesReportPdfService` and `OperationsSummaryPdfService`.

Scheduled sends live in the module's own Console commands: automated schedules, payment reminders, report schedules, and reservation reminders and follow-ups.

### Inventory: referenced but missing

Core code expects a `Modules\Inventory` package that is **not committed**:

- **Model relations:**
  - `MenuItem::recipes()` → `Modules\Inventory\Entities\Recipe`
  - `MenuItem::batchRecipe()` → `BatchRecipe` (`app/Models/MenuItem.php:170-175`; `MenuItemVariation` has the same)
- **Other entities used:** `InventoryItem`, `InventoryStock`, `InventoryItemCategory`, `Unit` (used by `hyamii:seed-views-inventory`)
- **Scheduler:** `routes/console.php` runs `inventory:check-batch-expiry` every day, and that command does not exist.
- **Stock deduction:** nothing in core reduces stock when an order is placed. If deduction happens at all, it lives in the missing module.

The DELICATO tools write straight to the inventory tables (`inventory_items`, `inventory_item_categories`, `units`). Those tables exist on the VPS, so the module is presumably installed there but not tracked in git.

- `inventory:generate-delicato-template` builds `DELICATO_Inventory_Template.xlsx` from the categories and units in the DB. The design spec is in `docs/superpowers/specs/2026-12-15-…`.
- `inventory:import-delicato-items --template=…`:
  - **Branch 9 is hard-coded.**
  - Reads the "Items" sheet, columns B, C and D (name, category, unit).
  - Infers the unit from keywords when it is blank.
  - Skips existing names.
  - Inserts with `threshold_quantity` 5 and `reorder_quantity` 10.
- `InventoryImportController::importDelicatoItems` wraps the same command, but **no route points to it**.

> **Action item:** commit `Modules/Inventory` from the VPS, or remove the references to it. Until then, a fresh clone can't run recipes or the inventory commands, and the daily scheduler entry fails.

Other optional modules that core code checks for but that are not in the repo:
- `Kitchen` (one KOT per kitchen)
- `MultiPOS` (`pos.machine`)
- `Subdomain` (hides the marketing routes)
- `Hotel` (room service)
- `Backup`
- `CashRegister`
- `Kiosk`

Calls to them are guarded, usually by `module_enabled()`, often together with `class_exists`. Kitchen is the exception: it is gated by `restaurant_modules()` / `custom_module_plugins()`. In every case the feature stays inactive when the module is absent.

---

## 11. Runtime configuration, queue, scheduler

### Settings come from the DB, not `.env`

`app/Providers/CustomConfigProvider.php` overrides config at boot from DB rows:

| Config | Source |
|---|---|
| `queue.default` | `email_settings.enable_queue == 'yes'` → `database`, otherwise `sync` (`:69`) |
| `broadcasting.default` and Pusher keys | `pusher_settings` table (`:84-99`). The `PUSHER_*` env vars are only fallbacks, and any `pusher_settings` row overrides them. |
| Session driver | `global_settings.session_driver` |
| Mail / SMTP | `email_settings`, read in `setMailConfig()`. The mail and queue overrides are skipped when `APP_ENV` is `demo` or `development`. |
| Storage (local / S3) | `file_storage_settings` (row with `status = enabled`). Applied by a separate provider, `FileStorageCustomConfigProvider`. |

`.env.example` therefore only has `APP_*`, `DB_*`, cache, session and queue keys, plus `MAIN_APPLICATION_SUBDOMAIN` and `REDIRECT_HTTPS`. It sets `APP_ENV=codecanyon` and says not to change it; this is a leftover from the CodeCanyon product the app is based on. It also ships with a real `APP_KEY`. Always run `php artisan key:generate`.

### Scheduler (`routes/console.php`)

| Frequency | Task |
|---|---|
| every minute | `app:send-menu-pdf-daily` (without overlapping), `app:hide-cron-job-message` |
| default (every minute), without overlapping | `queue:work database --tries=3 --stop-when-empty` |
| hourly | `app:assign-reservation-table` (sets tables with a booking in the next hour to `reserved`), `cleanup:print-files` |
| daily | `app:trial-expire`, `app:license-expire`, `app:reset-branch-order-limits`, `inventory:check-batch-expiry` (**missing**, see §10) |
| weekly | `queue:flush` (clears *failed* jobs) |

The **queue is worked from cron**: there is no supervisor process. The server needs the standard crontab line:

```
* * * * * cd /var/www/hyamii && php artisan schedule:run >> /dev/null 2>&1
```

Without it, scheduled tasks never run.
- **Database queue** (`enable_queue = yes`): queued jobs such as RRA EBM submissions, WhatsApp messages and mail also stall.
- **Default `sync` queue:** those jobs run inline during the request instead.

---

## 12. Corrections to DOCUMENTATION.md

| DOCUMENTATION.md says | Code says |
|---|---|
| Use `declare(strict_types=1)` in all PHP files | 1 of about 636 files under `app/` declares it. Treat that line as a wish, not a convention. |
| POS is Vue; customer pages are Vue | The live POS is a jQuery + Blade page (`pos.blade.php`) talking to `PosAjaxController`. Vue is only in the unfinished `/posvue`. Customer pages are Livewire (`Shop\Cart`). Alpine.js comes bundled with Livewire 3. |
| Modules list: Backup, Cash Register, Inventory, Kiosk, Kitchen, Language Pack, MultiPOS, SMS, Subdomain, WhatsApp | Only **RraEbm** and **Whatsapp** are in the repo, and RraEbm is not mentioned in the doc at all. The others are optional hooks (see §10). |
| Modules are enabled or disabled per restaurant plan | Two layers: nwidart enables a module platform-wide, then the package's module list gates it per restaurant. |
| Set `PUSHER_*`, `MAIL_*`, `AWS_*` in `.env` | Pusher and mail come from DB tables through `CustomConfigProvider`. Storage comes from `file_storage_settings` through `FileStorageCustomConfigProvider`. Only the CDN build upload reads `AWS_*`, `CDN_ENABLED` and `CDN_URL` from `.env`. |
| MySQL / PostgreSQL | MySQL only in practice. A `pgsql` connection exists, but nothing shows it was tested. |
| `npm run build` optionally uploads to S3 | The upload is a separate manual step: `node scripts/upload-build-to-s3.js`, only when `CDN_ENABLED=true`. |
| Event flow: `OrderObserver::created()` fires `NewOrderCreated` | Correct, but only for non-draft orders, and POS and Cart also dispatch it explicitly. What the doc leaves out is that kitchen status is synced between the Kot and Order observers (§5). |
| Brand primary `#0d3c38` | The Tailwind/CSS tokens use `#002522` (`--color-base: 0, 37, 34`), which matches AGENTS.md. |

---

## 13. Marketing site and super-admin CMS

### Shared page data

`HomeController::landingShared()` (:65) builds the data every marketing page uses:
- country, currency and the list of countries, from `CountrySelector`; the default is RW
- `lh => landing_home_setting()`

**Every new marketing page must merge `landingShared()`.** A missing `$lh` was the cause of the empty features grid and FAQ fixed in August 2026.

### Pricing

`pricingTiers()` reads the packages `Starter`, `Growth`, `Enterprise`, `Starter + RraEbm` and `Growth + RraEbm` by name. Prices come from `localizedPrice($currency)`. The lookup is by exact name and missing packages are skipped, so renaming a package in the super-admin **silently removes its tier** from the pricing page.

### What `/` renders

1. If `disable_landing_site` is on, it redirects to login.
2. If `landing_site_type == 'custom'`, it returns `file_get_contents(landing_site_url)`, an external page proxied as-is.
3. Otherwise it renders by `landing_type`:
   - `static` → `landing.index`
   - `dynamic` → `landing.dynamic-index`, built from `FrontDetail`, `FrontFeature`, `FrontFaq` and the other CMS rows, per `language_setting_id`
   - `custom_home` or anything else → `landing.custom-home`. **This is the current Hyamii site.**

`/features`, `/pricing`, `/about` and `/contact` always use the new `landing/*` views, which share `landing/layout.blade.php`.

### Editing it

Super Admin → Landing Sites (`LandingSiteController`):
- `forms.DisableLanding` switches the landing type.
- `LandingSite.CustomHomeSetting` edits the JSON `data` on `LandingHomeSetting`: services, FAQs, images.
- After a direct DB edit, run `php artisan cache:clear` to drop the `landing_home_setting` cache key.

### Assets

`public/vendor/custom-home/` holds a purchased template's asset pack (bootstrap, swiper, three.js, jQuery) plus the self-hosted fonts and `slider-init.js`.

### Super-admin settings

Super-admin settings live in one Livewire component, `SuperadminSettings/Master.php`. It has a tab per area, selected with `?tab=`: app, email, language, payment, theme, push, currency, role, storage, desktop-app, webPushSetting. Modules add their own tabs through `{module}::super-admin.setting`.

### Localization

- **Only `lang/eng/` is tracked** (`.gitignore` has `lang/*`, `!lang/eng/`). Other locales are generated on the server through the translation manager and Google Translate, so they are **not in git**.
- Available languages are rows in `language_settings`, with `language_code` and `is_rtl`.
- How the locale is chosen:
  - Public site: `session('customer_locale')`, then the global locale, then `en`.
  - Staff: `users.locale`, set by `Settings/LanguageSwitcher`.
  - Notifications: set per recipient in `BaseNotification`.

---

## 14. Tenant tooling (`hyamii:*` commands)

There are three live tenants, and each was onboarded through one-off artisan commands in `app/Console/Commands`. They are useful as templates for setting up the next restaurant.

| Command | Purpose |
|---|---|
| `hyamii:seed-tania`, `hyamii:seed-tania-demo {--force}` | TANIA: menu, images, users and roles; plus demo areas, tables, customers, orders and reservations |
| `hyamii:seed-views`, `hyamii:seed-views-inventory {--force}` | VIEWS (Kigali Views): menu and bar stock items (needs Inventory) |
| `hyamii:seed-delicato`, `hyamii:seed-delicato-areas {--force}` | DELICATO: a 37-category menu, areas and QR-coded tables. The command hard-codes its data. `delicato-profile.json` in the repo root is a reference copy that the command does not read. |
| `hyamii:fill-delicato-descriptions`, `hyamii:fill-delicato-ingredients` | Fill in missing copy and ingredients |
| `hyamii:rename-delicato-tables`, `hyamii:regen-delicato-qrs {--new-hash}` | Rename tables and regenerate their QR images |
| `hyamii:brand-restaurants` | Copies tracked branding assets into `public/user-uploads` (that folder is git-ignored) |
| `hyamii:populate-images` | Matches stock images to menu items with no image, by name |
| `inventory:generate-delicato-template`, `inventory:import-delicato-items` | See §10 |
| `demo:seed`, `app:free-license-renew` | From the upstream product |

Known tenant data: DELICATO is `restaurant_id` 9, using item-mode tax-inclusive pricing (see AGENTS.md).

> These commands run without a logged-in user, so **global scopes are off** (§1). They filter by IDs themselves. Keep doing that in new ones.

---

## 15. Tests

- **`tests/Feature`** is mostly Jetstream scaffolding: auth, 2FA, profile, API tokens. The custom tests are:
  - `MenuItemBulkUploadTest` (7 tests)
  - `BackupModulesStructureTest` (2). It creates folders under the real `Modules/` directory.
  - `CustomerDisplayMultiDisplayTest` (7 tests marked with the deprecated `/** @test */` docblock, which PHPUnit 12 no longer discovers)
- **`tests/Unit/Modules`**: `RraEbmServiceTest`, `RraEbmSettingTest` and `RraProductSyncServiceTest`. These are the only tests of real domain logic.
- **There are no tests for the tax and totals engine** (§6). That engine is the riskiest code in the app.

> **Danger:** in `phpunit.xml` the sqlite `:memory:` lines are commented out, so tests run against the **MySQL database configured in `.env`**. Combined with `RefreshDatabase`, running `phpunit` locally **wipes that database**. Set `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:` (or point at a throwaway DB) before running tests.

Running `php artisan` locally is slow (see AGENTS.md). To check templates, compile Blade on its own with `scripts/check-blade.php` and `scripts/check-compiled-php.php`.

---

## 16. Known risks and tech debt

Ordered roughly by severity.

1. **`POST /deploy-webhook/{secret}`** (`routes/web.php:486`):
   - The default secret is `'changeme'` if `DEPLOY_SECRET` is not set.
   - The route runs `git pull`. If that fails, it **overwrites PHP files with content downloaded from a GitHub raw URL**.
   - Fix: set a long `DEPLOY_SECRET` on the VPS, remove the default, and delete the raw-download fallback. Or remove the route, since deploys are done over SSH.
2. ~~**Unauthenticated print endpoints, exposed across tenants.**~~ **Fixed in December 2026.** Anyone could render any restaurant's KOT through `/kot/{id}/preview` and overwrite print images through `/kot|order|report/png`. Those routes now require login or an upload allowance (§8). The dead `/receipt/{id}/preview` route was removed, and print-job updates are limited to the calling branch.
3. **Other unauthenticated endpoints:**
   - `GET /inventory-template/delicato` exposes a tenant's stock template.
   - `GET /api/partner/orders/{status?}` has no auth middleware. It depends on the session branch, so it probably errors rather than leaking data.
4. **A VPS password is still in git history.** `server.md` was added in `e5a67073` and removed in `74399238` ("Remove committed secrets"), but removing it from the working tree does not remove it from history. If that password hasn't been changed since, **change it**. If the GitHub repo is, or ever becomes, shared, purge the file from history (`git filter-repo`).
5. **`fix_module.php`** (untracked, repo root) connects to the production MySQL as root with an empty password. It holds no secret, but it implies remote root access to MySQL may be open. Check that it isn't, then delete the script.
6. **`ajax/pos/*` and `api/pos/*` skip `VerifyRestaurantAccess` and `CheckRestaurantPackage`.** A suspended or over-limit restaurant can keep using the POS through AJAX.
7. **The client's totals are stored as-is** for new draft and KOT orders. The server only recalculates when billing or adding a KOT (§7).
8. **`Modules/Inventory` is not in git**, and the scheduler calls a command that doesn't exist (§10).
9. **Totals logic is duplicated many times** (§6):
   - In item mode, `sub_total` is net on one path and gross on another.
   - In item mode, an order-level discount does not reduce the tax.
10. **`Stripe success` doesn't verify the payment status** (§9).
11. **`canceled` / `cancelled` mismatch** (§5).
12. **The session holds full models** (§1), so the request context can go stale after settings change.
13. **`.env.example` ships an `APP_KEY`.** Running `phpunit` wipes the dev DB (§15).
14. **Existing Waiter and Chef roles never got the December 2026 permission fix** (§4).
15. **The Envato purchase-code check is bypassed.** Commits from 2026-05-24 disabled the remote verification for core and modules. Keep this in mind when pulling upstream TableTrack updates through `app-update`, since an update could bring the check back.

---

## 17. Repository map of ad-hoc files

| Path | What it is | Tracked? |
|---|---|---|
| `_create_db.php`, `_reset_db.php` | Local PDO scripts that create, or drop and recreate, `hyamii_resto` | yes |
| `fix_module.php` | Inserts the RraEbm row into production DB. **Delete it.** | no |
| `check_data.php`, `check_vps.php`, `check_branch9.php`, `check_units.php`, `check_template2.php`, `verify_template.py` | One-off inspectors for module rows, package prices, and the DELICATO inventory and template. `check_branch9`, `check_template2` and `check_units` hard-code `/var/www/hyamii`. | no |
| `scripts/capture*.mjs`, `discover/inspect/verify/debug.mjs`, `build-video.mjs`, `dl-ffmpeg.mjs`, `gen-audio.ps1` | Tutorial pipeline: Chrome DevTools screenshots, then ffmpeg video with TTS audio. Output goes to `tutorial-screens/` (PNGs ch01–ch11, audio, `TUTORIAL-SCRIPT.md`). | no |
| `scripts/check-blade.php`, `check-compiled-php.php` | Standalone Blade and compiled-PHP linting | no |
| `scripts/upload-build-to-s3.js` | CDN upload of `public/build` | yes |
| `marketing/` | Markdown campaign kits: launch, reels scripts, month-2 and month-3 calendars, ad variants | no |
| `reels/` | Separate Remotion (TSX) project that renders social reels (`render-all.ps1`) | ignored |
| `html/` | Static HTML template source | ignored |
| `temp/` | Deploy and inspection shell scripts, and a copy of the template | no |
| `Hyamii-*.docx/pptx/xlsx`, `Hyamii-Social-Graphics/` | Business document library (pitch deck, business plan, playbooks, …) | no |
| `docs/superpowers/specs/` | Design specs for the customer-site redesign and the DELICATO inventory template | yes |
| `.agents/skills/` | Agent skill packs (Laravel, PHP, AI SDK) | yes |
| `3/` (contains `opencode.json`), `main.css` (empty) | Stray files | yes |
