<?php
session_start();
require_once __DIR__ . "/config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

if (empty($_SESSION["csrf_reset_password"])) {
    $_SESSION["csrf_reset_password"] = bin2hex(random_bytes(32));
}

$token = trim($_GET["token"] ?? $_POST["token"] ?? "");
$error = "";
$success = false;
$valid_reset = false;
$reset_id = 0;
$user_id = 0;

if ($token !== "" && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $token_hash = hash("sha256", $token);

    $lookup = $conn->prepare(
        "SELECT reset_id, user_id
         FROM password_resets
         WHERE token_hash = ?
           AND used_at IS NULL
           AND expires_at > NOW()
         LIMIT 1"
    );

    if ($lookup) {
        $lookup->bind_param("s", $token_hash);
        $lookup->execute();
        $record = $lookup->get_result()->fetch_assoc();
        $lookup->close();

        if ($record) {
            $valid_reset = true;
            $reset_id = (int)$record["reset_id"];
            $user_id = (int)$record["user_id"];
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_reset_password"], $csrf)) {
        $error = "Your session has expired. Please refresh the page and try again.";
    } elseif (!$valid_reset) {
        $error = "This password reset link is invalid, expired or has already been used.";
    } else {
        $password = $_POST["password"] ?? "";
        $confirm_password = $_POST["confirm_password"] ?? "";

        if (strlen($password) < 8) {
            $error = "Your password must contain at least 8 characters.";
        } elseif ($password !== $confirm_password) {
            $error = "The passwords do not match.";
        } else {
            $password_hash = password_hash($password, PASSWORD_DEFAULT);

            try {
                $conn->begin_transaction();

                // Re-check and consume the token inside the transaction to prevent reuse.
                $consume = $conn->prepare(
                    "UPDATE password_resets
                     SET used_at = NOW()
                     WHERE reset_id = ?
                       AND user_id = ?
                       AND used_at IS NULL
                       AND expires_at > NOW()"
                );

                if (!$consume) {
                    throw new Exception("Could not prepare reset token update.");
                }

                $consume->bind_param("ii", $reset_id, $user_id);
                $consume->execute();

                if ($consume->affected_rows !== 1) {
                    $consume->close();
                    throw new Exception("This password reset link is no longer valid.");
                }
                $consume->close();

                $update = $conn->prepare(
                    "UPDATE user SET password_hash = ? WHERE user_id = ? LIMIT 1"
                );

                if (!$update) {
                    throw new Exception("Could not prepare password update.");
                }

                $update->bind_param("si", $password_hash, $user_id);
                $update->execute();

                if ($update->affected_rows !== 1) {
                    $update->close();
                    throw new Exception("Unable to update the password for this account.");
                }
                $update->close();

                $conn->commit();
                $success = true;
                $valid_reset = false;
                unset($_SESSION["csrf_reset_password"]);
            } catch (Throwable $exception) {
                $conn->rollback();
                error_log("Password reset failed: " . $exception->getMessage());
                $error = "We could not reset your password. The link may have expired or already been used.";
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
    <title>Reset Password | EaseHome</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@500;600;700&family=Nunito:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <style>
        :root {
            --cream:#F5EEE5; --soft-cream:#FFFAF5; --olive:#65613F;
            --green:#8D8B4C; --brown:#6B403B; --muted:#927D76;
        }
        * { box-sizing:border-box; }
        body {
            min-height:100vh; margin:0; display:flex; align-items:center;
            justify-content:center; padding:24px; font-family:'Nunito',sans-serif;
            color:var(--brown);
            background:
                linear-gradient(rgba(245,238,229,.10),rgba(245,238,229,.10)),
                url("assets/images/easehome-login-bg.png") center/cover no-repeat fixed;
        }
        .reset-card {
            width:100%; max-width:510px; padding:42px;
            background:rgba(255,250,245,.97); border-radius:24px;
            box-shadow:0 18px 55px rgba(70,55,40,.20);
        }
        .brand { text-align:center; font-family:'Caveat',cursive; font-size:38px; font-weight:700; color:var(--olive); margin-bottom:12px; }
        h1 { text-align:center; font-size:27px; font-weight:900; margin-bottom:8px; }
        .intro { text-align:center; color:var(--muted); font-size:14px; margin-bottom:25px; }
        label { font-size:13px; font-weight:800; margin-bottom:8px; }
        .form-control { min-height:49px; border:1px solid #E5D8C9; border-radius:12px; padding:12px 15px; font-size:14px; }
        .form-control:focus { border-color:var(--green); box-shadow:0 0 0 3px rgba(141,139,76,.14); }
        .btn-ease { width:100%; min-height:49px; border:0; border-radius:12px; background:var(--olive); color:#fff; font-weight:900; }
        .btn-ease:hover { background:var(--green); color:#fff; }
        .notice { padding:13px 15px; border-radius:12px; background:#F4EBDD; color:var(--brown); font-size:13px; }
        .back { display:block; margin-top:22px; text-align:center; color:var(--olive); font-size:13px; font-weight:800; text-decoration:none; }
        .back:hover { color:var(--brown); }
        @media(max-width:520px) { .reset-card { padding:28px 22px; } }
    </style>
</head>
<body>
    <main class="reset-card">
        <div class="brand">⌂ EaseHome</div>

        <?php if ($success): ?>
            <h1>Password Updated!</h1>
            <p class="intro">Your EaseHome password has been changed successfully.</p>
            <div class="notice">You can now log in using your new password.</div>
            <a class="btn btn-ease mt-3 d-flex align-items-center justify-content-center text-decoration-none" href="login.php">Go to Log In</a>

        <?php elseif (!$valid_reset): ?>
            <h1>Reset Link Unavailable</h1>
            <p class="intro">This password reset link is invalid, expired or has already been used.</p>
            <div class="notice">Please request a new password reset link.</div>
            <a class="btn btn-ease mt-3 d-flex align-items-center justify-content-center text-decoration-none" href="forgot_password.php">Request New Link</a>

        <?php else: ?>
            <h1>Create New Password</h1>
            <p class="intro">Choose a new password for your EaseHome account.</p>

            <?php if ($error !== ""): ?>
                <div class="notice mb-3" role="alert"><?php echo e($error); ?></div>
            <?php endif; ?>

            <form method="POST" action="reset_password.php">
                <input type="hidden" name="token" value="<?php echo e($token); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION["csrf_reset_password"]); ?>">

                <div class="mb-3">
                    <label for="password">New Password</label>
                    <input class="form-control" type="password" id="password" name="password"
                           minlength="8" required autocomplete="new-password"
                           placeholder="Enter your new password">
                </div>

                <div class="mb-3">
                    <label for="confirm_password">Confirm New Password</label>
                    <input class="form-control" type="password" id="confirm_password" name="confirm_password"
                           minlength="8" required autocomplete="new-password"
                           placeholder="Re-enter your new password">
                </div>

                <button type="submit" class="btn btn-ease">Update Password</button>
            </form>
        <?php endif; ?>

        <a class="back" href="login.php">← Back to Log In</a>
    </main>
</body>
</html>
<?php $conn->close(); ?>
