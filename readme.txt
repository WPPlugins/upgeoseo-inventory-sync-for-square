=== UPGeoSEO Inventory Sync for Square ===
Contributors: upgeoseo
Tags: square, woocommerce, inventory, stock, sync
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps WooCommerce stock in step with the inventory in your own Square account, from the server.

== Description ==

UPGeoSEO Inventory Sync for Square connects a WooCommerce store to the store owner's own Square account. It is built
to keep each product's stock in WooCommerce equal to what Square counts as in stock at the location you choose,
minus a buffer you set. It matches products by SKU, and checks everything again every night. Nothing is added to the
storefront: no script, no style, no tracking. The plugin never takes payments.

**How it works.**

1. You connect your Square account on Square's own page, and choose the Square location to sync stock from.
2. Each WooCommerce product or variation whose SKU matches a Square item variation shows the stock Square counts at
   that location, minus a buffer you set.
3. A sale on your website is recorded in Square as sold, so your POS and your website draw from the same count. A
   cancelled or refunded order puts its units back in Square.
4. The plugin checks Square for changes every 5 minutes, and at once when Square reports a change. It runs a full
   reconciliation every night.

Square's count is the reference. Stock you edit by hand in WooCommerce is overwritten at the next sync, so change
stock in Square. A SKU that appears on more than one Square variation is reported on the settings screen and left
alone, never guessed.

**Start from your Square catalog.** If your products are in Square and not yet in WooCommerce, "Import products
from Square" creates them in one go: one WooCommerce product per Square item sold at your location, with its name,
description, images, categories, SKUs, price and stock, and a variable product with an "Option" attribute when the
item has several variations. A preview first shows what the import would create, link and skip, and why, and changes
nothing. A SKU that is already in WooCommerce is linked to Square and never created twice, so you can run the import
again safely. The new products are linked to Square at once, so the stock sync covers them.

**See that it works.** A "Sync health" card shows when Square last answered, the last failure in words, how often
Square asked the plugin to slow down, when stock was last synced, and any order whose sale or restock did not reach
Square. Every call to Square is written to WooCommerce's own log, and WP-CLI commands show the status, run a sync and
write a failed sale again. When you fixed such a sale's count in Square yourself, "Mark Square stock as fixed by hand"
on the order tells the plugin so, without writing anything to Square.

This is an independent plugin. It is not affiliated with or endorsed by Block, Inc. or Square.

= Requirements =

* WordPress 7.0 or newer
* WooCommerce 11.1 or newer
* PHP 7.4 or newer
* WooCommerce's stock management on: "Enable stock management" under WooCommerce → Settings → Products → Inventory.
* The site on https: Square's authorization only returns to secure addresses.

== Frequently Asked Questions ==

= How is this different from the official WooCommerce Square extension? =

The official extension also takes card payments through Square. This plugin never takes payments: it only keeps
stock in step, and works with any payment method your store uses. If you use both, turn on inventory sync in only
one of them.

= Does the plugin create orders in Square? =

No. The plugin creates no Square orders and does not call Square's Orders API. With the stock sync on, a sale of a
matched product on your website is recorded in Square as an inventory adjustment: the units move from in stock to sold
at the location you chose. When WooCommerce puts units back, for example for a cancelled order, that is recorded as an
adjustment too. So your website sales do not appear as orders in Square.

= Which products are synced? =

Simple products and product variations that have a SKU, whose SKU belongs to exactly one Square item variation, and
whose inventory Square tracks. The settings screen shows how many products matched, and how many did not and why.
Products without a SKU are never touched. A matched variation always keeps stock of its own: one that used its
parent product's stock gets "Manage stock" ticked with Square's count, and the parent's stock then covers only the
variations that are not matched.

= Can I create my WooCommerce products from my Square catalog? =

Yes. Under WooCommerce → Inventory Sync for Square, the "Import products from Square" card has Preview and Import
products; `wp upgeoseo-sq import` does the same from WP-CLI, and `--dry-run` previews.

* **What is created:** one product per Square item that is sold at the chosen location and is not archived. An item
  with one variation becomes a simple product; an item with several becomes a variable product with one attribute,
  "Option", holding the variation names. Each gets the item's name and description, the SKUs, the price and, when
  Square tracks the variation's inventory, its stock (minus your buffer).
* **Images:** the item's photos become the product's image and gallery, in Square's order, and each variation gets
  its own first photo. They are downloaded into your media library, with the product name as their alt text, after
  the products are made, so a large catalog shows its products a few minutes before their photos. A photo is
  downloaded once, also when you import again. Only JPEG, PNG, GIF and WebP images up to 10 MB from Square's image
  storage are kept; any other is skipped and reported, and the product is created without it.
* **Categories:** each Square category becomes a WooCommerce product category, with Square's parent categories as
  parents. A category you already have with the same name (letter case aside) under the same parent is used, not
  created again.
* **What is not:** modifiers, taxes, Square's kitchen categories, services, events, donations and gift cards. A
  variation without a SKU is skipped and listed, because a product without a SKU cannot be kept in step. Images and
  categories are brought in once, when the product is created: later changes in Square do not reach it.
* **Prices:** only in the store's currency. A Square price in another currency is left out and reported, never
  converted. A product with no price at all is created as a draft; the others are published.
* **Nothing twice:** a SKU already in WooCommerce is linked to Square, and its product is left as it is: no images and
  no categories are added to it. A SKU that appears on more than one Square variation is skipped and reported.
  Running the import again creates nothing new, and adds a variation that got its SKU since to the product the import
  made for its item.

The import runs in the background in batches; you can cancel it, and products already created stay. Run it while
your Square catalog is quiet. Turn the stock sync on to keep the new products' stock in step afterwards.

= What is the buffer? =

A number of units held back from every synced product. With a buffer of 2, a product Square counts 10 of shows 8 on
your website, which leaves a margin for sales made in your shop while a change is on its way.

= How do I know the sync works? =

The "Sync health" card on the settings screen shows when Square last accepted a call, the last failed call and the
last failed sync run in words, the calls of the last 24 hours with their error rate and rate-limit hits, when stock
was last synced in full, how far a full sync under way has got or how the last one ended, the stock changes still
waiting for Square, and the orders whose sale or restock could not be recorded in Square, each linked to its order.
Opening the card sends nothing to Square.

= Does it work with a large catalog? =

Yes. The full sync (every night, on Sync now, and when you turn the sync on) runs in short background steps of a few
seconds each: first Square's catalog, then your products, then Square's counts. Each step stores where it stopped and
the next one goes on from there, so a store with tens of thousands of SKUs finishes on shared hosting, and two full
syncs never run at once. If Square's catalog could not be read to its end (more than 100,000 item variations), no
product is changed and the Sync health card says so.

= What happens when I change an order's items? =

When you add units to an item, remove units, add an item or remove one on a processing, completed or on-hold order,
WooCommerce changes the product's stock, and the plugin records the same change in Square, as a sale or as units back
in stock. This works from the order screen and from WooCommerce's REST API. When the order is later cancelled or
refunded, Square gets back only the units it was told were sold.

= What does the plugin write to the log? =

Every call to Square and to the UPGeoSEO connection service goes to WooCommerce's own log, under WooCommerce →
Status → Logs, source upgeoseo-inventory-sync-for-square: the address path, the answer's status, Square's error code
and message, and how long it took. So do the plugin's decisions, such as a sale that will be tried again in a few
minutes. The access token and the secret your site shares with UPGeoSEO are never written, and no customer data is,
because the plugin sends none to Square.

The setting "Log request and response bodies", off by default, also keeps what was sent to Square and what Square
answered, for troubleshooting: your catalog's item variations, stock counts, and your locations' details, such as
their address. WooCommerce removes old entries after its log retention period (30 days unless you change it under
WooCommerce → Status → Logs → Settings).

= Can I check or run the sync from the command line? =

Yes, with WP-CLI:

* `wp upgeoseo-sq status` shows the connection, the sync settings and the same health as the card.
* `wp upgeoseo-sq status --order=<ID>` shows an order's stock changes waiting for Square, and the ones that failed.
* `wp upgeoseo-sq sync` runs a full sync now, in the command itself, with a line per step.
* `wp upgeoseo-sq import` creates WooCommerce products from your Square catalog, with their images and categories;
  `--dry-run` only counts what it would do.
* `wp upgeoseo-sq resend --order=<ID>` writes an order's failed stock changes to Square again. Add `--now` to write
  them at once.
* `wp upgeoseo-sq settle --order=<ID>` marks an order's failed stock changes as fixed by hand in Square, and writes
  nothing to Square. Add `--item=<item ID>` to settle one order item only.

= A sale could not be recorded in Square. What now? =

The order gets a note and the Sync health card lists it, linked to the order. Until you choose one of the two ways
below, your website keeps holding the sale's units back, so it shows less stock than Square.

* **Square never got the change.** When the cause is fixed (for example, you connected Square again), write it again
  with `wp upgeoseo-sq resend --order=<ID>`. A change that may already have reached Square is sent with the same key,
  so Square applies it only once.
* **You already fixed the count in Square by hand.** Open the order and choose "Mark Square stock as fixed by hand"
  under Order actions, then Apply, or run `wp upgeoseo-sq settle --order=<ID>`. Nothing is written to Square: the
  plugin stops holding the units back, reads Square's count at once and sets your website's stock from it. Do not
  resend then, or Square would count the sale twice.

A change still waiting for another attempt is not listed yet: wait until the card lists the order before you fix the
count in Square.

= What if the plugin is turned off when an order is placed? =

Sales made while the plugin is deactivated are not recorded in Square. Adjust those counts in Square.

= Do I need an UPGeoSEO account? =

No. Connect registers your site with the UPGeoSEO connection service automatically, with no sign-up and no payment.

= Why does Connect go through UPGeoSEO? =

Square does not let apps like this one ask you for your Square access token. Instead, you approve the app on Square's
own page, and Square's rules keep that long-lived authorization on the app developer's server, not on your website.
The plugin then gets a short-lived access token from that server and reads Square directly.

= Does it slow down my store? =

No. The plugin adds nothing to the pages your customers see.

= What happens when I delete the plugin? =

Deleting the plugin from the Plugins screen first asks UPGeoSEO to revoke the Square authorization, then removes every
setting and every piece of data it stored, on every site of a network. WooCommerce's own data is not touched, and the
products, images and categories an import created stay. Entries in WooCommerce's log stay until WooCommerce's log
retention removes them.

== Screenshots ==

1. The connection card: the connected Square business, its location and the authorization's status.
2. The stock sync card: the location stock is read from, the buffer, and what matched by SKU.
3. The sync health card: the last accepted call, the calls of the last 24 hours, and the stock changes waiting for Square.
4. The import card: create WooCommerce products from your Square catalog, with a preview that changes nothing.

== External services ==

The plugin sends nothing anywhere until you click Connect on its settings screen. After that it uses these external
services:

**Square API** (connect.squareup.com), run by Block, Inc. The plugin reads your Square business profile (its name,
country and currency), your list of locations, your Square catalog's item variations (their ids, SKUs and whether
Square tracks their inventory), and the inventory counts of the location you chose. When you start an import or its
preview, it also reads your Square catalog's items (their names, descriptions, variations, prices, categories, images
and the locations where they are sold). It writes an inventory adjustment for each sale made on your website and each
unit an admin adds to an order (units sold), and for each cancelled or refunded order and each unit an admin removes
from one (units back in stock). Each request carries the access token of your
Square connection, the location id, the catalog object ids it asks about and, for an adjustment, the number of units
and the time of the sale. No customer data is sent to Square.

**Square Sandbox API** (connect.squareupsandbox.com), run by Block, Inc. The same requests as above go there instead,
and only when you connect a Square Sandbox test account. A live Square account never uses it.

* Terms of service: https://squareup.com/legal/general/ua
* Privacy policy: https://squareup.com/legal/general/privacy

When an import creates a product, the plugin downloads the item's images from Square's image storage
(items-images-production.s3.us-west-2.amazonaws.com, on Amazon Web Services, which Square uses for catalog images;
items-images-sandbox.s3.us-west-2.amazonaws.com for a Square Sandbox test account), at the addresses Square's
catalog gives. These downloads carry no access token and none of your store's data; the
image host sees your server's address, like any web server it is fetched from. A preview downloads nothing.

* Terms of service: https://squareup.com/legal/general/ua
* Privacy policy: https://squareup.com/legal/general/privacy

**UPGeoSEO** (square.upgeoseo.com), run by the plugin's author. Square's rules keep the long-lived authorization of a
Square account on the app developer's own server. When you click Connect, the plugin sends your site address, the
address of its settings screen, the address at which UPGeoSEO tells your site that its Square inventory changed, the
plugin version, the Square environment (Production or Sandbox) and the set of permissions it asks for; your browser
then goes through Square's own authorization page. Afterwards the plugin asks UPGeoSEO for a current access token
when you connect or recheck, about once a day, and after Square rejects a token, and for the connection's status
when you recheck. Every such request is signed with a secret shared only by your site and UPGeoSEO. UPGeoSEO keeps the authorization, refreshes it,
and tells your site when its Square inventory changed. When you disconnect or delete the plugin, the plugin asks
UPGeoSEO to revoke the authorization. Your products, stock and orders are not sent to UPGeoSEO.

* Terms of service: https://square.upgeoseo.com/terms
* Privacy policy: https://square.upgeoseo.com/privacy

== Changelog ==

= 1.0.0 =
* First stable release. Nothing changes from 0.8.0 except the version.

= 0.8.0 =
* The full sync runs in short background steps (Square's catalog, your products, then the counts), each going on from
  where the last one stopped, so a large catalog finishes on shared hosting. A full sync and a catalog change never
  run at the same time; one asked for during a run starts right after it.
* A full sync whose read of Square's catalog stopped before its end changes no product, instead of marking the
  products it had not reached as not found in Square. A check for changes that could not read them all keeps its
  place and queues a full sync.
* Units an admin adds to or removes from an order item, and items added to or removed from a processing, completed or
  on-hold order, are recorded in Square. A cancelled or refunded order gives Square back only the units it was told
  were sold.
* The Sync health card and `wp upgeoseo-sq status` show how far a full sync has got, or how it ended.
  `wp upgeoseo-sq sync` prints a line per step.

= 0.7.1 =
* A matched variation whose stock its parent product managed now manages its own stock, holding Square's count. The
  parent's stock is never written.
* An older Square count no longer replaces a newer one: each product keeps the time of the last count applied, so a
  full sync that read before a sale was written cannot undo it.
* Sales still queued when the plugin is deactivated are kept on their orders, with a note, for
  `wp upgeoseo-sq resend` or "Mark Square stock as fixed by hand".
* A cancelled order whose sale never reached Square no longer sends a restock to Square.
* A checkout and a sale's write at the same moment no longer lose a pending unit, and two sync runs, two settles or
  two copies of one change signal arriving at once no longer both go through.
* Disconnecting turns the sync off. A catalog change in Square sets the stock of the products it newly matched at
  once.
* The sync refuses to turn on while WooCommerce's stock management is off, and the sync card says where to turn it
  on.
* An import that stopped between a variable product and its variations completes that product on the next run
  instead of creating a second one.

= 0.7.0 =
* The import brings each item's images along: the product's image and gallery in Square's order, and each
  variation's own photo, downloaded once into the media library with the product name as alt text.
* The import puts each product into the WooCommerce categories of its Square categories, with Square's parents. A
  category you already have with the same name under the same parent is used, not created again.
* Images are downloaded in their own short background steps after the products are made, only from Square's image
  storage, and only JPEG, PNG, GIF or WebP up to 10 MB. A photo that cannot be downloaded is skipped and reported; the
  product is created without it.
* The preview, the import card and `wp upgeoseo-sq import` count the images and categories, with the reasons.

= 0.6.0 =
* "Import products from Square": creates WooCommerce products from the Square items sold at your location, with their
  names, descriptions, SKUs, prices and stock, as simple products or as variable products with an "Option" attribute.
* A preview that counts what the import would create, link and skip, with the reasons, and changes nothing.
* A SKU already in WooCommerce is linked, never created twice; a SKU on several Square variations and a variation
  without a SKU are skipped and reported. Running the import again creates nothing new.
* The imported products are linked to Square at once, so the stock sync covers them.
* `wp upgeoseo-sq import` and `--dry-run`; the import's calls are in the log, and a failed import shows on the Sync
  health card.

= 0.5.1 =
* On the order screen, an item whose stock change did not reach Square now reads "Square: Sale not recorded" or
  "Square: Restock not recorded" instead of an internal field name.

= 0.5.0 =
* "Mark Square stock as fixed by hand", in the order screen's Order actions, and `wp upgeoseo-sq settle`: when you
  fixed a failed sale's count in Square yourself, the plugin stops holding its units back and sets the stock from
  Square's count again, without writing anything to Square.
* The order note of a failed stock change, and the Sync health card, say which way fits: resend when Square never got
  the change, mark as fixed when you fixed the count in Square by hand.

= 0.4.1 =
* The call log no longer needs PHP's mbstring extension to shorten a long body.

= 0.4.0 =
* Every call to Square and to the connection service, and every retry decision, is written to WooCommerce's log
  (WooCommerce → Status → Logs). The access token and the site secret never are.
* "Log request and response bodies": an optional, off-by-default setting for troubleshooting.
* A "Sync health" card: the last accepted and failed calls, rate-limit hits, the last successful sync and the last
  failed run, the stock changes waiting for Square, and the orders whose changes failed.
* WP-CLI: `wp upgeoseo-sq status`, `status --order`, `sync` and `resend`.
* A failed sale or restock is kept on its order, so it can be written again without a duplicate in Square.
* Deleting the plugin also removes its marks on order items.

= 0.3.0 =
* Stock sync: products are matched to Square item variations by SKU, and show Square's count at the chosen location
  minus a buffer.
* Sales on your website are recorded in Square, and cancelled or refunded orders put their units back.
* Changes reach your store within 5 minutes, at once when Square reports them, and a full reconciliation runs every
  night.
* The settings screen shows what matched, when the sync last ran, and any sale that could not be recorded in Square.

= 0.2.0 =
* Connect your Square account through Square's own authorization page, with no UPGeoSEO sign-up.
* The settings screen shows the Square business, the authorization's status and when it was refreshed, and lets you
  choose the Square location to sync stock from, recheck, or disconnect.
* Disconnecting, and deleting the plugin, revoke the Square authorization.

= 0.1.0 =
* The plugin's foundation: WooCommerce compatibility declarations (HPOS, cart and checkout blocks), the settings
  screen under WooCommerce, and a complete clean-up on delete.

== Upgrade Notice ==

= 1.0.0 =
First stable release. Updating from a development build keeps your connection, settings and every order's sync state.

= 0.8.0 =
Large catalogs sync in short steps, and an admin's changes to an order's items reach Square. Nothing to do on update.

= 0.7.1 =
Fixes for the stock sync. Matched variations that used their parent product's stock now get stock of their own, and
the sync needs WooCommerce's stock management turned on.

= 0.7.0 =
The import now brings your Square items' images and categories along. Nothing to do on update: products you already
imported are not changed.

= 0.6.0 =
Import your products from Square. Nothing to do on update: the import runs only when you start it.

= 0.5.1 =
Clearer labels on order items whose stock change did not reach Square.

= 0.5.0 =
Mark a failed stock change as fixed by hand in Square, from the order or WP-CLI. Nothing to do on update.

= 0.4.1 =
A fix for sites without PHP's mbstring extension that turned on body logging.

= 0.4.0 =
The call log, the Sync health card and WP-CLI commands. Nothing to do: body logging stays off until you turn it on.

= 0.3.0 =
The stock sync. Turn it on under WooCommerce → Inventory Sync for Square. If you connected Square with 0.2.0, connect
again so the plugin may record your website sales in Square.

= 0.2.0 =
Connect your Square account and choose the location to sync from.

= 0.1.0 =
The first version: the foundation of the plugin, with no connection yet.
