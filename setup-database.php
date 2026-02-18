<?php
/**
 * =============================================
 * OnePay HR Portal — Database Setup & Migration
 * =============================================
 * Run this script ONCE to:
 *   1. Create the MySQL database and all tables
 *   2. Migrate existing JSON data into MySQL
 *   3. Set up the Performance Management tables
 *
 * Usage:
 *   Browser:  http://localhost:3000/setup-database.php
 *   CLI:      php setup-database.php
 *
 * After running, set DB_ENABLED = true in db-config.php
 * =============================================
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    echo "<!DOCTYPE html><html><head><meta charset='utf-8'><title>OnePay HR — Database Setup</title>";
    echo "<style>body{font-family:'Segoe UI',Arial,sans-serif;max-width:900px;margin:40px auto;padding:20px;background:#f5f7fa;}";
    echo "h1{color:#0a3d8c;}pre{background:#1a1a2e;color:#e0e0e0;padding:20px;border-radius:10px;overflow-x:auto;font-size:13px;line-height:1.6;}";
    echo ".ok{color:#10b981;}.err{color:#ef4444;}.warn{color:#f59e0b;}.info{color:#3b82f6;}";
    echo ".btn{display:inline-block;padding:12px 24px;background:#0a3d8c;color:#fff;text-decoration:none;border-radius:8px;margin-top:15px;font-weight:600;}";
    echo ".btn:hover{background:#072d66;}</style></head><body>";
    echo "<h1>🗄️ OnePay HR — Database Setup</h1><pre>";
}

function out($msg, $class = '') {
    global $isCli;
    if ($isCli) {
        echo strip_tags($msg) . "\n";
    } else {
        echo "<span class='{$class}'>{$msg}</span>\n";
    }
    if (ob_get_level()) ob_flush();
    flush();
}

// ─── Step 1: Connect to MySQL (without database selected) ───
require_once __DIR__ . '/db-config.php';

out("═══════════════════════════════════════════", 'info');
out("  OnePay HR Portal — Database Setup", 'info');
out("═══════════════════════════════════════════", 'info');
out("");

try {
    $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
    $pdo = new PDO($dsn, DB_USER, DB_PASSWORD, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    out("✓ Connected to MySQL server at " . DB_HOST, 'ok');
} catch (PDOException $e) {
    out("✗ Cannot connect to MySQL: " . $e->getMessage(), 'err');
    out("  Make sure MySQL is running (XAMPP → Start MySQL)", 'err');
    exit(1);
}

// ─── Step 2: Create Database ───
out("");
out("── Creating Database ──", 'info');
$pdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `" . DB_NAME . "`");
out("✓ Database '" . DB_NAME . "' ready", 'ok');

// ─── Step 3: Create Tables ───
out("");
out("── Creating Tables ──", 'info');

$tables = [
    // --- Core Tables ---
    'branches' => "
        CREATE TABLE IF NOT EXISTS branches (
            id VARCHAR(100) PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_name (name)
        ) ENGINE=InnoDB
    ",

    'staff' => "
        CREATE TABLE IF NOT EXISTS staff (
            id VARCHAR(100) PRIMARY KEY,
            full_name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL UNIQUE,
            phone VARCHAR(50) DEFAULT '',
            id_number VARCHAR(100) DEFAULT '',
            department VARCHAR(100) DEFAULT '',
            position VARCHAR(150) DEFAULT '',
            date_joined DATE DEFAULT NULL,
            role ENUM('staff','supervisor','manager','admin','general_manager','hr_manager','sales_manager','branch_manager') DEFAULT 'staff',
            supervisor_id VARCHAR(100) DEFAULT NULL,
            branch VARCHAR(100) DEFAULT NULL,
            gender ENUM('male','female','other','') DEFAULT '',
            password_hash VARCHAR(255) NOT NULL,
            email_verified TINYINT(1) DEFAULT 0,
            verification_code VARCHAR(10) DEFAULT NULL,
            verification_expiry DATETIME DEFAULT NULL,
            status ENUM('active','inactive','suspended') DEFAULT 'active',
            registered_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email (email),
            INDEX idx_role (role),
            INDEX idx_department (department),
            INDEX idx_branch (branch),
            INDEX idx_supervisor (supervisor_id),
            FOREIGN KEY (supervisor_id) REFERENCES staff(id) ON DELETE SET NULL,
            FOREIGN KEY (branch) REFERENCES branches(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'leaves' => "
        CREATE TABLE IF NOT EXISTS leaves (
            id VARCHAR(100) PRIMARY KEY,
            staff_id VARCHAR(100) NOT NULL,
            staff_name VARCHAR(255) DEFAULT '',
            staff_email VARCHAR(255) DEFAULT '',
            leave_type ENUM('annual','sick','compassionate','maternity','paternity','study') NOT NULL,
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            total_days INT DEFAULT 0,
            reason TEXT,
            relief_staff_id VARCHAR(100) DEFAULT NULL,
            relief_staff_name VARCHAR(255) DEFAULT '',
            supervisor_id VARCHAR(100) DEFAULT NULL,
            supervisor_name VARCHAR(255) DEFAULT '',
            manager_id VARCHAR(100) DEFAULT NULL,
            manager_name VARCHAR(255) DEFAULT '',
            status ENUM('pending','approved','rejected') DEFAULT 'pending',
            submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_staff (staff_id),
            INDEX idx_status (status),
            INDEX idx_dates (start_date, end_date),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
            FOREIGN KEY (relief_staff_id) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'leave_approvals' => "
        CREATE TABLE IF NOT EXISTS leave_approvals (
            id INT AUTO_INCREMENT PRIMARY KEY,
            leave_id VARCHAR(100) NOT NULL,
            approver_type ENUM('supervisor','relief','manager') NOT NULL,
            approver_id VARCHAR(100) DEFAULT NULL,
            approver_name VARCHAR(255) DEFAULT '',
            status ENUM('awaiting','pending','approved','rejected') DEFAULT 'awaiting',
            comment TEXT,
            acted_at DATETIME DEFAULT NULL,
            UNIQUE KEY uk_leave_approver (leave_id, approver_type),
            FOREIGN KEY (leave_id) REFERENCES leaves(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'eod_reports' => "
        CREATE TABLE IF NOT EXISTS eod_reports (
            id VARCHAR(100) PRIMARY KEY,
            staff_id VARCHAR(100) NOT NULL,
            staff_name VARCHAR(255) DEFAULT '',
            staff_email VARCHAR(255) DEFAULT '',
            department VARCHAR(100) DEFAULT '',
            report_date DATE NOT NULL,
            report_month VARCHAR(50) DEFAULT '',
            sales_target DECIMAL(15,2) DEFAULT 0,
            mtd_achieved DECIMAL(15,2) DEFAULT 0,
            valuations_target INT DEFAULT 0,
            valuations_done INT DEFAULT 0,
            dropped_valuations INT DEFAULT 0,
            new_business INT DEFAULT 0,
            repeat_business INT DEFAULT 0,
            sales_achieved_pct DECIMAL(8,2) DEFAULT 0,
            valuations_achieved_pct DECIMAL(8,2) DEFAULT 0,
            pipeline_total DECIMAL(15,2) DEFAULT 0,
            projections_total DECIMAL(15,2) DEFAULT 0,
            disbursements_total DECIMAL(15,2) DEFAULT 0,
            submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_staff_date (staff_id, report_date),
            INDEX idx_date (report_date),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'eod_pipeline' => "
        CREATE TABLE IF NOT EXISTS eod_pipeline (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id VARCHAR(100) NOT NULL,
            entry_type ENUM('pipeline','projection','disbursement','valuation','opted_out') NOT NULL,
            client_name VARCHAR(255) DEFAULT '',
            amount DECIMAL(15,2) DEFAULT 0,
            loan_type VARCHAR(100) DEFAULT '',
            security_yom VARCHAR(255) DEFAULT '',
            remarks TEXT,
            source VARCHAR(100) DEFAULT '',
            entry_date DATE DEFAULT NULL,
            reason TEXT,
            INDEX idx_report (report_id),
            FOREIGN KEY (report_id) REFERENCES eod_reports(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'marketing_sheets' => "
        CREATE TABLE IF NOT EXISTS marketing_sheets (
            id VARCHAR(100) PRIMARY KEY,
            staff_id VARCHAR(100) NOT NULL,
            staff_name VARCHAR(255) DEFAULT '',
            staff_email VARCHAR(255) DEFAULT '',
            department VARCHAR(100) DEFAULT '',
            sheet_date DATE NOT NULL,
            total_prospects INT DEFAULT 0,
            submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_staff_date (staff_id, sheet_date),
            INDEX idx_date (sheet_date),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'marketing_entries' => "
        CREATE TABLE IF NOT EXISTS marketing_entries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sheet_id VARCHAR(100) NOT NULL,
            entry_no INT DEFAULT 0,
            name VARCHAR(255) DEFAULT '',
            phone VARCHAR(50) DEFAULT '',
            occupation VARCHAR(255) DEFAULT '',
            product VARCHAR(100) DEFAULT '',
            location VARCHAR(255) DEFAULT '',
            car_reg VARCHAR(100) DEFAULT '',
            comment TEXT,
            FOREIGN KEY (sheet_id) REFERENCES marketing_sheets(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'announcements' => "
        CREATE TABLE IF NOT EXISTS announcements (
            id VARCHAR(100) PRIMARY KEY,
            title VARCHAR(500) NOT NULL,
            body TEXT,
            author_id VARCHAR(100) DEFAULT NULL,
            author_name VARCHAR(255) DEFAULT '',
            priority ENUM('normal','important','urgent') DEFAULT 'normal',
            target_branch VARCHAR(100) DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_author (author_id),
            INDEX idx_created (created_at),
            FOREIGN KEY (author_id) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'audit_log' => "
        CREATE TABLE IF NOT EXISTS audit_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
            action VARCHAR(100) NOT NULL,
            details TEXT,
            ip VARCHAR(45) DEFAULT '',
            user_agent VARCHAR(255) DEFAULT '',
            staff_id VARCHAR(100) DEFAULT NULL,
            staff_name VARCHAR(255) DEFAULT '',
            email VARCHAR(255) DEFAULT '',
            INDEX idx_action (action),
            INDEX idx_staff (staff_id),
            INDEX idx_timestamp (timestamp)
        ) ENGINE=InnoDB
    ",

    'login_attempts' => "
        CREATE TABLE IF NOT EXISTS login_attempts (
            email VARCHAR(255) PRIMARY KEY,
            count INT DEFAULT 0,
            first_attempt INT DEFAULT 0,
            last_attempt INT DEFAULT 0,
            ip VARCHAR(45) DEFAULT '',
            locked_at INT DEFAULT NULL
        ) ENGINE=InnoDB
    ",

    'reset_tokens' => "
        CREATE TABLE IF NOT EXISTS reset_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(255) NOT NULL,
            token VARCHAR(128) NOT NULL UNIQUE,
            expires DATETIME NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email (email),
            INDEX idx_token (token)
        ) ENGINE=InnoDB
    ",

    // ─── Performance Management Tables ───

    'review_cycles' => "
        CREATE TABLE IF NOT EXISTS review_cycles (
            id VARCHAR(100) PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT,
            cycle_type ENUM('quarterly','semi_annual','annual','probation','custom') DEFAULT 'annual',
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            status ENUM('draft','active','completed','archived') DEFAULT 'draft',
            created_by VARCHAR(100) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_status (status),
            INDEX idx_dates (start_date, end_date),
            FOREIGN KEY (created_by) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'kpi_templates' => "
        CREATE TABLE IF NOT EXISTS kpi_templates (
            id VARCHAR(100) PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT,
            category ENUM('sales','operations','customer_service','leadership','teamwork','innovation','compliance','attendance','custom') DEFAULT 'custom',
            weight DECIMAL(5,2) DEFAULT 0 COMMENT 'Percentage weight in total score',
            target_value DECIMAL(15,2) DEFAULT NULL COMMENT 'Numeric target if applicable',
            target_unit VARCHAR(50) DEFAULT '' COMMENT 'e.g. KES, %, count',
            measurement_type ENUM('numeric','percentage','rating','yes_no') DEFAULT 'rating',
            department VARCHAR(100) DEFAULT '' COMMENT 'Empty = all departments',
            is_active TINYINT(1) DEFAULT 1,
            created_by VARCHAR(100) DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_category (category),
            INDEX idx_department (department),
            FOREIGN KEY (created_by) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'performance_reviews' => "
        CREATE TABLE IF NOT EXISTS performance_reviews (
            id VARCHAR(100) PRIMARY KEY,
            cycle_id VARCHAR(100) NOT NULL,
            staff_id VARCHAR(100) NOT NULL,
            reviewer_id VARCHAR(100) DEFAULT NULL,
            review_type ENUM('self','supervisor','peer','manager','360') DEFAULT 'supervisor',
            status ENUM('pending','self_review','manager_review','completed','acknowledged') DEFAULT 'pending',
            overall_score DECIMAL(5,2) DEFAULT NULL COMMENT '0-100 scale',
            overall_rating ENUM('outstanding','exceeds_expectations','meets_expectations','needs_improvement','unsatisfactory') DEFAULT NULL,
            staff_comments TEXT,
            reviewer_comments TEXT,
            goals_next_period TEXT,
            strengths TEXT,
            areas_for_improvement TEXT,
            training_recommendations TEXT,
            submitted_at DATETIME DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            acknowledged_at DATETIME DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_cycle_staff_type (cycle_id, staff_id, review_type),
            INDEX idx_staff (staff_id),
            INDEX idx_reviewer (reviewer_id),
            INDEX idx_status (status),
            FOREIGN KEY (cycle_id) REFERENCES review_cycles(id) ON DELETE CASCADE,
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
            FOREIGN KEY (reviewer_id) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'review_kpis' => "
        CREATE TABLE IF NOT EXISTS review_kpis (
            id INT AUTO_INCREMENT PRIMARY KEY,
            review_id VARCHAR(100) NOT NULL,
            kpi_template_id VARCHAR(100) DEFAULT NULL,
            kpi_name VARCHAR(255) NOT NULL,
            category VARCHAR(100) DEFAULT 'custom',
            weight DECIMAL(5,2) DEFAULT 0,
            target_value DECIMAL(15,2) DEFAULT NULL,
            actual_value DECIMAL(15,2) DEFAULT NULL,
            self_score DECIMAL(5,2) DEFAULT NULL COMMENT '1-5 rating by employee',
            manager_score DECIMAL(5,2) DEFAULT NULL COMMENT '1-5 rating by manager',
            final_score DECIMAL(5,2) DEFAULT NULL COMMENT 'Weighted final score',
            self_comment TEXT,
            manager_comment TEXT,
            INDEX idx_review (review_id),
            FOREIGN KEY (review_id) REFERENCES performance_reviews(id) ON DELETE CASCADE,
            FOREIGN KEY (kpi_template_id) REFERENCES kpi_templates(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'goals' => "
        CREATE TABLE IF NOT EXISTS goals (
            id VARCHAR(100) PRIMARY KEY,
            staff_id VARCHAR(100) NOT NULL,
            cycle_id VARCHAR(100) DEFAULT NULL,
            title VARCHAR(500) NOT NULL,
            description TEXT,
            category ENUM('performance','development','project','personal') DEFAULT 'performance',
            priority ENUM('high','medium','low') DEFAULT 'medium',
            target_date DATE DEFAULT NULL,
            progress INT DEFAULT 0 COMMENT '0-100 percent',
            status ENUM('not_started','in_progress','completed','cancelled') DEFAULT 'not_started',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_staff (staff_id),
            INDEX idx_cycle (cycle_id),
            INDEX idx_status (status),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
            FOREIGN KEY (cycle_id) REFERENCES review_cycles(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    'pip_plans' => "
        CREATE TABLE IF NOT EXISTS pip_plans (
            id VARCHAR(100) PRIMARY KEY,
            staff_id VARCHAR(100) NOT NULL,
            initiated_by VARCHAR(100) DEFAULT NULL,
            reason TEXT NOT NULL,
            objectives TEXT NOT NULL COMMENT 'JSON array of improvement objectives',
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            status ENUM('active','extended','completed_success','completed_fail','cancelled') DEFAULT 'active',
            outcome_notes TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_staff (staff_id),
            INDEX idx_status (status),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
            FOREIGN KEY (initiated_by) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ",

    // ─── Tracking / Technician Tables ───
    'installations' => "
        CREATE TABLE IF NOT EXISTS installations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            staff_id VARCHAR(50) DEFAULT NULL,
            technician_name VARCHAR(100),
            veh_reg_no VARCHAR(30),
            vehicle_make VARCHAR(50),
            vehicle_model VARCHAR(80),
            vehicle_color VARCHAR(30),
            client_name VARCHAR(150),
            client_contact VARCHAR(50),
            tracker_type ENUM('Wired','Magnetic','Advanced') DEFAULT 'Wired',
            tracker_imei VARCHAR(50),
            sim_serial VARCHAR(50),
            phone_number VARCHAR(30),
            tracker_location VARCHAR(20),
            immobilizer_installed VARCHAR(80) DEFAULT 'No',
            installation_site VARCHAR(200),
            installation_date DATE,
            notes TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_staff (staff_id),
            INDEX idx_technician (technician_name),
            INDEX idx_date (installation_date),
            INDEX idx_veh_reg (veh_reg_no),
            INDEX idx_imei (tracker_imei)
        ) ENGINE=InnoDB
    ",

    'technician_eod_reports' => "
        CREATE TABLE IF NOT EXISTS technician_eod_reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            staff_id VARCHAR(50) NOT NULL,
            staff_name VARCHAR(100),
            staff_email VARCHAR(150),
            department VARCHAR(50) DEFAULT 'Tracking',
            report_date DATE NOT NULL,
            report_month VARCHAR(7),
            installations_done INT DEFAULT 0,
            removals_done INT DEFAULT 0,
            repairs_done INT DEFAULT 0,
            inspections_done INT DEFAULT 0,
            immobilizers_installed INT DEFAULT 0,
            vehicles_checked INT DEFAULT 0,
            mileage_covered DECIMAL(10,1) DEFAULT 0,
            areas_visited TEXT,
            challenges TEXT,
            pending_tasks TEXT,
            next_day_plan TEXT,
            notes TEXT,
            submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY unique_staff_date (staff_id, report_date),
            INDEX idx_date (report_date),
            INDEX idx_month (report_month),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'monitoring_eod_reports' => "
        CREATE TABLE IF NOT EXISTS monitoring_eod_reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            staff_id VARCHAR(50) NOT NULL,
            staff_name VARCHAR(100),
            staff_email VARCHAR(150),
            department VARCHAR(50) DEFAULT 'Tracking',
            report_date DATE NOT NULL,
            report_month VARCHAR(7),
            fuel_drains INT DEFAULT 0,
            cmd_sent_offline INT DEFAULT 0,
            online_vehicles INT DEFAULT 0,
            offline_vehicles INT DEFAULT 0,
            geofence_alerts INT DEFAULT 0,
            sos_alerts INT DEFAULT 0,
            overspeed_alerts INT DEFAULT 0,
            immobilizer_activations INT DEFAULT 0,
            new_activations INT DEFAULT 0,
            expired_subscriptions INT DEFAULT 0,
            client_calls INT DEFAULT 0,
            escalations INT DEFAULT 0,
            areas_monitored TEXT,
            challenges TEXT,
            pending_tasks TEXT,
            next_day_plan TEXT,
            notes TEXT,
            submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY unique_staff_date (staff_id, report_date),
            INDEX idx_date (report_date),
            INDEX idx_month (report_month),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'technician_eod_entries' => "
        CREATE TABLE IF NOT EXISTS technician_eod_entries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            entry_type ENUM('installation','removal','repair','inspection') DEFAULT 'installation',
            veh_reg_no VARCHAR(30),
            vehicle_make VARCHAR(50),
            vehicle_model VARCHAR(80),
            client_name VARCHAR(150),
            client_contact VARCHAR(50),
            tracker_type VARCHAR(30),
            tracker_imei VARCHAR(50),
            tracker_location VARCHAR(20),
            immobilizer VARCHAR(80),
            location_site VARCHAR(200),
            status ENUM('completed','pending','cancelled') DEFAULT 'completed',
            remarks TEXT,
            FOREIGN KEY (report_id) REFERENCES technician_eod_reports(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",

    'insurance_eod_reports' => "
        CREATE TABLE IF NOT EXISTS insurance_eod_reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            staff_id VARCHAR(50) NOT NULL,
            staff_name VARCHAR(100),
            staff_email VARCHAR(150),
            department VARCHAR(50) DEFAULT 'Insurance',
            report_date DATE NOT NULL,
            report_month VARCHAR(7),
            new_policies INT DEFAULT 0,
            renewals INT DEFAULT 0,
            quotations_sent INT DEFAULT 0,
            follow_ups INT DEFAULT 0,
            client_meetings INT DEFAULT 0,
            claims_reported INT DEFAULT 0,
            claims_settled INT DEFAULT 0,
            ipf_applications INT DEFAULT 0,
            premium_collected DECIMAL(15,2) DEFAULT 0,
            commission_earned DECIMAL(15,2) DEFAULT 0,
            cancellations INT DEFAULT 0,
            lapsed_recovered INT DEFAULT 0,
            policy_types_sold TEXT,
            areas_visited TEXT,
            challenges TEXT,
            pending_tasks TEXT,
            next_day_plan TEXT,
            notes TEXT,
            submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY unique_staff_date (staff_id, report_date),
            INDEX idx_date (report_date),
            INDEX idx_month (report_month),
            FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ",
];

foreach ($tables as $name => $sql) {
    try {
        $pdo->exec($sql);
        out("  ✓ Table: {$name}", 'ok');
    } catch (PDOException $e) {
        out("  ✗ Table {$name}: " . $e->getMessage(), 'err');
    }
}

// ─── Step 4: Migrate JSON Data ───
out("");
out("── Migrating JSON Data ──", 'info');

$dataDir = __DIR__ . '/data/';

// Helper: read JSON file
function readJson($file) {
    if (!file_exists($file)) return [];
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

// --- Migrate Branches ---
$branches = readJson($dataDir . 'branches.json');
$branchCount = 0;
foreach ($branches as $b) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO branches (id, name, created_at) VALUES (?, ?, ?)");
        $stmt->execute([$b['id'], $b['name'], $b['created_at'] ?? date('Y-m-d H:i:s')]);
        $branchCount++;
    } catch (PDOException $e) { /* skip duplicates */ }
}
out("  ✓ Branches: {$branchCount} migrated", 'ok');

// --- Migrate Staff ---
// Need to insert without FK constraints first (self-referencing supervisor_id)
$staffList = readJson($dataDir . 'staff.json');
$staffCount = 0;
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
foreach ($staffList as $s) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO staff (id, full_name, email, phone, id_number, department, position, date_joined, role, supervisor_id, branch, gender, password_hash, email_verified, verification_code, verification_expiry, status, registered_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $s['id'],
            $s['full_name'],
            $s['email'],
            $s['phone'] ?? '',
            $s['id_number'] ?? '',
            $s['department'] ?? '',
            $s['position'] ?? '',
            !empty($s['date_joined']) ? $s['date_joined'] : null,
            $s['role'] ?? 'staff',
            $s['supervisor_id'] ?? null,
            $s['branch'] ?? null,
            $s['gender'] ?? '',
            $s['password_hash'],
            $s['email_verified'] ?? 0,
            $s['verification_code'] ?? null,
            $s['verification_expiry'] ?? null,
            $s['status'] ?? 'active',
            $s['registered_at'] ?? date('Y-m-d H:i:s'),
        ]);
        $staffCount++;
    } catch (PDOException $e) {
        out("  ⚠ Staff '{$s['full_name']}': " . $e->getMessage(), 'warn');
    }
}
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
out("  ✓ Staff: {$staffCount} migrated", 'ok');

// --- Migrate Leaves ---
$leaves = readJson($dataDir . 'leaves.json');
$leaveCount = 0;
foreach ($leaves as $l) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO leaves (id, staff_id, staff_name, staff_email, leave_type, start_date, end_date, total_days, reason, relief_staff_id, relief_staff_name, supervisor_id, supervisor_name, manager_id, manager_name, status, submitted_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $l['id'], $l['staff_id'], $l['staff_name'] ?? '', $l['staff_email'] ?? '',
            $l['leave_type'], $l['start_date'], $l['end_date'], $l['total_days'] ?? 0,
            $l['reason'] ?? '', $l['relief_staff_id'] ?? null, $l['relief_staff_name'] ?? '',
            $l['supervisor_id'] ?? null, $l['supervisor_name'] ?? '',
            $l['manager_id'] ?? null, $l['manager_name'] ?? '',
            $l['status'] ?? 'pending',
            $l['submitted_at'] ?? date('Y-m-d H:i:s'),
            $l['updated_at'] ?? date('Y-m-d H:i:s'),
        ]);
        // Migrate approval chain
        if (!empty($l['approvals'])) {
            foreach (['supervisor', 'relief', 'manager'] as $type) {
                if (isset($l['approvals'][$type])) {
                    $a = $l['approvals'][$type];
                    $stmt2 = $pdo->prepare("INSERT IGNORE INTO leave_approvals (leave_id, approver_type, approver_name, status, comment, acted_at) VALUES (?,?,?,?,?,?)");
                    $stmt2->execute([
                        $l['id'], $type,
                        $a['by'] ?? '',
                        $a['status'] ?? 'awaiting',
                        $a['comment'] ?? '',
                        !empty($a['at']) ? $a['at'] : null,
                    ]);
                }
            }
        }
        $leaveCount++;
    } catch (PDOException $e) {
        out("  ⚠ Leave '{$l['id']}': " . $e->getMessage(), 'warn');
    }
}
out("  ✓ Leaves: {$leaveCount} migrated (with approvals)", 'ok');

// --- Migrate EOD Reports ---
$eodReports = readJson($dataDir . 'eod_reports.json');
$eodCount = 0;
foreach ($eodReports as $r) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO eod_reports (id, staff_id, staff_name, staff_email, department, report_date, report_month, sales_target, mtd_achieved, valuations_target, valuations_done, dropped_valuations, new_business, repeat_business, sales_achieved_pct, valuations_achieved_pct, pipeline_total, projections_total, disbursements_total, submitted_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $r['id'], $r['staff_id'], $r['staff_name'] ?? '', $r['staff_email'] ?? '',
            $r['department'] ?? '', $r['report_date'], $r['report_month'] ?? '',
            $r['sales_target'] ?? 0, $r['mtd_achieved'] ?? 0,
            $r['valuations_target'] ?? 0, $r['valuations_done'] ?? 0,
            $r['dropped_valuations'] ?? 0, $r['new_business'] ?? 0, $r['repeat_business'] ?? 0,
            $r['sales_achieved_pct'] ?? 0, $r['valuations_achieved_pct'] ?? 0,
            $r['pipeline_total'] ?? 0, $r['projections_total'] ?? 0, $r['disbursements_total'] ?? 0,
            $r['submitted_at'] ?? date('Y-m-d H:i:s'),
            $r['updated_at'] ?? date('Y-m-d H:i:s'),
        ]);
        // Migrate pipeline/projections/disbursements/valuations/opted_out
        $entryTypes = [
            'pipeline' => 'pipeline', 'projections' => 'projection',
            'disbursements' => 'disbursement', 'valuations' => 'valuation',
            'opted_out' => 'opted_out',
        ];
        foreach ($entryTypes as $jsonKey => $dbType) {
            if (!empty($r[$jsonKey]) && is_array($r[$jsonKey])) {
                foreach ($r[$jsonKey] as $entry) {
                    $stmt2 = $pdo->prepare("INSERT INTO eod_pipeline (report_id, entry_type, client_name, amount, loan_type, security_yom, remarks, source, entry_date, reason) VALUES (?,?,?,?,?,?,?,?,?,?)");
                    $stmt2->execute([
                        $r['id'], $dbType,
                        $entry['client_name'] ?? '',
                        $entry['amount'] ?? 0,
                        $entry['loan_type'] ?? '',
                        $entry['security_yom'] ?? '',
                        $entry['remarks'] ?? '',
                        $entry['source'] ?? '',
                        $entry['disb_date'] ?? $entry['val_date'] ?? null,
                        $entry['reason'] ?? '',
                    ]);
                }
            }
        }
        $eodCount++;
    } catch (PDOException $e) {
        out("  ⚠ EOD '{$r['id']}': " . $e->getMessage(), 'warn');
    }
}
out("  ✓ EOD Reports: {$eodCount} migrated (with line items)", 'ok');

// --- Migrate Marketing Sheets ---
$mktSheets = readJson($dataDir . 'marketing_sheets.json');
$mktCount = 0;
foreach ($mktSheets as $s) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO marketing_sheets (id, staff_id, staff_name, staff_email, department, sheet_date, total_prospects, submitted_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $s['id'], $s['staff_id'], $s['staff_name'] ?? '', $s['staff_email'] ?? '',
            $s['department'] ?? '', $s['date'], $s['total_prospects'] ?? 0,
            $s['submitted_at'] ?? date('Y-m-d H:i:s'),
            $s['updated_at'] ?? date('Y-m-d H:i:s'),
        ]);
        if (!empty($s['entries']) && is_array($s['entries'])) {
            foreach ($s['entries'] as $e) {
                $stmt2 = $pdo->prepare("INSERT INTO marketing_entries (sheet_id, entry_no, name, phone, occupation, product, location, car_reg, comment) VALUES (?,?,?,?,?,?,?,?,?)");
                $stmt2->execute([
                    $s['id'], $e['no'] ?? 0, $e['name'] ?? '', $e['phone'] ?? '',
                    $e['occupation'] ?? '', $e['product'] ?? '', $e['location'] ?? '',
                    $e['car_reg'] ?? '', $e['comment'] ?? '',
                ]);
            }
        }
        $mktCount++;
    } catch (PDOException $e) {
        out("  ⚠ Marketing '{$s['id']}': " . $e->getMessage(), 'warn');
    }
}
out("  ✓ Marketing Sheets: {$mktCount} migrated", 'ok');

// --- Migrate Announcements ---
$announcements = readJson($dataDir . 'announcements.json');
$annCount = 0;
foreach ($announcements as $a) {
    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        $stmt = $pdo->prepare("INSERT IGNORE INTO announcements (id, title, body, author_id, author_name, priority, target_branch, created_at) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $a['id'], $a['title'], $a['body'] ?? '',
            $a['author_id'] ?? null, $a['author_name'] ?? '',
            $a['priority'] ?? 'normal', $a['target_branch'] ?? '',
            $a['created_at'] ?? date('Y-m-d H:i:s'),
        ]);
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        $annCount++;
    } catch (PDOException $e) { /* skip */ }
}
out("  ✓ Announcements: {$annCount} migrated", 'ok');

// --- Migrate Audit Log ---
$auditLog = readJson($dataDir . 'audit_log.json');
$auditCount = 0;
foreach ($auditLog as $entry) {
    try {
        $stmt = $pdo->prepare("INSERT INTO audit_log (timestamp, action, details, ip, user_agent, staff_id, staff_name, email) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $entry['timestamp'] ?? date('Y-m-d H:i:s'),
            $entry['action'] ?? '',
            $entry['details'] ?? '',
            $entry['ip'] ?? '',
            substr($entry['user_agent'] ?? '', 0, 255),
            $entry['staff_id'] ?? null,
            $entry['staff_name'] ?? '',
            $entry['email'] ?? '',
        ]);
        $auditCount++;
    } catch (PDOException $e) { /* skip */ }
}
out("  ✓ Audit Log: {$auditCount} entries migrated", 'ok');

// --- Migrate Login Attempts ---
$loginAttempts = readJson($dataDir . 'login_attempts.json');
$laCount = 0;
if (is_array($loginAttempts)) {
    foreach ($loginAttempts as $email => $la) {
        if (!is_array($la)) continue;
        try {
            $stmt = $pdo->prepare("INSERT IGNORE INTO login_attempts (email, count, first_attempt, last_attempt, ip, locked_at) VALUES (?,?,?,?,?,?)");
            $stmt->execute([
                $email, $la['count'] ?? 0, $la['first_attempt'] ?? 0,
                $la['last_attempt'] ?? 0, $la['ip'] ?? '', $la['locked_at'] ?? null,
            ]);
            $laCount++;
        } catch (PDOException $e) { /* skip */ }
    }
}
out("  ✓ Login Attempts: {$laCount} migrated", 'ok');

// --- Migrate Reset Tokens ---
$resetTokens = readJson($dataDir . 'reset_tokens.json');
$rtCount = 0;
foreach ($resetTokens as $t) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO reset_tokens (email, token, expires, created_at) VALUES (?,?,?,?)");
        $stmt->execute([$t['email'], $t['token'], $t['expires'], $t['created_at'] ?? date('Y-m-d H:i:s')]);
        $rtCount++;
    } catch (PDOException $e) { /* skip */ }
}
out("  ✓ Reset Tokens: {$rtCount} migrated", 'ok');

// ─── Step 5: Seed Default KPI Templates ───
out("");
out("── Seeding Performance Management Defaults ──", 'info');

$defaultKpis = [
    ['kpi_sales_target', 'Monthly Sales Target Achievement', 'Percentage of monthly sales target achieved', 'sales', 20, null, '%', 'percentage', 'Sales'],
    ['kpi_pipeline', 'Pipeline Development', 'Value of new pipeline opportunities generated', 'sales', 15, null, 'KES', 'numeric', 'Sales'],
    ['kpi_client_retention', 'Client Retention Rate', 'Percentage of repeat clients maintained', 'customer_service', 10, null, '%', 'percentage', ''],
    ['kpi_disbursements', 'Loan Disbursements', 'Total value of loans disbursed', 'sales', 15, null, 'KES', 'numeric', 'Sales'],
    ['kpi_compliance', 'Regulatory Compliance', 'Adherence to regulatory and company policies', 'compliance', 10, null, '', 'rating', ''],
    ['kpi_attendance', 'Attendance & Punctuality', 'Consistent attendance and timeliness', 'attendance', 5, null, '%', 'percentage', ''],
    ['kpi_teamwork', 'Teamwork & Collaboration', 'Effectiveness in working with colleagues', 'teamwork', 10, null, '', 'rating', ''],
    ['kpi_innovation', 'Innovation & Initiative', 'Proactive problem solving and process improvement', 'innovation', 5, null, '', 'rating', ''],
    ['kpi_leadership', 'Leadership & Mentorship', 'Ability to guide, motivate and develop team members', 'leadership', 10, null, '', 'rating', 'Management'],
    ['kpi_customer_satisfaction', 'Customer Satisfaction', 'Client feedback and satisfaction scores', 'customer_service', 10, null, '', 'rating', ''],
    ['kpi_report_quality', 'Report Quality & Timeliness', 'Quality and timeliness of EOD and marketing reports', 'operations', 10, null, '', 'rating', ''],
    ['kpi_valuations', 'Valuations Completed', 'Number of valuations completed vs target', 'operations', 10, null, 'count', 'numeric', 'Sales'],
    ['kpi_marketing_outreach', 'Marketing & Outreach', 'Daily prospect engagement and lead generation', 'sales', 10, null, 'count', 'numeric', 'Sales'],
];

$kpiCount = 0;
foreach ($defaultKpis as $k) {
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO kpi_templates (id, name, description, category, weight, target_value, target_unit, measurement_type, department, is_active) VALUES (?,?,?,?,?,?,?,?,?,1)");
        $stmt->execute([$k[0], $k[1], $k[2], $k[3], $k[4], $k[5], $k[6], $k[7], $k[8]]);
        $kpiCount++;
    } catch (PDOException $e) { /* skip */ }
}
out("  ✓ KPI Templates: {$kpiCount} seeded", 'ok');

// ─── Done ───
out("");
out("═══════════════════════════════════════════", 'ok');
out("  ✓ DATABASE SETUP COMPLETE!", 'ok');
out("═══════════════════════════════════════════", 'ok');
out("");
out("Next steps:", 'info');
out("  1. Open db-config.php and set DB_ENABLED = true", 'info');
out("  2. Restart your PHP server", 'info');
out("  3. Log in to the portal — it will now use MySQL!", 'info');
out("");

// Count totals
$totalStaff = $pdo->query("SELECT COUNT(*) FROM staff")->fetchColumn();
$totalLeaves = $pdo->query("SELECT COUNT(*) FROM leaves")->fetchColumn();
$totalEod = $pdo->query("SELECT COUNT(*) FROM eod_reports")->fetchColumn();
$totalMkt = $pdo->query("SELECT COUNT(*) FROM marketing_sheets")->fetchColumn();
$totalKpis = $pdo->query("SELECT COUNT(*) FROM kpi_templates")->fetchColumn();
$totalTables = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . DB_NAME . "'")->fetchColumn();

out("Summary:", 'info');
out("  Tables created:    {$totalTables}", 'ok');
out("  Staff migrated:    {$totalStaff}", 'ok');
out("  Leaves migrated:   {$totalLeaves}", 'ok');
out("  EOD Reports:       {$totalEod}", 'ok');
out("  Marketing Sheets:  {$totalMkt}", 'ok');
out("  KPI Templates:     {$totalKpis}", 'ok');

if (!$isCli) {
    echo "</pre>";
    echo "<a href='db-config.php' class='btn' style='pointer-events:none;opacity:0.5;'>db-config.php (edit manually)</a> ";
    echo "<a href='login.php' class='btn'>→ Go to Login</a>";
    echo "</body></html>";
}
