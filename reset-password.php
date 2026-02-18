<?php
require_once 'config.php';

$msg = '';
$error = '';
$token = $_GET['token'] ?? $_POST['token'] ?? '';
$validEmail = null;

if ($token) {
    $validEmail = validateResetToken($token);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $token) {
    verifyCsrfToken();
    if (!$validEmail) {
        $error = 'Invalid or expired reset link. Please request a new one.';
    } else {
        $newPw = $_POST['new_password'] ?? '';
        $confirmPw = $_POST['confirm_password'] ?? '';
        if (strlen($newPw) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif (!preg_match('/[A-Z]/', $newPw)) {
            $error = 'Password must contain at least one uppercase letter.';
        } elseif (!preg_match('/[0-9]/', $newPw)) {
            $error = 'Password must contain at least one number.';
        } elseif ($newPw !== $confirmPw) {
            $error = 'Passwords do not match.';
        } else {
            $allStaff = getStaff();
            foreach ($allStaff as &$s) {
                if (strtolower($s['email']) === strtolower($validEmail)) {
                    $s['password_hash'] = password_hash($newPw, PASSWORD_DEFAULT);
                    break;
                }
            }
            unset($s);
            saveStaff($allStaff);
            consumeResetToken($token);
            $msg = 'Password reset successfully! You can now log in.';
            $validEmail = null; // Hide form
            auditLog('password_reset', 'Password reset via email link', ['email' => $validEmail]);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password | OnePay Insurance Brokers</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', sans-serif; min-height: 100vh;
            display: flex; align-items: center; justify-content: center;
            background: linear-gradient(135deg, #0a3d8c 0%, #072d66 50%, #0a3d8c 100%);
            background-size: 400% 400%; animation: gradientShift 8s ease infinite; padding: 1rem;
        }
        @keyframes gradientShift {
            0%, 100% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
        }
        .container {
            background: white; border-radius: 20px; padding: 3rem;
            width: 100%; max-width: 440px; box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            position: relative; overflow: hidden;
        }
        .container::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, #0a3d8c, #d95b26, #0a3d8c); }
        .logo { text-align: center; margin-bottom: 2rem; }
        .logo .icon-wrap { width: 70px; height: 70px; background: linear-gradient(135deg, #0a3d8c, #072d66); border-radius: 16px; display: flex; align-items: center; justify-content: center; margin: 0 auto 1rem; }
        .logo .icon-wrap i { font-size: 1.8rem; color: white; }
        .logo h1 { font-size: 1.5rem; color: #1a1a2e; }
        .logo p { color: #666; font-size: 0.9rem; margin-top: 0.25rem; }
        .form-group { margin-bottom: 1.25rem; }
        .form-group label { display: block; font-size: 0.85rem; font-weight: 600; color: #333; margin-bottom: 0.5rem; }
        .input-wrapper { position: relative; }
        .input-wrapper i.field-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #999; }
        .form-group input { width: 100%; padding: 13px 14px 13px 42px; border: 2px solid #e5e7eb; border-radius: 10px; font-size: 0.95rem; font-family: inherit; outline: none; transition: all 0.3s; }
        .form-group input:focus { border-color: #0a3d8c; box-shadow: 0 0 0 4px rgba(10,61,140,0.1); }
        .btn { width: 100%; padding: 14px; background: linear-gradient(135deg, #0a3d8c, #072d66); color: white; border: none; border-radius: 10px; font-size: 1rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; font-family: inherit; transition: all 0.3s; }
        .btn:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(10,61,140,0.35); }
        .msg { padding: 12px 14px; border-radius: 8px; font-size: 0.85rem; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px; }
        .msg.success { background: #f0fdf4; color: #16a34a; border: 1px solid #bbf7d0; }
        .msg.error { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
        .links { text-align: center; margin-top: 1.5rem; }
        .links a { color: #0a3d8c; text-decoration: none; font-size: 0.85rem; font-weight: 500; display: inline-flex; align-items: center; gap: 6px; }
        .links a:hover { text-decoration: underline; }
        .pw-requirements { background: #f8f9fa; border-radius: 8px; padding: 12px; margin-bottom: 1rem; font-size: 0.78rem; color: #666; }
        .pw-requirements li { margin: 4px 0; }
    </style>
</head>
<body>
    <div class="container">
        <div class="logo">
            <div class="icon-wrap"><i class="fas fa-lock-open"></i></div>
            <h1>Reset Password</h1>
            <p>OnePay Insurance Brokers</p>
        </div>

        <?php if ($msg): ?>
            <div class="msg success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($msg) ?></div>
            <div class="links"><a href="login.php"><i class="fas fa-arrow-right-to-bracket"></i> Go to Login</a></div>
        <?php elseif (!$token || !$validEmail): ?>
            <div class="msg error"><i class="fas fa-exclamation-circle"></i> Invalid or expired reset link. Please request a new one.</div>
            <div class="links"><a href="forgot-password.php"><i class="fas fa-key"></i> Request New Reset Link</a></div>
        <?php else: ?>
            <?php if ($error): ?>
                <div class="msg error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <div class="pw-requirements">
                <strong>Password requirements:</strong>
                <ul>
                    <li>At least 8 characters</li>
                    <li>At least one uppercase letter</li>
                    <li>At least one number</li>
                </ul>
            </div>
            <form method="POST">
                <?= csrfTokenField() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                <div class="form-group">
                    <label>New Password</label>
                    <div class="input-wrapper">
                        <i class="fas fa-lock field-icon"></i>
                        <input type="password" name="new_password" required minlength="8" placeholder="Enter new password">
                    </div>
                </div>
                <div class="form-group">
                    <label>Confirm Password</label>
                    <div class="input-wrapper">
                        <i class="fas fa-lock field-icon"></i>
                        <input type="password" name="confirm_password" required placeholder="Confirm new password">
                    </div>
                </div>
                <button type="submit" class="btn"><i class="fas fa-check"></i> Reset Password</button>
            </form>
            <div class="links"><a href="login.php"><i class="fas fa-arrow-left"></i> Back to Login</a></div>
        <?php endif; ?>
    </div>
</body>
</html>
