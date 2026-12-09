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

// শুধু সংখ্যা বা অনুমোদিত SIP ইউজার ক্যারেক্টার (যেমন 1000 বা user_1) নিশ্চিত করা
if (!preg_match('/^[a-zA-Z0-9._-]+$/', $extension)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'সঠিক এক্সটেনশন নম্বর প্রদান করুন।'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$profiles = ['internal', 'external'];
$foundProfile = null;
$foundDetails = '';
$anyCommandFailed = false;

foreach ($profiles as $profile) {
    $safeProfile = escapeshellarg($profile);
    $safeExt = escapeshellarg($extension);

    // সংশ্লিষ্ট ইউজারের ডিটেইলস আনা
    $command = 'fs_cli -x "sofia status profile ' . $profile . ' user ' . $extension . '" 2>&1';
    $output = shell_exec($command);

    if ($output === null) {
        $anyCommandFailed = true;
        continue;
    }

    $trimmedOutput = trim($output);

    // "Total items returned: 0" না থাকলে এবং "Call-ID:" থাকলে বুঝবো এই প্রোফাইলে রেজিস্টার্ড আছে
    $hasZeroItems = preg_match('/Total items returned:\s*0/i', $trimmedOutput);
    $hasCallId = stripos($trimmedOutput, 'Call-ID:') !== false;

    if (!$hasZeroItems && $hasCallId) {
        $foundProfile = $profile;
        $foundDetails = $trimmedOutput;
        break;
    }

    // কোনো প্রোফাইলে না পেলে শেষ আউটপুট রেখে দেওয়া
    $foundDetails = $trimmedOutput;
}

if ($foundProfile === null && $anyCommandFailed) {
    echo json_encode([
        'status' => 'error',
        'message' => 'FreeSWITCH কমান্ড চালানো যায়নি!'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$isRegistered = ($foundProfile !== null);

echo json_encode([
    'status' => 'success',
    'extension' => $extension,
    'state' => $isRegistered ? 'REGISTERED' : 'UNREGISTERED',
    'profile' => $foundProfile,
    'details' => $foundDetails
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
?>
