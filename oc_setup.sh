#!/bin/bash
# sip server-à¦ Order Call worker à¦¬à¦¸à¦¾à¦¨à§‹ (root à¦¦à¦¿à¦¯à¦¼à§‡, oc_worker.php-à¦° à¦¸à¦¾à¦¥à§‡ à¦à¦•à¦‡ à¦«à§‹à¦²à§à¦¡à¦¾à¦°à§‡ à¦°à§‡à¦–à§‡):
#   bash oc_setup.sh
# token à¦šà¦¾à¦‡à¦¬à§‡: panel-à¦à¦° api/order_call_config.php-à¦¤à§‡ OC_WORKER_TOKEN
set -euo pipefail
URL="${URL:-https://pbx.registercamp.com/api/order_call_worker.php}"
CONF_XML="${CONF_XML:-/etc/freeswitch/autoload_configs/event_socket.conf.xml}"
HERE="$(cd "$(dirname "$0")" && pwd)"
die() { echo "ERROR: $*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "root à¦¦à¦¿à¦¯à¦¼à§‡ à¦šà¦¾à¦²à¦¾à¦¨"
[ -f "$HERE/oc_worker.php" ] || die "oc_worker.php à¦à¦•à¦‡ à¦«à§‹à¦²à§à¦¡à¦¾à¦°à§‡ à¦°à¦¾à¦–à§à¦¨"
command -v php >/dev/null || die "php à¦¨à§‡à¦‡: apt-get install -y php-cli php-curl"
php -r 'exit(PHP_VERSION_ID >= 80100 && extension_loaded("curl") ? 0 : 1);' || die "PHP 8.1+ à¦†à¦° php-curl à¦²à¦¾à¦—à¦¬à§‡"
id freeswitch >/dev/null 2>&1 || die "freeswitch user à¦¨à§‡à¦‡"

TOKEN="${TOKEN:-}"
[ -n "$TOKEN" ] || read -rsp "Worker token: " TOKEN; echo
[[ "$TOKEN" =~ ^[a-f0-9]{64}$ ]] || die "token à¦ à¦¿à¦• à¦¨à§‡à¦‡ (à§¬à§ª à¦…à¦•à§à¦·à¦°)"

code=$(curl -s -m 15 -o /tmp/oc_test -w '%{http_code}' -H "X-Worker-Token: $TOKEN" -H 'Content-Type: application/json' -d '{"free":0}' "$URL" || true)
[ "$code" = 200 ] || die "panel à¦‰à¦¤à§à¦¤à¦° à¦¦à¦¿à¦² HTTP $codeà¥¤ 403 à¦¹à¦²à§‡ token à¦¬à¦¾ IP à¦®à§‡à¦²à§‡à¦¨à¦¿, 404 à¦¹à¦²à§‡ api/ à¦«à§‹à¦²à§à¦¡à¦¾à¦°à§‡ à¦«à¦¾à¦‡à¦² à¦¨à§‡à¦‡, 500 à¦¹à¦²à§‡ panel-à¦à¦° error log à¦¦à§‡à¦–à§à¦¨"
echo "[OK] panel-à¦à¦° à¦¸à¦¾à¦¥à§‡ à¦¯à§‹à¦—à¦¾à¦¯à§‹à¦—"

PASS=$(sed 's/<!--.*-->//' "$CONF_XML" 2>/dev/null | grep -oP 'name="password"\s+value="\K[^"]+' | head -1 || true)
PORT=$(sed 's/<!--.*-->//' "$CONF_XML" 2>/dev/null | grep -oP 'name="listen-port"\s+value="\K[0-9]+' | head -1 || true)
install -d -m 755 /opt/oc
install -m 644 "$HERE/oc_worker.php" /opt/oc/oc_worker.php
umask 077
URL="$URL" TOKEN="$TOKEN" PASS="${PASS:-ClueCon}" PORT="${PORT:-8021}" php -r 'file_put_contents("/etc/oc_worker.json", json_encode(["url"=>getenv("URL"),"token"=>getenv("TOKEN"),"esl_pass"=>getenv("PASS"),"esl_port"=>(int)getenv("PORT")]));'
chown root:freeswitch /etc/oc_worker.json; chmod 640 /etc/oc_worker.json

cat > /etc/systemd/system/oc-worker.service <<'EOF'
[Unit]
Description=Order Call worker
After=network-online.target freeswitch.service
Wants=network-online.target

[Service]
User=freeswitch
StateDirectory=oc_worker
StateDirectoryMode=0755
ExecStart=/usr/bin/env php /opt/oc/oc_worker.php
Restart=always
RestartSec=5
TimeoutStopSec=90

[Install]
WantedBy=multi-user.target
EOF
chmod 644 /etc/systemd/system/oc-worker.service
systemctl daemon-reload
systemctl enable -q oc-worker
systemctl restart oc-worker
sleep 6
journalctl -u oc-worker -n 8 --no-pager -o cat
if journalctl -u oc-worker --since '-10s' --no-pager -o cat | grep -q 'ESL connected'; then
  echo "[OK] Order Call à¦šà¦¾à¦²à§ à¦¹à¦¯à¦¼à§‡à¦›à§‡"
else
  die "FreeSWITCH-à¦à¦° à¦¸à¦¾à¦¥à§‡ à¦¯à§à¦•à§à¦¤ à¦¹à¦¯à¦¼à¦¨à¦¿à¥¤ à¦‰à¦ªà¦°à§‡à¦° à¦²à§‡à¦–à¦¾à¦Ÿà¦¾ à¦ªà¦¾à¦ à¦¾à¦¨"
fi
