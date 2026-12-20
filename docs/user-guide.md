# User guide

For the owner of a website in cPanel. Your hosting provider's guide is [admin-guide.md](admin-guide.md).

You need a **certificate token** from your hosting provider. The token says which certificate you bought.

## Add a certificate

1. In cPanel open **AutoInstall SSL** in the *Security* section.
2. Choose **Add certificate** and paste your token.
3. Choose the domain the certificate should protect. If your certificate can cover more names, tick the ones you
   want: the `www.` address, other domains and subdomains of your account. If your order includes wildcard
   names, *More options* also lists `*.` names (for example `*.example.com`, every subdomain of example.com);
   they are always proven with a DNS record.
4. Fill in the contact and send the form. An organisation-validated certificate (OV or EV) also asks for your
   organisation's legal name and address, exactly as registered; the certificate authority checks them in official
   registers and may phone the organisation, which usually takes one to three days (a few more for EV).

That is all. The private key is created in your cPanel account, the order is placed, the domain is proven and
the certificate is installed, usually within a few minutes. You can close the page; the work goes on without you.

## If the form warns you first

Before anything is ordered the form looks at your domain the way the certificate authority will. It may say:

- **The CAA record allows only …**: your domain's DNS names the authorities that may issue for it, and the one of
  your certificate is missing. Add it to the CAA record or remove the record.
- **… does not point to any server yet** or **a test file could not be seen from outside**: the domain points
  somewhere else, or something in front of the website hides the file. Point the domain to this server, or
  choose a DNS record as the proof.

Fix it and send the form again, or tick **Place the order anyway**. A DNS change you made a moment ago can take a
while to be seen.

## How your domain is proven

Left to itself, the plugin picks the way that works:

- **File**: a small file is placed on your website. Nothing to do.
- **DNS record**: when your domain's DNS is on this server, the record is added for you. When your DNS is
  somewhere else, the page shows the record; add it at your DNS provider and choose **Check again**. The
  certificate authority is only asked to look once the record can be seen. Wildcard certificates are always
  proven this way.
- **Approval e-mail**: only when a DNS record is not confirmed in time. An e-mail goes to `admin@` your domain;
  open it and approve. The page tells you when this happened.

On the page of a waiting certificate you can change the way for a name, or have the approval e-mail sent again.

## What the statuses mean

| Status | Meaning |
| --- | --- |
| Not set up | The token is accepted. Choose the domain. |
| In progress | The certificate authority is checking the request. |
| Ready to install | Issued, not installed yet. It is installed with the next run. |
| Active | Installed and protecting your website. |
| Renew soon | The order behind the certificate ends soon. Get a new token and choose **Renew**. |
| Renewing / Replacing | A new version is on its way. |
| Not in use | The website uses another certificate now. You can put this one back. |
| Replaced | A newer order took over the website. Kept for your records. |
| Needs your decision | The certificate was replaced somewhere else. The page asks what to do. |
| Managed elsewhere | You chose to let another system replace this certificate. |
| Needs attention | Something went wrong. The page says what. |
| Order ended / Ended | The order has ended. Ask your hosting provider for a new token. |

At the top of the list, **Needs your attention** gathers what is waiting for you.

## Things you can do on a certificate's page

- **Download** the certificate and its intermediates, also together in one file, the private key, or all of
  it as a PFX file protected by a password you choose. This works as soon as the certificate is issued, also when it
  is not installed here (yet), and the private key as long as it is in your cPanel account.
- **Replace now** (a reissue), for example to add or remove a name (some orders only allow adding names, up to the number the order includes; names already on such a certificate stay), or when the private key may have been seen
  by someone else. The website keeps the current certificate until the new one is installed.
- The certificate page shows the order period (for example 1 year) and the day the order ends.
- **Renew** with a new token before the order ends. The form is filled from the old certificate.
- **HTTPS for visitors**: per website, switch the redirect from HTTP to HTTPS on or off. A visitor who opens
  `http://` is then sent to `https://`. Switch it on when every page of your website works over HTTPS. cPanel
  applies the change within about a minute.
- **Activity**: what was done for your certificates, newest first, with a code that helps support.

## E-mails you may get

You are told by e-mail when validation is stuck, something failed, a DNS proof was changed to an approval e-mail,
the order behind a certificate ends soon, or an order is cancelled (also one whose certificate was not installed
yet). They go to the contact address of your cPanel account
(*Contact Information*).

Under **E-mail alerts** on the certificates page you can send them to another address, or switch them off for
your account. What needs you is still shown at the top of the certificates page.

## Your own ACME subscription

If you bought a certificate subscription that works with ACME (for example Sectigo ACME, or RapidSSL / GeoTrust
Plan & Automate switched to ACME), your websites can get their certificates from it:

1. On your certificate seller's page for the subscription, copy the **ACME server address**, the **EAB key ID**
   and the **EAB HMAC key**.
2. Open *Certificates → ACME subscription*, paste the three values and choose *Save and connect*.
3. The certificate authority may ask you to accept its terms (DigiCert: Master Services Agreement; Sectigo:
   Certificate Subscriber Agreement). Tick the box, enter the HMAC key again and save.

Within a few minutes each website gets a certificate for its domain and `www`, proven with a file on the
website; it is renewed 30 days before it ends. The page shows per website what was issued and which names were
left out:

- **not on the subscription**: add the name to the subscription with your seller; it is included within the hour.
- **proof failed**: the certificate authority could not read the proof file (does the name point to this
  server?); tried again the next day.

*Leave out* keeps a website out of the subscription. A website with a certificate order of its own (added with a
token) is left to that order. *Remove the subscription* stops new certificates; the installed ones stay until
they end. The HMAC key is kept in your account's private plugin folder and never shown again.

## Good to know

- The pages and alert e-mails are in the language you chose in cPanel (*Preferences → Change Language*), when
  the plugin has it: English and French for now. Other languages show in English.
- The certificate is replaced by itself before it ends, as long as the order behind it runs.
- If you install another certificate on the website yourself, it is left alone.
- AutoSSL, cPanel's free certificates, leaves the certificate alone while it is valid.
