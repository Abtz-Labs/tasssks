<?php

/**
 * Tasssks API Test Suite
 * Run: php tests.php
 * Spins up its own test server using test.sqlite (never touches tasssks.sqlite).
 */
// CLI only: never run (or expose) the suite over HTTP, e.g. when a server
// serves the docroot without index.php as router.
if (php_sapi_name() !== 'cli') {
  http_response_code(404);
  exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);

$TEST_PORT = 8089;
$TEST_DB = __DIR__ . '/test.sqlite';
$TEST_SETUP_TOKEN_FILE = dirname($TEST_DB) . '/setup-token.txt';
$TEST_UPLOAD_DIR = sys_get_temp_dir() . '/kanban_test_uploads_' . getmypid();
$BASE = "http://localhost:$TEST_PORT";
$passed = 0;
$failed = 0;
$cookieFile = tempnam(sys_get_temp_dir(), 'kanban_test_');

// Clean previous test DB and uploads
@unlink($TEST_DB);
@unlink($TEST_DB . '-wal');
@unlink($TEST_DB . '-shm');
@unlink($TEST_DB . '-journal');
@unlink($TEST_SETUP_TOKEN_FILE);
@mkdir($TEST_UPLOAD_DIR, 0755, true);

// Start a dedicated test server
$serverCmd = sprintf(
  'TASSSKS_DB_FILE=%s TASSSKS_UPLOAD_DIR=%s php -S localhost:%d -t %s %s/index.php',
  escapeshellarg($TEST_DB),
  escapeshellarg($TEST_UPLOAD_DIR),
  $TEST_PORT,
  escapeshellarg(__DIR__),
  escapeshellarg(__DIR__)
);
// Discard server output: an unread stderr pipe fills up and blocks the
// built-in server once the suite makes enough requests.
$serverProc = proc_open($serverCmd, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
if (!$serverProc) {
  echo "Failed to start test server.\n";
  exit(1);
}
// Wait for server to be ready
$ready = false;
for ($i = 0; $i < 50; $i++) {
  $sock = @fsockopen('localhost', $TEST_PORT, $errno, $errstr, 0.1);
  if ($sock) {
    fclose($sock);
    $ready = true;
    break;
  }
  usleep(100_000);
}
if (!$ready) {
  echo "Test server failed to start on port $TEST_PORT.\n";
  proc_terminate($serverProc);
  exit(1);
}

// ─── FAKE SMTP SERVER ────────────────────────────────────
// Guest email OTP tests read the delivered code from this spool.
$smtpSpool = sys_get_temp_dir() . '/kanban_smtp_' . getmypid();
@mkdir($smtpSpool, 0755, true);
$smtpScript = $smtpSpool . '/server.php';
file_put_contents($smtpScript, <<<'PHP'
<?php
$port = (int) $argv[1];
$spool = $argv[2];
$server = @stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$server) exit(1);
file_put_contents($spool . '/ready', '1');
while (true) {
    $conn = @stream_socket_accept($server, 30);
    if (!$conn) continue;
    fwrite($conn, "220 test ESMTP\r\n");
    $data = '';
    $inData = false;
    while (($line = fgets($conn)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($inData) {
            if ($line === '.') {
                file_put_contents($spool . '/msg_' . uniqid('', true) . '.eml', $data);
                $data = '';
                $inData = false;
                fwrite($conn, "250 OK\r\n");
            } else {
                $data .= $line . "\n";
            }
            continue;
        }
        $upper = strtoupper($line);
        if (str_starts_with($upper, 'EHLO')) {
            fwrite($conn, "250-test\r\n250 OK\r\n");
        } elseif (str_starts_with($upper, 'HELO')) {
            fwrite($conn, "250 OK\r\n");
        } elseif (str_starts_with($upper, 'MAIL FROM')) {
            fwrite($conn, "250 OK\r\n");
        } elseif (str_starts_with($upper, 'RCPT TO')) {
            fwrite($conn, "250 OK\r\n");
        } elseif ($upper === 'DATA') {
            fwrite($conn, "354 End data with <CR><LF>.<CR><LF>\r\n");
            $inData = true;
        } elseif ($upper === 'QUIT') {
            fwrite($conn, "221 Bye\r\n");
            break;
        } else {
            fwrite($conn, "250 OK\r\n");
        }
    }
    fclose($conn);
}
PHP);
$smtpPort = 0;
$smtpProc = null;
for ($attempt = 0; $attempt < 20; $attempt++) {
  @unlink($smtpSpool . '/ready');
  $tryPort = random_int(20000, 45000);
  $proc = proc_open(
    sprintf('php %s %d %s', escapeshellarg($smtpScript), $tryPort, escapeshellarg($smtpSpool)),
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
    $smtpPipes
  );
  if (!$proc) continue;
  for ($i = 0; $i < 30; $i++) {
    if (file_exists($smtpSpool . '/ready')) break;
    usleep(100_000);
  }
  if (file_exists($smtpSpool . '/ready')) {
    $smtpPort = $tryPort;
    $smtpProc = $proc;
    break;
  }
  proc_terminate($proc);
  proc_close($proc);
}
if (!$smtpPort) {
  echo "Fake SMTP server failed to start.\n";
  proc_terminate($serverProc);
  exit(1);
}

function colorGreen(string $s): string
{
  return "\033[32m" . $s . "\033[0m";
}
function colorRed(string $s): string
{
  return "\033[31m" . $s . "\033[0m";
}
function colorBold(string $s): string
{
  return "\033[1m" . $s . "\033[0m";
}

function stopServerProcess($proc, ?int $port = null): void
{
  if (is_resource($proc)) {
    proc_terminate($proc);
    proc_close($proc);
  }
  if ($port !== null) {
    // PHP_CLI_SERVER_WORKERS forks workers that survive terminating the
    // parent; stop every process still bound to this test port.
    @exec('pkill -TERM -f ' . escapeshellarg('php -S localhost:' . $port) . ' 2>/dev/null');
    for ($i = 0; $i < 20; $i++) {
      $sock = @fsockopen('localhost', $port, $errno, $errstr, 0.1);
      if (!$sock) break;
      fclose($sock);
      usleep(50_000);
    }
  }
}

function req(string $action, array $data = [], string $method = 'GET', string $csrf = '', string $cookie = ''): array
{
  global $BASE, $cookieFile;
  $url = "$BASE/?action=$action";
  $ch = curl_init();

  if ($method === 'GET' && $data) {
    $url .= '&' . http_build_query($data);
  }

  curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_COOKIEFILE => $cookie ?: $cookieFile,
    CURLOPT_COOKIEJAR => $cookie ?: $cookieFile,
  ]);

  if ($method === 'POST') {
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $headers = ['Content-Type: application/json'];
    if ($csrf) $headers[] = "X-CSRF-Token: $csrf";
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
  }

  $response = curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
  $body = substr($response, $headerSize);
  curl_close($ch);

  return ['status' => $httpCode, 'body' => json_decode($body, true) ?? [], 'raw' => $body];
}

function smtpMessageFiles(): array
{
  global $smtpSpool;
  $files = glob($smtpSpool . '/msg_*.eml') ?: [];
  sort($files);
  return $files;
}

function waitForOtpCode(string $email, int $before): string
{
  for ($i = 0; $i < 50; $i++) {
    $files = smtpMessageFiles();
    for ($j = $before; $j < count($files); $j++) {
      $msg = file_get_contents($files[$j]);
      if (stripos($msg, $email) !== false && preg_match('/code is:\s*(\d{6})/i', $msg, $m)) {
        return $m[1];
      }
    }
    usleep(100_000);
  }
  return '';
}

function guestLogin(string $email, string $cookie): array
{
  $before = count(smtpMessageFiles());
  $r = req('guest_otp_request', ['email' => $email], 'POST', '', $cookie);
  if ($r['status'] !== 200) {
    return ['status' => $r['status'], 'body' => $r['body'], 'csrf' => '', 'code' => ''];
  }
  $code = waitForOtpCode($email, $before);
  if ($code === '') {
    return ['status' => 0, 'body' => ['error' => 'OTP email not captured'], 'csrf' => '', 'code' => ''];
  }
  $r = req('guest_otp_verify', ['email' => $email, 'code' => $code], 'POST', '', $cookie);
  return ['status' => $r['status'], 'body' => $r['body'], 'csrf' => $r['body']['csrf_token'] ?? '', 'code' => $code];
}

function reqUpload(string $action, string $filePath, int $cardId, string $csrf = '', string $cookie = ''): array
{
  global $BASE, $cookieFile;
  $url = "$BASE/?action=$action";
  $ch = curl_init();
  curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
      'file' => new CURLFile($filePath, 'text/plain', basename($filePath)),
      'card_id' => $cardId,
    ],
    CURLOPT_COOKIEFILE => $cookie ?: $cookieFile,
    CURLOPT_COOKIEJAR => $cookie ?: $cookieFile,
  ]);
  $headers = [];
  if ($csrf) $headers[] = "X-CSRF-Token: $csrf";
  if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

  $response = curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
  $body = substr($response, $headerSize);
  curl_close($ch);

  return ['status' => $httpCode, 'body' => json_decode($body, true) ?? [], 'raw' => $body];
}

function assert_eq($expected, $actual, string $msg): void
{
  global $passed, $failed;
  if ($expected === $actual) {
    $passed++;
    echo '  ' . colorGreen('PASS') . ' ' . $msg . "\n";
  } else {
    $failed++;
    echo '  ' . colorRed('FAIL') . ' ' . $msg . "\n";
    echo '    ' . colorRed('expected: ' . var_export($expected, true)) . "\n";
    echo '    ' . colorRed('actual:   ' . var_export($actual, true)) . "\n";
  }
}

function assert_true($val, string $msg): void
{
  global $passed, $failed;
  if ((bool)$val) {
    $passed++;
    echo '  ' . colorGreen('PASS') . ' ' . $msg . "\n";
  } else {
    $failed++;
    echo '  ' . colorRed('FAIL') . ' ' . $msg . "\n";
    echo '    ' . colorRed('expected: true') . "\n";
    echo '    ' . colorRed('actual:   false') . "\n";
  }
}

function section(string $name): void
{
  echo "\n" . colorBold('=== ' . $name . ' ===') . "\n";
}

echo "Tasssks Test Suite\n";
echo str_repeat('=', 40) . "\n";

// ─── SETUP ───────────────────────────────────────────────
section('Setup / First User');

$r = req('auth_status');
assert_eq(200, $r['status'], 'auth_status returns 200');
assert_true($r['body']['needs_setup'], 'needs_setup is true with no users');
assert_eq(false, $r['body']['authenticated'], 'not authenticated initially');
assert_true($r['body']['setup_token_available'], 'setup token is available on first run');
assert_true(file_exists($TEST_SETUP_TOKEN_FILE), 'setup token file created next to the DB');
assert_eq(0600, fileperms($TEST_SETUP_TOKEN_FILE) & 0777, 'setup token file is 0600');
$setupToken = trim((string) file_get_contents($TEST_SETUP_TOKEN_FILE));
assert_eq(32, strlen($setupToken), 'setup token is 32 chars');

// The token file must never be web-readable, even in the web root.
$ch = curl_init("$BASE/setup-token.txt");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$tokenFileBody = (string) curl_exec($ch);
$tokenFileCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(403, $tokenFileCode, 'setup-token.txt blocked over HTTP');
assert_true(!str_contains($tokenFileBody, $setupToken), 'setup token not leaked over HTTP');

$r = req('auth_setup', ['name' => 'Admin', 'email' => 'admin@test.com', 'password' => 'admin123'], 'POST');
assert_eq(403, $r['status'], 'setup without token rejected');

$r = req('auth_setup', ['name' => 'Admin', 'email' => 'admin@test.com', 'password' => 'admin123', 'setup_token' => 'wrong-token'], 'POST');
assert_eq(403, $r['status'], 'setup with wrong token rejected');

$r = req('auth_setup', ['name' => 'Admin', 'email' => 'admin@test.com', 'password' => 'admin123', 'setup_token' => $setupToken], 'POST');
assert_eq(200, $r['status'], 'setup succeeds with correct token');
assert_true(!file_exists($TEST_SETUP_TOKEN_FILE), 'setup token file deleted after setup');
assert_true(!empty($r['body']['csrf_token']), 'returns CSRF token');
assert_true(!empty($r['body']['recovery_key']), 'setup returns recovery key');
assert_eq(32, strlen($r['body']['recovery_key']), 'recovery key is 32 chars');
$setupRecoveryKey = $r['body']['recovery_key'];
$adminCsrf = $r['body']['csrf_token'];

$r = req('auth_status');
assert_eq(true, $r['body']['authenticated'], 'authenticated after setup');
assert_eq('admin', $r['body']['user']['role'], 'first user is admin');
assert_eq(false, $r['body']['needs_setup'], 'needs_setup is false after setup');
assert_eq(false, $r['body']['guest_login_enabled'], 'guest email login is disabled without SMTP');

$r = req('auth_setup', ['name' => 'Dup', 'email' => 'dup@test.com', 'password' => '123456'], 'POST');
assert_eq(400, $r['status'], 'cannot run setup again');

// ─── SETUP TOKEN (ENV) / CONCURRENT SETUP ───────────────────
// Fresh instance with TASSSKS_SETUP_TOKEN set: no token file is created, and
// concurrent setup attempts (multi-worker server) create exactly one admin.
section('Setup Token (env) / Concurrent Setup');

$raceDir = sys_get_temp_dir() . '/tasssks_test_setup_race_' . getmypid();
@mkdir($raceDir, 0755, true);
$raceDb = $raceDir . '/test.sqlite';
$racePort = $TEST_PORT + 3;
$raceToken = bin2hex(random_bytes(16));
$raceProc = proc_open(
  sprintf(
    'PHP_CLI_SERVER_WORKERS=4 TASSSKS_SETUP_TOKEN=%s TASSSKS_DB_FILE=%s TASSSKS_UPLOAD_DIR=%s exec php -S localhost:%d -t %s %s/index.php',
    escapeshellarg($raceToken),
    escapeshellarg($raceDb),
    escapeshellarg($raceDir),
    $racePort,
    escapeshellarg(__DIR__),
    escapeshellarg(__DIR__)
  ),
  [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
  $racePipes
);
$raceReady = false;
for ($i = 0; $i < 50; $i++) {
  $sock = @fsockopen('localhost', $racePort, $errno, $errstr, 0.1);
  if ($sock) {
    fclose($sock);
    $raceReady = true;
    break;
  }
  usleep(100_000);
}
assert_true($raceReady, 'concurrent-setup test server started');

$raceReq = function (string $action, array $data = [], string $method = 'GET') use ($racePort): array {
  $ch = curl_init("http://localhost:$racePort/?action=$action");
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
  if ($method === 'POST') {
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
  }
  $body = (string) curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return ['status' => $code, 'body' => json_decode($body, true) ?? []];
};

$r = $raceReq('auth_status');
assert_true($r['body']['needs_setup'], 'env-token instance needs setup');
assert_true($r['body']['setup_token_available'], 'env setup token reported available');
assert_true(!file_exists($raceDir . '/setup-token.txt'), 'no token file created when env token is set');

$r = $raceReq('auth_setup', ['name' => 'Racer', 'email' => 'racer0@test.com', 'password' => 'admin123'], 'POST');
assert_eq(403, $r['status'], 'env-token setup without token rejected');
$r = $raceReq('auth_setup', ['name' => 'Racer', 'email' => 'racer0@test.com', 'password' => 'admin123', 'setup_token' => 'wrong-token'], 'POST');
assert_eq(403, $r['status'], 'env-token setup with wrong token rejected');

$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 6; $i++) {
  $ch = curl_init("http://localhost:$racePort/?action=auth_setup");
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode([
      'name' => "Racer $i",
      'email' => "racer$i@test.com",
      'password' => 'admin123',
      'setup_token' => $raceToken,
    ]),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
  ]);
  curl_multi_add_handle($multi, $ch);
  $handles[] = $ch;
}
do {
  $multiStatus = curl_multi_exec($multi, $running);
  if ($running) {
    curl_multi_select($multi, 1.0);
  }
} while ($running && $multiStatus === CURLM_OK);
$raceCodes = [];
foreach ($handles as $ch) {
  $raceCodes[] = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_multi_remove_handle($multi, $ch);
  curl_close($ch);
}
curl_multi_close($multi);
assert_eq(1, count(array_filter($raceCodes, fn($c) => $c === 200)), 'exactly one concurrent setup succeeds');
assert_eq(5, count(array_filter($raceCodes, fn($c) => $c === 400)), 'losing concurrent setups rejected as already completed');

$racePdo = new PDO('sqlite:' . $raceDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
assert_eq(1, (int) $racePdo->query("SELECT COUNT(*) FROM users")->fetchColumn(), 'concurrent setup created exactly one user');
assert_eq(1, (int) $racePdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(), 'concurrent setup created exactly one admin');
$racePdo = null;

$r = $raceReq('auth_setup', ['name' => 'Late', 'email' => 'late@test.com', 'password' => 'admin123', 'setup_token' => $raceToken], 'POST');
assert_eq(400, $r['status'], 'setup after concurrent winner rejected even with token');

stopServerProcess($raceProc, $racePort);
@unlink($raceDb);
@unlink($raceDb . '-wal');
@unlink($raceDb . '-shm');
@unlink($raceDb . '-journal');
@unlink($raceDir . '/.htaccess');
@unlink($raceDir . '/index.html');
@rmdir($raceDir);

// ─── HEALTH ──────────────────────────────────────────────
section('Health Check');

$r = req('ping');
assert_eq(200, $r['status'], 'ping returns 200');
assert_eq('pong', $r['body']['status'], 'ping returns pong');

// Test DB error path: non-writable directory = 503
$noWriteDir = sys_get_temp_dir() . '/tasssks_test_nowrite';
@mkdir($noWriteDir, 0755);
chmod($noWriteDir, 0000);
$noWriteDb = $noWriteDir . '/test.sqlite';
$noWritePort = $TEST_PORT + 2;
$noWriteProc = proc_open(
  sprintf('TASSSKS_DB_FILE=%s php -S localhost:%d -t %s %s/index.php', escapeshellarg($noWriteDb), $noWritePort, escapeshellarg(__DIR__), escapeshellarg(__DIR__)),
  [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
  $noWritePipes
);
usleep(500000);
$ch = curl_init("http://localhost:$noWritePort/?action=ping");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$noWriteBody = curl_exec($ch);
$noWriteCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
proc_terminate($noWriteProc);
proc_close($noWriteProc);
chmod($noWriteDir, 0755);
@unlink($noWriteDb);
rmdir($noWriteDir);
$noWriteResult = json_decode($noWriteBody, true) ?? [];
assert_eq(503, $noWriteCode, 'ping returns 503 when DB directory is not writable');
assert_eq('Database unavailable', $noWriteResult['error'] ?? null, 'ping returns DB error message');

// ─── LOGIN ───────────────────────────────────────────────
section('Login');

$r = req('auth_logout', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'logout succeeds');

// New session after logout
@unlink($cookieFile);
$cookieFile = tempnam(sys_get_temp_dir(), 'kanban_test_');

$r = req('auth_status');
assert_eq(false, $r['body']['authenticated'], 'not authenticated after logout');

$r = req('auth_login', ['email' => 'admin@test.com', 'password' => 'wrong'], 'POST');
assert_eq(403, $r['status'], 'wrong password returns 403');

$r = req('auth_login', ['email' => 'admin@test.com', 'password' => 'admin123'], 'POST');
assert_eq(200, $r['status'], 'correct login succeeds');
assert_true(empty($r['body']['recovery_key']), 'second login does not return recovery key');
$adminCsrf = $r['body']['csrf_token'];

// ─── TEAM ────────────────────────────────────────────────
section('Team Management');

$r = req('team_list');
assert_eq(200, $r['status'], 'team_list returns 200');
assert_eq(1, count($r['body']), 'one user exists');

$r = req('team_add', ['name' => 'Member', 'email' => 'member@test.com', 'password' => 'mem123', 'role' => 'member'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'add member succeeds');
$memberId = $r['body']['id'];

$r = req('team_add', ['name' => 'Dup', 'email' => 'member@test.com', 'password' => 'dup123', 'role' => 'member'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'duplicate email rejected');

$r = req('team_list');
assert_eq(2, count($r['body']), 'two users after add');

$r = req('team_update_role', ['id' => $memberId, 'role' => 'admin'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'promote to admin');

$r = req('team_update_role', ['id' => $memberId, 'role' => 'member'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'demote back to member');

$r = req('team_reset_password', ['id' => $memberId, 'password' => 'newpass1'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'reset password succeeds');

// ─── MEMBER PERMISSIONS ──────────────────────────────────
section('Member Permissions');

$memberCookie = tempnam(sys_get_temp_dir(), 'kanban_member_');
$r = req('auth_login', ['email' => 'member@test.com', 'password' => 'newpass1'], 'POST', '', $memberCookie);
assert_eq(200, $r['status'], 'member login with reset password');
assert_true(!empty($r['body']['recovery_key']), 'first login returns recovery key for member');
assert_true(!empty($r['body']['password_reset']), 'first login sets password_reset for member');
$memberRecoveryKey = $r['body']['recovery_key'];
$memberCsrf = $r['body']['csrf_token'];

// The reset requirement is stored on the user, so a second login keeps it.
$memberSecondCookie = tempnam(sys_get_temp_dir(), 'kanban_member_second_');
$r = req('auth_login', ['email' => 'member@test.com', 'password' => 'newpass1'], 'POST', '', $memberSecondCookie);
assert_eq(200, $r['status'], 'second member login succeeds');
assert_true(!empty($r['body']['password_reset']), 'second login still requires password reset');

// An earlier session can finish the reset without the current password.
$r = req('account_update', ['name' => 'Member', 'email' => 'member@test.com', 'password' => 'newpass1'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'forced password reset works from an earlier session');
assert_true(!empty($r['body']['recovery_key']), 'forced reset completion returns a rotated recovery key');
assert_true($r['body']['recovery_key'] !== $memberRecoveryKey, 'forced reset supersedes the recovery key shown at login');
$memberRecoveryKey = $r['body']['recovery_key'];

$r = req('auth_status', [], 'GET', '', $memberSecondCookie);
assert_eq(false, $r['body']['authenticated'], 'password change invalidates other member sessions');
@unlink($memberSecondCookie);

$r = req('team_list', [], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'member cannot list team');

$r = req('auth_set_app_name', ['name' => 'Hacked'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot change app name');

// ─── PROJECTS ────────────────────────────────────────────
section('Projects');

$r = req('create_project', ['name' => 'Admin Project'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin creates project');
$adminProjectId = $r['body']['id'];

$r = req('create_project', ['name' => 'Member Project'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member creates project');
$memberProjectId = $r['body']['id'];

$r = req('list_projects', [], 'GET', '', $memberCookie);
assert_eq(200, $r['status'], 'member can list projects');
assert_eq(1, count($r['body']), 'member sees only their own project');

// Find ownership flags
$adminP = array_values(array_filter($r['body'], fn($p) => $p['id'] === $adminProjectId))[0] ?? null;
$memberP = array_values(array_filter($r['body'], fn($p) => $p['id'] === $memberProjectId))[0] ?? null;
assert_true($adminP === null, 'admin project is not listed for a non-owner member');
assert_eq(true, $memberP['is_owner'] ?? false, 'member IS owner of their project');

$r = req('list_projects');
assert_eq(2, count($r['body']), 'admin sees all projects');

// Member cannot edit admin's project settings
$r = req('update_project', ['id' => $adminProjectId, 'name' => 'Hacked'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot rename admin project');

// Member CAN edit their own project
$r = req('update_project', ['id' => $memberProjectId, 'name' => 'Renamed'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can rename own project');

// Admin CAN edit member's project
$r = req('update_project', ['id' => $memberProjectId, 'name' => 'Admin Override'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can rename any project');

// ─── COLUMNS (owner-only) ────────────────────────────────
section('Columns');

$r = req('list_columns', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list columns succeeds');
assert_eq(3, count($r['body']), 'default 3 columns');

$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'Review'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot add column to admin project');

$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'Review'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can add column');

// ─── CARDS (project owner or admin) ──────────────────────
section('Cards');

$r = req('list_columns', ['project_id' => $adminProjectId]);
$colId = $r['body'][0]['id'];

$r = req('create_card', ['column_id' => $colId, 'title' => 'Admin card'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can create card in admin project');
$cardId = $r['body']['id'];

$r = req('create_card', ['column_id' => $colId, 'title' => 'Card by member'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot create card in a project they do not own');

$r = req('update_card', ['id' => $cardId, 'title' => 'Updated'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot update card in a project they do not own');

$r = req('delete_card', ['id' => $cardId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot delete card in a project they do not own');

$r = req('list_columns', ['project_id' => $memberProjectId], 'GET', '', $memberCookie);
assert_eq(200, $r['status'], 'member can list columns of their own project');
$memberColId = $r['body'][0]['id'];

$r = req('create_card', ['column_id' => $memberColId, 'title' => 'Card by member'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can create card in their own project');
$memberCardId = $r['body']['id'];

$r = req('update_card', ['id' => $memberCardId, 'title' => 'Updated'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can update card in their own project');

$r = req('delete_card', ['id' => $memberCardId], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can delete card in their own project');

$r = req('delete_card', ['id' => $cardId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can delete card');

// ─── MEMBER PROJECT ISOLATION ────────────────────────────
section('Member Project Isolation');

// Fixtures in the admin project: a card with a tag, comment, time entry
// and attachment. The member owns none of it.
$r = req('list_columns', ['project_id' => $adminProjectId]);
$isoSecondColId = $r['body'][1]['id'];
$r = req('create_card', ['column_id' => $colId, 'title' => 'Secret card'], 'POST', $adminCsrf);
$isoCardId = $r['body']['id'];
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => 'Secret tag', 'color' => '#112233'], 'POST', $adminCsrf);
$isoTagId = $r['body']['id'];
$r = req('create_comment', ['card_id' => $isoCardId, 'content' => 'Secret comment'], 'POST', $adminCsrf);
$isoCommentId = $r['body']['id'];
$r = req('create_time_entry', ['card_id' => $isoCardId, 'minutes' => 30, 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
$isoTimeEntryId = $r['body']['id'];
$isoFile = sys_get_temp_dir() . '/kanban_iso_' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($isoFile, 'secret attachment');
$r = reqUpload('upload_attachment', $isoFile, $isoCardId, $adminCsrf);
assert_eq(200, $r['status'], 'admin uploads attachment to secret card');
$isoAttId = $r['body']['id'];
$isoAttPath = $r['body']['path'] ?? '';

// Reads of another member's project are forbidden.
$r = req('list_columns', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot list columns of admin project');
$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot list cards of admin project');
$r = req('list_tags', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot list tags of admin project');
$r = req('list_comments', ['card_id' => $isoCardId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot list comments on admin card');
$r = req('unread_counts', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot read unread counts of admin project');
$r = req('list_time_entries', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot list time entries of admin project');
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot read time report of admin project');
$r = req('time_report', ['project_id' => $adminProjectId, 'format' => 'csv'], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot export time report of admin project');
$r = req('list_watchers', ['project_id' => $adminProjectId], 'GET', '', $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot list watchers of admin project');

// Attachment download is forbidden too (not just the API actions).
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?file=" . urlencode($isoAttPath),
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_COOKIEFILE => $memberCookie,
  CURLOPT_COOKIEJAR => $memberCookie,
]);
curl_exec($ch);
assert_eq(403, curl_getinfo($ch, CURLINFO_HTTP_CODE), 'non-owner member cannot download attachment from admin project');
curl_close($ch);

// Writes to another member's project are forbidden.
$r = req('move_card', ['id' => $isoCardId, 'column_id' => $isoSecondColId, 'position' => 0], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot move card in admin project');
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => 'Nope'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot create tag in admin project');
$r = req('update_tag', ['id' => $isoTagId, 'name' => 'Nope'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot update tag in admin project');
$r = req('delete_tag', ['id' => $isoTagId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot delete tag in admin project');
$r = req('toggle_card_tag', ['card_id' => $isoCardId, 'tag_id' => $isoTagId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot toggle tag on admin card');
$r = req('create_comment', ['card_id' => $isoCardId, 'content' => 'Nope'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot comment on admin card');
$r = req('update_comment', ['id' => $isoCommentId, 'content' => 'Nope'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot update comment in admin project');
$r = req('delete_comment', ['id' => $isoCommentId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot delete comment in admin project');
$r = req('mark_comments_seen', ['card_id' => $isoCardId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot mark comments seen in admin project');
$r = reqUpload('upload_attachment', $isoFile, $isoCardId, $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot upload attachment to admin card');
$r = req('delete_attachment', ['id' => $isoAttId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot delete attachment in admin project');
$r = req('create_time_entry', ['card_id' => $isoCardId, 'minutes' => 15, 'worked_at' => '2026-08-17'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot create time entry in admin project');
$r = req('update_time_entry', ['id' => $isoTimeEntryId, 'note' => 'Nope'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot update time entry in admin project');
$r = req('delete_time_entry', ['id' => $isoTimeEntryId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot delete time entry in admin project');
$r = req('watch', ['project_id' => $adminProjectId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot watch admin project');
$r = req('watch', ['project_id' => $adminProjectId, 'card_id' => $isoCardId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot watch card in admin project');
$r = req('delete_project', ['id' => $adminProjectId], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'non-owner member cannot delete admin project');

// Reordering cannot move another member's project: park the projects at
// positions 5 (admin) and 9 (member), then let the member submit an order
// that would put the admin project first if it were applied globally.
req('reorder_projects', ['order' => [5 => $adminProjectId, 9 => $memberProjectId]], 'POST', $adminCsrf);
$r = req('reorder_projects', ['order' => [$adminProjectId, $memberProjectId]], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can reorder their own projects');
$r = req('list_projects');
assert_eq($memberProjectId, $r['body'][0]['id'] ?? null, 'member reorder does not move admin project');
req('reorder_projects', ['order' => [$adminProjectId, $memberProjectId]], 'POST', $adminCsrf);

// The secret card survived untouched, and owner/admin access still works.
$r = req('list_cards', ['project_id' => $adminProjectId]);
$isoCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $isoCardId))[0] ?? null;
assert_true($isoCard !== null && $isoCard['title'] === 'Secret card', 'secret card untouched by non-owner member');
$r = req('list_cards', ['project_id' => $memberProjectId], 'GET', '', $memberCookie);
assert_eq(200, $r['status'], 'member can list cards of their own project');
$r = req('list_cards', ['project_id' => $memberProjectId]);
assert_eq(200, $r['status'], 'admin can list cards of member project');
$r = req('watch', ['project_id' => $memberProjectId], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can watch their own project');
$r = req('list_watchers', ['project_id' => $memberProjectId], 'GET', '', $memberCookie);
assert_eq(200, $r['status'], 'member can list watchers of their own project');
req('unwatch', ['project_id' => $memberProjectId], 'POST', $memberCsrf, $memberCookie);
$r = req('create_tag', ['project_id' => $memberProjectId, 'name' => 'Mine', 'color' => '#22c55e'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can create tag in their own project');
$r = req('delete_tag', ['id' => $r['body']['id']], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can delete tag in their own project');

// Clean up the isolation fixtures.
req('delete_time_entry', ['id' => $isoTimeEntryId], 'POST', $adminCsrf);
req('delete_tag', ['id' => $isoTagId], 'POST', $adminCsrf);
req('delete_card', ['id' => $isoCardId], 'POST', $adminCsrf);
@unlink($isoFile);

// ─── CARD INSERT POSITION ────────────────────────────────
section('Card Insert Position');

$r = req('list_columns', ['project_id' => $adminProjectId]);
$posColId = $r['body'][2]['id'] ?? 0;

$r = req('create_card', ['column_id' => $posColId, 'title' => 'Pos First'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create first card in position test column');
$posFirstId = $r['body']['id'];

$r = req('create_card', ['column_id' => $posColId, 'title' => 'Pos Second'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create second card in position test column');
$posSecondId = $r['body']['id'];
assert_true($r['body']['position'] > 0, 'default create appends after existing card');

$r = req('create_card', ['column_id' => $posColId, 'title' => 'Pos Top', 'at_top' => 1], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create card at top');
assert_eq(0, $r['body']['position'], 'at_top create returns position 0');
$posTopId = $r['body']['id'];

$r = req('list_cards', ['project_id' => $adminProjectId]);
$posCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $posColId));
assert_eq(3, count($posCards), 'position test column has 3 cards');
assert_eq($posTopId, $posCards[0]['id'], 'at_top card is first in column');
assert_eq($posFirstId, $posCards[1]['id'], 'default card order preserved (first)');
assert_eq($posSecondId, $posCards[2]['id'], 'default card order preserved (second)');

$r = req('create_card', ['column_id' => $posColId, 'title' => 'Pos Newest Top', 'at_top' => 1], 'POST', $adminCsrf);
$posNewestTopId = $r['body']['id'];
$r = req('list_cards', ['project_id' => $adminProjectId]);
$posCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $posColId));
assert_eq($posNewestTopId, $posCards[0]['id'], 'second at_top card becomes first');
assert_eq($posTopId, $posCards[1]['id'], 'previous top card shifted down');

// ─── MOVE ALL CARDS ──────────────────────────────────────
section('Move All Cards');

// Isolated source + target columns so the default columns are not disturbed.
$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'MASSRC'], 'POST', $adminCsrf);
$maSrc = $r['body']['id'];
$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'MASTGT'], 'POST', $adminCsrf);
$maTgt = $r['body']['id'];

// Target already holds two cards.
$r = req('create_card', ['column_id' => $maTgt, 'title' => 'X'], 'POST', $adminCsrf);
$maX = $r['body']['id'];
$r = req('create_card', ['column_id' => $maTgt, 'title' => 'Y'], 'POST', $adminCsrf);
$maY = $r['body']['id'];

// Source holds three cards.
$r = req('create_card', ['column_id' => $maSrc, 'title' => 'A'], 'POST', $adminCsrf);
$maA = $r['body']['id'];
$r = req('create_card', ['column_id' => $maSrc, 'title' => 'B'], 'POST', $adminCsrf);
$maB = $r['body']['id'];
$r = req('create_card', ['column_id' => $maSrc, 'title' => 'C'], 'POST', $adminCsrf);
$maC = $r['body']['id'];

$r = req('move_all_cards', ['column_id' => $maSrc], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'move all cards requires target_column_id');

$r = req('move_all_cards', ['target_column_id' => $maTgt], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'move all cards requires column_id');

$r = req('move_all_cards', ['column_id' => $maSrc, 'target_column_id' => $maSrc], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'move all cards rejects same source and target');

$r = req('move_all_cards', ['column_id' => $maSrc, 'target_column_id' => 999999], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'move all cards rejects unknown target column');

$r = req('list_columns', ['project_id' => $memberProjectId]);
$maForeignCol = $r['body'][0]['id'] ?? 0;
$r = req('move_all_cards', ['column_id' => $maSrc, 'target_column_id' => $maForeignCol], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'move all cards rejects target column from another project');

// A single card cannot be moved into another project either.
$r = req('create_card', ['column_id' => $maSrc, 'title' => 'Cross project move'], 'POST', $adminCsrf);
$crossMoveCard = $r['body']['id'];
$r = req('move_card', ['id' => $crossMoveCard, 'column_id' => $maForeignCol, 'position' => 0], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'move card rejects target column from another project');
$r = req('move_card', ['id' => $crossMoveCard, 'column_id' => 999999, 'position' => 0], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'move card rejects unknown target column');
req('delete_card', ['id' => $crossMoveCard], 'POST', $adminCsrf);

$r = req('move_all_cards', ['column_id' => $maSrc, 'target_column_id' => $maTgt], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot move all cards in a project they do not own');

$r = req('move_all_cards', ['column_id' => $maSrc, 'target_column_id' => $maTgt], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'move all cards succeeds');
assert_eq(3, $r['body']['moved'], 'reports how many cards moved');

$r = req('list_cards', ['project_id' => $adminProjectId]);
$maSrcCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $maSrc));
$maTgtCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $maTgt));
assert_eq(0, count($maSrcCards), 'source column is empty after the move');
assert_eq(5, count($maTgtCards), 'target column holds all five cards');

// Source order is preserved and sits above the cards already in the target.
assert_eq($maA, $maTgtCards[0]['id'], 'moved card A is first in target');
assert_eq($maB, $maTgtCards[1]['id'], 'moved card B is second in target');
assert_eq($maC, $maTgtCards[2]['id'], 'moved card C is third in target');
assert_eq($maX, $maTgtCards[3]['id'], 'pre-existing target card X shifts down and keeps its order');
assert_eq($maY, $maTgtCards[4]['id'], 'pre-existing target card Y shifts down and keeps its order');
assert_eq([0, 1, 2, 3, 4], array_map(fn($c) => $c['position'], $maTgtCards), 'target positions stay contiguous 0-4');

// Moving from an empty column changes nothing.
$r = req('move_all_cards', ['column_id' => $maSrc, 'target_column_id' => $maTgt], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'move from an empty column succeeds');
assert_eq(0, $r['body']['moved'], 'move from an empty column reports 0 moved');

$r = req('list_cards', ['project_id' => $adminProjectId]);
$maTgtCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $maTgt));
assert_eq(5, count($maTgtCards), 'move from an empty column leaves the target untouched');
assert_eq([0, 1, 2, 3, 4], array_map(fn($c) => $c['position'], $maTgtCards), 'move from an empty column leaves target positions untouched');

// Source order survives gaps in the source positions.
// Moving the middle card out leaves the source positions non-contiguous.
$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'MAGAP'], 'POST', $adminCsrf);
$maGapSrc = $r['body']['id'];
$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'MAGAPT'], 'POST', $adminCsrf);
$maGapTgt = $r['body']['id'];

$r = req('create_card', ['column_id' => $maGapSrc, 'title' => 'G1'], 'POST', $adminCsrf);
$maG1 = $r['body']['id'];
$r = req('create_card', ['column_id' => $maGapSrc, 'title' => 'G2'], 'POST', $adminCsrf);
$maG2 = $r['body']['id'];
$r = req('create_card', ['column_id' => $maGapSrc, 'title' => 'G3'], 'POST', $adminCsrf);
$maG3 = $r['body']['id'];

$r = req('move_card', ['id' => $maG2, 'column_id' => $maGapTgt, 'position' => 0], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'move middle gap card out to create a gap');

$r = req('list_cards', ['project_id' => $adminProjectId]);
$maGapCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $maGapSrc));
assert_eq([0, 2], array_map(fn($c) => $c['position'], $maGapCards), 'source now has non-contiguous positions');

$r = req('move_all_cards', ['column_id' => $maGapSrc, 'target_column_id' => $maGapTgt], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'move all cards works with gapped source positions');
assert_eq(2, $r['body']['moved'], 'gapped source moves both remaining cards');

$r = req('list_cards', ['project_id' => $adminProjectId]);
$maGapTgtCards = array_values(array_filter($r['body'], fn($c) => $c['column_id'] == $maGapTgt));
assert_eq(3, count($maGapTgtCards), 'gapped target holds all three cards');
assert_eq($maG1, $maGapTgtCards[0]['id'], 'gapped source keeps order: G1 first');
assert_eq($maG3, $maGapTgtCards[1]['id'], 'gapped source keeps order: G3 second');
assert_eq($maG2, $maGapTgtCards[2]['id'], 'card moved in earlier now sits below the bulk move');
assert_eq([0, 1, 2], array_map(fn($c) => $c['position'], $maGapTgtCards), 'gapped target positions renumbered to 0-2');

$r = req('delete_column', ['id' => $maSrc], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'delete column still works after adding the menu');
$r = req('delete_column', ['id' => $maTgt], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'delete column with cards still works');

// ─── COMMENTS ────────────────────────────────────────────
section('Comments');

// Comment tests run on the member's project: the member is its owner and
// the admin can access every project, so both can comment.
$r = req('create_card', ['column_id' => $memberColId, 'title' => 'Comment test'], 'POST', $adminCsrf);
$commentCardId = $r['body']['id'];

$r = req('create_comment', ['card_id' => $commentCardId, 'content' => 'Admin comment'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can comment');
$adminCommentId = $r['body']['id'];

$r = req('create_comment', ['card_id' => $commentCardId, 'content' => 'Member comment'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can comment');
$memberCommentId = $r['body']['id'];

// Member cannot edit admin's comment
$r = req('update_comment', ['id' => $adminCommentId, 'content' => 'Hacked'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot edit admin comment');

// Member can edit own comment
$r = req('update_comment', ['id' => $memberCommentId, 'content' => 'Edited'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can edit own comment');

// Admin can edit any comment
$r = req('update_comment', ['id' => $memberCommentId, 'content' => 'Admin edit'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can edit any comment');

// list_comments returns comments for a card
$r = req('list_comments', ['card_id' => $commentCardId]);
assert_eq(200, $r['status'], 'list_comments returns 200');
assert_true(is_array($r['body']), 'list_comments returns an array');
assert_true(count($r['body']) >= 2, 'list_comments returns created comments');

// list_comments returns empty array for card with no comments
$emptyCard = req('create_card', ['column_id' => $memberColId, 'title' => 'No comments card'], 'POST', $adminCsrf);
$r = req('list_comments', ['card_id' => $emptyCard['body']['id']]);
assert_eq(200, $r['status'], 'list_comments returns 200 for empty card');
assert_eq(0, count($r['body']), 'list_comments returns empty array for card with no comments');

// list_comments returns 400 for missing card_id
$r = req('list_comments', []);
assert_eq(400, $r['status'], 'list_comments returns 400 for missing card_id');

// list_comments returns 404 for non-existent card
$r = req('list_comments', ['card_id' => 99999]);
assert_eq(404, $r['status'], 'list_comments returns 404 for non-existent card');

// list_comments returns comments with expected fields
$r = req('list_comments', ['card_id' => $commentCardId]);
assert_true(count($r['body']) > 0, 'list_comments returns at least one comment');
$first = $r['body'][0];
assert_true(isset($first['id']), 'comment has id field');
assert_true(isset($first['card_id']), 'comment has card_id field');
assert_true(isset($first['author_name']), 'comment has author_name field');
assert_true(isset($first['content']), 'comment has content field');
assert_true(isset($first['created_at']), 'comment has created_at field');

// delete_comment works
$r = req('delete_comment', ['id' => $adminCommentId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can delete comment');
$r = req('list_comments', ['card_id' => $commentCardId]);
assert_true(count($r['body']) < 2, 'comment was deleted');

// list_cards returns comment_count
$r = req('list_cards', ['project_id' => $memberProjectId]);
assert_eq(200, $r['status'], 'list_cards for comment_count check');
$commentCard = null;
foreach ($r['body'] as $c) {
  if ($c['id'] == $commentCardId) {
    $commentCard = $c;
    break;
  }
}
assert_true($commentCard !== null, 'comment card found in list_cards');
assert_true(array_key_exists('comment_count', $commentCard), 'list_cards returns comment_count field');
assert_eq(1, (int) $commentCard['comment_count'], 'comment_count reflects remaining comments');

// unread_counts excludes own comments
$r = req('create_card', ['column_id' => $memberColId, 'title' => 'Unread test card'], 'POST', $adminCsrf);
$unreadCardId = $r['body']['id'];
$r = req('create_comment', ['card_id' => $unreadCardId, 'content' => 'Admin own comment'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin comments on unread card');
$r = req('unread_counts', ['project_id' => $memberProjectId]);
assert_eq(200, $r['status'], 'unread_counts succeeds');
assert_eq(0, (int) ($r['body'][$unreadCardId] ?? 0), 'own comment does not count as unread');
$r = req('create_comment', ['card_id' => $unreadCardId, 'content' => 'Member comment'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member comments on unread card');
$r = req('unread_counts', ['project_id' => $memberProjectId]);
assert_eq(200, $r['status'], 'unread_counts after other comment');
assert_eq(1, (int) ($r['body'][$unreadCardId] ?? 0), 'other user comment counts as unread');

// list_projects unread counter matches the board (own comments excluded)
$r = req('unread_counts', ['project_id' => $memberProjectId]);
$boardUnreadTotal = array_sum($r['body']);
$r = req('list_projects');
$projectUnread = null;
foreach ($r['body'] as $p) {
  if ($p['id'] === $memberProjectId) {
    $projectUnread = (int) $p['unread_comments'];
    break;
  }
}
assert_true($projectUnread !== null, 'project found in list_projects');
assert_eq($boardUnreadTotal, $projectUnread, 'project unread counter equals board unread total');

// ─── ACCOUNT ─────────────────────────────────────────────
section('Account');

$r = req('account_update', ['name' => 'New Name', 'email' => 'member@test.com'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'member can update name/email');

$r = req('account_update', ['name' => 'X', 'email' => 'admin@test.com'], 'POST', $memberCsrf, $memberCookie);
assert_eq(400, $r['status'], 'cannot use taken email');

$r = req('account_update', ['name' => 'X', 'email' => 'member@test.com', 'password' => 'newpw22', 'current_password' => 'wrong'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'wrong current password rejected');

$r = req('account_update', ['name' => 'X', 'email' => 'member@test.com', 'password' => 'newpw22'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'password change without current password rejected after reset');

$r = req('account_update', ['name' => 'X', 'email' => 'member@test.com', 'password' => 'newpw22', 'current_password' => 'newpass1'], 'POST', $memberCsrf, $memberCookie);
assert_eq(200, $r['status'], 'password change with correct current password');
assert_true(!empty($r['body']['recovery_key']), 'password change returns a rotated recovery key');
$memberRecoveryKey = $r['body']['recovery_key'];

// ─── GUEST ACCESS ────────────────────────────────────────
section('Guest Access');

// Point SMTP at the fake server so OTP emails can be captured.
$r = req('update_smtp_settings', [
  'smtp_host' => '127.0.0.1',
  'smtp_port' => $smtpPort,
  'smtp_user' => '',
  'smtp_pass' => '',
  'smtp_from_email' => 'noreply@test.local',
  'smtp_from_name' => 'Tasssks',
  'smtp_encryption' => 'none',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'configure test SMTP');

// Email is required to create a guest.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Guest User', 'can_comment' => 1], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create guest without email rejected');

$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Guest User', 'can_comment' => 1, 'email' => 'updated@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create guest with email');
$guestId = $r['body']['id'];
assert_true(empty($r['body']['token']), 'guest token is no longer returned');

// Edit guest email and name.
$r = req('update_guest', ['id' => $guestId, 'email' => 'updated2@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update guest email');

$r = req('list_guests', ['project_id' => $adminProjectId]);
$updatedGuest = array_values(array_filter($r['body'], fn($g) => $g['name'] === 'Guest User'))[0] ?? null;
assert_eq('updated2@test.com', $updatedGuest['email'] ?? '', 'guest email updated');

$r = req('update_guest', ['id' => (int)$updatedGuest['id'], 'name' => 'Renamed Guest'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update guest name');

$r = req('list_guests', ['project_id' => $adminProjectId]);
$renamedGuest = array_values(array_filter($r['body'], fn($g) => $g['email'] === 'updated2@test.com'))[0] ?? null;
assert_eq('Renamed Guest', $renamedGuest['name'] ?? '', 'guest name updated');

$r = req('update_guest', ['id' => (int)$renamedGuest['id'], 'email' => 'not-an-email'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid guest email rejected');

$r = req('update_guest', ['id' => (int)$renamedGuest['id'], 'email' => ''], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'empty guest email rejected');

// Legacy guests without an email cannot be saved without adding one.
$legacyDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacyDb->prepare("INSERT INTO guests (project_id, token, name, email) VALUES (?, ?, 'Legacy Guest', '')")
  ->execute([$adminProjectId, 'legacy-' . bin2hex(random_bytes(8))]);
$legacyGuestId = (int) $legacyDb->lastInsertId();
$r = req('update_guest', ['id' => $legacyGuestId, 'name' => 'Renamed Legacy'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'legacy guest update requires an email');
$r = req('update_guest', ['id' => $legacyGuestId, 'name' => 'Renamed Legacy', 'email' => 'legacy@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'legacy guest can be fixed by adding an email');
req('delete_guest', ['id' => $legacyGuestId], 'POST', $adminCsrf);

// Member cannot edit guest on admin project (uses member cookie from earlier login)
$r = req('update_guest', ['id' => (int)$renamedGuest['id'], 'name' => 'Hacked'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot edit guest on admin project');

// Guest with email used by the remaining guest tests.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Email Guest', 'can_comment' => 1, 'email' => 'guest@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create guest with email');

$r = req('list_guests', ['project_id' => $adminProjectId]);
$emailGuest = array_values(array_filter($r['body'], fn($g) => $g['name'] === 'Email Guest'))[0] ?? null;
assert_true(!empty($emailGuest), 'email guest exists in list');
assert_eq('guest@test.com', $emailGuest['email'] ?? '', 'guest email is stored');
assert_true(!isset($emailGuest['token']), 'list_guests does not expose tokens');

// OTP login.
$guestCookie = tempnam(sys_get_temp_dir(), 'kanban_guest_');
$login = guestLogin('guest@test.com', $guestCookie);
assert_eq(200, $login['status'], 'guest OTP login succeeds');
$guestCsrf = $login['csrf'];
$otpCheck = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$otpCheckStmt = $otpCheck->prepare("SELECT COUNT(*) FROM guest_otp_codes WHERE lower(email) = ?");
$otpCheckStmt->execute(['guest@test.com']);
assert_eq(0, (int) $otpCheckStmt->fetchColumn(), 'successful guest login clears OTP request counters');
assert_true(!empty($guestCsrf), 'guest login returns a CSRF token');
$guestProjects = $login['body']['projects'] ?? [];
assert_true(count($guestProjects) >= 1, 'guest login returns projects');
assert_eq('Admin Project', $guestProjects[0]['name'] ?? '', 'guest project list includes the board');

$r = req('auth_status', [], 'GET', '', $guestCookie);
assert_eq(true, $r['body']['guest_authenticated'] ?? false, 'auth_status restores the guest session');

// One email invited to several projects gets a project list.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Multi Guest', 'email' => 'multi@test.com'], 'POST', $adminCsrf);
$multiAdminId = $r['body']['id'];
$r = req('create_guest', ['project_id' => $memberProjectId, 'name' => 'Multi Guest', 'email' => 'multi@test.com'], 'POST', $adminCsrf);
$multiMemberId = $r['body']['id'];
$multiCookie = tempnam(sys_get_temp_dir(), 'kanban_multi_');
$multiLogin = guestLogin('multi@test.com', $multiCookie);
assert_eq(200, $multiLogin['status'], 'multi-project guest login succeeds');
assert_eq(2, count($multiLogin['body']['projects'] ?? []), 'guest login returns every invited project');

// Repeated logins from a multi-project guest must not trip the per-email limit.
$repeatCookie = tempnam(sys_get_temp_dir(), 'kanban_repeat_');
for ($i = 0; $i < 6; $i++) {
  $repeatLogin = guestLogin('multi@test.com', $repeatCookie);
  assert_eq(200, $repeatLogin['status'], 'repeat multi-project login ' . ($i + 1) . ' succeeds');
}
@unlink($repeatCookie);
@unlink($multiCookie);
req('delete_guest', ['id' => $multiAdminId], 'POST', $adminCsrf);
req('delete_guest', ['id' => $multiMemberId], 'POST', $adminCsrf);

// Unknown emails get the same response and no email is sent.
$smtpBefore = count(smtpMessageFiles());
$r = req('guest_otp_request', ['email' => 'nobody@test.com'], 'POST');
assert_eq(200, $r['status'], 'unknown email returns a generic success');
assert_eq($smtpBefore, count(smtpMessageFiles()), 'unknown email does not send a code');

// Unknown emails still consume the rate limit, so 429s do not reveal them.
for ($i = 0; $i < 4; $i++) {
  $r = req('guest_otp_request', ['email' => 'nobody@test.com'], 'POST');
  assert_eq(200, $r['status'], 'unknown email request ' . ($i + 2) . ' allowed');
}
$r = req('guest_otp_request', ['email' => 'nobody@test.com'], 'POST');
assert_eq(429, $r['status'], 'unknown email is rate limited like an invited email');

// Wrong code is rejected, the right code still works, and codes are single use.
$codeCookie = tempnam(sys_get_temp_dir(), 'kanban_otp_');
$smtpBefore = count(smtpMessageFiles());
$r = req('guest_otp_request', ['email' => 'guest@test.com'], 'POST');
assert_eq(200, $r['status'], 'request OTP for existing guest');
$code = waitForOtpCode('guest@test.com', $smtpBefore);
assert_true($code !== '', 'OTP email was captured');
$wrongCode = $code === '000000' ? '111111' : '000000';
$r = req('guest_otp_verify', ['email' => 'guest@test.com', 'code' => $wrongCode], 'POST', '', $codeCookie);
assert_eq(403, $r['status'], 'wrong OTP code rejected');
$r = req('guest_otp_verify', ['email' => 'guest@test.com', 'code' => $code], 'POST', '', $codeCookie);
assert_eq(200, $r['status'], 'correct OTP code works after one wrong attempt');
$r = req('guest_otp_verify', ['email' => 'guest@test.com', 'code' => $code], 'POST', '', $codeCookie);
assert_eq(403, $r['status'], 'used OTP code cannot be reused');
@unlink($codeCookie);

// Deleting a guest revokes access even if a code was already sent.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Revoked Guest', 'email' => 'revoked@test.com'], 'POST', $adminCsrf);
$revokedId = $r['body']['id'];
$smtpBefore = count(smtpMessageFiles());
$r = req('guest_otp_request', ['email' => 'revoked@test.com'], 'POST');
$revokedCode = waitForOtpCode('revoked@test.com', $smtpBefore);
assert_true($revokedCode !== '', 'revoked guest OTP was captured');
$r = req('delete_guest', ['id' => $revokedId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'delete guest');
$revokedCookie = tempnam(sys_get_temp_dir(), 'kanban_revoked_');
$r = req('guest_otp_verify', ['email' => 'revoked@test.com', 'code' => $revokedCode], 'POST', '', $revokedCookie);
assert_eq(403, $r['status'], 'deleted guest cannot use an issued code');

// Re-inviting the same email invalidates codes issued before deletion.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Re-invited Guest', 'email' => 'revoked@test.com'], 'POST', $adminCsrf);
$reinvitedId = $r['body']['id'];
$r = req('guest_otp_verify', ['email' => 'revoked@test.com', 'code' => $revokedCode], 'POST', '', $revokedCookie);
assert_eq(403, $r['status'], 're-invited guest cannot reuse a code issued before deletion');
req('delete_guest', ['id' => $reinvitedId], 'POST', $adminCsrf);
@unlink($revokedCookie);

// OTP request rate limit.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Limit Guest', 'email' => 'limit@test.com'], 'POST', $adminCsrf);
$limitGuestId = $r['body']['id'];
for ($i = 0; $i < 5; $i++) {
  $r = req('guest_otp_request', ['email' => 'limit@test.com'], 'POST');
  assert_eq(200, $r['status'], "OTP request " . ($i + 1) . " allowed");
}
$r = req('guest_otp_request', ['email' => 'limit@test.com'], 'POST');
assert_eq(429, $r['status'], 'OTP request rate limit enforced');
req('delete_guest', ['id' => $limitGuestId], 'POST', $adminCsrf);

// Legacy token links no longer authorize.
$anonCookie = tempnam(sys_get_temp_dir(), 'kanban_anon_');
$r = req('list_cards', ['project_id' => $adminProjectId, 'guest' => 'any-legacy-token'], 'GET', '', $anonCookie);
assert_eq(401, $r['status'], 'legacy guest token query no longer authorizes');
@unlink($anonCookie);

// Guest with email can watch the project.
$r = req('guest_watch', ['project_id' => $adminProjectId], 'POST', $guestCsrf, $guestCookie);
assert_eq(200, $r['status'], 'guest with email can watch project');
$r = req('guest_watch_status', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
assert_eq(true, $r['body']['watching'] ?? false, 'guest watch status is true');
assert_true(($r['body']['count'] ?? 0) >= 1, 'guest watch status includes the watcher count');

$r = req('guest_unwatch', ['project_id' => $adminProjectId], 'POST', $guestCsrf, $guestCookie);
assert_eq(200, $r['status'], 'guest with email can unwatch');

$r = req('auth_status', [], 'GET', '', $guestCookie);
assert_true(!empty($r['body']['guest_login_enabled']), 'auth_status reports guest email login as enabled');

// UI: guest login form exists and token links are gone.
$src = file_get_contents(__DIR__ . '/index.php');
assert_true(str_contains($src, 'id="guest-login-email"'), 'guest login email field exists');
assert_true(str_contains($src, 'id="guest-login-code"'), 'guest login code field exists');
assert_true(str_contains($src, 'id="guest-email-form"'), 'guest email step is separate from the code step');
assert_true(str_contains($src, 'App.cancelGuestCode()'), 'guest OTP cancel button exists');
assert_true(str_contains($src, 'App.resendGuestCode()'), 'guest OTP resend button exists');
assert_true(str_contains($src, 'Code sent by email. Expires in 10 minutes'), 'guest OTP sent copy is concise');
assert_true(str_contains($src, "this.api('guest_otp_request'"), 'guest OTP request is wired');
assert_true(str_contains($src, "this.api('guest_otp_verify'"), 'guest OTP verify is wired');
assert_true(str_contains($src, 'this.projects.some(p => !p.timezone)'), 'guest timezone is written once');
assert_true(str_contains($src, 'if (window.location.hash)'), 'guest session honors deep links');
assert_true(!str_contains($src, 'Copy Link'), 'guest copy-link button removed');
assert_true(!str_contains($src, '?guest='), 'guest token URLs removed');

// Guest comment ownership is by guest ID, not display name: a guest named
// exactly like the admin must not modify the admin's comments.
$r = req('create_guest', ['project_id' => $memberProjectId, 'name' => 'Admin', 'can_comment' => 1, 'email' => 'impersonator@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create same-name guest');
$sameNameGuestId = (int) $r['body']['id'];
$sameNameCookie = tempnam(sys_get_temp_dir(), 'kanban_samename_');
$sameNameLogin = guestLogin('impersonator@test.com', $sameNameCookie);
assert_eq(200, $sameNameLogin['status'], 'same-name guest OTP login succeeds');
$sameNameCsrf = $sameNameLogin['csrf'];
assert_eq($sameNameGuestId, (int) ($sameNameLogin['body']['projects'][0]['guest_id'] ?? 0), 'guest project exposes guest_id for UI ownership');

$r = req('create_comment', ['card_id' => $commentCardId, 'content' => 'Admin only comment'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin comment for guest impersonation check');
$adminOnlyCommentId = $r['body']['id'];

$r = req('update_comment', ['id' => $adminOnlyCommentId, 'content' => 'Hacked by guest'], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(403, $r['status'], 'guest named like admin cannot edit admin comment');
$r = req('delete_comment', ['id' => $adminOnlyCommentId], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(403, $r['status'], 'guest named like admin cannot delete admin comment');

$r = req('create_comment', ['card_id' => $commentCardId, 'content' => 'Guest own comment'], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(200, $r['status'], 'guest can create own comment');
$guestOwnCommentId = $r['body']['id'];
$r = req('list_comments', ['card_id' => $commentCardId], 'GET', '', $sameNameCookie);
$guestOwn = array_values(array_filter($r['body'], fn($c) => $c['id'] == $guestOwnCommentId))[0] ?? null;
assert_eq($sameNameGuestId, (int) ($guestOwn['guest_id'] ?? 0), 'guest comment stores guest_id');
assert_true(empty($guestOwn['user_id']), 'guest comment has no user_id');

$r = req('update_comment', ['id' => $guestOwnCommentId, 'content' => 'Guest edited own comment'], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(200, $r['status'], 'guest can edit own comment');

// Legacy guest comments (guest_id NULL) are not guest-editable, even with a
// matching display name; admin moderation still works.
$legacyCommentDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacyCommentDb->prepare("INSERT INTO comments (card_id, user_id, guest_id, author_name, content) VALUES (?, NULL, NULL, 'Admin', 'Legacy guest comment')")
  ->execute([$commentCardId]);
$legacyCommentId = (int) $legacyCommentDb->lastInsertId();
$r = req('update_comment', ['id' => $legacyCommentId, 'content' => 'Hacked legacy'], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(403, $r['status'], 'guest cannot edit legacy comment without guest_id');
$r = req('delete_comment', ['id' => $legacyCommentId], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(403, $r['status'], 'guest cannot delete legacy comment without guest_id');
$r = req('delete_comment', ['id' => $legacyCommentId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can still moderate legacy comment');

// Revoking can_comment also revokes update/delete of the guest's own comment.
$r = req('update_guest', ['id' => $sameNameGuestId, 'can_comment' => 0], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'revoke guest can_comment');
$r = req('update_comment', ['id' => $guestOwnCommentId, 'content' => 'Edited without permission'], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(403, $r['status'], 'guest without can_comment cannot update own comment');
$r = req('delete_comment', ['id' => $guestOwnCommentId], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(403, $r['status'], 'guest without can_comment cannot delete own comment');

$r = req('update_guest', ['id' => $sameNameGuestId, 'can_comment' => 1], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'restore guest can_comment');
$r = req('delete_comment', ['id' => $guestOwnCommentId], 'POST', $sameNameCsrf, $sameNameCookie);
assert_eq(200, $r['status'], 'guest can delete own comment');
req('delete_comment', ['id' => $adminOnlyCommentId], 'POST', $adminCsrf);
req('delete_guest', ['id' => $sameNameGuestId], 'POST', $adminCsrf);
@unlink($sameNameCookie);

// ─── WEBHOOKS ───────────────────────────────────────────
section('Webhooks');

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list webhooks returns 200');
assert_eq(0, count($r['body']), 'no webhooks initially');

$r = req('create_webhook', ['project_id' => $adminProjectId, 'url' => 'https://1.1.1.1/hook', 'type' => 'slack'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create webhook succeeds');
$webhookId = $r['body']['id'];

$r = req('create_webhook', ['project_id' => $adminProjectId, 'url' => 'not-a-url', 'type' => 'generic'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid URL rejected');

// SSRF protection: no loopback, private, file, gopher, or dict URLs.
foreach (
  [
    'http://127.0.0.1/hook',
    'http://localhost/hook',
    'http://169.254.169.254/latest/meta-data/',
    'http://100.100.100.200/latest/meta-data/',
    'http://198.18.0.1/hook',
    'file:///etc/passwd',
    'gopher://127.0.0.1:6379/_PING',
    'dict://127.0.0.1:11211/stat',
  ] as $unsafeUrl
) {
  $r = req('create_webhook', ['project_id' => $adminProjectId, 'url' => $unsafeUrl, 'type' => 'generic'], 'POST', $adminCsrf);
  assert_eq(400, $r['status'], "unsafe webhook URL rejected: $unsafeUrl");
}

$r = req('update_webhook', ['id' => $webhookId, 'url' => 'file:///etc/passwd'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'unsafe webhook URL rejected on update');

$r = req('create_webhook', ['project_id' => $adminProjectId, 'url' => 'https://example.com', 'type' => 'invalid'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid type rejected');

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq(1, count($r['body']), 'one webhook after create');
assert_eq('slack', $r['body'][0]['type'], 'webhook type is slack');
assert_eq(1, (int)$r['body'][0]['enabled'], 'webhook enabled by default');

$r = req('toggle_webhook', ['id' => $webhookId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'toggle webhook succeeds');

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq(0, (int)$r['body'][0]['enabled'], 'webhook disabled after toggle');

$r = req('toggle_webhook', ['id' => $webhookId], 'POST', $adminCsrf);
$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq(1, (int)$r['body'][0]['enabled'], 'webhook re-enabled after second toggle');

$r = req('delete_webhook', ['id' => $webhookId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'delete webhook succeeds');

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq(0, count($r['body']), 'no webhooks after delete');

// Member cannot manage webhooks on admin project
$memberCookie2 = tempnam(sys_get_temp_dir(), 'kanban_member2_');
$r = req('auth_login', ['email' => 'member@test.com', 'password' => 'newpw22'], 'POST', '', $memberCookie2);
$memberCsrf2 = $r['body']['csrf_token'];

$r = req('create_webhook', ['project_id' => $adminProjectId, 'url' => 'https://evil.com/hook', 'type' => 'generic'], 'POST', $memberCsrf2, $memberCookie2);
assert_eq(403, $r['status'], 'member cannot add webhook to admin project');

// Webhook UX: create with Telegram fields, update, test
$r = req('create_webhook', [
  'project_id' => $adminProjectId,
  'type' => 'telegram',
  'bot_token' => '123456:ABC-DEF',
  'chat_id' => '-1001234567890',
  'message_template' => '*{{event}}*: {{project}}',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create telegram webhook with bot_token and chat_id');
$telegramHookId = $r['body']['id'];

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq(1, count($r['body']), 'one webhook after telegram create');
assert_eq('telegram', $r['body'][0]['type'], 'webhook type is telegram');
assert_eq('123456:ABC-DEF', $r['body'][0]['bot_token'], 'bot_token stored');
assert_eq('-1001234567890', $r['body'][0]['chat_id'], 'chat_id stored');

$r = req('update_webhook', [
  'id' => $telegramHookId,
  'message_template' => '{{event}} in {{project}}',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update webhook message_template');

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq('{{event}} in {{project}}', $r['body'][0]['message_template'], 'message_template updated');

$r = req('test_webhook', ['id' => $telegramHookId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'test webhook succeeds');

$r = req('delete_webhook', ['id' => $telegramHookId], 'POST', $adminCsrf);

// Create webhook with message_template (Slack)
$r = req('create_webhook', [
  'project_id' => $adminProjectId,
  'url' => 'https://1.1.1.1/hook',
  'type' => 'slack',
  'message_template' => '*{{event}}*: {{project}}',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create slack webhook with message_template');
$slackHookId = $r['body']['id'];

$r = req('list_webhooks', ['project_id' => $adminProjectId]);
assert_eq('*{{event}}*: {{project}}', $r['body'][0]['message_template'], 'slack message_template stored');

$r = req('delete_webhook', ['id' => $slackHookId], 'POST', $adminCsrf);

// ─── WATCHERS ───────────────────────────────────────────
section('Watchers');

$r = req('create_card', ['column_id' => $colId, 'title' => 'Watcher test card'], 'POST', $adminCsrf);
$watchCardId = $r['body']['id'];

$r = req('watch', ['project_id' => $adminProjectId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'watch project succeeds');

$r = req('list_watchers', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list project watchers');
assert_true(count($r['body']) >= 1, 'at least one watcher on project');

$r = req('watch', ['project_id' => $adminProjectId, 'card_id' => $watchCardId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'watch card succeeds');

$r = req('list_watchers', ['project_id' => $adminProjectId, 'card_id' => $watchCardId]);
assert_true(count($r['body']) >= 1, 'watcher visible on card');

$r = req('unwatch', ['project_id' => $adminProjectId, 'card_id' => $watchCardId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'unwatch card succeeds');

$r = req('unwatch', ['project_id' => $adminProjectId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'unwatch project succeeds');

// Unauthenticated cannot watch
$anonWatchCookie = tempnam(sys_get_temp_dir(), 'kanban_anonwatch_');
$r = req('watch', ['project_id' => $adminProjectId], 'POST', '', $anonWatchCookie);
assert_eq(403, $r['status'], 'unauthenticated cannot watch');
@unlink($anonWatchCookie);

// ─── NOTIFICATION SETTINGS ──────────────────────────────
section('Notification Settings');

$r = req('get_notification_settings');
assert_eq(200, $r['status'], 'get notification settings');
assert_eq('immediate', $r['body']['delivery'], 'default delivery is immediate');

$r = req('update_notification_settings', ['email' => 'notify@test.com', 'delivery' => 'daily'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update notification settings');

$r = req('get_notification_settings');
assert_eq('notify@test.com', $r['body']['email'], 'email saved');
assert_eq('daily', $r['body']['delivery'], 'delivery mode saved');

$r = req('update_notification_settings', ['email' => 'bad-email', 'delivery' => 'immediate'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid email rejected');

$r = req('update_notification_settings', ['email' => '', 'delivery' => 'invalid'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid delivery mode rejected');

$r = req('update_notification_settings', ['email' => '', 'delivery' => 'immediate'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'can clear notification email');

// ─── GUEST CARD CREATION & SORTING ──────────────────────
section('Guest Card Creation & Sorting');

$r = req('update_project', ['id' => $adminProjectId, 'guest_can_create_cards' => 1, 'guest_can_sort_cards' => 1], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'enable guest permissions');

$r = req('create_card', ['column_id' => $colId, 'title' => 'Guest card'], 'POST', $guestCsrf, $guestCookie);
assert_eq(200, $r['status'], 'guest can create card in first column');
$guestCardId = $r['body']['id'] ?? 0;
assert_true($guestCardId > 0, 'guest card has an ID');

// Guest cannot create in second column
$r = req('list_columns', ['project_id' => $adminProjectId]);
$secondColId = $r['body'][1]['id'] ?? 0;
$r = req('create_card', ['column_id' => $secondColId, 'title' => 'Bad card'], 'POST', $guestCsrf, $guestCookie);
assert_eq(403, $r['status'], 'guest cannot create card in second column');

// ─── CARD METADATA ──────────────────────────────────────
section('Card Metadata');

$r = req('list_cards', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list cards');
$testCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $watchCardId))[0] ?? null;
assert_true(!empty($testCard['created_at']), 'card has created_at');
assert_true(!empty($testCard['updated_at']), 'card has updated_at');
assert_true(array_key_exists('author_name', $testCard), 'card has author_name field');

// ─── SMTP SETTINGS ──────────────────────────────────────
section('SMTP Settings');

// Reset SMTP so the default-state assertions are deterministic.
$r = req('update_smtp_settings', [
  'smtp_host' => '',
  'smtp_port' => 587,
  'smtp_user' => '',
  'smtp_from_email' => '',
  'smtp_from_name' => '',
  'smtp_encryption' => 'tls',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'reset SMTP settings for test');

// Only admin can manage SMTP
$r = req('get_smtp_settings', [], 'GET', '', $memberCookie2);
assert_eq(403, $r['status'], 'member cannot get SMTP settings');

$r = req('get_smtp_settings');
assert_eq(200, $r['status'], 'admin can get SMTP settings');
assert_eq('', $r['body']['smtp_host'] ?? '', 'SMTP host empty by default');
assert_eq('', $r['body']['smtp_from_email'] ?? '', 'SMTP from_email empty by default');

$r = req('update_smtp_settings', [
  'smtp_host' => 'smtp.example.com',
  'smtp_port' => 587,
  'smtp_user' => 'user@example.com',
  'smtp_pass' => 'secret123',
  'smtp_from_email' => 'noreply@example.com',
  'smtp_from_name' => 'Tasssks',
  'smtp_encryption' => 'tls',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin can save SMTP settings');

$r = req('get_smtp_settings');
assert_eq('smtp.example.com', $r['body']['smtp_host'], 'SMTP host saved');
assert_eq(587, (int)$r['body']['smtp_port'], 'SMTP port saved');
assert_eq('user@example.com', $r['body']['smtp_user'], 'SMTP user saved');
assert_eq('noreply@example.com', $r['body']['smtp_from_email'], 'SMTP from_email saved');
assert_eq('Tasssks', $r['body']['smtp_from_name'], 'SMTP from_name saved');
assert_eq('tls', $r['body']['smtp_encryption'], 'SMTP encryption saved');

// Password should not be returned in plain
assert_true(!empty($r['body']['smtp_pass_set']), 'SMTP password is set (masked)');

$r = req('update_smtp_settings', ['smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_encryption' => 'invalid'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid encryption rejected');

$r = req('update_smtp_settings', [], 'POST', $memberCsrf2, $memberCookie2);
assert_eq(403, $r['status'], 'member cannot update SMTP settings');

// Restore the fake SMTP server for the remaining guest OTP tests.
$r = req('update_smtp_settings', [
  'smtp_host' => '127.0.0.1',
  'smtp_port' => $smtpPort,
  'smtp_user' => '',
  'smtp_from_email' => 'noreply@test.local',
  'smtp_from_name' => 'Tasssks',
  'smtp_encryption' => 'none',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'restore test SMTP');

// ─── SEND NOTIFICATIONS (IMMEDIATE) ─────────────────────
section('Send Notifications (Immediate)');

// Set admin notification to immediate
$r = req('update_notification_settings', ['email' => 'admin@test.com', 'delivery' => 'immediate'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'set delivery to immediate');

// Watch the project so admin gets notifications
$r = req('watch', ['project_id' => $adminProjectId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin watches project for notifications');
$r = req('watch', ['project_id' => $memberProjectId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin watches member project for notifications');

// Create a card to generate a notification (in the member's own project)
$r = req('create_card', ['column_id' => $memberColId, 'title' => 'Immediate test card'], 'POST', $memberCsrf2, $memberCookie2);
assert_eq(200, $r['status'], 'member creates card in own project (triggers notification)');

// send_notifications only processes immediate users
$r = req('send_notifications', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'send_notifications endpoint returns 200');
assert_true(isset($r['body']['processed']), 'send_notifications reports processed count');
assert_true($r['body']['processed'] >= 1, 'immediate user processed');

// send_notifications skips daily users
$r = req('send_notifications', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'second call succeeds');
assert_eq(0, $r['body']['processed'], 'no pending immediate after first run');

// ─── SEND DIGEST (DAILY) ────────────────────────────────
section('Send Digest (Daily)');

// Switch to daily
$r = req('update_notification_settings', ['email' => 'admin@test.com', 'delivery' => 'daily'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'switch to daily delivery');

$r = req('create_card', ['column_id' => $memberColId, 'title' => 'Daily test card'], 'POST', $memberCsrf2, $memberCookie2);
assert_eq(200, $r['status'], 'another card triggers notification');

// send_notifications should NOT process daily users
$r = req('send_notifications', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'send_notifications with daily user');
assert_eq(0, $r['body']['processed'], 'send_notifications skips daily users');

// send_digest processes daily users
$r = req('send_digest', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'send_digest endpoint returns 200');
assert_true(isset($r['body']['processed']), 'send_digest reports processed count');
assert_true($r['body']['processed'] >= 1, 'daily user processed by digest');

// After digest, nothing pending
$r = req('send_digest', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'second digest call succeeds');
assert_eq(0, $r['body']['processed'], 'no pending after digest');

// last_digest_at is set after digest runs
$r = req('get_smtp_settings');
assert_true(!empty($r['body']['last_digest_at']), 'last_digest_at set after digest');

// Unauthenticated digest without token is rejected
$noAuthCookie = tempnam(sys_get_temp_dir(), 'kanban_noauth_');
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "http://localhost:$TEST_PORT/?action=send_digest",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $noAuthCookie,
  CURLOPT_COOKIEJAR => $noAuthCookie,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(405, $httpCode, 'unauthenticated digest without token requires POST');
@unlink($noAuthCookie);

// Cron token auth
$r = req('generate_cron_token', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'generate cron token succeeds');
$cronToken = $r['body']['token'];
assert_true(strlen($cronToken) >= 16, 'cron token is long enough');

// Digest via cron token (unauthenticated session)
$anonCookie = tempnam(sys_get_temp_dir(), 'kanban_anon_');
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "http://localhost:$TEST_PORT/?action=send_digest&cron_token=$cronToken",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $anonCookie,
  CURLOPT_COOKIEJAR => $anonCookie,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$digestBody = json_decode(substr($response, $headerSize), true);
curl_close($ch);
assert_eq(200, $httpCode, 'digest via cron token succeeds');
assert_true(isset($digestBody['processed']), 'cron token digest returns processed');

// Invalid cron token
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "http://localhost:$TEST_PORT/?action=send_digest&cron_token=invalid",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $anonCookie,
  CURLOPT_COOKIEJAR => $anonCookie,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(403, $httpCode, 'invalid cron token rejected');
@unlink($anonCookie);

// ─── WATCHER COUNTS ─────────────────────────────────────
section('Watcher Counts');

// Admin is watching the project (from earlier test)
$r = req('list_projects');
assert_eq(200, $r['status'], 'list projects with watch data');
$proj = array_values(array_filter($r['body'], fn($p) => $p['id'] === $adminProjectId))[0] ?? null;
assert_true(isset($proj['watcher_count']), 'project has watcher_count field');
assert_true($proj['watcher_count'] >= 1, 'project watcher_count is at least 1');
assert_true(isset($proj['is_watching']), 'project has is_watching field');
assert_eq(true, (bool)$proj['is_watching'], 'admin is watching the project');

// Have the email guest re-watch for combined count test
$r = req('guest_watch', ['project_id' => $adminProjectId], 'POST', $guestCsrf, $guestCookie);
assert_eq(200, $r['status'], 'guest re-watch for combined count');

// list_watchers includes both users and guests
$r = req('list_watchers', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list_watchers returns combined');
$userWatchers = array_filter($r['body'], fn($w) => ($w['type'] ?? '') === 'user');
$guestWatchers = array_filter($r['body'], fn($w) => ($w['type'] ?? '') === 'guest');
assert_true(count($userWatchers) >= 1, 'list_watchers includes user watchers');
assert_true(count($guestWatchers) >= 1, 'list_watchers includes guest watchers');
assert_true(count($r['body']) >= 2, 'total watchers includes users + guests');

// Check cards have watcher data
$r = req('list_cards', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list cards with watch data');
$card = array_values(array_filter($r['body'], fn($c) => $c['id'] == $watchCardId))[0] ?? null;
assert_true(isset($card['watcher_count']), 'card has watcher_count field');
assert_true(isset($card['is_watching']), 'card has is_watching field');

// Watch a card and verify count
$r = req('watch', ['project_id' => $adminProjectId, 'card_id' => $watchCardId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'watch card for count test');

$r = req('list_cards', ['project_id' => $adminProjectId]);
$card = array_values(array_filter($r['body'], fn($c) => $c['id'] == $watchCardId))[0] ?? null;
assert_true($card['watcher_count'] >= 1, 'card watcher_count after watch');
assert_eq(true, (bool)$card['is_watching'], 'card is_watching is true');

// Unwatch and verify
$r = req('unwatch', ['project_id' => $adminProjectId, 'card_id' => $watchCardId], 'POST', $adminCsrf);
$r = req('list_cards', ['project_id' => $adminProjectId]);
$card = array_values(array_filter($r['body'], fn($c) => $c['id'] == $watchCardId))[0] ?? null;
assert_eq(false, (bool)$card['is_watching'], 'card is_watching false after unwatch');

// ─── SECURITY: HEADERS ──────────────────────────────────
section('Security Headers');

$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_NOBODY => true,
]);
$headResponse = curl_exec($ch);
curl_close($ch);

assert_true(stripos($headResponse, 'X-Frame-Options: DENY') !== false, 'X-Frame-Options header present');
assert_true(stripos($headResponse, 'X-Content-Type-Options: nosniff') !== false, 'X-Content-Type-Options header present');
assert_true(stripos($headResponse, 'Referrer-Policy: strict-origin-when-cross-origin') !== false, 'Referrer-Policy header present');
assert_true(stripos($headResponse, 'Content-Security-Policy') !== false, 'Content-Security-Policy header present');
assert_true(stripos($headResponse, "object-src 'none'") !== false, 'CSP blocks plugins');
assert_true(stripos($headResponse, "frame-ancestors 'none'") !== false, 'CSP blocks framing');
assert_true(stripos($headResponse, 'X-Powered-By') === false, 'X-Powered-By header removed');
assert_true(stripos($headResponse, 'HttpOnly') !== false, 'Session cookie has HttpOnly flag');
assert_true(stripos($headResponse, 'SameSite=Lax') !== false, 'Session cookie allows top-level mobile navigations');
assert_true((bool) preg_match('/Set-Cookie:[^\r\n]*Max-Age=\d+/i', $headResponse), 'Session cookie persists across browser restarts');

// ─── SECURITY: SENSITIVE FILE ACCESS ────────────────────
section('Sensitive File Blocking');

$sensitiveFiles = [
  'tasssks.sqlite',
  'test.sqlite',
  'data.db',
  'tasssks.sqlite-wal',
  'tasssks.sqlite-shm',
  'tasssks.sqlite-journal',
  'test.sqlite-wal',
  'test.sqlite-shm',
  '.env',
  '.git/config',
  'index.php.bak',
  'tests.php',
  'setup-token.txt',
  '.server.log',
  '.server.pid',
  'app.log',
  'app.pid',
  // Subdirectory installs and suffix variants (matched by basename)
  'sub/tests.php',
  'tasssks/tests.php',
  'sub/tasssks.sqlite',
  'sub/tasssks.sqlite-wal',
  'sub/custom.sqlite3',
  '.env.local',
  'sub/.env.production',
  'index.php~',
  'sub/index.php.orig',
  'sub/index.php.swp',
  'sub/index.php.bak',
  'sub/.server.log',
  'sub/uploads/secret.txt',
];
foreach ($sensitiveFiles as $f) {
  $ch = curl_init();
  curl_setopt_array($ch, [
    CURLOPT_URL => "$BASE/$f",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => false,
  ]);
  curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  assert_eq(403, $code, "access to $f blocked");
}

// A real .server.log in the docroot (Justfile background mode; may contain
// dev OTPs) must not be served even though the file exists.
$serverLog = __DIR__ . '/.server.log';
$serverLogCreated = false;
if (!file_exists($serverLog)) {
  file_put_contents($serverLog, "Guest OTP for leak@test.com: 123456\n");
  $serverLogCreated = true;
}
$ch = curl_init();
curl_setopt_array($ch, [CURLOPT_URL => "$BASE/.server.log", CURLOPT_RETURNTRANSFER => true]);
$serverLogBody = curl_exec($ch);
$serverLogCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($serverLogCreated) @unlink($serverLog);
assert_eq(403, $serverLogCode, 'existing .server.log blocked');
assert_true(!str_contains((string) $serverLogBody, '123456'), '.server.log contents not leaked');

$htaccess = (string) @file_get_contents(__DIR__ . '/.htaccess');
assert_true(
  str_contains($htaccess, 'log|pid') && str_contains($htaccess, '\\.server'),
  '.htaccess denies log/pid and .server.* files'
);

// Protective files + DB permissions: upload dir gets a deny-all .htaccess
// and an index.html; the DB (which holds plaintext secrets) is 0600.
assert_true(file_exists($TEST_UPLOAD_DIR . '/.htaccess'), 'upload dir has protective .htaccess');
assert_true(str_contains(file_get_contents($TEST_UPLOAD_DIR . '/.htaccess'), 'Require all denied'), 'upload .htaccess denies all');
assert_true(file_exists($TEST_UPLOAD_DIR . '/index.html'), 'upload dir has protective index.html');
clearstatcache();
assert_eq(0600, fileperms($TEST_DB) & 0777, 'database file permissions are 0600');
assert_true(!file_exists($TEST_DB . '-wal') || (fileperms($TEST_DB . '-wal') & 0777) === 0600, 'WAL sidecar permissions are 0600 when present');
assert_true(!file_exists($TEST_DB . '-shm') || (fileperms($TEST_DB . '-shm') & 0777) === 0600, 'SHM sidecar permissions are 0600 when present');

// A separate DB directory (custom name, outside the app dir) and a
// not-yet-existing upload directory get the same protection on first use.
$protectDir = sys_get_temp_dir() . '/tasssks_test_protect_' . getmypid();
@mkdir($protectDir, 0755, true);
$protectDb = $protectDir . '/datafile';
$protectUploads = $protectDir . '/up';
$protectPort = 0;
for ($p = $TEST_PORT + 3; $p < $TEST_PORT + 20; $p++) {
  $probe = @fsockopen('localhost', $p);
  if (!$probe) {
    $protectPort = $p;
    break;
  }
  fclose($probe);
}
$protectProc = proc_open(
  sprintf(
    'TASSSKS_DB_FILE=%s TASSSKS_UPLOAD_DIR=%s php -S localhost:%d -t %s %s/index.php',
    escapeshellarg($protectDb),
    escapeshellarg($protectUploads),
    $protectPort,
    escapeshellarg(__DIR__),
    escapeshellarg(__DIR__)
  ),
  [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
  $protectPipes
);
$protectReady = false;
for ($i = 0; $i < 50; $i++) {
  $sock = @fsockopen('localhost', $protectPort, $errno, $errstr, 0.1);
  if ($sock) {
    fclose($sock);
    $protectReady = true;
    break;
  }
  usleep(100_000);
}
assert_true($protectReady, 'protective-files test server started');
$ch = curl_init("http://localhost:$protectPort/?action=auth_status");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_exec($ch);
curl_close($ch);
stopServerProcess($protectProc, $protectPort);
clearstatcache();
assert_true(file_exists($protectDir . '/.htaccess'), 'separate DB dir has protective .htaccess');
assert_true(str_contains(file_get_contents($protectDir . '/.htaccess'), 'Require all denied'), 'DB dir .htaccess denies all');
assert_true(file_exists($protectDir . '/index.html'), 'separate DB dir has protective index.html');
assert_true(file_exists($protectUploads . '/.htaccess'), 'created upload dir has protective .htaccess');
assert_true(file_exists($protectUploads . '/index.html'), 'created upload dir has protective index.html');
assert_eq(0600, fileperms($protectDb) & 0777, 'custom-named database file permissions are 0600');
$protectFiles = new RecursiveIteratorIterator(
  new RecursiveDirectoryIterator($protectDir, RecursiveDirectoryIterator::SKIP_DOTS),
  RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($protectFiles as $file) {
  $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($protectDir);

// tests.php itself must refuse to run over HTTP even when served directly
// (no index.php router in front of it).
$directPort = 0;
for ($p = $TEST_PORT + 30; $p < $TEST_PORT + 45; $p++) {
  $probe = @fsockopen('localhost', $p);
  if (!$probe) {
    $directPort = $p;
    break;
  }
  fclose($probe);
}
$directProc = proc_open(
  sprintf('php -S localhost:%d -t %s', $directPort, escapeshellarg(__DIR__)),
  [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
  $directPipes
);
$directReady = false;
for ($i = 0; $i < 50; $i++) {
  $sock = @fsockopen('localhost', $directPort, $errno, $errstr, 0.1);
  if ($sock) {
    fclose($sock);
    $directReady = true;
    break;
  }
  usleep(100_000);
}
$ch = curl_init();
curl_setopt_array($ch, [CURLOPT_URL => "http://localhost:$directPort/tests.php", CURLOPT_RETURNTRANSFER => true]);
$directBody = $directReady ? curl_exec($ch) : '';
$directCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
stopServerProcess($directProc, $directPort);
assert_eq(404, $directCode, 'tests.php blocked over HTTP without router');
assert_true(!str_contains((string) $directBody, 'Tasssks Test Suite'), 'tests.php does not run over HTTP');

// ─── RECOVERY KEY ───────────────────────────────────────────
section('Recovery Key');

// Login with recovery key (admin)
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'recovery_key' => $setupRecoveryKey], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'recovery key login succeeds');
assert_true(!empty($r['body']['recovery_key']), 'recovery key login returns new key');
assert_true($r['body']['recovery_key'] !== $setupRecoveryKey, 'new key differs from old key');
$rotatedKey = $r['body']['recovery_key'];
$rkCsrf = $r['body']['csrf_token'];

// Old key no longer works
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'recovery_key' => $setupRecoveryKey], 'POST', '', $rkCookie);
assert_eq(403, $r['status'], 'old recovery key rejected after rotation');

// New rotated key works
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'recovery_key' => $rotatedKey], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'rotated recovery key works');
$rotatedKey2 = $r['body']['recovery_key'];
$rkCsrf = $r['body']['csrf_token'];

// Wrong recovery key fails
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'recovery_key' => 'deadbeefdeadbeefdeadbeefdeadbeef'], 'POST', '', $rkCookie);
assert_eq(403, $r['status'], 'wrong recovery key returns 403');

// Recovery key with dashes (formatted) works
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$formatted = implode('-', str_split(strtoupper($rotatedKey2), 4));
$r = req('auth_login', ['email' => 'admin@test.com', 'recovery_key' => $formatted], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'formatted recovery key (with dashes) works');
$rkCsrf = $r['body']['csrf_token'];

// While the forced reset is pending, other account actions are refused.
$r = req('regenerate_recovery_key', ['password' => 'admin123'], 'POST', $rkCsrf, $rkCookie);
assert_eq(403, $r['status'], 'regenerate recovery key blocked while password reset pending');
assert_eq('password_reset_required', $r['body']['code'] ?? null, 'blocked regenerate returns password_reset_required code');

// Complete the forced reset (keeping the same password), then regenerate.
$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com', 'password' => 'admin123'], 'POST', $rkCsrf, $rkCookie);
assert_eq(200, $r['status'], 'forced reset completion after recovery login succeeds');

// Regenerate recovery key from account
$r = req('regenerate_recovery_key', ['password' => 'admin123'], 'POST', $rkCsrf, $rkCookie);
assert_eq(200, $r['status'], 'regenerate recovery key succeeds');
assert_true(!empty($r['body']['recovery_key']), 'regenerate returns new key');
$regenKey = $r['body']['recovery_key'];

// Regenerate with wrong password fails
$r = req('regenerate_recovery_key', ['password' => 'wrongpass'], 'POST', $rkCsrf, $rkCookie);
assert_eq(403, $r['status'], 'regenerate with wrong password fails');

// Login with regenerated key works
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'recovery_key' => $regenKey], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'regenerated key login works');
$afterRegenKey = $r['body']['recovery_key'];

// Recovery key in password field (fallback)
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'password' => $afterRegenKey], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'recovery key in password field works');
assert_true(!empty($r['body']['recovery_key']), 'password-field fallback rotates key');
$fallbackKey = $r['body']['recovery_key'];

// Formatted key (with dashes) in password field also works
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$formattedFallback = implode('-', str_split(strtoupper($fallbackKey), 4));
$r = req('auth_login', ['email' => 'admin@test.com', 'password' => $formattedFallback], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'formatted key in password field works');
assert_true(!empty($r['body']['recovery_key']), 'formatted fallback rotates key');

// Password reset after recovery key login
assert_true(!empty($r['body']['password_reset']), 'recovery login sets password_reset flag');
$rkCsrf2 = $r['body']['csrf_token'];
$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com', 'password' => 'recovered99'], 'POST', $rkCsrf2, $rkCookie);
assert_eq(200, $r['status'], 'password reset without current password works');

// After reset, current password is required again
$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com', 'password' => 'another1'], 'POST', $rkCsrf2, $rkCookie);
assert_eq(403, $r['status'], 'flag cleared: current password required again');

// New password works for login
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'admin@test.com', 'password' => 'recovered99'], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'new password after recovery works');

// Member recovery key login
@unlink($rkCookie);
$rkCookie = tempnam(sys_get_temp_dir(), 'kanban_rk_');
$r = req('auth_login', ['email' => 'member@test.com', 'recovery_key' => $memberRecoveryKey], 'POST', '', $rkCookie);
assert_eq(200, $r['status'], 'member recovery key login works');
assert_true(!empty($r['body']['recovery_key']), 'member gets rotated key');
assert_true(!empty($r['body']['password_reset']), 'member recovery login sets password_reset');

@unlink($rkCookie);

// Recovery login invalidates older browser sessions.
$r = req('auth_status', [], 'GET', '', $cookieFile);
assert_eq(false, $r['body']['authenticated'], 'recovery login invalidates older admin sessions');
$r = req('auth_status', [], 'GET', '', $memberCookie);
assert_eq(false, $r['body']['authenticated'], 'member recovery login invalidates older member sessions');

// Refresh the admin session used by the remaining tests.
@unlink($cookieFile);
$cookieFile = tempnam(sys_get_temp_dir(), 'kanban_test_');
$r = req('auth_login', ['email' => 'admin@test.com', 'password' => 'recovered99'], 'POST');
assert_eq(200, $r['status'], 'admin re-login after recovery');
$adminCsrf = $r['body']['csrf_token'];

// ─── SECURITY: RATE LIMIT ───────────────────────────────
section('Rate Limit');

$rateCookie = tempnam(sys_get_temp_dir(), 'kanban_rate_');
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?action=auth_status",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $rateCookie,
  CURLOPT_COOKIEJAR => $rateCookie,
]);
$resp = curl_exec($ch);
$hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$rateCsrf = (json_decode(substr($resp, $hs), true))['csrf_token'] ?? '';
curl_close($ch);

for ($i = 0; $i < 16; $i++) {
  $ch = curl_init();
  curl_setopt_array($ch, [
    CURLOPT_URL => "$BASE/?action=auth_login",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['email' => 'rate@test.com', 'password' => 'wrong']),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $rateCsrf"],
    CURLOPT_COOKIEFILE => $rateCookie,
    CURLOPT_COOKIEJAR => $rateCookie,
  ]);
  curl_exec($ch);
  curl_close($ch);
}

$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?action=auth_login",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => json_encode(['email' => 'rate@test.com', 'password' => 'wrong']),
  CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $rateCsrf"],
  CURLOPT_COOKIEFILE => $rateCookie,
  CURLOPT_COOKIEJAR => $rateCookie,
]);
$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(429, $httpCode, 'rate limit enforced after 15 attempts');

// X-Forwarded-For should NOT bypass rate limit
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?action=auth_login",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => json_encode(['email' => 'rate@test.com', 'password' => 'wrong']),
  CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: $rateCsrf", 'X-Forwarded-For: 10.0.0.99'],
  CURLOPT_COOKIEFILE => $rateCookie,
  CURLOPT_COOKIEJAR => $rateCookie,
]);
$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(429, $httpCode, 'X-Forwarded-For does not bypass rate limit');
@unlink($rateCookie);

// The higher per-email global cap (50/15min) still blocks attempts spread
// across many IPs, even though each (IP, email) pair is far below its cap.
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("DELETE FROM login_attempts");
$stmt = $testDb->prepare("INSERT INTO login_attempts (ip, email) VALUES (?, ?)");
for ($i = 0; $i < 50; $i++) $stmt->execute(["10.0.0.$i", 'crossip@test.com']);
$testDb = null;
$r = req('auth_login', ['email' => 'crossip@test.com', 'password' => 'wrong'], 'POST');
assert_eq(429, $r['status'], 'per-email rate limit applies across IPs');

// A successful login for one account must not clear another account's failures.
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("DELETE FROM login_attempts");
$stmt = $testDb->prepare("INSERT INTO login_attempts (ip, email) VALUES (?, ?)");
for ($i = 0; $i < 50; $i++) $stmt->execute(["10.9.0.$i", 'victim@test.com']);
$testDb = null;
$r = req('auth_login', ['email' => 'admin@test.com', 'password' => 'recovered99'], 'POST');
assert_eq(200, $r['status'], 'admin login succeeds during rate limit isolation test');
$adminCsrf = $r['body']['csrf_token'];
$r = req('auth_login', ['email' => 'victim@test.com', 'password' => 'wrong'], 'POST');
assert_eq(429, $r['status'], 'successful login does not clear another account failures');
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("DELETE FROM login_attempts");
$testDb = null;

// CF-Connecting-IP is ignored unless TASSSKS_TRUST_PROXY is enabled, and one
// IP exhausting its (IP, email) pair bucket must not lock the victim out
// from another IP.
$loginWithHeaders = function (string $base, string $email, array $headers): int {
  $ch = curl_init();
  curl_setopt_array($ch, [
    CURLOPT_URL => "$base/?action=auth_login",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'password' => 'wrong']),
    CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
  ]);
  curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return $code;
};
$seedAttempts = function (string $ip, string $email, int $count) use ($TEST_DB): void {
  $db = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $stmt = $db->prepare("INSERT INTO login_attempts (ip, email) VALUES (?, ?)");
  for ($i = 0; $i < $count; $i++) $stmt->execute([$ip, $email]);
};

$seedAttempts('203.0.113.9', 'victim2@test.com', 15);
assert_eq(403, $loginWithHeaders($BASE, 'victim2@test.com', ['CF-Connecting-IP: 203.0.113.9']), 'CF-Connecting-IP ignored when trust proxy is off');

$trustPort = 0;
for ($p = $TEST_PORT + 3; $p < $TEST_PORT + 20; $p++) {
  $probe = @fsockopen('localhost', $p);
  if (!$probe) {
    $trustPort = $p;
    break;
  }
  fclose($probe);
}
$trustProc = proc_open(
  sprintf(
    'TASSSKS_DB_FILE=%s TASSSKS_UPLOAD_DIR=%s TASSSKS_TRUST_PROXY=cloudflare PHP_CLI_SERVER_WORKERS=8 php -S localhost:%d -t %s %s/index.php',
    escapeshellarg($TEST_DB),
    escapeshellarg($TEST_UPLOAD_DIR),
    $trustPort,
    escapeshellarg(__DIR__),
    escapeshellarg(__DIR__)
  ),
  [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
  $trustPipes
);
$trustReady = false;
for ($i = 0; $i < 50; $i++) {
  $sock = @fsockopen('localhost', $trustPort, $errno, $errstr, 0.1);
  if ($sock) {
    fclose($sock);
    $trustReady = true;
    break;
  }
  usleep(100_000);
}
assert_true($trustReady, 'trust-proxy test server started');
$trustBase = "http://localhost:$trustPort";

assert_eq(429, $loginWithHeaders($trustBase, 'victim2@test.com', ['CF-Connecting-IP: 203.0.113.9']), 'CF-Connecting-IP honored when trust proxy is on');
assert_eq(403, $loginWithHeaders($trustBase, 'victim2@test.com', ['CF-Connecting-IP: 198.51.100.7']), 'pair lockout from one IP does not lock victim from another IP');
assert_eq(403, $loginWithHeaders($trustBase, 'victim2@test.com', ['CF-Connecting-IP: not-an-ip']), 'invalid CF-Connecting-IP falls back to REMOTE_ADDR');

// Parallel burst: attempts are reserved atomically before password
// verification, so 20 concurrent guesses against a pair with 10 recorded
// attempts yield exactly 5 verified failures and 15 rejections, and the
// recorded count stops at the 15 cap.
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("DELETE FROM login_attempts");
$testDb = null;
$seedAttempts('203.0.113.50', 'admin@test.com', 10);
$mh = curl_multi_init();
$handles = [];
for ($i = 0; $i < 20; $i++) {
  $ch = curl_init();
  curl_setopt_array($ch, [
    CURLOPT_URL => "$trustBase/?action=auth_login",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['email' => 'admin@test.com', 'password' => 'wrong']),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'CF-Connecting-IP: 203.0.113.50'],
  ]);
  curl_multi_add_handle($mh, $ch);
  $handles[] = $ch;
}
do {
  $status = curl_multi_exec($mh, $running);
  if ($running) curl_multi_select($mh);
} while ($running && $status === CURLM_OK);
$burstCodes = [];
foreach ($handles as $ch) {
  $burstCodes[] = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_multi_remove_handle($mh, $ch);
  curl_close($ch);
}
curl_multi_close($mh);
assert_eq(5, count(array_filter($burstCodes, fn($c) => $c === 403)), 'parallel burst: only cap-remaining attempts reach verification');
assert_eq(15, count(array_filter($burstCodes, fn($c) => $c === 429)), 'parallel burst: excess attempts are rejected');
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$stmt = $testDb->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email = ?");
$stmt->execute(['203.0.113.50', 'admin@test.com']);
assert_eq(15, (int) $stmt->fetchColumn(), 'parallel burst: recorded attempts stop at the pair cap');
$testDb->exec("DELETE FROM login_attempts");
$testDb = null;

stopServerProcess($trustProc, $trustPort);

// OTP code attempts are reserved before verification: the 5th guess
// exhausts the code, after which even the correct code is rejected.
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("DELETE FROM login_attempts");
$testDb->prepare("DELETE FROM guest_otp_codes WHERE lower(email) = ?")->execute(['guest@test.com']);
$testDb->prepare("INSERT INTO guest_otp_codes (email, code_hash, expires_at, attempts, used, ip) VALUES (?, ?, datetime('now', '+10 minutes'), 4, 0, '127.0.0.1')")
  ->execute(['guest@test.com', password_hash('123456', PASSWORD_DEFAULT)]);
$testDb = null;
$r = req('guest_otp_verify', ['email' => 'guest@test.com', 'code' => '000000'], 'POST');
assert_eq(403, $r['status'], 'fifth wrong OTP guess is rejected');
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$row = $testDb->query("SELECT attempts, used FROM guest_otp_codes WHERE lower(email) = 'guest@test.com'")->fetch(PDO::FETCH_ASSOC);
assert_eq(5, (int) $row['attempts'], 'OTP attempt count reaches the 5 cap');
assert_eq(1, (int) $row['used'], 'OTP code is invalidated at the 5-attempt cap');
$testDb = null;
$r = req('guest_otp_verify', ['email' => 'guest@test.com', 'code' => '123456'], 'POST');
assert_eq(403, $r['status'], 'exhausted OTP code rejects even the correct code');
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("DELETE FROM login_attempts");
$testDb->prepare("DELETE FROM guest_otp_codes WHERE lower(email) = ?")->execute(['guest@test.com']);
$testDb = null;

// ─── SECURITY: CSRF ─────────────────────────────────────
section('CSRF Protection');

// Use the existing admin session (already authenticated with valid CSRF)
// POST without CSRF token
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?action=create_project",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => json_encode(['name' => 'CSRF test']),
  CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
  CURLOPT_COOKIEFILE => $cookieFile,
  CURLOPT_COOKIEJAR => $cookieFile,
]);
$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(403, $httpCode, 'POST without CSRF token rejected');

// POST with wrong CSRF token
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?action=create_project",
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => json_encode(['name' => 'CSRF test']),
  CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: invalidtoken'],
  CURLOPT_COOKIEFILE => $cookieFile,
  CURLOPT_COOKIEJAR => $cookieFile,
]);
$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(403, $httpCode, 'POST with wrong CSRF token rejected');

// POST with valid CSRF token
$r = req('create_project', ['name' => 'CSRF valid test'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'POST with valid CSRF token accepted');

// ─── SECURITY: METHOD ENFORCEMENT ────────────────────────
// State-changing actions are POST-only: the SameSite=Lax session cookie
// rides along on top-level GET navigations, so a GET-reachable mutation
// would bypass CSRF entirely.
section('Method Enforcement');

$r = req('get_smtp_settings');
$cronTokenBefore = $r['body']['cron_token'] ?? '';

foreach (['generate_cron_token', 'auth_logout', 'apply_update', 'check_update'] as $mutatingAction) {
  $r = req($mutatingAction);
  assert_eq(405, $r['status'], "GET $mutatingAction rejected with 405");
}

$r = req('get_smtp_settings');
assert_eq($cronTokenBefore, $r['body']['cron_token'] ?? '', 'GET generate_cron_token did not rotate the cron token');

$r = req('auth_status');
assert_eq(true, $r['body']['authenticated'], 'GET auth_logout did not destroy the session');

// Sample card mutation via GET must not mutate either.
$r = req('create_card', ['column_id' => $colId, 'title' => 'Method enforcement card'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create card for method enforcement test');
$methodCardId = $r['body']['id'];

$r = req('delete_card', ['id' => $methodCardId]);
assert_eq(405, $r['status'], 'GET delete_card rejected with 405');

$r = req('list_cards', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'GET list_cards still works');
assert_true(
  in_array($methodCardId, array_column($r['body'], 'id')),
  'GET delete_card did not delete the card'
);

// POST without CSRF is still rejected; POST with CSRF still works.
$r = req('generate_cron_token', [], 'POST');
assert_eq(403, $r['status'], 'POST generate_cron_token without CSRF token rejected');

$r = req('get_smtp_settings');
assert_eq($cronTokenBefore, $r['body']['cron_token'] ?? '', 'CSRF-less POST did not rotate the cron token');

$r = req('generate_cron_token', [], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'POST generate_cron_token with CSRF token accepted');
assert_true(!empty($r['body']['token']) && $r['body']['token'] !== $cronTokenBefore, 'POST with CSRF rotated the cron token');

// Read-only actions stay available via GET.
$r = req('list_projects');
assert_eq(200, $r['status'], 'GET list_projects still works');

// Cron endpoints: a session GET without cron_token is a mutation attempt
// (405). The sessionless cron-token GET is covered by the cron tests above.
$r = req('send_digest');
assert_eq(405, $r['status'], 'GET send_digest with session but no cron token rejected with 405');

// ─── SECURITY: ATTACHMENT CSRF ───────────────────────────
section('Attachment CSRF');

$tmpFile = sys_get_temp_dir() . '/kanban_att_' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($tmpFile, 'test attachment content');

$r = req('create_card', ['column_id' => $colId, 'title' => 'Attachment test card'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create card for attachment test');
$attCardId = $r['body']['id'];

$r = reqUpload('upload_attachment', $tmpFile, $attCardId);
assert_eq(403, $r['status'], 'upload attachment without CSRF token rejected');

$r = reqUpload('upload_attachment', $tmpFile, $attCardId, 'badsigtok');
assert_eq(403, $r['status'], 'upload attachment with wrong CSRF token rejected');

$r = reqUpload('upload_attachment', $tmpFile, $attCardId, $adminCsrf);
assert_eq(200, $r['status'], 'upload attachment with valid CSRF token accepted');
assert_true(!empty($r['body']['id']), 'upload returns attachment id');
$attPath = $r['body']['path'] ?? '';

// Active content and executable extensions are rejected.
$svgFile = sys_get_temp_dir() . '/kanban_att_' . bin2hex(random_bytes(4)) . '.svg';
file_put_contents($svgFile, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
$r = reqUpload('upload_attachment', $svgFile, $attCardId, $adminCsrf);
assert_eq(400, $r['status'], 'SVG upload rejected');

$phpFile = sys_get_temp_dir() . '/kanban_att_' . bin2hex(random_bytes(4)) . '.php5';
file_put_contents($phpFile, '<?php echo 1;');
$r = reqUpload('upload_attachment', $phpFile, $attCardId, $adminCsrf);
assert_eq(400, $r['status'], 'alternative PHP extension rejected');

$noExtFile = sys_get_temp_dir() . '/kanban_att_' . bin2hex(random_bytes(4));
file_put_contents($noExtFile, 'no extension');
$r = reqUpload('upload_attachment', $noExtFile, $attCardId, $adminCsrf);
assert_eq(400, $r['status'], 'upload without an allowed extension rejected');

// Files are only served through ?file= with project authorization.
$fileCookie = tempnam(sys_get_temp_dir(), 'kanban_file_');
$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $fileCookie);
assert_eq(401, $r['status'], 'anonymous cannot list cards to discover file paths');

$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?file=" . urlencode($attPath),
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $fileCookie,
  CURLOPT_COOKIEJAR => $fileCookie,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(401, $httpCode, 'anonymous cannot download an attachment');

$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?file=" . urlencode('/' . $attPath),
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $fileCookie,
  CURLOPT_COOKIEJAR => $fileCookie,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$headers = substr($response, 0, $headerSize);
curl_close($ch);
assert_eq(401, $httpCode, 'leading slash does not bypass file authorization');

$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/?file=" . urlencode($attPath),
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,
  CURLOPT_COOKIEFILE => $guestCookie,
  CURLOPT_COOKIEJAR => $guestCookie,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$headers = substr($response, 0, $headerSize);
curl_close($ch);
assert_eq(200, $httpCode, 'guest with project access can download an attachment');
assert_true(stripos($headers, 'Cache-Control: private') !== false, 'attachment response is private');
assert_true(stripos($headers, 'Content-Security-Policy: sandbox') !== false, 'attachment response is sandboxed');

// Direct /uploads requests are denied, even if the file exists.
$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL => "$BASE/uploads/" . $attPath,
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => false,
]);
curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(403, $httpCode, 'direct upload URL is denied');
@unlink($fileCookie);

$bigFile = sys_get_temp_dir() . '/kanban_big_' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($bigFile, str_repeat('x', 3 * 1024 * 1024));

$r = reqUpload('upload_attachment', $bigFile, $attCardId, $adminCsrf);
assert_eq(400, $r['status'], 'oversized upload rejected');
assert_true(str_contains($r['body']['error'] ?? '', 'too large'), 'oversized upload reports size error');
assert_true(str_contains($r['body']['error'] ?? '', 'max 2MB'), 'oversized upload error states the real limit');

@unlink($bigFile);
@unlink($svgFile);
@unlink($phpFile);
@unlink($noExtFile);
@unlink($tmpFile);

// ─── CLEANUP ─────────────────────────────────────────────
@unlink($memberCookie2);
section('Team Remove');

$r = req('team_remove', ['id' => $memberId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'remove member');

$r = req('team_list');
assert_eq(1, count($r['body']), 'only admin remains');

// Password change/reset invalidates sessions and API tokens.
$r = req('team_add', ['name' => 'Session User', 'email' => 'session@test.com', 'password' => 'session1', 'role' => 'member'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create session test user');
$sessionUserId = $r['body']['id'];
$sessionCookie = tempnam(sys_get_temp_dir(), 'kanban_session_');
$sessionCookie2 = tempnam(sys_get_temp_dir(), 'kanban_session2_');
$r = req('auth_login', ['email' => 'session@test.com', 'password' => 'session1'], 'POST', '', $sessionCookie);
assert_eq(200, $r['status'], 'session test user login');
$sessionCsrf = $r['body']['csrf_token'];
assert_true(!empty($r['body']['password_reset']), 'session test user first login requires password reset');
$r = req('account_update', ['name' => 'Session User', 'email' => 'session@test.com', 'password' => 'session1'], 'POST', $sessionCsrf, $sessionCookie);
assert_eq(200, $r['status'], 'session test user completes forced password reset');
$r = req('auth_login', ['email' => 'session@test.com', 'password' => 'session1'], 'POST', '', $sessionCookie2);
assert_eq(200, $r['status'], 'session test user second login');

$r = req('create_api_token', ['name' => 'Session token'], 'POST', $sessionCsrf, $sessionCookie);
$oldSessionToken = $r['body']['token'] ?? '';

// Changing your own password keeps this session and kills the other sessions/tokens.
$r = req('account_update', ['name' => 'Session User', 'email' => 'session@test.com', 'password' => 'session2', 'current_password' => 'session1'], 'POST', $sessionCsrf, $sessionCookie);
assert_eq(200, $r['status'], 'session test user changes own password');
assert_true(!empty($r['body']['recovery_key']), 'self password change rotates recovery key');
$r = req('auth_status', [], 'GET', '', $sessionCookie);
assert_eq(true, $r['body']['authenticated'], 'current session survives own password change');
$r = req('auth_status', [], 'GET', '', $sessionCookie2);
assert_eq(false, $r['body']['authenticated'], 'other sessions die on own password change');
$r = reqBearer('list_projects', $oldSessionToken);
assert_eq(401, $r['status'], 'own password change revokes existing API tokens');

$r = req('create_api_token', ['name' => 'Session token after change'], 'POST', $sessionCsrf, $sessionCookie);
$sessionToken = $r['body']['token'] ?? '';

$r = req('team_reset_password', ['id' => $sessionUserId, 'password' => 'session3'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin reset session test user password');
$r = req('list_api_tokens', [], 'GET', '', $sessionCookie);
assert_eq(401, $r['status'], 'password reset invalidates old session');
$r = reqBearer('list_projects', $sessionToken);
assert_eq(401, $r['status'], 'password reset revokes existing API tokens');

// The reset clears the recovery key hash; the next login issues a fresh key.
$r = req('auth_login', ['email' => 'session@test.com', 'password' => 'session3'], 'POST', '', $sessionCookie);
assert_eq(200, $r['status'], 'session test user logs in with new password');
assert_true(!empty($r['body']['recovery_key']), 'password reset issues a fresh recovery key on next login');
@unlink($sessionCookie);
@unlink($sessionCookie2);

// ─── SEARCH FEATURE ─────────────────────────────────────
section('Search Feature');

// Fetch raw HTML page to verify search markup and JS are present
$ch = curl_init("$BASE/");
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_COOKIEFILE => $cookieFile,
  CURLOPT_COOKIEJAR => $cookieFile,
]);
$html = curl_exec($ch);
curl_close($ch);

assert_true(str_contains($html, 'id="board-search"'), 'search input element present in HTML');
assert_true(str_contains($html, 'search-wrapper'), 'search-wrapper CSS class present');
assert_true(str_contains($html, 'search-count'), 'search-count element present');
assert_true(str_contains($html, 'search-clear'), 'search-clear button present');
assert_true(str_contains($html, 'searchCards('), 'searchCards JS function referenced');
assert_true(str_contains($html, 'clearSearch('), 'clearSearch JS function referenced');
assert_true(str_contains($html, 'updateColumnCounts('), 'updateColumnCounts JS function referenced');

// Toast notification system
assert_true(str_contains($html, '.toast'), 'toast CSS class present');
assert_true(str_contains($html, 'toast-error'), 'toast-error CSS class present');
assert_true(str_contains($html, 'toast-success'), 'toast-success CSS class present');
assert_true(str_contains($html, 'toast(msg'), 'toast JS function defined');
assert_true(str_contains($html, '@keyframes toast-in'), 'toast animation defined');
assert_true(!str_contains($html, 'id="account-error"'), 'no inline account-error element');
assert_true(!str_contains($html, 'id="team-error"'), 'no inline team-error element');
assert_true(!str_contains($html, 'id="smtp-msg"'), 'no inline smtp-msg element');
assert_true(!str_contains($html, 'alert('), 'no alert() calls');

// Verify list_cards returns title and description (data contract for client-side search)
$r = req('create_card', ['column_id' => $colId, 'title' => 'Search Alpha', 'description' => 'Findable description content'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create card with description for search');
$searchCard1 = $r['body']['id'];

$r = req('create_card', ['column_id' => $colId, 'title' => 'Search Beta', 'description' => 'Another unique keyword'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create second card with description');
$searchCard2 = $r['body']['id'];

$r = req('create_card', ['column_id' => $colId, 'title' => 'No match card', 'description' => ''], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create card with empty description');
$searchCard3 = $r['body']['id'];

$r = req('list_cards', ['project_id' => $adminProjectId]);
assert_eq(200, $r['status'], 'list_cards succeeds');

$card1 = null;
$card2 = null;
$card3 = null;
foreach ($r['body'] as $c) {
  if ($c['id'] == $searchCard1) $card1 = $c;
  if ($c['id'] == $searchCard2) $card2 = $c;
  if ($c['id'] == $searchCard3) $card3 = $c;
}

assert_true($card1 !== null, 'search card 1 found in list_cards');
assert_eq('Search Alpha', $card1['title'], 'card title returned correctly');
assert_eq('Findable description content', $card1['description'], 'card description returned correctly');

assert_true($card2 !== null, 'search card 2 found in list_cards');
assert_eq('Search Beta', $card2['title'], 'second card title returned correctly');
assert_eq('Another unique keyword', $card2['description'], 'second card description returned correctly');

assert_true($card3 !== null, 'search card 3 found in list_cards');
assert_eq('No match card', $card3['title'], 'card with empty description has correct title');
assert_eq('', $card3['description'], 'empty description returned as empty string');

// Verify array_key_exists for the fields the JS search depends on
assert_true(array_key_exists('title', $card1), 'title field exists in card response');
assert_true(array_key_exists('description', $card1), 'description field exists in card response');
assert_true(array_key_exists('id', $card1), 'id field exists in card response (used for data-id)');

assert_true(str_contains($html, 'toggleTheme'), 'toggleTheme function present in HTML');
assert_true(str_contains($html, 'guest-theme-icon-moon'), 'guest theme moon icon present');
assert_true(str_contains($html, 'guest-theme-icon-sun'), 'guest theme sun icon present');
assert_true(str_contains($html, 'guest_can_view_time'), 'guest_can_view_time field referenced in guest navbar');

// ─── WYSIWYG Editor ──────────────────────────────────────
section('WYSIWYG Editor');

// Fetch the HTML page to verify CDN includes and editor markup
$ch = curl_init("$BASE/");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookieFile]);
$html = curl_exec($ch);
curl_close($ch);

// CDN includes
assert_true(str_contains($html, 'quill@2.0.3/dist/quill.snow.css'), 'Quill CSS CDN included');
assert_true(str_contains($html, 'quill@2.0.3/dist/quill.js'), 'Quill JS CDN included');
assert_true(str_contains($html, 'turndown@7.2.0/dist/turndown.js'), 'Turndown CDN included');
assert_true(str_contains($html, 'turndown-plugin-gfm'), 'Turndown GFM plugin CDN included');
assert_true(substr_count($html, 'integrity="sha384-') >= 8, 'all CDN assets have SRI hashes');
assert_true(substr_count($html, 'crossorigin="anonymous"') >= 8, 'all CDN assets use anonymous CORS for SRI');

// JS helpers and config
assert_true(str_contains($html, '_initQuill('), 'Quill init helper defined');
assert_true(str_contains($html, '_quillToMarkdown('), 'Quill-to-Markdown helper defined');
assert_true(str_contains($html, 'new TurndownService('), 'TurndownService instantiated');
assert_true(str_contains($html, 'DividerBlot'), 'Custom HR blot registered');
assert_true(str_contains($html, 'QUILL_TOOLBAR'), 'Toolbar config defined');
assert_true(str_contains($html, 'coerceOlToUl'), 'OL-to-UL coercion active');
assert_true(str_contains($html, 'forcedBullet'), 'Turndown forces OL to bullets');

// marked.js configured for target="_blank"
assert_true(str_contains($html, 'target="_blank"') || str_contains($html, "target=\"_blank\""), 'marked.js link renderer adds target=_blank');
assert_true(str_contains($html, 'noopener noreferrer'), 'Links get rel=noopener noreferrer');
assert_true(preg_match('/link\s*\(\s*href\s*,\s*title\s*,\s*text\s*\)/', $html), 'marked.js link renderer uses v12 positional params (href, title, text)');
assert_true(!str_contains($html, 'parseInline'), 'marked.js renderer does not call removed parseInline');

// Editor containers (Quill mounts on divs, not textareas)
assert_true(str_contains($html, 'id="new-card-desc"'), 'New card description editor container exists');
assert_true(str_contains($html, 'id="new-comment"'), 'New comment editor container exists');
assert_true(str_contains($html, 'quill-wrap'), 'Quill wrapper class used');
assert_true(str_contains($html, 'quill-wrap compact'), 'Compact Quill wrapper for comments');

// DOMPurify allows target attr
assert_true(str_contains($html, 'ADD_ATTR'), 'DOMPurify configured to allow target attribute');

// Comment raw data attribute for edit roundtrip
assert_true(str_contains($html, 'data-raw'), 'Comments store raw markdown in data-raw attribute');

// CMD+ENTER submits comment
assert_true(str_contains($html, 'keydown'), 'keydown handler configured for comment submit');
assert_true(str_contains($html, 'metaKey'), 'CMD key binding exists');

// Markdown list styling
assert_true(str_contains($html, '.markdown-body ol'), 'CSS styles markdown-body ordered lists');
assert_true(str_contains($html, '.markdown-body ul'), 'CSS styles markdown-body unordered lists');
assert_true(str_contains($html, '.markdown-body li'), 'CSS styles markdown-body list items');
assert_true(str_contains($html, '.comment-author'), 'Comment author class exists');
assert_true(str_contains($html, '.comment-body'), 'Comment body class exists');
assert_true(str_contains($html, 'wrote:'), 'Comment shows "wrote:" after author name');
assert_true(str_contains($html, '.comment-body') && str_contains($html, 'margin-top: 16px'), 'Comment body has 16px top margin');

// ─── API TOKENS ─────────────────────────────────────────
section('API Tokens');

// Helper for bearer-token requests
function reqBearer(string $action, string $token, array $data = [], string $method = 'GET'): array
{
  global $BASE;
  $url = "$BASE/?action=$action";
  $ch = curl_init();
  if ($method === 'GET' && $data) {
    $url .= '&' . http_build_query($data);
  }
  curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
  ]);
  $headers = ["Authorization: Bearer $token"];
  if ($method === 'POST') {
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $headers[] = 'Content-Type: application/json';
  }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
  $response = curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
  $body = substr($response, $headerSize);
  curl_close($ch);
  return ['status' => $httpCode, 'body' => json_decode($body, true) ?? [], 'raw' => $body];
}

// List tokens (none yet)
$r = req('list_api_tokens', [], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'list_api_tokens returns 200');
assert_eq([], $r['body'], 'no tokens initially');

// Create token without name fails
$r = req('create_api_token', ['name' => ''], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create token without name fails');

// Create token
$r = req('create_api_token', ['name' => 'Test Token'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create token returns 200');
assert_true(!empty($r['body']['token']), 'raw token returned');
assert_eq('Test Token', $r['body']['name'], 'token name matches');
$apiToken = $r['body']['token'];
$tokenId = $r['body']['id'];

// List tokens (one now)
$r = req('list_api_tokens', [], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'list tokens after creation');
assert_eq(1, count($r['body']), 'one token in list');
assert_eq('Test Token', $r['body'][0]['name'], 'token name in list');
assert_true(empty($r['body'][0]['token_hash'] ?? ''), 'hash not exposed in list');

// Use bearer token to access API (no CSRF, no session)
$r = reqBearer('list_projects', $apiToken);
assert_eq(200, $r['status'], 'bearer token grants access to list_projects');

// Bearer auth does not exempt mutations from POST-only enforcement.
$r = reqBearer('generate_cron_token', $apiToken);
assert_eq(405, $r['status'], 'GET generate_cron_token with bearer auth rejected with 405');

// Use bearer token for POST (no CSRF needed)
$r = reqBearer('list_api_tokens', $apiToken);
assert_eq(200, $r['status'], 'bearer token grants access to list_api_tokens');

// Invalid bearer token
$r = reqBearer('list_projects', 'invalid_token_here');
assert_eq(401, $r['status'], 'invalid bearer token returns 401');

// Revoke token
$r = req('revoke_api_token', ['id' => $tokenId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'revoke token returns 200');

// Revoked token no longer works
$r = reqBearer('list_projects', $apiToken);
assert_eq(401, $r['status'], 'revoked token returns 401');

// List tokens (empty again)
$r = req('list_api_tokens', [], 'GET', '', $cookieFile);
assert_eq(0, count($r['body']), 'no tokens after revoke');

// Revoke non-existent token
$r = req('revoke_api_token', ['id' => 99999], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'revoke non-existent token returns 404');

// ─── FORCED PASSWORD RESET GATE ─────────────────────────
// A temp-password session must have no privilege beyond changing the
// password, checking status, and logging out (pentest Finding 4).
section('Forced Password Reset Gate');

$r = req('create_project', ['name' => 'Gate Project'], 'POST', $adminCsrf);
$gateProjectId = $r['body']['id'];
$r = req('list_columns', ['project_id' => $gateProjectId]);
$gateColId = $r['body'][0]['id'];
$r = req('create_card', ['column_id' => $gateColId, 'title' => 'Gate card'], 'POST', $adminCsrf);
$gateCardId = $r['body']['id'];

$r = req('team_add', ['name' => 'Gate User', 'email' => 'gate@test.com', 'password' => 'gate123', 'role' => 'member'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create gate test user');
$gateUserId = $r['body']['id'];

// A pre-existing API token for the pending user (inserted directly, as a
// token minted before the reset was imposed would exist).
$gateTokenRaw = bin2hex(random_bytes(32));
$gateTokenHash = hash('sha256', $gateTokenRaw);
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("INSERT INTO api_tokens (user_id, name, token_hash) VALUES ($gateUserId, 'Gate Token', '$gateTokenHash')");
// The gate user must own the project to exercise normal access after reset
// (members only access projects they own).
$testDb->prepare("INSERT OR IGNORE INTO project_owners (project_id, user_id) VALUES (?, ?)")->execute([$gateProjectId, $gateUserId]);
$testDb = null;

$gateCookie = tempnam(sys_get_temp_dir(), 'kanban_gate_');
$r = req('auth_login', ['email' => 'gate@test.com', 'password' => 'gate123'], 'POST', '', $gateCookie);
assert_eq(200, $r['status'], 'gate user login with temporary password');
assert_true(!empty($r['body']['password_reset']), 'gate user login requires password reset');
$gateCsrf = $r['body']['csrf_token'];
$gateLoginRecoveryKey = $r['body']['recovery_key'] ?? '';

$r = req('auth_status', [], 'GET', '', $gateCookie);
assert_eq(200, $r['status'], 'auth_status allowed while password reset pending');
assert_eq(true, $r['body']['password_reset'] ?? null, 'auth_status reports password_reset pending');

$r = req('list_projects', [], 'GET', '', $gateCookie);
assert_eq(403, $r['status'], 'list_projects blocked while password reset pending');
assert_eq('password_reset_required', $r['body']['code'] ?? null, 'list_projects block returns password_reset_required code');

$r = req('create_api_token', ['name' => 'Gate minted'], 'POST', $gateCsrf, $gateCookie);
assert_eq(403, $r['status'], 'create_api_token blocked while password reset pending');
assert_eq('password_reset_required', $r['body']['code'] ?? null, 'create_api_token block returns password_reset_required code');

$r = req('delete_card', ['id' => $gateCardId], 'POST', $gateCsrf, $gateCookie);
assert_eq(403, $r['status'], 'delete_card blocked while password reset pending');
assert_eq('password_reset_required', $r['body']['code'] ?? null, 'delete_card block returns password_reset_required code');

$r = req('list_cards', ['project_id' => $gateProjectId]);
assert_true(in_array($gateCardId, array_column($r['body'], 'id')), 'gate card survives blocked delete');

$r = req('account_update', ['name' => 'Gate Renamed', 'email' => 'gate@test.com'], 'POST', $gateCsrf, $gateCookie);
assert_eq(403, $r['status'], 'profile-only account_update blocked while password reset pending');
assert_eq('password_reset_required', $r['body']['code'] ?? null, 'profile-only update block returns password_reset_required code');

$r = reqBearer('list_projects', $gateTokenRaw);
assert_eq(403, $r['status'], 'bearer token blocked while password reset pending');
assert_eq('password_reset_required', $r['body']['code'] ?? null, 'bearer block returns password_reset_required code');

// Password change works without the current password; bundled profile
// changes are ignored until the reset completes.
$r = req('account_update', ['name' => 'Gate Renamed', 'email' => 'gate2@test.com', 'password' => 'gatepass1'], 'POST', $gateCsrf, $gateCookie);
assert_eq(200, $r['status'], 'forced password change succeeds');
assert_true(!empty($r['body']['recovery_key']), 'forced password change returns rotated recovery key');
assert_true($r['body']['recovery_key'] !== $gateLoginRecoveryKey, 'recovery key rotated on forced reset completion');

$r = req('auth_status', [], 'GET', '', $gateCookie);
assert_eq(false, $r['body']['password_reset'] ?? null, 'auth_status clear after forced password change');
assert_eq('gate@test.com', $r['body']['user']['email'] ?? null, 'email change bundled with forced reset is ignored');
assert_eq('Gate User', $r['body']['user']['name'] ?? null, 'name change bundled with forced reset is ignored');

// Full access is restored after the change.
$r = req('list_projects', [], 'GET', '', $gateCookie);
assert_eq(200, $r['status'], 'list_projects allowed after forced password change');

$r = req('create_api_token', ['name' => 'Gate after reset'], 'POST', $gateCsrf, $gateCookie);
assert_eq(200, $r['status'], 'create_api_token allowed after forced password change');
$gateNewToken = $r['body']['token'] ?? '';

$r = reqBearer('list_projects', $gateNewToken);
assert_eq(200, $r['status'], 'new bearer token works after forced password change');

$r = reqBearer('list_projects', $gateTokenRaw);
assert_eq(401, $r['status'], 'pre-reset bearer token revoked by password change');

$r = req('delete_card', ['id' => $gateCardId], 'POST', $gateCsrf, $gateCookie);
assert_eq(200, $r['status'], 'delete_card allowed after forced password change');

// Logout is allowed while a reset is pending.
$r = req('team_reset_password', ['id' => $gateUserId, 'password' => 'gate456'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'admin re-resets gate user password');
$r = req('auth_login', ['email' => 'gate@test.com', 'password' => 'gate456'], 'POST', '', $gateCookie);
assert_eq(200, $r['status'], 'gate user login with new temporary password');
assert_true(!empty($r['body']['password_reset']), 'gate user pending again after admin reset');
$gateCsrf = $r['body']['csrf_token'];
$r = req('auth_logout', [], 'POST', $gateCsrf, $gateCookie);
assert_eq(200, $r['status'], 'logout allowed while password reset pending');
$r = req('auth_status', [], 'GET', '', $gateCookie);
assert_eq(false, $r['body']['authenticated'], 'not authenticated after pending-reset logout');
@unlink($gateCookie);

$r = req('team_remove', ['id' => $gateUserId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'remove gate test user');
$r = req('delete_project', ['id' => $gateProjectId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'delete gate test project');

// ─── TAGS ──────────────────────────────────────────────
section('Tags');

// Create tag with explicit color
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => 'Urgent', 'color' => '#ef4444'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create tag with color returns 200');
$tagId = $r['body']['id'];

// List tags — verify color is persisted
$r = req('list_tags', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'list tags returns 200');
$urgentTag = array_values(array_filter($r['body'], fn($t) => $t['id'] == $tagId))[0] ?? null;
assert_eq('#ef4444', $urgentTag['color'], 'tag color persisted correctly');
assert_eq('Urgent', $urgentTag['name'], 'tag name persisted correctly');

// Create tag with default color (no color param)
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => 'Nice to have'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create tag without color returns 200');
$tagId2 = $r['body']['id'];
$r = req('list_tags', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$defaultTag = array_values(array_filter($r['body'], fn($t) => $t['id'] == $tagId2))[0] ?? null;
assert_eq('#5e81ac', $defaultTag['color'], 'tag gets default color when none specified');

// Create tag — missing name fails
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => '', 'color' => '#22c55e'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create tag without name fails');

// Colors are validated: they end up in inline style attributes.
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => 'XSS', 'color' => 'red" onmouseover="alert(1)'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid tag color rejected');

$r = req('update_column', ['id' => $colId, 'color' => 'red" onmouseover="alert(1)'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid column color rejected');

$r = req('update_column', ['id' => $colId, 'color' => '#123456'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'valid column color accepted');

// Editing a tag keeps its card assignments.
$r = req('create_card', ['column_id' => $colId, 'title' => 'Tag edit card'], 'POST', $adminCsrf);
$tagEditCardId = $r['body']['id'];
$r = req('toggle_card_tag', ['card_id' => $tagEditCardId, 'tag_id' => $tagId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'assign tag before editing');

$r = req('update_tag', ['id' => $tagId, 'name' => 'Critical', 'color' => '#22c55e'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update tag returns 200');
$r = req('list_tags', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$editedTag = array_values(array_filter($r['body'], fn($t) => $t['id'] == $tagId))[0] ?? null;
assert_eq('Critical', $editedTag['name'], 'tag name updated');
assert_eq('#22c55e', $editedTag['color'], 'tag color updated');

$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$tagEditCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $tagEditCardId))[0] ?? null;
$assignedTag = array_values(array_filter($tagEditCard['tags'], fn($t) => $t['id'] == $tagId))[0] ?? null;
assert_true($assignedTag !== null, 'editing a tag keeps it assigned to cards');
assert_eq('Critical', $assignedTag['name'], 'assigned card shows the updated tag name');
assert_eq('#22c55e', $assignedTag['color'], 'assigned card shows the updated tag color');

// Omitted fields keep their current value.
$r = req('update_tag', ['id' => $tagId, 'color' => '#123456'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'partial tag update returns 200');
$r = req('list_tags', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$editedTag = array_values(array_filter($r['body'], fn($t) => $t['id'] == $tagId))[0] ?? null;
assert_eq('Critical', $editedTag['name'], 'partial update keeps the tag name');
assert_eq('#123456', $editedTag['color'], 'partial update changes the tag color');

$r = req('update_tag', ['id' => $tagId, 'name' => '', 'color' => '#123456'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'update tag without name fails');
$r = req('update_tag', ['id' => $tagId, 'name' => 'X', 'color' => 'red" onmouseover="alert(1)'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'update tag with invalid color fails');
$r = req('update_tag', ['id' => 99999, 'name' => 'Ghost', 'color' => '#123456'], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'update missing tag returns 404');

$noAuthTagCookie = tempnam(sys_get_temp_dir(), 'kanban_noauth_');
$r = req('update_tag', ['id' => $tagId, 'name' => 'Nope', 'color' => '#123456'], 'POST', '', $noAuthTagCookie);
assert_true(in_array($r['status'], [401, 403]), 'update tag requires authentication');
@unlink($noAuthTagCookie);

req('delete_card', ['id' => $tagEditCardId], 'POST', $adminCsrf);

// Tags cannot be attached to a card in another project.
$r = req('list_columns', ['project_id' => $memberProjectId]);
$foreignTagCol = $r['body'][0]['id'] ?? 0;
$r = req('create_card', ['column_id' => $foreignTagCol, 'title' => 'Foreign tag card'], 'POST', $adminCsrf);
$foreignTagCardId = $r['body']['id'];
$r = req('create_tag', ['project_id' => $adminProjectId, 'name' => 'Cross project', 'color' => '#112233'], 'POST', $adminCsrf);
$crossTagId = $r['body']['id'];
$r = req('toggle_card_tag', ['card_id' => $foreignTagCardId, 'tag_id' => $crossTagId], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'foreign tag cannot be attached to a card');
req('delete_card', ['id' => $foreignTagCardId], 'POST', $adminCsrf);
req('delete_tag', ['id' => $crossTagId], 'POST', $adminCsrf);

// Clean up tags
req('delete_tag', ['id' => $tagId], 'POST', $adminCsrf);
req('delete_tag', ['id' => $tagId2], 'POST', $adminCsrf);

// Create admin API token for time tracking tests (bypasses rate limiter for team_add)
$r = req('create_api_token', ['name' => 'Admin For Time'], 'POST', $adminCsrf);
$adminBearerToken = $r['body']['token'];

// ─── TIME TRACKING ──────────────────────────────────────
section('Time Tracking');

// Create a fresh member for time tracking (original was removed in Team Remove tests)
$r = reqBearer('team_add', $adminBearerToken, ['name' => 'Time Member', 'email' => 'time@test.com', 'password' => 'time123', 'role' => 'member'], 'POST');
assert_eq(200, $r['status'], 'create time member');
$timeMemberId = $r['body']['id'];
// Create bearer token for the member (via direct DB — bearer auth bypasses rate limiter)
$timeMemberTokenRaw = bin2hex(random_bytes(32));
$timeMemberTokenHash = hash('sha256', $timeMemberTokenRaw);
$testDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$testDb->exec("INSERT INTO api_tokens (user_id, name, token_hash) VALUES ($timeMemberId, 'Time Member Token', '$timeMemberTokenHash')");
// Simulate the member having completed the forced password reset.
$testDb->exec("UPDATE users SET password_reset_required = 0 WHERE id = $timeMemberId");
$testDb = null;
usleep(50_000);

// Create a card for time tracking tests
$r = req('create_card', ['column_id' => $colId, 'title' => 'Time tracked card'], 'POST', $adminCsrf);
$timeCardId = $r['body']['id'];

// Create time entry — missing card_id fails
$r = req('create_time_entry', ['minutes' => 60, 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create time entry without card_id fails');

// Create time entry — zero minutes fails
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 0, 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create time entry with 0 minutes fails');

// Create time entry — negative minutes fails
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => -30, 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create time entry with negative minutes fails');

// Create time entry — missing worked_at fails
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 60], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'create time entry without worked_at fails');

// Create valid time entry
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 90, 'worked_at' => '2026-08-15', 'note' => 'Planning session'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create time entry returns 200');
assert_true(!empty($r['body']['id']), 'time entry id returned');
$timeEntryId1 = $r['body']['id'];

// Create another entry (different date)
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 120, 'worked_at' => '2026-08-16', 'note' => 'Implementation'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create second time entry');
$timeEntryId2 = $r['body']['id'];

// Create entry as member (via bearer token) on a card in a project the
// member owns. The member project belongs to the earlier member, so the
// time member creates their own project first.
$r = reqBearer('create_project', $timeMemberTokenRaw, ['name' => 'Time Member Project'], 'POST');
assert_eq(200, $r['status'], 'member can create own project via token');
$timeMemberProjectId = $r['body']['id'];
$r = reqBearer('list_columns', $timeMemberTokenRaw, ['project_id' => $timeMemberProjectId], 'GET');
$timeMemberColId = $r['body'][0]['id'];
$r = reqBearer('create_card', $timeMemberTokenRaw, ['column_id' => $timeMemberColId, 'title' => 'Member time card'], 'POST');
assert_eq(200, $r['status'], 'member can create card in own project via token');
$memberTimeCardId = $r['body']['id'];

$r = reqBearer('create_time_entry', $timeMemberTokenRaw, ['card_id' => $memberTimeCardId, 'minutes' => 45, 'worked_at' => '2026-08-16', 'note' => 'Code review'], 'POST');
assert_eq(200, $r['status'], 'member can create time entry in own project');
$memberTimeEntryId = $r['body']['id'];

// An admin entry on the member's card, for the can_edit flag below.
$r = req('create_time_entry', ['card_id' => $memberTimeCardId, 'minutes' => 15, 'worked_at' => '2026-08-16', 'note' => 'Admin on member card'], 'POST', $adminCsrf);
$adminOnMemberEntryId = $r['body']['id'];

// The member cannot read the admin project's time entries at all.
$r = reqBearer('list_time_entries', $timeMemberTokenRaw, ['card_id' => $timeCardId], 'GET');
assert_eq(403, $r['status'], 'non-owner member cannot list time entries of admin project via token');

// The UI receives a per-entry permission flag.
$r = reqBearer('list_time_entries', $timeMemberTokenRaw, ['card_id' => $memberTimeCardId], 'GET');
$memberView = [];
foreach ($r['body'] as $entry) $memberView[$entry['id']] = $entry;
assert_eq(true, $memberView[$memberTimeEntryId]['can_edit'], 'member can edit own time entry in the UI');
assert_eq(true, $memberView[$adminOnMemberEntryId]['can_edit'], 'project owner can edit others time entries in the UI');

$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$adminView = [];
foreach ($r['body'] as $entry) $adminView[$entry['id']] = $entry;
assert_eq(true, $adminView[$timeEntryId1]['can_edit'], 'project owner can edit any time entry in the UI');

// Invalid dates and times are rejected.
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 30, 'worked_at' => '2026-02-31'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'impossible calendar date rejected');

$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 30, 'worked_at' => 'not-a-date'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid worked_at format rejected');

$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '99:99', 'end_time' => '10:00', 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid start_time rejected');

$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '09:00', 'end_time' => '25:00', 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid end_time rejected');

// List time entries by card
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'list time entries by card returns 200');
assert_eq(2, count($r['body']), 'two time entries for card (member entry is in their own project)');

// List time entries by project
$r = req('list_time_entries', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'list time entries by project returns 200');
assert_eq(2, count($r['body']), 'two time entries for project');

// List with date filter
$r = req('list_time_entries', ['project_id' => $adminProjectId, 'from' => '2026-08-16', 'to' => '2026-08-16'], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'list time entries with date filter');
assert_eq(1, count($r['body']), 'one entry on 2026-08-16 in admin project');

// Time report — aggregated
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'time report returns 200');
assert_eq(210, $r['body']['total_minutes'], 'total minutes is 210 (90+120, member entry is in another project)');
assert_true(!empty($r['body']['entries']), 'report contains entries');

// Time report — with date filter
$r = req('time_report', ['project_id' => $adminProjectId, 'from' => '2026-08-15', 'to' => '2026-08-15'], 'GET', '', $cookieFile);
assert_eq(90, $r['body']['total_minutes'], 'filtered report total is 90');

// Delete own time entry (member deletes their own)
$r = reqBearer('delete_time_entry', $timeMemberTokenRaw, ['id' => $memberTimeEntryId], 'POST');
assert_eq(200, $r['status'], 'member can delete own time entry');

// Member cannot delete admin's entry
$r = reqBearer('delete_time_entry', $timeMemberTokenRaw, ['id' => $timeEntryId1], 'POST');
assert_eq(403, $r['status'], 'member cannot delete others time entry');

// Project owner (admin) can delete any entry
$r = req('delete_time_entry', ['id' => $timeEntryId2], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'project owner can delete any time entry');

// Verify remaining entries
$r = req('list_time_entries', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
assert_eq(1, count($r['body']), 'one entry remaining after deletions');

// Time entry stores author_name and card_title
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
assert_eq('Admin', $r['body'][0]['author_name'], 'author_name stored on entry');
assert_true(!empty($r['body'][0]['card_title']), 'card_title stored on entry');

// Guest access to time report (disabled by default)
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
assert_eq(403, $r['status'], 'guest cannot access time report by default');

// Enable guest time access
$r = req('update_project', ['id' => $adminProjectId, 'guest_can_view_time' => 1], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'enable guest_can_view_time');

// Guest can now access time report
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
assert_eq(200, $r['status'], 'guest can access time report when enabled');
assert_true(isset($r['body']['total_minutes']), 'guest sees report data');

// Regression: an anonymous request is rejected.
$anonTimeCookie = tempnam(sys_get_temp_dir(), 'kanban_anon_time_');
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $anonTimeCookie);
assert_eq(401, $r['status'], 'time report rejects an unauthenticated request');
@unlink($anonTimeCookie);

$r = req('create_guest', ['project_id' => $memberProjectId, 'name' => 'Other Project Guest', 'email' => 'other@test.com'], 'POST', $adminCsrf);
$otherGuestId = $r['body']['id'];
assert_true($otherGuestId > 0, 'create guest on another project');
$otherCookie = tempnam(sys_get_temp_dir(), 'kanban_other_guest_');
$otherLogin = guestLogin('other@test.com', $otherCookie);
assert_eq(200, $otherLogin['status'], 'other project guest login succeeds');
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $otherCookie);
assert_eq(401, $r['status'], 'time report rejects a guest from another project');
$r = req('time_report', ['project_id' => $adminProjectId, 'format' => 'csv'], 'GET', '', $otherCookie);
assert_eq(401, $r['status'], 'csv time report rejects a guest from another project');
@unlink($otherCookie);

// Regression: deleting a guest revokes access immediately.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Time Revoked Guest', 'email' => 'timerevoked@test.com'], 'POST', $adminCsrf);
$revokedGuestId = $r['body']['id'];
$revokedCookie = tempnam(sys_get_temp_dir(), 'kanban_time_revoked_');
$revokedLogin = guestLogin('timerevoked@test.com', $revokedCookie);
assert_eq(200, $revokedLogin['status'], 'revoked guest can log in before deletion');
$r = req('delete_guest', ['id' => $revokedGuestId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'delete guest for time report test');
$r = req('time_report', ['project_id' => $adminProjectId], 'GET', '', $revokedCookie);
assert_eq(401, $r['status'], 'deleted guest session cannot access time report');
@unlink($revokedCookie);

// Regression: listing time entries honors guest_can_view_time
$r = req('update_project', ['id' => $adminProjectId, 'guest_can_view_time' => 0], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'disable guest_can_view_time for list test');
$r = req('list_time_entries', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
assert_eq(403, $r['status'], 'guest without time permission cannot list time entries');
$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
$guestCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $timeCardId))[0] ?? null;
assert_true($guestCard !== null && !array_key_exists('total_minutes', $guestCard), 'guest without time permission sees no card total_minutes');
$r = req('update_project', ['id' => $adminProjectId, 'guest_can_view_time' => 1], 'POST', $adminCsrf);
$r = req('list_time_entries', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
assert_eq(200, $r['status'], 'guest with time permission can list time entries');
$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $guestCookie);
$guestCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $timeCardId))[0] ?? null;
assert_true($guestCard !== null && isset($guestCard['total_minutes']), 'guest with time permission sees card total_minutes');

// Regression: card_id cannot be used to read another project's entries
$r = req('list_columns', ['project_id' => $memberProjectId]);
$memberCol = $r['body'][0]['id'] ?? 0;
$r = req('create_card', ['column_id' => $memberCol, 'title' => 'Foreign time card'], 'POST', $adminCsrf);
$foreignCardId = $r['body']['id'] ?? 0;
$r = req('create_time_entry', ['card_id' => $foreignCardId, 'minutes' => 15, 'worked_at' => '2026-08-17'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create time entry on foreign card');
$r = req('list_time_entries', ['project_id' => $adminProjectId, 'card_id' => $foreignCardId], 'GET', '', $guestCookie);
assert_eq(404, $r['status'], 'list time entries rejects a card from another project');

// list_projects includes guest_can_view_time
$r = req('list_projects');
$proj = array_values(array_filter($r['body'], fn($p) => $p['id'] === $adminProjectId))[0] ?? null;
assert_true(isset($proj['guest_can_view_time']), 'list_projects includes guest_can_view_time');
assert_eq(1, (int)$proj['guest_can_view_time'], 'guest_can_view_time is 1 after enabling');

// Guest cannot create time entries (403 from CSRF check since guest has no CSRF token)
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 30, 'worked_at' => '2026-08-17'], 'POST', '', $guestCookie);
assert_true($r['status'] === 401 || $r['status'] === 403, 'guest cannot create time entries');

// CSV export
$r = req('time_report', ['project_id' => $adminProjectId, 'format' => 'csv'], 'GET', '', $cookieFile);
assert_eq(200, $r['status'], 'csv export returns 200');
assert_true(str_contains($r['raw'], 'Card,Author,Minutes,Date,Note'), 'csv has header row');

// CSV formula injection is neutralized in every text column.
$r = req('create_card', ['column_id' => $colId, 'title' => '=SUM(1,1)'], 'POST', $adminCsrf);
$csvCardId = $r['body']['id'];
$r = req('create_time_entry', ['card_id' => $csvCardId, 'minutes' => 5, 'worked_at' => '2026-08-19', 'note' => '=1+1'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create csv injection fixture');
$r = req('time_report', ['project_id' => $adminProjectId, 'format' => 'csv'], 'GET', '', $cookieFile);
assert_true(str_contains($r['raw'], "\"'=SUM(1,1)\""), 'formula-like card title neutralized in CSV');
assert_true(str_contains($r['raw'], "\"'=1+1\""), 'formula-like note neutralized in CSV');
req('delete_card', ['id' => $csvCardId], 'POST', $adminCsrf);

// --- Start/End time feature ---

// Create entry with start_time and end_time → auto-calculates minutes
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '09:00', 'end_time' => '11:30', 'worked_at' => '2026-08-18'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create time entry with start/end times');
$startEndEntryId = $r['body']['id'];

// List shows start_time, end_time, and calculated minutes (150 = 2h30m)
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$startEndEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $startEndEntryId))[0] ?? null;
assert_eq('09:00', $startEndEntry['start_time'], 'start_time stored');
assert_eq('11:30', $startEndEntry['end_time'], 'end_time stored');
assert_eq(150, (int)$startEndEntry['minutes'], 'minutes auto-calculated from start/end (2h30m = 150)');

// Create in-progress entry (start_time only, no end_time, no minutes)
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '14:00', 'worked_at' => '2026-08-18'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create in-progress entry (start_time only)');
$inProgressEntryId = $r['body']['id'];

// In-progress entry has minutes=0
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$inProgressEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $inProgressEntryId))[0] ?? null;
assert_eq('14:00', $inProgressEntry['start_time'], 'in-progress start_time stored');
assert_eq(null, $inProgressEntry['end_time'], 'in-progress end_time is null');
assert_eq(0, (int)$inProgressEntry['minutes'], 'in-progress minutes is 0');

// Update time entry — fill end_time → auto-calculates minutes
$r = req('update_time_entry', ['id' => $inProgressEntryId, 'end_time' => '16:45'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update time entry with end_time');

// Verify update calculated minutes (14:00→16:45 = 165 min)
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$updatedEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $inProgressEntryId))[0] ?? null;
assert_eq('16:45', $updatedEntry['end_time'], 'end_time updated');
assert_eq(165, (int)$updatedEntry['minutes'], 'minutes recalculated after update (2h45m = 165)');

// Update time entry — change note
$r = req('update_time_entry', ['id' => $inProgressEntryId, 'note' => 'Updated note'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update time entry note');
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$updatedEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $inProgressEntryId))[0] ?? null;
assert_eq('Updated note', $updatedEntry['note'], 'note updated');

// Update time entry — not found
$r = req('update_time_entry', ['id' => 99999, 'note' => 'x'], 'POST', $adminCsrf);
assert_eq(404, $r['status'], 'update non-existent time entry returns 404');

// Update time entry — member cannot update admin's entry
$r = reqBearer('update_time_entry', $timeMemberTokenRaw, ['id' => $inProgressEntryId, 'note' => 'Hijack'], 'POST');
assert_eq(403, $r['status'], 'member cannot update others time entry');

// Zero minutes still fails without start_time
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 0, 'worked_at' => '2026-08-18'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'zero minutes without start_time still fails');

// --- Cross-midnight entries ---

// 23:00 → 01:00 means the end is on the next day → 2h
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '23:00', 'end_time' => '01:00', 'worked_at' => '2026-08-19'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create cross-midnight time entry');
$overnightId = $r['body']['id'];

$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$overnight = array_values(array_filter($r['body'], fn($e) => $e['id'] == $overnightId))[0] ?? null;
assert_eq(120, (int)$overnight['minutes'], 'cross-midnight entry counts 2h (23:00 → 01:00)');
assert_eq('2026-08-19', $overnight['worked_at'], 'cross-midnight entry keeps the start date');

// Equal start and end → 0 minutes (not 24h)
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '10:00', 'end_time' => '10:00', 'worked_at' => '2026-08-19'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create zero-length entry');
$zeroEntryId = $r['body']['id'];
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$zeroEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $zeroEntryId))[0] ?? null;
assert_eq(0, (int)$zeroEntry['minutes'], 'equal start and end times give 0 minutes');

// "End" button after midnight: 22:30 → 00:30 is 2h
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '22:30', 'worked_at' => '2026-08-19'], 'POST', $adminCsrf);
$lateTimerId = $r['body']['id'];
$r = req('update_time_entry', ['id' => $lateTimerId, 'end_time' => '00:30'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'stop a timer after midnight');
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$lateTimer = array_values(array_filter($r['body'], fn($e) => $e['id'] == $lateTimerId))[0] ?? null;
assert_eq(120, (int)$lateTimer['minutes'], 'timer stopped after midnight counts 2h (22:30 → 00:30)');

// --- Editing a time entry: date, times, note ---
$r = req('update_time_entry', ['id' => $overnightId, 'worked_at' => '2026-08-20', 'start_time' => '22:00', 'end_time' => '00:30', 'note' => 'Late shift'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update time entry date, times and note');
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$edited = array_values(array_filter($r['body'], fn($e) => $e['id'] == $overnightId))[0] ?? null;
assert_eq('2026-08-20', $edited['worked_at'], 'time entry date updated');
assert_eq('22:00', $edited['start_time'], 'time entry start updated');
assert_eq('00:30', $edited['end_time'], 'time entry end updated');
assert_eq('Late shift', $edited['note'], 'time entry note updated');
assert_eq(150, (int)$edited['minutes'], 'minutes recalculated after edit (22:00 → 00:30 = 2h30m)');

// Only worked_at changes when times are omitted
$r = req('update_time_entry', ['id' => $overnightId, 'worked_at' => '2026-08-21'], 'POST', $adminCsrf);
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$edited = array_values(array_filter($r['body'], fn($e) => $e['id'] == $overnightId))[0] ?? null;
assert_eq('2026-08-21', $edited['worked_at'], 'date-only edit works');
assert_eq(150, (int)$edited['minutes'], 'date-only edit keeps the duration');

// Invalid date rejected
$r = req('update_time_entry', ['id' => $overnightId, 'worked_at' => 'yesterday'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid worked_at rejected');

// --- Moving a card to another stack ends its running timer ---
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '09:00', 'worked_at' => date('Y-m-d')], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'start a timer before moving the card');
$runningEntryId = $r['body']['id'];

$r = req('list_columns', ['project_id' => $adminProjectId]);
$targetColId = $r['body'][1]['id'];

$r = req('move_card', ['id' => $timeCardId, 'column_id' => $targetColId, 'position' => 0, 'now' => '10:30'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'move card to another stack');
assert_eq(1, (int)($r['body']['ended_timers'] ?? 0), 'move_card reports the ended timer');

$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$running = array_values(array_filter($r['body'], fn($e) => $e['id'] == $runningEntryId))[0] ?? null;
assert_true($running !== null && $running['end_time'] === '10:30', 'running timer ends at the time sent by the client');
assert_eq(90, (int)$running['minutes'], 'ended timer duration uses the client clock (09:00 → 10:30 = 90m)');

// Reordering inside the same stack must not end a running timer
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => '09:00', 'worked_at' => date('Y-m-d')], 'POST', $adminCsrf);
$stillRunningId = $r['body']['id'];
$r = req('move_card', ['id' => $timeCardId, 'column_id' => $targetColId, 'position' => 0], 'POST', $adminCsrf);
assert_eq(0, (int)($r['body']['ended_timers'] ?? 0), 'reordering reports no ended timer');
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$stillRunning = array_values(array_filter($r['body'], fn($e) => $e['id'] == $stillRunningId))[0] ?? null;
assert_eq(null, $stillRunning['end_time'], 'reordering inside the same stack keeps the timer running');

// --- Card list exposes the running timer for the board indicator ---
$r = req('create_card', ['column_id' => $colId, 'title' => 'Live timer card'], 'POST', $adminCsrf);
$liveTimerCardId = $r['body']['id'];
$timerStart = gmdate('H:i', time() - 3600);
$timerDate = gmdate('Y-m-d', time() - 3600);
$r = req('create_time_entry', ['card_id' => $liveTimerCardId, 'start_time' => $timerStart, 'worked_at' => $timerDate, 'tz_offset' => 0], 'POST', $adminCsrf);
$liveTimerEntryId = $r['body']['id'];

$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$liveCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $liveTimerCardId))[0] ?? null;
$runningTime = $liveCard['running_time'] ?? null;
assert_eq($liveTimerEntryId, (int)($runningTime['id'] ?? 0), 'card reports the running time entry');
// The start is stored as HH:MM, so up to 59 seconds are lost to rounding.
assert_true($runningTime !== null && (int)$runningTime['elapsed_seconds'] >= 3600 && (int)$runningTime['elapsed_seconds'] <= 3660, 'card reports elapsed seconds since the timer started');

$r = req('update_time_entry', ['id' => $liveTimerEntryId, 'end_time' => gmdate('H:i')], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'end the live timer');
$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$liveCard = array_values(array_filter($r['body'], fn($c) => $c['id'] == $liveTimerCardId))[0] ?? null;
assert_eq(null, $liveCard['running_time'], 'ended timer clears the card indicator');

req('delete_time_entry', ['id' => $liveTimerEntryId], 'POST', $adminCsrf);
req('delete_card', ['id' => $liveTimerCardId], 'POST', $adminCsrf);

// Two timers started in the same minute must not show the same elapsed time:
// start_time is HH:MM, so the server uses created_at (seconds) when it matches.
$sameMinuteCards = [];
$sameMinuteEntries = [];
foreach (['A', 'B'] as $suffix) {
  $r = req('create_card', ['column_id' => $colId, 'title' => "Same minute timer $suffix"], 'POST', $adminCsrf);
  $sameMinuteCards[$suffix] = $r['body']['id'];
  $r = req('create_time_entry', ['card_id' => $sameMinuteCards[$suffix], 'start_time' => gmdate('H:i'), 'worked_at' => gmdate('Y-m-d'), 'tz_offset' => 0], 'POST', $adminCsrf);
  $sameMinuteEntries[$suffix] = $r['body']['id'];
  if ($suffix === 'A') sleep(2);
}
$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $cookieFile);
$sameMinuteElapsed = [];
foreach ($r['body'] as $card) {
  if (in_array((int)$card['id'], array_map('intval', $sameMinuteCards), true)) {
    $sameMinuteElapsed[$card['title']] = (int)($card['running_time']['elapsed_seconds'] ?? -1);
  }
}
$elapsedA = $sameMinuteElapsed['Same minute timer A'] ?? -1;
$elapsedB = $sameMinuteElapsed['Same minute timer B'] ?? -1;
assert_true($elapsedA >= 0 && $elapsedB >= 0 && abs($elapsedA - $elapsedB) >= 2, 'timers started in the same minute get distinct elapsed times');

foreach ($sameMinuteEntries as $entryId) req('delete_time_entry', ['id' => $entryId], 'POST', $adminCsrf);
foreach ($sameMinuteCards as $cardId) req('delete_card', ['id' => $cardId], 'POST', $adminCsrf);

// Auto-close must use the user's timezone when the client clock is missing
// (regression: the server's UTC time was recorded as the end time).
$jst = -540;
$startJst = gmdate('H:i', time() - $jst * 60 - 3600);
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => $startJst, 'worked_at' => date('Y-m-d'), 'tz_offset' => $jst], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'start a timer with a stored timezone offset');
$offsetEntryId = $r['body']['id'];
$r = req('move_card', ['id' => $timeCardId, 'column_id' => $colId, 'position' => 0], 'POST', $adminCsrf);
assert_true((int)($r['body']['ended_timers'] ?? 0) >= 1, 'move without a client clock still ends the timer');
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$offsetEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $offsetEntryId))[0] ?? null;
assert_true((int)$offsetEntry['minutes'] >= 59 && (int)$offsetEntry['minutes'] <= 61, 'end time follows the stored timezone offset (~1h, not the server UTC clock)');

// Same, using the offset sent with the move request when the entry has none
$r = req('create_time_entry', ['card_id' => $timeCardId, 'start_time' => $startJst, 'worked_at' => date('Y-m-d')], 'POST', $adminCsrf);
$requestOffsetEntryId = $r['body']['id'];
$r = req('move_card', ['id' => $timeCardId, 'column_id' => $targetColId, 'position' => 0, 'tz_offset' => $jst], 'POST', $adminCsrf);
$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$requestOffsetEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $requestOffsetEntryId))[0] ?? null;
assert_true((int)$requestOffsetEntry['minutes'] >= 59 && (int)$requestOffsetEntry['minutes'] <= 61, 'move request timezone offset is used as fallback');

// Bulk move ends running timers too
$r = req('create_column', ['project_id' => $adminProjectId, 'name' => 'TT Bulk'], 'POST', $adminCsrf);
$ttBulkCol = $r['body']['id'];
$r = req('create_card', ['column_id' => $ttBulkCol, 'title' => 'Bulk timer card'], 'POST', $adminCsrf);
$bulkCardId = $r['body']['id'];
$r = req('create_time_entry', ['card_id' => $bulkCardId, 'start_time' => date('H:i', time() - 3600), 'worked_at' => date('Y-m-d')], 'POST', $adminCsrf);
$bulkEntryId = $r['body']['id'];
$r = req('move_all_cards', ['column_id' => $ttBulkCol, 'target_column_id' => $targetColId], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'bulk move to another stack');
assert_eq(1, (int)($r['body']['ended_timers'] ?? 0), 'bulk move reports the ended timer');
$r = req('list_time_entries', ['card_id' => $bulkCardId], 'GET', '', $cookieFile);
$bulkEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $bulkEntryId))[0] ?? null;
assert_true($bulkEntry !== null && $bulkEntry['end_time'] !== null, 'bulk move ends running timers');
assert_true(!empty($bulkEntry['finished_at']), 'auto-ended timer starts the 24-hour lock window');

// Clean up: delete test entries
$r = req('delete_time_entry', ['id' => $startEndEntryId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $inProgressEntryId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $overnightId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $zeroEntryId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $lateTimerId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $stillRunningId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $offsetEntryId], 'POST', $adminCsrf);
$r = req('delete_time_entry', ['id' => $requestOffsetEntryId], 'POST', $adminCsrf);

// --- 24-hour lock on finished entries ---
$r = req('create_time_entry', ['card_id' => $timeCardId, 'minutes' => 30, 'worked_at' => date('Y-m-d'), 'note' => 'Lock window'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create entry for lock test');
$lockEntryId = $r['body']['id'];

$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$lockEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $lockEntryId))[0] ?? null;
assert_eq(false, $lockEntry['locked'], 'fresh entry is not locked');
assert_eq(true, $lockEntry['can_edit'], 'fresh entry can be edited');
$r = req('update_time_entry', ['id' => $lockEntryId, 'note' => 'Within 24h'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'fresh entry can be updated');

// Move the finish time past the 24-hour window.
$lockDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lockDb->exec("UPDATE time_entries SET finished_at = datetime('now', '-25 hours') WHERE id = $lockEntryId");
$lockDb = null;
usleep(50_000);

$r = req('list_time_entries', ['card_id' => $timeCardId], 'GET', '', $cookieFile);
$lockEntry = array_values(array_filter($r['body'], fn($e) => $e['id'] == $lockEntryId))[0] ?? null;
assert_eq(true, $lockEntry['locked'], 'entry is locked after 24 hours');
assert_eq(false, $lockEntry['can_edit'], 'locked entry has no edit controls');

$r = req('update_time_entry', ['id' => $lockEntryId, 'note' => 'Too late'], 'POST', $adminCsrf);
assert_eq(403, $r['status'], 'locked entry cannot be updated');
$r = req('delete_time_entry', ['id' => $lockEntryId], 'POST', $adminCsrf);
assert_eq(403, $r['status'], 'locked entry cannot be deleted');

// The API refuses, so remove the locked fixture through the DB.
$lockDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lockDb->exec("DELETE FROM time_entries WHERE id = $lockEntryId");
$lockDb = null;

$r = req('delete_column', ['id' => $ttBulkCol], 'POST', $adminCsrf);

// ─── UPDATES ──────────────────────────────────────────────
section('Updates');

// auth_status returns version field
$r = req('auth_status');
assert_true(isset($r['body']['version']), 'auth_status returns version field');
assert_eq('0.5.0', $r['body']['version'], 'version matches expected value');

// auth_status returns update_available field
assert_true(array_key_exists('update_available', $r['body']), 'auth_status returns update_available field');
assert_eq(false, $r['body']['update_available'], 'update_available is false initially');

// check_update requires admin (unauthenticated returns 403). It is
// POST-only, so fetch a CSRF token for the anonymous session first to
// reach the admin check instead of the CSRF check.
$noAuthCookie = tempnam(sys_get_temp_dir(), 'kanban_noauth_');
$r = req('auth_status', [], 'GET', '', $noAuthCookie);
$r = req('check_update', [], 'POST', $r['body']['csrf_token'] ?? '', $noAuthCookie);
assert_eq(403, $r['status'], 'check_update requires admin');
@unlink($noAuthCookie);

// apply_update fails without prior check (must run before check_update caches remote content)
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update fails without prior check');

// apply_update integrity: cached content is only installed if it still
// matches the sha256 recorded at check time and passes sanity checks
// (size cap, PHP opening tag, version marker, syntax). Seed the settings
// cache directly so no network fetch is involved; every case must be
// rejected with 400 and leave index.php untouched.
$updateDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$seedCachedUpdate = function (?string $content, ?string $hash) use ($updateDb) {
  $updateDb->exec("DELETE FROM settings WHERE key IN ('latest_content', 'latest_content_sha256', 'update_available', 'last_update_check_at')");
  $ins = $updateDb->prepare("INSERT INTO settings (key, value) VALUES (?, ?)");
  if ($content !== null) $ins->execute(['latest_content', $content]);
  if ($hash !== null) $ins->execute(['latest_content_sha256', $hash]);
};
$indexHashBefore = hash_file('sha256', __DIR__ . '/index.php');
$validUpdate = "<?php\ndefine('APP_VERSION', '99.0.0');\n";

// Tampered cache: content changed after its hash was recorded
$seedCachedUpdate($validUpdate, hash('sha256', 'the originally fetched content'));
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update rejects tampered cached content (hash mismatch)');
assert_true(str_contains($r['body']['error'] ?? '', 'integrity'), 'hash mismatch reports an integrity error');

// Legacy cache without an integrity hash fails closed
$seedCachedUpdate($validUpdate, null);
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update rejects cached content with no integrity hash');
assert_true(str_contains($r['body']['error'] ?? '', 'integrity'), 'missing hash reports an integrity error');

// Non-PHP content, even with a matching hash
$nonPhp = "<html>define('APP_VERSION', '99.0.0')</html>";
$seedCachedUpdate($nonPhp, hash('sha256', $nonPhp));
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update rejects non-PHP cached content');
assert_true(str_contains($r['body']['error'] ?? '', 'not PHP'), 'non-PHP content reports a PHP error');

// Oversize content (> MAX_UPDATE_SIZE, 2 MB), even with a matching hash
$oversize = $validUpdate . '//' . str_repeat('a', 2 * 1024 * 1024);
$seedCachedUpdate($oversize, hash('sha256', $oversize));
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update rejects oversize cached content');
assert_true(str_contains($r['body']['error'] ?? '', 'maximum size'), 'oversize content reports a size error');

// Syntactically invalid PHP, even with a matching hash
$broken = "<?php\ndefine('APP_VERSION', '99.0.0');\nfunction broken( {\n";
$seedCachedUpdate($broken, hash('sha256', $broken));
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update rejects syntactically invalid cached content');
assert_true(str_contains($r['body']['error'] ?? '', 'syntax'), 'invalid PHP reports a syntax error');

// Non-newer version, even with a matching hash
$older = "<?php\ndefine('APP_VERSION', '0.1.0');\n";
$seedCachedUpdate($older, hash('sha256', $older));
$r = req('apply_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(400, $r['status'], 'apply_update rejects non-newer cached version');
assert_true(str_contains($r['body']['error'] ?? '', 'No newer version'), 'non-newer version reports no newer version');

assert_eq($indexHashBefore, hash_file('sha256', __DIR__ . '/index.php'), 'rejected updates leave index.php untouched');
$seedCachedUpdate(null, null);

// check_update serves a fresh (<24h) cached result without fetching.
// Seed the cache so the suite never downloads the update from GitHub.
$ins = $updateDb->prepare("INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value");
$ins->execute(['last_update_check_at', date('c')]);
$ins->execute(['latest_version', '0.5.0']);
$ins->execute(['update_available', '0']);
$r = req('check_update', [], 'POST', $adminCsrf, $cookieFile);
assert_eq(200, $r['status'], 'check_update returns 200 from cache');
assert_eq(false, $r['body']['update_available'], 'check_update reports no update from seeded cache');

// GITHUB_RAW_URL defined in CONFIGURATION section (before API router)
$source = file_get_contents(__DIR__ . '/index.php');
$configPos = strpos($source, 'CONFIGURATION');
$routerPos = strpos($source, 'API ROUTER');
$constPos = strpos($source, "define('GITHUB_RAW_URL'");
assert_true($configPos !== false, 'CONFIGURATION section exists');
assert_true($routerPos !== false, 'API ROUTER section exists');
assert_true($constPos !== false, 'GITHUB_RAW_URL constant defined');
assert_true($constPos < $routerPos, 'GITHUB_RAW_URL defined before API router');

// apply_update must refuse non-newer versions. Without this, a stale cached release
// (e.g. main still on an older tag) downgrades and overwrites index.php.
assert_true(
  str_contains($source, "version_compare(\$newVersion, APP_VERSION, '>')"),
  'apply_update only applies strictly newer versions'
);

// The board card and the modal's tracking button must count from the same
// anchor, otherwise the modal restarts from a stale server elapsed value.
assert_true(str_contains($source, 'cardElapsedSeconds(card)'), 'running timers use a shared elapsed helper');
assert_true(str_contains($source, 'runningTime._since'), 'board timer stores the shared anchor');
assert_true(str_contains($source, 'running._since'), 'modal tracking button uses the shared anchor');

// Hovering a #card reference shows the referred card title.
assert_true(str_contains($source, 'data-card-ref='), 'card references carry a data-card-ref hook');
assert_true(str_contains($source, '.card-ref-tooltip'), 'card reference tooltip style exists');
assert_true(str_contains($source, 'function _showCardRefTooltip'), 'card reference tooltip has a show helper');
assert_true(str_contains($source, 'link.contains(e.relatedTarget)'), 'tooltip hides only when leaving the link');

// Tags are editable from Project Settings.
assert_true(str_contains($source, "'update_tag' => apiUpdateTag()"), 'update_tag route registered');
assert_true(str_contains($source, 'function apiUpdateTag'), 'apiUpdateTag function defined');
assert_true(str_contains($source, 'showEditTag(id)'), 'tag edit modal exists');
assert_true(str_contains($source, 'updateTag(id)'), 'tag update handler exists');
assert_true(str_contains($source, 'App.showEditTag('), 'settings tag list exposes the edit action');
assert_true(str_contains($source, '.tag-sep'), 'tag edit/delete separator style exists');

// apply_update requires admin (unauthenticated returns 403)
$noAuthCookie2 = tempnam(sys_get_temp_dir(), 'kanban_noauth_');
$r = req('apply_update', [], 'POST', '', $noAuthCookie2);
assert_eq(403, $r['status'], 'apply_update requires admin');
@unlink($noAuthCookie2);

// index.php.bak blocked by security
$ch = curl_init("$BASE/index.php.bak");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => false]);
curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assert_eq(403, $code, 'index.php.bak blocked by security');

// ─── PROJECT REPORTING SETTINGS ─────────────────────────
section('Project Reporting Settings');

// New project has default week_start_day=1 (Monday) and cycle_reset_day=1
$r = req('create_project', ['name' => 'Reporting Test'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create reporting test project');
$reportProjId = $r['body']['id'];

$r = req('list_projects');
$rp = array_values(array_filter($r['body'], fn($p) => $p['id'] === $reportProjId))[0] ?? null;
assert_eq(1, (int)($rp['week_start_day'] ?? -1), 'default week_start_day is 1 (Monday)');
assert_eq(1, (int)($rp['cycle_reset_day'] ?? -1), 'default cycle_reset_day is 1');

// Update week_start_day to 0 (Sunday)
$r = req('update_project', ['id' => $reportProjId, 'week_start_day' => 0], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update week_start_day to 0');

$r = req('list_projects');
$rp = array_values(array_filter($r['body'], fn($p) => $p['id'] === $reportProjId))[0] ?? null;
assert_eq(0, (int)$rp['week_start_day'], 'week_start_day persisted as 0');

// Update cycle_reset_day to 25
$r = req('update_project', ['id' => $reportProjId, 'cycle_reset_day' => 25], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'update cycle_reset_day to 25');

$r = req('list_projects');
$rp = array_values(array_filter($r['body'], fn($p) => $p['id'] === $reportProjId))[0] ?? null;
assert_eq(25, (int)$rp['cycle_reset_day'], 'cycle_reset_day persisted as 25');

// Validate week_start_day range (must be 0-6)
$r = req('update_project', ['id' => $reportProjId, 'week_start_day' => 7], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'week_start_day=7 rejected');

$r = req('update_project', ['id' => $reportProjId, 'week_start_day' => -1], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'week_start_day=-1 rejected');

// Validate cycle_reset_day range (must be 1-31)
$r = req('update_project', ['id' => $reportProjId, 'cycle_reset_day' => 32], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'cycle_reset_day=32 rejected');

$r = req('update_project', ['id' => $reportProjId, 'cycle_reset_day' => 0], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'cycle_reset_day=0 rejected');

// Valid edge cases
$r = req('update_project', ['id' => $reportProjId, 'week_start_day' => 6], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'week_start_day=6 (Saturday) accepted');

$r = req('update_project', ['id' => $reportProjId, 'cycle_reset_day' => 31], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'cycle_reset_day=31 accepted');

// Both fields can be updated together
$r = req('update_project', ['id' => $reportProjId, 'week_start_day' => 1, 'cycle_reset_day' => 15], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'both fields updated together');

$r = req('list_projects');
$rp = array_values(array_filter($r['body'], fn($p) => $p['id'] === $reportProjId))[0] ?? null;
assert_eq(1, (int)$rp['week_start_day'], 'week_start_day=1 after combined update');
assert_eq(15, (int)$rp['cycle_reset_day'], 'cycle_reset_day=15 after combined update');

// Cleanup reporting test project
req('delete_project', ['id' => $reportProjId], 'POST', $adminCsrf);

// ─── LOCALE SETTINGS ────────────────────────────────────
section('Locale Settings');

// auth_status returns locale field (default 'en')
$r = req('auth_status');
assert_true(isset($r['body']['locale']), 'auth_status returns locale field');
assert_eq('en', $r['body']['locale'], 'default locale is en');

// Set locale to pt-BR
$r = req('auth_set_locale', ['locale' => 'pt-BR'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'set locale to pt-BR');

// Verify persistence
$r = req('auth_status');
assert_eq('pt-BR', $r['body']['locale'], 'locale persisted as pt-BR');

// Set locale to de
$r = req('auth_set_locale', ['locale' => 'de'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'set locale to de');

$r = req('auth_status');
assert_eq('de', $r['body']['locale'], 'locale persisted as de');

// Invalid locale rejected
$r = req('auth_set_locale', ['locale' => 'xx-INVALID'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid locale rejected');

// Empty locale rejected
$r = req('auth_set_locale', ['locale' => ''], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'empty locale rejected');

// Member cannot set locale
$r = req('auth_set_locale', ['locale' => 'fr'], 'POST', $memberCsrf, $memberCookie);
assert_eq(403, $r['status'], 'member cannot set locale');

// Reset locale back to en
$r = req('auth_set_locale', ['locale' => 'en'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'reset locale to en');

// ─── TIMEZONE SETTINGS ───────────────────────────────────
section('Timezone Settings');

// Users start with an empty timezone (browser default).
$r = req('auth_status');
assert_true(array_key_exists('timezone', $r['body']['user']), 'auth_status returns user timezone');
assert_eq('', $r['body']['user']['timezone'], 'default user timezone is empty');

// Set a timezone from account settings.
$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com', 'timezone' => 'America/Sao_Paulo'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'account_update accepts a valid timezone');

$r = req('auth_status');
assert_eq('America/Sao_Paulo', $r['body']['user']['timezone'], 'user timezone persisted');

// Invalid timezone names are rejected.
$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com', 'timezone' => 'Not A Zone'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'invalid timezone rejected');

$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com', 'timezone' => '../etc/passwd'], 'POST', $adminCsrf);
assert_eq(400, $r['status'], 'path-like timezone rejected');

// Omitting timezone keeps the stored value (API backward compatibility).
$r = req('account_update', ['name' => 'Admin', 'email' => 'admin@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'account_update without timezone succeeds');
$r = req('auth_status');
assert_eq('America/Sao_Paulo', $r['body']['user']['timezone'], 'omitted timezone is preserved');

// Guests have their own timezone definition.
$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Timezone Guest', 'can_comment' => 1, 'email' => 'tz@test.com'], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'create guest for timezone test');
$tzCookie = tempnam(sys_get_temp_dir(), 'kanban_tz_');
$tzLogin = guestLogin('tz@test.com', $tzCookie);
assert_eq(200, $tzLogin['status'], 'timezone guest login succeeds');
$tzCsrf = $tzLogin['csrf'];

$r = req('guest_project_info', ['project_id' => $adminProjectId], 'GET', '', $tzCookie);
assert_eq(200, $r['status'], 'guest project info returns 200');
assert_eq('', $r['body']['timezone'], 'default guest timezone is empty');

$r = req('guest_set_timezone', ['timezone' => 'Europe/Berlin'], 'POST', $tzCsrf, $tzCookie);
assert_eq(200, $r['status'], 'guest timezone can be set');

$r = req('guest_project_info', ['project_id' => $adminProjectId], 'GET', '', $tzCookie);
assert_eq('Europe/Berlin', $r['body']['timezone'], 'guest timezone persisted');

$r = req('guest_set_timezone', ['timezone' => 'Bad/../Zone'], 'POST', $tzCsrf, $tzCookie);
assert_eq(400, $r['status'], 'invalid guest timezone rejected');

$anonTzCookie = tempnam(sys_get_temp_dir(), 'kanban_anon_tz_');
$r = req('auth_status', [], 'GET', '', $anonTzCookie);
$anonTzCsrf = $r['body']['csrf_token'] ?? '';
$r = req('guest_set_timezone', ['timezone' => 'UTC'], 'POST', $anonTzCsrf, $anonTzCookie);
assert_eq(401, $r['status'], 'guest timezone requires a guest session');
@unlink($anonTzCookie);
@unlink($tzCookie);

// The UI renders UTC timestamps through the timezone-aware formatter.
$src = file_get_contents(__DIR__ . '/index.php');
assert_true(str_contains($src, 'formatDateTime(str)'), 'timezone-aware formatDateTime helper exists');
assert_true(str_contains($src, 'id="account-timezone"'), 'account settings expose a timezone selector');
assert_true(str_contains($src, 'this.formatDateTime(card.created_at)'), 'card timestamps use the timezone formatter');
assert_true(str_contains($src, 'this.formatDateTime(c.created_at)'), 'comment timestamps use the timezone formatter');
assert_true(str_contains($src, "if (\$version < 13)"), 'timezone migration is versioned');
assert_true(str_contains($src, "if (\$version < 14)"), 'guest OTP migration is versioned');

// ─── CODE QUALITY ────────────────────────────────────────
section('Code Quality');

$src = file_get_contents(__DIR__ . '/index.php');

// Helper functions exist
assert_true(str_contains($src, 'function setSetting('), 'setSetting helper defined');
assert_true(str_contains($src, 'function rotateRecoveryKey('), 'rotateRecoveryKey helper defined');
assert_true(str_contains($src, 'function formatEventText('), 'formatEventText helper defined');

// Helpers are actually used (not dead code)
assert_true(substr_count($src, 'setSetting(') >= 3, 'setSetting used in multiple places');
assert_true(substr_count($src, 'rotateRecoveryKey(') >= 3, 'rotateRecoveryKey used in multiple places');
assert_true(substr_count($src, 'formatEventText(') >= 3, 'formatEventText used in multiple places');

// Sessions must survive mobile browser suspension and server-side GC
assert_true(str_contains($src, "ini_set('session.gc_maxlifetime'"), 'Session GC lifetime is extended');
assert_true(str_contains($src, "'lifetime' => SESSION_LIFETIME"), 'Session cookie has a persistent lifetime');

// SVG icons must stay well-formed (regression: formatter inserted spaces inside tags)
preg_match_all('/<\s*svg\b.*?<\s*\/\s*svg\s*>/is', $src, $svgMatches);
assert_true(count($svgMatches[0]) > 0, 'SVG icons found in source');
$badSvg = [];
foreach ($svgMatches[0] as $svgIndex => $svg) {
  if (
    preg_match('/<\s+\/?\s*[a-z]/i', $svg) ||
    preg_match('/\w\s+-\s+\w/', $svg) ||
    preg_match('/\b\w+\s+=/', $svg) ||
    preg_match('/\/\s+>/', $svg)
  ) {
    $badSvg[] = $svgIndex + 1;
  }
}
assert_eq([], $badSvg, 'SVG markup has no spaces inside tags or attributes');
$openSvgCount = preg_match_all('/<svg\b/i', $src);
$closeSvgCount = preg_match_all('/<\/svg\s*>/i', $src);
assert_eq($openSvgCount, $closeSvgCount, 'every SVG icon has a matching closing tag');

// Regression: the formatter must not space out tags or template expressions
assert_true(!str_contains($src, '$ {'), 'template expressions are not split by spaces');
assert_true(!str_contains($src, '< /'), 'closing tags are not split by spaces');
assert_true(str_contains($src, '$(\'#navbar-actions\').html(`<div id="user-menu-slot">${this.renderUserMenu()}</div>`)'), 'user menu slot is rendered from a clean template');

// Favicon: large glyph, same style as the Emmmail icon
preg_match('/rel="icon" href="data:image\/svg\+xml,([^"]+)"/', $src, $iconMatch);
$favicon = $iconMatch[1] ?? '';
assert_true($favicon !== '', 'favicon is defined');
assert_true(str_contains($favicon, "viewBox='0 0 32 32'"), 'favicon uses the 32x32 canvas');
assert_true(str_contains($favicon, "rx='7'"), 'favicon matches the Emmmail corner radius');
assert_true(str_contains($favicon, "fill='%232e3440'"), 'favicon matches the Emmmail background');
assert_true(str_contains($favicon, "fill='%2388c0d0'"), 'favicon uses the Emmmail accent dot');
assert_true(str_contains($favicon, "M6 7h13v4"), 'favicon draws a large T glyph');
assert_true(!str_contains($favicon, '<text'), 'favicon does not depend on a font');

// No leftover duplication of the patterns these helpers replaced
$rawUpsertCount = preg_match_all('/INSERT INTO settings.*ON CONFLICT.*DO UPDATE/', $src);
assert_eq(1, $rawUpsertCount, 'settings upsert only appears in setSetting helper');

$rawRotateCount = preg_match_all('/UPDATE users SET recovery_key_hash/', $src);
assert_eq(2, $rawRotateCount, 'recovery key updates only appear in recovery-key helpers');

// Output encoding helpers and safe color rendering
assert_true(str_contains($src, 'jsArg('), 'jsArg helper defined for inline JS values');
assert_true(str_contains($src, 'safeColor('), 'safeColor helper defined for dynamic colors');
assert_true(str_contains($src, 'fileUrl(path)'), 'attachment URLs use the session cookie');
assert_true(!str_contains($src, 'this.guestToken'), 'guest token is not sent by the frontend');
assert_true(str_contains($src, "const start = this.esc(e.start_time || '')"), 'time entries escape legacy start_time values');
assert_true(str_contains($src, 'this.esc(this.formatDate(date))'), 'time report date groups are escaped');
assert_true(str_contains($src, 'csvUrl'), 'CSV export URL is built');
assert_true(str_contains($src, '&quot;') && str_contains($src, '&#39;'), 'attribute escaper handles both quote types');
assert_true(substr_count($src, 'DOMPurify.sanitize(marked.parse') >= 4, 'all rendered markdown paths sanitize before display/edit');

// Dead code removed
assert_true(!str_contains($src, 'QUILL_TOOLBAR_FULL'), 'QUILL_TOOLBAR_FULL removed (consolidated)');
assert_true(!str_contains($src, 'QUILL_TOOLBAR_COMPACT'), 'QUILL_TOOLBAR_COMPACT removed (consolidated)');

// Quill toolbar must not be focusable (sibling query, not ancestor closest)
assert_true(str_contains($src, "parentNode.querySelector('.ql-toolbar')"), 'Quill toolbar found via sibling query (not closest)');
assert_true(!str_contains($src, "closest('.ql-toolbar')"), 'Quill toolbar does not use closest (broken for sibling)');
assert_true(str_contains($src, "toolbar.querySelectorAll('button, select')") && str_contains($src, "tabindex', '-1')"), 'Toolbar children get tabindex=-1 to remove from tab order');

// selectTagColor must not hardcode a specific hidden input ID (bug: project settings uses different ID)
assert_true(!str_contains($src, "selectTagColor(el, color) {\n") || !str_contains($src, "\$('#new-tag-color').val(color)"), 'selectTagColor does not hardcode new-tag-color input');

// Card tags: clicking the tag opens the picker, the X removes the tag
$tagHtmlPos = strpos($src, 'const tagsHtml = assignedTags.map(t =>');
$cardTagHtml = $tagHtmlPos === false ? '' : substr($src, $tagHtmlPos, 600);
assert_true(str_contains($cardTagHtml, 'App.showTagPicker(${cardId})'), 'clicking a card tag opens the tag picker');
assert_true(str_contains($cardTagHtml, 'event.stopPropagation();App.toggleTag(${cardId},${t.id})'), 'tag X removes the tag without opening the picker');
assert_true(str_contains($cardTagHtml, 'tag-remove'), 'card tag has an X remove control');
assert_true(str_contains($cardTagHtml, '<svg viewBox="0 0 12 12"'), 'card tag remove control renders an X icon');
assert_true((bool) preg_match('/\.tag-remove\s*\{[^}]*display:\s*inline-flex[^}]*align-items:\s*center[^}]*justify-content:\s*center/s', $src), 'tag remove X is centered in its box');

// formatDate helper exists and uses Intl.DateTimeFormat
assert_true(str_contains($src, 'formatDate('), 'formatDate helper defined');
assert_true(str_contains($src, 'Intl.DateTimeFormat'), 'formatDate uses Intl.DateTimeFormat');

// loadComments error handling prevents stuck "Loading..." state
assert_true(str_contains($src, 'loadComments(cardId)'), 'loadComments function defined');
assert_true(str_contains($src, "catch (e)") && str_contains($src, 'Failed to load comments'), 'loadComments has try/catch with fallback message');
assert_true(str_contains($src, '.fail(()') && str_contains($src, 'Failed to load comments'), 'loadComments has .fail() handler');
assert_true(str_contains($src, 'safeContent') && str_contains($src, "c.content || ''"), 'loadComments null-safes comment content');

// loadProjectWatchState null-user guard prevents crash
assert_true(str_contains($src, 'this.user && watchers.some'), 'loadProjectWatchState null-checks this.user');

// Attachment uploads must notify the user when a file is rejected
assert_true(!str_contains($src, 'max 10MB'), 'upload size error does not hardcode 10MB');
assert_true(str_contains($src, 'function formatBytes('), 'formatBytes helper defined');
assert_true(str_contains($src, 'UPLOAD_ERR_INI_SIZE'), 'upload handler handles PHP upload_max_filesize errors');
$uploadFn = substr($src, strpos($src, 'uploadFiles(cardId, files) {'));
$uploadFn = substr($uploadFn, 0, strpos($uploadFn, 'initDropZone()'));
assert_true(str_contains($uploadFn, '.fail('), 'uploadFiles has a failure handler');
assert_true(str_contains($uploadFn, 'this.toast('), 'uploadFiles toasts failed uploads');
assert_true(str_contains($uploadFn, 'const total = files.length;'), 'uploadFiles captures the file count before clearing the input');
assert_true(str_contains($uploadFn, 'failed.length < total'), 'uploadFiles refreshes after the input FileList is cleared');

// Footer must not overlap content on long pages (flex layout, not fixed)
assert_true(str_contains($src, "flex-direction: column") && str_contains($src, "height: 100dvh"), 'Body is a full-height flex app shell');
assert_true(!str_contains($src, "position: fixed") || !preg_match('/\.app-footer\s*\{[^}]*position\s*:\s*fixed/', $src), 'Footer is not position:fixed');
assert_true(str_contains($src, "margin-top: auto"), 'Footer uses margin-top:auto to stay at bottom');
assert_true(str_contains($src, 'the guy behind <a href="https://usebare.org?ref=Tasssks&utm_source=Tasssks&utm_media=Instance&utm_content=<?= APP_VERSION ?>"'), 'footer credits Use Bare with the current version');
assert_true(!str_contains($src, 'abtz.co?ref='), 'footer no longer links to Abtz Labs');

// Board must fit the viewport (desktop and mobile) instead of scrolling past the fold
assert_true(!str_contains($src, 'min-height: calc(100vh - 110px)'), 'Board does not use a hardcoded viewport offset for min-height');
assert_true(!str_contains($src, 'max-height: calc(100vh - 150px)'), 'Columns do not use a hardcoded viewport offset for max-height');
assert_true((bool) preg_match('/#view-board\s*\{[^}]*display:\s*flex/', $src), '#view-board is a flex child of the app shell');
assert_true((bool) preg_match('/\.board\s*\{[^}]*flex:\s*1/', $src), '.board fills the remaining viewport height');
assert_true((bool) preg_match('/\.column\s*\{[^}]*max-height:\s*100%/s', $src), 'Columns are capped at the board height');
assert_true((bool) preg_match('/\.column-cards\s*\{[^}]*overflow-y:\s*auto/', $src), 'Card lists scroll inside their column');
assert_true((bool) preg_match('/\.projects-view\s*\{[^}]*overflow-y:\s*auto/', $src), 'Non-board views scroll inside the app shell');

// Time tracking form must fit narrow screens (no horizontal overflow)
$mobileCss = preg_match('/@media \(max-width: 768px\) \{(.*)/s', $src, $m) ? $m[1] : '';
assert_true((bool) preg_match('/\.time-form-row\s*\{[^}]*flex-wrap:\s*wrap/s', $mobileCss), 'time form rows wrap on mobile');
assert_true((bool) preg_match('/\.time-input-group\s*\{[^}]*min-width:\s*0/s', $mobileCss), 'time input groups can shrink on mobile');
assert_true((bool) preg_match('/\.time-input-group input\[type="time"\]\s*\{[^}]*width:\s*auto/s', $mobileCss), 'time inputs shrink instead of keeping a fixed width');
assert_true((bool) preg_match('/\.time-entries-table th,\s*\.time-entries-table td\s*\{[^}]*padding:\s*4px/s', $mobileCss), 'time entries table uses tighter padding on mobile');
assert_true((bool) preg_match('/\[id\^="time-entries-"\]\s*\{[^}]*overflow-x:\s*auto/s', $mobileCss), 'time entries table scrolls horizontally instead of clipping on mobile');

// Time tracking UX: date first, cross-midnight support, editable entries
$datePos = strpos($src, 'id="time-date"');
$startPos = strpos($src, 'id="time-start"');
assert_true($datePos !== false && $startPos !== false && $datePos < $startPos, 'date picker comes before the time pickers');
assert_true(str_contains($src, 'time-overnight'), 'time form shows an overnight hint');
assert_true(str_contains($src, 'time-next-day'), 'cross-midnight entries are marked in the list');
assert_true(str_contains($src, 'editTimeEntry('), 'editTimeEntry function defined');
$timeRow = substr($src, strpos($src, 'const actions = e.can_edit ?'));
$timeRow = substr($timeRow, 0, strpos($timeRow, '</tr>'));
assert_eq(1, substr_count($timeRow, 'App.confirmDeleteTimeEntry('), 'each time entry row has a single delete button');
assert_true(str_contains($timeRow, 'e.can_edit'), 'time entry actions are gated by edit permission');
assert_true(str_contains($src, 'saveTimeEntry('), 'saveTimeEntry function defined');
assert_true(str_contains($src, "api('update_time_entry'"), 'edit sends update_time_entry');
$addTimeFn = substr($src, strpos($src, 'addTimeEntry(cardId) {'));
$addTimeFn = substr($addTimeFn, 0, strpos($addTimeFn, 'endTimeEntry('));
assert_true(str_contains($addTimeFn, "toast('Time entry saved.'"), 'addTimeEntry confirms the save');
assert_true(!str_contains($addTimeFn, 'time-section'), 'time form stays open after saving an entry');

// iOS does not zoom in on focus when form controls are at least 16px
assert_true((bool) preg_match('/input\[type="text"\],\s*input\[type="email"\],\s*input\[type="password"\],\s*input\[type="date"\],\s*input\[type="time"\],\s*textarea,\s*select,\s*\.ql-editor\s*\{[^}]*font-size:\s*16px/s', $mobileCss), 'mobile form controls use 16px font to stop iOS focus zoom');

// Modal must fit the mobile visual viewport and scroll inside it
assert_true((bool) preg_match('/\.modal\s*\{[^}]*max-height:\s*80dvh/s', $src), 'modal height uses dvh');
assert_true((bool) preg_match('/\.modal\s*\{[^}]*max-height:\s*calc\(100dvh - 48px\)/s', $mobileCss), 'mobile modal height uses dvh');
assert_true((bool) preg_match('/\.modal-body-scroll\s*\{[^}]*overscroll-behavior:\s*contain/s', $src), 'modal scroll does not chain to the page');

// Long URLs in descriptions must wrap instead of overflowing the card modal
assert_true((bool) preg_match('/\.markdown-body\s*\{[^}]*overflow-wrap:\s*break-word/s', $src), 'markdown text wraps long words');
assert_true((bool) preg_match('/\.markdown-body\s*\{[^}]*word-break:\s*break-word/s', $src), 'markdown text breaks long words');

// Mobile Add Card: first tap must not be lost to keyboard dismissal
assert_true(str_contains($src, 'interactive-widget=resizes-content'), 'mobile viewport resizes when the keyboard opens');
assert_true((bool) preg_match('/button,\s*\.btn\s*\{[^}]*touch-action:\s*manipulation/s', $src), 'buttons use touch-action manipulation');
assert_true(str_contains($src, 'ontouchstart="App.createCard('), 'Add Card acts on touchstart before the keyboard closes');
assert_true(str_contains($src, "visualViewport.addEventListener('resize'"), 'modal tracks visual viewport resize');
assert_true(str_contains($src, '_syncModalViewport()'), 'modal viewport sync helper exists');
assert_true(str_contains($src, 'if (this._creatingCard) return;'), 'createCard ignores duplicate taps');
assert_true(str_contains($src, 'enterkeyhint="done"'), 'mobile keyboard offers a done action');
$createCardFn = substr($src, strpos($src, 'createCard(columnId, event) {'));
$createCardFn = substr($createCardFn, 0, strpos($createCardFn, 'openCard(cardId) {'));
assert_true(str_contains($createCardFn, '.fail('), 'createCard reports failed requests');
assert_true(str_contains($createCardFn, "$('#new-card-title').blur();"), 'createCard dismisses the keyboard before submitting');
assert_true(str_contains($createCardFn, 'setTimeout(submit, 250)'), 'createCard waits for the keyboard to settle before posting');

// The update badge must not wipe project navbar actions
$badgeFn = substr($src, strpos($src, '_updateSettingsBadge() {'));
$badgeFn = substr($badgeFn, 0, strpos($badgeFn, '_showUpdateToast('));
assert_true(str_contains($badgeFn, 'user-menu-slot'), 'update badge re-renders only the user menu');
assert_true(!str_contains($badgeFn, '#navbar-actions'), 'update badge does not replace the whole navbar');
assert_true(str_contains($src, '<div id="user-menu-slot">'), 'user menu is wrapped in its own slot');

// Text replacements: typographic shortcuts
assert_true(str_contains($src, 'TEXT_REPLACEMENTS'), 'TEXT_REPLACEMENTS map defined');
assert_true(str_contains($src, "':check:'") && str_contains($src, "'\\u2705'"), ':check: maps to checkmark');
assert_true(str_contains($src, "':cross:'") && str_contains($src, "'\\u274C'"), ':cross: maps to cross');
assert_true(str_contains($src, "':x:'") && str_contains($src, "'\\u274C'"), ':x: maps to cross');
assert_true(str_contains($src, "'->'") && str_contains($src, "'\\u2192'"), "-> maps to right arrow");
assert_true(str_contains($src, "':arrow-right:'") && str_contains($src, "'\\u2192'"), ":arrow-right: maps to right arrow");
assert_true(str_contains($src, "'--'") && str_contains($src, "'\\u2014'"), "-- maps to em dash");
assert_true(str_contains($src, "':emdash:'") && str_contains($src, "'\\u2014'"), ":emdash: maps to em dash");
assert_true(str_contains($src, "'<-'") && str_contains($src, "'\\u2190'"), "<- maps to left arrow");
assert_true(str_contains($src, '_applyReplacements('), '_applyReplacements helper defined');
assert_true(str_contains($src, '_initQuillReplacements('), '_initQuillReplacements helper defined');
assert_true(str_contains($src, 'quill.getText()'), 'Quill handler checks full editor text (not just delta fragment)');

// Pasting a URL over selected text turns the selection into a link
assert_true(str_contains($src, 'const _quillInstances = new WeakMap();'), 'Quill instances are registered for paste handling');
assert_true(str_contains($src, '_quillInstances.set(quill.root, quill);'), 'each Quill editor registers its root');
assert_true(str_contains($src, "document.addEventListener('paste'"), 'paste handler is registered');
assert_true(str_contains($src, '_normalizePastedUrl(text)'), 'pasted text is checked for a URL');
assert_true(str_contains($src, 'range.length === 0'), 'paste link conversion requires a selection');
assert_true(str_contains($src, "quill.formatText(range.index, range.length, 'link', url, Quill.sources.USER)"), 'pasted URL is applied as a link to the selection');

// Webhook UX overhaul: preset-specific fields, edit, test
assert_true(str_contains($src, 'togglePresetFields()'), 'togglePresetFields function defined');
assert_true(str_contains($src, 'editWebhook('), 'editWebhook function defined');
assert_true(str_contains($src, 'testWebhook('), 'testWebhook function defined');
assert_true(str_contains($src, "webhook-bot-token") && str_contains($src, "webhook-chat-id"), 'Telegram fields (bot-token, chat-id) exist in form');
assert_true(str_contains($src, "webhook-slack-template"), 'Slack template field exists in form');
assert_true(str_contains($src, "form-group-hint"), 'form-group-hint CSS class used for setup instructions');
assert_true(str_contains($src, 'id="setup-token"'), 'setup form has a setup token field');
assert_true(str_contains($src, "update_webhook") && str_contains($src, "test_webhook"), 'update_webhook and test_webhook API routes registered');
assert_true(str_contains($src, 'apiUpdateWebhook'), 'apiUpdateWebhook function defined');
assert_true(str_contains($src, 'apiTestWebhook'), 'apiTestWebhook function defined');
assert_true(str_contains($src, 'bot_token TEXT') || str_contains($src, "ADD COLUMN bot_token"), 'bot_token column added to project_webhooks');
assert_true(str_contains($src, 'chat_id TEXT') || str_contains($src, "ADD COLUMN chat_id"), 'chat_id column added to project_webhooks');
assert_true(str_contains($src, 'message_template TEXT') || str_contains($src, "ADD COLUMN message_template"), 'message_template column added to project_webhooks');
assert_true(str_contains($src, '{{event}}') || str_contains($src, '{{project}}'), 'Template variable placeholders supported');

// Card detail: column selector dropdown
assert_true(str_contains($src, 'moveCardToColumn('), 'moveCardToColumn function defined');
assert_true(str_contains($src, 'webhook-column') || str_contains($src, 'card-column-select') || str_contains($src, "id=\"card-column"), 'Column selector element exists in card detail');

// Card cross-references: #123 in description links to card
assert_true(str_contains($src, 'linkCardRefs('), 'linkCardRefs helper defined');
assert_true(str_contains($src, '#/card/') || str_contains($src, '#project/') || str_contains($src, '#projects/'), 'Card reference links use hash-based URL');

// Card reference autocomplete
assert_true(str_contains($src, '_initCardRefAutocomplete('), '_initCardRefAutocomplete helper defined');
assert_true(str_contains($src, 'card-ref-dropdown') || str_contains($src, 'cardRefDropdown'), 'Card ref dropdown element exists');
assert_true(str_contains($src, 'getBounds('), 'Uses Quill getBounds for dropdown positioning');

// Card title is required — show feedback instead of silently failing
assert_true(str_contains($src, "this.toast('Title is required.')"), 'createCard shows toast when title is empty');

// Card title inline editing (no separate modal)
assert_true(str_contains($src, 'editCardTitleInline('), 'editCardTitleInline helper defined');
assert_true(str_contains($src, 'ondblclick') && str_contains($src, 'editCardTitleInline'), 'title span has ondblclick for inline edit');
assert_true(str_contains($src, 'btn-edit-title') && str_contains($src, 'editCardTitleInline'), 'edit button calls editCardTitleInline');
assert_true(!str_contains($src, 'editCardTitle(') || str_contains($src, 'editCardTitleInline('), 'old editCardTitle modal removed');

// Card description inline editing (no separate modal)
assert_true(str_contains($src, 'editCardDescriptionInline('), 'editCardDescriptionInline helper defined');
assert_true(str_contains($src, 'saveCardDescriptionInline('), 'saveCardDescriptionInline helper defined');
assert_true(!str_contains($src, 'editCardDescription(') || str_contains($src, 'editCardDescriptionInline('), 'old editCardDescription modal removed');

// Refetch on window focus (vue-query-like refetchOnWindowFocus)
assert_true(str_contains($src, 'refetchActiveView('), 'refetchActiveView helper defined');
assert_true(str_contains($src, "addEventListener('focus'"), 'Window focus listener registered');
assert_true(str_contains($src, "addEventListener('visibilitychange'"), 'Visibility change listener registered');
assert_true(str_contains($src, "hasClass('active')") && str_contains($src, 'refetchActiveView'), 'refetchActiveView guards against open modal');
assert_true(str_contains($src, '_activeRequests'), 'In-flight request counter prevents overlapping refetches');

// ─── TAG FILTER ──────────────────────────────────────────
section('Tag Filter');

$src = file_get_contents(__DIR__ . '/index.php');

// Filter button exists in toolbar
assert_true(str_contains($src, 'tag-filter-btn'), 'tag-filter-btn CSS class defined');
assert_true(str_contains($src, 'toggleTagFilter('), 'toggleTagFilter JS function referenced');
assert_true(str_contains($src, 'applyTagFilter('), 'applyTagFilter JS function referenced');
assert_true(str_contains($src, 'clearTagFilter('), 'clearTagFilter JS function referenced');

// Filter state
assert_true(str_contains($src, '_activeFilters'), '_activeFilters state variable used');
assert_true(str_contains($src, 'new Set()') || str_contains($src, '_activeFilters ='), '_activeFilters initialized as Set');

// Filter dropdown markup
assert_true(str_contains($src, 'tag-filter-dropdown'), 'tag-filter-dropdown class defined');
assert_true(str_contains($src, 'tag-filter-row'), 'tag-filter-row class defined');
assert_true(str_contains($src, 'tag-filter-apply'), 'tag-filter-apply button class defined');

// Filter logic in renderBoard
assert_true(str_contains($src, '_activeFilters.size') || str_contains($src, '_activeFilters.has'), 'renderBoard checks _activeFilters');

// Filter clears on project switch
assert_true(str_contains($src, '_activeFilters') && str_contains($src, 'loadBoard('), '_activeFilters cleared on project load');

// Filter count badge
assert_true(str_contains($src, 'filter-count') || str_contains($src, 'filter-badge'), 'filter count badge element exists');

// CSS for filter dropdown
assert_true(str_contains($src, '.tag-filter-dropdown'), 'tag-filter-dropdown CSS rule defined');
assert_true(str_contains($src, '.tag-filter-row'), 'tag-filter-row CSS rule defined');

// ─── PROJECT SORT & SEARCH ──────────────────────────────
section('Project Sort & Search');

$src = file_get_contents(__DIR__ . '/index.php');

// DB migration: position column on projects
assert_true(str_contains($src, 'ALTER TABLE projects ADD COLUMN position'), 'migration adds position column to projects');
assert_true(str_contains($src, 'ALTER TABLE users ADD COLUMN session_version'), 'migration adds session_version to users');
assert_true(str_contains($src, 'ALTER TABLE login_attempts ADD COLUMN email'), 'migration adds email to login_attempts');
assert_true(str_contains($src, 'ALTER TABLE users ADD COLUMN password_reset_required'), 'migration adds password_reset_required to users');
assert_true(str_contains($src, 'ALTER TABLE time_entries ADD COLUMN finished_at'), 'migration adds finished_at to time_entries');
assert_true(str_contains($src, 'ALTER TABLE users ADD COLUMN timezone'), 'migration adds timezone to users');
assert_true(str_contains($src, 'ALTER TABLE comments ADD COLUMN guest_id'), 'migration adds guest_id to comments');
assert_true(str_contains($src, 'user_version = 15'), 'migration version bumped to 15');
assert_true(str_contains($src, 'CREATE TABLE IF NOT EXISTS guest_otp_codes'), 'guest OTP codes table migration exists');

// Backend: reorder_projects endpoint
assert_true(str_contains($src, 'reorder_projects'), 'reorder_projects route exists');
assert_true(str_contains($src, 'apiReorderProjects'), 'apiReorderProjects function defined');

// Backend: list_projects orders by position
assert_true(str_contains($src, 'ORDER BY position') && str_contains($src, 'list_projects'), 'list_projects orders by position');

// Frontend: SortableJS on project list
assert_true(str_contains($src, 'initProjectSortable'), 'initProjectSortable helper defined');
assert_true(str_contains($src, "projects-list") && str_contains($src, 'Sortable'), 'SortableJS initialized on projects-list');

// Scrolling the project list on mobile must not start a reorder. Same guard as cards.
$projectSortableFn = substr($src, strpos($src, 'initProjectSortable() {'));
$projectSortableFn = substr($projectSortableFn, 0, strpos($projectSortableFn, 'searchProjects(query) {'));
assert_true(str_contains($projectSortableFn, 'delay: 500'), 'project drag waits before starting on touch');
assert_true(str_contains($projectSortableFn, 'delayOnTouchOnly: true'), 'project drag delay applies only to touch');
assert_true(str_contains($projectSortableFn, 'touchStartThreshold: 5'), 'project drag tolerates a small finger movement');

// Project cards must show the same drag visuals as task cards
assert_true(str_contains($projectSortableFn, "chosenClass: 'sortable-chosen'"), 'project drag marks the chosen card');
assert_true((bool) preg_match('/\.project-card\.sortable-ghost\s*\{[^}]*opacity:\s*0\.4/s', $src), 'project ghost fades like a card');
assert_true((bool) preg_match('/\.project-card\.sortable-ghost\s*\{[^}]*background:\s*var\(--primary-light\)/s', $src), 'project ghost uses the card highlight');
assert_true((bool) preg_match('/\.project-card\.sortable-chosen\s*\{[^}]*transform:\s*rotate\(-2deg\)\s*scale\(1\.03\)/s', $src), 'project chosen card lifts and tilts like a card');
assert_true((bool) preg_match('/\.project-card\.sortable-chosen\s*\{[^}]*box-shadow:\s*var\(--shadow-lg\)/s', $src), 'project chosen card gets the card shadow');

// Frontend: project search
assert_true(str_contains($src, 'searchProjects('), 'searchProjects function defined');
assert_true(str_contains($src, 'project-search') || str_contains($src, 'projects-search'), 'project search input exists');

// ─── COLUMN MENU ─────────────────────────────────────────
section('Column Menu');

$src = file_get_contents(__DIR__ . '/index.php');

// Backend
assert_true(str_contains($src, "'move_all_cards' => apiMoveAllCards()"), 'move_all_cards route registered');
assert_true(str_contains($src, 'function apiMoveAllCards'), 'apiMoveAllCards function defined');

// Auth matches apiDeleteColumn
assert_true(preg_match('/function apiMoveAllCards.*?requireOwner\(/s', $src) === 1, 'apiMoveAllCards uses requireOwner');

// Target column lookup is scoped to the source project
assert_true(str_contains($src, 'SELECT id FROM columns_ WHERE id = ? AND project_id = ?'), 'target column lookup is scoped by project_id');

// Frontend: meatball menu replaces the delete button
assert_true(str_contains($src, 'column-menu'), 'column-menu class defined');
assert_true(str_contains($src, 'column-menu-toggle'), 'column-menu-toggle class defined');
assert_true(str_contains($src, 'toggleColumnMenu('), 'toggleColumnMenu JS function defined');
assert_true(str_contains($src, 'showMoveAllCards('), 'showMoveAllCards JS function defined');
assert_true(str_contains($src, 'Move all cards to'), 'Move all cards to menu item rendered');
assert_true(str_contains($src, 'Delete column'), 'Delete column menu item rendered');

// The meatball toggle must not reuse .dropdown-toggle, whose 768px rule hides its last svg
assert_true(preg_match('/\.column-menu-toggle\s*\{[^}]*\}/s', $src) === 1, 'column-menu-toggle has its own CSS rule');
assert_true(str_contains($src, 'class="column-menu-toggle"'), 'column menu toggle button uses only its own class');

// Regression: the document click-outside handler only exempts .dropdown. A column menu
// wrapped only in .column-menu was closed by the same click that opened it.
assert_true(str_contains($src, 'class="column-menu dropdown"'), 'column menu wrapper also carries the dropdown class');
assert_true(str_contains($src, "closest('.dropdown')"), 'click-outside handler still keys off .dropdown');

// The target select should default to the next column along the board, not the first one.
assert_true(str_contains($src, 'this.columns[this.columns.indexOf(col) + 1] || this.columns[0]'), 'default target is the next column, wrapping to the first');
assert_true(str_contains($src, "? ' selected' : ''"), 'the default target option is marked selected');

// SortableJS must not start a column drag from the menu
assert_true(str_contains($src, "filter: '.column-menu'"), 'column drag is filtered from the menu');

// Column drag needs the same touch guard as cards and project cards.
$columnSortableFn = substr($src, strpos($src, "const boardEl = document.getElementById('board')"));
$columnSortableFn = substr($columnSortableFn, 0, strpos($columnSortableFn, "document.querySelectorAll('.column-cards')"));
assert_true(str_contains($columnSortableFn, 'this._columnSortable.destroy()'), 'column sortable is destroyed before re-render');
assert_true(str_contains($columnSortableFn, 'delay: 500'), 'column drag waits before starting on touch');
assert_true(str_contains($columnSortableFn, 'delayOnTouchOnly: true'), 'column drag delay applies only to touch');
assert_true(str_contains($columnSortableFn, 'touchStartThreshold: 5'), 'column drag tolerates a small finger movement');
assert_true(str_contains($columnSortableFn, 'scroll: true'), 'column drag auto-scrolls the board');
assert_true(str_contains($src, '.column.sortable-chosen'), 'column chosen state has a style');

// ─── COLUMN COUNTS ───────────────────────────────────────
section('Column Counts');

$src = file_get_contents(__DIR__ . '/index.php');

// Dragging a card between columns moves the card in the DOM, but the per-column count
// badges were never refreshed, so they kept their old values after a manual move.
// initSortable has two card-move handlers (the guest path and the signed-in path) and
// both must refresh. Each handler is read as a bounded slice on purpose: a lazy regex
// over the whole file would match the updateColumnCounts definition further down and
// pass for the wrong reason. The bound of 1000 is measured: the last call in either
// handler sits at +752, and the next handler starts 2193 bytes later, so the slice
// cannot bleed into a neighbouring handler or reach the definition.
assert_true(str_contains($src, 'updateColumnCounts()'), 'updateColumnCounts helper exists');

$cardDragHandlers = 0;
$cardDragHandlersRefreshing = 0;
$cardDragHandlersCaching = 0;
$scanPos = 0;
while (($p = strpos($src, 'onEnd: (evt) => {', $scanPos)) !== false) {
  $cardDragHandlers++;
  $handler = substr($src, $p, 1000);
  if (str_contains($handler, 'updateColumnCounts()')) $cardDragHandlersRefreshing++;
  if (str_contains($handler, 'cached.column_id = newColumnId')) $cardDragHandlersCaching++;
  $scanPos = $p + 1;
}
assert_eq(2, $cardDragHandlers, 'initSortable has two card-move handlers (guest and signed-in)');
assert_eq($cardDragHandlers, $cardDragHandlersRefreshing, 'every card-move handler refreshes column counts');

// A drag moves the card in the DOM and on the server, but not in the this.cards cache.
// Leaving the cache stale made the move-all modal report "Move 0 cards" and made any
// later renderBoard() redraw the card back into the column it had left.
assert_eq($cardDragHandlers, $cardDragHandlersCaching, 'every card-move handler updates the client card cache');

$cardDragPos = strpos($src, "this.api('move_card'");
$cardDragTail = $cardDragPos === false ? '' : substr($src, $cardDragPos, 800);
assert_true(
  strpos($cardDragTail, 'updateColumnCounts()') !== false
    && strpos($cardDragTail, 'updateColumnCounts()') > strpos($cardDragTail, "'POST'"),
  'column counts refresh after move_card is sent'
);

// The counts must count the same thing renderBoard does: cards that are still visible,
// so the numbers stay correct while a tag filter or search is active.
assert_true(str_contains($src, ".card[data-id]:visible"), 'column counts count visible cards only');

// Other card mutations re-render the whole board, so they cannot drift.
assert_true(preg_match('/createCard\([^)]*\)\s*\{.*?refreshBoard\(\)/s', $src) === 1, 'createCard re-renders the board');
assert_true(preg_match('/deleteCard\([^)]*\)\s*\{.*?refreshBoard\(\)/s', $src) === 1, 'deleteCard re-renders the board');

// ─── ATTACHMENT LIGHTBOX ─────────────────────────────────
echo "\n" . colorBold('=== Attachment Lightbox ===') . "\n";
assert_true(str_contains($src, 'previewImage(src)'), 'previewImage function defined');
assert_true(str_contains($src, "overlay.className = 'lightbox'"), 'previewImage creates a .lightbox overlay');

// ESC must close the lightbox, not the card modal behind it. The lightbox check
// has to run before the #modal-overlay branch in the global keydown handler.
$globalKeydownPos = strpos($src, 'const mod = e.metaKey || e.ctrlKey;');
$escTail = $globalKeydownPos === false ? '' : substr($src, $globalKeydownPos, 700);
$lightboxEscPos = strpos($escTail, "\$('.lightbox').length");
$modalEscPos = strpos($escTail, "\$('#modal-overlay').hasClass('active')");
assert_true($lightboxEscPos !== false, 'Escape handler checks for an open lightbox');
assert_true(
  $lightboxEscPos !== false && $modalEscPos !== false && $lightboxEscPos < $modalEscPos,
  'Escape closes the lightbox before the card modal'
);

// ─── MODAL SCROLL RESET ──────────────────────────────────
echo "\n" . colorBold('=== Modal Scroll Reset ===') . "\n";
// Opening a modal must start at the top, otherwise a long card opened after a
// scrolled one inherits the previous scroll position.
assert_true(
  preg_match('/openModal\([^)]*\)\s*\{.*?\.scrollTop\(0\)/s', $src) === 1,
  'openModal resets the modal body scroll to the top'
);

// Cards with unread comments must stand out on the board. Opening the card is
// not enough: comments are marked seen only when the list scrolls into view, so
// opening and closing a card without reading does not clear the badge.
assert_true(str_contains($src, "' has-unread'"), 'unread card gets the has-unread class');
assert_true(str_contains($src, '.card.has-unread {'), 'unread card highlight style exists');
assert_true(str_contains($src, 'id="comments-seen-sentinel"'), 'comment seen sentinel exists');
assert_true(str_contains($src, "removeClass('has-unread')"), 'marking seen clears the unread highlight');

$observerStart = strpos($src, 'observeCommentsSeen(cardId) {');
$observerEnd = strpos($src, 'markCardCommentsSeen(cardId) {', $observerStart);
$observerFn = substr($src, $observerStart, $observerEnd - $observerStart);
assert_true(str_contains($observerFn, 'new IntersectionObserver'), 'comments use an IntersectionObserver');
assert_true(str_contains($observerFn, '#modal-body .modal-body-scroll'), 'observer is scoped to the modal scroll area');
assert_true(str_contains($observerFn, 'this.markCardCommentsSeen(cardId)'), 'observer marks comments seen when visible');
assert_true(str_contains($observerFn, 'this.disconnectCommentsSeen()'), 'observer disconnects after firing');

$openCardStart = strpos($src, 'openCard(cardId) {');
$openCardEnd = strpos($src, 'editCardTitleInline(cardId) {', $openCardStart);
$openCardFn = substr($src, $openCardStart, $openCardEnd - $openCardStart);
assert_true(!str_contains($openCardFn, "this.api('mark_comments_seen'"), 'opening a card does not mark comments seen');

$loadCommentsStart = strpos($src, 'loadComments(cardId) {');
$loadCommentsEnd = strpos($src, 'addComment(cardId) {', $loadCommentsStart);
$loadCommentsFn = substr($src, $loadCommentsStart, $loadCommentsEnd - $loadCommentsStart);
assert_true(str_contains($loadCommentsFn, 'this.observeCommentsSeen(cardId)'), 'observer starts after comments render');

// ─── DEV OTP FALLBACK ────────────────────────────────────
section('Dev OTP Fallback');

// Clear earlier codes so the per-IP rate limit cannot interfere.
$otpDb = new PDO('sqlite:' . $TEST_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$otpDb->exec('DELETE FROM guest_otp_codes');

$r = req('create_guest', ['project_id' => $adminProjectId, 'name' => 'Dev OTP Guest', 'email' => 'dev-otp@test.com'], 'POST', $adminCsrf);
$devGuestId = $r['body']['id'];

$r = req('update_smtp_settings', [
  'smtp_host' => '',
  'smtp_port' => 587,
  'smtp_user' => '',
  'smtp_from_email' => '',
  'smtp_from_name' => '',
  'smtp_encryption' => 'tls',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 'disable SMTP for dev OTP test');

$devPort = 0;
for ($p = $TEST_PORT + 4; $p < $TEST_PORT + 20; $p++) {
  $probe = @fsockopen('localhost', $p);
  if (!$probe) {
    $devPort = $p;
    break;
  }
  fclose($probe);
}
$devProc = proc_open(
  sprintf(
    'TASSSKS_DB_FILE=%s TASSSKS_UPLOAD_DIR=%s TASSSKS_DEV_OTP_LOG=1 php -S localhost:%d -t %s %s/index.php',
    escapeshellarg($TEST_DB),
    escapeshellarg($TEST_UPLOAD_DIR),
    $devPort,
    escapeshellarg(__DIR__),
    escapeshellarg(__DIR__)
  ),
  [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
  $devPipes
);
$devReady = false;
for ($i = 0; $i < 50; $i++) {
  $sock = @fsockopen('localhost', $devPort, $errno, $errstr, 0.1);
  if ($sock) {
    fclose($sock);
    $devReady = true;
    break;
  }
  usleep(100_000);
}
assert_true($devReady, 'dev OTP server started');

$devCookie = tempnam(sys_get_temp_dir(), 'kanban_dev_otp_');
$savedBase = $BASE;
$BASE = "http://localhost:$devPort";

$r = req('auth_status', [], 'GET', '', $devCookie);
assert_eq(true, $r['body']['guest_login_enabled'], 'dev mode enables guest login without SMTP');

$r = req('guest_otp_request', ['email' => 'dev-otp@test.com'], 'POST', '', $devCookie);
assert_eq(200, $r['status'], 'dev OTP request succeeds without SMTP');

stream_set_blocking($devPipes[2], false);
$devOutput = '';
$devCode = '';
for ($i = 0; $i < 50; $i++) {
  $devOutput .= stream_get_contents($devPipes[2]);
  if (preg_match('/Guest OTP for dev-otp@test\.com: (\d{6})/', $devOutput, $m)) {
    $devCode = $m[1];
    break;
  }
  usleep(100_000);
}
assert_true($devCode !== '', 'dev OTP code is printed to the terminal');
assert_true(str_contains($devOutput, str_repeat('=', 64)), 'dev OTP is wrapped in a separator');

$r = req('guest_otp_verify', ['email' => 'dev-otp@test.com', 'code' => $devCode], 'POST', '', $devCookie);
assert_eq(200, $r['status'], 'printed dev OTP code signs the guest in');

$r = req('list_cards', ['project_id' => $adminProjectId], 'GET', '', $devCookie);
assert_eq(200, $r['status'], 'dev OTP guest session can read the board');

// TASSSKS_DEV_OTP_LOG=1 is ignored for non-localhost hosts (SMTP still off,
// so guest login must report disabled despite the env var).
foreach (['example.com', 'localhost.evil.example'] as $spoofedHost) {
  $ch = curl_init();
  curl_setopt_array($ch, [
    CURLOPT_URL => "$BASE/?action=auth_status",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ["Host: $spoofedHost"],
  ]);
  $hostBody = json_decode((string) curl_exec($ch), true) ?? [];
  curl_close($ch);
  assert_eq(false, $hostBody['guest_login_enabled'] ?? null, "dev OTP log ignored for Host: $spoofedHost");
}

// With SMTP delivery succeeding, the code must not also be written to the log.
$BASE = $savedBase;
$r = req('update_smtp_settings', [
  'smtp_host' => '127.0.0.1',
  'smtp_port' => $smtpPort,
  'smtp_user' => '',
  'smtp_from_email' => 'noreply@test.local',
  'smtp_from_name' => 'Tasssks',
  'smtp_encryption' => 'none',
], 'POST', $adminCsrf);
assert_eq(200, $r['status'], 're-enable fake SMTP for dev OTP no-log test');
$BASE = "http://localhost:$devPort";

usleep(300_000);
stream_get_contents($devPipes[2]); // drain earlier dev-server output
$beforeSmtp = count(smtpMessageFiles());
$r = req('guest_otp_request', ['email' => 'dev-otp@test.com'], 'POST', '', $devCookie);
assert_eq(200, $r['status'], 'dev OTP request succeeds with SMTP configured');
assert_true(waitForOtpCode('dev-otp@test.com', $beforeSmtp) !== '', 'OTP delivered via SMTP');
usleep(300_000);
$devOutputAfterSmtp = (string) stream_get_contents($devPipes[2]);
assert_true(
  !str_contains($devOutputAfterSmtp, 'Guest OTP for dev-otp@test.com'),
  'OTP not logged when SMTP delivery succeeded'
);

$BASE = $savedBase;
proc_terminate($devProc);
proc_close($devProc);
@unlink($devCookie);
req('delete_guest', ['id' => $devGuestId], 'POST', $adminCsrf);

// ─── RESULTS ─────────────────────────────────────────────
echo "\n" . colorBold(str_repeat('=', 80)) . "\n";
if ($failed === 0) {
  echo colorGreen('ALL TESTS PASSED') . "\n";
} else {
  echo colorRed('TESTS FAILED') . "\n";
}
$total = $passed + $failed;
echo colorBold("Pass: $passed  Fail: $failed  Total: $total") . "\n";
echo colorBold(str_repeat('=', 80)) . "\n";

// Cleanup
@unlink($guestCookie);
if (!empty($smtpProc)) {
  proc_terminate($smtpProc);
  proc_close($smtpProc);
}
foreach (glob($smtpSpool . '/*') ?: [] as $file) {
  @unlink($file);
}
@rmdir($smtpSpool);
proc_terminate($serverProc);
proc_close($serverProc);
@unlink($cookieFile);
@unlink($memberCookie);
@unlink($timeMemberCookie ?? '');
@unlink($TEST_DB);
@unlink($TEST_DB . '-wal');
@unlink($TEST_DB . '-shm');
@unlink($TEST_DB . '-journal');
@unlink($TEST_SETUP_TOKEN_FILE);
if (is_dir($TEST_UPLOAD_DIR)) {
  $files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($TEST_UPLOAD_DIR, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
  );
  foreach ($files as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
  }
  rmdir($TEST_UPLOAD_DIR);
}

exit($failed > 0 ? 1 : 0);
