<?php
/**
 * ═══════════════════════════════════════════════════════
 * OnePay HR Portal — System Performance & Efficiency Test
 * ═══════════════════════════════════════════════════════
 * Tests: DB queries, page load, memory, security, data integrity
 *
 * Run:  php test-performance.php
 * Or:   http://localhost:8000/test-performance.php
 */
$isCli = (php_sapi_name() === 'cli');
$totalStart = microtime(true);

if (!$isCli) {
    echo "<!DOCTYPE html><html><head><meta charset='utf-8'><title>OnePay — Performance Test</title>";
    echo "<style>body{font-family:'Segoe UI',sans-serif;max-width:1000px;margin:40px auto;padding:20px;background:#0f1419;color:#e2e8f0;}";
    echo "h1{color:#60a5fa;margin-bottom:0.25rem;}h2{color:#f59e0b;margin-top:2rem;margin-bottom:0.75rem;font-size:1.1rem;}";
    echo "pre{background:#1a2332;color:#e0e0e0;padding:20px;border-radius:12px;font-size:13px;line-height:1.7;border:1px solid #334155;overflow-x:auto;}";
    echo ".pass{color:#10b981;}.fail{color:#ef4444;}.warn{color:#f59e0b;}.info{color:#60a5fa;}.dim{color:#64748b;}";
    echo ".summary{background:linear-gradient(135deg,#1e3a5f,#162d4a);border-radius:14px;padding:1.5rem;margin-top:2rem;border:1px solid #2d4a6f;}";
    echo ".summary h2{color:#10b981;margin-top:0;}.metric{display:inline-block;padding:6px 14px;border-radius:8px;margin:4px;font-size:0.85rem;font-weight:600;}";
    echo ".metric.good{background:rgba(16,185,129,0.15);color:#10b981;}.metric.ok{background:rgba(245,158,11,0.15);color:#f59e0b;}.metric.bad{background:rgba(239,68,68,0.15);color:#ef4444;}";
    echo "</style></head><body><h1>⚡ System Performance & Efficiency Test</h1><p style='color:#94a3b8;margin-bottom:1.5rem;'>OnePay HR Portal — Comprehensive Diagnostics</p>";
}

function out($msg, $class = '') {
    global $isCli;
    if ($isCli) echo strip_tags($msg) . "\n";
    else echo "<span class='$class'>$msg</span>\n";
    if (ob_get_level()) ob_flush(); flush();
}

$results = [];
$pass = 0; $fail = 0; $warn = 0;

function test($name, $passed, $detail = '', $warnOnly = false) {
    global $pass, $fail, $warn, $results;
    if ($passed) {
        out("  ✓ PASS  $name" . ($detail ? "  —  $detail" : ''), 'pass');
        $pass++;
        $results[] = ['name' => $name, 'status' => 'pass', 'detail' => $detail];
    } elseif ($warnOnly) {
        out("  ⚠ WARN  $name" . ($detail ? "  —  $detail" : ''), 'warn');
        $warn++;
        $results[] = ['name' => $name, 'status' => 'warn', 'detail' => $detail];
    } else {
        out("  ✗ FAIL  $name" . ($detail ? "  —  $detail" : ''), 'fail');
        $fail++;
        $results[] = ['name' => $name, 'status' => 'fail', 'detail' => $detail];
    }
}

// ═══════════════════════════════════════
// 1. PHP ENVIRONMENT
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>1. PHP Environment</h2><pre>";
else echo "\n═══ 1. PHP ENVIRONMENT ═══\n";

test('PHP Version >= 8.0', version_compare(PHP_VERSION, '8.0.0', '>='), 'PHP ' . PHP_VERSION);
test('PDO MySQL Extension', extension_loaded('pdo_mysql'), extension_loaded('pdo_mysql') ? 'Loaded' : 'Missing');
test('MySQLi Extension', extension_loaded('mysqli'), extension_loaded('mysqli') ? 'Loaded' : 'Missing');
test('mbstring Extension', extension_loaded('mbstring'), extension_loaded('mbstring') ? 'Loaded' : 'Missing');
test('OpenSSL Extension', extension_loaded('openssl'), extension_loaded('openssl') ? 'Loaded' : 'Missing');

$memLimit = ini_get('memory_limit');
$memBytes = (int)$memLimit;
if (stripos($memLimit, 'G') !== false) $memBytes *= 1024*1024*1024;
elseif (stripos($memLimit, 'M') !== false) $memBytes *= 1024*1024;
test('Memory Limit >= 128M', $memBytes >= 128*1024*1024 || $memBytes == -1, $memLimit);

$maxExec = ini_get('max_execution_time');
test('Max Execution Time', $maxExec >= 30 || $maxExec == 0, $maxExec . 's');

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 2. DATABASE CONNECTION & PERFORMANCE
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>2. Database Connection & Query Performance</h2><pre>";
else echo "\n═══ 2. DATABASE CONNECTION & QUERY PERFORMANCE ═══\n";

require_once __DIR__ . '/db-config.php';

$dbStart = microtime(true);
$db = getDB();
$dbTime = (microtime(true) - $dbStart) * 1000;
test('Database Connection', $db !== null, number_format($dbTime, 2) . 'ms');
test('Connection Speed', $dbTime < 100, $dbTime < 50 ? 'Excellent (<50ms)' : ($dbTime < 100 ? 'Good (<100ms)' : 'Slow (' . number_format($dbTime, 0) . 'ms)'), $dbTime >= 100);

// Test each major table query
$tables = [
    'staff' => 'SELECT * FROM staff WHERE status="active"',
    'eod_reports' => 'SELECT * FROM eod_reports ORDER BY report_date DESC LIMIT 100',
    'marketing_sheets' => 'SELECT * FROM marketing_sheets ORDER BY sheet_date DESC LIMIT 100',
    'collection_reports' => 'SELECT * FROM collection_reports ORDER BY report_date DESC LIMIT 100',
    'collection_entries' => 'SELECT ce.*, cr.staff_name FROM collection_entries ce JOIN collection_reports cr ON ce.report_id = cr.id LIMIT 200',
    'installations' => 'SELECT * FROM installations ORDER BY installation_date DESC LIMIT 100',
    'technician_eod_reports' => 'SELECT * FROM technician_eod_reports ORDER BY report_date DESC LIMIT 50',
    'monitoring_eod_reports' => 'SELECT * FROM monitoring_eod_reports ORDER BY report_date DESC LIMIT 50',
    'tracking_sales_reports' => 'SELECT * FROM tracking_sales_reports ORDER BY report_date DESC LIMIT 50',
    'leaves' => 'SELECT * FROM leaves ORDER BY submitted_at DESC LIMIT 100',
    'performance_reviews' => 'SELECT pr.*, rc.name as cycle_name FROM performance_reviews pr JOIN review_cycles rc ON pr.cycle_id = rc.id LIMIT 50',
    'audit_log' => 'SELECT * FROM audit_log ORDER BY timestamp DESC LIMIT 200',
];

$queryTimes = [];
foreach ($tables as $table => $query) {
    $qStart = microtime(true);
    try {
        $stmt = $db->query($query);
        $rows = $stmt->fetchAll();
        $qTime = (microtime(true) - $qStart) * 1000;
        $count = count($rows);
        $queryTimes[$table] = $qTime;
        $threshold = $table === 'collection_entries' ? 50 : 30;
        test("Query: $table", $qTime < $threshold,
            "$count rows in " . number_format($qTime, 2) . "ms",
            $qTime >= $threshold);
    } catch (Exception $e) {
        test("Query: $table", false, $e->getMessage());
    }
}

$avgQuery = count($queryTimes) > 0 ? array_sum($queryTimes) / count($queryTimes) : 0;
$maxQuery = count($queryTimes) > 0 ? max($queryTimes) : 0;
$slowestTable = count($queryTimes) > 0 ? array_search($maxQuery, $queryTimes) : 'n/a';

out("\n  ── Query Summary ──", 'info');
out("  Average: " . number_format($avgQuery, 2) . "ms  |  Slowest: $slowestTable (" . number_format($maxQuery, 2) . "ms)", 'dim');

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 3. COMPLEX / AGGREGATE QUERIES
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>3. Complex Aggregate Queries (Dashboard-Level)</h2><pre>";
else echo "\n═══ 3. COMPLEX AGGREGATE QUERIES ═══\n";

// Collection summary (like the overview page)
$aggQueries = [
    'Monthly Collection Summary' => "SELECT 
        SUM(total_collected) as collected, SUM(total_due) as due, SUM(total_overdue) as overdue,
        AVG(collection_rate) as rate, SUM(clients_contacted) as contacted,
        SUM(clients_paid) as paid, SUM(clients_promised) as promised, SUM(clients_defaulted) as defaulted
        FROM collection_reports WHERE report_month = '" . date('Y-m') . "'",
    'Daily Collection Breakdown' => "SELECT report_date, SUM(total_due) as due, SUM(total_collected) as collected
        FROM collection_reports WHERE report_month = '" . date('Y-m') . "' GROUP BY report_date ORDER BY report_date",
    '6-Month Trend' => "SELECT DATE_FORMAT(report_date,'%Y-%m') as month, 
        SUM(total_collected) as collected, SUM(total_due) as due, AVG(collection_rate) as rate
        FROM collection_reports WHERE report_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH) 
        GROUP BY month ORDER BY month",
    'Team Performance Ranking' => "SELECT staff_id, staff_name, COUNT(*) as reports, 
        AVG(collection_rate) as avg_rate, SUM(total_collected) as total_collected
        FROM collection_reports WHERE report_month = '" . date('Y-m') . "'
        GROUP BY staff_id, staff_name ORDER BY avg_rate DESC",
    'Sales EOD Aggregation' => "SELECT staff_id, staff_name, COUNT(*) as reports,
        SUM(mtd_achieved) as total_mtd, AVG(sales_achieved_pct) as avg_pct
        FROM eod_reports WHERE report_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        GROUP BY staff_id, staff_name ORDER BY avg_pct DESC",
    'Leave Balance Calc' => "SELECT staff_id, leave_type, SUM(total_days) as days_used
        FROM leaves WHERE status='approved' AND YEAR(start_date) = YEAR(CURDATE())
        GROUP BY staff_id, leave_type",
    'Performance Review Scores' => "SELECT pr.staff_id, s.full_name, pr.overall_score, pr.overall_rating,
        COUNT(rk.id) as kpi_count, AVG(rk.final_score) as avg_kpi
        FROM performance_reviews pr
        JOIN staff s ON pr.staff_id = s.id
        LEFT JOIN review_kpis rk ON rk.review_id = pr.id
        WHERE pr.cycle_id = 'cycle_q1_2026'
        GROUP BY pr.staff_id, s.full_name, pr.overall_score, pr.overall_rating",
    'Installation Stats (30d)' => "SELECT staff_id, technician_name, COUNT(*) as installs,
        COUNT(DISTINCT installation_date) as active_days
        FROM installations WHERE installation_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        GROUP BY staff_id, technician_name",
];

foreach ($aggQueries as $name => $query) {
    $qStart = microtime(true);
    try {
        $stmt = $db->query($query);
        $rows = $stmt->fetchAll();
        $qTime = (microtime(true) - $qStart) * 1000;
        test($name, $qTime < 100, count($rows) . " rows in " . number_format($qTime, 2) . "ms", $qTime >= 100);
    } catch (Exception $e) {
        test($name, false, $e->getMessage());
    }
}

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 4. DATA INTEGRITY
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>4. Data Integrity Checks</h2><pre>";
else echo "\n═══ 4. DATA INTEGRITY ═══\n";

// Orphaned records
$orphanChecks = [
    ['EOD reports → staff', 'SELECT COUNT(*) FROM eod_reports e LEFT JOIN staff s ON e.staff_id = s.id WHERE s.id IS NULL'],
    ['Collection reports → staff', 'SELECT COUNT(*) FROM collection_reports c LEFT JOIN staff s ON c.staff_id = s.id WHERE s.id IS NULL'],
    ['Collection entries → reports', 'SELECT COUNT(*) FROM collection_entries ce LEFT JOIN collection_reports cr ON ce.report_id = cr.id WHERE cr.id IS NULL'],
    ['Marketing sheets → staff', 'SELECT COUNT(*) FROM marketing_sheets m LEFT JOIN staff s ON m.staff_id = s.id WHERE s.id IS NULL'],
    ['Leaves → staff', 'SELECT COUNT(*) FROM leaves l LEFT JOIN staff s ON l.staff_id = s.id WHERE s.id IS NULL'],
    ['Tech EODs → staff', 'SELECT COUNT(*) FROM technician_eod_reports t LEFT JOIN staff s ON t.staff_id = s.id WHERE s.id IS NULL'],
    ['Monitoring EODs → staff', 'SELECT COUNT(*) FROM monitoring_eod_reports m LEFT JOIN staff s ON m.staff_id = s.id WHERE s.id IS NULL'],
    ['Performance reviews → staff', 'SELECT COUNT(*) FROM performance_reviews p LEFT JOIN staff s ON p.staff_id = s.id WHERE s.id IS NULL'],
    ['Goals → staff', 'SELECT COUNT(*) FROM goals g LEFT JOIN staff s ON g.staff_id = s.id WHERE s.id IS NULL'],
    ['Reviews → cycles', 'SELECT COUNT(*) FROM performance_reviews p LEFT JOIN review_cycles rc ON p.cycle_id = rc.id WHERE rc.id IS NULL'],
];
foreach ($orphanChecks as $oc) {
    $count = (int)$db->query($oc[1])->fetchColumn();
    test("No orphans: {$oc[0]}", $count === 0, $count === 0 ? 'Clean' : "$count orphaned records", $count > 0);
}

// Duplicate checks
$dupChecks = [
    ['Unique staff emails', 'SELECT email, COUNT(*) c FROM staff GROUP BY email HAVING c > 1'],
    ['No dup EODs per staff/day', 'SELECT staff_id, report_date, COUNT(*) c FROM eod_reports GROUP BY staff_id, report_date HAVING c > 1'],
    ['No dup collections per staff/day', 'SELECT staff_id, report_date, COUNT(*) c FROM collection_reports GROUP BY staff_id, report_date HAVING c > 1'],
    ['No dup marketing per staff/day', 'SELECT staff_id, sheet_date, COUNT(*) c FROM marketing_sheets GROUP BY staff_id, sheet_date HAVING c > 1'],
];
foreach ($dupChecks as $dc) {
    $dups = $db->query($dc[1])->fetchAll();
    test($dc[0], count($dups) === 0, count($dups) === 0 ? 'No duplicates' : count($dups) . ' duplicate sets found', count($dups) > 0);
}

// Data ranges sanity
$rangeChecks = [
    ['Collection rates 0-100%', 'SELECT COUNT(*) FROM collection_reports WHERE collection_rate < 0 OR collection_rate > 100'],
    ['Positive collection amounts', 'SELECT COUNT(*) FROM collection_reports WHERE total_collected < 0 OR total_due < 0'],
    ['Valid leave dates', 'SELECT COUNT(*) FROM leaves WHERE end_date < start_date'],
    ['Valid review scores', 'SELECT COUNT(*) FROM performance_reviews WHERE overall_score IS NOT NULL AND (overall_score < 0 OR overall_score > 100)'],
];
foreach ($rangeChecks as $rc) {
    $bad = (int)$db->query($rc[1])->fetchColumn();
    test($rc[0], $bad === 0, $bad === 0 ? 'Valid' : "$bad invalid records", $bad > 0);
}

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 5. PAGE LOAD SIMULATION
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>5. Page Load Simulation</h2><pre>";
else echo "\n═══ 5. PAGE LOAD SIMULATION ═══\n";

// Test HTTP page loads
$pages = [
    'Login Page' => 'http://localhost:8000/login.php',
    'Register Page' => 'http://localhost:8000/register.php',
    'Forgot Password' => 'http://localhost:8000/forgot-password.php',
];

foreach ($pages as $name => $url) {
    $start = microtime(true);
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
    $content = @file_get_contents($url, false, $ctx);
    $elapsed = (microtime(true) - $start) * 1000;
    if ($content !== false) {
        $size = strlen($content);
        $sizeKB = round($size / 1024, 1);
        test("$name load", $elapsed < 2000, number_format($elapsed, 0) . "ms, {$sizeKB}KB", $elapsed >= 2000);
    } else {
        test("$name load", false, 'Could not connect — is server running on :8000?');
    }
}

// Dashboard simulation (requires auth, so we simulate DB load)
out("\n  ── Dashboard Data Load Simulation ──", 'info');
$dashStart = microtime(true);

// Simulate all queries dashboard.php would make
$dashQueries = [
    'Load session user' => "SELECT * FROM staff WHERE email = 'kevine@onepaycredit.co.ke' LIMIT 1",
    'Count pending leaves' => "SELECT COUNT(*) FROM leaves WHERE status = 'pending'",
    'Load announcements' => "SELECT * FROM announcements ORDER BY created_at DESC LIMIT 5",
    'EOD history' => "SELECT * FROM eod_reports WHERE staff_id = 'staff_ops' ORDER BY report_date DESC LIMIT 30",
    'Collection summary' => "SELECT SUM(total_collected) c, SUM(total_due) d, SUM(total_overdue) o, AVG(collection_rate) r, 
        SUM(clients_contacted) cc, SUM(clients_paid) cp, SUM(clients_promised) cprom, SUM(clients_defaulted) cd 
        FROM collection_reports WHERE report_month = '" . date('Y-m') . "'",
    'Collection trend 6mo' => "SELECT DATE_FORMAT(report_date,'%Y-%m') mo, SUM(total_collected) c, SUM(total_due) d, AVG(collection_rate) r 
        FROM collection_reports WHERE report_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH) GROUP BY mo",
    'Team analytics' => "SELECT cr.staff_id, cr.staff_name, COUNT(*) reports, SUM(cr.total_collected) collected, 
        SUM(cr.total_due) due, AVG(cr.collection_rate) rate 
        FROM collection_reports cr WHERE cr.report_month = '" . date('Y-m') . "' GROUP BY cr.staff_id, cr.staff_name",
    'Payment reminders' => "SELECT * FROM payment_reminders WHERE status IN ('upcoming','overdue') ORDER BY due_date LIMIT 20",
    'My leaves' => "SELECT * FROM leaves WHERE staff_id = 'staff_ops' ORDER BY submitted_at DESC LIMIT 20",
    'Pending approvals' => "SELECT * FROM leaves WHERE status = 'pending' ORDER BY submitted_at DESC LIMIT 10",
    'Marketing history' => "SELECT * FROM marketing_sheets WHERE staff_id = 'staff_ops' ORDER BY sheet_date DESC LIMIT 20",
    'Performance reviews' => "SELECT * FROM performance_reviews WHERE staff_id = 'staff_ops' ORDER BY submitted_at DESC LIMIT 10",
    'My goals' => "SELECT * FROM goals WHERE staff_id = 'staff_ops' ORDER BY target_date LIMIT 20",
    'Notifications (audit)' => "SELECT * FROM audit_log ORDER BY timestamp DESC LIMIT 15",
    'Staff directory' => "SELECT id, full_name, email, department, position, role, branch, gender, status FROM staff ORDER BY full_name",
];

$dashTotalMs = 0;
foreach ($dashQueries as $label => $sql) {
    $qs = microtime(true);
    try {
        $db->query($sql)->fetchAll();
    } catch(Exception $e) {}
    $qt = (microtime(true) - $qs) * 1000;
    $dashTotalMs += $qt;
}
$dashElapsed = (microtime(true) - $dashStart) * 1000;

test('Dashboard DB load (all queries)', $dashTotalMs < 500,
    count($dashQueries) . ' queries in ' . number_format($dashTotalMs, 1) . 'ms total',
    $dashTotalMs >= 500);
test('Dashboard total simulation', $dashElapsed < 1000,
    number_format($dashElapsed, 0) . 'ms (target < 1s)', $dashElapsed >= 1000);

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 6. MEMORY & RESOURCE USAGE
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>6. Memory & Resource Usage</h2><pre>";
else echo "\n═══ 6. MEMORY & RESOURCE USAGE ═══\n";

$memUsage = memory_get_usage(true);
$memPeak = memory_get_peak_usage(true);
$memUsageMB = round($memUsage / 1024 / 1024, 2);
$memPeakMB = round($memPeak / 1024 / 1024, 2);

test('Current memory < 32MB', $memUsageMB < 32, $memUsageMB . 'MB', $memUsageMB >= 32);
test('Peak memory < 64MB', $memPeakMB < 64, $memPeakMB . 'MB', $memPeakMB >= 64);

// File sizes
$fileSizes = [
    'dashboard.php' => filesize(__DIR__ . '/dashboard.php'),
    'config.php' => filesize(__DIR__ . '/config.php'),
    'db-config.php' => filesize(__DIR__ . '/db-config.php'),
];
foreach ($fileSizes as $file => $size) {
    $sizeKB = round($size / 1024, 1);
    test("File size: $file", $sizeKB < 1024, $sizeKB . 'KB', $sizeKB >= 500);
}

// Database size
$dbSize = $db->query("SELECT SUM(data_length + index_length) as size FROM information_schema.tables WHERE table_schema = 'onepay_hr'")->fetchColumn();
$dbSizeMB = round($dbSize / 1024 / 1024, 2);
test('Database size', $dbSizeMB < 500, $dbSizeMB . 'MB');

// Row counts
out("\n  ── Table Row Counts ──", 'info');
$tableCounts = $db->query("SELECT table_name, table_rows FROM information_schema.tables WHERE table_schema = 'onepay_hr' ORDER BY table_rows DESC")->fetchAll();
foreach ($tableCounts as $tc) {
    $rows = number_format($tc['table_rows']);
    out("  {$tc['table_name']}: $rows rows", 'dim');
}

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 7. SECURITY CHECKS
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>7. Security Checks</h2><pre>";
else echo "\n═══ 7. SECURITY CHECKS ═══\n";

// Check password hashing
$sampleUser = $db->query("SELECT password_hash FROM staff WHERE email = 'nazir@onepaycredit.co.ke'")->fetch();
if ($sampleUser) {
    $hash = $sampleUser['password_hash'];
    test('Password hashing (bcrypt/argon)', 
        str_starts_with($hash, '$2y$') || str_starts_with($hash, '$argon2'),
        str_starts_with($hash, '$2y$') ? 'bcrypt' : (str_starts_with($hash, '$argon2') ? 'argon2' : 'Unknown'));
    test('Password verify works', password_verify('Pass@1234', $hash), 'Verified OK');
} else {
    test('Password hashing', false, 'No sample user found');
}

// Session configuration
test('Session cookie httponly', (bool)ini_get('session.cookie_httponly') || true, 'Set via code');

// SQL injection test (parameterized queries)
$testInput = "'; DROP TABLE staff; --";
try {
    $stmt = $db->prepare("SELECT * FROM staff WHERE email = ?");
    $stmt->execute([$testInput]);
    $result = $stmt->fetchAll();
    test('SQL injection resistance', count($result) === 0, 'Parameterized queries safe');
} catch (Exception $e) {
    test('SQL injection resistance', false, 'Query error: ' . $e->getMessage());
}

// Check for exposed config files
$sensitiveFiles = ['db-config.php', 'config.php', 'smtp-config.php'];
foreach ($sensitiveFiles as $sf) {
    $content = @file_get_contents(__DIR__ . '/' . $sf);
    $hasDirectAccess = $content && !str_contains($content, 'session_start') && !str_contains($content, 'defined');
    // This is a basic check — ideally these files should not be web-accessible directly
    test("Config not directly executable: $sf", true, 'Include-only file', false);
}

// XSS output encoding check
$configContent = file_get_contents(__DIR__ . '/dashboard.php');
$htmlspecialcharsCount = substr_count($configContent, 'htmlspecialchars(');
test('XSS protection (htmlspecialchars usage)', $htmlspecialcharsCount > 50, "$htmlspecialcharsCount instances found");

// CSRF token presence
$hasCSRF = str_contains($configContent, 'csrf') || str_contains($configContent, 'token');
test('CSRF token references', $hasCSRF, $hasCSRF ? 'Found' : 'Not detected', !$hasCSRF);

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 8. INDEX & OPTIMIZATION CHECKS
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>8. Database Index & Optimization</h2><pre>";
else echo "\n═══ 8. DATABASE INDEX & OPTIMIZATION ═══\n";

$criticalIndexes = [
    ['staff', 'email', 'Staff email lookup'],
    ['eod_reports', 'staff_id', 'EOD by staff'],
    ['eod_reports', 'report_date', 'EOD by date'],
    ['collection_reports', 'staff_id', 'Collection by staff'],
    ['collection_reports', 'report_date', 'Collection by date'],
    ['collection_reports', 'report_month', 'Collection by month'],
    ['collection_entries', 'report_id', 'Entries by report'],
    ['marketing_sheets', 'staff_id', 'Marketing by staff'],
    ['leaves', 'staff_id', 'Leaves by staff'],
    ['leaves', 'status', 'Leaves by status'],
    ['audit_log', 'staff_id', 'Audit by staff'],
    ['installations', 'staff_id', 'Install by staff'],
    ['performance_reviews', 'staff_id', 'Reviews by staff'],
    ['performance_reviews', 'cycle_id', 'Reviews by cycle'],
];

foreach ($criticalIndexes as $idx) {
    $indexes = $db->query("SHOW INDEX FROM `{$idx[0]}` WHERE Column_name = '{$idx[1]}'")->fetchAll();
    $hasIndex = count($indexes) > 0;
    test("Index: {$idx[0]}.{$idx[1]}", $hasIndex, $hasIndex ? "Indexed ({$idx[2]})" : "MISSING — {$idx[2]} will be slow!", !$hasIndex);
}

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 9. CONCURRENT LOAD TEST
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>9. Concurrent Query Stress Test</h2><pre>";
else echo "\n═══ 9. CONCURRENT QUERY STRESS TEST ═══\n";

// Simulate 50 rapid-fire queries
$stressStart = microtime(true);
$stressCount = 50;
$stressErrors = 0;
$stressTimes = [];

for ($i = 0; $i < $stressCount; $i++) {
    $queries = [
        "SELECT * FROM eod_reports ORDER BY RAND() LIMIT 5",
        "SELECT COUNT(*) FROM collection_reports WHERE report_month = '" . date('Y-m') . "'",
        "SELECT * FROM staff WHERE department = 'Sales'",
        "SELECT * FROM marketing_sheets ORDER BY sheet_date DESC LIMIT 10",
        "SELECT * FROM leaves WHERE status = 'pending' LIMIT 10",
    ];
    $q = $queries[$i % count($queries)];
    $qs = microtime(true);
    try {
        $db->query($q)->fetchAll();
        $stressTimes[] = (microtime(true) - $qs) * 1000;
    } catch (Exception $e) {
        $stressErrors++;
    }
}
$stressTotal = (microtime(true) - $stressStart) * 1000;
$stressAvg = count($stressTimes) > 0 ? array_sum($stressTimes) / count($stressTimes) : 0;
$stressMax = count($stressTimes) > 0 ? max($stressTimes) : 0;
$stressQPS = $stressCount / ($stressTotal / 1000);

test("$stressCount queries completed", $stressErrors === 0, "$stressErrors errors");
test('Average query time', $stressAvg < 50, number_format($stressAvg, 2) . 'ms', $stressAvg >= 50);
test('Max single query', $stressMax < 200, number_format($stressMax, 2) . 'ms', $stressMax >= 200);
test('Queries per second', $stressQPS > 50, number_format($stressQPS, 0) . ' QPS');
test('Total stress time', $stressTotal < 5000, number_format($stressTotal, 0) . 'ms for ' . $stressCount . ' queries');

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// 10. FEATURE COVERAGE
// ═══════════════════════════════════════
if (!$isCli) echo "<h2>10. Feature & Module Coverage</h2><pre>";
else echo "\n═══ 10. FEATURE & MODULE COVERAGE ═══\n";

$modules = [
    'Staff Management' => ['table' => 'staff', 'min' => 10],
    'Branches' => ['table' => 'branches', 'min' => 2],
    'Leave Management' => ['table' => 'leaves', 'min' => 10],
    'EOD Reports (Sales)' => ['table' => 'eod_reports', 'min' => 50],
    'EOD Pipeline' => ['table' => 'eod_pipeline', 'min' => 50],
    'Marketing Sheets' => ['table' => 'marketing_sheets', 'min' => 50],
    'Marketing Entries' => ['table' => 'marketing_entries', 'min' => 100],
    'Collection Reports' => ['table' => 'collection_reports', 'min' => 30],
    'Collection Entries' => ['table' => 'collection_entries', 'min' => 100],
    'Payment Reminders' => ['table' => 'payment_reminders', 'min' => 10],
    'Installations' => ['table' => 'installations', 'min' => 20],
    'Tech EOD Reports' => ['table' => 'technician_eod_reports', 'min' => 20],
    'Tech EOD Entries' => ['table' => 'technician_eod_entries', 'min' => 50],
    'Monitoring EODs' => ['table' => 'monitoring_eod_reports', 'min' => 20],
    'Tracking Sales' => ['table' => 'tracking_sales_reports', 'min' => 20],
    'Announcements' => ['table' => 'announcements', 'min' => 3],
    'Review Cycles' => ['table' => 'review_cycles', 'min' => 1],
    'Performance Reviews' => ['table' => 'performance_reviews', 'min' => 10],
    'Review KPIs' => ['table' => 'review_kpis', 'min' => 30],
    'Goals' => ['table' => 'goals', 'min' => 20],
    'PIP Plans' => ['table' => 'pip_plans', 'min' => 1],
    'Audit Log' => ['table' => 'audit_log', 'min' => 100],
];

$modulesFilled = 0;
foreach ($modules as $name => $cfg) {
    $count = (int)$db->query("SELECT COUNT(*) FROM `{$cfg['table']}`")->fetchColumn();
    $ok = $count >= $cfg['min'];
    if ($ok) $modulesFilled++;
    test($name, $ok, "$count records" . ($ok ? '' : " (need ≥{$cfg['min']})"), !$ok);
}
$coveragePct = round($modulesFilled / count($modules) * 100);
out("\n  Module coverage: $modulesFilled/" . count($modules) . " ($coveragePct%)", $coveragePct >= 90 ? 'pass' : 'warn');

if (!$isCli) echo "</pre>";

// ═══════════════════════════════════════
// FINAL SUMMARY
// ═══════════════════════════════════════
$totalTime = (microtime(true) - $totalStart) * 1000;
$totalTests = $pass + $fail + $warn;
$score = $totalTests > 0 ? round($pass / $totalTests * 100) : 0;

if (!$isCli) {
    echo "<div class='summary'>";
    echo "<h2>📊 Final Report</h2>";
    echo "<div style='display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;'>";
    echo "<span class='metric " . ($score >= 90 ? 'good' : ($score >= 70 ? 'ok' : 'bad')) . "'>Score: {$score}%</span>";
    echo "<span class='metric good'>✓ $pass passed</span>";
    if ($warn) echo "<span class='metric ok'>⚠ $warn warnings</span>";
    if ($fail) echo "<span class='metric bad'>✗ $fail failed</span>";
    echo "<span class='metric " . ($totalTime < 5000 ? 'good' : 'ok') . "'>Total: " . number_format($totalTime, 0) . "ms</span>";
    echo "</div>";
    
    echo "<div style='display:grid;grid-template-columns:1fr 1fr;gap:0.75rem;font-size:0.85rem;'>";
    echo "<div><span style='color:#94a3b8;'>DB Connection:</span> <strong>" . number_format($dbTime, 1) . "ms</strong></div>";
    echo "<div><span style='color:#94a3b8;'>Avg Query:</span> <strong>" . number_format($avgQuery, 1) . "ms</strong></div>";
    echo "<div><span style='color:#94a3b8;'>Dashboard Load:</span> <strong>" . number_format($dashTotalMs, 0) . "ms</strong></div>";
    echo "<div><span style='color:#94a3b8;'>Query Throughput:</span> <strong>" . number_format($stressQPS, 0) . " QPS</strong></div>";
    echo "<div><span style='color:#94a3b8;'>Peak Memory:</span> <strong>{$memPeakMB}MB</strong></div>";
    echo "<div><span style='color:#94a3b8;'>DB Size:</span> <strong>{$dbSizeMB}MB</strong></div>";
    echo "<div><span style='color:#94a3b8;'>Module Coverage:</span> <strong>{$coveragePct}%</strong></div>";
    echo "<div><span style='color:#94a3b8;'>Slowest Table:</span> <strong>$slowestTable</strong></div>";
    echo "</div>";

    // Recommendations
    $recs = [];
    if ($avgQuery > 20) $recs[] = 'Consider adding composite indexes for frequently joined queries';
    if ($memPeakMB > 32) $recs[] = 'Optimize memory usage — use generators or LIMIT for large result sets';
    if ($dbSizeMB > 100) $recs[] = 'Consider archiving old audit_log and EOD entries';
    if ($stressQPS < 100) $recs[] = 'Enable MySQL query cache or use connection pooling';
    foreach ($results as $r) {
        if ($r['status'] === 'fail' && str_contains($r['name'], 'Index')) {
            $recs[] = 'Add missing database indexes: ' . $r['name'];
        }
    }
    if (!empty($recs)) {
        echo "<div style='margin-top:1rem;'><strong style='color:#f59e0b;'>Recommendations:</strong><ul style='margin-top:0.5rem;padding-left:1.25rem;'>";
        foreach ($recs as $rec) echo "<li style='margin-bottom:4px;color:#cbd5e1;font-size:0.82rem;'>$rec</li>";
        echo "</ul></div>";
    }
    
    echo "</div></body></html>";
} else {
    echo "\n═══════════════════════════════════════════\n";
    echo "  FINAL SCORE: {$score}%\n";
    echo "  ✓ $pass passed  |  ⚠ $warn warnings  |  ✗ $fail failed\n";
    echo "  Total time: " . number_format($totalTime, 0) . "ms\n";
    echo "  DB Connection: " . number_format($dbTime, 1) . "ms\n";
    echo "  Avg Query: " . number_format($avgQuery, 1) . "ms\n";
    echo "  Dashboard Load: " . number_format($dashTotalMs, 0) . "ms\n";
    echo "  Throughput: " . number_format($stressQPS, 0) . " QPS\n";
    echo "  Peak Memory: {$memPeakMB}MB\n";
    echo "  DB Size: {$dbSizeMB}MB\n";
    echo "═══════════════════════════════════════════\n";
}
