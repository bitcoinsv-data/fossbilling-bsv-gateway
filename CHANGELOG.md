# Changelog

## 1.2.3 (2026-12-27)

- If FOSSBilling failed or PHP stopped while an invoice with two partial payments was being recorded, the second payment could be credited twice. This is fixed, and the next check now finishes the work.
- If a confirmed payment was dropped from the chain, its invoice could still be marked paid, or the note about it could be missing. This is fixed.
- Payments made while the cron was not running, or while no data service answered, are now found afterwards, even after more than 24 hours.
- If more payments arrive after an invoice was canceled, marked paid by hand, paid late or paid partial, each one now gets its own transaction. Before, later payments could be missed.
- A payment made in time could be recorded as paid late when the gateway was busy with another invoice, or as invalid when a data service did not answer. This is fixed.
- A payment for an invoice that you marked paid by hand is now recorded as Processed only after it is confirmed.
- If a payment arrives after the invoice was paid from the client's balance, it is now added to that balance. Before, its note said that the invoice was marked paid by hand.
- If an invoice is underpaid or overpaid with several payments, the invoice note now lists their transaction IDs. Before, it listed only the first one.
- If a dropped payment is back on the chain, it is now recorded again. Before, its record could still say that it was dropped.
- If FOSSBilling could not save the note about a dropped payment, the note was lost. The next check now writes it.
- If a payment was dropped and the invoice expired, the payment page now shows a new BSV address with a new price. The first BSV address is still checked.
- A failed check of one invoice no longer stops the checks of the others.
- Payment page: customers who paid late, or whose payment did not confirm in time, are now asked to contact you. Before, the page invited them to pay again.
- Payment page: if the BSV address cannot be shown at first, the page now tries again by itself. A page that was left open for a day no longer shows an old price.
- The gateway updates its tables by itself. Payments that are already recorded are not recorded again.

## 1.2.2 (2026-12-11)

- Tidier code comments and test names. No change in behaviour.

## 1.2.1 (2026-12-10)

- The gateway icon now uses the official Bitcoin SV logo.

## 1.2.0 (2026-12-10)

- High Speed is removed. A saved High Speed now works as Medium Speed: a payment is marked paid after 1 confirmation, also a payment that was waiting when you updated. The setting shows Medium Speed.
- A payment counts as on time unless the gateway had already checked the address after the price ran out without finding it. A cron gap or a data service outage no longer makes a payment late. The 5-minute grace period is removed.
- After the price ran out, payments made in time and payments made after it are added up. When the total reaches the amount, the invoice is recorded as paid late; otherwise as paid partial. A late top-up on a short invoice says which case applies.
- The payment page sets a new price by itself when the countdown ends and no payment was found. The Get a new price button is removed. When no new price is possible, the page shows Invoice Expired with a way back to the shop.
- A full payment made in time that has no confirmation 24 hours after the price ran out is marked Invalid and leaves the invoice unpaid.
- A payment is judged against the BSV amount it was sent for, also when the invoice currency changed after the payment.
- Money that arrives after the invoice was paid and then leaves the chain is recorded with the amount 0 and an invoice note, and is added to the balance if it comes back.
- The limit of 200 payments per address is removed.
- The payment page has an ADDRESS / WITH AMOUNT switch for the QR code.
- The payment page shows a Contact us link to your company email when one is set.
- The payment page says View invoice instead of Continue, and Invoice Expired or Payment received, amount was short instead of Price expired. After a part payment it asks for the BSV still due.
- Amounts on the payment page use the decimals of the currency.
- The CoinGecko credit moves from the payment page to the gateway settings page.
- The transaction note shows the exchange rate, its source and time, and the confirmations of each payment.
- Prices for all currencies come from one CoinGecko request.
- Test Setup shows a Tables line. The exchange rate line is now called Price feed.
- Log lines are written every time, not once an hour. A failed module copy logs the manual copy step.
- The texts for 0 confirmations are removed.
- A subscription invoice shows the normal payment page. A missing GMP extension shows on the gateway settings page.

## 1.1.0 (2026-12-08)

- The settings screen has four fields: the account xpub, a separate tpub for Test Mode, Policy Speed and Underpayment Tolerance (%). Enable Test Mode picks the tpub field. The tpub is no longer read from the xpub field.
- Policy Speed replaces Required confirmations: High Speed (0 confirmations), Medium Speed (1, the default), Low Medium Speed (2) and Low Speed (6). Confirmations are counted from the current block height. A saved value of 0 from an earlier version is not carried over: the gateway uses Medium Speed until you choose High Speed again.
- Underpayment Tolerance (%) now defaults to 0 and accepts 0 to 100. Installs with a blank tolerance move from 1% to 0%, so the full amount is needed.
- Removed settings: start index, chain data provider, the switch for asking the other data services, the three API keys, and the primary and fallback rate sources. Saved values are ignored. Data services are asked in a fixed order (WhatsOnChain, BananaBlocks, Bitails). Prices come from CoinGecko, then BananaBlocks when CoinGecko gives no price.
- Each invoice gets the first address that has no history. Addresses that received a transaction are skipped.
- The BSV amount is rounded up to the next satoshi. The minimum of 546 satoshis is removed.
- The price is valid for 15 minutes and never moves. Once a payment is seen the price stays locked.
- A full payment that arrives after the price ran out never pays the invoice. Its transaction is marked Error and the invoice gets a note. A payment that is still short when the price runs out also leaves the invoice unpaid, with an Error transaction and a note. The payment page tells a customer who paid too little to contact you, and a customer who paid late that the price expired. The 85 percent check, the re-pricing of late payments and the part payment that stayed open for 7 days are removed.
- Money that arrives after the gateway paid the invoice is added to the client's balance with a note once it has the confirmations of Policy Speed. If the invoice was marked paid by hand, the money is recorded with a note and not added to the client's balance. Money for a canceled or closed invoice is recorded as an Error transaction.
- An address is checked until 24 hours after its price ran out. The address of a paid invoice is checked until its payments have 6 confirmations.
- A payment that leaves the chain before the invoice is paid is marked Error, with a note on the invoice and a line on the payment page. A payment that paid the invoice and leaves the chain gets the note "Do not deliver until it is back on the chain." and a separate Error transaction.
- Error transactions show the value that came in, and a dropped or invalid payment shows 0. The client balance line reads "Bitcoin SV (BSV) transaction <txid>".
- The gateway no longer emails your staff and adds no FOSSBilling notification entries. The email template of the companion module is removed, also from shops that upgrade.
- The companion module is switched back on by itself every time it is found off. If the copy fails, the gateway page shows the reason.
- Test setup shows one line for the module, the cron job, the xpub or tpub, your sample address, blockchain data and the exchange rate of every currency in your shop. The list of 10 addresses is removed.
- Payment page: the invoice number and, once a payment is seen, the Txn ID are shown. The waiting text is "Keep this page open while we confirm your payment." After a payment is seen the page always says that you can safely close it. The "Check again" button, the BTC and BCH warning and the "taking longer than usual" line are removed.
- Payment page: the "Get a new price" button shows with the first check after the price ran out. Pressing it checks the address first. A failed request is retried after 30 seconds without a limit, "Connection issue. Retrying." shows from the third failure in a row, and the page stops after 24 hours with "Still pending. Please check your invoice later."
- A zero invoice total shows "This invoice is not awaiting payment." and no address. When the data services or the exchange rate are not available the page says "Crypto payment is not available right now. Please try again in a minute or choose another payment method."
- The directory description is "Accept Bitcoin SV (BSV) payments on FOSSBilling invoices, straight into your own wallet." and the manifest has a homepage_url.
- New database columns `outcome` and `dropped_at` are added by the gateway itself. Existing records keep working.

## 1.0.4 (2026-12-07)

- With 0 confirmations, the setting now says "0 confirmations (accepts unconfirmed payments)" and carries the warning: "Choosing to accept an unconfirmed invoice can lead to double-spending and is strongly discouraged." Test setup shows the same warning while the setting is 0.
- With 0 confirmations, a payment whose transaction has a lock time and an input sequence below 0xFFFFFFFF waits for 1 confirmation. If the provider's answer does not carry the lock time and the input sequences, the transaction counts as one that signals a lock time. The default of 1 confirmation is unchanged.
- After an invoice is marked paid, its payments are read on each watch pass until they have 6 confirmations, and the time is recorded.
- When a payment that settled an invoice disappears from the chain before it has 6 confirmations, every provider is asked for the transaction by its id. It is flagged invalid only when no provider has it and another provider answered that it does not. Then the transaction and the invoice get a note, the staff get an email and an admin notification, and an error line is logged. The invoice is not un-paid. If the transaction comes back, the flag is cleared.
- New settings "Primary rate source" (CoinGecko by default, BananaBlocks or WhatsOnChain) and "Fallback rate source" (none by default). The fallback is used only when the primary source gives no price. Installs without these settings use CoinGecko, which has a long list of currencies. This replaces the fixed order of 1.0.1.
- An invoice that received more satoshis than its amount is still paid and credited its total, and is now flagged Paid over. The transaction note and the staff alert give the extra satoshis and their value, so that you can refund the extra.
- The companion module has an email template for the staff alerts.

## 1.0.3 (2026-12-06)

- The README says to deactivate the companion module under Extensions before uninstalling it.
- Bitcoinsv.php carries the MIT License notice of the QR Code generator library by Project Nayuki, which its QR code drawing follows.

## 1.0.2 (2026-12-04)

- The manifests, the file header, the licence notice and the README name BSV Data without a web address.

## 1.0.1 (2026-12-03)

- Exchange rates now come from BananaBlocks first for USD, EUR, GBP, CAD, AUD, JPY and CNY. WhatsOnChain is the second source for USD, and CoinGecko is the last source for every currency. The extra fallback rate source is no longer used.
- When CoinGecko set the price, the payment page shows "Powered by CoinGecko" under the exchange rate, as CoinGecko's API terms require.
- Each price now records the service that set it.
- When no source has a price in the invoice currency, the payment page waits without showing an address, and FOSSBilling's log says so once an hour.
- The companion module is activated automatically only the first time. If you deactivate it, it stays off, and payment pages show a waiting message until you activate it again.
- The README names the install from Extensions first.

## 1.0.0 (2026-12-01)

- One address per invoice, derived from your account xpub (m/0/N). No private key is needed and no funds are held.
- Payments are checked through three chain data providers: WhatsOnChain, BananaBlocks and Bitails. You choose which of the first two is asked first, and you can switch off the fallback to the others. Each provider can have its own API key.
- Pending payments are checked on FOSSBilling's own cron job through a small companion module. No extra cron line is needed.
- The payment page polls the module's status endpoint and writes no transaction rows.
- Test setup button on the gateway page: module, cron job, xpub, addresses and every chain data provider.
- Payment rules: a short payment is accepted within the tolerance you set, money that arrives late is recorded, and an overpayment is credited as the invoice total.
- Unit tests run offline with `php tests/run.php`. End to end tests ran on FOSSBilling 0.8.9 with PHP 8.3 and MySQL 8.4, against a local mock of the data providers.
