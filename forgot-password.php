<?php
require_once 'config.php';

$msg = '';
$error = '';
$sent = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $email = trim($_POST['email'] ?? '');
    if (!$email) {
        $error = 'Please enter your work email.';
    } else {
        $staff = findStaffByEmail($email);
        if ($staff) {
            $token = generateResetToken($email);
            $emailSent = sendPasswordResetEmail($staff, $token);
            if (!$emailSent) {
                // SMTP not configured - show token directly for dev
                $_SESSION['reset_token_display'] = $token;
            }
            $sent = true;
            $msg = 'If an account exists with that email, a password reset link has been sent.';
            auditLog('password_reset_requested', 'Password reset requested', ['email' => $email]);
        } else {
            // Don't reveal if email exists or not
            $sent = true;
            $msg = 'If an account exists with that email, a password reset link has been sent.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password | OnePay Insurance Brokers</title>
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
            padding: 1rem;
        }
        @keyframes gradientShift {
            0%, 100% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
        }
        .container {
            background: white;
            border-radius: 20px;
            padding: 3rem;
            width: 100%;
            max-width: 440px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            position: relative;
            overflow: hidden;
        }
        .container::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 4px;
            background: linear-gradient(90deg, #0a3d8c, #d95b26, #0a3d8c);
        }
        .logo { text-align: center; margin-bottom: 2rem; }
        .logo .icon-wrap {
            width: 70px; height: 70px;
            background: linear-gradient(135deg, #0a3d8c, #072d66);
            border-radius: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
        }
        .logo .icon-wrap i { font-size: 1.8rem; color: white; }
        .logo h1 { font-size: 1.5rem; color: #1a1a2e; font-weight: 700; }
        .logo p { color: #666; font-size: 0.9rem; margin-top: 0.25rem; }
        .form-group { margin-bottom: 1.25rem; }
        .form-group label { display: block; font-size: 0.85rem; font-weight: 600; color: #333; margin-bottom: 0.5rem; }
        .input-wrapper { position: relative; }
        .input-wrapper i.field-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #999; font-size: 0.9rem; }
        .form-group input {
            width: 100%; padding: 13px 14px 13px 42px;
            border: 2px solid #e5e7eb; border-radius: 10px;
            font-size: 0.95rem; font-family: inherit; transition: all 0.3s; outline: none;
        }
        .form-group input:focus { border-color: #0a3d8c; box-shadow: 0 0 0 4px rgba(10,61,140,0.1); }
        .btn {
            width: 100%; padding: 14px;
            background: linear-gradient(135deg, #0a3d8c, #072d66);
            color: white; border: none; border-radius: 10px;
            font-size: 1rem; font-weight: 600; cursor: pointer;
            display: flex; align-items: center; justify-content: center; gap: 8px;
            font-family: inherit; transition: all 0.3s;
        }
        .btn:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(10,61,140,0.35); }
        .msg { padding: 12px 14px; border-radius: 8px; font-size: 0.85rem; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px; }
        .msg.success { background: #f0fdf4; color: #16a34a; border: 1px solid #bbf7d0; }
        .msg.error { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
        .msg.info { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }
        .links { text-align: center; margin-top: 1.5rem; }
        .links a { color: #0a3d8c; text-decoration: none; font-size: 0.85rem; font-weight: 500; display: inline-flex; align-items: center; gap: 6px; }
        .links a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="container">
        <div class="logo">
            <div class="icon-wrap"><i class="fas fa-key"></i></div>
            <h1>Forgot Password</h1>
            <p>OnePay Insurance Brokers</p>
        </div>

        <?php if ($error): ?>
            <div class="msg error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($sent): ?>
            <div class="msg success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($msg) ?></div>
            <?php if (!empty($_SESSION['reset_token_display'])): ?>
                <div class="msg info">
                    <i class="fas fa-info-circle"></i>
                    <span>SMTP not configured. <a href="reset-password.php?token=<?= urlencode($_SESSION['reset_token_display']) ?>">Click here to reset password</a></span>
                </div>
                <?php unset($_SESSION['reset_token_display']); ?>
            <?php endif; ?>
            <div class="links">
                <a href="login.php"><i class="fas fa-arrow-left"></i> Back to Login</a>
            </div>
        <?php else: ?>
            <p style="color:#666;font-size:0.88rem;margin-bottom:1.5rem;text-align:center;">Enter your work email and we'll send you a link to reset your password.</p>
            <form method="POST">
                <?= csrfTokenField() ?>
                <div class="form-group">
                    <label for="email">Work Email</label>
                    <div class="input-wrapper">
                        <i class="fas fa-envelope field-icon"></i>
                        <input type="email" id="email" name="email" placeholder="you@onepaycredit.co.ke" required autofocus>
                    </div>
                </div>
                <button type="submit" class="btn"><i class="fas fa-paper-plane"></i> Send Reset Link</button>
            </form>
            <div class="links">
                <a href="login.php"><i class="fas fa-arrow-left"></i> Back to Login</a>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
