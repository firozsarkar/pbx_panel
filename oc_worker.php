<?php
/**
 * oc_worker.php: Order Call à¦¡à¦¾à¦¯à¦¼à¦¾à¦²à¦¾à¦° (sip server-à¦ systemd à¦¦à¦¿à¦¯à¦¼à§‡ à¦¸à¦¬à¦¸à¦®à¦¯à¦¼ à¦šà¦²à§‡)
 *
 * Panel à¦¥à§‡à¦•à§‡ à¦•à¦² à¦¨à§‡à¦¯à¦¼, FreeSWITCH à¦¦à¦¿à¦¯à¦¼à§‡ à¦•à¦² à¦•à¦°à§‡, à¦—à§à¦°à¦¾à¦¹à¦•à§‡à¦° à¦šà¦¾à¦ªà¦¾ à¦¨à¦®à§à¦¬à¦° à¦§à¦°à§‡ à¦«à¦² panel-à¦ à¦ªà¦¾à¦ à¦¾à¦¯à¦¼à¥¤
 *   1 = accept, 2 = cancel, 0 = extension / ring group
 * à¦¸à§‡à¦Ÿà¦¿à¦‚: /etc/oc_worker.json (oc_setup.sh à¦¤à§ˆà¦°à¦¿ à¦•à¦°à§‡)à¥¤ à¦¡à¦¾à¦Ÿà¦¾à¦¬à§‡à¦¸à§‡à¦° password à¦à¦–à¦¾à¦¨à§‡ à¦²à¦¾à¦—à§‡ à¦¨à¦¾à¥¤
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
set_time_limit(0);

const MAX_CALLS   = 20;   // à¦à¦•à¦¸à¦¾à¦¥à§‡ à¦¸à¦°à§à¦¬à§‹à¦šà§à¦š à¦•à¦²
const RING_SEC    = 40;   // à¦—à§à¦°à¦¾à¦¹à¦•à§‡à¦° à¦«à§‹à¦¨à§‡ à¦¸à¦°à§à¦¬à§‹à¦šà§à¦š à¦°à¦¿à¦‚
const AGENT_SEC   = 30;   // à¦à¦•à§à¦¸à¦Ÿà§‡à¦¨à¦¶à¦¨à§‡ à¦¸à¦°à§à¦¬à§‹à¦šà§à¦š à¦°à¦¿à¦‚
const INPUT_MS    = 6000; // à¦®à§‡à¦¸à§‡à¦œà§‡à¦° à¦ªà¦° à¦¨à¦®à§à¦¬à¦° à¦šà¦¾à¦ªà¦¾à¦° à¦œà¦¨à§à¦¯ à¦…à¦ªà§‡à¦•à§à¦·à¦¾
const MENU_PLAYS  = 2;    // à¦®à§‡à¦¸à§‡à¦œ à¦•à¦¯à¦¼à¦¬à¦¾à¦° à¦¶à§‹à¦¨à¦¾à¦¨à§‹ à¦¹à¦¬à§‡
const POLL_SEC    = 1.0; // à¦à¦¤ à¦¸à§‡à¦•à§‡à¦¨à§à¦¡ à¦ªà¦°à¦ªà¦° à¦¨à¦¤à§à¦¨ à¦…à¦°à§à¦¡à¦¾à¦° à¦¦à§‡à¦–à¦¾ à¦¹à¦¯à¦¼

$cfg = json_decode((string)@file_get_contents(getenv('OC_CONFIG') ?: '/etc/oc_worker.json'), true);
if (!is_array($cfg) || empty($cfg['url']) || empty($cfg['token'])) {
    fwrite(STDERR, "config missing or unreadable\n");
    exit(1);
}
$dir      = rtrim((string)($cfg['dir'] ?? '/var/lib/oc_worker'), '/');
$voiceDir = rtrim((string)($cfg['voice_dir'] ?? '/usr/share/freeswitch/sounds/en/us/callie'), '/'); // upload_api.php à¦à¦–à¦¾à¦¨à§‡ à¦°à¦¾à¦–à§‡

function logm(string $m): void
{
    echo date('Y-m-d H:i:s') . ' ' . $m . "\n";
}

final class Esl
{
    private $fp = null;
    private string $buf = '';

    public function connect(string $host, int $port, string $pass): bool
    {
        $this->close();
        $this->fp = @stream_socket_client("tcp://{$host}:{$port}", $en, $es, 5) ?: null;
        if (!$this->fp) {
            return false;
        }
        stream_set_blocking($this->fp, false);
        if (($this->wait(5)['h']['Content-Type'] ?? '') !== 'auth/request') {
            return false;
        }
        $this->send('auth ' . $pass);
        return str_starts_with($this->wait(5)['h']['Reply-Text'] ?? '', '+OK');
    }

    public function send(string $cmd): void
    {
        $data = $cmd . "\n\n";
        while ($this->fp && $data !== '') {
            $n = @fwrite($this->fp, $data);
            if ($n === false) {
                $this->close();
                return;
            }
            $data = substr($data, $n);
            if ($data !== '') {
                usleep(5000);
            }
        }
    }

    public function api(string $cmd): string
    {
        $this->send('api ' . $cmd);
        $keep = [];
        $out  = '';
        for ($end = microtime(true) + 5; microtime(true) < $end;) {
            $f = $this->wait(1);
            if ($f === null) {
                continue;
            }
            if (($f['h']['Content-Type'] ?? '') === 'api/response') {
                $out = trim($f['b']);
                break;
            }
            $keep[] = $f;
        }
        $this->held = array_merge($this->held, $keep);
        return $out;
    }

    private array $held = [];

    public function alive(): bool
    {
        return $this->fp !== null && !feof($this->fp);
    }

    public function pump(float $sec): void
    {
        if (!$this->fp) {
            usleep((int)($sec * 1e6));
            return;
        }
        $r = [$this->fp];
        $w = $e = null;
        if (@stream_select($r, $w, $e, 0, (int)($sec * 1e6)) > 0) {
            $d = fread($this->fp, 65536);
            if (($d === '' || $d === false) && feof($this->fp)) {
                $this->close();
            } else {
                $this->buf .= (string)$d;
            }
        }
    }

    public function next(): ?array
    {
        if ($this->held) {
            return array_shift($this->held);
        }
        $p = strpos($this->buf, "\n\n");
        if ($p === false) {
            return null;
        }
        $h   = self::parse(substr($this->buf, 0, $p));
        $len = (int)($h['Content-Length'] ?? 0);
        if (strlen($this->buf) < $p + 2 + $len) {
            return null;
        }
        $body      = substr($this->buf, $p + 2, $len);
        $this->buf = substr($this->buf, $p + 2 + $len);
        return ['h' => $h, 'b' => $body];
    }

    private function wait(float $sec): ?array
    {
        for ($end = microtime(true) + $sec; microtime(true) < $end && $this->fp;) {
            $p = $this->held;
            $this->held = [];
            $f = $this->next();
            $this->held = $p;
            if ($f) {
                return $f;
            }
            $this->pump(0.1);
        }
        return null;
    }

    public static function parse(string $txt): array
    {
        $h = [];
        foreach (explode("\n", $txt) as $l) {
            $p = strpos($l, ': ');
            if ($p !== false) {
                $h[substr($l, 0, $p)] = rawurldecode(substr($l, $p + 2));
            }
        }
        return $h;
    }

    public function close(): void
    {
        if ($this->fp) {
            @fclose($this->fp);
        }
        $this->fp  = null;
        $this->buf = '';
    }
}

// Panel-à¦à¦° à¦¸à¦¾à¦¥à§‡ à¦•à¦¥à¦¾: à¦…à¦ªà§‡à¦•à§à¦·à¦¾ à¦•à¦°à§‡ à¦†à¦Ÿà¦•à§‡ à¦¥à¦¾à¦•à§‡ à¦¨à¦¾, à¦¤à¦¾à¦‡ à¦•à§‡à¦‰ à¦¨à¦®à§à¦¬à¦° à¦šà¦¾à¦ªà¦²à§‡ à¦¸à¦¾à¦¥à§‡ à¦¸à¦¾à¦¥à§‡ à¦•à¦¾à¦œ à¦¹à¦¯à¦¼
final class Panel
{
    private \CurlMultiHandle $mh;
    private ?\CurlHandle $ch = null;

    public function __construct(private array $cfg)
    {
        $this->mh = curl_multi_init();
    }

    public function busy(): bool
    {
        return $this->ch !== null;
    }

    private function handle(string $query): \CurlHandle
    {
        $ch = curl_init($this->cfg['url'] . $query);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Worker-Token: ' . $this->cfg['token']],
        ]);
        return $ch;
    }

    public function start(array $data): void
    {
        $this->ch = $this->handle('');
        curl_setopt($this->ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_multi_add_handle($this->mh, $this->ch);
    }

    /** null = à¦à¦–à¦¨à§‹ à¦šà¦²à¦›à§‡, false = à¦¬à§à¦¯à¦°à§à¦¥, array = à¦‰à¦¤à§à¦¤à¦° */
    public function result(): array|false|null
    {
        curl_multi_exec($this->mh, $run);
        if ($run > 0 || !$this->ch) {
            return null;
        }
        $code = (int)curl_getinfo($this->ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($this->ch);
        $res  = json_decode((string)curl_multi_getcontent($this->ch), true);
        curl_multi_remove_handle($this->mh, $this->ch);
        $this->ch = null;
        if ($code !== 200 || !is_array($res) || empty($res['ok'])) {
            logm("PANEL error HTTP {$code} {$err}");
            return false;
        }
        return $res;
    }
}

// FreeSWITCH inline dialplan: app:data à¦†à¦²à¦¾à¦¦à¦¾ à¦•à¦°à¦¤à§‡ ^, à¦•à¦¾à¦°à¦£ bridge-à¦ comma à¦¥à¦¾à¦•à§‡
function inline(array $apps): string
{
    return "'m:^:" . implode('^', $apps) . "' inline";
}

function dial(Esl $esl, array $j, string $voiceDir, array &$active, array &$events): void
{
    $uuid = (string)($j['uuid'] ?? '');
    $gw   = (string)($j['gateway'] ?? '');
    $num  = (string)($j['number'] ?? '');
    $cid  = preg_replace('/[^0-9+]/', '', (string)($j['caller_id'] ?? ''));
    if (!preg_match('/^[a-f0-9-]{36}$/', $uuid)) {
        return;
    }
    $files = [];
    foreach ((array)($j['audio'] ?? []) as $k => $name) {
        $path = $voiceDir . '/' . $name;
        if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*\.wav$/i', (string)$name) || !is_readable($path)) {
            logm("VOICE file missing: {$name}");
            continue;
        }
        $files[$k] = $path;
    }
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $gw) || !preg_match('/^\+?\d{9,15}$/', $num) || empty($files['menu'])) {
        logm("SKIP {$uuid}: gateway, number or audio problem");
        $events[] = ['uuid' => $uuid, 'type' => 'end', 'cause' => empty($files['menu']) ? 'VOICE_FILE_MISSING' : 'SETUP_ERROR'];
        return;
    }
    $apps = ['sleep:700'];
    for ($i = 0; $i < MENU_PLAYS; $i++) {
        array_push($apps, 'playback:' . $files['menu'], 'sleep:' . INPUT_MS);
    }
    $apps[] = 'hangup:NORMAL_CLEARING';
    $vars   = "origination_uuid={$uuid},ignore_early_media=true,originate_timeout=" . RING_SEC
        . ($cid !== '' ? ",origination_caller_id_number={$cid},origination_caller_id_name={$cid}" : '');
    $esl->send("bgapi originate {{$vars}}sofia/gateway/{$gw}/{$num} " . inline($apps) . "\nJob-UUID: {$uuid}");
    $active[$uuid] = $j + ['files' => $files, 'pressed' => '', 'bridged' => false];
    logm("DIAL {$uuid} {$num} via {$gw}");
}

function pressed(Esl $esl, array &$c, string $uuid, string $digit): void
{
    $play = static fn(string $k): array => empty($c['files'][$k]) ? [] : ['playback:' . $c['files'][$k]];
    $c['pressed'] = $digit;
    if ($digit !== '0') {
        $apps = [...$play($digit === '1' ? 'accepted' : 'cancelled'), 'sleep:300', 'hangup:NORMAL_CLEARING'];
    } else {
        $phone = ltrim((string)$c['number'], '+');
        $apps  = [
            'set:effective_caller_id_number=' . $phone, 'set:effective_caller_id_name=Order ' . $phone,
            'set:hangup_after_bridge=true', 'set:continue_on_fail=true', 'set:call_timeout=' . AGENT_SEC,
            'set:transfer_ringback=%(2000,4000,440,480)', ...$play('connecting'),
        ];
        $to = array_filter((array)($c['forward'] ?? []), static fn($d): bool => preg_match('#^user/\d{2,15}@[A-Za-z0-9.-]+$#', (string)$d) === 1);
        if (preg_match('/^\d{2,8}$/', (string)($c['ring_group'] ?? ''))) {
            $apps[] = 'transfer:' . $c['ring_group'] . ' XML default';
        } else {
            array_push($apps, 'bridge:' . implode(',', $to), ...$play('busy'));
            $apps[] = 'hangup:NORMAL_CLEARING';
        }
    }
    $esl->send("bgapi uuid_transfer {$uuid} " . inline($apps));
}

/* ---------------- à¦®à§‚à¦² à¦²à§à¦ª ---------------- */
$esl       = new Esl();
$panel     = new Panel($cfg);
$active    = [];
$queueFile = $dir . '/events.json';
$events    = json_decode((string)@file_get_contents($queueFile), true) ?: []; // panel-à¦ à¦¨à¦¾ à¦ªà§Œà¦à¦›à¦¾à¦¨à§‹ à¦–à¦¬à¦°
$sending   = 0;
$jobs      = [];
$lastPoll  = $lastDial = 0.0;
$saved     = $events;
$pollGap   = POLL_SEC;
$stop      = false;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
}
logm('Worker start');

while (!$stop || $active || $jobs) {
    if (!$esl->alive()) {
        if (!$esl->connect((string)($cfg['esl_host'] ?? '127.0.0.1'), (int)($cfg['esl_port'] ?? 8021), (string)($cfg['esl_pass'] ?? 'ClueCon'))) {
            logm('ESL connect failed, retry in 5s');
            $esl->close();
            sleep(5);
            continue;
        }
        $esl->send('event plain CHANNEL_ANSWER CHANNEL_BRIDGE CHANNEL_HANGUP_COMPLETE DTMF BACKGROUND_JOB');
        logm('ESL connected');
        foreach (array_keys($active) as $u) { // à¦¸à¦‚à¦¯à§‹à¦— à¦›à¦¿à¦² à¦¨à¦¾, à¦¤à¦–à¦¨ à¦¶à§‡à¦· à¦¹à¦“à¦¯à¦¼à¦¾ à¦•à¦²
            if ($esl->api("uuid_exists {$u}") === 'false') {
                $events[] = ['uuid' => $u, 'type' => 'end', 'cause' => 'LOST'];
                unset($active[$u]);
            }
        }
    }

    $esl->pump(0.1);
    while ($f = $esl->next()) {
        if (($f['h']['Content-Type'] ?? '') !== 'text/event-plain') {
            continue;
        }
        [$head, $body] = explode("\n\n", $f['b'], 2) + [1 => ''];
        $ev   = Esl::parse($head);
        $name = $ev['Event-Name'] ?? '';
        $uuid = $name === 'BACKGROUND_JOB' ? ($ev['Job-UUID'] ?? '') : ($ev['Unique-ID'] ?? '');
        if (!isset($active[$uuid])) {
            continue;
        }
        $end = null;
        if ($name === 'CHANNEL_ANSWER') {
            $events[] = ['uuid' => $uuid, 'type' => 'answered'];
        } elseif ($name === 'DTMF') {
            $d = (string)($ev['DTMF-Digit'] ?? '');
            if ($active[$uuid]['pressed'] === '' && in_array($d, ['0', '1', '2'], true)) {
                pressed($esl, $active[$uuid], $uuid, $d);
                $events[] = ['uuid' => $uuid, 'type' => 'digit', 'digit' => $d];
                logm("PRESS {$uuid} {$d}");
            }
        } elseif ($name === 'CHANNEL_BRIDGE') {
            if ($active[$uuid]['pressed'] === '0' && !$active[$uuid]['bridged']) {
                $active[$uuid]['bridged'] = true;
                $events[] = ['uuid' => $uuid, 'type' => 'agent'];
            }
        } elseif ($name === 'CHANNEL_HANGUP_COMPLETE') {
            $end = ['cause' => (string)($ev['Hangup-Cause'] ?? ''), 'billsec' => (int)($ev['variable_billsec'] ?? 0)];
        } elseif ($name === 'BACKGROUND_JOB' && preg_match('/^-ERR\s+(\S+)/', trim($body), $m)) {
            $end = ['cause' => $m[1], 'billsec' => 0]; // à¦•à¦² à¦¶à§à¦°à§à¦‡ à¦¹à¦¯à¦¼à¦¨à¦¿, à¦¯à§‡à¦®à¦¨ gateway à¦¬à¦¨à§à¦§
        }
        if ($end !== null) {
            $events[] = ['uuid' => $uuid, 'type' => 'end'] + $end;
            unset($active[$uuid]);
            logm("END {$uuid} {$end['cause']} {$end['billsec']}s");
        }
    }

    if ($panel->busy()) {
        $res = $panel->result();
        if (is_array($res)) {
            array_splice($events, 0, $sending);
            $pollGap = POLL_SEC;
            foreach ((array)($res['jobs'] ?? []) as $j) {
                $jobs[] = $j;
            }
        } elseif ($res === false) {
            $pollGap = min(30.0, $pollGap * 2);
        }
    } elseif (microtime(true) - $lastPoll >= (count($events) > 0 && $pollGap === POLL_SEC ? 0.2 : $pollGap)) {
        $lastPoll = microtime(true);
        $sending  = min(200, count($events));
        $panel->start([
            'events' => array_slice($events, 0, $sending),
            'active' => array_merge(array_keys($active), array_column($jobs, 'uuid')),
            'free'   => $stop ? 0 : max(0, MAX_CALLS - count($active) - count($jobs)),
            'note'   => 'calls ' . count($active),
        ]);
    }

    if ($jobs && microtime(true) - $lastDial >= 0.35) { // à¦¸à§‡à¦•à§‡à¦¨à§à¦¡à§‡ à¦¸à¦°à§à¦¬à§‹à¦šà§à¦š à§©à¦Ÿà¦¾ à¦¨à¦¤à§à¦¨ à¦•à¦²
        $lastDial = microtime(true);
        dial($esl, array_shift($jobs), $voiceDir, $active, $events);
    }

    if ($events !== $saved) {
        file_put_contents($queueFile . '.tmp', json_encode($events));
        rename($queueFile . '.tmp', $queueFile);
        $saved = $events;
    }
}
logm('Worker stop');
