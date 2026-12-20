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

STATE=/var/cpanel/$ID
LEGACY=$STATE/legacy-3x

# The earlier version, AutoInstall SSL 3.x, has the same ID and the same places. It is replaced in place: what
# the move of its orders needs (its settings with the API credentials, its notes) is set aside in $LEGACY, its
# program, pages, icon, WHM page, tasks and relay go. The accounts' own lists (~/.autoinstallssl) and the key
# of its saved credentials (/root/.autoinstallssl.key) stay where they are: WHM > AutoInstall SSL > Move from
# 3.x reads them, and the daily move deletes them with legacy-3x once it is over (src/Migration/Cleanup.php).
# Its databases of versions up to 3.6.6 are left alone.
# 3.x's relay folder carries its seller's name (kept out of this file in one piece: the pages stay white-label)
ADMIN3X="/usr/local/cpanel/bin/admin/The""SSL""Store"
is_3x() { [ -f "$1/plugin_version.php" ] || [ -f "$1/validatetoken.live.php" ]; }
FOUND3X=0
for T in "$FRONTEND"/*/; do is_3x "${T}$ID" && FOUND3X=1; done
[ -f /usr/local/cpanel/Cpanel/API/AutoInstallSSL.pm ] && FOUND3X=1
[ -f "$STATE/settings.json" ] && [ ! -e "$LEGACY" ] && FOUND3X=1
if [ "$FOUND3X" = 1 ]; then
    echo "Replacing the earlier version, AutoInstall SSL 3.x"
    if [ -d "$STATE" ] && [ ! -L "$STATE" ]; then
        mkdir -p "$LEGACY"
        for F in "$STATE"/* "$STATE"/.[!.]*; do
            [ -e "$F" ] || continue
            case "$(basename "$F")" in
                legacy-3x|config.json|credentials.json|index.json|logs|relay|update.json|migration.json|migrate.lock|scheduler.lock|acme*.json) ;;
                *) mv -f "$F" "$LEGACY/" ;;
            esac
        done
    fi
    for T in "$FRONTEND"/*/; do
        THEME="$(basename "$T")"
        is_3x "${T}$ID" || continue
        V="$(sed -n "s/.*['\"]\([0-9][0-9]*\.[0-9][0-9.]*\)['\"].*/\1/p" "${T}$ID/plugin_version.php" 2>/dev/null | head -n 1)"
        [ -n "$V" ] && mkdir -p "$LEGACY" && echo "$V" > "$LEGACY/VERSION"
        /usr/local/cpanel/scripts/uninstall_plugin "${T}$ID" --theme="$THEME" >/dev/null 2>&1 || true
        rm -rf "${T:?}$ID"
        rm -f "${T}dynamicui/dynamicui_$ID.conf"
    done
    if [ -x /usr/local/cpanel/bin/unregister_cpanelplugin ]; then
        /usr/local/cpanel/bin/unregister_cpanelplugin "$ID" >/dev/null 2>&1 || true
    fi
    rm -f /var/cpanel/registered_cpanelplugins/*autoinstallssl* /var/cpanel/registered_cpanelplugins/*AutoInstallSSL* 2>/dev/null || true
    [ -f "/var/cpanel/apps/$ID.conf" ] && /usr/local/cpanel/bin/unregister_appconfig "$ID" >/dev/null 2>&1
    rm -rf "$WHMDIR"
    rm -f "/etc/cron.d/$ID" /usr/local/cpanel/whostmgr/docroot/addon_plugins/$ID.png \
        /usr/local/cpanel/Cpanel/API/AutoInstallSSL.pm \
        "$ADMIN3X/AutoInstallSSL" "$ADMIN3X/AutoInstallSSL.conf" \
        /tmp/autoinstallssl_auto_reissue.lock /tmp/autoinstallssl_auto_install.lock \
        /var/run/autoinstallssl_auto_reissue.lock /var/run/autoinstallssl_auto_install.lock
    rmdir "$ADMIN3X" 2>/dev/null || true
    if [ -d "$LEGACY" ]; then
        chown -R root:root "$LEGACY" && chmod -R go-rwx "$LEGACY"
    fi
    echo "  Its settings are kept in $LEGACY. Its orders are moved automatically once the install is done."
fi

# Earlier IDs of this plugin itself: "sslplugin" until 0.39.0, "sslautomation" until 0.44.0. The server's settings,
# API credentials, logo, ACME subscription, history and move results come over; the old pages, icon, WHM page,
# cron, hooks, relay, AutoSSL provider and feature name go. The accounts' own lists (~/.sslplugin) keep their place.
OLDCORES=""
for OLD in sslplugin sslautomation; do
    [ -d "/usr/local/cpanel/3rdparty/$OLD" ] || [ -d "/var/cpanel/$OLD" ] || continue
    echo "Moving from the old ID $OLD"
    if [ "$OLD" = sslplugin ]; then OLDMOD=SslPlugin; else OLDMOD=SslAutomation; fi
    if [ -d "/var/cpanel/$OLD" ] && [ ! -L "/var/cpanel/$OLD" ]; then
        mkdir -p "$STATE"
        for F in "/var/cpanel/$OLD"/* "/var/cpanel/$OLD"/.[!.]*; do
            [ -e "$F" ] || continue
            [ -e "$STATE/$(basename "$F")" ] || mv "$F" "$STATE/"
        done
        rm -rf "/var/cpanel/$OLD"
    fi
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
    rm -f "/etc/cron.d/$OLD" "/usr/local/cpanel/Cpanel/API/$OLDMOD.pm" "/usr/local/cpanel/whostmgr/addonfeatures/$OLD" \
        "/usr/local/cpanel/whostmgr/docroot/addon_plugins/$OLD.png" "/var/cpanel/perl/Cpanel/SSL/Auto/Provider/$OLDMOD.pm"
    rm -rf "/usr/local/cpanel/bin/admin/$OLDMOD" "/usr/local/cpanel/whostmgr/docroot/cgi/$OLD"
    # AutoSSL keeps working with the same ACME subscription under the provider's new name
    if grep -q "\"$OLDMOD\"" /var/cpanel/autossl.json 2>/dev/null; then
        sed -i "s/\"$OLDMOD\"/\"AutoInstallSsl\"/g" /var/cpanel/autossl.json
    fi
    # packages that had the old feature switched on or off keep that choice under the new name
    for F in /var/cpanel/features/*; do
        [ -f "$F" ] || continue
        grep -q "^$OLD=" "$F" || continue
        sed -i "/^$ID=/d; s/^$OLD=/$ID=/" "$F"
    done
    # the old program folders go once the new core is in place (this installer may be running from one of them)
    OLDCORES="$OLDCORES /usr/local/cpanel/3rdparty/$OLD /usr/local/cpanel/3rdparty/$OLD-update"
done

echo "Core -> $CORE"
rm -rf "$CORE.new" && mkdir -p "$CORE.new"
# the core keeps a complete copy of what it was installed from (pages and installer too): the self-update keeps
# it as the version to go back to, and installs it again with its own installer
cp -r "$SRC/src" "$SRC/bin" "$SRC/templates" "$SRC/locales" "$SRC/pages" "$SRC/packaging" "$SRC/VERSION" "$CORE.new/"
# the one stylesheet, also used by the WHM page (which cannot link to a theme folder)
mkdir "$CORE.new/assets" && cp "$SRC/pages/cpanel/assets/sslplugin.css" "$CORE.new/assets/" && cp -r "$SRC/pages/cpanel/assets/brand" "$CORE.new/assets/"
chown -R root:root "$CORE.new" && chmod -R u=rwX,go=rX "$CORE.new"
rm -rf "$CORE.old"; [ -d "$CORE" ] && mv "$CORE" "$CORE.old"
mv "$CORE.new" "$CORE" && rm -rf "$CORE.old"
# from here on everything comes from the installed core: the folder this ran from may have been the old core
SRC="$CORE"
for D in $OLDCORES; do rm -rf "$D"; done

# the feature a host switches on or off per package (WHM > Feature Manager)
echo "$ID:AutoInstall SSL" > /usr/local/cpanel/whostmgr/addonfeatures/$ID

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
mkdir -p "$STATE" && chown root:root "$STATE" && chmod 755 "$STATE"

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
    # once a day: orders of the earlier version 3.x that are not moved yet (does nothing on a server that never had 3.x)
    echo "$((RANDOM % 60)) $((RANDOM % 4 + 2)) * * * root /usr/local/cpanel/3rdparty/bin/php $CORE/bin/migrate.php auto >/dev/null 2>&1"
} > /etc/cron.d/$ID
chmod 644 /etc/cron.d/$ID

# cPanel tells the plugin when an account or a domain goes away (Standardized Hooks)
echo "Hooks -> $CORE/bin/hook.php"
chmod 755 "$CORE/bin/hook.php"
/usr/local/cpanel/bin/manage_hooks delete script "$CORE/bin/hook.php" >/dev/null 2>&1 || true
/usr/local/cpanel/bin/manage_hooks add script "$CORE/bin/hook.php" >/dev/null 2>&1 \
    && echo "  registered" || echo "  WARNING: hooks not registered (the scheduler still notices every change, only later)"

echo "WHM pages -> $WHMDIR"
rm -rf "$WHMDIR" && mkdir -p "$WHMDIR" && cp "$SRC"/pages/whm/* "$WHMDIR/"
chown -R root:root "$WHMDIR" && chmod -R u=rwX,go=rX "$WHMDIR"
if [ -d /usr/local/cpanel/whostmgr/docroot/addon_plugins ]; then
    install -o root -g root -m 0644 "$SRC/packaging/whm/$ID.png" /usr/local/cpanel/whostmgr/docroot/addon_plugins/$ID.png
fi
/usr/local/cpanel/bin/register_appconfig "$SRC/packaging/whm/$ID.conf" >/dev/null

echo "Installed version $(cat "$CORE/VERSION")."
if [ -d "$LEGACY" ] && [ ! -L "$LEGACY" ]; then
    # 3.x no longer runs: its orders are moved now, in the background, and again every day for those that could not move
    setsid /usr/local/cpanel/3rdparty/bin/php "$CORE/bin/migrate.php" auto </dev/null >/dev/null 2>&1 &
    echo "The orders of AutoInstall SSL 3.x are being moved in the background. See WHM > AutoInstall SSL > Move from 3.x."
fi
