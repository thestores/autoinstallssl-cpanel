<p align="center">
  <img src="assets/autoinstall-ssl-cpanel.png" alt="AutoInstall SSL for cPanel" width="460">
</p>

<p align="center"><b>Paid SSL certificates in cPanel, set up by pasting one token.</b></p>

<p align="center">Works with certificates from</p>
<p align="center">
  <a href="https://www.thesslstore.com/"><img src="assets/thesslstore.png" alt="The SSL Store" height="52"></a>
  &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
  <a href="https://www.gogetssl.com/"><img src="assets/gogetssl.png" alt="GoGetSSL" height="52"></a>
</p>

AutoInstall SSL is a cPanel & WHM plugin for hosting providers who sell SSL certificates through a **TheSSLStore** or
**GoGetSSL** partner account (or both). The customer pastes a certificate token in cPanel and picks the website; the
plugin creates the key, places the order, proves the domain, installs the certificate and replaces it before it ends.

- **Sell SSL without support work:** no CSR, key or certificate is copied by hand.
- **Your brand:** your name or logo, colour, support and renewal links; customers never see a provider's name.
- **Safe:** keys never leave the customer's account, your prices stay private, updates are signed.
- **AutoSSL with paid certificates** through an ACME subscription.

**Latest release:** [download](https://github.com/thestores/autoinstallssl-cpanel/releases/latest) ·
**Requires:** cPanel & WHM 134 LTS or newer · **Continues:** AutoInstall SSL 3.x (installs over it and moves its orders)

## Documentation

- [Wiki](https://github.com/thestores/autoinstallssl-cpanel/wiki): quick start, settings, customer guide, troubleshooting.
- [Supported providers](https://github.com/thestores/autoinstallssl-cpanel/wiki/Supported-Providers): what differs between TheSSLStore and GoGetSSL tokens.
- [Administrator guide](docs/admin-guide.md), [User guide](docs/user-guide.md), [Compatibility](docs/compatibility.md), [Changelog](CHANGELOG.md).

## Install

As root, from an unpacked release: `bash packaging/install.sh`. Details: [Installation](https://github.com/thestores/autoinstallssl-cpanel/wiki/Installation).

## Support

apisupport@thesslstore.com, for TheSSLStore and GoGetSSL partners alike. Attach the file from **WHM > Plugins >
AutoInstall SSL > Download diagnostics** (it holds no tokens, keys or credentials).
