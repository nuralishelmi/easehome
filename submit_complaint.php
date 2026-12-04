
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

$message = "";
$message_type = "danger";

// GET CUSTOMER ID
$customer_stmt = $conn->prepare(
    "SELECT customer_id
     FROM customer
     WHERE user_id = ?"
);

$customer_stmt->bind_param("i", $user_id);
$customer_stmt->execute();

$customer = $customer_stmt->get_result()->fetch_assoc();
$customer_stmt->close();

if (!$customer) {
    die("Customer profile not found.");
}

$customer_id = (int)$customer["customer_id"];

// CSRF PROTECTION FOR NOTIFICATION ACTIONS
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// HANDLE NOTIFICATION MARK-AS-READ ACTION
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

    header("Location: submit_complaint.php");
    exit();
}

// HANDLE COMPLAINT SUBMISSION
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $booking_id = (int)($_POST["booking_id"] ?? 0);
    $description = trim($_POST["description"] ?? "");

    if ($booking_id <= 0 || $description === "") {

        $message = "Please select a booking and describe your complaint.";

    } elseif (strlen($description) > 5000) {

        $message = "Your complaint must not exceed 5000 characters.";

    } else {

        // VERIFY BOOKING BELONGS TO CUSTOMER
        $booking_stmt = $conn->prepare(
            "SELECT booking_id
             FROM bookings
             WHERE booking_id = ?
             AND customer_id = ?
             AND status = 'confirmed'"
        );

        $booking_stmt->bind_param(
            "ii",
            $booking_id,
            $customer_id
        );

        $booking_stmt->execute();

        $booking = $booking_stmt->get_result()->fetch_assoc();
        $booking_stmt->close();

        if (!$booking) {

            $message = "Invalid booking. Please select one of your confirmed bookings.";

        } else {

            // INSERT COMPLAINT
            $insert = $conn->prepare(
                "INSERT INTO complaint
                 (customer_id, booking_id, description, status)
                 VALUES (?, ?, ?, 'pending')"
            );

            $insert->bind_param(
                "iis",
                $customer_id,
                $booking_id,
                $description
            );

            if ($insert->execute()) {

                $insert->close();

                header("Location: submit_complaint.php?success=1");
                exit();

            } else {

                $message = "Unable to submit your complaint. Please try again.";
                $insert->close();

            }
        }
    }
}

// GET CUSTOMER'S CONFIRMED BOOKINGS
$booking_sql = "
    SELECT
        b.booking_id,
        sr.request_id,
        b.booking_date,
        sc.category_name
    FROM bookings b
    INNER JOIN quotations q
        ON b.quotation_id = q.quotation_id
    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id
    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id
    WHERE b.customer_id = ?
    AND b.status = 'confirmed'
    ORDER BY b.booking_date DESC
";

$booking_stmt = $conn->prepare($booking_sql);
$booking_stmt->bind_param("i", $customer_id);
$booking_stmt->execute();

$bookings = $booking_stmt->get_result();

// GET LATEST FIVE NOTIFICATIONS FOR THE NAVIGATION DROPDOWN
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

// SUCCESS MESSAGE
$success = isset($_GET["success"]) && $_GET["success"] === "1";

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Submit Complaint | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

<style>

:root {
    --cream: #FFF8EB;
    --paper: #FFFDF8;
    --burgundy: #55201D;
    --ink: #542B27;
    --muted: #8B7068;
    --pink: #E9C7C5;
    --dusty: #BD8589;
    --butter: #E9DDAF;
    --sage: #8D9366;
    --blue: #D9DCE5;
    --line: #EADFCF;
}
* { box-sizing: border-box; }
html, body { margin:0; min-height:100%; }
body {
    background: var(--cream);
    color: var(--ink);
    font-family: 'Nunito', sans-serif;
}
a { text-decoration:none; }

/* =====================================
   NAVIGATION - MATCH DASHBOARD.PHP
===================================== */
.topbar {
    position: sticky;
    top: 0;
    z-index: 1050;
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: center;
    gap: 24px;
    width: 100%;
    min-height: 72px;
    padding: 8px 4.3%;
    margin: 0;
    background: #FFF8EB;
    border-bottom: 1px solid rgba(85,32,29,.16);
    box-shadow: none;
}
.nav-brand {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    width: fit-content;
    margin: 0;
    color: var(--burgundy);
    font-family: 'Caveat', cursive;
    font-size: 35px;
    font-weight: 700;
    line-height: 1;
    white-space: nowrap;
}
.nav-brand i { font-size: 22px; color: var(--burgundy); }
.center-nav {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: clamp(20px, 2.1vw, 34px);
    white-space: nowrap;
}
.center-nav a {
    position: relative;
    display: inline-flex;
    align-items: center;
    padding: 10px 0;
    color: var(--burgundy);
    font-size: 11px;
    font-weight: 900;
    letter-spacing: .55px;
    line-height: 1;
    text-transform: uppercase;
    transition: color .2s ease;
}
.center-nav a:hover { color: var(--sage); }
.center-nav a.active { color: var(--burgundy); }
.center-nav a.active::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: -9px;
    height: 2px;
    background: var(--dusty);
}
.top-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 18px;
    margin: 0;
    padding: 0;
}
.top-icon {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 30px;
    min-width: 24px;
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
    color: var(--burgundy);
    font-size: 15px;
    transition: color .2s ease;
}
.top-icon:hover { background: transparent; color: #A45C55; }
.top-icon .badge {
    position: absolute;
    top: -8px;
    right: -8px;
    min-width: 19px;
    height: 19px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 4px;
    border: 2px solid #FFF8EB;
    border-radius: 50%;
    background: #E63946;
    color: #fff;
    font-size: 10px;
    font-weight: 900;
}

/* Page layout */
.page-container {
    width:min(1050px, 91%);
    margin:0 auto;
    padding:30px 0 22px;
}
/* Compact editorial page introduction */
.page-heading {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
    overflow: hidden;
    margin-bottom: 22px;
    padding: 24px 28px;
    background: var(--paper);
    border: 1px solid var(--line);
    border-left: 5px solid var(--sage);
}
.page-heading::after {
    content: '';
    position: absolute;
    width: 150px;
    height: 150px;
    right: 70px;
    top: -85px;
    border: 1px solid rgba(141,147,102,.22);
    border-radius: 50%;
    pointer-events: none;
}
.heading-copy { position: relative; z-index: 1; max-width: 720px; }
.heading-kicker {
    display: flex;
    align-items: center;
    gap: 9px;
    margin-bottom: 8px;
    color: var(--sage);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}
.heading-kicker i { color: var(--dusty); font-size: 13px; }
.page-heading h1 {
    margin: 0;
    color: var(--burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: clamp(29px, 3.5vw, 39px);
    font-weight: 500;
    line-height: 1.12;
}
.page-heading p {
    max-width: 650px;
    margin: 8px 0 0;
    color: var(--muted);
    font-size: 12px;
    line-height: 1.7;
}
.heading-art {
    position: relative;
    z-index: 1;
    display: grid;
    place-items: center;
    flex: 0 0 76px;
    width: 76px;
    height: 76px;
    border: 1px solid rgba(189,133,137,.5);
    border-radius: 50%;
    background: var(--pink);
    color: var(--burgundy);
    font-size: 29px;
}

/* Alerts */
.custom-alert {
    border:0; border-radius:0; padding:13px 16px;
    font-size:12px; font-weight:700; margin:0 0 18px;
}
.alert-success { background:#E1E8D5; color:#53633B; }
.alert-danger { background:#F2D9D6; color:#984E4B; }

/* Complaint form panel */
.complaint-card {
    position:relative; background:var(--paper);
    border:1px solid var(--line); border-radius:0;
    padding:27px 30px 25px;
    box-shadow:0 7px 22px rgba(85,32,29,.045);
}
.card-heading {
    display:flex; align-items:center; gap:13px;
    padding-bottom:17px; margin-bottom:22px;
    border-bottom:1px solid var(--line);
}
.heading-icon {
    display:grid; place-items:center; flex:0 0 44px;
    width:44px; height:44px; border-radius:50%;
    background:var(--pink); color:var(--burgundy); font-size:19px;
}
.card-heading h4 {
    margin:0 0 3px; color:var(--burgundy);
    font-family:Georgia, 'Times New Roman', serif;
    font-size:21px; font-weight:500;
}
.card-heading p { margin:0; color:var(--muted); font-size:11px; }

/* Form controls */
.form-label {
    margin-bottom:8px; color:var(--burgundy);
    font-size:11px; font-weight:900; letter-spacing:.35px;
}
.form-select, .form-control {
    border:1px solid var(--line); border-radius:0;
    background:#FFFEFC; color:var(--ink);
    padding:12px 13px; font-family:'Nunito',sans-serif;
    font-size:12px; transition:.2s;
}
.form-select { min-height:46px; }
.form-control:focus, .form-select:focus {
    border-color:var(--sage);
    box-shadow:0 0 0 3px rgba(141,147,102,.13);
    background:var(--paper);
}
textarea.form-control {
    min-height:145px; resize:vertical; line-height:1.7;
}
.form-hint {
    display:block; margin-top:7px; color:var(--muted); font-size:10px;
}

/* Information note */
.info-notice {
    display:flex; align-items:flex-start; gap:11px;
    margin-top:21px; padding:14px 15px;
    border-left:3px solid var(--sage);
    background:#F4F0DF; color:var(--ink);
    font-size:11px; line-height:1.7;
}
.info-notice i { color:var(--sage); font-size:17px; flex-shrink:0; }
.info-notice strong { color:var(--burgundy); }

/* Submit button */
.submit-button {
    display:flex; align-items:center; justify-content:center;
    width:100%; min-height:46px; margin-top:20px;
    border:1px solid var(--burgundy); border-radius:0;
    background:var(--burgundy); color:var(--paper);
    font-family:'Nunito',sans-serif; font-size:11px;
    font-weight:900; letter-spacing:.65px; text-transform:uppercase;
    transition:.2s;
}
.submit-button:hover {
    border-color:var(--sage); background:var(--sage);
    color:white; transform:translateY(-1px);
}
.submit-button i { margin-right:8px; }

/* No confirmed bookings */
.empty-bookings {
    padding:23px 15px; text-align:center;
    background:#F7F0E5; border:1px dashed #D8C9BC;
}
.empty-bookings i {
    display:block; margin-bottom:9px;
    color:var(--dusty); font-size:27px;
}
.empty-bookings h5 {
    margin-bottom:6px; color:var(--burgundy);
    font-family:Georgia,serif; font-size:17px; font-weight:500;
}
.empty-bookings p { margin:0; color:var(--muted); font-size:11px; }

/* Compact dashboard footer */
.dashboard-footer {
    width:91%; margin:8px auto 0; padding:14px 10px 17px;
    border-top:1px solid var(--line); color:var(--muted);
    text-align:center; font-size:9px; letter-spacing:1.1px;
}

/* Responsive */
@media (max-width:1000px) {
    .center-nav { gap:17px; }
    .center-nav a { font-size:10px; }
}
@media (max-width:900px) {
    .topbar { gap:14px; }
    .center-nav { gap:14px; }
    .center-nav a { font-size:9px; }
}
@media (max-width:760px) {
    .topbar {
        display:flex; flex-wrap:wrap; justify-content:space-between;
        gap:9px; padding:10px 4%;
    }
    .center-nav {
        order:3; width:100%; flex-wrap:wrap;
        justify-content:center; gap:12px 18px; padding:5px 0 2px;
    }
    .top-actions { margin-left:auto; }
    .page-container { width:92%; padding-top:22px; }
    .page-heading { padding:21px 19px; }
    .heading-art { flex-basis:64px; width:64px; height:64px; font-size:25px; }
    .complaint-card { padding:22px 19px; }
}
@media (max-width:480px) {
    .nav-brand span { font-size:30px; }
    .center-nav { gap:10px 13px; }
    .center-nav a { font-size:8px; }
    .page-container { width:92%; }
    .page-heading { gap:12px; padding:18px 14px; }
    .page-heading h1 { font-size:29px; }
    .page-heading p { font-size:11px; }
    .heading-art { flex-basis:48px; width:48px; height:48px; font-size:20px; }
    .complaint-card { padding:19px 14px; }
    .card-heading h4 { font-size:19px; }
}



/* =========================================================
   FINAL NAVIGATION OVERRIDES
   MATCH THE FINAL NAVBAR IN dashboard_playfair_font.php
========================================================= */
.topbar {
    min-height: 57px !important;
    padding: 7px 4.5% !important;
    grid-template-columns: 1fr auto 1fr !important;
    gap: 24px !important;
    background: #fffcf8 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
.nav-brand {
    gap: 8px !important;
    margin: 0 !important;
    font-size: inherit !important;
}
.nav-brand span {
    font-size: 31px !important;
    color: #4b2a24 !important;
    line-height: 1 !important;
}
.nav-brand i {
    font-size: 19px !important;
    color: #4b2a24 !important;
}
.center-nav {
    gap: clamp(13px, 2vw, 27px) !important;
}
.center-nav a {
    display: inline-flex !important;
    align-items: center !important;
    padding: 0 !important;
    color: #4b2a24 !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: .65px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
}
.center-nav a:hover,
.center-nav a.active {
    color: #49677f !important;
}
.center-nav a.active::after {
    bottom: -8px !important;
    height: 2px !important;
    background: #a96f68 !important;
}
.top-actions {
    gap: 9px !important;
}
.top-icon {
    width: 31px !important;
    height: 31px !important;
    min-width: 31px !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e7c9c5 !important;
    color: #4b2a24 !important;
    font-size: 14px !important;
    box-shadow: none !important;
}
.top-icon:hover {
    background: #c8d9e8 !important;
    color: #4b2a24 !important;
}
.top-icon .badge {
    top: 0 !important;
    right: auto !important;
    left: 100% !important;
    transform: translate(-50%, -50%) !important;
    min-width: 19px !important;
    height: 19px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 0 4px !important;
    border: 2px solid #fff8e9 !important;
    border-radius: 50% !important;
    background: #e63946 !important;
    color: #fff !important;
    font-size: 10px !important;
    font-weight: 900 !important;
}

/* Keep the same responsive navigation breakpoints as the dashboard */
@media (max-width: 1100px) {
    .topbar {
        padding-right: 3% !important;
        padding-left: 3% !important;
        gap: 12px !important;
    }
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
}
@media (max-width: 600px) {
    .nav-brand span { font-size: 30px !important; }
    .center-nav { gap: 10px 14px !important; }
    .center-nav a { font-size: 9px !important; }
}
@media (max-width: 380px) {
    .topbar { padding-right: 12px !important; padding-left: 12px !important; }
    .center-nav { justify-content: flex-start !important; }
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

    

/* =========================================================
   SUBMIT COMPLAINT REDESIGN
   Visual direction adapted from Admin Manage Complaints
   Keeps the customer page structure and form functionality.
========================================================= */
body {
    background: #F3EDE7;
    background-image:
        linear-gradient(135deg, rgba(120,146,168,.055) 0%, transparent 42%),
        radial-gradient(circle at 96% 18%, rgba(231,201,197,.18), transparent 22%);
    color: #65483F;
}
.page-container {
    width: min(1120px, 92%);
    padding: 30px 0 24px;
}
.page-heading {
    position: relative;
    isolation: isolate;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 235px;
    overflow: hidden;
    margin: 10px 0 25px;
    padding: 35px clamp(22px, 5vw, 60px);
    border: 1px solid #E1D3C9;
    border-radius: 5px 5px 24px 5px;
    border-left: 5px solid #49677F;
    background: linear-gradient(112deg, #FFFCF8 0%, #F8F3ED 62%, #EAF1F6 100%);
    box-shadow: 0 10px 28px rgba(75,42,36,.055);
    text-align: center;
}
.page-heading::before,
.page-heading::after {
    content: "";
    position: absolute;
    z-index: -1;
    border: 1px solid rgba(120,146,168,.22);
    border-radius: 50%;
    pointer-events: none;
}
.page-heading::before {
    width: 250px;
    height: 250px;
    right: 7%;
    top: -160px;
    box-shadow: 0 0 0 22px rgba(120,146,168,.035), 0 0 0 44px rgba(120,146,168,.025);
}
.page-heading::after {
    width: 170px;
    height: 170px;
    left: 8%;
    bottom: -125px;
    border-color: rgba(101,72,63,.16);
}
.heading-copy {
    max-width: 760px;
    margin: 0 auto;
}
.heading-kicker {
    justify-content: center;
    margin-bottom: 13px;
    color: #49677F;
    font-size: 9px;
    letter-spacing: 1.8px;
}
.heading-kicker i { color: #A96F68; font-size: 13px; }
.page-heading h1 {
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(32px, 4vw, 47px);
    font-weight: 500;
    letter-spacing: -.8px;
    line-height: 1.12;
}
.page-heading p {
    max-width: 620px;
    margin: 12px auto 0;
    color: #806F68;
    font-size: 12px;
    line-height: 1.85;
}
.heading-art {
    position: absolute;
    right: 7%;
    bottom: 22px;
    display: grid;
    place-items: center;
    width: 54px;
    height: 54px;
    border: 1px solid #C9D8E3;
    border-radius: 16px;
    background: rgba(255,255,255,.72);
    color: #49677F;
    font-size: 23px;
    transform: rotate(5deg);
    opacity: .9;
}
.custom-alert {
    border: 1px solid transparent;
    border-radius: 11px;
    padding: 14px 17px;
    margin-bottom: 18px;
    font-size: 12px;
    font-weight: 800;
}
.alert-success {
    background: #E6ECE3;
    border-color: #D0DFCD;
    color: #435C45;
}
.alert-danger {
    background: #F3E5E0;
    border-color: #E7C9C5;
    color: #793F39;
}
.complaint-card {
    position: relative;
    padding: 25px 27px 27px;
    border: 1px solid #E2D5CC;
    border-radius: 5px 16px 16px 16px;
    background: #FFFCF8;
    box-shadow: 0 8px 22px rgba(75,42,36,.05);
}
.card-heading {
    display: flex;
    align-items: center;
    gap: 13px;
    padding-bottom: 17px;
    margin-bottom: 22px;
    border-bottom: 1px solid #E9DED6;
}
.heading-icon {
    display: grid;
    place-items: center;
    flex: 0 0 44px;
    width: 44px;
    height: 44px;
    border: 1px solid #D9E3EA;
    border-radius: 13px;
    background: #EAF0F4;
    color: #49677F;
    font-size: 19px;
}
.card-heading h4 {
    margin: 0 0 4px;
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 20px;
    font-weight: 600;
}
.card-heading p {
    margin: 0;
    color: #88756E;
    font-size: 11px;
}
.complaint-card .form-label {
    margin-bottom: 8px;
    color: #65483F;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: .35px;
}
.complaint-card .form-select,
.complaint-card .form-control {
    min-height: 44px;
    padding: 10px 12px;
    border: 1px solid #DCCFC6;
    border-radius: 9px;
    background: #F8F4EF;
    color: #4B2A24;
    font-family: 'Nunito', sans-serif;
    font-size: 12px;
    box-shadow: none;
}
.complaint-card .form-select:focus,
.complaint-card .form-control:focus {
    border-color: #7892A8;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(120,146,168,.14);
}
.complaint-card textarea.form-control {
    min-height: 165px;
    resize: vertical;
    line-height: 1.75;
}
.complaint-card .form-control::placeholder { color: #A79B96; }
.form-hint {
    display: block;
    margin-top: 8px;
    color: #88756E;
    font-size: 10px;
    line-height: 1.6;
}
.info-notice {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    margin-top: 21px;
    padding: 15px 17px;
    border: 1px solid #D9E3EA;
    border-left: 4px solid #7892A8;
    border-radius: 10px;
    background: #EEF3F7;
    color: #65483F;
    font-size: 11px;
    line-height: 1.75;
}
.info-notice i {
    color: #49677F;
    font-size: 17px;
    flex-shrink: 0;
}
.info-notice strong { color: #4B2A24; }
.submit-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    min-height: 45px;
    margin-top: 20px;
    border: 0;
    border-radius: 9px;
    background: #49677F;
    color: #fff;
    font-family: 'Nunito', sans-serif;
    font-size: 11px;
    font-weight: 900;
    letter-spacing: .65px;
    text-transform: uppercase;
    box-shadow: 0 4px 11px rgba(73,103,127,.15);
    transition: background .2s, transform .2s, box-shadow .2s;
}
.submit-button:hover {
    background: #4B2A24;
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 7px 15px rgba(75,42,36,.13);
}
.submit-button i { margin-right: 8px; }
.empty-bookings {
    padding: 28px 18px;
    border: 1px dashed #D8C9BE;
    border-radius: 11px;
    background: #F8F3EE;
    text-align: center;
}
.empty-bookings i {
    display: block;
    margin-bottom: 10px;
    color: #7892A8;
    font-size: 30px;
}
.empty-bookings h5 {
    margin-bottom: 6px;
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 18px;
    font-weight: 600;
}
.empty-bookings p { margin: 0; color: #88756E; font-size: 11px; }
.dashboard-footer {
    width: 92%;
    margin: 12px auto 0;
    padding: 19px 10px 23px;
    border-top: 1px solid #E1D3C9;
    color: #88756E;
    text-align: center;
    font-size: 9px;
    letter-spacing: .8px;
}
@media (max-width: 760px) {
    .page-container { width: 92%; padding-top: 22px; }
    .page-heading { min-height: 215px; padding: 30px 20px 45px; }
    .heading-art { right: 16px; bottom: 13px; width: 42px; height: 42px; font-size: 18px; }
    .page-heading h1 { font-size: 35px; }
    .page-heading p { font-size: 11px; }
    .complaint-card { padding: 21px 19px; }
}
@media (max-width: 480px) {
    .page-heading { min-height: 205px; padding: 26px 15px 48px; }
    .page-heading h1 { font-size: 30px; }
    .heading-kicker { font-size: 8px; letter-spacing: 1.2px; }
    .complaint-card { padding: 18px 14px; }
    .card-heading h4 { font-size: 18px; }
}

/* Final shared customer navigation styling */
header.topbar {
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
    background: #fffcf8 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
header.topbar .nav-brand { color: #4b2a24 !important; }
header.topbar .nav-brand span {
    color: #4b2a24 !important;
    font-family: 'Caveat', cursive !important;
    font-size: 31px !important;
    font-weight: 700 !important;
}
header.topbar .nav-brand i { color: #4b2a24 !important; font-size: 19px !important; }
header.topbar .center-nav a {
    color: #4b2a24 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: .65px !important;
    line-height: 1.2 !important;
}
header.topbar .center-nav a:hover,
header.topbar .center-nav a.active { color: #49677f !important; }
header.topbar .center-nav a.active::after { background: #a96f68 !important; }
header.topbar .top-actions .top-icon {
    width: 31px !important;
    height: 31px !important;
    min-width: 31px !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e7c9c5 !important;
    color: #4b2a24 !important;
}
header.topbar .top-actions .top-icon:hover {
    background: #c8d9e8 !important;
    color: #4b2a24 !important;
}
@media (max-width: 850px) {
    header.topbar {
        display: flex !important;
        flex-wrap: wrap !important;
        justify-content: space-between !important;
        min-height: auto !important;
        padding: 11px 18px !important;
        gap: 12px !important;
    }
    header.topbar .center-nav {
        order: 3 !important;
        width: 100% !important;
        justify-content: center !important;
        flex-wrap: wrap !important;
        gap: 12px 20px !important;
        padding: 5px 0 3px !important;
    }
    header.topbar .top-actions { margin-left: auto !important; }
}
@media (max-width: 600px) {
    header.topbar .center-nav { gap: 10px 14px !important; }
    header.topbar .center-nav a { font-size: 9px !important; }
    header.topbar .top-actions { gap: 4px !important; }
}



/* =========================================================
   EASEHOME CUSTOMER DASHBOARD THEME
   Dashboard palette with restrained background accents.
   Layout, sizing, spacing and component arrangement unchanged.
========================================================= */
:root {
    --cream: #fff8e9;
    --paper: #fff8f2;
    --burgundy: #4b2a24;
    --ink: #4b2a24;
    --muted: #8a7770;
    --pink: #e7c9c5;
    --dusty: #a96f68;
    --butter: #c8d9e8;
    --sage: #49677f;
    --blue: #c8d9e8;
    --line: #e3d5cc;
}
body {
    position: relative;
    isolation: isolate;
    background-color: #fff8e9 !important;
    background-image:
        radial-gradient(ellipse at 8% 18%, rgba(200,217,232,.34) 0, transparent 27%),
        radial-gradient(ellipse at 94% 34%, rgba(231,201,197,.30) 0, transparent 25%),
        radial-gradient(ellipse at 78% 92%, rgba(200,217,232,.25) 0, transparent 28%) !important;
    background-attachment: fixed !important;
    color: #4b2a24 !important;
}
/* Gentle decorative circles and a faint dot texture, kept behind content. */
body::before {
    content: "";
    position: fixed;
    inset: 0;
    z-index: -1;
    pointer-events: none;
    background-image:
        radial-gradient(circle, rgba(73,103,127,.075) 1px, transparent 1.5px),
        radial-gradient(circle at 5% 76%, transparent 0 76px, rgba(169,111,104,.15) 77px 78px, transparent 79px),
        radial-gradient(circle at 96% 84%, transparent 0 108px, rgba(73,103,127,.14) 109px 110px, transparent 111px),
        radial-gradient(circle at 84% 13%, rgba(231,201,197,.22) 0 6px, transparent 7px);
    background-size: 32px 32px, auto, auto, auto;
    opacity: .8;
}
body::after {
    content: "";
    position: fixed;
    z-index: -1;
    pointer-events: none;
    width: 210px;
    height: 210px;
    left: -140px;
    top: 48%;
    border: 1px solid rgba(200,217,232,.30);
    border-radius: 50%;
    box-shadow: 0 0 0 24px rgba(231,201,197,.045), 0 0 0 48px rgba(200,217,232,.045);
}
.page-heading {
    border-color: #e3d5cc !important;
    border-left-color: #49677f !important;
    background: linear-gradient(112deg, #fffcf8 0%, #fff8f2 65%, #edf3f7 100%) !important;
}
.page-heading::before,
.page-heading::after { border-color: rgba(73,103,127,.18) !important; }
.page-heading::before {
    box-shadow: 0 0 0 22px rgba(200,217,232,.055), 0 0 0 44px rgba(200,217,232,.035) !important;
}
.page-heading h1, .card-heading h4, .empty-bookings h5 { color: #4b2a24 !important; }
.heading-kicker { color: #49677f !important; }
.heading-kicker i { color: #a96f68 !important; }
.page-heading p, .card-heading p, .form-hint, .empty-bookings p, .dashboard-footer { color: #8a7770 !important; }
.heading-art {
    border-color: #e3d5cc !important;
    background: #f4e5e2 !important;
    color: #49677f !important;
}
.complaint-card {
    border-color: #e3d5cc !important;
    background: #fff8f2 !important;
    box-shadow: 0 8px 22px rgba(75,42,36,.045) !important;
}
.card-heading { border-bottom-color: #e3d5cc !important; }
.heading-icon {
    border-color: #c8d9e8 !important;
    background: #eaf1f6 !important;
    color: #49677f !important;
}
.complaint-card .form-label { color: #4b2a24 !important; }
.complaint-card .form-select, .complaint-card .form-control {
    border-color: #e3d5cc !important;
    background: #fffcf8 !important;
    color: #4b2a24 !important;
}
.complaint-card .form-select:focus, .complaint-card .form-control:focus {
    border-color: #49677f !important;
    background: #fff8f2 !important;
    box-shadow: 0 0 0 3px rgba(73,103,127,.12) !important;
}
.complaint-card .form-control::placeholder { color: #a3948d !important; }
.info-notice {
    border-color: #c8d9e8 !important;
    border-left-color: #49677f !important;
    background: #edf3f7 !important;
    color: #65483f !important;
}
.info-notice i { color: #49677f !important; }
.info-notice strong { color: #4b2a24 !important; }
.submit-button {
    border-color: #4b2a24 !important;
    background: #4b2a24 !important;
    color: #fff8f2 !important;
    box-shadow: 0 4px 11px rgba(75,42,36,.10) !important;
}
.submit-button:hover {
    border-color: #49677f !important;
    background: #49677f !important;
    color: #fff !important;
}
.empty-bookings { border-color: #c8d9e8 !important; background: #f1f5f7 !important; }
.empty-bookings i { color: #a96f68 !important; }
.dashboard-footer { border-top-color: #e3d5cc !important; }
.alert-success { background: #eaf1e6 !important; border-color: #d6e2d0 !important; color: #49604a !important; }
.alert-danger { background: #f7e9e5 !important; border-color: #e7c9c5 !important; color: #854b45 !important; }


/* Dashboard-reference correction: use the uploaded Customer Dashboard palette and clean background */
:root {
    --cream: #fff7e9;
    --paper: #fffdf8;
    --burgundy: #55201d;
    --ink: #542b27;
    --muted: #8b7068;
    --pink: #e9c7c5;
    --dusty: #bd8589;
    --butter: #e9ddaf;
    --sage: #8d9366;
    --blue: #d9dce5;
    --line: #eadfce;
}
html, body { background: #fff7e9 !important; }
body {
    position: static !important;
    isolation: auto !important;
    background-color: #fff7e9 !important;
    background-image: none !important;
    background-attachment: initial !important;
    color: #542b27 !important;
    font-family: 'Nunito', sans-serif !important;
}
body::before, body::after { content: none !important; display: none !important; }
.topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    display: grid !important;
    grid-template-columns: 1fr auto 1fr !important;
    align-items: center !important;
    gap: 24px !important;
    width: 100% !important;
    min-height: 68px !important;
    padding: 10px 5.2% !important;
    margin: 0 !important;
    background: rgba(255,247,233,.98) !important;
    border-bottom: 1px solid rgba(85,32,29,.18) !important;
    box-shadow: 0 3px 12px rgba(85,32,29,.045) !important;
}
.nav-brand, .nav-brand span, .nav-brand i { color: #55201d !important; }
.nav-brand span { font-family: 'Caveat', cursive !important; font-size: 34px !important; font-weight: 700 !important; }
.center-nav { gap: clamp(14px, 2.2vw, 30px) !important; }
.center-nav a { color: #55201d !important; font-size: 11px !important; font-weight: 900 !important; letter-spacing: .45px !important; }
.center-nav a:hover, .center-nav a.active { color: #8d9366 !important; }
.center-nav a.active::after { background: #bd8589 !important; }
.top-icon { border-color: rgba(85,32,29,.18) !important; background: transparent !important; color: #55201d !important; }
.top-icon:hover { background: #55201d !important; color: #fff !important; }
.page-container { background: transparent !important; }
.page-heading {
    border-color: #eadfce !important;
    border-left-color: #8d9366 !important;
    background: #fffdf8 !important;
    box-shadow: 0 8px 24px rgba(85,32,29,.07) !important;
}
.page-heading::before, .page-heading::after { display: none !important; }
.page-heading h1, .card-heading h4, .empty-bookings h5 { color: #542b27 !important; }
.heading-kicker { color: #8d9366 !important; }
.heading-kicker i { color: #bd8589 !important; }
.page-heading p, .card-heading p, .form-hint, .empty-bookings p, .dashboard-footer { color: #8b7068 !important; }
.heading-art { border-color: #eadfce !important; background: #e9c7c5 !important; color: #55201d !important; }
.complaint-card { border-color: #eadfce !important; background: #fffdf8 !important; box-shadow: 0 8px 24px rgba(85,32,29,.07) !important; }
.card-heading { border-bottom-color: #eadfce !important; }
.heading-icon { border-color: #d9dce5 !important; background: #d9dce5 !important; color: #55201d !important; }
.complaint-card .form-label { color: #542b27 !important; }
.complaint-card .form-select, .complaint-card .form-control { border-color: #eadfce !important; background: #fffdf8 !important; color: #542b27 !important; }
.complaint-card .form-select:focus, .complaint-card .form-control:focus { border-color: #8d9366 !important; background: #fffdf8 !important; box-shadow: 0 0 0 3px rgba(141,147,102,.14) !important; }
.complaint-card .form-control::placeholder { color: #a9948d !important; }
.info-notice { border-color: #d9dce5 !important; border-left-color: #8d9366 !important; background: #f3f3f5 !important; color: #684a41 !important; }
.info-notice i { color: #8d9366 !important; }
.info-notice strong { color: #542b27 !important; }
.submit-button { border-color: #55201d !important; background: #55201d !important; color: #fffdf8 !important; box-shadow: 0 4px 11px rgba(85,32,29,.10) !important; }
.submit-button:hover { border-color: #8d9366 !important; background: #8d9366 !important; color: #fff !important; }
.empty-bookings { border-color: #d9dce5 !important; background: #f3f3f5 !important; }
.empty-bookings i { color: #bd8589 !important; }
.dashboard-footer { border-top-color: #eadfce !important; }
.alert-success { background: #edf0e6 !important; border-color: #d9dfc9 !important; color: #59633d !important; }
.alert-danger { background: #f7e9e5 !important; border-color: #e9c7c5 !important; color: #854b45 !important; }
@media (max-width: 900px) {
    .topbar { display: flex !important; flex-wrap: wrap !important; justify-content: space-between !important; padding: 11px 18px !important; }
    .center-nav { order: 3 !important; width: 100% !important; justify-content: center !important; flex-wrap: wrap !important; gap: 12px 20px !important; padding: 5px 0 3px !important; }
}


/* =========================================================
   WARM EDITORIAL REDESIGN: MORE CHARACTER, SAME EASEHOME THEME
   Visual-only changes. Complaint handling and form fields remain intact.
========================================================= */
body {
    background:
      radial-gradient(ellipse at 4% 31%, rgba(217,220,229,.58) 0 8%, transparent 8.2%),
      radial-gradient(ellipse at 97% 55%, rgba(233,199,197,.42) 0 10%, transparent 10.2%),
      linear-gradient(180deg, #fff8ed 0%, #fff5e8 58%, #fff9f0 100%) !important;
}
.page-container { width: min(1160px, 92%) !important; padding-top: 34px !important; }
.page-heading {
    min-height: 260px !important; display: block !important; position: relative !important;
    padding: 38px 42px 25px !important; margin-bottom: 25px !important;
    border: 1px solid #ead9c8 !important; border-left: 5px solid #8d9366 !important;
    border-radius: 5px 22px 22px 5px !important;
    background: linear-gradient(112deg, rgba(255,253,248,.99) 0%, rgba(255,251,244,.97) 56%, rgba(249,235,225,.96) 100%) !important;
    box-shadow: 0 12px 30px rgba(85,32,29,.065) !important;
    isolation: isolate;
}
.page-heading::before {
    content: ''; position:absolute; z-index:-1; width:330px; height:330px; right:4%; top:-175px;
    border-radius:50%; background:rgba(233,199,197,.34); box-shadow:0 0 0 28px rgba(233,199,197,.10), 0 0 0 58px rgba(217,220,229,.12);
}
.page-heading::after { width:220px !important; height:220px !important; right:18% !important; top:34px !important; border:1px dashed rgba(141,147,102,.3) !important; }
.heading-copy { max-width: 690px !important; }
.heading-kicker { margin-bottom:12px !important; font-size:10px !important; letter-spacing:1.8px !important; }
.page-heading h1 { font-size:clamp(36px,4.2vw,49px) !important; letter-spacing:-1.2px; }
.page-heading p { max-width:650px !important; font-size:13px !important; line-height:1.8 !important; }
.heading-art {
    position:absolute !important; right:8.5% !important; top:42px !important; z-index:2 !important;
    width:205px !important; height:145px !important; flex:none !important; border:0 !important;
    border-radius:0 !important; background:transparent !important; color:var(--burgundy) !important;
}
.art-house { position:absolute; right:31px; bottom:0; width:112px; height:84px; display:grid; place-items:center; border:2px solid #6b3c32; border-bottom:0; border-radius:9px 9px 0 0; background:rgba(255,253,248,.7); color:#6b3c32; font-size:58px; }
.art-house::before { content:''; position:absolute; width:79px; height:79px; top:-43px; left:14px; transform:rotate(45deg); border-left:2px solid #6b3c32; border-top:2px solid #6b3c32; background:#f5e5dc; z-index:-1; }
.art-orbit { position:absolute; border:1px solid rgba(189,133,137,.55); border-radius:50%; }
.orbit-one { width:165px; height:165px; right:5px; top:-7px; }
.orbit-two { width:132px; height:132px; right:22px; top:10px; border-style:dashed; }
.art-bubble { position:absolute; display:grid; place-items:center; width:43px; height:43px; border-radius:15px; box-shadow:0 5px 14px rgba(85,32,29,.1); }
.bubble-chat { top:4px; right:0; background:#d9dce5; color:#542b27; font-size:20px; }
.bubble-heart { left:5px; bottom:23px; background:#e9c7c5; color:#8e5553; font-size:15px; transform:rotate(-12deg); }
.art-spark { position:absolute; color:#bd8589; font-size:23px; }
.spark-one { left:30px; top:0; }.spark-two { right:0; bottom:5px; color:#8d9366; }
.hero-highlights { position:relative; z-index:3; display:flex; align-items:center; gap:20px; margin-top:22px; max-width:760px; }
.hero-highlight { display:flex; align-items:center; gap:10px; min-width:0; }
.highlight-icon { width:36px; height:36px; flex:0 0 36px; display:grid; place-items:center; border-radius:13px; background:#f7e9e3; color:#7b3a33; font-size:16px; }
.hero-highlight strong,.hero-highlight small { display:block; }
.hero-highlight strong { color:#542b27; font-size:11px; font-weight:900; }
.hero-highlight small { margin-top:2px; color:#8b7068; font-size:9px; }
.highlight-divider { width:1px; height:30px; background:#eadfce; }
.complaint-card {
    padding:30px 32px 28px !important; border:1px solid #eadfce !important;
    border-radius:19px !important; background:rgba(255,253,248,.96) !important;
    box-shadow:0 12px 30px rgba(85,32,29,.065) !important; overflow:hidden;
}
.card-heading { position:relative; padding-bottom:19px !important; margin-bottom:24px !important; }
.heading-icon { border-radius:14px !important; background:linear-gradient(145deg,#e9c7c5,#f3dfd8) !important; box-shadow:inset 0 0 0 1px rgba(189,133,137,.12); }
.card-eyebrow { display:block; margin-bottom:3px; color:#8d9366; font-size:8px; font-weight:900; letter-spacing:1.5px; }
.card-heading h4 { font-size:23px !important; }
.complaint-card .form-label { font-size:11px !important; letter-spacing:.45px !important; }
.complaint-card .form-select,.complaint-card .form-control { border-radius:11px !important; min-height:48px; padding:13px 15px !important; background:#fffefa !important; }
.complaint-card textarea.form-control { min-height:155px !important; }
.complaint-card .form-select:hover,.complaint-card .form-control:hover { border-color:#d7b9ad !important; }
.info-notice { border:1px solid #d9dce5 !important; border-left:5px solid #8d9366 !important; border-radius:12px !important; background:linear-gradient(100deg,#f2f0e8,#f0f1f5) !important; padding:16px 17px !important; }
.submit-button { min-height:52px !important; border-radius:11px !important; box-shadow:0 7px 15px rgba(85,32,29,.16); letter-spacing:.8px !important; }
.submit-button:hover { box-shadow:0 9px 18px rgba(85,32,29,.18); }
.empty-bookings { border-radius:12px !important; }
.dashboard-footer { width:100% !important; margin-top:15px !important; padding:19px 10px 22px !important; background:rgba(255,248,237,.7); }
@media (max-width:850px) {
 .page-heading { padding:30px 27px 22px !important; }
 .heading-art { right:3% !important; opacity:.55; transform:scale(.82); transform-origin:top right; }
 .heading-copy { max-width:72% !important; }
 .hero-highlights { max-width:100%; gap:12px; }
}
@media (max-width:600px) {
 .page-container { width:93% !important; padding-top:22px !important; }
 .page-heading { min-height:0 !important; padding:26px 20px 22px !important; }
 .heading-copy { max-width:100% !important; }
 .page-heading h1 { font-size:34px !important; }
 .heading-art { position:relative !important; top:auto !important; right:auto !important; margin:13px 0 0 auto; height:105px !important; opacity:1; transform:scale(.72); transform-origin:right top; }
 .hero-highlights { flex-wrap:wrap; gap:12px 16px; margin-top:0; }
 .highlight-divider { display:none; }
 .hero-highlight { flex:1 1 42%; }
 .complaint-card { padding:22px 17px !important; }
}


/* CENTERED HERO FIX: keep the heading clear of the illustration */
.page-heading {
    min-height: 335px !important;
    padding: 43px 34px 30px !important;
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    text-align: center !important;
    overflow: hidden !important;
}
.page-heading .heading-copy {
    position: relative !important;
    z-index: 3 !important;
    width: 100% !important;
    max-width: 100% !important;
    margin: 0 auto !important;
    text-align: center !important;
}
.page-heading .heading-kicker {
    justify-content: center !important;
    text-align: center !important;
}
.page-heading h1 {
    width: 100% !important;
    text-align: center !important;
    margin-left: auto !important;
    margin-right: auto !important;
}
.page-heading p {
    width: min(780px, 100%) !important;
    max-width: 780px !important;
    margin: 12px auto 0 !important;
    text-align: center !important;
}
.page-heading .hero-highlights {
    position: relative !important;
    z-index: 3 !important;
    width: fit-content !important;
    max-width: 100% !important;
    margin: 25px auto 0 !important;
    justify-content: center !important;
    align-items: center !important;
}
.page-heading .heading-art {
    right: 4% !important;
    top: 42px !important;
    width: 150px !important;
    height: 125px !important;
    opacity: .24 !important;
    z-index: 1 !important;
    pointer-events: none !important;
}
.page-heading .art-house { transform: scale(.78); transform-origin: bottom right; }
.page-heading .orbit-one { width: 130px; height: 130px; }
.page-heading .orbit-two { width: 105px; height: 105px; }
@media (max-width: 850px) {
    .page-heading { min-height: 315px !important; padding: 36px 25px 27px !important; }
    .page-heading .heading-art { right: 2% !important; top: 18px !important; opacity: .13 !important; }
    .page-heading .heading-copy { max-width: 100% !important; }
    .page-heading .hero-highlights { flex-wrap: wrap !important; }
}
@media (max-width: 600px) {
    .page-heading { min-height: 0 !important; padding: 30px 19px 25px !important; }
    .page-heading .heading-art { position: absolute !important; right: 0 !important; top: 8px !important; margin: 0 !important; opacity: .10 !important; transform: scale(.72); }
    .page-heading .heading-copy { max-width: 100% !important; }
    .page-heading h1 { font-size: 33px !important; line-height: 1.15 !important; }
    .page-heading p { font-size: 12px !important; line-height: 1.7 !important; }
    .page-heading .hero-highlights { width: 100% !important; margin-top: 20px !important; justify-content: center !important; }
}

/* Notification dropdown: same format as the My Requests reference */
.topbar .notification-toggle { cursor: pointer !important; }
.topbar .notification-menu {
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
.topbar .notification-menu-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 15px 17px 12px;
    color: #4e3629;
    font: 900 13px 'Nunito',sans-serif;
    border-bottom: 1px solid #e4e6ec;
    background: #f7f8fb;
}
.topbar .notification-menu-heading small { color: #71839b; font-size: 10px; }
.topbar .notification-menu-list { max-height: 330px; overflow-y: auto; background: #fffdf8; }
.topbar .notification-menu-item {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 15px;
    color: #4e3629;
    text-decoration: none;
    border-bottom: 1px solid #e9eaf0;
    white-space: normal;
}
.topbar .notification-menu-item:hover,
.topbar .notification-menu-item.unread { background: #f1f4f8; color: #4e3629; }
.topbar .notification-menu-icon {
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
.topbar .notification-menu-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; gap: 3px; }
.topbar .notification-menu-copy strong { font-size: 11px; font-weight: 900; color: #4e3629; }
.topbar .notification-menu-copy span { color: #786b64; font-size: 10px; line-height: 1.45; overflow-wrap: anywhere; }
.topbar .notification-menu-copy small { color: #8995a6; font-size: 9px; }
.topbar .notification-unread-dot { width: 7px; height: 7px; flex: 0 0 7px; margin-top: 5px; border-radius: 50%; background: #8295ad; }
.topbar .notification-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 7px;
    padding: 25px 15px;
    color: #786b64;
    font: 11px 'Nunito',sans-serif;
}
.topbar .notification-empty i { color: #71839b; font-size: 21px; }
.topbar .notification-view-all {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 7px;
    padding: 12px;
    color: #4e3629;
    background: #e9edf3;
    font: 800 10px 'Nunito',sans-serif;
    text-decoration: none;
}
.topbar .notification-view-all:hover { color: #344b66; background: #dce3ed; }
.topbar .notification-mark-form { margin-top: 8px; }
.topbar .notification-mark-read {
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
.topbar .notification-mark-read:hover,
.topbar .notification-mark-read:focus {
    border-color: #8295ad !important;
    background: #e9edf3 !important;
    color: #344b66 !important;
}
.topbar .notification-read-badge {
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
    .topbar .notification-menu {
        position: fixed !important;
        top: 62px !important;
        right: 12px !important;
        left: auto !important;
        transform: none !important;
    }
}



/* HERO COLOUR: MATCH view_quotations.php */
.page-heading {
    background: #55201D !important;
    border: 1px solid rgba(85,32,29,.08) !important;
    border-left: 1px solid rgba(255,253,248,.18) !important;
    color: #FFFDF8 !important;
}
.page-heading::after {
    border-color: rgba(255,253,248,.15) !important;
}
.heading-kicker { color: #E9DDAF !important; }
.heading-kicker i { color: #55201D !important; }
.page-heading h1 { color: #FFFDF8 !important; }
.page-heading p { color: rgba(255,253,248,.92) !important; }
.heading-art {
    background: #E9C7C5 !important;
    border-color: rgba(255,253,248,.35) !important;
    color: #55201D !important;
}
.art-orbit { border-color: rgba(255,253,248,.22) !important; }
.art-house { color: #55201D !important; }
.art-bubble { background: #E9C7C5 !important; color: #55201D !important; }
.art-spark { color: #E9DDAF !important; }
.highlight-icon {
    background: rgba(233,199,197,.20) !important;
    color: #E9DDAF !important;
}
.hero-highlight strong { color: #FFFDF8 !important; }
.hero-highlight small { color: rgba(255,253,248,.76) !important; }
.highlight-divider { background: rgba(255,253,248,.25) !important; }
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

<!-- NAVIGATION - SAME STRUCTURE AS DASHBOARD.PHP -->
<header class="topbar">

    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="center-nav" aria-label="Customer navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_requests.php">My Requests</a>
        <a href="view_quotations.php">Quotations</a>
        <a href="my_bookings.php">My Bookings</a>
        <a href="submit_complaint.php" class="active">Complaints</a>
    </nav>

    <div class="top-actions">
        <div class="dropdown notification-dropdown-wrapper">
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
        <a href="my_profile.php" class="top-icon" title="My Profile" aria-label="My Profile">
            <i class="bi bi-person"></i>
        </a>
        <a href="../logout.php" class="top-icon" title="Log Out" aria-label="Log Out">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>

</header>


<!-- MAIN CONTENT -->
<div class="page-container">

    <!-- PAGE INTRODUCTION -->
    <section class="page-heading">
        <div class="heading-copy">
            <div class="heading-kicker">
                <i class="bi bi-chat-square-heart"></i>
                <span>EASEHOME CUSTOMER CARE</span>
            </div>
            <h1>Let's make things right.</h1>
            <p>Tell us about an issue with your home maintenance booking. Our team will review your complaint and keep you informed every step of the way.</p>
        </div>
        <div class="heading-art" aria-hidden="true">
            <div class="art-orbit orbit-one"></div>
            <div class="art-orbit orbit-two"></div>
            <div class="art-house"><i class="bi bi-house-heart-fill"></i></div>
            <span class="art-bubble bubble-chat"><i class="bi bi-headset"></i></span>
            <span class="art-bubble bubble-heart"><i class="bi bi-heart-fill"></i></span>
            <span class="art-spark spark-one">✦</span>
            <span class="art-spark spark-two">✧</span>
        </div>
        <div class="hero-highlights">
            <div class="hero-highlight"><span class="highlight-icon"><i class="bi bi-stopwatch"></i></span><span><strong>Prompt Review</strong><small>Checked by our team</small></span></div>
            <span class="highlight-divider"></span>
            <div class="hero-highlight"><span class="highlight-icon"><i class="bi bi-shield-check"></i></span><span><strong>Fair &amp; Transparent</strong><small>Every case matters</small></span></div>
            <span class="highlight-divider"></span>
            <div class="hero-highlight"><span class="highlight-icon"><i class="bi bi-people"></i></span><span><strong>Here to Help</strong><small>Until it is resolved</small></span></div>
        </div>
    </section>


    <!-- SUCCESS MESSAGE -->
    <?php if ($success): ?>

        <div class="alert alert-success custom-alert">

            <h6 class="fw-bold mb-2">

                <i class="bi bi-check-circle-fill me-2"></i>
                Complaint Submitted Successfully!

            </h6>

            Your complaint has been recorded.
            The administrator will review it shortly.

        </div>

    <?php endif; ?>


    <!-- ERROR MESSAGE -->
    <?php if ($message !== ""): ?>

        <div class="alert alert-danger custom-alert">

            <i class="bi bi-exclamation-circle-fill me-2"></i>

            <?php echo htmlspecialchars($message); ?>

        </div>

    <?php endif; ?>


    <!-- COMPLAINT FORM CARD -->
    <div class="complaint-card">

        <div class="card-heading">

            <div class="heading-icon">
                <i class="bi bi-chat-square-text"></i>
            </div>

            <div>

                <span class="card-eyebrow">YOUR VOICE MATTERS</span>
                <h4>Complaint Details</h4>

                <p>
                    Please provide the information below.
                </p>

            </div>

        </div>


        <form method="POST">

            <!-- SELECT BOOKING -->
            <div class="mb-4">

                <label class="form-label">
                    Select Booking
                </label>

                <?php if ($bookings->num_rows > 0): ?>

                    <select
                        name="booking_id"
                        class="form-select"
                        required
                    >

                        <option value="">
                            Select a booking
                        </option>

                        <?php while ($booking = $bookings->fetch_assoc()): ?>

                            <option
                                value="<?php echo (int)$booking["booking_id"]; ?>"
                                <?php
                                echo (
                                    isset($_POST["booking_id"]) &&
                                    (int)$_POST["booking_id"] === (int)$booking["booking_id"]
                                ) ? "selected" : "";
                                ?>
                            >

                                #SR<?php echo str_pad((string)(int)$booking["request_id"], 4, "0", STR_PAD_LEFT); ?>
                                -
                                <?php echo htmlspecialchars($booking["category_name"]); ?>
                                (<?php echo date("d M Y", strtotime($booking["booking_date"])); ?>)

                            </option>

                        <?php endwhile; ?>

                    </select>

                    <small class="form-hint">
                        <i class="bi bi-info-circle me-1"></i>
                        Select the confirmed booking related to your complaint.
                    </small>

                <?php else: ?>

                    <div class="empty-bookings">

                        <i class="bi bi-calendar-x"></i>

                        <h5>No Confirmed Bookings Available</h5>

                        <p>
                            You need a confirmed booking before submitting a complaint.
                        </p>

                    </div>

                <?php endif; ?>

            </div>


            <!-- COMPLAINT DESCRIPTION -->
            <div class="mb-3">

                <label class="form-label">
                    Complaint Description
                </label>

                <textarea
                    name="description"
                    class="form-control"
                    rows="6"
                    maxlength="5000"
                    placeholder="Please explain the issue you experienced..."
                    required
                ><?php echo htmlspecialchars($_POST["description"] ?? ""); ?></textarea>

                <small class="form-hint">
                    Maximum 5,000 characters. Please provide enough details
                    to help the administrator understand your issue.
                </small>

            </div>


            <!-- STATUS INFORMATION -->
            <div class="info-notice">

                <i class="bi bi-info-circle-fill"></i>

                <div>

                    <strong>Complaint Status: Pending</strong><br>

                    Once submitted, your complaint will initially be assigned
                    the status <strong>Pending</strong>. The administrator
                    will review and update its status.

                </div>

            </div>


            <!-- SUBMIT BUTTON -->
            <?php if ($bookings->num_rows > 0): ?>

                <button
                    type="submit"
                    class="btn submit-button"
                >

                    <i class="bi bi-send-fill"></i>
                    Submit Complaint

                </button>

            <?php endif; ?>

        </form>

    </div>

</div>

<footer class="dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$booking_stmt->close();
$conn->close();
?>
