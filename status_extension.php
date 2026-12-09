<?php
header('Content-Type: application/json; charset=utf-8');

$extension = trim($_GET['extension'] ?? $_POST['extension'] ?? '');

if (empty($extension)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'এক্সটেনশন নম্বর প্রদান করুন (যেমন: status_extension.php?extension=1000)'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

if (!preg_match('/^[a-zA-Z0-9._-]+$/', $extension)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'সঠিক এক্সটেনশন নম্বর প্রদান করুন।'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$output = @shell_exec('fs_cli -x "show registrations" 2>&1');

if ($output === null || trim($output) === '') {
    echo json_encode([
        'status' => 'error',
        'message' => 'FreeSWITCH কমান্ড চালানো যায়নি!'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$lines = preg_split('/\r\n|\r|\n/', trim($output));
$matchedRows = [];
$matchedProfile = null;

foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || strpos($line, 'reg_user,') === 0 || preg_match('/^\d+\s+total\.$/i', $line)) {
        continue;
    }

    $cols = str_getcsv($line);
    $regUser = $cols[0] ?? '';
    $url = $cols[3] ?? '';

    if ($regUser === $extension) {
        $matchedRows[] = $line;
        if (preg_match('#^sofia/([^/]+)/#', $url, $m)) {
            $matchedProfile = $m[1];
        }
    }
}

$isRegistered = count($matchedRows) > 0;

$details = $isRegistered
    ? "Registrations:\n" . implode("\n", $matchedRows)
    : "Registrations:\n=================================================================================================\nTotal items returned: 0\n=================================================================================================";

echo json_encode([
    'status' => 'success',
    'extension' => $extension,
    'state' => $isRegistered ? 'REGISTERED' : 'UNREGISTERED',
    'profile' => $matchedProfile,
    'details' => $details
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
?>
