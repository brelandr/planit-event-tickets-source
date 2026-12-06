# PlanIt Event Tickets (source)

Public source for the **PlanIt Event Tickets** WordPress plugin 0.7.1, a ticketing companion for
[PlanIt Event Manager](https://wordpress.org/plugins/planit-event-manager/).

This repository exists so the plugin's complete, human-readable source is available. It is refreshed for each release.

## Building the plugin

There is **no JavaScript build step**. The JS in `assets/js/` and `blocks/` is plain, hand-written code, and
what is in this repository is what runs. Only the PHP dependencies are installed:

```bash
composer install --no-dev      # installs chillerlan/php-qrcode into vendor/ (needed for QR codes and PDF tickets)
```

Then copy the folder to `wp-content/plugins/planit-event-tickets/`.

## Bundled third-party files

`assets/lib/barcode-detector/` holds unmodified files from the npm packages `barcode-detector` and `zxing-wasm`
(`ponyfill.js` and `zxing_reader.wasm`). Versions, source links, licences and the exact files are listed in
`assets/lib/barcode-detector/README.txt`, with instructions to fetch them again.

## Tests

```bash
composer install
vendor/bin/phpunit            # the database tests need a MySQL or MariaDB server, see tests/class-twtk-db-test-case.php
```

## Licence

GPL-2.0-or-later. See the plugin header in `planit-event-tickets.php`.
