#!/usr/bin/env bash
# Create config/secrets.php with new random tokens (run once on the server, as root).
#   bash tools/make_secrets.sh
# Afterwards: give the printed app token to the mobile app (header X-App-Token)
# and the marshal token to the marshal app (header X-Marshal-Token).
set -euo pipefail
cd "$(dirname "$0")/.."
F=config/secrets.php
if [ -e "$F" ]; then echo "$F already exists - not overwriting. Edit it by hand or delete it first."; exit 1; fi
rnd() { openssl rand -hex "$1"; }
APP=$(rnd 24); MAR=$(rnd 24); ADM=$(rnd 9); REM=$(rnd 32)
umask 027
cat > "$F" <<PHP
<?php
// Generated $(date -u +%Y-%m-%dT%H:%MZ) by tools/make_secrets.sh - keep private, never commit.
return [
    'app_token'              => '$APP',
    'marshal_token'          => '$MAR',
    'admin_password'         => '$ADM',
    'remember_secret'        => '$REM',
    // Set to false once the mobile app sends X-App-Token (needed for FIA compliance).
    'allow_legacy_app_calls' => true,
];
PHP
chown root:www-data "$F" 2>/dev/null || true
chmod 640 "$F"
echo "Created $F"
echo
echo "  App token (mobile app, header X-App-Token):        $APP"
echo "  Marshal token (marshal app, header X-Marshal-Token): $MAR"
echo "  Results Admin / Marshal Management password:        $ADM"
echo
echo "Store these somewhere safe. Results Admin and Marshal Management now use the"
echo "new password above. The mobile app and the marshal app keep working with the"
echo "old shared token until you set allow_legacy_app_calls to false in $F."
