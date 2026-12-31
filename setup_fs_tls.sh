#!/bin/bash
# FreeSWITCH TLS: certificate, port 5061 / 7443 / 5081, firewall, অটো নবায়ন
# সার্ভার: sip.hostserverbd.com (root দিয়ে চালাতে হবে)
#
#   bash tls_setup.sh          -> পুরো setup। বারবার চালানো যায়, দরকার না হলে কিছু restart করে না
#   bash tls_setup.sh check    -> শুধু অবস্থা দেখায়, কিছু বদলায় না
#   FORCE=1 bash tls_setup.sh  -> কল চললেও restart করবে (চলতি কল কেটে যাবে)
#
# SIP সেটিং আসে panel-এর fs_gateways.php থেকে। sip_profiles/internal.xml বা vars.xml এখানে কাজ করে না।
set -uo pipefail
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/usr/local/freeswitch/bin${EXTRA_PATH:+:$EXTRA_PATH}

DOMAIN="${DOMAIN:-sip.hostserverbd.com}"
EMAIL="${EMAIL:-admin@hostserverbd.com}"
WEBROOT="${WEBROOT:-/var/www/html}"
TLS="${TLS:-/etc/freeswitch/tls}"
LE="${LE:-/etc/letsencrypt}"
SELF="${SELF:-/usr/local/sbin/tls_setup.sh}"
CRON="${CRON:-/etc/cron.d/freeswitch-tls}"
F2B="${F2B:-/etc/fail2ban/jail.d/zz-freeswitch-scan.local}"
LOG="${LOG:-/var/log/freeswitch-tls.log}"
WAIT="${WAIT:-60}"
LIVE="$LE/live/$DOMAIN"
HOOK="$LE/renewal-hooks/deploy/freeswitch-tls.sh"

ok()   { echo "  [OK]    $*"; }
warn() { echo "  [দেখুন] $*"; }
die()  { echo "  [ERROR] $*" >&2; exit 1; }
fs()   { fs_cli -x "$1" 2>/dev/null; }

config()   { fs 'xml_locate configuration configuration name sofia.conf'; }
port_on()  { ss -lntH "sport = :$1" 2>/dev/null | grep -qvE '\[::1\]'; }
running()  { fs 'sofia status' | awk -v p="$1" '$1==p && $2=="profile" && /RUNNING/{f=1} END{exit !f}'; }
calls()    { local n; n=$(fs 'show calls count' | grep -oE '^[0-9]+' | head -1); echo "${n:-0}"; }
file_fp()  { openssl x509 -in "$TLS/$1" -noout -fingerprint -sha256 2>/dev/null; }
port_fp()  { echo | timeout 8 openssl s_client -connect "$IP:$1" -servername "$DOMAIN" 2>/dev/null | openssl x509 -noout -fingerprint -sha256 2>/dev/null; }

# certbot-এর certificate FreeSWITCH-এর ফোল্ডারে কপি। key না মিললে আগেরটাই থাকে
copy_cert() {
  [ -s "$LIVE/fullchain.pem" ] && [ -s "$LIVE/privkey.pem" ] || { echo "certificate নেই: $LIVE"; return 1; }
  [ "$(openssl x509 -in "$LIVE/fullchain.pem" -noout -pubkey 2>/dev/null)" = "$(openssl pkey -in "$LIVE/privkey.pem" -pubout 2>/dev/null)" ] \
    || { echo "certificate আর key মিলছে না"; return 1; }
  openssl x509 -in "$LIVE/fullchain.pem" -noout -checkend 3600 >/dev/null || { echo "certificate-এর মেয়াদ শেষ"; return 1; }
  mkdir -p "$TLS"
  local tmp f; tmp=$(mktemp -d "$TLS/.new.XXXXXX")
  cat "$LIVE/fullchain.pem" "$LIVE/privkey.pem" > "$tmp/wss.pem"
  cp "$tmp/wss.pem" "$tmp/agent.pem"
  cp "$LIVE/chain.pem" "$tmp/cafile.pem"
  for f in wss.pem agent.pem cafile.pem; do
    chown freeswitch:freeswitch "$tmp/$f"; chmod 640 "$tmp/$f"; mv -f "$tmp/$f" "$TLS/$f"
  done
  rmdir "$tmp"
}

# কোন profile-এর restart দরকার: port বন্ধ, অথবা পুরনো certificate দেখাচ্ছে
needs_restart() {
  local p
  for p in $1; do
    port_on "$p" || return 0
    [ "$(port_fp "$p")" = "$(file_fp "$([ "$p" = 7443 ] && echo wss.pem || echo agent.pem)")" ] || return 0
  done
  return 1
}

# restart, তারপর সত্যিই চালু হলো কিনা দেখা। না হলে নিজে start দেয়
restart_profile() {
  local name=$1 i
  echo "  $name restart হচ্ছে..."
  if running "$name"; then fs "sofia profile $name restart" >/dev/null; sleep 3; else fs "sofia profile $name start" >/dev/null; fi
  for _ in 1 2 3; do
    for ((i = 0; i < WAIT; i += 2)); do
      sleep 2
      if running "$name" && ! needs_restart "$2"; then ok "$name চালু"; return 0; fi
    done
    running "$name" || { echo "  $name চালু হয়নি, আবার start দিচ্ছি"; fs "sofia profile $name start" >/dev/null; }
  done
  running "$name" || { echo "  [ERROR] $name profile বন্ধ! চালান: fs_cli -x 'sofia profile $name start'"; return 1; }
  echo "  [ERROR] $name চলছে, কিন্তু TLS port ঠিক নেই"; return 1
}

ports_for() { # panel-এর সেটিং-এ যে TLS port আছে শুধু সেগুলো
  local c=$1
  if [ "$2" = internal ]; then
    grep -q 'name="wss-binding" value=":7443"' <<<"$c" && printf '7443 '
    grep -q 'name="tls-sip-port" value="5061"' <<<"$c" && printf '5061 '
  else
    grep -q 'name="tls-sip-port" value="5081"' <<<"$c" && printf '5081 '
  fi
}

status() {
  local c=$1 p prof bad=0
  for prof in internal external; do
    if running "$prof"; then ok "$prof profile চলছে"; else warn "$prof profile বন্ধ"; bad=1; fi
    for p in $(ports_for "$c" "$prof"); do
      if needs_restart "$p"; then warn "port $p: বন্ধ, বা পুরনো certificate"; bad=1; else ok "port $p চালু, certificate ঠিক"; fi
    done
  done
  echo "  certificate-এর $(openssl x509 -in "$TLS/wss.pem" -noout -enddate 2>/dev/null | sed 's/notAfter=/মেয়াদ শেষ: /')"
  openssl x509 -in "$TLS/wss.pem" -noout -checkend 1209600 >/dev/null 2>&1 || { warn "১৪ দিনের মধ্যে মেয়াদ শেষ"; bad=1; }
  return $bad
}

[ "$(id -u)" = 0 ] || die "root দিয়ে চালান"
MODE="${1:-setup}"

if [ "$MODE" = copycert ]; then # certbot নবায়নের পর নিজে চালায়
  copy_cert; exit $?
fi

command -v fs_cli >/dev/null || die "fs_cli পাওয়া যায়নি"
fs status >/dev/null || die "FreeSWITCH চলছে না"
IP="${IP:-$(fs 'global_getvar local_ip_v4' | tr -d '[:space:]')}"
CFG="$(config)"

if [ "$MODE" = check ]; then
  echo "== TLS অবস্থা"; status "$CFG"; exit $?
fi

if [ "$MODE" = apply ]; then # cron থেকে: নতুন certificate এলে রাত ৩টায় (সৌদি সময়), কল না থাকলে
  grep -q 'name="wss-binding"' <<<"$CFG" || exit 0
  hour=$(TZ=Asia/Riyadh date +%H)
  urgent=0
  for p in $(ports_for "$CFG" internal) $(ports_for "$CFG" external); do
    # চালু certificate-এর মেয়াদ ২ দিনের কম হলে রাতের অপেক্ষা নয়। port বন্ধ থাকলে বারবার restart দেয় না
    cert=$(echo | timeout 8 openssl s_client -connect "$IP:$p" -servername "$DOMAIN" 2>/dev/null | openssl x509 2>/dev/null)
    if [ -n "$cert" ] && ! openssl x509 -noout -checkend 172800 <<<"$cert" >/dev/null 2>&1; then urgent=1; fi
  done
  { [ "$hour" = 03 ] || [ "$urgent" = 1 ]; } || exit 0
  for prof in internal external; do
    want=$(ports_for "$CFG" "$prof")
    if [ -n "$want" ] && needs_restart "$want" && [ "$(calls)" = 0 ]; then
      echo "$(date '+%F %T') $prof: নতুন certificate"; restart_profile "$prof" "$want"
    fi
  done
  exit 0
fi

[ "$MODE" = setup ] || die "অচেনা option: $MODE"
[ -f "$0" ] || die "আগে file হিসেবে save করুন, তারপর: bash tls_setup.sh"

echo "== ১. Panel-এর সেটিং"
grep -q 'name="wss-binding" value=":7443"' <<<"$CFG" \
  || die "fs_gateways.php-র সেটিং আসছে না। panel-এ নতুন fs_gateways.php আছে কিনা আর IP লক ঠিক আছে কিনা দেখুন। কিছু বদলানো হয়নি"
INT=$(ports_for "$CFG" internal); EXT=$(ports_for "$CFG" external)
ok "TLS port: $INT$EXT"

echo "== ২. Certificate"
command -v certbot >/dev/null || { apt-get update -qq && apt-get install -y -qq certbot; } || die "certbot install হয়নি"
if [ ! -s "$LIVE/fullchain.pem" ]; then
  if ss -lntH 'sport = :80' | grep -q .; then how=(--webroot -w "$WEBROOT"); else how=(--standalone); fi
  certbot certonly "${how[@]}" -d "$DOMAIN" -n --agree-tos -m "$EMAIL" || die "certificate পাওয়া যায়নি। DNS আর port 80 দেখুন"
fi
copy_cert || die "certificate কপি হয়নি, আগেরটাই আছে"
ok "certificate ঠিক আছে"

echo "== ৩. অটো নবায়ন"
[ "$0" -ef "$SELF" ] || install -m 755 "$0" "$SELF"
mkdir -p "$(dirname "$HOOK")"
printf '#!/bin/bash\n[ "${RENEWED_LINEAGE:-}" = "%s" ] || exit 0\nexec %s copycert\n' "$LIVE" "$SELF" > "$HOOK"
chmod 755 "$HOOK"
printf '# নতুন certificate এলে রাতে কল না থাকলে FreeSWITCH-এ চালু করে\n*/10 * * * * root %s apply >> %s 2>&1\n' "$SELF" "$LOG" > "$CRON"
chmod 644 "$CRON"
# port 80 web server ব্যবহার করলে standalone নবায়ন হয় না
if grep -qs '^authenticator *= *standalone' "$LE/renewal/$DOMAIN.conf" && ss -lntH 'sport = :80' | grep -q .; then
  certbot reconfigure --cert-name "$DOMAIN" -a webroot -w "$WEBROOT" -n >/dev/null 2>&1 \
    || warn "নবায়নের পদ্ধতি webroot করা যায়নি"
fi
if certbot renew --cert-name "$DOMAIN" --dry-run >/tmp/certbot_dry.log 2>&1; then
  ok "নবায়ন পরীক্ষা সফল"
else
  warn "নবায়ন পরীক্ষা ব্যর্থ, মেয়াদ শেষের আগে ঠিক করতে হবে। দেখুন: tail -20 /tmp/certbot_dry.log"
fi

echo "== ৪. Firewall"
if command -v ufw >/dev/null && ufw status | grep -q 'Status: active'; then
  for p in $INT$EXT; do ufw allow "$p/tcp" >/dev/null && ok "port $p খোলা"; done
fi
if command -v fail2ban-client >/dev/null && fail2ban-client status freeswitch-scan >/dev/null 2>&1 && ! grep -qs 7443 "$F2B"; then
  [ -f "$F2B" ] && cp -p "$F2B" "/root/$(basename "$F2B").bak"
  cat > "$F2B" <<'EOF'
[freeswitch-scan]
action = iptables-multiport[actname=fs-scan-udp, name=fs-scan-udp, port="5060,5061,5080,5081,5091,7443", protocol=udp]
         iptables-multiport[actname=fs-scan-tcp, name=fs-scan-tcp, port="5060,5061,5080,5081,5091,7443", protocol=tcp]
EOF
  if fail2ban-client -t >/dev/null 2>&1; then systemctl restart fail2ban && ok "ব্যান করা IP TLS port থেকেও বন্ধ"
  else rm -f "$F2B"; [ -f "/root/$(basename "$F2B").bak" ] && cp -p "/root/$(basename "$F2B").bak" "$F2B"; warn "fail2ban সেটিং বসেনি, আগেরটাই আছে"; fi
fi

echo "== ৫. FreeSWITCH"
fail=0
for prof in internal external; do
  want=$INT; [ "$prof" = external ] && want=$EXT
  if running "$prof" && { [ -z "$want" ] || ! needs_restart "$want"; }; then ok "$prof ঠিক আছে, restart লাগেনি"; continue; fi
  n=$(calls)
  if running "$prof" && [ "$n" -gt 0 ] && [ "${FORCE:-0}" != 1 ]; then
    warn "$n টা কল চলছে, তাই $prof restart হয়নি। কল না থাকলে আবার চালান"; fail=1; continue
  fi
  restart_profile "$prof" "$want" || fail=1
done

echo "== ৬. শেষ অবস্থা"
status "$CFG" || fail=1
[ "$fail" = 0 ] && echo "সব ঠিক আছে।" || echo "উপরের [দেখুন] / [ERROR] লাইনগুলো দেখুন।"
exit "$fail"
