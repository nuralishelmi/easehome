
<?php
session_start();
require_once "../config/database.php";

// CUSTOMER LOGIN CHECK
if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../login.php");
    exit();
}

// CSRF protection and mark-as-read action for the notification dropdown.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_notification"])) {
    $submitted_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $submitted_token)) {
        http_response_code(403);
        die("Invalid request. Please refresh the page and try again.");
    }

    $notification_id = (int) ($_POST["notification_id"] ?? 0);

    if ($notification_id > 0) {
        $mark_stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?");
        if ($mark_stmt) {
            $mark_stmt->bind_param("ii", $notification_id, $_SESSION["user_id"]);
            $mark_stmt->execute();
            $mark_stmt->close();
        }
    }

    header("Location: my_requests.php");
    exit();
}

$full_name = htmlspecialchars($_SESSION["full_name"] ?? "Customer");
$user_id = (int) $_SESSION["user_id"];

// GET CUSTOMER ID
$customer_sql = "SELECT customer_id FROM customer WHERE user_id = ?";
$customer_stmt = $conn->prepare($customer_sql);
$customer_stmt->bind_param("i", $user_id);
$customer_stmt->execute();

$customer_result = $customer_stmt->get_result();
$customer = $customer_result->fetch_assoc();

if (!$customer) {
    die("Customer profile not found.");
}

$customer_id = (int) $customer["customer_id"];

// GET UNREAD NOTIFICATION COUNT
$notification_sql = "
    SELECT COUNT(*) AS unread_count
    FROM notifications
    WHERE user_id = ? AND is_read = 0
";

$notification_stmt = $conn->prepare($notification_sql);
$notification_stmt->bind_param("i", $user_id);
$notification_stmt->execute();

$notification_result = $notification_stmt->get_result();
$unread_notifications = (int) $notification_result->fetch_assoc()["unread_count"];

$notification_stmt->close();

// Fetch the five most recent notifications for the bell dropdown.
$recent_notifications = [];
$recent_sql = "SELECT notification_id, title, message, created_at, is_read FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5";
$recent_stmt = $conn->prepare($recent_sql);
if ($recent_stmt) {
    $recent_stmt->bind_param("i", $user_id);
    if ($recent_stmt->execute()) {
        $recent_result = $recent_stmt->get_result();
        while ($row = $recent_result->fetch_assoc()) $recent_notifications[] = $row;
    }
    $recent_stmt->close();
}

// GET SERVICE REQUESTS
$sql = "SELECT
            sr.request_id,
            sc.category_name,
            sr.description,
            sr.location,
            sr.preferred_date,
            sr.status,
            (
                SELECT COUNT(*)
                FROM quotations q
                WHERE q.request_id = sr.request_id
            ) AS quotation_count
        FROM service_requests sr
        INNER JOIN service_categories sc
            ON sr.category_id = sc.category_id
        WHERE sr.customer_id = ?
        ORDER BY sr.request_id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $customer_id);
$stmt->execute();

$result = $stmt->get_result();

// CALCULATE REQUEST STATISTICS
$total_requests = (int) $result->num_rows;
$pending_requests = 0;
$progress_requests = 0;
$quotation_requests = 0;

$requests = [];

while ($request_row = $result->fetch_assoc()) {

    $request_status = strtolower(
        str_replace(" ", "_", (string) $request_row["status"])
    );

    if ($request_status === "pending") {
        $pending_requests++;
    }

    if ($request_status === "in_progress") {
        $progress_requests++;
    }

    if ((int) $request_row["quotation_count"] > 0) {
        $quotation_requests++;
    }

    $requests[] = $request_row;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Service Requests | EaseHome</title>

    <!-- BOOTSTRAP -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <!-- BOOTSTRAP ICONS -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >

    <!-- GOOGLE FONTS -->
    <link
        href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800;900&display=swap"
        rel="stylesheet"
    >

    <style>

        :root {
            --cream: #F5EEE5;
            --soft-cream: #FFFAF5;
            --olive: #65613F;
            --green: #8D8B4C;
            --yellow: #C1BC77;
            --pink: #F7DDD5;
            --brown: #6B403B;
            --muted: #927D76;
            --border: #EAE1DC;
            --rose: #D8A4AF;
            --lavender: #CCC3D1;
            --white: #FFFFFF;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--cream);
            color: var(--brown);
            font-family: 'Nunito', sans-serif;
        }

        a {
            text-decoration: none;
        }

        /* =========================================
           TOP NAVIGATION
        ========================================= */

        .page-navbar {
            position: sticky;
            top: 0;
            z-index: 1000;

            display: grid;
            grid-template-columns: 1fr auto 1fr;
            align-items: center;

            min-height: 75px;
            padding: 8px 5%;

            background: var(--soft-cream);

            box-shadow: 0 3px 15px rgba(107, 64, 59, 0.06);
        }

        /* LOGO */

        .navbar-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;

            color: var(--brown) !important;

            font-family: 'Caveat', cursive;
            font-size: 35px;
            font-weight: 700;

            white-space: nowrap;
            margin: 0;
        }

        .navbar-brand i {
            font-size: 29px;
        }

        /* CENTRED NAVIGATION MENU */

        .navbar-menu {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 32px;
        }

        .navbar-menu a {
            position: relative;

            display: inline-flex;
            align-items: center;

            padding: 10px 0;

            color: var(--brown);
            font-size: 14px;
            font-weight: 900;

            white-space: nowrap;
            transition: 0.2s ease;
        }

        .navbar-menu a:hover {
            color: var(--green);
        }

        /* ACTIVE PAGE UNDERLINE */

        .navbar-menu a.active {
            color: var(--green);
        }

        .navbar-menu a.active::after {
            content: "";

            position: absolute;
            left: 0;
            bottom: 0;

            width: 100%;
            height: 3px;

            background: var(--rose);
            border-radius: 10px;
        }

        /* RIGHT NAVIGATION ICONS */

        .nav-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 11px;
        }

        .nav-icon {
            position: relative;

            width: 48px;
            height: 48px;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 50%;

            background: #92904D;
            color: white;

            font-size: 17px;
            transition: 0.2s ease;
        }

        .nav-icon:hover {
            background: var(--olive);
            color: white;
            transform: translateY(-2px);
        }

        /* NOTIFICATION BADGE */

        .notification-badge {
            position: absolute;
            top: -5px;
            right: -5px;

            min-width: 23px;
            height: 23px;

            display: flex;
            align-items: center;
            justify-content: center;

            padding: 0 6px;
            border-radius: 50%;

            background: #E63946;
            color: white;

            font-size: 11px;
            font-weight: 900;
        }

        /* MOBILE MENU BUTTON */

        .navbar-toggler {
            display: none;

            border: 1px solid var(--border);
            border-radius: 10px;

            background: transparent;
            color: var(--brown);

            padding: 8px 12px;
            font-size: 22px;
        }

        /* =========================================
           MAIN CONTAINER
        ========================================= */

        .page-container {
            max-width: 1550px;
            margin: 0 auto;
            padding: 38px 5% 65px;
        }

        /* =========================================
           WELCOME BANNER
        ========================================= */

        .welcome-banner {
            position: relative;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 25px;

            min-height: 190px;
            overflow: hidden;

            border-radius: 26px;
            padding: 32px 38px;

            background: linear-gradient(
                115deg,
                #FFFAF5 0%,
                #F7EDE3 58%,
                #EDEBCF 100%
            );

            box-shadow: 0 9px 26px rgba(107, 64, 59, 0.06);

            margin-bottom: 24px;
        }

        .welcome-copy {
            position: relative;
            z-index: 2;
            max-width: 760px;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 7px;

            color: var(--green);

            font-size: 10px;
            font-weight: 900;
            letter-spacing: 1.2px;
            text-transform: uppercase;

            margin-bottom: 9px;
        }

        .welcome-copy h1 {
            font-size: clamp(29px, 3vw, 38px);
            font-weight: 900;
            letter-spacing: -0.8px;

            margin: 0 0 8px;
            color: var(--brown);
        }

        .welcome-copy p {
            max-width: 680px;

            margin: 0;

            color: var(--muted);
            font-size: 13px;
            line-height: 1.75;
        }

        /* DECORATIVE CLIPBOARD */

        .welcome-art {
            position: relative;

            flex: 0 0 190px;
            height: 125px;

            display: grid;
            place-items: center;

            color: var(--olive);
        }

        .welcome-art::before {
            content: "";

            position: absolute;

            width: 128px;
            height: 128px;

            border-radius: 42% 58% 55% 45%;

            background: rgba(193, 188, 119, 0.28);

            transform: rotate(-12deg);
        }

        .welcome-art::after {
            content: "";

            position: absolute;

            width: 78px;
            height: 78px;

            border: 2px dashed rgba(101, 97, 63, 0.28);
            border-radius: 50%;

            transform: translate(35px, -25px);
        }

        .welcome-art i {
            position: relative;
            z-index: 1;

            font-size: 66px;

            filter: drop-shadow(
                0 5px 4px rgba(107, 64, 59, 0.12)
            );
        }

        /* =========================================
           REQUEST STATISTICS
        ========================================= */

        .request-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;

            margin-bottom: 22px;
        }

        .request-stat {
            position: relative;
            overflow: hidden;

            min-height: 112px;
            padding: 17px 19px;

            border-radius: 18px;

            display: flex;
            flex-direction: column;
            justify-content: space-between;

            box-shadow: 0 5px 17px rgba(107, 64, 59, 0.045);
        }

        .request-stat .stat-label {
            font-size: 11px;
            font-weight: 900;
            color: var(--brown);
        }

        .request-stat .stat-number {
            font-size: 29px;
            line-height: 1;
            font-weight: 900;
            color: var(--brown);
        }

        .request-stat .stat-icon {
            position: absolute;
            right: 17px;
            bottom: 14px;

            font-size: 34px;
            opacity: 0.22;
        }

        .request-stat.yellow {
            background: #E9E8C5;
        }

        .request-stat.pink {
            background: #F7DDD5;
        }

        .request-stat.olive {
            background: #8D8B4C;
        }

        .request-stat.olive .stat-label,
        .request-stat.olive .stat-number {
            color: white;
        }

        .request-stat.lavender {
            background: #DCD4E0;
        }

        /* =========================================
           PAGE HEADING
        ========================================= */

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;

            gap: 20px;
            flex-wrap: wrap;

            margin: 0 0 17px;
        }

        .page-heading h2 {
            font-size: 23px;
            font-weight: 900;

            margin: 0 0 5px;
            color: var(--brown);
        }

        .page-heading p {
            margin: 0;

            color: var(--muted);
            font-size: 13px;
        }

        /* NEW REQUEST BUTTON */

        .new-request-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;

            padding: 13px 21px;

            background: var(--olive);
            color: white;

            border-radius: 13px;

            font-size: 13px;
            font-weight: 900;

            box-shadow: 0 6px 14px rgba(101, 97, 63, 0.15);

            transition: 0.2s;
        }

        .new-request-btn:hover {
            background: var(--green);
            color: white;
            transform: translateY(-2px);
        }

        /* =========================================
           REQUEST HISTORY CARD
        ========================================= */

        .request-card {
            background: white;

            border: 1px solid rgba(234, 225, 220, 0.9);
            border-radius: 23px;

            padding: 26px;

            box-shadow: 0 8px 28px rgba(107, 64, 59, 0.055);
        }

        .card-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;

            gap: 15px;
            flex-wrap: wrap;

            margin-bottom: 20px;
        }

        .card-heading h4 {
            font-size: 18px;
            font-weight: 900;

            margin: 0;
            color: var(--brown);
        }

        .card-heading p {
            font-size: 12px;
            color: var(--muted);

            margin: 5px 0 0;
        }

        .request-count {
            display: inline-flex;
            align-items: center;
            gap: 7px;

            background: #F2EFCF;
            color: var(--olive);

            border-radius: 30px;
            padding: 9px 15px;

            font-size: 11px;
            font-weight: 900;
        }

        /* =========================================
           REQUEST TABLE
        ========================================= */

        .table-responsive {
            border-radius: 15px;
        }

        .table {
            --bs-table-bg: transparent;

            margin: 0;
            vertical-align: middle;

            min-width: 850px;
        }

        .table thead th {
            background: #F8F3EC;
            color: var(--olive);

            font-size: 10px;
            font-weight: 900;

            text-transform: uppercase;
            letter-spacing: 0.7px;

            padding: 16px 13px;
            border: 0;

            white-space: nowrap;
        }

        .table thead th:first-child {
            border-radius: 11px 0 0 11px;
        }

        .table thead th:last-child {
            border-radius: 0 11px 11px 0;
        }

        .table tbody td {
            padding: 17px 13px;

            border-bottom: 1px solid #F1EBE6;

            color: var(--brown);
            font-size: 12px;
        }

        .table tbody tr:last-child td {
            border-bottom: 0;
        }

        .table tbody tr:hover {
            background: #FFFCF8;
        }

        .request-id {
            font-weight: 900;
            color: var(--olive);
        }

        .service-name {
            font-weight: 900;
        }

        .description-cell {
            min-width: 170px;
            max-width: 250px;
            line-height: 1.6;
        }

        .location-cell {
            min-width: 130px;
        }

        .date-cell {
            white-space: nowrap;
            color: var(--muted) !important;
        }

        /* =========================================
           STATUS BADGES
        ========================================= */

        .status-badge {
            display: inline-block;

            padding: 7px 12px;
            border-radius: 30px;

            font-size: 10px;
            font-weight: 900;

            white-space: nowrap;
        }

        .status-pending {
            background: #F8E8B5;
            color: #80651D;
        }

        .status-approved,
        .status-completed {
            background: #DDE8CE;
            color: #52683B;
        }

        .status-rejected,
        .status-cancelled {
            background: #F7DDD5;
            color: #984E4B;
        }

        .status-in-progress {
            background: #DCE4F2;
            color: #4D6287;
        }

        .status-default {
            background: #ECE7E2;
            color: #74655E;
        }

        /* =========================================
           QUOTATION BUTTON
        ========================================= */

        .quotation-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;

            padding: 8px 12px;

            background: var(--olive);
            color: white;

            border-radius: 10px;

            font-size: 11px;
            font-weight: 900;

            white-space: nowrap;
            transition: 0.2s;
        }

        .quotation-btn:hover {
            background: var(--green);
            color: white;
        }

        .awaiting-text {
            display: inline-flex;
            align-items: center;
            gap: 6px;

            color: var(--muted);

            font-size: 11px;
            font-weight: 800;

            white-space: nowrap;
        }

        /* =========================================
           EMPTY STATE
        ========================================= */

        .empty-state {
            text-align: center;
            padding: 55px 15px;
        }

        .empty-icon {
            width: 78px;
            height: 78px;

            display: grid;
            place-items: center;

            margin: 0 auto 17px;

            border-radius: 24px;

            background: #F7E8E2;
            color: var(--brown);

            font-size: 31px;
        }

        .empty-state h5 {
            font-size: 18px;
            font-weight: 900;

            margin-bottom: 8px;
        }

        .empty-state p {
            color: var(--muted);
            font-size: 13px;

            margin-bottom: 20px;
        }

        /* =========================================
           RESPONSIVE DESIGN
        ========================================= */

        @media (max-width: 1100px) {

            .page-navbar {
                grid-template-columns: 1fr auto auto;
            }

            .navbar-toggler {
                display: flex;
                align-items: center;
                justify-content: center;

                grid-column: 2;

                border: 1px solid var(--border);
                border-radius: 10px;

                background: transparent;
                color: var(--brown);

                padding: 8px 12px;
                font-size: 22px;
            }

            .navbar-menu {
                display: none;

                grid-column: 1 / -1;
                grid-row: 2;

                flex-direction: column;
                align-items: stretch;

                gap: 5px;
                padding: 12px 0;

                border-top: 1px solid var(--border);
            }

            .navbar-menu.show {
                display: flex;
            }

            .navbar-menu a {
                padding: 12px;
            }

            .navbar-menu a.active::after {
                display: none;
            }

            .navbar-menu a.active {
                background: var(--pink);
                border-radius: 10px;
            }

            .nav-actions {
                grid-column: 3;
                grid-row: 1;
            }

            .page-container {
                padding-top: 30px;
            }

        }

        @media (max-width: 700px) {

            .page-navbar {
                padding: 10px 4%;
                gap: 10px;
            }

            .navbar-brand {
                font-size: 31px;
            }

            .nav-actions {
                gap: 7px;
            }

            .nav-icon {
                width: 40px;
                height: 40px;
                font-size: 16px;
            }

            .welcome-banner {
                padding: 25px 22px;
                min-height: 0;
            }

            .welcome-art {
                flex-basis: 105px;
                height: 95px;
            }

            .welcome-art i {
                font-size: 48px;
            }

            .request-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .page-heading {
                align-items: stretch;
            }

            .new-request-btn {
                width: 100%;
            }

            .request-card {
                padding: 18px 14px;
            }

            .page-container {
                padding: 25px 4% 45px;
            }

        }

        @media (max-width: 480px) {

            .navbar-brand {
                font-size: 28px;
            }

            .nav-icon {
                width: 35px;
                height: 35px;
            }

            .nav-actions {
                gap: 6px;
            }

            .welcome-copy h1 {
                font-size: 29px;
            }

            .welcome-art {
                display: none;
            }

            .request-stat {
                min-height: 100px;
                padding: 14px;
            }

        }

    

/* =========================================================
   EASEHOME CUSTOMER THEME - MY SERVICE REQUESTS
   Matches the redesigned customer dashboard
========================================================= */
:root {
    --cream: #FFF8E9;
    --soft-cream: #FFFCF5;
    --olive: #8E9366;
    --green: #8E9366;
    --yellow: #EEE2B6;
    --pink: #E9C7C5;
    --brown: #55201D;
    --muted: #927B70;
    --border: #E8DCCB;
    --rose: #BD8589;
    --lavender: #DFE4EB;
    --white: #FFFCF5;
}

body {
    background: var(--cream) !important;
    color: var(--brown) !important;
    font-family: 'Nunito', sans-serif;
}

/* Navigation: solid, persistent background matching Customer Dashboard */
.page-navbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    min-height: 57px !important;
    padding: 7px 4.5% !important;
    background: #fff8e9 !important;
    border-top: 0 !important;
    border-bottom: 1px solid rgba(85,32,29,.2) !important;
    box-shadow: none !important;
    backdrop-filter: none !important;
    -webkit-backdrop-filter: none !important;
}
.navbar-brand {
    color: var(--brown) !important;
    font-family: Georgia, 'Times New Roman', serif !important;
    font-size: 29px !important;
    font-weight: 600 !important;
    letter-spacing: -.8px;
}
.navbar-brand i { color: var(--rose); font-size: 23px !important; }
.navbar-menu { gap: clamp(14px, 2.1vw, 30px); }
.navbar-menu a {
    color: #72534B !important;
    font-size: 12px !important;
    font-weight: 800 !important;
    letter-spacing: .15px;
}
.navbar-menu a:hover,
.navbar-menu a.active { color: var(--brown) !important; }
.navbar-menu a.active::after {
    height: 2px !important;
    background: var(--rose) !important;
}
.nav-icon {
    width: 40px !important;
    height: 40px !important;
    background: var(--brown) !important;
    color: #fff !important;
    border: 1px solid rgba(85,32,29,.08);
}
.nav-icon:hover { background: var(--rose) !important; }
.notification-badge {
    min-width: 19px !important;
    height: 19px !important;
    font-size: 10px !important;
    border: 2px solid var(--soft-cream);
}
.navbar-toggler {
    border-radius: 999px !important;
    color: var(--brown) !important;
}

/* Main page width and spacing */
.page-container {
    width: min(1450px, 91%);
    max-width: 1450px !important;
    padding: 34px 0 65px !important;
}

/* Editorial welcome banner */
.welcome-banner {
    min-height: 205px !important;
    padding: 34px clamp(25px, 4vw, 58px) !important;
    margin-bottom: 25px !important;
    border: 1px solid rgba(85,32,29,.08);
    border-radius: 22px !important;
    background: linear-gradient(112deg, #EEE2B6 0%, #F5EBD0 58%, #E9DDAF 100%) !important;
    box-shadow: none !important;
}
.eyebrow {
    color: var(--olive) !important;
    font-size: 9px !important;
    letter-spacing: 1.8px !important;
}
.welcome-copy h1 {
    color: var(--brown) !important;
    font-family: Georgia, 'Times New Roman', serif;
    font-size: clamp(30px, 3.2vw, 42px) !important;
    font-weight: 500 !important;
    letter-spacing: -.6px !important;
}
.welcome-copy p {
    color: #806C61 !important;
    font-size: 13px !important;
    line-height: 1.8 !important;
}
.welcome-art {
    flex-basis: 180px !important;
    color: var(--brown) !important;
}
.welcome-art::before {
    width: 135px !important;
    height: 135px !important;
    background: rgba(189,133,137,.22) !important;
    border-radius: 50% !important;
}
.welcome-art::after {
    border-color: rgba(85,32,29,.25) !important;
}

/* Request summary cards */
.request-stats {
    gap: 15px !important;
    margin-bottom: 30px !important;
}
.request-stat {
    min-height: 116px !important;
    padding: 19px 21px !important;
    border: 1px solid rgba(85,32,29,.08);
    border-radius: 15px !important;
    box-shadow: 0 5px 16px rgba(85,32,29,.045) !important;
}
.request-stat.yellow { background: #EEE2B6 !important; }
.request-stat.pink { background: #E9C7C5 !important; }
.request-stat.olive { background: #8E9366 !important; }
.request-stat.lavender { background: #DFE4EB !important; }
.request-stat .stat-label {
    color: var(--brown) !important;
    font-size: 11px !important;
    font-weight: 800 !important;
}
.request-stat .stat-number {
    color: var(--brown) !important;
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 32px !important;
    font-weight: 600 !important;
}
.request-stat.olive .stat-label,
.request-stat.olive .stat-number { color: #fff !important; }
.request-stat .stat-icon {
    color: var(--brown);
    opacity: .16 !important;
}

/* Page heading and primary action */
.page-heading { margin-bottom: 17px !important; }
.page-heading h2 {
    color: var(--brown) !important;
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 27px !important;
    font-weight: 600 !important;
}
.page-heading p {
    color: var(--muted) !important;
    font-size: 12px !important;
}
.new-request-btn {
    padding: 12px 19px !important;
    background: var(--brown) !important;
    color: #fff !important;
    border: 1px solid var(--brown);
    border-radius: 999px !important;
    box-shadow: none !important;
    font-size: 11px !important;
    letter-spacing: .35px;
}
.new-request-btn:hover {
    background: var(--rose) !important;
    border-color: var(--rose) !important;
    transform: translateY(-2px);
}

/* Requests table container */
.request-card {
    padding: clamp(18px, 2.4vw, 30px) !important;
    background: #FFFCF5 !important;
    border: 1px solid var(--border) !important;
    border-radius: 18px !important;
    box-shadow: 0 7px 22px rgba(85,32,29,.045) !important;
}
.card-heading { margin-bottom: 19px !important; }
.card-heading h4 {
    color: var(--brown) !important;
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 21px !important;
    font-weight: 600 !important;
}
.card-heading h4 i { color: var(--rose); }
.card-heading p {
    color: var(--muted) !important;
    font-size: 11px !important;
}
.request-count {
    background: #F1E8CC !important;
    color: var(--brown) !important;
    border: 1px solid #E6D9B7;
    border-radius: 999px !important;
    padding: 8px 13px !important;
}

/* Table */
.table-responsive {
    border: 1px solid #EEE4D6;
    border-radius: 12px !important;
    background: #FFFCF5;
}
.table { min-width: 850px; }
.table thead th {
    background: #F0E7D7 !important;
    color: var(--brown) !important;
    font-size: 9px !important;
    letter-spacing: .8px !important;
    padding: 15px 13px !important;
}
.table thead th:first-child { border-radius: 0 !important; }
.table thead th:last-child { border-radius: 0 !important; }
.table tbody td {
    padding: 16px 13px !important;
    border-bottom: 1px solid #EEE5D9 !important;
    color: #72534B !important;
    font-size: 11px !important;
    line-height: 1.6;
}
.table tbody tr:hover { background: #FBF4E8 !important; }
.request-id { color: var(--brown) !important; font-weight: 900; }
.service-name { color: var(--brown) !important; font-weight: 800; }

/* Status labels */
.status-badge {
    padding: 6px 11px !important;
    border-radius: 999px !important;
    font-size: 9px !important;
}
.status-pending { background: #F1E2B7 !important; color: #765C20 !important; }
.status-approved,
.status-completed { background: #DDE4D0 !important; color: #52613D !important; }
.status-rejected,
.status-cancelled { background: #F0D8D4 !important; color: #874B48 !important; }
.status-in-progress { background: #DFE4EB !important; color: #4D5D76 !important; }
.status-default { background: #EEE8E0 !important; color: #74655E !important; }

.quotation-btn {
    padding: 8px 12px !important;
    background: var(--brown) !important;
    color: #fff !important;
    border-radius: 999px !important;
    font-size: 10px !important;
}
.quotation-btn:hover { background: var(--rose) !important; color: #fff !important; }
.awaiting-text { color: var(--muted) !important; font-size: 10px !important; }

/* Empty state */
.empty-state { padding: 58px 15px !important; }
.empty-icon {
    width: 76px !important;
    height: 76px !important;
    border-radius: 50% !important;
    background: #F2E4DC !important;
    color: var(--brown) !important;
}
.empty-state h5 {
    color: var(--brown);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 21px !important;
    font-weight: 600 !important;
}
.empty-state p { color: var(--muted) !important; }

/* Responsive refinements */
@media (max-width: 1100px) {
    .page-container { width: 92%; }
}
@media (max-width: 700px) {
    .page-container {
        width: 92%;
        padding: 24px 0 45px !important;
    }
    .page-navbar { padding: 9px 4% !important; }
    .navbar-menu a.active { background: #F2E4DC !important; }
    .welcome-banner {
        min-height: 0 !important;
        padding: 27px 23px !important;
        border-radius: 17px !important;
    }
    .welcome-copy h1 { font-size: 30px !important; }
    .request-stats { gap: 10px !important; }
    .request-stat {
        min-height: 105px !important;
        padding: 15px !important;
        border-radius: 13px !important;
    }
    .page-heading h2 { font-size: 24px !important; }
    .request-card {
        padding: 17px 13px !important;
        border-radius: 15px !important;
    }
    .card-heading h4 { font-size: 19px !important; }
}
@media (max-width: 480px) {
    .navbar-brand { font-size: 27px !important; }
    .request-stat .stat-number { font-size: 27px !important; }
}


/* =========================================================
   FINAL EASEHOME THEME
   Shared visual language with customer dashboard + create request
========================================================= */
:root {
    --cream: #FFF8EB;
    --soft-cream: #FFF8EB;
    --olive: #8D9366;
    --green: #8D9366;
    --yellow: #E9DDAF;
    --pink: #E9C7C5;
    --brown: #55201D;
    --muted: #8B7068;
    --border: #EADFCF;
    --rose: #BD8589;
    --lavender: #D9DCE5;
    --white: #FFFDF8;
}
html, body { min-height:100%; }
body {
    background: var(--cream) !important;
    color: var(--brown) !important;
    font-family:'Nunito',sans-serif !important;
    background-image:none !important;
}
.page-navbar {
    min-height:72px !important;
    padding:8px 4.3% !important;
    background:#FFF8EB !important;
    border-top:0 !important;
    border-bottom:1px solid rgba(85,32,29,.16) !important;
    box-shadow:none !important;
    backdrop-filter:none !important;
}
.navbar-brand {
    color:#55201D !important;
    font-family:'Caveat',cursive !important;
    font-size:35px !important;
    font-weight:700 !important;
    letter-spacing:0 !important;
}
.navbar-brand i { color:#55201D !important; font-size:22px !important; }
.navbar-menu { gap:clamp(20px,2.1vw,34px) !important; }
.navbar-menu a {
    color:#55201D !important;
    font-size:11px !important;
    font-weight:900 !important;
    letter-spacing:.55px !important;
    text-transform:uppercase !important;
    padding:10px 0 !important;
}
.navbar-menu a:hover,.navbar-menu a.active { color:#8D9366 !important; }
.navbar-menu a.active::after {
    height:2px !important;
    background:#BD8589 !important;
    border-radius:0 !important;
}
.nav-actions { gap:18px !important; }
.nav-icon {
    width:24px !important; height:30px !important;
    min-width:24px !important;
    border:0 !important; border-radius:0 !important;
    background:transparent !important;
    color:#55201D !important;
    font-size:15px !important;
}
.nav-icon:hover {
    background:transparent !important;
    color:#8D9366 !important;
    transform:none !important;
}
.notification-badge {
    top:-2px !important; right:-8px !important;
    min-width:15px !important; height:15px !important;
    padding:0 4px !important;
    border:1px solid #FFF8EB !important;
    font-size:9px !important;
}
.navbar-toggler {
    color:#55201D !important;
    border:1px solid #EADFCF !important;
    border-radius:8px !important;
}

/* Page frame */
.page-container {
    width:min(1450px,91%) !important;
    max-width:1450px !important;
    margin:0 auto !important;
    padding:34px 0 68px !important;
}

/* Welcome area: calm editorial banner */
.welcome-banner {
    min-height:210px !important;
    padding:35px clamp(25px,4vw,58px) !important;
    margin-bottom:25px !important;
    border:1px solid rgba(85,32,29,.08) !important;
    border-radius:3px !important;
    background:linear-gradient(112deg,#EEE2B6 0%,#F5EBD0 58%,#E9DDAF 100%) !important;
    box-shadow:none !important;
}
.eyebrow {
    color:#8D9366 !important;
    font-size:10px !important;
    letter-spacing:1.8px !important;
}
.welcome-copy h1 {
    color:#55201D !important;
    font-family:Georgia,'Times New Roman',serif !important;
    font-size:clamp(32px,3.2vw,43px) !important;
    font-weight:500 !important;
    letter-spacing:-.7px !important;
}
.welcome-copy p {
    color:#806C61 !important;
    font-size:13px !important;
    line-height:1.8 !important;
}
.welcome-art { color:#55201D !important; }
.welcome-art::before {
    background:rgba(189,133,137,.22) !important;
    border-radius:50% !important;
}
.welcome-art::after { border-color:rgba(85,32,29,.25) !important; }

/* Summary cards */
.request-stats { gap:15px !important; margin-bottom:32px !important; }
.request-stat {
    min-height:116px !important;
    padding:19px 21px !important;
    border:1px solid rgba(85,32,29,.08) !important;
    border-radius:3px !important;
    box-shadow:0 5px 16px rgba(85,32,29,.045) !important;
}
.request-stat.yellow { background:#EEE2B6 !important; }
.request-stat.pink { background:#E9C7C5 !important; }
.request-stat.olive { background:#8D9366 !important; }
.request-stat.lavender { background:#D9DCE5 !important; }
.request-stat .stat-label {
    color:#55201D !important; font-size:11px !important; font-weight:800 !important;
}
.request-stat .stat-number {
    color:#55201D !important;
    font-family:Georgia,'Times New Roman',serif !important;
    font-size:32px !important; font-weight:600 !important;
}
.request-stat.olive .stat-label,.request-stat.olive .stat-number { color:#fff !important; }
.request-stat .stat-icon { color:#55201D !important; opacity:.16 !important; }

/* Heading and primary action */
.page-heading { margin:0 0 18px !important; }
.page-heading h2 {
    color:#55201D !important;
    font-family:Georgia,'Times New Roman',serif !important;
    font-size:28px !important; font-weight:600 !important;
}
.page-heading p { color:#8B7068 !important; font-size:12px !important; }
.new-request-btn {
    padding:12px 20px !important;
    background:#55201D !important;
    color:#fff !important;
    border:1px solid #55201D !important;
    border-radius:2px !important;
    box-shadow:none !important;
    font-size:11px !important;
    font-weight:900 !important;
    letter-spacing:.35px !important;
}
.new-request-btn:hover {
    background:#BD8589 !important; border-color:#BD8589 !important;
    color:#fff !important; transform:translateY(-2px);
}

/* Request history */
.request-card {
    padding:clamp(20px,2.5vw,32px) !important;
    background:#FFFDF8 !important;
    border:1px solid #EADFCF !important;
    border-radius:3px !important;
    box-shadow:0 7px 22px rgba(85,32,29,.045) !important;
}
.card-heading { margin-bottom:20px !important; }
.card-heading h4 {
    color:#55201D !important;
    font-family:Georgia,'Times New Roman',serif !important;
    font-size:22px !important; font-weight:600 !important;
}
.card-heading h4 i { color:#BD8589 !important; }
.card-heading p { color:#8B7068 !important; font-size:11px !important; }
.request-count {
    background:#F1E8CC !important;
    color:#55201D !important;
    border:1px solid #E6D9B7 !important;
    border-radius:2px !important;
    padding:8px 13px !important;
}
.table-responsive {
    border:1px solid #EEE4D6 !important;
    border-radius:2px !important;
    background:#FFFDF8 !important;
}
.table { min-width:850px !important; }
.table thead th {
    background:#F0E7D7 !important;
    color:#55201D !important;
    font-size:9px !important;
    letter-spacing:.8px !important;
    padding:15px 13px !important;
}
.table tbody td {
    padding:16px 13px !important;
    border-bottom:1px solid #EEE5D9 !important;
    color:#72534B !important;
    font-size:11px !important;
    line-height:1.6 !important;
}
.table tbody tr:hover { background:#FBF4E8 !important; }
.request-id,.service-name { color:#55201D !important; }
.status-badge { border-radius:2px !important; font-size:9px !important; }
.status-pending { background:#F1E2B7 !important; color:#765C20 !important; }
.status-approved,.status-completed { background:#DDE4D0 !important; color:#52613D !important; }
.status-rejected,.status-cancelled { background:#F0D8D4 !important; color:#874B48 !important; }
.status-in-progress { background:#DFE4EB !important; color:#4D5D76 !important; }
.status-default { background:#EEE8E0 !important; color:#74655E !important; }
.quotation-btn {
    padding:8px 12px !important;
    background:#55201D !important;
    color:#fff !important;
    border-radius:2px !important;
    font-size:10px !important;
}
.quotation-btn:hover { background:#BD8589 !important; color:#fff !important; }
.awaiting-text { color:#8B7068 !important; font-size:10px !important; }
.empty-icon {
    border-radius:50% !important;
    background:#F2E4DC !important;
    color:#55201D !important;
}
.empty-state h5 {
    color:#55201D !important;
    font-family:Georgia,'Times New Roman',serif !important;
    font-size:22px !important;
    font-weight:600 !important;
}
.empty-state p { color:#8B7068 !important; }

@media(max-width:1100px) {
    .page-navbar { grid-template-columns:1fr auto auto !important; }
    .navbar-toggler { display:flex !important; grid-column:2 !important; }
    .navbar-menu {
        display:none !important; grid-column:1/-1 !important; grid-row:2 !important;
        flex-direction:column !important; align-items:stretch !important;
        gap:5px !important; padding:12px 0 !important;
        border-top:1px solid #EADFCF !important;
    }
    .navbar-menu.show { display:flex !important; }
    .navbar-menu a { padding:12px !important; }
    .navbar-menu a.active::after { display:none !important; }
    .navbar-menu a.active { background:#F2E4DC !important; border-radius:2px !important; }
    .nav-actions { grid-column:3 !important; grid-row:1 !important; }
}
@media(max-width:700px) {
    .page-container { width:92% !important; padding:25px 0 45px !important; }
    .page-navbar { padding:9px 4% !important; }
    .welcome-banner { min-height:0 !important; padding:27px 23px !important; }
    .welcome-copy h1 { font-size:30px !important; }
    .request-stats { grid-template-columns:repeat(2,minmax(0,1fr)) !important; gap:10px !important; }
    .request-stat { min-height:105px !important; padding:15px !important; }
    .page-heading { align-items:stretch !important; }
    .page-heading h2 { font-size:24px !important; }
    .new-request-btn { width:100% !important; justify-content:center !important; }
    .request-card { padding:17px 13px !important; }
    .card-heading h4 { font-size:19px !important; }
}
@media(max-width:480px) {
    .navbar-brand { font-size:29px !important; }
    .welcome-art { display:none !important; }
    .request-stat .stat-number { font-size:27px !important; }
}



        /* =========================================
           EDITORIAL SERVICE REQUEST LIST
        ========================================= */
        .request-grid {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .service-request-card {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 20px;
            padding: 18px 22px;
            background: #fffdf8;
            border: 1px solid #eadfcf;
            box-shadow: 0 4px 14px rgba(85,32,29,.035);
            transition: background .2s ease, box-shadow .2s ease;
        }
        .service-request-card:hover {
            background: #fffaf3;
            box-shadow: 0 8px 20px rgba(85,32,29,.07);
        }
        .request-card-top {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 7px;
            padding: 0;
        }
        .request-card-top .request-id {
            color: #55201d;
            font-size: 10px;
            font-weight: 900;
        }
        .request-card-top .status-badge {
            padding: 5px 10px;
            font-size: 9px;
        }
        .request-card-content { min-width: 0; padding: 0; }
        .request-category {
            color: #bd8589;
            font-size: 8px;
            font-weight: 900;
            letter-spacing: 1.2px;
        }
        .request-card-content h3 {
            margin: 3px 0 4px;
            color: #55201d;
            font-family: Georgia, serif;
            font-size: 21px;
            font-weight: 400;
        }
        .request-description {
            display: block;
            min-height: 0;
            margin: 0;
            overflow: visible;
            color: #806c65;
            font-size: 11px;
            line-height: 1.6;
        }
        .request-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 9px 22px;
            margin: 12px 0 0;
            padding: 10px 0 0;
            border-top: 1px solid #f0e7dc;
        }
        .request-meta span {
            display: flex;
            align-items: center;
            gap: 7px;
            color: #8b7068;
            font-size: 10px;
        }
        .request-meta i { color: #bd8589; font-size: 12px; }
        .request-card-footer {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            justify-content: center;
            gap: 10px;
            min-width: 145px;
            padding-left: 18px;
            border-left: 1px solid #f0e7dc;
        }
        .quotation-note { color: #8b7068; font-size: 9px; font-weight: 700; white-space: nowrap; }
        .quotation-note i { margin-right: 4px; color: #8d9366; }
        .request-action-link { color: #a94d3a; font-size: 10px; font-weight: 900; white-space: nowrap; }
        .request-action-link:hover { color: #55201d; }
        .request-action-pending { color: #9a8980; font-size: 9px; font-style: italic; }
        .editorial-empty {
            padding: 55px 20px;
            background: #fffdf8;
            border: 1px solid #eadfcf;
            text-align: center;
        }
        .editorial-empty h5 { margin-top: 12px; color: #55201d; font-family: Georgia, serif; font-size: 26px; font-weight: 400; }
        .editorial-empty p { max-width: 450px; margin: 8px auto 20px; color: #8b7068; font-size: 12px; line-height: 1.8; }
        @media (max-width: 650px) {
            .service-request-card { grid-template-columns: 1fr; gap: 13px; padding: 16px; }
            .request-card-footer {
                flex-direction: row;
                align-items: center;
                justify-content: space-between;
                min-width: 0;
                padding: 11px 0 0;
                border-left: 0;
                border-top: 1px solid #f0e7dc;
            }
            .request-meta { gap: 8px 16px; }
        }


        /* =====================================================
           FIXED MY REQUESTS PAGE STYLES
           These selectors match the HTML markup below.
           Theme: EaseHome Create Request page
        ====================================================== */

        :root {
            --cream: #FFF8EB;
            --soft-cream: #FFFDF8;
            --olive: #8D9366;
            --green: #8D9366;
            --yellow: #E9DDAF;
            --pink: #E9C7C5;
            --brown: #55201D;
            --muted: #8B7068;
            --border: #EADFCF;
            --rose: #BD8589;
            --lavender: #D9DCE5;
            --white: #FFFDF8;
        }

        body {
            background: #FFF8EB !important;
            color: #55201D;
            font-family: 'Nunito', sans-serif;
        }

        .page-container {
            width: min(1180px, 90%);
            max-width: 1180px;
            margin: 0 auto;
            padding: 30px 0 65px;
        }

        .breadcrumb-area {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0 0 22px;
            color: #8B7068;
            font-size: 12px;
        }

        .breadcrumb-area a { color: #8D9366; font-weight: 800; }
        .breadcrumb-area .current { color: #55201D; }

        .hero-card {
            position: relative;
            display: grid;
            grid-template-columns: minmax(0, 1.25fr) minmax(190px, .75fr);
            align-items: center;
            gap: 24px;
            min-height: 250px;
            margin-bottom: 25px;
            padding: 35px 5%;
            overflow: hidden;
            background: #D9DCE5;
            border: 1px solid #EADFCF;
            border-radius: 18px;
        }

        .hero-copy { position: relative; z-index: 2; }
        .hero-eyebrow {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 9px;
            margin-bottom: 10px;
            color: #8B7068;
            font-size: 10px;
            font-weight: 900;
            letter-spacing: 1.25px;
        }

        .hero-tag {
            padding: 5px 9px;
            background: rgba(255,253,248,.7);
            color: #8D9366;
            border-radius: 20px;
            font-size: 9px;
        }

        .hero-copy h1 {
            margin: 0 0 10px;
            color: #55201D;
            font-family: 'Nunito', sans-serif;
            font-size: clamp(29px, 4vw, 43px);
            font-weight: 800;
            line-height: 1.15;
        }

        .hero-copy h1 em { color: #8D9366; font-style: normal; }
        .hero-copy p {
            max-width: 650px;
            margin: 0 0 18px;
            color: #765E58;
            font-size: 13px;
            line-height: 1.8;
        }

        .primary-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 42px;
            padding: 10px 17px;
            border: 1px solid #55201D;
            border-radius: 8px;
            background: #55201D;
            color: #FFFDF8 !important;
            font-size: 11px;
            font-weight: 900;
            transition: .2s ease;
        }

        .primary-btn:hover {
            background: #70413D;
            border-color: #70413D;
            transform: translateY(-1px);
        }

        .trust-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 17px;
            margin-top: 17px;
        }

        .trust-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            color: #765E58;
            font-size: 10px;
            font-weight: 700;
        }

        .trust-badge i { color: #8D9366; font-size: 13px; }

        .hero-visual {
            display: grid;
            place-items: center;
            justify-self: end;
            width: 190px;
            height: 175px;
            border-radius: 48% 52% 45% 55%;
            background: #FFF8EB;
            color: #8D9366;
        }

        .hero-visual-icon { font-size: 82px; }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin: 0 0 42px;
        }

        .stat-card {
            position: relative;
            min-height: 105px;
            padding: 18px 19px;
            overflow: hidden;
            background: #FFFDF8;
            border: 1px solid #EADFCF;
            border-radius: 13px;
            box-shadow: 0 4px 14px rgba(85,32,29,.035);
        }

        .stat-card:nth-child(1) { border-top: 4px solid #BD8589; }
        .stat-card:nth-child(2) { border-top: 4px solid #E9DDAF; }
        .stat-card:nth-child(3) { border-top: 4px solid #8D9366; }
        .stat-card:nth-child(4) { border-top: 4px solid #D9DCE5; }

        .stat-label {
            display: block;
            color: #8B7068;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .55px;
            text-transform: uppercase;
        }

        .stat-number {
            display: block;
            margin-top: 5px;
            color: #55201D;
            font-family: 'Nunito', sans-serif;
            font-size: 29px;
            font-weight: 900;
            line-height: 1;
        }

        .stat-icon {
            position: absolute;
            right: 17px;
            bottom: 17px;
            color: #BD8589;
            font-size: 23px;
            opacity: .75;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            margin: 0 0 18px;
        }

        .section-heading h2 {
            margin: 0 0 5px;
            color: #55201D;
            font-size: 25px;
            font-weight: 900;
        }

        .section-heading p {
            margin: 0;
            color: #8B7068;
            font-size: 12px;
        }

        .request-list {
            display: flex;
            flex-direction: column;
            gap: 13px;
        }

        .request-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 22px;
            padding: 19px 22px;
            background: #FFFDF8;
            border: 1px solid #EADFCF;
            border-radius: 13px;
            box-shadow: 0 4px 14px rgba(85,32,29,.035);
            transition: border-color .2s ease, transform .2s ease, box-shadow .2s ease;
        }

        .request-row:hover {
            border-color: #D8B6A8;
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(85,32,29,.06);
        }

        .request-row-main { min-width: 0; }
        .request-row-top {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 8px;
        }

        .request-id {
            color: #55201D;
            font-size: 11px;
            font-weight: 900;
            letter-spacing: .3px;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 900;
            text-transform: capitalize;
        }

        .status-pending { background: #F3E4B8; color: #80621C; }
        .status-accepted { background: #EAE6DF; color: #6F6258; }
        .status-in-progress { background: #DDE6D3; color: #53663E; }
        .status-cancelled { background: #F2D9D6; color: #9A4D47; }
        .status-default { background: #E9E3DC; color: #765E58; }

        .request-title {
            margin: 0 0 5px;
            color: #55201D;
            font-size: 18px;
            font-weight: 900;
        }

        .request-description {
            margin: 0 0 11px;
            color: #8B7068;
            font-size: 11px;
            line-height: 1.6;
        }

        .request-details {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 22px;
        }

        .request-detail {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            color: #806C65;
            font-size: 10px;
        }

        .request-detail i { color: #BD8589; font-size: 12px; }

        .request-row-side {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            justify-content: center;
            gap: 9px;
            min-width: 175px;
            padding-left: 22px;
            border-left: 1px solid #EADFCF;
        }

        .quotation-note {
            color: #8B7068;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .quotation-note i { margin-right: 5px; color: #8D9366; }
        .quotation-link {
            color: #A94D3A;
            font-size: 11px;
            font-weight: 900;
        }
        .quotation-link:hover { color: #55201D; }
        .quotation-wait { color: #9A8980; font-size: 10px; font-style: italic; text-align: right; }

        .empty-state {
            padding: 45px 22px;
            text-align: center;
            background: #FFFDF8;
            border: 1px dashed #D8B6A8;
            border-radius: 14px;
        }
        .empty-state-icon { color: #8D9366; font-size: 42px; }
        .empty-state h3 { margin: 10px 0 7px; color: #55201D; font-size: 21px; font-weight: 900; }
        .empty-state p { max-width: 520px; margin: 0 auto 18px; color: #8B7068; font-size: 12px; line-height: 1.8; }

        .care-banner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 22px;
            margin-top: 35px;
            padding: 25px 30px;
            background: #E9DDAF;
            border: 1px solid #E0D3A2;
            border-radius: 14px;
        }

        .care-banner h3 {
            margin: 0 0 6px;
            color: #55201D;
            font-size: 20px;
            font-weight: 900;
        }
        .care-banner p { max-width: 650px; margin: 0; color: #765E58; font-size: 11px; line-height: 1.7; }
        .care-banner > i { flex: 0 0 auto; color: #8D9366; font-size: 52px; }

        @media (max-width: 850px) {
            .hero-card { grid-template-columns: 1fr 150px; }
            .hero-visual { width: 145px; height: 140px; }
            .hero-visual-icon { font-size: 65px; }
            .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }

        @media (max-width: 650px) {
            .page-container { width: 92%; padding-top: 20px; }
            .hero-card { grid-template-columns: 1fr; min-height: 0; padding: 25px 22px; }
            .hero-visual { display: none; }
            .hero-copy h1 { font-size: 30px; }
            .hero-copy p { font-size: 12px; }
            .trust-badges { gap: 10px 14px; }
            .stats-grid { gap: 10px; margin-bottom: 30px; }
            .stat-card { min-height: 92px; padding: 14px; }
            .stat-number { font-size: 25px; }
            .stat-icon { right: 12px; bottom: 12px; font-size: 19px; }
            .section-heading { align-items: flex-start; }
            .section-heading h2 { font-size: 21px; }
            .section-heading p { max-width: 240px; line-height: 1.6; }
            .section-heading .primary-btn { padding: 9px 11px; font-size: 9px; white-space: nowrap; }
            .request-row { grid-template-columns: 1fr; gap: 13px; padding: 16px; }
            .request-row-side {
                flex-direction: row;
                align-items: center;
                justify-content: space-between;
                min-width: 0;
                padding: 12px 0 0;
                border-left: 0;
                border-top: 1px solid #EADFCF;
            }
            .request-details { gap: 8px 15px; }
            .care-banner { padding: 20px; }
            .care-banner h3 { font-size: 17px; }
            .care-banner > i { font-size: 38px; }
        }

        @media (max-width: 390px) {
            .section-heading { flex-direction: column; }
            .request-row-side { align-items: flex-start; flex-direction: column; }
            .care-banner > i { display: none; }
        }

    

        /* ==========================================
           EDITORIAL HERO REFRESH
           Reference-inspired layout, EaseHome palette
        =========================================== */

        :root {
            --eh-cream: #fff8eb;
            --eh-paper: #fffdf8;
            --eh-burgundy: #55201d;
            --eh-olive: #59652d;
            --eh-sage: #8d9366;
            --eh-rose: #bd8589;
            --eh-coral: #bd634e;
            --eh-border: #eadfcf;
        }

        body {
            background: var(--eh-cream) !important;
            color: var(--eh-burgundy);
        }

        .page-container {
            width: min(1180px, 91%);
            max-width: 1180px;
            padding: 28px 0 70px;
        }

        .breadcrumb-area {
            margin: 0 0 20px;
        }

        /* Wide olive feature area with framed photography */
        .hero-card {
            position: relative;
            display: grid;
            grid-template-columns: minmax(0, 1.15fr) minmax(280px, .85fr);
            align-items: center;
            gap: 38px;
            min-height: 365px;
            margin: 0 0 45px;
            padding: 46px 6.5% 58px;
            overflow: hidden;
            color: var(--eh-cream);
            background: var(--eh-olive) !important;
            border: 0 !important;
            border-radius: 0;
            box-shadow: none !important;
        }

        .hero-card::before {
            content: "";
            position: absolute;
            width: 360px;
            height: 360px;
            top: -190px;
            right: 22%;
            border: 1px solid rgba(255,248,235,.15);
            border-radius: 50%;
        }

        .hero-card::after {
            content: "";
            position: absolute;
            z-index: 3;
            left: -2%;
            right: -2%;
            bottom: -1px;
            height: 30px;
            background:
                radial-gradient(34px 18px at 34px 0, var(--eh-cream) 98%, transparent 100%) 0 0 / 68px 30px repeat-x;
            pointer-events: none;
        }

        .hero-copy {
            position: relative;
            z-index: 4;
            max-width: 620px;
        }

        .hero-eyebrow {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 17px;
            color: #e9ddaf;
            font-size: 10px;
            font-weight: 900;
            letter-spacing: 1.6px;
        }

        .hero-tag {
            padding: 6px 10px;
            color: var(--eh-burgundy);
            background: #e9ddaf;
            font-size: 9px;
            letter-spacing: 1px;
        }

        .hero-copy h1 {
            max-width: 650px;
            margin: 0 0 15px;
            color: var(--eh-cream);
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(38px, 5vw, 61px);
            font-weight: 400;
            line-height: .99;
            letter-spacing: -1.6px;
        }

        .hero-copy h1 em {
            display: block;
            color: #e9ddaf;
            font-weight: 400;
        }

        .hero-copy p {
            max-width: 510px;
            margin: 0 0 22px;
            color: rgba(255,248,235,.86);
            font-size: 13px;
            line-height: 1.85;
        }

        .primary-btn {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            min-height: 42px;
            padding: 11px 18px;
            color: var(--eh-burgundy) !important;
            background: #e9ddaf !important;
            border: 1px solid #e9ddaf !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            font-size: 10px;
            font-weight: 900;
            letter-spacing: .75px;
            text-transform: uppercase;
            transition: .2s ease;
        }

        .primary-btn:hover {
            color: var(--eh-burgundy) !important;
            background: var(--eh-paper) !important;
            transform: translateY(-2px);
        }

        .trust-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 12px 22px;
            margin-top: 22px;
        }

        .trust-badge {
            color: rgba(255,248,235,.85);
            font-size: 10px;
        }

        .trust-badge i {
            margin-right: 6px;
            color: #e9c7c5;
        }

        .hero-visual {
            position: relative;
            z-index: 2;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 260px;
            width: 100%;
            background: transparent !important;
        }

        .hero-photo-frame {
            position: relative;
            width: min(100%, 350px);
            height: 275px;
            padding: 9px;
            background: #fffdf8;
            border: 1px solid rgba(255,255,255,.55);
            box-shadow: 12px 14px 0 rgba(189,133,137,.45);
            transform: rotate(2deg);
        }

        .hero-photo-frame img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center;
        }

        .hero-photo-note {
            position: absolute;
            right: -17px;
            bottom: 18px;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 10px 13px;
            color: var(--eh-burgundy);
            background: #e9ddaf;
            box-shadow: 0 4px 14px rgba(0,0,0,.12);
            font-family: Georgia, serif;
            font-size: 12px;
            transform: rotate(-3deg);
        }

        .hero-photo-note i { color: var(--eh-coral); }

        .hero-photo-sticker {
            position: absolute;
            top: 5px;
            left: 2%;
            display: grid;
            width: 57px;
            height: 57px;
            place-items: center;
            color: var(--eh-burgundy);
            background: #e9c7c5;
            border: 2px dashed rgba(85,32,29,.3);
            border-radius: 50%;
            font-size: 25px;
            transform: rotate(-12deg);
        }

        /* Stats as a quiet editorial strip */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0;
            margin: 0 0 55px;
            padding: 16px 0;
            background: transparent !important;
            border-top: 1px solid var(--eh-border);
            border-bottom: 1px solid var(--eh-border);
            border-radius: 0 !important;
            box-shadow: none !important;
        }

        .stat-card {
            position: relative;
            min-height: 82px;
            padding: 9px 24px;
            background: transparent !important;
            border: 0 !important;
            border-right: 1px solid var(--eh-border) !important;
            border-radius: 0 !important;
            box-shadow: none !important;
        }

        .stat-card:last-child { border-right: 0 !important; }
        .stat-label {
            color: #8b7068;
            font-size: 9px;
            font-weight: 900;
            letter-spacing: 1px;
            text-transform: uppercase;
        }
        .stat-number {
            display: block;
            margin-top: 4px;
            color: var(--eh-burgundy);
            font-family: Georgia, serif;
            font-size: 34px;
            font-weight: 400;
        }
        .stat-icon {
            top: 18px;
            right: 20px;
            color: var(--eh-rose);
            font-size: 21px;
            opacity: .85;
        }

        /* Section heading and request journal */
        .section-heading {
            align-items: end;
            margin: 0 0 20px;
            padding-bottom: 15px;
            border-bottom: 1px solid var(--eh-border);
        }

        .requests-eyebrow {
            display: inline-block;
            margin-bottom: 7px;
            color: var(--eh-rose);
            font-size: 9px;
            font-weight: 900;
            letter-spacing: 1.7px;
        }

        .section-heading h2 {
            margin: 0 0 6px;
            color: var(--eh-burgundy);
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(27px, 3vw, 37px);
            font-weight: 400;
        }

        .section-heading p {
            color: #8b7068;
            font-size: 12px;
        }

        .section-heading .primary-btn {
            background: var(--eh-burgundy) !important;
            color: var(--eh-cream) !important;
            border-color: var(--eh-burgundy) !important;
        }

        .section-heading .primary-btn:hover {
            background: var(--eh-olive) !important;
            border-color: var(--eh-olive) !important;
            color: white !important;
        }

        .request-list {
            display: grid;
            gap: 13px;
        }

        .request-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 205px;
            gap: 25px;
            align-items: center;
            padding: 20px 23px;
            background: var(--eh-paper) !important;
            border: 1px solid var(--eh-border) !important;
            border-radius: 0 !important;
            box-shadow: 0 5px 16px rgba(85,32,29,.035) !important;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .request-row:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(85,32,29,.075) !important;
        }

        .request-row-top {
            display: flex;
            align-items: center;
            gap: 11px;
            margin-bottom: 9px;
        }

        .request-id {
            color: var(--eh-burgundy);
            font-size: 10px;
            font-weight: 900;
            letter-spacing: .5px;
        }

        .status-badge {
            padding: 6px 10px;
            border-radius: 0 !important;
            font-size: 9px;
            font-weight: 900;
        }

        .status-pending { background: #f3e4b8 !important; color: #80621c !important; }
        .status-accepted { background: #eae6df !important; color: #6f6258 !important; }
        .status-in-progress { background: #dde6d3 !important; color: #53663e !important; }
        .status-cancelled { background: #f2d9d6 !important; color: #9a4d47 !important; }

        .request-title {
            margin: 0 0 5px;
            color: var(--eh-burgundy);
            font-family: Georgia, "Times New Roman", serif;
            font-size: 22px;
            font-weight: 400;
        }

        .request-description {
            margin: 0 0 12px;
            color: #8b7068;
            font-size: 11px;
            line-height: 1.7;
        }

        .request-details {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 24px;
        }

        .request-detail {
            color: #806c65;
            font-size: 10px;
        }

        .request-detail i { color: var(--eh-rose); }

        .request-row-side {
            min-width: 0;
            padding-left: 22px;
            border-left: 1px solid var(--eh-border);
        }

        .quotation-note {
            color: #8b7068;
            font-size: 10px;
        }

        .quotation-link {
            display: inline-block;
            margin-top: 9px;
            color: var(--eh-coral) !important;
            font-size: 10px;
            font-weight: 900;
        }

        .quotation-link:hover { color: var(--eh-burgundy) !important; }
        .quotation-wait { display: block; margin-top: 8px; color: #9a8980; font-size: 10px; }

        .empty-state {
            padding: 55px 24px;
            background: var(--eh-paper);
            border: 1px dashed #d8b6a8;
            border-radius: 0;
        }

        .empty-state-icon { color: var(--eh-sage); }
        .empty-state h3 {
            color: var(--eh-burgundy);
            font-family: Georgia, serif;
            font-size: 27px;
            font-weight: 400;
        }

        .care-banner {
            position: relative;
            margin-top: 55px;
            padding: 30px 38px;
            overflow: hidden;
            background: #e9ddaf;
            border: 0;
            border-radius: 0;
        }

        .care-banner h3 {
            color: var(--eh-burgundy);
            font-family: Georgia, serif;
            font-size: 25px;
            font-weight: 400;
        }

        .care-banner p { color: #765e58; }
        .care-banner > i { color: var(--eh-olive); }

        @media (max-width: 850px) {
            .hero-card {
                grid-template-columns: minmax(0, 1fr) minmax(220px, .75fr);
                gap: 22px;
                padding: 38px 5% 48px;
            }
            .hero-photo-frame { height: 230px; }
            .request-row { grid-template-columns: minmax(0, 1fr) 175px; }
            .stat-card { padding-left: 15px; padding-right: 15px; }
        }

        @media (max-width: 650px) {
            .page-container { width: 92%; padding-top: 20px; }
            .hero-card {
                grid-template-columns: 1fr;
                gap: 25px;
                padding: 32px 7% 48px;
            }
            .hero-copy h1 { font-size: 39px; }
            .hero-copy p { font-size: 12px; }
            .hero-visual { min-height: 205px; }
            .hero-photo-frame { width: min(82%, 310px); height: 205px; }
            .hero-photo-sticker { left: 4%; }
            .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); margin-bottom: 38px; }
            .stat-card {
                min-height: 75px;
                padding: 10px 14px;
                border-bottom: 1px solid var(--eh-border) !important;
            }
            .stat-card:nth-child(2) { border-right: 0 !important; }
            .stat-card:nth-child(3), .stat-card:nth-child(4) { border-bottom: 0 !important; }
            .stat-number { font-size: 29px; }
            .section-heading { align-items: flex-start; gap: 12px; }
            .section-heading h2 { font-size: 27px; }
            .section-heading .primary-btn { padding: 9px 11px; font-size: 9px; white-space: nowrap; }
            .request-row { grid-template-columns: 1fr; gap: 14px; padding: 17px; }
            .request-row-side {
                padding: 12px 0 0;
                border-left: 0;
                border-top: 1px solid var(--eh-border);
            }
            .care-banner { padding: 22px; }
        }

        @media (max-width: 390px) {
            .section-heading { flex-direction: column; }
            .request-details { gap: 8px 14px; }
            .care-banner > i { display: none; }
        }

    

        /* FINAL REQUESTED ADJUSTMENTS */
        .hero-card {
            display: flex !important;
            justify-content: center !important;
            align-items: center !important;
            min-height: 340px !important;
            padding: 58px 7% 68px !important;
            text-align: center !important;
        }

        .hero-copy {
            width: 100%;
            max-width: 850px;
            margin: 0 auto;
            text-align: center !important;
        }

        .hero-eyebrow,
        .trust-badges {
            justify-content: center !important;
        }

        .hero-copy h1 {
            max-width: 820px;
            margin-left: auto !important;
            margin-right: auto !important;
            text-align: center !important;
        }

        .hero-copy p {
            max-width: 690px !important;
            margin-left: auto !important;
            margin-right: auto !important;
            text-align: center !important;
        }

        .hero-copy > .primary-btn {
            margin: 0 auto;
        }

        .hero-card::before {
            right: 50% !important;
            transform: translateX(50%);
        }

        .stats-grid {
            display: grid !important;
            grid-template-columns: repeat(4, minmax(0, 1fr)) !important;
            gap: 16px !important;
            padding: 0 !important;
            border: 0 !important;
            background: transparent !important;
        }

        .stats-grid .stat-card {
            min-height: 116px !important;
            padding: 20px 19px !important;
            border: 1px solid rgba(85,32,29,.08) !important;
            border-top: 4px solid transparent !important;
            border-radius: 3px !important;
            box-shadow: 0 5px 15px rgba(85,32,29,.045) !important;
        }

        .stats-grid .stat-card:nth-child(1) {
            background: #E9C7C5 !important;
            border-top-color: #BD8589 !important;
        }

        .stats-grid .stat-card:nth-child(2) {
            background: #E9DDAF !important;
            border-top-color: #C6A94D !important;
        }

        .stats-grid .stat-card:nth-child(3) {
            background: #8D9366 !important;
            border-top-color: #59652D !important;
        }

        .stats-grid .stat-card:nth-child(4) {
            background: #D9DCE5 !important;
            border-top-color: #9CA6B8 !important;
        }

        .stats-grid .stat-card:nth-child(3) .stat-label,
        .stats-grid .stat-card:nth-child(3) .stat-number {
            color: #FFFDF8 !important;
        }

        .stats-grid .stat-card .stat-label {
            color: #55201D !important;
        }

        .stats-grid .stat-card .stat-number {
            color: #55201D !important;
        }

        .stats-grid .stat-card .stat-icon {
            color: #55201D !important;
            opacity: .35 !important;
        }

        .stats-grid .stat-card:nth-child(3) .stat-icon {
            color: #FFFDF8 !important;
            opacity: .5 !important;
        }

        @media (max-width: 850px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            }
        }

        @media (max-width: 650px) {
            .hero-card {
                min-height: 300px !important;
                padding: 42px 22px 55px !important;
            }

            .hero-copy h1 {
                font-size: 34px !important;
            }

            .stats-grid {
                gap: 11px !important;
            }

            .stats-grid .stat-card {
                min-height: 98px !important;
                padding: 15px !important;
            }
        }

    
/* =========================================================
   NAVIGATION: MATCH THE DASHBOARD.PHP REFERENCE
   Values follow the final dashboard navigation styling.
========================================================= */
.dashboard-layout {
    display: block !important;
    width: 100% !important;
    min-height: 100vh;
    padding: 0 !important;
}
.topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    display: grid !important;
    grid-template-columns: 1fr auto 1fr !important;
    align-items: center !important;
    gap: 24px !important;
    width: 100% !important;
    min-height: 57px !important;
    height: auto !important;
    padding: 7px 4.5% !important;
    margin: 0 !important;
    background: rgba(255,247,233,.98) !important;
    border: 0 !important;
    border-bottom: 1px solid rgba(85,32,29,.18) !important;
    border-radius: 0 !important;
    box-shadow: none !important;
    backdrop-filter: none !important;
}
.nav-brand {
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    width: fit-content !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #55201d !important;
    background: transparent !important;
    white-space: nowrap !important;
    text-decoration: none !important;
}
.nav-brand i {
    color: #55201d !important;
    font-size: 19px !important;
}
.nav-brand span {
    color: #55201d !important;
    font-family: 'Caveat', cursive !important;
    font-size: 31px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
.center-nav {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: clamp(13px, 2vw, 27px) !important;
    width: auto !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    background: transparent !important;
    white-space: nowrap !important;
}
.center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: transparent !important;
    color: #55201d !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: .65px !important;
    line-height: 1.3 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
    transition: color .2s ease !important;
}
.center-nav a:hover,
.center-nav a.active {
    color: #8d9366 !important;
}
.center-nav a.active::after {
    content: '' !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: -8px !important;
    display: block !important;
    width: auto !important;
    height: 2px !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: #bd8589 !important;
}
.top-actions {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 9px !important;
    margin: 0 !important;
    padding: 0 !important;
    background: transparent !important;
}
.top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 31px !important;
    height: 31px !important;
    min-width: 31px !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: transparent !important;
    color: #55201d !important;
    font-size: 14px !important;
    line-height: 1 !important;
    box-shadow: none !important;
    text-decoration: none !important;
    transition: .2s ease !important;
}
.top-icon:hover {
    background: #e9c7c5 !important;
    color: #55201d !important;
    transform: none !important;
}
.top-icon .badge {
    min-width: 17px !important;
    height: 17px !important;
    padding: 3px 5px !important;
    border: 2px solid #fff8e9 !important;
    border-radius: 50rem !important;
    font-size: 9px !important;
}
@media (max-width: 1100px) {
    .topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .center-nav { gap: 13px !important; }
    .center-nav a { font-size: 10px !important; }
}
@media (max-width: 850px) {
    .topbar {
        display: flex !important;
        flex-wrap: wrap !important;
        justify-content: space-between !important;
        padding: 11px 18px !important;
    }
    .center-nav {
        order: 3 !important;
        width: 100% !important;
        justify-content: center !important;
        flex-wrap: wrap !important;
        gap: 12px 20px !important;
        padding: 5px 0 3px !important;
    }
    .top-actions { margin-left: auto !important; }
    .center-nav a.active::after { bottom: -5px !important; }
}
@media (max-width: 600px) {
    .nav-brand span { font-size: 30px !important; }
    .center-nav { gap: 10px 14px !important; }
    .center-nav a { font-size: 9px !important; }
    .topbar { padding-right: 12px !important; padding-left: 12px !important; }
    .top-icon { width: 32px !important; height: 32px !important; min-width: 32px !important; }
}



        /* SERVICE REQUESTS TABLE */
        .request-table-wrap {
            width: 100%;
            overflow: hidden;
            background: #fffdf8;
            border: 1px solid #eadfcf;
            box-shadow: 0 5px 18px rgba(85, 32, 29, .04);
        }

        .request-table {
            width: 100%;
            min-width: 950px;
            margin: 0;
            border-collapse: separate;
            border-spacing: 0;
            color: #6b403b;
            font-family: 'Nunito', sans-serif;
        }

        .request-table thead th {
            padding: 16px 17px;
            background: #f2e8dc;
            border-bottom: 1px solid #e6d8c9;
            color: #765e58;
            font-size: 10px;
            font-weight: 900;
            letter-spacing: .7px;
            text-align: left;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .request-table tbody td {
            padding: 19px 17px;
            background: #fffdf8;
            border-bottom: 1px solid #eee4d9;
            color: #806c65;
            font-size: 11px;
            line-height: 1.55;
            vertical-align: middle;
        }

        .request-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .request-table tbody tr:hover td {
            background: #fff9f0;
        }

        .request-table .table-request-id {
            color: #55201d;
            font-size: 11px;
            font-weight: 900;
            white-space: nowrap;
        }

        .request-table .table-category {
            min-width: 165px;
    color: #55201D;
    font-family: 'Nunito', sans-serif;
    font-size: 13px;
    font-weight: 800;
    letter-spacing: 0.1px;
}

        .request-table .table-description {
            min-width: 175px;
            max-width: 250px;
        }

        .table-detail {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            min-width: max-content;
        }

        .table-detail i {
            color: #bd8589;
            font-size: 12px;
        }

        .request-table .status-badge {
            white-space: nowrap;
        }

        .request-table .table-quotation {
            min-width: 145px;
        }

        .request-table .quotation-link {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
            color: #bd634e;
            font-size: 10px;
            font-weight: 900;
        }

        .request-table .quotation-wait {
            color: #9a8980;
            font-size: 10px;
            white-space: nowrap;
        }

        @media (max-width: 700px) {
            .request-table-wrap {
                overflow: hidden;
            }
            .request-table thead th,
            .request-table tbody td {
                padding: 13px 12px;
            }
        }

    

/* Footer note copied from the customer dashboard theme */
.dashboard-footer {
    margin-top: 12px;
    padding: 17px 0 22px !important;
    border-top: 1px solid var(--border);
    color: var(--muted);
    font-size: 8px;
    letter-spacing: 1px;
    text-align: center;
}


/* Compact footer spacing: remove the oversized blank area */
.dashboard-layout {
    min-height: 0 !important;
    height: auto !important;
}
.page-container {
    min-height: 0 !important;
    height: auto !important;
    padding-bottom: 12px !important;
}
.dashboard-footer {
    margin-top: 8px !important;
    padding: 10px 0 12px !important;
    line-height: 1.4 !important;
}

/* EASEHOME CUSTOMER ANNOUNCEMENT BAR: slow continuous right-to-left loop */
.customer-announcement {
    width: 100%;
    height: 36px;
    min-height: 36px;
    overflow: hidden;
    background: linear-gradient(90deg, #4B2A24, #65483F 55%, #49677F);
    color: #FFF9F2;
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


</style>



<style id="customer-dashboard-visual-redesign">
/* Customer My Requests: visual language aligned with Customer Dashboard */
:root {
  --eh-cream:#fff7e9; --eh-paper:#fffdf8; --eh-burgundy:#55201d;
  --eh-ink:#542b27; --eh-muted:#8b7068; --eh-pink:#e9c7c5;
  --eh-dusty:#bd8589; --eh-butter:#e9ddaf; --eh-sage:#8d9366;
  --eh-blue:#d9dce5; --eh-line:#eadfce;
  --eh-shadow:0 8px 24px rgba(85,32,29,.07);
}
html,body { background:var(--eh-cream) !important; color:var(--eh-ink) !important; }
body { font-family:'Nunito',sans-serif !important; }
.page-container { width:100% !important; max-width:1600px !important; margin:0 auto !important; padding:30px 5.2% 64px !important; }
.breadcrumb-area { min-height:0 !important; margin:0 !important; }
/* Warm editorial welcome panel instead of the lavender block */
.hero-card {
  position:relative !important; display:grid !important;
  grid-template-columns:minmax(0,1.3fr) minmax(190px,.7fr) !important;
  align-items:center !important; gap:28px !important;
  min-height:270px !important; margin:0 0 30px !important;
  padding:42px clamp(25px,5%,68px) !important; overflow:hidden !important;
  background:var(--eh-paper) !important; border:1px solid var(--eh-line) !important;
  border-radius:3px !important; box-shadow:var(--eh-shadow) !important;
}
.hero-card::before { content:""; position:absolute; width:340px; height:340px; right:-90px; top:-150px; border-radius:50%; background:rgba(233,199,197,.42); }
.hero-card::after { content:""; position:absolute; width:210px; height:210px; right:105px; bottom:-150px; border-radius:50%; background:rgba(141,147,102,.13); }
.hero-copy { position:relative !important; z-index:2 !important; }
.hero-eyebrow { color:var(--eh-sage) !important; font-size:10px !important; font-weight:900 !important; letter-spacing:1.6px !important; }
.hero-tag { color:var(--eh-burgundy) !important; background:var(--eh-pink) !important; border-radius:2px !important; padding:7px 12px !important; font-size:9px !important; font-weight:900 !important; letter-spacing:1px !important; }
.hero-card h1 { color:var(--eh-burgundy) !important; font-family:'Nunito',sans-serif !important; font-size:clamp(30px,3.3vw,46px) !important; font-weight:900 !important; line-height:1.12 !important; letter-spacing:-1.3px !important; }
.hero-card h1 em { display:block !important; color:var(--eh-sage) !important; font-family:'Caveat',cursive !important; font-size:1.16em !important; font-weight:700 !important; font-style:normal !important; letter-spacing:0 !important; }
.hero-card p { max-width:680px !important; color:var(--eh-muted) !important; font-size:14px !important; line-height:1.8 !important; }
.primary-btn { display:inline-flex !important; align-items:center !important; gap:9px !important; padding:13px 20px !important; border:1px solid var(--eh-burgundy) !important; border-radius:2px !important; background:var(--eh-burgundy) !important; color:#fffdf8 !important; font-size:11px !important; font-weight:900 !important; letter-spacing:.5px !important; text-transform:uppercase !important; box-shadow:none !important; transition:.2s ease !important; }
.primary-btn:hover { background:var(--eh-sage) !important; border-color:var(--eh-sage) !important; color:white !important; transform:translateY(-2px) !important; }
.trust-badges { gap:10px !important; }
.trust-badge { color:var(--eh-muted) !important; font-size:11px !important; font-weight:800 !important; }
.trust-badge i { color:var(--eh-sage) !important; }
/* Dashboard-style statistic tiles */
.stats-grid { gap:14px !important; margin:0 0 38px !important; }
.stat-card { min-height:112px !important; padding:20px 21px !important; background:var(--eh-paper) !important; border:1px solid var(--eh-line) !important; border-radius:3px !important; box-shadow:0 4px 14px rgba(85,32,29,.035) !important; }
.stat-card::before { background:var(--eh-dusty) !important; }
.stat-label { color:var(--eh-muted) !important; font-size:10px !important; font-weight:900 !important; letter-spacing:1px !important; text-transform:uppercase !important; }
.stat-number { color:var(--eh-burgundy) !important; font-size:29px !important; font-weight:900 !important; }
.stat-icon { background:var(--eh-pink) !important; color:var(--eh-burgundy) !important; border-radius:50% !important; }
/* Requests section and table */
.section-heading { margin:0 0 19px !important; }
.section-heading h2, .section-heading h3 { color:var(--eh-burgundy) !important; font-weight:900 !important; }
.requests-eyebrow { color:var(--eh-sage) !important; font-size:10px !important; font-weight:900 !important; letter-spacing:1.5px !important; }
.request-table-wrap { overflow:hidden !important; background:var(--eh-paper) !important; border:1px solid var(--eh-line) !important; border-radius:3px !important; box-shadow:var(--eh-shadow) !important; }
.request-table { margin:0 !important; color:var(--eh-ink) !important; }
.request-table thead th { padding:16px 17px !important; background:#f1e6d8 !important; color:var(--eh-burgundy) !important; border-bottom:1px solid var(--eh-line) !important; font-size:9px !important; font-weight:900 !important; letter-spacing:1px !important; text-transform:uppercase !important; white-space:nowrap !important; }
.request-table tbody td { padding:17px !important; background:var(--eh-paper) !important; color:var(--eh-ink) !important; border-bottom:1px solid #f0e8dc !important; font-size:12px !important; vertical-align:middle !important; }
.request-table tbody tr:hover td { background:#fff9f0 !important; }
.table-request-id { color:var(--eh-burgundy) !important; font-weight:900 !important; }
.table-category { color:var(--eh-burgundy) !important; font-weight:900 !important; }
.table-description, .table-detail { color:var(--eh-muted) !important; }
.status-badge { border-radius:2px !important; font-size:9px !important; font-weight:900 !important; letter-spacing:.4px !important; }
.quotation-link { color:var(--eh-sage) !important; font-weight:900 !important; }
.quotation-link:hover { color:var(--eh-burgundy) !important; }
.empty-state { padding:45px 20px !important; color:var(--eh-muted) !important; background:var(--eh-paper) !important; }
.empty-state-icon { background:var(--eh-pink) !important; color:var(--eh-burgundy) !important; }
.care-banner { background:#e9ddaf !important; border:1px solid #dfd1a3 !important; border-radius:3px !important; color:var(--eh-burgundy) !important; }
.dashboard-footer { color:var(--eh-muted) !important; }
@media(max-width:900px) {
 .page-container { padding:24px 3% 48px !important; }
 .hero-card { grid-template-columns:1fr !important; min-height:0 !important; padding:30px !important; }
 .stats-grid { grid-template-columns:repeat(2,minmax(0,1fr)) !important; }
}
@media(max-width:560px) {
 .page-container { padding:18px 15px 40px !important; }
 .hero-card { padding:25px 21px !important; }
 .stats-grid { gap:10px !important; }
 .stat-card { padding:15px !important; }
 .stat-number { font-size:24px !important; }
 .request-table-wrap { overflow-x:auto !important; }
}
</style>


<style>
/* CUSTOMER MY REQUESTS: refreshed hero image and compact summary cards */
.hero-card {
    position: relative !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    min-height: 330px !important;
    margin: 0 0 30px !important;
    padding: 48px 6% 58px !important;
    overflow: hidden !important;
    color: #FFF8EB !important;
    background:
      linear-gradient(90deg, rgba(45,29,25,.78), rgba(45,29,25,.48)),
      url("https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?auto=format&fit=crop&w=2000&q=85")
      center 54% / cover no-repeat !important;
    border: 0 !important;
    border-radius: 3px !important;
    box-shadow: none !important;
}
.hero-card::before {
    content: "" !important;
    position: absolute !important;
    inset: 0 !important;
    width: auto !important;
    height: auto !important;
    right: 0 !important;
    top: 0 !important;
    transform: none !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: linear-gradient(90deg, rgba(55,29,25,.32), transparent 80%) !important;
    pointer-events: none !important;
}
.hero-card::after {
    content: "" !important;
    position: absolute !important;
    z-index: 3 !important;
    left: -2% !important;
    right: -2% !important;
    bottom: -1px !important;
    width: auto !important;
    height: 24px !important;
    background: radial-gradient(34px 15px at 34px 0, #FFF8EB 98%, transparent 100%) 0 0 / 68px 24px repeat-x !important;
}
.hero-copy {
    z-index: 4 !important;
    width: 100% !important;
    max-width: 850px !important;
    margin: 0 auto !important;
    text-align: center !important;
}
.hero-eyebrow, .trust-badges { justify-content: center !important; }
.hero-eyebrow { color: #F0DFAE !important; }
.hero-tag { color: #55201D !important; background: rgba(255,248,235,.88) !important; }
.hero-copy h1 {
    max-width: 800px !important;
    margin: 0 auto 12px !important;
    color: #FFF8EB !important;
    font-family: Georgia, serif !important;
    font-size: clamp(34px, 4vw, 58px) !important;
    font-weight: 500 !important;
    line-height: 1.08 !important;
    letter-spacing: -1px !important;
}
.hero-copy h1 em { color: #F0DFAE !important; }
.hero-copy p { max-width: 760px !important; margin: 0 auto 18px !important; color: #FFF8EB !important; }
.hero-copy .primary-btn {
    margin-top: 5px !important;
    background: #FFF8EB !important;
    border-color: #FFF8EB !important;
    color: #55201D !important;
}
.trust-badges { gap: 12px !important; }
.trust-badge { color: #FFF8EB !important; }

/* Small, information-first summary tiles */
.stats-grid {
    display: grid !important;
    grid-template-columns: repeat(4, minmax(0, 1fr)) !important;
    gap: 12px !important;
    margin: 0 0 34px !important;
    padding: 0 !important;
    border: 0 !important;
    background: transparent !important;
}
.stats-grid .stat-card {
    display: grid !important;
    grid-template-columns: 1fr auto !important;
    grid-template-rows: auto auto !important;
    align-content: center !important;
    align-items: center !important;
    column-gap: 10px !important;
    min-height: 76px !important;
    padding: 13px 16px !important;
    background: #FFFDF8 !important;
    border: 1px solid #EADFCF !important;
    border-left: 3px solid #BD8589 !important;
    border-radius: 4px !important;
    box-shadow: 0 3px 10px rgba(85,32,29,.035) !important;
}
.stats-grid .stat-card:nth-child(2) { border-left-color: #D5BD70 !important; }
.stats-grid .stat-card:nth-child(3) { border-left-color: #8D9366 !important; }
.stats-grid .stat-card:nth-child(4) { border-left-color: #AAB4C4 !important; }
.stat-label {
    grid-column: 1 !important;
    grid-row: 1 !important;
    color: #8B7068 !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: .7px !important;
}
.stat-number {
    grid-column: 1 !important;
    grid-row: 2 !important;
    margin-top: 2px !important;
    color: #55201D !important;
    font-family: Georgia, serif !important;
    font-size: 27px !important;
    font-weight: 500 !important;
    line-height: 1 !important;
}
.stat-icon {
    grid-column: 2 !important;
    grid-row: 1 / span 2 !important;
    position: static !important;
    align-self: center !important;
    display: grid !important;
    place-items: center !important;
    width: 34px !important;
    height: 34px !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #8D9366 !important;
    background: #F5F0E4 !important;
    border-radius: 50% !important;
    font-size: 15px !important;
}
@media (max-width: 900px) {
    .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
}
@media (max-width: 650px) {
    .hero-card { min-height: 300px !important; padding: 38px 20px 48px !important; }
    .hero-copy h1 { font-size: 36px !important; }
    .stats-grid { gap: 9px !important; margin-bottom: 28px !important; }
    .stats-grid .stat-card { min-height: 70px !important; padding: 11px !important; }
    .stat-label { font-size: 8px !important; }
    .stat-number { font-size: 24px !important; }
    .stat-icon { width: 29px !important; height: 29px !important; font-size: 13px !important; }
}
</style>
<style>
/* Final refinement: make the request list the visual priority and tighten the page ending */
.section-heading {
    align-items: center !important;
    margin-bottom: 22px !important;
}
.section-heading h2 {
    font-size: clamp(34px, 3vw, 44px) !important;
    line-height: 1.12 !important;
    letter-spacing: -.8px !important;
    margin: 7px 0 8px !important;
}
.section-heading > div > p {
    font-size: 14px !important;
    line-height: 1.65 !important;
    margin-bottom: 0 !important;
}
.request-table thead th {
    font-size: 10px !important;
    padding: 18px 19px !important;
    letter-spacing: 1.05px !important;
}
.request-table tbody td {
    font-size: 14px !important;
    line-height: 1.55 !important;
    padding: 20px 19px !important;
}
.table-request-id, .table-category { font-size: 14px !important; }
.table-detail { font-size: 13px !important; }
.status-badge { font-size: 10px !important; padding: 8px 12px !important; }
.quotation-link, .quotation-wait { font-size: 12px !important; }
.page-container {
    padding-bottom: 18px !important;
    min-height: 0 !important;
}
.care-banner { margin-top: 42px !important; }
.dashboard-footer {
    margin-top: 9px !important;
    padding: 9px 0 3px !important;
    line-height: 1.35 !important;
}
@media (max-width: 700px) {
    .section-heading h2 { font-size: 31px !important; }
    .request-table tbody td { font-size: 13px !important; padding: 16px 14px !important; }
    .request-table thead th { padding: 15px 14px !important; }
    .care-banner { margin-top: 28px !important; }
    .page-container { padding-bottom: 12px !important; }
}
</style>
<style>


/* FINAL MATCH: use the exact customer dashboard navigation and footer styling */
.topbar {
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
    background: #fff8e9 !important;
    border-bottom: 1px solid rgba(85,32,29,.2) !important;
    box-shadow: none !important;
}
.topbar .nav-brand {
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
.topbar .nav-brand span {
    color: #55201d !important;
    font-family: 'Caveat', cursive !important;
    font-size: 31px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
.topbar .nav-brand i { color: #55201d !important; font-size: 19px !important; }
.topbar .center-nav {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: clamp(13px, 2vw, 27px) !important;
    white-space: nowrap !important;
}
.topbar .center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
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
.topbar .center-nav a:hover,
.topbar .center-nav a.active { color: #8e936b !important; }
.topbar .center-nav a.active::after {
    content: '' !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: -8px !important;
    height: 2px !important;
    background: #bd8589 !important;
}
.topbar .top-actions {
    display: flex !important;
    justify-content: flex-end !important;
    align-items: center !important;
    gap: 9px !important;
    margin-left: 0 !important;
}
.topbar .top-icon {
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
    background: transparent !important;
    color: #55201d !important;
    box-shadow: none !important;
    font-size: 15px !important;
    text-decoration: none !important;
}
.topbar .top-icon:hover { background: #e8c5c4 !important; color: #55201d !important; }
.dashboard-footer {
    margin-top: 12px !important;
    padding: 18px 0 0 !important;
    border-top: 1px solid #eadfcf !important;
    color: #8b7168 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    letter-spacing: .4px !important;
    line-height: normal !important;
    text-align: center !important;
}
@media (max-width: 1100px) {
    .topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .topbar .center-nav { gap: 13px !important; }
    .topbar .center-nav a { font-size: 10px !important; }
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
}

</style>

<style id="customer-dashboard-exact-solid-nav-background">
/* Match the Customer Dashboard navigation background exactly.
   This final rule intentionally overrides older page-specific nav styles. */
html body .dashboard-layout > header.topbar,
html body header.topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    background: #fff8e9 !important;
    background-color: #fff8e9 !important;
    background-image: none !important;
    opacity: 1 !important;
    -webkit-backdrop-filter: none !important;
    backdrop-filter: none !important;
}
</style>


<style id="customer-dashboard-exact-navigation-background">
/* Exact navigation background from customer dashboard.php */
.topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    background: #FFFCF8 !important;
    background-color: #FFFCF8 !important;
    opacity: 1 !important;
    backdrop-filter: none !important;
    -webkit-backdrop-filter: none !important;
    border-bottom: 1px solid #E3D5CC !important;
    box-shadow: none !important;
}
</style>


<style id="dashboard-exact-navigation-background">
/* Exact solid navigation surface copied from customer dashboard.php */
header.topbar,
.dashboard-layout > header.topbar {
    background: #FFFCF8 !important;
    background-color: #FFFCF8 !important;
    background-image: none !important;
    opacity: 1 !important;
    border-top: 0 !important;
    border-right: 0 !important;
    border-bottom: 1px solid #E3D5CC !important;
    border-left: 0 !important;
    box-shadow: none !important;
    backdrop-filter: none !important;
    -webkit-backdrop-filter: none !important;
}
header.topbar .nav-brand,
header.topbar .center-nav,
header.topbar .top-actions {
    background: transparent !important;
}
header.topbar .top-actions .top-icon {
    background: #E7C9C5 !important;
    color: #4B2A24 !important;
}
header.topbar .top-actions .top-icon:hover {
    background: #C8D9E8 !important;
    color: #4B2A24 !important;
}
</style>


<style id="my-requests-heading-size-fix">
/* Keep the My Requests section title in proportion with the Customer Dashboard. */
.main-content .section-heading h2 {
    font-size: 29px !important;
    line-height: 1.2 !important;
    font-weight: 600 !important;
    letter-spacing: -0.35px !important;
}
.main-content .section-heading .requests-eyebrow {
    font-size: 9px !important;
    letter-spacing: 1.5px !important;
}
.main-content .section-heading p {
    font-size: 12px !important;
    line-height: 1.5 !important;
}
@media (max-width: 600px) {
    .main-content .section-heading h2 {
        font-size: 24px !important;
    }
}
</style>


<style id="my-requests-heading-final-size">
.main-content .dashboard-section-title h1,
.main-content .dashboard-section-title h2,
.main-content h1.page-title,
.main-content .page-heading,
.main-content .requests-heading {
    font-size: 25px !important;
    line-height: 1.2 !important;
}
</style>
<style id="my-requests-heading-final-size">
.main-content .dashboard-section-title h1,
.main-content .dashboard-section-title h2,
.main-content h1.page-title,
.main-content .page-heading,
.main-content .requests-heading {
    font-size: 21px !important;
    line-height: 1.2 !important;
}
</style>
<style id="actual-my-requests-heading-override">
.section-heading h2 {
    font-size: 24px !important;
    line-height: 1.2 !important;
    letter-spacing: -0.25px !important;
    margin: 0 0 6px !important;
}
@media (max-width: 700px) {
    .section-heading h2 {
        font-size: 22px !important;
    }
}


/* TABLE FORMAT ONLY: match the Customer Dashboard */
.request-table-wrap { overflow:hidden !important; background:var(--eh-paper) !important; border:1px solid var(--eh-line) !important; border-radius:3px !important; box-shadow:var(--eh-shadow) !important; }
.request-table { margin:0 !important; color:var(--eh-ink) !important; }
.request-table thead th { padding:16px 17px !important; background:#f1e6d8 !important; color:var(--eh-burgundy) !important; border-bottom:1px solid var(--eh-line) !important; font-size:9px !important; font-weight:900 !important; letter-spacing:1px !important; text-transform:uppercase !important; white-space:nowrap !important; }
.request-table tbody td { padding:17px !important; background:var(--eh-paper) !important; color:var(--eh-ink) !important; border-bottom:1px solid #f0e8dc !important; font-size:12px !important; vertical-align:middle !important; }
.request-table tbody tr:hover td { background:#fff9f0 !important; }
.table-request-id { color:var(--eh-burgundy) !important; font-weight:900 !important; }
.table-category { color:var(--eh-burgundy) !important; font-weight:900 !important; }
.table-description, .table-detail { color:var(--eh-muted) !important; }
.status-badge { border-radius:2px !important; font-size:9px !important; font-weight:900 !important; letter-spacing:.4px !important; }
.quotation-link { color:var(--eh-sage) !important; font-weight:900 !important; }
.quotation-link:hover { color:var(--eh-burgundy) !important; }
.empty-state { padding:45px 20px !important; color:var(--eh-muted) !important; background:var(--eh-paper) !important; }
.empty-state-icon { background:var(--eh-pink) !important; color:var(--eh-burgundy) !important; }
@media(max-width:560px) { .request-table-wrap { overflow-x:auto !important; } }

/* Notification dropdown: warm brown and soft blue theme */
.notification-dropdown-wrapper{position:relative}.notification-toggle{cursor:pointer}
.notification-menu{width:340px;max-width:calc(100vw - 28px);padding:0;margin-top:12px!important;border:1px solid #d9dce5;border-radius:14px;background:#fffdf8;box-shadow:0 14px 36px rgba(78,54,41,.16);overflow:hidden;z-index:1100}
.notification-menu-heading{display:flex;justify-content:space-between;align-items:center;padding:15px 17px 12px;color:#4e3629;font:900 13px 'Nunito',sans-serif;border-bottom:1px solid #e4e6ec;background:#f7f8fb}
.notification-menu-heading small{color:#71839b;font-size:10px}.notification-menu-list{max-height:330px;overflow-y:auto;background:#fffdf8}
.notification-menu-item{display:flex;align-items:flex-start;gap:10px;padding:12px 15px;color:#4e3629;text-decoration:none;border-bottom:1px solid #e9eaf0;white-space:normal}
.notification-menu-item:hover,.notification-menu-item.unread{background:#f1f4f8;color:#4e3629}
.notification-menu-icon{display:flex;align-items:center;justify-content:center;flex:0 0 30px;width:30px;height:30px;border-radius:50%;background:#e5e9f0;color:#61758f}
.notification-menu-copy{display:flex;flex:1;min-width:0;flex-direction:column;gap:3px}.notification-menu-copy strong{font-size:11px;font-weight:900;color:#4e3629}.notification-menu-copy span{color:#786b64;font-size:10px;line-height:1.45;overflow-wrap:anywhere}.notification-menu-copy small{color:#8995a6;font-size:9px}
.notification-unread-dot{width:7px;height:7px;flex:0 0 7px;margin-top:5px;border-radius:50%;background:#8295ad}
.notification-empty{display:flex;flex-direction:column;align-items:center;gap:7px;padding:25px 15px;color:#786b64;font:11px 'Nunito',sans-serif}.notification-empty i{color:#71839b;font-size:21px}
.notification-view-all{display:flex;justify-content:center;align-items:center;gap:7px;padding:12px;color:#4e3629;background:#e9edf3;font:800 10px 'Nunito',sans-serif;text-decoration:none}.notification-view-all:hover{color:#344b66;background:#dce3ed}
@media(max-width:480px){.notification-menu{position:fixed!important;top:62px!important;right:12px!important;left:auto!important;transform:none!important}}

/* Dashboard-style mark-as-read action inside the My Requests dropdown */
.notification-mark-form { margin-top: 8px; }
.notification-mark-read {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 11px;
    border: 1px solid #d9dce5 !important;
    border-radius: 20px !important;
    background: transparent !important;
    color: #61758f !important;
    font-family: 'Nunito', sans-serif;
    font-size: 10px !important;
    font-weight: 800 !important;
    line-height: 1.4;
    box-shadow: none !important;
}
.notification-mark-read:hover,
.notification-mark-read:focus {
    border-color: #8295ad !important;
    background: #e9edf3 !important;
    color: #344b66 !important;
}
.notification-read-badge {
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


<!-- =========================================
     TOP NAVIGATION
========================================= -->

<div class="dashboard-layout">

    <!-- NAVIGATION MATCHED TO CUSTOMER DASHBOARD -->
    <header class="topbar">
        <a href="dashboard.php" class="nav-brand">
            <i class="bi bi-house-heart-fill"></i>
            <span>EaseHome</span>
        </a>

        <nav class="center-nav" aria-label="Customer navigation">
            <a href="dashboard.php">Dashboard</a>
            <a href="my_requests.php" class="active" aria-current="page">My Requests</a>
            <a href="view_quotations.php">Quotations</a>
            <a href="my_bookings.php">My Bookings</a>
            <a href="submit_complaint.php">Complaints</a>
        </nav>

        <div class="top-actions">
            <div class="dropdown notification-dropdown-wrapper">
                <button class="top-icon notification-toggle" type="button" id="myRequestsNotificationDropdown" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Open notifications" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($unread_notifications > 0): ?>
                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"><?php echo $unread_notifications > 99 ? "99+" : $unread_notifications; ?></span>
                    <?php endif; ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end notification-menu" aria-labelledby="myRequestsNotificationDropdown">
                    <div class="notification-menu-heading"><span>Notifications</span><?php if ($unread_notifications > 0): ?><small><?php echo $unread_notifications; ?> unread</small><?php endif; ?></div>
                    <?php if ($recent_notifications): ?>
                        <div class="notification-menu-list">
                            <?php foreach ($recent_notifications as $notification): ?>
                                <div class="notification-menu-item <?php echo (int)$notification['is_read'] === 0 ? 'unread' : ''; ?>">
                                    <span class="notification-menu-icon"><i class="bi bi-bell"></i></span>
                                    <span class="notification-menu-copy">
                                        <strong><?php echo htmlspecialchars($notification['title'] ?? 'Notification', ENT_QUOTES, 'UTF-8'); ?></strong>
                                        <span><?php echo htmlspecialchars($notification['message'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                                        <small><i class="bi bi-clock me-1"></i><?php echo !empty($notification['created_at']) ? date('d M Y, h:i A', strtotime($notification['created_at'])) : ''; ?></small>
                                        <?php if ((int)$notification['is_read'] === 0): ?>
                                            <form method="POST" class="notification-mark-form">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="notification_id" value="<?php echo (int)$notification['notification_id']; ?>">
                                                <input type="hidden" name="mark_notification" value="1">
                                                <button type="submit" class="btn btn-sm btn-outline-dark notification-mark-read">
                                                    <i class="bi bi-check2"></i> Mark as Read
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="notification-read-badge"><i class="bi bi-check2-all"></i> Read</span>
                                        <?php endif; ?>
                                    </span>
                                    <?php if ((int)$notification['is_read'] === 0): ?><i class="notification-unread-dot"></i><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?><div class="notification-empty"><i class="bi bi-bell-slash"></i><span>You have no notifications yet.</span></div><?php endif; ?>
                    <a href="../notifications.php" class="notification-view-all">View all notifications <i class="bi bi-arrow-right"></i></a>
                </div>
            </div>

            <a href="my_profile.php" class="top-icon" aria-label="My Profile" title="My Profile">
                <i class="bi bi-person"></i>
            </a>

            <a href="../logout.php" class="top-icon" aria-label="Log Out" title="Log Out">
                <i class="bi bi-box-arrow-right"></i>
            </a>
        </div>
    </header>


<!-- =========================================
     MAIN CONTENT
========================================= -->

<main class="page-container">
    <div class="breadcrumb-area">
    
    </div>

    <section class="hero-card">
        <div class="hero-copy">
            <div class="hero-eyebrow">
                <span>A LITTLE CARE FOR YOUR HOME</span>
                <span class="hero-tag">MY REQUESTS</span>
            </div>
            <h1>Your home care,<em>all in one place.</em></h1>
            <p>Hello, <?php echo $full_name; ?>! Keep track of your home maintenance requests, follow their progress and view quotations from service providers.</p>
            <a href="create_request.php" class="primary-btn"><i class="bi bi-plus-lg"></i> Create a service request</a>
            <div class="trust-badges">
                <span class="trust-badge"><i class="bi bi-clipboard-check"></i> Track request progress</span>
                <span class="trust-badge"><i class="bi bi-file-earmark-text"></i> View quotations</span>
            </div>
        </div>
    </section>

    <section class="stats-grid">
        <div class="stat-card"><span class="stat-label">Total Requests</span><strong class="stat-number"><?php echo $total_requests; ?></strong><i class="bi bi-files stat-icon"></i></div>
        <div class="stat-card"><span class="stat-label">Pending Requests</span><strong class="stat-number"><?php echo $pending_requests; ?></strong><i class="bi bi-hourglass-split stat-icon"></i></div>
        <div class="stat-card"><span class="stat-label">In Progress</span><strong class="stat-number"><?php echo $progress_requests; ?></strong><i class="bi bi-tools stat-icon"></i></div>
        <div class="stat-card"><span class="stat-label">With Quotations</span><strong class="stat-number"><?php echo $quotation_requests; ?></strong><i class="bi bi-file-earmark-check stat-icon"></i></div>
    </section>

    <section>
        <div class="section-heading">
            <div>
                <span class="requests-eyebrow">YOUR HOME CARE JOURNAL</span>
                <h2>All Service Requests</h2>
                <p>Here are the home maintenance requests you have submitted.</p>
            </div>
            <a href="create_request.php" class="primary-btn"><i class="bi bi-plus-lg"></i> New Request</a>
        </div>

        <?php if ($total_requests > 0): ?>
            <div class="request-table-wrap">
                <div class="table-responsive">
                    <table class="request-table">
                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>Service Category</th>
                                <th>Description</th>
                                <th>Location</th>
                                <th>Preferred Date</th>
                                <th>Status</th>
                                <th>Quotation</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($requests as $row): ?>
                                <?php
                                $status = strtolower((string) $row["status"]);
                                $status_key = str_replace(" ", "_", $status);
                                $badge_class = "status-default";

                                if ($status_key === "pending") {
                                    $badge_class = "status-pending";
                                } elseif (in_array($status_key, ["accepted", "approved", "completed"], true)) {
                                    $badge_class = "status-accepted";
                                } elseif ($status_key === "in_progress") {
                                    $badge_class = "status-in-progress";
                                } elseif (in_array($status_key, ["rejected", "cancelled"], true)) {
                                    $badge_class = "status-cancelled";
                                }
                                ?>
                                <tr>
                                    <td class="table-request-id">
                                        #SR<?php echo str_pad((string) (int) $row["request_id"], 4, "0", STR_PAD_LEFT); ?>
                                    </td>
                                    <td class="table-category">
                                        <?php echo htmlspecialchars($row["category_name"]); ?>
                                    </td>
                                    <td class="table-description">
                                        <?php echo htmlspecialchars($row["description"]); ?>
                                    </td>
                                    <td>
                                        <span class="table-detail"><i class="bi bi-geo-alt"></i><?php echo htmlspecialchars($row["location"]); ?></span>
                                    </td>
                                    <td>
                                        <span class="table-detail"><i class="bi bi-calendar3"></i>
                                            <?php echo !empty($row["preferred_date"]) ? date("d M Y", strtotime($row["preferred_date"])) : "Not specified"; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="status-badge <?php echo $badge_class; ?>">
                                            <?php echo htmlspecialchars(ucwords(str_replace("_", " ", $status))); ?>
                                        </span>
                                    </td>
                                    <td class="table-quotation">
                                        <?php if ((int) $row["quotation_count"] > 0): ?>
                                            <a href="view_quotations.php?request_id=<?php echo (int) $row["request_id"]; ?>" class="quotation-link">
                                                View quotation <i class="bi bi-arrow-up-right"></i>
                                            </a>
                                        <?php else: ?>
                                            <span class="quotation-wait">Awaiting quotation</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-house-heart"></i></div>
                <h3>No service requests yet</h3>
                <p>Your home care journey starts with one simple request. Tell us what needs attention and we will help connect you with a suitable service provider.</p>
                <a href="create_request.php" class="primary-btn"><i class="bi bi-plus-lg"></i> Create your first request</a>
            </div>
        <?php endif; ?>
    </section>

    <section class="care-banner">
        <div><h3>A little care goes a long way.</h3><p>Need help with another home maintenance task? Create a new service request and let EaseHome help you take the next step.</p></div>
        <i class="bi bi-house-heart-fill" aria-hidden="true"></i>
    </section>
    
    <div class="dashboard-footer">
        EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
    </div>
</main>


</div><!-- /.dashboard-layout -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>

</html>


<?php

$stmt->close();
$customer_stmt->close();
$conn->close();

?>
