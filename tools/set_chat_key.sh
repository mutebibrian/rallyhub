#!/usr/bin/env bash
# Saves the Claude API key for the website chat (site_chat.php) in config/secrets.php.
# The key is typed at a hidden prompt: it never appears on screen, in the shell history or in chat.
#   bash tools/set_chat_key.sh                 # set or replace the key
#   bash tools/set_chat_key.sh --limit=500     # also change the replies-per-day cap (default 1000)
#   bash tools/set_chat_key.sh --remove        # take the key out (the website then shows WhatsApp only)
set -euo pipefail
cd "$(dirname "$0")/.."
F=config/secrets.php
LIMIT=""; REMOVE=0
for a in "$@"; do case "$a" in --limit=*) LIMIT="${a#--limit=}";; --remove) REMOVE=1;; esac; done
[ -n "$LIMIT" ] && ! [[ "$LIMIT" =~ ^[0-9]+$ ]] && { echo "--limit must be a number"; exit 1; }

KEY=""
if [ $REMOVE -eq 0 ]; then
  read -rsp "Paste the Claude API key (from platform.claude.com > API keys), then Enter: " KEY; echo
  KEY="$(printf '%s' "$KEY" | tr -d '[:space:]')"
  case "$KEY" in sk-ant-*) ;; *) echo "That does not look like a Claude API key (it should start with sk-ant-). Nothing changed."; exit 1;; esac
fi

[ -e "$F" ] && cp -p "$F" "$F.bak-$(date +%Y%m%d_%H%M%S)"
RH_KEY="$KEY" RH_LIMIT="$LIMIT" RH_REMOVE="$REMOVE" php -r '
  $f = "config/secrets.php";
  $s = is_file($f) ? (require $f) : [];
  if (!is_array($s)) { fwrite(STDERR, "$f does not return an array, nothing changed\n"); exit(1); }
  if (getenv("RH_REMOVE") === "1") unset($s["anthropic_api_key"]); else $s["anthropic_api_key"] = getenv("RH_KEY");
  if (getenv("RH_LIMIT") !== "") $s["chat_daily_limit"] = (int)getenv("RH_LIMIT");
  $out = "<?php\n// Rally Hub secrets - keep private, never commit. Updated " . gmdate("Y-m-d H:i") . " UTC by tools/set_chat_key.sh\nreturn " . var_export($s, true) . ";\n";
  $tmp = "$f.tmp"; umask(027); file_put_contents($tmp, $out);
  exec("php -l " . escapeshellarg($tmp) . " 2>&1", $o, $rc);
  if ($rc !== 0) { unlink($tmp); fwrite(STDERR, "check failed, nothing changed\n"); exit(1); }
  rename($tmp, $f);
'
chown root:www-data "$F" 2>/dev/null || true
chmod 640 "$F"
if [ $REMOVE -eq 1 ]; then echo "Key removed. The website chat now offers WhatsApp only."; exit 0; fi
echo "Key saved in $F (the old file is kept as $F.bak-...)."

# Check the key with one short request through the same code the website uses
sleep 2
R=$(curl -s -m 60 -X POST -H "Content-Type: application/json" -H "Origin: https://rally-hub.app" \
     -d '{"messages":[{"role":"user","content":"In one sentence, what does Rally Hub do?"}]}' \
     https://tracking.rally-hub.app/site_chat.php || true)
case "$R" in
  *'"reply"'*'"handoff":false'*) echo "Test OK. The assistant answered:"; echo "  $R" | sed 's/\\n/ /g' | cut -c1-400;;
  *not_configured*) echo "!! The website does not see the key yet. Is this the folder tracking.rally-hub.app runs from?";;
  *) echo "!! The test did not get a normal answer:"; echo "  $R" | cut -c1-300; echo "   Check: tail -n 20 /var/log/apache2/error.log | grep site_chat";;
esac
