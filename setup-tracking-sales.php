<?php
require_once 'db-config.php';
$db = getDB();

$db->exec("CREATE TABLE IF NOT EXISTS tracking_sales_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    staff_id VARCHAR(50) NOT NULL,
    staff_name VARCHAR(100),
    staff_email VARCHAR(150),
    department VARCHAR(50) DEFAULT 'Tracking',
    report_date DATE NOT NULL,
    report_month VARCHAR(7),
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
    UNIQUE KEY unique_staff_date (staff_id, report_date),
    INDEX idx_date (report_date),
    INDEX idx_month (report_month),
    FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
) ENGINE=InnoDB");
echo "tracking_sales_reports created\n";

$db->exec("CREATE TABLE IF NOT EXISTS tracking_sales_entries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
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
    FOREIGN KEY (report_id) REFERENCES tracking_sales_reports(id) ON DELETE CASCADE
) ENGINE=InnoDB");
echo "tracking_sales_entries created\n";

echo "Done!\n";
