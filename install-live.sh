#!/bin/sh
# Install from a trusted checkout on the game server, separate from the served copy.
set -eu
cd "$(dirname "$0")"
if [ "$(id -u)" != 0 ]; then
    echo "Run with sudo from the repository copy." >&2
    exit 1
fi
if [ "$(pwd -P)" = /var/www/webui ]; then
    echo "Run from a trusted checkout outside /var/www." >&2
    exit 1
fi
/usr/bin/php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);'
install -d -o root -g root -m 0755 /usr/local/lib/daoc-webui /var/www/webui /var/www/webui/public
install -m 0644 collector/export.php /usr/local/lib/daoc-webui/
install -m 0644 collector/daoc-webui.service collector/daoc-webui.timer /etc/systemd/system/
install -m 0644 game.php live.php diagnostics.php /var/www/webui/
install -m 0644 public/index.php public/style.css public/table.js /var/www/webui/public/
systemctl daemon-reload
systemctl enable --now daoc-webui.timer
systemctl start daoc-webui.service
