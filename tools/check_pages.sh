#!/usr/bin/env bash
# Rally Hub page checker: signs in as a user and opens every page.
# Usage (on the server):  bash tools/check_pages.sh [base_url]
#   base_url defaults to http://localhost
# It asks for a username and password (an admin or COC account).
BASE="${1:-http://localhost}"
PAGES="index.php control_centre.php red_flag.php blocked_stage.php compensation.php driver_panel.php map.php
events.php add_event.php sections.php add_section.php cars.php add_car.php devices.php logo_upload.php kml_upload.php
results_entry.php results.php admin_results.php log_export.php coverage_report.php time_controls.php tc_setup.php timing_board.php
start_marshal.php marshal_finish.php tc_checkin.php tc_live.php marshal_manage.php
roadbook.php roadbook_builder.php roadbook_recorder.php
rally_hub_live.php results_public.php fan_results.php track.php driver.php results_widget.php"

LOGS=""; for log in /var/log/apache2/error.log /var/log/nginx/error.log; do [ -r "$log" ] && LOGS="$LOGS $log:$(wc -l < "$log")"; done
read -rp "Username: " U; read -rsp "Password: " P; echo
JAR=$(mktemp); trap 'rm -f "$JAR"' EXIT
code=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$JAR" -b "$JAR" \
       --data-urlencode "username=$U" --data-urlencode "password=$P" "$BASE/login.php")
case "$code" in *index.php*) echo "Login OK as $U";; *) echo "LOGIN FAILED ($code) - check username/password"; exit 1;; esac

ok=0; bad=0
for p in $PAGES; do
  out=$(curl -s -m 30 -b "$JAR" -c "$JAR" -w '\n%{http_code} %{redirect_url}' "$BASE/$p")
  meta=$(tail -n1 <<<"$out"); body=$(sed '$d' <<<"$out")
  status=${meta%% *}; redir=${meta#* }
  err=$(grep -oiE '(Fatal error|Parse error|Uncaught [A-Za-z]+|Warning</b>:|Warning: |Notice</b>:|SQLSTATE\[[^]]*\][^<]{0,120})' <<<"$body" | head -1)
  if [ "$status" = 200 ] && [ -z "$err" ]; then
    printf "  OK    %-24s\n" "$p"; ok=$((ok+1))
  elif [ "${status:0:1}" = 3 ]; then
    printf "  REDIR %-24s -> %s\n" "$p" "$redir"; bad=$((bad+1))
  else
    printf "  FAIL  %-24s HTTP %s %s\n" "$p" "$status" "$err"; bad=$((bad+1))
  fi
done
echo "----"; echo "$ok OK, $bad need attention"
for entry in $LOGS; do
  log=${entry%:*}; start=${entry##*:}
  new=$(tail -n +"$((start+1))" "$log" | grep -E "PHP (Fatal|Parse|Warning)")
  if [ -n "$new" ]; then echo "PHP errors during this check ($log):"; echo "$new" | tail -20
  else echo "No new PHP errors in $log during this check."; fi
done
