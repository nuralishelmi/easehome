<?php
session_start();

require_once __DIR__ . "/config/database.php";

const REMEMBER_COOKIE_NAME = "easehome_remember";
const REMEMBER_DAYS = 30;

function rememberCookieOptions($expires) {
    $is_https = (
        !empty($_SERVER["HTTPS"]) &&
        $_SERVER["HTTPS"] !== "off"
    );

    $cookie_path = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"])), "/");
    if ($cookie_path === "" || $cookie_path === ".") {
        $cookie_path = "/";
    } else {
        $cookie_path .= "/";
    }

    return [
        "expires" => $expires,
        "path" => $cookie_path,
        "secure" => $is_https,
        "httponly" => true,
        "samesite" => "Lax"
    ];
}

function clearRememberCookie() {
    setcookie(
        REMEMBER_COOKIE_NAME,
        "",
        rememberCookieOptions(time() - 3600)
    );
    unset($_COOKIE[REMEMBER_COOKIE_NAME]);
}

function revokeRememberToken($conn, $selector) {
    if (!is_string($selector) || !preg_match('/^[a-f0-9]{24}$/', $selector)) {
        return;
    }

    $stmt = $conn->prepare("DELETE FROM remember_tokens WHERE selector = ?");
    if ($stmt) {
        $stmt->bind_param("s", $selector);
        $stmt->execute();
        $stmt->close();
    }
}

function issueRememberToken($conn, $user_id) {
    if (!empty($_COOKIE[REMEMBER_COOKIE_NAME])) {
        $parts = explode(":", $_COOKIE[REMEMBER_COOKIE_NAME], 2);
        if (count($parts) === 2) {
            revokeRememberToken($conn, $parts[0]);
        }
    }

    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $validator_hash = hash("sha256", $validator);
    $expires_timestamp = time() + (REMEMBER_DAYS * 24 * 60 * 60);
    $expires_sql = date("Y-m-d H:i:s", $expires_timestamp);

    $stmt = $conn->prepare(
        "INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at)
         VALUES (?, ?, ?, ?)"
    );

    if (!$stmt) {
        throw new Exception("Could not prepare Remember Me token.");
    }

    $stmt->bind_param("isss", $user_id, $selector, $validator_hash, $expires_sql);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new Exception("Could not save Remember Me token.");
    }
    $stmt->close();

    setcookie(
        REMEMBER_COOKIE_NAME,
        $selector . ":" . $validator,
        rememberCookieOptions($expires_timestamp)
    );
}

function restoreRememberedLogin($conn) {
    if (!empty($_SESSION["user_id"]) || empty($_COOKIE[REMEMBER_COOKIE_NAME])) {
        return;
    }

    $parts = explode(":", $_COOKIE[REMEMBER_COOKIE_NAME], 2);

    if (
        count($parts) !== 2 ||
        !preg_match('/^[a-f0-9]{24}$/', $parts[0]) ||
        !preg_match('/^[a-f0-9]{64}$/', $parts[1])
    ) {
        clearRememberCookie();
        return;
    }

    [$selector, $validator] = $parts;

    $stmt = $conn->prepare(
        "SELECT rt.user_id, rt.validator_hash, u.full_name, u.email, u.role
         FROM remember_tokens rt
         INNER JOIN user u ON u.user_id = rt.user_id
         WHERE rt.selector = ?
           AND rt.expires_at > NOW()
         LIMIT 1"
    );

    if (!$stmt) {
        error_log("Remember Me lookup prepare failed: " . $conn->error);
        return;
    }

    $stmt->bind_param("s", $selector);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$record || !hash_equals($record["validator_hash"], hash("sha256", $validator))) {
        revokeRememberToken($conn, $selector);
        clearRememberCookie();
        return;
    }

    if (!in_array($record["role"], ["customer", "provider", "admin"], true)) {
        revokeRememberToken($conn, $selector);
        clearRememberCookie();
        return;
    }

    $new_validator = bin2hex(random_bytes(32));
    $new_validator_hash = hash("sha256", $new_validator);
    $new_expiry = time() + (REMEMBER_DAYS * 24 * 60 * 60);
    $new_expiry_sql = date("Y-m-d H:i:s", $new_expiry);

    $update = $conn->prepare(
        "UPDATE remember_tokens
         SET validator_hash = ?, expires_at = ?, last_used_at = NOW()
         WHERE selector = ?"
    );

    if (!$update) {
        error_log("Remember Me rotation prepare failed: " . $conn->error);
        return;
    }

    $update->bind_param("sss", $new_validator_hash, $new_expiry_sql, $selector);

    if (!$update->execute() || $update->affected_rows !== 1) {
        $update->close();
        clearRememberCookie();
        return;
    }
    $update->close();

    session_regenerate_id(true);
    $_SESSION["user_id"] = $record["user_id"];
    $_SESSION["full_name"] = $record["full_name"];
    $_SESSION["email"] = $record["email"];
    $_SESSION["role"] = $record["role"];

    setcookie(
        REMEMBER_COOKIE_NAME,
        $selector . ":" . $new_validator,
        rememberCookieOptions($new_expiry)
    );
}

function redirectByRole($role) {
    if ($role === "customer") {
        header("Location: customer/dashboard.php");
        exit();
    } elseif ($role === "provider") {
        header("Location: provider/dashboard.php");
        exit();
    } elseif ($role === "admin") {
        header("Location: admin/dashboard.php");
        exit();
    }
}

$error = "";

restoreRememberedLogin($conn);

if (!empty($_SESSION["user_id"])) {
    redirectByRole($_SESSION["role"] ?? "");
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";
    $remember = isset($_POST["remember"]) && $_POST["remember"] === "1";

    if ($email === "" || $password === "") {
        $error = "Please enter your email address and password.";
    } else {
        $stmt = $conn->prepare(
            "SELECT user_id, full_name, email, password_hash, role
             FROM user
             WHERE email = ?
             LIMIT 1"
        );

        if (!$stmt) {
            error_log("Login query prepare failed: " . $conn->error);
            $error = "Something went wrong. Please try again.";
        } else {
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 1) {
                $user = $result->fetch_assoc();

                if (password_verify($password, $user["password_hash"])) {
                    if (!in_array($user["role"], ["customer", "provider", "admin"], true)) {
                        $error = "Invalid account role.";
                    } else {
                        session_regenerate_id(true);

                        $_SESSION["user_id"] = $user["user_id"];
                        $_SESSION["full_name"] = $user["full_name"];
                        $_SESSION["email"] = $user["email"];
                        $_SESSION["role"] = $user["role"];

                        clearRememberCookie();

                        if ($remember) {
                            try {
                                issueRememberToken($conn, (int)$user["user_id"]);
                            } catch (Throwable $exception) {
                                error_log("Remember Me could not be enabled: " . $exception->getMessage());
                                $error = "You are logged in, but Remember Me could not be enabled. Please check the remember_tokens table.";
                            }
                        }

                        if ($error === "") {
                            redirectByRole($user["role"]);
                        }
                    }
                } else {
                    $error = "Invalid email or password.";
                }
            } else {
                $error = "Invalid email or password.";
            }

            $stmt->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link href="assets/css/style.css" rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <style>

        :root {
            --cream: #F5EEE5;
            --soft-cream: #FFFAF0;
            --olive: #4B281E;
            --green: #8A5A46;
            --yellow: #C1BC77;
            --pink: #F7DDD5;
            --brown: #55291F;
            --muted: #8B7772;
            --border: #EAE1DC;
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
        }

        body.login-page {
            margin: 0;
            min-height: 100vh;
            font-family: 'Nunito', sans-serif;
            background: var(--cream);
            color: var(--brown);
        }

        a {
            text-decoration: none;
        }

        .login-main {
            position: relative;
            isolation: isolate;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 30px 4.2%;
            overflow: hidden;

            background:
                linear-gradient(
                    rgba(245,238,229,0.08),
                    rgba(245,238,229,0.08)
                ),
                url("assets/images/easehome-login-bg.png") center / cover no-repeat fixed;

        }

        .login-main::before {
            content: "";
            position: absolute;
            width: 360px;
            height: 360px;
            border-radius: 50%;
            background: rgba(255,250,245,0.18);
            top: -190px;
            left: -100px;
            z-index: -1;
        }

        .login-main::after {
            content: "";
            position: absolute;
            width: 420px;
            height: 420px;
            border-radius: 50%;
            background: rgba(247,221,213,0.20);
            bottom: -240px;
            right: -120px;
            z-index: -1;
        }

        .login-container {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 1312px;
            height: min(750px, calc(100vh - 80px));
            min-height: 620px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            background: var(--soft-cream);
            border: 1px solid rgba(75,40,30,0.12);
            border-radius: 22px;
            overflow: hidden;

            box-shadow:
                0 20px 55px rgba(75,40,30,0.16),
                0 5px 15px rgba(107,64,59,0.04);
        }

        .login-left {
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 38px 45px;
            color: #FFFFFF;

            background:
                radial-gradient(
                    circle at 95% 8%,
                    rgba(247,221,213,0.13),
                    transparent 30%
                ),
                radial-gradient(
                    circle at 5% 100%,
                    rgba(193,150,105,0.18),
                    transparent 28%
                ),
                var(--olive);
        }

        .login-left::before {
            content: "";
            position: absolute;
            width: 350px;
            height: 350px;
            border-radius: 50%;
            background: rgba(247,221,213,0.13);
            top: -140px;
            right: -140px;
        }

        .login-left::after {
            content: "";
            position: absolute;
            width: 280px;
            height: 280px;
            border-radius: 50%;
            background: rgba(193,150,105,0.16);
            bottom: -130px;
            left: -100px;
        }

        .login-left-content,
        .login-left-footer {
            position: relative;
            z-index: 2;
        }

        .login-left-logo {
            color: #FFFFFF;
            font-family: 'Caveat', cursive;
            font-size: 35px;
            font-weight: 700;
            margin: 0;
        }

        .login-left-logo i {
            margin-right: 7px;
            color: var(--pink);
        }

        .login-welcome {
            margin-top: 25px;
        }

        .login-welcome h1 {
            color: #FFFFFF;
            font-family: 'Caveat', cursive;
            font-size: 45px;
            font-weight: 700;
            line-height: 1.05;
            margin-bottom: 12px;
        }

        .login-welcome p {
            color: var(--cream);
            font-size: 13px;
            line-height: 1.7;
            max-width: 380px;
        }

        .login-illustration {
            min-height: 115px;
            display: flex;
            justify-content: center;
            align-items: center;
            margin: 8px 0;
            position: relative;
            z-index: 2;
        }

        .house-icon {
            width: 110px;
            height: 110px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(247,221,213,0.13);
            border: 1px solid rgba(247,221,213,0.35);
            border-radius: 45% 45% 35% 35%;
            box-shadow: 0 15px 35px rgba(0,0,0,0.12);
        }

        .house-icon i {
            font-size: 65px;
            color: var(--pink);
        }

        .login-features {
            margin-top: 5px;
        }

        .login-feature {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 9px;
            color: var(--cream);
            font-size: 12px;
        }

        .login-feature i {
            color: var(--yellow);
            font-size: 17px;
        }

        .login-left-footer {
            color: #E9E1D2;
            font-size: 10px;
            margin-top: 10px;
        }

        .login-right {
            position: relative;
            overflow: hidden;
            padding: 42px 60px;
            display: flex;
            flex-direction: column;
            justify-content: center;

            background:
                radial-gradient(
                    circle at 95% 5%,
                    rgba(247,221,213,0.65),
                    transparent 30%
                ),
                radial-gradient(
                    circle at 5% 95%,
                    rgba(193,150,105,0.18),
                    transparent 28%
                ),
                var(--cream);
        }

        .login-right::before {
            content: "✦";
            position: absolute;
            top: 35px;
            right: 35px;
            font-size: 30px;
            color: rgba(138,90,70,0.22);
        }

        .login-right::after {
            content: "♡";
            position: absolute;
            bottom: 25px;
            right: 35px;
            font-size: 38px;
            color: rgba(107,64,59,0.13);
        }

        .login-form-heading,
        .login-right form,
        .login-right .login-divider,
        .login-right .login-signup,
        .login-right .login-error {
            position: relative;
            z-index: 2;
        }

        .login-form-heading {
            text-align: center;
            margin-bottom: 22px;
        }

        .login-form-heading h2 {
            color: var(--brown);
            font-family: 'Caveat', cursive;
            font-size: 41px;
            font-weight: 700;
            margin-bottom: 4px;
        }

        .login-form-heading p {
            color: var(--muted);
            font-size: 12px;
            margin: 0;
        }

        .login-error {
            padding: 10px 13px;
            font-size: 12px;
            border-radius: 10px;
            margin-bottom: 14px;
        }

        .login-input-group {
            position: relative;
            margin-bottom: 13px;
        }

        .login-input-group .input-icon {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--green);
            font-size: 16px;
            pointer-events: none;
        }

        .login-input-group input {
            width: 100%;
            height: 45px;
            padding: 10px 45px;
            border: 1px solid #E5D9CB;
            border-radius: 10px;
            background: var(--soft-cream);
            font-family: 'Nunito', sans-serif;
            font-size: 12px;
            color: var(--brown);
            outline: none;
            transition: 0.2s;
        }

        .login-input-group input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(138,90,70,0.16);
        }

        .login-input-group input::placeholder {
            color: #A4938A;
        }

        .password-toggle {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: var(--green);
            cursor: pointer;
            font-size: 16px;
        }

        .login-options {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 4px 0 17px;
            font-size: 11px;
        }

        .remember-label {
            display: flex;
            align-items: center;
            gap: 7px;
            color: var(--brown);
        }

        .remember-label input {
            width: 16px;
            height: 16px;
            accent-color: var(--olive);
        }

        .forgot-password {
            color: var(--green);
            font-weight: 700;
        }

        .forgot-password:hover {
            color: var(--olive);
            text-decoration: underline;
        }

        .login-submit-btn {
            width: 100%;
            height: 45px;
            background: var(--olive);
            color: #FFFFFF;
            border: none;
            border-radius: 10px;
            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            font-weight: 800;
            transition: 0.2s ease;
        }

        .login-submit-btn:hover {
            background: var(--green);
            color: #FFFFFF;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(75,40,30,0.18);
        }

        .login-divider {
            display: flex;
            align-items: center;
            gap: 15px;
            margin: 18px 0 13px;
            color: #A4938A;
            font-size: 11px;
        }

        .login-divider::before,
        .login-divider::after {
            content: "";
            flex: 1;
            height: 1px;
            background: #E5D9CB;
        }

        .login-signup {
            text-align: center;
            font-size: 12px;
            color: var(--muted);
        }

        .login-signup a {
            color: var(--green);
            font-weight: 800;
            margin-left: 5px;
        }

        .login-signup a:hover {
            color: var(--olive);
            text-decoration: underline;
        }

        @media (max-width: 900px) {

            .login-main {
                padding: 24px;
            }

            .login-container {
                max-width: 760px;
                height: min(680px, calc(100vh - 48px));
                min-height: 560px;
            }

            .login-left {
                padding: 28px;
            }

            .login-right {
                padding: 30px;
            }

            .login-welcome h1 {
                font-size: 40px;
            }
        }

        @media (max-width: 650px) {

            .login-main {
                min-height: 100vh;
                padding: 20px 14px;
            }

            .login-container {
                max-width: 430px;
                height: auto;
                min-height: 0;
                grid-template-columns: 1fr;
            }

            .login-left {
                min-height: 210px;
                padding: 23px;
            }

            .login-left-logo {
                font-size: 31px;
            }

            .login-welcome {
                margin-top: 17px;
            }

            .login-welcome h1 {
                font-size: 36px;
                margin-bottom: 8px;
            }

            .login-welcome p {
                font-size: 12px;
                margin-bottom: 0;
            }

            .login-illustration,
            .login-features,
            .login-left-footer {
                display: none;
            }

            .login-right {
                padding: 28px 23px;
            }

            .login-form-heading {
                margin-bottom: 20px;
            }

            .login-form-heading h2 {
                font-size: 36px;
            }

            .login-main::before {
                width: 220px;
                height: 220px;
                top: -120px;
                left: -100px;
            }

            .login-main::after {
                width: 250px;
                height: 250px;
                bottom: -140px;
                right: -100px;
            }

            .login-right::before {
                top: 15px;
                right: 18px;
                font-size: 22px;
            }

            .login-right::after {
                bottom: 12px;
                right: 18px;
                font-size: 28px;
            }
        }

        @media (max-width: 380px) {

            .login-options {
                font-size: 10px;
            }

            .login-right {
                padding: 24px 18px;
            }
        }

        @media (min-width: 651px) and (max-height: 750px) {

            .login-main {
                padding: 10px 20px;
            }

            .login-container {
                height: calc(100vh - 100px);
                min-height: 460px;
            }

            .login-left {
                padding: 20px 30px;
            }

            .login-right {
                padding: 20px 38px;
            }

            .login-welcome {
                margin-top: 15px;
            }

            .login-welcome h1 {
                font-size: 37px;
            }

            .login-illustration {
                min-height: 80px;
                margin: 4px 0;
            }

            .house-icon {
                width: 80px;
                height: 80px;
            }

            .house-icon i {
                font-size: 48px;
            }

            .login-form-heading {
                margin-bottom: 14px;
            }

            .login-divider {
                margin: 12px 0 9px;
            }
        }

    </style>

</head>

<body class="login-page">

    <main class="login-main">

        <div class="login-container">

            <section class="login-left">

                <div class="login-left-content">

                    <h2 class="login-left-logo">
                        <i class="bi bi-house-heart-fill"></i>
                        EaseHome
                    </h2>

                    <div class="login-welcome">

                        <h1>
                            Your Home,<br>
                            Our Priority.
                        </h1>

                        <p>
                            Make home maintenance easier with
                            reliable services and trusted professionals.
                            Everything your home needs, all in one place.
                        </p>

                    </div>

                    <div class="login-illustration">

                        <div class="house-icon">
                            <i class="bi bi-house-heart-fill"></i>
                        </div>

                    </div>

                    <div class="login-features">

                        <div class="login-feature">
                            <i class="bi bi-check-circle-fill"></i>
                            <span>Find trusted service providers</span>
                        </div>

                        <div class="login-feature">
                            <i class="bi bi-calendar-check-fill"></i>
                            <span>Manage your home services easily</span>
                        </div>

                        <div class="login-feature">
                            <i class="bi bi-shield-check"></i>
                            <span>A simpler home maintenance experience</span>
                        </div>

                    </div>

                </div>

                <div class="login-left-footer">
                    © <?= date("Y") ?> EaseHome. All rights reserved.
                </div>

            </section>

            <section class="login-right">

                <div class="login-form-heading">

                    <h2>Welcome Back!</h2>

                    <p>Log in to your EaseHome account.</p>

                </div>

                <?php if (!empty($error)): ?>

                    <div class="alert alert-danger login-error">

                        <i class="bi bi-exclamation-circle me-2"></i>

                        <?= htmlspecialchars($error) ?>

                    </div>

                <?php endif; ?>

                <form method="POST" action="">

                    <div class="login-input-group">

                        <i class="bi bi-envelope input-icon"></i>

                        <input
                            type="email"
                            name="email"
                            placeholder="Email Address"
                            value="<?= htmlspecialchars($_POST["email"] ?? "") ?>"
                            autocomplete="email"
                            required
                        >

                    </div>

                    <div class="login-input-group">

                        <i class="bi bi-lock input-icon"></i>

                        <input
                            type="password"
                            name="password"
                            id="loginPassword"
                            placeholder="Password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            onclick="togglePassword()"
                            aria-label="Show or hide password"
                        >

                            <i class="bi bi-eye" id="passwordIcon"></i>

                        </button>

                    </div>

                    <div class="login-options">

                        <label class="remember-label">

                            <input
                                type="checkbox"
                                name="remember"
                                value="1"
                                <?= isset($_POST["remember"]) ? "checked" : "" ?>
                            >

                            Remember me

                        </label>

                        <a href="forgot_password.php"> Forgot Password?</a>

                        </a>

                    </div>

                    <button type="submit" class="login-submit-btn">
                        Log In
                    </button>

                </form>

                <div class="login-divider">
                    <span>or</span>
                </div>

                <div class="login-signup">

                    Don't have an account?

                    <a href="register.php">
                        Sign Up
                    </a>

                </div>

            </section>

        </div>

    </main>

    <script>

        function togglePassword() {

            const passwordInput =
                document.getElementById("loginPassword");

            const passwordIcon =
                document.getElementById("passwordIcon");

            if (passwordInput.type === "password") {

                passwordInput.type = "text";

                passwordIcon.classList.remove("bi-eye");
                passwordIcon.classList.add("bi-eye-slash");

            } else {

                passwordInput.type = "password";

                passwordIcon.classList.remove("bi-eye-slash");
                passwordIcon.classList.add("bi-eye");

            }
        }

    </script>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
