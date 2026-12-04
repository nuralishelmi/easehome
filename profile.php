<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "provider"
) {
    header("Location: ../login.php");
    exit();
}

$user_id = (int)$_SESSION["user_id"];
$unread_notifications = getUnreadNotificationCount($conn, $user_id);

$message = "";
$message_type = "danger";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$sql = "
    SELECT
        u.full_name,
        u.email,
        u.phone_number,
        p.provider_id,
        p.service_area,
        p.availability,
        p.verification_status
    FROM user u
    INNER JOIN provider p
        ON u.user_id = p.user_id
    WHERE u.user_id = ?
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();

$profile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$profile) {
    die("Provider profile not found.");
}

// Load recent notifications for the header dropdown.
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

// Handle notification read action separately from the profile update form.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_notification"])) {
    $notification_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $notification_token)) {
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

    header("Location: profile.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $token)) {

        $message = "Invalid request. Please refresh the page.";

    } else {

        $full_name = trim($_POST["full_name"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $phone_number = trim($_POST["phone_number"] ?? "");
        $service_area = trim($_POST["service_area"] ?? "");
        $availability = trim($_POST["availability"] ?? "");

        if (
            $full_name === "" ||
            $email === "" ||
            $phone_number === "" ||
            $service_area === "" ||
            $availability === ""
        ) {

            $message = "Please complete all required fields.";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $message = "Please enter a valid email address.";

        } elseif (
            strlen($full_name) > 100 ||
            strlen($email) > 150 ||
            strlen($phone_number) > 20 ||
            strlen($service_area) > 150 ||
            strlen($availability) > 100
        ) {

            $message = "One or more fields exceed the allowed length.";

        } else {

            $email_check = $conn->prepare("
                SELECT user_id
                FROM user
                WHERE email = ?
                AND user_id != ?
            ");

            $email_check->bind_param("si", $email, $user_id);
            $email_check->execute();

            $duplicate_email = $email_check->get_result()->num_rows > 0;
            $email_check->close();

            if ($duplicate_email) {

                $message = "This email address is already registered.";

            } else {

                $conn->begin_transaction();

                try {

                    $user_update = $conn->prepare("
                        UPDATE user
                        SET full_name = ?,
                            email = ?,
                            phone_number = ?
                        WHERE user_id = ?
                    ");

                    $user_update->bind_param(
                        "sssi",
                        $full_name,
                        $email,
                        $phone_number,
                        $user_id
                    );

                    $user_update->execute();
                    $user_update->close();

                    $provider_update = $conn->prepare("
                        UPDATE provider
                        SET service_area = ?,
                            availability = ?
                        WHERE user_id = ?
                    ");

                    $provider_update->bind_param(
                        "ssi",
                        $service_area,
                        $availability,
                        $user_id
                    );

                    $provider_update->execute();
                    $provider_update->close();

                    $conn->commit();

                    $_SESSION["full_name"] = $full_name;
                    $_SESSION["email"] = $email;

                    $message = "Your profile has been updated successfully.";
                    $message_type = "success";

                    $profile["full_name"] = $full_name;
                    $profile["email"] = $email;
                    $profile["phone_number"] = $phone_number;
                    $profile["service_area"] = $service_area;
                    $profile["availability"] = $availability;

                } catch (Exception $e) {

                    $conn->rollback();

                    $message = "Unable to update your profile. Please try again.";
                }
            }
        }
    }
}

$verification = strtolower($profile["verification_status"]);

$verification_badge = "bg-secondary";

if ($verification === "verified") {
    $verification_badge = "bg-success";
} elseif ($verification === "pending") {
    $verification_badge = "bg-warning text-dark";
} elseif ($verification === "rejected") {
    $verification_badge = "bg-danger";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile | EaseHome</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --cream:#fff7e9; --paper:#fffdf8; --brown:#55201d; --brown-soft:#70423c;
            --sage:#8d9366; --sage-soft:#edf0e3; --rose:#bd8589; --rose-soft:#f3dfdc;
            --blue:#49677f; --blue-soft:#d9dce5; --muted:#8b7068; --line:#eadfce;
        }
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;background:var(--cream);color:var(--brown);font-family:'Nunito',sans-serif}
        a{text-decoration:none}
        .provider-announcement{display:block;position:relative;width:100%;height:36px;min-height:36px;padding:0;overflow:hidden;white-space:nowrap;background:linear-gradient(90deg,#55201d,#70423c 55%,#49677f);color:#fff9f2;font-size:10px;font-weight:800;letter-spacing:.25px}
        .provider-announcement-track{display:flex;width:200%;height:36px;animation:easehomeProviderAnnouncement 36s linear infinite;will-change:transform}
        .provider-announcement-group{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:center;gap:16px;flex:0 0 50%;width:50%;height:36px;padding:0 5.2%}
        .provider-announcement-item{display:flex;align-items:center;gap:8px;min-width:0;white-space:nowrap}
        .provider-announcement-item.center{justify-content:center;text-align:center}
        .provider-announcement-item.right{justify-content:flex-end;text-align:right}
        .provider-announcement-item i{color:#d9dce5;font-size:13px;flex:0 0 auto}
        @keyframes easehomeProviderAnnouncement{from{transform:translateX(0)}to{transform:translateX(-50%)}}

        .topbar{position:sticky!important;top:0!important;z-index:1050!important;display:grid!important;grid-template-columns:1fr auto 1fr!important;align-items:center!important;gap:24px!important;width:100%!important;min-height:57px!important;padding:7px 4.5%!important;margin:0!important;background:rgba(255,253,248,.98)!important;border-bottom:1px solid #eadfce!important;box-shadow:0 3px 12px rgba(85,32,29,.035)!important}
        .nav-brand{display:inline-flex!important;align-items:center!important;gap:8px!important;width:fit-content!important;margin:0!important;padding:0!important;color:var(--brown)!important;white-space:nowrap!important;text-decoration:none!important}
        .nav-brand span{font-family:'Caveat',cursive!important;font-size:31px!important;font-weight:700!important;line-height:1!important;color:var(--brown)!important}
        .nav-brand i{font-size:19px!important;color:var(--brown)!important}
        .center-nav{display:flex!important;justify-content:center!important;align-items:center!important;gap:clamp(13px,2vw,27px)!important;white-space:nowrap!important}
        .center-nav a{position:relative!important;padding:0!important;color:var(--brown)!important;font-family:'Nunito',sans-serif!important;font-size:9px!important;font-weight:900!important;letter-spacing:.65px!important;line-height:1.2!important;text-transform:uppercase!important;text-decoration:none!important;transition:color .2s!important}
        .center-nav a:hover,.center-nav a.active{color:var(--blue)!important}
        .center-nav a.active:after{content:''!important;position:absolute!important;left:0!important;right:0!important;bottom:-8px!important;height:2px!important;border-radius:2px!important;background:var(--rose)!important}
        .top-actions{display:flex!important;align-items:center!important;justify-content:flex-end!important;gap:9px!important;margin:0!important;padding:0!important}
        .top-icon{position:relative!important;display:inline-flex!important;align-items:center!important;justify-content:center!important;width:33px!important;height:33px!important;min-width:33px!important;padding:0!important;border:0!important;border-radius:50%!important;background:var(--rose-soft)!important;color:var(--brown)!important;font-size:14px!important;text-decoration:none!important;transition:.2s!important;cursor:pointer}
        .top-icon:hover,.top-icon.active{background:var(--blue-soft)!important;color:var(--brown)!important}
        .top-icon i{font-size:15px!important}
        .notification-wrapper{position:relative}
        .notification-count{position:absolute;top:-5px;right:-5px;display:grid;place-items:center;min-width:16px;height:16px;padding:0 4px;border:2px solid #fffdf8;border-radius:20px;background:#a94f4a;color:#fff;font-size:8px;font-weight:900}
        .notification-menu{position:absolute;top:43px;right:-45px;z-index:1200;width:350px;max-width:calc(100vw - 28px);overflow:hidden;border:0;border-radius:15px;background:#fffdf8;box-shadow:0 14px 38px rgba(65,43,35,.16);opacity:0;visibility:hidden;transform:translateY(8px);transition:opacity .18s ease,transform .18s ease,visibility .18s}
        .notification-menu.show{opacity:1;visibility:visible;transform:translateY(0)}
        .notification-menu-header{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:16px 17px 13px;border-bottom:1px solid #eee4d8;background:#fffaf2}
        .notification-menu-header>div{display:flex;flex-direction:column;gap:3px}
        .notification-menu-header strong{color:#55201d;font-size:13px;font-weight:900}
        .notification-menu-header>div span{color:#8b7068;font-size:10px}
        .notification-unread-count{padding:5px 8px;border-radius:20px;background:#f3dfdc;color:#8b4945;font-size:9px;font-weight:900;white-space:nowrap}
        .notification-menu-list{max-height:345px;overflow-y:auto}
        .notification-item{display:flex;gap:11px;padding:13px 15px;border-bottom:1px solid #f0e9e1;background:#fffdf8}
        .notification-item.unread{background:#f8f7f2;box-shadow:inset 4px 0 #A96F68}
        .notification-item-icon{display:grid;place-items:center;flex:0 0 31px;width:31px;height:31px;border-radius:10px;background:#d9dce5;color:#49677f;font-size:13px}
        .notification-item-content{min-width:0;flex:1}
        .notification-item-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
        .notification-item-top strong{color:#55201d;font-size:11px;font-weight:900;line-height:1.35}
        .notification-unread-dot{width:7px;height:7px;flex:0 0 7px;border-radius:50%;background:#bd8589}
        .notification-read-label{color:#9b8b81;font-size:9px}
        .notification-item-content p{margin:5px 0 8px;color:#75665f;font-size:10px;line-height:1.55;overflow-wrap:anywhere}
        .notification-item-bottom{display:flex;align-items:center;justify-content:space-between;gap:8px}
        .notification-item-bottom small{color:#a09289;font-size:9px}
        .mark-notification-form{margin:0}
        .mark-notification-form button{padding:0;border:0;background:none;color:#49677f;font-size:9px;font-weight:900;cursor:pointer}
        .mark-notification-form button:hover{color:#55201d;text-decoration:underline}
        .notification-empty{display:flex;align-items:center;flex-direction:column;gap:5px;padding:30px 15px;color:#8b7068;text-align:center}
        .notification-empty i{margin-bottom:4px;color:#8d9366;font-size:25px}
        .notification-empty strong{color:#55201d;font-size:11px}
        .notification-empty span{font-size:10px}
        .notification-menu-footer{padding:12px 15px;text-align:center;background:#fffaf2}
        .notification-menu-footer a{color:#49677f;font-size:10px;font-weight:900;text-decoration:none}
        .notification-menu-footer a:hover{color:#55201d}
        .notification-menu-footer i{margin-left:5px}
        /* Notification styling: no outer frame; brown accent only for unread messages. */
        .notification-menu{border:0!important;outline:0!important}
        .notification-item.unread{box-shadow:inset 4px 0 #A96F68!important}
        .notification-item:not(.unread){box-shadow:none!important}

        .page-wrap{width:min(1160px,91%);margin:0 auto;padding:30px 0 48px}
        .profile-hero{position:relative;display:flex;align-items:center;justify-content:space-between;min-height:235px;overflow:hidden;padding:34px 48px;margin-bottom:25px;border:1px solid #ead8c9;border-left:5px solid var(--sage);border-radius:5px 27px 27px 5px;background:linear-gradient(112deg,rgba(255,253,248,.98),rgba(250,237,226,.94));box-shadow:0 10px 28px rgba(85,32,29,.055)}
        .profile-hero:before{content:"";position:absolute;width:300px;height:300px;right:8%;top:-175px;border-radius:50%;background:rgba(233,199,197,.22)}
        .profile-hero-copy{position:relative;z-index:2;max-width:700px}
        .hero-eyebrow{display:inline-flex;align-items:center;gap:8px;margin-bottom:12px;color:var(--sage);font-size:10px;font-weight:900;letter-spacing:1.6px}
        .profile-hero h1{margin:0 0 10px;color:var(--brown);font-family:'Playfair Display',serif;font-size:clamp(36px,4.5vw,54px);font-weight:600;line-height:1.08;letter-spacing:-1.2px}
        .profile-hero p{max-width:650px;margin:0;color:var(--muted);font-size:13px;line-height:1.8}
        .hero-perks{display:flex;flex-wrap:wrap;gap:10px 22px;margin-top:22px}
        .hero-perks span{display:inline-flex;align-items:center;gap:8px;color:var(--brown-soft);font-size:11px;font-weight:800}
        .hero-perks i{color:var(--rose);font-size:15px}
        .profile-hero-art{position:relative;z-index:1;display:grid;place-items:center;flex:0 0 210px;width:210px;height:180px;margin:0 18px 0 24px}
        .art-orbit{position:absolute;border:1px solid rgba(189,133,137,.45);border-radius:50%}
        .orbit-one{width:165px;height:165px}.orbit-two{width:132px;height:132px;border-style:dashed;opacity:.8}
        .art-avatar{display:grid;place-items:center;width:105px;height:105px;border:7px solid rgba(255,253,248,.92);border-radius:34px 34px 34px 12px;background:linear-gradient(145deg,#f3dfdc,#d9dce5);color:#70423c;font-size:49px;transform:rotate(-7deg);box-shadow:0 12px 25px rgba(85,32,29,.10)}
        .art-tag{position:absolute;right:12px;bottom:20px;display:grid;place-items:center;width:43px;height:43px;border:4px solid #fffdf8;border-radius:15px;background:var(--sage);color:white;font-size:17px;transform:rotate(9deg)}
        .art-spark{position:absolute;color:var(--rose);font-size:24px}.spark-one{top:8px;left:20px}.spark-two{right:0;top:48px;color:var(--sage)}
        .custom-alert{margin:0 0 20px;padding:14px 17px;border:0;border-radius:13px;font-size:12px;font-weight:800}
        .alert-success{background:#e8f0e2;color:#526b45}.alert-danger{background:#f8e9e6;color:#984e4b}
        .profile-grid{display:grid;grid-template-columns:minmax(260px,315px) minmax(0,1fr);gap:22px;align-items:start}
        .profile-summary,.profile-form-card{overflow:hidden;border:1px solid var(--line);border-radius:21px;background:rgba(255,253,248,.97);box-shadow:0 9px 25px rgba(85,32,29,.055)}
        .profile-summary-top{display:flex;align-items:center;justify-content:space-between;height:92px;padding:20px 23px;background:radial-gradient(circle at 82% 20%,rgba(255,255,255,.18) 0 42px,transparent 43px),linear-gradient(125deg,#55201d,#875653 58%,#8d9366);color:#f8e9dc}
        .profile-summary-top span{font-size:9px;font-weight:900;letter-spacing:1.3px}
        .profile-summary-top i{font-size:25px;opacity:.8}
        .profile-summary-content{padding:0 24px 25px}
        .profile-avatar{display:grid;place-items:center;width:86px;height:86px;margin-top:-43px;margin-bottom:13px;border:6px solid #fffdf8;border-radius:27px;background:linear-gradient(145deg,#f3dfdc,#d9dce5);color:#70423c;font-size:39px;box-shadow:0 7px 18px rgba(85,32,29,.10)}
        .profile-summary h2{margin:0 0 9px;color:var(--brown);font-family:'Playfair Display',serif;font-size:21px;font-weight:700;overflow-wrap:anywhere}
        .role-badge{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:20px;background:var(--sage-soft);color:#737b4e;font-size:10px;font-weight:900}
        .summary-divider,.form-divider{height:1px;margin:21px 0 17px;background:var(--line)}
        .summary-detail{display:flex;align-items:center;gap:11px;margin:15px 0}
        .summary-detail-icon{display:grid;place-items:center;flex:0 0 34px;width:34px;height:34px;border-radius:11px;background:var(--rose-soft);color:var(--brown-soft)}
        .summary-detail div{display:flex;flex-direction:column;gap:3px;min-width:0}
        .summary-detail small{color:var(--muted);font-size:8px;font-weight:900;letter-spacing:.7px}
        .summary-detail strong{color:var(--brown);font-size:11px;font-weight:800;overflow-wrap:anywhere}
        .verification-card{padding:14px;border:1px solid #eadfce;border-radius:13px;background:#f8f3eb}
        .verification-heading{display:flex;align-items:center;gap:7px;margin-bottom:10px;color:var(--muted);font-size:9px;font-weight:900;letter-spacing:.7px}
        .verification-heading i{color:var(--sage);font-size:14px}
        .verification-status{display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border-radius:20px;background:#e8f0e2;color:#526b45;font-size:10px;font-weight:900}
        .verification-status.pending{background:#fff0cf;color:#856323}
        .verification-status.rejected{background:#f8e9e6;color:#984e4b}
        .verification-status i{font-size:12px}
        .verification-card p{margin:10px 0 0;color:var(--muted);font-size:10px;line-height:1.6}
        .profile-form-card{padding:29px 32px 27px}
        .form-card-heading{display:flex;align-items:center;gap:13px;margin:0 0 23px}
        .form-card-icon{display:grid;place-items:center;flex:0 0 46px;width:46px;height:46px;border-radius:14px;background:var(--rose-soft);color:var(--brown-soft);font-size:20px}
        .form-card-heading h2{margin:0;color:var(--brown);font-family:'Playfair Display',serif;font-size:20px;font-weight:700}
        .form-card-heading p{margin:4px 0 0;color:var(--muted);font-size:11px}
        .field-grid{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
        .field{min-width:0;margin-bottom:17px}.field.full{grid-column:1/-1}
        .form-label{display:block;margin-bottom:7px;color:#57453e;font-size:11px;font-weight:900}
        .input-icon{position:relative}
        .input-icon>i{position:absolute;top:50%;left:14px;z-index:2;transform:translateY(-50%);color:var(--rose);font-size:14px;pointer-events:none}
        .form-control{width:100%;min-height:47px;padding:11px 13px 11px 41px;border:1px solid #ead8c9;border-radius:12px;background:#fffdfa;color:var(--brown);font:600 12px 'Nunito',sans-serif}
        .form-control:focus{border-color:var(--rose);background:#fff;box-shadow:0 0 0 4px rgba(189,133,137,.13);outline:0}
        .form-control::placeholder{color:#b3a69e}
        .field-help{display:block;margin-top:6px;color:#998a82;font-size:10px;line-height:1.5}
        .form-divider{margin:6px 0 23px}
        .service-heading{margin-bottom:20px}
        .form-actions{display:flex;justify-content:flex-end;gap:10px;padding-top:20px;margin-top:8px;border-top:1px solid var(--line)}
        .btn-save{min-width:170px;min-height:45px;padding:11px 18px;border:1px solid var(--brown);border-radius:11px;background:var(--brown);color:#fff;font:900 11px 'Nunito',sans-serif;letter-spacing:.2px;box-shadow:0 6px 14px rgba(85,32,29,.13);cursor:pointer;transition:.2s}
        .btn-save:hover{border-color:var(--brown-soft);background:var(--brown-soft);color:#fff;transform:translateY(-1px)}
        .btn-save i{margin-right:6px}
        .btn-cancel{display:inline-flex;align-items:center;justify-content:center;min-height:45px;padding:10px 19px;border:1px solid #d9cbc0;border-radius:11px;background:transparent;color:#725f56;font-size:11px;font-weight:900}
        .btn-cancel:hover{background:#f5eee6;color:var(--brown)}
        @media(max-width:1100px){.topbar{padding-right:3%!important;padding-left:3%!important;gap:12px!important}.center-nav{gap:13px!important}.center-nav a{font-size:8px!important}}
        @media(max-width:900px){.profile-grid{grid-template-columns:1fr}.profile-summary-content{display:grid;grid-template-columns:90px 1fr;align-items:center;column-gap:16px}.profile-avatar{grid-row:span 2;margin: -35px 0 0}.profile-summary h2{align-self:end}.role-badge{width:fit-content;align-self:start}.summary-divider,.summary-detail,.verification-card{grid-column:1/-1}.summary-divider{width:100%}}
        @media(max-width:850px){.topbar{display:flex!important;flex-wrap:wrap!important;justify-content:space-between!important;min-height:auto!important;padding:11px 18px!important;gap:12px!important}.center-nav{order:3!important;width:100%!important;justify-content:center!important;flex-wrap:wrap!important;gap:12px 20px!important;padding:5px 0 3px!important}.top-actions{margin-left:auto!important}.profile-hero{padding:30px 28px}.profile-hero-art{flex-basis:150px;width:150px;margin-right:0}.orbit-one{width:135px;height:135px}.orbit-two{width:108px;height:108px}.art-avatar{width:86px;height:86px;font-size:40px}}
        @media(max-width:600px){.provider-announcement-group{grid-template-columns:1fr 1fr;padding:0 14px;gap:10px}.provider-announcement-item.center{display:none}.topbar{padding:9px 4%!important}.nav-brand span{font-size:28px!important}.center-nav{gap:10px 14px!important}.center-nav a{font-size:8px!important}.top-actions{gap:5px!important}.notification-menu{right:-43px;width:min(350px,calc(100vw - 22px))}.page-wrap{width:92%;padding:24px 0 42px}.profile-hero{min-height:auto;padding:28px 22px 25px;margin-bottom:19px}.profile-hero-art{display:none}.profile-hero h1{font-size:36px}.profile-hero p{font-size:12px}.hero-perks{gap:9px 14px;margin-top:17px}.hero-perks span{font-size:10px}.profile-form-card{padding:22px 18px 23px}.form-card-heading h2{font-size:18px}.field-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.form-actions{flex-direction:column-reverse}.form-actions>*{width:100%;text-align:center}.profile-summary-content{padding:0 18px 21px}.summary-detail strong{font-size:10px}}
    
        /* Customer My Profile layout alignment */
        .profile-layout{display:grid;grid-template-columns:minmax(250px,310px) minmax(0,1fr);gap:22px;align-items:start}
        .profile-summary,.profile-form-card{border:1px solid #eadfce;border-radius:21px;background:rgba(255,253,248,.96);box-shadow:0 9px 25px rgba(85,32,29,.055)}
        .profile-summary-top{height:112px;background:radial-gradient(circle at 82% 20%,rgba(255,255,255,.23) 0 42px,transparent 43px),linear-gradient(125deg,#55201d,#875653 58%,#8d9366)}
        .profile-summary-content{padding:0 25px 27px}
        .profile-avatar{width:96px;height:96px;margin-top:-48px;border:6px solid #fffdf8;background:linear-gradient(145deg,#f3dfdc,#d9dce5);color:#70423c;font-size:42px;box-shadow:0 7px 18px rgba(85,32,29,.10)}
        .profile-summary h2{font-family:Georgia,'Times New Roman',serif;font-size:21px;font-weight:600}
        .role-badge{background:#edf0e3;color:#737b4e;padding:7px 14px}
        .summary-divider{margin:22px 0 17px;background:#eadfce}
        .verification-card{padding:15px;border:1px solid #eadfce;border-radius:14px;background:#f8f0e8}
        .profile-form-card{padding:30px 34px 32px}
        .form-card-heading{padding-bottom:20px;margin-bottom:24px;border-bottom:1px solid #eadfce}
        .form-card-icon{width:46px;height:46px;flex-basis:46px;border-radius:14px;background:#f3dfdc;color:#70423c;font-size:20px}
        .form-card-heading h2{font-family:Georgia,'Times New Roman',serif;font-size:20px;font-weight:700}
        .form-card-heading p{font-size:11px}
        .form-label{font-size:11px;letter-spacing:.15px}
        .form-control{min-height:49px;border-color:#ead8c9;border-radius:12px;background:#fffdfa}
        @media(max-width:900px){.profile-layout{grid-template-columns:1fr}.profile-summary-content{display:grid;grid-template-columns:90px 1fr;align-items:center;column-gap:16px}.profile-avatar{grid-row:span 2;margin:-35px 0 0}.profile-summary h2{align-self:end}.role-badge{width:fit-content;align-self:start}.summary-divider,.summary-detail,.verification-card{grid-column:1/-1}.summary-divider{width:100%}}
        @media(max-width:600px){.profile-summary-content{display:block;padding:0 18px 21px}.profile-avatar{margin:-35px 0 12px}.profile-form-card{padding:22px 18px 23px}}

        /* CUSTOMER MY PROFILE REFERENCE: PROVIDER PAGE VISUAL MATCH */
        body {
            background:
                radial-gradient(ellipse at 4% 32%, rgba(217,220,229,.48) 0, rgba(217,220,229,0) 24%),
                radial-gradient(ellipse at 98% 55%, rgba(233,199,197,.38) 0, rgba(233,199,197,0) 25%),
                var(--cream);
        }
        .provider-announcement {
            background: linear-gradient(90deg, #55201d, #70423c 55%, #8d9366);
            color: #fffdf8;
            font-family: 'Nunito', sans-serif;
        }
        .provider-announcement-item i { color: #dceaf5; }
        .topbar {
            background: #fffdf8 !important;
            border-bottom: 1px solid #eadfce !important;
            box-shadow: 0 3px 12px rgba(85,32,29,.035) !important;
        }
        .nav-brand, .nav-brand span, .nav-brand i,
        .center-nav a { color: #55201d !important; }
        .center-nav a:hover, .center-nav a.active { color: #8d9366 !important; }
        .center-nav a.active:after { background: #bd8589 !important; }
        .top-icon { width:31px !important;height:31px !important;min-width:31px !important;background:#e9c7c5 !important;color:#55201d !important; }
        .top-icon:hover { background:#dcaeae !important;color:#55201d !important; }
        .top-icon.active { background:#e9c7c5 !important;color:#55201d !important; }

        .page-wrap { width:min(1160px,91%);padding:30px 0 42px; }
        .profile-hero {
            min-height:235px;
            padding:34px 48px;
            margin-bottom:25px;
            border:1px solid #d7dce0;
            border-left:5px solid #8d9366;
            border-radius:5px 27px 27px 5px;
            background:linear-gradient(112deg,#fff8eb 0%,#fff2e4 49%,#dce7ed 100%);
            box-shadow:0 12px 30px rgba(85,32,29,.09);
        }
        .profile-hero:before {
            background:radial-gradient(circle,rgba(141,147,102,.34),rgba(141,147,102,0) 70%);
        }
        .hero-eyebrow { color:#59652f; }
        .profile-hero h1 { color:#641d1b;font-family:Georgia,'Times New Roman',serif;font-weight:500; }
        .profile-hero p { color:#8b7068; }
        .hero-perks { gap:10px 12px; }
        .hero-perks span { padding:7px 13px;border-radius:999px;color:#55201d; }
        .hero-perks span:nth-child(1) { background:#f8e1a8;color:#55201d; }
        .hero-perks span:nth-child(1) i { color:#55201d; }
        .hero-perks span:nth-child(2) { background:#efc3c0;color:#55201d; }
        .hero-perks span:nth-child(2) i { color:#762d30; }
        .hero-perks span:nth-child(3) { background:#dfe4ca;color:#39431f; }
        .hero-perks span:nth-child(3) i { color:#59652f; }
        .art-orbit { border-color:rgba(89,101,47,.5); }
        .art-orbit.orbit-two { border-color:rgba(190,55,62,.5); }
        .art-avatar { background:linear-gradient(145deg,#e3e8ed 0%,#f0c9c5 58%,#f6d88f 100%);color:#55201d; }
        .art-tag { background:#354a23; }
        .art-spark { color:#c43a40; }
        .spark-two { color:#e18a35; }

        .profile-layout { grid-template-columns:minmax(250px,310px) minmax(0,1fr);gap:22px; }
        .profile-summary, .profile-form-card {
            border:1px solid #eadfce;
            border-radius:21px;
            background:rgba(255,253,248,.96);
            box-shadow:0 9px 25px rgba(85,32,29,.055);
        }
        .profile-summary-top {
            height:112px;
            background:
                radial-gradient(circle at 82% 20%,rgba(255,255,255,.28) 0 42px,transparent 43px),
                linear-gradient(125deg,#641d1b 0%,#8a302e 48%,#3f5b64 78%,#747d45 100%);
        }
        .profile-summary-content { padding:0 25px 27px; }
        .profile-avatar {
            width:96px;height:96px;margin-top:-48px;
            border:6px solid #fffdf8;
            background:linear-gradient(145deg,#e3e8ed,#f0c9c5 62%,#f6d88f);
            color:#55201d;font-size:42px;
            box-shadow:0 7px 18px rgba(85,32,29,.10);
        }
        .profile-summary h2 { color:#55201d;font-family:Georgia,'Times New Roman',serif;font-size:21px;font-weight:600; }
        .role-badge { background:#78824d;color:#fffdf8;padding:7px 14px; }
        .summary-divider { margin:22px 0 17px;background:#eadfce; }
        .summary-detail-icon { background:#f3dfdc;color:#70423c; }
        .summary-detail small { color:#8b7068; }
        .summary-detail strong { color:#55201d; }
        .verification-card { padding:15px;border-color:#eadfce;border-radius:14px;background:linear-gradient(110deg,#f4ead8,#e2e8d4); }
        .verification-heading { color:#8b7068; }
        .verification-heading i { color:#59652f; }
        .verification-status { background:#78824d;color:#fffdf8; }
        .verification-status.pending { background:#f8e1a8;color:#704f17; }
        .verification-status.rejected { background:#f0c9c5;color:#762d30; }
        .profile-form-card { padding:30px 34px 32px; }
        .form-card-heading { padding-bottom:20px;margin-bottom:24px;border-bottom:1px solid #eadfce; }
        .form-card-icon { background:linear-gradient(145deg,#d77e7d,#bd8589);color:#55201d; }
        .form-card-heading h2 { color:#55201d;font-family:Georgia,'Times New Roman',serif;font-size:20px;font-weight:700; }
        .form-card-heading p { color:#8b7068;font-size:11px; }
        .form-label { color:#641d1b;font-size:11px;letter-spacing:.15px; }
        .form-control { min-height:49px;border-color:#c9cfd5;border-radius:12px;background:#fffdfa; }
        .form-control:focus { border-color:#8d9366;box-shadow:0 0 0 4px rgba(141,147,102,.2); }
        .input-icon>i { color:#49677f; }
        .field-help { color:#8b7068; }
        .form-divider { background:#eadfce; }
        .btn-save { border-color:#641d1b;background:linear-gradient(100deg,#641d1b,#8a302e 58%,#59652f); }
        .btn-save:hover { border-color:#354a23;background:linear-gradient(100deg,#59652f,#354a23); }
        .btn-cancel { border-color:#d9c6b8;background:#fffdf8;color:#70423c; }
        .btn-cancel:hover { background:#f3dfdc;color:#55201d; }
        .custom-alert { border-radius:13px;padding:14px 16px; }

        /* Notification dropdown uses the same blue-grey treatment as customer My Profile. */
        .notification-wrapper { position:relative;z-index:1100; }
        .notification-trigger { cursor:pointer; }
        .notification-menu {
            position:absolute;top:calc(100% + 12px);right:0;
            width:340px;max-width:calc(100vw - 28px);
            padding:0;margin:0;
            border:1px solid #d9dce5 !important;border-radius:14px;
            background:#fffdf8;box-shadow:0 14px 36px rgba(78,54,41,.16);
            overflow:hidden;z-index:1100;
            opacity:0;visibility:hidden;transform:translateY(8px);
            transition:opacity .18s ease,transform .18s ease,visibility .18s;
        }
        .notification-menu.show { opacity:1;visibility:visible;transform:translateY(0); }
        .notification-menu-header {
            display:flex;justify-content:space-between;align-items:center;
            padding:15px 17px 12px;color:#4e3629;
            border-bottom:1px solid #e4e6ec;background:#f7f8fb;
        }
        .notification-menu-header>div { display:flex;flex-direction:column;gap:3px; }
        .notification-menu-header strong { color:#4e3629;font:900 13px 'Nunito',sans-serif; }
        .notification-menu-header>div span { color:#71839b;font-size:10px; }
        .notification-unread-count { padding:0;border-radius:0;background:transparent;color:#71839b;font-size:10px; }
        .notification-menu-list { max-height:330px;overflow-y:auto;background:#fffdf8; }
        .notification-item {
            display:flex;align-items:flex-start;gap:10px;
            padding:12px 15px;background:#fffdf8;
            border-bottom:1px solid #e9eaf0;white-space:normal;
        }
        .notification-item.unread { background:#f1f4f8;box-shadow:none !important; }
        .notification-item-icon {
            display:flex;align-items:center;justify-content:center;
            flex:0 0 38px;width:38px;height:38px;border-radius:50%;
            background:#e5e9f0;color:#61758f;font-size:17px;
        }
        .notification-item-content { display:flex;flex:1;min-width:0;flex-direction:column; }
        .notification-item-top { display:flex;align-items:center;justify-content:space-between;gap:8px; }
        .notification-item-top strong { color:#4e3629;font-size:11px;font-weight:900; }
        .notification-item-content p { margin:3px 0 5px;color:#786b64;font-size:10px;line-height:1.45;overflow-wrap:anywhere; }
        .notification-item-bottom { display:flex;align-items:center;justify-content:space-between;gap:8px; }
        .notification-item-bottom small { color:#8995a6;font-size:9px; }
        .notification-unread-dot { background:#8295ad; }
        .notification-read-label { color:#8995a6;font-size:9px; }
        .mark-notification-form { margin-top:8px; }
        .mark-notification-form button {
            display:inline-flex;align-items:center;gap:5px;padding:5px 11px;
            border:1px solid #d9dce5;border-radius:20px;background:transparent;
            color:#61758f;font:800 10px 'Nunito',sans-serif;cursor:pointer;
        }
        .mark-notification-form button:hover { border-color:#8295ad;background:#e9edf3;color:#344b66; }
        .notification-empty { gap:7px;padding:25px 15px;color:#786b64; }
        .notification-empty i { color:#71839b;font-size:21px; }
        .notification-empty strong { color:#786b64;font-size:11px; }
        .notification-empty span { color:#786b64;font-size:10px; }
        .notification-menu-footer { padding:12px;background:#e9edf3; }
        .notification-menu-footer a { color:#4e3629;font:800 10px 'Nunito',sans-serif; }
        .notification-menu-footer a:hover { color:#344b66; }
        @media(max-width:900px) {
            .profile-layout { grid-template-columns:1fr; }
            .profile-summary-content { display:block;padding:0 22px 22px; }
            .profile-avatar { margin:-48px auto 13px; }
            .profile-summary h2 { text-align:center; }
            .role-badge { width:fit-content;margin:0 auto; }
            .summary-divider { display:block; }
            .summary-detail,.verification-card { grid-column:auto; }
            .summary-detail { display:flex; }
            .verification-card { display:block; }
            .profile-hero { padding:30px 28px; }
        }
        @media(max-width:600px) {
            .page-wrap { width:92%;padding:22px 0 42px; }
            .profile-hero { min-height:auto;padding:28px 22px 25px;margin-bottom:19px; }
            .profile-hero-art { display:none; }
            .profile-hero h1 { font-size:38px; }
            .profile-hero p { font-size:12px; }
            .hero-perks { gap:9px 14px;margin-top:17px; }
            .hero-perks span { font-size:10px; }
            .profile-form-card { padding:22px 18px 23px; }
            .field-grid { grid-template-columns:1fr; }
            .field.full { grid-column:auto; }
            .form-actions { flex-direction:column-reverse; }
            .form-actions>* { width:100%;text-align:center; }
            .profile-summary-content { padding:0 18px 21px; }
            .notification-menu { position:fixed !important;top:62px !important;right:12px !important;left:auto !important;width:340px;max-width:calc(100vw - 24px);transform:translateY(8px); }
            .notification-menu.show { transform:translateY(0); }
        }

    </style>
</head>
<body>
    <div class="provider-announcement" aria-label="EaseHome provider announcements">
        <div class="provider-announcement-track">
            <div class="provider-announcement-group">
                <div class="provider-announcement-item"><i class="bi bi-house-heart-fill"></i><span>Your trusted home maintenance partner</span></div>
                <div class="provider-announcement-item center"><span>Grow your service business with EaseHome</span><i class="bi bi-stars"></i></div>
                <div class="provider-announcement-item right"><i class="bi bi-shield-check"></i><span>Reliable Services | Trusted Providers</span></div>
            </div>
            <div class="provider-announcement-group" aria-hidden="true">
                <div class="provider-announcement-item"><i class="bi bi-house-heart-fill"></i><span>Your trusted home maintenance partner</span></div>
                <div class="provider-announcement-item center"><span>Grow your service business with EaseHome</span><i class="bi bi-stars"></i></div>
                <div class="provider-announcement-item right"><i class="bi bi-shield-check"></i><span>Reliable Services | Trusted Providers</span></div>
            </div>
        </div>
    </div>

    <header class="topbar">
        <a href="dashboard.php" class="nav-brand">
            <i class="bi bi-house-heart-fill"></i><span>EaseHome</span>
        </a>

        <nav class="center-nav" aria-label="Provider navigation">
            <a href="dashboard.php">Dashboard</a>
            <a href="service_requests.php">Service Requests</a>
            <a href="quotations.php">Quotations</a>
            <a href="bookings.php">Bookings</a>
        </nav>

        <div class="top-actions">
            <div class="notification-wrapper">
                <button type="button" class="top-icon notification-trigger"
                        aria-label="Notifications" title="Notifications"
                        aria-haspopup="true" aria-expanded="false"
                        onclick="toggleNotificationMenu(this)">
                    <i class="bi bi-bell"></i>
                    <?php if ($unread_notifications > 0): ?>
                        <span class="notification-count">
                            <?php echo $unread_notifications > 99 ? "99+" : $unread_notifications; ?>
                        </span>
                    <?php endif; ?>
                </button>

                <div class="notification-menu" id="notificationMenu">
                    <div class="notification-menu-header">
                        <div>
                            <strong>Notifications</strong>
                            <span>Stay updated with your latest activity</span>
                        </div>
                        <?php if ($unread_notifications > 0): ?>
                            <span class="notification-unread-count">
                                <?php echo $unread_notifications; ?> new
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="notification-menu-list">
                        <?php if ($recent_notifications && $recent_notifications->num_rows > 0): ?>
                            <?php while ($notification = $recent_notifications->fetch_assoc()): ?>
                                <div class="notification-item <?php echo (int)$notification["is_read"] === 0 ? "unread" : ""; ?>">
                                    <div class="notification-item-icon">
                                        <i class="bi bi-bell"></i>
                                    </div>
                                    <div class="notification-item-content">
                                        <div class="notification-item-top">
                                            <strong><?php echo htmlspecialchars($notification["title"]); ?></strong>
                                            <?php if ((int)$notification["is_read"] === 0): ?>
                                                <span class="notification-unread-dot" title="Unread"></span>
                                            <?php else: ?>
                                                <span class="notification-read-label">Read</span>
                                            <?php endif; ?>
                                        </div>
                                        <p><?php echo htmlspecialchars($notification["message"]); ?></p>
                                        <div class="notification-item-bottom">
                                            <small><?php echo htmlspecialchars(date("d M Y, g:i A", strtotime($notification["created_at"]))); ?></small>
                                            <?php if ((int)$notification["is_read"] === 0): ?>
                                                <form method="POST" class="mark-notification-form">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">
                                                    <input type="hidden" name="notification_id" value="<?php echo (int)$notification["notification_id"]; ?>">
                                                    <button type="submit" name="mark_notification" value="1">Mark as Read</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="notification-empty">
                                <i class="bi bi-bell-slash"></i>
                                <strong>You're all caught up</strong>
                                <span>No notifications yet.</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="notification-menu-footer">
                        <a href="../notifications.php">View All Notifications <i class="bi bi-arrow-right"></i></a>
                    </div>
                </div>
            </div>

            <a href="profile.php" class="top-icon active" title="My Profile" aria-label="My Profile">
                <i class="bi bi-person"></i>
            </a>
            <a href="../logout.php" class="top-icon" title="Log Out" aria-label="Log Out">
                <i class="bi bi-box-arrow-right"></i>
            </a>
        </div>
    </header>

    <main class="page-wrap">
        <section class="profile-hero">
            <div class="profile-hero-copy">
                <span class="hero-eyebrow"><i class="bi bi-stars"></i> YOUR EASEHOME PROVIDER ACCOUNT</span>
                <h1>Your space, your details.</h1>
                <p>Keep your personal information and service details up to date so customers can connect with you and find the right home-care support.</p>
                <div class="hero-perks">
                    <span><i class="bi bi-shield-check"></i> Your details, protected</span>
                    <span><i class="bi bi-tools"></i> Your services, your way</span>
                    <span><i class="bi bi-person-check"></i> Always in your control</span>
                </div>
            </div>
            <div class="profile-hero-art" aria-hidden="true">
                <span class="art-orbit orbit-one"></span>
                <span class="art-orbit orbit-two"></span>
                <span class="art-spark spark-one">✦</span>
                <span class="art-spark spark-two">✧</span>
                <div class="art-avatar"><i class="bi bi-person-workspace"></i></div>
                <span class="art-tag"><i class="bi bi-house-heart-fill"></i></span>
            </div>
        </section>

        <?php if ($message !== ""): ?>
            <div class="alert alert-<?php echo $message_type; ?> alert-dismissible fade show custom-alert" role="alert">
                <?php if ($message_type === "success"): ?>
                    <i class="bi bi-check-circle-fill me-2"></i>
                <?php else: ?>
                    <i class="bi bi-exclamation-circle-fill me-2"></i>
                <?php endif; ?>
                <?php echo htmlspecialchars($message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="profile-layout">
            <aside class="profile-summary">
                <div class="profile-summary-top">
                    <span>YOUR PROVIDER PROFILE</span>
                    <i class="bi bi-house-heart-fill"></i>
                </div>
                <div class="profile-summary-content">
                    <div class="profile-avatar"><i class="bi bi-person-fill"></i></div>
                    <h2><?php echo htmlspecialchars($profile["full_name"]); ?></h2>
                    <span class="role-badge"><i class="bi bi-tools"></i> Service Provider</span>

                    <div class="summary-divider"></div>

                    <div class="summary-detail">
                        <span class="summary-detail-icon"><i class="bi bi-envelope"></i></span>
                        <div><small>EMAIL ADDRESS</small><strong><?php echo htmlspecialchars($profile["email"]); ?></strong></div>
                    </div>
                    <div class="summary-detail">
                        <span class="summary-detail-icon"><i class="bi bi-telephone"></i></span>
                        <div><small>PHONE NUMBER</small><strong><?php echo htmlspecialchars($profile["phone_number"]); ?></strong></div>
                    </div>
                    <div class="summary-detail">
                        <span class="summary-detail-icon"><i class="bi bi-geo-alt"></i></span>
                        <div><small>SERVICE AREA</small><strong><?php echo htmlspecialchars($profile["service_area"] !== "" ? $profile["service_area"] : "Not provided yet"); ?></strong></div>
                    </div>
                    <div class="summary-divider"></div>

                    <div class="verification-card">
                        <div class="verification-heading">
                            <i class="bi bi-shield-check"></i>
                            <span>ACCOUNT VERIFICATION</span>
                        </div>
                        <span class="verification-status <?php echo htmlspecialchars($verification); ?>">
                            <i class="bi bi-patch-check-fill"></i>
                            <?php echo htmlspecialchars(ucfirst($verification)); ?>
                        </span>
                        <p>Your verification status can only be changed by the EaseHome administrator.</p>
                    </div>
                </div>
            </aside>

            <form method="POST" class="profile-form-card">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">

                <div class="form-card-heading">
                    <div class="form-card-icon"><i class="bi bi-person-lines-fill"></i></div>
                    <div>
                        <h2>Personal Information</h2>
                        <p>Update the details associated with your provider account.</p>
                    </div>
                </div>

                <div class="field-grid">
                    <div class="field full">
                        <label class="form-label" for="full_name">Full Name</label>
                        <div class="input-icon"><i class="bi bi-person"></i>
                            <input id="full_name" type="text" name="full_name" class="form-control" maxlength="100" value="<?php echo htmlspecialchars($profile["full_name"]); ?>" required>
                        </div>
                    </div>
                    <div class="field">
                        <label class="form-label" for="email">Email Address</label>
                        <div class="input-icon"><i class="bi bi-envelope"></i>
                            <input id="email" type="email" name="email" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($profile["email"]); ?>" required>
                        </div>
                    </div>
                    <div class="field">
                        <label class="form-label" for="phone_number">Phone Number</label>
                        <div class="input-icon"><i class="bi bi-telephone"></i>
                            <input id="phone_number" type="tel" name="phone_number" class="form-control" maxlength="20" value="<?php echo htmlspecialchars($profile["phone_number"]); ?>" required>
                        </div>
                    </div>
                </div>

                <div class="form-divider"></div>

                <div class="form-card-heading service-heading">
                    <div class="form-card-icon"><i class="bi bi-tools"></i></div>
                    <div>
                        <h2>Service Information</h2>
                        <p>Let customers know where and when you provide your services.</p>
                    </div>
                </div>

                <div class="field-grid">
                    <div class="field full">
                        <label class="form-label" for="service_area">Service Area</label>
                        <div class="input-icon"><i class="bi bi-geo-alt"></i>
                            <input id="service_area" type="text" name="service_area" class="form-control" maxlength="150" placeholder="Example: Shah Alam, Selangor" value="<?php echo htmlspecialchars($profile["service_area"]); ?>" required>
                        </div>
                        <small class="field-help">Enter the locations where you provide home maintenance services.</small>
                    </div>
                    <div class="field full">
                        <label class="form-label" for="availability">Availability</label>
                        <div class="input-icon"><i class="bi bi-clock"></i>
                            <input id="availability" type="text" name="availability" class="form-control" maxlength="100" placeholder="Example: Monday - Saturday, 9 AM - 6 PM" value="<?php echo htmlspecialchars($profile["availability"]); ?>" required>
                        </div>
                        <small class="field-help">Enter your working days and available hours.</small>
                    </div>
                </div>

                <div class="form-actions">
                    <a href="dashboard.php" class="btn-cancel">Cancel</a>
                    <button type="submit" class="btn-save"><i class="bi bi-check2-circle"></i> Save Changes</button>
                </div>
            </form>
        </div>
    </main>

<script>
function toggleNotificationMenu(button) {
    const menu = document.getElementById("notificationMenu");
    if (!menu) return;
    const isOpen = menu.classList.toggle("show");
    button.setAttribute("aria-expanded", isOpen ? "true" : "false");
}
document.addEventListener("click", function(event) {
    const wrapper = document.querySelector(".notification-wrapper");
    const menu = document.getElementById("notificationMenu");
    const trigger = document.querySelector(".notification-trigger");
    if (wrapper && menu && !wrapper.contains(event.target)) {
        menu.classList.remove("show");
        if (trigger) trigger.setAttribute("aria-expanded", "false");
    }
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<?php
$conn->close();
?>
</body>
</html>
