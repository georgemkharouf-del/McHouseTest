<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
require __DIR__ . '/db.php';
require __DIR__ . '/auth_security.php';
startAdminSession();

if (($_SESSION['admin_authenticated'] ?? false) === true) {
    header('Location: admin_dashboard.php', true, 303);
    exit;
}

$error = '';
$adminConfigPath = 'C:/xampp/private/mchouse_admin.php';
$adminConfig = is_file($adminConfigPath) ? require $adminConfigPath : [];
$adminUsername = $adminConfig['username'] ?? getenv('MCHOUSE_ADMIN_USERNAME');
$adminPasswordHash = $adminConfig['password_hash'] ?? getenv('MCHOUSE_ADMIN_PASSWORD_HASH');
$configured = is_string($adminUsername) && $adminUsername !== ''
    && is_string($adminPasswordHash) && password_get_info($adminPasswordHash)['algo'] !== null;
$lockoutActive = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validAdminCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Your login session expired. Reload the page and try again.';
    } elseif (!$configured) {
        $error = 'Administrator login is not configured on this server.';
    } elseif (loginAttemptIsBlocked('admin', $username = trim((string) ($_POST['username'] ?? '')))) {
        $lockoutActive = true;
        $error = 'Too many unsuccessful attempts. Please try again later.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $usernameMatches = hash_equals($adminUsername, $username);
        $passwordMatches = password_verify($password, $adminPasswordHash);

        if ($usernameMatches && $passwordMatches) {
            session_regenerate_id(true);
            unset($_SESSION['user_id'], $_SESSION['user_email'], $_SESSION['user_username']);
            $_SESSION['admin_authenticated'] = true;
            $_SESSION['admin_username'] = $adminUsername;
            clearLoginFailures('admin', $username);
            unset($_SESSION['admin_login_failures'], $_SESSION['admin_lockout_until']);
            header('Location: admin_dashboard.php', true, 303);
            exit;
        }
        recordLoginFailure('admin', $username);
        $error = 'Administrator username or password is incorrect.';
    }
}

$csrfToken = adminCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator Login | McHouse</title>
    <link rel="stylesheet" href="Styles/styleslogin.css">
</head>
<body>
    <main class="container">
        <h1>Administrator Login</h1>
        <?php if ($error !== ''): ?>
            <p class="error-message" role="alert"><?= escapeAdminHtml($error) ?></p>
        <?php elseif (!$configured): ?>
            <p class="error-message" role="status">Administrator login is not configured on this server.</p>
        <?php endif; ?>
        <form method="post" action="admin_login.php">
            <input type="hidden" name="csrf_token" value="<?= escapeAdminHtml($csrfToken) ?>">
            <label>Username<input type="text" name="username" autocomplete="username" required></label>
            <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
            <div class="button-row">
                <button type="submit" <?= !$configured || $lockoutActive ? 'disabled' : '' ?>>Open dashboard</button>
                <a class="button-link back-button" href="login.html">Regular user login</a>
                <a class="button-link back-button" href="welcome.html">Back to welcome</a>
            </div>
        </form>
    </main>
</body>
</html>
