## Pushwoosh extension for Magento2
<!--Name of the project -->

Compatible with Community Edition, Commerce and Cloud.  
Pushwoosh extension gives you cross channel marketing automation.

### Features:
* Customer sync
* Orders sync
* Abandoned cart sync
* Recurring deliveries as an object tag and events (optional module)
* UTM and click ID attribution of orders and carts

### Pushwoosh UserID
Stores → Configuration → Pushwoosh → General → **UserID** picks the customer attribute sent as the Pushwoosh UserID
(default: Email). Only text attributes are offered, plus Customer ID; names, passwords, Magento's service fields and
attributes shoppers fill in themselves (registration, account edit) are hidden. The value must be unique per customer:
customers sharing it merge into one Pushwoosh user. Customers with an empty value are sent with their email; a guest
order or cart placed with a registered customer's email gets that customer's UserID.

The storefront passes the new UserID to the Web SDK on the next page a logged-in customer opens. Already synced
contacts are **not** resent when the setting changes: the customer cron picks up only customers edited since its last
run. After switching the attribute, select the customers in Customers → All Customers → Actions → **Sync to Pushwoosh**,
otherwise their email/SMS contacts keep the old UserID while new orders and carts arrive with the new one.

### App device (HWID)
Stores → Configuration → Pushwoosh → Customer → **Mobile App HWID Attribute** (e.g. `hwid_mobile`) and **Website HWID
Attribute** (e.g. `hwid_web`) name the customer attributes where the mobile app and the website store the Pushwoosh
device HWID (`getHWID` of the SDK; the web one is prefixed with the app code). Every customer sync calls `registerUser`
with each filled HWID and the customer's UserID, so the devices join the same Pushwoosh user as the email, SMS and
WhatsApp contacts. An empty attribute skips the call. The device must already be registered in the store's Pushwoosh
project (the SDK does it on start); an unknown HWID is answered 200 and links nothing, so check the result in User
Explorer, not in `var/log/pushwoosh.log`. The attributes are written on the shopper's behalf, so a shopper who puts
another person's HWID there moves that device to their own profile; keep them off the shopper's forms.

### Order device and channel
Stores → Configuration → Pushwoosh → Configuration → Order Sync Configuration, default scope:
- **Order HWID Column** (default `hwid`) — the `sales_order` column with the HWID of the device that placed the order.
  When it holds a value, `PW_OrderCreated` / `PW_OrderUpdated` / `PW_OrderCanceled` are posted for that device; when
  the column is empty or missing, for the customer's email contact as before.
- **Order Source Column** (default `source`) — the `sales_order` column with the order channel (e.g. `website`,
  `mobileapp`), sent as the `source` attribute of order events; empty or missing gives `"1"` (a string, so an order
  without a channel cannot type the attribute as Integer).

Both columns are filled by the store (or the app backend), the module only reads them; clear a setting to turn it off.
Pushwoosh fixes an event attribute's type when the attribute is first created and silently drops values that do not
fit it. Projects that already received order events have `source` as Integer, so text channels would be lost: delete
`PW_OrderCreated`, `PW_OrderUpdated` and `PW_OrderCanceled` in that project (Control Panel → Events) before the first
order with a text channel, and they are recreated with `source` as String. Deleting an event also breaks the
journeys, segments and statistics built on it: rebuild them after the events are recreated. Each event types its
attributes on its own, and a whole or zero amount types a sum as Integer, so create the three events by hand right
after deleting them (Control Panel → Events): `source` String, `totalPrice`, `shippingAmount`, `taxAmount`,
`discountAmount` Price. Otherwise check the types of all three events once each has arrived.

### Order coupon
`PW_OrderCreated`, `PW_OrderUpdated` and `PW_OrderCanceled` carry `couponCode`, the coupon applied to the order, in
the letter case set in the cart price rule, however the shopper typed it; if the coupon has been deleted since, as the
shopper typed it. An order without a coupon has no such attribute. Add `couponCode` as String to the three events by
hand (Control Panel → Events) before the first order with a coupon: Pushwoosh guesses the type from the first value,
so a code that looks like a date (`2026-01-01`) or a version (`1.2.3`) would make it Date or Version, and ordinary
codes would then be dropped.

To end a journey on an order with the same coupon, set the matching in both places:
- **Trigger-based entry**: **Multiple active sessions per user**, with the coupon attribute of the entry event as the
  session identifier;
- **Conversion goal** `PW_OrderCreated`: `couponCode` in **Multi-session attribute matching**, and
  **End journey after this event**.

The attribute names may differ, the values must be equal, letter case included. Without the matching in either place any
order counts as the goal, with another coupon or with none; with it in one place only, the order with that coupon is
not counted.

### Recurring deliveries (module Pushwoosh_Delivery)
For shops that keep recurring deliveries (subscriptions) of a customer in the table `pushwoosh_customer_delivery`,
created and filled by the shop itself:

| Column | |
|---|---|
| `entity_id` | row ID |
| `customer_id` | Magento customer ID |
| `region`, `acw_customer_id` | city database and the customer ID in it |
| `next_delivery_date` | datetime |
| `delivery_status` | only `active` rows are sent |
| `subscription_id` | optional, `varchar(255)` NULL: the subscription's own ID, unique within the customer and never changed |

Without `subscription_id` two subscriptions with the same region, ACW ID and date look the same in the tag and in the
events. Add the column before `setup:upgrade`; added later, it needs one more `setup:upgrade`, or the events go
without the ID. Drop it only together with a `setup:upgrade` right after: until then the triggers fail every write to
the table. Fill the ID in existing rows after that `setup:upgrade`: the next minute's cron resends the tag and posts no
events. An ID filled earlier, while the triggers do not know the column, reaches the tag only with the customer's next
sync or the hourly resync.

Stores → Configuration → Pushwoosh → Recurring Deliveries → **Send Deliveries** = Yes, per store view:
- **Object tag.** Every customer sync sends all active rows as one user-specific tag (default name `subscriptions`),
  one object per row: `subscription_id` (when filled), `region`, `acw_customer_id`, `next_delivery_date`, `status`. The tag is replaced as a whole;
  a customer whose last active row is gone gets an empty list. Pushwoosh creates the tag on the first value when the
  account allows tag auto-creation and object tags: user-specific Object list, field types guessed from that value
  (`acw_customer_id` and `subscription_id` of digits → Integer, `next_delivery_date` → Date, the rest String); fields that show up later are
  added. A value that no longer fits the types (e.g. a non-numeric ID) rejects the whole new value and the stored one stays, so create the tag by hand
  with `acw_customer_id` and `subscription_id` as String if such IDs are expected. Pushwoosh keeps up to 100 objects and 64 KB per value.
- **UserID.** The ACW customer ID of the first active row (e.g. `1000123`, the value the mobile app passes to
  `setUserId`) fills the customer attribute `pw_user_id` once; later rows
  never change it, since a new UserID splits the Pushwoosh profile and its event history. Choose
  **Pushwoosh UserID (pw_user_id)** in General → UserID to send it; a customer without one keeps the email. Only
  the admin, the cron and CLI scripts can change `pw_user_id`; any other save (storefront, REST and async REST, SOAP,
  GraphQL) keeps the stored value.
- **Events** (needs **Send Delivery Events** = Yes, the default). Magento triggers on the table write every insert,
  update and delete to the changelog `pushwoosh_customer_delivery_cl`, whatever writes the row (the shop's code or
  plain SQL). The cron `pw_delivery_changes_cron_job` (every minute, up to 2000 changes a run, apart from Magento's
  indexer crons) resends the customer's tag, posts the events below and deletes the sent rows of the changelog.
  While Pushwoosh is unreachable or answers 429, 502, 503 or 504 a change is retried by the next runs without a limit;
  after five 500 answers in a row it is skipped with an error in the log. Both crons run in their own cron group `pushwoosh_delivery`,
  in a separate process. Events:
  - `PW_SubscriptionStarted`: an active row is added, or a row becomes active;
  - `PW_SubscriptionCanceled`: an active row becomes inactive (`reason` = `status`) or is deleted (`reason` = `deleted`);
  - `PW_DeliveryDateChanged`: `next_delivery_date` of an active row changes (`previous_next_delivery_date`).

  Attributes: `subscription_id` (when filled), `region`, `acw_customer_id`, `next_delivery_date`, `status`. Update rows in place: a row deleted and
  inserted again is sent as a cancel and a start.
- **Safety net.** The cron `pw_delivery_resync_cron_job` (hourly) resends **Customers Resent per Hour** customers in
  turn (default 2000): those of the table and those that were sent a non-empty tag, so a change the triggers missed,
  a truncated table included, reaches the tag within one round. Customers waiting for `PW_CustomerRegistered` are
  left to the Customer module.

Every `bin/magento setup:upgrade` creates the triggers anew when the table exists, and when it does not, drops the view's subscription so the upgrade does not fail; a
table added or recreated later needs one more `setup:upgrade`. Shops without the table are not affected: leave **Send Deliveries** off or disable the module
(`bin/magento module:disable Pushwoosh_Delivery`). The changelog columns (operation, old values) need Magento 2.4.4+.

### Attribution (UTM and click ID)
Stores → Configuration → Pushwoosh → Attribution (UTM and click ID), per store view:
**Send Attribution with Orders and Carts** (default Yes) and **Attribution Cookie Lifetime, Days** (default 30).
- **Storefront.** A script on every page reads `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `utm_term`
  and the first of `gclid` / `fbclid` / `ttclid` from the URL and keeps them in the first-party cookie
  `pw_attribution` (`path=/`, `SameSite=Lax`, `Secure` on https). Last touch: a visit with any of them replaces the
  cookie whole, a visit without them leaves it alone. It runs in the browser, so pages from the full-page cache or
  Varnish count too. Values are stripped of control characters and emoji and cut to 255 characters; when non-Latin
  text would make the cookie exceed 4 KB, the longest UTM values and the landing path are shortened further. The click
  ID is never cut: up to 512 characters it is kept whole, a longer one is dropped with its type. The script is rendered with
  Magento's CSP-safe renderer, so it runs on checkout too.
- **Cart and order.** Every cart save from the shopper's browser and the order placement copy the cookie into the
  columns `pw_utm_source`, `pw_utm_medium`, `pw_utm_campaign`, `pw_utm_content`, `pw_utm_term`, `pw_click_id`,
  `pw_click_id_type`, `pw_landing` of `quote` and `sales_order`; an order placed without the cookie takes its cart's
  values (multishipping orders included). Orders and carts reach Pushwoosh later by cron or queue, so the events use
  these columns, not the cookie. Admin orders stay empty. A REST or GraphQL order without the cookie (the mobile app)
  is empty unless its cart was saved earlier from a browser that had the cookie: then it carries that cart's values.
- **Events.** `PW_OrderCreated`, `PW_OrderUpdated`, `PW_OrderCanceled`, `PW_AbandonedCart` and
  `PW_AbandonedCartUpdate` get `utm_source` … `utm_term`, `click_id` and `click_id_type` (`google`, `meta`, `tiktok`);
  empty ones are left out. Group by them in Control Panel → Events.
- **`source`.** Order events carry the order channel from **Order Source Column** (see Order device and channel), or the
  `"1"` without it; it is not the traffic source: use `utm_source`, or Purchase sources (`source_type` /
  `source_name`, set by Pushwoosh).

With the setting off the cookie is not written and the events carry no attribution.

### Web notifications token
Since 1.0.3 the server **API Key** is no longer printed in storefront pages. The storefront Web SDK takes an
optional **Device** API token instead: Stores → Configuration → Pushwoosh → Web Notifications → **Web SDK Token**
(create it in Pushwoosh Control Panel → Settings → API Access). Web push works without it. The token is required
only when the application checks Device API tokens (the setting Pushwoosh support switches on); then the
storefront stops registering subscribers until the token is set.

### On-site recommendations
Stores → Configuration → Pushwoosh → Web Notifications → **On-site Recommendations** = Yes:
- opens the Pushwoosh onsite recommendations feed for the application (a call with the API Key, limited to the
  origins of this Magento's storefronts) and shows a "You viewed / Popular right now" block on the 404 page;
- needs the products in Pushwoosh Product Catalog (a feed URL, e.g. a Google Merchant or YML export).

More blocks: Content → Widgets → **Pushwoosh Recommendations**: strategy (viewed / bestsellers / bought together),
fallback, titles, number of products, block ID for analytics. "Bought together" anchors on the product shown on a
product page, and on the first cart item on the cart page; the block never offers what is already in the cart there
or the product on screen. With Web Notifications on, every product page sends `PW_ProductView` (the input of "viewed" and of
the product pairs). The blocks are rendered by the Web SDK, version 3.79 or newer.

### Upgrading from the Omotech build
Some shops run an early build of this extension under the `Omotech_*` module names (`app/code/Omotech`). Settings
are stored under the same `pushwoosh/*` paths, so they survive the switch. Never keep both builds enabled: every
event would be sent twice and the storefront would load the Web SDK twice.
1. Back up the database, then `bin/magento maintenance:enable`.
2. `bin/magento module:disable Omotech_Core Omotech_AbandonedCart Omotech_Customer Omotech_Order Omotech_Web`
   and remove `app/code/Omotech` (or `composer remove` the package it came from).
3. Install this extension (below), run `bin/magento setup:upgrade`, `setup:di:compile`,
   `setup:static-content:deploy` (production mode) and `cache:flush`, then `maintenance:disable`.
4. Check Stores → Configuration → Pushwoosh: the API Key and Application Code are kept. Set the
   **Web SDK Token** (new in 1.0.3) if the application checks Device API tokens.

The customer attributes `pw_customer_id` and `pw_sync_status` and the `quote.pw_sync_status`/`pw_synced_date`
columns are reused as they are. The data patches run again under the new names and only update the existing
attributes. Old rows in `setup_module` and `patch_list` named `Omotech*` are harmless; delete them if you want a
clean table.

### Composer install the package
```
composer require pushwoosh/magento2-integration
```
Run Magento setup to install the module
```
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:clean
```
If you keep the compiled code (`setup:upgrade --keep-generated`, usual in production mode), compile first:
`module:enable` → `setup:di:compile` → `setup:upgrade --keep-generated`. Without the compile step the first upgrade
over an old `generated/` fails with `pushwoosh_customer_delivery view does not exist`; run `setup:upgrade` once more
and it passes.

### Country and City
Contacts are registered from the Magento server, so the extension switches off Pushwoosh's IP-based location
(`No-Auto-Tags`) and sends the `Country` and `City` tags itself: the country and city of the default billing
address, or only the store's default country (Stores → Configuration → General → Country Options) when there is
no address. Before 1.0.11 every contact got the location of the server's IP.

### Queue consumers
Customer saves are sent to Pushwoosh by the `pushwoosh.*` MySQL queue consumers, so they must run:
`cron_consumers_runner` in `app/etc/env.php`, or on Adobe Commerce Cloud (consumers are off there by default)
```
stage:
  deploy:
    CRON_CONSUMERS_RUNNER:
      cron_run: true
      max_messages: 1000
      consumers:
        - pushwoosh.customer.registered
        - pushwoosh.customer.sync
        - pushwoosh.subscriber.sync
        - pushwoosh.order.sync
```
in `.magento.env.yaml`. If the shop already lists its consumers there (or in `cron_consumers_runner.consumers` of
`env.php`), add these four to that list; `consumers: []` means every consumer in the shop, so use it only where the
list is empty already. Without consumers new registrations still go out via `pw_customer_registration_cron_job`
(every 5 minutes), and the admin shows a notice once queued messages wait longer than 15 minutes.
A registration older than 24 hours is synced as a contact only, without `PW_CustomerRegistered`.

<!-- Write description here -->

## System Requirements
* PHP 8.0–8.4
* Magento 2.4.4 or later (the first 2.4 release on PHP 8; Magento 2.3 runs on PHP 7 only)
* Magento cron running (`bin/magento cron:run`)
* Magento's MySQL message queue (`Magento_MysqlMq`, on by default) with the `pushwoosh.*` consumers running, see
  [Queue consumers](#queue-consumers); the extension's queues use `connection="db"`, RabbitMQ is not needed
* `giggsey/libphonenumber-for-php`, installed by Composer with the extension
