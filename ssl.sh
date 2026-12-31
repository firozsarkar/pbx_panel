#!/bin/bash
# শুধু Let's Encrypt SSL ইনস্টল করা ও /etc/freeswitch/tls/wss.pem তৈরি করা।
#   DOMAIN=sip.hostserverbd.com EMAIL=admin@hostserverbd.com bash install_ssl.sh
set -euo pipefail

DOMAIN="${DOMAIN:-sip.hostserverbd.com}"
EMAIL="${EMAIL:-}"
CONF="${CONF:-/etc/freeswitch}"
TLS="${TLS:-$CONF/tls}"
LIVE="/etc/letsencrypt/live/$DOMAIN"
HOOK="/etc/letsencrypt/renewal-hooks/deploy/freeswitch-wss.sh"

die() { echo "ERROR: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || die "root দিয়ে চালান"
command -v certbot >/dev/null || die "certbot ইনস্টল নেই (apt install certbot)"

if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
  ufw allow 80/tcp
fi

if [ ! -f "$LIVE/fullchain.pem" ]; then
  ARGS=(certonly --standalone --non-interactive --agree-tos --preferred-challenges http -d "$DOMAIN")
  if [ -n "$EMAIL" ]; then
    ARGS+=(--email "$EMAIL")
  else
    ARGS+=(--register-unsafely-without-email)
  fi
  certbot "${ARGS[@]}"
fi

mkdir -p "$TLS" "$(dirname "$HOOK")"
cat "$LIVE/fullchain.pem" "$LIVE/privkey.pem" > "$TLS/wss.pem.tmp"
if id freeswitch >/dev/null 2>&1; then
  chown freeswitch:freeswitch "$TLS/wss.pem.tmp"
fi
chmod 640 "$TLS/wss.pem.tmp"
mv -f "$TLS/wss.pem.tmp" "$TLS/wss.pem"

cat > "$HOOK" <<EOF
#!/bin/bash
set -euo pipefail
LIVE="/etc/letsencrypt/live/$DOMAIN"
TLS="$TLS"
if [ -f "\$LIVE/fullchain.pem" ] && [ -f "\$LIVE/privkey.pem" ]; then
  cat "\$LIVE/fullchain.pem" "\$LIVE/privkey.pem" > "\$TLS/wss.pem.tmp"
  if id freeswitch >/dev/null 2>&1; then
    chown freeswitch:freeswitch "\$TLS/wss.pem.tmp"
  fi
  chmod 640 "\$TLS/wss.pem.tmp"
  mv -f "\$TLS/wss.pem.tmp" "\$TLS/wss.pem"
  if command -v fs_cli >/dev/null && fs_cli -x status >/dev/null 2>&1; then
    fs_cli -x "sofia profile internal resync" >/dev/null || true
  fi
fi
EOF
chmod +x "$HOOK"

certbot renew --dry-run
echo "OK: SSL installed -> $TLS/wss.pem"
