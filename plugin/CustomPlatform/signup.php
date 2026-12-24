<?php
declare(strict_types=1);

/**
 * Queue Movies — Simple, Hardened User Sign-Up Page (/plugin/CustomPlatform/signup.php).
 *
 * Routed from /signUp (Apache, Caddy, .htaccess) without modifying upstream AVideo core files.
 * Enforces strict least-privilege viewer accounts (isAdmin=0, canUpload=0, canStream=0, canCreateMeet=0),
 * CSRF protection, IP rate limiting, honeypot anti-bot check, and open-redirect prevention.
 */

require_once dirname(__DIR__, 2) . '/videos/configuration.php';
require_once dirname(__DIR__, 2) . '/objects/user.php';
require_once __DIR__ . '/config/plans.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');

/**
 * Allows strictly same-origin relative paths starting with a single '/'.
 * Rejects scheme-relative '//', external hosts, javascript:, and control chars.
 */
function cp_signup_sanitize_redirect(?string $raw, string $sameOriginRoot = ''): string
{
    if (!is_string($raw)) {
        return '/';
    }
    $trimmed = trim($raw);
    if ($trimmed === '' || strlen($trimmed) > 512) {
        return '/';
    }
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $trimmed)) {
        return '/';
    }
    // Convert exact same-origin URLs (e.g. from AVideo /user redirectUri) into relative paths
    if ($sameOriginRoot !== '' && stripos($trimmed, $sameOriginRoot) === 0) {
        $trimmed = '/' . ltrim(substr($trimmed, strlen($sameOriginRoot)), '/');
    }
    if (strlen($trimmed) > 256 || $trimmed[0] !== '/' || (strlen($trimmed) > 1 && $trimmed[1] === '/')) {
        return '/';
    }
    if (preg_match('#^/[a-zA-Z0-9._~/?&=%+\-#@:]*$#', $trimmed) !== 1) {
        return '/';
    }
    // Never redirect back into signup/logoff loops
    if (preg_match('#^/(signUp|plugin/CustomPlatform/signup\.php|logoff)\b#i', $trimmed) === 1) {
        return '/';
    }
    return $trimmed;
}

function cp_signup_normalize_phone(string $raw): string
{
    $clean = preg_replace('/[\s\-().]+/', '', trim($raw));
    return is_string($clean) ? $clean : '';
}

$brand = CustomPlatformPlans::getBrand();
$appName = trim((string) ($brand['app_name'] ?? 'Queue Movies')) ?: 'Queue Movies';
$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
$logoUrl = $rootUrl . 'view/img/brand/logo-navbar.png';

$rawRedirect = $_POST['redirectUri'] ?? $_GET['redirectUri'] ?? '/';
$redirectUri = cp_signup_sanitize_redirect(is_string($rawRedirect) ? $rawRedirect : '/', $rootUrl);

// Already signed in -> redirect safely
if (class_exists('User') && User::isLogged()) {
    header('Location: ' . $redirectUri, true, 302);
    exit;
}

$appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: 'development')));
$isProduction = ($appEnv === 'production' || $appEnv === 'prod');
$smtpConfigured = isset($config)
    && method_exists($config, 'getSmtp')
    && method_exists($config, 'getSmtpHost')
    && !empty($config->getSmtp())
    && trim((string) $config->getSmtpHost()) !== '';

$envRequireVerify = getenv('REQUIRE_EMAIL_VERIFICATION');
$brandRequireVerify = !empty($brand['require_email_verification']);
$requireEmailVerification = $isProduction && $smtpConfigured && (
    $envRequireVerify !== false
        ? in_array(strtolower(trim((string) $envRequireVerify)), ['1', 'true', 'yes'], true)
        : $brandRequireVerify
);

$errors = [];
$successNotice = '';
$formValues = [
    'name' => '',
    'username' => '',
    'email' => '',
    'phone' => '',
];

if (function_exists('_session_start')) {
    _session_start();
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if (empty($_SESSION['cp_signup_csrf']) || !is_string($_SESSION['cp_signup_csrf'])) {
    $_SESSION['cp_signup_csrf'] = bin2hex(random_bytes(32));
}
$expectedCsrf = (string) $_SESSION['cp_signup_csrf'];

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST') {
    // 1. CSRF check (fail closed with HTTP 403)
    $submittedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if ($submittedCsrf === '' || !hash_equals($expectedCsrf, $submittedCsrf)) {
        http_response_code(403);
        $errors[] = 'Your form session expired or the security token was invalid. Please reload and try again.';
    }

    // 2. Rate limiting (max 10 signup attempts per IP per 10 minutes)
    if (empty($errors) && function_exists('enforceRateLimit')) {
        enforceRateLimit('custom_platform_signup', 10, 600);
    }

    // 3. Hidden honeypot field check (reject automated bots cleanly)
    $honeypot = trim((string) ($_POST['website_url'] ?? ''));
    if (empty($errors) && $honeypot !== '') {
        http_response_code(400);
        $errors[] = 'Unable to process registration. Please try again.';
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $phoneRaw = trim((string) ($_POST['phone'] ?? ''));
    $phone = cp_signup_normalize_phone($phoneRaw);
    $password = (string) ($_POST['password'] ?? '');
    $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

    $formValues = [
        'name' => $name,
        'username' => $username,
        'email' => $email,
        'phone' => $phoneRaw,
    ];

    if (empty($errors)) {
        $nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($nameLen < 2 || $nameLen > 80) {
            $errors[] = 'Full Name must be between 2 and 80 characters.';
        }

        if (preg_match('/^[a-zA-Z0-9._-]{3,30}$/', $username) !== 1) {
            $errors[] = 'Username must be 3–30 characters using only letters, numbers, dots, underscores, or hyphens.';
        }

        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Please enter a valid email address.';
        }

        if ($phone !== '' && preg_match('/^\+?[0-9]{7,16}$/', $phone) !== 1) {
            $errors[] = 'Phone number must contain 7–16 digits (optional leading +).';
        }

        if (strlen($password) < 8 || strlen($password) > 128) {
            $errors[] = 'Password must be at least 8 characters long.';
        } elseif (!hash_equals($password, $passwordConfirm)) {
            $errors[] = 'Passwords do not match.';
        }
    }

    // 4. Uniqueness checks via strictly parameterized prepared SQL
    if (empty($errors)) {
        $uCheckRes = sqlDAL::readSql(
            'SELECT id FROM users WHERE LOWER(user) = LOWER(?) LIMIT 1',
            's',
            [$username],
            true
        );
        $uExists = $uCheckRes ? sqlDAL::fetchAssoc($uCheckRes) : null;
        if ($uCheckRes) {
            sqlDAL::close($uCheckRes);
        }
        if (is_array($uExists) && !empty($uExists['id'])) {
            $errors[] = 'That username is already taken. Please choose another.';
        }

        $eCheckRes = sqlDAL::readSql(
            'SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1',
            's',
            [$email],
            true
        );
        $eExists = $eCheckRes ? sqlDAL::fetchAssoc($eCheckRes) : null;
        if ($eCheckRes) {
            sqlDAL::close($eCheckRes);
        }
        if (is_array($eExists) && !empty($eExists['id'])) {
            $errors[] = 'An account with that email address already exists.';
        }
    }

    if (!empty($errors) && http_response_code() === 200) {
        http_response_code(400);
    }

    // 5. Create native AVideo user with strict least-privilege viewer flags
    if (empty($errors)) {
        try {
            $newUser = new User(0);
            $newUser->setName($name);
            $newUser->setUser($username);
            $newUser->setEmail($email);
            $newUser->setPassword($password);
            if ($phone !== '' && method_exists($newUser, 'setPhone')) {
                $newUser->setPhone($phone);
            }
            $newUser->setStatus('a');
            $newUser->setIsAdmin(0);
            $newUser->setCanUpload(0);
            $newUser->setCanStream(0);
            $newUser->setCanCreateMeet(0);
            $newUser->setEmailVerified($requireEmailVerification ? 0 : 1);

            $savedId = (int) $newUser->save();
            if ($savedId <= 0) {
                http_response_code(500);
                $errors[] = 'Could not create your account right now. Please try again.';
            } else {
                // Defense in depth: strictly enforce least-privilege columns in DB
                $verifiedFlag = $requireEmailVerification ? 0 : 1;
                sqlDAL::writeSql(
                    'UPDATE users SET isAdmin = 0, canUpload = 0, canStream = 0, canCreateMeet = 0, status = ?, emailVerified = ? WHERE id = ?',
                    'sii',
                    ['a', $verifiedFlag, $savedId]
                );

                if (class_exists('AVideoPlugin') && method_exists('AVideoPlugin', 'onUserSignup')) {
                    try {
                        AVideoPlugin::onUserSignup($savedId);
                    } catch (Throwable $hookErr) {
                        _error_log('CustomPlatform signup onUserSignup hook warning: ' . $hookErr->getMessage());
                    }
                }

                if ($requireEmailVerification) {
                    if (method_exists('User', 'sendVerificationLink')) {
                        try {
                            User::sendVerificationLink($savedId);
                        } catch (Throwable $mailErr) {
                            _error_log('CustomPlatform signup verification email error: ' . $mailErr->getMessage());
                        }
                    }
                    $successNotice = 'Account created! Please check your email inbox to verify your address, then sign in.';
                    $formValues = ['name' => '', 'username' => '', 'email' => '', 'phone' => ''];
                } else {
                    // Activate immediately and auto-log the new viewer in cleanly
                    unset($_SESSION['cp_signup_csrf']);
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        @session_regenerate_id(true);
                    }
                    $authUser = new User($savedId);
                    $authUser->login(true, false, true);
                    header('Location: ' . $redirectUri, true, 302);
                    exit;
                }
            }
        } catch (Throwable $e) {
            _error_log('CustomPlatform signup error: ' . $e->getMessage());
            http_response_code(500);
            $errors[] = 'Could not create your account right now. Please try again.';
        }
    }
}

$csrfToken = $expectedCsrf;
$signInHref = $rootUrl . 'user' . ($redirectUri !== '/' ? ('?redirectUri=' . rawurlencode($redirectUri)) : '');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Create Account — <?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
    <link rel="icon" href="<?php echo htmlspecialchars($rootUrl . 'view/img/brand/favicon.ico', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
    <style>
        :root {
            --bg: #0B0F17;
            --surface: #141A26;
            --border: rgba(255, 255, 255, 0.12);
            --text: #F5F7FA;
            --muted: #9CA3AF;
            --primary: #E43425;
            --accent: #54D2F2;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background: var(--bg);
            color: var(--text);
            font-family: Inter, system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
        }
        .qmsu-card {
            width: 100%;
            max-width: 440px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 28px 24px;
        }
        .qmsu-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: var(--text);
            font-weight: 800;
            font-size: 1.05rem;
            margin-bottom: 18px;
        }
        .qmsu-brand img {
            height: 34px;
            width: auto;
            display: block;
        }
        h1 {
            margin: 0 0 6px;
            font-size: 1.45rem;
            font-weight: 800;
        }
        .qmsu-sub {
            margin: 0 0 20px;
            color: var(--muted);
            font-size: 0.9rem;
            line-height: 1.45;
        }
        .qmsu-alert {
            border-radius: 8px;
            padding: 12px 14px;
            margin-bottom: 16px;
            font-size: 0.88rem;
            line-height: 1.45;
        }
        .qmsu-alert--err {
            background: rgba(228, 52, 37, 0.14);
            border: 1px solid rgba(228, 52, 37, 0.55);
            color: #FECACA;
        }
        .qmsu-alert--ok {
            background: rgba(16, 185, 129, 0.14);
            border: 1px solid rgba(16, 185, 129, 0.5);
            color: #A7F3D0;
        }
        .qmsu-alert ul {
            margin: 0;
            padding-left: 18px;
        }
        .qmsu-field {
            margin-bottom: 14px;
        }
        label {
            display: block;
            font-size: 0.84rem;
            font-weight: 600;
            margin-bottom: 6px;
            color: #E5E7EB;
        }
        .qmsu-opt {
            color: var(--muted);
            font-weight: 400;
        }
        input[type="text"],
        input[type="email"],
        input[type="tel"],
        input[type="password"] {
            width: 100%;
            padding: 10px 12px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: #0B0F17;
            color: var(--text);
            font-size: 0.95rem;
            font-family: inherit;
        }
        input:focus-visible {
            outline: 2px solid var(--accent);
            outline-offset: 1px;
        }
        .qmsu-hp {
            position: absolute;
            left: -9999px;
            width: 1px;
            height: 1px;
            opacity: 0;
            pointer-events: none;
        }
        .qmsu-btn {
            width: 100%;
            margin-top: 6px;
            padding: 12px 16px;
            border: 0;
            border-radius: 8px;
            background: var(--primary);
            color: #FFFFFF;
            font-size: 0.96rem;
            font-weight: 700;
            cursor: pointer;
            font-family: inherit;
        }
        .qmsu-btn:hover {
            filter: brightness(1.08);
        }
        .qmsu-btn:focus-visible {
            outline: 2px solid var(--accent);
            outline-offset: 2px;
        }
        .qmsu-footer {
            margin-top: 18px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
            text-align: center;
            font-size: 0.88rem;
            color: var(--muted);
        }
        .qmsu-footer a {
            color: var(--accent);
            font-weight: 600;
            text-decoration: none;
        }
        .qmsu-footer a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <main class="qmsu-card">
        <a class="qmsu-brand" href="<?php echo htmlspecialchars($rootUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
            <img src="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
            <span><?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
        </a>

        <h1>Create Account</h1>
        <p class="qmsu-sub">Sign up for free to save My List, download titles offline, and activate Daily, Weekly, or Monthly passes.</p>

        <?php if ($successNotice !== ''): ?>
            <div class="qmsu-alert qmsu-alert--ok" role="status">
                <?php echo htmlspecialchars($successNotice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
            <div class="qmsu-alert qmsu-alert--err" role="alert">
                <ul>
                    <?php foreach ($errors as $err): ?>
                        <li><?php echo htmlspecialchars($err, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/signup.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
            <input type="hidden" name="redirectUri" value="<?php echo htmlspecialchars($redirectUri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />

            <div class="qmsu-hp" aria-hidden="true">
                <label for="website_url">Leave blank</label>
                <input id="website_url" name="website_url" type="text" tabindex="-1" autocomplete="off" value="" />
            </div>

            <div class="qmsu-field">
                <label for="qmsu-name">Full Name</label>
                <input id="qmsu-name" name="name" type="text" required minlength="2" maxlength="80" autocomplete="name" value="<?php echo htmlspecialchars($formValues['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" placeholder="e.g. Jean Bosco" />
            </div>

            <div class="qmsu-field">
                <label for="qmsu-username">Username</label>
                <input id="qmsu-username" name="username" type="text" required minlength="3" maxlength="30" pattern="[A-Za-z0-9._-]{3,30}" autocomplete="username" value="<?php echo htmlspecialchars($formValues['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" placeholder="e.g. jean_bosco" />
            </div>

            <div class="qmsu-field">
                <label for="qmsu-email">Email</label>
                <input id="qmsu-email" name="email" type="email" required maxlength="190" autocomplete="email" value="<?php echo htmlspecialchars($formValues['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" placeholder="you@example.com" />
            </div>

            <div class="qmsu-field">
                <label for="qmsu-phone">Phone Number <span class="qmsu-opt">(optional — MTN MoMo / Airtel Money)</span></label>
                <input id="qmsu-phone" name="phone" type="tel" maxlength="24" autocomplete="tel" value="<?php echo htmlspecialchars($formValues['phone'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" placeholder="+250788123456" />
            </div>

            <div class="qmsu-field">
                <label for="qmsu-password">Password <span class="qmsu-opt">(min 8 characters)</span></label>
                <input id="qmsu-password" name="password" type="password" required minlength="8" maxlength="128" autocomplete="new-password" />
            </div>

            <div class="qmsu-field">
                <label for="qmsu-password-confirm">Confirm Password</label>
                <input id="qmsu-password-confirm" name="password_confirm" type="password" required minlength="8" maxlength="128" autocomplete="new-password" />
            </div>

            <button class="qmsu-btn" type="submit">Create Account</button>
        </form>

        <div class="qmsu-footer">
            Already have an account? <a href="<?php echo htmlspecialchars($signInHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Sign in</a>
            &nbsp;&middot;&nbsp;
            <a href="<?php echo htmlspecialchars($rootUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Back to Home</a>
        </div>
    </main>
</body>
</html>
