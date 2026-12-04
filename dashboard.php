<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../login.php");
    exit();
}

$user_id = (int) $_SESSION["user_id"];
$full_name = $_SESSION["full_name"] ?? "Customer";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["mark_notification"])
) {
    $csrf_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
        die("Invalid request. Please refresh the page.");
    }

    $notification_id = (int) ($_POST["notification_id"] ?? 0);

    if ($notification_id > 0) {
        $stmt = $conn->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE notification_id = ?
            AND user_id = ?
        ");
        $stmt->bind_param("ii", $notification_id, $user_id);
        $stmt->execute();
        $stmt->close();
    }

    header("Location: dashboard.php");
    exit();
}

$customer_stmt = $conn->prepare("
    SELECT customer_id
    FROM customer
    WHERE user_id = ?
");
$customer_stmt->bind_param("i", $user_id);
$customer_stmt->execute();
$customer = $customer_stmt->get_result()->fetch_assoc();
$customer_stmt->close();

if (!$customer) {
    die("Customer profile not found.");
}

$customer_id = (int) $customer["customer_id"];

// DASHBOARD STATISTICS
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM service_requests
    WHERE customer_id = ?
");
$stmt->bind_param("i", $customer_id);
$stmt->execute();
$total_requests = (int) $stmt->get_result()->fetch_assoc()["total"];
$stmt->close();

$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM bookings
    WHERE customer_id = ?
    AND status IN ('confirmed', 'in_progress')
");
$stmt->bind_param("i", $customer_id);
$stmt->execute();
$active_bookings = (int) $stmt->get_result()->fetch_assoc()["total"];
$stmt->close();

$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM quotations q
    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id
    WHERE sr.customer_id = ?
    AND q.status = 'pending'
");
$stmt->bind_param("i", $customer_id);
$stmt->execute();
$pending_quotations = (int) $stmt->get_result()->fetch_assoc()["total"];
$stmt->close();

$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM bookings
    WHERE customer_id = ?
    AND status = 'completed'
");
$stmt->bind_param("i", $customer_id);
$stmt->execute();
$completed_services = (int) $stmt->get_result()->fetch_assoc()["total"];
$stmt->close();

// GET COMPLAINTS
$complaint_stmt = $conn->prepare("
    SELECT complaint_id, booking_id, description, status
    FROM complaint
    WHERE customer_id = ?
    ORDER BY complaint_id DESC
    LIMIT 5
");
$complaint_stmt->bind_param("i", $customer_id);
$complaint_stmt->execute();
$complaints = $complaint_stmt->get_result();

// NOTIFICATIONS
$unread_notifications = getUnreadNotificationCount($conn, $user_id);

$notification_stmt = $conn->prepare("
    SELECT notification_id, title, message, type, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 5
");
$notification_stmt->bind_param("i", $user_id);
$notification_stmt->execute();
$recent_notifications = $notification_stmt->get_result();

// RECENT SERVICE REQUESTS
$request_stmt = $conn->prepare("
    SELECT
        sr.request_id,
        sr.description,
        sr.location,
        sr.preferred_date,
        sr.status,
        sr.created_at,
        sc.category_name,
        (
            SELECT COUNT(*)
            FROM quotations q
            WHERE q.request_id = sr.request_id
        ) AS quotation_count
    FROM service_requests sr
    LEFT JOIN service_categories sc
        ON sr.category_id = sc.category_id
    WHERE sr.customer_id = ?
    ORDER BY sr.created_at DESC
    LIMIT 5
");
$request_stmt->bind_param("i", $customer_id);
$request_stmt->execute();
$recent_requests = $request_stmt->get_result();

// UPCOMING BOOKINGS
$booking_stmt = $conn->prepare("
    SELECT
        b.booking_id,
        b.booking_date,
        b.status,
        q.amount,
        sr.description,
        sr.location,
        sc.category_name,
        u.full_name AS provider_name
    FROM bookings b
    INNER JOIN quotations q
        ON b.quotation_id = q.quotation_id
    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id
    LEFT JOIN service_categories sc
        ON sr.category_id = sc.category_id
    INNER JOIN provider p
        ON q.provider_id = p.provider_id
    INNER JOIN user u
        ON p.user_id = u.user_id
    WHERE b.customer_id = ?
    AND b.status IN ('confirmed', 'in_progress')
    ORDER BY b.booking_date ASC
    LIMIT 5
");
$booking_stmt->bind_param("i", $customer_id);
$booking_stmt->execute();
$upcoming_bookings = $booking_stmt->get_result();

// INTERACTIVE CALENDAR
$today = new DateTime("today");
$today_string = $today->format("Y-m-d");

$selected_month = $_GET["month"] ?? date("Y-m");

if (!preg_match('/^\d{4}-\d{2}$/', $selected_month)) {
    $selected_month = date("Y-m");
}

$month_start = DateTime::createFromFormat(
    "!Y-m-d",
    $selected_month . "-01"
);

if (!$month_start || $month_start->format("Y-m") !== $selected_month) {
    $month_start = new DateTime("first day of this month");
}

$month_end = clone $month_start;
$month_end->modify("last day of this month");

$days_in_month = (int) $month_end->format("d");
$first_day = (int) $month_start->format("N");
$month_name = $month_start->format("F Y");

$previous_month = (clone $month_start)
    ->modify("-1 month")
    ->format("Y-m");

$next_month = (clone $month_start)
    ->modify("+1 month")
    ->format("Y-m");

$current_month = $today->format("Y-m");
$can_go_previous = $previous_month >= $current_month;

$greeting = (int) date("H") < 12
    ? "Good morning"
    : ((int) date("H") < 18 ? "Good afternoon" : "Good evening");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700;800&family=Nunito:wght@400;500;600;700;800;900&family=Caveat:wght@400;500;600;700&display=swap" rel="stylesheet">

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
}
* { box-sizing: border-box; }
html, body { margin: 0; min-height: 100%; }
body {
    background: var(--eh-cream);
    color: var(--eh-ink);
    font-family: 'Nunito', sans-serif;
    overflow-x: hidden;
}
a { text-decoration: none; }

/* Slim editorial navigation */
.dashboard-layout { display: block; width: 100%; min-height: 100vh; padding: 0; }
.sidebar { display: none !important; }
.topbar {
    position: sticky;
    top: 0;
    z-index: 1050;
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: center;
    gap: 24px;
    width: 100%;
    min-height: 68px;
    padding: 10px 5.2%;
    margin: 0;
    background: rgba(255,247,233,.98);
    border-bottom: 1px solid rgba(85,32,29,.18);
    box-shadow: 0 3px 12px rgba(85,32,29,.045);
}
.nav-brand {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    width: fit-content;
    color: var(--eh-burgundy);
    white-space: nowrap;
}
.nav-brand i { font-size: 22px; }
.nav-brand span {
    color: var(--eh-burgundy);
    font-family: 'Caveat', cursive;
    font-size: 34px;
    font-weight: 700;
    line-height: 1;
}
.center-nav {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: clamp(14px, 2.2vw, 30px);
    white-space: nowrap;
}
.center-nav a {
    position: relative;
    color: var(--eh-burgundy);
    font-size: 11px;
    font-weight: 900;
    letter-spacing: .45px;
    text-transform: uppercase;
    transition: color .2s ease;
}
.center-nav a:hover, .center-nav a.active { color: var(--eh-sage); }
.center-nav a.active::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    bottom: -9px;
    height: 2px;
    background: var(--eh-dusty);
}
.top-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 9px;
    margin: 0;
    padding: 0;
}
.top-icon {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    min-width: 36px;
    border: 1px solid rgba(85,32,29,.18);
    border-radius: 50%;
    background: transparent;
    color: var(--eh-burgundy);
    font-size: 14px;
    transition: .2s ease;
}
.top-icon:hover { background: var(--eh-burgundy); color: white; }
.top-icon .badge { font-size: 9px; }

/* Main canvas */
.main-content {
    width: 100%;
    max-width: 1600px;
    margin: 0 auto;
    padding: 28px 5.2% 58px;
}

/* Wide photographic welcome banner */
.welcome-section {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: clamp(260px, 31vw, 390px);
    margin: 0 0 34px;
    padding: 35px;
    overflow: hidden;
    border: 0;
    border-radius: 2px;
    background: #a28a70;
    box-shadow: none;
    isolation: isolate;
}
.welcome-photo {
    position: absolute;
    z-index: -2;
    inset: 0;
    height: 100%;
    border-radius: 0;
    box-shadow: none;
}
.welcome-photo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center 48%;
}
.welcome-section::before {
    content: "";
    position: absolute;
    z-index: -1;
    inset: 0;
    background: linear-gradient(90deg, rgba(47,29,23,.53), rgba(47,29,23,.28) 55%, rgba(47,29,23,.12));
}
.welcome-section::after { display: none; }
.welcome-copy {
    width: min(760px, 100%);
    margin: 0 auto;
    text-align: center;
    color: white;
}
.welcome-eyebrow {
    display: inline-block;
    margin-bottom: 13px;
    color: #fff1d6;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 2px;
    text-transform: uppercase;
}
.welcome-eyebrow i { margin-right: 5px; }
.welcome-section h1 {
    margin: 0 0 12px;
    color: #fffaf0;
    font-family: Georgia, 'Times New Roman', serif !important;
    font-size: clamp(32px, 4.1vw, 54px);
    font-weight: 500;
    line-height: 1.08;
    letter-spacing: -.8px;
}
.welcome-section p {
    max-width: 570px;
    margin: 0 auto;
    color: rgba(255,250,240,.94);
    font-size: 13px;
    line-height: 1.8;
}

/* Decorative service-category ribbon */
.dashboard-ribbon {
    display: flex;
    justify-content: center;
    flex-wrap: wrap;
    gap: 0;
    margin: -34px 0 32px;
    padding: 10px 12px;
    background: var(--eh-burgundy);
    color: #fff7e9;
    text-align: center;
}
.dashboard-ribbon span {
    padding: 3px 13px;
    border-right: 1px solid rgba(255,247,233,.35);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.2px;
    text-transform: uppercase;
}
.dashboard-ribbon span:last-child { border-right: 0; }

/* Dashboard sections */
.dashboard-section-title {
    display: flex;
    align-items: end;
    justify-content: space-between;
    gap: 15px;
    margin: 0 0 17px;
}
.dashboard-section-title h2,
.section-heading {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 25px;
    font-weight: 600;
    letter-spacing: -.35px;
}
.dashboard-section-title p {
    margin: 5px 0 0;
    color: var(--eh-muted);
    font-size: 11px;
}
.section-heading { font-size: 20px; }
.section-heading small {
    display: block;
    margin-top: 5px;
    color: var(--eh-muted);
    font-family: 'Nunito', sans-serif;
    font-size: 10px;
    font-weight: 500;
    line-height: 1.5;
}
.view-all {
    color: var(--eh-sage);
    font-size: 11px;
    font-weight: 900;
    white-space: nowrap;
}
.view-all:hover { color: var(--eh-burgundy); }

/* Stats */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0,1fr));
    gap: 13px;
    margin-bottom: 22px;
}
.stat-card {
    position: relative;
    display: block;
    min-height: 150px;
    padding: 21px 22px;
    overflow: hidden;
    border: 1px solid rgba(85,32,29,.12);
    border-radius: 3px;
    box-shadow: 3px 4px 0 rgba(85,32,29,.055);
    color: var(--eh-burgundy);
    transition: transform .2s ease, box-shadow .2s ease;
}
.stat-card:hover {
    color: var(--eh-burgundy);
    transform: translateY(-3px);
    box-shadow: 4px 7px 0 rgba(85,32,29,.09);
}
.stat-yellow { background: var(--eh-butter); }
.stat-pink { background: var(--eh-pink); }
.stat-green { background: var(--eh-sage); }
.stat-blue { background: var(--eh-blue); }
.stat-card h5 {
    position: relative;
    z-index: 1;
    margin: 0 0 18px;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 17px;
    font-weight: 600;
}
.stat-card .big-number {
    position: relative;
    z-index: 1;
    color: var(--eh-burgundy);
    font-size: 34px;
    font-weight: 900;
    line-height: 1;
}
.stat-card .stat-description {
    position: relative;
    z-index: 1;
    max-width: 78%;
    margin-top: 8px;
    color: rgba(84,43,39,.82);
    font-size: 10px;
    line-height: 1.5;
}
.stat-card .stat-icon {
    position: absolute;
    right: 16px;
    bottom: 10px;
    color: var(--eh-burgundy);
    font-size: 52px;
    opacity: .14;
}
.stat-green h5, .stat-green .big-number, .stat-green .stat-description { color: #fff9ed; }
.stat-row { display: flex; align-items: flex-end; flex-wrap: wrap; gap: 23px; }
.stat-mini strong { display: block; color: var(--eh-burgundy); font-size: 25px; font-weight: 900; line-height: 1; }
.stat-mini span { display: block; margin-top: 5px; color: rgba(84,43,39,.75); font-size: 9px; font-weight: 900; letter-spacing: .6px; }
.stat-green .stat-mini strong, .stat-green .stat-mini span { color: #fff9ed; }

/* Two-column dashboard content */
.main-content > .row.g-3 {
    display: grid;
    grid-template-columns: minmax(0, 1.7fr) minmax(275px, .78fr);
    gap: 22px;
    margin: 0;
}
.main-content > .row.g-3 > [class*="col-"] {
    width: auto;
    max-width: none;
    padding: 0;
}
.panel {
    margin-bottom: 17px;
    padding: 20px;
    border: 1px solid var(--eh-line);
    border-radius: 3px;
    background: var(--eh-paper);
    box-shadow: var(--eh-shadow);
}
.panel > .d-flex { gap: 12px; }
.table-responsive { border-radius: 2px; }
.table {
    --bs-table-bg: transparent;
    margin: 0;
    color: var(--eh-ink);
    font-family: 'Nunito', sans-serif;
    font-size: 11px;
    vertical-align: middle;
}
.table thead th {
    padding: 12px 9px;
    border-bottom: 1px solid var(--eh-line);
    background: #f3ead9;
    color: var(--eh-burgundy);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .7px;
    text-transform: uppercase;
    white-space: nowrap;
}
.table tbody td {
    padding: 13px 9px;
    border-color: #f0e8dc;
    color: #694a42;
}
.table tbody tr:last-child td { border-bottom: 0; }
.table tbody tr:hover { background: #fbf3e7; }
.table .badge {
    padding: 6px 9px;
    border-radius: 20px;
    font-size: 9px;
    font-weight: 900;
}
.badge.bg-warning { background: #eadba7 !important; color: #5b4521 !important; }
.badge.bg-success { background: #dce4c8 !important; color: #465333 !important; }
.badge.bg-primary { background: #d9dce5 !important; color: #45465a !important; }
.badge.bg-secondary { background: #eee5df !important; color: #765f58 !important; }
.empty-state {
    padding: 28px 14px;
    color: var(--eh-muted);
    text-align: center;
}
.empty-state i { display: block; margin-bottom: 9px; color: #bd9b91; font-size: 28px; }
.empty-state h6 {
    margin-bottom: 5px;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 17px;
}
.empty-state p { margin-bottom: 13px; font-size: 10px; }

/* Calendar and timeline */
.right-panel { width: 100%; min-width: 0; padding: 0; }
.calendar-card { padding: 18px 15px; }
.calendar-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 16px;
}
.calendar-top h5 {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 19px;
}
.calendar-month-controls { display: flex; align-items: center; gap: 5px; }
.calendar-month-controls span {
    padding: 6px 9px;
    border-radius: 2px;
    background: var(--eh-pink);
    color: var(--eh-burgundy);
    font-size: 9px;
    font-weight: 900;
    white-space: nowrap;
}
.calendar-nav {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 25px;
    height: 25px;
    border-radius: 50%;
    background: #f2eadb;
    color: var(--eh-burgundy);
    font-size: 10px;
}
.calendar-nav:hover { background: var(--eh-burgundy); color: white; }
.calendar-grid {
    display: grid;
    grid-template-columns: repeat(7,1fr);
    gap: 4px;
    text-align: center;
}
.calendar-grid div, .calendar-grid a { padding: 6px 0; font-size: 10px; }
.calendar-day { color: #9a8278; font-size: 8px !important; font-weight: 900; }
.calendar-grid .empty { visibility: hidden; }
.calendar-date {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 29px;
    height: 29px;
    margin: auto;
    border-radius: 50%;
    color: var(--eh-ink);
    font-weight: 700;
    transition: .2s ease;
}
.calendar-date.available:hover { background: var(--eh-butter); color: var(--eh-burgundy); }
.calendar-date.today { background: var(--eh-dusty); color: white; }
.calendar-date.past { color: #c9bdb4; pointer-events: none; }
.calendar-hint {
    margin-top: 12px;
    padding-top: 11px;
    border-top: 1px solid var(--eh-line);
    color: var(--eh-muted);
    font-size: 9px;
    line-height: 1.5;
    text-align: center;
}
.timeline-item {
    display: flex;
    gap: 10px;
    padding: 12px 0;
    border-bottom: 1px solid var(--eh-line);
}
.timeline-item:last-child { border-bottom: 0; }
.timeline-time { width: 43px; flex-shrink: 0; padding-top: 3px; color: var(--eh-muted); font-size: 9px; font-weight: 900; }
.timeline-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 31px;
    height: 31px;
    flex-shrink: 0;
    border-radius: 50%;
    background: var(--eh-pink);
    color: var(--eh-burgundy);
}
.timeline-details { min-width: 0; }
.timeline-details strong { display: block; margin-bottom: 3px; color: var(--eh-burgundy); font-size: 11px; font-weight: 900; }
.timeline-details span { display: block; color: var(--eh-muted); font-size: 9px; line-height: 1.5; }

/* Buttons, reminders and notifications */
.btn-dark, .new-request-btn {
    border-color: var(--eh-burgundy);
    border-radius: 2px;
    background: var(--eh-burgundy);
    color: white;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: .3px;
}
.btn-dark:hover, .new-request-btn:hover { border-color: var(--eh-sage); background: var(--eh-sage); color: white; }
.btn-outline-dark {
    border-color: var(--eh-burgundy);
    border-radius: 2px;
    color: var(--eh-burgundy);
    font-size: 10px;
    font-weight: 900;
}
.btn-outline-dark:hover { border-color: var(--eh-burgundy); background: var(--eh-burgundy); color: white; }
.alert { border-radius: 2px; font-size: 12px; }
.notification-wrapper { position: relative; z-index: 1060; }
.notification-dropdown {
    display: none;
    flex-direction: column;
    width: 360px;
    max-width: calc(100vw - 24px);
    max-height: min(520px, calc(100vh - 90px));
    overflow: hidden;
    padding: 0;
    border: 1px solid var(--eh-line);
    border-radius: 3px;
    background: var(--eh-paper);
    box-shadow: 0 15px 38px rgba(85,32,29,.16);
}
.notification-dropdown.show { display: flex; }
.notification-header, .notification-footer {
    flex-shrink: 0;
    padding: 14px 16px;
    background: #fffaf1;
    color: var(--eh-burgundy);
    border-bottom: 1px solid var(--eh-line);
}
.notification-header strong { font-family: Georgia, 'Times New Roman', serif; font-size: 17px; }
.notification-header .badge { background: var(--eh-sage) !important; color: white; }
.notification-list { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
.notification-item {
    padding: 14px 16px;
    border-bottom: 1px solid var(--eh-line);
    background: var(--eh-paper);
    color: var(--eh-ink);
    overflow-wrap: anywhere;
}
.notification-item.unread { border-left: 3px solid var(--eh-dusty); background: #fbf0e8; }
.notification-item strong { display: block; margin-bottom: 5px; color: var(--eh-burgundy); font-size: 12px; }
.notification-item p { margin-bottom: 7px; color: var(--eh-muted); font-size: 10px; line-height: 1.5; }
.notification-item small { color: var(--eh-muted); font-size: 9px; }
.notification-item .read-badge, .notification-item .badge.bg-light { background: #e7e8d7 !important; color: #59603f !important; }
.notification-footer { border-top: 1px solid var(--eh-line); border-bottom: 0; text-align: center; }
.notification-footer a { color: var(--eh-burgundy); font-size: 10px; font-weight: 900; }
.notification-footer a:hover { color: var(--eh-sage); }

/* Small footer note */
.dashboard-footer {
    margin-top: 12px;
    padding: 18px 0 0;
    border-top: 1px solid var(--eh-line);
    color: var(--eh-muted);
    font-size: 9px;
    letter-spacing: .4px;
    text-align: center;
}

/* Responsive */
@media (max-width: 1100px) {
    .topbar { padding-right: 3%; padding-left: 3%; gap: 12px; }
    .center-nav { gap: 13px; }
    .center-nav a { font-size: 10px; }
    .main-content { padding-right: 3%; padding-left: 3%; }
    .main-content > .row.g-3 { grid-template-columns: minmax(0,1.5fr) minmax(255px,.8fr); gap: 15px; }
}
@media (max-width: 850px) {
    .topbar { display: flex; flex-wrap: wrap; justify-content: space-between; padding: 11px 18px; }
    .center-nav { order: 3; width: 100%; justify-content: center; flex-wrap: wrap; gap: 12px 20px; padding: 5px 0 3px; }
    .top-actions { margin-left: auto; }
    .main-content > .row.g-3 { grid-template-columns: 1fr; }
    .right-panel { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); align-items: start; gap: 14px; }
    .right-panel > .panel { margin-bottom: 0; }
    .right-panel > .panel:last-child { grid-column: 1 / -1; }
}
@media (max-width: 600px) {
    .nav-brand span { font-size: 30px; }
    .center-nav { gap: 10px 14px; }
    .center-nav a { font-size: 9px; }
    .main-content { padding: 18px 12px 35px; }
    .welcome-section { min-height: 280px; margin-bottom: 30px; padding: 25px 17px; }
    .welcome-section h1 { font-size: 32px; }
    .welcome-section p { font-size: 11px; }
    .dashboard-ribbon { margin-top: -30px; }
    .dashboard-ribbon span { padding: 3px 8px; font-size: 8px; }
    .dashboard-section-title h2 { font-size: 22px; }
    .stats-grid { gap: 9px; }
    .stat-card { min-height: 135px; padding: 15px; }
    .stat-card h5 { font-size: 14px; margin-bottom: 15px; }
    .stat-card .big-number { font-size: 29px; }
    .stat-card .stat-icon { font-size: 40px; }
    .panel { padding: 15px; }
    .section-heading { font-size: 18px; }
    .right-panel { grid-template-columns: 1fr; }
    .right-panel > .panel:last-child { grid-column: auto; }
    .table { min-width: 560px; }
}
@media (max-width: 380px) {
    .stats-grid { grid-template-columns: 1fr; }
    .topbar { padding-right: 12px; padding-left: 12px; }
    .center-nav { justify-content: flex-start; }
}

/* =========================================================
   EASEHOME EDITORIAL HOMEPAGE-STYLE DASHBOARD
   Inspired by the supplied pastel stationery / lifestyle layout
========================================================= */
:root {
    --eh-cream: #fff8e9;
    --eh-paper: #fffdf7;
    --eh-burgundy: #55201d;
    --eh-ink: #5a342e;
    --eh-muted: #8b7168;
    --eh-pink: #e8c5c4;
    --eh-dusty: #bd8589;
    --eh-butter: #eee2b6;
    --eh-sage: #8e936b;
    --eh-blue: #e2e8ef;
    --eh-line: #eadfcf;
}
body { background: var(--eh-cream) !important; color: var(--eh-ink); }
.dashboard-layout { width: 100%; padding: 0 !important; }
.topbar {
    min-height: 57px !important;
    padding: 7px 4.5% !important;
    grid-template-columns: 1fr auto 1fr !important;
    background: #fff8e9 !important;
    border-bottom: 1px solid rgba(85,32,29,.2) !important;
    box-shadow: none !important;
}
.nav-brand span { font-size: 31px !important; color: var(--eh-burgundy) !important; }
.nav-brand i { font-size: 19px !important; color: var(--eh-burgundy) !important; }
.center-nav { gap: clamp(13px, 2vw, 27px) !important; }
.center-nav a {
    font-size: 9px !important;
    letter-spacing: .65px !important;
    color: var(--eh-burgundy) !important;
    font-weight: 900 !important;
}
.center-nav a.active::after { bottom: -8px !important; height: 2px !important; background: var(--eh-dusty) !important; }
.top-icon {
    width: 31px !important; height: 31px !important; min-width: 31px !important;
    border: 0 !important; background: transparent !important;
    color: var(--eh-burgundy) !important; box-shadow: none !important;
}
.top-icon:hover { background: var(--eh-pink) !important; color: var(--eh-burgundy) !important; }
.main-content { max-width: none !important; padding: 0 0 0 !important; }

/* Hero is now the first full-width editorial feature */
.welcome-section {
    min-height: clamp(280px, 34vw, 430px) !important;
    margin: 0 !important;
    padding: 35px 5% !important;
    border: 0 !important;
    border-radius: 0 !important;
    box-shadow: none !important;
    background: #9a826d !important;
}
.welcome-photo { inset: 0 !important; border: 0 !important; border-radius: 0 !important; }
.welcome-photo img { object-fit: cover !important; object-position: center 47% !important; }
.welcome-section::before {
    background: linear-gradient(90deg, rgba(42,26,21,.48), rgba(42,26,21,.24) 65%, rgba(42,26,21,.08)) !important;
}
.welcome-copy { max-width: 680px !important; text-align: center !important; }
.welcome-eyebrow { color: #fff0d6 !important; font-size: 9px !important; letter-spacing: 2px !important; }
.welcome-section h1 {
    color: #fff9ed !important;
    font-family: Georgia, 'Times New Roman', serif !important;
    font-size: clamp(33px, 4.3vw, 55px) !important;
    font-weight: 500 !important;
    letter-spacing: -.7px !important;
}
.welcome-section p { color: #fff7e9 !important; max-width: 560px !important; font-size: 12px !important; }

/* Burgundy ticker ribbon */
.dashboard-ribbon {
    margin: 0 !important;
    min-height: 30px;
    align-items: center;
    background: var(--eh-burgundy) !important;
    padding: 6px 10px !important;
}
.dashboard-ribbon span {
    font-size: 8px !important;
    letter-spacing: 1.2px !important;
    padding: 2px 17px !important;
    color: #fff8e9 !important;
}

/* All content below hero uses a centred, roomy page width */
.main-content > .dashboard-section-title,
.main-content > .row.g-3,
.main-content > .about-easehome,
.main-content > .dashboard-footer {
    width: min(1280px, 91%);
    margin-right: auto !important;
    margin-left: auto !important;
}
.main-content > .dashboard-section-title {
    padding-top: 32px;
    margin-bottom: 17px !important;
}
.dashboard-section-title h2,
.showcase-heading h2 {
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 27px;
    font-weight: 500;
    letter-spacing: -.5px;
}
.dashboard-section-title p, .showcase-heading p { color: var(--eh-muted); font-size: 11px; }
.dashboard-section-title .btn {
    border-radius: 2px !important;
    padding: 9px 15px !important;
    background: var(--eh-burgundy) !important;
    border-color: var(--eh-burgundy) !important;
    font-size: 9px !important;
    letter-spacing: .7px;
    text-transform: uppercase;
}

/* Stats become a row of editorial feature cards */
.main-content > .row.g-3 {
    display: block !important;
    margin-top: 0 !important;
}
.main-content > .row.g-3 > [class*="col-"] {
    width: 100% !important;
    max-width: 100% !important;
    padding: 0 !important;
}
.stats-grid {
    grid-template-columns: repeat(4, minmax(0,1fr)) !important;
    gap: 15px !important;
    margin: 0 0 31px !important;
}
.stat-card {
    min-height: 175px !important;
    padding: 19px 17px !important;
    border: 1px solid rgba(85,32,29,.12) !important;
    border-radius: 2px !important;
    box-shadow: none !important;
}
.stat-yellow { background: #f0e5bd !important; }
.stat-pink { background: #e9c9c6 !important; }
.stat-green { background: #8e936b !important; }
.stat-blue { background: #dfe4eb !important; }
.stat-card h5 {
    color: var(--eh-burgundy) !important;
    font-family: Georgia, 'Times New Roman', serif !important;
    font-size: 17px !important;
    font-weight: 500 !important;
}
.stat-card .big-number { color: var(--eh-burgundy) !important; font-size: 34px !important; }
.stat-card .stat-description { color: #765a50 !important; font-size: 9px !important; }
.stat-green h5, .stat-green .big-number, .stat-green .stat-description { color: #fff9ec !important; }
.stat-icon { color: var(--eh-burgundy) !important; opacity: .13 !important; }

/* The service category strip mirrors the blue-grey category shelf */

/* HOME SERVICES: styled to match the landing page Our Services section */
.service-showcase {
    margin: 0 calc((100% - min(1280px, 91%)) / -2) 30px;
    padding: 48px max(4.5%, calc((100% - 1280px) / 2)) 55px;
    background: #dfe4eb;
}
.showcase-heading {
    display: block;
    margin: 0 0 28px;
    text-align: center;
}
.showcase-kicker {
    display: block;
    margin-bottom: 9px;
    color: var(--eh-sage);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.7px;
}
.showcase-heading h2 {
    margin: 0 0 8px;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 28px;
    font-weight: 600;
    letter-spacing: -.35px;
}
.showcase-heading p {
    margin: 0;
    color: var(--eh-muted);
    font-size: 12px;
}
.showcase-link {
    display: inline-block;
    margin-top: 13px;
    color: var(--eh-burgundy);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .6px;
    text-transform: uppercase;
}
.showcase-link:hover { color: var(--eh-sage); }

/* Photo-led home service cards, matching the supplied reference */
.service-photo-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 24px;
}
.service-photo-card {
    display: flex;
    min-width: 0;
    flex-direction: column;
    overflow: hidden;
    border: 1px solid #eadfd3;
    border-radius: 22px;
    background: #fffaf1;
    box-shadow: 0 10px 28px rgba(85,32,29,.07);
    color: var(--eh-burgundy);
    text-decoration: none;
    transition: transform .25s ease, box-shadow .25s ease;
}
.service-photo-card:hover {
    color: var(--eh-burgundy);
    transform: translateY(-5px);
    box-shadow: 0 15px 32px rgba(85,32,29,.13);
}
.service-photo {
    width: 100%;
    aspect-ratio: 1.68 / 1;
    overflow: hidden;
    background: #eee5d8;
}
.service-photo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    transition: transform .45s ease;
}
.service-photo-card:hover .service-photo img { transform: scale(1.045); }
.service-photo-caption {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 112px;
    padding: 20px 12px;
    text-align: center;
}
.service-photo-caption h3 {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: 'Nunito', sans-serif;
    font-size: 16px;
    font-weight: 800;
    line-height: 1.4;
}
@media (max-width: 1100px) {
    .service-photo-grid { grid-template-columns: repeat(2, minmax(0,1fr)); gap: 18px; }
    .service-photo-caption { min-height: 88px; }
}
@media (max-width: 600px) {
    .service-showcase {
        margin-right: -12px;
        margin-left: -12px;
        padding: 38px 16px 42px;
    }
    .service-photo-grid { grid-template-columns: 1fr; gap: 15px; }
    .service-photo { aspect-ratio: 1.65 / 1; }
    .service-photo-caption { min-height: 76px; padding: 15px 10px; }
    .service-photo-caption h3 { font-size: 14px; }
}

/* Activity panels */
.panel {
    padding: 20px !important;
    margin-bottom: 17px !important;
    border: 1px solid #e8ddce !important;
    border-radius: 2px !important;
    background: #fffdf7 !important;
    box-shadow: none !important;
}
.section-heading { color: var(--eh-burgundy) !important; font-size: 21px !important; }
.section-heading small { color: var(--eh-muted) !important; }
.view-all { color: var(--eh-sage) !important; font-size: 9px !important; }
.table thead th { background: #f1e8d8 !important; color: var(--eh-burgundy) !important; }
.table tbody td { color: #684a41 !important; }
.table tbody tr:hover { background: #fbf3e7 !important; }
.right-panel {
    display: grid !important;
    grid-template-columns: repeat(3,minmax(0,1fr));
    align-items: start;
    gap: 15px;
    margin: 5px 0 30px;
}
.right-panel > .panel { margin: 0 !important; }
.calendar-card { min-height: 100%; }
.calendar-top h5 { color: var(--eh-burgundy) !important; font-family: Georgia, 'Times New Roman', serif !important; }
.calendar-month-controls span { background: var(--eh-pink) !important; color: var(--eh-burgundy) !important; }
.calendar-nav { background: #f1e8d8 !important; color: var(--eh-burgundy) !important; }
.calendar-date.today { background: var(--eh-dusty) !important; color: white !important; }
.timeline-icon { background: var(--eh-pink) !important; color: var(--eh-burgundy) !important; }
.timeline-details strong { color: var(--eh-burgundy) !important; }
.right-panel > .panel[style*="background"] {
    background: var(--eh-butter) !important;
    border: 0 !important;
}

/* Bottom split feature, echoing the reference's about section */
.about-easehome {
    display: grid;
    grid-template-columns: 1fr 1fr;
    min-height: 280px;
    margin-top: 8px;
    margin-bottom: 0;
    background: var(--eh-butter);
}
.about-easehome-copy {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    padding: 38px clamp(24px,5vw,70px);
}
.about-easehome-copy h2 {
    max-width: 420px;
    margin: 0 0 12px;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: clamp(25px,3vw,36px);
    font-weight: 500;
    line-height: 1.15;
}
.about-easehome-copy p {
    max-width: 470px;
    margin: 0 0 17px;
    color: #735a4d;
    font-size: 10px;
    line-height: 1.9;
}
.about-cta {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 9px 14px;
    background: var(--eh-dusty);
    color: white;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .6px;
    text-transform: uppercase;
}
.about-cta:hover { background: var(--eh-burgundy); color: white; }
.about-easehome-image {
    position: relative;
    min-height: 280px;
    padding: 22px;
    overflow: hidden;
    background: repeating-linear-gradient(90deg,#b7ad72 0 10px,#e9dfb1 10px 20px);
}
.about-easehome-image img {
    position: absolute;
    inset: 8% 10%;
    width: 80%;
    height: 84%;
    border: 7px solid #fff6e7;
    border-radius: 48% 48% 45% 45%;
    object-fit: cover;
    box-shadow: 0 7px 18px rgba(85,32,29,.15);
}
.about-stamp {
    position: absolute;
    right: 7%;
    bottom: 8%;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 76px;
    height: 76px;
    border: 2px solid var(--eh-dusty);
    border-radius: 50%;
    background: var(--eh-cream);
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 8px;
    line-height: 1.35;
    text-align: center;
    transform: rotate(9deg);
}
.about-stamp i { font-size: 17px; }
.dashboard-footer {
    padding: 17px 0 22px !important;
    border-top: 1px solid var(--eh-line);
    color: var(--eh-muted);
    font-size: 8px;
    letter-spacing: 1px;
}

/* Responsive */
@media (max-width: 1000px) {
    .stats-grid { grid-template-columns: repeat(2,minmax(0,1fr)) !important; }
    .right-panel { grid-template-columns: repeat(2,minmax(0,1fr)); }
    .right-panel > .panel:last-child { grid-column: 1 / -1; }
}
@media (max-width: 820px) {
    .topbar { display: flex !important; flex-wrap: wrap !important; }
    .center-nav { order: 3; width: 100%; flex-wrap: wrap; justify-content: center; }
    .main-content > .dashboard-section-title,
    .main-content > .row.g-3,
    .main-content > .about-easehome,
    .main-content > .dashboard-footer { width: 92%; }
    .service-showcase { margin-right: -4.35vw; margin-left: -4.35vw; padding-right: 4.35vw; padding-left: 4.35vw; }
}
@media (max-width: 600px) {
    .welcome-section { min-height: 300px !important; }
    .welcome-section h1 { font-size: 32px !important; }
    .dashboard-section-title { align-items: flex-start !important; flex-direction: column; }
    .stats-grid { grid-template-columns: repeat(2,minmax(0,1fr)) !important; }
    .stat-card { min-height: 140px !important; }
    .service-tiles { grid-template-columns: repeat(2,minmax(0,1fr)); gap: 5px; }
    .service-tile:last-child { grid-column: 1 / -1; }
    .right-panel { grid-template-columns: 1fr; }
    .right-panel > .panel:last-child { grid-column: auto; }
    .about-easehome { grid-template-columns: 1fr; }
    .about-easehome-image { min-height: 240px; }
    .showcase-heading { align-items: flex-start; flex-direction: column; }
}



/* LOWER DASHBOARD TWO-COLUMN ARRANGEMENT */
.main-content > .row.g-3:not(.dashboard-lower-grid) {
    display: block !important;
}
.main-content > .row.dashboard-lower-grid {
    display: grid !important;
    grid-template-columns: minmax(0, 1.7fr) minmax(275px, .85fr);
    align-items: start;
    gap: 22px;
    margin-top: 8px;
}
.main-content > .row.dashboard-lower-grid > [class*="col-"] {
    width: auto !important;
    max-width: none !important;
    padding: 0 !important;
    min-width: 0;
}
.main-content > .row.dashboard-lower-grid .panel {
    margin-bottom: 15px !important;
}
.main-content > .row.dashboard-lower-grid .right-panel {
    display: flex !important;
    flex-direction: column !important;
    align-items: stretch;
    gap: 0;
}
.main-content > .row.dashboard-lower-grid .right-panel > .panel {
    width: 100%;
    margin-bottom: 15px !important;
}
.main-content > .row.dashboard-lower-grid .calendar-card {
    min-height: 0;
}
@media (max-width: 900px) {
    .main-content > .row.dashboard-lower-grid {
        grid-template-columns: minmax(0, 1.35fr) minmax(250px, .9fr);
        gap: 15px;
    }
}
@media (max-width: 700px) {
    .main-content > .row.dashboard-lower-grid {
        grid-template-columns: 1fr;
        gap: 8px;
    }
    .main-content > .row.dashboard-lower-grid .right-panel {
        display: grid !important;
        grid-template-columns: 1fr;
    }
}



/* FINAL VISUAL POLISH: aligned section width + consistent rounded corners */
.main-content {
    width: 100%;
    max-width: 1600px;
}
.service-showcase {
    width: 100%;
    margin: 0 0 28px !important;
    padding: 34px 28px 38px !important;
    border: 1px solid rgba(85,32,29,.08);
    border-radius: 18px !important;
    box-sizing: border-box;
    overflow: hidden;
}
.showcase-heading {
    margin-bottom: 24px;
}
.service-tiles {
    gap: 16px;
}
.service-tile {
    border-radius: 15px !important;
    overflow: hidden;
}
.stat-card {
    border-radius: 15px !important;
}
.panel,
.calendar-card,
.notification-dropdown,
.notification-item,
.about-easehome,
.about-easehome-image,
.welcome-section,
.welcome-photo,
.welcome-photo img,
.how-it-works-container,
.reminder-card,
.home-care-reminder {
    border-radius: 16px !important;
}
.table-responsive {
    overflow: hidden;
    border-radius: 10px !important;
}
.calendar-month-controls span,
.calendar-nav,
.top-icon,
.btn-dark,
.btn-outline-dark,
.new-request-btn,
.dashboard-section-title .btn {
    border-radius: 999px !important;
}
.notification-dropdown {
    overflow: hidden;
}
@media (max-width: 700px) {
    .service-showcase {
        padding: 27px 16px 30px !important;
        margin-bottom: 22px !important;
    }
    .service-tiles {
        gap: 11px;
    }
}


/* Keep calendar month navigation focused on the calendar after PHP reload */
#calendar {
    scroll-margin-top: 90px;
}



/* EXPLORE HOME SERVICES: full-bleed section with the soft arched top edge */
.service-showcase {
    position: relative;
    width: 100vw !important;
    max-width: none !important;
    margin-top: 18px !important;
    margin-right: 0 !important;
    margin-bottom: 32px !important;
    margin-left: calc(50% - 50vw) !important;
    padding: 76px max(5.2vw, calc((100vw - 1450px) / 2)) 48px !important;
    box-sizing: border-box !important;
    border: 0 !important;
    border-radius: 50% 50% 0 0 / 62px 62px 0 0 !important;
    background: #dfe4eb !important;
    overflow: hidden;
}

/* Keep the content aligned to the dashboard's main content width */
.service-showcase .showcase-heading,
.service-showcase .service-photo-grid {
    width: 100%;
    max-width: 1450px;
    margin-right: auto;
    margin-left: auto;
}

.service-showcase .showcase-heading {
    margin-bottom: 27px;
}

.service-showcase .service-photo-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
}

.service-showcase .service-photo-card {
    min-width: 0;
    border-radius: 18px !important;
    overflow: hidden;
}

.service-showcase .service-photo {
    overflow: hidden;
    border-radius: 18px 18px 0 0 !important;
}

.service-showcase .service-photo img {
    display: block;
    width: 100%;
    height: 170px;
    object-fit: cover;
}

@media (max-width: 900px) {
    .service-showcase {
        padding-right: 4vw !important;
        padding-left: 4vw !important;
    }
    .service-showcase .service-photo-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px;
    }
}

@media (max-width: 600px) {
    .service-showcase {
        margin-top: 12px !important;
        padding: 58px 16px 32px !important;
        border-radius: 50% 50% 0 0 / 34px 34px 0 0 !important;
    }
    .service-showcase .showcase-heading {
        margin-bottom: 20px;
    }
    .service-showcase .service-photo-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }
    .service-showcase .service-photo img {
        height: 115px;
    }
}



/* ABOUT EASEHOME: extend the split feature panel edge-to-edge like the service section */
.about-easehome {
    position: relative;
    width: 100vw !important;
    max-width: none !important;
    margin-top: 28px !important;
    margin-right: 0 !important;
    margin-bottom: 0 !important;
    margin-left: calc(50% - 50vw) !important;
    border-radius: 0 !important;
    overflow: hidden;
    box-sizing: border-box !important;
}
.about-easehome-copy {
    padding-left: max(5.2vw, calc((100vw - 1450px) / 2)) !important;
}
.about-easehome-image {
    padding-right: max(5.2vw, calc((100vw - 1450px) / 2)) !important;
}

/* Footer divider and caption follow the same full-width alignment */
.dashboard-footer {
    width: 100vw !important;
    max-width: none !important;
    margin-left: calc(50% - 50vw) !important;
    padding: 17px 5.2vw 22px !important;
    box-sizing: border-box !important;
    text-align: center;
}

@media (max-width: 820px) {
    .about-easehome {
        width: 100vw !important;
        margin-left: calc(50% - 50vw) !important;
    }
    .about-easehome-copy {
        padding-right: 5vw !important;
        padding-left: 5vw !important;
    }
    .about-easehome-image {
        padding-right: 5vw !important;
        padding-left: 5vw !important;
    }
    .dashboard-footer {
        width: 100vw !important;
        margin-left: calc(50% - 50vw) !important;
    }
}
@media (max-width: 600px) {
    .about-easehome {
        grid-template-columns: 1fr !important;
        margin-top: 20px !important;
    }
    .about-easehome-copy {
        padding: 34px 20px !important;
    }
    .about-easehome-image {
        min-height: 240px !important;
        padding: 18px !important;
    }
    .dashboard-footer {
        padding: 16px 16px 22px !important;
    }
}



/* ABOUT EASEHOME: increase section height to match the reference */
.about-easehome {
    min-height: 350px !important;
    align-items: stretch;
}
.about-easehome-copy {
    min-height: 350px !important;
}
.about-easehome-image {
    min-height: 350px !important;
}
.about-easehome-image img {
    height: 84% !important;
}
@media (max-width: 600px) {
    .about-easehome {
        min-height: 0 !important;
    }
    .about-easehome-copy {
        min-height: 260px !important;
    }
    .about-easehome-image {
        min-height: 280px !important;
    }
}


/* =========================================================
   PLAYFAIR DISPLAY TYPOGRAPHY
   Keeps Nunito for readable body text and uses Playfair
   Display for the dashboard's main headings and card titles.
========================================================= */
body,
button,
input,
select,
textarea {
    font-family: 'Nunito', sans-serif;
}

.welcome-section h1,
.dashboard-section-title h2,
.showcase-heading h2,
.section-heading,
.stat-card h5,
.calendar-top h5,
.empty-state h6,
.notification-header strong,
.about-easehome-copy h2,
.about-stamp,
.service-photo-caption h3 {
    font-family: 'Playfair Display', Georgia, 'Times New Roman', serif !important;
}

.welcome-section h1 {
    font-weight: 500 !important;
}

.dashboard-section-title h2,
.showcase-heading h2,
.section-heading,
.stat-card h5,
.calendar-top h5,
.empty-state h6,
.notification-header strong,
.about-easehome-copy h2,
.service-photo-caption h3 {
    font-weight: 600;
}

/* Keep the EaseHome wordmark in its original handwritten style. */
.nav-brand span {
    font-family: 'Caveat', cursive !important;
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
    background: #FFFCF8 !important;
    border-bottom: 1px solid #E3D5CC !important;
    box-shadow: none !important;
}
.admin-brand {
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    width: fit-content !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #4B2A24 !important;
    white-space: nowrap !important;
    text-decoration: none !important;
}
.admin-brand span {
    color: #4B2A24 !important;
    font-family: 'Caveat', cursive !important;
    font-size: 31px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
.admin-brand i { color: #4B2A24 !important; font-size: 19px !important; }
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
    color: #4B2A24 !important;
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
.admin-navlinks a.active { color: #49677F !important; }
.admin-navlinks a.active::after {
    content: "" !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: -8px !important;
    height: 2px !important;
    background: #A96F68 !important;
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
    background: transparent !important;
    color: #4B2A24 !important;
    font-size: 14px !important;
    text-decoration: none !important;
    box-shadow: none !important;
    transition: background .2s ease, color .2s ease !important;
}
.admin-navright > a:hover,
.admin-navright > .notification-wrapper > .top-icon:hover {
    background: #E7C9C5 !important;
    color: #4B2A24 !important;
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

</style>


<style id="provider-navigation-reference-match">
/* Navigation matched to the uploaded Provider Service Requests reference. */

/* Shared top navigation styling used by Dashboard and Quotations */
.topbar {
    position: sticky !important; top: 0 !important; z-index: 1050 !important;
    display: grid !important; grid-template-columns: 1fr auto 1fr !important;
    align-items: center !important; gap: 24px !important; width: 100% !important;
    min-height: 57px !important; padding: 7px 4.5% !important; margin: 0 !important;
    background: #FFFCF8 !important; border-bottom: 1px solid #E3D5CC !important;
    box-shadow: none !important;
}
.topbar .nav-brand {
    display: inline-flex !important; align-items: center !important; gap: 8px !important;
    width: fit-content !important; margin: 0 !important; padding: 0 !important;
    color: #4B2A24 !important; white-space: nowrap !important; text-decoration: none !important;
}
.topbar .nav-brand span {
    color: #4B2A24 !important; font-family: 'Caveat', cursive !important;
    font-size: 31px !important; font-weight: 700 !important; line-height: 1 !important;
}
.topbar .nav-brand i { color: #4B2A24 !important; font-size: 19px !important; }
.topbar .center-nav {
    display: flex !important; justify-content: center !important; align-items: center !important;
    gap: clamp(13px, 2vw, 27px) !important; white-space: nowrap !important;
}
.topbar .center-nav a {
    position: relative !important; padding: 0 !important; color: #4B2A24 !important;
    font-family: 'Nunito', sans-serif !important; font-size: 9px !important;
    font-weight: 900 !important; letter-spacing: .65px !important; line-height: 1.2 !important;
    text-transform: uppercase !important; text-decoration: none !important;
    transition: color .2s ease !important;
}
.topbar .center-nav a:hover, .topbar .center-nav a.active { color: #49677F !important; }
.topbar .center-nav a.active::after {
    content: '' !important; position: absolute !important; left: 0 !important; right: 0 !important;
    bottom: -8px !important; height: 2px !important; border-radius: 0 !important;
    background: #A96F68 !important;
}
.topbar .top-actions {
    display: flex !important; align-items: center !important; justify-content: flex-end !important;
    gap: 9px !important; margin: 0 !important; padding: 0 !important;
}
.topbar .top-actions .top-icon {
    position: relative !important; display: inline-flex !important; align-items: center !important;
    justify-content: center !important; width: 31px !important; height: 31px !important;
    min-width: 31px !important; padding: 0 !important; border: 0 !important;
    border-radius: 50% !important; background: #E7C9C5 !important; color: #4B2A24 !important;
    font-size: 14px !important; text-decoration: none !important; box-shadow: none !important;
    transition: .2s ease !important;
}
.topbar .top-actions .top-icon:hover { background: #C8D9E8 !important; color: #4B2A24 !important; }
.topbar .top-actions .top-icon i { font-size: 15px !important; }
.topbar .top-actions .notification-bell { position: relative !important; }
.topbar .top-actions .notification-bell > .badge {
    position: absolute !important; top: 0 !important; right: -3px !important; left: auto !important;
    transform: translate(0, -25%) !important; min-width: 17px !important; padding: 3px 5px !important;
    border: 0 !important; border-radius: 20px !important; background: #E83E52 !important;
    color: #fff !important; font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important; line-height: 1 !important;
}
.topbar .notification-dropdown {
    top: calc(100% + 9px) !important; right: 0 !important; width: 340px !important;
    max-width: calc(100vw - 24px) !important; padding: 0 !important; overflow: hidden !important;
    border: 1px solid #E3D5CC !important; border-radius: 3px !important;
    background: #FFFCF8 !important; box-shadow: 0 12px 30px rgba(75,42,36,.12) !important;
}
.topbar .notification-header, .topbar .notification-list, .topbar .notification-footer { background: #FFFCF8 !important; }
.topbar .notification-header { border-bottom: 1px solid #E3D5CC !important; }
.topbar .notification-footer { border-top: 1px solid #E3D5CC !important; }
.topbar .notification-header strong, .topbar .notification-item-title, .topbar .notification-item { color: #4B2A24 !important; }
.topbar .notification-item:hover, .topbar .notification-item.unread, .topbar .notification-item.unread:hover { background: #F8EEE9 !important; }
.topbar .notification-footer a { color: #49677F !important; }
@media (max-width: 1100px) {
    .topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .topbar .center-nav { gap: 13px !important; }
}
@media (max-width: 850px) {
    .topbar { display: flex !important; flex-wrap: wrap !important; justify-content: space-between !important; min-height: auto !important; padding: 11px 18px !important; gap: 12px !important; }
    .topbar .center-nav { order: 3 !important; width: 100% !important; justify-content: center !important; flex-wrap: wrap !important; gap: 12px 20px !important; padding: 5px 0 3px !important; }
    .topbar .top-actions { margin-left: auto !important; }
}
@media (max-width: 600px) {
    .topbar .center-nav { gap: 10px 14px !important; }
    .topbar .center-nav a { font-size: 9px !important; }
    .topbar .top-actions { gap: 4px !important; }
}



/* IMPORTANT DASHBOARD INFORMATION: clearer, slightly larger typography */
.dashboard-lower-grid > [class*="col-"] > .panel {
    padding: 25px 26px !important;
}
.dashboard-lower-grid .section-heading {
    font-size: 23px !important;
    line-height: 1.25 !important;
}
.dashboard-lower-grid .section-heading small {
    font-size: 12px !important;
    line-height: 1.5 !important;
}
.dashboard-lower-grid .view-all {
    font-size: 10.5px !important;
    font-weight: 800 !important;
}
.dashboard-lower-grid .table {
    font-size: 13px !important;
}
.dashboard-lower-grid .table thead th {
    padding: 14px 11px !important;
    font-size: 10px !important;
    letter-spacing: .75px !important;
}
.dashboard-lower-grid .table tbody td {
    padding: 15px 11px !important;
    line-height: 1.55 !important;
}
.dashboard-lower-grid .table .badge {
    padding: 7px 11px !important;
    font-size: 10px !important;
}
.dashboard-lower-grid .complaint-description {
    font-size: 13px !important;
}
@media (max-width: 600px) {
    .dashboard-lower-grid > [class*="col-"] > .panel {
        padding: 19px 16px !important;
    }
    .dashboard-lower-grid .section-heading {
        font-size: 21px !important;
    }
    .dashboard-lower-grid .table {
        font-size: 12px !important;
    }
}

</style>


<style id="dashboard-table-alignment-fix">
/* Keep dashboard table headings and cell values on a single clean line */
.dashboard-lower-grid .table-responsive {
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
.dashboard-lower-grid .table {
    width: 100%;
    min-width: 620px;
    table-layout: auto;
    margin-bottom: 0;
}
.dashboard-lower-grid .table thead th,
.dashboard-lower-grid .table tbody td {
    white-space: nowrap !important;
    vertical-align: middle !important;
}
.dashboard-lower-grid .table thead th {
    text-align: left;
}
.dashboard-lower-grid .table tbody td {
    overflow: hidden;
    text-overflow: ellipsis;
}
.dashboard-lower-grid .table .complaint-description {
    max-width: 310px;
    white-space: nowrap !important;
    overflow: hidden;
    text-overflow: ellipsis;
}
@media (max-width: 767px) {
    .dashboard-lower-grid .table {
        min-width: 650px;
    }
}
</style>


<style id="all-dashboard-activity-tables-layout">
.dashboard-lower-grid .table-responsive {
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
.dashboard-lower-grid .table {
    width: 100%;
    margin-bottom: 0;
    border-collapse: collapse;
    table-layout: fixed !important;
}
.dashboard-lower-grid .table thead th,
.dashboard-lower-grid .table tbody td {
    white-space: nowrap !important;
    vertical-align: middle !important;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* Recent Service Requests: five balanced columns */
.dashboard-requests-table { min-width: 650px; }
.dashboard-requests-table th:nth-child(1),
.dashboard-requests-table td:nth-child(1) { width: 16%; }
.dashboard-requests-table th:nth-child(2),
.dashboard-requests-table td:nth-child(2) { width: 30%; }
.dashboard-requests-table th:nth-child(3),
.dashboard-requests-table td:nth-child(3) { width: 20%; }
.dashboard-requests-table th:nth-child(4),
.dashboard-requests-table td:nth-child(4) { width: 12%; }
.dashboard-requests-table th:nth-child(5),
.dashboard-requests-table td:nth-child(5) { width: 22%; }

/* Upcoming Bookings: six evenly spaced, readable columns */
.dashboard-bookings-table { min-width: 700px; }
.dashboard-bookings-table th:nth-child(1),
.dashboard-bookings-table td:nth-child(1) { width: 12%; }
.dashboard-bookings-table th:nth-child(2),
.dashboard-bookings-table td:nth-child(2) { width: 27%; }
.dashboard-bookings-table th:nth-child(3),
.dashboard-bookings-table td:nth-child(3) { width: 17%; }
.dashboard-bookings-table th:nth-child(4),
.dashboard-bookings-table td:nth-child(4) { width: 16%; }
.dashboard-bookings-table th:nth-child(5),
.dashboard-bookings-table td:nth-child(5) { width: 14%; }
.dashboard-bookings-table th:nth-child(6),
.dashboard-bookings-table td:nth-child(6) { width: 14%; }

/* My Complaints: reserve the widest column for the description */
.dashboard-complaints-table { min-width: 650px; }
.dashboard-complaints-table th:nth-child(1),
.dashboard-complaints-table td:nth-child(1) { width: 16%; }
.dashboard-complaints-table th:nth-child(2),
.dashboard-complaints-table td:nth-child(2) { width: 16%; }
.dashboard-complaints-table th:nth-child(3),
.dashboard-complaints-table td:nth-child(3) { width: 48%; }
.dashboard-complaints-table th:nth-child(4),
.dashboard-complaints-table td:nth-child(4) { width: 20%; }

.dashboard-complaints-table .complaint-description {
    max-width: 0;
}
@media (max-width: 767px) {
    .dashboard-requests-table { min-width: 650px; }
    .dashboard-bookings-table { min-width: 700px; }
    .dashboard-complaints-table { min-width: 650px; }
}



/* Reuse the same Mark as Read / Read pills shown on My Requests */
.notification-mark-form { margin-top: 8px; }
.notification-mark-read {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 11px; border: 1px solid #d9dce5 !important;
    border-radius: 20px !important; background: transparent !important;
    color: #61758f !important; font-family: 'Nunito',sans-serif;
    font-size: 10px !important; font-weight: 800 !important;
    line-height: 1.4; box-shadow: none !important;
}
.notification-mark-read:hover, .notification-mark-read:focus {
    border-color: #8295ad !important; background: #e9edf3 !important; color: #344b66 !important;
}
.notification-read-badge {
    display: inline-flex !important; align-items: center; gap: 4px;
    width: fit-content; margin-top: 8px; padding: 5px 10px;
    border-radius: 20px; background: #e9edf3; color: #61758f !important;
    font-size: 10px !important; font-weight: 800;
}

/* Dashboard notification dropdown: match the My Requests reference layout */
.topbar .notification-wrapper { position: relative !important; z-index: 1100 !important; }
.topbar .notification-dropdown {
    display: none;
    flex-direction: column;
    width: 340px !important;
    max-width: calc(100vw - 28px) !important;
    max-height: min(520px, calc(100vh - 26px)) !important;
    padding: 0 !important;
    margin-top: 12px !important;
    overflow: hidden !important;
    border: 1px solid #d9dce5 !important;
    border-radius: 16px !important;
    background: #fffdf8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
    z-index: 1100 !important;
}
.topbar .notification-dropdown.show { display: flex !important; }
.topbar .notification-header {
    flex: 0 0 auto;
    display: flex !important;
    justify-content: space-between;
    align-items: center;
    padding: 15px 17px 12px !important;
    border-bottom: 1px solid #e4e6ec !important;
    background: #f7f8fb !important;
    color: #4e3629 !important;
}
.topbar .notification-header strong { color: #4e3629 !important; font: 900 13px 'Nunito',sans-serif !important; }
.topbar .notification-header .badge { padding: 0 !important; background: transparent !important; color: #71839b !important; font: 900 10px 'Nunito',sans-serif !important; }
.topbar .notification-list {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto !important;
    background: #fffdf8 !important;
    scrollbar-width: thin;
    scrollbar-color: #929292 transparent;
}
.topbar .notification-item {
    display: flex !important;
    align-items: flex-start !important;
    gap: 10px !important;
    padding: 12px 15px !important;
    border-bottom: 1px solid #e9eaf0 !important;
    background: #fffdf8 !important;
    color: #4e3629 !important;
    overflow-wrap: anywhere;
}
.topbar .notification-item.unread,
.topbar .notification-item.unread:hover { background: #f1f4f8 !important; }
.topbar .notification-item-copy { display: flex; flex: 1 1 auto; min-width: 0; flex-direction: column; gap: 3px; }
.topbar .notification-item-icon {
    display: flex; align-items: center; justify-content: center;
    flex: 0 0 38px; width: 38px; height: 38px; margin-top: 1px;
    border-radius: 50%; background: #e5e9f0; color: #61758f; font-size: 17px;
}
.topbar .notification-item-copy strong { display: block; margin: 0 0 2px !important; color: #4e3629 !important; font: 900 11px 'Nunito',sans-serif !important; }
.topbar .notification-item-copy p { margin: 0 !important; color: #786b64 !important; font: 400 10px/1.45 'Nunito',sans-serif !important; }
.topbar .notification-item-copy small { color: #8995a6 !important; font: 400 9px 'Nunito',sans-serif !important; }
.topbar .notification-unread-dot { flex: 0 0 8px; width: 8px; height: 8px; margin: 6px 0 0 2px; border-radius: 50%; background: #8295ad; }
.topbar .notification-footer {
    flex: 0 0 auto;
    padding: 12px !important;
    border-top: 1px solid #e4e6ec !important;
    background: #e9edf3 !important;
    text-align: center;
}
.topbar .notification-footer a { color: #4e3629 !important; font: 900 10px 'Nunito',sans-serif !important; text-decoration: none; }
.topbar .notification-footer a:hover { color: #344b66 !important; }
.topbar .notification-empty { display:flex; flex-direction:column; align-items:center; gap:7px; padding:25px 15px; color:#786b64; font:11px 'Nunito',sans-serif; }
.topbar .notification-empty i { color:#71839b; font-size:21px; }
@media (max-width: 480px) {
    .topbar .notification-dropdown {
        position: fixed !important;
        top: 13px !important;
        right: 16px !important;
        left: auto !important;
        width: calc(100vw - 32px) !important;
        max-width: none !important;
        max-height: calc(100vh - 26px) !important;
        margin: 0 !important;
        transform: none !important;
    }
    .topbar .notification-list { max-height: calc(100vh - 112px); }
}



/* Notification dropdown copied from the My Requests reference */
.topbar .notification-dropdown-wrapper{position:relative;z-index:1100}
.topbar .notification-toggle{cursor:pointer}
.topbar .notification-menu{width:340px;max-width:calc(100vw - 28px);padding:0;margin-top:12px!important;border:1px solid #d9dce5;border-radius:14px;background:#fffdf8;box-shadow:0 14px 36px rgba(78,54,41,.16);overflow:hidden;z-index:1100}
.topbar .notification-menu-heading{display:flex;justify-content:space-between;align-items:center;padding:15px 17px 12px;color:#4e3629;font:900 13px 'Nunito',sans-serif;border-bottom:1px solid #e4e6ec;background:#f7f8fb}
.topbar .notification-menu-heading small{color:#71839b;font-size:10px}
.topbar .notification-menu-list{max-height:330px;overflow-y:auto;background:#fffdf8}
.topbar .notification-menu-item{display:flex;align-items:flex-start;gap:10px;padding:12px 15px;color:#4e3629;text-decoration:none;border-bottom:1px solid #e9eaf0;white-space:normal}
.topbar .notification-menu-item:hover,.topbar .notification-menu-item.unread{background:#f1f4f8;color:#4e3629}
.topbar .notification-menu-icon{display:flex;align-items:center;justify-content:center;flex:0 0 38px;width:38px;height:38px;border-radius:50%;background:#e5e9f0;color:#61758f;font-size:17px}
.topbar .notification-menu-copy{display:flex;flex:1;min-width:0;flex-direction:column;gap:3px}
.topbar .notification-menu-copy strong{font-size:11px;font-weight:900;color:#4e3629}
.topbar .notification-menu-copy span{color:#786b64;font-size:10px;line-height:1.45;overflow-wrap:anywhere}
.topbar .notification-menu-copy small{color:#8995a6;font-size:9px}
.topbar .notification-unread-dot{width:7px;height:7px;flex:0 0 7px;margin-top:5px;border-radius:50%;background:#8295ad}
.topbar .notification-empty{display:flex;flex-direction:column;align-items:center;gap:7px;padding:25px 15px;color:#786b64;font:11px 'Nunito',sans-serif}
.topbar .notification-empty i{color:#71839b;font-size:21px}
.topbar .notification-view-all{display:flex;justify-content:center;align-items:center;gap:7px;padding:12px;color:#4e3629;background:#e9edf3;font:800 10px 'Nunito',sans-serif;text-decoration:none}
.topbar .notification-view-all:hover{color:#344b66;background:#dce3ed}
.topbar .notification-mark-form{margin-top:8px}
.topbar .notification-mark-read{display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border:1px solid #d9dce5!important;border-radius:20px!important;background:transparent!important;color:#61758f!important;font-family:'Nunito',sans-serif;font-size:10px!important;font-weight:800!important;line-height:1.4;box-shadow:none!important}
.topbar .notification-mark-read:hover,.topbar .notification-mark-read:focus{border-color:#8295ad!important;background:#e9edf3!important;color:#344b66!important}
.topbar .notification-read-badge{display:inline-flex!important;align-items:center;gap:4px;width:fit-content;margin-top:8px;padding:5px 10px;border-radius:20px;background:#e9edf3;color:#61758f!important;font-size:10px!important;font-weight:800}
@media(max-width:480px){.topbar .notification-menu{position:fixed!important;top:62px!important;right:12px!important;left:auto!important;transform:none!important}}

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

<div class="dashboard-layout">

    <!-- CENTRED TOP NAVIGATION -->
    <header class="topbar">

        <a href="dashboard.php" class="nav-brand">
            <i class="bi bi-house-heart-fill"></i>
            <span>EaseHome</span>
        </a>

        <nav class="center-nav" aria-label="Customer navigation">
            <a href="dashboard.php" class="active">Dashboard</a>
            <a href="my_requests.php">My Requests</a>
            <a href="view_quotations.php">Quotations</a>
            <a href="my_bookings.php">My Bookings</a>
            <a href="submit_complaint.php">Complaints</a>
        </nav>

            <div class="top-actions">

                
<!-- NOTIFICATIONS -->
<div class="dropdown notification-dropdown-wrapper">

    <!-- NOTIFICATION BELL -->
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

                <?php
                echo $unread_notifications > 99
                    ? "99+"
                    : $unread_notifications;
                ?>

            </span>

        <?php endif; ?>

    </button>


    <!-- DROPDOWN CONTENT -->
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

                <a
                    href="my_profile.php"
                    class="top-icon"
                    title="My Profile"
                >
                    <i class="bi bi-person"></i>
                </a>

                <a
                    href="../logout.php"
                    class="top-icon"
                    title="Log Out"
                >
                    <i class="bi bi-box-arrow-right"></i>
                </a>

            </div>
    </header>

    <main class="main-content">

        <section class="welcome-section">
            <div class="welcome-copy">
                <span class="welcome-eyebrow"><i class="bi bi-house-heart-fill"></i> YOUR HOME, WELL CARED FOR</span>
                <h1>
                    <?php echo $greeting; ?>,
                    <?php echo htmlspecialchars($full_name); ?>!
                </h1>
                <p>
                    Welcome to EaseHome. Manage your home maintenance
                    requests, bookings and service providers all in one place.
                </p>
            </div>
            <div class="welcome-photo" aria-label="Professional painter refreshing a living room wall">
                <img src="../assets/images/easehome-dashboard-painting.png" alt="Professional painter applying sage-green paint to a living room wall">
            </div>
        </section>

        <div class="dashboard-ribbon" aria-label="EaseHome service categories">
            <span>Repairs &amp; Maintenance</span>
            <span>Cleaning</span>
            <span>Plumbing</span>
            <span>Electrical</span>
            <span>Home Improvement</span>
        </div>

        <div class="dashboard-section-title">
            <div>
                <h2>Your Home, In Good Hands</h2>
                <p>A little overview of your home care activity.</p>
            </div>
            <a href="create_request.php" class="btn btn-dark btn-sm">
                <i class="bi bi-plus-lg me-1"></i> New Request
            </a>
        </div>

        <?php if (isset($_GET["request"]) && $_GET["request"] === "success"): ?>

            <div class="alert alert-success alert-dismissible fade show">
                <i class="bi bi-check-circle-fill me-2"></i>
                Your service request has been submitted successfully!

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                ></button>
            </div>

        <?php endif; ?>

        <div class="row g-3">

            <!-- LEFT DASHBOARD COLUMN -->
            <div class="col-xl-8 col-lg-8">

                <!-- STATISTICS -->
                <div class="stats-grid">

                    <a
                        href="my_requests.php"
                        class="stat-card stat-yellow text-dark"
                    >
                        <h5>My Requests</h5>

                        <div class="big-number">
                            <?php echo $total_requests; ?>
                        </div>

                        <div class="stat-description">
                            Total service requests
                        </div>

                        <i class="bi bi-tools stat-icon"></i>
                    </a>

                    <a
                        href="my_bookings.php"
                        class="stat-card stat-pink text-dark"
                    >
                        <h5>Active Bookings</h5>

                        <div class="stat-row">

                            <div class="stat-mini">
                                <strong><?php echo $active_bookings; ?></strong>
                                <span>ACTIVE</span>
                            </div>

                            <div class="stat-mini">
                                <strong><?php echo $completed_services; ?></strong>
                                <span>COMPLETED</span>
                            </div>

                        </div>

                        <div class="stat-description">
                            Your service progress
                        </div>

                        <i class="bi bi-calendar-check stat-icon"></i>
                    </a>

                    <a
                        href="my_requests.php"
                        class="stat-card stat-green text-dark"
                    >
                        <h5>Pending Quotations</h5>

                        <div class="big-number">
                            <?php echo $pending_quotations; ?>
                        </div>

                        <div class="stat-description">
                            Quotations waiting for your response
                        </div>

                        <i class="bi bi-file-earmark-text stat-icon"></i>
                    </a>

                    <a
                        href="my_bookings.php"
                        class="stat-card stat-blue text-dark"
                    >
                        <h5>Completed Services</h5>

                        <div class="big-number">
                            <?php echo $completed_services; ?>
                        </div>

                        <div class="stat-description">
                            Successfully completed services
                        </div>

                        <i class="bi bi-house-check stat-icon"></i>
                    </a>

                </div>


                <!-- HOME SERVICE COLLECTION -->
                <section class="service-showcase">
                    <div class="showcase-heading">
                        <div>
                            <span class="showcase-kicker">A LITTLE HELP FOR EVERY CORNER</span>
                            <h2>Explore Home Services</h2>
                            <p>Find the right care for every part of your home.</p>
                        </div>
                        <a href="create_request.php" class="showcase-link">
                            Explore services <i class="bi bi-arrow-up-right"></i>
                        </a>
                    </div>

                    <div class="service-photo-grid">
                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-repair.png"
                                     alt="Repair & Installation home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Repair & Installation</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-plumbing.png"
                                     alt="Plumbing home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Plumbing</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-electrical.png"
                                     alt="Electrical home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Electrical</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-painting.png"
                                     alt="Painting home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Painting</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-air-conditioning.png"
                                     alt="Air Conditioning home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Air Conditioning</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-cleaning.png"
                                     alt="Home Cleaning home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Home Cleaning</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-gardening.png"
                                     alt="Gardening & Landscaping home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Gardening & Landscaping</h3>
                            </div>
                        </a>

                        <a href="create_request.php" class="service-photo-card">
                            <div class="service-photo">
                                <img src="../assets/images/service-pest-control.png"
                                     alt="Pest Control home service"
                                     loading="lazy">
                            </div>
                            <div class="service-photo-caption">
                                <h3>Pest Control</h3>
                            </div>
                        </a>
                    </div>
                </section>

            </div>
        </div>

        <!-- LOWER DASHBOARD: ACTIVITY ON THE LEFT, PLANNER ON THE RIGHT -->
        <div class="row g-3 dashboard-lower-grid">
            <div class="col-xl-8 col-lg-8">

                <!-- RECENT SERVICE REQUESTS -->
                <div class="panel">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <h5 class="section-heading mb-0">
                            Recent Service Requests
                            <small>Your latest maintenance requests.</small>
                        </h5>

                        <a href="my_requests.php" class="view-all">
                            View all <i class="bi bi-arrow-right"></i>
                        </a>

                    </div>

                    <?php if ($recent_requests->num_rows > 0): ?>

                        <div class="table-responsive">

                            <table class="table dashboard-requests-table">

                                <thead>
                                    <tr>
                                        <th>Request</th>
                                        <th>Service</th>
                                        <th>Date</th>
                                        <th>Quotes</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php while ($request = $recent_requests->fetch_assoc()): ?>

                                        <tr>

                                            <td>
                                                <strong>
                                                    #SR<?php echo str_pad((string) (int) $request["request_id"], 4, "0", STR_PAD_LEFT); ?>
                                                </strong>
                                            </td>

                                            <td>
                                                <?php echo htmlspecialchars($request["category_name"] ?? "N/A"); ?>
                                            </td>

                                            <td>
                                                <?php
                                                echo !empty($request["preferred_date"])
                                                    ? date("d M Y", strtotime($request["preferred_date"]))
                                                    : "Not specified";
                                                ?>
                                            </td>

                                            <td>
                                                <?php echo (int)$request["quotation_count"]; ?>
                                            </td>

                                            <td>

                                                <?php if ($request["status"] === "pending"): ?>

                                                    <span class="badge bg-warning text-dark">
                                                        Pending
                                                    </span>

                                                <?php elseif ($request["status"] === "accepted"): ?>

                                                    <span class="badge bg-success">
                                                        Accepted
                                                    </span>

                                                <?php elseif ($request["status"] === "completed"): ?>

                                                    <span class="badge bg-primary">
                                                        Completed
                                                    </span>

                                                <?php else: ?>

                                                    <span class="badge bg-secondary">
                                                        <?php echo htmlspecialchars($request["status"]); ?>
                                                    </span>

                                                <?php endif; ?>

                                            </td>

                                        </tr>

                                    <?php endwhile; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php else: ?>

                        <div class="empty-state">
                            <i class="bi bi-clipboard-x"></i>
                            <h6>No Service Requests Yet</h6>
                            <p>Create your first home maintenance request.</p>

                            <a
                                href="create_request.php"
                                class="btn btn-dark btn-sm"
                            >
                                <i class="bi bi-plus-circle"></i>
                                Create Request
                            </a>
                        </div>

                    <?php endif; ?>

                </div>

                <!-- UPCOMING BOOKINGS -->
                <div class="panel">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <h5 class="section-heading mb-0">
                            Upcoming Bookings
                            <small>Your confirmed and ongoing services.</small>
                        </h5>

                        <a href="my_bookings.php" class="view-all">
                            View all <i class="bi bi-arrow-right"></i>
                        </a>

                    </div>

                    <?php if ($upcoming_bookings->num_rows > 0): ?>

                        <div class="table-responsive">

                            <table class="table dashboard-bookings-table">

                                <thead>
                                    <tr>
                                        <th>Booking</th>
                                        <th>Service</th>
                                        <th>Provider</th>
                                        <th>Date</th>
                                        <th>Amount</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php while ($booking = $upcoming_bookings->fetch_assoc()): ?>

                                        <tr>

                                            <td>
                                                <strong>
                                                    #SR<?php echo str_pad((string)(int)$booking["booking_id"], 4, "0", STR_PAD_LEFT); ?>
                                                </strong>
                                            </td>

                                            <td>
                                                <?php echo htmlspecialchars($booking["category_name"] ?? "N/A"); ?>
                                            </td>

                                            <td>
                                                <?php echo htmlspecialchars($booking["provider_name"]); ?>
                                            </td>

                                            <td>
                                                <?php
                                                echo !empty($booking["booking_date"])
                                                    ? date("d M Y", strtotime($booking["booking_date"]))
                                                    : "Not specified";
                                                ?>
                                            </td>

                                            <td>
                                                RM <?php echo number_format((float)$booking["amount"], 2); ?>
                                            </td>

                                            <td>

                                                <?php if ($booking["status"] === "confirmed"): ?>

                                                    <span class="badge bg-primary">
                                                        Confirmed
                                                    </span>

                                                <?php elseif ($booking["status"] === "in_progress"): ?>

                                                    <span class="badge bg-warning text-dark">
                                                        In Progress
                                                    </span>

                                                <?php endif; ?>

                                            </td>

                                        </tr>

                                    <?php endwhile; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php else: ?>

                        <div class="empty-state">
                            <i class="bi bi-calendar-x"></i>
                            <h6>No Active Bookings</h6>
                            <p>Your confirmed and ongoing bookings will appear here.</p>

                            <a
                                href="my_requests.php"
                                class="btn btn-outline-dark btn-sm"
                            >
                                View My Requests
                            </a>
                        </div>

                    <?php endif; ?>

                </div>

                <!-- MY COMPLAINTS -->
                <div class="panel">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <h5 class="section-heading mb-0">
                            My Complaints
                            <small>Track your submitted complaints.</small>
                        </h5>

                        <a href="submit_complaint.php" class="view-all">
                            New complaint <i class="bi bi-plus"></i>
                        </a>

                    </div>

                    <?php if ($complaints->num_rows > 0): ?>

                        <div class="table-responsive">

                            <table class="table dashboard-complaints-table">

                                <thead>
                                    <tr>
                                        <th>Complaint</th>
                                        <th>Booking</th>
                                        <th>Description</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php while ($complaint = $complaints->fetch_assoc()): ?>

                                        <tr>

                                            <td>
                                                <strong>#SR<?php echo str_pad((string)(int)$complaint["complaint_id"], 4, "0", STR_PAD_LEFT); ?></strong>
                                            </td>

                                            <td>
                                                #SR<?php echo str_pad((string)(int)$complaint["booking_id"], 4, "0", STR_PAD_LEFT); ?>
                                            </td>

                                            <td class="complaint-description">
                                                <?php
                                                $description = $complaint["description"];

                                                echo htmlspecialchars(
                                                    strlen($description) > 70
                                                        ? substr($description, 0, 70) . "..."
                                                        : $description
                                                );
                                                ?>
                                            </td>

                                            <td>

                                                <?php if ($complaint["status"] === "pending"): ?>

                                                    <span class="badge bg-warning text-dark">
                                                        Pending
                                                    </span>

                                                <?php elseif ($complaint["status"] === "in_progress"): ?>

                                                    <span class="badge bg-primary">
                                                        In Progress
                                                    </span>

                                                <?php elseif ($complaint["status"] === "resolved"): ?>

                                                    <span class="badge bg-success">
                                                        Resolved
                                                    </span>

                                                <?php else: ?>

                                                    <span class="badge bg-secondary">
                                                        <?php echo htmlspecialchars($complaint["status"]); ?>
                                                    </span>

                                                <?php endif; ?>

                                            </td>

                                        </tr>

                                    <?php endwhile; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php else: ?>

                        <div class="empty-state">
                            <i class="bi bi-chat-square-dots"></i>
                            <h6>No Complaints Yet</h6>
                            <p>You haven't submitted any complaints.</p>

                            <a
                                href="submit_complaint.php"
                                class="btn btn-outline-dark btn-sm"
                            >
                                Submit Complaint
                            </a>
                        </div>

                    <?php endif; ?>

                </div>

            </div>

            <!-- RIGHT SIDEBAR -->
            <div class="col-xl-4 col-lg-4">

                <aside class="right-panel">

                    <!-- INTERACTIVE CALENDAR -->
                    <div class="panel calendar-card" id="calendar">

                        <div class="calendar-top">

                            <h5>Calendar</h5>

                            <div class="calendar-month-controls">

                                <a
                                    href="?month=<?php echo htmlspecialchars($previous_month); ?>#calendar"
                                    class="calendar-nav"
                                    aria-label="Previous month"
                                    <?php echo !$can_go_previous ? 'style="pointer-events:none;opacity:.3;"' : ''; ?>
                                >
                                    <i class="bi bi-chevron-left"></i>
                                </a>

                                <span>
                                    <?php echo htmlspecialchars($month_name); ?>
                                </span>

                                <a
                                    href="?month=<?php echo htmlspecialchars($next_month); ?>#calendar"
                                    class="calendar-nav"
                                    aria-label="Next month"
                                >
                                    <i class="bi bi-chevron-right"></i>
                                </a>

                            </div>

                        </div>

                        <div class="calendar-grid">

                            <div class="calendar-day">MON</div>
                            <div class="calendar-day">TUE</div>
                            <div class="calendar-day">WED</div>
                            <div class="calendar-day">THU</div>
                            <div class="calendar-day">FRI</div>
                            <div class="calendar-day">SAT</div>
                            <div class="calendar-day">SUN</div>

                            <?php for ($i = 1; $i < $first_day; $i++): ?>
                                <div class="empty">0</div>
                            <?php endfor; ?>

                            <?php for ($day = 1; $day <= $days_in_month; $day++): ?>

                                <?php
                                $calendar_date = $month_start->format("Y-m") . "-" .
                                    str_pad((string)$day, 2, "0", STR_PAD_LEFT);

                                $is_today = $calendar_date === $today_string;
                                $is_past = $calendar_date < $today_string;

                                $date_classes = "calendar-date";

                                if ($is_today) {
                                    $date_classes .= " today";
                                }

                                $date_classes .= $is_past
                                    ? " past"
                                    : " available";
                                ?>

                                <?php if ($is_past): ?>

                                    <div class="<?php echo $date_classes; ?>">
                                        <?php echo $day; ?>
                                    </div>

                                <?php else: ?>

                                    <a
                                        href="create_request.php?date=<?php echo htmlspecialchars($calendar_date); ?>"
                                        class="<?php echo $date_classes; ?>"
                                        title="Create service request for <?php echo htmlspecialchars($calendar_date); ?>"
                                    >
                                        <?php echo $day; ?>
                                    </a>

                                <?php endif; ?>

                            <?php endfor; ?>

                        </div>

                        <div class="calendar-hint">
                            <i class="bi bi-hand-index-thumb me-1"></i>
                            Select a date to schedule a service request.
                        </div>

                    </div>

                    <!-- BOOKING TIMELINE -->
                    <div class="panel">

                        <div class="d-flex justify-content-between align-items-center mb-2">

                            <h5 class="section-heading mb-0">
                                Service Timeline
                                <small>Your upcoming appointments.</small>
                            </h5>

                            <i class="bi bi-clock-history"></i>

                        </div>

                        <?php
                        $timeline_stmt = $conn->prepare("
                            SELECT
                                b.booking_id,
                                b.booking_date,
                                b.status,
                                sc.category_name,
                                u.full_name AS provider_name
                            FROM bookings b
                            INNER JOIN quotations q
                                ON b.quotation_id = q.quotation_id
                            INNER JOIN service_requests sr
                                ON q.request_id = sr.request_id
                            LEFT JOIN service_categories sc
                                ON sr.category_id = sc.category_id
                            INNER JOIN provider p
                                ON q.provider_id = p.provider_id
                            INNER JOIN user u
                                ON p.user_id = u.user_id
                            WHERE b.customer_id = ?
                            AND b.status IN ('confirmed', 'in_progress')
                            ORDER BY b.booking_date ASC
                            LIMIT 5
                        ");

                        $timeline_stmt->bind_param("i", $customer_id);
                        $timeline_stmt->execute();
                        $timeline_bookings = $timeline_stmt->get_result();
                        ?>

                        <?php if ($timeline_bookings->num_rows > 0): ?>

                            <?php while ($timeline = $timeline_bookings->fetch_assoc()): ?>

                                <div class="timeline-item">

                                    <div class="timeline-time">
                                        <?php
                                        echo !empty($timeline["booking_date"])
                                            ? date("d M", strtotime($timeline["booking_date"]))
                                            : "TBC";
                                        ?>
                                    </div>

                                    <div class="timeline-icon">
                                        <i class="bi bi-house-gear"></i>
                                    </div>

                                    <div class="timeline-details">

                                        <strong>
                                            <?php echo htmlspecialchars($timeline["category_name"] ?? "Home Service"); ?>
                                        </strong>

                                        <span>
                                            Provider:
                                            <?php echo htmlspecialchars($timeline["provider_name"]); ?>
                                        </span>

                                        <span>
                                            Booking #SR<?php echo str_pad((string)(int)$timeline["booking_id"], 4, "0", STR_PAD_LEFT); ?>
                                            ·
                                            <?php echo ucfirst(str_replace("_", " ", $timeline["status"])); ?>
                                        </span>

                                    </div>

                                </div>

                            <?php endwhile; ?>

                        <?php else: ?>

                            <div class="empty-state">
                                <i class="bi bi-calendar2-week"></i>
                                <h6>No Upcoming Services</h6>
                                <p>Your upcoming bookings will appear here.</p>
                            </div>

                        <?php endif; ?>

                        <?php $timeline_stmt->close(); ?>

                        <a
                            href="my_bookings.php"
                            class="btn btn-dark btn-sm w-100 mt-3"
                            style="border-radius:20px;"
                        >
                            View All Bookings
                        </a>

                    </div>

                    <!-- HELPFUL REMINDER -->
                    <div
                        class="panel"
                        style="background:#C1BC77; border:none;"
                    >

                        <div class="d-flex align-items-center gap-2 mb-2">

                            <i
                                class="bi bi-lightbulb-fill"
                                style="font-size:20px; color:#6B403B;"
                            ></i>

                            <strong style="font-size:13px;">
                                Home Care Reminder
                            </strong>

                        </div>

                        <p
                            class="mb-0"
                            style="font-size:12px; line-height:2.1; color:#6B403B;"
                        >
                            Keep your home in good condition by
                            scheduling regular maintenance and
                            addressing small repairs early.
                        </p>

                    </div>

                </aside>

            </div>

        </div>


        <!-- ABOUT EASEHOME FEATURE -->
        <section class="about-easehome">
            <div class="about-easehome-copy">
                <span class="showcase-kicker">A HOME THAT FEELS LIKE HOME</span>
                <h2>Home care, made a little easier.</h2>
                <p>
                    EaseHome brings your home maintenance journey together in one place.
                    Create a service request, compare provider quotations, manage bookings
                    and keep track of every appointment without the hassle.
                </p>
                <a href="create_request.php" class="about-cta">Request a service <i class="bi bi-arrow-right"></i></a>
            </div>
            <div class="about-easehome-image">
                <img src="../assets/images/easehome-dashboard-painting.png"
                     alt="Home maintenance and improvement service">
                <span class="about-stamp"><i class="bi bi-house-heart"></i><br>CARE FOR<br>YOUR HOME</span>
            </div>
        </section>

                <div class="dashboard-footer">
            EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
        </div>

    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$notification_stmt->close();
$complaint_stmt->close();
$request_stmt->close();
$booking_stmt->close();

$conn->close();
?>