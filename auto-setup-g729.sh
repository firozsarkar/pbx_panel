#!/usr/bin/env bash
#
# FreeSWITCH G729 (mod_bcg729) + mod_xml_curl অটো সেটআপ   (Debian/Ubuntu, x86_64)
#
#   bash auto-setup.sh            সব সেটআপ + পরীক্ষা
#   bash auto-setup.sh --check    শুধু পরীক্ষা, কিছু বদলাবে না
#   bash auto-setup.sh --force    মডিউল আবার তৈরি করবে (FreeSWITCH upgrade-এর পরে)
#   bash auto-setup.sh --fix-dns  সাথে ওয়েব সার্ভারের IP /etc/hosts-এ বসাবে (DNS ধীর হলে)
#
# বারবার চালানো নিরাপদ। কোনো config বদলানোর আগে .bak কপি রাখে।
set -Eeuo pipefail

BASE_URL="${BASE_URL:-https://ssss.hostserverbd.com/freeswitch}"
TEST_IP="${TEST_IP:-151.106.31.145}"          # allowed_ips-এ থাকা একটি ক্লায়েন্ট IP
TEST_NUMBER="${TEST_NUMBER:-01819400400}"     # শুধু XML পরীক্ষা, কোনো আসল কল যায় না
FS_CLI="${FS_CLI:-fs_cli}"
WORK="${WORK:-/usr/src/fs-g729-setup}"
FS_REPO="${FS_REPO:-https://github.com/signalwire/freeswitch.git}"
BCG_REPO="${BCG_REPO:-https://github.com/xadhoom/mod_bcg729.git}"
BCG_COMMIT="${BCG_COMMIT:-4203247}"

CHECK=0 FORCE=0 FIX_DNS=0
for a in "$@"; do
    case "$a" in
        --check)   CHECK=1 ;;
        --force)   FORCE=1 ;;
        --fix-dns) FIX_DNS=1 ;;
        -h|--help) sed -n '3,11p' "$0"; exit 0 ;;
        *) echo "অজানা option: $a (--help দেখুন)"; exit 2 ;;
    esac
done

FAILS=0
step() { printf '\n==> %s\n' "$*"; }
ok()   { printf '  [OK]   %s\n' "$*"; }
warn() { printf '  [WARN] %s\n' "$*"; }
bad()  { printf '  [FAIL] %s\n' "$*"; FAILS=$((FAILS + 1)); }
die()  { printf '\n[বন্ধ] %s\n' "$*" >&2; exit 1; }
trap 'die "লাইন $LINENO-এ সমস্যা: $BASH_COMMAND"' ERR

fs()     { "$FS_CLI" -x "$1"; }
loaded() { [ "$(fs "module_exists $1" | tr -d '[:space:]')" = true ]; }

# XML comment বাদ দিয়ে ফাইলের বাকি অংশ
active_xml() { perl -0777 -pe 's/<!--.*?-->//gs' "$1"; }
has_load()   { active_xml "$1" | grep -Eq "<load[[:space:]]+module=\"$2\""; }

backup() { local b; b="$1.bak.$(date +%Y%m%d_%H%M%S)"; cp -p "$1" "$b"; echo "$b"; }

# নতুন config বসিয়ে reloadxml; ভুল হলে আগের ফাইল ফিরিয়ে আনে
apply_xml() { # $1=ফাইল $2=নতুন ফাইল
    local b out
    b=$(backup "$1")
    cat "$2" > "$1"
    out=$(fs reloadxml)
    if ! grep -q '^+OK' <<<"$out"; then
        cat "$b" > "$1"; fs reloadxml >/dev/null || true
        die "$1 বদলানো যায়নি, আগেরটি ফিরিয়ে দেওয়া হয়েছে: $out"
    fi
    ok "$1 আপডেট হয়েছে (backup: $b)"
}

# ------------------------------------------------------------------ শুরু
step "প্রাথমিক পরীক্ষা"
[ "$(id -u)" = 0 ] || die "root হিসেবে চালান"
[ "$(uname -m)" = x86_64 ] || die "শুধু x86_64 সার্ভারে চলবে"
command -v "$FS_CLI" >/dev/null || die "fs_cli পাওয়া যায়নি"
VERSION=$(fs version) || die "FreeSWITCH চলছে না বা fs_cli সংযোগ পাচ্ছে না"
MOD_DIR=$(fs 'global_getvar mod_dir' | tr -d '[:space:]')
CONF_DIR=$(fs 'global_getvar conf_dir' | tr -d '[:space:]')
MODULES="$CONF_DIR/autoload_configs/modules.conf.xml"
XMLCURL="$CONF_DIR/autoload_configs/xml_curl.conf.xml"
[ -d "$MOD_DIR" ] || die "mod_dir পাওয়া যায়নি: $MOD_DIR"
[ -f "$MODULES" ] || die "modules.conf.xml পাওয়া যায়নি: $MODULES"
ok "$(head -1 <<<"$VERSION")"

if [ "$CHECK" = 0 ]; then
    # -------------------------------------------------------------- প্যাকেজ
    step "দরকারি প্যাকেজ"
    need=()
    command -v git   >/dev/null || need+=(git)
    command -v cmake >/dev/null || need+=(cmake)
    command -v curl  >/dev/null || need+=(curl)
    { command -v cc && command -v make; } >/dev/null || need+=(build-essential)
    if [ ${#need[@]} -gt 0 ]; then
        # SignalWire repo 401 দিলেও Debian-এর প্যাকেজ বসানো যায়
        apt-get update -qq || warn "apt update-এ কিছু repo ব্যর্থ, তবু এগোচ্ছি"
        DEBIAN_FRONTEND=noninteractive apt-get install -y "${need[@]}"
    fi
    ok "সব আছে"

    # -------------------------------------------------------------- মডিউল
    step "mod_bcg729"
    if [ "$FORCE" = 0 ] && loaded mod_bcg729; then
        ok "আগে থেকেই লোড আছে"
    else
        if [ "$FORCE" = 1 ] || [ ! -f "$MOD_DIR/mod_bcg729.so" ]; then
            # চলমান FreeSWITCH-এর হুবহু একই commit-এর header লাগবে
            COMMIT=$(grep -oE '[0-9a-f]{10}~64bit' <<<"$VERSION" | head -1 | cut -d'~' -f1 || true)
            [ -n "$COMMIT" ] || die "version থেকে git commit বোঝা যায়নি: $VERSION"
            INC="$WORK/headers-$COMMIT"
            mkdir -p "$WORK"

            if [ ! -f "$INC/switch_am_config.h" ]; then
                echo "  FreeSWITCH header নামানো হচ্ছে ($COMMIT) ..."
                [ -d "$WORK/freeswitch/.git" ] ||
                    git clone -q --filter=blob:none --no-checkout "$FS_REPO" "$WORK/freeswitch"
                git -C "$WORK/freeswitch" fetch -q origin
                git -C "$WORK/freeswitch" sparse-checkout set --no-cone /src/include/ /libs/libteletone/src/
                git -C "$WORK/freeswitch" checkout -qf "$COMMIT"
                mkdir -p "$INC"
                cp -r "$WORK/freeswitch/src/include/." "$INC/"
                cp "$WORK/freeswitch/libs/libteletone/src/"*.h "$INC/"
                cat > "$INC/switch_am_config.h" <<'H'
#ifndef SWITCH_AM_CONFIG_H
#define SWITCH_AM_CONFIG_H
#define SWITCH_INT_16 short
#define SWITCH_INT_32 int
#define SWITCH_INT_64 long
#define SWITCH_SIZE_T size_t
#define SWITCH_SSIZE_T ssize_t
#define SWITCH_SIZEOF_VOIDP 8
#define SWITCH_PREFIX_DIR "/usr"
#define SWITCH_SSIZE_T_FMT "ld"
#define SWITCH_SIZE_T_FMT "ld"
#define SWITCH_INT64_T_FMT "ld"
#define SWITCH_UINT64_T_FMT "lu"
#endif
H
            fi

            echo "  mod_bcg729 তৈরি হচ্ছে ..."
            [ -d "$WORK/mod_bcg729/.git" ] || git clone -q "$BCG_REPO" "$WORK/mod_bcg729"
            git -C "$WORK/mod_bcg729" checkout -q "$BCG_COMMIT"
            rm -f "$WORK/mod_bcg729/mod_bcg729.o" "$WORK/mod_bcg729/mod_bcg729.so"
            if ! make -C "$WORK/mod_bcg729" FS_INCLUDES="$INC" > "$WORK/build.log" 2>&1; then
                tail -20 "$WORK/build.log"
                die "build ব্যর্থ, পুরো লগ: $WORK/build.log"
            fi
            ok "তৈরি হয়েছে"
            NEW_SO="$WORK/mod_bcg729/mod_bcg729.so"
        else
            NEW_SO=""
            ok "ফাইল আগে থেকেই আছে, শুধু লোড করা হবে"
        fi

        # চলমান G729 কলের মাঝে codec মডিউল বদলানো বিপজ্জনক
        BUSY=$(fs 'show channels' | grep -c 'G729' || true)
        [ "$BUSY" = 0 ] || die "$BUSY টি G729 channel চলছে। কল শেষ হলে আবার চালান।"

        HAD_G729=0
        if loaded mod_g729; then HAD_G729=1; fs 'unload mod_g729' >/dev/null; fi
        if loaded mod_bcg729; then fs 'unload mod_bcg729' >/dev/null; fi
        OLD_SO=""
        if [ -n "$NEW_SO" ]; then
            if [ -f "$MOD_DIR/mod_bcg729.so" ]; then
                OLD_SO="$WORK/mod_bcg729.so.old"; cp -p "$MOD_DIR/mod_bcg729.so" "$OLD_SO"
            fi
            install -m 644 "$NEW_SO" "$MOD_DIR/mod_bcg729.so"
        fi
        OUT=$(fs 'load mod_bcg729' || true)
        if ! loaded mod_bcg729; then
            # আগের অবস্থায় ফেরত
            if [ -n "$OLD_SO" ]; then cp -p "$OLD_SO" "$MOD_DIR/mod_bcg729.so"; fs 'load mod_bcg729' >/dev/null || true
            elif [ -n "$NEW_SO" ]; then rm -f "$MOD_DIR/mod_bcg729.so"; fi
            if [ "$HAD_G729" = 1 ]; then fs 'load mod_g729' >/dev/null || true; fi
            die "mod_bcg729 লোড হয়নি, আগের অবস্থা ফিরিয়ে দেওয়া হয়েছে: $OUT"
        fi
        ok "লোড হয়েছে"
    fi

    # -------------------------------------------------------------- xml_curl
    step "mod_xml_curl"
    if [ -f "$XMLCURL" ] && active_xml "$XMLCURL" | grep -q 'gateway-url'; then
        if active_xml "$XMLCURL" | grep -qF "$BASE_URL/Inbound-Outbound.php"; then
            ok "binding আগে থেকেই ঠিক আছে"
        else
            warn "$XMLCURL-এ অন্য binding আছে, তাই হাত দেওয়া হয়নি। নিজে যোগ করুন: $BASE_URL/Inbound-Outbound.php (dialplan)"
        fi
    else
        [ -f "$XMLCURL" ] || printf '<configuration name="xml_curl.conf"/>\n' > "$XMLCURL"
        TMP=$(mktemp)
        cat > "$TMP" <<X
<configuration name="xml_curl.conf" description="XML Gateway">
  <bindings>
    <binding name="sip-gateway-register">
      <param name="gateway-url" value="$BASE_URL/fs_gateways.php" bindings="configuration"/>
    </binding>
    <binding name="sip-extension">
      <param name="gateway-url" value="$BASE_URL/extenson.php" bindings="directory"/>
    </binding>
    <binding name="sip-dialplan-routing">
      <param name="gateway-url" value="$BASE_URL/Inbound-Outbound.php" bindings="dialplan"/>
    </binding>
  </bindings>
</configuration>
X
        apply_xml "$XMLCURL" "$TMP"; rm -f "$TMP"
        if loaded mod_xml_curl; then fs 'reload mod_xml_curl' >/dev/null; fi
    fi
    if ! loaded mod_xml_curl; then
        OUT=$(fs 'load mod_xml_curl' || true)
        loaded mod_xml_curl || die "mod_xml_curl লোড হয়নি (প্যাকেজ freeswitch-mod-xml-curl আছে?): $OUT"
    fi
    ok "লোড আছে"

    # -------------------------------------------------------------- restart-এর পরেও চলবে
    step "modules.conf.xml"
    if has_load "$MODULES" mod_bcg729 && has_load "$MODULES" mod_xml_curl && ! has_load "$MODULES" mod_g729; then
        ok "আগে থেকেই ঠিক আছে"
    else
        TMP=$(mktemp)
        perl -0777 -ne '
            my @p = split /(<!--.*?-->)/s;              # comment-এর ভেতরে হাত দেয় না
            for (@p) { next if /^<!--/; s/[ \t]*<load\s+module="mod_g729"[^>]*>[ \t]*\n?//g; }
            my $live = join "", grep { !/^<!--/ } @p;
            my $add = "";
            for my $m ("mod_xml_curl", "mod_bcg729") {
                $add .= "    <load module=\"$m\"/>\n" unless $live =~ /<load\s+module="$m"/;
            }
            my $s = join "", @p;
            $s =~ s/([ \t]*<\/modules>)(?!.*<\/modules>)/$add$1/s or die "</modules> নেই\n";
            print $s;
        ' "$MODULES" > "$TMP"
        apply_xml "$MODULES" "$TMP"; rm -f "$TMP"
    fi

    # -------------------------------------------------------------- DNS
    if [ "$FIX_DNS" = 1 ]; then
        step "/etc/hosts"
        HOST=$(sed -E 's#^https?://([^/:]+).*#\1#' <<<"$BASE_URL")
        if grep -qE "^[^#]*[[:space:]]$HOST([[:space:]]|\$)" /etc/hosts; then
            ok "$HOST আগে থেকেই আছে"
        else
            IP=$(getent ahostsv4 "$HOST" | awk 'NR==1{print $1}' || true)
            [ -n "$IP" ] || die "$HOST-এর IP পাওয়া যায়নি"
            backup /etc/hosts >/dev/null
            echo "$IP $HOST" >> /etc/hosts
            ok "$IP $HOST যোগ হয়েছে (ওয়েব সার্ভারের IP বদলালে এটাও বদলাবেন)"
        fi
    fi
fi

# ------------------------------------------------------------------ চূড়ান্ত পরীক্ষা
step "চূড়ান্ত পরীক্ষা"
if loaded mod_bcg729;   then ok "mod_bcg729 লোড আছে";   else bad "mod_bcg729 লোড নেই"; fi
if loaded mod_g729;     then bad "mod_g729 এখনও লোড, এটি mod_bcg729-এর সাথে সংঘর্ষ করে"; fi
if loaded mod_xml_curl; then ok "mod_xml_curl লোড আছে"; else bad "mod_xml_curl লোড নেই"; fi
if has_load "$MODULES" mod_bcg729 && has_load "$MODULES" mod_xml_curl && ! has_load "$MODULES" mod_g729; then
    ok "restart-এর পরেও মডিউল লোড হবে"
else
    bad "modules.conf.xml ঠিক নেই, restart-এর পর সমস্যা হবে"
fi

BODY=$(mktemp)
if T=$(curl -s -m 30 -o "$BODY" -w '%{http_code} %{time_namelookup} %{time_total}' \
        "$BASE_URL/Inbound-Outbound.php" -d section=dialplan -d Caller-Context=public \
        -d "Caller-Destination-Number=$TEST_NUMBER" -d "variable_sip_network_ip=$TEST_IP"); then
    read -r CODE DNS TOTAL <<<"$T"
    if   [ "$CODE" = 403 ];                      then bad "PHP 403: এই সার্ভারের IP PHP-র FS_SERVERS তালিকায় যোগ করুন"
    elif grep -q 'CALL_REJECTED"' "$BODY";       then bad "$TEST_IP allowed_ips টেবিলে active নেই"
    elif grep -q 'data="NO_ROUTE' "$BODY";       then bad "এই ক্লায়েন্টের active outbound route/gateway নেই"
    elif ! grep -q 'sofia/gateway/' "$BODY";     then bad "PHP থেকে dialplan আসেনি (HTTP $CODE), PHP-র লগ দেখুন"
    elif ! grep -q 'module_exists(mod_bcg729)' "$BODY"; then bad "ওয়েব সার্ভারে পুরোনো Inbound-Outbound.php চলছে, নতুনটি আপলোড করুন"
    else ok "PHP dialplan ঠিক আছে: $(grep -o 'sofia/gateway/[^"]*' "$BODY" | head -1)"; fi
    if awk "BEGIN{exit !($TOTAL > 2)}"; then
        warn "PHP ধীর: মোট ${TOTAL}s (DNS ${DNS}s)। DNS বেশি হলে --fix-dns দিয়ে চালান"
    else
        ok "PHP-র সময়: ${TOTAL}s"
    fi
else
    bad "$BASE_URL-এ সংযোগ হয়নি"
fi
GW=$(grep -o 'sofia/gateway/[^/"]*' "$BODY" | head -1 | cut -d/ -f3 || true)
rm -f "$BODY"
if [ -n "$GW" ]; then
    STATE=$(fs "sofia status gateway $GW" | awk '$1=="State"{print $2}' || true)
    case "$STATE" in
        REGED|NOREG) ok "gateway $GW: $STATE" ;;
        *)           bad "gateway $GW রেজিস্টার্ড নয় (${STATE:-পাওয়া যায়নি})" ;;
    esac
fi

echo
if [ "$FAILS" -gt 0 ]; then echo "$FAILS টি সমস্যা আছে, উপরের [FAIL] লাইন দেখুন।"; exit 1; fi
echo "সব ঠিক আছে। এখন আসল কল দিয়ে দুই দিকের শব্দ পরীক্ষা করুন।"
