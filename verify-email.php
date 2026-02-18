<?php
require_once 'config.php';

// Must have pending verification
if (!isset($_SESSION['staff_pending_id'])) {
    header('Location: login.php');
    exit;
}

// Already verified
if (isStaffLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$staffId = $_SESSION['staff_pending_id'];
$staffEmail = $_SESSION['staff_pending_email'] ?? '';
$staffName = $_SESSION['staff_pending_name'] ?? '';
$error = '';
$resent = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'verify') {
        $code = trim($_POST['code'] ?? '');
        if (strlen($code) !== 6) {
            $error = 'Please enter the 6-digit verification code.';
        } elseif (verifyCode($staffId, $code)) {
            // Fully authenticate — regenerate session ID to prevent fixation
            session_regenerate_id(true);
            $_SESSION['staff_verified'] = true;
            $_SESSION['staff_id'] = $staffId;
            $_SESSION['staff_name'] = $staffName;
            $_SESSION['staff_login_time'] = time();
            $_SESSION['staff_last_activity'] = time();
            unset($_SESSION['staff_pending_id'], $_SESSION['staff_pending_email'], $_SESSION['staff_pending_name']);
            auditLog('email_verified', 'OTP verified, full login complete', ['email' => $staffEmail]);
            header('Location: dashboard.php');
            exit;
        } else {
            $error = 'Invalid or expired verification code. Please try again or resend.';
            auditLog('otp_failed', 'Invalid OTP attempt', ['email' => $staffEmail]);
        }
    } elseif ($action === 'resend') {
        $staff = findStaffById($staffId);
        if ($staff) {
            $code = generateVerificationCode($staffId);
            sendVerificationEmail($staff, $code);
            $resent = true;
        }
    }
}

// Mask email for display
$emailParts = explode('@', $staffEmail);
$maskedEmail = substr($emailParts[0], 0, 2) . '***@' . ($emailParts[1] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Email | OnePay Insurance Brokers</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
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
            padding: 1rem;
        }
        @keyframes gradientShift {
            0%, 100% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
        }
        .verify-container {
            background: white;
            border-radius: 20px;
            padding: 3rem;
            width: 100%;
            max-width: 440px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            position: relative;
            overflow: hidden;
            text-align: center;
        }
        .verify-container::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 4px;
            background: linear-gradient(90deg, #0a3d8c, #d95b26, #0a3d8c);
        }
        .icon-circle {
            width: 80px; height: 80px;
            background: linear-gradient(135deg, #eff6ff, #dbeafe);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1.5rem;
        }
        .icon-circle i {
            font-size: 2rem;
            color: #0a3d8c;
        }
        h1 {
            font-size: 1.4rem;
            color: #1a1a2e;
            margin-bottom: 0.5rem;
        }
        .subtitle {
            color: #666;
            font-size: 0.9rem;
            margin-bottom: 2rem;
            line-height: 1.6;
        }
        .subtitle strong { color: #333; }
        .code-inputs {
            display: flex;
            gap: 8px;
            justify-content: center;
            margin-bottom: 1.5rem;
        }
        .code-inputs input {
            width: 48px; height: 56px;
            text-align: center;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 1.4rem;
            font-weight: 700;
            font-family: 'Inter', monospace;
            outline: none;
            transition: all 0.2s;
            color: #0a3d8c;
        }
        .code-inputs input:focus {
            border-color: #0a3d8c;
            box-shadow: 0 0 0 4px rgba(10, 61, 140, 0.1);
        }
        .code-inputs input.filled {
            border-color: #0a3d8c;
            background: #f0f4ff;
        }
        .error-msg {
            background: #fef2f2;
            color: #dc2626;
            padding: 10px 14px;
            border-radius: 8px;
            font-size: 0.85rem;
            margin-bottom: 1rem;
            border: 1px solid #fecaca;
        }
        .success-msg {
            background: #f0fdf4;
            color: #16a34a;
            padding: 10px 14px;
            border-radius: 8px;
            font-size: 0.85rem;
            margin-bottom: 1rem;
            border: 1px solid #bbf7d0;
        }
        .btn-verify {
            width: 100%;
            padding: 14px;
            background: linear-gradient(135deg, #0a3d8c, #072d66);
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 1rem;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .btn-verify:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(10, 61, 140, 0.35);
        }
        .resend-section {
            margin-top: 1.5rem;
            padding-top: 1.5rem;
            border-top: 1px solid #f0f0f0;
        }
        .resend-section p {
            color: #888;
            font-size: 0.82rem;
            margin-bottom: 0.5rem;
        }
        .btn-resend {
            background: none;
            border: 2px solid #e5e7eb;
            border-radius: 8px;
            padding: 8px 20px;
            font-size: 0.85rem;
            font-weight: 600;
            color: #0a3d8c;
            cursor: pointer;
            font-family: inherit;
            transition: all 0.2s;
        }
        .btn-resend:hover {
            border-color: #0a3d8c;
            background: #f0f4ff;
        }
        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #666;
            text-decoration: none;
            font-size: 0.82rem;
            margin-top: 1rem;
        }
        .back-link:hover { color: #0a3d8c; }
        .timer {
            color: #999;
            font-size: 0.8rem;
            margin-top: 0.5rem;
        }
        /* Hidden real input for form submission */
        .hidden-code { position: absolute; opacity: 0; pointer-events: none; }

        @media (max-width: 480px) {
            .verify-container { padding: 2rem 1.5rem; }
            .code-inputs input { width: 42px; height: 48px; font-size: 1.2rem; }
        }
    </style>
</head>
<body>
    <div class="verify-container">
        <div class="icon-circle">
            <i class="fas fa-envelope-circle-check"></i>
        </div>
        <h1>Verify Your Identity</h1>
        <?php if (!empty($_SESSION['email_sent']) && $_SESSION['email_sent'] === true): ?>
        <p class="subtitle">
            We sent a 6-digit verification code to<br>
            <strong><?= htmlspecialchars($maskedEmail) ?></strong>
        </p>
        <?php else: ?>
        <?php if (!empty($_SESSION['smtp_not_configured'])): ?>
        <p class="subtitle">
            Email delivery is not configured.<br>
            <span style="font-size:0.8rem; color: #dc2626;"><i class="fas fa-exclamation-triangle"></i> Please contact your system administrator to configure SMTP email settings.</span>
        </p>
        <div style="background: #fef2f2; border: 2px solid #fca5a5; border-radius: 12px; padding: 16px; margin-bottom: 1.25rem;">
            <div style="font-size: 0.85rem; color: #991b1b; font-weight: 600;"><i class="fas fa-shield-halved"></i> Verification codes cannot be sent until SMTP is configured.</div>
            <div style="font-size: 0.75rem; color: #b91c1c; margin-top: 8px;">Admin: configure <strong>smtp-config.php</strong> with your email provider credentials.</div>
        </div>
        <?php else: ?>
        <p class="subtitle">
            Enter the verification code below to continue.<br>
            <span style="font-size:0.8rem; color: #d97706;"><i class="fas fa-info-circle"></i> There was a problem sending the verification email. Try again or contact admin.</span>
        </p>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error-msg"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($resent): ?>
            <?php if (!empty($_SESSION['email_sent']) && $_SESSION['email_sent'] === true): ?>
            <div class="success-msg"><i class="fas fa-check-circle"></i> A new code has been sent to your email.</div>
            <?php else: ?>
            <div style="background: #fef2f2; color: #991b1b; padding: 10px 14px; border-radius: 8px; font-size: 0.85rem; margin-bottom: 1rem; border: 1px solid #fca5a5;"><i class="fas fa-exclamation-triangle"></i> Could not send verification code. Please contact your administrator.</div>
            <?php endif; ?>
        <?php endif; ?>

        <form method="POST" action="" id="verifyForm">
            <input type="hidden" name="action" value="verify">
            <?= csrfTokenField() ?>
            <input type="hidden" name="code" id="codeHidden" value="">

            <div class="code-inputs">
                <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]" class="code-digit" data-index="0" autofocus>
                <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]" class="code-digit" data-index="1">
                <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]" class="code-digit" data-index="2">
                <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]" class="code-digit" data-index="3">
                <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]" class="code-digit" data-index="4">
                <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]" class="code-digit" data-index="5">
            </div>

            <button type="submit" class="btn-verify">
                <i class="fas fa-check-circle"></i> Verify & Continue
            </button>
        </form>

        <div class="resend-section">
            <p>Didn't receive the code?</p>
            <form method="POST" action="" style="display:inline">
                <input type="hidden" name="action" value="resend">
                <?= csrfTokenField() ?>
                <button type="submit" class="btn-resend">
                    <i class="fas fa-rotate-right"></i> Resend Code
                </button>
            </form>
            <p class="timer">Code expires in 15 minutes</p>
        </div>

        <a href="logout.php" class="back-link">
            <i class="fas fa-arrow-left"></i> Back to Login
        </a>
    </div>

    <script>
        const digits = document.querySelectorAll('.code-digit');
        const hiddenCode = document.getElementById('codeHidden');

        function updateHidden() {
            let code = '';
            digits.forEach(d => code += d.value);
            hiddenCode.value = code;
        }

        digits.forEach((input, idx) => {
            input.addEventListener('input', function(e) {
                this.value = this.value.replace(/[^0-9]/g, '');
                if (this.value && idx < 5) digits[idx + 1].focus();
                this.classList.toggle('filled', this.value !== '');
                updateHidden();
                // Auto-submit when all filled
                if (hiddenCode.value.length === 6) {
                    setTimeout(() => document.getElementById('verifyForm').submit(), 200);
                }
            });
            input.addEventListener('keydown', function(e) {
                if (e.key === 'Backspace' && !this.value && idx > 0) {
                    digits[idx - 1].focus();
                    digits[idx - 1].value = '';
                    digits[idx - 1].classList.remove('filled');
                }
            });
            // Handle paste
            input.addEventListener('paste', function(e) {
                e.preventDefault();
                const text = (e.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
                text.split('').forEach((ch, i) => {
                    if (digits[i]) {
                        digits[i].value = ch;
                        digits[i].classList.add('filled');
                    }
                });
                if (text.length > 0) digits[Math.min(text.length, 5)].focus();
                updateHidden();
                if (text.length === 6) {
                    setTimeout(() => document.getElementById('verifyForm').submit(), 200);
                }
            });
        });
    </script>
</body>
</html>
