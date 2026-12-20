#!/bin/bash
# Removes the plugin's program files. Run as root:  bash packaging/uninstall.sh
# Certificates stay installed and the accounts' own data (their home folders) is left alone.
set -uo pipefail
[ "$(id -u)" = 0 ] || { echo "Run as root."; exit 1; }

SRC="$(cd "$(dirname "$0")/.." && pwd)"
ID=autoinstallssl
FRONTEND=/usr/local/cpanel/base/frontend

PKG="$(mktemp -d)"
trap 'rm -rf "$PKG"' EXIT
mkdir "$PKG/$ID" && cp "$SRC/packaging/cpanel/install.json" "$SRC/packaging/cpanel/$ID.svg" "$PKG/$ID/"
tar -czf "$PKG/$ID.tar.gz" -C "$PKG" "$ID"

for THEME in jupiter meridian; do
    [ -d "$FRONTEND/$THEME" ] || continue
    /usr/local/cpanel/scripts/uninstall_plugin "$PKG/$ID.tar.gz" --theme "$THEME" >/dev/null 2>&1
    rm -rf "$FRONTEND/$THEME/$ID"
done

[ -f "/var/cpanel/apps/$ID.conf" ] && /usr/local/cpanel/bin/unregister_appconfig "$ID" >/dev/null 2>&1
[ -f "/usr/local/cpanel/3rdparty/$ID/bin/hook.php" ] && /usr/local/cpanel/bin/manage_hooks delete script "/usr/local/cpanel/3rdparty/$ID/bin/hook.php" >/dev/null 2>&1
rm -f "/etc/cron.d/$ID"
# the AutoSSL provider: if it is the active one, AutoSSL goes back to Let's Encrypt first
if grep -q '"provider" *: *"AutoInstallSsl"' /var/cpanel/autossl.json 2>/dev/null; then
    /usr/local/cpanel/bin/whmapi1 set_autossl_provider provider=LetsEncrypt x_terms_of_service_accepted=1 >/dev/null 2>&1 \
        || /usr/local/cpanel/bin/whmapi1 disable_autossl >/dev/null 2>&1 || true
fi
rm -f /var/cpanel/perl/Cpanel/SSL/Auto/Provider/AutoInstallSsl.pm
rm -rf /usr/local/cpanel/bin/admin/AutoInstallSsl /usr/local/cpanel/Cpanel/API/AutoInstallSsl.pm
rm -f "/usr/local/cpanel/whostmgr/docroot/addon_plugins/$ID.png"
rm -rf "/usr/local/cpanel/whostmgr/docroot/cgi/$ID" "/usr/local/cpanel/3rdparty/$ID" "/usr/local/cpanel/3rdparty/$ID-update" "/usr/local/cpanel/whostmgr/addonfeatures/$ID" "/var/cpanel/$ID"
echo "Removed."
