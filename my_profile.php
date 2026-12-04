
<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

// CUSTOMER LOGIN CHECK
if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../login.php");
    exit();
}

$user_id = (int)$_SESSION["user_id"];
$unread_notifications = getUnreadNotificationCount($conn, $user_id);

// Retrieve the latest five notifications for the dropdown.
$notification_stmt = $conn->prepare("
    SELECT notification_id, title, message, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 5
");
$notification_stmt->bind_param("i", $user_id);
$notification_stmt->execute();
$recent_notifications = $notification_stmt->get_result();

$success = "";
$error = "";

// Handle notification mark-as-read separately from the profile form.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_notification"])) {
    $csrf_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
        die("Invalid request. Please refresh the page.");
    }

    $notification_id = (int)($_POST["notification_id"] ?? 0);

    if ($notification_id > 0) {
        $notification_update = $conn->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE notification_id = ?
            AND user_id = ?
        ");
        $notification_update->bind_param("ii", $notification_id, $user_id);
        $notification_update->execute();
        $notification_update->close();
    }

    header("Location: my_profile.php");
    exit();
}

// HANDLE PROFILE UPDATE
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $full_name = trim($_POST["full_name"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $phone_number = trim($_POST["phone_number"] ?? "");

    if ($full_name === "" || $email === "" || $phone_number === "") {

        $error = "Please complete all fields.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error = "Please enter a valid email address.";

    } else {

        // CHECK DUPLICATE EMAIL
        $check_sql = "
            SELECT user_id
            FROM user
            WHERE email = ?
            AND user_id != ?
        ";

        $check_stmt = $conn->prepare($check_sql);
        $check_stmt->bind_param("si", $email, $user_id);
        $check_stmt->execute();

        $check_result = $check_stmt->get_result();

        if ($check_result->num_rows > 0) {

            $error = "This email address is already registered.";

        } else {

            // UPDATE USER PROFILE
            $update_sql = "
                UPDATE user
                SET full_name = ?,
                    email = ?,
                    phone_number = ?
                WHERE user_id = ?
            ";

            $update_stmt = $conn->prepare($update_sql);

            $update_stmt->bind_param(
                "sssi",
                $full_name,
                $email,
                $phone_number,
                $user_id
            );

            if ($update_stmt->execute()) {

                $_SESSION["full_name"] = $full_name;

                $success = "Your profile has been updated successfully.";

            } else {

                $error = "Unable to update your profile. Please try again.";

            }

            $update_stmt->close();
        }

        $check_stmt->close();
    }
}

// GET UPDATED USER INFORMATION
$sql = "
    SELECT
        full_name,
        email,
        phone_number,
        role,
        created_at
    FROM user
    WHERE user_id = ?
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();

$result = $stmt->get_result();
$user = $result->fetch_assoc();

if (!$user) {
    die("User profile not found.");
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <style>

        :root {
            --eh-cream: #fff7e9;
            --eh-paper: #fffdf8;
            --eh-burgundy: #55201d;
            --eh-ink: #542b27;
            --eh-muted: #8b7068;
            --eh-pink: #e9c7c5;
            --eh-dusty: #bd8589;
            --eh-butter: #e9ddaf;
            --eh-sage: #8d9366;
            --eh-blue: #d9dce5;
            --eh-line: #eadfce;
            --eh-shadow: 0 8px 24px rgba(85, 32, 29, .07);

            /* Existing page variables mapped to the shared dashboard palette. */
            --cream: var(--eh-cream);
            --soft-cream: var(--eh-paper);
            --brown: var(--eh-burgundy);
            --brown-soft: #70423c;
            --blue: var(--eh-sage);
            --blue-soft: var(--eh-blue);
            --pink: var(--eh-dusty);
            --pink-soft: #f3dfdc;
            --muted: var(--eh-muted);
            --border: var(--eh-line);
            --white: #FFFFFF;
            --success-bg: #edf0e3;
            --success-text: #667044;
            --danger-bg: #f8e9e6;
            --danger-text: #984e4b;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--cream);
            color: var(--brown);
            font-family: 'Nunito', sans-serif;
        }

        a { text-decoration: none; }

        /* CUSTOMER NAVIGATION: EXACT ADMIN DASHBOARD NAVIGATION STYLE */
.admin-topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    display: grid !important;
    grid-template-columns: 1fr auto 1fr !important;
    align-items: center !important;
    gap: 24px !important;
    width: 100% !important;
    min-height: 57px !important;
    padding: 7px 4.5% !important;
    margin: 0 !important;
    background: #fffdf8 !important;
    border-bottom: 1px solid #eadfce !important;
    box-shadow: none !important;
}
.admin-brand {
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    width: fit-content !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #55201d !important;
    white-space: nowrap !important;
    text-decoration: none !important;
}
.admin-brand span {
    color: #55201d !important;
    font-family: 'Caveat', cursive !important;
    font-size: 31px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
.admin-brand i { color: #55201d !important; font-size: 19px !important; }
.admin-navlinks {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: clamp(13px, 2vw, 27px) !important;
    white-space: nowrap !important;
}
.admin-navlinks a {
    position: relative !important;
    padding: 0 !important;
    color: #55201d !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: .65px !important;
    line-height: 1.2 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
    transition: color .2s ease !important;
}
.admin-navlinks a:hover,
.admin-navlinks a.active { color: #8d9366 !important; }
.admin-navlinks a.active::after {
    content: "" !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: -8px !important;
    height: 2px !important;
    background: #bd8589 !important;
}
.admin-navright {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 9px !important;
    margin: 0 !important;
    padding: 0 !important;
}
.admin-navright > a,
.admin-navright > .notification-wrapper > .top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 31px !important;
    height: 31px !important;
    min-width: 31px !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e9c7c5 !important;
    color: #55201d !important;
    font-size: 14px !important;
    text-decoration: none !important;
    box-shadow: none !important;
    transition: background .2s ease, color .2s ease !important;
}
.admin-navright > a:hover,
.admin-navright > .notification-wrapper > .top-icon:hover {
    background: #d9dce5 !important;
    color: #55201d !important;
}
.admin-navright > a i,
.admin-navright > .notification-wrapper > .top-icon i { font-size: 15px !important; }
@media (max-width: 1100px) {
    .admin-topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .admin-navlinks { gap: 13px !important; }
}
@media (max-width: 850px) {
    .admin-topbar { display: flex !important; flex-wrap: wrap !important; justify-content: space-between !important; padding: 11px 18px !important; }
    .admin-navlinks { order: 3 !important; width: 100% !important; justify-content: center !important; flex-wrap: wrap !important; gap: 12px 20px !important; padding: 5px 0 3px !important; }
    .admin-navright { margin-left: auto !important; }
}
@media (max-width: 600px) {
    .admin-brand span { font-size: 30px !important; }
    .admin-navlinks { gap: 10px 14px !important; }
    .admin-navlinks a { font-size: 9px !important; }
    .admin-navright { gap: 4px !important; }
}


        
        /* PAGE LAYOUT */
        .page-container {
            width: min(1120px, 91%);
            margin: 0 auto;
            padding: 38px 0 65px;
        }
        .page-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 24px;
        }
        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin-bottom: 7px;
            color: var(--blue);
            font-size: 9px;
            font-weight: 900;
            letter-spacing: 1.1px;
            text-transform: uppercase;
        }
        .page-heading h1 {
            margin: 0 0 5px;
            color: var(--brown);
            font-family: 'Caveat', cursive;
            font-size: clamp(38px, 4vw, 48px);
            font-weight: 700;
            line-height: 1;
        }
        .page-heading p {
            margin: 0;
            color: var(--muted);
            font-size: 13px;
        }
        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: var(--soft-cream);
            color: var(--brown);
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
            transition: .2s;
        }
        .back-link:hover { border-color: var(--blue); color: var(--blue); }

        /* PROFILE PANEL */
        .profile-layout {
            display: grid;
            grid-template-columns: 285px minmax(0, 1fr);
            gap: 20px;
            align-items: start;
        }
        .profile-summary,
        .profile-form-card {
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--white);
            box-shadow: 0 5px 18px rgba(75, 42, 36, .045);
        }
        .profile-summary { text-align: center; }
        .profile-summary-top {
            height: 90px;
            background: linear-gradient(115deg, #4B2A24, #65483F 55%, #49677F);
        }
        .profile-summary-content { padding: 0 22px 24px; }
        .profile-avatar {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 88px;
            height: 88px;
            margin: -44px auto 13px;
            border: 5px solid #FFFFFF;
            border-radius: 50%;
            background: var(--pink-soft);
            color: var(--pink);
            font-size: 39px;
            box-shadow: 0 3px 12px rgba(75, 42, 36, .08);
        }
        .profile-summary h4 {
            margin: 0 0 8px;
            color: var(--brown);
            font-size: 17px;
            font-weight: 900;
            overflow-wrap: anywhere;
        }
        .role-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 30px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 9px;
            font-weight: 900;
            letter-spacing: .6px;
            text-transform: uppercase;
        }
        .summary-divider { height: 1px; margin: 20px 0 15px; background: var(--border); }
        .summary-note {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            text-align: left;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.6;
        }
        .summary-note i { margin-top: 1px; color: var(--blue); font-size: 14px; }

        .profile-form-card { padding: 27px 30px 30px; }
        .form-card-heading {
            display: flex;
            align-items: center;
            gap: 12px;
            padding-bottom: 19px;
            margin-bottom: 21px;
            border-bottom: 1px solid var(--border);
        }
        .form-card-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            flex: 0 0 40px;
            border-radius: 11px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 18px;
        }
        .form-card-heading h5 {
            margin: 0 0 3px;
            color: var(--brown);
            font-size: 15px;
            font-weight: 900;
        }
        .form-card-heading p { margin: 0; color: var(--muted); font-size: 10px; }

        .custom-alert {
            padding: 12px 14px;
            margin-bottom: 19px;
            border: 0;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 800;
        }
        .alert-success { background: var(--success-bg); color: var(--success-text); }
        .alert-danger { background: var(--danger-bg); color: var(--danger-text); }

        .form-label {
            margin-bottom: 7px;
            color: var(--brown);
            font-size: 11px;
            font-weight: 900;
        }
        .form-control {
            min-height: 45px;
            padding: 10px 13px 10px 40px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #FFFEFC;
            color: var(--brown);
            font-family: 'Nunito', sans-serif;
            font-size: 12px;
            transition: .2s;
        }
        .form-control:focus {
            border-color: var(--blue);
            background: #FFFFFF;
            box-shadow: 0 0 0 3px rgba(73, 103, 127, .11);
        }
        .input-icon { position: relative; }
        .input-icon > i {
            position: absolute;
            top: 50%;
            left: 14px;
            z-index: 2;
            transform: translateY(-50%);
            color: var(--blue);
            font-size: 14px;
            pointer-events: none;
        }
        .form-hint { margin-top: 5px; color: var(--muted); font-size: 10px; }

        .account-info {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            min-height: 56px;
            padding: 11px 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #FAF7F3;
        }
        .account-info-label {
            margin-bottom: 3px;
            color: var(--muted);
            font-size: 9px;
            font-weight: 900;
            letter-spacing: .55px;
            text-transform: uppercase;
        }
        .account-info-value { color: var(--brown); font-size: 12px; font-weight: 900; }
        .account-info-value i { color: var(--blue); }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            padding-top: 7px;
            margin-top: 22px;
            border-top: 1px solid var(--border);
        }
        .save-button {
            min-width: 165px;
            min-height: 43px;
            padding: 10px 18px;
            border: 1px solid var(--blue);
            border-radius: 9px;
            background: var(--blue);
            color: #FFFFFF;
            font-family: 'Nunito', sans-serif;
            font-size: 11px;
            font-weight: 900;
            transition: .2s;
        }
        .save-button:hover {
            transform: translateY(-1px);
            border-color: var(--brown);
            background: var(--brown);
            color: #FFFFFF;
            box-shadow: 0 4px 12px rgba(75, 42, 36, .13);
        }
        .save-button i { margin-right: 7px; }

        @media (max-width: 1100px) {
            .admin-topbar { grid-template-columns: auto 1fr auto; }
            .admin-navlinks { gap: 13px; }
            .admin-navlinks a { font-size: 8px; }
        }
        @media (max-width: 850px) {
            .admin-topbar { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 5px 15px; }
            .admin-navlinks { order: 3; width: 100%; justify-content: flex-start; overflow-x: auto; }
            .admin-navlinks a { padding: 10px 0 12px; }
            .profile-layout { grid-template-columns: 1fr; }
            .profile-summary { display: grid; grid-template-columns: 115px 1fr; text-align: left; }
            .profile-summary-top { display: none; }
            .profile-summary-content { display: grid; grid-template-columns: 65px 1fr; align-items: center; column-gap: 13px; padding: 17px; }
            .profile-avatar { width: 62px; height: 62px; margin: 0; border-width: 3px; font-size: 28px; grid-row: span 2; }
            .profile-summary h4 { margin: 0 0 6px; }
            .role-badge { width: fit-content; }
            .summary-divider, .summary-note { display: none; }
        }
        @media (max-width: 600px) {
            .admin-topbar { padding: 8px 4%; }
            .admin-brand { font-size: 28px; }
            .admin-navlinks { gap: 17px; }
            .admin-navlinks a { font-size: 8px; }
            .page-container { width: 92%; padding: 29px 0 45px; }
            .page-heading { align-items: flex-start; flex-direction: column; gap: 13px; }
            .page-heading h1 { font-size: 39px; }
            .page-heading p { font-size: 11px; }
            .profile-form-card { padding: 21px 17px 22px; }
            .form-card-heading { margin-bottom: 18px; }
            .save-button { width: 100%; }
            .form-actions { display: block; }
        }


        /* EASEHOME PROFILE VISUAL REFRESH */
        body {
            background:
                radial-gradient(ellipse at 4% 32%, rgba(217,220,229,.48) 0, rgba(217,220,229,0) 24%),
                radial-gradient(ellipse at 98% 55%, rgba(233,199,197,.38) 0, rgba(233,199,197,0) 25%),
                var(--cream);
        }
        .admin-topbar {
            background: #fffdf8 !important;
            border-bottom-color: #eadfce !important;
            box-shadow: 0 3px 12px rgba(85,32,29,.035) !important;
        }
        .admin-navright > a,
        .admin-navright > .notification-wrapper > .top-icon {
            background: #f3dfdc !important;
        }
        .admin-navright > a:hover,
        .admin-navright > .notification-wrapper > .top-icon:hover {
            background: #d9dce5 !important;
        }
        .page-container {
            width: min(1160px, 91%);
            padding: 30px 0 42px;
        }
        .profile-hero {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 235px;
            overflow: hidden;
            padding: 34px 48px;
            margin-bottom: 25px;
            border: 1px solid #ead8c9;
            border-left: 5px solid #8d9366;
            border-radius: 5px 27px 27px 5px;
            background: linear-gradient(112deg, rgba(255,253,248,.98), rgba(250,237,226,.94));
            box-shadow: 0 10px 28px rgba(85,32,29,.055);
        }
        .profile-hero::before {
            content: "";
            position: absolute;
            width: 300px;
            height: 300px;
            right: 8%;
            top: -175px;
            border-radius: 50%;
            background: rgba(233,199,197,.22);
        }
        .profile-hero-copy {
            position: relative;
            z-index: 2;
            max-width: 690px;
        }
        .eyebrow {
            color: #8d9366;
            font-size: 10px;
            letter-spacing: 1.8px;
            margin-bottom: 12px;
        }
        .profile-hero h1 {
            margin: 0 0 10px;
            color: #55201d;
            font-family: Georgia, 'Times New Roman', serif;
            font-size: clamp(36px, 4.5vw, 54px);
            font-weight: 500;
            line-height: 1.08;
            letter-spacing: -1.5px;
        }
        .profile-hero p {
            max-width: 630px;
            margin: 0;
            color: #8b7068;
            font-size: 13px;
            line-height: 1.8;
        }
        .hero-perks {
            display: flex;
            flex-wrap: wrap;
            gap: 10px 22px;
            margin-top: 22px;
        }
        .hero-perks span {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 7px 13px;
            border-radius: 999px;
            color: #70423c;
            font-size: 11px;
            font-weight: 800;
            line-height: 1.35;
        }
        .hero-perks i { color: #bd8589; font-size: 15px; }
        .profile-hero-art {
            position: relative;
            z-index: 1;
            display: grid;
            place-items: center;
            flex: 0 0 210px;
            width: 210px;
            height: 180px;
            margin: 0 18px 0 24px;
        }
        .art-orbit {
            position: absolute;
            border: 1px solid rgba(189,133,137,.45);
            border-radius: 50%;
        }
        .orbit-one { width: 165px; height: 165px; }
        .orbit-two { width: 132px; height: 132px; border-style: dashed; opacity: .8; }
        .art-avatar {
            display: grid;
            place-items: center;
            width: 105px;
            height: 105px;
            border: 7px solid rgba(255,253,248,.92);
            border-radius: 34px 34px 34px 12px;
            background: linear-gradient(145deg, #f3dfdc, #d9dce5);
            color: #70423c;
            font-size: 49px;
            transform: rotate(-7deg);
            box-shadow: 0 12px 25px rgba(85,32,29,.10);
        }
        .art-tag {
            position: absolute;
            right: 12px;
            bottom: 20px;
            display: grid;
            place-items: center;
            width: 43px;
            height: 43px;
            border: 4px solid #fffdf8;
            border-radius: 15px;
            background: #8d9366;
            color: white;
            font-size: 17px;
            transform: rotate(9deg);
        }
        .art-spark { position: absolute; color: #bd8589; font-size: 24px; }
        .spark-one { top: 8px; left: 20px; }
        .spark-two { right: 0; top: 48px; color: #8d9366; }
        .profile-layout {
            grid-template-columns: minmax(250px, 310px) minmax(0, 1fr);
            gap: 22px;
        }
        .profile-summary, .profile-form-card {
            border: 1px solid #eadfce;
            border-radius: 21px;
            background: rgba(255,253,248,.96);
            box-shadow: 0 9px 25px rgba(85,32,29,.055);
        }
        .profile-summary-top {
            height: 112px;
            background:
                radial-gradient(circle at 82% 20%, rgba(255,255,255,.23) 0 42px, transparent 43px),
                linear-gradient(125deg, #55201d, #875653 58%, #8d9366);
        }
        .profile-summary-content { padding: 0 25px 27px; }
        .profile-avatar {
            width: 96px;
            height: 96px;
            margin-top: -48px;
            border: 6px solid #fffdf8;
            background: linear-gradient(145deg, #f3dfdc, #d9dce5);
            color: #70423c;
            font-size: 42px;
            box-shadow: 0 7px 18px rgba(85,32,29,.10);
        }
        .profile-summary h4 { font-family: Georgia, 'Times New Roman', serif; font-size: 21px; font-weight: 600; }
        .role-badge {
            background: #edf0e3;
            color: #737b4e;
            padding: 7px 14px;
        }
        .summary-divider { margin: 22px 0 17px; background: #eadfce; }
        .summary-note {
            padding: 13px;
            border-radius: 13px;
            background: #f8f0e8;
            color: #8b7068;
            font-size: 11px;
        }
        .summary-note i { color: #8d9366; }
        .profile-form-card { padding: 30px 34px 32px; }
        .form-card-heading {
            padding-bottom: 20px;
            margin-bottom: 24px;
            border-bottom-color: #eadfce;
        }
        .form-card-icon {
            width: 46px;
            height: 46px;
            flex-basis: 46px;
            border-radius: 14px;
            background: #f3dfdc;
            color: #70423c;
            font-size: 20px;
        }
        .form-card-heading h5 {
            font-family: Georgia, 'Times New Roman', serif;
            font-size: 20px;
            font-weight: 700;
        }
        .form-card-heading p { font-size: 11px; }
        .form-label { font-size: 11px; letter-spacing: .15px; }
        .form-control {
            min-height: 49px;
            border-color: #ead8c9;
            border-radius: 12px;
            background: #fffdfa;
            padding-left: 43px;
            font-size: 12px;
        }
        .form-control:focus {
            border-color: #bd8589;
            box-shadow: 0 0 0 4px rgba(189,133,137,.13);
        }
        .input-icon > i { color: #bd8589; }
        .account-info {
            min-height: 65px;
            border-color: #eadfce;
            border-radius: 12px;
            background: #f8f3eb;
            padding: 13px 16px;
        }
        .account-info-label { color: #8b7068; font-size: 9px; letter-spacing: .8px; }
        .account-info-value { color: #55201d; font-size: 12px; }
        .account-info-value i { color: #8d9366; }
        .form-actions {
            padding-top: 20px;
            margin-top: 26px;
            border-top-color: #eadfce;
        }
        .save-button {
            min-height: 47px;
            min-width: 190px;
            border: 1px solid #55201d;
            border-radius: 11px;
            background: #55201d;
            box-shadow: 0 6px 14px rgba(85,32,29,.13);
            letter-spacing: .2px;
        }
        .save-button:hover {
            border-color: #70423c;
            background: #70423c;
        }
        .custom-alert { border-radius: 13px; padding: 14px 16px; }
        /* Footer matched to the Submit Complaint page */
        .dashboard-footer {
            width: 91%;
            margin: 8px auto 0;
            padding: 14px 10px 17px;
            border-top: 1px solid #eadfce;
            color: #8b7068;
            text-align: center;
            font-size: 9px;
            letter-spacing: 1.1px;
        }
        @media (max-width: 850px) {
            .profile-hero { padding: 30px 28px; }
            .profile-hero-art { flex-basis: 150px; width: 150px; margin-right: 0; }
            .art-orbit.orbit-one { width: 135px; height: 135px; }
            .art-orbit.orbit-two { width: 108px; height: 108px; }
            .art-avatar { width: 86px; height: 86px; font-size: 40px; }
            .profile-layout { grid-template-columns: 1fr; }
            .profile-summary { display: block; text-align: center; }
            .profile-summary-top { display: block; }
            .profile-summary-content { display: block; padding: 0 22px 22px; }
            .profile-avatar { margin: -48px auto 13px; }
            .profile-summary h4 { margin: 0 0 8px; }
            .summary-divider { display: block; }
            .summary-note { display: flex; }
        }
        @media (max-width: 600px) {
            .page-container { width: 92%; padding-top: 22px; }
            .profile-hero { min-height: auto; padding: 28px 22px 25px; margin-bottom: 19px; }
            .profile-hero-art { display: none; }
            .profile-hero h1 { font-size: 38px; }
            .profile-hero p { font-size: 12px; }
            .hero-perks { gap: 9px 14px; margin-top: 17px; }
            .hero-perks span { font-size: 10px; }
            .profile-form-card { padding: 22px 18px 23px; }
            .form-card-heading h5 { font-size: 18px; }
            .profile-footer { gap: 9px; }
            .profile-footer p { font-size: 7px; letter-spacing: .7px; }
        }


        /* Bolder EaseHome palette accents, based on the approved visual direction */
        .profile-hero {
            background: linear-gradient(112deg, #fff8eb 0%, #fff2e4 49%, #dce7ed 100%);
            border-color: #d7dce0;
            box-shadow: 0 12px 30px rgba(85,32,29,.09);
        }
        .profile-hero::before {
            background: radial-gradient(circle, rgba(141,147,102,.34), rgba(141,147,102,0) 70%);
        }
        .eyebrow { color: #59652f; }
        .profile-hero h1 { color: #641d1b; }
        .hero-perks span:nth-child(1) { background: #f8e1a8; color: #55201d; }
        .hero-perks span:nth-child(1) i { color: #55201d; }
        .hero-perks span:nth-child(2) { background: #efc3c0; color: #55201d; }
        .hero-perks span:nth-child(2) i { color: #762d30; }
        .hero-perks span:nth-child(3) { background: #dfe4ca; color: #39431f; }
        .hero-perks span:nth-child(3) i { color: #59652f; }
        .art-orbit { border-color: rgba(89,101,47,.5); }
        .art-orbit.orbit-two { border-color: rgba(190,55,62,.5); }
        .art-avatar { background: linear-gradient(145deg, #e3e8ed 0%, #f0c9c5 58%, #f6d88f 100%); color: #55201d; }
        .art-tag { background: #354a23; }
        .art-spark { color: #c43a40; }
        .spark-two { color: #e18a35; }
        .profile-summary-top {
            background:
                radial-gradient(circle at 82% 20%, rgba(255,255,255,.28) 0 42px, transparent 43px),
                linear-gradient(125deg, #641d1b 0%, #8a302e 48%, #3f5b64 78%, #747d45 100%);
        }
        .profile-avatar { background: linear-gradient(145deg, #e3e8ed, #f0c9c5 62%, #f6d88f); color: #55201d; }
        .role-badge { background: #78824d; color: #fffdf8; }
        .summary-note { background: linear-gradient(110deg, #f4ead8, #e2e8d4); color: #66544b; }
        .summary-note i { color: #59652f; }
        .form-card-icon { background: linear-gradient(145deg, #d77e7d, #bd8589); color: #55201d; }
        .form-label { color: #641d1b; }
        .form-control { border-color: #c9cfd5; }
        .form-control:focus { border-color: #8d9366; box-shadow: 0 0 0 4px rgba(141,147,102,.2); }
        .input-icon > i { color: #49677f; }
        .account-info { background: linear-gradient(105deg, #e5ebef, #f8e8d5 72%, #f1d7d4); border-color: #d9c6b8; }
        .account-info-value i { color: #641d1b; }
        .save-button { background: linear-gradient(100deg, #641d1b, #8a302e 58%, #59652f); border-color: #641d1b; }
        .save-button:hover { background: linear-gradient(100deg, #59652f, #354a23); border-color: #354a23; }
        .dashboard-footer { border-top-color: #d9c6b8; }
        .profile-form-card { border-color: #ead1c7; box-shadow: 0 8px 24px rgba(85,32,29,.07); }

        /* Announcement bar matched to Submit Complaint page */
.customer-announcement {
    width: 100%;
    height: 36px;
    min-height: 36px;
    overflow: hidden;
    background: linear-gradient(90deg, #55201d, #70423c 55%, #8d9366);
    color: #fffdf8;
    font-family: 'Nunito', sans-serif;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .25px;
    white-space: nowrap;
}
.customer-announcement-track {
    display: flex;
    width: 200%;
    height: 36px;
    animation: easehomeCustomerAnnouncement 36s linear infinite;
    will-change: transform;
}
.customer-announcement-group {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    align-items: center;
    gap: 16px;
    flex: 0 0 50%;
    width: 50%;
    height: 36px;
    padding: 0 5.2%;
}
.customer-announcement-item {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    white-space: nowrap;
}
.customer-announcement-item:first-child { justify-content: flex-start; }
.customer-announcement-item.center { justify-content: center; text-align: center; }
.customer-announcement-item.right { justify-content: flex-end; text-align: right; }
.customer-announcement-item i { color: #DCEAF5; font-size: 13px; flex: 0 0 auto; }
@keyframes easehomeCustomerAnnouncement {
    from { transform: translateX(0); }
    to { transform: translateX(-50%); }
}
@media (max-width: 900px) {
    .customer-announcement-group { padding: 0 22px; gap: 12px; }
    .customer-announcement-item.right { display: none; }
}
@media (max-width: 600px) {
    .customer-announcement-group {
        padding: 0 14px;
        gap: 10px;
        grid-template-columns: 1fr 1fr;
    }
    .customer-announcement-item { gap: 6px; }
    .customer-announcement-item.center { display: none; }
}

        /* Notification dropdown: same format as the My Requests / View Quotations reference */
        .admin-topbar .notification-toggle { cursor: pointer !important; }
        .admin-topbar .notification-menu {
            width: 340px;
            max-width: calc(100vw - 28px);
            padding: 0;
            margin-top: 12px !important;
            border: 1px solid #d9dce5;
            border-radius: 14px;
            background: #fffdf8;
            box-shadow: 0 14px 36px rgba(78,54,41,.16);
            overflow: hidden;
            z-index: 1100;
        }
        .admin-topbar .notification-menu-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px 17px 12px;
            color: #4e3629;
            font: 900 13px 'Nunito',sans-serif;
            border-bottom: 1px solid #e4e6ec;
            background: #f7f8fb;
        }
        .admin-topbar .notification-menu-heading small { color: #71839b; font-size: 10px; }
        .admin-topbar .notification-menu-list { max-height: 330px; overflow-y: auto; background: #fffdf8; }
        .admin-topbar .notification-menu-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px 15px;
            color: #4e3629;
            text-decoration: none;
            border-bottom: 1px solid #e9eaf0;
            white-space: normal;
        }
        .admin-topbar .notification-menu-item:hover,
        .admin-topbar .notification-menu-item.unread { background: #f1f4f8; color: #4e3629; }
        .admin-topbar .notification-menu-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 38px;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: #e5e9f0;
            color: #61758f;
            font-size: 17px;
        }
        .admin-topbar .notification-menu-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; gap: 3px; }
        .admin-topbar .notification-menu-copy strong { font-size: 11px; font-weight: 900; color: #4e3629; }
        .admin-topbar .notification-menu-copy span { color: #786b64; font-size: 10px; line-height: 1.45; overflow-wrap: anywhere; }
        .admin-topbar .notification-menu-copy small { color: #8995a6; font-size: 9px; }
        .admin-topbar .notification-unread-dot { width: 7px; height: 7px; flex: 0 0 7px; margin-top: 5px; border-radius: 50%; background: #8295ad; }
        .admin-topbar .notification-empty {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 7px;
            padding: 25px 15px;
            color: #786b64;
            font: 11px 'Nunito',sans-serif;
        }
        .admin-topbar .notification-empty i { color: #71839b; font-size: 21px; }
        .admin-topbar .notification-view-all {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            padding: 12px;
            color: #4e3629;
            background: #e9edf3;
            font: 800 10px 'Nunito',sans-serif;
            text-decoration: none;
            white-space: nowrap;
        }
        .admin-topbar .notification-view-all:hover { color: #344b66; background: #dce3ed; }
        .admin-topbar .notification-mark-form { margin-top: 8px; }
        .admin-topbar .notification-mark-read {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 5px 11px;
            border: 1px solid #d9dce5 !important;
            border-radius: 20px !important;
            background: transparent !important;
            color: #61758f !important;
            font-family: 'Nunito',sans-serif;
            font-size: 10px !important;
            font-weight: 800 !important;
            line-height: 1.4;
            box-shadow: none !important;
        }
        .admin-topbar .notification-mark-read:hover,
        .admin-topbar .notification-mark-read:focus {
            border-color: #8295ad !important;
            background: #e9edf3 !important;
            color: #344b66 !important;
        }
        .admin-topbar .notification-read-badge {
            display: inline-flex !important;
            align-items: center;
            gap: 4px;
            width: fit-content;
            margin-top: 8px;
            padding: 5px 10px;
            border-radius: 20px;
            background: #e9edf3;
            color: #61758f !important;
            font-size: 10px !important;
            font-weight: 800;
        }
        @media (max-width: 480px) {
            .admin-topbar .notification-menu {
                position: fixed !important;
                top: 62px !important;
                right: 12px !important;
                left: auto !important;
                transform: none !important;
            }
        }
    </style>

</head>

<body>

<!-- CUSTOMER ANNOUNCEMENT BAR -->
<div class="customer-announcement" aria-label="EaseHome announcements">
    <div class="customer-announcement-track">
        <div class="customer-announcement-group">
            <div class="customer-announcement-item">
                <i class="bi bi-house-heart-fill"></i>
                <span>Your trusted home maintenance partner</span>
            </div>
            <div class="customer-announcement-item center">
                <span>Home care, made easier with EaseHome</span>
                <i class="bi bi-stars"></i>
            </div>
            <div class="customer-announcement-item right">
                <i class="bi bi-shield-check"></i>
                <span>Reliable Services | Trusted Providers</span>
            </div>
        </div>
        <div class="customer-announcement-group" aria-hidden="true">
            <div class="customer-announcement-item">
                <i class="bi bi-house-heart-fill"></i>
                <span>Your trusted home maintenance partner</span>
            </div>
            <div class="customer-announcement-item center">
                <span>Home care, made easier with EaseHome</span>
                <i class="bi bi-stars"></i>
            </div>
            <div class="customer-announcement-item right">
                <i class="bi bi-shield-check"></i>
                <span>Reliable Services | Trusted Providers</span>
            </div>
        </div>
    </div>
</div>


<!-- CUSTOMER NAVIGATION: MATCHED TO CUSTOMER DASHBOARD -->
<header class="admin-topbar">
    <a href="dashboard.php" class="admin-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="admin-navlinks" aria-label="Customer navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_requests.php">My Requests</a>
        <a href="view_quotations.php">Quotations</a>
        <a href="my_bookings.php">My Bookings</a>
        <a href="submit_complaint.php">Complaints</a>
    </nav>

    <div class="admin-navright">
        <div class="notification-wrapper dropdown">
            <button
                class="top-icon notification-toggle"
                id="notificationDropdown"
                type="button"
                data-bs-toggle="dropdown"
                data-bs-auto-close="outside"
                aria-expanded="false"
                aria-label="Notifications"
                title="Notifications"
            >
                <i class="bi bi-bell"></i>
                <?php if ($unread_notifications > 0): ?>
                    <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger">
                        <?php echo $unread_notifications > 99 ? "99+" : $unread_notifications; ?>
                    </span>
                <?php endif; ?>
            </button>

            <div class="dropdown-menu dropdown-menu-end notification-menu" aria-labelledby="notificationDropdown">
                <div class="notification-menu-heading">
                    <span>Notifications</span>
                    <?php if ($unread_notifications > 0): ?>
                        <small><?php echo (int)$unread_notifications; ?> unread</small>
                    <?php endif; ?>
                </div>

                <?php if ($recent_notifications->num_rows > 0): ?>
                    <div class="notification-menu-list">
                        <?php while ($notification = $recent_notifications->fetch_assoc()): ?>
                            <div class="notification-menu-item <?php echo (int)$notification["is_read"] === 0 ? "unread" : ""; ?>">
                                <span class="notification-menu-icon"><i class="bi bi-bell"></i></span>
                                <span class="notification-menu-copy">
                                    <strong><?php echo htmlspecialchars($notification["title"], ENT_QUOTES, "UTF-8"); ?></strong>
                                    <span><?php echo htmlspecialchars($notification["message"], ENT_QUOTES, "UTF-8"); ?></span>
                                    <small><i class="bi bi-clock me-1"></i><?php echo date("d M Y, h:i A", strtotime($notification["created_at"])); ?></small>
                                    <?php if ((int)$notification["is_read"] === 0): ?>
                                        <form method="POST" class="notification-mark-form">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8"); ?>">
                                            <input type="hidden" name="notification_id" value="<?php echo (int)$notification["notification_id"]; ?>">
                                            <input type="hidden" name="mark_notification" value="1">
                                            <button type="submit" class="btn btn-sm btn-outline-dark notification-mark-read"><i class="bi bi-check2"></i> Mark as Read</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="notification-read-badge"><i class="bi bi-check2-all"></i> Read</span>
                                    <?php endif; ?>
                                </span>
                                <?php if ((int)$notification["is_read"] === 0): ?><i class="notification-unread-dot"></i><?php endif; ?>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <div class="notification-empty"><i class="bi bi-bell-slash"></i><span>You have no notifications yet.</span></div>
                <?php endif; ?>

                <a href="../notifications.php" class="notification-view-all">View all notifications <i class="bi bi-arrow-right"></i></a>
            </div>
        </div>
        <a href="my_profile.php" class="top-icon active" aria-label="My Profile" aria-current="page" title="My Profile">
            <i class="bi bi-person"></i>
        </a>
        <a href="../logout.php" class="top-icon" aria-label="Log Out" title="Log Out">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>
</header>


<!-- MAIN CONTENT -->
<div class="page-container">

    <!-- PROFILE HERO -->
    <section class="profile-hero">
        <div class="profile-hero-copy">
            <span class="eyebrow"><i class="bi bi-stars"></i> YOUR EASEHOME ACCOUNT</span>
            <h1>Your space, your details.</h1>
            <p>Keep your personal information up to date so we can make every home-care experience feel a little easier.</p>
            <div class="hero-perks">
                <span><i class="bi bi-shield-check"></i> Your details, protected</span>
                <span><i class="bi bi-house-heart"></i> Better home care</span>
                <span><i class="bi bi-person-check"></i> Always in your control</span>
            </div>
        </div>
        <div class="profile-hero-art" aria-hidden="true">
            <span class="art-orbit orbit-one"></span>
            <span class="art-orbit orbit-two"></span>
            <span class="art-spark spark-one">✦</span>
            <span class="art-spark spark-two">✧</span>
            <div class="art-avatar"><i class="bi bi-person-heart"></i></div>
            <span class="art-tag"><i class="bi bi-house-heart-fill"></i></span>
        </div>
    </section>


    <!-- PROFILE OVERVIEW AND EDIT FORM -->
    <div class="profile-layout">
        <aside class="profile-summary">
            <div class="profile-summary-top"></div>
            <div class="profile-summary-content">



            <div class="profile-avatar">
                <i class="bi bi-person-fill"></i>
            </div>

            <h4>
                <?php echo htmlspecialchars($user["full_name"]); ?>
            </h4>

            <span class="role-badge">
                <?php echo htmlspecialchars(ucfirst($user["role"])); ?>
            </span>


                <div class="summary-divider"></div>
                <div class="summary-note">
                    <i class="bi bi-shield-check"></i>
                    <span>Keep your contact details up to date so EaseHome can reach you about your service requests and bookings.</span>
                </div>
            </div>
        </aside>

        <section class="profile-form-card">
        <!-- SUCCESS MESSAGE -->
        <?php if ($success): ?>

            <div class="alert alert-success custom-alert">

                <i class="bi bi-check-circle-fill me-2"></i>

                <?php echo htmlspecialchars($success); ?>

            </div>

        <?php endif; ?>


        <!-- ERROR MESSAGE -->
        <?php if ($error): ?>

            <div class="alert alert-danger custom-alert">

                <i class="bi bi-exclamation-circle-fill me-2"></i>

                <?php echo htmlspecialchars($error); ?>

            </div>

        <?php endif; ?>


        <!-- PROFILE FORM -->
        <form method="POST">

            <div class="form-card-heading">
                <div class="form-card-icon"><i class="bi bi-person-lines-fill"></i></div>
                <div><h5>Personal Information</h5><p>Update the details associated with your account.</p></div>
            </div>

            <div class="d-none"><h5 class="form-section-title">
                <i class="bi bi-person-lines-fill me-2"></i>
                Personal Information
            </h5></div>


            <!-- FULL NAME -->
            <div class="mb-4">

                <label class="form-label">
                    Full Name
                </label>

                <div class="input-icon">

                    <i class="bi bi-person"></i>

                    <input
                        type="text"
                        name="full_name"
                        class="form-control"
                        value="<?php echo htmlspecialchars($user["full_name"]); ?>"
                        maxlength="100"
                        placeholder="Enter your full name"
                        required
                    >

                </div>

            </div>


            <!-- EMAIL -->
            <div class="mb-4">

                <label class="form-label">
                    Email Address
                </label>

                <div class="input-icon">

                    <i class="bi bi-envelope"></i>

                    <input
                        type="email"
                        name="email"
                        class="form-control"
                        value="<?php echo htmlspecialchars($user["email"]); ?>"
                        maxlength="150"
                        placeholder="Enter your email address"
                        required
                    >

                </div>

            </div>


            <!-- PHONE NUMBER -->
            <div class="mb-4">

                <label class="form-label">
                    Phone Number
                </label>

                <div class="input-icon">

                    <i class="bi bi-telephone"></i>

                    <input
                        type="tel"
                        name="phone_number"
                        class="form-control"
                        value="<?php echo htmlspecialchars($user["phone_number"]); ?>"
                        maxlength="20"
                        placeholder="Enter your phone number"
                        required
                    >

                </div>

            </div>


            <!-- ACCOUNT CREATED -->
            <div class="mb-3">

                <label class="form-label">
                    Account Created
                </label>

                <div class="account-info">

                    <div class="account-info-label">
                        Registration Date
                    </div>

                    <div class="account-info-value">

                        <i class="bi bi-calendar-check me-2"></i>

                        <?php
                        echo !empty($user["created_at"])
                            ? date("d M Y", strtotime($user["created_at"]))
                            : "Not available";
                        ?>

                    </div>

                </div>

            </div>


            <div class="form-actions">
            <!-- SAVE BUTTON -->
            <button type="submit" class="btn save-button">

                <i class="bi bi-save"></i>
                Save Changes

            </button>
            </div>

        </form>


        </section>
    </div>

</div>

<footer class="dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

<?php
$stmt->close();
$conn->close();
?>
