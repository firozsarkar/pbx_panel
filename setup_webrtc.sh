#!/bin/bash
# FreeSWITCH-এ browser call (WSS, port 7443) চালু করা।
#   bash setup_webrtc.sh            -> কল চললে থেমে যাবে
#   FORCE=1 bash setup_webrtc.sh    -> কল চললেও করবে (চলতি কল কেটে যাবে)
set -euo pipefail

DOMAIN="${DOMAIN:-sip.hostserverbd.com}"
PORT="${PORT:-7443}"
CONF="${CONF:-/etc/freeswitch}"
TLS="${TLS:-$CONF/tls}"
XML="$CONF/sip_profiles/internal.xml"
LIVE="/etc/letsencrypt/live/$DOMAIN"
F2B=/etc/fail2ban/jail.d/zz-freeswitch-scan.local

die() { echo "ERROR: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || die "root দিয়ে চালান"
[ -f "$XML" ] || die "$XML পাওয়া যায়নি"
fs_cli -x status >/dev/null || die "fs_cli কাজ করছে না, FreeSWITCH চালু আছে কিনা দেখুন"

echo "== 1. Certificate"
if [ -f "$LIVE/fullchain.pem" ]; then
  mkdir -p "$TLS"
  cat "$LIVE/fullchain.pem" "$LIVE/privkey.pem" > "$TLS/wss.pem"
  chown freeswitch:freeswitch "$TLS/wss.pem" && chmod 640 "$TLS/wss.pem"
fi
[ -s "$TLS/wss.pem" ] || die "$TLS/wss.pem নেই। আগে setup_fs_tls.sh চালান"
openssl x509 -in "$TLS/wss.pem" -noout -checkend 86400 >/dev/null || die "certificate-এর মেয়াদ শেষ। certbot renew চালান"
openssl x509 -in "$TLS/wss.pem" -noout -checkhost "$DOMAIN" | grep -q "does match" || die "certificate $DOMAIN নামে নয়"

calls=$(fs_cli -x "show calls count" | grep -oE '^[0-9]+' | head -1 || true)
if [ "${calls:-0}" -gt 0 ] && [ "${FORCE:-0}" != 1 ]; then
  die "এখন $calls টা কল চলছে, কেটে যাবে। পরে চালান, অথবা FORCE=1 দিন"
fi

echo "== 2. internal.xml"
BK="/root/internal.xml.$(date +%F_%H%M%S)"
cp -p "$XML" "$BK"; echo "Backup: $BK"
python3 - "$XML" "$TLS" "$PORT" <<'PY'
import re, sys
import xml.dom.minidom as dom
path, tls, port = sys.argv[1:]
s = open(path, encoding='utf-8').read()
want = {'wss-binding': ':' + port, 'tls-cert-dir': tls, 'multiple-registrations': 'contact'}
# comment-এর বাইরে থাকা param-ই আসল
parts = re.split(r'(<!--.*?-->)', s, flags=re.S)
for name, val in want.items():
    line = f'<param name="{name}" value="{val}"/>'
    pat = re.compile(r'<param\s+name="%s"\s+value="[^"]*"\s*/>' % re.escape(name))
    done = False
    for i, p in enumerate(parts):
        if p.startswith('<!--'):
            continue
        p, n = pat.subn(lambda m: line, p)
        parts[i] = p
        done = done or n > 0
    if not done:
        for i, p in enumerate(parts):
            if not p.startswith('<!--') and '<settings>' in p:
                parts[i] = p.replace('<settings>', '<settings>\n    ' + line, 1)
                done = True
                break
    if not done:
        sys.exit('ERROR: <settings> not found in ' + path)
s = ''.join(parts)
dom.parseString(re.sub(r'\$', '', s).encode())   # XML ভাঙেনি তো
open(path, 'w', encoding='utf-8').write(s)
PY

echo "== 3. Firewall"
if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
  ufw allow "$PORT/tcp"
fi
if [ -f "$F2B" ] && ! grep -q "$PORT" "$F2B"; then
  # ব্যান করা IP যেন এই port দিয়েও ঢুকতে না পারে
  sed -i -E "s/(port=\"[0-9,]+)\"/\1,$PORT\"/" "$F2B"
  fail2ban-client -t >/dev/null && systemctl restart fail2ban
fi

echo "== 4. Profile restart"
fs_cli -x reloadxml >/dev/null
fs_cli -x "sofia profile internal restart"
for _ in $(seq 20); do
  sleep 1
  if ss -lnt | grep -q ":$PORT "; then break; fi
done

echo "== 5. Check"
if ! ss -lnt | grep -q ":$PORT "; then
  cp -p "$BK" "$XML"
  fs_cli -x reloadxml >/dev/null; fs_cli -x "sofia profile internal restart" >/dev/null
  die "port $PORT চালু হয়নি, আগের config ফেরত দেওয়া হয়েছে। fs_cli -x 'sofia status profile internal' এর output পাঠান"
fi
echo | openssl s_client -connect "127.0.0.1:$PORT" -servername "$DOMAIN" 2>/dev/null | grep -E "subject=|Verify return code" || true
fs_cli -x "sofia status profile internal" | grep -iE "Ext-RTP-IP|WSS-BIND|CODECS IN" || true
fs_cli -x "global_getvar global_codec_prefs" || true
echo "OK: wss://$DOMAIN:$PORT চালু আছে"
