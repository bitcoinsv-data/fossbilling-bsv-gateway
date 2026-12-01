# Changelog

## 1.0.0 (2026-12-01)

- One address per invoice, derived from your account xpub (m/0/N). No private key is needed and no funds are held.
- Payments are checked through three chain data providers: WhatsOnChain, BananaBlocks and Bitails. You choose which of the first two is asked first, and you can switch off the fallback to the others. Each provider can have its own API key.
- Pending payments are checked on FOSSBilling's own cron job through a small companion module. No extra cron line is needed.
- The payment page polls the module's status endpoint and writes no transaction rows.
- Test setup button on the gateway page: module, cron job, xpub, addresses and every chain data provider.
- Payment rules: a short payment is accepted within the tolerance you set, money that arrives late is recorded, and an overpayment is credited as the invoice total.
- Unit tests run offline with `php tests/run.php`. End to end tests ran on FOSSBilling 0.8.9 with PHP 8.3 and MySQL 8.4, against a local mock of the data providers.
