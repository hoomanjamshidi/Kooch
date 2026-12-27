# Kooch: how it works

Kooch packs a WordPress site into one ZIP and one installer file, and puts it back together at another address. This page is for people who read or change the code; the README is for people who use it.

## What moves
Everything under the site root (core, all plugins and themes, mu-plugins, uploads) and every table of the site's prefix, with ids, passwords and orders unchanged. The new `wp-config.php` keeps the old security keys (some plugins encrypt with them, Rank Math for one), the table prefix and the site's own constants.

Left behind, and listed by name on the scan screen before the package is made: caches, logs, backups of other plugins, the working folder of Enteghalino, `object-cache.php` / `advanced-cache.php`, archives in the site root, `wp-config.php` and `.htaccess` (both are written new). Also transients, guest carts (`woocommerce_sessions`) and cache tables. `.htaccess`: blocks a theme or plugin has written («# BEGIN name», only `<IfModule>` rules, nothing tied to the host) travel; everything else is shown at the end. If the new site does not open, the installer takes the rules out again.

Cache, security, login and SSL plugins arrive switched off (`Kooch_Site::RISKY`, plus any plugin named in a cache drop-in; filter `kooch_switch_off( string $why, string $file )`). Their files and settings are kept.

Filter `kooch_leave_out( bool $out, string $path )` leaves out more. Linked folders (symlinks) are not followed.

## Parts
| File | Job |
|---|---|
| `includes/class-kooch-builder.php` | Package in short steps: scan → database → files → finish. State in `uploads/kooch-<random>/<id>/job.php`; packages expire after 7 days |
| `includes/class-kooch-background.php` | Goes on with a package when the screen is closed: each step asks the site for the next one, WP-Cron watches |
| `includes/class-kooch-dump.php` | Tables as JSON lines, about 2 MB per part, keyset paging |
| `includes/class-kooch-site.php` | Manifest: addresses, constants, keys, needed PHP, pages to visit, reminders; orders that came after the last package |
| `includes/class-kooch-installer-file.php` | Puts `installer.php` together: shared + installer classes, screen and font in one file |
| `shared/class-kooch-replacer.php` | Address rewriter: plain, http/https, www, `//host`, JSON-escaped, URL-encoded, server path, inside serialized values (lengths corrected without `unserialize`) |
| `shared/class-kooch-zip.php` | ZIP writer/reader that can stop in the middle of a file; ZIP64; no `zip` extension needed |
| `shared/class-kooch-cipher.php` | AES-256 of ZIP entries |
| `shared/class-kooch-page.php` | The page visitors see while a site moves or is under repair |
| `includes/class-kooch-moved.php` | Closing the old site: redirect to the new address, or the repair page; stops scheduled work |
| `shared/class-kooch-pace.php` | Time, memory, load and disk of the host |
| `installer/class-kooch-import.php` | Writes the tables; rows are rewritten **before** they are inserted, position saved in the same transaction |
| `installer/class-kooch-setup.php` | Installer app: code, checks, database → files → settings, report, clean-up |
| `app/` | React screens (Vite), built into `assets/plugin.*` and `assets/installer.*`. Ticket, stamp, status mark, switch, donut and ticker are adapted from Tarhak (tarhak.ir) |

`shared/` and `installer/` keep to PHP 7.1 syntax, so an old host shows the «PHP is too old» message instead of a parse error.

## Fitting the host
Both sides, building and installing, work in short steps and adjust to the host. The site being packed stays up; speed comes last.

- **Pace** (`app/src/lib/request.ts`): levels 0–3. Each step reports how long the server worked; the rest of the request is WordPress starting and waiting in line, which is what a visitor waits for too. Slow answers mean a higher level: shorter steps, lighter compression, and a longer rest **between** requests (share of time at work 85 / 55 / 30 / 15 %). It slows down at once and speeds up one level at a time.
- **Server** (`shared/class-kooch-pace.php`): raises the level by its own load (`sys_getloadavg` per core), fits steps to `max_execution_time` and pieces to `memory_limit`.
- **Closed page**: a package goes on without its screen. The page says so when it is closed or put away; from then on each step asks this site for the next one, in a request of its own. WP-Cron looks once a minute whether somebody is still at it. The screen takes over again when it comes back. Whether the host lets the site call itself is tried at the start; if not, the page says that it has to stay open, and WP-Cron does what it can. The installer on the new host still needs its page.
- **Lost requests**: asked again after 2–30 s with steps half as long, up to ten times in a row, then an «ادامه» button.
- **Disk**: building stops with 200 MB left, or when a write fails, and the half-made package is deleted at once.
- Missing functions (`set_time_limit`, `chmod`, `disk_free_space`, `sys_getloadavg` …) are never fatal for Kooch. The installer reports what WordPress itself needs (`glob`, `ini_set`, `chmod`, 128 MB of memory).

Two things measured and rejected, do not bring them back: sleeping inside PHP (it holds one of the few processes of a weak host) and extra probe requests or very short steps (each one starts WordPress again). On the weakest host they made visitors wait 8.8 s instead of 4.7 s.

Median answer to a visitor while a package is built (Docker, a WooCommerce shop with 431 MB of files):

| Host | Left alone | Without the pace | With it |
|---|---|---|---|
| 0.4 CPU, 3 PHP processes, 1 visitor | 0.18 s | 0.49 s | 0.30 s |
| 0.2 CPU, 2 PHP processes, 3 visitors | 2.7 s | 4.7 s | 2.9 s |

Installing the whole site on 0.25 CPU, 64 MB `memory_limit`, 10 s time limit: 48 s.

## Safety
- The archive holds the whole database. Its folder and file name are random; it expires; the installer deletes it, and a small mu-plugin (`kooch-cleanup.php`) reminds the admin and deletes the leftovers after a day if the clean-up button was never pressed.
- Without a password, `installer-<random>.php` opens for whoever knows its name; nothing links to it. With one, the archive is encrypted (WinZip AES-256, opens in WinRAR and 7-Zip too), the installer holds only a bcrypt hash, allows 5 tries and then pauses for 10 minutes. The password travels with each request and is never written on the host.
- While it runs, a temporary `wp-config.php` answers every WordPress address with 503, so nobody can reach WordPress' own setup screens. The real one is written last.
- Every file is checked by CRC; at the end the row count of every table is compared with the source and any difference is shown.

## Limits
Single sites only (no multisite), standard `wp-content` place, files up to 4 GB each. A row larger than the target's `max_allowed_packet` cannot be written; the report names its table.

## Orders during a move
What is ordered after the database was read never reaches the new site. So the old site can go under repair right before that (a switch on the scan screen, off by default). When it is closed, the page names the WooCommerce orders that were made since, or made before and paid since: payment callbacks stay open on a closed site.

## Error report
«کپی گزارش خطا» copies versions, stage and error text for an issue. `app/src/lib/report.ts` takes addresses, file names, the database login and quoted values out of the text first. Nothing is sent.

## Stages of the installer
1. Checks of the host, one by one. Anything red stops here.
2. The database is made by the installer, or an existing one is taken. The login is tried: connect, make a table, write and read Persian text, list what is in it. If it is not empty, the owner sees the names and agrees before everything in it is deleted.
3. Database → files → settings. «Start over» undoes exactly this: the tables of the prefix, `wp-content`, `wp-includes`, `wp-admin`, files that are in the archive, and the host's own `.htaccess` and welcome page come back.
4. A few pages are opened as a visitor would open them. Automatic updates wait until the installer files are deleted.

## Tests
`php tests/replacer-test.php`, `php tests/zip-test.php` and `node tests/report-test.mjs` need no WordPress. Coding standards: `phpcs --standard=phpcs.xml.dist` with WPCS and PHPCompatibilityWP.
