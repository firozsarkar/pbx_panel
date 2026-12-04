<?php
/**
 * FreeSWITCH Fail2Ban Remote Runner Endpoint (run.php)
 * Accepts authenticated POST requests from the Admin Panel and executes fail2ban-client.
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
    $cleanIp = trim((string)$candidateIp);
    if ($cleanIp === '') {
        continue;
    }
    if (isValidTargetIp($cleanIp)) {
        $validIps[$cleanIp] = true;
    } else {
        $invalidIps[] = $cleanIp;
    }
}
$targetIps = array_keys($validIps);

if ($action === 'status') {
    $cmd = escapeshellcmd($bin) . ' status ' . escapeshellarg($jail) . ' 2>&1';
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

$subCmd  = ($action === 'ban') ? 'banip' : 'unbanip';
$results = [];
$allOk   = true;

foreach ($targetIps as $ip) {
    $fullCmd = escapeshellcmd($bin) . ' set ' . escapeshellarg($jail) . ' ' . $subCmd . ' ' . escapeshellarg($ip) . ' 2>&1';
    $outLines = [];
    $code = 1;
    @exec($fullCmd, $outLines, $code);
    $outStr = trim(implode("\n", $outLines));

    $success = ($code === 0);
    if (!$success) {
        $allOk = false;
    }

    writeAuditLog(strtoupper($action) . " jail={$jail} ip={$ip} by={$clientIp} exit={$code} out=" . str_replace("\n", " | ", $outStr));

    $results[] = [
        'ip'        => $ip,
        'action'    => $action,
        'jail'      => $jail,
        'command'   => "fail2ban-client set {$jail} {$subCmd} {$ip}",
        'exit_code' => $code,
        'ok'        => $success,
        'output'    => $outStr,
    ];
}

respondJson($allOk ? 200 : 207, [
    'ok'          => $allOk,
    'action'      => $action,
    'jail'        => $jail,
    'processed'   => count($results),
    'invalid_ips' => $invalidIps,
    'results'     => $results,
]);
