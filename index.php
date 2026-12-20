
<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';

$dbFile = __DIR__ . '/database/db-config.php';

if (!file_exists($dbFile)) {
    error_log('Database configuration file not found: ' . $dbFile);
    http_response_code(500);
    die('Unable to connect to the database. Please try again later.');
}

require_once $dbFile;

if (!isset($conn) || !($conn instanceof PDO)) {
    http_response_code(500);
    die('Unable to connect to the database. Please try again later.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

if (!empty($_SESSION['auth_message'])) {
    $error = (string) $_SESSION['auth_message'];
    unset($_SESSION['auth_message']);
} else {
    $error = '';
}

$activeTab = 'login';
$fieldErrors = [];
$loginFieldErrors = [];
$loginEmail = '';
$registrationValues = [
    'name' => '',
    'email' => '',
    'department_id' => '',
    'category_id' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !is_string($_POST['csrf_token']) ||
        !hash_equals($csrfToken, $_POST['csrf_token'])
    ) {
        $error = "Invalid request. Please refresh the page.";

    } else {

        $action = $_POST['action'] ?? '';

        if ($action === 'login') {

            $activeTab = 'login';

            $rawLoginEmail = $_POST['email'] ?? '';
            $loginEmail = is_string($rawLoginEmail) ? trim($rawLoginEmail) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

            if ($loginEmail === '') {
                $loginFieldErrors['email'] = 'Please enter your email address.';
            } elseif (!filter_var($loginEmail, FILTER_VALIDATE_EMAIL)) {
                $loginFieldErrors['email'] = 'Please enter a valid email address.';
            }

            if ($password === '') {
                $loginFieldErrors['password'] = 'Please enter your password.';
            }

            if ($loginFieldErrors) {
                $error = 'Please correct the highlighted login fields.';
            } else {
                try {
                    $throttleRemaining = ubms_login_throttle('check');

                    if ($throttleRemaining > 0) {
                        $error = 'Incorrect email or password. Please wait before trying again.';
                    } else {
                        $stmt = $conn->prepare(
                            "SELECT user_id, user_name, user_email, user_password, user_role,
                                    user_status, department_id
                             FROM users
                             WHERE user_email = :email
                             LIMIT 1"
                        );

                        $stmt->execute(['email' => $loginEmail]);
                        $user = $stmt->fetch(PDO::FETCH_ASSOC);
                        $storedPasswordHash = $user['user_password'] ?? ubms_dummy_password_hash();
                        $passwordMatches = password_verify($password, $storedPasswordHash);

                        if (
                            $user &&
                            $passwordMatches &&
                            ($user['user_status'] ?? '') === 'active'
                        ) {
                            ubms_login_throttle('success');

                            $authenticatedUser = [
                                'id' => $user['user_id'],
                                'name' => $user['user_name'],
                                'email' => $user['user_email'],
                                'role' => $user['user_role'],
                                'department_id' => $user['department_id']
                            ];

                            if (ubms_start_authenticated_session($authenticatedUser)) {
                                $dashboardUrl = ubms_role_dashboard($authenticatedUser['role']);
                                if ($dashboardUrl !== null) {
                                    header('Location: ' . $dashboardUrl);
                                } else {
                                    $_SESSION['auth_message'] = 'Your account is signed in, but this application does not currently have a dashboard for your role.';
                                    header('Location: index.php');
                                }
                                exit;
                            }
                        } else {
                            ubms_login_throttle('failure');
                        }

                        $error = 'Incorrect email or password.';
                    }
                } catch (PDOException $e) {
                    error_log($e->getMessage());
                    $error = 'Unable to process login. Please try again.';
                } catch (RuntimeException $e) {
                    error_log($e->getMessage());
                    $error = 'Unable to process login. Please try again.';
                }
            }
        }

        elseif ($action === 'register') {

            $activeTab = 'register';

            $rawName = $_POST['name'] ?? '';
            $rawEmail = $_POST['email'] ?? '';
            $rawDepartmentId = $_POST['department_id'] ?? '';
            $rawCategoryId = $_POST['category_id'] ?? '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $confirmPassword = is_string($_POST['confirm_password'] ?? null)
                ? $_POST['confirm_password']
                : '';

            if (is_string($rawName)) {
                $trimmedName = preg_replace('/\s+/u', ' ', trim($rawName));
                $registrationValues['name'] = $trimmedName === null ? trim($rawName) : $trimmedName;
            }

            if (is_string($rawEmail)) {
                $registrationValues['email'] = trim($rawEmail);
            }

            if (is_string($rawDepartmentId) || is_int($rawDepartmentId)) {
                $registrationValues['department_id'] = trim((string) $rawDepartmentId);
            }
            if (is_string($rawCategoryId) || is_int($rawCategoryId)) {
                $registrationValues['category_id'] = trim((string) $rawCategoryId);
            }

            $name = $registrationValues['name'];
            $email = $registrationValues['email'];
            $departmentId = $registrationValues['department_id'];
            $categoryId = $registrationValues['category_id'];
            $nameLength = preg_match_all('/./us', $name);
            $passwordLength = preg_match_all('/./us', $password);

            if ($name === '') {
                $fieldErrors['name'] = 'Please enter your full name.';
            } elseif ($nameLength === false || $nameLength < 2 || $nameLength > 100) {
                $fieldErrors['name'] = 'Your name must be between 2 and 100 characters.';
            } elseif (preg_match("/^[\\p{L}\\p{M}]+(?:[ '\\x{2019}-][\\p{L}\\p{M}]+)*$/u", $name) !== 1) {
                $fieldErrors['name'] = 'Use letters, spaces, hyphens, or apostrophes only.';
            }

            if ($email === '') {
                $fieldErrors['email'] = 'Please enter your email address.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $fieldErrors['email'] = 'Please enter a valid email address.';
            } elseif (strlen($email) > 254) {
                $fieldErrors['email'] = 'Your email address is too long.';
            }

            if ($departmentId === '') {
                $fieldErrors['department'] = 'Please select a department.';
            }
            if ($categoryId === '') {
                $fieldErrors['category'] = 'Please select a category.';
            }

            if ($password === '') {
                $fieldErrors['password'] = 'Please create a password.';
            } elseif ($passwordLength === false || $passwordLength < 8) {
                $fieldErrors['password'] = 'Your password must be at least 8 characters long.';
            } elseif (strlen($password) > 72) {
                $fieldErrors['password'] = 'Your password must not exceed 72 bytes.';
            } elseif (
                preg_match('/\\p{L}/u', $password) !== 1 ||
                preg_match('/[0-9]/', $password) !== 1
            ) {
                $fieldErrors['password'] = 'Include at least one letter and one number in your password.';
            }

            if ($confirmPassword === '') {
                $fieldErrors['confirm_password'] = 'Please confirm your password.';
            } elseif ($password !== $confirmPassword) {
                $fieldErrors['confirm_password'] = 'The passwords do not match.';
            }

            try {
                if ($departmentId !== '') {
                    $checkDepartment = $conn->prepare(
                        "SELECT department_id
                         FROM departments
                         WHERE department_id = :id
                           AND department_status = 'active'
                         LIMIT 1"
                    );
                    $checkDepartment->execute(['id' => $departmentId]);

                    if ($checkDepartment->fetchColumn() === false) {
                        $fieldErrors['department'] = 'Please select a valid department.';
                    }
                }

                if ($categoryId !== '') {
                    $checkCategory = $conn->prepare(
                        "SELECT category_id
                         FROM categories
                         WHERE category_id = :id
                           AND category_status = 'active'
                         LIMIT 1"
                    );
                    $checkCategory->execute(['id' => $categoryId]);

                    if ($checkCategory->fetchColumn() === false) {
                        $fieldErrors['category'] = 'Please select a valid active category.';
                    }
                }

                if (!isset($fieldErrors['email'])) {
                    $checkEmail = $conn->prepare(
                        'SELECT user_id FROM users WHERE user_email = :email LIMIT 1'
                    );
                    $checkEmail->execute(['email' => $email]);

                    if ($checkEmail->fetchColumn() !== false) {
                        $fieldErrors['email'] = 'An account with this email already exists.';
                    }
                }

                if ($fieldErrors) {
                    $error = 'Please correct the highlighted registration fields.';
                } else {
                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                    $registrationRole = 'user';

                    $stmt = $conn->prepare(
                        "INSERT INTO users
                        (
                            user_name,
                            user_email,
                            user_password,
                            user_role,
                            department_id,
                            category_id,
                            user_status,
                            created_at,
                            updated_at
                        )
                        VALUES
                            (
                            :name,
                            :email,
                            :password,
                            :role,
                            :department_id,
                            :category_id,
                            'active',
                            NOW(),
                            NOW()
                            )"
                    );

                    $stmt->execute([
                        'name' => $name,
                        'email' => $email,
                        'password' => $hashedPassword,
                        'role' => $registrationRole,
                        'department_id' => $departmentId,
                        'category_id' => $categoryId
                    ]);

                    if ($stmt->rowCount() === 1) {
                        $newUserId = $conn->lastInsertId();

                        if (ubms_start_authenticated_session([
                            'id' => $newUserId,
                            'name' => $name,
                            'email' => $email,
                            'role' => $registrationRole,
                            'department_id' => $departmentId
                        ])) {
                            $registrationDashboard = ubms_role_dashboard($registrationRole);
                            header('Location: ' . ($registrationDashboard ?? 'index.php'));
                            exit;
                        }

                        $error = 'Registration completed, but the account could not be signed in.';
                    } else {
                        $error = 'Registration could not be completed. Please try again.';
                    }
                }
            } catch (PDOException $e) {
                error_log($e->getMessage());
                $error = 'Registration failed. Please try again later.';
            } catch (RuntimeException $e) {
                error_log($e->getMessage());
                $error = 'Registration completed, but sign-in could not be completed. Please sign in.';
            }
        }
    }
}

$departments = [];
$selectedDepartmentExists = false;
$categories = [];
$selectedCategoryExists = false;

try {

    $departmentQuery = $conn->query(
        "SELECT department_id, department_name
         FROM departments
         WHERE department_status = 'active'
         ORDER BY department_name ASC"
    );

    $departments = $departmentQuery->fetchAll(PDO::FETCH_ASSOC);

    foreach ($departments as $department) {
        if ($registrationValues['department_id'] === (string) $department['department_id']) {
            $selectedDepartmentExists = true;
            break;
        }
    }

} catch (PDOException $e) {

    error_log($e->getMessage());

    if ($error === '') {
        $error = "Unable to load departments. Please try again later.";
    }
}

try {
    $categoryQuery = $conn->query(
        "SELECT category_id, category_name
         FROM categories
         WHERE category_status = 'active'
         ORDER BY category_name ASC"
    );
    $categories = $categoryQuery->fetchAll(PDO::FETCH_ASSOC);

    foreach ($categories as $category) {
        if ($registrationValues['category_id'] === (string) $category['category_id']) {
            $selectedCategoryExists = true;
            break;
        }
    }
} catch (PDOException $e) {
    error_log('UBMS unable to load registration categories: ' . $e->getMessage());
    $categories = [];
    if ($error === '') {
        $error = 'Unable to load categories. Please try again later.';
    }
}


?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>UBMS | Welcome to KU UBMS</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Roboto, Arial, Helvetica, sans-serif;
            background: #FCF8F9;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 25px;
            color: #333;
        }

        .auth-container {
            width: 100%;
            max-width: 1050px;
            height: 560px;
            display: grid;
            grid-template-columns: 40% 60%;
            background: #FFFFFF;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 15px 45px rgba(63, 25, 40, 0.12);
        }

        .brand-panel {
            background: #5A1A32;
            display: flex;
            justify-content: center;
            align-items: center;
            flex-direction: column;
            text-align: center;
            padding: 30px 20px;
            position: relative;
            overflow: hidden;
        }

        .brand-panel::before,
        .brand-panel::after {
            content: "";
            position: absolute;
            width: 190px;
            height: 190px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.025);
        }

        .brand-panel::before {
            top: -95px;
            left: -95px;
        }

        .brand-panel::after {
            bottom: -115px;
            right: -100px;
        }

        .logo {
            width: 112px;
            height: 112px;
            object-fit: contain;
            background: transparent;
            position: relative;
            z-index: 1;
            margin-bottom: 12px;
        }

        .brand-title {
            font-size: 23px;
            font-weight: 600;
            color: #FFFFFF;
            letter-spacing: 0.5px;
            margin-bottom: 7px;
            position: relative;
            z-index: 1;
        }

        .brand-subtitle {
            font-size: 13px;
            font-weight: 400;
            color: #FFFFFF;
            position: relative;
            z-index: 1;
        }

        .form-panel {
            min-width: 0;
            height: 560px;
            display: flex;
            flex-direction: column;
            padding: 28px 36px;
            background: #FFFFFF;
        }

        .auth-tabs {
            flex-shrink: 0;
            display: flex;
            background: #FCEFF3;
            padding: 4px;
            border-radius: 9px;
            margin-bottom: 18px;
        }

        .tab-button {
            width: 50%;
            padding: 11px;
            border: none;
            background: transparent;
            color: #5A1A32;
            font-family: inherit;
            font-size: 14px;
            font-weight: 500;
            border-radius: 7px;
            cursor: pointer;
            transition: 0.2s ease;
        }

        .tab-button.active {
            background: #5A1A32;
            color: #FFFFFF;
        }

        .error-message {
            flex-shrink: 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            background: #FFF0F0;
            border: 1px solid #F2CACA;
            color: #B42318;
            padding: 10px 12px;
            border-radius: 7px;
            font-size: 12px;
            margin-bottom: 12px;
            line-height: 1.5;
        }

        .error-message.hide {
            display: none;
        }

        .error-message .icon-svg {
            width: 14px;
            height: 14px;
            margin-right: 4px;
            vertical-align: -0.15em;
        }

        .close-error {
            flex-shrink: 0;
            border: none;
            background: transparent;
            color: #B42318;
            cursor: pointer;
            font-size: 15px;
        }

        .close-error .icon-svg,
        .toggle-password .icon-svg {
            width: 15px;
            height: 15px;
            vertical-align: middle;
        }

        .icon-library {
            position: absolute;
            width: 0;
            height: 0;
            overflow: hidden;
        }

        .icon-svg {
            display: inline-block;
            flex: none;
        }

        .form-scroll-area {
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding: 3px 8px 12px 3px;
        }

        .form-scroll-area::-webkit-scrollbar {
            width: 5px;
        }

        .form-scroll-area::-webkit-scrollbar-track {
            background: #F5F5F5;
            border-radius: 10px;
        }

        .form-scroll-area::-webkit-scrollbar-thumb {
            background: #B24C63;
            border-radius: 10px;
        }

        .auth-form {
            width: 100%;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group input.invalid,
        .form-group select.invalid {
            border-color: #B42318;
            box-shadow: 0 0 0 3px rgba(180, 35, 24, 0.08);
        }

        .field-error {
            color: #B42318;
            font-size: 11px;
            line-height: 1.4;
            margin-top: 5px;
        }

        .field-error[hidden] {
            display: none;
        }

        .field-hint {
            color: #77727A;
            font-size: 11px;
            line-height: 1.4;
            margin-top: 5px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #36313A;
            margin-bottom: 7px;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            height: 44px;
            border: 1px solid #DDE0E5;
            border-radius: 8px;
            padding: 0 12px;
            font-size: 13px;
            font-family: inherit;
            outline: none;
            background: #FFFFFF;
            color: #333333;
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: #B24C63;
            box-shadow: 0 0 0 3px rgba(178, 76, 99, 0.09);
        }

        .form-group input::placeholder {
            color: #9999A2;
        }

        .form-group select {
            cursor: pointer;
        }

        .password-wrapper {
            position: relative;
        }

        .password-wrapper input {
            padding-right: 42px;
        }

        .toggle-password {
            position: absolute;
            right: 13px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: #B24C63;
            font-size: 15px;
            cursor: pointer;
            padding: 3px;
        }

        input[type="password"]::-ms-reveal,
        input[type="password"]::-ms-clear {
            display: none;
        }

        input[type="password"]::-webkit-credentials-auto-fill-button {
            visibility: hidden;
            display: none !important;
            pointer-events: none;
        }

        .submit-button {
            width: 100%;
            height: 45px;
            border: none;
            border-radius: 8px;
            background: #5A1A32;
            color: #FFFFFF;
            font-size: 14px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            margin-top: 4px;
            transition: 0.2s ease;
        }

        .submit-button:hover {
            background: #742542;
        }

        .submit-button:disabled {
            background: #999;
            cursor: not-allowed;
        }

        .field-warning {
            font-size: 11px;
            color: #705B63;
            margin-top: 6px;
        }

        @media (max-width: 700px) {

            body {
                padding: 15px;
                align-items: flex-start;
            }

            .auth-container {
                max-width: 480px;
                height: auto;
                min-height: 0;
                grid-template-columns: 1fr;
            }

            .brand-panel {
                min-height: 190px;
                padding: 20px;
            }

            .logo {
                width: 75px;
                height: 75px;
                margin-bottom: 7px;
            }

            .brand-title {
                font-size: 19px;
            }

            .brand-subtitle {
                font-size: 12px;
            }

            .form-panel {
                height: 460px;
                padding: 24px 22px;
            }
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible {
            outline: 3px solid #C9859D;
            outline-offset: 2px;
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
            }
        }

    </style>
    <link rel="stylesheet" href="assets/css/ubms-theme.css">
    <link rel="stylesheet" href="assets/css/ubms-layout.css">
    <link rel="stylesheet" href="assets/css/ubms-typography.css">

</head>

<body>

<svg class="icon-library" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
    <symbol id="icon-alert" viewBox="0 0 24 24">
        <path d="M12 3 2.8 19a1.5 1.5 0 0 0 1.3 2.2h15.8a1.5 1.5 0 0 0 1.3-2.2L12 3z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        <path d="M12 9v4m0 3h.01" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-close" viewBox="0 0 24 24">
        <path d="m6 6 12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
    </symbol>
    <symbol id="icon-eye" viewBox="0 0 24 24">
        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        <circle cx="12" cy="12" r="3" fill="none" stroke="currentColor" stroke-width="1.8"/>
    </symbol>
    <symbol id="icon-eye-off" viewBox="0 0 24 24">
        <path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8M9.9 5.2A10.7 10.7 0 0 1 12 5c6.5 0 10 7 10 7a15.7 15.7 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7c1 0 2-.2 2.9-.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
</svg>

<div class="auth-container">

    <section class="brand-panel">

        <img
            src="assets/images/ku-logo.png"
            alt="Kathmandu University Emblem"
            class="logo"
        >

        <h1 class="brand-title">UBMS</h1>

        <p class="brand-subtitle">Welcome to KU UBMS</p>

    </section>

    <section class="form-panel">

        <div class="auth-tabs">

            <button
                type="button"
                id="loginTab"
                class="tab-button"
                onclick="showForm('login')"
            >
                Sign In
            </button>

            <button
                type="button"
                id="registerTab"
                class="tab-button"
                onclick="showForm('register')"
            >
                Register
            </button>

        </div>

        <?php if ($error !== ''): ?>

            <div class="error-message" id="errorMessage">

                <span>
                    <svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><use href="#icon-alert"></use></svg>
                    <?php echo htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                </span>

                <button
                    type="button"
                    class="close-error"
                    onclick="closeError()"
                    aria-label="Close error message"
                >
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-close"></use></svg>
                </button>

            </div>

        <?php endif; ?>

        <div class="form-scroll-area">

            <form
                method="POST"
                action=""
                id="loginForm"
                class="auth-form"
                style="<?php echo $activeTab === 'login' ? 'display:block;' : 'display:none;'; ?>"
            >

                <input type="hidden" name="action" value="login">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                >

                <div class="form-group">

                    <label for="loginEmail">
                        Email Address
                    </label>

                    <input
                        type="email"
                        id="loginEmail"
                        name="email"
                        placeholder="name@example.com"
                        maxlength="254"
                        autocomplete="username"
                        value="<?php echo htmlspecialchars($loginEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                        class="<?php echo isset($loginFieldErrors['email']) ? 'invalid' : ''; ?>"
                        aria-invalid="<?php echo isset($loginFieldErrors['email']) ? 'true' : 'false'; ?>"
                        aria-describedby="loginEmailError"
                        required
                    >

                    <p class="field-error" id="loginEmailError" role="alert" <?php echo isset($loginFieldErrors['email']) ? '' : 'hidden'; ?>><?php echo htmlspecialchars($loginFieldErrors['email'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>

                </div>

                <div class="form-group">

                    <label for="loginPassword">
                        Password
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="loginPassword"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            class="<?php echo isset($loginFieldErrors['password']) ? 'invalid' : ''; ?>"
                            aria-invalid="<?php echo isset($loginFieldErrors['password']) ? 'true' : 'false'; ?>"
                            aria-describedby="loginPasswordError"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('loginPassword', this)"
                            aria-label="Show password"
                        >
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-eye"></use></svg>
                        </button>

                    </div>

                    <p class="field-error" id="loginPasswordError" role="alert" <?php echo isset($loginFieldErrors['password']) ? '' : 'hidden'; ?>><?php echo htmlspecialchars($loginFieldErrors['password'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>

                </div>

                <button type="submit" class="submit-button" id="loginSubmitButton">
                    Sign In
                </button>

            </form>

            <form
                method="POST"
                action=""
                id="registerForm"
                class="auth-form"
                style="<?php echo $activeTab === 'register' ? 'display:block;' : 'display:none;'; ?>"
            >

                <input type="hidden" name="action" value="register">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                >

                <div class="form-group">

                    <label for="registerName">
                        Full Name
                    </label>

                    <input
                        type="text"
                        id="registerName"
                        name="name"
                        placeholder="Enter your full name"
                        minlength="2"
                        maxlength="100"
                        autocomplete="name"
                        value="<?php echo ubms_e($registrationValues['name']); ?>"
                        class="<?php echo isset($fieldErrors['name']) ? 'invalid' : ''; ?>"
                        aria-invalid="<?php echo isset($fieldErrors['name']) ? 'true' : 'false'; ?>"
                        aria-describedby="registerNameError"
                        required
                    >

                    <p class="field-error" id="registerNameError" role="alert" <?php echo isset($fieldErrors['name']) ? '' : 'hidden'; ?>><?php echo htmlspecialchars($fieldErrors['name'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>

                </div>

                <div class="form-group">

                    <label for="registerEmail">
                        Email Address
                    </label>

                    <input
                        type="email"
                        id="registerEmail"
                        name="email"
                        placeholder="name@example.com"
                        maxlength="254"
                        autocomplete="email"
                        value="<?php echo ubms_e($registrationValues['email']); ?>"
                        class="<?php echo isset($fieldErrors['email']) ? 'invalid' : ''; ?>"
                        aria-invalid="<?php echo isset($fieldErrors['email']) ? 'true' : 'false'; ?>"
                        aria-describedby="registerEmailError"
                        required
                    >

                    <p class="field-error" id="registerEmailError" role="alert" <?php echo isset($fieldErrors['email']) ? '' : 'hidden'; ?>><?php echo htmlspecialchars($fieldErrors['email'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>

                </div>

                <div class="form-group">

                    <label for="registerDepartment">
                        Department
                    </label>

                    <select
                        id="registerDepartment"
                        name="department_id"
                        class="<?php echo isset($fieldErrors['department']) ? 'invalid' : ''; ?>"
                        aria-invalid="<?php echo isset($fieldErrors['department']) ? 'true' : 'false'; ?>"
                        aria-describedby="registerDepartmentError"
                        required
                    >

                        <option value="" disabled <?php echo $selectedDepartmentExists ? '' : 'selected'; ?>>Select your department</option>

                        <?php foreach ($departments as $department): ?>

                            <option
                                value="<?php echo ubms_e($department['department_id']); ?>"
                                <?php echo $registrationValues['department_id'] === (string) $department['department_id'] ? 'selected' : ''; ?>
                            >
                                <?php echo ubms_e($department['department_name']); ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <?php if (empty($departments)): ?>
                        <p class="field-warning">
                            No active departments are available. Registration is unavailable until a department is activated.
                        </p>
                    <?php endif; ?>

                    <p class="field-error" id="registerDepartmentError" role="alert" <?php echo isset($fieldErrors['department']) ? '' : 'hidden'; ?>><?php echo ubms_e($fieldErrors['department'] ?? ''); ?></p>

                </div>

                <div class="form-group">

                    <label for="registerCategory">
                        Category
                    </label>

                    <select
                        id="registerCategory"
                        name="category_id"
                        class="<?php echo isset($fieldErrors['category']) ? 'invalid' : ''; ?>"
                        aria-invalid="<?php echo isset($fieldErrors['category']) ? 'true' : 'false'; ?>"
                        aria-describedby="registerCategoryError registerCategoryHint"
                        required
                    >
                        <option value="" disabled <?php echo $selectedCategoryExists ? '' : 'selected'; ?>>Select your category</option>
                        <?php foreach ($categories as $category): ?>
                            <option
                                value="<?php echo ubms_e($category['category_id']); ?>"
                                <?php echo $registrationValues['category_id'] === (string) $category['category_id'] ? 'selected' : ''; ?>
                            >
                                <?php echo ubms_e($category['category_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <?php if (empty($categories)): ?>
                        <p class="field-warning" id="registerCategoryHint">
                            No active categories are available. Registration is unavailable until a category is activated.
                        </p>
                    <?php endif; ?>

                    <p class="field-error" id="registerCategoryError" role="alert" <?php echo isset($fieldErrors['category']) ? '' : 'hidden'; ?>><?php echo ubms_e($fieldErrors['category'] ?? ''); ?></p>

                </div>

                <div class="form-group">

                    <label for="registerPassword">
                        Password
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="registerPassword"
                            name="password"
                            placeholder="Create a password"
                            minlength="8"
                            maxlength="72"
                            autocomplete="new-password"
                            class="<?php echo isset($fieldErrors['password']) ? 'invalid' : ''; ?>"
                            aria-invalid="<?php echo isset($fieldErrors['password']) ? 'true' : 'false'; ?>"
                            aria-describedby="passwordGuidance registerPasswordError"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('registerPassword', this)"
                            aria-label="Show password"
                        >
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-eye"></use></svg>
                        </button>

                    </div>

                    <p class="field-hint" id="passwordGuidance">Use at least 8 characters, including a letter and a number (maximum 72 bytes).</p>
                    <p class="field-error" id="registerPasswordError" role="alert" <?php echo isset($fieldErrors['password']) ? '' : 'hidden'; ?>><?php echo htmlspecialchars($fieldErrors['password'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>

                </div>

                <div class="form-group">

                    <label for="confirmPassword">
                        Confirm Password
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="confirmPassword"
                            name="confirm_password"
                            placeholder="Confirm your password"
                            minlength="8"
                            maxlength="72"
                            autocomplete="new-password"
                            class="<?php echo isset($fieldErrors['confirm_password']) ? 'invalid' : ''; ?>"
                            aria-invalid="<?php echo isset($fieldErrors['confirm_password']) ? 'true' : 'false'; ?>"
                            aria-describedby="confirmPasswordError"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('confirmPassword', this)"
                            aria-label="Show password"
                        >
                            <svg class="icon-svg" aria-hidden="true"><use href="#icon-eye"></use></svg>
                        </button>

                    </div>

                    <p class="field-error" id="confirmPasswordError" role="alert" <?php echo isset($fieldErrors['confirm_password']) ? '' : 'hidden'; ?>><?php echo htmlspecialchars($fieldErrors['confirm_password'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>

                </div>

                <button
                    type="submit"
                    class="submit-button"
                    id="registerSubmitButton"
                    <?php echo empty($departments) || empty($categories) ? 'disabled' : ''; ?>
                >
                    Register
                </button>

            </form>

        </div>

    </section>

</div>

<script>

function showForm(type) {

    const loginForm = document.getElementById('loginForm');
    const registerForm = document.getElementById('registerForm');

    const loginTab = document.getElementById('loginTab');
    const registerTab = document.getElementById('registerTab');

    if (type === 'login') {

        loginForm.style.display = 'block';
        registerForm.style.display = 'none';

        loginTab.classList.add('active');
        registerTab.classList.remove('active');

    } else {

        loginForm.style.display = 'none';
        registerForm.style.display = 'block';

        registerTab.classList.add('active');
        loginTab.classList.remove('active');

    }

    document.querySelector('.form-scroll-area').scrollTop = 0;
}

function togglePassword(inputId, button) {

    const input = document.getElementById(inputId);
    const icon = button.querySelector('use');

    if (input.type === 'password') {

        input.type = 'text';

        icon.setAttribute('href', '#icon-eye-off');

        button.setAttribute('aria-label', 'Hide password');

    } else {

        input.type = 'password';

        icon.setAttribute('href', '#icon-eye');

        button.setAttribute('aria-label', 'Show password');

    }
}

function closeError() {

    const errorMessage = document.getElementById('errorMessage');

    if (errorMessage) {
        errorMessage.classList.add('hide');
    }
}

document.addEventListener('DOMContentLoaded', function () {

    const activeTab = <?php echo json_encode($activeTab); ?>;
    showForm(activeTab);

    const form = document.getElementById('loginForm');
    const emailInput = document.getElementById('loginEmail');
    const passwordInput = document.getElementById('loginPassword');
    const submitButton = document.getElementById('loginSubmitButton');
    let loginSubmitting = false;

    function setFieldError(input, errorId, message) {
        const errorElement = document.getElementById(errorId);

        input.setCustomValidity(message);
        input.classList.toggle('invalid', message !== '');
        input.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
        errorElement.textContent = message;
        errorElement.hidden = message === '';
    }

    function validateEmail() {
        emailInput.setCustomValidity('');
        emailInput.value = emailInput.value.trim();

        let message = '';
        if (emailInput.value === '') {
            message = 'Please enter your email address.';
        } else if (emailInput.validity.typeMismatch) {
            message = 'Please enter a valid email address.';
        } else if (emailInput.value.length > 254) {
            message = 'Your email address is too long.';
        }

        setFieldError(emailInput, 'loginEmailError', message);
        return message === '';
    }

    function validatePassword() {
        const message = passwordInput.value === ''
            ? 'Please enter your password.'
            : '';

        setFieldError(passwordInput, 'loginPasswordError', message);
        return message === '';
    }

    emailInput.addEventListener('input', validateEmail);
    emailInput.addEventListener('blur', validateEmail);
    passwordInput.addEventListener('input', validatePassword);

    form.addEventListener('invalid', function (event) {
        if (event.target === emailInput) {
            validateEmail();
        } else if (event.target === passwordInput) {
            validatePassword();
        }
    }, true);

    form.addEventListener('submit', function (event) {
        const emailValid = validateEmail();
        const passwordValid = validatePassword();

        if (!emailValid || !passwordValid) {
            event.preventDefault();
            const firstInvalid = form.querySelector('.invalid');
            if (firstInvalid) {
                firstInvalid.focus();
            }
            return;
        }

        if (loginSubmitting) {
            event.preventDefault();
            return;
        }

        loginSubmitting = true;
        submitButton.disabled = true;
        submitButton.textContent = 'Signing in...';
    });

});

document.addEventListener('DOMContentLoaded', function () {

    const form = document.getElementById('registerForm');
    const nameInput = document.getElementById('registerName');
    const emailInput = document.getElementById('registerEmail');
    const departmentInput = document.getElementById('registerDepartment');
    const categoryInput = document.getElementById('registerCategory');
    const passwordInput = document.getElementById('registerPassword');
    const confirmInput = document.getElementById('confirmPassword');
    const submitButton = document.getElementById('registerSubmitButton');
    let registrationSubmitting = false;

    function setFieldError(input, errorId, message) {
        const errorElement = document.getElementById(errorId);

        input.setCustomValidity(message);
        input.classList.toggle('invalid', message !== '');
        input.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
        errorElement.textContent = message;
        errorElement.hidden = message === '';
    }

    function normalizeName() {
        nameInput.value = nameInput.value.trim().replace(/\s+/gu, ' ');
    }

    function validateName() {
        const value = nameInput.value.trim().replace(/\s+/gu, ' ');
        const length = Array.from(value).length;
        let message = '';

        if (value === '') {
            message = 'Please enter your full name.';
        } else if (length < 2 || length > 100) {
            message = 'Your name must be between 2 and 100 characters.';
        } else if (!/^[\p{L}\p{M}]+(?:[ '\u2019-][\p{L}\p{M}]+)*$/u.test(value)) {
            message = 'Use letters, spaces, hyphens, or apostrophes only.';
        }

        setFieldError(nameInput, 'registerNameError', message);
        return message === '';
    }

    function validateEmail() {
        emailInput.setCustomValidity('');
        const value = emailInput.value.trim();
        emailInput.value = value;

        let message = '';
        if (value === '') {
            message = 'Please enter your email address.';
        } else if (emailInput.validity.typeMismatch) {
            message = 'Please enter a valid email address.';
        } else if (value.length > 254) {
            message = 'Your email address is too long.';
        }

        setFieldError(emailInput, 'registerEmailError', message);
        return message === '';
    }

    function validateDepartment() {
        const message = departmentInput.value === ''
            ? 'Please select a department.'
            : '';

        setFieldError(departmentInput, 'registerDepartmentError', message);
        return message === '';
    }

    function validateCategory() {
        const message = categoryInput.value === ''
            ? 'Please select a category.'
            : '';

        setFieldError(categoryInput, 'registerCategoryError', message);
        return message === '';
    }

    function updateSubmitAvailability() {
        const hasDepartments = departmentInput.querySelectorAll('option[value]:not([value=""])').length > 0;
        const hasCategories = categoryInput.querySelectorAll('option[value]:not([value=""])').length > 0;
        submitButton.disabled = !hasDepartments || !hasCategories;
    }

    function validatePassword() {
        const value = passwordInput.value;
        const length = Array.from(value).length;
        let message = '';

        if (value === '') {
            message = 'Please create a password.';
        } else if (length < 8) {
            message = 'Your password must be at least 8 characters long.';
        } else if (new TextEncoder().encode(value).length > 72) {
            message = 'Your password must not exceed 72 bytes.';
        } else if (!/\p{L}/u.test(value) || !/[0-9]/.test(value)) {
            message = 'Include at least one letter and one number in your password.';
        }

        setFieldError(passwordInput, 'registerPasswordError', message);
        return message === '';
    }

    function validateConfirmation(showRequired) {
        const value = confirmInput.value;
        let message = '';

        if (value === '' && showRequired) {
            message = 'Please confirm your password.';
        } else if (value !== '' && value !== passwordInput.value) {
            message = 'The passwords do not match.';
        }

        setFieldError(confirmInput, 'confirmPasswordError', message);
        return message === '';
    }

    function validateRegistration(showConfirmationRequired) {
        const checks = [
            validateName(),
            validateEmail(),
            validateDepartment(),
            validateCategory(),
            validatePassword(),
            validateConfirmation(showConfirmationRequired)
        ];

        return checks.every(Boolean);
    }

    nameInput.addEventListener('input', validateName);
    nameInput.addEventListener('blur', function () {
        normalizeName();
        validateName();
    });

    emailInput.addEventListener('input', validateEmail);
    emailInput.addEventListener('blur', validateEmail);
    departmentInput.addEventListener('change', function () {
        validateDepartment();
        updateSubmitAvailability();
    });
    categoryInput.addEventListener('change', function () {
        validateCategory();
        updateSubmitAvailability();
    });

    form.addEventListener('invalid', function (event) {
        if (event.target === nameInput) {
            validateName();
        } else if (event.target === emailInput) {
            validateEmail();
        } else if (event.target === departmentInput) {
            validateDepartment();
        } else if (event.target === categoryInput) {
            validateCategory();
        } else if (event.target === passwordInput) {
            validatePassword();
        } else if (event.target === confirmInput) {
            validateConfirmation(true);
        }
    }, true);

    passwordInput.addEventListener('input', function () {
        validatePassword();
        if (confirmInput.value !== '') {
            validateConfirmation(false);
        }
    });

    confirmInput.addEventListener('input', function () {
        validateConfirmation(true);
    });

    updateSubmitAvailability();

    form.addEventListener('submit', function (event) {
        normalizeName();

        if (!validateRegistration(true)) {
            event.preventDefault();
            const firstInvalid = form.querySelector('.invalid');
            if (firstInvalid) {
                firstInvalid.focus();
            }
            return;
        }

        if (registrationSubmitting) {
            event.preventDefault();
            return;
        }

        registrationSubmitting = true;
        submitButton.disabled = true;
        submitButton.textContent = 'Creating account...';
    });

});

</script>

</body>
</html>