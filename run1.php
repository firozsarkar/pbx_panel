<?php
/**
 * FreeSWITCH Fail2Ban Remote Runner Endpoint (run1.php)
 * Accepts authenticated POST requests from the Admin Panel and executes fail2ban-client.
 *  - ban:   already banned IP হলে আগে unban করে আবার ban, যাতে firewall rule নতুন করে বসে।
 *  - unban: IP আগে থেকেই banned না থাকলেও সফল ধরা হয়।
 *  - দুটোর পরেই fail2ban-এর Banned IP list মিলিয়ে দেখা হয়।
 */

declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');

// ==========================================
// 1. CONFIGURATION (Change Token!)
// ==========================================
const RUN_API_TOKEN  = 'app';
const ALLOWED_JAILS  = ['freeswitch-scan', 'sshd', 'asterisk'];
const DEFAULT_JAIL   = 'freeswitch-scan';
const AUDIT_LOG_FILE = '/var/log/fs_run_panel.log';

// Optional: Restrict caller IP to your panel/admin IP(s) if needed (leave empty [] to allow token-only)
const ALLOWED_CALLER_IPS = [];

// ==========================================
// 2. HELPERS
// ==========================================
function respondJson(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

function writeAuditLog(string $message): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    @file_put_contents(AUDIT_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

function isValidJail(string $jail): bool
{
    return preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $jail) === 1 && in_array($jail, ALLOWED_JAILS, true);
}

// IPv4 ও IPv6 একই ফরম্যাটে আনা হয়: 2A00:0::1 -> 2a00::1, ::ffff:1.2.3.4 -> 1.2.3.4
function normalizeIp(string $ip): string
{
    $ip = trim($ip, " \t\n\r[]");
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }
    $bin = (string)inet_pton($ip);
    if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
        $bin = substr($bin, 12);
    }
    return (string)inet_ntop($bin);
}

// fail2ban-client চালায়, ফেরত দেয় [exit code, output]
function runFail2ban(string $bin, array $args): array
{
    $cmd = "/usr/bin/sudo -n " . escapeshellcmd($bin);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string)$arg);
    }
    $lines = [];
    $code  = 1;
    @exec($cmd . ' 2>&1', $lines, $code);
    return [$code, trim(implode("\n", $lines))];
}

// Jail-এ এখন কোন কোন IP banned [ip => true]; পড়া না গেলে null
function getBannedList(string $bin, string $jail): ?array
{
    [$code, $out] = runFail2ban($bin, ['status', $jail]);
    if ($code !== 0 || !preg_match('/Banned IP list:[ \t]*(.*)/', $out, $m)) {
        return null;
    }
    $list = [];
    foreach (preg_split('/[\s,]+/', $m[1], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ip) {
        $list[normalizeIp($ip)] = true;
    }
    return $list;
}

function isValidTargetIp(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    // Block private, loopback, reserved, and broadcast ranges from being accidentally banned
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function locateFail2banBinary(): ?string
{
    $candidates = [
        '/usr/bin/fail2ban-client',
        '/usr/local/bin/fail2ban-client',
        '/bin/fail2ban-client',
    ];
    foreach ($candidates as $bin) {
        if (is_executable($bin)) {
            return $bin;
        }
    }
    $which = trim((string)@shell_exec('command -v fail2ban-client 2>/dev/null'));
    return ($which !== '' && is_executable($which)) ? $which : null;
}

// ==========================================
// 3. REQUEST & AUTH CHECKS
// ==========================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondJson(405, [
        'ok'    => false,
        'error' => 'Method not allowed. Use POST.',
    ]);
}

$clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
if (!empty(ALLOWED_CALLER_IPS) && !in_array($clientIp, ALLOWED_CALLER_IPS, true)) {
    writeAuditLog("DENIED caller IP {$clientIp}");
    respondJson(403, [
        'ok'    => false,
        'error' => 'Caller IP not authorized.',
    ]);
}

$rawBody = (string)file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
$input = is_array($jsonBody) ? $jsonBody : $_POST;

$token = trim((string)($input['token'] ?? ($_SERVER['HTTP_X_RUN_TOKEN'] ?? '')));
if (!hash_equals(RUN_API_TOKEN, $token)) {
    writeAuditLog("UNAUTHORIZED token attempt from {$clientIp}");
    respondJson(401, [
        'ok'    => false,
        'error' => 'Invalid API token.',
    ]);
}

$action = strtolower(trim((string)($input['action'] ?? 'ban')));
$jail   = trim((string)($input['jail'] ?? DEFAULT_JAIL));

if (!isValidJail($jail)) {
    respondJson(400, [
        'ok'    => false,
        'error' => 'Invalid or disallowed Fail2Ban jail.',
    ]);
}

$bin = locateFail2banBinary();
if ($bin === null) {
    respondJson(500, [
        'ok'    => false,
        'error' => 'fail2ban-client binary not found on server.',
    ]);
}

// Support single IP ("ip") or array/newline list ("ips")
$rawIps = [];
if (isset($input['ips']) && is_array($input['ips'])) {
    $rawIps = $input['ips'];
} elseif (isset($input['ips']) && is_string($input['ips'])) {
    $rawIps = preg_split('/[\s,;]+/', $input['ips'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
} elseif (isset($input['ip'])) {
    $rawIps = [(string)$input['ip']];
}

$validIps   = [];
$invalidIps = [];
foreach ($rawIps as $candidateIp) {
    $cleanIp = normalizeIp((string)$candidateIp);
    if ($cleanIp === '') {
        continue;
    }
    if (isValidTargetIp($cleanIp)) {
        $validIps[$cleanIp] = true;
    } else {
        $invalidIps[] = $cleanIp;
    }
}
$targetIps = array_map('strval', array_keys($validIps));

if ($action === 'status') {
    $cmd = "/usr/bin/sudo -n " . escapeshellcmd($bin) . ' status ' . escapeshellarg($jail) . ' 2>&1';
    $output = [];
    $exitCode = 1;
    @exec($cmd, $output, $exitCode);
    $textOut = implode("\n", $output);
    writeAuditLog("STATUS jail={$jail} by={$clientIp} exit={$exitCode}");
    respondJson($exitCode === 0 ? 200 : 500, [
        'ok'        => $exitCode === 0,
        'action'    => 'status',
        'jail'      => $jail,
        'command'   => "{$bin} status {$jail}",
        'exit_code' => $exitCode,
        'output'    => $textOut,
    ]);
}

if (!in_array($action, ['ban', 'unban'], true)) {
    respondJson(400, [
        'ok'    => false,
        'error' => 'Unsupported action. Use ban, unban, or status.',
    ]);
}

if (empty($targetIps)) {
    respondJson(400, [
        'ok'          => false,
        'error'       => 'No valid public IP provided.',
        'invalid_ips' => $invalidIps,
    ]);
}

ignore_user_abort(true);
@set_time_limit(120);

$subCmd = ($action === 'ban') ? 'banip' : 'unbanip';
$before = getBannedList($bin, $jail);
if ($before === null) {
    [, $statusOut] = runFail2ban($bin, ['status', $jail]);
    writeAuditLog("ERROR cannot read jail={$jail} by={$clientIp} out=" . str_replace("\n", ' | ', $statusOut));
    respondJson(500, [
        'ok'    => false,
        'error' => 'Cannot read fail2ban jail status: ' . $statusOut,
    ]);
}

$runs = [];
foreach ($targetIps as $ip) {
    $reapplied = false;
    if ($action === 'ban' && isset($before[$ip])) {
        // fail2ban-এর তালিকায় আছে কিন্তু আবার ban চাওয়া হয়েছে: rule নতুন করে বসানো
        runFail2ban($bin, ['set', $jail, 'unbanip', $ip]);
        $reapplied = true;
    }
    [$code, $outStr] = runFail2ban($bin, ['set', $jail, $subCmd, $ip]);
    $runs[$ip] = [$code, $outStr, $reapplied];
}

// ফল মিলিয়ে দেখা; কিছু fail2ban ভার্সনে তালিকা আপডেট হতে একটু সময় লাগে
$wantBanned = ($action === 'ban');
$after = null;
for ($try = 0; $try < 5; $try++) {
    if ($try > 0) {
        usleep(500000);
    }
    $after = getBannedList($bin, $jail);
    $pending = 0;
    foreach ($targetIps as $ip) {
        if ($after === null || isset($after[$ip]) !== $wantBanned) {
            $pending++;
        }
    }
    if ($pending === 0) {
        break;
    }
}

$results = [];
$failed  = [];
foreach ($targetIps as $ip) {
    [$code, $outStr, $reapplied] = $runs[$ip];
    $success = ($after !== null && isset($after[$ip]) === $wantBanned);
    if (!$success) {
        $failed[] = $ip . ($outStr !== '' ? " ({$outStr})" : '');
    }

    writeAuditLog(
        strtoupper($action) . " jail={$jail} ip={$ip} by={$clientIp} exit={$code} verified=" . ($success ? 'yes' : 'NO')
        . ' was_banned=' . (isset($before[$ip]) ? 'yes' : 'no') . ($reapplied ? ' reapplied=yes' : '')
        . ' out=' . str_replace("\n", ' | ', $outStr)
    );

    $results[] = [
        'ip'         => $ip,
        'action'     => $action,
        'jail'       => $jail,
        'command'    => "fail2ban-client set {$jail} {$subCmd} {$ip}",
        'exit_code'  => $code,
        'ok'         => $success,
        'was_banned' => isset($before[$ip]),
        'reapplied'  => $reapplied,
        'output'     => $outStr,
    ];
}

respondJson($failed ? 207 : 200, [
    'ok'          => !$failed,
    'error'       => $failed ? ucfirst($action) . ' failed: ' . implode(', ', $failed) : '',
    'action'      => $action,
    'jail'        => $jail,
    'processed'   => count($results),
    'invalid_ips' => $invalidIps,
    'results'     => $results,
]);
