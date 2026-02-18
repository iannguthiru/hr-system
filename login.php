<?php
require_once 'config.php';

// Already fully logged in
if (isStaffLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$step = 'login';
$sessionExpired = isset($_SESSION['session_expired']);
if ($sessionExpired) unset($_SESSION['session_expired']);
$submittedEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';

    if ($action === 'login') {
        verifyCsrfToken();
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $submittedEmail = $email;

        if (!$email || !$password) {
            $error = 'Please enter both email and password.';
        } elseif (isAccountLocked($email)) {
            $remaining = ceil(getLockoutRemaining($email) / 60);
            $error = "Account temporarily locked due to too many failed attempts. Try again in {$remaining} minute(s).";
        } else {
            $staff = authenticateStaff($email, $password);
            if ($staff) {
                clearFailedLogins($email);
                session_regenerate_id(true);

                // DEV MODE: Skip 2FA email verification for local dev
                $devMode = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1']);
                if ($devMode) {
                    $_SESSION['staff_id'] = $staff['id'];
                    $_SESSION['staff_name'] = $staff['full_name'];
                    $_SESSION['staff_logged_in'] = true;
                    $_SESSION['staff_verified'] = true;
                    $_SESSION['staff_login_time'] = time();
                    $_SESSION['staff_last_activity'] = time();
                    auditLog('login_success', 'Staff login (dev mode, 2FA skipped)', ['email' => $email]);
                    header('Location: dashboard.php');
                    exit;
                }

                $code = generateVerificationCode($staff['id']);
                sendVerificationEmail($staff, $code);

                $_SESSION['staff_pending_id'] = $staff['id'];
                $_SESSION['staff_pending_email'] = $staff['email'];
                $_SESSION['staff_pending_name'] = $staff['full_name'];
                $_SESSION['staff_logged_in'] = true;
                $_SESSION['staff_verified'] = false;
                $_SESSION['staff_last_activity'] = time();

                auditLog('login_success', 'Staff login, pending verification', ['email' => $email]);

                header('Location: verify-email.php');
                exit;
            } else {
                recordFailedLogin($email);
                auditLog('login_failed', 'Invalid credentials', ['email' => $email]);
                if (isAccountLocked($email)) {
                    $error = 'Account temporarily locked due to too many failed attempts. Try again in 15 minutes.';
                } else {
                    $error = 'Invalid email or password.';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Login | OnePay Insurance Brokers</title>
    <link rel="preconnect" href="https://fonts.googleapis.com" crossorigin>
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #072d66;
            background-image:
                radial-gradient(ellipse at 20% 50%, rgba(10,61,140,0.6) 0%, transparent 60%),
                radial-gradient(ellipse at 80% 20%, rgba(217,91,38,0.12) 0%, transparent 50%),
                radial-gradient(ellipse at 50% 100%, rgba(10,61,140,0.4) 0%, transparent 60%);
            padding: 1rem;
        }

        /* ── Card ── */
        .login-container {
            background: white;
            border-radius: 24px;
            padding: 2.75rem 2.5rem;
            width: 100%;
            max-width: 430px;
            box-shadow:
                0 25px 60px rgba(0,0,0,0.25),
                0 0 0 1px rgba(255,255,255,0.05);
            position: relative;
            overflow: hidden;
            animation: cardEntrance 0.5s cubic-bezier(0.16, 1, 0.3, 1) both;
        }
        @keyframes cardEntrance {
            from { opacity: 0; transform: translateY(20px) scale(0.98); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        .login-container::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 4px;
            background: linear-gradient(90deg, #0a3d8c, #d95b26, #0a3d8c);
            background-size: 200% 100%;
            animation: topBarShimmer 3s ease-in-out infinite;
        }
        @keyframes topBarShimmer {
            0%, 100% { background-position: 0% 0; }
            50% { background-position: 100% 0; }
        }

        /* ── Logo & Header ── */
        .login-logo { text-align: center; margin-bottom: 1.75rem; }
        .login-logo .icon-wrap {
            width: 64px; height: 64px;
            background: linear-gradient(135deg, #0a3d8c, #072d66);
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 0.75rem;
            box-shadow: 0 4px 12px rgba(10,61,140,0.3);
        }
        .login-logo .icon-wrap i { font-size: 1.6rem; color: white; }
        .login-logo h1 { font-size: 1.4rem; color: #1a1a2e; font-weight: 700; letter-spacing: -0.02em; }
        .login-logo p { color: #6b7280; font-size: 0.85rem; margin-top: 0.2rem; }
        .badge-hr {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: rgba(217,91,38,0.08);
            color: #d95b26;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.72rem;
            font-weight: 600;
            margin-top: 0.6rem;
            letter-spacing: 0.02em;
        }

        /* ── Alerts ── */
        .alert {
            padding: 10px 14px;
            border-radius: 10px;
            font-size: 0.83rem;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 10px;
            line-height: 1.5;
            animation: alertSlideIn 0.3s ease;
        }
        @keyframes alertSlideIn {
            from { opacity: 0; transform: translateY(-6px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .alert-error {
            background: #fef2f2; color: #dc2626; border: 1px solid #fecaca;
        }
        .alert-info {
            background: #f0f7ff; color: #1e40af; border: 1px solid #bfdbfe;
        }
        .alert-warning {
            background: #fef2f2; border: 1px solid #fecaca; color: #dc2626;
        }
        .alert i { flex-shrink: 0; }

        /* ── Form ── */
        .form-group { margin-bottom: 1.15rem; }
        .form-group label {
            display: block;
            font-size: 0.82rem;
            font-weight: 600;
            color: #374151;
            margin-bottom: 0.4rem;
        }
        .input-wrapper { position: relative; }
        .input-wrapper i.field-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            font-size: 0.85rem;
            transition: color 0.2s;
            pointer-events: none;
        }
        .form-group input {
            width: 100%;
            padding: 12px 14px 12px 42px;
            border: 2px solid #e5e7eb;
            border-radius: 10px;
            font-size: 0.92rem;
            font-family: inherit;
            transition: border-color 0.2s, box-shadow 0.2s;
            outline: none;
            color: #1f2937;
            background: #fafafa;
        }
        .form-group input::placeholder { color: #b0b7c3; }
        .form-group input:focus {
            border-color: #0a3d8c;
            box-shadow: 0 0 0 3px rgba(10,61,140,0.1);
            background: #fff;
        }
        .form-group input:focus + .field-icon,
        .input-wrapper:focus-within i.field-icon {
            color: #0a3d8c;
        }
        .form-group input.input-error {
            border-color: #ef4444;
            box-shadow: 0 0 0 3px rgba(239,68,68,0.08);
        }

        /* ── Remember & Forgot row ── */
        .form-options {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 1.25rem;
            font-size: 0.82rem;
        }
        .remember-me {
            display: flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            color: #4b5563;
            user-select: none;
        }
        .remember-me input[type="checkbox"] {
            width: 16px; height: 16px;
            accent-color: #0a3d8c;
            cursor: pointer;
        }
        .form-options a {
            color: #0a3d8c;
            text-decoration: none;
            font-weight: 500;
        }
        .form-options a:hover { text-decoration: underline; }

        /* ── Submit Button ── */
        .btn-login {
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
            transition: transform 0.15s, box-shadow 0.15s, opacity 0.15s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            position: relative;
        }
        .btn-login:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(10,61,140,0.35);
        }
        .btn-login:active:not(:disabled) {
            transform: translateY(0);
        }
        .btn-login:disabled {
            opacity: 0.7;
            cursor: not-allowed;
        }
        .btn-login .spinner {
            width: 18px; height: 18px;
            border: 2.5px solid rgba(255,255,255,0.3);
            border-top-color: white;
            border-radius: 50%;
            animation: spin 0.6s linear infinite;
            display: none;
        }
        .btn-login.loading .spinner { display: inline-block; }
        .btn-login.loading .btn-text { display: none; }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* ── Links ── */
        .links {
            text-align: center;
            margin-top: 1.5rem;
            padding-top: 1.25rem;
            border-top: 1px solid #f3f4f6;
        }
        .links a {
            color: #0a3d8c;
            text-decoration: none;
            font-size: 0.84rem;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: color 0.15s;
        }
        .links a:hover { color: #072d66; text-decoration: underline; }
        .links .register-link {
            margin-top: 0.75rem;
            display: inline-flex;
        }

        /* ── Password Toggle ── */
        .password-toggle {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            cursor: pointer;
            font-size: 0.85rem;
            background: none;
            border: none;
            padding: 4px;
            transition: color 0.15s;
        }
        .password-toggle:hover { color: #374151; }

        /* ── Footer ── */
        .login-footer {
            text-align: center;
            margin-top: 1.25rem;
            font-size: 0.72rem;
            color: #9ca3af;
        }
        .login-footer a { color: #9ca3af; text-decoration: none; }
        .login-footer a:hover { color: #6b7280; }

        /* ── Responsive ── */
        @media (max-width: 480px) {
            .login-container { padding: 2rem 1.5rem; border-radius: 20px; }
            .login-logo h1 { font-size: 1.25rem; }
            .form-options { flex-direction: column; gap: 8px; align-items: flex-start; }
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-logo">
            <div class="icon-wrap">
                <i class="fas fa-users-gear"></i>
            </div>
            <h1>Staff Login</h1>
            <p>OnePay Insurance Brokers</p>
            <div class="badge-hr"><i class="fas fa-building-user"></i> HR Portal</div>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-error" role="alert">
                <i class="fas fa-exclamation-circle"></i>
                <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($sessionExpired): ?>
            <div class="alert alert-warning" role="alert">
                <i class="fas fa-clock"></i>
                <span>Your session expired due to inactivity. Please log in again.</span>
            </div>
        <?php endif; ?>

        <div class="alert alert-info">
            <i class="fas fa-shield-halved"></i>
            <span>A verification code will be sent to your email after login.</span>
        </div>

        <form method="POST" action="" id="loginForm" novalidate>
            <input type="hidden" name="action" value="login">
            <?= csrfTokenField() ?>

            <div class="form-group">
                <label for="email">Work Email</label>
                <div class="input-wrapper">
                    <i class="fas fa-envelope field-icon"></i>
                    <input type="email" id="email" name="email" placeholder="you@onepayib.co.ke"
                           required autocomplete="email" autofocus
                           value="<?= htmlspecialchars($submittedEmail) ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <div class="input-wrapper">
                    <i class="fas fa-lock field-icon"></i>
                    <input type="password" id="password" name="password"
                           placeholder="Enter your password"
                           required autocomplete="current-password">
                    <button type="button" class="password-toggle" onclick="togglePassword()" aria-label="Toggle password visibility">
                        <i class="fas fa-eye" id="toggleIcon"></i>
                    </button>
                </div>
            </div>

            <div class="form-options">
                <label class="remember-me">
                    <input type="checkbox" id="rememberEmail"> Remember email
                </label>
                <a href="forgot-password.php">Forgot password?</a>
            </div>

            <button type="submit" class="btn-login" id="btnLogin">
                <span class="btn-text"><i class="fas fa-arrow-right-to-bracket"></i> Sign In</span>
                <span class="spinner"></span>
            </button>
        </form>

        <div class="links">
            <a href="register.php" class="register-link"><i class="fas fa-user-plus"></i> Create new account</a>
        </div>

        <div class="login-footer">
            <a href="../">&larr; Back to website</a>
        </div>
    </div>

    <script>
        // Password toggle
        function togglePassword() {
            var inp = document.getElementById('password');
            var ico = document.getElementById('toggleIcon');
            var show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            ico.className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
        }

        // Loading state on submit — prevents double-click
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            var email = document.getElementById('email');
            var pass  = document.getElementById('password');
            var btn   = document.getElementById('btnLogin');

            // Remove previous error highlights
            email.classList.remove('input-error');
            pass.classList.remove('input-error');

            // Client-side validation
            if (!email.value.trim()) { email.classList.add('input-error'); email.focus(); e.preventDefault(); return; }
            if (!pass.value) { pass.classList.add('input-error'); pass.focus(); e.preventDefault(); return; }

            // Show loading
            btn.classList.add('loading');
            btn.disabled = true;

            // Save email if "remember" is checked
            if (document.getElementById('rememberEmail').checked) {
                localStorage.setItem('ophr_email', email.value.trim());
                localStorage.setItem('ophr_remember', '1');
            } else {
                localStorage.removeItem('ophr_email');
                localStorage.removeItem('ophr_remember');
            }
        });

        // Restore remembered email
        (function() {
            if (localStorage.getItem('ophr_remember') === '1') {
                var saved = localStorage.getItem('ophr_email');
                var emailField = document.getElementById('email');
                if (saved && !emailField.value) {
                    emailField.value = saved;
                    document.getElementById('rememberEmail').checked = true;
                    document.getElementById('password').focus();
                }
            }
        })();
    </script>
</body>
</html>
