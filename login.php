<?php
// Make sure the session actually persists. If db.php already calls session_start(),
// this is a harmless no-op; if it doesn't, this was likely why logins weren't "sticking".
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'db.php';

$error = '';

// "Continue with Google" now uses real Google OAuth (see google_login.php /
// google_callback.php / google_oauth_config.php). If that flow sends the
// person back here with an error, show a friendly message.
if (isset($_GET['error'])) {
    switch ($_GET['error']) {
        case 'google_denied':
            $error = "Google login was cancelled or didn't complete. Please try again.";
            break;
        case 'google_state_mismatch':
            $error = "Your login session expired - please try again.";
            break;
        default:
            $error = "Something went wrong signing in with Google. Please try again.";
    }
}

// Form Submission Handler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!empty($email) && !empty($password)) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                $error = "No account found with that email. Please sign up first.";
            } elseif (password_verify($password, $user['password']) || $password === $user['password']) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_name'] = $user['name'] ?? 'User';

                header("Location: index.php");
                exit;
            } else {
                $error = "Invalid email or password.";
            }
        } catch (PDOException $e) {
            $error = "Something went wrong logging in - please try again. (" . htmlspecialchars($e->getMessage()) . ")";
        }
    } else {
        $error = "Please fill in all fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Todoist</title>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
        }

        body {
            background-color: #ffffff;
            color: #202020;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 20px;
        }

        .login-card {
            width: 100%;
            max-width: 400px;
            padding: 40px 30px;
        }

        .brand-logo {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
            font-size: 24px;
            color: #e44232;
            margin-bottom: 24px;
        }

        h1 {
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 24px;
            color: #1a1a1a;
        }

        .social-buttons {
            display: flex;
            flex-direction: column;
            gap: 12px;
            margin-bottom: 24px;
        }

        .btn-social {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            width: 100%;
            padding: 10px 16px;
            background-color: #ffffff;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            color: #333;
            cursor: pointer;
            text-decoration: none;
            transition: background 0.2s;
        }

        .btn-social:hover {
            background-color: #f5f5f5;
        }

        .form-group {
            margin-bottom: 16px;
            text-align: left;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 6px;
            color: #444;
        }

        .form-control {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 14px;
            outline: none;
            transition: border-color 0.2s;
        }

        .form-control:focus {
            border-color: #e44232;
        }

        .btn-submit {
            width: 100%;
            padding: 12px;
            background-color: #e44232;
            color: #ffffff;
            border: none;
            border-radius: 6px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            margin-top: 8px;
            transition: background 0.2s;
        }

        .btn-submit:hover {
            background-color: #c53727;
        }

        .error-msg {
            background-color: #fde8e8;
            color: #c53727;
            padding: 10px;
            border-radius: 6px;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .forgot-link {
            display: block;
            margin-top: 16px;
            font-size: 13px;
            color: #666;
            text-decoration: underline;
        }

        .app-promo {
            margin-top: 40px;
            border-top: 1px solid #eee;
            padding-top: 20px;
            font-size: 13px;
            color: #666;
        }

        .app-promo h3 {
            font-size: 14px;
            color: #202020;
            margin-bottom: 4px;
        }

        .divider-row {
            display: flex;
            align-items: center;
            text-align: center;
            color: #999;
            font-size: 12px;
            margin: 20px 0;
        }

        .divider-row::before,
        .divider-row::after {
            content: '';
            flex: 1;
            border-bottom: 1px solid #eee;
        }

        .divider-row span {
            padding: 0 10px;
        }

        .signup-prompt {
            text-align: center;
            font-size: 13px;
            color: #666;
            margin-top: 20px;
        }

        .signup-prompt a {
            color: #e44232;
            font-weight: 600;
            text-decoration: none;
        }

        .signup-prompt a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>

<div class="login-card">
    <div class="brand-logo">
        <span>✓</span> todoist
    </div>

    <h1>Welcome back!</h1>

    <?php if (!empty($error)): ?>
        <div class="error-msg"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="social-buttons">
        <!-- Google login (real OAuth - see google_login.php / google_callback.php) -->
        <a href="google_login.php" class="btn-social">
            <svg width="18" height="18" viewBox="0 0 24 24"><path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/><path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/><path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"/><path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"/></svg>
            Continue with Google
        </a>
    </div>

    <div class="divider-row">
        <span>or</span>
    </div>

    <form action="login.php" method="POST">
        <div class="form-group">
            <label for="email">Email</label>
            <input type="email" name="email" id="email" class="form-control" required autofocus>
        </div>

        <div class="form-group">
            <label for="password">Password</label>
            <input type="password" name="password" id="password" class="form-control" required>
        </div>

        <button type="submit" class="btn-submit">Log in</button>
    </form>

    <a href="#" class="forgot-link">Forgot your password?</a>

    <p class="signup-prompt">Don't have an account? <a href="signup.php">Sign up</a></p>

    <div class="app-promo">
        📋 <h3>Take Todoist with you</h3>
        <p>Stay organized wherever you are with our mobile apps.</p>
    </div>
</div>

</body>
</html>