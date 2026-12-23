#!/bin/bash
# Installs / updates the Apache sites for results.rally-hub.app from this folder.
# Keeps a copy of the current files, checks the configuration, and puts the old
# files back if the check fails. Run as root: bash /var/www/html/deploy/install_results_site.sh
set -e
D=/var/www/html/deploy
A=/etc/apache2/sites-available
B=/root/apache_results_backup_$(date +%Y%m%d_%H%M%S)
mkdir -p "$B"
cp -a "$A"/results.rally-hub.app*.conf "$B"/ 2>/dev/null || true
cp "$D/results.rally-hub.app.conf" "$A/"
if [ -f /etc/letsencrypt/live/results.rally-hub.app/fullchain.pem ]; then
  cp "$D/results.rally-hub.app-le-ssl.conf" "$A/"
  a2enmod ssl >/dev/null
  a2ensite results.rally-hub.app-le-ssl >/dev/null
fi
a2enmod rewrite >/dev/null
a2ensite results.rally-hub.app >/dev/null
if apache2ctl configtest; then
  systemctl reload apache2
  echo "OK: results.rally-hub.app updated (old files kept in $B)"
else
  echo "Configuration check FAILED: putting the old files back"
  cp -a "$B"/*.conf "$A"/ 2>/dev/null || true
  apache2ctl configtest && systemctl reload apache2
  exit 1
fi
