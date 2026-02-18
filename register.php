<?php
require_once 'config.php';

// Already logged in
if (isStaffLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$success = '';
$formData = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF check – if session was lost (e.g. user navigated away), show a
    // friendly error and re-render the form instead of a hard die().
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (empty($csrfToken) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrfToken)) {
        $error = 'Your session expired. Please fill in the form again and submit.';
        // Regenerate token for the re-rendered form
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    if (!$error) $formData = [
        'full_name' => trim($_POST['full_name'] ?? ''),
        'email' => strtolower(trim($_POST['email'] ?? '')),
        'phone' => trim($_POST['phone'] ?? ''),
        'id_number' => trim($_POST['id_number'] ?? ''),
        'gender' => trim($_POST['gender'] ?? ''),
        'branch' => trim($_POST['branch'] ?? ''),
        'department' => trim($_POST['department'] ?? ''),
        'position' => trim($_POST['position'] ?? ''),
        'date_joined' => trim($_POST['date_joined'] ?? ''),
        'password' => $_POST['password'] ?? '',
        'confirm_password' => $_POST['confirm_password'] ?? '',
    ];

    // Validate
    if (!$error && empty($formData['full_name'])) {
        $error = 'Please enter your full name.';
    } elseif (strlen($formData['full_name']) < 2) {
        $error = 'Full name must be at least 2 characters.';
    } elseif (empty($formData['email'])) {
        $error = 'Please enter your work email.';
    } elseif (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (!preg_match('/@(onepaycredit\.co\.ke|onepayib\.co\.ke|onepayts\.co\.ke)$/i', $formData['email'])) {
        $error = 'Please use your company email (@onepaycredit.co.ke, @onepayib.co.ke or @onepayts.co.ke).';
    } elseif (findStaffByEmail($formData['email'])) {
        $error = 'An account with this email already exists. Please log in instead.';
    } elseif (empty($formData['phone'])) {
        $error = 'Please enter your phone number.';
    } elseif (empty($formData['id_number'])) {
        $error = 'Please enter your ID / Passport number.';
    } elseif (empty($formData['gender'])) {
        $error = 'Please select your gender.';
    } elseif (empty($formData['branch'])) {
        $error = 'Please select your branch.';
    } elseif (empty($formData['department'])) {
        $error = 'Please select your department.';
    } elseif (empty($formData['position'])) {
        $error = 'Please enter your job title / position.';
    } elseif (empty($formData['password'])) {
        $error = 'Please create a password.';
    } elseif (strlen($formData['password']) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif (!preg_match('/[A-Z]/', $formData['password'])) {
        $error = 'Password must contain at least one uppercase letter.';
    } elseif (!preg_match('/[0-9]/', $formData['password'])) {
        $error = 'Password must contain at least one number.';
    } elseif ($formData['password'] !== $formData['confirm_password']) {
        $error = 'Passwords do not match.';
    } else {
        // Find a default supervisor (first available manager-level user)
        $managers = array_filter(getActiveStaff(), function($s) {
            return isManagementRole($s['role']);
        });
        $defaultSupervisor = !empty($managers) ? array_values($managers)[0]['id'] : null;

        $allStaff = getStaff();
        $allStaff[] = [
            'id' => uniqid('staff_', true),
            'full_name' => $formData['full_name'],
            'email' => $formData['email'],
            'phone' => $formData['phone'],
            'id_number' => $formData['id_number'],
            'gender' => $formData['gender'],
            'branch' => $formData['branch'],
            'department' => $formData['department'],
            'position' => $formData['position'],
            'date_joined' => $formData['date_joined'] ?: date('Y-m-d'),
            'role' => 'staff',
            'supervisor_id' => $defaultSupervisor,
            'password_hash' => password_hash($formData['password'], PASSWORD_DEFAULT),
            'email_verified' => false,
            'verification_code' => null,
            'verification_expiry' => null,
            'registered_at' => date('Y-m-d H:i:s'),
            'status' => 'active',
        ];
        saveStaff($allStaff);

        $success = 'Account created successfully! You can now log in with your email and password.';
        $formData = []; // Clear form
    }
}

$departments = [
    'Management', 'Operations', 'Human Resources', 'Sales',
    'Claims', 'Underwriting', 'Finance', 'IT',
    'Customer Service', 'Marketing', 'Admin', 'Compliance',
];
$branches = getBranches();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Staff Account | OnePay Insurance Brokers</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #0a3d8c 0%, #072d66 50%, #0a3d8c 100%);
            background-size: 400% 400%;
            animation: gradientShift 8s ease infinite;
            padding: 1.5rem;
        }
        @keyframes gradientShift {
            0%, 100% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
        }
        .register-container {
            background: white;
            border-radius: 20px;
            padding: 2.5rem;
            width: 100%;
            max-width: 560px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            position: relative;
            overflow: hidden;
        }
        .register-container::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 4px;
            background: linear-gradient(90deg, #0a3d8c, #d95b26, #0a3d8c);
        }
        .reg-logo {
            text-align: center;
            margin-bottom: 1.75rem;
        }
        .reg-logo .icon-wrap {
            width: 64px; height: 64px;
            background: linear-gradient(135deg, #0a3d8c, #072d66);
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 0.75rem;
        }
        .reg-logo .icon-wrap i { font-size: 1.5rem; color: white; }
        .reg-logo h1 { font-size: 1.4rem; color: #1a1a2e; font-weight: 700; }
        .reg-logo p { color: #666; font-size: 0.85rem; margin-top: 0.25rem; }
        .badge-hr {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(217,91,38,0.1);
            color: #d95b26;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.72rem;
            font-weight: 600;
            margin-top: 0.5rem;
        }

        /* Progress Steps */
        .steps {
            display: flex;
            justify-content: center;
            gap: 0.5rem;
            margin-bottom: 1.75rem;
        }
        .step {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.72rem;
            font-weight: 600;
            color: #999;
            padding: 6px 14px;
            border-radius: 20px;
            background: #f5f5f5;
            transition: all 0.3s;
        }
        .step.active { background: rgba(10,61,140,0.08); color: #0a3d8c; }
        .step.done { background: rgba(16,185,129,0.08); color: #059669; }
        .step i { font-size: 0.7rem; }

        /* Section Headings */
        .section-label {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #0a3d8c;
            font-weight: 700;
            margin-bottom: 1rem;
            margin-top: 0.5rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .section-label::after {
            content: '';
            flex: 1;
            height: 1px;
            background: #e5e7eb;
        }

        /* Form */
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }
        .form-group {
            margin-bottom: 1rem;
        }
        .form-group.full {
            grid-column: 1 / -1;
        }
        .form-group label {
            display: block;
            font-size: 0.8rem;
            font-weight: 600;
            color: #333;
            margin-bottom: 0.4rem;
        }
        .form-group label .req {
            color: #dc2626;
            margin-left: 2px;
        }
        .input-wrapper {
            position: relative;
        }
        .input-wrapper i.field-icon {
            position: absolute;
            left: 13px;
            top: 50%;
            transform: translateY(-50%);
            color: #999;
            font-size: 0.82rem;
        }
        .form-group input,
        .form-group select {
            width: 100%;
            padding: 11px 13px 11px 40px;
            border: 2px solid #e5e7eb;
            border-radius: 10px;
            font-size: 0.9rem;
            font-family: inherit;
            transition: all 0.3s ease;
            outline: none;
            background: white;
            color: #333;
        }
        .form-group select {
            padding-left: 40px;
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' fill='%23999' viewBox='0 0 16 16'%3E%3Cpath d='M1.646 4.646a.5.5 0 0 1 .708 0L8 10.293l5.646-5.647a.5.5 0 0 1 .708.708l-6 6a.5.5 0 0 1-.708 0l-6-6a.5.5 0 0 1 0-.708z'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 14px center;
            cursor: pointer;
        }
        .form-group input:focus,
        .form-group select:focus {
            border-color: #0a3d8c;
            box-shadow: 0 0 0 4px rgba(10,61,140,0.08);
        }
        .form-group input.error-field,
        .form-group select.error-field {
            border-color: #dc2626;
        }

        /* Password strength */
        .pw-strength {
            margin-top: 6px;
            display: flex;
            gap: 4px;
            align-items: center;
        }
        .pw-bar {
            flex: 1;
            height: 4px;
            border-radius: 2px;
            background: #e5e7eb;
            transition: background 0.3s;
        }
        .pw-bar.weak { background: #ef4444; }
        .pw-bar.medium { background: #f59e0b; }
        .pw-bar.strong { background: #10b981; }
        .pw-label {
            font-size: 0.68rem;
            font-weight: 600;
            margin-left: 6px;
            min-width: 50px;
        }
        .pw-label.weak { color: #ef4444; }
        .pw-label.medium { color: #f59e0b; }
        .pw-label.strong { color: #10b981; }

        .password-toggle {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #999;
            cursor: pointer;
            font-size: 0.82rem;
            background: none;
            border: none;
            padding: 0;
        }

        .error-msg {
            background: #fef2f2;
            color: #dc2626;
            padding: 10px 14px;
            border-radius: 8px;
            font-size: 0.82rem;
            margin-bottom: 1rem;
            border: 1px solid #fecaca;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .success-msg {
            background: #f0fdf4;
            color: #16a34a;
            padding: 14px;
            border-radius: 10px;
            font-size: 0.85rem;
            margin-bottom: 1rem;
            border: 1px solid #bbf7d0;
            display: flex;
            align-items: center;
            gap: 10px;
            line-height: 1.4;
        }
        .success-msg i { font-size: 1.2rem; flex-shrink: 0; }

        .btn-register {
            width: 100%;
            padding: 13px;
            background: linear-gradient(135deg, #0a3d8c, #072d66);
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 0.95rem;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 0.5rem;
        }
        .btn-register:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(10,61,140,0.35);
        }
        .btn-register:active { transform: translateY(0); }

        .links {
            text-align: center;
            margin-top: 1.25rem;
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }
        .links a {
            color: #0a3d8c;
            text-decoration: none;
            font-size: 0.82rem;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .links a:hover { text-decoration: underline; }
        .links .divider {
            color: #ccc;
            font-size: 0.75rem;
        }

        .pw-requirements {
            margin-top: 8px;
            font-size: 0.7rem;
            color: #888;
            line-height: 1.6;
        }
        .pw-requirements span {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-right: 10px;
        }
        .pw-requirements span.met { color: #10b981; }
        .pw-requirements span i { font-size: 0.6rem; }

        @media (max-width: 540px) {
            .register-container { padding: 2rem 1.25rem; }
            .form-row { grid-template-columns: 1fr; }
            .steps { flex-wrap: wrap; justify-content: center; }
            .reg-logo h1 { font-size: 1.2rem; }
        }
    </style>
</head>
<body>
    <div class="register-container">
        <div class="reg-logo">
            <div class="icon-wrap">
                <i class="fas fa-user-plus"></i>
            </div>
            <h1>Create Staff Account</h1>
            <p>OnePay Insurance Brokers</p>
            <div class="badge-hr"><i class="fas fa-building-user"></i> HR Portal</div>
        </div>

        <!-- Steps Indicator -->
        <div class="steps">
            <div class="step active" id="step1"><i class="fas fa-user"></i> Personal</div>
            <div class="step" id="step2"><i class="fas fa-briefcase"></i> Work</div>
            <div class="step" id="step3"><i class="fas fa-lock"></i> Security</div>
        </div>

        <?php if ($success): ?>
            <div class="success-msg">
                <i class="fas fa-check-circle"></i>
                <div>
                    <strong><?= htmlspecialchars($success) ?></strong>
                    <br><a href="login.php" style="color: #059669; font-weight: 600; margin-top: 4px; display: inline-block;">Go to Login &rarr;</a>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error-msg">
                <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="" id="regForm" novalidate>
            <?= csrfTokenField() ?>
            <!-- SECTION 1: Personal Info -->
            <div class="form-section" id="section1">
                <div class="section-label"><i class="fas fa-user"></i> Personal Information</div>
                <div class="form-row">
                    <div class="form-group full">
                        <label>Full Name <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-id-card field-icon"></i>
                            <input type="text" name="full_name" placeholder="e.g. Jane Wanjiku Mwangi" required value="<?= htmlspecialchars($formData['full_name'] ?? '') ?>">
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Work Email <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-envelope field-icon"></i>
                            <input type="email" name="email" placeholder="you@onepayib.co.ke" required value="<?= htmlspecialchars($formData['email'] ?? '') ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Phone Number <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-phone field-icon"></i>
                            <input type="tel" name="phone" placeholder="0712 345 678" required value="<?= htmlspecialchars($formData['phone'] ?? '') ?>">
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>ID / Passport Number <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-fingerprint field-icon"></i>
                            <input type="text" name="id_number" placeholder="e.g. 12345678" required value="<?= htmlspecialchars($formData['id_number'] ?? '') ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Gender <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-venus-mars field-icon"></i>
                            <select name="gender" required>
                                <option value="">Select gender</option>
                                <option value="male" <?= ($formData['gender'] ?? '') === 'male' ? 'selected' : '' ?>>Male</option>
                                <option value="female" <?= ($formData['gender'] ?? '') === 'female' ? 'selected' : '' ?>>Female</option>
                                <option value="other" <?= ($formData['gender'] ?? '') === 'other' ? 'selected' : '' ?>>Other</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- SECTION 2: Work Info -->
            <div class="form-section" id="section2" style="display: none;">
                <div class="section-label"><i class="fas fa-briefcase"></i> Work Information</div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Branch <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-map-marker-alt field-icon"></i>
                            <select name="branch" required>
                                <option value="">Select branch</option>
                                <?php foreach ($branches as $br): ?>
                                <option value="<?= htmlspecialchars($br['id']) ?>" <?= ($formData['branch'] ?? '') === $br['id'] ? 'selected' : '' ?>><?= htmlspecialchars($br['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Department <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-building field-icon"></i>
                            <select name="department" required>
                                <option value="">Select department</option>
                                <?php foreach ($departments as $dept): ?>
                                <option value="<?= $dept ?>" <?= ($formData['department'] ?? '') === $dept ? 'selected' : '' ?>><?= $dept ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Job Title / Position <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-user-tie field-icon"></i>
                            <input type="text" name="position" placeholder="e.g. Insurance Agent" required value="<?= htmlspecialchars($formData['position'] ?? '') ?>">
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group full">
                        <label>Date Joined</label>
                        <div class="input-wrapper">
                            <i class="fas fa-calendar field-icon"></i>
                            <input type="date" name="date_joined" value="<?= htmlspecialchars($formData['date_joined'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- SECTION 3: Password -->
            <div class="form-section" id="section3" style="display: none;">
                <div class="section-label"><i class="fas fa-shield-halved"></i> Create Password</div>
                <div class="form-row">
                    <div class="form-group full">
                        <label>Password <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-lock field-icon"></i>
                            <input type="password" name="password" id="password" placeholder="Min 8 chars, 1 uppercase, 1 number" required>
                            <button type="button" class="password-toggle" onclick="togglePw('password','togIcon1')">
                                <i class="fas fa-eye" id="togIcon1"></i>
                            </button>
                        </div>
                        <div class="pw-strength" id="pwStrength" style="display:none">
                            <div class="pw-bar" id="bar1"></div>
                            <div class="pw-bar" id="bar2"></div>
                            <div class="pw-bar" id="bar3"></div>
                            <span class="pw-label" id="pwLabel"></span>
                        </div>
                        <div class="pw-requirements" id="pwReqs">
                            <span id="req8"><i class="fas fa-circle"></i> 8+ chars</span>
                            <span id="reqUpper"><i class="fas fa-circle"></i> Uppercase</span>
                            <span id="reqNum"><i class="fas fa-circle"></i> Number</span>
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group full">
                        <label>Confirm Password <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-lock field-icon"></i>
                            <input type="password" name="confirm_password" id="confirm_password" placeholder="Re-enter your password" required>
                            <button type="button" class="password-toggle" onclick="togglePw('confirm_password','togIcon2')">
                                <i class="fas fa-eye" id="togIcon2"></i>
                            </button>
                        </div>
                        <div id="matchMsg" style="font-size:0.72rem; margin-top:6px; font-weight:600;"></div>
                    </div>
                </div>
            </div>

            <!-- Navigation Buttons -->
            <div style="display: flex; gap: 0.75rem; margin-top: 1rem;">
                <button type="button" id="btnPrev" class="btn-register" style="background: #e5e7eb; color: #333; display: none;" onclick="prevStep()">
                    <i class="fas fa-arrow-left"></i> Back
                </button>
                <button type="button" id="btnNext" class="btn-register" onclick="nextStep()">
                    Continue <i class="fas fa-arrow-right"></i>
                </button>
                <button type="submit" id="btnSubmit" class="btn-register" style="display: none;">
                    <i class="fas fa-user-check"></i> Create Account
                </button>
            </div>
        </form>

        <div class="links">
            <a href="login.php"><i class="fas fa-arrow-right-to-bracket"></i> Already have an account? Sign In</a>
        </div>
    </div>

    <script>
        let currentStep = 1;
        const totalSteps = 3;

        function showStep(n) {
            for (let i = 1; i <= totalSteps; i++) {
                document.getElementById('section' + i).style.display = i === n ? 'block' : 'none';
                const el = document.getElementById('step' + i);
                el.classList.remove('active', 'done');
                if (i < n) el.classList.add('done');
                if (i === n) el.classList.add('active');
            }
            document.getElementById('btnPrev').style.display = n > 1 ? 'flex' : 'none';
            document.getElementById('btnNext').style.display = n < totalSteps ? 'flex' : 'none';
            document.getElementById('btnSubmit').style.display = n === totalSteps ? 'flex' : 'none';
        }

        function validateStep(n) {
            const section = document.getElementById('section' + n);
            const inputs = section.querySelectorAll('input[required], select[required]');
            let valid = true;
            inputs.forEach(inp => {
                inp.classList.remove('error-field');
                if (!inp.value.trim()) {
                    inp.classList.add('error-field');
                    valid = false;
                }
                // Email check
                if (inp.type === 'email' && inp.value) {
                    if (!/^[^\s@]+@(onepaycredit\.co\.ke|onepayib\.co\.ke|onepayts\.co\.ke)$/i.test(inp.value)) {
                        inp.classList.add('error-field');
                        valid = false;
                        alert('Please use your company email (@onepaycredit.co.ke, @onepayib.co.ke or @onepayts.co.ke)');
                    }
                }
            });
            if (!valid) {
                const first = section.querySelector('.error-field');
                if (first) first.focus();
            }
            return valid;
        }

        function nextStep() {
            if (!validateStep(currentStep)) return;
            if (currentStep < totalSteps) {
                currentStep++;
                showStep(currentStep);
            }
        }

        function prevStep() {
            if (currentStep > 1) {
                currentStep--;
                showStep(currentStep);
            }
        }

        // Password visibility
        function togglePw(fieldId, iconId) {
            const inp = document.getElementById(fieldId);
            const icon = document.getElementById(iconId);
            if (inp.type === 'password') { inp.type = 'text'; icon.className = 'fas fa-eye-slash'; }
            else { inp.type = 'password'; icon.className = 'fas fa-eye'; }
        }

        // Password strength meter
        const pwInput = document.getElementById('password');
        const confirmInput = document.getElementById('confirm_password');

        pwInput.addEventListener('input', function() {
            const pw = this.value;
            const meter = document.getElementById('pwStrength');
            const bars = [document.getElementById('bar1'), document.getElementById('bar2'), document.getElementById('bar3')];
            const label = document.getElementById('pwLabel');

            if (!pw) { meter.style.display = 'none'; return; }
            meter.style.display = 'flex';

            let score = 0;
            if (pw.length >= 8) score++;
            if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++;
            if (/[0-9]/.test(pw) && /[^A-Za-z0-9]/.test(pw)) score++;

            bars.forEach((b, i) => {
                b.className = 'pw-bar';
                if (i < score) {
                    b.classList.add(score === 1 ? 'weak' : score === 2 ? 'medium' : 'strong');
                }
            });
            label.className = 'pw-label ' + (score === 1 ? 'weak' : score === 2 ? 'medium' : 'strong');
            label.textContent = score === 1 ? 'Weak' : score === 2 ? 'Medium' : 'Strong';

            // Requirements
            document.getElementById('req8').className = pw.length >= 8 ? 'met' : '';
            document.getElementById('reqUpper').className = /[A-Z]/.test(pw) ? 'met' : '';
            document.getElementById('reqNum').className = /[0-9]/.test(pw) ? 'met' : '';

            checkMatch();
        });

        confirmInput.addEventListener('input', checkMatch);

        function checkMatch() {
            const pw = pwInput.value;
            const confirm = confirmInput.value;
            const msg = document.getElementById('matchMsg');
            if (!confirm) { msg.textContent = ''; return; }
            if (pw === confirm) {
                msg.textContent = '✓ Passwords match';
                msg.style.color = '#10b981';
            } else {
                msg.textContent = '✕ Passwords do not match';
                msg.style.color = '#ef4444';
            }
        }

        // If server returned error, jump to right step
        <?php if ($error && !empty($formData)): ?>
        (function(){
            const f = <?= json_encode($formData) ?>;
            if (!f.full_name || !f.email || !f.phone || !f.id_number) { currentStep = 1; }
            else if (!f.department || !f.position) { currentStep = 2; }
            else { currentStep = 3; }
            showStep(currentStep);
        })();
        <?php endif; ?>
    </script>
</body>
</html>
