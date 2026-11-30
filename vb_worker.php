<?php
/**
 * vb_worker.php — Voice Broadcasting ডায়ালার (FreeSWITCH ESL, কোনো PHP এক্সটেনশন লাগে না)
 *
 * এটি FreeSWITCH সার্ভারে চলবে (php-cli + php-mysql লাগবে)।
 * চালু করুন (cron প্রতি মিনিটে — ভেতরে লক আছে, ডাবল রান হবে না):
 *   * * * * * php /opt/vb/vb_worker.php >> /opt/vb/vb_worker.log 2>&1
 */
if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
set_time_limit(0);

/* ============================ কনফিগ ============================ */
const ESL_HOST = '127.0.0.1';
const ESL_PORT = 8021;
const ESL_PASS = 'ClueCon';          // event_socket.conf.xml এর password

// ওয়ার্কার FreeSWITCH সার্ভারে চলে, ডাটাবেজ cPanel সার্ভারে — তাই cPanel সার্ভারের IP বসান
const DB_HOST = '103.163.246.205';   // cPanel সার্ভার (ডাটাবেজ ওখানে)
const DB_PORT = 3306;
const DB_NAME = 'register_pbx';
const DB_USER = 'register_pbx';
const DB_PASS = 'register_pbx';
const DB_TZ   = '+06:00';
const DB_DSN  = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';

const DOMAIN = '103.163.246.196';

// অডিও cPanel সাইটে থাকে (প্যানেল আপলোড করে); ওয়ার্কার ডাউনলোড করে FreeSWITCH সার্ভারে রাখে
const VB_AUDIO_BASE_URL  = 'https://YOUR-DOMAIN/vb_audio';   // vb_panel.php এর AUDIO_BASE_URL এর সাথে হুবহু এক
const VB_AUDIO_LOCAL_DIR = '/usr/local/freeswitch/vb_audio';

const ORIGINATE_TIMEOUT      = 30;   // সেকেন্ড (রিং করার সর্বোচ্চ সময়)
const MAX_ORIGINATE_PER_TICK = 3;    // প্রতি সেকেন্ডে সর্বোচ্চ নতুন কল (CPS সুরক্ষা)
const PRESS1_WAIT_MS         = 8000; // মেসেজের পর ১ চাপার জন্য অপেক্ষা

// বিলিং (প্রথমে বন্ধ রাখুন; রেট প্রতি মিনিটে)
const BILLING_ENABLED = false;
const RATE_PER_MIN    = 0.50;
const BILL_STEP       = 6;           // সেকেন্ড ধরে রাউন্ড-আপ

/* ============================ লক ============================ */
$lock = fopen('/tmp/vb_worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // আরেকটা ওয়ার্কার চলছে
}

function logm(string $m): void
{
    echo date('Y-m-d H:i:s') . ' | ' . $m . "\n";
}

/* ============================ ESL ক্লায়েন্ট ============================ */
class Esl
{
    private $fp = null;
    private $buf = '';

    public function connect(): bool
    {
        $this->close();
        $this->buf = '';
        $this->fp = @stream_socket_client('tcp://' . ESL_HOST . ':' . ESL_PORT, $en, $es, 5);
        if (!$this->fp) {
            return false;
        }
        $f = $this->wait(5);
        if (!$f || ($f['h']['Content-Type'] ?? '') !== 'auth/request') {
            return false;
        }
        $this->send('auth ' . ESL_PASS);
        $f = $this->wait(5);
        return $f && strpos($f['h']['Reply-Text'] ?? '', '+OK') === 0;
    }

    public function send(string $cmd): bool
    {
        return $this->fp && @fwrite($this->fp, $cmd . "\n\n") !== false;
    }

    public function alive(): bool
    {
        return $this->fp && !feof($this->fp);
    }

    public function pump(float $timeout = 0.5): void
    {
        if (!$this->fp) {
            return;
        }
        $r = [$this->fp];
        $w = $e = null;
        $n = @stream_select($r, $w, $e, 0, (int)($timeout * 1000000));
        if ($n > 0) {
            $d = fread($this->fp, 8192);
            if ($d === '' || $d === false) {
                if (feof($this->fp)) {
                    $this->close();
                }
            } else {
                $this->buf .= $d;
            }
        }
    }

    public function next(): ?array
    {
        $p = strpos($this->buf, "\n\n");
        if ($p === false) {
            return null;
        }
        $h = self::parse(substr($this->buf, 0, $p), false);
        $len = (int)($h['Content-Length'] ?? 0);
        if (strlen($this->buf) < $p + 2 + $len) {
            return null;
        }
        $body = substr($this->buf, $p + 2, $len);
        $this->buf = substr($this->buf, $p + 2 + $len);
        return ['h' => $h, 'b' => $body];
    }

    public function wait(float $sec): ?array
    {
        $t = microtime(true) + $sec;
        while (microtime(true) < $t) {
            if ($f = $this->next()) {
                return $f;
            }
            if (!$this->fp) {
                return null;
            }
            $this->pump(0.2);
        }
        return null;
    }

    public static function parse(string $txt, bool $decode): array
    {
        $h = [];
        foreach (explode("\n", $txt) as $l) {
            $p = strpos($l, ': ');
            if ($p !== false) {
                $v = substr($l, $p + 2);
                $h[substr($l, 0, $p)] = $decode ? rawurldecode($v) : $v;
            }
        }
        return $h;
    }

    public function close(): void
    {
        if ($this->fp) {
            @fclose($this->fp);
        }
        $this->fp = null;
    }
}

/* ============================ DB ============================ */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        try {
            $pdo->query('SELECT 1');
            return $pdo;
        } catch (\Throwable $e) {
            $pdo = null;
        }
    }
    $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 5,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . DB_TZ . "'",
    ]);
    return $pdo;
}

/* ============================ হেল্পার ============================ */
function transferDial(string $to, string $gw): ?string
{
    $to = trim($to);
    if ($to === '') {
        return null;
    }
    if (strpos($to, '/') !== false) {
        return preg_match('/^[A-Za-z0-9_.@\/\-]+$/', $to) ? $to : null;
    }
    if (preg_match('/^\d{2,6}$/', $to)) {
        return 'user/' . $to . '@' . DOMAIN;
    }
    if (preg_match('/^\+?\d{6,15}$/', $to)) {
        return 'sofia/gateway/' . $gw . '/' . ltrim($to, '+');
    }
    return null;
}

/**
 * অডিও: URL হলে (cPanel সার্ভার থেকে) একবার নামিয়ে FreeSWITCH সার্ভারের লোকাল ফোল্ডারে রাখে।
 * লোকাল পাথ হলে সেটাই ব্যবহার করে। ব্যর্থ হলে '' ফেরত দেয়।
 */
function resolveAudio(string $src): string
{
    static $failed = [];
    $src = trim($src);

    if (preg_match('#^https?://[A-Za-z0-9._:/\-]+$#', $src)) {
        if (isset($failed[$src]) && time() - $failed[$src] < 60) {
            return ''; // ব্যর্থ হলে ৬০ সেকেন্ড আবার চেষ্টা নয়
        }
        $dir = '/usr/local/freeswitch/vb_audio';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $local = $dir . '/cache_' . md5($src) . '.wav';
        if (!is_file($local) || filesize($local) < 100) {
            $ctx = stream_context_create(['http' => ['timeout' => 20], 'ssl' => ['verify_peer' => true]]);
            $data = @file_get_contents($src, false, $ctx);
            if ($data === false || strlen($data) < 100) {
                logm("Audio download failed: {$src}");
                $failed[$src] = time();
                return '';
            }
            file_put_contents($local, $data);
            @chmod($local, 0644);
            logm("Audio downloaded: {$src} -> {$local}");
        }
        return $local;
    }

    return (preg_match('/^[A-Za-z0-9_\/.\-]+$/', $src) && is_file($src)) ? $src : '';
}

function finishCall(array $c, string $uuid, array $h): void
{
    $billsec = (int)($h['variable_billsec'] ?? 0);
    $dur     = (int)($h['variable_duration'] ?? 0);
    $cause   = (string)($h['Hangup-Cause'] ?? '');

    if ($c['answered'] || $billsec > 0) {
        $status = 'answered';
    } elseif ($cause === 'USER_BUSY') {
        $status = 'busy';
    } elseif (in_array($cause, ['NO_ANSWER', 'NO_USER_RESPONSE', 'ORIGINATOR_CANCEL', 'RECOVERY_ON_TIMER_EXPIRE'], true)) {
        $status = 'no_answer';
    } else {
        $status = 'failed';
    }

    // রিট্রাই বাকি থাকলে আবার pending (retry_delay পার হলে ডায়াল হবে)
    if ($status !== 'answered' && $c['attempts'] < 1 + $c['retry']) {
        $status = 'pending';
    }

    $cost = 0.0;
    if (BILLING_ENABLED && $billsec > 0) {
        $cost = round(ceil($billsec / BILL_STEP) * BILL_STEP / 60 * RATE_PER_MIN, 4);
    }

    $st = db()->prepare("UPDATE vb_contacts SET status=?, duration=?, billsec=?, dtmf=?, hangup_cause=?, cost=? WHERE id=?");
    $st->execute([$status, $dur, $billsec, substr($c['dtmf'], 0, 10), $cause, $cost, $c['cid']]);

    if ($cost > 0) {
        db()->prepare("UPDATE users SET balance = balance - ? WHERE id = ?")->execute([$cost, $c['uid']]);
    }
    logm("END uuid={$uuid} contact={$c['cid']} status={$status} billsec={$billsec} cause={$cause} dtmf={$c['dtmf']}");
}

/** অডিও URL থেকে ডাউনলোড করে FreeSWITCH সার্ভারের লোকাল ফাইলে রাখে (ক্যাশ করা) */
function fetchAudio(string $url): string
{
    static $failedAt = [];
    if (strpos($url, VB_AUDIO_BASE_URL . '/') !== 0) {
        return '';
    }
    $local = VB_AUDIO_LOCAL_DIR . '/' . sha1($url) . '.wav';
    if (is_file($local) && filesize($local) > 44) {
        return $local;
    }
    if (isset($failedAt[$url]) && time() - $failedAt[$url] < 60) {
        return '';
    }
    if (!is_dir(VB_AUDIO_LOCAL_DIR)) {
        @mkdir(VB_AUDIO_LOCAL_DIR, 0777, true);
    }
    $ctx  = stream_context_create(['http' => ['timeout' => 20]]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false || strlen($data) < 100 || substr($data, 0, 4) !== 'RIFF') {
        $failedAt[$url] = time();
        logm("Audio download failed: {$url}");
        return '';
    }
    file_put_contents($local, $data);
    @chmod($local, 0644);
    return $local;
}

function dialTick(Esl $esl, array &$active): void
{
    $pdo = db();
    $camps = $pdo->query("
        SELECT k.*, u.balance, u.vb_daily_limit,
          ( (k.call_start_time <= k.call_end_time AND TIME(NOW()) BETWEEN k.call_start_time AND k.call_end_time)
            OR (k.call_start_time > k.call_end_time AND (TIME(NOW()) >= k.call_start_time OR TIME(NOW()) <= k.call_end_time)) ) AS in_window
        FROM vb_campaigns k
        JOIN users u ON u.id = k.user_id
        WHERE k.status = 'running' AND u.vb_enabled = 1
    ")->fetchAll();

    foreach ($camps as $k) {
        $kid = (int)$k['id'];
        $cnt = 0;
        foreach ($active as $a) {
            if ($a['kid'] === $kid) {
                $cnt++;
            }
        }

        if (BILLING_ENABLED && (float)$k['balance'] <= 0) {
            $pdo->prepare("UPDATE vb_campaigns SET status='paused' WHERE id=?")->execute([$kid]);
            logm("Campaign {$kid} paused: balance শেষ");
            continue;
        }

        $fetched = 0;
        if ($k['in_window']) {
            $gw    = (string)$k['gateway_name'];
            $audio = (string)$k['audio_file'];
            if (preg_match('#^https?://#i', $audio)) {
                $audio = fetchAudio($audio);
            }
            $cli   = preg_replace('/[^0-9+]/', '', (string)$k['caller_id']);

            if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $gw)
                || !preg_match('/^[A-Za-z0-9_\/.\-]+$/', $audio)
                || !is_file($audio)) {
                logm("Campaign {$kid} skipped: gateway বা audio ফাইল সমস্যা ({$audio})");
                continue;
            }

            $slots = min((int)$k['max_channels'] - $cnt, MAX_ORIGINATE_PER_TICK);

            // দৈনিক লিমিট
            $q = $pdo->prepare("SELECT COUNT(*) FROM vb_contacts c JOIN vb_campaigns kk ON kk.id = c.campaign_id
                                WHERE kk.user_id = ? AND c.last_attempt_at >= CURDATE()");
            $q->execute([$k['user_id']]);
            $slots = min($slots, (int)$k['vb_daily_limit'] - (int)$q->fetchColumn());

            if ($slots > 0) {
                $sql = sprintf(
                    "SELECT * FROM vb_contacts
                     WHERE campaign_id = %d AND status = 'pending' AND attempts < %d
                       AND (last_attempt_at IS NULL OR last_attempt_at <= NOW() - INTERVAL %d MINUTE)
                     ORDER BY id LIMIT %d",
                    $kid, 1 + (int)$k['retry_count'], (int)$k['retry_delay_min'], $slots
                );
                foreach ($pdo->query($sql)->fetchAll() as $c) {
                    $fetched++;

                    // DNC
                    $d = $pdo->prepare("SELECT 1 FROM vb_dnc WHERE user_id = ? AND number = ?");
                    $d->execute([$k['user_id'], $c['number']]);
                    if ($d->fetchColumn()) {
                        $pdo->prepare("UPDATE vb_contacts SET status='dnc' WHERE id=?")->execute([$c['id']]);
                        continue;
                    }

                    $num = preg_replace('/[^0-9]/', '', (string)$c['number']);
                    if ($num === '') {
                        $pdo->prepare("UPDATE vb_contacts SET status='failed' WHERE id=?")->execute([$c['id']]);
                        continue;
                    }

                    $uuid = bin2hex(random_bytes(4)) . '-' . bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(2))
                          . '-' . bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(6));

                    // ক্লেইম — আরেকজন নিয়ে ফেললে rowCount ০ হবে
                    $cl = $pdo->prepare("UPDATE vb_contacts SET status='calling', attempts=attempts+1, last_attempt_at=NOW(), call_uuid=? WHERE id=? AND status='pending'");
                    $cl->execute([$uuid, $c['id']]);
                    if ($cl->rowCount() !== 1) {
                        continue;
                    }

                    $vars = '{origination_uuid=' . $uuid
                          . ',vb_contact_id=' . $c['id'] . ',vb_campaign_id=' . $kid
                          . ($cli !== '' ? ',origination_caller_id_number=' . $cli . ',origination_caller_id_name=' . $cli : '')
                          . ',ignore_early_media=true,originate_timeout=' . ORIGINATE_TIMEOUT . '}';

                    $apps = $k['press1_enabled']
                        ? "playback:{$audio},sleep:" . PRESS1_WAIT_MS . ",hangup"
                        : "playback:{$audio},hangup";

                    $esl->send("bgapi originate {$vars}sofia/gateway/{$gw}/{$num} '{$apps}' inline");

                    $active[$uuid] = [
                        'cid' => (int)$c['id'], 'kid' => $kid, 'uid' => (int)$k['user_id'],
                        'attempts' => (int)$c['attempts'] + 1, 'retry' => (int)$k['retry_count'],
                        'press1' => (bool)$k['press1_enabled'], 'xfer' => (string)$k['transfer_to'], 'gw' => $gw,
                        'answered' => false, 'dtmf' => '', 'xferred' => false,
                    ];
                    logm("DIAL campaign={$kid} contact={$c['id']} number={$num} uuid={$uuid}");
                }
            }
        }

        // কাজ শেষ হলে ক্যাম্পেইন done
        if ($cnt === 0 && $fetched === 0) {
            $r = $pdo->prepare("SELECT COUNT(*) FROM vb_contacts WHERE campaign_id = ? AND status IN ('pending','calling')");
            $r->execute([$kid]);
            if ((int)$r->fetchColumn() === 0) {
                $pdo->prepare("UPDATE vb_campaigns SET status='done' WHERE id=?")->execute([$kid]);
                logm("Campaign {$kid} done");
            }
        }
    }
}

function cleanupStale(array $active): void
{
    $sql = "UPDATE vb_contacts c JOIN vb_campaigns k ON k.id = c.campaign_id
            SET c.status = IF(c.attempts < 1 + k.retry_count, 'pending', 'failed')
            WHERE c.status = 'calling' AND c.last_attempt_at < NOW() - INTERVAL 20 MINUTE";
    if ($active) {
        $in = implode(',', array_map(fn($u) => db()->quote($u), array_keys($active)));
        $sql .= " AND c.call_uuid NOT IN ({$in})";
    }
    db()->exec($sql);
}

/* ============================ মেইন লুপ ============================ */
logm('Worker start');

// রিস্টার্টের পর আটকে থাকা 'calling' গুলো ছেড়ে দিন
db()->exec("UPDATE vb_contacts c JOIN vb_campaigns k ON k.id = c.campaign_id
            SET c.status = IF(c.attempts < 1 + k.retry_count, 'pending', 'failed')
            WHERE c.status = 'calling'");

$esl = new Esl();
$active = [];
$lastTick = 0.0;
$lastClean = time();

while (true) {
    if (!$esl->alive()) {
        logm('ESL connecting...');
        if (!$esl->connect()) {
            logm('ESL connect failed, retry in 5s');
            sleep(5);
            continue;
        }
        $esl->send('event plain CHANNEL_ANSWER CHANNEL_HANGUP_COMPLETE DTMF');
        logm('ESL connected');
    }

    $esl->pump(0.5);

    while ($f = $esl->next()) {
        if (($f['h']['Content-Type'] ?? '') !== 'text/event-plain') {
            continue;
        }
        $ev   = Esl::parse($f['b'], true);
        $name = $ev['Event-Name'] ?? '';
        $uuid = $ev['Unique-ID'] ?? '';
        if (!isset($active[$uuid])) {
            continue;
        }

        try {
            if ($name === 'CHANNEL_ANSWER') {
                $active[$uuid]['answered'] = true;
                db()->prepare("UPDATE vb_contacts SET status='answered' WHERE id=?")->execute([$active[$uuid]['cid']]);

            } elseif ($name === 'DTMF') {
                $digit = (string)($ev['DTMF-Digit'] ?? '');
                $active[$uuid]['dtmf'] .= $digit;
                $a = $active[$uuid];
                if ($digit === '1' && $a['press1'] && !$a['xferred']) {
                    $dial = transferDial($a['xfer'], $a['gw']);
                    if ($dial) {
                        $active[$uuid]['xferred'] = true;
                        $esl->send("bgapi uuid_transfer {$uuid} 'bridge:{$dial}' inline");
                        logm("TRANSFER uuid={$uuid} -> {$dial}");
                    }
                }

            } elseif ($name === 'CHANNEL_HANGUP_COMPLETE') {
                finishCall($active[$uuid], $uuid, $ev);
                unset($active[$uuid]);
            }
        } catch (\Throwable $e) {
            logm('Event error: ' . $e->getMessage());
        }
    }

    if (microtime(true) - $lastTick >= 1.0) {
        $lastTick = microtime(true);
        try {
            if ($esl->alive()) {
                dialTick($esl, $active);
            }
            if (time() - $lastClean >= 300) {
                $lastClean = time();
                cleanupStale($active);
            }
        } catch (\Throwable $e) {
            logm('Tick error: ' . $e->getMessage());
        }
    }
}
