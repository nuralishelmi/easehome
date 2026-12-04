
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

$user_id = (int) $_SESSION["user_id"];
$unread_notifications = getUnreadNotificationCount($conn, $user_id);

// Fetch the five most recent notifications for the bell dropdown.
$recent_notifications = [];
$recent_sql = "SELECT notification_id, title, message, created_at, is_read
               FROM notifications
               WHERE user_id = ?
               ORDER BY created_at DESC
               LIMIT 5";
$recent_stmt = $conn->prepare($recent_sql);
if ($recent_stmt) {
    $recent_stmt->bind_param("i", $user_id);
    if ($recent_stmt->execute()) {
        $recent_result = $recent_stmt->get_result();
        while ($notification_row = $recent_result->fetch_assoc()) {
            $recent_notifications[] = $notification_row;
        }
    }
    $recent_stmt->close();
}

// GET CUSTOMER ID
$customer_sql = "SELECT customer_id FROM customer WHERE user_id = ?";
$customer_stmt = $conn->prepare($customer_sql);
$customer_stmt->bind_param("i", $user_id);
$customer_stmt->execute();

$customer = $customer_stmt->get_result()->fetch_assoc();

if (!$customer) {
    die("Customer profile not found.");
}

$customer_id = (int) $customer["customer_id"];

// GET BOOKINGS
$sql = "SELECT
            b.booking_id,
            sr.request_id,
            b.booking_date,
            b.status AS booking_status,
            q.amount,
            sc.category_name,
            sr.location,
            u.full_name AS provider_name,
            p.payment_status,
            r.review_id
        FROM bookings b
        INNER JOIN quotations q
            ON b.quotation_id = q.quotation_id
        INNER JOIN service_requests sr
            ON q.request_id = sr.request_id
        INNER JOIN service_categories sc
            ON sr.category_id = sc.category_id
        INNER JOIN provider pr
            ON q.provider_id = pr.provider_id
        INNER JOIN user u
            ON pr.user_id = u.user_id
        LEFT JOIN payments p
            ON b.booking_id = p.booking_id
        LEFT JOIN review r
            ON b.booking_id = r.booking_id
            AND r.customer_id = b.customer_id
        WHERE b.customer_id = ?
        ORDER BY b.booking_id DESC, p.payment_id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $customer_id);
$stmt->execute();

$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Bookings | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
:root {
    --eh-cream: #fff8e9;
    --eh-paper: #fff8f2;
    --eh-burgundy: #4b2a24;
    --eh-ink: #4b2a24;
    --eh-muted: #8a7770;
    --eh-pink: #e7c9c5;
    --eh-dusty: #a96f68;
    --eh-butter: #c8d9e8;
    --eh-sage: #49677f;
    --eh-blue: #c8d9e8;
    --eh-line: #e3d5cc;
}

* {
    box-sizing: border-box;
}

html,
body {
    margin: 0;
    min-height: 100%;
    background: #fff8e9 !important;
}

body {
    background: var(--eh-cream);
    color: var(--eh-ink);
    font-family: 'Nunito', sans-serif;
    overflow-x: hidden;
}

a {
    text-decoration: none;
}

/* =====================================
   NAVIGATION
   MATCH DASHBOARD.PHP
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
    min-height: 57px;

    padding: 7px 4.5%;
    margin: 0;

    background: #fffcf8;
    border-bottom: 1px solid rgba(85,32,29,.2);
}

/* Logo */

.nav-brand {
    display: inline-flex;
    align-items: center;
    gap: 8px;

    width: fit-content;

    color: var(--eh-burgundy);
    white-space: nowrap;
}

.nav-brand i {
    font-size: 19px;
    color: var(--eh-burgundy);
}

.nav-brand span {
    color: var(--eh-burgundy);
    font-family: 'Caveat', cursive;
    font-size: 31px;
    font-weight: 700;
    line-height: 1;
}

/* Center Navigation */

.center-nav {
    display: flex;
    justify-content: center;
    align-items: center;

    gap: clamp(13px, 2vw, 27px);
    white-space: nowrap;
}

.center-nav a {
    position: relative;

    padding: 0;

    color: var(--eh-burgundy);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .65px;
    text-transform: uppercase;
    white-space: nowrap;

    transition: color .2s ease;
}

.center-nav a:hover,
.center-nav a.active {
    color: var(--eh-sage);
}

/* Active Navigation Underline */

.center-nav a.active::after {
    content: "";

    position: absolute;
    left: 0;
    right: 0;
    bottom: -8px;

    height: 2px;

    background: var(--eh-dusty);
}

/* Right Navigation Icons */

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

    width: 31px;
    height: 31px;
    min-width: 31px;

    padding: 0;

    border: 0;
    border-radius: 999px;

    background: transparent;
    color: var(--eh-burgundy);

    font-size: 14px;

    transition: .2s ease;
}

.top-icon:hover {
    background: var(--eh-pink);
    color: var(--eh-burgundy);
}

.top-icon .badge {
    font-size: 9px;
}

/* =====================================
   MAIN PAGE CONTAINER
===================================== */

.page-container {
    width: min(1600px, 92%);
    margin: 0 auto;
    padding: 16px 0 18px;
}

/* =====================================
   FRESH BLOOMS-INSPIRED BOOKING HERO
===================================== */

.fresh-booking-hero {
    display: block;
    margin: 0 0 22px;
    padding: 0;

    overflow: hidden;

    background: var(--eh-paper);
    color: var(--eh-burgundy);

    border: 1px solid var(--eh-line);
    box-shadow: 0 8px 24px rgba(85,32,29,.045);
}

/* Hero Heading */

.fresh-hero-heading {
    position: relative;

    padding: 18px 18px 16px;

    text-align: center;

    background:
        radial-gradient(
            circle at 12% 18%,
            rgba(189,133,137,.13) 0 2px,
            transparent 3px
        ),
        radial-gradient(
            circle at 88% 28%,
            rgba(141,147,102,.16) 0 3px,
            transparent 4px
        ),
        var(--eh-paper);
}

/* Small Heading Label */

.fresh-hero-kicker {
    display: flex;
    justify-content: center;
    align-items: center;
    flex-wrap: wrap;

    gap: 10px;
    margin-bottom: 7px;

    color: var(--eh-sage);

    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.35px;
}

.fresh-hero-kicker i {
    display: grid;
    width: 24px;
    height: 24px;

    place-items: center;

    border-radius: 50%;

    background: var(--eh-pink);
    color: var(--eh-burgundy);

    font-size: 11px;
}

/* Main Hero Heading */

.fresh-hero-heading h1 {
    margin: 0;

    color: var(--eh-burgundy);

    font-family: 'Nunito', sans-serif;
    font-size: clamp(34px, 5vw, 58px);
    font-weight: 1000;

    line-height: .9;
    letter-spacing: -2.2px;
    text-transform: uppercase;
}

.fresh-hero-heading h1 span {
    color: var(--eh-sage);
}

.fresh-hero-heading > p {
    margin: 9px 0 11px;

    color: var(--eh-muted);

    font-family: Georgia, 'Times New Roman', serif;
    font-size: 13px;
    font-style: italic;
}

/* Hero Buttons */

.fresh-hero-actions {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;

    gap: 9px;
}

.fresh-hero-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;

    min-height: 32px;
    padding: 8px 13px;

    background: var(--eh-burgundy);
    color: var(--eh-paper);

    font-size: 8px;
    font-weight: 900;
    letter-spacing: .8px;

    transition: .2s ease;
}

.fresh-hero-button:hover {
    background: var(--eh-sage);
    color: white;
    transform: translateY(-2px);
}

/* Booking Count */

.fresh-hero-actions .hero-count {
    display: inline-flex;
    align-items: center;
    gap: 8px;

    min-width: 0;
    padding: 6px 11px;

    background: var(--eh-butter);
    color: var(--eh-burgundy);

    text-align: left;
}

.fresh-hero-actions .hero-count strong {
    display: inline-block;

    font-family: Georgia, serif;
    font-size: 19px;
    line-height: 1;
}

.fresh-hero-actions .hero-count span {
    display: inline-block;

    margin: 0;

    font-size: 7px;
    font-weight: 900;
    letter-spacing: .9px;
}

/* Hero Photograph */

.fresh-hero-photo {
    position: relative;

    height: clamp(155px, 20vw, 230px);

    overflow: hidden;

    background: var(--eh-sage);
}

.fresh-hero-photo img {
    display: block;

    width: 100%;
    height: 100%;

    object-fit: cover;
    object-position: center 43%;
}

/* Image Overlay */

.fresh-photo-shade {
    position: absolute;
    inset: 0;

    background: linear-gradient(
        90deg,
        rgba(35,39,21,.62),
        rgba(35,39,21,.12) 62%,
        rgba(35,39,21,.05)
    );
}

/* Photo Caption */

.fresh-photo-caption {
    position: absolute;

    left: 4%;
    bottom: 18px;

    display: flex;
    flex-direction: column;
    gap: 4px;

    color: #fffdf8;

    text-shadow: 0 2px 10px rgba(0,0,0,.25);
}

.fresh-photo-caption span {
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.8px;
}

.fresh-photo-caption strong {
    font-family: Georgia, 'Times New Roman', serif;
    font-size: clamp(20px, 2.5vw, 30px);
    font-weight: 500;
}

/* Decorative Photo Stamp */

.fresh-photo-stamp {
    position: absolute;

    right: 4%;
    top: 16px;

    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 5px;

    width: 72px;
    height: 72px;

    border: 1px dashed rgba(85,32,29,.65);
    border-radius: 50%;

    background: var(--eh-pink);
    color: var(--eh-burgundy);

    text-align: center;

    transform: rotate(9deg);

    box-shadow: 0 5px 15px rgba(0,0,0,.12);
}

.fresh-photo-stamp i {
    font-size: 19px;
}

.fresh-photo-stamp span {
    font-size: 7px;
    font-weight: 1000;
    letter-spacing: 1px;
    line-height: 1.2;
}

/* Bottom Ticker */

.fresh-hero-ticker {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;

    gap: 10px;
    min-height: 27px;

    padding: 6px 10px;

    background: var(--eh-sage);
    color: var(--eh-paper);

    font-size: 7px;
    font-weight: 900;
    letter-spacing: 1.25px;

    text-align: center;
}

.fresh-hero-ticker b {
    color: var(--eh-butter);
    font-size: 10px;
}

/* =====================================
   BOOKING HISTORY CARD
===================================== */

.booking-card {
    padding: 24px 25px 18px;

    background: var(--eh-paper);

    border: 1px solid var(--eh-line);
    border-radius: 0;

    box-shadow: 0 6px 20px rgba(85,32,29,.04);
}

.card-heading {
    display: flex;
    justify-content: space-between;
    align-items: end;
    flex-wrap: wrap;

    gap: 12px;

    margin-bottom: 20px;
    padding-bottom: 16px;

    border-bottom: 1px solid var(--eh-line);
}

.card-heading h4 {
    margin: 0;

    color: var(--eh-burgundy);

    font-family: Georgia, 'Times New Roman', serif;
    font-size: 25px;
    font-weight: 500;
}

.card-heading p {
    margin: 5px 0 0;

    color: var(--eh-muted);
    font-size: 11px;
}

.booking-count {
    display: inline-flex;
    align-items: center;
    gap: 7px;

    padding: 8px 13px;

    background: var(--eh-pink);
    color: var(--eh-burgundy);

    font-size: 10px;
    font-weight: 900;
    letter-spacing: .4px;
}

/* =====================================
   BOOKING TABLE
===================================== */

.table-responsive {
    overflow-x: auto;
}

.table {
    --bs-table-bg: transparent;
    --bs-table-color: var(--eh-ink);

    margin-bottom: 0;

    vertical-align: middle;
    min-width: 1050px;
}

/* Table Header */

.table thead th {
    padding: 14px 12px;

    background: #f3ebe5;
    color: #49677f;

    border-bottom: 1px solid var(--eh-line);

    font-size: 9px;
    font-weight: 900;
    letter-spacing: .75px;
    text-transform: uppercase;

    white-space: nowrap;
}

.table thead th:first-child {
    padding-left: 16px;
}

/* Table Body */

.table tbody td {
    padding: 16px 12px;

    color: var(--eh-muted);

    border-bottom: 1px solid #e3d5cc;

    font-size: 11px;
}

.table tbody tr:last-child td {
    border-bottom: 0;
}

.table tbody tr:hover {
    background: #fff8f2;
}

/* Table Content */

.booking-id {
    color: var(--eh-burgundy);
    font-weight: 900;
}

.service-name {
    color: var(--eh-burgundy);
    font-family: Georgia, serif;
    font-size: 14px;
    font-weight: 500;
}

.provider-name {
    color: var(--eh-ink);
    font-weight: 800;
}

.location-cell {
    min-width: 140px;
}

.date-cell,
.amount-cell {
    white-space: nowrap;
}

.amount-cell {
    color: var(--eh-burgundy) !important;
    font-weight: 900;
}

/* =====================================
   BOOKING AND PAYMENT STATUS
===================================== */

.status-badge {
    display: inline-block;

    padding: 6px 10px;

    border-radius: 0;

    font-size: 9px;
    font-weight: 900;

    white-space: nowrap;
}

/* Booking Status */

.status-confirmed,
.status-completed,
.payment-paid {
    background: #e1e8d5;
    color: #53633b;
}

.status-pending,
.payment-unpaid {
    background: #f3e5b8;
    color: #80621c;
}

.status-in-progress {
    background: var(--eh-blue);
    color: #4d6287;
}

.status-cancelled,
.payment-failed {
    background: #f2d9d6;
    color: #984e4b;
}

.status-default,
.payment-default {
    background: #eee8e1;
    color: #74655e;
}

/* =====================================
   ACTION BUTTONS
===================================== */

.action-buttons {
    display: flex;
    flex-direction: column;
    align-items: flex-start;

    gap: 7px;
    min-width: 125px;
}

.payment-button,
.review-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;

    padding: 8px 11px;

    border-radius: 0;

    font-size: 10px;
    font-weight: 900;

    white-space: nowrap;

    transition: .2s ease;
}

/* Payment */

.payment-button {
    background: var(--eh-burgundy);
    color: var(--eh-paper);
}

.payment-button:hover {
    background: var(--eh-sage);
    color: white;
}

/* Review */

.review-button {
    background: var(--eh-butter);
    color: var(--eh-burgundy);
}

.review-button:hover {
    background: var(--eh-pink);
    color: var(--eh-burgundy);
}

/* Paid */

.paid-text {
    display: inline-flex;
    align-items: center;
    gap: 6px;

    color: #66794a;

    font-size: 10px;
    font-weight: 900;
}

/* Reviewed */

.reviewed-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;

    padding: 7px 10px;

    background: var(--eh-pink);
    color: var(--eh-burgundy);

    font-size: 9px;
    font-weight: 900;
}

.no-action {
    color: #9a8980;
    font-size: 10px;
}

/* =====================================
   EMPTY STATE
===================================== */

.empty-state {
    padding: 45px 15px;
    text-align: center;
}

.empty-icon {
    display: flex;
    align-items: center;
    justify-content: center;

    width: 66px;
    height: 66px;

    margin: 0 auto 14px;

    border-radius: 50%;

    background: var(--eh-pink);
    color: var(--eh-burgundy);

    font-size: 27px;
}

.empty-state h5 {
    margin: 0 0 7px;

    color: var(--eh-burgundy);

    font-family: Georgia, serif;
    font-size: 22px;
    font-weight: 500;
}

.empty-state p {
    margin-bottom: 17px;

    color: var(--eh-muted);
    font-size: 11px;
}

.browse-button {
    display: inline-flex;
    align-items: center;
    gap: 8px;

    padding: 10px 15px;

    background: var(--eh-burgundy);
    color: var(--eh-paper);

    font-size: 10px;
    font-weight: 900;
}

.browse-button:hover {
    background: var(--eh-sage);
    color: white;
}

/* =====================================
   COMPACT FOOTER
   MATCH DASHBOARD
===================================== */

.dashboard-footer {
    width: 92%;

    margin: 10px auto 0;
    padding: 15px 10px 18px;

    border-top: 1px solid var(--eh-line);

    color: var(--eh-muted);

    text-align: center;

    font-size: 9px;
    letter-spacing: 1.2px;
    line-height: 1.5;
}

/* =====================================
   RESPONSIVE NAVIGATION
===================================== */

@media (max-width: 850px) {

    .topbar {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;

        gap: 10px;
        padding: 11px 18px;
    }

    .center-nav {
        order: 3;

        width: 100%;

        justify-content: center;
        flex-wrap: wrap;

        gap: 12px 20px;

        padding: 5px 0 3px;
    }

    .top-actions {
        margin-left: auto;
    }
}

/* =====================================
   TABLET RESPONSIVE
===================================== */

@media (max-width: 800px) {

    .page-container {
        width: 93%;
        padding-top: 14px;
    }

    .fresh-hero-heading {
        padding: 17px 14px 15px;
    }

    .fresh-hero-heading h1 {
        font-size: clamp(34px, 7vw, 52px);
    }

    .fresh-hero-photo {
        height: 195px;
    }

    .booking-card {
        padding: 18px 15px;
    }
}

/* =====================================
   MOBILE RESPONSIVE
===================================== */

@media (max-width: 600px) {

    .nav-brand span {
        font-size: 30px;
    }

    .center-nav {
        gap: 10px 14px;
    }

    .center-nav a {
        font-size: 9px;
    }
}

@media (max-width: 520px) {

    .topbar {
        min-height: 62px;
        padding: 9px 4%;
    }

    .nav-brand span {
        font-size: 30px;
    }

    .nav-brand i {
        font-size: 20px;
    }

    .top-icon {
        width: 32px;
        height: 32px;
        min-width: 32px;
    }

    .center-nav {
        gap: 10px 14px;
    }

    .center-nav a {
        font-size: 9px;
    }

    .page-container {
        width: 92%;
    }

    .fresh-hero-kicker {
        gap: 7px;
        font-size: 7px;
        letter-spacing: 1px;
    }

    .fresh-hero-kicker i {
        width: 22px;
        height: 22px;
    }

    .fresh-hero-heading h1 {
        font-size: clamp(32px, 10vw, 45px);
        letter-spacing: -1.6px;
    }

    .fresh-hero-heading > p {
        max-width: 280px;
        margin: 9px auto 12px;
        font-size: 12px;
    }

    .fresh-hero-photo {
        height: 170px;
    }

    .fresh-photo-stamp {
        width: 60px;
        height: 60px;

        top: 10px;
        right: 10px;
    }

    .fresh-photo-stamp i {
        font-size: 16px;
    }

    .fresh-photo-stamp span {
        font-size: 6px;
    }

    .fresh-photo-caption {
        left: 14px;
        bottom: 13px;
    }

    .fresh-photo-caption strong {
        font-size: 21px;
    }

    .fresh-hero-ticker {
        gap: 6px;
        font-size: 6px;
        letter-spacing: .8px;
    }

    .booking-card {
        padding: 17px 13px 14px;
    }

    .card-heading {
        align-items: flex-start;
    }

    .card-heading h4 {
        font-size: 21px;
    }
}

@media (max-width: 380px) {

    .topbar {
        padding-right: 12px;
        padding-left: 12px;
    }

    .center-nav {
        justify-content: flex-start;
    }
}

    
/* EASEHOME CUSTOMER ANNOUNCEMENT BAR: slow continuous right-to-left loop */
.customer-announcement {
    width: 100%;
    height: 36px;
    min-height: 36px;
    overflow: hidden;
    background: linear-gradient(90deg, #4b2a24, #65483f 55%, #49677f);
    color: #fff8f2;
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
.customer-announcement-item i { color: #c8d9e8; font-size: 13px; flex: 0 0 auto; }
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

/* Final navigation styles matched to customer/dashboard.php */
.topbar {
    min-height: 57px !important;
    padding: 7px 4.5% !important;
    background: #fffcf8 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
.topbar .nav-brand,
.topbar .nav-brand span,
.topbar .nav-brand i {
    color: #4b2a24 !important;
}
.topbar .nav-brand span {
    font-size: 31px !important;
}
.topbar .center-nav a {
    color: #4b2a24 !important;
    font-size: 9px !important;
    letter-spacing: .65px !important;
}
.topbar .center-nav a:hover,
.topbar .center-nav a.active {
    color: #49677f !important;
}
.topbar .center-nav a.active::after {
    background: #a96f68 !important;
}
.topbar .top-actions .top-icon {
    width: 31px !important;
    height: 31px !important;
    min-width: 31px !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e7c9c5 !important;
    color: #4b2a24 !important;
    box-shadow: none !important;
}
.topbar .top-actions .top-icon:hover {
    background: #c8d9e8 !important;
    color: #4b2a24 !important;
}
.topbar .top-actions .top-icon i { font-size: 15px !important; }

@media (max-width: 1100px) {
    .topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .topbar .center-nav { gap: 13px !important; }
}
@media (max-width: 850px) {
    .topbar {
        display: flex !important;
        flex-wrap: wrap !important;
        justify-content: space-between !important;
        min-height: auto !important;
        padding: 11px 18px !important;
        gap: 12px !important;
    }
    .topbar .center-nav {
        order: 3 !important;
        width: 100% !important;
        justify-content: center !important;
        flex-wrap: wrap !important;
        gap: 12px 20px !important;
        padding: 5px 0 3px !important;
    }
    .topbar .top-actions { margin-left: auto !important; }
}
@media (max-width: 600px) {
    .topbar .center-nav { gap: 10px 14px !important; }
    .topbar .center-nav a { font-size: 9px !important; }
    .topbar .top-actions { gap: 4px !important; }
}


/* Rounded corners for booking page cards and controls */
.fresh-booking-hero {
    border-radius: 18px;
}

.booking-card {
    border-radius: 18px;
}

.booking-count,
.status-badge,
.reviewed-badge {
    border-radius: 999px;
}

.payment-button,
.review-button,
.browse-button,
.fresh-hero-button {
    border-radius: 999px;
}

.table-responsive {
    border-radius: 12px;
}



/* Notification dropdown: matching the brown and soft blue theme */
.notification-dropdown-wrapper { position: relative; }
.notification-toggle { cursor: pointer; }
.notification-menu {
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
.notification-menu-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 15px 17px 12px;
    color: #4e3629;
    font: 900 13px 'Nunito', sans-serif;
    border-bottom: 1px solid #e4e6ec;
    background: #f7f8fb;
}
.notification-menu-heading small { color: #71839b; font-size: 10px; }
.notification-menu-list { max-height: 330px; overflow-y: auto; background: #fffdf8; }
.notification-menu-item {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 15px;
    color: #4e3629;
    text-decoration: none;
    border-bottom: 1px solid #e9eaf0;
    white-space: normal;
}
.notification-menu-item:hover,
.notification-menu-item.unread { background: #f1f4f8; color: #4e3629; }
.notification-menu-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 30px;
    width: 30px;
    height: 30px;
    border-radius: 50%;
    background: #e5e9f0;
    color: #61758f;
}
.notification-menu-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; gap: 3px; }
.notification-menu-copy strong { font-size: 11px; font-weight: 900; color: #4e3629; }
.notification-menu-copy span { color: #786b64; font-size: 10px; line-height: 1.45; overflow-wrap: anywhere; }
.notification-menu-copy small { color: #8995a6; font-size: 9px; }
.notification-unread-dot { width: 7px; height: 7px; flex: 0 0 7px; margin-top: 5px; border-radius: 50%; background: #8295ad; }
.notification-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 7px;
    padding: 25px 15px;
    color: #786b64;
    font: 11px 'Nunito', sans-serif;
}
.notification-empty i { color: #71839b; font-size: 21px; }
.notification-view-all {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 7px;
    padding: 12px;
    color: #4e3629;
    background: #e9edf3;
    font: 800 10px 'Nunito', sans-serif;
    text-decoration: none;
}
.notification-view-all:hover { color: #344b66; background: #dce3ed; }
@media (max-width: 480px) {
    .notification-menu {
        position: fixed !important;
        top: 62px !important;
        right: 12px !important;
        left: auto !important;
        transform: none !important;
    }
}

    

/* =========================================================
   CUSTOMER DASHBOARD THEME MATCH
   Soft Jungle, Peony, Lavender & Sky palette
   Visual overrides only; booking functionality is unchanged.
========================================================= */
:root {
    --eh-cream: #fbf8f1;
    --eh-paper: #fffdf9;
    --eh-burgundy: #4e3629;
    --eh-ink: #4e3629;
    --eh-muted: #81766f;
    --eh-pink: #f0d9dc;
    --eh-dusty: #b77d83;
    --eh-butter: #dce8d7;
    --eh-sage: #6f856b;
    --eh-blue: #dce7f2;
    --eh-line: #e9e3dc;
}
html, body {
    background:
        radial-gradient(ellipse at 5% 12%, rgba(220,232,215,.62), transparent 31%),
        radial-gradient(ellipse at 95% 18%, rgba(240,217,220,.48), transparent 29%),
        radial-gradient(ellipse at 88% 90%, rgba(220,231,242,.58), transparent 32%),
        #fbf8f1 !important;
    background-attachment: fixed !important;
}
body { color: #4e3629; }

/* The dashboard-style split hero */
.page-container {
    width: min(1480px, 92%);
    padding-top: 24px;
    padding-bottom: 28px;
}
.fresh-booking-hero {
    display: grid;
    grid-template-columns: minmax(0, 1.04fr) minmax(0, .96fr);
    grid-template-areas:
        "copy photo"
        "ticker ticker";
    gap: 0;
    overflow: hidden;
    margin-bottom: 24px;
    border: 1px solid rgba(118,133,112,.18);
    border-radius: 24px;
    background: rgba(255,253,249,.94);
    box-shadow: 0 12px 34px rgba(78,54,41,.075);
}
.fresh-hero-heading {
    grid-area: copy;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    min-height: 310px;
    padding: clamp(28px, 4vw, 54px);
    text-align: left;
    background:
        radial-gradient(circle at 12% 15%, rgba(240,217,220,.55), transparent 29%),
        radial-gradient(circle at 88% 90%, rgba(220,232,215,.58), transparent 32%),
        #fffdf9;
}
.fresh-hero-kicker {
    justify-content: flex-start;
    gap: 9px;
    margin-bottom: 17px;
    color: #71856d;
    font-size: 9px;
    letter-spacing: 1.25px;
}
.fresh-hero-kicker i {
    width: 30px;
    height: 30px;
    background: #f0d9dc;
    color: #4e3629;
    font-size: 13px;
}
.fresh-hero-heading h1 {
    max-width: 560px;
    color: #4e3629;
    font-size: clamp(34px, 4.1vw, 53px);
    font-weight: 900;
    line-height: 1.06;
    letter-spacing: -1.8px;
    text-transform: none;
}
.fresh-hero-heading h1 span { color: #71856d; }
.fresh-hero-heading > p {
    max-width: 430px;
    margin: 15px 0 21px;
    color: #81766f;
    font-family: 'Nunito', sans-serif;
    font-size: 13px;
    font-style: normal;
    line-height: 1.75;
}
.fresh-hero-actions {
    justify-content: flex-start;
    gap: 12px;
}
.fresh-hero-button {
    min-height: 40px;
    padding: 10px 17px;
    border-radius: 999px;
    background: #4e3629;
    color: #fffdf9;
    font-size: 9px;
    letter-spacing: .55px;
}
.fresh-hero-button:hover { background: #71856d; }
.fresh-hero-actions .hero-count {
    gap: 9px;
    padding: 7px 13px;
    border: 1px solid #dce8d7;
    border-radius: 14px;
    background: #edf3e9;
}
.fresh-hero-actions .hero-count strong {
    color: #4e3629;
    font-family: 'Nunito', sans-serif;
    font-size: 22px;
    font-weight: 900;
}
.fresh-hero-actions .hero-count span {
    color: #71856d;
    font-size: 8px;
}
.fresh-hero-photo {
    grid-area: photo;
    height: 100%;
    min-height: 310px;
    background: #dce8d7;
}
.fresh-hero-photo img {
    min-height: 310px;
    object-position: center;
}
.fresh-photo-shade {
    background: linear-gradient(0deg, rgba(42,48,37,.38), transparent 65%);
}
.fresh-photo-caption { left: 7%; bottom: 25px; }
.fresh-photo-caption span { font-size: 9px; letter-spacing: 1.5px; }
.fresh-photo-caption strong {
    font-size: clamp(20px, 2.5vw, 29px);
}
.fresh-photo-stamp {
    top: 20px;
    right: 20px;
    width: 76px;
    height: 76px;
    border: 1px solid rgba(255,255,255,.75);
    background: #f0d9dc;
}
.fresh-hero-ticker {
    grid-area: ticker;
    min-height: 35px;
    padding: 9px 14px;
    gap: 14px;
    background: #71856d;
    color: #fffdf9;
    font-size: 8px;
    letter-spacing: 1.15px;
}
.fresh-hero-ticker b { color: #f0d9dc; }

/* Dashboard-style content card */
.booking-card {
    padding: clamp(18px, 2.5vw, 30px);
    border: 1px solid rgba(118,133,112,.18);
    border-radius: 22px;
    background: rgba(255,253,249,.96);
    box-shadow: 0 10px 30px rgba(78,54,41,.06);
}
.card-heading {
    align-items: center;
    margin-bottom: 18px;
    padding-bottom: 17px;
    border-bottom: 1px solid #ece6df;
}
.card-heading h4 {
    font-family: 'Nunito', sans-serif;
    font-size: 22px;
    font-weight: 900;
    letter-spacing: -.45px;
}
.card-heading p { font-size: 12px; }
.booking-count {
    padding: 9px 14px;
    border: 1px solid #ead5d8;
    border-radius: 999px;
    background: #f7e9e9;
    color: #765157;
    font-size: 10px;
}
.table-responsive {
    overflow-x: auto;
    border: 1px solid #ece6df;
    border-radius: 15px;
    background: #fffdf9;
}
.table { min-width: 1080px; }
.table thead th {
    padding: 14px 13px;
    background: #f1f4ee;
    color: #657b62;
    border-bottom: 1px solid #e4e9df;
    font-size: 9px;
    letter-spacing: .8px;
}
.table tbody td {
    padding: 15px 13px;
    color: #81766f;
    border-bottom: 1px solid #eee9e3;
    font-size: 11px;
}
.table tbody tr:hover { background: #fbf8f4; }
.booking-id { color: #71856d; }
.service-name {
    color: #4e3629;
    font-family: 'Nunito', sans-serif;
    font-size: 13px;
    font-weight: 900;
}
.provider-name { color: #5e554f; }
.amount-cell { color: #4e3629 !important; }
.status-badge {
    padding: 6px 10px;
    border-radius: 999px;
    font-size: 9px;
}
.status-confirmed, .status-completed, .payment-paid {
    background: #e5eee1;
    color: #587052;
}
.status-pending, .payment-unpaid {
    background: #f8efd5;
    color: #8b7138;
}
.status-in-progress {
    background: #e3ebf5;
    color: #5b7390;
}
.status-cancelled, .payment-failed {
    background: #f5e2e1;
    color: #9a5f5d;
}
.status-default, .payment-default {
    background: #efede9;
    color: #756d66;
}
.payment-button, .review-button {
    border-radius: 999px;
    padding: 8px 12px;
    font-size: 10px;
}
.payment-button { background: #4e3629; color: #fffdf9; }
.payment-button:hover { background: #71856d; }
.review-button { background: #e3ebf5; color: #4e617b; }
.review-button:hover { background: #f0d9dc; color: #4e3629; }
.paid-text { color: #66805e; }
.reviewed-badge {
    border-radius: 999px;
    background: #f7e9e9;
    color: #765157;
}
.empty-icon { background: #e5eee1; color: #71856d; }
.empty-state h5 {
    font-family: 'Nunito', sans-serif;
    font-weight: 900;
}
.browse-button {
    border-radius: 999px;
    background: #4e3629;
}
.browse-button:hover { background: #71856d; }
.dashboard-footer {
    margin-top: 24px;
    border-top-color: rgba(118,133,112,.2);
    color: #8a7d74;
}

/* Retain the same navigation, with the dashboard's softer surfaces */
.topbar {
    background: rgba(255,253,249,.97) !important;
    border-bottom: 1px solid #e9e3dc !important;
    box-shadow: 0 3px 14px rgba(78,54,41,.035) !important;
}
.topbar .top-actions .top-icon {
    background: #f0dfe0 !important;
}
.topbar .top-actions .top-icon:hover {
    background: #dce7f2 !important;
}
.customer-announcement {
    background: linear-gradient(90deg, #4e3629, #71856d 58%, #7186a0);
}
.customer-announcement-item i { color: #e7d6d9; }

/* Mobile layout */
@media (max-width: 850px) {
    .fresh-booking-hero {
        grid-template-columns: 1fr;
        grid-template-areas: "copy" "photo" "ticker";
    }
    .fresh-hero-heading {
        min-height: 0;
        padding: 30px 26px;
    }
    .fresh-hero-photo, .fresh-hero-photo img { min-height: 220px; }
}
@media (max-width: 520px) {
    .page-container { width: 92%; padding-top: 16px; }
    .fresh-hero-heading { padding: 25px 20px; }
    .fresh-hero-heading h1 {
        font-size: clamp(31px, 9vw, 42px);
        line-height: 1.08;
        letter-spacing: -1.2px;
    }
    .fresh-hero-heading > p { font-size: 12px; }
    .fresh-hero-actions { align-items: flex-start; }
    .fresh-hero-photo, .fresh-hero-photo img { min-height: 190px; }
    .booking-card { padding: 17px 13px; }
    .card-heading h4 { font-size: 20px; }
    .booking-count { font-size: 9px; }
}


/* Dashboard palette correction: balanced cream, burgundy, yellow, pink,
   olive and blue-grey instead of a predominantly green treatment. */
:root {
    --eh-cream: #fff8e9;
    --eh-paper: #fffdf8;
    --eh-burgundy: #55201d;
    --eh-ink: #55201d;
    --eh-muted: #88766e;
    --eh-pink: #e9c9c6;
    --eh-dusty: #b77c78;
    --eh-yellow: #f0e5bd;
    --eh-olive: #8e936b;
    --eh-bluegray: #dfe4eb;
    --eh-line: #e8dfd2;
    --eh-sage: #8e936b;
    --eh-blue: #dfe4eb;
    --eh-butter: #f0e5bd;
}
html, body { background: #fff8e9 !important; }
body { color: #55201d; }
.fresh-booking-hero,
.booking-card {
    background: #fffdf8;
    border-color: #e8dfd2;
}
.fresh-hero-heading {
    background:
        radial-gradient(circle at 12% 18%, rgba(233,201,198,.22) 0 2px, transparent 3px),
        radial-gradient(circle at 88% 28%, rgba(240,229,189,.42) 0 3px, transparent 4px),
        #fffdf8;
}
.fresh-hero-heading h1,
.fresh-hero-heading h1 span { color: #55201d; }
.fresh-hero-heading h1 span { text-decoration: underline; text-decoration-color: #e9c9c6; text-decoration-thickness: 5px; text-underline-offset: 5px; }
.fresh-hero-kicker { color: #8e936b; }
.fresh-hero-kicker i {
    background: #e9c9c6;
    color: #55201d;
}
.fresh-hero-button,
.browse-button,
.payment-button {
    background: #55201d;
    color: #fffdf8;
}
.fresh-hero-button:hover,
.browse-button:hover,
.payment-button:hover { background: #8e936b; color: #fff; }
.fresh-hero-actions .hero-count {
    background: #f0e5bd;
    color: #55201d;
    border: 1px solid #e2d19a;
    border-radius: 999px;
}
.fresh-hero-photo { background: #dfe4eb; }
.fresh-photo-stamp {
    background: #e9c9c6;
    color: #55201d;
    border-color: rgba(85,32,29,.45);
}
.fresh-hero-ticker {
    background: #55201d;
    color: #fff8e9;
}
.fresh-hero-ticker b { color: #f0e5bd; }
.booking-count {
    background: #f0dfe0;
    color: #55201d;
    border: 1px solid #e9c9c6;
}
.card-heading h4 { color: #55201d; }
.table thead th {
    background: #dfe4eb;
    color: #55201d;
    border-color: #d1d8e2;
}
.table tbody tr:hover { background: #fff8e9; }
.table tbody td { border-color: #eee5da; }
.service-name, .booking-id, .amount-cell { color: #55201d !important; }
.provider-name { color: #6c5147; }
.status-confirmed, .status-completed, .payment-paid {
    background: #e8eadb;
    color: #626a43;
}
.status-pending, .payment-unpaid {
    background: #f0e5bd;
    color: #765c22;
}
.status-in-progress {
    background: #dfe4eb;
    color: #52657d;
}
.status-cancelled, .payment-failed {
    background: #f0d9dc;
    color: #8b4b50;
}
.status-default, .payment-default {
    background: #eee8e1;
    color: #74655e;
}
.review-button {
    background: #dfe4eb;
    color: #55201d;
}
.review-button:hover { background: #e9c9c6; color: #55201d; }
.reviewed-badge {
    background: #f0dfe0;
    color: #55201d;
}
.paid-text { color: #687047; }
.empty-icon {
    background: #dfe4eb;
    color: #55201d;
}
.empty-state h5 { color: #55201d; }
.dashboard-footer {
    border-color: #e8dfd2;
    color: #88766e;
}
.customer-announcement {
    background: linear-gradient(90deg, #55201d, #6b3933 58%, #8e936b);
    color: #fff8e9;
}
.customer-announcement-item i { color: #f0e5bd; }
.notification-menu-heading { background: #f0e5bd; color: #55201d; }
.notification-menu-item:hover,
.notification-menu-item.unread { background: #f8eeee; color: #55201d; }
.notification-menu-icon { background: #dfe4eb; color: #52657d; }
.notification-view-all { background: #e9c9c6; color: #55201d; }
.notification-view-all:hover { background: #f0e5bd; color: #55201d; }


/* =========================================================
   CUSTOMER DASHBOARD NOTIFICATION DROPDOWN
   Match the dashboard's cream, burgundy, butter and blush palette.
   Only notification dropdown presentation is changed.
========================================================= */
.topbar .notification-dropdown-wrapper {
    position: relative !important;
    z-index: 1060 !important;
}

.topbar .notification-menu {
    position: absolute !important;
    top: calc(100% + 9px) !important;
    right: 0 !important;
    left: auto !important;
    width: 340px !important;
    max-width: calc(100vw - 24px) !important;
    padding: 0 !important;
    margin: 0 !important;
    overflow: hidden !important;
    border: 1px solid #EADFCF !important;
    border-radius: 16px !important;
    background: #FFFCF8 !important;
    box-shadow: 0 12px 30px rgba(85,32,29,.14) !important;
    z-index: 2000 !important;
}

.topbar .notification-menu-heading {
    display: flex !important;
    justify-content: space-between !important;
    align-items: center !important;
    gap: 10px !important;
    padding: 14px 16px !important;
    border: 0 !important;
    border-bottom: 1px solid #EADFCF !important;
    background: #F0E5BD !important;
    color: #55201D !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 12px !important;
    font-weight: 900 !important;
}

.topbar .notification-menu-heading span {
    color: #55201D !important;
    font-size: 12px !important;
    font-weight: 900 !important;
}

.topbar .notification-menu-heading small {
    padding: 4px 8px !important;
    border-radius: 999px !important;
    background: #FFFCF8 !important;
    color: #8B7168 !important;
    font-size: 9px !important;
    font-weight: 800 !important;
}

.topbar .notification-menu-list {
    max-height: 320px !important;
    overflow-x: hidden !important;
    overflow-y: auto !important;
    background: #FFFCF8 !important;
}

.topbar .notification-menu-item {
    display: flex !important;
    align-items: flex-start !important;
    gap: 10px !important;
    width: 100% !important;
    padding: 13px 15px !important;
    border: 0 !important;
    border-bottom: 1px solid #EEE4D7 !important;
    border-radius: 0 !important;
    background: #FFFCF8 !important;
    color: #55201D !important;
    text-decoration: none !important;
    white-space: normal !important;
    transition: background .2s ease !important;
}

.topbar .notification-menu-item:last-child {
    border-bottom: 0 !important;
}

.topbar .notification-menu-item:hover {
    background: #F5EDDF !important;
    color: #55201D !important;
}

.topbar .notification-menu-item.unread {
    background: #F4EADB !important;
    color: #55201D !important;
    box-shadow: inset 3px 0 #BD8589 !important;
}

.topbar .notification-menu-item.unread:hover {
    background: #EFE2D3 !important;
}

.topbar .notification-menu-icon {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    flex: 0 0 32px !important;
    width: 32px !important;
    height: 32px !important;
    margin-top: 1px !important;
    border-radius: 50% !important;
    background: #E9C9C6 !important;
    color: #55201D !important;
    font-size: 13px !important;
}

.topbar .notification-menu-copy {
    display: flex !important;
    flex: 1 1 auto !important;
    min-width: 0 !important;
    flex-direction: column !important;
    gap: 4px !important;
}

.topbar .notification-menu-copy strong {
    color: #55201D !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    line-height: 1.35 !important;
}

.topbar .notification-menu-copy span {
    color: #6F5A50 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    line-height: 1.5 !important;
    overflow-wrap: anywhere !important;
}

.topbar .notification-menu-copy small {
    color: #9A867C !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
}

.topbar .notification-unread-dot {
    flex: 0 0 7px !important;
    width: 7px !important;
    height: 7px !important;
    margin: 5px 1px 0 0 !important;
    border-radius: 50% !important;
    background: #BD8589 !important;
}

.topbar .notification-empty {
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    gap: 8px !important;
    padding: 28px 15px !important;
    background: #FFFCF8 !important;
    color: #8B7168 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 11px !important;
}

.topbar .notification-empty i {
    color: #8E936B !important;
    font-size: 22px !important;
}

.topbar .notification-view-all {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: 7px !important;
    padding: 12px 14px !important;
    border-top: 1px solid #EADFCF !important;
    background: #DFE4EB !important;
    color: #55201D !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-decoration: none !important;
    transition: background .2s ease !important;
}

.topbar .notification-view-all:hover {
    background: #E9C9C6 !important;
    color: #55201D !important;
}

@media (max-width: 480px) {
    .topbar .notification-menu {
        position: fixed !important;
        top: 62px !important;
        right: 12px !important;
        left: auto !important;
        width: calc(100vw - 24px) !important;
        max-width: calc(100vw - 24px) !important;
        margin: 0 !important;
        transform: none !important;
    }
}


</style>


<style id="dashboard-notification-reference">
/* Notification dropdown matched to the supplied screenshot */
.notification-dropdown-wrapper { position: relative !important; z-index: 1100 !important; }
.notification-toggle { cursor: pointer !important; }
.notification-menu {
    width: 425px !important;
    max-width: calc(100vw - 24px) !important;
    padding: 0 !important;
    margin-top: 4px !important;
    border: 1px solid #d9dce5 !important;
    border-radius: 18px !important;
    background: #fffdf8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
    overflow: hidden !important;
    z-index: 1100 !important;
}
.notification-menu-heading {
    display: flex !important; justify-content: space-between !important; align-items: center !important;
    min-height: 57px !important; padding: 15px 22px 13px !important;
    color: #4e3629 !important; font: 900 15px 'Nunito',sans-serif !important;
    border-bottom: 1px solid #e4e6ec !important; background: #f7f8fb !important;
}
.notification-menu-heading small { color: #71839b !important; font-size: 12px !important; font-weight: 900 !important; }
.notification-menu-list { max-height: 412px !important; overflow-y: auto !important; background: #fffdf8 !important; }
.notification-menu-list::-webkit-scrollbar { width: 9px; }
.notification-menu-list::-webkit-scrollbar-track { background: #fffdf8; }
.notification-menu-list::-webkit-scrollbar-thumb { background: #929292; border-radius: 10px; border: 1px solid #fffdf8; }
.notification-menu-item {
    display: flex !important; align-items: flex-start !important; gap: 12px !important;
    padding: 15px 19px !important; min-height: 125px !important;
    color: #4e3629 !important; text-decoration: none !important;
    border-bottom: 1px solid #e9eaf0 !important; white-space: normal !important;
}
.notification-menu-item:hover { background: #f7f8fb !important; color: #4e3629 !important; }
.notification-menu-item.unread { background: #f0f3f8 !important; color: #4e3629 !important; }
.notification-menu-icon {
    display: flex !important; align-items: center !important; justify-content: center !important;
    flex: 0 0 48px !important; width: 48px !important; height: 48px !important;
    margin-top: 1px !important; border-radius: 50% !important;
    background: #e5e9f0 !important; color: #71839b !important; font-size: 20px !important;
}
.notification-menu-copy { display: flex !important; flex: 1 1 auto !important; min-width: 0 !important; flex-direction: column !important; gap: 4px !important; }
.notification-menu-copy strong { font-size: 13px !important; line-height: 1.35 !important; font-weight: 900 !important; color: #4e3629 !important; }
.notification-menu-copy span { color: #81766f !important; font-size: 12px !important; line-height: 1.45 !important; overflow-wrap: anywhere !important; }
.notification-menu-copy small { color: #899bb3 !important; font-size: 11px !important; line-height: 1.35 !important; }
.notification-unread-dot { width: 9px !important; height: 9px !important; flex: 0 0 9px !important; margin: 7px 0 0 3px !important; border-radius: 50% !important; background: #8295ad !important; }
.notification-read-status, .notification-mark-status {
    display: inline-flex !important; align-items: center !important; gap: 6px !important;
    width: fit-content !important; margin-top: 9px !important; padding: 7px 13px !important;
    border-radius: 22px !important; font: 800 11px 'Nunito',sans-serif !important;
}
.notification-read-status { color: #71839b !important; background: #e8edf4 !important; }
.notification-mark-status { color: #71839b !important; background: transparent !important; border: 1px solid #d5dce6 !important; }
.notification-empty { display:flex !important; flex-direction:column !important; align-items:center !important; gap:7px !important; padding:25px 15px !important; color:#786b64 !important; font:11px 'Nunito',sans-serif !important; }
.notification-empty i { color:#71839b !important; font-size:21px !important; }
.notification-view-all {
    display:flex !important; justify-content:center !important; align-items:center !important; gap:9px !important;
    min-height:47px !important; padding:12px !important; color:#4e3629 !important;
    background:#e9edf3 !important; font:900 12px 'Nunito',sans-serif !important; text-decoration:none !important;
}
.notification-view-all:hover { color:#344b66 !important; background:#dce3ed !important; }
@media (max-width: 480px) {
    .notification-menu { position:fixed !important; top:4px !important; right:12px !important; left:auto !important; transform:none !important; width:calc(100vw - 24px) !important; }
}
</style>


<style id="dashboard-blue-notification-colors">
/* Force the exact blue-grey notification palette from dashboard.php */
.topbar .notification-menu { background:#fffdf8 !important; border-color:#d9dce5 !important; }
.topbar .notification-menu-heading { background:#f7f8fb !important; color:#4e3629 !important; border-bottom-color:#e4e6ec !important; }
.topbar .notification-menu-heading span { color:#4e3629 !important; }
.topbar .notification-menu-heading small { color:#71839b !important; background:transparent !important; }
.topbar .notification-menu-list { background:#fffdf8 !important; }
.topbar .notification-menu-item { background:#fffdf8 !important; color:#4e3629 !important; border-bottom-color:#e9eaf0 !important; }
.topbar .notification-menu-item:hover,
.topbar .notification-menu-item.unread,
.topbar .notification-menu-item.unread:hover { background:#f1f4f8 !important; color:#4e3629 !important; }
.topbar .notification-menu-item.unread { box-shadow:none !important; border-left:0 !important; }
.topbar .notification-menu-icon { background:#e5e9f0 !important; color:#61758f !important; }
.topbar .notification-menu-copy strong { color:#4e3629 !important; }
.topbar .notification-menu-copy span { color:#786b64 !important; }
.topbar .notification-menu-copy small { color:#8995a6 !important; }
.topbar .notification-unread-dot { background:#8295ad !important; }
.topbar .notification-empty { background:#fffdf8 !important; color:#786b64 !important; }
.topbar .notification-empty i { color:#71839b !important; }
.topbar .notification-read-status { background:#e9edf3 !important; color:#61758f !important; }
.topbar .notification-mark-status { background:transparent !important; border-color:#d9dce5 !important; color:#61758f !important; }
.topbar .notification-view-all { background:#e9edf3 !important; color:#4e3629 !important; }
.topbar .notification-view-all:hover { background:#dce3ed !important; color:#344b66 !important; }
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


<!-- =====================================
     NAVIGATION
     MATCH DASHBOARD.PHP
===================================== -->

<header class="topbar">

    <!-- LOGO -->
    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>


    <!-- CENTER NAVIGATION -->
    <nav class="center-nav" aria-label="Customer navigation">

        <a href="dashboard.php">
            Dashboard
        </a>

        <a href="my_requests.php">
            My Requests
        </a>

        <a href="view_quotations.php">
            Quotations
        </a>

        <a href="my_bookings.php" class="active">
            My Bookings
        </a>

        <a href="submit_complaint.php">
            Complaints
        </a>

    </nav>


    <!-- RIGHT ACTION ICONS -->
    <div class="top-actions">
        

        <!-- Notifications dropdown -->
        <div class="dropdown notification-dropdown-wrapper">
            <button
                class="top-icon notification-toggle"
                type="button"
                id="myBookingsNotificationDropdown"
                data-bs-toggle="dropdown"
                data-bs-auto-close="outside"
                aria-expanded="false"
                aria-label="Open notifications"
                title="Notifications"
            >
                <i class="bi bi-bell"></i>
                <?php if ($unread_notifications > 0): ?>
                    <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger">
                        <?php echo $unread_notifications > 99 ? "99+" : $unread_notifications; ?>
                    </span>
                <?php endif; ?>
            </button>

            <div class="dropdown-menu dropdown-menu-end notification-menu" aria-labelledby="myBookingsNotificationDropdown">
                <div class="notification-menu-heading">
                    <span>Notifications</span>
                    <?php if ($unread_notifications > 0): ?>
                        <small><?php echo $unread_notifications; ?> unread</small>
                    <?php endif; ?>
                </div>

                <?php if (!empty($recent_notifications)): ?>
                    <div class="notification-menu-list">
                        <?php foreach ($recent_notifications as $notification): ?>
                            <a
                                class="notification-menu-item <?php echo (int) $notification['is_read'] === 0 ? 'unread' : ''; ?>"
                                href="../notifications.php"
                            >
                                <span class="notification-menu-icon"><i class="bi bi-bell"></i></span>
                                <span class="notification-menu-copy">
                                    <strong><?php echo htmlspecialchars($notification['title'] ?? 'Notification', ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <span><?php echo htmlspecialchars($notification['message'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                                    <small><i class="bi bi-clock"></i> <?php echo !empty($notification['created_at']) ? date('d M Y, h:i A', strtotime($notification['created_at'])) : ''; ?></small>
                                    <?php if ((int) $notification['is_read'] === 0): ?>
                                        <span class="notification-mark-status"><i class="bi bi-check"></i> Mark as Read</span>
                                    <?php else: ?>
                                        <span class="notification-read-status"><i class="bi bi-check2-all"></i> Read</span>
                                    <?php endif; ?>
                                </span>
                                <?php if ((int) $notification['is_read'] === 0): ?>
                                    <i class="notification-unread-dot"></i>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="notification-empty">
                        <i class="bi bi-bell-slash"></i>
                        <span>You have no notifications yet.</span>
                    </div>
                <?php endif; ?>

                <a href="../notifications.php" class="notification-view-all">
                    View all notifications <i class="bi bi-arrow-right"></i>
                </a>
            </div>
        </div>


        <!-- Profile -->
        <a
            href="my_profile.php"
            class="top-icon"
            title="My Profile"
            aria-label="My Profile"
        >
            <i class="bi bi-person"></i>
        </a>


        <!-- Logout -->
        <a
            href="../logout.php"
            class="top-icon"
            title="Log Out"
            aria-label="Log Out"
        >
            <i class="bi bi-box-arrow-right"></i>
        </a>

    </div>

</header>



<!-- =====================================
     MAIN CONTENT
===================================== -->

<div class="page-container">


    <!-- =====================================
         FRESH EDITORIAL BOOKING HERO
    ===================================== -->

    <section class="fresh-booking-hero">


        <!-- HERO HEADING -->
        <div class="fresh-hero-heading">

            <div class="fresh-hero-kicker">

                <span>YOUR EASEHOME BOOKING DESK</span>

                <i class="bi bi-house-heart-fill"></i>

                <span>HOME CARE, MADE SIMPLE</span>

            </div>


            <h1>
                GOOD HOMES.<br>
                <span>WELL CARED FOR.</span>
            </h1>


            <p>
                Your appointments, payments and service reviews,
                all in one place.
            </p>


            <!-- HERO ACTIONS -->
            <div class="fresh-hero-actions">

                <a
                    href="my_requests.php"
                    class="fresh-hero-button"
                >
                    <i class="bi bi-arrow-up-right"></i>
                    VIEW MY REQUESTS
                </a>


                <div class="hero-count">

                    <strong>
                        <?php echo $result->num_rows; ?>
                    </strong>

                    <span>
                        <?php
                        echo $result->num_rows === 1
                            ? "BOOKING"
                            : "BOOKINGS";
                        ?>
                    </span>

                </div>

            </div>

        </div>



        <!-- HERO PHOTO -->
        <div class="fresh-hero-photo">

            <img
                src="../assets/images/easehome_bookings_hero.webp"
                alt="Home maintenance professional installing a shelf in a bright living room"
            >

            <div class="fresh-photo-shade"></div>


            <!-- PHOTO CAPTION -->
            <div class="fresh-photo-caption">

                <span>THE EASEHOME PROMISE</span>

                <strong>Little fixes. Big comfort.</strong>

            </div>


            <!-- DECORATIVE STAMP -->
            <div class="fresh-photo-stamp">

                <i class="bi bi-house-heart-fill"></i>

                <span>
                    CARE<br>
                    FOR HOME
                </span>

            </div>

        </div>



        <!-- BOTTOM TICKER -->
        <div class="fresh-hero-ticker">

            <span>BOOKED WITH CARE</span>

            <b>✳</b>

            <span>RELIABLE HOME SERVICES</span>

            <b>✳</b>

            <span>YOUR HOME, YOUR COMFORT</span>

            <b>✳</b>

            <span>EASEHOME</span>

        </div>

    </section>



    <!-- =====================================
         BOOKING HISTORY
    ===================================== -->

    <div class="booking-card">


        <!-- SECTION HEADING -->
        <div class="card-heading">

            <div>

                <h4>Booking History</h4>

                <p>
                    Keep track of your appointments,
                    payments and service reviews.
                </p>

            </div>


            <span class="booking-count">

                <i class="bi bi-calendar-check"></i>

                <?php echo $result->num_rows; ?> Bookings

            </span>

        </div>



        <!-- TABLE RESPONSIVE -->
        <div class="table-responsive">


            <table class="table align-middle">


                <!-- TABLE HEADER -->
                <thead>

                    <tr>

                        <th>Booking ID</th>

                        <th>Service</th>

                        <th>Provider</th>

                        <th>Location</th>

                        <th>Booking Date</th>

                        <th>Amount</th>

                        <th>Booking Status</th>

                        <th>Payment Status</th>

                        <th>Action</th>

                    </tr>

                </thead>



                <!-- TABLE BODY -->
                <tbody>


                <?php if ($result->num_rows > 0): ?>


                    <?php while ($row = $result->fetch_assoc()): ?>


                        <?php

                        $booking_status = strtolower(
                            $row["booking_status"]
                        );

                        $payment_status = strtolower(
                            $row["payment_status"] ?? "unpaid"
                        );


                        // BOOKING STATUS STYLE

                        $booking_badge = "status-default";

                        if ($booking_status === "confirmed") {

                            $booking_badge = "status-confirmed";

                        } elseif ($booking_status === "pending") {

                            $booking_badge = "status-pending";

                        } elseif ($booking_status === "in_progress") {

                            $booking_badge = "status-in-progress";

                        } elseif ($booking_status === "completed") {

                            $booking_badge = "status-completed";

                        } elseif ($booking_status === "cancelled") {

                            $booking_badge = "status-cancelled";

                        }


                        // PAYMENT STATUS STYLE

                        $payment_badge = "payment-default";

                        if ($payment_status === "paid") {

                            $payment_badge = "payment-paid";

                        } elseif ($payment_status === "unpaid") {

                            $payment_badge = "payment-unpaid";

                        } elseif ($payment_status === "failed") {

                            $payment_badge = "payment-failed";

                        }

                        ?>


                        <tr>


                            <!-- BOOKING REFERENCE -->
                            <td>

                                <span class="booking-id">

                                    #SR<?php
                                    echo str_pad(
                                        (string) (int) $row["request_id"],
                                        4,
                                        "0",
                                        STR_PAD_LEFT
                                    );
                                    ?>

                                </span>

                            </td>



                            <!-- SERVICE -->
                            <td>

                                <span class="service-name">

                                    <?php
                                    echo htmlspecialchars(
                                        $row["category_name"]
                                    );
                                    ?>

                                </span>

                            </td>



                            <!-- PROVIDER -->
                            <td>

                                <span class="provider-name">

                                    <?php
                                    echo htmlspecialchars(
                                        $row["provider_name"]
                                    );
                                    ?>

                                </span>

                            </td>



                            <!-- LOCATION -->
                            <td class="location-cell">

                                <i class="bi bi-geo-alt me-1 text-secondary"></i>

                                <?php
                                echo htmlspecialchars(
                                    $row["location"]
                                );
                                ?>

                            </td>



                            <!-- BOOKING DATE -->
                            <td class="date-cell">

                                <?php

                                echo !empty($row["booking_date"])
                                    ? date(
                                        "d M Y",
                                        strtotime($row["booking_date"])
                                    )
                                    : "Not specified";

                                ?>

                            </td>



                            <!-- AMOUNT -->
                            <td class="amount-cell">

                                RM

                                <?php

                                echo number_format(
                                    (float) $row["amount"],
                                    2
                                );

                                ?>

                            </td>



                            <!-- BOOKING STATUS -->
                            <td>

                                <span class="status-badge <?php echo $booking_badge; ?>">

                                    <?php

                                    echo htmlspecialchars(
                                        ucwords(
                                            str_replace(
                                                "_",
                                                " ",
                                                $booking_status
                                            )
                                        )
                                    );

                                    ?>

                                </span>

                            </td>



                            <!-- PAYMENT STATUS -->
                            <td>

                                <span class="status-badge <?php echo $payment_badge; ?>">

                                    <?php

                                    echo htmlspecialchars(
                                        ucwords(
                                            str_replace(
                                                "_",
                                                " ",
                                                $payment_status
                                            )
                                        )
                                    );

                                    ?>

                                </span>

                            </td>



                            <!-- ACTION -->
                            <td>

                                <div class="action-buttons">


                                    <!-- MAKE PAYMENT -->
                                    <?php if (
                                        $payment_status !== "paid" &&
                                        $booking_status === "confirmed"
                                    ): ?>


                                        <a
                                            href="payment.php?booking_id=<?php echo (int) $row["booking_id"]; ?>"
                                            class="payment-button"
                                        >

                                            <i class="bi bi-credit-card"></i>

                                            Make Payment

                                        </a>


                                    <?php elseif ($payment_status === "paid"): ?>


                                        <span class="paid-text">

                                            <i class="bi bi-check-circle-fill"></i>

                                            Paid

                                        </span>


                                    <?php endif; ?>



                                    <!-- REVIEW -->
                                    <?php if ($booking_status === "completed"): ?>


                                        <?php if (!empty($row["review_id"])): ?>


                                            <span class="reviewed-badge">

                                                <i class="bi bi-star-fill"></i>

                                                Reviewed

                                            </span>


                                        <?php else: ?>


                                            <a
                                                href="write_review.php?booking_id=<?php echo (int) $row["booking_id"]; ?>"
                                                class="review-button"
                                            >

                                                <i class="bi bi-star"></i>

                                                Write Review

                                            </a>


                                        <?php endif; ?>


                                    <?php endif; ?>



                                    <!-- NO FURTHER ACTION -->
                                    <?php if (
                                        !(
                                            $payment_status !== "paid" &&
                                            $booking_status === "confirmed"
                                        ) &&
                                        $booking_status !== "completed"
                                    ): ?>


                                        <span class="no-action">

                                            No further action

                                        </span>


                                    <?php endif; ?>


                                </div>

                            </td>


                        </tr>


                    <?php endwhile; ?>


                <?php else: ?>


                    <!-- EMPTY STATE -->
                    <tr>

                        <td colspan="9">


                            <div class="empty-state">


                                <div class="empty-icon">

                                    <i class="bi bi-calendar-x"></i>

                                </div>


                                <h5>No Bookings Yet</h5>


                                <p>

                                    You don't have any bookings yet.

                                    Once you confirm a quotation,
                                    your booking will appear here.

                                </p>


                                <a
                                    href="my_requests.php"
                                    class="browse-button"
                                >

                                    <i class="bi bi-clipboard-check"></i>

                                    View My Requests

                                </a>


                            </div>


                        </td>

                    </tr>


                <?php endif; ?>


                </tbody>

            </table>


        </div>

    </div>


</div>



<!-- =====================================
     FOOTER
===================================== -->

<div class="dashboard-footer">

    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME

</div>



<!-- Bootstrap JavaScript -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>


</body>

</html>


<?php

// CLOSE DATABASE CONNECTIONS

$stmt->close();
$customer_stmt->close();
$conn->close();

?>
