<?php
// Shared security helpers for AR Library Management System (Hardened).
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $secure = ((!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || $forwardedProto === 'https');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $secure,
        'path' => '/'
    ]);
    session_start();
}

function private_storage_dir() {
    static $dir = null;
    if ($dir !== null) return $dir;

    $protected = '/opt/ar_library_private';
    if (is_dir($protected)) {
        $dir = $protected;
    } else {
        $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        $base = $docRoot ? dirname($docRoot) : dirname(__DIR__, 2);
        $dir = $base . DIRECTORY_SEPARATOR . 'AR_Library_Private';
    }

    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function json_out($ok, $message = '', $extra = [], $status = 200) {
    if ($ok && isset($GLOBALS['conn']) && is_object($GLOBALS['conn']) && method_exists($GLOBALS['conn'], 'syncNow')) {
        try { $GLOBALS['conn']->syncNow(); }
        catch (Throwable $syncError) {
            error_log('API response blocked by MongoDB sync failure: ' . $syncError->getMessage());
            $ok = false;
            $status = 500;
            $message = 'Database synchronization failed. Please retry; do not repeat payment unless you verify its status.';
            $extra = [];
        }
    }
    while (ob_get_level() > 0) { @ob_end_clean(); }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $payload = array_merge(['success' => $ok, 'message' => $message], $extra);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function require_csrf() {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') return;
    $provided = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
    $expected = (string)($_SESSION['csrf_token'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        json_out(false, 'Security token missing or invalid. Please refresh the page and try again.', [], 403);
    }
}

function require_staff() {
    if (empty($_SESSION['staff_id'])) json_out(false, 'Please login first.', [], 401);
}

function require_admin() {
    require_staff();
    if (strtolower((string)($_SESSION['staff_role'] ?? '')) !== 'admin') {
        json_out(false, 'Admin permission required for this action.', [], 403);
    }
}

function verify_state_change() {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') return;
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($origin !== '') {
        $o = parse_url($origin);
        if (!$o || (($o['host'] ?? '') !== preg_replace('/:\d+$/', '', $host))) {
            json_out(false, 'Invalid request origin.', [], 403);
        }
        return;
    }
    if ($referer !== '') {
        $r = parse_url($referer);
        if (!$r || (($r['host'] ?? '') !== preg_replace('/:\d+$/', '', $host))) {
            json_out(false, 'Invalid request source.', [], 403);
        }
    }
}

/* -------------------------------------------------------------------------
   Duplicate Submission Guard (Prevents Double Click / Double Payment)
------------------------------------------------------------------------- */
function ar_prevent_duplicate_action(string $actionKey, int $windowSeconds = 20): bool {
    $hash = hash('sha256', $actionKey);
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ar_dup_' . $hash . '.lock';
    $now = time();
    if (is_file($file)) {
        $last = (int)@file_get_contents($file);
        if ($last > 0 && ($now - $last) < $windowSeconds) {
            return true; // Duplicate detected
        }
    }
    @file_put_contents($file, (string)$now, LOCK_EX);
    return false;
}

/* -------------------------------------------------------------------------
   AES-256-GCM Encryption for Sensitive Member PII (Mobile Numbers)
------------------------------------------------------------------------- */
function ar_data_encryption_key(): string {
    $configured = getenv('DATA_ENCRYPTION_KEY');
    if ($configured !== false && trim((string)$configured) !== '') {
        return hash('sha256', trim((string)$configured), true);
    }
    $mongo = (string)getenv('MONGODB_URI');
    return hash('sha256', 'AR_LIBRARY_PII_ENC_KEY_V1|' . $mongo, true);
}

function ar_normalize_phone_digits(string $phone): string {
    $digits = preg_replace('/\D+/', '', trim($phone));
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        return substr($digits, 2);
    }
    return $digits;
}

function ar_encrypt_phone(?string $phone): string {
    $plain = trim((string)$phone);
    if ($plain === '') return '';
    if (str_starts_with($plain, 'enc:v1:')) return $plain;

    if (!function_exists('openssl_encrypt')) return $plain;
    $key = ar_data_encryption_key();
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) return $plain;
    return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
}

function ar_decrypt_phone(?string $stored): string {
    $val = trim((string)$stored);
    if ($val === '' || !str_starts_with($val, 'enc:v1:')) return $val;

    if (!function_exists('openssl_decrypt')) return '';
    $raw = base64_decode(substr($val, 7), true);
    if ($raw === false || strlen($raw) <= 28) return '';
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', ar_data_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? '' : $plain;
}

function ar_phone_matches(?string $stored, ?string $input): bool {
    $a = ar_decrypt_phone($stored);
    $b = ar_decrypt_phone($input);
    if ($a === '' || $b === '') return false;
    if (hash_equals($a, $b)) return true;
    $da = ar_normalize_phone_digits($a);
    $db = ar_normalize_phone_digits($b);
    return ($da !== '' && $db !== '' && hash_equals($da, $db));
}

/* -------------------------------------------------------------------------
   Shared Rate Limiter (Brute-Force Protection for Staff & Member Logins)
------------------------------------------------------------------------- */
function ar_rate_limit_check(string $bucket, string $identifier, bool $recordFailure = false, int $maxAttempts = 5, int $windowSeconds = 900): bool {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $rateKey = hash('sha256', $bucket . '|' . strtolower(trim($identifier)) . '|' . $ip);
    $rateFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ar_rl_' . $rateKey . '.json';
    $handle = @fopen($rateFile, 'c+');
    if (!$handle) return false;
    $now = time();
    $limited = false;
    if (flock($handle, LOCK_EX)) {
        $raw = stream_get_contents($handle);
        $attempts = json_decode((string)$raw, true);
        if (!is_array($attempts)) $attempts = [];
        $attempts = array_values(array_filter($attempts, static function ($t) use ($now, $windowSeconds) {
            return is_numeric($t) && (int)$t > $now - $windowSeconds;
        }));
        if (count($attempts) >= $maxAttempts) {
            $limited = true;
        } elseif ($recordFailure) {
            $attempts[] = $now;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($attempts));
            fflush($handle);
        }
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    return $limited;
}

function ar_rate_limit_reset(string $bucket, string $identifier): void {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $rateKey = hash('sha256', $bucket . '|' . strtolower(trim($identifier)) . '|' . $ip);
    $rateFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ar_rl_' . $rateKey . '.json';
    $handle = @fopen($rateFile, 'c+');
    if (!$handle) return;
    if (flock($handle, LOCK_EX)) {
        ftruncate($handle, 0);
        fflush($handle);
        flock($handle, LOCK_UN);
    }
    fclose($handle);
}
function attendance_qr_secret(): string {
    $configured = getenv('ATTENDANCE_QR_SECRET');
    if ($configured !== false && trim((string)$configured) !== '') return trim((string)$configured);
    $mongo = getenv('MONGODB_URI');
    return hash('sha256', 'AR_LIBRARY_ATTENDANCE_SECRET|' . (string)$mongo);
}

function attendance_qr_token(): string {
    $payload = 'AR_LIBRARY_PERMANENT_ATTENDANCE_QR_V1';
    $sig = hash_hmac('sha256', $payload, attendance_qr_secret());
    return 'permanent.' . substr($sig, 0, 32);
}

function valid_attendance_qr_token(string $token): bool {
    $token = trim($token);
    return $token !== '' && hash_equals(attendance_qr_token(), $token);
}

function app_log($action, $details='') {
    global $conn;
    if (!isset($conn) || !($conn instanceof ARMongoDB) || empty($_SESSION['staff_id'])) return;
    $s = $conn->prepare('INSERT INTO activity_logs(staff_id,action,details) VALUES(?,?,?)');
    if ($s) {
        $sid = (string)$_SESSION['staff_id'];
        $s->bind_param('sss', $sid, $action, $details);
        $s->execute();
        $s->close();
    }
}

function ensure_staff_permissions_table() {
    global $conn;
    static $done = false;
    if ($done || !isset($conn) || !($conn instanceof ARMongoDB)) return;
    if (!empty($_SESSION['_permissions_schema_ready'])) {
        $done = true;
        return;
    }
    @$conn->query("CREATE TABLE IF NOT EXISTS staff_permissions (
        staff_id VARCHAR(50) NOT NULL,
        permission_key VARCHAR(60) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (staff_id, permission_key),
        INDEX idx_staff_perm(staff_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    @$conn->query("ALTER TABLE staff ADD COLUMN permissions_configured TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
    $_SESSION['_permissions_schema_ready'] = 1;
    $done = true;
}

function staff_permission_catalog() {
    return [
        'dashboard' => 'Dashboard',
        'seats' => 'Seats & Lockers',
        'members' => 'Members',
        'fees' => 'Fees & Payments',
        'attendance' => 'Attendance',
        'attendance_qr' => 'Attendance QR',
        'enquiry' => 'Enquiry',
        'expenses' => 'Expenses',
        'reports' => 'Reports',
        'backup' => 'SQL Backup Download (All Staff; Restore Admin Only)',
        'settings' => 'Library Settings (Admin Only)',
    ];
}

function legacy_staff_permissions() {
    return array_keys(staff_permission_catalog());
}

function get_staff_permissions($staffId = null) {
    global $conn;
    ensure_staff_permissions_table();
    $isCurrent = ($staffId === null);
    $staffId = (string)($staffId ?? ($_SESSION['staff_id'] ?? ''));
    if ($staffId === '') return [];
    $targetRole = '';
    if ($isCurrent) {
        $targetRole = strtolower((string)($_SESSION['staff_role'] ?? ''));
    } else {
        $rs = $conn->prepare('SELECT role FROM staff WHERE staff_id=? LIMIT 1');
        if ($rs) {
            $rs->bind_param('s', $staffId);
            $rs->execute();
            $targetRole = strtolower((string)($rs->get_result()->fetch_assoc()['role'] ?? ''));
            $rs->close();
        }
    }
    if ($targetRole === 'admin') return array_keys(staff_permission_catalog());
    $configured = false;
    $cs = $conn->prepare('SELECT permissions_configured FROM staff WHERE staff_id=? LIMIT 1');
    if ($cs) {
        $cs->bind_param('s', $staffId);
        $cs->execute();
        $configured = ((int)($cs->get_result()->fetch_assoc()['permissions_configured'] ?? 0) === 1);
        $cs->close();
    }
    $rows = [];
    $s = $conn->prepare('SELECT permission_key FROM staff_permissions WHERE staff_id=? ORDER BY permission_key');
    if ($s) {
        $s->bind_param('s', $staffId);
        $s->execute();
        $r = $s->get_result();
        while ($x = $r->fetch_assoc()) $rows[] = (string)$x['permission_key'];
        $s->close();
    }
    if ($configured) return array_values(array_intersect($rows, array_keys(staff_permission_catalog())));
    return legacy_staff_permissions();
}

function has_permission($permission, $staffId = null) {
    if ((string)$permission === 'settings') {
        return strtolower((string)($_SESSION['staff_role'] ?? '')) === 'admin';
    }
    if ((string)$permission === 'backup') {
        return !empty($_SESSION['staff_id']);
    }
    if (strtolower((string)($_SESSION['staff_role'] ?? '')) === 'admin') return true;
    return in_array((string)$permission, get_staff_permissions($staffId), true);
}

function require_permission($permission) {
    require_staff();
    if (!has_permission($permission)) {
        json_out(false, 'Access denied. Admin has not granted this module to your staff account.', [], 403);
    }
}

function save_staff_permissions($staffId, $permissions) {
    global $conn;
    ensure_staff_permissions_table();
    $staffId = trim((string)$staffId);
    $allowed = array_keys(staff_permission_catalog());
    $permissions = is_array($permissions) ? array_values(array_intersect(array_map('strval', $permissions), $allowed)) : [];
    $conn->begin_transaction();
    try {
        $d = $conn->prepare('DELETE FROM staff_permissions WHERE staff_id=?');
        if (!$d) throw new Exception('Could not prepare permissions.');
        $d->bind_param('s', $staffId);
        $d->execute();
        $d->close();
        if ($permissions) {
            $i = $conn->prepare('INSERT INTO staff_permissions(staff_id,permission_key) VALUES(?,?)');
            if (!$i) throw new Exception('Could not prepare permission insert.');
            foreach ($permissions as $p) {
                $i->bind_param('ss', $staffId, $p);
                $i->execute();
            }
            $i->close();
        }
        $u = $conn->prepare('UPDATE staff SET permissions_configured=1 WHERE staff_id=?');
        if (!$u) throw new Exception('Could not mark permissions as configured.');
        $u->bind_param('s', $staffId);
        $u->execute();
        $u->close();
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

function get_setting($key, $default='') {
    global $conn;
    $s = $conn->prepare('SELECT setting_value FROM library_settings WHERE setting_key=? LIMIT 1');
    if (!$s) return $default;
    $s->bind_param('s', $key);
    $s->execute();
    $r = $s->get_result();
    $v = $r->fetch_assoc()['setting_value'] ?? null;
    $s->close();
    return ($v === null || $v === '') ? $default : $v;
}
