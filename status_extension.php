<?php
header('Content-Type: application/json; charset=utf-8');

$extension = trim($_GET['extension'] ?? $_POST['extension'] ?? '');

if (empty($extension)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'এক্সটেনশন নম্বর প্রদান করুন (যেমন: status_extension.php?extension=1000)'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!preg_match('/^[a-zA-Z0-9._-]+$/', $extension)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'সঠিক এক্সটেনশন নম্বর প্রদান করুন।'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * event_socket.conf.xml থেকে host, port, password অটো পড়ার চেষ্টা
 */
function detectEslConfig(): array {
    $config = [
        'host' => '127.0.0.1',
        'port' => 8021,
        'password' => 'ClueCon'
    ];

    $paths = [
        '/etc/freeswitch/autoload_configs/event_socket.conf.xml',
        '/usr/local/freeswitch/conf/autoload_configs/event_socket.conf.xml'
    ];

    foreach ($paths as $path) {
        if (@is_readable($path)) {
            $xml = @simplexml_load_file($path);
            if ($xml && isset($xml->settings->param)) {
                foreach ($xml->settings->param as $param) {
                    $name = (string)($param['name'] ?? '');
                    $val  = (string)($param['value'] ?? '');
                    if ($name === 'listen-ip' && $val !== '' && $val !== '0.0.0.0' && $val !== '::') {
                        $config['host'] = $val;
                    } elseif ($name === 'listen-port' && is_numeric($val)) {
                        $config['port'] = (int)$val;
                    } elseif ($name === 'password' && $val !== '') {
                        $config['password'] = $val;
                    }
                }
            }
            break;
        }
    }

    return $config;
}

/**
 * সরাসরি FreeSWITCH ESL (TCP 8021) দিয়ে কমান্ড চালানো
 */
function runViaEsl(string $host, int $port, string $password, string $apiCmd): ?string {
    $fp = @fsockopen($host, $port, $errno, $errstr, 3);
    if (!$fp) {
        return null;
    }

    stream_set_timeout($fp, 3);
    $response = '';

    while (!feof($fp)) {
        $line = fgets($fp, 4096);
        if ($line === false) break;
        if (strpos($line, 'Content-Type: auth/request') !== false) {
            fwrite($fp, "auth " . $password . "\n\n");
            break;
        }
    }

    $authOk = false;
    while (!feof($fp)) {
        $line = fgets($fp, 4096);
        if ($line === false) break;
        if (stripos($line, 'Reply-Text: +OK accepted') !== false) {
            $authOk = true;
            break;
        }
        if (stripos($line, '-ERR') !== false) {
            fclose($fp);
            return null;
        }
    }

    if (!$authOk) {
        fclose($fp);
        return null;
    }

    fwrite($fp, "api " . $apiCmd . "\n\n");

    $length = 0;
    while (!feof($fp)) {
        $line = fgets($fp, 4096);
        if ($line === false) break;
        if (preg_match('/^Content-Length:\s*(\d+)/i', trim($line), $m)) {
            $length = (int)$m[1];
        }
        if (trim($line) === '') {
            break;
        }
    }

    if ($length > 0) {
        $read = 0;
        while (!feof($fp) && $read < $length) {
            $chunk = fread($fp, min(4096, $length - $read));
            if ($chunk === false || $chunk === '') break;
            $response .= $chunk;
            $read += strlen($chunk);
        }
    } else {
        while (!feof($fp)) {
            $line = fgets($fp, 4096);
            if ($line === false) break;
            $response .= $line;
        }
    }

    fclose($fp);
    return trim($response) !== '' ? $response : null;
}

/**
 * একাধিক উপায়ে show registrations আনার চেষ্টা
 */
function fetchRegistrationsOutput(): ?string {
    $esl = detectEslConfig();
    $h = escapeshellarg($esl['host']);
    $p = (int)$esl['port'];
    $pw = escapeshellarg($esl['password']);

    $candidates = [
        'fs_cli -x "show registrations" 2>&1',
        "fs_cli -H {$h} -P {$p} -p {$pw} -x \"show registrations\" 2>&1"
    ];

    foreach ($candidates as $cmd) {
        $out = @shell_exec($cmd);
        if ($out !== null && stripos($out, 'reg_user,') !== false) {
            return $out;
        }
    }

    // Fallback: সরাসরি ESL socket দিয়ে চেষ্টা
    $eslOut = runViaEsl($esl['host'], $esl['port'], $esl['password'], 'show registrations');
    if ($eslOut !== null && stripos($eslOut, 'reg_user,') !== false) {
        return $eslOut;
    }

    return null;
}

$output = fetchRegistrationsOutput();

if ($output === null) {
    echo json_encode([
        'status' => 'error',
        'message' => 'FreeSWITCH থেকে রেজিস্ট্রেশন তথ্য আনা যায়নি (ACL/ESL পারমিশন চেক করুন)।'
    ], JSON_UNESCAPED_UNICODE);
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

if ($isRegistered) {
    $details = "Registrations:\n" . implode("\n", $matchedRows);
} else {
    $details = "Registrations:\n=================================================================================================\nTotal items returned: 0\n=================================================================================================";
}

echo json_encode([
    'status' => 'success',
    'extension' => $extension,
    'state' => $isRegistered ? 'REGISTERED' : 'UNREGISTERED',
    'profile' => $matchedProfile,
    'details' => $details
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
?>
