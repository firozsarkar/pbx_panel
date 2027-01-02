<?php
header('Content-Type: application/json; charset=utf-8');

const API_KEY  = 'me';
const CSV_FILE = '/var/log/freeswitch/cdr-csv/Master.csv';

function respond(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// API key check
if (API_KEY === 'CHANGE_ME') {
    respond(500, ['error' => 'API key not configured']);
}
if (!hash_equals(API_KEY, (string)($_SERVER['HTTP_X_API_KEY'] ?? ''))) {
    respond(401, ['error' => 'Unauthorized']);
}

// File check
if (!is_readable(CSV_FILE)) {
    respond(500, ['error' => 'Log file missing or permission denied']);
}

// Limit: 1 - 500
$limit = max(1, min(500, (int)($_GET['limit'] ?? 50)));

// File er shesh theke pore, tai boro file eo memory kom lage
function tailLines(string $file, int $limit): array
{
    $fp = fopen($file, 'rb');
    if (!$fp) {
        return [];
    }
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    $buffer = '';

    while ($pos > 0 && substr_count($buffer, "\n") <= $limit) {
        $size = min(65536, $pos);
        $pos -= $size;
        fseek($fp, $pos);
        $buffer = fread($fp, $size) . $buffer;
    }
    fclose($fp);

    $lines = array_filter(explode("\n", $buffer), fn($l) => trim($l) !== '');
    return array_slice($lines, -$limit);
}

$calls = [];
foreach (array_reverse(tailLines(CSV_FILE, $limit)) as $line) {
    $d = str_getcsv(trim($line), ',', '"', '\\');
    $calls[] = [
        'caller_id'    => $d[0] ?? '',
        'src_number'   => $d[1] ?? '',
        'destination'  => $d[2] ?? '',
        'context'      => $d[3] ?? '',
        'start_time'   => $d[4] ?? '',
        'answer_time'  => $d[5] ?? '',
        'end_time'     => $d[6] ?? '',
        'duration'     => (int)($d[7] ?? 0),
        'billsec'      => (int)($d[8] ?? 0),
        'hangup_cause' => $d[9] ?? '',
        'uuid'         => $d[10] ?? '',
        'bleg_uuid'    => $d[11] ?? '',
        'accountcode'  => $d[12] ?? '',
        'read_codec'   => $d[13] ?? '',
        'write_codec'  => $d[14] ?? '',
    ];
}

respond(200, [
    'status' => 'success',
    'count'  => count($calls),
    'calls'  => $calls,
]);
