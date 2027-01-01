# Changelog

Short public list. 0.41.0 is the first signed release package (self-update); earlier versions were development
versions installed with `packaging/install.sh`.

## Unreleased
- Fixed: the time before a DNS record is changed to an approval e-mail now counts from when the record was added.
  Before, it counted from the order, so a record added late was given up after a few minutes.

## 4.1.4 – 2026-12-28
- Fixed: replacing a wildcard certificate that also holds the domain itself (Sectigo adds "example.com" to
  "*.example.com") failed with "Count of single SAN exceeded": the domain was sent as an extra name of the order,
  which a wildcard order does not have. The replacement, automatic or by hand, now asks for the wildcard alone and
  the certificate authority adds the domain as before. On the Replace page the domain is no longer shown as a
  ticked extra name.

## 4.1.3 – 2026-12-22
- Fixed: certificate data written on this server from a jailed shell (where the machine ID is not visible) is no
  longer taken for an account moved from another server. Before, everything for that account paused until the owner
  confirmed the move in cPanel.

## 4.1.2 – 2026-12-22
- Internal: the largest parts of the code were split into smaller ones and repeated code was merged. Nothing changes
  in how the plugin works or looks.

## 4.1.1 – 2026-12-21
- Changed: the background job now runs every 5 minutes instead of every 10, so an order waiting for its
  certificate is looked at every 5 minutes and a new certificate is installed sooner. An installed certificate is
  still looked at once a day. The update writes the new schedule by itself.
- Changed: a validation file or DNS record is placed automatically only in the forms certificate authorities use
  (a short .txt file; a record on a name starting with "_" or a TXT on the name itself). Anything else is shown to
  place by hand.
- Fixed: one certificate with an unexpected error no longer stops the background run for the other certificates of
  the account; the error is written to the activity log.
- Fixed (ACME subscription): a certificate whose install failed is installed again later instead of being ordered
  again every hour, and a website the panel could not read for a moment no longer gets a new certificate.
- Fixed: sending the order form again after an unconfirmed order first checks whether that order was placed, so its
  key is never lost; the key of an order or replacement given up without a clear answer is kept for a week, in case
  the certificate authority still issues for it.
- Fixed: an answer with a status word the plugin does not know no longer resets the waiting time and the switch from
  DNS to e-mail.
- Fixed: a website the first install failed on, which still has the certificate it had before, is tried again on the
  daily look instead of being taken for the owner's own choice; a certificate on no website is not replaced
  automatically.
- Faster background runs on large servers: accounts that never used the plugin are skipped, and an account with
  nothing to look after no longer asks cPanel anything.
- Fixed: a background run that overran its time is now really stopped, instead of running on into the next one.
- Fixed (move from 3.x): an order whose 3.x entry could not be marked as moved is reported as failed and tried again,
  and a 3.x order list cut short by a crash is no longer taken for an empty one (its folder is then never deleted).
- Fixed (move from 3.x): a move that stops on an error no longer shows as "moving" in WHM for an hour; the server
  log says it stopped.
- Fixed (ACME subscription): when the ACME server no longer accepts the account (keys that ran out or were withdrawn),
  the website's names are no longer tried one by one and marked as "not on the subscription".
- New (ACME for AutoSSL): an optional "CAA domain of the certificate authority" in WHM settings, for an ACME server
  that belongs to the seller rather than the authority. Without it, well-known ACME servers (Sectigo, ZeroSSL,
  DigiCert and others) now give the right CAA domain; before, a seller's server name was taken for it, and AutoSSL
  left out domains whose CAA record allowed the real authority.
- Reloading a page or going back after a form no longer sends the form again (for example a second approval
  e-mail): pages and WHM settings now show the result by a redirect.
- Security: the cPanel file writer itself takes only plain .txt validation file names, as a second guard behind the
  order check.
- Fixed: validation files and DNS records the plugin could not take away are tried again later (for a week), and a
  validation file the certificate authority replaced with a new one is removed.
- Smaller fixes: an entry that is in use now says so instead of "the page was open for too long"; a download with a
  token that can no longer be read shows a clear reason; long e-mail subjects in other scripts are encoded so every
  mail program shows them; a logo of more than 3000 pixels a side is refused with a clear reason.
- Fixed: a long install on many websites is no longer taken for a stopped one, so a second install never starts
  beside it; the files that keep the state of TSS tokens are written whole, so a page never reads half a file;
  secret values are masked in the logs.

## 4.1.0 – 2026-12-21
- New: for a 64-character token the plugin now reads the rules of the certificate type (DV / OV / EV, whether a
  wildcard is allowed, the accepted proof methods) once per certificate, as it already did for 54-character tokens.
  So for these tokens too the order form asks for the organisation on an OV / EV order, and hides or fixes the
  wildcard choice as the certificate type requires. Certificates added earlier get the rules at their next check.

## 4.0.2 – 2026-12-21
- Security: a certificate is installed without sending its private key: cPanel takes the fitting key from the
  account's own key store, where the keys of this plugin's orders are made. The key goes along only when cPanel
  does not hold it (an ACME certificate), and then on standard input.
- Security: on a cPanel whose uapi command ignores standard input, the background job no longer falls back to the
  command line for a private key or an order token: that step is refused with a clear message, and the WHM
  overview and the diagnostics file say so. Calls without private data keep the old way there.

## 4.0.1 – 2026-12-21
- AutoInstall SSL continues from its 3.x versions: 4.0.1 is the next version after 3.8.1 (4.0.0 was not
  released) and replaces 3.x on the server (installed over it, its orders moved), so 3.x installs get it as an
  ordinary update. The 0.x versions below were the development versions of this plugin.
- New: once the move from 3.x is over, the daily task deletes the files 3.x left behind (each account's 3.x list,
  its saved settings and key file): not before 7 days after the first automatic move, at the latest after 90 days.
- New: the certificate page says when an ordered name is not in the installed certificate (the authority left it
  out, usually a www name with no address record) and how to get it back with Replace now.
- The same warning or error is written to the Activity screen once in six hours instead of at every background
  run.
- New: an order cancelled while its certificate was still on its way now sends the account owner one e-mail
  that no certificate will come from it (until now only a cancelled order with an installed certificate did).
- Security: the background job hands its arguments to cPanel's uapi command on standard input instead of its
  command line, so private keys and certificate tokens can no longer be seen in the server's process list by
  other accounts (a cPanel whose uapi ignores that input keeps the old way; changed in 4.0.2).
- Security: the cPanel and WHM pages send a Content-Security-Policy (no framing by other sites, no plugins,
  forms only to this server) and Referrer-Policy same-origin.
- The ACME subscription page and the background job no longer undo each other's changes (a website turned off
  while a certificate was being issued stayed off), and a customer's choice of proof made while the background
  job was checking the same order is no longer reverted.

## 0.44.1 – 2026-12-20
- The move from AutoInstall SSL 3.x now starts by itself: the install takes 3.x's reseller API credentials and its
  test/live mode over and moves the orders in the background; orders that could not move are tried again every
  day, and the WHM overview says how many still wait. *Move from 3.x* in WHM stays for looking and for a move by hand.

## 0.44.0 – 2026-12-20
- The plugin is now **AutoInstall SSL**: the name and logo in WHM, in cPanel (icon, feature, page), in the alert
  e-mails and in the AutoSSL provider, "AutoInstall SSL (ACME)". A host's own name or logo still takes the place
  of the logo on the customers' pages.
- The plugin's ID is `autoinstallssl`, the ID of AutoInstall SSL 3.x, and it is installed **in place of 3.x**: the
  installer removes 3.x's program, pages, WHM page and tasks, sets its settings aside
  (`/var/cpanel/autoinstallssl/legacy-3x/`) and leaves the accounts' order lists where they are. *Move from 3.x*
  then moves the orders as before; the WHM overview reminds you until it has run. An order 3.x had asked a new
  certificate for and not installed yet now moves too.
- Installs under the earlier names (`sslautomation`, `sslplugin`) are taken over by the install script: settings,
  API credentials, logo, ACME subscription, history and feature choices. The package is now
  `autoinstallssl-cpanel-X.Y.Z.zip`; the one-click update of 0.43.0 and earlier does not reach this version, so
  run `packaging/install.sh` once.

## 0.43.0 – 2026-12-20
- New: *WHM → SSL Automation → Move from 3.x* moves the orders of AutoInstall SSL 3.x over with the tokens it saved:
  no customer is asked for anything, nothing is reissued and every website keeps its certificate; the old plugin
  then leaves the order alone. Its reseller API credentials can be taken over too.
  An order it kept no token for (or whose token is refused) is read by its order number with the reseller API credentials, used only when
  the account's website already serves that order's certificate.
- The private key of a certificate added by token is found among all of the account's keys (it was only looked
  for among 60), and faster: keys are compared by their public part, only the fitting one is opened.
- Logs and printouts never carry what the seller charged for an order (total, tax, prices), whatever the
  Gateway's answer holds.
- OV / EV: while the order waits, the certificate page says whether the organisation is confirmed yet (TheSSLStore
  orders, from the order answer through the server's relay).
- An extra name the customer wanted proven by DNS record, which the order later shows with a file, is changed back
  to DNS once.
- A certificate that a newer order replaced no longer shows "Installed on".

## 0.42.0 – 2026-12-19
- New: alert e-mails are HTML mails with the hosting provider's logo and accent colour (WHM → Branding), with the
  same text as plain text beside them for mail programs that show no HTML. A WebP logo is left out of the mail.
- Tried: CloudLinux OS 9 with CageFS on for the accounts; nothing has to be added to CageFS.

## 0.41.0 – 2026-12-19
- New: a cPanel account can connect its own ACME subscription (*Certificates → ACME subscription*): paste the
  ACME server address, EAB key ID and HMAC key from the seller's subscription page, accept the certificate
  authority's terms when it asks. The plugin's own ACME client then issues a certificate for each website (domain
  and www, proven by file), installs it and renews it 30 days before it ends. Names not on the subscription are left
  out and asked again hourly; a name whose proof fails is tried again the next day. Websites with a token order of
  their own are left to that order.

## 0.40.0 – 2026-12-18
- New: cPanel's AutoSSL can get its certificates from an ACME subscription (Sectigo ACME certificate-as-a-service,
  RapidSSL / GeoTrust Plan & Automate on ACME) in place of Let's Encrypt. Enter the subscription's ACME server and
  EAB keys in *Settings → ACME subscription for AutoSSL*, then choose **SSL Automation (ACME)** in *Manage AutoSSL*.
  Names that are not on the subscription are left out of the order (and logged) instead of failing it.

## 0.39.0 – 2026-12-18
- The plugin's ID is now `sslautomation` (decided name): program in `/usr/local/cpanel/3rdparty/sslautomation/`,
  settings in `/var/cpanel/sslautomation/`, cron `/etc/cron.d/sslautomation`, cPanel pages and Feature Manager
  feature `sslautomation`, WHM *Plugins > SSL Automation*, UAPI module and root service `SslAutomation`, package
  `sslautomation-cpanel-X.Y.Z.zip`. Installing over a version with the old ID moves the settings and API
  credentials, keeps each package's feature choice and removes the old files. The accounts' own lists stay where
  they are.
- A check the certificate authority refuses because the names are proven already ("Domain has already been
  validated", seen on an OV order while the organisation was still being checked) now marks those names as proven
  and stops asking every hour.
- Lowest supported cPanel & WHM version: 134 LTS. AutoInstall SSL 3.x stays supported for 12 months after the
  first public release (fixes only).

## 0.38.0 – 2026-12-15
- Organisation-validated certificates (OV / EV): when the order says it is one, the form asks for the
  organisation's legal name, address and phone (the contact's phone if left empty) and sends them with the order.
  The certificate request names the organisation too, also on a later replacement, and a renewal form starts with
  the same details. While the order waits, the certificate's page says the organisation is being checked. Known
  for the 54-character tokens only; the 64-character tokens do not say the validation type.

## 0.37.0 – 2026-12-15
- For the 54-character tokens the order form now knows the product's own rules: a certificate that cannot be a
  wildcard no longer offers one, and a wildcard-only certificate is a wildcard without asking. The root relay
  reads the reseller's product list (at most once a day, cached root-only) and adds only validation type,
  wildcard rules, proof methods and the most names to the order answer; no labels or prices. Orders with the
  64-character tokens are unchanged (their product rules are still not readable with the token).

## 0.36.1 – 2026-12-15
- The root relay for the 54-character tokens carries only the request fields the plugin itself sends (and, inside
  them, only names, validation methods and the two contacts). With the reseller's credentials attached the
  certificate service might accept more than a token alone could, such as a paid change; anything else is now
  refused before it leaves the server. Header lines with a line break are dropped.

## 0.36.0 – 2026-12-15
- The 54-character certificate tokens work again: their seller no longer accepts a token on its own, so the
  hosting provider now enters reseller API credentials (Partner Code + API key) in WHM → Settings, and every call
  for such a token is made by root with them. A cPanel account reaches them only through a small root service
  that checks the token belongs to the order, allows only the plugin's own calls on that order and removes the
  reseller's cost from the answers. Without credentials the customer is told the setup is not finished.

## 0.35.0 – 2026-12-15
- A DNS record (placed by the plugin or added by the customer) is looked up before the certificate authority is
  asked to check it. While it cannot be seen yet nothing is asked: a check that finds nothing makes the
  authority wait about an hour. The customer's *Check again* says so. After an hour it is asked anyway.

## 0.34.0 – 2026-12-15
- An order that includes wildcard extra names now offers them: the order form and the Replace page list
  `*.domain` for each of the account's domains, up to the number the order includes, beside the plain extra
  names. They are always proven with a DNS record. Before, such names could not be chosen at all.

## 0.33.0 – 2026-12-15
- The cPanel pages and the alert e-mails are in the account's cPanel language. French comes with this version
  (as in the earlier plugin); any other language shows English. WHM pages and logs stay English.
- Texts are kept in `locales/<code>.php`, keyed by the English text; `tools/i18n.php` lists missing and unused
  texts and a test fails on either, so a new text cannot ship without its translation.

## 0.32.1 – 2026-12-15
- A waiting certificate page no longer redraws itself every minute only because the time of the last look
  changed: that time is updated in place, and the page is redrawn only when something else changed. A section
  the customer opened (for example the downloads) stays open, also when the page is redrawn.

## 0.32.0 – 2026-12-15
- Updates can be checked on servers whose PHP has neither Ed25519 in OpenSSL (before PHP 8.4) nor sodium: the
  signature is then checked in plain PHP (about 30 ms), so older cPanel versions can update themselves too.

## 0.31.1 – 2026-12-14
- The certificate authority is no longer asked to check right after a proof is put in place. It looks on its own
  when the order is placed; after that the background job asks once the proof has been there for five minutes,
  and the customer's button asks from one minute on. A check asked for too early finds nothing, and Sectigo then
  does not look again for about an hour: a DNS-validated order on Plesk for Windows waited that hour.
- After a check was asked for, the next one is asked no sooner than an hour later (before: the job every
  15 minutes, the button every 2). The note under the button says when the last check was asked.

## 0.31.0 – 2026-12-14
- A certificate page that waits for something (validation, an install, an unconfirmed request) updates itself
  about every minute instead of asking the customer to reload it. Plain script, no library; it pauses while the
  tab is hidden or a form on the page is in use, and stops after about half an hour.

## 0.30.3 – 2026-12-14
- When the background job asks again for a way that came with nothing to place, it reads the order again at once
  and places what came back in the same run, instead of one run (about 10 minutes) later.

## 0.30.2 – 2026-12-14
- "Replace now" on an order with extra names keeps a "www." name that was chosen as one of them: it was taken for
  the free "www." twin of a single-name certificate, shown unticked and left off the new certificate.

## 0.30.1 – 2026-12-14
- "Replace now" on orders that keep their names allows adding names again, up to what the order includes (for
  example after more names were bought for the order); the names on the certificate now are locked. When the
  order has no room left, the page says to add more names to the order first.

## 0.30.0 – 2026-12-14
- "Replace now" offers no change of names for orders whose names cannot change: the page says the new certificate
  covers the same names, and such a request is never sent with other names.

## 0.29.1 – 2026-12-12
- A name that was given a way to be proven but nothing to place (no file, no DNS value) for ten minutes is asked
  for the same way once more by the background job. Seen on names added by "Replace now": the certificate no
  longer waits for the customer to pick the way again by hand.

## 0.29.0 – 2026-12-10
- Certificate page: the period the order was bought for ("Order period: 1 year"), from the certificate service.

## 0.28.0 – 2026-12-10
- Signed self-update. The module looks for a new version once a day; WHM shows it with its notes and installs it
  on request (or by itself, if set in WHM > Settings). Every version is checked against the publisher's
  signature and every file against the signed list before anything changes; the installed version is kept and
  put back when the new one does not start. One step back is possible from the new Updates page.

## 0.27.0 – 2026-12-10
- cPanel: "E-mail alerts" page. The customer can send alerts to another address or switch them off for the
  account; the hosting provider's copy address still gets them.

## 0.26.0 – 2026-12-10
- Downloads also for an issued certificate that no website here uses (not installed yet, not in use, managed
  elsewhere): the files come from the certificate service, the key from cPanel when it is there.
- Intermediates cPanel does not keep for a website are taken from the order when they belong to that certificate.
- Fix: cPanel's "no bundle" sentence was taken for intermediate certificates (download with intermediates,
  putting a previous certificate back).

## 0.25.0 – 2026-12-10
- WHM overview: "Download diagnostics", one text file for support with versions, scheduler state, settings,
  certificates and recent problems with trace IDs.

## 0.24.2 – 2026-12-10
- Meridian theme: the page uses Meridian's fonts and a lighter top bar with the way back to cPanel.

## 0.24.1 – 2026-12-10
- Documentation: administrator guide, user guide, compatibility page, this changelog.

## 0.24.0 – 2026-12-09
- "HTTPS for visitors" on a certificate's page: cPanel's redirect from HTTP to HTTPS, per website.

## 0.23.0 – 0.23.2 – 2026-12-09
- "Needs your attention" at the top of the certificate list.
- A server error from the certificate service after an order or replacement no longer counts as refused: the
  order is checked first and nothing is sent twice.
- A replacement asked for by hand no longer promises an automatic retry when it is refused.

## 0.22.0 – 2026-12-09
- Signature check for future updates, without the sodium extension.

## 0.21.0 – 2026-12-09
- Activity screen for the account; the `www.` address can be added on multi-domain orders.

## 0.19.0 – 0.20.0 – 2026-12-09
- Prove a waiting name another way; send the approval e-mail again.
- WHM Logs page with trace IDs.

## 0.16.0 – 0.18.0 – 2026-12-08
- Checks before an order is sent (CAA, where the name points, the validation file seen from outside).
- Change the extra names on a replacement.
- Names taken off a certificate are given back to AutoSSL.

## 0.14.0 – 0.15.0 – 2026-12-08
- Order limits from the token: how many extra names and wildcards.
- A wildcard also goes on the subdomains one level below that have no certificate of their own.

## 0.10.0 – 0.13.0 – 2026-12-06
- E-mail alerts, cPanel hooks, branding with logo, downloads.

## 0.9.0 – 2026-12-06
- Renewal: warnings before the order ends, Renew with a new token.

## 0.1.0 – 0.8.0 – 2026-12-05
- Token, order, domain validation, install, background job, WHM overview and settings, automatic and manual
  replacement, take over a certificate replaced elsewhere, server move.
