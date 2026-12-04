<?php
session_start();
require_once __DIR__ . "/config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

if (empty($_SESSION["csrf_forgot_password"])) {
    $_SESSION["csrf_forgot_password"] = bin2hex(random_bytes(32));
}

$message = "";
$reset_link = "";
$email_value = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $email_value = trim($_POST["email"] ?? "");
    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_forgot_password"], $csrf)) {
        $message = "Your session has expired. Please refresh the page and try again.";
    } elseif (!filter_var($email_value, FILTER_VALIDATE_EMAIL)) {
        $message = "Please enter a valid email address.";
    } else {
        $stmt = $conn->prepare("SELECT user_id FROM user WHERE email = ? LIMIT 1");

        if (!$stmt) {
            error_log("Forgot password lookup failed: " . $conn->error);
            $message = "Something went wrong. Please try again.";
        } else {
            $stmt->bind_param("s", $email_value);
            $stmt->execute();
            $result = $stmt->get_result();
            $account = $result->fetch_assoc();
            $stmt->close();

            // Use a generic message to avoid exposing whether an email is registered.
            $message = "If an account exists for that email, a password reset link has been generated.";

            if ($account) {
                $user_id = (int)$account["user_id"];

                // Invalidate any earlier unused reset links for this account.
                $invalidate = $conn->prepare(
                    "UPDATE password_resets SET used_at = NOW()
                     WHERE user_id = ? AND used_at IS NULL"
                );

                if ($invalidate) {
                    $invalidate->bind_param("i", $user_id);
                    $invalidate->execute();
                    $invalidate->close();
                }

                // The raw token is only shown in the local testing link.
                $raw_token = bin2hex(random_bytes(32));
                $token_hash = hash("sha256", $raw_token);

                $insert = $conn->prepare(
                    "INSERT INTO password_resets (user_id, token_hash, expires_at)
                     VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))"
                );

                if ($insert) {
                    $insert->bind_param("is", $user_id, $token_hash);

                    if ($insert->execute()) {
                        $insert->close();

                        $is_https = (
                            !empty($_SERVER["HTTPS"]) &&
                            $_SERVER["HTTPS"] !== "off"
                        );

                        $scheme = $is_https ? "https" : "http";
                        $host = $_SERVER["HTTP_HOST"] ?? "localhost";
                        $project_path = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"])), "/");

                        if ($project_path === "." || $project_path === "/") {
                            $project_path = "";
                        }

                        $reset_link = $scheme . "://" . $host . $project_path .
                            "/reset_password.php?token=" . urlencode($raw_token);
                    } else {
                        error_log("Forgot password token insert failed: " . $insert->error);
                        $insert->close();
                        $message = "Unable to generate a reset link right now. Please try again.";
                    }
                } else {
                    error_log("Forgot password insert prepare failed: " . $conn->error);
                    $message = "Unable to generate a reset link right now. Please try again.";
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
    <title>Forgot Password | EaseHome</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;600;700&family=Nunito:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <style>
        :root {
            --cream:#F5EEE5; --soft-cream:#FFFAF5; --olive:#65613F;
            --green:#8D8B4C; --pink:#F7DDD5; --brown:#6B403B;
            --muted:#927D76; --border:#EAE1DC;
        }
        * { box-sizing:border-box; }
        body {
            min-height:100vh; margin:0; display:flex; align-items:center;
            justify-content:center; padding:24px;
            font-family:'Nunito',sans-serif; color:var(--brown);
            background:
                linear-gradient(rgba(245,238,229,.10),rgba(245,238,229,.10)),
                url("assets/images/easehome-login-bg.png") center/cover no-repeat fixed;
        }
        .reset-card {
            width:100%; max-width:510px; padding:42px;
            background:rgba(255,250,245,.97); border:1px solid rgba(255,255,255,.7);
            border-radius:24px; box-shadow:0 18px 55px rgba(70,55,40,.20);
        }
        .brand {
            text-align:center; font-family:'Caveat',cursive; font-size:38px;
            font-weight:700; color:var(--olive); margin-bottom:12px;
        }
        h1 { text-align:center; font-size:27px; font-weight:900; margin-bottom:8px; }
        .intro { text-align:center; color:var(--muted); font-size:14px; margin-bottom:26px; }
        label { font-size:13px; font-weight:800; margin-bottom:8px; }
        .form-control {
            min-height:49px; border:1px solid #E5D8C9; border-radius:12px;
            background:#fff; padding:12px 15px; font-size:14px;
        }
        .form-control:focus { border-color:var(--green); box-shadow:0 0 0 3px rgba(141,139,76,.14); }
        .btn-ease {
            width:100%; min-height:49px; border:0; border-radius:12px;
            background:var(--olive); color:#fff; font-weight:900;
        }
        .btn-ease:hover { background:var(--green); color:#fff; }
        .notice {
            padding:13px 15px; border-radius:12px; background:#F4EBDD;
            color:var(--brown); font-size:13px; overflow-wrap:anywhere;
        }
        .local-link {
            display:block; margin-top:10px; padding:12px;
            border-radius:10px; background:#fff; border:1px dashed var(--green);
            color:var(--olive); font-size:12px; overflow-wrap:anywhere;
        }
        .back { display:block; margin-top:22px; text-align:center; color:var(--olive); font-size:13px; font-weight:800; text-decoration:none; }
        .back:hover { color:var(--brown); }
        @media(max-width:520px) { .reset-card { padding:28px 22px; } }
    </style>
</head>
<body>
    <main class="reset-card">
        <div class="brand">⌂ EaseHome</div>
        <h1>Forgot Password?</h1>
        <p class="intro">Enter your registered email address to generate a password reset link.</p>

        <?php if ($message !== ""): ?>
            <div class="notice mb-3" role="status"><?php echo e($message); ?></div>
        <?php endif; ?>

        <?php if ($reset_link !== ""): ?>
            <div class="notice mb-3">
                <strong>Local testing reset link</strong>
                <p class="mb-1 mt-2">This link expires in 30 minutes and can only be used once.</p>
                <a class="local-link" href="<?php echo e($reset_link); ?>"><?php echo e($reset_link); ?></a>
                <a class="btn btn-ease mt-3" href="<?php echo e($reset_link); ?>">Open Reset Password Page</a>
            </div>
        <?php endif; ?>

        <form method="POST" action="forgot_password.php">
            <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION["csrf_forgot_password"]); ?>">
            <div class="mb-3">
                <label for="email">Email Address</label>
                <input class="form-control" type="email" id="email" name="email"
                       placeholder="Enter your registered email" value="<?php echo e($email_value); ?>"
                       required autocomplete="email">
            </div>
            <button type="submit" class="btn btn-ease">Generate Reset Link</button>
        </form>

        <a class="back" href="login.php">← Back to Log In</a>
    </main>
</body>
</html>
<?php $conn->close(); ?>
