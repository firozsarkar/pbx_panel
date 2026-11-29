#!/bin/bash
set -euo pipefail

# === Configuration ===
DOMAIN="${DOMAIN:-sip.hostserverbd.com}"
EMAIL="${EMAIL:-admin@hostserverbd.com}"
FS_CONF_DIR="${FS_CONF_DIR:-/etc/freeswitch}"
FS_TLS_DIR="${FS_TLS_DIR:-/etc/freeswitch/tls}"
INTERNAL_XML="$FS_CONF_DIR/sip_profiles/internal.xml"
VARS_FILE="$FS_CONF_DIR/vars.xml"
CERT_PATH="/etc/letsencrypt/live/$DOMAIN"
USE_LETSENCRYPT="${USE_LETSENCRYPT:-true}"   # false দিলে gentls_cert ব্যবহার করবে
RESTART_PROFILES="${RESTART_PROFILES:-true}" # লাইভ কল থাকলে false দিয়ে rescan ব্যবহার করতে পারেন

echo "=== 0. Backing Up FreeSWITCH Config ==="
BACKUP_ARCHIVE="/root/fs-tls-backup-$(date +%F_%H%M%S).tar.gz"
tar -czf "$BACKUP_ARCHIVE" "$FS_CONF_DIR"
echo "Backup saved: $BACKUP_ARCHIVE"

echo "=== 1. Setting System Hostname to $DOMAIN ==="
hostnamectl set-hostname "$DOMAIN"
if grep -qE '^(127\.0\.1\.1|[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)[[:space:]]+.*\bsip\b' /etc/hosts; then
  sed -i -E "s/^(127\.0\.1\.1).*/\1 $DOMAIN sip/" /etc/hosts
else
  echo "127.0.1.1 $DOMAIN sip" >> /etc/hosts
fi

echo "=== 2. Checking DNS Resolution ==="
SERVER_IP=$(curl -4 -s --max-time 5 https://ifconfig.me || hostname -I | awk '{print $1}')
DNS_IP=$(getent ahostsv4 "$DOMAIN" | awk '{print $1; exit}' || true)

if [[ -z "$DNS_IP" ]]; then
  echo "ERROR: $DOMAIN does not resolve to any IPv4 address. Point DNS A record to $SERVER_IP first." >&2
  exit 1
fi

if [[ -n "$SERVER_IP" && "$SERVER_IP" != "$DNS_IP" ]]; then
  echo "WARNING: Server IP ($SERVER_IP) differs from DNS IP ($DNS_IP). Check DNS / Cloudflare proxy." >&2
fi

echo "=== 3. Preparing TLS Certificates ==="
mkdir -p "$FS_TLS_DIR"

if [[ "$USE_LETSENCRYPT" == "true" ]]; then
  if ! command -v certbot >/dev/null 2>&1; then
    apt-get update -y && apt-get install -y certbot
  fi

  if [[ ! -f "$CERT_PATH/fullchain.pem" || ! -f "$CERT_PATH/privkey.pem" || ! -f "$CERT_PATH/chain.pem" ]]; then
    certbot certonly --standalone -d "$DOMAIN" --non-interactive --agree-tos -m "$EMAIL"
  fi

  TMP_AGENT="$(mktemp "$FS_TLS_DIR/.agent.pem.XXXXXX")"
  TMP_CA="$(mktemp "$FS_TLS_DIR/.cafile.pem.XXXXXX")"
  TMP_WSS="$(mktemp "$FS_TLS_DIR/.wss.pem.XXXXXX")"

  cat "$CERT_PATH/fullchain.pem" "$CERT_PATH/privkey.pem" > "$TMP_AGENT"
  cp "$CERT_PATH/chain.pem" "$TMP_CA"
  cp "$TMP_AGENT" "$TMP_WSS"

  mv -f "$TMP_AGENT" "$FS_TLS_DIR/agent.pem"
  mv -f "$TMP_CA" "$FS_TLS_DIR/cafile.pem"
  mv -f "$TMP_WSS" "$FS_TLS_DIR/wss.pem"

  echo "=== 4. Configuring Certbot Auto-Renew Hook ==="
  HOOK_DIR="/etc/letsencrypt/renewal-hooks/deploy"
  mkdir -p "$HOOK_DIR"
  cat <<EOF > "$HOOK_DIR/freeswitch-tls.sh"
#!/bin/bash
set -euo pipefail
if [[ "\${RENEWED_LINEAGE:-}" == "$CERT_PATH" ]]; then
  T_AGENT="\$(mktemp "$FS_TLS_DIR/.agent.pem.XXXXXX")"
  T_CA="\$(mktemp "$FS_TLS_DIR/.cafile.pem.XXXXXX")"
  T_WSS="\$(mktemp "$FS_TLS_DIR/.wss.pem.XXXXXX")"

  cat "$CERT_PATH/fullchain.pem" "$CERT_PATH/privkey.pem" > "\$T_AGENT"
  cp "$CERT_PATH/chain.pem" "\$T_CA"
  cp "\$T_AGENT" "\$T_WSS"

  mv -f "\$T_AGENT" "$FS_TLS_DIR/agent.pem"
  mv -f "\$T_CA" "$FS_TLS_DIR/cafile.pem"
  mv -f "\$T_WSS" "$FS_TLS_DIR/wss.pem"

  chown freeswitch:freeswitch "$FS_TLS_DIR"/*.pem
  chmod 640 "$FS_TLS_DIR"/*.pem
  fs_cli -x "reloadcert"
fi
EOF
  chmod +x "$HOOK_DIR/freeswitch-tls.sh"
else
  GENTLS=$(command -v gentls_cert || true)
  if [[ -z "$GENTLS" ]]; then
    for p in /usr/bin/gentls_cert /usr/local/freeswitch/bin/gentls_cert; do
      [[ -x "$p" ]] && GENTLS="$p" && break
    done
  fi
  [[ -n "$GENTLS" ]] || { echo "ERROR: gentls_cert not found" >&2; exit 1; }
  "$GENTLS" setup -cn "$DOMAIN" -alt "DNS:$DOMAIN" -org "$DOMAIN"
  "$GENTLS" create_server -cn "$DOMAIN" -alt "DNS:$DOMAIN" -org "$DOMAIN"
  if [[ -f "$FS_TLS_DIR/agent.pem" ]]; then
    cp "$FS_TLS_DIR/agent.pem" "$FS_TLS_DIR/wss.pem"
  fi
fi

chown -R freeswitch:freeswitch "$FS_TLS_DIR"
chmod 750 "$FS_TLS_DIR"
if compgen -G "$FS_TLS_DIR/*.pem" > /dev/null; then
  chmod 640 "$FS_TLS_DIR"/*.pem
fi

echo "=== 5. Enabling SSL & Domain in vars.xml ==="
[[ -f "$VARS_FILE" ]] || { echo "ERROR: $VARS_FILE not found" >&2; exit 1; }
sed -i -E "s|<X-PRE-PROCESS cmd=\"set\" data=\"domain=[^\"]*\"/>|<X-PRE-PROCESS cmd=\"set\" data=\"domain=$DOMAIN\"/>|g" "$VARS_FILE"
sed -i -E 's/(internal_ssl_enable=)false/\1true/g; s/(external_ssl_enable=)false/\1true/g' "$VARS_FILE"

echo "=== 6. Ensuring tls-cert-dir in internal.xml ==="
if [[ -f "$INTERNAL_XML" ]]; then
  if grep -qE '<!--\s*<param name="tls-cert-dir"[^>]*-->' "$INTERNAL_XML"; then
    sed -i -E "s|<!--\s*<param name=\"tls-cert-dir\"[^>]*-->|<param name=\"tls-cert-dir\" value=\"$FS_TLS_DIR\"/>|g" "$INTERNAL_XML"
  elif grep -q '<param name="tls-cert-dir"' "$INTERNAL_XML"; then
    sed -i -E "s|<param name=\"tls-cert-dir\" value=\"[^\"]*\"/>|<param name=\"tls-cert-dir\" value=\"$FS_TLS_DIR\"/>|g" "$INTERNAL_XML"
  else
    sed -i -E "s|(<param name=\"tls-sip-port\"[^>]*/>)|\1\n    <param name=\"tls-cert-dir\" value=\"$FS_TLS_DIR\"/>|g" "$INTERNAL_XML"
  fi
fi

echo "=== 7. Reloading FreeSWITCH ==="
fs_cli -x "reloadxml"
fs_cli -x "reloadcert"

if [[ "$RESTART_PROFILES" == "true" ]]; then
  fs_cli -x "sofia profile internal restart"
  fs_cli -x "sofia profile external restart"
else
  fs_cli -x "sofia profile internal rescan"
  fs_cli -x "sofia profile external rescan"
fi

echo "=== 8. Status Check ==="
hostname -f
ss -tulpn | grep -E ":5061|:7443" || true
fs_cli -x "sofia status"
