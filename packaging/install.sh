#!/bin/bash
# Installs or upgrades the plugin from this folder. Run as root on the cPanel server:  bash packaging/install.sh
# One copy of the core for the whole server; each cPanel theme only gets the thin pages that load it.
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "Run as root."; exit 1; }
[ -d /usr/local/cpanel ] || { echo "cPanel is not installed on this server."; exit 1; }

SRC="$(cd "$(dirname "$0")/.." && pwd)"
ID=autoinstallssl
CORE=/usr/local/cpanel/3rdparty/$ID
FRONTEND=/usr/local/cpanel/base/frontend
WHMDIR=/usr/local/cpanel/whostmgr/docroot/cgi/$ID

# Until 0.39.0 the plugin's ID was "sslplugin" (Q-03): move the server's settings over and take the old
# program, pages, icon, WHM page, cron, hooks, relay and feature name away. The accounts' own lists
# (~/.sslplugin) keep their place.
OLD=sslplugin
if [ -d "/usr/local/cpanel/3rdparty/$OLD" ] || [ -d "/var/cpanel/$OLD" ]; then
    echo "Moving from the old ID $OLD"
    [ -d "/var/cpanel/$OLD" ] && [ ! -d "/var/cpanel/$ID" ] && mv "/var/cpanel/$OLD" "/var/cpanel/$ID"
    OLDPKG="$(mktemp -d)"
    mkdir "$OLDPKG/$OLD"
    printf '[{"type":"link","id":"%s","name":"SSL Certificates","group_id":"security","order":1,"uri":"%s/index.live.php","feature":"%s","icon":"%s.svg","target":"_self"}]\n' "$OLD" "$OLD" "$OLD" "$OLD" > "$OLDPKG/$OLD/install.json"
    cp "$SRC/packaging/cpanel/$ID.svg" "$OLDPKG/$OLD/$OLD.svg"
    tar -czf "$OLDPKG/$OLD.tar.gz" -C "$OLDPKG" "$OLD"
    for THEME in jupiter meridian; do
        [ -d "$FRONTEND/$THEME" ] || continue
        /usr/local/cpanel/scripts/uninstall_plugin "$OLDPKG/$OLD.tar.gz" --theme "$THEME" >/dev/null 2>&1 || true
        rm -rf "${FRONTEND:?}/$THEME/$OLD"
    done
    rm -rf "$OLDPKG"
    [ -f "/var/cpanel/apps/$OLD.conf" ] && /usr/local/cpanel/bin/unregister_appconfig "$OLD" >/dev/null 2>&1
    /usr/local/cpanel/bin/manage_hooks delete script "/usr/local/cpanel/3rdparty/$OLD/bin/hook.php" >/dev/null 2>&1 || true
    rm -f "/etc/cron.d/$OLD" /usr/local/cpanel/Cpanel/API/SslPlugin.pm "/usr/local/cpanel/whostmgr/addonfeatures/$OLD"
    rm -rf /usr/local/cpanel/bin/admin/SslPlugin "/usr/local/cpanel/whostmgr/docroot/cgi/$OLD" "/usr/local/cpanel/3rdparty/$OLD" "/usr/local/cpanel/3rdparty/$OLD-update"
    # packages that had the old feature switched on or off keep that choice under the new name
    for F in /var/cpanel/features/*; do
        [ -f "$F" ] && sed -i "s/^$OLD=/$ID=/" "$F"
    done
fi

echo "Core -> $CORE"
rm -rf "$CORE.new" && mkdir -p "$CORE.new"
# the core keeps a complete copy of what it was installed from (pages and installer too): the self-update keeps
# it as the version to go back to, and installs it again with its own installer
cp -r "$SRC/src" "$SRC/bin" "$SRC/templates" "$SRC/locales" "$SRC/pages" "$SRC/packaging" "$SRC/VERSION" "$CORE.new/"
# the one stylesheet, also used by the WHM page (which cannot link to a theme folder)
mkdir "$CORE.new/assets" && cp "$SRC/pages/cpanel/assets/sslplugin.css" "$CORE.new/assets/"
chown -R root:root "$CORE.new" && chmod -R u=rwX,go=rX "$CORE.new"
rm -rf "$CORE.old"; [ -d "$CORE" ] && mv "$CORE" "$CORE.old"
mv "$CORE.new" "$CORE" && rm -rf "$CORE.old"
# from here on everything comes from the installed core: the folder this ran from may have been the old core
SRC="$CORE"

# the feature a host switches on or off per package (WHM > Feature Manager)
echo "$ID:SSL Certificates" > /usr/local/cpanel/whostmgr/addonfeatures/$ID

PKG="$(mktemp -d)"
trap 'rm -rf "$PKG"' EXIT
mkdir "$PKG/$ID" && cp "$SRC/packaging/cpanel/install.json" "$SRC/packaging/cpanel/$ID.svg" "$PKG/$ID/"
tar -czf "$PKG/$ID.tar.gz" -C "$PKG" "$ID"

for THEME in jupiter meridian; do
    [ -d "$FRONTEND/$THEME" ] || continue
    echo "cPanel pages -> $FRONTEND/$THEME/$ID"
    rm -rf "$FRONTEND/$THEME/$ID" && mkdir -p "$FRONTEND/$THEME/$ID"
    cp -r "$SRC"/pages/cpanel/. "$FRONTEND/$THEME/$ID/"
    chown -R root:root "$FRONTEND/$THEME/$ID" && chmod -R u=rwX,go=rX "$FRONTEND/$THEME/$ID"
    /usr/local/cpanel/scripts/install_plugin "$PKG/$ID.tar.gz" --theme "$THEME" >/dev/null \
        && echo "  icon registered in $THEME" || echo "  WARNING: icon not registered in $THEME"
done

# server-wide settings written by the WHM pages; readable by every account, never holds secrets
mkdir -p /var/cpanel/$ID && chmod 755 /var/cpanel/$ID

# TSS calls (CP-40): the accounts reach the root relay only through this UAPI module and admin binary;
# the API credentials (credentials.json, 0600) and the relay's own files stay root-only
echo "Relay -> /usr/local/cpanel/bin/admin/AutoInstallSsl"
install -o root -g root -m 0644 "$SRC/packaging/cpanel/AutoInstallSsl.pm" /usr/local/cpanel/Cpanel/API/AutoInstallSsl.pm
mkdir -p /usr/local/cpanel/bin/admin/AutoInstallSsl && chmod 0755 /usr/local/cpanel/bin/admin/AutoInstallSsl
install -o root -g root -m 0700 "$SRC/packaging/adminbin/Gateway" /usr/local/cpanel/bin/admin/AutoInstallSsl/Gateway
install -o root -g root -m 0644 "$SRC/packaging/adminbin/Gateway.conf" /usr/local/cpanel/bin/admin/AutoInstallSsl/Gateway.conf
mkdir -p /var/cpanel/$ID/relay && chmod 0700 /var/cpanel/$ID/relay
[ -f /var/cpanel/$ID/credentials.json ] && chown root:root /var/cpanel/$ID/credentials.json && chmod 0600 /var/cpanel/$ID/credentials.json

# AutoSSL provider (CP-41): the host's ACME subscription in place of Let's Encrypt, built on cPanel's own
# Let's Encrypt provider, so it is only offered where that provider is installed. Its files stay root-only.
LEP=/var/cpanel/perl/Cpanel/SSL/Auto/Provider
if [ -f "$LEP/LetsEncrypt.pm" ]; then
    echo "AutoSSL provider -> $LEP/AutoInstallSsl.pm"
    install -o root -g root -m 0644 "$SRC/packaging/autossl/AutoInstallSsl.pm" "$LEP/AutoInstallSsl.pm"
    for f in acme.json acme-account.json acme-issued.json acme-refused.json; do
        [ -f "/var/cpanel/$ID/$f" ] && chown root:root "/var/cpanel/$ID/$f" && chmod 0600 "/var/cpanel/$ID/$f"
    done
else
    echo "AutoSSL provider: skipped (cPanel's Let's Encrypt provider is not installed)"
fi

# the scheduler: runs each account's job with that account's rights and keeps the server-wide overview
echo "Scheduler -> /etc/cron.d/$ID"
{
    echo "# $ID: certificate jobs of the cPanel accounts"
    echo "*/10 * * * * root /usr/local/cpanel/3rdparty/bin/php $CORE/bin/scheduler.php >/dev/null 2>&1"
    # once a day: is there a newer signed release (installed only if WHM > Settings says so); a random wait inside
    echo "$((RANDOM % 60)) $((RANDOM % 6 + 1)) * * * root /usr/local/cpanel/3rdparty/bin/php $CORE/bin/update.php check --auto >/dev/null 2>&1"
} > /etc/cron.d/$ID
chmod 644 /etc/cron.d/$ID

# cPanel tells the plugin when an account or a domain goes away (Standardized Hooks)
echo "Hooks -> $CORE/bin/hook.php"
chmod 755 "$CORE/bin/hook.php"
/usr/local/cpanel/bin/manage_hooks delete script "$CORE/bin/hook.php" >/dev/null 2>&1 || true
/usr/local/cpanel/bin/manage_hooks add script "$CORE/bin/hook.php" >/dev/null 2>&1 \
    && echo "  registered" || echo "  WARNING: hooks not registered (the scheduler still notices every change, only later)"

echo "WHM pages -> $WHMDIR"
mkdir -p "$WHMDIR" && cp "$SRC"/pages/whm/* "$WHMDIR/"
chown -R root:root "$WHMDIR" && chmod -R u=rwX,go=rX "$WHMDIR"
/usr/local/cpanel/bin/register_appconfig "$SRC/packaging/whm/$ID.conf" >/dev/null

echo "Installed version $(cat "$CORE/VERSION")."
