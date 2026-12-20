#!/bin/bash
# qa.sh [lint|test|all]  - copies the working tree to the cPanel test server and checks it with cPanel's own PHP,
# the interpreter the plugin really runs on (this Windows machine has no PHP).
#   The server and the SSH key come from QA_HOST / QA_KEY, set in the environment or in tools/qa.env (not in git).
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f tools/qa.env ] && . tools/qa.env
HOST="${QA_HOST:?set QA_HOST or create tools/qa.env}"
KEY="${QA_KEY:?set QA_KEY or create tools/qa.env}"
DIR="cpdev/sslplugin"
PHP=/usr/local/cpanel/3rdparty/bin/php
WHAT="${1:-all}"
S() { ssh -i "$KEY" -o BatchMode=yes -o LogLevel=ERROR "$HOST" "$@"; }

tar --exclude=.git --exclude=dist --exclude=qa.env -czf - . | S "rm -rf $DIR && mkdir -p $DIR && tar -xzf - -C $DIR"

if [ "$WHAT" = lint ] || [ "$WHAT" = all ]; then
  S "cd $DIR && fail=0; for f in \$(find . -name '*.php'); do $PHP -l \"\$f\" >/dev/null 2>/tmp/lint.err || { cat /tmp/lint.err; fail=1; }; done; [ \$fail = 0 ] && echo \"lint OK (\$(find . -name '*.php' | wc -l) files, PHP \$($PHP -r 'echo PHP_VERSION;'))\"; exit \$fail"
fi
if [ "$WHAT" = lint ] || [ "$WHAT" = all ]; then
  # the AutoSSL provider with cPanel's own Perl and libraries (its parent, the Let's Encrypt provider, lives in /var/cpanel/perl)
  S "cd $DIR && sudo /usr/local/cpanel/3rdparty/bin/perl -I/usr/local/cpanel -I/var/cpanel/perl -c packaging/autossl/AutoInstallSsl.pm 2>&1 | tail -3"
fi
if [ "$WHAT" = test ] || [ "$WHAT" = all ]; then
  # the tests leave their temporary folders behind; clear older ones first so /tmp never runs out of inodes again
  S "find /tmp -maxdepth 1 -user \$(id -un) \( -name 'sslplugin-*' -o -name 'acmeca*' -o -name 'spcsr*' \) -mmin +60 -exec rm -rf {} + 2>/dev/null; cd $DIR && $PHP tests/run.php"
fi
