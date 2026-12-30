#!/bin/bash
# Visitor statistics for rally-hub.app from the Apache logs on this server.
# No cookies, no tracking code, nothing sent anywhere. Read-only.
#
#   bash tools/site_stats.sh            last 30 days
#   bash tools/site_stats.sh 7          last 7 days
#   bash tools/site_stats.sh 30 www.rally-hub.app   another host name too
DAYS=${1:-30}; shift
HOSTS="rally-hub.app www.rally-hub.app $*"

# Which log files hold this site: its own CustomLog, or Apache's shared vhost log
LOGS=""
for f in /etc/apache2/sites-enabled/*.conf; do
  if grep -qiE "ServerName\s+(www\.)?rally-hub\.app\b" "$f"; then
    L=$(grep -iE '^\s*CustomLog' "$f" | head -1 | awk '{print $2}' | sed 's/${APACHE_LOG_DIR}/\/var\/log\/apache2/')
    [ -n "$L" ] && LOGS="$LOGS $L"
  fi
done
[ -z "$LOGS" ] && LOGS="/var/log/apache2/other_vhosts_access.log /var/log/apache2/access.log"
FILES=""; for L in $LOGS; do FILES="$FILES $(ls $L $L.[0-9]* 2>/dev/null)"; done
[ -z "${FILES// }" ] && { echo "No Apache logs found for rally-hub.app ($LOGS)"; exit 1; }
command -v gawk >/dev/null || { echo "Needs gawk: apt-get install -y gawk"; exit 1; }
echo "RALLY-HUB.APP VISITORS - last $DAYS days"
echo "Logs: $(echo $FILES | wc -w) file(s) from:$LOGS"
echo

for f in $FILES; do case "$f" in *.gz) zcat "$f";; *) cat "$f";; esac; done 2>/dev/null | \
gawk -v days="$DAYS" -v hosts="$HOSTS" -v now="$(date +%s)" '
BEGIN{ n=split(hosts,H," "); for(i=1;i<=n;i++) ok[tolower(H[i])]=1
  split("Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec",M," "); for(i=1;i<=12;i++) mon[M[i]]=i }
{
  line=$0; vh=""
  # other_vhosts format starts with "host:port "
  if ($1 ~ /:[0-9]+$/) { vh=tolower($1); sub(/:[0-9]+$/,"",vh); sub(/^[^ ]+ /,"",line) }
  if (vh!="" && !(vh in ok)) next
  # combined format: ip - - [dd/Mon/yyyy:hh:mm:ss +zone] "GET /path HTTP/1.1" status bytes "ref" "agent"
  if (match(line,/\[[0-9]+\/[A-Za-z]+\/[0-9]+/)==0) next
  d=substr(line,RSTART+1,RLENGTH-1); split(d,D,"/")
  t=mktime(D[3]" "mon[D[2]]" "D[1]" 12 00 00"); if (now-t > days*86400) next
  day=sprintf("%04d-%02d-%02d",D[3],mon[D[2]],D[1])
  split(line,Q,"\""); req=Q[2]; ref=Q[4]; ua=tolower(Q[6]); split(Q[3],S," "); st=S[1]
  split(req,R," "); meth=R[1]; path=R[2]
  ip=line; sub(/ .*/,"",ip)
  if (meth!="GET" || st!="200") next
  if (ua ~ /bot|crawl|spider|slurp|preview|monitor|curl|wget|python|scanner|headless/) { bots++; next }
  sub(/\?.*/,"",path)
  if (path ~ /\.(css|js|png|jpe?g|webp|svg|ico|woff2?|xml|txt|json|webmanifest|map)$/) {
    if (path ~ /\.pdf$/) {} else next }
  views++; pv[path]++; vis[day" "ip]=1; uniq[ip]=1; dayv[day]++
  if (path ~ /\.pdf$/) pdf++
  if (ref!="-" && ref!="" && ref !~ /rally-hub\.app/) { r=ref; sub(/^https?:\/\//,"",r); sub(/\/.*/,"",r); refs[r]++ }
  if (path=="/contact/") contact++
}
END{
  for (k in vis) { split(k,a," "); dv[a[1]]++ }
  nu=0; for (k in uniq) nu++
  printf "Page views: %d   Unique visitors: %d   Bot hits ignored: %d\n", views, nu, bots
  printf "Contact page views: %d   Brochure downloads: %d\n\n", contact, pdf
  print "VISITORS PER DAY"; c=0
  PROCINFO["sorted_in"]="@ind_str_desc"
  for (d in dv) { printf "  %s  %4d visitors  %5d views\n", d, dv[d], dayv[d]; if (++c>=14) break }
  print "\nTOP PAGES"; PROCINFO["sorted_in"]="@val_num_desc"; c=0
  for (p in pv) { printf "  %6d  %s\n", pv[p], p; if (++c>=15) break }
  print "\nWHERE VISITORS CAME FROM"; c=0
  for (r in refs) { printf "  %6d  %s\n", refs[r], r; if (++c>=12) break }
  if (c==0) print "  (no outside links recorded yet)"
}'
echo
echo "Search words and Google rankings: see Google Search Console (search.google.com/search-console)."
