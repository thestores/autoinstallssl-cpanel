# Administrator guide

For the hosting provider who runs the cPanel & WHM server. Account owners have their own guide:
[user-guide.md](user-guide.md).

> Development version. Not for production servers yet. See [compatibility.md](compatibility.md) for what
> has been tried and what is still missing.

## What the plugin does

A customer buys a certificate from you and gets a **token**. In cPanel they paste the token, pick the website,
and the plugin does the rest: creates the private key, places the order, proves the domain to the certificate
authority, installs the certificate and replaces it before it ends. Private keys never leave the server; they
are kept in the account's own cPanel SSL storage (SSL/TLS > Private Keys).

Tokens of both certificate sellers work, whichever edition of the plugin is installed: the edition only changes
the name, links and update channel in WHM.

## Coming from AutoInstall SSL 3.x

This is the next AutoInstall SSL: version 4.0.1 follows 3.8.1 and is installed over 3.x as an update.
It has the same ID as version 3.x (`autoinstallssl`), so it is installed **in place of** 3.x: the two cannot run
side by side. Version 3.x gets no further updates.

Installing this version on a server with 3.x:

- removes 3.x's program, pages, icon, WHM page, background tasks and relay, and puts this version's in their
  place under the same names (the feature *AutoInstall SSL* keeps the choices made in Feature Manager);
- sets 3.x's own files aside in `/var/cpanel/autoinstallssl/legacy-3x/` (root only): its settings with the
  reseller API credentials, and its notes. The key of those credentials (`/root/.autoinstallssl.key`) and each
  account's order list (`~/.autoinstallssl/`) stay where they are until the move is over (see below). Databases of
  versions up to 3.6.6 are left alone;
- installs nothing on any website and changes no certificate.

From that moment 3.x's tasks no longer run, so **the install starts the move of its orders by itself**, in the
background: 3.x's reseller API credentials and its test/live mode are taken over first, then every order that can
move is moved. An order that could not move is tried again once a day, and the WHM overview says how many still
wait. *WHM → AutoInstall SSL → Move from 3.x* shows every order and lets you start a look or a move yourself:

- **Look for orders** changes nothing: it lists 3.x's orders in every account and whether each can move.
- **Move** takes every order that can move now. The token 3.x saved becomes this version's token, the order goes
  onto the account's list, and an issued certificate stays as it is: the key 3.x made is found in the account's
  cPanel SSL storage, nothing is reissued and the customer is not asked for anything. An order 3.x had asked a
  new certificate for and not installed yet gets that certificate installed.
- Not moved, with the reason on the page: orders 3.x replaced itself, orders that ended, orders whose domain left
  the account and orders whose website uses another certificate now.
- **Orders 3.x kept no token for** are read by their order number with the reseller API credentials saved here.
  Because a customer can edit that list, the token is used only when the order's domain belongs to that account
  and its website on this server already serves the order's certificate; such an order is taken over as it is,
  never installed anew. Otherwise (no credentials, an order of another reseller account, another certificate on
  the website) the page says why, and the customer adds the token on the AutoInstall SSL page.
- **Take over the credentials** copies 3.x's reseller API credentials (3.8.x keeps them encrypted) for a mode
  that has none here; credentials saved here are never replaced.

**When the move is over, the files 3.x left behind are deleted** by the daily task: each account's
`~/.autoinstallssl/` (deleted as the account), `/var/cpanel/autoinstallssl/legacy-3x/` and
`/root/.autoinstallssl.key`. That happens once every 3.x order is moved or done with (replaced by 3.x itself, ended,
domain gone, website using another certificate), and only after 3.x's reseller API credentials are saved here. It is
never sooner than 7 days after the first automatic move, so a moved order can still be compared with 3.x's record,
and at the latest after 90 days, even if some orders could never move (their customers add the token on the page).
The Move from 3.x page shows the date; after it the daily task does nothing.

The move runs in the background with each account's own rights, never at the same time as the scheduler. From
the command line: `migrate.php look|run [--only=<user>]` in `/usr/local/cpanel/3rdparty/autoinstallssl/bin/`.

Development versions of this plugin were installed as `sslautomation` (and `sslplugin` before 0.39). The install
script takes such an install over: settings, API credentials, logo, ACME subscription, history and the feature
choices move to the new name and the old entry is removed. Its one-click update does not reach this version (the
package has a new name): run the install script once.

## Requirements

- cPanel & WHM 134 LTS or newer on Linux (tried on version 138, AlmaLinux 9). Older servers keep
  AutoInstall SSL 3.x.
- cPanel's own PHP (`/usr/local/cpanel/3rdparty/bin/php`); 8.4 for the update signature check.
- Outgoing HTTPS from the server to the certificate service.
- cron (the scheduler runs every five minutes).
- A `uapi` command that reads its arguments from standard input (cPanel 138 does). Where it does not, the
  background job refuses every step that would put a private key or an order token on a command line, and the
  WHM overview shows a warning; update cPanel & WHM then.

## Install, update, remove

Signed release packages are on the CDN; `release.json` there names the newest one. As root:

    cd /root && curl -fsSO https://ggssl.com/cdn/releases/cpanel-unified/X.Y.Z/autoinstallssl-cpanel-X.Y.Z.zip
    mkdir autoinstallssl-X.Y.Z && cd autoinstallssl-X.Y.Z && unzip -q ../autoinstallssl-cpanel-X.Y.Z.zip
    bash packaging/install.sh

The same script also works from a copy of the repository.

Running the install script of a newer version over an older one also updates it (see *Updates* below for the
update from inside WHM). Settings and the accounts' certificates are kept. The script puts the program in `/usr/local/cpanel/3rdparty/autoinstallssl/`, the pages in the
Jupiter and Meridian themes, the WHM page, the cron entry `/etc/cron.d/autoinstallssl` and cPanel hooks, and prints
the installed version.

Check an installation:

    /usr/local/cpanel/3rdparty/bin/php /usr/local/cpanel/3rdparty/autoinstallssl/bin/sslplugin.php version

Remove:

    bash packaging/uninstall.sh

Removing takes the program, pages, cron entry and hooks away. Certificates, keys and what the websites serve are
**not** touched: they live in cPanel's own storage and stay installed. They are no longer replaced before they
end. Each account's list (`~/.sslplugin/`) is left in its home folder.

## Where things are

- **cPanel**: *AutoInstall SSL* in the *Security* section of every account that has the feature.
- **WHM**: *Plugins > AutoInstall SSL*, with *Overview*, *Logs* and *Settings*. Only root (and resellers
  with all privileges) can open it.

## Updates

The plugin looks for a new version once a day (a cron line in `/etc/cron.d/autoinstallssl`). A new version is shown on
the WHM overview and on the *Updates* page with its notes. *Install* starts the update in the background; it takes
about a minute and the customer pages keep working meanwhile. With *Install new versions automatically* (Settings)
the daily check installs it by itself.

Before anything changes, the plugin checks:

- the publisher's signature on the release description (the plugin carries the public keys);
- that the release is for this product and newer than the installed version (never the same or an older one);
- the size and checksum of the downloaded package, and every file in it against the signed list (a file too
  many, missing or changed stops the update).

The installed version is then kept as a copy, the new version is installed with its own installer and checked
(it must start and report its version). If it does not, the kept copy is installed again by itself. *Go back to
version X* on the Updates page does the same by hand, one step back only. Settings and the accounts' certificates
are not touched by an update or by going back.

The signature check needs PHP 8.4 (cPanel 138 ships it as its own PHP); with an older PHP the Updates page
says so and nothing is installed. The check reaches `https://ggssl.com/cdn/releases/cpanel-unified/` and sends
nothing but a normal web request.

From the command line, as root:

    /usr/local/cpanel/3rdparty/bin/php /usr/local/cpanel/3rdparty/autoinstallssl/bin/update.php status|check|install|rollback

## Who may use it

- **Feature "AutoInstall SSL"** in *WHM > Feature Manager*. Switch it off in a feature list and the icon goes
  away for the accounts of the packages that use that list. Certificates that already exist keep being
  replaced and installed, so a website never runs into an expired certificate because of it.
- An account sees and manages only its own domains. Nothing is shared between accounts.

## Overview

Every account's certificates with status, end date and last check; what needs attention comes first.

- **Counters**: certificates, in progress, need attention, end within 30 days, orders to renew.
- **Check all accounts now**: starts the background run at once.
- **Download diagnostics**: one text file to send to support: plugin, cPanel, PHP and system versions, whether the
  scheduler is in place and when it last ran, the settings (addresses and links only as "set" or "not set"), every
  certificate with its state and problem, and the recent problems with their trace IDs. No tokens.
- Warnings at the top when test mode is on, when the cron entry is missing, when no run has finished for over an
  hour, and when AutoSSL is allowed to replace certificates it did not issue (see below).

## Logs

Every call to the certificate service and every noted problem, per account, newest first: time, account, what
was done, result, how long it took and the **trace ID**. Give the trace ID to support when you report a problem.
Each account keeps its own log in `~/.sslplugin/activity.jsonl` (the oldest entries go when it reaches 256 KB);
the scheduler keeps a copy for this page. Tokens are shortened and nothing secret is kept.

## Settings

| Setting | What it does |
| --- | --- |
| Name shown above the pages | Your brand name on the customer pages and in alert e-mails. |
| Logo | PNG, JPG or WebP up to 1 MB; made smaller on upload and shown in place of the name. |
| Accent colour | Colour of buttons and links on the customer pages. |
| Support page | Link shown to customers who need help, at the foot of every page. |
| Renewal page | Where a customer can buy the renewal; shown when an order ends soon. |
| E-mail alerts / Send a copy to | Alerts to the customer on or off, and an address that gets a copy. |
| Change a DNS record to an approval e-mail after (hours) | Default 8. 0 = never. |
| The same for a wildcard name, after (minutes) | Default 65. 0 = never. |
| Install new versions automatically | Off by default: a new version is only shown, you install it on the Updates page. |
| Test mode | Tokens are checked against the test environment; certificates are not trusted by browsers. Switch it off before customers use the plugin. |

## Reseller API credentials

The 54-character certificate tokens no longer work on their own: every call for such a token is made by this
server with your reseller **Partner Code** and **API key** (from the API settings of your reseller account).
Enter them in *Settings → Reseller API credentials*: one pair for live certificates and, if you use Test mode,
one for the test environment. *Save and try the credentials* tries each pair at once.

- The key is stored for root only (`/var/cpanel/autoinstallssl/credentials.json`, mode 0600), is never shown again and
  never reaches a cPanel account. Leave the key field empty to keep the saved key.
- A cPanel account never calls the certificate service with your credentials itself. Its pages and background job
  hand each call to a small root service (UAPI `AutoInstallSsl::gateway` → admin binary `AutoInstallSsl/Gateway` →
  `bin/relay.php`), which first checks that the customer's token belongs to the order, allows only the plugin's own
  calls on that one order, takes your cost out of every answer, and blocks an account for the rest of the hour
  after 30 wrong tokens.
- Without credentials, customers with such a token are told that you have not finished the setup yet; nothing is
  lost and everything is tried again once the credentials are saved.
- With the credentials the server also reads your product list once a day (`relay/products-<mode>.json`, root only),
  so the order form knows each product's rules: whether the main name may or must be a wildcard. Prices and
  product names are not kept and never reach an account.
- The 64-character tokens need nothing here.

## How a domain is proven

File and DNS record come first; an approval e-mail is only the fallback.

- **File**: placed in the website's folder under `/.well-known/pki-validation/` and removed after the
  certificate is issued. cPanel's HTTPS redirect leaves this folder on plain HTTP, so it works with the
  redirect on.
- **DNS record**: added to the domain's zone in cPanel when this server really answers for the domain.
  Otherwise the record is shown to the customer to add at their DNS provider. Wildcards are always proven by DNS.
  Before the certificate authority is asked to look, the record is looked up through this server's resolver: a
  check that finds nothing makes the authority wait about an hour. A record that is still not seen after an hour
  is reported anyway, in case this server's resolver is wrong.
- **Approval e-mail**: a DNS record that is not confirmed within the time set above is changed to an approval
  e-mail to `admin@` the domain, once per name. The time counts from when the record was added, not from the order;
  when no record is ever added, it counts from the order. The customer is told by e-mail and on the page.

Before an order is sent the set-up form checks the domain the way the certificate authority will: a CAA record
that forbids the authority, a name that points nowhere or to another server, a validation file that cannot be
read from outside. The customer gets a warning and can fix it or order anyway.

## Alerts

Customers get an e-mail when validation is stuck, something failed, the order behind a certificate ends soon,
or a DNS proof was changed to an approval e-mail. Mails go to the account's contact address in cPanel and are
sent from the account's own address on this server, with the name from the settings. The same things are listed
under *Needs your attention* at the top of the account's certificate list. cPanel's notification bell does not
accept messages from plugins, so there is nothing there.

The mails are designed HTML mails with the logo and accent colour from *Branding* (a WebP logo is left out: many
mail programs cannot show it, so the brand name is shown instead). Each one also carries the same text as plain
text, for mail programs that show no HTML.

Each customer can send their alerts to another address or switch them off for their account (*E-mail alerts* on
the certificate list). The copy address from the settings still gets every alert, also for an account whose
owner switched them off. With alerts off in WHM the customer's choice has no effect.

## Languages

The cPanel pages and the alert e-mails follow the language each account chose in cPanel. The plugin has English
and French; any other language shows English. The WHM pages, the logs and the command line stay in English.
Messages the certificate service sends back (shown in the activity list) are shown as they came.

The texts live in `locales/<code>.php` in the plugin folder, keyed by the English text. `php tools/i18n.php fr`
in the source lists texts that are missing in a language file or no longer used; the tests fail on either.

## AutoSSL with an ACME subscription

An ACME subscription (Sectigo ACME certificate-as-a-service, RapidSSL or GeoTrust Plan & Automate switched to
ACME) can be the certificate source of cPanel's own AutoSSL, in place of Let's Encrypt. AutoSSL then proves,
orders, installs and renews the certificates of all accounts itself; the plugin only adds the provider.

1. In your reseller account, open the subscription and copy the ACME server address, the EAB key ID and the EAB
   HMAC key.
2. *WHM → Plugins → AutoInstall SSL → Settings → ACME subscription for AutoSSL*: enter the three values and save.
   The server address is tried at once. The HMAC key is stored for root only
   (`/var/cpanel/autoinstallssl/acme.json`, mode 0600) and never shown again; leave it empty to keep the saved key.
3. *WHM → SSL/TLS → Manage AutoSSL → Providers*: choose **AutoInstall SSL (ACME)**, accept the certificate
   authority's terms (Sectigo: Certificate Subscriber Agreement; DigiCert: Master Services Agreement) and save.
   WHM registers the ACME account with the subscription.
4. AutoSSL runs every 3 hours, or at once with *Run AutoSSL For All Users* or *Manage Users*.

- Only names on the subscription are certified. The certificate authority refuses a whole order for one name that
  is not on it, so the provider leaves such names out (the log says "This name is not on the ACME subscription")
  and asks again after an hour; names added to the subscription are picked up on the next run. The `www` name of a
  subscription domain needs no own entry.
- Needs cPanel's Let's Encrypt provider package (`cpanel-letsencrypt-v2`), installed on every cPanel server
  by default. Without it the settings card says the provider is not available.
- Removing the plugin while AutoSSL uses this provider switches AutoSSL back to Let's Encrypt first.
- Tried on cPanel 138 with a Sectigo ACME subscription and with RapidSSL Plan & Automate (DigiCert ACME).

## The customer's own ACME subscription

Next to the server-wide AutoSSL provider above, each cPanel account can connect an ACME subscription of its own
(*Certificates → ACME subscription*): the account owner pastes the ACME server address and EAB keys their seller
shows for it. The plugin's own ACME client then issues and renews a certificate per website (domain + `www`,
http-01 file proof), in the account's unattended run, as the account; nothing goes through root or the
reseller's credentials. Settings and the ACME account key stay in the account's plugin folder
(`~/.sslplugin/acme.json`, `acme-state.json`, mode 0600). Websites with a token certificate order are left to
that order. The WHM overview lists these certificates with the account's other ones.

## Working beside cPanel's own SSL tools

- **AutoSSL**: certificates of this plugin are replaced well before they end, so AutoSSL leaves them alone. If
  *Manage AutoSSL > Options > "Allow AutoSSL to replace invalid or expiring non-AutoSSL certificates"* is on,
  AutoSSL steps in only when one is broken or in its last 3 days, for example after an order ended. Switch the
  option off if AutoSSL should never touch them.
- A name taken off a certificate on a replacement is given back to AutoSSL when the account has AutoSSL and
  the domain is not excluded from it.
- A website that got another valid certificate after ours (an upload, AutoSSL) keeps it. Ours is shown as
  **Not in use** and the customer can put it back.
- **HTTPS redirect**: the certificate page offers cPanel's own *Force HTTPS Redirect* per website. HSTS is not
  offered: cPanel has no setting for it, and the plugin does not change the website's `.htaccess`.

## When accounts and domains change

cPanel hooks tell the plugin at once when an account is removed, renamed, restored or transferred, and when a
domain is removed; the scheduler catches anything else within five minutes.

- A certificate replaced somewhere else (another server, the provider's client area) is noticed within a day.
  The customer chooses on the page: take it over again, or leave it to the other system.
- After a server move the plugin pauses for an account until the customer confirms the move on the page.

## Where the data is

- Program: `/usr/local/cpanel/3rdparty/autoinstallssl/`.
- Updates: `/usr/local/cpanel/3rdparty/autoinstallssl-update/` (root only: the kept previous version) and
  `/var/cpanel/autoinstallssl/update.json` (what the last check and update found).
- Server settings: `/var/cpanel/autoinstallssl/` (readable by every account, never holds secrets), except
  `credentials.json` and `relay/` (root only: your API credentials and the relay's own records).
- Each account's list and log: `~/.sslplugin/` in the account's home folder (only the account can read it).
- Private keys and certificates: the account's cPanel SSL storage.

## Command line

As root, for one account (`<user>`):

    sudo -u <user> /usr/local/cpanel/3rdparty/bin/php /usr/local/cpanel/3rdparty/autoinstallssl/bin/sslplugin.php <command>

Commands: `version`, `store:list` (the account's certificates), `job:run` (run the account's check now),
`reissue:run <id>`, `key:cleanup`, `store:remove <id>`, `migrate:look` and `migrate:run [<order>]` (the account's
AutoInstall SSL 3.x orders).

## Known limits

- No signed release is published yet: the Updates page says the update server cannot be reached until the
  first one is.
- Under the Meridian theme the page opens on its own, in Meridian's fonts with a *Back to cPanel* link: cPanel 138
  gives no Meridian frame to any third-party page (its extensions can only add cards). When a later cPanel offers
  one, the plugin uses it without an update.
- Organisation and extended validation (OV / EV): the form asks for the organisation only when the order says
  it is OV / EV, which is known for the 54-character tokens (with reseller API credentials saved). With the
  64-character tokens the validation type cannot be read, so an OV / EV order is sent without organisation
  details and the certificate authority asks the reseller for them.
- A reseller has no overview of their accounts' certificates.
- English and French only (the account's cPanel language picks one).
