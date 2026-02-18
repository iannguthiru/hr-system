<?php
/**
 * ═══════════════════════════════════════════════════════
 * OnePay HR Portal — Comprehensive Data Seeder
 * ═══════════════════════════════════════════════════════
 * Fills ALL working days across ALL modules with realistic data.
 * Safe to run multiple times (uses INSERT IGNORE / duplicate checks).
 *
 * Default password for all new users: Pass@1234
 *
 * Run:  php seed-demo-data.php
 * Or:   http://localhost:8000/seed-demo-data.php
 * ═══════════════════════════════════════════════════════
 */
$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    echo "<!DOCTYPE html><html><head><meta charset='utf-8'><title>OnePay — Data Seeder</title>";
    echo "<style>body{font-family:'Segoe UI',sans-serif;max-width:900px;margin:40px auto;padding:20px;background:#f5f7fa;}";
    echo "h1{color:#0a3d8c;}pre{background:#1a1a2e;color:#e0e0e0;padding:20px;border-radius:10px;font-size:13px;line-height:1.6;}";
    echo ".ok{color:#10b981;}.err{color:#ef4444;}.warn{color:#f59e0b;}.info{color:#3b82f6;}";
    echo ".btn{display:inline-block;padding:12px 24px;background:#0a3d8c;color:#fff;text-decoration:none;border-radius:8px;margin-top:15px;font-weight:600;}";
    echo "</style></head><body><h1>🌱 OnePay — Demo Data Seeder</h1><pre>";
}
function out($msg, $class = '') {
    global $isCli;
    if ($isCli) echo strip_tags($msg) . "\n";
    else echo "<span class='$class'>$msg</span>\n";
    if (ob_get_level()) ob_flush(); flush();
}

require_once __DIR__ . '/db-config.php';
$db = getDB();
$db->exec("SET FOREIGN_KEY_CHECKS = 0");
$defaultPass = password_hash('Pass@1234', PASSWORD_DEFAULT);

out("═══════════════════════════════════════════", 'info');
out("  OnePay HR — Full Data Seeder", 'info');
out("  All users password: Pass@1234", 'info');
out("═══════════════════════════════════════════\n", 'info');

// ── Helpers ──
$clientNames = ['John Karanja','Mary Wanjala','Peter Oduya','Grace Nyambura','David Mutiso','Catherine Wambui','Samuel Njoroge','Eunice Adhiambo','Paul Kiptoo','Esther Muthoni','Moses Wekesa','Rita Cherop','Joseph Odhiambo','Anne Mwende','Stephen Kimani','Jackline Atieno','George Mwangi','Diana Chepkoech','Patrick Nzomo','Lilian Jepchirchir','Robert Ouma','Janet Nyakinya','Michael Kamande','Susan Wangari','Wilson Kiprono','Elizabeth Mueni','Tom Njogu','Gladys Akinyi','Patrick Mwenda','Agnes Nyokabi','Joseph Kipkemoi','Florence Atieno','Geoffrey Njenga','Beatrice Chelimo','Charles Ogutu','Juliet Wangui','Francis Rotich','Margaret Wafula','Henry Langat','Dorothy Njambi','Kennedy Obiero','Gladys Jepkorir','Vincent Musyoka','Edith Mwihaki','Oscar Omondi','Winnie Waceke','Arnold Barasa',"Lillian Chepng'eno"];
$loanTypes = ['Asset Finance','Logbook Loan','Buyoff','Insurance IPF','Personal Loan','Business Loan'];
$loanAccounts = [];
for ($i = 1; $i <= 60; $i++) {
    $prefixes = ['LB','AF','PL','BL','BO','IP'];
    $loanAccounts[] = $prefixes[array_rand($prefixes)] . '-' . rand(2024,2026) . '-' . str_pad($i, 3, '0', STR_PAD_LEFT);
}
$vehicles = ['Toyota Probox 2018','Nissan Note 2020','Subaru Forester 2015','Toyota Hilux 2019','Mercedes C200 2017','BMW X3 2016','Toyota Fielder 2021','Mazda Demio 2020','Honda Fit 2019','Mitsubishi L200 2020','Isuzu NQR 2021','VW Golf 2018','Toyota Harrier 2017','Nissan Tiida 2019','Subaru Impreza 2016','Mazda CX-5 2022','Toyota Vitz 2020','Mazda Axela 2019'];
$locations = ['Westlands','CBD','Kilimani','Ngara','Eastleigh','South B','South C','Buruburu','Langata','Karen','Lavington','Parklands','Industrial Area','Embakasi','Thika','Kiambu','Ngong','Rongai','Kitengela','Athi River'];
$occupations = ['Business Owner','Teacher','Engineer','Doctor','Farmer','Civil Servant','Accountant','Nurse','Mechanic','Driver','Trader','Lawyer','Contractor','Chef','Architect'];
$products = ['Asset Finance','Logbook Loan','Buyoff','Insurance IPF','Personal Loan','Business Loan','Insurance Cover'];
$trackerTypes = ['Wired','Magnetic','Advanced'];
$trackerLocs = ['Dashboard','Under Seat','Boot','Engine Bay','Door Panel','Behind Radio'];
$installSites = ['OnePay HQ','CBD Office','Westlands Office','Client - Kileleshwa','Client - Langata','Client - Thika','Client - Karen','Client - Eastleigh','Client - Rongai','Mombasa Office'];
$immobOpts = ['No','Yes - Relay','Yes - CAN Bus','Yes - OBD'];
$colors = ['White','Silver','Black','Blue','Red','Grey','Maroon','Pearl White','Dark Grey','Wine Red'];
$vehModels = ['Probox'=>'Toyota','Note'=>'Nissan','Forester'=>'Subaru','C200'=>'Mercedes','X3'=>'BMW','Demio'=>'Mazda','Fit'=>'Honda','L200'=>'Mitsubishi','NQR'=>'Isuzu','Golf'=>'Volkswagen','Hilux'=>'Toyota','Fielder'=>'Toyota','Harrier'=>'Toyota','Tiida'=>'Nissan','Impreza'=>'Subaru','Axela'=>'Mazda','CX-5'=>'Mazda','Vitz'=>'Toyota'];

// Build working days for past 3 months
function getWorkingDays($months = 3) {
    $days = [];
    $start = strtotime("-{$months} months");
    $end = strtotime('yesterday');
    for ($d = $start; $d <= $end; $d += 86400) {
        if (date('N', $d) <= 5) $days[] = date('Y-m-d', $d);
    }
    return $days;
}
$workingDays = getWorkingDays(3);
out("Working days to fill: " . count($workingDays) . " (past 3 months)\n", 'info');

// ─────────────────────────────────────────
// 1. BRANCHES
// ─────────────────────────────────────────
out("── 1. Branches ──", 'info');
$branchList = [
    ['branch_hq', 'Adlife (HQ)'],
    ['branch_cbd', 'CBD (Branch)'],
    ['branch_westlands', 'Westlands Branch'],
    ['branch_mombasa', 'Mombasa Branch'],
    ['branch_kisumu', 'Kisumu Branch'],
    ['branch_nakuru', 'Nakuru Branch'],
];
foreach ($branchList as $b) {
    $db->prepare("INSERT IGNORE INTO branches (id, name) VALUES (?, ?)")->execute($b);
}
out("  ✓ " . count($branchList) . " branches ensured", 'ok');

// ─────────────────────────────────────────
// 2. STAFF
// ─────────────────────────────────────────
out("\n── 2. Staff ──", 'info');
$staffDefs = [
    // Existing staff should already be in DB, but ensure key ones exist
    ['staff_admin',      'System Admin',           'sysadmin@onepaycredit.co.ke',   'IT',          'System Administrator',              'admin',           null,              'male',   null],
    ['staff_gm',         'Nazir',                  'nazir@onepaycredit.co.ke',      'Management',  'General Manager',                   'general_manager', 'branch_cbd',      'male',   null],
    ['staff_ops',        'Kevine',                 'kevine@onepaycredit.co.ke',     'Operations',  'Operations Manager',                'manager',         null,              'female', 'staff_gm'],
    ['staff_hr',         'Accounts',               'accounts@onepaycredit.co.ke',   'Human Resources','HR Manager',                     'hr_manager',      null,              'female', 'staff_gm'],
    ['staff_sales',      'N. Akinyi',              'n.akinyi@onepaycredit.co.ke',   'Sales',       'Sales Manager',                     'sales_manager',   null,              'female', 'staff_gm'],
    ['staff_hannah',     'Hannah',                 'hannah@onepaycredit.co.ke',     'Sales',       'Sales Team Leader',                 'supervisor',      'branch_hq',       'female', 'staff_sales'],
    ['staff_macharia',   'Macharia',               'macharia@onepaycredit.co.ke',   'Sales',       'Sales Team Leader',                 'supervisor',      'branch_westlands','male',   'staff_sales'],
    ['staff_regina',     'Regina',                 'regina@onepaycredit.co.ke',     'Sales',       'Sales Team Leader',                 'supervisor',      'branch_cbd',      'female', 'staff_sales'],
    ['staff_violet',     'Violet',                 'violet@onepaycredit.co.ke',     'Sales',       'Sales Team Leader',                 'supervisor',      'branch_hq',       'female', 'staff_sales'],
    ['staff_emmanuel',   'Emmanuel',               'emmanuel@onepaycredit.co.ke',   'Finance',     'Accounts Officer',                  'staff',           null,              'male',   'staff_ops'],
    ['staff_hellen',     'Hellen',                 'hellen@onepaycredit.co.ke',     'Admin',       'Administrator',                     'staff',           null,              'female', 'staff_ops'],
    ['staff_branch_cbd', 'Rose',                   'rose@onepaycredit.co.ke',       'Management',  'Branch Manager - CBD',              'branch_manager',  'branch_cbd',      'female', 'staff_gm'],
    ['staff_branch_west','Dennis Omondi',          'dennis@onepaycredit.co.ke',     'Management',  'Branch Manager - Westlands',        'branch_manager',  'branch_westlands','male',   'staff_gm'],
    ['staff_branch_msa', 'Amina Hassan',           'amina@onepaycredit.co.ke',      'Management',  'Branch Manager - Mombasa',          'branch_manager',  'branch_mombasa',  'female', 'staff_gm'],
    // Sales officers
    ['staff_ismael',     'Ismael Azizi',           'ismael@onepaycredit.co.ke',     'Sales',       'Sales Officer',                     'staff',           'branch_hq',       'male',   'staff_hannah'],
    ['staff_james',      'James Mwangi',           'james@onepaycredit.co.ke',      'Sales',       'Sales Officer',                     'staff',           'branch_hq',       'male',   'staff_hannah'],
    ['staff_lucy',       'Lucy Njeri',             'lucy@onepaycredit.co.ke',       'Sales',       'Sales Officer',                     'staff',           'branch_cbd',      'female', 'staff_regina'],
    ['staff_peter',      'Peter Kamau',            'peter@onepaycredit.co.ke',      'Sales',       'Sales Officer',                     'staff',           'branch_westlands','male',   'staff_macharia'],
    ['staff_sarah',      'Sarah Auma',             'sarah@onepaycredit.co.ke',      'Sales',       'Sales Officer',                     'staff',           'branch_mombasa',  'female', 'staff_violet'],
    ['staff_daniel',     'Daniel Kipchoge',        'daniel@onepaycredit.co.ke',     'Sales',       'Senior Sales Officer',              'staff',           'branch_nakuru',   'male',   'staff_hannah'],
    ['staff_faith',      'Faith Moraa',            'faith@onepaycredit.co.ke',      'Sales',       'Sales Officer',                     'staff',           'branch_kisumu',   'female', 'staff_macharia'],
    ['staff_maluma',     'Maluma',                 'maluma@onepaycredit.co.ke',     'Sales',       'Portfolio Manager',                 'staff',           null,              'male',   'staff_ops'],
    // Collections
    ['staff_melvin',     'Melvin Shigolingaira',   'melvin@onepaycredit.co.ke',     'Collections', 'Portfolio Manager',                 'staff',           'branch_hq',       'male',   'staff_ops'],
    ['staff_grace',      'Grace Wanjiku',          'grace@onepaycredit.co.ke',      'Collections', 'Collections Officer',               'staff',           'branch_hq',       'female', 'staff_ops'],
    ['staff_brian',      'Brian Ochieng',          'brian@onepaycredit.co.ke',      'Collections', 'Collections Officer',               'staff',           'branch_cbd',      'male',   'staff_ops'],
    ['staff_mercy',      'Mercy Chebet',           'mercy@onepaycredit.co.ke',      'Collections', 'Collections Officer',               'staff',           'branch_westlands','female', 'staff_ops'],
    // Tracking
    ['staff_wandera',    'Wandera',                'wandera@onepaycredit.co.ke',    'Tracking',    'Tracking Manager',                  'manager',         null,              'male',   'staff_gm'],
    ['staff_wellington', 'Wellington',             'wellington@onepaycredit.co.ke', 'Tracking',    'Tracking Officer',                  'staff',           null,              'male',   'staff_wandera'],
    ['staff_kevin',      'Kevin Otieno',           'kevin@onepaycredit.co.ke',      'Tracking',    'Technician',                        'staff',           'branch_hq',       'male',   'staff_wandera'],
    ['staff_martin',     'Martin Njuguna',         'martin@onepaycredit.co.ke',     'Tracking',    'Technician',                        'staff',           'branch_cbd',      'male',   'staff_wandera'],
    ['staff_alice',      'Alice Wambui',           'alice@onepaycredit.co.ke',      'Tracking',    'Monitoring Officer',                'staff',           'branch_hq',       'female', 'staff_wandera'],
    ['staff_anthony',    'Anthony Maina',          'anthony@onepaycredit.co.ke',    'Tracking',    'Tracking Sales Officer',            'staff',           'branch_westlands','male',   'staff_wandera'],
    // Additional technician + monitoring
    ['staff_felix',      'Felix Ochieng',          'felix@onepaycredit.co.ke',      'Tracking',    'Technician',                        'staff',           'branch_westlands','male',   'staff_wandera'],
    ['staff_joan',       'Joan Akinyi',            'joan@onepaycredit.co.ke',       'Tracking',    'Monitoring Officer',                'staff',           'branch_cbd',      'female', 'staff_wandera'],
    ['staff_collins',    'Collins Kiprop',         'collins@onepaycredit.co.ke',    'Tracking',    'Tracking Sales Officer',            'staff',           'branch_mombasa',  'male',   'staff_wandera'],
];

$staffInserted = 0;
foreach ($staffDefs as $s) {
    // Check by ID or email
    $check = $db->prepare("SELECT id FROM staff WHERE id = ? OR email = ?"); $check->execute([$s[0], $s[2]]);
    if ($check->fetch()) continue;
    $dateJoined = date('Y-m-d', strtotime('-' . rand(60, 900) . ' days'));
    $db->prepare("INSERT INTO staff (id,full_name,email,department,position,role,branch,gender,supervisor_id,password_hash,email_verified,status,registered_at,date_joined) VALUES (?,?,?,?,?,?,?,?,?,?,1,'active',NOW(),?)")
        ->execute([$s[0],$s[1],$s[2],$s[3],$s[4],$s[5],$s[6],$s[7],$s[8],$defaultPass,$dateJoined]);
    $staffInserted++;
}
out("  ✓ Inserted $staffInserted new staff (total " . $db->query("SELECT COUNT(*) FROM staff")->fetchColumn() . ")", 'ok');

// Load staff
$allStaff = $db->query("SELECT * FROM staff WHERE status='active'")->fetchAll();
$staffById = []; foreach ($allStaff as $s) $staffById[$s['id']] = $s;
$salesStaff = array_values(array_filter($allStaff, fn($s) => $s['department'] === 'Sales' && !in_array($s['role'], ['admin','general_manager','hr_manager','sales_manager'])));
$collectionsStaff = array_values(array_filter($allStaff, fn($s) => $s['department'] === 'Collections'));
$techStaff = array_values(array_filter($allStaff, fn($s) => $s['department'] === 'Tracking' && stripos($s['position'], 'Technician') !== false));
$monitorStaff = array_values(array_filter($allStaff, fn($s) => $s['department'] === 'Tracking' && stripos($s['position'], 'Monitor') !== false));
$trkSalesStaff = array_values(array_filter($allStaff, fn($s) => $s['department'] === 'Tracking' && (stripos($s['position'], 'Sales') !== false || stripos($s['position'], 'Manager') !== false)));
$supervisors = array_values(array_filter($allStaff, fn($s) => in_array($s['role'], ['supervisor','manager','sales_manager','general_manager','branch_manager','hr_manager'])));
$managers = array_values(array_filter($allStaff, fn($s) => in_array($s['role'], ['manager','general_manager','hr_manager'])));

out("  Sales=" . count($salesStaff) . " Collections=" . count($collectionsStaff) . " Tech=" . count($techStaff) . " Monitor=" . count($monitorStaff) . " TrkSales=" . count($trkSalesStaff), 'info');

// ═════════════════════════════════════════
// 3. SALES EOD REPORTS — every working day
// ═════════════════════════════════════════
out("\n── 3. Sales EOD Reports (filling ALL working days) ──", 'info');
$eodAdded = 0;
foreach ($salesStaff as $s) {
    foreach ($workingDays as $date) {
        // Skip if randomly absent (5% chance)
        if (rand(1, 100) <= 5) continue;
        // Check exists
        $exists = $db->prepare("SELECT id FROM eod_reports WHERE staff_id=? AND report_date=?");
        $exists->execute([$s['id'], $date]);
        if ($exists->fetch()) continue;

        $salesTarget = rand(5, 15) * 1000000;
        $mtd = $salesTarget * (rand(20, 130) / 100);
        $valTarget = rand(5, 15);
        $valDone = rand(0, $valTarget + 3);
        $dropped = rand(0, 3);
        $newBiz = rand(0, 6);
        $repeatBiz = rand(0, 3);
        $salesPct = round(($mtd / $salesTarget) * 100, 2);
        $valPct = $valTarget > 0 ? round(($valDone / $valTarget) * 100, 2) : 0;
        $pipeTotal = rand(1, 10) * 500000;
        $projTotal = rand(0, 6) * 1000000;
        $disbTotal = rand(0, 5) * 750000;
        $eid = 'eod_' . uniqid();
        $month = date('F Y', strtotime($date));

        $db->prepare("INSERT INTO eod_reports (id,staff_id,staff_name,staff_email,department,report_date,report_month,sales_target,mtd_achieved,valuations_target,valuations_done,dropped_valuations,new_business,repeat_business,sales_achieved_pct,valuations_achieved_pct,pipeline_total,projections_total,disbursements_total,submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$eid,$s['id'],$s['full_name'],$s['email'],'Sales',$date,$month,$salesTarget,$mtd,$valTarget,$valDone,$dropped,$newBiz,$repeatBiz,$salesPct,$valPct,$pipeTotal,$projTotal,$disbTotal,$date.' 17:'.str_pad(rand(0,59),2,'0',STR_PAD_LEFT).':00']);

        // Pipeline entries
        $ne = rand(2, 6);
        $entryTypes = ['pipeline','projection','disbursement','valuation'];
        for ($j = 0; $j < $ne; $j++) {
            $db->prepare("INSERT INTO eod_pipeline (report_id,entry_type,client_name,amount,loan_type,security_yom,remarks,source) VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$eid, $entryTypes[array_rand($entryTypes)], $clientNames[array_rand($clientNames)], rand(100,5000)*1000, $loanTypes[array_rand($loanTypes)], $vehicles[array_rand($vehicles)], ['Docs ready','Pending valuation','In progress','Approved - awaiting disbursement','Client follow-up'][rand(0,4)], ['Referral','Walk-in','Online','Agent','Repeat'][rand(0,4)]]);
        }
        $eodAdded++;
    }
}
out("  ✓ Added $eodAdded new sales EOD reports (total " . $db->query("SELECT COUNT(*) FROM eod_reports")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 4. MARKETING SHEETS — every working day
// ═════════════════════════════════════════
out("\n── 4. Marketing Sheets (filling ALL working days) ──", 'info');
$mktAdded = 0;
foreach ($salesStaff as $s) {
    foreach ($workingDays as $date) {
        if (rand(1, 100) <= 8) continue;
        $exists = $db->prepare("SELECT id FROM marketing_sheets WHERE staff_id=? AND sheet_date=?");
        $exists->execute([$s['id'], $date]);
        if ($exists->fetch()) continue;

        $numProspects = rand(3, 12);
        $sid = 'mkt_' . uniqid();
        $db->prepare("INSERT INTO marketing_sheets (id,staff_id,staff_name,staff_email,department,sheet_date,total_prospects,submitted_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$sid,$s['id'],$s['full_name'],$s['email'],'Sales',$date,$numProspects,$date.' 17:'.str_pad(rand(0,59),2,'0',STR_PAD_LEFT).':00']);

        $regs = ['KDA 123A','KCZ 456B','KDB 789C','KBW 321D','KCF 654E','KDD 987F','KBA 111G','KCJ 222H','KDE 333J','KCA 444K'];
        for ($j = 1; $j <= $numProspects; $j++) {
            $db->prepare("INSERT INTO marketing_entries (sheet_id,entry_no,name,phone,occupation,product,location,car_reg,comment) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$sid,$j,$clientNames[array_rand($clientNames)],'07'.rand(10,99).str_pad(rand(0,999999),6,'0',STR_PAD_LEFT),$occupations[array_rand($occupations)],$products[array_rand($products)],$locations[array_rand($locations)],rand(0,1)?$regs[array_rand($regs)]:'',rand(0,3)===0?['Interested, call back','Has logbook ready','Needs quote first','Referred by friend','Wants insurance too'][rand(0,4)]:'']);
        }
        $mktAdded++;
    }
}
out("  ✓ Added $mktAdded new marketing sheets (total " . $db->query("SELECT COUNT(*) FROM marketing_sheets")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 5. COLLECTION REPORTS — every working day
// ═════════════════════════════════════════
out("\n── 5. Collection Reports (filling ALL working days) ──", 'info');
$collAdded = 0;
foreach ($collectionsStaff as $s) {
    foreach ($workingDays as $date) {
        if (rand(1, 100) <= 3) continue;
        $exists = $db->prepare("SELECT id FROM collection_reports WHERE staff_id=? AND report_date=?");
        $exists->execute([$s['id'], $date]);
        if ($exists->fetch()) continue;

        $numClients = rand(6, 18);
        $totalDue = 0; $totalCollected = 0; $totalOverdue = 0;
        $paid = 0; $promised = 0; $defaulted = 0; $contacted = $numClients;
        $entries = [];

        for ($j = 0; $j < $numClients; $j++) {
            $amtDue = rand(10, 250) * 1000;
            $r = rand(0, 100);
            if ($r < 35) { $st = 'paid'; $amtColl = $amtDue; $paid++; }
            elseif ($r < 55) { $st = 'partial'; $amtColl = round($amtDue * rand(20,70) / 100); }
            elseif ($r < 75) { $st = 'promised'; $amtColl = 0; $promised++; }
            elseif ($r < 90) { $st = 'defaulted'; $amtColl = 0; $defaulted++; }
            else { $st = 'pending'; $amtColl = 0; }

            $overdue = ($st === 'defaulted' || $st === 'pending') ? $amtDue : max(0, $amtDue - $amtColl);
            $totalDue += $amtDue; $totalCollected += $amtColl; $totalOverdue += $overdue;
            $entries[] = [$clientNames[array_rand($clientNames)], $loanAccounts[array_rand($loanAccounts)], $loanTypes[array_rand($loanTypes)], $amtDue, $amtColl, date('Y-m-d', strtotime("$date -".rand(0,15)." days")), $amtColl > 0 ? $date : null, $st, $st === 'promised' ? date('Y-m-d', strtotime("$date +".rand(1,7)." days")) : null, match($st) {
                'paid' => 'Paid via ' . ['M-Pesa','Bank Transfer','Cash','Cheque'][rand(0,3)],
                'partial' => 'Partial payment received. Balance '.number_format($amtDue-$amtColl).' pending.',
                'promised' => 'PTP: ' . date('d M', strtotime("$date +".rand(2,7)." days")) . '. ' . ['Client confirmed','Will pay after salary','Arranged with spouse'][rand(0,2)],
                'defaulted' => ['Phone off/unreachable','Refused to pay - escalate','Wrong number on file','Moved, new address unknown','Lost job - hardship'][rand(0,4)],
                'pending' => 'Will follow up tomorrow',
            }];
        }

        $collRate = $totalDue > 0 ? round(($totalCollected / $totalDue) * 100, 2) : 0;
        $rid = 'coll_' . uniqid();
        $month = date('Y-m', strtotime($date));

        $db->prepare("INSERT INTO collection_reports (id,staff_id,staff_name,staff_email,department,report_date,report_month,total_collected,total_due,total_overdue,clients_contacted,clients_paid,clients_promised,clients_defaulted,collection_rate,notes,submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$rid,$s['id'],$s['full_name'],$s['email'],'Collections',$date,$month,$totalCollected,$totalDue,$totalOverdue,$contacted,$paid,$promised,$defaulted,$collRate,'Daily collection activity',$date.' 17:'.str_pad(rand(0,59),2,'0',STR_PAD_LEFT).':00']);

        foreach ($entries as $e) {
            $db->prepare("INSERT INTO collection_entries (report_id,client_name,loan_account,loan_type,amount_due,amount_collected,due_date,payment_date,status,follow_up_date,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$rid,$e[0],$e[1],$e[2],$e[3],$e[4],$e[5],$e[6],$e[7],$e[8],$e[9]]);
        }
        $collAdded++;
    }
}
out("  ✓ Added $collAdded collection reports (total " . $db->query("SELECT COUNT(*) FROM collection_reports")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 6. PAYMENT REMINDERS
// ═════════════════════════════════════════
out("\n── 6. Payment Reminders ──", 'info');
$remCount = 0;
$reminderStatuses = ['upcoming','sent','acknowledged','overdue','cleared'];
foreach ($collectionsStaff as $s) {
    // Ensure 10-20 reminders per officer
    $current = $db->prepare("SELECT COUNT(*) FROM payment_reminders WHERE created_by=?");
    $current->execute([$s['id']]);
    $have = (int)$current->fetchColumn();
    $need = max(0, rand(15, 25) - $have);
    for ($i = 0; $i < $need; $i++) {
        $dayOffset = rand(-15, 30);
        $dueDate = date('Y-m-d', strtotime("+$dayOffset days"));
        $st = $reminderStatuses[array_rand($reminderStatuses)];
        $db->prepare("INSERT INTO payment_reminders (created_by,client_name,loan_account,phone,loan_type,amount_due,due_date,reminder_date,status,reminder_notes,last_contact_date,last_contact_outcome) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$s['id'],$clientNames[array_rand($clientNames)],$loanAccounts[array_rand($loanAccounts)],'07'.rand(10,99).str_pad(rand(0,999999),6,'0',STR_PAD_LEFT),$loanTypes[array_rand($loanTypes)],rand(10,250)*1000,$dueDate,date('Y-m-d',strtotime("$dueDate -3 days")),$st,$st==='sent'?'SMS reminder sent':'Scheduled follow-up',$st!=='upcoming'?date('Y-m-d',strtotime("-".rand(0,5)." days")):null,$st==='acknowledged'?'Client confirmed will pay':($st==='overdue'?'No response after 3 attempts':null)]);
        $remCount++;
    }
}
out("  ✓ Added $remCount payment reminders (total " . $db->query("SELECT COUNT(*) FROM payment_reminders")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 7. INSTALLATIONS — fill every working day
// ═════════════════════════════════════════
out("\n── 7. Tracker Installations ──", 'info');
$instAdded = 0;
foreach ($techStaff as $s) {
    foreach ($workingDays as $date) {
        if (rand(1, 100) <= 10) continue; // 10% skip
        // Check existing for that day
        $exists = $db->prepare("SELECT COUNT(*) FROM installations WHERE staff_id=? AND installation_date=?");
        $exists->execute([$s['id'], $date]);
        if ((int)$exists->fetchColumn() >= 2) continue;

        $numInstalls = rand(1, 3);
        for ($j = 0; $j < $numInstalls; $j++) {
            $model = array_rand($vehModels);
            $make = $vehModels[$model];
            $reg = 'K' . chr(rand(65,90)) . chr(rand(65,90)) . ' ' . rand(100,999) . chr(rand(65,90));
            $imei = '86' . str_pad(rand(0, 9999999999999), 13, '0', STR_PAD_LEFT);
            $sim = '8925' . str_pad(rand(0, 9999999999), 10, '0', STR_PAD_LEFT);
            $phone = '07' . rand(10,99) . str_pad(rand(0,999999),6,'0',STR_PAD_LEFT);
            $db->prepare("INSERT INTO installations (staff_id,technician_name,veh_reg_no,vehicle_make,vehicle_model,vehicle_color,client_name,client_contact,tracker_type,tracker_imei,sim_serial,phone_number,tracker_location,immobilizer_installed,installation_site,installation_date,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$s['id'],$s['full_name'],$reg,$make,"$make $model ".rand(2015,2024),$colors[array_rand($colors)],$clientNames[array_rand($clientNames)],$phone,$trackerTypes[array_rand($trackerTypes)],$imei,$sim,$phone,$trackerLocs[array_rand($trackerLocs)],$immobOpts[array_rand($immobOpts)],$installSites[array_rand($installSites)],$date,rand(0,2)===0?'Clean install. Tested OK.':'']);
            $instAdded++;
        }
    }
}
out("  ✓ Added $instAdded installations (total " . $db->query("SELECT COUNT(*) FROM installations")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 8. TECHNICIAN EOD REPORTS — every working day
// ═════════════════════════════════════════
out("\n── 8. Technician EOD Reports (filling ALL working days) ──", 'info');
$areas = ['Westlands','CBD','Industrial Area','Thika Road','Mombasa Road','Ngong Road','Kiambu','Karen','Langata','Eastleigh','Rongai','Kitengela','Athi River','Embakasi'];
$tchallenges = ['Heavy traffic delayed arrival','Vehicle locked - waited for client','Tracker wiring issue resolved','Parts shortage - improvised','Client no-show, rescheduled','Battery issue on vehicle','Rain delay','No challenges'];
$techAdded = 0;
foreach ($techStaff as $s) {
    foreach ($workingDays as $date) {
        if (rand(1, 100) <= 3) continue;
        $exists = $db->prepare("SELECT id FROM technician_eod_reports WHERE staff_id=? AND report_date=?");
        $exists->execute([$s['id'], $date]);
        if ($exists->fetch()) continue;

        $inst = rand(1, 5); $rem = rand(0, 2); $rep = rand(0, 3); $insp = rand(0, 2);
        $immob = rand(0, $inst); $mileage = rand(25, 180);
        $areaList = array_slice($areas, 0, rand(1, 5));

        $stmt = $db->prepare("INSERT INTO technician_eod_reports (staff_id,staff_name,staff_email,department,report_date,report_month,installations_done,removals_done,repairs_done,inspections_done,immobilizers_installed,vehicles_checked,mileage_covered,areas_visited,challenges,pending_tasks,next_day_plan,notes,submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([$s['id'],$s['full_name'],$s['email'],'Tracking',$date,date('Y-m',strtotime($date)),$inst,$rem,$rep,$insp,$immob,$inst+$rem+$rep+$insp,$mileage,implode(', ',$areaList),$tchallenges[array_rand($tchallenges)],rand(0,1)?'Complete pending installs in '.($areaList[0]??'CBD'):'',rand(0,1)?'3 installations scheduled in '.($locations[rand(0,5)]):'','',
            $date.' 17:'.str_pad(rand(0,59),2,'0',STR_PAD_LEFT).':00']);
        $reportId = $db->lastInsertId();

        // Entries
        for ($j = 0; $j < $inst; $j++) {
            $model = array_rand($vehModels); $make = $vehModels[$model];
            $reg = 'K'.chr(rand(65,90)).chr(rand(65,90)).' '.rand(100,999).chr(rand(65,90));
            $db->prepare("INSERT INTO technician_eod_entries (report_id,entry_type,veh_reg_no,vehicle_make,vehicle_model,client_name,client_contact,tracker_type,tracker_imei,tracker_location,immobilizer,location_site,status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$reportId,'installation',$reg,$make,"$make $model",$clientNames[array_rand($clientNames)],'07'.rand(10,99).rand(100000,999999),$trackerTypes[array_rand($trackerTypes)],'86'.str_pad(rand(0,9999999999999),13,'0',STR_PAD_LEFT),$trackerLocs[array_rand($trackerLocs)],$immobOpts[array_rand($immobOpts)],$installSites[array_rand($installSites)],'completed','']);
        }
        for ($j = 0; $j < $rem; $j++) {
            $model = array_rand($vehModels); $make = $vehModels[$model];
            $db->prepare("INSERT INTO technician_eod_entries (report_id,entry_type,veh_reg_no,vehicle_make,vehicle_model,client_name,client_contact,tracker_type,tracker_imei,tracker_location,immobilizer,location_site,status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$reportId,'removal','K'.chr(rand(65,90)).chr(rand(65,90)).' '.rand(100,999).chr(rand(65,90)),$make,"$make $model",$clientNames[array_rand($clientNames)],'07'.rand(10,99).rand(100000,999999),'','','','No','','completed','Loan cleared - tracker removed']);
        }
        $techAdded++;
    }
}
out("  ✓ Added $techAdded technician EOD reports (total " . $db->query("SELECT COUNT(*) FROM technician_eod_reports")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 9. MONITORING EOD REPORTS — every working day
// ═════════════════════════════════════════
out("\n── 9. Monitoring EOD Reports (filling ALL working days) ──", 'info');
$monAdded = 0;
foreach ($monitorStaff as $s) {
    foreach ($workingDays as $date) {
        if (rand(1, 100) <= 3) continue;
        $exists = $db->prepare("SELECT id FROM monitoring_eod_reports WHERE staff_id=? AND report_date=?");
        $exists->execute([$s['id'], $date]);
        if ($exists->fetch()) continue;

        $db->prepare("INSERT INTO monitoring_eod_reports (staff_id,staff_name,staff_email,department,report_date,report_month,fuel_drains,cmd_sent_offline,online_vehicles,offline_vehicles,geofence_alerts,sos_alerts,overspeed_alerts,immobilizer_activations,new_activations,expired_subscriptions,client_calls,escalations,areas_monitored,challenges,pending_tasks,next_day_plan,notes,submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$s['id'],$s['full_name'],$s['email'],'Tracking',$date,date('Y-m',strtotime($date)),
                rand(0,8),rand(0,25),rand(100,350),rand(15,90),rand(0,20),rand(0,5),rand(0,30),rand(0,10),rand(0,8),rand(0,15),rand(8,45),rand(0,6),
                implode(', ',array_slice($locations,0,rand(2,6))),
                ['High volume of offline vehicles','SOS false alarm investigated','Network downtime 30min','Fuel drain pattern detected in Mombasa fleet','No major issues'][rand(0,4)],
                rand(0,1)?'Follow up '.rand(3,12).' offline vehicles':'',
                'Continue fleet monitoring. Focus on '.($locations[rand(0,5)]).' area.',
                '',$date.' 17:'.str_pad(rand(0,59),2,'0',STR_PAD_LEFT).':00']);
        $monAdded++;
    }
}
out("  ✓ Added $monAdded monitoring EOD reports (total " . $db->query("SELECT COUNT(*) FROM monitoring_eod_reports")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 10. TRACKING SALES REPORTS — every working day
// ═════════════════════════════════════════
out("\n── 10. Tracking Sales Reports (filling ALL working days) ──", 'info');
$tsAdded = 0;
foreach ($trkSalesStaff as $s) {
    foreach ($workingDays as $date) {
        if (rand(1, 100) <= 5) continue;
        $exists = $db->prepare("SELECT id FROM tracking_sales_reports WHERE staff_id=? AND report_date=?");
        $exists->execute([$s['id'], $date]);
        if ($exists->fetch()) continue;

        $salesTarget = rand(2, 10) * 1000000;
        $mtd = $salesTarget * (rand(15, 135) / 100);
        $valTarget = rand(3, 12);
        $valDone = rand(0, $valTarget + 2);
        $pipeTotal = rand(1, 6) * 500000;
        $projTotal = rand(0, 4) * 1000000;
        $disbTotal = rand(0, 3) * 750000;

        $db->prepare("INSERT INTO tracking_sales_reports (staff_id,staff_name,staff_email,department,report_date,report_month,sales_target,mtd_achieved,valuations_target,valuations_done,dropped_valuations,new_business,repeat_business,sales_achieved_pct,valuations_achieved_pct,pipeline_total,projections_total,disbursements_total,submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$s['id'],$s['full_name'],$s['email'],'Tracking',$date,date('Y-m',strtotime($date)),$salesTarget,$mtd,$valTarget,$valDone,rand(0,3),rand(0,5),rand(0,3),$salesTarget>0?round(($mtd/$salesTarget)*100,2):0,$valTarget>0?round(($valDone/$valTarget)*100,2):0,$pipeTotal,$projTotal,$disbTotal,$date.' 17:'.str_pad(rand(0,59),2,'0',STR_PAD_LEFT).':00']);
        $reportId = $db->lastInsertId();

        $ne = rand(2, 5);
        $etypes = ['pipeline','projection','disbursement','valuation'];
        for ($j = 0; $j < $ne; $j++) {
            $db->prepare("INSERT INTO tracking_sales_entries (report_id,entry_type,client_name,amount,loan_type,security_yom,remarks) VALUES (?,?,?,?,?,?,?)")
                ->execute([$reportId,$etypes[array_rand($etypes)],$clientNames[array_rand($clientNames)],rand(200,4000)*1000,$loanTypes[array_rand($loanTypes)],$vehicles[array_rand($vehicles)],['Approved','Pending docs','Under review','Ready for disbursement','Valuation scheduled'][rand(0,4)]]);
        }
        $tsAdded++;
    }
}
out("  ✓ Added $tsAdded tracking sales reports (total " . $db->query("SELECT COUNT(*) FROM tracking_sales_reports")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 11. LEAVE REQUESTS
// ═════════════════════════════════════════
out("\n── 11. Leave Requests ──", 'info');
$leaveTypes = ['annual','sick','compassionate','study'];
$leaveReasons = [
    'annual' => ['Family vacation','Personal rest & recovery','Travel plans','House renovation','Cultural event','Wedding attendance'],
    'sick' => ['Flu symptoms','Dental appointment','Hospital visit','Recovery after procedure','Migraine','Eye checkup'],
    'compassionate' => ['Family bereavement','Family emergency','Spouse hospitalization','Parent illness'],
    'study' => ['CPA exam preparation','University exams','Professional certification','Workshop training','Conference attendance'],
];
$leaveStatuses = ['pending','approved','rejected'];
$leaveAdded = 0;
foreach ($allStaff as $s) {
    if ($s['role'] === 'admin') continue;
    $current = $db->prepare("SELECT COUNT(*) FROM leaves WHERE staff_id=?");
    $current->execute([$s['id']]);
    $have = (int)$current->fetchColumn();
    $want = rand(2, 5);
    $need = max(0, $want - $have);
    for ($i = 0; $i < $need; $i++) {
        $type = ($s['gender']==='female' && rand(0,8)===0) ? 'maternity' : $leaveTypes[array_rand($leaveTypes)];
        $dayOff = rand(-90, 90);
        $start = date('Y-m-d', strtotime("+$dayOff days"));
        $days = $type === 'maternity' ? 90 : ($type === 'paternity' ? 14 : rand(1, 7));
        $end = date('Y-m-d', strtotime("$start +$days days"));
        $status = $leaveStatuses[array_rand($leaveStatuses)];
        $reason = isset($leaveReasons[$type]) ? $leaveReasons[$type][array_rand($leaveReasons[$type])] : 'Personal reasons';
        $lid = 'leave_' . uniqid();
        $supId = $s['supervisor_id']; $supName = isset($staffById[$supId]) ? $staffById[$supId]['full_name'] : '';
        $mgr = $managers[array_rand($managers)];
        $reliefArr = array_values(array_filter($allStaff, fn($x) => $x['id'] !== $s['id'] && $x['department'] === $s['department']));
        $relief = !empty($reliefArr) ? $reliefArr[array_rand($reliefArr)] : null;

        $db->prepare("INSERT IGNORE INTO leaves (id,staff_id,staff_name,staff_email,leave_type,start_date,end_date,total_days,reason,relief_staff_id,relief_staff_name,supervisor_id,supervisor_name,manager_id,manager_name,status,submitted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$lid,$s['id'],$s['full_name'],$s['email'],$type,$start,$end,$days,$reason,$relief?$relief['id']:null,$relief?$relief['full_name']:'',$supId,$supName,$mgr['id'],$mgr['full_name'],$status,date('Y-m-d H:i:s',strtotime("$start -".rand(1,7)." days"))]);

        if ($status !== 'pending') {
            $as = $status === 'approved' ? 'approved' : 'rejected';
            $db->prepare("INSERT IGNORE INTO leave_approvals (leave_id,approver_type,approver_id,approver_name,status,comment,acted_at) VALUES (?,?,?,?,?,?,?)")
                ->execute([$lid,'supervisor',$supId,$supName,$as,$as==='approved'?'Approved.':'Staffing constraints.',date('Y-m-d H:i:s',strtotime("$start -".rand(0,3)." days"))]);
            if ($relief) {
                $db->prepare("INSERT IGNORE INTO leave_approvals (leave_id,approver_type,approver_id,approver_name,status,comment,acted_at) VALUES (?,?,?,?,?,?,?)")
                    ->execute([$lid,'relief',$relief['id'],$relief['full_name'],'approved','Happy to cover.',date('Y-m-d H:i:s',strtotime("$start -".rand(0,2)." days"))]);
            }
            if ($status === 'approved') {
                $db->prepare("INSERT IGNORE INTO leave_approvals (leave_id,approver_type,approver_id,approver_name,status,comment,acted_at) VALUES (?,?,?,?,?,?,?)")
                    ->execute([$lid,'manager',$mgr['id'],$mgr['full_name'],'approved','Approved.',date('Y-m-d H:i:s',strtotime("$start -".rand(0,1)." days"))]);
            }
        }
        $leaveAdded++;
    }
}
out("  ✓ Added $leaveAdded leave requests (total " . $db->query("SELECT COUNT(*) FROM leaves")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 12. ANNOUNCEMENTS
// ═════════════════════════════════════════
out("\n── 12. Announcements ──", 'info');
$annNew = [
    ['February Monthly Review Meeting','All staff, please note the monthly review meeting is scheduled for February 25th at 10:00 AM in the main boardroom. Attendance is mandatory.\n\nAgenda:\n1. January performance review\n2. February targets progress\n3. New products launch update\n4. Q&A','important','staff_gm'],
    ['Client Data Privacy Reminder','This is a reminder that all client data must be handled with strict confidentiality per our data protection policy.\n\nKey rules:\n- Never share client details on personal devices\n- Use only company email for client communication\n- Report any data breaches immediately to IT\n- Lock your workstation when stepping away','urgent','staff_admin'],
    ['Tracking Department Expansion','We are pleased to announce the expansion of our Tracking department with new hires and additional equipment.\n\nNew additions:\n- 2 new technicians joining in March\n- 50 new GPS trackers (Advanced model)\n- New monitoring dashboard being developed\n\nThis will help us serve our growing client base better.','normal','staff_wandera'],
    ['Staff Wellness Day — March 5th','OnePay is hosting a Staff Wellness Day! Join us for free health checkups, yoga sessions, and mental health workshops.\n\nDate: March 5th, 2026\nTime: 8:00 AM - 1:00 PM\nVenue: Adlife HQ Rooftop Garden\n\nSign up with HR by Feb 28th.','normal','staff_hr'],
];
$annAdded = 0;
$existing = $db->query("SELECT COUNT(*) FROM announcements")->fetchColumn();
if ($existing < 10) {
    foreach ($annNew as $i => $a) {
        $aid = 'ann_' . uniqid();
        $createdAt = date('Y-m-d H:i:s', strtotime("-".($i+1)." days ".rand(8,12).":".rand(0,59).":00"));
        $db->prepare("INSERT INTO announcements (id,title,body,author_id,author_name,priority,target_branch,created_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$aid,$a[0],$a[1],$a[2],$staffById[$a[2]]['full_name']??'System',$a[3],'',$createdAt]);
        $annAdded++;
    }
}
out("  ✓ Added $annAdded announcements (total " . $db->query("SELECT COUNT(*) FROM announcements")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// 13. PERFORMANCE REVIEWS & GOALS
// ═════════════════════════════════════════
out("\n── 13. Performance Reviews & Goals ──", 'info');
// Ensure cycles exist
$cyclesDef = [
    ['cycle_q4_2025','Q4 2025 Review','Quarterly review Oct-Dec 2025','quarterly','2025-10-01','2025-12-31','completed','staff_hr'],
    ['cycle_q1_2026','Q1 2026 Review','Quarterly review Jan-Mar 2026','quarterly','2026-01-01','2026-03-31','active','staff_hr'],
    ['cycle_annual_2025','Annual Review 2025','Full year 2025 appraisal','annual','2025-01-01','2025-12-31','completed','staff_hr'],
];
foreach ($cyclesDef as $c) {
    $db->prepare("INSERT IGNORE INTO review_cycles (id,name,description,cycle_type,start_date,end_date,status,created_by) VALUES (?,?,?,?,?,?,?,?)")->execute($c);
}

$kpiTemplates = $db->query("SELECT * FROM kpi_templates")->fetchAll();
$revAdded = 0; $goalAdded = 0;
foreach (['cycle_q4_2025','cycle_q1_2026'] as $cycleId) {
    foreach ($allStaff as $s) {
        if ($s['role'] === 'admin') continue;
        $exists = $db->prepare("SELECT id FROM performance_reviews WHERE cycle_id=? AND staff_id=?");
        $exists->execute([$cycleId, $s['id']]);
        if ($exists->fetch()) continue;
        if (rand(0,5) === 0) continue; // 16% skip

        $rid = 'review_' . uniqid();
        $supId = $s['supervisor_id'] ?? 'staff_gm';
        $score = rand(40, 98);
        $rating = $score >= 90 ? 'outstanding' : ($score >= 75 ? 'exceeds_expectations' : ($score >= 55 ? 'meets_expectations' : 'needs_improvement'));
        $rStatus = $cycleId === 'cycle_q4_2025' ? 'completed' : ['pending','self_review','manager_review'][rand(0,2)];
        $strengths = ['Strong client relationships & retention','Excellent time management & discipline','Good team player, always helps colleagues','Consistent target achiever','Proactive problem solver','Great attention to detail'][rand(0,5)];
        $improvements = ['Report submission timeliness needs improvement','Pipeline follow-up could be more aggressive','Documentation quality - more detail needed','Communication with clients - be more proactive','Cross-selling skills - explore more products'][rand(0,4)];

        $db->prepare("INSERT INTO performance_reviews (id,cycle_id,staff_id,reviewer_id,review_type,status,overall_score,overall_rating,staff_comments,reviewer_comments,goals_next_period,strengths,areas_for_improvement,training_recommendations,submitted_at,reviewed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$rid,$cycleId,$s['id'],$supId,'supervisor',$rStatus,
                in_array($rStatus,['completed','manager_review'])?$score:null,
                $rStatus==='completed'?$rating:null,
                'I have been committed to achieving my targets and contributing to team success.',
                $rStatus!=='pending'?'Overall good performance. Areas for improvement noted.':null,
                'Increase portfolio by 20%. Improve client follow-ups. Attend at least 2 training sessions.',
                $strengths,$improvements,
                ['Sales techniques workshop','Leadership development program','Product knowledge training','Customer service excellence','Financial analysis course'][rand(0,4)],
                $rStatus!=='pending'?date('Y-m-d H:i:s'):null,
                $rStatus==='completed'?date('Y-m-d H:i:s'):null]);

        $kpisUsed = array_slice($kpiTemplates, 0, rand(5, min(10, count($kpiTemplates))));
        foreach ($kpisUsed as $kpi) {
            $ss = rand(2, 5); $ms = $rStatus !== 'pending' ? rand(2, 5) : null;
            $fs = $ms ? round(($ss + $ms) / 2 * $kpi['weight'] / 5, 2) : null;
            $db->prepare("INSERT INTO review_kpis (review_id,kpi_template_id,kpi_name,category,weight,target_value,actual_value,self_score,manager_score,final_score,self_comment,manager_comment) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$rid,$kpi['id'],$kpi['name'],$kpi['category'],$kpi['weight'],$kpi['target_value'],$kpi['target_value']?$kpi['target_value']*(rand(50,125)/100):null,$ss,$ms,$fs,'Worked consistently on this area.',$ms?'Performance noted and scored.':null]);
        }
        $revAdded++;
    }
}

// Goals for everyone
$goalDefs = [
    ['Achieve 100% monthly sales target','performance'],
    ['Complete CPA Section 3','development'],
    ['Close 5 new logbook loan deals','performance'],
    ['Improve client retention by 15%','performance'],
    ['Attend leadership training','development'],
    ['Reduce pipeline aging to under 7 days','project'],
    ['Generate 50 marketing prospects/month','performance'],
    ['Implement new follow-up system','project'],
    ['Zero missing EOD report days','personal'],
    ['Cross-sell insurance to 30% of clients','performance'],
    ['Build referral network of 10+ agents','project'],
    ['Complete all valuations on time','performance'],
    ['Reduce collection overdue by 25%','performance'],
    ['Mentor 2 junior staff members','development'],
];
foreach ($allStaff as $s) {
    if ($s['role'] === 'admin') continue;
    $current = $db->prepare("SELECT COUNT(*) FROM goals WHERE staff_id=?");
    $current->execute([$s['id']]);
    $have = (int)$current->fetchColumn();
    $want = rand(3, 6);
    $need = max(0, $want - $have);
    $used = [];
    for ($i = 0; $i < $need; $i++) {
        $gi = rand(0, count($goalDefs)-1);
        if (isset($used[$gi])) continue; $used[$gi] = true;
        $g = $goalDefs[$gi];
        $progress = rand(0, 100);
        $gStatus = $progress >= 90 ? 'completed' : ($progress > 0 ? 'in_progress' : 'not_started');
        $db->prepare("INSERT INTO goals (id,staff_id,cycle_id,title,description,category,priority,target_date,progress,status) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute(['goal_'.uniqid(),$s['id'],'cycle_q1_2026',$g[0],'Target for Q1 2026.',$g[1],['high','medium','low'][rand(0,2)],date('Y-m-d',strtotime('+'.rand(15,75).' days')),$progress,$gStatus]);
        $goalAdded++;
    }
}

// PIP plans
$pipAdded = 0;
$existingPips = $db->query("SELECT COUNT(*) FROM pip_plans")->fetchColumn();
if ($existingPips < 4) {
    $candidates = array_values(array_filter($allStaff, fn($s) => !in_array($s['role'], ['admin','general_manager','hr_manager','manager'])));
    shuffle($candidates);
    foreach (array_slice($candidates, 0, max(0, 4 - $existingPips)) as $s) {
        $objectives = json_encode(['Achieve minimum 80% monthly sales target for 3 consecutive months','Submit all EOD reports on time','Attend bi-weekly coaching sessions','Complete required training modules','Improve client satisfaction rating']);
        $db->prepare("INSERT INTO pip_plans (id,staff_id,initiated_by,reason,objectives,start_date,end_date,status) VALUES (?,?,?,?,?,?,?,?)")
            ->execute(['pip_'.uniqid(),$s['id'],$s['supervisor_id']??'staff_gm','Below target for 2+ months. Improvement plan required.',$objectives,date('Y-m-d',strtotime('-30 days')),date('Y-m-d',strtotime('+60 days')),'active']);
        $pipAdded++;
    }
}
out("  ✓ Added $revAdded reviews, $goalAdded goals, $pipAdded PIPs", 'ok');

// ═════════════════════════════════════════
// 14. AUDIT LOG
// ═════════════════════════════════════════
out("\n── 14. Audit Log ──", 'info');
$auditActions = [
    ['login','User logged in successfully'],['submit_eod','Submitted daily EOD report'],
    ['submit_marketing','Submitted marketing sheet'],['submit_leave','Submitted leave request'],
    ['approve_leave','Approved leave request'],['reject_leave','Rejected leave request'],
    ['submit_collection','Submitted collection report'],['view_report','Viewed team report'],
    ['update_profile','Updated profile information'],['create_announcement','Created new announcement'],
    ['submit_installation','Logged new tracker installation'],['submit_tech_eod','Submitted technician EOD'],
    ['submit_monitoring_eod','Submitted monitoring EOD'],['submit_tracking_sales','Submitted tracking sales EOD'],
    ['view_dashboard','Viewed dashboard overview'],['export_report','Exported report to CSV'],
    ['set_reminder','Created payment reminder'],['view_collection','Viewed collection details'],
];
$auditAdded = 0;
$currentAudit = $db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
$auditNeeded = max(0, 800 - $currentAudit);
for ($i = 0; $i < $auditNeeded; $i++) {
    $s = $allStaff[array_rand($allStaff)];
    $a = $auditActions[array_rand($auditActions)];
    $ts = date('Y-m-d H:i:s', strtotime("-".rand(0,90)." days ".rand(7,18).":".rand(0,59).":".rand(0,59)));
    $db->prepare("INSERT INTO audit_log (timestamp,action,details,ip,user_agent,staff_id,staff_name,email) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$ts,$a[0],$a[1],'192.168.1.'.rand(1,254),'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',$s['id'],$s['full_name'],$s['email']]);
    $auditAdded++;
}
out("  ✓ Added $auditAdded audit entries (total " . $db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn() . ")", 'ok');

// ═════════════════════════════════════════
// DONE
// ═════════════════════════════════════════
$db->exec("SET FOREIGN_KEY_CHECKS = 1");

out("\n═══════════════════════════════════════════", 'ok');
out("  ✓ ALL DATA SEEDED SUCCESSFULLY!", 'ok');
out("═══════════════════════════════════════════\n", 'ok');

// Summary
$tables = ['staff','branches','leaves','eod_reports','eod_pipeline','marketing_sheets','marketing_entries','collection_reports','collection_entries','payment_reminders','installations','technician_eod_reports','technician_eod_entries','monitoring_eod_reports','tracking_sales_reports','tracking_sales_entries','announcements','review_cycles','performance_reviews','review_kpis','goals','pip_plans','audit_log'];
out("── Final Database Counts ──", 'info');
foreach ($tables as $t) {
    $c = $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    echo "  $t: $c\n";
}

out("\n── Login Credentials (password: Pass@1234) ──", 'warn');
out("  Admin:           sysadmin@onepaycredit.co.ke     (sees everything)", 'info');
out("  GM:              nazir@onepaycredit.co.ke         (all teams, approvals)", 'info');
out("  Ops Manager:     kevine@onepaycredit.co.ke        (team collections, ops)", 'info');
out("  HR Manager:      accounts@onepaycredit.co.ke      (leaves, reviews, PIPs)", 'info');
out("  Sales Manager:   n.akinyi@onepaycredit.co.ke      (team reports, branches)", 'info');
out("  Supervisor:      hannah@onepaycredit.co.ke        (team EOD, marketing)", 'info');
out("  Sales Officer:   james@onepaycredit.co.ke         (EOD, marketing sheet)", 'info');
out("  Collections:     melvin@onepaycredit.co.ke        (daily collection, reminders)", 'info');
out("  Technician:      kevin@onepaycredit.co.ke         (installations, tech EOD)", 'info');
out("  Monitoring:      alice@onepaycredit.co.ke         (monitoring EOD)", 'info');
out("  Tracking Sales:  anthony@onepaycredit.co.ke       (tracking sales EOD)", 'info');
out("  Branch Manager:  dennis@onepaycredit.co.ke        (branch overview)", 'info');

if (!$isCli) {
    echo "</pre><a href='login.php' class='btn'>→ Go to Login</a></body></html>";
}
