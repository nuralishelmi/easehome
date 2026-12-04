<?php
session_start();

require_once "config/database.php";
require_once "includes/notification_helper.php";

// LOGIN CHECK
if (!isset($_SESSION["user_id"]) || !isset($_SESSION["role"])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION["user_id"];
$role = $_SESSION["role"];

// ROLE-BASED NAVIGATION
$dashboard_link = "";
$navigation_links = [];

switch ($role) {
    case "customer":
        $dashboard_link = "customer/dashboard.php";
        $navigation_links = [
            ["label" => "Dashboard", "url" => "customer/dashboard.php"],
            ["label" => "My Requests", "url" => "customer/my_requests.php"],
            ["label" => "Quotations", "url" => "customer/view_quotations.php"],
            ["label" => "My Bookings", "url" => "customer/my_bookings.php"],
            ["label" => "Complaints", "url" => "customer/submit_complaint.php"]
        ];
        break;

    case "provider":
        $dashboard_link = "provider/dashboard.php";
        $navigation_links = [
            ["label" => "Dashboard", "url" => "provider/dashboard.php"],
            ["label" => "Service Requests", "url" => "provider/service_requests.php"],
            ["label" => "Quotations", "url" => "provider/quotations.php"],
            ["label" => "Bookings", "url" => "provider/bookings.php"],
        ];
        break;

    case "admin":
        $dashboard_link = "admin/dashboard.php";
        $navigation_links = [
            ["label" => "Dashboard", "url" => "admin/dashboard.php"],
            ["label" => "Users", "url" => "admin/manage_users.php"],
            ["label" => "Providers", "url" => "admin/manage_providers.php"],
            ["label" => "Categories", "url" => "admin/manage_categories.php"],
            ["label" => "Bookings", "url" => "admin/manage_bookings.php"],
            ["label" => "Complaints", "url" => "admin/manage_complaints.php"]
        ];
        break;

    default:
        header("Location: login.php");
        exit();
}

// GENERATE CSRF TOKEN
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// HANDLE MARK AS READ
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (
        !isset($_POST["csrf_token"]) ||
        !isset($_SESSION["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        die("Invalid request. Please refresh the page.");
    }

    $notification_id = (int) ($_POST["notification_id"] ?? 0);

    if ($notification_id > 0) {
        $update_stmt = $conn->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE notification_id = ?
              AND user_id = ?
        ");

        if ($update_stmt) {
            $update_stmt->bind_param("ii", $notification_id, $user_id);
            $update_stmt->execute();
            $update_stmt->close();
        }
    }

    header("Location: notifications.php");
    exit();
}

// GET NOTIFICATIONS
$notification_stmt = $conn->prepare("
    SELECT
        n.notification_id,
        n.title,
        n.message,
        n.type,
        n.related_id,
        n.is_read,
        n.created_at,
        CASE
            WHEN n.type = 'service_request'
                THEN n.related_id
            WHEN n.type = 'complaint_update'
                THEN complaint_request.request_id
            WHEN n.type = 'quotation_rejected'
                THEN quotation_request.request_id
            WHEN n.type IN (
                'quotation_accepted',
                'booking_update',
                'booking_status',
                'booking_completed',
                'service_completed'
            ) OR n.title = 'Service Completed'
                THEN booking_request.request_id
            ELSE NULL
        END AS service_request_id
    FROM notifications n
    LEFT JOIN complaint notification_complaint
        ON n.type = 'complaint_update'
        AND notification_complaint.complaint_id = n.related_id
    LEFT JOIN bookings complaint_booking
        ON complaint_booking.booking_id = notification_complaint.booking_id
    LEFT JOIN quotations complaint_quotation
        ON complaint_quotation.quotation_id = complaint_booking.quotation_id
    LEFT JOIN service_requests complaint_request
        ON complaint_request.request_id = complaint_quotation.request_id
    LEFT JOIN quotations rejected_quotation
        ON n.type = 'quotation_rejected'
        AND rejected_quotation.quotation_id = n.related_id
    LEFT JOIN service_requests quotation_request
        ON quotation_request.request_id = rejected_quotation.request_id
    LEFT JOIN bookings notification_booking
        ON (
            n.type IN (
                'quotation_accepted',
                'booking_update',
                'booking_status',
                'booking_completed',
                'service_completed'
            ) OR n.title = 'Service Completed'
        )
        AND notification_booking.booking_id = n.related_id
    LEFT JOIN quotations booking_quotation
        ON booking_quotation.quotation_id = notification_booking.quotation_id
    LEFT JOIN service_requests booking_request
        ON booking_request.request_id = booking_quotation.request_id
    WHERE n.user_id = ?
    ORDER BY n.created_at DESC
");

$notification_stmt->bind_param("i", $user_id);
$notification_stmt->execute();
$notifications = $notification_stmt->get_result();

// GET UNREAD COUNT
$unread_count = getUnreadNotificationCount($conn, $user_id);
$total_notifications = (int) $notifications->num_rows;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

    <style>
:root{--ink:#4b2a24;--muted:#88766f;--cream:#f4eee8;--paper:#fffaf6;--line:#e7d8ce;--rose:#c96f83;--rose-soft:#f6dfe2;--blue:#49677f;--blue-soft:#e2edf4;--sage:#71866d;--sage-soft:#e6eee2;--gold:#b88743}
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;min-height:100vh;color:var(--ink);font-family:'Nunito',sans-serif;background:radial-gradient(ellipse at 5% 12%,rgba(201,111,131,.17),transparent 27%),radial-gradient(ellipse at 95% 24%,rgba(73,103,127,.17),transparent 30%),radial-gradient(ellipse at 70% 95%,rgba(184,135,67,.12),transparent 28%),#f4eee8}a{text-decoration:none}
.customer-announcement{height:34px;min-height:34px;width:100%;overflow:hidden;background:linear-gradient(90deg,#4b2a24,#76504b 48%,#49677f);color:#fffaf6;font-size:10px;font-weight:900;letter-spacing:.35px;white-space:nowrap}.customer-announcement-track{display:flex;width:200%;height:34px;animation:easehomeCustomerAnnouncement 55s linear infinite!important;will-change:transform}.customer-announcement-group{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:center;gap:16px;flex:0 0 50%;width:50%;height:34px;padding:0 5%}.customer-announcement-item{display:flex;align-items:center;gap:8px}.customer-announcement-item.center{justify-content:center}.customer-announcement-item.right{justify-content:flex-end}.customer-announcement-item i{color:#f1b8c2;font-size:12px}@keyframes easehomeCustomerAnnouncement{from{transform:translateX(0)}to{transform:translateX(-50%)}}
.topbar{position:sticky;top:0;z-index:1050;display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:22px;width:100%;height:70px;padding:0 4.3%;background:#fffaf7;border-bottom:1px solid #e5d5cc;box-shadow:none;backdrop-filter:none}.nav-brand{display:inline-flex;align-items:center;gap:9px;color:var(--ink);white-space:nowrap}.nav-brand i{font-size:21px}.nav-brand span{font-family:'Caveat',cursive;font-size:35px;font-weight:700;line-height:1}.center-nav{display:flex;align-items:center;justify-content:center;gap:clamp(18px,2vw,35px);height:100%;white-space:nowrap}.center-nav a{position:relative;display:inline-flex;align-items:center;height:100%;padding:0 0 8px;color:var(--ink);font-size:10px;font-weight:900;letter-spacing:.65px;text-transform:uppercase}.center-nav a:hover,.center-nav a.active{color:var(--blue)}.center-nav a.active:after{content:"";position:absolute;bottom:17px;left:0;right:0;height:3px;border-radius:0;background:#b87972}.top-actions{justify-self:end;display:flex;align-items:center;gap:12px}.top-icon{position:relative;width:39px;height:39px;display:inline-flex;align-items:center;justify-content:center;border-radius:50%;background:#e9c9c5;color:var(--ink);font-size:16px;transition:.2s}.top-icon:hover{background:#d79aa5;color:var(--ink);transform:translateY(-1px)}
.page-container{width:min(1450px,92%);margin:0 auto;padding:27px 0 38px}.hero-card{position:relative;isolation:isolate;display:flex;align-items:center;justify-content:space-between;gap:25px;min-height:158px;overflow:hidden;margin-bottom:19px;padding:25px 34px;border:1px solid rgba(255,255,255,.35);border-radius:23px;background:linear-gradient(112deg,#4b2a24 0%,#80505b 48%,#49677f 100%);box-shadow:0 15px 32px rgba(75,42,36,.16)}.hero-card:before,.hero-card:after{content:"";position:absolute;z-index:-1;border:1px solid rgba(255,255,255,.2);border-radius:50%;pointer-events:none}.hero-card:before{width:310px;height:310px;right:11%;top:-210px;box-shadow:0 0 0 20px rgba(255,255,255,.055),0 0 0 44px rgba(255,255,255,.035)}.hero-card:after{width:190px;height:190px;right:-30px;bottom:-140px;box-shadow:0 0 0 18px rgba(255,255,255,.06)}.hero-copy{position:relative;z-index:1;max-width:820px}.hero-eyebrow{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:9px;color:#f6d6d7;font-size:9px;font-weight:900;letter-spacing:1.45px;text-transform:uppercase}.hero-eyebrow:before{content:"";width:29px;height:2px;background:#f1b8c2}.hero-tag{display:inline-flex;align-items:center;padding:5px 10px;border:1px solid rgba(255,255,255,.25);border-radius:30px;background:rgba(255,255,255,.13);color:#fff;font-size:8px;letter-spacing:.7px}.hero-copy h1{margin:0 0 7px;color:#fffaf6;font-family:'Playfair Display',serif;font-size:clamp(28px,3vw,39px);font-weight:700;letter-spacing:-.5px;line-height:1.15}.hero-copy h1 em{color:#f4c3cb;font-style:italic}.hero-copy p{max-width:700px;margin:0;color:rgba(255,250,246,.82);font-size:12px;line-height:1.7}.hero-art{position:relative;flex:0 0 130px;height:112px;display:grid;place-items:center;color:#fff}.hero-art:before{content:"";position:absolute;width:104px;height:104px;border:1px solid rgba(255,255,255,.35);border-radius:42% 58% 55% 45%;background:rgba(255,255,255,.12);transform:rotate(-12deg)}.hero-art:after{content:"";position:absolute;width:66px;height:66px;border:1px dashed rgba(255,255,255,.5);border-radius:50%;transform:translate(30px,-22px)}.hero-art i{position:relative;z-index:1;font-size:48px;filter:drop-shadow(0 5px 5px rgba(0,0,0,.18))}
.stats-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px;margin-bottom:25px}.stat-card{position:relative;display:flex;flex-direction:column;justify-content:space-between;min-height:96px;overflow:hidden;padding:15px 18px;border:1px solid rgba(255,255,255,.25);border-radius:16px;box-shadow:0 8px 19px rgba(75,42,36,.09)}.stat-card.pink{background:linear-gradient(130deg,#b84f70,#d78391)}.stat-card.yellow{background:linear-gradient(130deg,#49677f,#6689a1)}.stat-card.lavender{background:linear-gradient(130deg,#657c62,#8ba184)}.stat-label{color:rgba(255,255,255,.88);font-size:10px;font-weight:900;letter-spacing:.75px;text-transform:uppercase}.stat-number{margin-top:5px;color:#fff;font-family:'Playfair Display',serif;font-size:29px;font-weight:700;line-height:1}.stat-icon{position:absolute;right:17px;bottom:12px;width:40px;height:40px;display:grid;place-items:center;border:1px solid rgba(255,255,255,.25);border-radius:12px;background:rgba(255,255,255,.13);color:#fff;font-size:19px}
.section-heading{display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:14px;margin:0 0 13px}.section-kicker{color:var(--rose);font-size:9px;font-weight:900;letter-spacing:1.2px;text-transform:uppercase}.section-heading h2{margin:4px 0 4px;color:var(--ink);font-family:'Playfair Display',serif;font-size:23px;font-weight:700}.section-heading p{margin:0;color:var(--muted);font-size:11px}.unread-badge{display:inline-flex;align-items:center;gap:7px;padding:8px 13px;border:1px solid #e8c4cc;border-radius:30px;background:#f9e9ec;color:#985466;font-size:10px;font-weight:900}
.notifications-panel{padding:15px;border:1px solid #e7d8ce;border-radius:19px;background:rgba(255,250,246,.93);box-shadow:0 10px 27px rgba(75,42,36,.065)}.notification-list{display:flex;flex-direction:column;gap:10px}.notification-card{position:relative;display:flex;align-items:center;gap:14px;min-height:91px;padding:14px 17px;border:1px solid #eadfd8;border-left:4px solid #8ca7ba;border-radius:14px;background:#fffdfa;box-shadow:0 3px 10px rgba(75,42,36,.025);transition:transform .2s,border-color .2s,box-shadow .2s}.notification-card:hover{transform:translateY(-2px);border-color:#d6b9b5;box-shadow:0 8px 19px rgba(75,42,36,.075)}.notification-card.notification-unread{border-color:#e8cbd0;border-left-color:#c96f83;background:linear-gradient(100deg,#fff4f4,#fffdfa 72%)}.notification-icon{width:43px;height:43px;min-width:43px;display:grid;place-items:center;border-radius:13px;background:#e5edf3;color:#49677f;font-size:17px}.notification-card.notification-unread .notification-icon{background:#f4dfe3;color:#a34f68}.notification-details{flex:1;min-width:0}.notification-title{display:flex;align-items:center;flex-wrap:wrap;gap:7px;margin:0 0 5px;color:var(--ink);font-size:13px;font-weight:900}.new-badge{display:inline-flex;padding:3px 8px;border-radius:20px;background:#f2d6dc;color:#91465b;font-size:8px;font-weight:900;letter-spacing:.5px}.notification-reference{display:inline-flex;align-items:center;padding:3px 7px;border:1px solid #d4e0e8;border-radius:20px;background:#eaf1f6;color:#49677f;font-size:8px;font-weight:900;letter-spacing:.4px}.notification-message{margin:0 0 6px;color:#81716a;font-size:11px;line-height:1.6;overflow-wrap:anywhere}.notification-date{display:inline-flex;align-items:center;gap:5px;color:#92969a;font-size:9px;font-weight:700}.notification-action{display:flex;align-items:center;justify-content:flex-end;min-width:112px}.mark-read-button{display:inline-flex;align-items:center;gap:5px;padding:8px 12px;border:1px solid #e5c3cb;border-radius:22px;background:#f8e8eb;color:#985466;font:900 10px 'Nunito',sans-serif;white-space:nowrap;transition:.2s}.mark-read-button:hover{border-color:#a94f68;background:#a94f68;color:#fff}.read-status{display:inline-flex;align-items:center;gap:5px;padding:7px 11px;border-radius:20px;background:#e8efe5;color:#607b5c;font-size:10px;font-weight:900;white-space:nowrap}.empty-card{padding:48px 18px;border:1px dashed #d8c5ba;border-radius:15px;background:linear-gradient(135deg,#fffaf6,#f0f5f8);text-align:center}.empty-icon{width:66px;height:66px;display:grid;place-items:center;margin:0 auto 13px;border-radius:19px;background:#f4dfe3;color:#a34f68;font-size:26px}.empty-card h3{margin:0 0 7px;color:var(--ink);font-family:'Playfair Display',serif;font-size:18px;font-weight:700}.empty-card p{margin:0;color:var(--muted);font-size:11px}.dashboard-footer{width:92%;margin:15px auto 0;padding:14px 10px 18px;border-top:1px solid #dfcec4;color:#8a7770;text-align:center;font-size:8px;letter-spacing:1.15px}
@media(max-width:900px){.topbar{grid-template-columns:1fr auto;height:auto;min-height:60px}.center-nav{grid-column:1/-1;grid-row:2;flex-wrap:wrap;padding:2px 0 6px}.top-actions{grid-column:2;grid-row:1}.page-container{width:94%}.stats-grid{gap:10px}}
@media(max-width:650px){.topbar{display:grid;grid-template-columns:1fr auto;padding:8px 4%}.nav-brand span{font-size:28px}.center-nav{justify-content:flex-start;gap:10px 16px}.center-nav a{font-size:8px}.page-container{padding-top:20px}.hero-card{min-height:0;padding:21px;gap:8px}.hero-art{flex-basis:80px;height:80px}.hero-art:before{width:76px;height:76px}.hero-art:after{width:48px;height:48px}.hero-art i{font-size:35px}.stats-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.stat-card:last-child{grid-column:1/-1}.notifications-panel{padding:11px}.notification-card{padding:12px;gap:10px}.notification-action{min-width:0}}
@media(max-width:460px){.customer-announcement-group{gap:24px}.customer-announcement-item{font-size:8px}.hero-card{align-items:flex-start}.hero-copy h1{font-size:25px}.hero-copy p{font-size:10px}.hero-art{flex-basis:55px;height:55px}.hero-art:before{width:53px;height:53px}.hero-art:after{width:34px;height:34px;transform:translate(15px,-12px)}.hero-art i{font-size:25px}.stats-grid{gap:8px}.stat-card{min-height:88px;padding:12px}.stat-number{font-size:25px}.section-heading h2{font-size:20px}.notification-card{flex-wrap:wrap;align-items:flex-start}.notification-icon{width:36px;height:36px;min-width:36px;font-size:15px}.notification-title{font-size:11px}.notification-message{font-size:10px}.notification-action{width:100%;justify-content:flex-start;padding-left:46px}}
@media(prefers-reduced-motion:reduce){.customer-announcement-track{animation:none!important}*,*:before,*:after{transition:none!important}}

        /* NAVIGATION MENU: use the uploaded administrator dashboard as the style reference */
        .topbar {
            position: sticky !important;
            top: 0 !important;
            z-index: 1050 !important;
            display: grid !important;
            grid-template-columns: 1fr auto 1fr !important;
            align-items: center !important;
            gap: 24px !important;
            width: 100% !important;
            height: 57px !important;
            min-height: 57px !important;
            padding: 0 4.5% !important;
            margin: 0 !important;
            background: #FFFCF8 !important;
            border-bottom: 1px solid #E3D5CC !important;
            box-shadow: none !important;
        }
        .topbar .nav-brand {
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            width: fit-content !important;
            margin: 0 !important;
            padding: 0 !important;
            color: #4B2A24 !important;
            white-space: nowrap !important;
        }
        .topbar .nav-brand span {
            color: #4B2A24 !important;
            font-family: 'Caveat', cursive !important;
            font-size: 31px !important;
            font-weight: 700 !important;
            line-height: 1 !important;
        }
        .topbar .nav-brand i { color: #4B2A24 !important; font-size: 19px !important; }
        .topbar .center-nav {
            display: flex !important;
            justify-content: center !important;
            align-items: center !important;
            gap: clamp(13px, 2vw, 27px) !important;
            height: auto !important;
            white-space: nowrap !important;
        }
        .topbar .center-nav a {
            position: relative !important;
            display: inline-flex !important;
            align-items: center !important;
            height: auto !important;
            padding: 0 !important;
            color: #4B2A24 !important;
            font-family: 'Nunito', sans-serif !important;
            font-size: 9px !important;
            font-weight: 900 !important;
            letter-spacing: .65px !important;
            line-height: 1.2 !important;
            text-transform: uppercase !important;
            text-decoration: none !important;
        }
        .topbar .center-nav a:hover,
        .topbar .center-nav a.active { color: #49677F !important; }
        .topbar .center-nav a.active::after {
            content: '' !important;
            position: absolute !important;
            left: 0 !important;
            right: 0 !important;
            bottom: -8px !important;
            height: 2px !important;
            background: #A96F68 !important;
        }
        .topbar .top-actions {
            justify-self: end !important;
            display: flex !important;
            align-items: center !important;
            justify-content: flex-end !important;
            gap: 9px !important;
        }
        .topbar .top-actions .top-icon {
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
            background: #E7C9C5 !important;
            color: #4B2A24 !important;
            font-size: 14px !important;
            text-decoration: none !important;
        }
        .topbar .top-actions .top-icon:hover { background: #C8D9E8 !important; color: #4B2A24 !important; }
        @media (max-width: 1100px) {
            .topbar { height: 57px !important; min-height: 57px !important; padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
            .topbar .center-nav { height: 57px !important; gap: 13px !important; }
        }
        @media (max-width: 850px) {
            .topbar { display: flex !important; flex-wrap: wrap !important; justify-content: space-between !important; padding: 11px 18px !important; }
            .topbar .center-nav { order: 3 !important; width: 100% !important; justify-content: center !important; flex-wrap: wrap !important; gap: 12px 20px !important; padding: 5px 0 3px !important; }
            .topbar .top-actions { margin-left: auto !important; }
        }
        @media (max-width: 600px) {
            .topbar .nav-brand span { font-size: 30px !important; }
            .topbar .center-nav { gap: 10px 14px !important; }
            .topbar .center-nav a { font-size: 9px !important; }
            .topbar .top-actions { gap: 4px !important; }
        }
        /* Keep the existing announcement-bar animation unchanged. */
        .customer-announcement-track {
            animation: easehomeCustomerAnnouncement 55s linear infinite !important;
            animation-play-state: running !important;
        }
        @keyframes easehomeCustomerAnnouncement {
            0% { transform: translateX(0); }
            100% { transform: translateX(-50%); }
        }
</style>
</head>

<body>

    <!-- ANNOUNCEMENT BAR -->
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

    <!-- NAVIGATION -->
    <header class="topbar">
        <a class="nav-brand" href="<?php echo htmlspecialchars($dashboard_link); ?>">
            <i class="bi bi-house-heart-fill"></i>
            <span>EaseHome</span>
        </a>

        <nav class="center-nav" aria-label="Main navigation">
            <?php foreach ($navigation_links as $link): ?>
                <a href="<?php echo htmlspecialchars($link["url"]); ?>" class="<?php echo ($role === "admin" && $link["label"] === "Dashboard") ? "active" : ""; ?>">
                    <?php echo htmlspecialchars($link["label"]); ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="top-actions">
            <a class="top-icon" href="notifications.php" aria-label="Notifications" title="Notifications">
                <i class="bi bi-bell"></i>
            </a>
            <?php if ($role !== "admin"): ?>
                <a class="top-icon" href="<?php echo htmlspecialchars($dashboard_link); ?>" aria-label="Dashboard" title="Dashboard">
                    <i class="bi bi-person"></i>
                </a>
            <?php endif; ?>
            <a class="top-icon" href="logout.php" aria-label="Logout" title="Logout">
                <i class="bi bi-box-arrow-right"></i>
            </a>
        </div>
    </header>

    <!-- MAIN CONTENT -->
    <main class="page-container">

        <section class="hero-card">
            <div class="hero-copy">
                <div class="hero-eyebrow">
                    <span>A LITTLE CARE FOR YOUR HOME</span>
                    <span class="hero-tag">NOTIFICATIONS</span>
                </div>
                <h1>Stay informed,<em> every step of the way.</em></h1>
                <p>All your EaseHome updates in one place. Keep track of service requests, bookings, quotations and important account activities.</p>
            </div>
            <div class="hero-art" aria-hidden="true">
                <i class="bi bi-bell"></i>
            </div>
        </section>

        <section class="stats-grid">
            <div class="stat-card pink">
                <span class="stat-label">Total Notifications</span>
                <strong class="stat-number"><?php echo (int) $total_notifications; ?></strong>
                <i class="bi bi-bell stat-icon"></i>
            </div>
            <div class="stat-card yellow">
                <span class="stat-label">Unread Notifications</span>
                <strong class="stat-number"><?php echo (int) $unread_count; ?></strong>
                <i class="bi bi-envelope stat-icon"></i>
            </div>
            <div class="stat-card lavender">
                <span class="stat-label">Read Notifications</span>
                <strong class="stat-number"><?php echo max(0, (int) $total_notifications - (int) $unread_count); ?></strong>
                <i class="bi bi-check2-all stat-icon"></i>
            </div>
        </section>

        <section>
            <div class="section-heading">
                <div>
                    <span class="section-kicker">YOUR EASEHOME ACTIVITY</span>
                    <h2>All Notifications</h2>
                    <p>Review your latest updates and mark notifications as read.</p>
                </div>
                <span class="unread-badge">
                    <i class="bi bi-envelope-fill"></i>
                    <?php echo (int) $unread_count; ?> Unread
                </span>
            </div>

            <div class="notifications-panel">
                <?php if ($notifications && $notifications->num_rows > 0): ?>
                    <div class="notification-list">
                        <?php while ($notification = $notifications->fetch_assoc()): ?>
                            <article class="notification-card <?php echo (int) $notification["is_read"] === 0 ? "notification-unread" : ""; ?>">
                                <div class="notification-icon">
                                    <i class="bi bi-bell"></i>
                                </div>

                                <div class="notification-details">
                                    <h3 class="notification-title">
                                        <?php echo htmlspecialchars($notification["title"] ?? "Notification"); ?>
                                        <?php if (!empty($notification["service_request_id"])): ?>
                                            <span class="notification-reference">SR<?php echo str_pad((string) (int) $notification["service_request_id"], 4, "0", STR_PAD_LEFT); ?></span>
                                        <?php endif; ?>
                                        <?php if ((int) $notification["is_read"] === 0): ?>
                                            <span class="new-badge">NEW</span>
                                        <?php endif; ?>
                                    </h3>

                                    <p class="notification-message">
                                        <?php echo htmlspecialchars($notification["message"] ?? ""); ?>
                                    </p>

                                    <span class="notification-date">
                                        <i class="bi bi-clock"></i>
                                        <?php echo date("d M Y, h:i A", strtotime($notification["created_at"])); ?>
                                    </span>
                                </div>

                                <div class="notification-action">
                                    <?php if ((int) $notification["is_read"] === 0): ?>
                                        <form method="POST" action="notifications.php">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">
                                            <input type="hidden" name="notification_id" value="<?php echo (int) $notification["notification_id"]; ?>">
                                            <button type="submit" class="mark-read-button">
                                                <i class="bi bi-check2"></i>
                                                Mark as Read
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="read-status">
                                            <i class="bi bi-check2-all"></i>
                                            Read
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-card">
                        <div class="empty-icon"><i class="bi bi-bell-slash"></i></div>
                        <h3>You're All Caught Up</h3>
                        <p>There are no notifications to show right now. New updates will appear here.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

    </main>

<footer class="dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

<?php
$notification_stmt->close();
$conn->close();
?>
