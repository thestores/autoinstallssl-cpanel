# Compatibility

What the plugin has been tried on. "Tried" means walked through on the development server with test (sandbox)
certificates; no production server has run it yet.

## Platform

| | Status |
| --- | --- |
| cPanel & WHM 138, AlmaLinux 9, cPanel's PHP 8.4 | Tried |
| cPanel & WHM 134 LTS, the lowest version supported | Tried (2026-12-19): signed package installs (11.134.0.94, AlmaLinux 9); on a licensed 11.134.0.95 (Ubuntu 22.04) the customer pages in Jupiter (134 has no Meridian), the WHM page, the background job and a certificate ordered, proven by file, issued and installed. Plugin PHP 8.4.29 as on 138 |
| cPanel & WHM older than 134 | Not supported: this version does not install there; such servers can only keep AutoInstall SSL 3.x, which gets no further updates |
| CloudLinux OS 9 with CageFS on for the accounts | Tried (2026-12-19, cPanel 138): pages in Jupiter and Meridian, the background job, a certificate ordered, proven by file, issued and installed. The pages and the job run outside the account's cage, so nothing has to be added to CageFS |
| Ubuntu 22.04 (cPanel 134 LTS) | Tried (2026-12-19): install script, pages, WHM page, job, AutoSSL provider listed, alert mail through the server's mail program, a certificate issued and installed |
| Ubuntu 24.04 (cPanel 134 LTS) | Tried (2026-12-20): signed package, pages in Jupiter, WHM page, job, AutoSSL provider listed, a certificate ordered, proven by file, issued and installed |
| Jupiter theme | Tried |
| Meridian theme | Tried: icon and pages work, in a page of their own with Meridian's fonts and a way back to cPanel. cPanel 138 gives third-party pages no Meridian frame (its extensions are cards only) |
| Apache | Tried |
| LiteSpeed / OpenLiteSpeed | Validation file self-check adjusted; not tried end to end |

## Certificates

| | Status |
| --- | --- |
| Single name (with `www.`) | Tried |
| Several names, `www.` as an extra name on multi-domain orders | Tried |
| Wildcard (DNS proof, installed on subdomains one level below) | Built and unit-tested, not tried end to end |
| RSA 2048 key | Tried |
| RSA 4096 and ECDSA keys | Offered on the form, not tried end to end |
| Organisation and extended validation (OV / EV) | Organisation details on the form, order placed with a test token of one seller (the other seller's tokens do not say the validation type) |
| Tokens of both sellers | Tried with test tokens of both |

## Proving the domain

| | Status |
| --- | --- |
| File | Tried |
| DNS record, DNS on this server | Tried; also live end to end 2026-12-19 (Sectigo CNAME into the local zone, served by PowerDNS, certificate issued about 7 minutes after the order, record removed after) |
| DNS record, DNS elsewhere (record shown to the customer) | Tried |
| Changing the way for a waiting name | Tried |
| Approval e-mail as fallback for a DNS record, sending it again | Tried |
| File with cPanel's HTTPS redirect on | Tried |

## Life of a certificate

| | Status |
| --- | --- |
| Order, issue, install | Tried |
| Replace now, with and without changed names | Tried with both sellers (adding a name to an order with free name slots: 2026-12-19) |
| Automatic replacement before the end | Tried with shortened dates |
| Renewal with a new token | Tried |
| A certificate replaced somewhere else (take over, leave to the other system) | Tried |
| Server move | Built and unit-tested, not tried end to end |
| AutoSSL next to the plugin, names given back to AutoSSL | Tried |
| Own ACME client per account (customer's subscription, http-01): DigiCert ACME via RapidSSL Plan & Automate, Sectigo ACME | Tried (cPanel 138) |
| AutoSSL provider "AutoInstall SSL (ACME)": Sectigo ACME, RapidSSL Plan & Automate on ACME (DigiCert) | Tried (cPanel 138) |
| Subdomain removed, account renamed or removed, backup restored on the same server (hooks) | Tried |
| Account transferred from another server | Not tried |
| Downloads (certificate, intermediates, key, PFX), also of an issued certificate not installed here | Tried |
| HTTPS redirect per website | Tried |
| Update from inside WHM: install, refusals, automatic undo, going back | Tried with a test release and test key |
| Move from AutoInstall SSL 3.8.1: an order placed, issued and installed by 3.x, moved without a reinstall | Tried (TheSSLStore sandbox, account with 94 keys) |
| Move from 3.x, order with no saved token: token read by order number (reseller credentials), served-certificate check | Tried (TheSSLStore sandbox) |
| Update from a working AutoInstall SSL 3.8.1 (installed from its package, an order issued and installed by 3.x): this version installed over it | Tried (2026-12-20, TheSSLStore sandbox): 3.x program, pages and tasks removed, credentials taken over, the order moved by itself seconds after the install, the same certificate stays on the website |

## Not there yet

- A published signed release (the update itself is built; the first release waits for its signature).
- The Meridian frame around the page, once cPanel offers one to plugins (used automatically then).
- A reseller's overview of their accounts.
- Languages other than English and French.
