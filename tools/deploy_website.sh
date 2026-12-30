#!/bin/bash
# Copies the Rally Hub website (website/ in this repo) to the folder Apache serves rally-hub.app from,
# and sends www.rally-hub.app to rally-hub.app (one address for Google).
#
#   bash tools/deploy_website.sh                 # shows what it would do
#   bash tools/deploy_website.sh --apply
#   bash tools/deploy_website.sh --apply --root=/var/www/rally-hub.app   if the folder is not found by itself
#
# Files are added or replaced, never deleted. The old site is backed up to /root first.
set -u
SRC="$(cd "$(dirname "$0")/.." && pwd)/website"
APPLY=0; ROOT=""
for a in "$@"; do case "$a" in --apply) APPLY=1;; --root=*) ROOT="${a#--root=}";; esac; done

if [ -z "$ROOT" ]; then
  # the DocumentRoot of the Apache site whose ServerName (or alias) is rally-hub.app
  for f in $(grep -l -i -E "^[[:space:]]*Server(Name|Alias)[[:space:]](.*[[:space:]])?(www\.)?rally-hub\.app([[:space:]]|$)" /etc/apache2/sites-enabled/*.conf 2>/dev/null); do
    r=$(grep -i -m1 -E "^\s*DocumentRoot" "$f" | awk '{print $2}' | tr -d '"')
    [ -n "$r" ] && { ROOT="$r"; CONF="$f"; break; }
  done
fi
if [ -z "$ROOT" ] || [ ! -d "$ROOT" ]; then
  echo "!! Could not find the folder of rally-hub.app. Run: apache2ctl -S | grep rally-hub.app"
  echo "   then: bash tools/deploy_website.sh --apply --root=<its DocumentRoot>"; exit 1
fi
case "$ROOT" in /var/www/html|/var/www/html/) echo "!! $ROOT is the tracking system, not the website. Use --root=<website folder>"; exit 1;; esac
echo "Website folder: $ROOT ${CONF:+(from $CONF)}"

# what changes
NEW=0; CHG=0
while IFS= read -r -d '' f; do
  rel="${f#$SRC/}"
  if [ ! -e "$ROOT/$rel" ]; then echo "  + $rel"; NEW=$((NEW+1))
  elif ! cmp -s "$f" "$ROOT/$rel"; then echo "  ~ $rel"; CHG=$((CHG+1)); fi
done < <(find "$SRC" -type f -print0 | sort -z)

HT="$ROOT/.htaccess"
read -r -d '' RULE <<'EOF'
# BEGIN Rally Hub: one address (www.rally-hub.app -> rally-hub.app)
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteCond %{HTTP_HOST} ^www\.rally-hub\.app$ [NC]
RewriteRule ^(.*)$ https://rally-hub.app/$1 [R=301,L]
</IfModule>
# END Rally Hub
EOF
if grep -q "BEGIN Rally Hub: one address" "$HT" 2>/dev/null; then echo "  = .htaccess www redirect already there"; HTN=0
else echo "  + .htaccess: send www.rally-hub.app to rally-hub.app"; HTN=1; fi
echo "$NEW new, $CHG changed."

if [ $APPLY -eq 0 ]; then echo "Nothing changed. Run again with --apply."; exit 0; fi

STAMP=$(date +%Y%m%d_%H%M%S); BK="/root/rallyhub_website_backup_$STAMP.tar.gz"
tar -czf "$BK" -C "$ROOT" . && echo "Backup: $BK" || { echo "!! backup failed, nothing changed"; exit 1; }
cp -a "$SRC"/. "$ROOT"/ || { echo "!! copy failed. Put the old site back with: tar -xzf $BK -C $ROOT"; exit 1; }
# Files taken off the website on purpose (screenshots with real rally data)
for f in results-on-phone live-rally-results coverage-report driver-tracking-report provisional-classification rally-control-centre rally-control-dashboard-dark rally-control-dashboard; do
  [ -f "$ROOT/assets/img/$f.webp" ] && rm -f "$ROOT/assets/img/$f.webp" && echo "Removed assets/img/$f.webp"
done
if [ $HTN -eq 1 ]; then printf '%s\n\n' "$RULE" | cat - "$HT" 2>/dev/null > "$HT.new" && mv "$HT.new" "$HT"; fi
chmod -R a+rX "$ROOT"
a2query -m rewrite >/dev/null 2>&1 || echo "!! mod_rewrite is off, so www is not redirected yet. Turn it on: a2enmod rewrite && systemctl reload apache2"

if [ $HTN -eq 1 ] && [ "$(curl -s -o /dev/null -m 15 -w '%{http_code}' https://rally-hub.app/)" = "500" ]; then
  # this server does not allow these rules in .htaccess: take them out again
  sed -i '/# BEGIN Rally Hub: one address/,/# END Rally Hub/d' "$HT"
  echo "!! .htaccess rules are not allowed on this site, so they were taken out again (www is not redirected)."
fi
echo "Checking:"
for u in https://rally-hub.app/ https://rally-hub.app/events/ https://rally-hub.app/contact/ https://rally-hub.app/rally-timing/ https://rally-hub.app/sitemap.xml; do
  echo "  $(curl -s -o /dev/null -m 15 -w '%{http_code}' "$u") $u"
done
if [ "$(curl -s -o /dev/null -m 15 -w '%{http_code}' https://rally-hub.app/events/)" = "307" ]; then
  echo "!! The new pages are forwarded to tracking.rally-hub.app by a rule in the Apache site of rally-hub.app."
  echo "   Rules found there:"; grep -n -i -E "Rewrite|Redirect|Fallback" ${CONF:-/etc/apache2/sites-enabled/*rally-hub.app*.conf} 2>/dev/null | grep -v -i "results\\.\|tracking\\.rally" | sed 's/^/     /' | head -12
  echo "   The forwarding should skip folders too: next to 'RewriteCond %{REQUEST_FILENAME} !-f' add 'RewriteCond %{REQUEST_FILENAME} !-d'."
fi
echo "  www: $(curl -s -o /dev/null -m 15 -w '%{http_code} -> %{redirect_url}' https://www.rally-hub.app/events/)"
echo "Done. If anything looks wrong, put the old site back with: tar -xzf $BK -C $ROOT"
