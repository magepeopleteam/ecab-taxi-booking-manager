=== E-cab Taxi Booking Manager for Woocommerce ===
Contributors: magepeopleteam, hamidxazad, aamahin, raselsha
Author URI : https://mage-people.com
Tags: Taxi booking, Cab booking, Ride booking , Chauffeur service, Airport transfer, Distance based pricing, Fare calculator, Car booking, Map Booking, Limousine service, Transportation, Dispatch system
Requires at least: 5.3
Stable tag: trunk
Tested up to: 7.1
Requires PHP: 7.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
	
Taxi Booking & Cab Booking for WooCommerce. Chauffeur service with fare calculator, distance pricing, and OpenStreetMap. Perfect for airport transfers.

== Description ==

E-cab is a professional Taxi Booking and Chauffeur Service plugin for WooCommerce. Automate your business with a precise fare calculator, distance-based pricing, and integrated map support (OpenStreetMap and Google Maps).
Whether you offer airport transfers, luxury chauffeur services, or local cab bookings, this system handles everything from ride scheduling to secure checkout. Give your customers a seamless way to book rides online with real-time price estimation and automated dispatch management.

== See E-cab in Action ==

https://www.youtube.com/watch?v=N1NlvhcJ7D8

Note: This video demonstrates the full ecosystem. Advanced features like the Driver Panel, Geo-Fencing, and Google Calendar Sync are available in the Pro Version:
https://mage-people.com/product/wordpress-taxi-cab-booking-plugin-for-woocommerce/

## Make Yourself Comfortable With:
🧶 [View Live Taxi Booking Demo](https://ecabtaxi.com/)
👉 [Plugin Documentation](https://docs.mage-people.com/plugins/ecab/overview)

## Why Choose E-cab? (Key Features):
**🗺️ Multiple Map Providers**
OpenStreetMap Integration (FREE): Use OpenStreetMap with no API costs or Google API key required! Includes full route mapping and distance calculation.
Google Maps API: Integration with faster place search and global address autocomplete. Choose your preferred provider in settings.

**💵 Smart Fare Calculation**
Automatic fare calculation based on distance, time, or custom criteria. Automate your pricing and eliminate manual quoting.

**⏱️ Flexible Booking Options**
Provide customers with the flexibility to choose immediate pickups or pre-scheduled rides according to their travel plans.

**🛠️ Pricing Model Tabs**
Easily switch between different pricing models (Hourly, Distance, or Manual) using a sleek tabbed interface for a better user experience.

**💰 WooCommerce Integration**
Fully integrated with WooCommerce. Securely accept payments using any gateway like Stripe, PayPal, or local providers.

**🛠️ Gutenberg & Elementor Support**
Easily add booking forms using the dedicated Site Editor (Gutenberg) block or Elementor widget. No coding required.

**📍 Google Address Autocomplete**
Enhance the booking experience with auto-suggestive address suggestions for customers to ensure location accuracy.

**📰 Customizable Rates**
Set up custom rate plans, allowing you to tailor pricing based on different zones, distances, or vehicle types.

**⌚ Establish Operating Hours**
Define specific operational schedules for your transportation services or opt for 24-hour availability.

**🤹 Efficient Booking Management**
Manage all taxi bookings directly from your WordPress dashboard, with the ability to view, modify, or cancel orders instantly.

**💦 Fully Responsive Design**
Designed to be mobile-first, offering a smooth and professional booking experience across smartphones, tablets, and desktops


## Pro Features (Available in Pro Version):

**📧 📅 Google Calendar Integration **
Automatically sync booking details to the admin’s Google Calendar. Customers also receive a link to add the trip to their own personal calendars.

**📧 Email & PDF Customization**
Receive professional order confirmations and automatically deliver PDF receipts/invoices to customers after successful payments.

**⏳ Paid Wait Time Option**
Offer extra waiting time for users with automated pricing. Perfect for airport pickups where flight delays or luggage collection take extra time.

**🛒 Advanced Checkout Fields**
Customizable checkout fields let you add, edit, or delete personal info fields, ensuring you collect specific data (like flight numbers) before the ride.

**🚩 Operation Areas & Geo-Fencing**
Designate specific transport operation areas on the map. Use Geo-Fencing to set different pricing for intercity and intracity zones.

**🚍 Driver Management Panel**
A dedicated panel for admins to assign vehicles to drivers. Drivers can track service status, and automated emails notify all parties of any changes. 

**🔢 Quantity & Interval Booking**
Set the quantity of available transport with specific booking time intervals to prevent overbooking and manage fleet availability.

**✈️ Specialized Airport Transfer Shortcodes**

Fixed Route Shortcode: Show fixed pickup and drop-off points from specific operation areas (e.g., Downtown to Airport).

Zone-to-Point Shortcode: Allow pickups from an entire operation area with drop-offs at specific designated places.

**🏷️ Hybrid Pricing Logic**
Use a specialized shortcode to charge a fixed price within an operation area, manual pricing for specific destinations, and distance/duration pricing for all other locations.

**📋 Comprehensive Order Management**
An advanced order list view that allows you to edit orders, manually change drivers, and manage the full lifecycle of every booking.

## Available Addons:

**⏰ [Peak Hour Addon](https://mage-people.com/product/taxi-peak-hour-pricing-addon/)**
Set peak hour pricing by date range and specific time range

**🚗 [Distance Based Tier Pricing Addon](https://mage-people.com/product/distance-based-tier-pricing-for-e-cab)**
Add distance-based tiered pricing to your E-Cab rides. Automatically adjust fares by trip length for flexible and fair ride costs.

**Third-Party Services:**
**OpenStreetMap (Default - FREE)**: The plugin uses OpenStreetMap by default, which is completely free and requires no API keys. OpenStreetMap provides route mapping, distance calculation, and address search functionality at no cost.

**Google Maps API (Optional)**: If you choose to use Google Maps, this plugin relies on the Google Maps API, a service provided by Google, Inc. Google Maps offers faster place search and more places than OpenStreetMap. Please note that your usage of Google Maps constitutes acceptance of Google's terms and policies.

**Link to Google Maps API:**
For more information about the Google Maps API, visit: [Google Maps API Link](https://developers.google.com/maps/documentation/javascript/get-api-key)

**Terms of Use:**
Review the Google Maps API terms of use: [Google Maps API Terms of Use Link](https://developers.google.com/maps/terms-20180207)

**Privacy Policy:**
Understand how Google handles your data through the Maps API: [Google Privacy Policy Link](https://policies.google.com/privacy)

== Installation ==
Download the ecab-taxi-booking-manager.zip file from the WordPress plugin repository.
Log in to your WordPress admin dashboard.
Navigate to "Plugins" > "Add New."
Click the "Upload Plugin" button at the top of the page.
Choose the ecab-taxi-booking-manager.zip file and click "Install Now."
Once installed, click "Activate" to enable the Ecab Taxi Booking Manager WordPress plugin.

**Note**: The plugin works out of the box with OpenStreetMap (no API key required). If you prefer to use Google Maps, you can configure your Google Maps API key in the plugin settings.

== Guideline ==
Shortcode:
[mptbm_booking price_based='dynamic' form='horizontal' progressbar='yes' map='yes']

Parameters:
- **price_based**: Determines the pricing model.
  - Options:
    - `dynamic` (default): Pricing is based on Google Map distance.
    - `manual`: Fixed pricing between two locations.
    - `fixed_hourly`: Price by hour/time.
  - Example: [mptbm_booking price_based='manual']

- **form**: Sets the form layout.
  - Options:
    - `horizontal` (default): Standard form layout.
    - `inline`: Minimal single-line form.

- **progressbar**: Controls the display of the progress bar.
  - Options:
    - `yes` (default): Progress bar is visible.
    - `no`: Progress bar is hidden.

- **map**: Toggles the map display.
  - Options:
    - `yes` (default): Map is displayed.
    - `no`: Map is hidden.

- **tab**: Enables or disables tabbed options.
  - Options:
    - `no` (default): Tabs are disabled.
    - `yes`: Displays tabs for different booking types (hourly, distance, manual).

- **tabs** (used when `tab` is set to 'yes'): Specifies which tabs to display or exclude.
  - To show all tabs: [mptbm_booking tab='yes' tabs='hourly,distance,manual']
  - To show specific tabs: [mptbm_booking tab='yes' tabs='hourly,distance'] (hides 'manual')
  - To show only one tab: [mptbm_booking tab='yes' tabs='manual'] (hides 'hourly' and 'distance')

Examples:
- Display all tabs:
  [mptbm_booking tab='yes' tabs='hourly,distance,manual']

- Display only 'hourly' and 'distance' tabs:
  [mptbm_booking tab='yes' tabs='hourly,distance']

- Display only the 'manual' tab:
  [mptbm_booking tab='yes' tabs='manual']


== Frequently Asked Questions ==

= Is an API key required? =
No. By default, the plugin uses OpenStreetMap, which is 100% free and requires no API key or credit card. If you prefer to use Google Maps for its advanced autocomplete features, you can easily switch in the settings and enter your Google API key there.

= How do I get a Google Maps API key? =
Visit the [Google Cloud Console](https://console.cloud.google.com/), create a project, enable the Google Maps JavaScript API, and generate an API key.

= Is Ecab Taxi Manager for WooCommerce Free? =
A. Yes! Ecab Taxi Manager for WooCommerce is free.

= How does it work with WooCommerce? =
E-cab works as an individual booking system where payment functionality is handled by WooCommerce. This allows you to use any payment gateway that supports WooCommerce without affecting your standard shop products.

You can check the demo of this plugin from here:
[View Live PRO Version Demo For Business](https://demo.ecabtaxi.com/)

= Q.Any Documentation? =
A. Yes! Here is the [Online Documentation](https://docs.mage-people.com/plugins/ecab/overview).
 
= Q.I installed correctly but 404 error what can I do?  =
A. You need to Re-save permalink settings it will solve the 404. if still does not work that means your permalink not working, or you may have an access problem or you have a server permission problem. 

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the Taxi Booking Manager for WooCommerce plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/9e5fc03b-cce7-4df9-a6aa-a019346760d7). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Legal Protection ==

This transparency is crucial for legal protection. By using this plugin, you acknowledge and accept the reliance on the Google Maps API. Review the terms of use and privacy policy for both this plugin and the Google Maps API to ensure a comprehensive understanding of the services and how your data is handled.

== External Services ==

This plugin can connect to third-party services when you turn them on or confirm them. Nothing is sent to these services unless you enable the related feature or confirm the related notice.

= Appneck =

This Plugin uses [Appneck](https://appneck.com) SDK to collect some telemetry data upon the user's confirmation to troubleshoot problems faster & make product improvements.
Appneck SDK **does not gather any data by default.** The SDK only starts gathering basic telemetry data **when a user allows it via the admin notice**. We collect the data to ensure a great user experience for all our users. Integrating Appneck SDK **DOES NOT IMMEDIATELY** start gathering data, **without confirmation from users in any case.**
Learn more about how [Appneck collects and uses this data](https://appneck.com/privacy-policy/).

== Changelog ==
= 2.2.16 - 2026-12-21 =
* Security: Improved security hardening.
* New: Itemise airport surcharge in booking summary and double on return trips.
* Improvement: Mptbm: close the two other data-* sinks left in mp script.js.
* Improvement: Mptbm: publish Manual Routes vehicles; apply manual routes on the map form.
* Improvement: Mptbm: never mark a Store API booking paid without a charge.
* Improvement: Mptbm: staff permission areas instead of hard-coded manage options.
* Improvement: Mptbm: price a return trip with the reverse route's own fare.
* Improvement: Render stoppage descriptions from a template, not data-description.
* Improvement: Mptbm: County stays free text and Select fields keep their options.
* Improvement: Mptbm: store only verified results in the Google geocode cache.
* Fix: Start 24h pickup time schedule at 00:00 instead of 00:50.

= 2.2.15 - 2026-12-10 =
* Security: Fix a stored DOM cross-site-scripting issue where a data-href value in contributor-authored post content could run script when clicked. Clickable data-href elements now only navigate to http(s) URLs. Two related attributes read by the shared UI script (the input text mirror and data-collapse-close-inside) are now handled as plain text and selectors only. Thanks to Trash for the responsible disclosure.
* Fix: Vehicles, for example with the Manual Routes pricing model, could not be published when the edit screen opened in the block editor. The Transportation screen now always uses the classic editor it is built for.
* Fix: Combined Pricing Model with Manual Pricing ON now charges a manual route's fixed price on the map booking form when the pickup and drop-off are within 1 km of that route's locations. All other trips keep the per-km price.

= 2.2.14 - 2026-12-07 =
* Security: Improved security hardening.

= 2.2.13 - 2026-12-05 =
* Security: Fix two stored DOM cross-site-scripting issues where contributor-authored post content could run script in a reviewer's session. The shared UI script now inserts toggle labels (data-open-text / data-close-text) as plain text, and the bundled Select2 no longer accepts a data-dropdown-parent attribute as HTML. Route-map location labels are escaped before rendering.

= 2.2.12 - 2026-11-30 =
* New: Add chauffeur booking UX, airport grace/fees, rush/distance guards, tipping, and maintenance blocks.
* New: Add multi-intercity operation area hooks and evaluator.
* Improvement: Booking form: icon badges are spans, not empty h1 headings.
* Improvement: Admin management screens: harden taxonomy and CPT managers against notice manager removal.
* Improvement: Mptbm: allow multi-select for geo fence areas in classic editor.
* Improvement: Booking text: store visitor place names and trip details as plain text.
* Improvement: Checkout file fields accept only this site's uploads; airport fee by map area.
* Improvement: API Documentation: display one-time secret key after generation.
* Fix: Give the AppNeck SDK instance its own variable name.

= Unreleased - 2026-11-26 =
* New: Chauffeur booking UX: one-click Swap Pickup & Drop-off button, browser-saved Home/Work addresses, and quick Child/Booster Seat selector (0-4).
* New: Structured Airport Meet & Greet fields (Flight Number/Airline, Terminal, Nameboard Sign) with airport keyword auto-expand, plus "Booking for someone else" Lead Passenger Name & Phone.
* New: Free Airport & City Waiting Time grace periods (minutes deducted before paid waiting time applies).
* New: Server-authoritative Airport/Gate surcharge, Last-Minute/Rush booking surcharge, Min/Max trip distance bounds, and optional Chauffeur Tip/Gratuity selector at booking.
* New: Per-vehicle Maintenance / MOT date-range blocking (`mptbm_maintenance_blocks`) integrated into availability checks.

= 2.2.11 - 2026-11-19 =
* Improvement: App bookings: pay only with the order's own, available gateway; harden request handlers.
* Improvement: WooCommerce counts as active only when WordPress actually loads it.

= 2.2.10 - 2026-11-17 =
* Fix: Route: list and price only a route the vehicle is assigned.

= 2.2.9 - 2026-11-08 =
* New: Add customer-facing app API (ecab-app/v1) for the mobile app.
* New: Route quote for the mobile app (POST /ecab-app/v1/quote).
* New: Place search and reverse lookup for the mobile app.
* New: Bookings for the mobile app (checkout form, extras, create, list, pay link).
* New: Cancel and change requests, driver info (Pro).
* New: Push notifications for the mobile app.
* New: Fixed-route and manual (listed-location) trips.
* New: Receipt link (Pro PDF) and brand colour; "Mobile App" settings.
* New: The search form follows the website's booking form (tabs and fields).
* New: App logo setting (Mobile App settings) and brand.logo in /config.
* New: Pickup schedule per tab and a route readout.
* Improvement: Remove a stray file that was added by mistake (Admin/MPTBM Quick Setup.php is not part of the plugin).
* Improvement: Hourly bookings must cover the drive: minimum hours from the route time.
* Improvement: App API: /route returns the road shape (encoded polyline) for the map.
* Improvement: App API: billing address, delete account, support email.
* Improvement: App API: orders keep the trip's pick-up/drop-off points for the My Trips map.
* Improvement: App API: quote carries the pricing add-on labels shown on the website card (tier, peak hour).
* Improvement: App API: bookings carry receipt data so the app draws the PDF ticket and thermal receipt (Pro).
* Improvement: App API: profile photo (POST/DELETE /me/avatar), returned on the profile.
* Improvement: App API: admin-written push notifications with image (App Notifications screen).
* Improvement: App settings: Google Maps key for the app (OpenStreetMap when empty), support email and phone.
* Improvement: App API: map follows Map API Settings (Google/OSM/TomTom/off); app config never cached; drop separate app Google key.
* Improvement: Mobile App settings: app logo picker saved the image ID as http://<id>; save it as an ID and repair old values.
* Improvement: App API: pay with another method from the app; payment link survives a reload; no-cache on the pay redirect.
* Improvement: App API: booking carries payment method id.
* Improvement: App API: rate limits per signed-in customer and real visitor IP behind Cloudflare.
* Improvement: App payment link: open it after WooCommerce registers order types (links were always 'expired').
* Improvement: App payments: return to the app after payment (app-chosen return address, order-received hands back to the app).
* Improvement: App API: expose the instance so add-ons can reuse the app sign-in check.
* Improvement: App API: ride status in the booking payload; MPTBM App Push::notify for add-ons (2.2.7).
* Improvement: Pickup code: a 6-digit code for every new booking (2.2.8).
* Improvement: Booking: only a vehicle the search offers, at a real fare.
* Improvement: Tests/app-booking: clear the per-customer rate limits too.
* Fix: Quote counted the geo-fence surcharge twice.
* Fix: Booking failed with "accept the terms" on shops without a terms page.
* Fix: Booking refused with "pricing mode changed" - isolate each quote and booking session.

= 2.2.8 - 2026-11-05 =
* Added: pickup code. Every new booking gets a 6-digit code that the passenger sees in the mobile app (also as a QR code), on the order page and in the order email, so the driver can confirm who they are picking up.

= 2.2.7 - 2026-11-05 =
* Added: the mobile app is told where the ride is (on the way, picked up, completed) so passengers get a sound and a message the moment the driver starts or finishes their ride; add-ons can send push notifications to a user's phones.

= 2.2.6 - 2026-11-04 =
* Added: the mobile app API can be extended by add-ons (the E-cab Pro driver app reuses the app's sign-in).

= 2.2.5 - 2026-11-04 =
* Added: mobile app payments stay inside the app. The app opens the payment page in a secure in-app sheet and names its own address to return to; when the payment is done the shop's "order received" page sends the customer straight back into the app instead of showing the shop's thank-you page.

= 2.2.4 - 2026-11-04 =
* Fixed: paying for a booking from the mobile app - the payment link was reported as expired the moment it was opened, because it was checked before WooCommerce had finished loading its orders. Customers can now reach the payment page.

= 2.2.3 - 2026-11-04 =
* Fixed: the mobile app could answer "Too many requests" to customers who were not making many requests. The app's request limits are now counted per signed-in customer, and per real visitor address (not Cloudflare's) for signed-out requests, instead of one count shared by everyone behind the same address.

= 2.2.2 - 2026-11-04 =
* Added: in the mobile app an unpaid booking can be paid with a different payment method (the app asks for a new payment link with the chosen method; cash-type methods are set up straight away).
* Fixed: the mobile app's payment link no longer reports "expired" when its page is reloaded within a minute (a web view reloads when a bot check or a slow page interrupts it).

= 2.2.1 - 2026-11-04 =
* Fixed: the App logo picker in Settings > Mobile App showed a broken image after saving; the chosen logo now saves and shows correctly (a logo already saved this way is repaired automatically).

= 2.2.0 - 2026-11-04 =
* Changed: the mobile app's map now follows Map API Settings exactly - Google Maps with the same Google key as the website, OpenStreetMap, or no map. When the site routes with TomTom, the app draws the road TomTom found (the TomTom key stays on the server). The separate Google Maps key under Settings > Mobile App is removed.
* Fixed: changes to Settings > Mobile App (for example Trip types in the app) reached the app late because a page cache kept an old copy of the app's settings; the app now always gets the current settings.

= 2.1.9 - 2026-11-03 =
* Added: Settings > Mobile App now has a Google Maps API key for the app (optional - leave it empty and the app shows an OpenStreetMap map, which needs no key), a Support email and a Support phone number. Passengers see the support contacts in the app (a Call and an Email button on their trip, and in the app's menu) so they can reach your company directly in an emergency.

= 2.1.8 - 2026-11-03 =
* Added: App Notifications - a new screen under the taxi menu where an admin can write a push notification (title, message and an optional image) and send it to every customer who uses the mobile app, or as a test to their own account. Recent notifications are listed with how many devices they reached; large audiences are sent in the background.

= 2.1.6 - 2026-10-14 =
* Added: Operation Areas > a Single Operation Area can now have a "Minimum Price" set directly on it. For any vehicle that has that Operation Area selected on its own Price Settings, a trip picking up or dropping off inside it is automatically charged at least that amount - previously a minimum fare could only be set per vehicle, with no way to tie it to a specific area.
* Fixed: A Fixed Route (`price_based='fixed_route'`) whose name contained a dash (e.g. "City A - City B") could show "No Transport Available" for every vehicle, and its stops would never preview on the map - WordPress's own title formatting turns " - " into a different dash character behind the scenes, which only matched correctly in some of the places that route name was compared against, not all of them. Those comparisons are now kept consistent, so a dash (or similar punctuation) in a route's name no longer breaks it.
* Fixed: Reassigning a WooCommerce order to a different customer account (e.g. after staff place a booking on a customer's behalf, then move the order to that customer) never updated the name, email, or phone number shown for that booking in the Bookings admin screen or used for "Resend Email" - those stayed frozen on whoever placed the order, since they were only ever captured once at checkout. The booking's contact details now stay in sync with the order's own billing info whenever it changes.
* Added: Operation Areas > a Single Operation Area can now have a "Discounted Per KM Rate" set directly on it. For any Dynamic (per-km) or Combined Pricing vehicle that has that Operation Area selected on its own Price Settings, a trip picking up or dropping off inside it is automatically charged at that per-km rate instead of the vehicle's own, whenever it's lower - e.g. a discounted rate for airport trips, without affecting pricing anywhere else or changing which vehicles appear in search results.
* Added: Payment Settings > Currency (Custom Payment mode) now includes TTD - Trinidad and Tobago Dollar in the Currency Code list.
* Fixed: On a site with Booking Mode set to Custom Payment but WooCommerce also installed/active, prices everywhere (search results, vehicle cards, extra services, and the selected vehicle's live-updating Total) still displayed in WooCommerce's own currency instead of the Currency Code configured under Payment Settings > Currency - even though the actual charge already used the correct Custom Payment currency. Extra services in particular showed 0.00 instead of their real price, since the currency symbol being stripped back out no longer matched what was actually displayed. Price display now follows Booking Mode instead of simply whether WooCommerce is installed.

= 2.1.5 - 2026-10-12 =
* Fixed: A vehicle set to "Combined Pricing Model" with the "Manual Pricing" route table filled in (per-route fixed fares) never showed up in a Manual-mode search (`price_based='manual'`), even for a route it had explicitly priced - the search only ever matched vehicles whose Pricing Model was set to "Manual" itself. It now also matches a Combined Pricing vehicle for routes it has configured in its Manual Pricing table, priced at that route's fixed fare; it's skipped for any route not in that table, so it never appears at an unpriced $0.
* Fixed: Searching with `price_based='fixed_route'` always failed with a "Please enter a dropoff location" error and a blocked Search button, even though Fixed Route mode has no drop-off field by design - the form's drop-off validation only recognized Fixed Hourly as a mode allowed to skip that field. Fixed Route is now recognized the same way, matching how the field is already hidden for it.
* Fixed: On `price_based='manual'` bookings, the Route Planning form and the map were stacked on top of each other instead of side by side, unlike every other pricing mode's search page.
* Fixed: The Bookings list (Pro) showed a "Return" badge for round-trip bookings but never the actual return date/time, even when it had been captured - there was nowhere in the list to see it. It now shows next to the Return badge when available.
* Fixed (Pro): The Google Calendar sync (Settings > Google Calendar) only ever created an event covering the pickup leg, even for a round-trip booking with a captured return date/time - the return journey was silently left out, always ending a fixed duration after pickup regardless of when the vehicle was actually due back. The synced event now extends through to the actual return date/time when one was captured, and notes the return in its description.
* Fixed: A round-trip booking's return date/time wasn't shown on the Booking Detail page (Pro) or in the booking confirmation email, even when it had been captured. Both now show a Return Date row when available. (The PDF/thermal receipt already showed this correctly.)
* Fixed: A custom field added via Settings > Checkout Fields > Billing Fields (e.g. a "Flight Number" field) was collected at checkout and saved with the order, but never appeared on the admin order screen or in order emails - those only looked at a separate, older custom-fields list. Fields added through Billing Fields now show in both places too.
* Added: Checkout Fields > Billing Fields (text and select field types) now also work on a site using the WooCommerce Checkout block instead of the classic `[woocommerce_checkout]` shortcode - previously these fields only ever appeared on classic checkout, since the block checkout doesn't use the same field hook at all. They now appear in the block checkout's "Additional information" area too, and their values flow through to the admin order screen and order emails exactly like classic-checkout fields do. (Fields of type "Image" still require classic checkout - the block checkout has no file-upload field type to register them as.)

= 2.1.4 - 2026-10-06 =
* Fix: Updated the bundled Appneck SDK to the latest version.

= 2.1.3 - 2026-10-05 =
* New: Updated the bundled Appneck SDK to the latest version.

= 2.1.2 - 2026-09-30 =
* New: added the Appneck SDK for opt-in telemetry and update tracking. It does not collect any data by default; it only starts after you confirm via the admin notice. See External Services in this readme.
* Added: "Auto-detect Visitor's Location" option in Settings > Map API Settings - when enabled, the booking map centers on each visitor's own location (with their browser's permission) on both Google Maps and OpenStreetMap, falling back to the configured default location if access is denied or unavailable.
* Added: Compatibility with the Advanced Partial Payment/Deposit for WooCommerce plugin (Pro) - the Bookings list, single booking detail view and PDF ticket now show the true order total, amount paid and balance due for deposit orders, instead of the checkout deposit amount being mislabeled as the full total. No change for sites without that plugin active.
* Fixed (Pro): The automated booking-confirmation email and PDF ticket could silently fail to send - a crash mid-PDF-generation (e.g. a font/rendering error) previously took down the whole request before the email was sent, and a broken internal check meant a partially-generated PDF could still be attached. Both are now caught: generation failures are logged and skipped gracefully, and the email still sends without a broken attachment.
* Added (Pro): Optional "Also Send on Status Change" setting under Email Settings - off by default. The booking-confirmation email previously only sent when the customer's browser loaded the order-received page, so a delayed payment-gateway confirmation (webhook arriving after that page loads) could mean the email never went out. Enabling this setting also sends it on the order's status change, with a safeguard against sending the same email twice.
* Fixed: Icons on booking form fields next to a dropdown (Maximum Passenger, Maximum Bag, Maximum Hand Luggage, Transfer Type) could silently fail to render - a theme or another plugin's styling could set a font-weight Font Awesome has no glyph for, leaving the icon slot blank with no visible error, while icons next to text fields (Pickup/Drop-off Location) were unaffected. The correct weight is now pinned explicitly so this can't happen regardless of what else is loaded on the page.
* Added: Optional "Pickup/Return Time Picker Style" setting in Settings > General Settings - off (classic list) by default. Switching it to Grid shows the same pickup/return time slots as a wrapping grid of chip buttons instead of a single-column scrollable list, with identical click behaviour - no change for sites that leave it on Classic.

= 2.1.0 - 2026-09-08 =
* Added: Service Area Restriction - optionally confine online booking to one or more drawn Operation Areas, with a list of named "Approved Exception Locations" (e.g. airports) that stay bookable to/from the area even though they sit outside it. A booking between two exception locations, or between the area and anywhere else outside it, is blocked automatically with the existing "No Transport Available" message. Off by default in Settings > General Settings; existing sites are unaffected until an admin turns it on.
* Added: Multiple Operation Areas can be selected for Service Area Restriction at once (e.g. several cities served independently) - a pickup or drop-off inside any one of them counts as "in the service area".
* Added: [mptbm_booking] shortcode `pickup` and `dropoff` parameters to pre-fill the pickup/drop-off fields for `dynamic`/`fixed_map` searches, with the route automatically previewed on the map (drawn via the free public OSM/OSRM routing service, not a paid Google Distance Matrix lookup) - the real server-verified fare is still calculated normally the moment the visitor searches.
* Improved: The pickup/drop-off route preview above now geocodes both addresses in parallel instead of one after another, roughly halving the time before the preview route appears.
* Added: [mptbm_booking] shortcode `pickup_zone` and `dropoff_zone` parameters to pre-select a Locations-taxonomy pickup/drop-off dropdown by term ID for `fixed_zone`/`fixed_zone_dropoff` searches, with the matching zone marker placed on the map automatically.
* Fixed: An intermittent site-side output issue could HTML-entity-encode a `&&` inside certain inline scripts, breaking them; the new scripts above avoid the token entirely rather than depend on a fix elsewhere.
* Fixed: Operation areas can now be saved with a hand-drawn boundary even when location search returns no suggestions. The starting location is only a label - the geo-fence itself is matched against the drawn polygon - so typing a name is now enough, and "Add area" no longer stays permanently disabled.
* Fixed: Location search suggestions no longer disappear from every operation-area field when the Google Maps API key has no legacy Places API enabled. The autocomplete setup now checks for the Places library first instead of throwing, which previously stopped all three location fields from initialising.
* Added: A console warning naming the missing Places library, so this is diagnosable without reading the plugin source.
* Documented: Fixed Daily pricing (`fixed_daily`) - book a vehicle for one or more full days at a per-day rate, with an admin-configurable minimum number of days. This had already shipped in an earlier release but was missing from this changelog.

= 2.0.9 - 2026-08-15 =
* Fixed: Fares are now calculated in the distance unit the site is actually set to. The "Duration By Kilometer or Mile" setting only reached the trip summary, while every fare multiplied its per-unit rate by the distance in kilometres - so a site set to Mile charged its per-mile rate for each kilometre travelled. Sites set to Kilometer are unaffected; sites set to Mile will see distance-based fares drop to the rates they configured.
* Fixed: The base-location pickup/drop-off charge and its distance threshold now use the same unit as the rest of the pricing.
* Changed: The rate fields, pricing-model formula cards and the distance line on the cart now name the unit in use, instead of always saying KM.
* Fixed: The route map no longer stays greyed out when the active theme or another plugin loads the Google Maps JavaScript API a second time.
* Added: An Undo control while drawing operation area boundaries, so the last point can be removed without restarting the shape.
* Changed: The results-map option is easier to find in Global Settings.

= 2.0.8 - 2026-08-13 =
* Fixed: Pickup and return time options now follow each vehicle's Schedule Date Configuration, on both the global search form and single vehicle pages, instead of always offering the full day and only rejecting the booking after the search ran.
* Added: Rebuilt the Status screen as a card-based system report covering PHP version, server, database, memory limits, PHP extensions, WordPress configuration, booking setup and filesystem permissions.
* Added: Every status check now shows whether it passed, needs attention or needs fixing, with a plain-English explanation of what to do about it and a running total at the top of the page.
* Added: A "Copy report" button on the Status screen that puts the whole environment report on the clipboard for support requests.
* Fixed: The passenger and bag filter on the search results now keeps every vehicle able to carry the selected number, instead of matching that capacity exactly and emptying the list.
* Fixed: Vehicles filtered out by the passenger and bag filter now actually disappear from the results instead of fading and reappearing.
* Fixed: The passenger and bag filter dropdowns now always offer the full capacity range of the fleet, and no longer fail when a vehicle has no capacity set or no vehicles exist yet.
* Added: Public/Private visibility options in the vehicle editor.
* Added: Hooks for ordering the vehicle search results.
* Fixed: Day-wise availability and the day schedule now handle 24-hour opening times correctly.
* Fixed: The buffer time hint now translates properly and points clearly at the WordPress timezone setting.

= 2.0.7 - 2026-08-11 =
* Security: Hardened operation-area pricing saves with nonce verification, target-post authorization, post-type validation and field-level sanitization.
* Security: Protected REST API routes against case-variant authentication bypasses and added endpoint-level read/write scope enforcement.
* Fixed: Single transportation pages now search only the displayed vehicle instead of listing other taxis that use the same pricing model.
* Fixed: Vehicle quantity, existing bookings and booking-interval buffers now disable unavailable pickup times correctly on both single-vehicle and global search forms.
* Added: Manual Routes now have a per-vehicle frontend map switch, provider-aware city detection, labeled location markers and a responsive route-location legend.
* Added: Selecting a manual route now draws the real road connection and shows server-verified distance and duration through Google Maps or OpenStreetMap/OSRM without changing the configured fixed fare.
* Improved: Transportation editor updates now save without a page reload and provide reliable loading, success and editor-clean states.
* Improved: Transportation list and single-vehicle navigation now include a direct View action and vehicle-scoped preview behavior.
* Improved: Redesigned the Operation Area builder with guided drawing controls, a clearly marked starting point, editing tools, progress feedback and full mobile responsiveness.
* Added: Saved operation areas now display fitted map previews focused on their drawn boundaries in a professional responsive grid.
* Fixed: Admin dropdown labels and popup fields no longer appear clipped or hidden.

= 2.0.6 - 2026-08-10 =
1. Added a shortest-route pricing option and consistent route selection across browser and server calculations
2. Added a separate server-side Google Maps API key option so browser keys can remain HTTP-referrer restricted
3. Added configurable fare-distance sources, validated browser distances, TomTom routing support and automatic OSRM fallback
4. Fare calculations, vehicle results, trip summaries and checkout now use the same verified distance and duration
5. Added routing-provider diagnostics and clearer Map API settings for Google Maps and OpenStreetMap modes
6. Booking forms now send no-cache headers so dates, availability and security nonces remain current
7. Removed shared search transients that could leak one visitor's last date and time into another request

= 2.0.5 =
1. Offline payment added as a free method, with its own standalone checkout
2. Payments settings split into WooCommerce / Custom tabs, plus a Currency Settings tab for standalone mode
3. Booking, REST API and checkout security hardened
4. Guest checkout fixed, along with the Pro login setting
5. Guest booking search no longer returns 403 on cached pages (stale nonce)
6. Zone to zone and fixed zone pricing no longer save empty from the classic editor
7. Extra service issue fixed
8. Driver added to taxi
9. Documentation links corrected
10. Tested up to WordPress 7.0

= 2.0.4 =
1. Booking Mode added to choose how payments are processed
2. Location to location and many to many operation area pricing added
3. Extra stops added, with their own price
4. Bookings list added to the free version
5. Payment status checker with admin notices when no payment method is available
6. Book Now now reflects real booking availability
7. Hidden WooCommerce product is recreated automatically when it goes missing
8. Geo-fence surcharge session bleed fixed
9. Manual price display issue fixed
10. Admin UX modernised and PHP session warnings removed

= 2.0.3 =
1. Transportation editor and Transportation list redesigned
2. Operation area based pricing added, including zone to zone and fixed zone
3. Manual location pricing added, with sortable pricing rows
4. Peak Hour and Distance Tier pricing addons redesigned
5. Customer reviews added, shown after order completion and subject to admin approval
6. Availability by stock added, with the reason shown in search results
7. WooCommerce installer made memory safe and demo import now asks first
8. Unauthenticated price manipulation in add to cart fixed
9. Duplicate taxi booking issue fixed
10. Duplicate OpenStreetMap autocomplete requests fixed
11. Google Maps polygon creation issue fixed
12. Time slot removal issue fixed
13. Pro-only features now correctly hidden in the free version

= 2.0.2 =
1. Taxi duplication issue fixed
2. Hidden product issue fixed
3. Fixed translations
4. Openstreet issue fixed with caching plugin
= 2.0.1 = 
1. Api issues resolved
2. buffer time for other days issue resolved 
3. tax issue fixed 
4. decimel in extra service issue fixed
5. xss vulnerbility fixed
6. dropdown issue for manual pricing fixed
7. date picker in admin issue fixed
= 2.0.0 = 
1. Openstreet map implemented
2. extra service image issue fixed 
3. Safari/iphone price not showing issue fixed
= 1.3.2 = 
1. Made compatiable with major caching plugins 
2. Manual shortcode div not properly closing issue fixed
= 1.3.1 = 
1. Drop off location can be hidden when it is hourly price
2. Minimal rental duration can be added when it is hourly price 
3. Minor bug fixes 
= 1.3.0 =
1. Added checkout disable field to disable all checkout field from this plugin
2. 0 priced transport can be booked now
3. Multi pricing tabs improved
4. Api improved
5. Transport filter improved
= 1.2.6 =
1. Added dependency for pro version 
2. Minor issues solved
3. Driver panel improved
= 1.2.5 =
1. No transport available section can be changed Now
2. Issue fixed with transport-result page slug
= 1.2.4 =
1. Documentation changed
= 1.2.3 =
1. Google calendar integration added
2. Woocommerce order analytics added
3. Rest Api documentation added
= 1.2.2 = 
1. Gutenberg block added for booking form
2. Elementor widget added for booking form
= 1.2.1 =
1. Manual Pricing Slug is fixed
2. Fixed Hourly Responsive issue Fixed
3. KM to mile feature added
= 1.2.0 =
1. Geo Fence fixed and intercity with extra pricing added for pro version 
2. Return Time and date added
3. Filter by bag and passenger added
4. Transport Schedule added
5. Initial Price added 
6. Location taxonomy added for manual pricing 
7. Manual Pricing Slug issue fixed
8. Fixed Hourly Responsive issue Fixed
