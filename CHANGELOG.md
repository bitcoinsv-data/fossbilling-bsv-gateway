# Changelog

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
