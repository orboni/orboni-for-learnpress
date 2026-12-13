=== Orboni for LearnPress ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, learnpress
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: learnpress
Stable tag: 1.0.5
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell courses for USDT, USDC, BTC, ETH and more, paid straight to your own wallets. Orboni never holds your money.

== Description ==

Orboni adds "Crypto" to LearnPress's own checkout. The student picks it, presses Place order, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, LearnPress completes the order and enrols the student by itself.

It is a payment method for LearnPress (LearnPress → Settings → Payments → Crypto (Orboni)), beside PayPal, Offline Payment and any other you use, for courses sold at a one-time price, to signed-in students and, when you allow it, to guests.

**What students can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The student picks "Crypto" at checkout and is sent to Orboni's payment page, in their language, with the course and the order's total in your site's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook, and the order moves on: Pending while the payment confirms, then Completed — LearnPress enrols the student and sends its emails.
* Without a webhook the plugin still reads the payment back when the student returns to your site, and checks again by itself: a few minutes after the payment page opens and after it expires, until a day after it expired (Orboni still completes a payment that arrives that late), and every few hours for up to 14 days while a payment is on its way or held for your review.

**Built for real orders**

* Underpaid payments, and payments held for your review, keep the order Pending with a note, so nobody is enrolled by mistake. If money on its way, held, part paid, or paid short of a total that grew since, then leaves the chain or is never confirmed, a note says so and you get an email, on any page of the order: one that waits is still to be paid, and one already completed or cancelled is left as it is. A reversed payment marks the order Failed, which ends the enrolment until it is paid again. An overpaid order is completed, and a note says how much arrived.
* An order paid with crypto and then set back to Pending, Processing, Cancelled or Failed gets a note and an email. A change made on its screen says whether that screen was opened before the payment, which saves the status it showed (then it asks you to set the order back); any other change asks you to check it.
* Once an order is completed, by a crypto payment or by hand, its other payment pages are closed while nobody has begun paying them, so it cannot be paid twice. A page where the student has chosen a coin, or with money on its way, stays open: if it is paid as well, a note and an email ask you to send that payment back. Money held for your review or part paid on another page of a paid order, money that arrives for an order that no longer waits for it, and more money after it was paid that Orboni's webhook reports, get a note and an email too. Part of a payment on a page that would still pay the order (one whose money left the chain) is said as such: the page asks the student for the rest, and nothing is to be sent back yet.
* An order whose payment page ran out stays Pending, and the student pays it again from its "Pay with crypto" link, in their profile's orders or on the order's page. The same payment page comes back while it has more than five minutes left, or whatever time it has left once the student has chosen a coin on it.
* The payment page's back link closes the page while nothing is paid and no coin is chosen on it, and brings the student back to the order's page, to pay with crypto again or buy the course another way. A page with a payment confirming, or one that has just run out, is not closed, so a payment sent in time is never held for review. A page where the student has chosen a coin is left open, since they may have sent the payment from an exchange, and a note says so. Orboni's payment page chooses the coin by itself when it offers a single coin on a single network, so then the back link leaves the page open.
* LearnPress's Cancel is not offered on an order while its payment page is open or money for it has arrived, nor for an hour after a page where the student chose a coin ran out (a payment sent from an exchange may still arrive), and for a day after the page ran out it checks the payment again first, so a payment that arrived since keeps the order. However an order is cancelled, its payment pages that can still be paid are closed at Orboni, a page that ran out less than a day ago included, so nobody pays an order that no longer waits for it: money that still arrives on one is held for your review in the Orboni dashboard. A page with a payment on its way is left open, and a note on the order names it.
* The order's page and the profile's orders say when a payment is on its way.
* Every note on a crypto order is on its screen in LearnPress → Orders, newest first, in a "Crypto payment (Orboni)" box below the order's details.
* Test keys let you try the whole flow before you take real payments.

Your site can sell in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the price into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the student pays that in the coin they pick. A payment is worth at least $1.

== Installation ==

1. Install and activate the plugin (LearnPress 4.4.0 or later must be active).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the secret key. Use a test key (`sk_test_…`) first.
4. In WordPress, go to LearnPress → Settings → Payments → Crypto (Orboni), tick "Enable" and paste the secret key.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at the webhook address the method's settings show (`https://your-site.example/wp-json/orboni-learnpress/v1/webhook`) and paste its signing secret (`whsec_…`) into the method's settings. Save.
6. Buy a course as a student. Once it works, switch to your live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Students pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= Can students pay for a subscription? =

No. Crypto is sent from the student's wallet each time, so nothing can be charged later by itself. LearnPress sells courses at a one-time price; an order an add-on makes for a subscription plan is refused, and the student is asked to choose another payment method.

= My site is not in US dollars. =

Orboni takes 37 currencies, listed above: the payment page shows the order's total in your site's currency, and the student pays its worth at the rate of the day. With a currency outside the list crypto is not offered at checkout, and the method's settings say so.

= What happens if a student sends too little or too much? =

Too little: the payment page asks for the rest, and the order stays Pending with a note. If the page expires part paid, it stays Pending for you to settle with the student. Too much: the order is completed, and a note says how much arrived in all; send the difference back from your own wallet. Only a payment far above the total (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; the order stays Pending until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there and record it in the Orboni dashboard. Then set the order to Refunded in LearnPress (LearnPress → Orders → the order), which ends the enrolment. LearnPress's own refund requests and automatic refunds are not offered for crypto orders, since no money can be sent back without you.

= Can guests buy a course? =

Yes, when LearnPress's guest checkout is on (LearnPress → Settings → Payments → General). A guest is sent to the order's page after paying, and LearnPress enrols them by their email.

= Where are the logs? =

What happened to each order is in its notes, newest first, in the "Crypto payment (Orboni)" box on the order's screen (LearnPress → Orders → the order). Requests and webhooks are written to the site's PHP error log (`wp-content/debug.log` with `WP_DEBUG_LOG` on), each line starting "Orboni for LearnPress:", while the method's "Debug log" box is ticked; errors are written either way. Keys and signing secrets are never logged.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own orders.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a student checks out with "Crypto", or pays an order again from its "Pay with crypto" link**, the plugin sends Orboni the order's total and currency, the courses' titles, the order's number, your site's name, the student's email address and language, the addresses to return the student to, the order's id and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the student a receipt.
* **When the student returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires (up to 14 days while a payment is on its way or held for your review), and for two days after it is paid**, the plugin asks Orboni for the payment's status by its session id. When the student cancels an order whose payment page ran out less than a day ago, the plugin asks Orboni for its status first. When the student leaves the payment page by its back link with nothing paid and no coin chosen on it, the plugin asks Orboni to close that page; when an order is completed, to close its other pages that are open with nothing paid and no coin chosen (not one it last saw paid or run out), after the request that completed it or, when Orboni's webhook did, in a scheduled event of its own; and when an order is cancelled, to close its pages that can still be paid.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-learnpress/v1/webhook`, signed with your endpoint's secret.
* The student pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. "Crypto" at LearnPress's checkout.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The method's settings in LearnPress → Settings → Payments → Crypto (Orboni).
4. An order paid with crypto, with its notes in the "Crypto payment (Orboni)" box.

== Changelog ==

= 1.0.5 =
* LearnPress's order screen now shows a crypto order's notes, newest first, each with its date and time, in a "Crypto payment (Orboni)" box below the order's details: paid, part paid, held for your review, money that left the chain, an order set back, and any other note on the order. Until now they could be read only on WordPress's Comments screen.

= 1.0.4 =
* Your site recognises its own payment pages by the home address saved in WordPress, not the one a language plugin (WPML's or Polylang's language folders) or an https request shows: a page made in one language could be taken for another site's when its webhook arrived. Pages made by earlier versions are still recognised.
* When your site cannot send an email, the plugin's log says the email to you could not be sent, instead of saying it was sent. The note on the order says it all the same.
* When Orboni's webhook completes an order, the close of its other payment pages runs a minute later, once the webhook is done with the order, instead of finding the order busy and waiting for the next check.
* A student is never sent back to a payment page that asks less than the order comes to now, and is no longer told a payment that does not cover the order will enrol them, on the order's page or in their profile: they are asked to contact you about the difference.
* A student who leaves a payment page that had already run out is told it closed before a payment arrived, not that the payment was cancelled; when they had chosen a coin on it less than an hour before, they are asked to wait for a payment already sent before paying again.

= 1.0.3 =
* The payment page's back link no longer closes a page where the student has chosen a coin, since they may have sent the payment from an exchange (it stays open, with a note, once), nor one past its time. "Pay with crypto" goes back to a page with a coin chosen instead of opening a second one beside it. The student cannot cancel the order until an hour after such a page ran out.
* A payment page of another site or another order (in a copy of your site's database, say) is never closed from your site.
* Once an order is completed (by a crypto payment or by hand), its other payment pages are closed while nobody has begun paying them, so the order cannot be paid twice. A page where the student has chosen a coin, or with money on its way, stays open. When Orboni's webhook completed the order, the pages are closed by a scheduled event, so the webhook's answer never waits for them.
* A second payment on an order already paid, more money after it was paid (as Orboni's webhook reports it), money held for your review or part paid on another of its payment pages, money that arrives for an order that no longer waits for it, and money that leaves the chain or is never confirmed, on any of its pages, now email you too, besides the note on the order, which says the money left when it does. Money on its way to another payment page of a completed order gets a note. Part of a payment on a page that would still pay the order is said as such, with nothing to send back yet.
* An order paid with crypto and set back to another status gets a note and an email, saying whether its screen was opened before the payment (and asking you to set it back), or asking you to check another change.
* Uninstalling also removes the closes a busy request had kept for later, and any lock an interrupted request left.
* Long course titles are shortened for the payment page without PHP's mbstring extension, which WordPress does not require.

= 1.0.2 =
* While Orboni cannot be reached, cancelling orders, one or many, no longer waits for Orboni page after page (up to 40 seconds each): each payment page is asked once, with a five-second wait, and once Orboni does not answer, the rest of that request's pages are not asked. Each page left unread gets its note, asking you to check it in the Orboni dashboard; none is ever closed unread.

= 1.0.1 =
* Without a webhook, a payment that arrives up to a day after its payment page expired is still recorded: Orboni completes such a payment, and the scheduled checks now go on for a day after the page expires instead of 65 minutes.
* A payment still on its way, or held for your review, is checked again every few hours for up to 14 days, so it is recorded once final or once you accept it, even without a webhook, and even when a check fails along the way.
* A cancelled order also has its payment page closed at Orboni when the page ran out less than a day ago: money that still arrives on it is held for your review instead of completing a cancelled order. A page with a payment on its way, or held for your review, is left as it is, and a page that cannot be checked is not closed blind: a note on the order names it. An order whose pages all ran out over a day ago is cancelled without asking Orboni.
* LearnPress's Cancel, for a day after the payment page ran out, checks the payment again first: a payment Orboni saw since keeps the order, or completes it.
* The back link closes the payment page only while nothing is paid on it: a page with a payment confirming, or one that has run out, is no longer closed, which held a payment sent in time for review.
* A payment page Orboni has no record of (made with a key of the other mode) counts as one that ran out unpaid, and is not checked again and again.

= 1.0.0 =
* First release: LearnPress's own checkout for courses at a one-time price, for students and guests, prices in 37 currencies, read-backs without a webhook, paying a pending order again from its "Pay with crypto" link.
