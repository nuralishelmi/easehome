

<?php

session_start();

require_once "../config/database.php";

require_once "../includes/notification_helper.php";

// PROVIDER LOGIN CHECK

if (

    !isset($_SESSION["user_id"]) ||

    !isset($_SESSION["role"]) ||

    $_SESSION["role"] !== "provider"

) {

    header("Location: ../login.php");

    exit();

}

$user_id = (int) $_SESSION["user_id"];

// CSRF TOKEN

if (empty($_SESSION["csrf_token"])) {

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

}

// MARK NOTIFICATION AS READ

if (

    $_SERVER["REQUEST_METHOD"] === "POST" &&

    isset($_POST["mark_notification"])

) {

    if (

        !isset($_POST["csrf_token"]) ||

        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])

    ) {

        die("Invalid request. Please refresh the page.");

    }

    $notification_id = (int) ($_POST["notification_id"] ?? 0);

    $notification_update = $conn->prepare("

        UPDATE notifications

        SET is_read = 1

        WHERE notification_id = ?

        AND user_id = ?

    ");

    if ($notification_update) {

        $notification_update->bind_param("ii", $notification_id, $user_id);

        $notification_update->execute();

        $notification_update->close();

    }

    header("Location: service_requests.php");

    exit();

}

// PROVIDER INFORMATION

$stmt = $conn->prepare("

    SELECT provider_id, verification_status

    FROM provider

    WHERE user_id = ?

");

if (!$stmt) {

    die("Provider query error: " . $conn->error);

}

$stmt->bind_param("i", $user_id);

$stmt->execute();

$provider = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$provider) {

    die("Provider profile not found.");

}

$provider_id = (int) $provider["provider_id"];

$is_verified = ($provider["verification_status"] === "verified");

// MATCHING SERVICE REQUESTS

$sql = "

    SELECT DISTINCT

        sr.request_id,

        sr.description,

        sr.location,

        sr.preferred_date,

        sr.status,

        sc.category_name,

        u.full_name AS customer_name

    FROM service_requests sr

    INNER JOIN service_categories sc

        ON sr.category_id = sc.category_id

    INNER JOIN provider_services ps

        ON sr.category_id = ps.category_id

    INNER JOIN customer c

        ON sr.customer_id = c.customer_id

    INNER JOIN user u

        ON c.user_id = u.user_id

    WHERE ps.provider_id = ?

    AND sr.status = 'pending'

    AND NOT EXISTS (

        SELECT 1

        FROM quotations q

        WHERE q.request_id = sr.request_id

        AND q.provider_id = ?

    )

    ORDER BY sr.preferred_date ASC

";

$stmt = $conn->prepare($sql);

if (!$stmt) {

    die("Service request query error: " . $conn->error);

}

$stmt->bind_param("ii", $provider_id, $provider_id);

$stmt->execute();

$requests = $stmt->get_result();

$request_count = $requests->num_rows;

// NOTIFICATIONS

$unread_notifications = getUnreadNotificationCount($conn, $user_id);

$notification_stmt = $conn->prepare("

    SELECT

        notification_id,

        title,

        message,

        type,

        is_read,

        created_at

    FROM notifications

    WHERE user_id = ?

    ORDER BY created_at DESC

    LIMIT 5

");

$notification_stmt->bind_param("i", $user_id);

$notification_stmt->execute();

$recent_notifications = $notification_stmt->get_result();

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Service Requests | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Caveat:wght@500;600;700&display=swap" rel="stylesheet">

<style>

/* =========================================

   EASEHOME BOOKING THEME

\========================================= */

:root {

    --eh-cream: #F4EEE7;

    --eh-paper: #FFFCF8;

    --eh-burgundy: #4B2A24;

    --eh-ink: #65483F;

    --eh-muted: #88756E;

    --eh-pink: #E7C9C5;

    --eh-dusty: #A96F68;

    --eh-butter: #F0E3C9;

    --eh-sage: #DCE7D8;

    --eh-blue: #C8D9E8;

    --eh-blue-deep: #49677F;

    --eh-line: #E3D5CC;

}

* {

    box-sizing: border-box;

}

html, body {

    min-height: 100%;

}

body {

    margin: 0;

    background: var(--eh-cream);

    color: var(--eh-ink);

    font-family: 'Nunito', sans-serif;

    overflow-x: hidden;

}

a {

    text-decoration: none;

}

/* =========================================

   ANNOUNCEMENT BAR

\========================================= */

.provider-announcement {

    width: 100%;

    height: 36px;

    min-height: 36px;

    overflow: hidden;

    background: linear-gradient(

        90deg,

        #4B2A24,

        #65483F 55%,

        #49677F

    );

    color: #FFF9F2;

    font-size: 10px;

    font-weight: 800;

    letter-spacing: .25px;

    white-space: nowrap;

}

.provider-announcement-track {
    display: flex;
    width: 200%;
    height: 36px;
    animation: easehomeProviderAnnouncement 36s linear infinite;
    will-change: transform;
}
.provider-announcement-group {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    align-items: center;
    gap: 16px;
    flex: 0 0 50%;
    width: 50%;
    height: 36px;
    padding: 0 5.2%;
}
.provider-announcement-item {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    white-space: nowrap;
}
.provider-announcement-item:first-child { justify-content: flex-start; }
.provider-announcement-item.center { justify-content: center; text-align: center; }
.provider-announcement-item.right { justify-content: flex-end; text-align: right; }
.provider-announcement-item i {
    color: #DCEAF5;
    font-size: 13px;
    flex: 0 0 auto;
}
@keyframes easehomeProviderAnnouncement {
    from { transform: translateX(0); }
    to { transform: translateX(-50%); }
}
@media (max-width: 900px) {
    .provider-announcement-group { padding: 0 22px; gap: 12px; }
    .provider-announcement-item.right { display: none; }
}
@media (max-width: 600px) {
    .provider-announcement-group {
        padding: 0 14px;
        gap: 10px;
        grid-template-columns: 1fr 1fr;
    }
    .provider-announcement-item { gap: 6px; }
    .provider-announcement-item.center { display: none; }
}

/* =========================================

   NAVIGATION BAR

\========================================= */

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

    background: #FFFCF8;

    border-bottom: 1px solid var(--eh-line);

}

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

}

.nav-brand span {

    font-family: 'Caveat', cursive;

    font-size: 31px;

    font-weight: 700;

    line-height: 1;

}

.center-nav {

    display: flex;

    justify-content: center;

    align-items: center;

    gap: clamp(13px, 2vw, 27px);

    white-space: nowrap;

}

.center-nav a {

    position: relative;

    color: var(--eh-burgundy);

    font-size: 9px;

    font-weight: 900;

    letter-spacing: .65px;

    line-height: 1.2;

    text-transform: uppercase;

    transition: .2s ease;

}

.center-nav a:hover,

.center-nav a.active {

    color: var(--eh-blue-deep);

}

.center-nav a.active::after {

    content: "";

    position: absolute;

    left: 0;

    right: 0;

    bottom: -8px;

    height: 2px;

    background: var(--eh-dusty);

}

.top-actions {

    display: flex;

    justify-content: flex-end;

    align-items: center;

    gap: 9px;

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

    border-radius: 50%;

    background: transparent;

    color: var(--eh-burgundy);

    font-size: 15px;

    transition: .2s ease;

}

.top-icon:hover {

    background: var(--eh-pink);

    color: var(--eh-burgundy);

}

/* =========================================

   NOTIFICATION DROPDOWN

\========================================= */

.notification-wrapper {

    position: relative;

}

.notification-bell .badge {

    position: absolute;

    top: 0;

    right: -3px;

    min-width: 17px;

    padding: 3px 5px;

    border: 0;

    border-radius: 20px;

    background: #E83E52;

    color: #fff;

    font-size: 9px;

    line-height: 1;

    transform: translate(0, -25%);

}

.notification-dropdown {

    top: calc(100% + 9px) !important;

    right: 0 !important;

    width: 340px;

    max-width: calc(100vw - 24px);

    padding: 0;

    margin: 0;

    overflow: hidden;

    border: 1px solid var(--eh-line);

    border-radius: 3px;

    background: var(--eh-paper);

    box-shadow: 0 12px 30px rgba(75,42,36,.12);

}

.notification-header {

    display: flex;

    justify-content: space-between;

    align-items: center;

    padding: 14px 17px;

    border-bottom: 1px solid var(--eh-line);

    background: var(--eh-paper);

    color: var(--eh-burgundy);

    font-size: 12px;

}

.notification-header .badge {

    background: var(--eh-burgundy) !important;

    color: white !important;

    font-size: 9px;

}

.notification-list {

    max-height: 320px;

    overflow-y: auto;

    background: var(--eh-paper);

}

.notification-form {

    margin: 0;

    border-bottom: 1px solid var(--eh-line);

}

.notification-item {

    display: block;

    width: 100%;

    padding: 13px 16px;

    border: 0;

    background: var(--eh-paper);

    color: var(--eh-burgundy);

    text-align: left;

    transition: .2s ease;

}

.notification-item:hover {

    background: #F7EFE3;

}

.notification-item.unread {

    background: #FBF3E9;

    box-shadow: inset 3px 0 var(--eh-dusty);

}

.notification-item-title {

    color: var(--eh-burgundy);

    font-size: 12px;

    font-weight: 800;

}

.notification-item .badge {

    background: var(--eh-butter) !important;

    color: var(--eh-burgundy) !important;

    font-size: 8px;

}

.notification-message {

    margin: 0 0 7px;

    color: var(--eh-muted);

    font-size: 11px;

    line-height: 1.5;

    white-space: normal;

    overflow-wrap: anywhere;

}

.notification-date {

    color: #9B8A80;

    font-size: 9px;

}

.notification-empty {

    padding: 28px 15px;

    text-align: center;

    color: var(--eh-muted);

}

.notification-footer {

    padding: 12px;

    border-top: 1px solid var(--eh-line);

    background: var(--eh-paper);

    text-align: center;

}

.notification-footer a {

    color: var(--eh-burgundy);

    font-size: 12px;

    font-weight: 800;

}

.notification-footer a:hover {

    color: var(--eh-blue-deep);

}

/* =========================================

   MAIN PAGE

\========================================= */

.page-shell {

    position: relative;

    width: min(1500px, 94%);

    margin: 0 auto;

    padding: 42px 0 0;

}

.page-intro {

    display: flex;

    justify-content: space-between;

    align-items: flex-end;

    gap: 22px;

    margin-bottom: 22px;

    padding: 9px 0 20px;

    border-bottom: 1px solid var(--eh-line);

}

.eyebrow {

    display: flex;

    align-items: center;

    gap: 8px;

    margin-bottom: 9px;

    color: var(--eh-blue-deep);

    font-size: 10px;

    font-weight: 900;

    letter-spacing: 1.7px;

    text-transform: uppercase;

}

.eyebrow::before {

    content: "";

    width: 24px;

    height: 2px;

    background: #7892A8;

}

.page-title {

    margin: 0;

    color: var(--eh-burgundy);

    font-family: 'Playfair Display', Georgia, serif;

    font-size: clamp(30px, 3.3vw, 46px);

    font-weight: 700;

    line-height: 1.12;

}

.page-description {

    max-width: 650px;

    margin: 8px 0 0;

    color: var(--eh-muted);

    font-size: 13px;

    line-height: 1.7;

}

.request-total {

    display: inline-flex;

    align-items: center;

    gap: 10px;

    flex-shrink: 0;

    padding: 9px 14px;

    border: 2px solid #A9C7DE;

    border-radius: 999px;

    background: #F8FCFF;

    color: var(--eh-burgundy);

}

.request-total strong {

    font-family: 'Playfair Display', serif;

    font-size: 24px;

    line-height: 1;

}

.request-total span {

    font-size: 8px;

    font-weight: 900;

    letter-spacing: .7px;

    text-transform: uppercase;

}

/* =========================================

   BOOKING STYLE HERO

\========================================= */

.request-hero {

    display: grid;

    grid-template-columns: 1fr 1fr;

    gap: 0;

    min-height: 345px;

    margin: 22px 0 28px;

    padding: 0;

    overflow: hidden;

    border: 0;

    border-radius: 28px;

    background: var(--eh-paper);

    box-shadow: 0 12px 32px rgba(75,42,36,.12);

}

.hero-photo {

    min-height: 345px;

    background-image: url('https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=1200&q=85');

    background-size: cover;

    background-position: center;

    border: 12px solid var(--eh-paper);

    border-radius: 28px;

}

.hero-copy {

    display: flex;

    flex-direction: column;

    justify-content: center;

    align-items: flex-start;

    padding: 34px 7% 34px 5%;

    background: linear-gradient(

        135deg,

        #FFFCF8 0%,

        #F3F6F8 100%

    );

}

.banner-kicker {

    margin-bottom: 14px;

    color: var(--eh-blue-deep);

    font-size: 10px;

    font-weight: 900;

    letter-spacing: 1.5px;

}

.hero-copy h2 {

    margin: 0;

    color: var(--eh-burgundy);

    font-family: 'Playfair Display', Georgia, serif;

    font-size: clamp(28px, 3.2vw, 40px);

    font-weight: 700;

    line-height: 1.12;

}

.hero-copy h2 em {

    color: var(--eh-blue-deep);

    font-weight: 500;

}

.hero-copy p {

    max-width: 480px;

    margin: 15px 0 17px;

    color: #78645B;

    font-size: 13px;

    line-height: 1.7;

}

.hero-note {

    display: flex;

    align-items: center;

    gap: 7px;

    color: var(--eh-blue-deep);

    font-size: 10px;

    font-weight: 900;

    letter-spacing: .35px;

}

/* =========================================

   VERIFICATION NOTICE

\========================================= */

.verification-alert {

    display: flex;

    align-items: flex-start;

    gap: 13px;

    margin: 22px 0;

    padding: 16px 19px;

    border: 1px solid #E7D8A8;

    border-left: 4px solid #C6A75E;

    border-radius: 10px;

    background: #FBF2D7;

    color: #69552E;

}

.verification-alert > i {

    margin-top: 1px;

    font-size: 19px;

}

.verification-alert strong {

    display: block;

    margin-bottom: 4px;

    font-size: 12px;

    font-weight: 900;

}

.verification-alert p {

    margin: 0;

    font-size: 11px;

    line-height: 1.7;

}

/* =========================================

   WORKFLOW SECTION

\========================================= */

.request-workflow {

    margin: 25px 0 0;

    padding: 24px;

    border: 1px solid #D8BDAE;

    border-radius: 20px;

    background: linear-gradient(

        145deg,

        rgba(255,252,248,.98),

        rgba(247,250,252,.97)

    );

    box-shadow: 0 8px 20px rgba(75,42,36,.07);

}

.workflow-heading {

    margin-bottom: 20px;

    text-align: center;

}

.workflow-heading .eyebrow {

    justify-content: center;

}

.workflow-heading h2 {

    margin: 0;

    color: var(--eh-burgundy);

    font-family: 'Playfair Display', Georgia, serif;

    font-size: 23px;

    font-weight: 600;

}

.workflow-heading h2 em {

    color: var(--eh-blue-deep);

    font-weight: 500;

}

.workflow-steps {

    display: grid;

    grid-template-columns: 1fr auto 1fr auto 1fr;

    align-items: center;

    gap: 13px;

}

.workflow-step {

    position: relative;

    min-height: 90px;

    display: grid;

    grid-template-columns: 40px 1fr;

    align-items: center;

    gap: 11px;

    padding: 13px;

    border: 1px solid var(--eh-line);

    border-radius: 13px;

    background: var(--eh-paper);

}

.workflow-number {

    position: absolute;

    top: 7px;

    right: 9px;

    color: #C8B9A6;

    font-family: 'Playfair Display', Georgia, serif;

    font-size: 11px;

}

.workflow-icon {

    width: 39px;

    height: 39px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 12px;

    background: var(--eh-blue);

    color: var(--eh-blue-deep);

    font-size: 16px;

}

.workflow-step:nth-child(3) .workflow-icon {

    background: var(--eh-pink);

    color: var(--eh-burgundy);

}

.workflow-step:nth-child(5) .workflow-icon {

    background: var(--eh-sage);

    color: #596C40;

}

.workflow-step > div {

    display: flex;

    flex-direction: column;

    gap: 4px;

    padding-right: 9px;

}

.workflow-step strong {

    color: var(--eh-burgundy);

    font-size: 10px;

    font-weight: 900;

}

.workflow-step small {

    color: var(--eh-muted);

    font-size: 9px;

    line-height: 1.5;

}

.workflow-connector {

    color: var(--eh-blue-deep);

    font-size: 15px;

}

/* =========================================

   REQUEST HISTORY CARD

\========================================= */

.requests-section {

    margin-top: 27px;

    padding: 24px;

    border: 1px solid #D8BDAE;

    border-radius: 20px;

    background: linear-gradient(

        145deg,

        rgba(255,252,248,.98),

        rgba(247,250,252,.97)

    );

    box-shadow: 0 8px 20px rgba(75,42,36,.09);

}

.section-heading {

    display: flex;

    justify-content: space-between;

    align-items: flex-end;

    gap: 15px;

    margin-bottom: 17px;

}

.table-kicker {

    display: block;

    margin-bottom: 5px;

    color: var(--eh-blue-deep);

    font-size: 9px;

    font-weight: 900;

    letter-spacing: 1.5px;

}

.section-heading h2 {

    margin: 0;

    color: var(--eh-burgundy);

    font-family: 'Playfair Display', Georgia, serif;

    font-size: 25px;

    font-weight: 600;

}

.section-heading p {

    margin: 5px 0 0;

    color: var(--eh-muted);

    font-size: 11px;

}

.section-note {

    color: var(--eh-blue-deep);

    font-size: 9px;

    font-weight: 900;

    letter-spacing: .7px;

    text-transform: uppercase;

    white-space: nowrap;

}

/* =========================================

   REQUEST TABLE

\========================================= */

.table-responsive {

    border: 1px solid var(--eh-line);

    border-radius: 10px;

}

.requests-table {

    min-width: 950px;

    margin: 0;

    color: var(--eh-ink);

    font-size: 10px;

    vertical-align: middle;

}

.requests-table thead th {

    padding: 13px 12px;

    border-bottom: 2px solid #E9D8CC;

    background: #EEF3F7;

    color: var(--eh-burgundy);

    font-size: 8px;

    font-weight: 900;

    letter-spacing: .7px;

    text-transform: uppercase;

    white-space: nowrap;

}

.requests-table tbody td {

    padding: 14px 12px;

    border-color: #EEE5DE;

    color: var(--eh-ink);

    line-height: 1.5;

}

.requests-table tbody tr {

    background: var(--eh-paper);

    transition: *background* .18s ease;

}

.requests-table tbody tr:hover {

    background: #F3F7FA;

}

.requests-table tbody tr:last-child td {

    border-bottom: 0;

}

.request-id,

.customer-name,

.service-name {

    color: var(--eh-burgundy);

    font-weight: 900;

}

.request-id {

    white-space: nowrap;

}

.description-cell {

    max-width: 210px;

    min-width: 150px;

}

.location-cell {

    min-width: 130px;

}

.location-cell i,

.date-cell i {

    margin-right: 5px;

    color: var(--eh-dusty);

}

.date-cell {

    white-space: nowrap;

}

/* =========================================

   STATUS

\========================================= */

.status-pill {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 6px 10px;

    border-radius: 20px;

    background: #F3E8C4;

    color: #80652D;

    font-size: 8px;

    font-weight: 900;

    white-space: nowrap;

}

.status-pill::before {

    content: "";

    width: 5px;

    height: 5px;

    border-radius: 50%;

    background: currentColor;

}

/* =========================================

   QUOTATION BUTTON

\========================================= */

.btn-quotation {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 7px;

    min-width: 135px;

    padding: 9px 13px;

    border: 0;

    border-radius: 999px;

    background: var(--eh-burgundy);

    color: #FFFCF8;

    font-size: 9px;

    font-weight: 900;

    transition: .2s ease;

    white-space: nowrap;

}

.btn-quotation:hover {

    background: var(--eh-blue-deep);

    color: white;

}

.btn-disabled {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 8px 11px;

    border: 1px solid #DED6CE;

    border-radius: 999px;

    background: #F2EEE8;

    color: #8C8178;

    font-size: 9px;

    font-weight: 800;

    white-space: nowrap;

}

/* =========================================

   EMPTY STATE

\========================================= */

.empty-state {

    padding: 45px 18px;

    text-align: center;

}

.empty-icon {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    width: 64px;

    height: 64px;

    margin-bottom: 13px;

    border-radius: 50%;

    background: var(--eh-blue);

    color: var(--eh-blue-deep);

    font-size: 26px;

}

.empty-state h3 {

    margin: 0 0 7px;

    color: var(--eh-burgundy);

    font-family: 'Playfair Display', Georgia, serif;

    font-size: 22px;

    font-weight: 600;

}

.empty-state p {

    max-width: 410px;

    margin: 0 auto;

    color: var(--eh-muted);

    font-size: 11px;

    line-height: 1.7;

}

/* =========================================

   FOOTER

\========================================= */

.page-footer {

    margin-top: 32px;

    padding: 16px 0 21px;

    border-top: 1px solid #D8BDAE;

    color: #56372E;

    font-size: 8px;

    letter-spacing: 1px;

    text-align: center;

}

/* =========================================

   RESPONSIVE DESIGN

\========================================= */

@media (max-width: 1000px) {

    .topbar {

        gap: 12px;

        padding-right: 3%;

        padding-left: 3%;

    }

    .center-nav {

        gap: 13px;

    }

    .workflow-steps {

        gap: 7px;

    }

    .workflow-step {

        grid-template-columns: 32px 1fr;

        gap: 8px;

        padding: 10px;

    }

    .workflow-icon {

        width: 32px;

        height: 32px;

    }

}

@media (max-width: 850px) {

    .topbar {

        display: flex;

        flex-wrap: wrap;

        justify-content: space-between;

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

    .request-hero {

        grid-template-columns: 1fr;

    }

    .hero-photo {

        min-height: 250px;

    }

    .hero-copy {

        padding: 30px;

    }

    .workflow-steps {

        grid-template-columns: 1fr;

        gap: 8px;

    }

    .workflow-connector {

        display: none;

    }

    .workflow-step {

        min-height: 75px;

    }

}

@media (max-width: 600px) {

    .nav-brand span {

        font-size: 29px;

    }

    .center-nav {

        justify-content: flex-start;

        gap: 11px 16px;

    }

    .center-nav a {

        font-size: 8px;

    }

    .page-shell {

        width: 92%;

        padding-top: 29px;

    }

    .page-intro {

        align-items: flex-start;

        flex-direction: column;

    }

    .page-title {

        font-size: 32px;

    }

    .request-hero {

        border-radius: 20px;

    }

    .hero-photo {

        min-height: 210px;

        border-width: 8px;

    }

    .hero-copy {

        padding: 25px 22px;

    }

    .hero-copy h2 {

        font-size: 31px;

    }

    .request-workflow {

        padding: 19px 14px;

    }

    .requests-section {

        padding: 14px;

    }

    .section-heading {

        align-items: flex-start;

        flex-direction: column;

    }

    .section-heading h2 {

        font-size: 21px;

    }

    .verification-alert {

        padding: 14px;

    }

    .provider-announcement-group {

        padding: 0 14px;

        gap: 10px;

        grid-template-columns: 1fr 1fr;

    }

    .provider-announcement-item.center {

        display: none;

    }

    .provider-announcement-item.right {

        display: none;

    }

}





/* =========================================================
   EASEHOME SERVICE REQUESTS - REFINED LAYOUT
   Keeps the existing EaseHome cream, burgundy, sage and blue theme.
   ========================================================= */

:root {
    --eh-cream: #F4EEE7;
    --eh-paper: #FFFCF8;
    --eh-burgundy: #4B2A24;
    --eh-ink: #65483F;
    --eh-muted: #88756E;
    --eh-pink: #E7C9C5;
    --eh-dusty: #A96F68;
    --eh-butter: #F0E3C9;
    --eh-sage: #A5AE78;
    --eh-blue: #C8D9E8;
    --eh-blue-deep: #49677F;
    --eh-line: #E3D5CC;
}

body {
    background:
        radial-gradient(circle at 8% 12%, rgba(231,201,197,.16), transparent 23rem),
        var(--eh-cream);
}

/* Main page width and rhythm */
.page-shell {
    width: min(1440px, 92%);
    padding: 38px 0 0;
}

/* Page title and available-request count */
.page-intro {
    align-items: center;
    margin: 0 0 24px;
    padding: 0 2px 19px;
    border-bottom: 1px solid rgba(227,213,204,.9);
}

.page-intro > div:first-child {
    max-width: 760px;
}

.page-intro .eyebrow {
    margin-bottom: 8px;
    color: var(--eh-dusty);
    letter-spacing: 1.8px;
}

.page-intro .eyebrow::before {
    background: var(--eh-dusty);
}

.page-title {
    font-size: clamp(34px, 3.6vw, 48px);
    letter-spacing: -.8px;
}

.page-description {
    max-width: 690px;
    margin-top: 9px;
    font-size: 13px;
}

.request-total {
    min-width: 145px;
    justify-content: center;
    padding: 12px 18px;
    border: 1px solid #A9C7DE;
    background: linear-gradient(135deg, #FFFFFF, #F1F7FB);
    box-shadow: 0 5px 16px rgba(73,103,127,.08);
}

.request-total strong {
    font-size: 27px;
}

/* Large split hero */
.request-hero {
    grid-template-columns: minmax(0, .92fr) minmax(0, 1.08fr);
    min-height: 370px;
    margin: 0 0 30px;
    border: 1px solid rgba(255,255,255,.85);
    border-radius: 32px;
    background: linear-gradient(120deg, #FFFCF8 0%, #F4F7F9 100%);
    box-shadow: 0 16px 38px rgba(75,42,36,.09);
}

.hero-photo {
    min-height: 370px;
    margin: 10px;
    border: 0;
    border-radius: 25px;
    background-position: center;
}

.hero-copy {
    padding: 42px clamp(28px, 5vw, 68px);
    background: transparent;
}

.banner-kicker {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    margin-bottom: 17px;
    color: var(--eh-blue-deep);
    font-size: 10px;
    letter-spacing: 1.65px;
    line-height: 1.6;
}

.banner-kicker::before {
    content: "";
    width: 27px;
    height: 2px;
    background: #7892A8;
}

.hero-copy h2 {
    max-width: 570px;
    font-size: clamp(32px, 3.4vw, 46px);
    line-height: 1.13;
}

.hero-copy h2 em {
    color: var(--eh-sage);
}

.hero-copy p {
    max-width: 510px;
    margin: 17px 0 19px;
    font-size: 13px;
    line-height: 1.85;
}

.hero-note {
    padding: 10px 14px;
    border: 1px solid rgba(200,217,232,.85);
    border-radius: 999px;
    background: rgba(255,255,255,.65);
    color: var(--eh-blue-deep);
    font-size: 10px;
}

/* Verification message */
.verification-alert {
    margin: 0 0 26px;
    padding: 17px 20px;
    border: 1px solid #E7D8A8;
    border-left: 4px solid #C6A75E;
    border-radius: 15px;
    box-shadow: 0 5px 16px rgba(105,85,46,.05);
}

/* Workflow redesigned as three independent cards */
.request-workflow {
    margin: 0 0 28px;
    padding: 27px clamp(18px, 3vw, 34px) 30px;
    border: 1px solid var(--eh-line);
    border-radius: 25px;
    background: rgba(255,252,248,.88);
    box-shadow: 0 10px 28px rgba(75,42,36,.055);
}

.workflow-heading {
    margin-bottom: 23px;
}

.workflow-heading .eyebrow {
    justify-content: center;
    color: var(--eh-dusty);
}

.workflow-heading .eyebrow::before {
    background: var(--eh-dusty);
}

.workflow-heading h2 {
    font-size: clamp(23px, 2.5vw, 29px);
}

.workflow-steps {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 15px;
}

.workflow-connector {
    display: none;
}

.workflow-step {
    min-height: 112px;
    grid-template-columns: 48px 1fr;
    gap: 13px;
    padding: 19px 17px;
    border: 1px solid #E8DDD3;
    border-radius: 17px;
    background: #FFFFFF;
    box-shadow: 0 5px 15px rgba(75,42,36,.035);
    transition: transform .2s ease, box-shadow .2s ease;
}

.workflow-step:hover {
    transform: translateY(-3px);
    box-shadow: 0 10px 22px rgba(75,42,36,.08);
}

.workflow-icon {
    width: 45px;
    height: 45px;
    border-radius: 14px;
    background: #DCE7F0;
    color: var(--eh-blue-deep);
    font-size: 18px;
}

.workflow-step:nth-child(3) .workflow-icon {
    background: #F0DAD7;
    color: var(--eh-burgundy);
}

.workflow-step:nth-child(5) .workflow-icon {
    background: #E5E9D8;
    color: #687348;
}

.workflow-step strong {
    font-size: 11px;
}

.workflow-step small {
    font-size: 10px;
    line-height: 1.6;
}

/* Available request list */
.requests-section {
    margin-top: 0;
    padding: clamp(18px, 2.8vw, 30px);
    border: 1px solid var(--eh-line);
    border-radius: 25px;
    background: linear-gradient(145deg, #FFFCF8 0%, #F8FAFB 100%);
    box-shadow: 0 10px 28px rgba(75,42,36,.065);
}

.section-heading {
    align-items: center;
    margin-bottom: 21px;
}

.table-kicker {
    color: var(--eh-blue-deep);
    letter-spacing: 1.6px;
}

.section-heading h2 {
    font-size: clamp(23px, 2.5vw, 29px);
}

.section-heading p {
    font-size: 12px;
    line-height: 1.6;
}

.section-note {
    padding: 9px 13px;
    border: 1px solid #D6E2EA;
    border-radius: 999px;
    background: #F4F8FB;
    color: var(--eh-blue-deep);
}

/* Table styling */
.table-responsive {
    overflow: auto;
    border: 1px solid #E7DDD4;
    border-radius: 15px;
    background: #FFFFFF;
}

.requests-table {
    min-width: 950px;
    font-size: 10px;
}

.requests-table thead th {
    padding: 15px 13px;
    border-bottom: 1px solid #DCE5EB;
    background: #EAF1F6;
    color: var(--eh-burgundy);
    font-size: 8px;
    letter-spacing: .85px;
}

.requests-table tbody td {
    padding: 16px 13px;
    border-color: #F0E8E1;
}

.requests-table tbody tr {
    background: #FFFFFF;
}

.requests-table tbody tr:nth-child(even) {
    background: #FFFCF8;
}

.requests-table tbody tr:hover {
    background: #F2F7FA;
}

.request-id {
    display: inline-block;
    padding: 5px 8px;
    border-radius: 7px;
    background: #F3E9E4;
}

.btn-quotation {
    min-width: 142px;
    padding: 10px 14px;
    border-radius: 999px;
    box-shadow: 0 4px 10px rgba(75,42,36,.12);
}

.empty-state {
    padding: 55px 20px;
}

.empty-icon {
    width: 72px;
    height: 72px;
    background: #DCE7F0;
    color: var(--eh-blue-deep);
}

.page-footer {
    margin-top: 27px;
    padding: 18px 0 23px;
    border-top: 1px solid var(--eh-line);
    color: var(--eh-muted);
}

/* Responsive layout */
@media (max-width: 850px) {
    .page-shell {
        width: 94%;
        padding-top: 28px;
    }

    .request-hero {
        grid-template-columns: 1fr;
    }

    .hero-photo {
        min-height: 270px;
    }

    .hero-copy {
        padding: 28px 30px 34px;
    }

    .workflow-steps {
        grid-template-columns: 1fr;
    }

    .workflow-step {
        min-height: 88px;
    }
}

@media (max-width: 600px) {
    .page-shell {
        width: 92%;
        padding-top: 23px;
    }

    .page-intro {
        gap: 16px;
        align-items: flex-start;
    }

    .request-total {
        min-width: 125px;
        padding: 9px 13px;
    }

    .request-hero {
        border-radius: 23px;
    }

    .hero-photo {
        min-height: 215px;
        margin: 8px;
        border-radius: 17px;
    }

    .hero-copy {
        padding: 23px 21px 27px;
    }

    .hero-copy h2 {
        font-size: 32px;
    }

    .request-workflow,
    .requests-section {
        padding: 19px 14px;
        border-radius: 19px;
    }

    .section-heading {
        align-items: flex-start;
        flex-direction: column;
    }

    .section-note {
        white-space: normal;
    }
}



/* =========================================================
   ALTERNATIVE SERVICE REQUESTS LAYOUT
   Opportunity board: editorial header + request cards.
   Existing EaseHome palette and PHP behaviour are retained.
   ========================================================= */

.page-shell {
    width: min(1380px, 92%);
    padding-top: 34px;
}

.page-intro {
    position: relative;
    align-items: center;
    padding: 24px 28px;
    margin-bottom: 24px;
    border: 1px solid var(--eh-line);
    border-radius: 22px;
    background: linear-gradient(110deg, #FFFCF8 0%, #F2F6F8 100%);
    box-shadow: 0 8px 22px rgba(75,42,36,.055);
}

.page-intro .eyebrow {
    color: var(--eh-dusty);
}

.page-intro .eyebrow::before {
    background: var(--eh-dusty);
}

.page-title {
    font-size: clamp(32px, 3.4vw, 45px);
}

.page-description {
    max-width: 680px;
}

.request-total {
    min-width: 142px;
    min-height: 76px;
    justify-content: center;
    border: 1px solid #A9C7DE;
    border-radius: 18px;
    background: #FFFFFF;
    box-shadow: 0 6px 18px rgba(73,103,127,.08);
}

/* Wide editorial feature panel, unlike the previous split hero */
.request-hero {
    position: relative;
    display: flex;
    align-items: center;
    min-height: 285px;
    margin: 0 0 25px;
    padding: 0;
    overflow: hidden;
    border: 0;
    border-radius: 25px;
    background: var(--eh-burgundy);
    box-shadow: 0 12px 28px rgba(75,42,36,.13);
}

.hero-photo {
    position: absolute;
    inset: 0 0 0 auto;
    width: 56%;
    min-height: 100%;
    margin: 0;
    border: 0;
    border-radius: 0;
    background-position: center 48%;
}

.request-hero::after {
    content: "";
    position: absolute;
    inset: 0;
    background: linear-gradient(90deg,
        #4B2A24 0%,
        #4B2A24 40%,
        rgba(75,42,36,.94) 50%,
        rgba(75,42,36,.35) 76%,
        rgba(75,42,36,.08) 100%);
    pointer-events: none;
}

.hero-copy {
    position: relative;
    z-index: 1;
    width: 58%;
    padding: 42px 5.2%;
    background: transparent;
}

.banner-kicker {
    color: #E7C9C5;
}

.banner-kicker::before {
    background: #E7C9C5;
}

.hero-copy h2 {
    color: #FFFCF8;
    font-size: clamp(30px, 3.2vw, 43px);
}

.hero-copy h2 em {
    color: #D6DDAF;
}

.hero-copy p {
    color: rgba(255,252,248,.83);
}

.hero-note {
    border-color: rgba(255,252,248,.28);
    background: rgba(255,252,248,.10);
    color: #FFFCF8;
}

/* Compact three-step process strip */
.request-workflow {
    margin: 0 0 25px;
    padding: 22px 25px;
    border: 1px solid var(--eh-line);
    border-radius: 21px;
    background: #FFFCF8;
    box-shadow: 0 7px 20px rgba(75,42,36,.045);
}

.workflow-heading {
    margin-bottom: 17px;
}

.workflow-heading h2 {
    font-size: 22px;
}

.workflow-steps {
    grid-template-columns: repeat(3, minmax(0,1fr));
    gap: 12px;
}

.workflow-connector {
    display: none;
}

.workflow-step {
    min-height: 84px;
    grid-template-columns: 38px 1fr;
    padding: 12px 14px;
    border-radius: 13px;
    background: #FAF7F2;
}

.workflow-icon {
    width: 37px;
    height: 37px;
    border-radius: 11px;
}

/* Opportunity board and request cards */
.requests-section {
    margin-top: 0;
    padding: 27px;
    border: 1px solid var(--eh-line);
    border-radius: 24px;
    background: linear-gradient(145deg, #FFFCF8, #F7F9FA);
    box-shadow: 0 9px 25px rgba(75,42,36,.06);
}

.section-heading {
    align-items: center;
    margin-bottom: 22px;
}

.section-heading h2 {
    font-size: 27px;
}

.section-note {
    padding: 9px 14px;
    border: 1px solid #D6E2EA;
    border-radius: 999px;
    background: #F4F8FB;
}

.opportunity-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 17px;
}

.opportunity-card {
    min-width: 0;
    padding: 21px;
    border: 1px solid #E7DDD4;
    border-radius: 18px;
    background: #FFFFFF;
    box-shadow: 0 5px 17px rgba(75,42,36,.045);
    transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
}

.opportunity-card:hover {
    transform: translateY(-3px);
    border-color: #D7C4B8;
    box-shadow: 0 12px 25px rgba(75,42,36,.09);
}

.opportunity-card-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding-bottom: 14px;
    border-bottom: 1px solid #F0E8E1;
}

.opportunity-card .request-id {
    padding: 6px 9px;
    border-radius: 7px;
    background: #F5ECE7;
    color: var(--eh-burgundy);
    font-size: 10px;
    font-weight: 900;
}

.opportunity-service {
    display: flex;
    align-items: center;
    gap: 13px;
    margin: 17px 0 12px;
}

.opportunity-service-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 46px;
    width: 46px;
    height: 46px;
    border-radius: 14px;
    background: #DCE7F0;
    color: var(--eh-blue-deep);
    font-size: 19px;
}

.opportunity-label {
    display: block;
    margin-bottom: 3px;
    color: var(--eh-dusty);
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.3px;
}

.opportunity-service h3 {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 20px;
    font-weight: 700;
}

.opportunity-customer {
    display: flex;
    align-items: center;
    gap: 7px;
    color: var(--eh-ink);
    font-size: 11px;
    font-weight: 800;
}

.opportunity-customer i {
    color: var(--eh-dusty);
    font-size: 14px;
}

.opportunity-description {
    min-height: 43px;
    margin: 13px 0 15px;
    color: var(--eh-muted);
    font-size: 11px;
    line-height: 1.7;
}

.opportunity-details {
    display: flex;
    flex-wrap: wrap;
    gap: 9px 18px;
    padding: 12px 0;
    border-top: 1px solid #F0E8E1;
    border-bottom: 1px solid #F0E8E1;
}

.opportunity-details div {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    min-width: 0;
    color: var(--eh-muted);
    font-size: 10px;
    line-height: 1.5;
}

.opportunity-details i {
    flex: 0 0 auto;
    color: var(--eh-blue-deep);
}

.opportunity-card-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    padding-top: 15px;
}

.opportunity-footer-note {
    color: #78835B;
    font-size: 9px;
    font-weight: 800;
}

.opportunity-footer-note i {
    margin-right: 4px;
}

.opportunity-card .btn-quotation {
    min-width: 0;
    padding: 10px 15px;
}

.opportunity-card .btn-disabled {
    white-space: normal;
}

@media (max-width: 850px) {
    .page-shell {
        width: 94%;
    }

    .request-hero {
        min-height: 300px;
    }

    .hero-photo {
        width: 62%;
    }

    .hero-copy {
        width: 68%;
        padding: 34px 30px;
    }

    .workflow-steps {
        grid-template-columns: 1fr;
    }

    .workflow-step {
        min-height: 75px;
    }

    .opportunity-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 600px) {
    .page-intro {
        align-items: flex-start;
        flex-direction: column;
        padding: 20px;
    }

    .request-total {
        min-height: 0;
    }

    .request-hero {
        min-height: 390px;
        align-items: flex-end;
    }

    .hero-photo {
        inset: 0 0 auto 0;
        width: 100%;
        height: 100%;
        min-height: 100%;
    }

    .request-hero::after {
        background: linear-gradient(0deg,
            rgba(75,42,36,.98) 0%,
            rgba(75,42,36,.88) 47%,
            rgba(75,42,36,.12) 100%);
    }

    .hero-copy {
        width: 100%;
        padding: 125px 22px 25px;
    }

    .hero-copy h2 {
        font-size: 31px;
    }

    .request-workflow,
    .requests-section {
        padding: 18px 14px;
    }

    .section-heading {
        align-items: flex-start;
        flex-direction: column;
    }

    .opportunity-card {
        padding: 17px;
    }

    .opportunity-card-footer {
        align-items: flex-start;
        flex-direction: column;
    }
}



/* Compact service-request cards */
.opportunity-grid {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 440px), 1fr));
    gap: 14px;
}

.opportunity-card {
    max-width: 680px;
    width: 100%;
    justify-self: center;
    padding: 15px 17px;
    border-radius: 16px;
}

.opportunity-card-top {
    padding-bottom: 9px;
}

.opportunity-card .request-id {
    padding: 5px 8px;
    font-size: 9px;
}

.opportunity-service {
    gap: 11px;
    margin: 11px 0 7px;
}

.opportunity-service-icon {
    flex-basis: 40px;
    width: 40px;
    height: 40px;
    border-radius: 12px;
    font-size: 17px;
}

.opportunity-label {
    margin-bottom: 2px;
    font-size: 7px;
}

.opportunity-service h3 {
    font-size: 18px;
}

.opportunity-customer {
    font-size: 10px;
}

.opportunity-customer i {
    font-size: 13px;
}

.opportunity-description {
    min-height: 0;
    margin: 8px 0 10px;
    font-size: 10px;
    line-height: 1.55;
}

.opportunity-details {
    gap: 7px 15px;
    padding: 9px 0;
}

.opportunity-details div {
    font-size: 9px;
}

.opportunity-card-footer {
    gap: 9px;
    padding-top: 10px;
}

.opportunity-footer-note {
    font-size: 8px;
}

.opportunity-card .btn-quotation {
    padding: 8px 12px;
    font-size: 9px;
}

.opportunity-card .btn-disabled {
    padding: 8px 12px;
    font-size: 9px;
}

@media (max-width: 600px) {
    .opportunity-grid {
        grid-template-columns: 1fr;
    }

    .opportunity-card {
        max-width: 100%;
        padding: 14px;
    }
}



/* =========================================================
   AVAILABLE OPPORTUNITIES - NEW LAYOUT
   Refined request-board layout using the existing EaseHome palette.
   ========================================================= */

.requests-section {
    width: 100%;
    padding: 30px clamp(20px, 3vw, 38px);
    border: 1px solid #E3D5CC;
    border-radius: 26px;
    background:
        radial-gradient(circle at 100% 0%, rgba(200,217,232,.22), transparent 22rem),
        linear-gradient(135deg, #FFFCF8 0%, #F8F6F2 100%);
    box-shadow: 0 12px 30px rgba(75,42,36,.055);
}

.section-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 22px;
    margin-bottom: 24px;
    padding: 0 0 20px;
    border-bottom: 1px solid #E9DED5;
}

.section-heading > div:first-child {
    position: relative;
    padding-left: 17px;
}

.section-heading > div:first-child::before {
    content: "";
    position: absolute;
    top: 4px;
    bottom: 5px;
    left: 0;
    width: 3px;
    border-radius: 8px;
    background: #A5AE78;
}

.section-heading .table-kicker {
    display: block;
    margin-bottom: 6px;
    color: #7892A8;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.8px;
}

.section-heading h2 {
    margin: 0;
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(25px, 2.8vw, 34px);
    line-height: 1.2;
}

.section-heading p {
    margin: 7px 0 0;
    color: #88756E;
    font-size: 12px;
}

.section-note {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    flex: 0 0 auto;
    padding: 10px 15px;
    border: 1px solid #D6E2EA;
    border-radius: 999px;
    background: #F2F7FA;
    color: #49677F;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .65px;
    white-space: nowrap;
}

/* Full-width opportunity rows */
.opportunity-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 13px;
}

.opportunity-card {
    position: relative;
    display: grid;
    grid-template-columns: minmax(210px, .95fr) minmax(230px, 1.2fr) minmax(190px, .8fr);
    grid-template-rows: auto 1fr auto;
    align-items: center;
    column-gap: 22px;
    row-gap: 9px;
    width: 100%;
    max-width: none;
    justify-self: stretch;
    padding: 17px 20px;
    overflow: hidden;
    border: 1px solid #E8DDD4;
    border-radius: 17px;
    background: rgba(255,255,255,.94);
    box-shadow: 0 4px 13px rgba(75,42,36,.035);
    transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
}

.opportunity-card::before {
    content: "";
    position: absolute;
    inset: 0 auto 0 0;
    width: 4px;
    background: #C8D9E8;
}

.opportunity-card:hover {
    transform: translateY(-2px);
    border-color: #D5C3B8;
    box-shadow: 0 9px 20px rgba(75,42,36,.075);
}

.opportunity-card-top {
    grid-column: 1 / -1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 0 10px;
    border-bottom: 1px solid #F0E8E1;
}

.opportunity-card .request-id {
    padding: 5px 8px;
    border-radius: 7px;
    background: #F5ECE7;
    color: #4B2A24;
    font-size: 9px;
    font-weight: 900;
}

.opportunity-card .status-pill {
    padding: 5px 10px;
    border-radius: 999px;
    background: #F5EAC7;
    color: #80652D;
    font-size: 9px;
    font-weight: 900;
}

.opportunity-service {
    grid-column: 1;
    grid-row: 2;
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 0;
}

.opportunity-service-icon {
    flex: 0 0 43px;
    width: 43px;
    height: 43px;
    border-radius: 13px;
    background: #DCE7F0;
    color: #49677F;
    font-size: 18px;
}

.opportunity-label {
    margin-bottom: 3px;
    color: #A96F68;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.15px;
}

.opportunity-service h3 {
    margin: 0;
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 18px;
    line-height: 1.25;
}

.opportunity-customer {
    grid-column: 2;
    grid-row: 2;
    align-self: end;
    margin-bottom: 2px;
    color: #65483F;
    font-size: 10px;
}

.opportunity-description {
    grid-column: 2;
    grid-row: 2;
    align-self: start;
    min-height: 0;
    margin: 23px 0 0;
    color: #88756E;
    font-size: 10px;
    line-height: 1.5;
}

.opportunity-details {
    grid-column: 1 / 3;
    grid-row: 3;
    display: flex;
    flex-wrap: wrap;
    gap: 7px 17px;
    padding: 10px 0 0;
    border-top: 1px solid #F0E8E1;
    border-bottom: 0;
}

.opportunity-details div {
    display: flex;
    align-items: center;
    gap: 6px;
    color: #88756E;
    font-size: 9px;
}

.opportunity-details i {
    color: #7892A8;
}

.opportunity-card-footer {
    grid-column: 3;
    grid-row: 2 / 4;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    justify-content: center;
    gap: 10px;
    height: 100%;
    padding: 0 0 0 15px;
    border-left: 1px solid #F0E8E1;
}

.opportunity-footer-note {
    color: #78835B;
    font-size: 8px;
    font-weight: 800;
    text-align: right;
}

.opportunity-card .btn-quotation,
.opportunity-card .btn-disabled {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-width: 0;
    padding: 9px 14px;
    border-radius: 999px;
    font-size: 9px;
    white-space: nowrap;
}

.empty-state {
    margin: 4px 0 0;
    padding: 42px 20px;
    border: 1px dashed #D9C9BE;
    border-radius: 17px;
    background: rgba(255,255,255,.55);
}

/* Tablet and mobile */
@media (max-width: 900px) {
    .opportunity-card {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        grid-template-rows: auto auto auto auto;
        column-gap: 16px;
    }

    .opportunity-service {
        grid-column: 1;
        grid-row: 2;
    }

    .opportunity-customer {
        grid-column: 2;
        grid-row: 2;
        align-self: center;
        margin: 0;
    }

    .opportunity-description {
        grid-column: 1 / -1;
        grid-row: 3;
        margin: 0;
    }

    .opportunity-details {
        grid-column: 1 / -1;
        grid-row: 4;
    }

    .opportunity-card-footer {
        grid-column: 1 / -1;
        grid-row: 5;
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
        height: auto;
        padding: 11px 0 0;
        border-left: 0;
        border-top: 1px solid #F0E8E1;
    }
}

@media (max-width: 600px) {
    .requests-section {
        padding: 20px 14px;
        border-radius: 20px;
    }

    .section-heading {
        align-items: flex-start;
        flex-direction: column;
        gap: 13px;
        margin-bottom: 17px;
        padding-bottom: 16px;
    }

    .section-heading h2 {
        font-size: 25px;
    }

    .section-note {
        white-space: normal;
    }

    .opportunity-card {
        grid-template-columns: 1fr;
        grid-template-rows: auto;
        gap: 11px;
        padding: 15px;
    }

    .opportunity-card-top,
    .opportunity-service,
    .opportunity-customer,
    .opportunity-description,
    .opportunity-details,
    .opportunity-card-footer {
        grid-column: 1;
        grid-row: auto;
    }

    .opportunity-customer {
        margin: 0;
    }

    .opportunity-description {
        margin: 0;
    }

    .opportunity-details {
        padding: 10px 0;
        border-top: 1px solid #F0E8E1;
        border-bottom: 1px solid #F0E8E1;
    }

    .opportunity-card-footer {
        flex-wrap: wrap;
        gap: 10px;
        padding-top: 2px;
    }

    .opportunity-footer-note {
        text-align: left;
    }
}



/* Fix request-card content overlap: give each content row its own grid track */
.opportunity-card {
    grid-template-rows: auto auto auto auto;
}

.opportunity-service {
    grid-column: 1;
    grid-row: 2;
}

.opportunity-customer {
    grid-column: 2;
    grid-row: 2;
    align-self: center;
    margin: 0;
}

.opportunity-description {
    grid-column: 1 / 3;
    grid-row: 3;
    align-self: start;
    min-height: 0;
    margin: 0;
}

.opportunity-details {
    grid-column: 1 / 3;
    grid-row: 4;
}

.opportunity-card-footer {
    grid-column: 3;
    grid-row: 2 / 5;
}

/* Tablet/mobile layout already stacks the fields; keep that behaviour. */
@media (max-width: 900px) {
    .opportunity-card {
        grid-template-rows: auto auto auto auto auto;
    }

    .opportunity-description {
        grid-column: 1 / -1;
        grid-row: 3;
        margin: 0;
    }

    .opportunity-details {
        grid-column: 1 / -1;
        grid-row: 4;
    }

    .opportunity-card-footer {
        grid-column: 1 / -1;
        grid-row: 5;
    }
}

@media (max-width: 600px) {
    .opportunity-card {
        grid-template-rows: auto;
    }

    .opportunity-service,
    .opportunity-customer,
    .opportunity-description,
    .opportunity-details,
    .opportunity-card-footer {
        grid-column: 1;
        grid-row: auto;
    }
}



/* Give customer identity and request description stronger visual priority */
.opportunity-customer {
    font-size: 14px !important;
    font-weight: 800 !important;
    color: #4B2A24 !important;
    gap: 9px;
}

.opportunity-customer i {
    font-size: 17px !important;
    color: #A96F68 !important;
}

.opportunity-description {
    font-size: 13px !important;
    line-height: 1.7 !important;
    font-weight: 600 !important;
    color: #65483F !important;
    margin-top: 4px !important;
    max-width: 620px;
}

@media (max-width: 600px) {
    .opportunity-customer {
        font-size: 13px !important;
    }

    .opportunity-description {
        font-size: 12px !important;
    }
}



/* =========================================================
   CUSTOMER + REQUEST DETAILS - VISUAL REDESIGN
   Make the two most important pieces of information prominent.
   ========================================================= */

/* Desktop card: service | customer/request details | action */
.opportunity-card {
    grid-template-columns: minmax(210px, .9fr) minmax(300px, 1.35fr) minmax(190px, .75fr) !important;
    grid-template-rows: auto minmax(64px, auto) minmax(68px, auto) auto !important;
    column-gap: 20px !important;
    row-gap: 10px !important;
}

.opportunity-service {
    grid-column: 1 !important;
    grid-row: 2 / 4 !important;
    align-self: center !important;
    align-items: flex-start !important;
}

.opportunity-service-icon {
    width: 48px !important;
    height: 48px !important;
    flex-basis: 48px !important;
}

.opportunity-service h3 {
    font-size: 19px !important;
}

/* Customer identity gets its own soft blush panel */
.opportunity-customer {
    grid-column: 2 !important;
    grid-row: 2 !important;
    display: flex !important;
    align-items: center !important;
    align-self: stretch !important;
    margin: 0 !important;
    padding: 11px 14px !important;
    border: 1px solid #EAD5D1 !important;
    border-radius: 12px !important;
    background: #FBF1EF !important;
    color: #4B2A24 !important;
    font-size: 15px !important;
    font-weight: 900 !important;
}

.opportunity-customer::before {
    content: "CUSTOMER";
    display: block;
    margin-right: 12px;
    color: #A96F68;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.1px;
}

.opportunity-customer i {
    margin-right: 8px;
    color: #A96F68 !important;
    font-size: 18px !important;
}

/* Request description is a separate readable information panel */
.opportunity-description {
    grid-column: 2 !important;
    grid-row: 3 !important;
    align-self: stretch !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
    justify-content: center !important;
    margin: 0 !important;
    padding: 10px 14px !important;
    border: 1px solid #DCE5EC !important;
    border-radius: 12px !important;
    background: #F3F7FA !important;
    color: #65483F !important;
    font-size: 13px !important;
    font-weight: 650 !important;
    line-height: 1.55 !important;
}

.opportunity-description::before {
    content: "CUSTOMER REQUEST";
    display: block;
    margin-bottom: 4px;
    color: #49677F;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.1px;
}

/* Keep the action area clearly separated on the right */
.opportunity-card-footer {
    grid-column: 3 !important;
    grid-row: 2 / 5 !important;
    align-self: stretch !important;
}

/* Location/date remain a full-width footer row */
.opportunity-details {
    grid-column: 1 / 3 !important;
    grid-row: 4 !important;
}

/* Tablet: stack service above customer and description */
@media (max-width: 900px) {
    .opportunity-card {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) !important;
        grid-template-rows: auto auto auto auto auto !important;
    }

    .opportunity-service {
        grid-column: 1 / -1 !important;
        grid-row: 2 !important;
        align-items: center !important;
    }

    .opportunity-customer {
        grid-column: 1 / -1 !important;
        grid-row: 3 !important;
    }

    .opportunity-description {
        grid-column: 1 / -1 !important;
        grid-row: 4 !important;
    }

    .opportunity-details {
        grid-column: 1 / -1 !important;
        grid-row: 5 !important;
    }

    .opportunity-card-footer {
        grid-column: 1 / -1 !important;
        grid-row: 6 !important;
    }
}

@media (max-width: 600px) {
    .opportunity-card {
        grid-template-columns: 1fr !important;
        grid-template-rows: auto !important;
    }

    .opportunity-service,
    .opportunity-customer,
    .opportunity-description,
    .opportunity-details,
    .opportunity-card-footer {
        grid-column: 1 !important;
        grid-row: auto !important;
    }

    .opportunity-customer {
        flex-wrap: wrap;
        font-size: 14px !important;
    }
}



/* Balanced request card: clearer hierarchy, less empty space */
.requests-section {
    padding: 28px clamp(18px, 2.5vw, 30px) !important;
}

.opportunity-grid {
    display: grid !important;
    grid-template-columns: 1fr !important;
    gap: 14px !important;
}

.opportunity-card {
    display: grid !important;
    grid-template-columns: minmax(0, 1fr) minmax(220px, .72fr) !important;
    grid-template-rows: auto auto auto auto !important;
    align-items: center !important;
    column-gap: 18px !important;
    row-gap: 12px !important;
    width: 100% !important;
    max-width: none !important;
    padding: 17px 19px !important;
    border: 1px solid #E7DAD0 !important;
    border-radius: 17px !important;
    background: #FFFFFF !important;
    box-shadow: 0 5px 16px rgba(75,42,36,.045) !important;
}

.opportunity-card-top {
    grid-column: 1 / -1 !important;
    grid-row: 1 !important;
    padding-bottom: 10px !important;
}

.opportunity-service {
    grid-column: 1 !important;
    grid-row: 2 !important;
    align-self: center !important;
    margin: 0 !important;
}

.opportunity-service-icon {
    width: 44px !important;
    height: 44px !important;
    flex-basis: 44px !important;
}

.opportunity-service h3 {
    font-size: 19px !important;
}

/* Customer appears as a neat compact identity chip */
.opportunity-customer {
    grid-column: 2 !important;
    grid-row: 2 !important;
    display: flex !important;
    align-items: center !important;
    align-self: center !important;
    margin: 0 !important;
    padding: 11px 13px !important;
    border: 1px solid #EADBD6 !important;
    border-radius: 12px !important;
    background: #FBF5F2 !important;
    color: #4B2A24 !important;
    font-size: 14px !important;
    font-weight: 800 !important;
}

.opportunity-customer::before {
    content: "CUSTOMER";
    margin-right: 9px;
    color: #A96F68;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: .9px;
}

.opportunity-customer i {
    margin-right: 7px !important;
    color: #A96F68 !important;
    font-size: 17px !important;
}

/* Description gets a full-width, calm information strip */
.opportunity-description {
    grid-column: 1 / -1 !important;
    grid-row: 3 !important;
    align-self: stretch !important;
    min-height: 0 !important;
    margin: 0 !important;
    padding: 12px 14px !important;
    border: 1px solid #E0E8ED !important;
    border-radius: 11px !important;
    background: #F6F8FA !important;
    color: #65483F !important;
    font-size: 13px !important;
    font-weight: 600 !important;
    line-height: 1.55 !important;
}

.opportunity-description::before {
    content: "REQUEST DETAILS";
    display: block;
    margin-bottom: 4px;
    color: #49677F;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1px;
}

/* Bottom row: location/date left, action right */
.opportunity-details {
    grid-column: 1 !important;
    grid-row: 4 !important;
    display: flex !important;
    align-items: center !important;
    gap: 8px 17px !important;
    padding: 4px 0 0 !important;
    border: 0 !important;
}

.opportunity-card-footer {
    grid-column: 2 !important;
    grid-row: 4 !important;
    display: flex !important;
    flex-direction: row !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 12px !important;
    height: auto !important;
    padding: 4px 0 0 !important;
    border: 0 !important;
}

.opportunity-footer-note {
    font-size: 8px !important;
}

.opportunity-card .btn-quotation,
.opportunity-card .btn-disabled {
    padding: 9px 14px !important;
    font-size: 9px !important;
}

/* Responsive stacking */
@media (max-width: 760px) {
    .opportunity-card {
        grid-template-columns: 1fr !important;
        grid-template-rows: auto !important;
        gap: 11px !important;
        padding: 15px !important;
    }

    .opportunity-card-top,
    .opportunity-service,
    .opportunity-customer,
    .opportunity-description,
    .opportunity-details,
    .opportunity-card-footer {
        grid-column: 1 !important;
        grid-row: auto !important;
    }

    .opportunity-card-footer {
        justify-content: space-between !important;
        flex-wrap: wrap !important;
        padding-top: 10px !important;
        border-top: 1px solid #F0E8E1 !important;
    }
}

@media (max-width: 480px) {
    .opportunity-customer {
        flex-wrap: wrap;
        font-size: 13px !important;
    }

    .opportunity-details {
        flex-wrap: wrap !important;
    }
}



/* Make service location and preferred date easy to scan */
.opportunity-details {
    display: grid !important;
    grid-template-columns: repeat(2, minmax(0, max-content)) !important;
    align-items: stretch !important;
    justify-content: start !important;
    gap: 9px !important;
    padding: 5px 0 0 !important;
    border: 0 !important;
}

.opportunity-details div {
    display: flex !important;
    align-items: center !important;
    gap: 9px !important;
    min-height: 42px;
    padding: 9px 13px !important;
    border: 1px solid #D8E3EA !important;
    border-radius: 11px !important;
    background: #F1F6F9 !important;
    color: #49677F !important;
    font-size: 11px !important;
    font-weight: 750 !important;
    line-height: 1.35 !important;
}

.opportunity-details div i {
    flex: 0 0 auto;
    color: #49677F !important;
    font-size: 15px !important;
}

.opportunity-details div span {
    color: #4B2A24 !important;
    font-size: 11px !important;
    font-weight: 800 !important;
}

@media (max-width: 760px) {
    .opportunity-details {
        grid-template-columns: 1fr !important;
        width: 100%;
    }

    .opportunity-details div {
        width: 100%;
    }
}



/* Make the customer label feel connected to the request, not like a large separate panel */
.opportunity-customer {
    justify-self: start !important;
    width: fit-content !important;
    max-width: 270px !important;
    min-width: 0 !important;
    padding: 8px 12px !important;
    gap: 7px !important;
    border: 1px solid #EADBD6 !important;
    border-radius: 10px !important;
    background: #FCF7F5 !important;
    font-size: 13px !important;
    line-height: 1.25 !important;
}

.opportunity-customer::before {
    margin-right: 3px !important;
    font-size: 7px !important;
    letter-spacing: .75px !important;
}

.opportunity-customer i {
    margin-right: 2px !important;
    font-size: 15px !important;
}

@media (max-width: 760px) {
    .opportunity-customer {
        width: fit-content !important;
        max-width: 100% !important;
    }
}



/* Compact the ENTIRE opportunity card, not just the customer label */
.opportunity-grid {
    display: grid !important;
    grid-template-columns: minmax(0, 1fr) !important;
    justify-items: center !important;
    gap: 12px !important;
}

.opportunity-card {
    width: min(100%, 1280px) !important;
    max-width: 1280px !important;
    justify-self: center !important;
    padding: 14px 16px !important;
    column-gap: 15px !important;
    row-gap: 9px !important;
    border-radius: 15px !important;
}

/* Reduce the card's vertical footprint while keeping information readable */
.opportunity-card-top {
    padding-bottom: 8px !important;
}

.opportunity-service-icon {
    width: 40px !important;
    height: 40px !important;
    flex-basis: 40px !important;
}

.opportunity-service h3 {
    font-size: 17px !important;
}

.opportunity-customer {
    padding: 7px 10px !important;
    font-size: 12px !important;
}

.opportunity-description {
    padding: 9px 12px !important;
    font-size: 12px !important;
    line-height: 1.45 !important;
}

.opportunity-details div {
    min-height: 36px !important;
    padding: 7px 10px !important;
    font-size: 10px !important;
}

.opportunity-details div span {
    font-size: 10px !important;
}

.opportunity-card-footer {
    gap: 9px !important;
}

.opportunity-card .btn-quotation,
.opportunity-card .btn-disabled {
    padding: 8px 12px !important;
    font-size: 9px !important;
}

/* Smaller screens use the full available width */
@media (max-width: 760px) {
    .opportunity-card {
        width: 100% !important;
        max-width: 100% !important;
        padding: 13px !important;
    }
}



/* =========================================================
   AVAILABLE OPPORTUNITY CARD - BALANCED THREE-COLUMN DESIGN
   Service | Customer + request details | Provider action
   ========================================================= */

.requests-section {
    padding: 28px clamp(18px, 2.5vw, 32px) !important;
}

.opportunity-grid {
    display: grid !important;
    grid-template-columns: 1fr !important;
    gap: 16px !important;
}

.opportunity-card {
    display: grid !important;
    grid-template-columns:
        minmax(230px, .88fr)
        minmax(330px, 1.35fr)
        minmax(205px, .78fr) !important;
    grid-template-rows: auto minmax(62px, auto) auto auto !important;
    grid-template-areas:
        "top top top"
        "service customer action"
        "service description action"
        "details details details" !important;
    align-items: center !important;
    column-gap: 22px !important;
    row-gap: 12px !important;
    width: 100% !important;
    max-width: 1450px !important;
    justify-self: center !important;
    padding: 16px 18px 14px !important;
    border: 1px solid #E7DAD0 !important;
    border-radius: 18px !important;
    background: #FFFFFF !important;
    box-shadow: 0 6px 18px rgba(75,42,36,.05) !important;
}

/* Request ID and status */
.opportunity-card-top {
    grid-area: top !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    padding-bottom: 10px !important;
    border-bottom: 1px solid #F0E8E1 !important;
}

/* Service category on the left */
.opportunity-service {
    grid-area: service !important;
    display: flex !important;
    align-items: center !important;
    gap: 12px !important;
    align-self: center !important;
    margin: 0 !important;
}

.opportunity-service-icon {
    flex: 0 0 44px !important;
    width: 44px !important;
    height: 44px !important;
    border-radius: 13px !important;
}

.opportunity-service h3 {
    margin: 0 !important;
    font-size: 19px !important;
    line-height: 1.3 !important;
}

/* Customer name: compact chip aligned with the service heading */
.opportunity-customer {
    grid-area: customer !important;
    display: flex !important;
    align-items: center !important;
    justify-self: stretch !important;
    width: 100% !important;
    max-width: none !important;
    margin: 0 !important;
    padding: 10px 13px !important;
    border: 1px solid #EADBD6 !important;
    border-radius: 11px !important;
    background: #FCF6F4 !important;
    color: #4B2A24 !important;
    font-size: 13px !important;
    font-weight: 850 !important;
}

.opportunity-customer::before {
    content: "CUSTOMER";
    margin-right: 10px !important;
    color: #A96F68 !important;
    font-size: 8px !important;
    font-weight: 900 !important;
    letter-spacing: .9px !important;
}

.opportunity-customer i {
    margin-right: 7px !important;
    color: #A96F68 !important;
    font-size: 16px !important;
}

/* Customer's description in its own, full middle-column strip */
.opportunity-description {
    grid-area: description !important;
    display: block !important;
    align-self: stretch !important;
    min-height: 0 !important;
    margin: 0 !important;
    padding: 10px 13px !important;
    border: 1px solid #DDE6EC !important;
    border-radius: 11px !important;
    background: #F5F8FA !important;
    color: #65483F !important;
    font-size: 12px !important;
    font-weight: 650 !important;
    line-height: 1.5 !important;
}

.opportunity-description::before {
    content: "REQUEST DETAILS";
    display: block;
    margin-bottom: 4px;
    color: #49677F;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1px;
}

/* Right-side action panel */
.opportunity-card-footer {
    grid-area: action !important;
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    align-self: stretch !important;
    gap: 12px !important;
    height: 100% !important;
    margin: 0 !important;
    padding: 8px 0 8px 18px !important;
    border-left: 1px solid #F0E8E1 !important;
}

.opportunity-footer-note {
    color: #78835B !important;
    font-size: 9px !important;
    font-weight: 850 !important;
    text-align: center !important;
}

.opportunity-card .btn-quotation,
.opportunity-card .btn-disabled {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
    min-width: 0 !important;
    padding: 10px 15px !important;
    border-radius: 999px !important;
    font-size: 9px !important;
    white-space: nowrap !important;
}

/* Location and date share one clean footer row */
.opportunity-details {
    grid-area: details !important;
    display: flex !important;
    align-items: center !important;
    flex-wrap: wrap !important;
    gap: 9px !important;
    margin: 0 !important;
    padding: 11px 0 0 !important;
    border-top: 1px solid #F0E8E1 !important;
    border-bottom: 0 !important;
}

.opportunity-details div {
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    min-height: 36px !important;
    padding: 7px 11px !important;
    border: 1px solid #D8E3EA !important;
    border-radius: 10px !important;
    background: #F1F6F9 !important;
    color: #4B2A24 !important;
    font-size: 10px !important;
    font-weight: 800 !important;
}

.opportunity-details div i {
    color: #49677F !important;
    font-size: 14px !important;
}

.opportunity-details div span {
    color: #4B2A24 !important;
    font-size: 10px !important;
    font-weight: 800 !important;
}

/* Tablet: action spans full width beneath details */
@media (max-width: 980px) {
    .opportunity-card {
        grid-template-columns: minmax(190px, .8fr) minmax(260px, 1.2fr) !important;
        grid-template-rows: auto auto auto auto auto !important;
        grid-template-areas:
            "top top"
            "service customer"
            "service description"
            "details details"
            "action action" !important;
        column-gap: 16px !important;
    }

    .opportunity-card-footer {
        flex-direction: row !important;
        justify-content: flex-end !important;
        align-items: center !important;
        height: auto !important;
        padding: 11px 0 0 !important;
        border-left: 0 !important;
        border-top: 1px solid #F0E8E1 !important;
    }
}

/* Mobile: simple vertical flow */
@media (max-width: 640px) {
    .requests-section {
        padding: 19px 13px !important;
    }

    .opportunity-card {
        grid-template-columns: 1fr !important;
        grid-template-rows: auto !important;
        grid-template-areas:
            "top"
            "service"
            "customer"
            "description"
            "details"
            "action" !important;
        gap: 11px !important;
        padding: 14px !important;
    }

    .opportunity-customer {
        width: fit-content !important;
        max-width: 100% !important;
    }

    .opportunity-details {
        display: grid !important;
        grid-template-columns: 1fr !important;
        width: 100% !important;
    }

    .opportunity-details div {
        width: 100% !important;
    }

    .opportunity-card-footer {
        flex-wrap: wrap !important;
        justify-content: space-between !important;
    }
}


/* =========================================================
   NAVIGATION: MATCH THE UPLOADED QUOTATIONS PAGE REFERENCE
   ========================================================= */
/* Match the My Bookings page theme */

        :root{

            --eh-cream:#F4EEE7;--eh-paper:#FFFCF8;--eh-burgundy:#4B2A24;

            --eh-ink:#65483F;--eh-muted:#88756E;--eh-pink:#E7C9C5;

            --eh-dusty:#A96F68;--eh-butter:#F0E3C9;--eh-sage:#DCE7D8;

            --eh-blue:#C8D9E8;--eh-blue-deep:#49677F;--eh-line:#E3D5CC;

        }

        body{background:#F4EEE7!important;color:#65483F;font-family:'Nunito',sans-serif}

        .topbar{

            position:sticky;top:0;z-index:1050;display:grid;

            grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;

            width:100%;min-height:57px;padding:7px 4.5%;

            background:#FFFCF8;border-bottom:1px solid #E3D5CC;

        }

        .nav-brand{color:#4B2A24!important;gap:8px}

        .nav-brand span{font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}

        .nav-brand i{font-size:19px}

        .center-nav{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}

        .center-nav a{position:relative;color:#4B2A24;font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase}

        .center-nav a:hover,.center-nav a.active{color:#49677F}

        .center-nav a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:#A96F68}

        .top-actions{display:flex;justify-content:flex-end;align-items:center;gap:9px}

        .top-icon{position:relative;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;background:transparent;color:#4B2A24;font-size:15px;text-decoration:none}

        .top-icon:hover{background:#E7C9C5;color:#4B2A24}

        .notification-dropdown{top:calc(100% + 9px)!important;right:0!important;width:340px;max-width:calc(100vw - 24px);padding:0;overflow:hidden;border:1px solid #E3D5CC;border-radius:3px;background:#FFFCF8;box-shadow:0 12px 30px rgba(75,42,36,.12)}

        .notification-header,.notification-list,.notification-footer{background:#FFFCF8;border-color:#E3D5CC}

        .notification-header{padding:14px 17px;border-bottom:1px solid #E3D5CC}

        .notification-header strong,.notification-item-title{color:#4B2A24}

        .notification-list{max-height:320px;overflow-y:auto}

        .notification-item{background:#FFFCF8;border-color:#E3D5CC}

        .notification-item.unread{background:#FBF3E9;box-shadow:inset 3px 0 #A96F68}

        .notification-item:hover{background:#F7EFE3}

        .notification-message{color:#88756E}

        .notification-footer{padding:12px;text-align:center;border-top:1px solid #E3D5CC}

        .notification-footer a{color:#4B2A24;font-size:12px;font-weight:800}

        
/* Responsive navigation rules copied from the Quotations reference */
@media(max-width:1100px){.topbar{padding-right:3% !important;padding-left:3% !important;gap:12px !important}.center-nav{gap:13px !important}}
@media(max-width:850px){.topbar{display:flex !important;flex-wrap:wrap !important;justify-content:space-between !important;min-height:auto !important;padding:11px 18px !important;gap:12px !important}.center-nav{order:3 !important;width:100% !important;justify-content:center !important;flex-wrap:wrap !important;gap:12px 20px !important;padding:5px 0 3px !important}.top-actions{margin-left:auto !important}}
@media(max-width:600px){.center-nav{gap:10px 14px !important}.center-nav a{font-size:9px !important}.top-actions{gap:4px !important}}



/* Final requested fixes: dashboard announcement palette + no unread accent stripe */
.provider-announcement {
    background: linear-gradient(90deg, #55201D 0%, #8D9366 58%, #BD8589 100%) !important;
    color: #FFF8EB !important;
}
.provider-announcement span,
.provider-announcement i,
.provider-announcement-item i {
    color: #FFF8EB !important;
}
#notificationMenu .notification-item.unread,
#notificationMenu .notification-item.unread:hover,
.notification-menu .notification-item.unread {
    border-left: 0 !important;
    box-shadow: none !important;
}
#notificationMenu .notification-item.unread::before,
#notificationMenu .notification-item.unread::after,
.notification-menu .notification-item.unread::before,
.notification-menu .notification-item.unread::after {
    content: none !important;
    display: none !important;
}



/* WORKFLOW CARDS: BOLDER EASEHOME COLOUR PALETTE */
.workflow-step:nth-child(1) {
    background: #E3ECF5 !important;
    border: 1.5px solid #AFC5D9 !important;
}
.workflow-step:nth-child(3) {
    background: #F3DEDA !important;
    border: 1.5px solid #D9ADA6 !important;
}
.workflow-step:nth-child(5) {
    background: #E7EBD9 !important;
    border: 1.5px solid #B9C69F !important;
}
.workflow-step:nth-child(1) .workflow-number { color: #49677F !important; }
.workflow-step:nth-child(3) .workflow-number { color: #A96F68 !important; }
.workflow-step:nth-child(5) .workflow-number { color: #687B4D !important; }

</style>


<style id="bookings-reference-navigation">
.topbar{position:sticky;top:0;z-index:1050;display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;width:100%;min-height:57px;padding:7px 4.5%;background:#FFFCF8;border-bottom:1px solid var(--eh-line)}.nav-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;color:var(--eh-burgundy)!important;white-space:nowrap}.nav-brand span{font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}.nav-brand i{font-size:19px}.center-nav{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}.center-nav a{position:relative;color:var(--eh-burgundy);font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;transition:color .2s}.center-nav a:hover,.center-nav a.active{color:var(--eh-blue-deep)}.center-nav a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--eh-dusty)}.top-actions{display:flex;justify-content:flex-end;align-items:center;gap:9px}.top-icon{position:relative;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;background:transparent;color:var(--eh-burgundy);font-size:15px;text-decoration:none}.top-icon:hover{background:var(--eh-pink);color:var(--eh-burgundy)}.top-icon .badge{min-width:17px;padding:3px 5px;border-radius:20px;background:#e83e52!important;color:#fff;font-size:9px;line-height:1}
.notification-dropdown{top:calc(100% + 9px)!important;right:0!important;width:340px;max-width:calc(100vw - 24px);padding:0;overflow:hidden;border:1px solid var(--eh-line);border-radius:3px;background:var(--eh-paper);box-shadow:0 12px 30px rgba(75,42,36,.12)}.notification-header,.notification-list,.notification-footer{background:var(--eh-paper);border-color:var(--eh-line)}.notification-header{padding:14px 17px;border-bottom:1px solid var(--eh-line)}.notification-header strong{color:var(--eh-burgundy);font-size:13px}.notification-list{max-height:320px;overflow-y:auto}.notification-item{display:block;width:100%;padding:14px 17px;text-align:left;background:var(--eh-paper);border:0;border-bottom:1px solid var(--eh-line);white-space:normal}.notification-item.unread{background:#FBF3E9;box-shadow:inset 3px 0 var(--eh-dusty)}.notification-item:hover{background:#F7EFE3}.notification-message{white-space:normal;overflow-wrap:anywhere;font-size:12px;color:var(--eh-muted)}.notification-footer{padding:12px;text-align:center;border-top:1px solid var(--eh-line)}.notification-footer a{color:var(--eh-burgundy);font-size:12px;font-weight:800}

/* Bookings.php navigation reference: responsive navigation */
@media(max-width:1100px){.topbar{padding-right:3% !important;padding-left:3% !important;gap:12px !important}.center-nav{gap:13px !important}}
@media(max-width:850px){.topbar{display:flex !important;flex-wrap:wrap !important;justify-content:space-between !important;min-height:auto !important;padding:11px 18px !important;gap:12px !important}.center-nav{order:3 !important;width:100% !important;justify-content:center !important;flex-wrap:wrap !important;gap:12px 20px !important;padding:5px 0 3px !important}.top-actions{margin-left:auto !important}}
@media(max-width:600px){.center-nav{gap:10px 14px !important}.center-nav a{font-size:9px !important}.top-actions{gap:4px !important}}

</style>

<style id="easehome-shared-top-navigation">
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
</style>



<style>

/* Anchor the notification panel to the visible bottom border of the navigation.
   On wrapped/tablet layouts the sticky header's box includes extra vertical space,
   so compensate for that space instead of letting the panel float below it. */
.topbar {
    position: sticky !important;
}
.topbar .notification-wrapper {
    position: static !important;
}
.topbar .notification-menu {
    position: absolute !important;
    top: calc(100% - 2px) !important;
    margin-top: 0 !important;
    transform: none !important;
    right: 4.5% !important;
    width: 340px !important;
    max-width: calc(100vw - 28px) !important;
    padding: 0 !important;
    overflow: hidden !important;
    border: 1px solid #d9dce5 !important;
    border-radius: 14px !important;
    background: #fffdf8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
}
.notification-menu-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 15px 16px;
    background: #f7f8fb;
    border-bottom: 1px solid #e4e6ec;
}
.notification-menu-heading > div {
    display: flex;
    flex-direction: column;
    gap: 3px;
}
.notification-menu-heading strong {
    color: #4e3629;
    font-size: 13px;
    font-weight: 800;
}
.notification-menu-heading > div > span {
    color: #8995a6;
    font-size: 10px;
}
.notification-unread-count {
    flex: 0 0 auto;
    padding: 5px 8px;
    border-radius: 20px;
    background: #e5e9f0;
    color: #61758f;
    font-size: 9px;
    font-weight: 800;
}
.notification-menu-list {
    max-height: 340px;
    overflow-y: auto;
    background: #fffdf8;
}
.notification-menu-form {
    margin: 0;
    border-bottom: 1px solid #e9eaf0;
}
.notification-menu-item {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    width: 100%;
    padding: 13px 15px;
    border: 0;
    background: #fffdf8;
    color: #4e3629;
    text-align: left;
    transition: background .2s ease;
}
.notification-menu-item:hover,
.notification-menu-item.unread {
    background: #f1f4f8;
}
.notification-menu-icon {
    display: inline-flex;
    flex: 0 0 32px;
    width: 32px;
    height: 32px;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: #e5e9f0;
    color: #61758f;
    font-size: 13px;
}
.notification-menu-copy {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
    gap: 5px;
}
.notification-menu-title-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.notification-menu-title-row strong {
    color: #4e3629;
    font-size: 11px;
    font-weight: 800;
}
.notification-menu-message {
    color: #786b64;
    font-size: 10px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}
.notification-menu-copy small {
    color: #8995a6;
    font-size: 9px;
}
.notification-unread-dot {
    flex: 0 0 7px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #8295ad;
}
.notification-read-label {
    flex: 0 0 auto;
    color: #61758f;
    font-size: 9px;
    font-weight: 700;
}
.notification-mark-read {
    align-self: flex-start;
    padding: 4px 8px;
    border: 1px solid #d9dce5;
    border-radius: 20px;
    color: #61758f;
    font-size: 9px;
    font-weight: 800;
}
.notification-menu-item:hover .notification-mark-read {
    background: #e9edf3;
    color: #344b66;
}
.notification-menu-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 7px;
    padding: 30px 16px;
    color: #786b64;
    text-align: center;
}
.notification-menu-empty i {
    color: #8295ad;
    font-size: 25px;
}
.notification-menu-empty strong {
    color: #4e3629;
    font-size: 12px;
}
.notification-menu-empty span {
    font-size: 10px;
}
.notification-menu-footer {
    padding: 11px 14px;
    border-top: 1px solid #e4e6ec;
    background: #e9edf3;
    text-align: center;
}
.notification-menu-footer a {
    color: #4e3629 !important;
    font-size: 10px;
    font-weight: 800;
    text-decoration: none;
}
.notification-menu-footer a:hover {
    color: #344b66 !important;
}
.topbar .top-actions .notification-bell > .badge {
    position: absolute !important;
    top: -2px !important;
    right: -2px !important;
    left: auto !important;
    min-width: 17px !important;
    padding: 3px 5px !important;
    border: 0 !important;
    border-radius: 20px !important;
    background: #e83e52 !important;
    color: #fff !important;
    font-size: 9px !important;
    line-height: 1 !important;
}
@media (max-width: 850px) {
    .topbar .notification-menu {
        top: calc(100% - 2px) !important;
        margin-top: 0 !important;
        right: 18px !important;
        left: auto !important;
        transform: none !important;
    }
}
@media (max-width: 480px) {
    .topbar .notification-menu {
        top: calc(100% - 2px) !important;
        margin-top: 0 !important;
        right: 12px !important;
        left: auto !important;
        width: 340px !important;
        max-width: calc(100vw - 24px) !important;
        transform: none !important;
    }
}


/* =========================================================
   AVAILABLE OPPORTUNITIES - PROFESSIONAL REQUEST CARD REFINEMENT
   Scoped only to the Available Opportunities section.
   ========================================================= */
.requests-section {
    padding: 32px clamp(22px, 3vw, 40px) !important;
    border: 1px solid #e6d9d0 !important;
    border-radius: 24px !important;
    background: linear-gradient(145deg, #fffdfa 0%, #f8f6f2 100%) !important;
    box-shadow: 0 14px 34px rgba(75, 42, 36, .055) !important;
}

.requests-section .section-heading {
    align-items: center !important;
    margin-bottom: 26px !important;
    padding-bottom: 22px !important;
    border-bottom: 1px solid #e9dfd8 !important;
}

.requests-section .section-heading > div:first-child::before {
    width: 3px !important;
    background: linear-gradient(180deg, #a6ad7a, #7f8b5e) !important;
}

.requests-section .section-heading .table-kicker {
    margin-bottom: 7px !important;
    color: #718ba2 !important;
    font-size: 9px !important;
    letter-spacing: 1.9px !important;
}

.requests-section .section-heading h2 {
    color: #43251f !important;
    font-size: clamp(27px, 2.6vw, 36px) !important;
    letter-spacing: -.5px !important;
}

.requests-section .section-heading p {
    margin-top: 8px !important;
    color: #82736d !important;
    font-size: 12px !important;
}

.requests-section .section-note {
    padding: 11px 16px !important;
    border-color: #d6e2eb !important;
    background: #f3f7fa !important;
    color: #49677f !important;
    font-size: 9px !important;
    letter-spacing: .7px !important;
}

.requests-section .opportunity-grid {
    gap: 17px !important;
}

.requests-section .opportunity-card {
    grid-template-columns: minmax(220px, 1fr) minmax(270px, 1.35fr) minmax(205px, .82fr) !important;
    grid-template-rows: auto minmax(125px, auto) auto !important;
    column-gap: 25px !important;
    row-gap: 12px !important;
    padding: 19px 22px 17px !important;
    border: 1px solid #e7dbd2 !important;
    border-radius: 19px !important;
    background: #fff !important;
    box-shadow: 0 5px 17px rgba(75, 42, 36, .045) !important;
    transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease !important;
}

.requests-section .opportunity-card::before {
    width: 4px !important;
    background: linear-gradient(180deg, #c5d8e7, #8fa9bf) !important;
}

.requests-section .opportunity-card:hover {
    transform: translateY(-2px) !important;
    border-color: #d6c4b8 !important;
    box-shadow: 0 12px 26px rgba(75, 42, 36, .085) !important;
}

.requests-section .opportunity-card-top {
    padding-bottom: 11px !important;
    border-bottom-color: #eee6e0 !important;
}

.requests-section .opportunity-card .request-id {
    padding: 6px 10px !important;
    border: 1px solid #eee2da !important;
    border-radius: 8px !important;
    background: #f8f1ed !important;
    color: #56352d !important;
    font-size: 9px !important;
    letter-spacing: .2px !important;
}

.requests-section .opportunity-card .status-pill {
    padding: 6px 12px !important;
    border: 1px solid #f0e1b9 !important;
    border-radius: 999px !important;
    background: #fbf3dc !important;
    color: #86692f !important;
    font-size: 9px !important;
}

.requests-section .opportunity-service {
    grid-column: 1 !important;
    grid-row: 2 !important;
    gap: 14px !important;
    align-self: center !important;
}

.requests-section .opportunity-service-icon {
    flex-basis: 48px !important;
    width: 48px !important;
    height: 48px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    border: 1px solid #d8e4ed !important;
    border-radius: 15px !important;
    background: #eaf1f6 !important;
    color: #52718a !important;
    font-size: 19px !important;
}

.requests-section .opportunity-label {
    margin-bottom: 5px !important;
    color: #a36d65 !important;
    font-size: 8px !important;
    letter-spacing: 1.25px !important;
}

.requests-section .opportunity-service h3 {
    color: #482a24 !important;
    font-size: 19px !important;
    line-height: 1.3 !important;
}

.requests-section .opportunity-customer {
    grid-column: 2 !important;
    grid-row: 2 !important;
    align-self: start !important;
    display: flex !important;
    align-items: center !important;
    gap: 11px !important;
    margin: 0 !important;
    padding: 12px 14px !important;
    border: 1px solid #eddfd9 !important;
    border-radius: 13px !important;
    background: #fbf7f5 !important;
    color: #56372f !important;
    font-size: 12px !important;
    font-weight: 700 !important;
}

.requests-section .opportunity-customer i {
    color: #a97870 !important;
    font-size: 17px !important;
}

.requests-section .opportunity-description {
    grid-column: 2 !important;
    grid-row: 2 !important;
    align-self: end !important;
    margin: 0 !important;
    min-height: 0 !important;
    padding: 12px 14px !important;
    border: 1px solid #dce6ed !important;
    border-radius: 13px !important;
    background: #f5f8fa !important;
    color: #5d6f7d !important;
    font-size: 11px !important;
    line-height: 1.55 !important;
}

.requests-section .opportunity-details {
    grid-column: 1 / 3 !important;
    grid-row: 3 !important;
    gap: 8px 10px !important;
    padding: 12px 0 0 !important;
    border-top: 1px solid #eee6e0 !important;
}

.requests-section .opportunity-details div {
    min-height: 37px !important;
    gap: 8px !important;
    padding: 8px 11px !important;
    border: 1px solid #dce6ed !important;
    border-radius: 10px !important;
    background: #f4f7f9 !important;
    color: #5b6d7a !important;
    font-size: 10px !important;
    font-weight: 600 !important;
}

.requests-section .opportunity-details i {
    color: #5b7a94 !important;
    font-size: 14px !important;
}

.requests-section .opportunity-card-footer {
    grid-column: 3 !important;
    grid-row: 2 / 4 !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 13px !important;
    padding: 0 0 0 20px !important;
    border-left: 1px solid #eee6e0 !important;
}

.requests-section .opportunity-footer-note {
    color: #7c845e !important;
    font-size: 9px !important;
    font-weight: 800 !important;
    text-align: center !important;
}

.requests-section .opportunity-card .btn-quotation,
.requests-section .opportunity-card .btn-disabled {
    min-height: 41px !important;
    padding: 11px 17px !important;
    border-radius: 999px !important;
    font-size: 10px !important;
    font-weight: 800 !important;
    box-shadow: 0 5px 13px rgba(75, 42, 36, .12) !important;
}

.requests-section .opportunity-card .btn-quotation:focus-visible {
    outline: 3px solid rgba(91, 122, 148, .35) !important;
    outline-offset: 3px !important;
}

.requests-section .empty-state {
    border-color: #d9c9be !important;
    background: rgba(255, 255, 255, .72) !important;
}

@media (max-width: 900px) {
    .requests-section .opportunity-card {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) !important;
        grid-template-rows: auto auto auto auto !important;
        column-gap: 17px !important;
    }
    .requests-section .opportunity-service { grid-column: 1 !important; grid-row: 2 !important; }
    .requests-section .opportunity-customer { grid-column: 2 !important; grid-row: 2 !important; align-self: center !important; }
    .requests-section .opportunity-description { grid-column: 1 / -1 !important; grid-row: 3 !important; }
    .requests-section .opportunity-details { grid-column: 1 / -1 !important; grid-row: 4 !important; }
    .requests-section .opportunity-card-footer {
        grid-column: 1 / -1 !important;
        grid-row: 5 !important;
        flex-direction: row !important;
        justify-content: space-between !important;
        padding: 13px 0 0 !important;
        border-left: 0 !important;
        border-top: 1px solid #eee6e0 !important;
    }
}

@media (max-width: 600px) {
    .requests-section { padding: 21px 15px !important; border-radius: 19px !important; }
    .requests-section .section-heading { align-items: flex-start !important; gap: 13px !important; }
    .requests-section .section-heading h2 { font-size: 25px !important; }
    .requests-section .opportunity-card {
        grid-template-columns: 1fr !important;
        grid-template-rows: auto !important;
        gap: 12px !important;
        padding: 15px !important;
    }
    .requests-section .opportunity-card-top,
    .requests-section .opportunity-service,
    .requests-section .opportunity-customer,
    .requests-section .opportunity-description,
    .requests-section .opportunity-details,
    .requests-section .opportunity-card-footer {
        grid-column: 1 !important;
        grid-row: auto !important;
    }
    .requests-section .opportunity-customer { align-self: stretch !important; }
    .requests-section .opportunity-details { padding: 11px 0 !important; }
    .requests-section .opportunity-card-footer { flex-wrap: wrap !important; justify-content: space-between !important; }
}



/* Bold colour treatment: Available Opportunities cards only */
.requests-section .opportunity-card {
    border: 1px solid #d9b4a5 !important;
    background: linear-gradient(135deg, #fffaf5 0%, #fff 58%, #f8f0e9 100%) !important;
    box-shadow: 0 8px 22px rgba(105, 48, 38, .10) !important;
}
.requests-section .opportunity-card::before {
    width: 6px !important;
    background: linear-gradient(180deg, #d85b3f 0%, #8f2f32 100%) !important;
}
.requests-section .opportunity-card:hover {
    border-color: #bd7059 !important;
    box-shadow: 0 14px 30px rgba(105, 48, 38, .17) !important;
}
.requests-section .opportunity-card-top {
    border-bottom-color: #ead2c7 !important;
}
.requests-section .opportunity-card .request-id {
    border-color: #e7b9a7 !important;
    background: #f8dfd4 !important;
    color: #842f2b !important;
    font-weight: 900 !important;
}
.requests-section .opportunity-card .status-pill {
    border-color: #e5bd58 !important;
    background: #ffe7a3 !important;
    color: #744b08 !important;
    font-weight: 900 !important;
}
.requests-section .opportunity-service-icon {
    border-color: #0f766e !important;
    background: #0f766e !important;
    color: #fff !important;
    box-shadow: 0 5px 13px rgba(15, 118, 110, .22) !important;
}
.requests-section .opportunity-label {
    color: #bd4935 !important;
    font-weight: 900 !important;
}
.requests-section .opportunity-service h3 {
    color: #54201f !important;
    font-weight: 800 !important;
}
.requests-section .opportunity-customer {
    border-color: #e8bdb0 !important;
    background: #fff0e9 !important;
    color: #702f2a !important;
}
.requests-section .opportunity-customer i {
    color: #c14d3b !important;
}
.requests-section .opportunity-description {
    border-color: #a9d8d2 !important;
    background: #e6f5f2 !important;
    color: #174f4b !important;
}
.requests-section .opportunity-details {
    border-top-color: #ead2c7 !important;
}
.requests-section .opportunity-details div {
    border-color: #b8d3e5 !important;
    background: #e8f1f8 !important;
    color: #244d6b !important;
}
.requests-section .opportunity-details i {
    color: #176b9a !important;
}
.requests-section .opportunity-card-footer {
    border-left-color: #ead2c7 !important;
}
.requests-section .opportunity-footer-note {
    color: #0f766e !important;
}
.requests-section .opportunity-card .btn-quotation {
    border-color: #8f2f32 !important;
    background: linear-gradient(135deg, #a83e35 0%, #70252c 100%) !important;
    color: #fff !important;
    box-shadow: 0 7px 16px rgba(112, 37, 44, .25) !important;
}
.requests-section .opportunity-card .btn-quotation:hover {
    background: linear-gradient(135deg, #c34d3c 0%, #842c34 100%) !important;
    transform: translateY(-1px) !important;
}
.requests-section .opportunity-card .btn-quotation:focus-visible {
    outline-color: rgba(195, 77, 60, .42) !important;
}
</style>

<style id="provider-profile-notification-dropdown">
.notification-wrapper{position:relative}
.notification-count{position:absolute;top:-5px;right:-5px;display:grid;place-items:center;min-width:16px;height:16px;padding:0 4px;border:2px solid #fffdf8;border-radius:20px;background:#a94f4a;color:#fff;font-size:8px;font-weight:900}
.notification-menu{position:absolute;top:43px;right:-45px;z-index:1200;width:350px;max-width:calc(100vw - 28px);overflow:hidden;border:1px solid #eadfce;border-radius:15px;background:#fffdf8;box-shadow:0 14px 38px rgba(65,43,35,.16);opacity:0;visibility:hidden;transform:translateY(8px);transition:opacity .18s ease,transform .18s ease,visibility .18s}
.notification-menu.show{opacity:1;visibility:visible;transform:translateY(0)}
.notification-menu-header{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:16px 17px 13px;border-bottom:1px solid #eee4d8;background:#fffaf2}
.notification-menu-header>div{display:flex;flex-direction:column;gap:3px}
.notification-menu-header strong{color:#55201d;font-size:13px;font-weight:900}
.notification-menu-header>div span{color:#8b7068;font-size:10px}
.notification-unread-count{padding:5px 8px;border-radius:20px;background:#f3dfdc;color:#8b4945;font-size:9px;font-weight:900;white-space:nowrap}
.notification-menu-list{max-height:345px;overflow-y:auto}
.mark-notification-form{margin:0}
.notification-item{display:flex;gap:11px;padding:13px 15px;border-bottom:1px solid #f0e9e1;background:#fffdf8}
.notification-item.unread{background:#f8f7f2}
.notification-item-icon{display:grid;place-items:center;flex:0 0 31px;width:31px;height:31px;border-radius:10px;background:#d9dce5;color:#49677f;font-size:13px}
.notification-item-content{min-width:0;flex:1}
.notification-item-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
.notification-item-top strong{color:#55201d;font-size:11px;font-weight:900;line-height:1.35}
.notification-unread-dot{width:7px;height:7px;flex:0 0 7px;border-radius:50%;background:#bd8589}
.notification-read-label{color:#9b8b81;font-size:9px}
.notification-item-content p{margin:5px 0 8px;color:#75665f;font-size:10px;line-height:1.55;overflow-wrap:anywhere}
.notification-item-bottom{display:flex;align-items:center;justify-content:space-between;gap:8px}
.notification-item-bottom small{color:#a09289;font-size:9px}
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
@media(max-width:600px){.notification-menu{right:-42px;width:min(350px,calc(100vw - 24px))}}
</style>



<style id="service-requests-dashboard-color-theme">
/* EaseHome dashboard palette: colour changes only, existing layout preserved. */
body { background: #F4EEE7 !important; color: #65483F !important; }
.requests-section {
    border-color: #E3D5CC !important;
    background: linear-gradient(145deg, #FFFCF8 0%, #F8F4EF 100%) !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.07) !important;
}
.requests-section .section-heading { border-bottom-color: #E3D5CC !important; }
.requests-section .section-heading > div:first-child::before {
    background: linear-gradient(180deg, #A96F68, #4B2A24) !important;
}
.requests-section .section-heading .table-kicker { color: #49677F !important; }
.requests-section .section-heading h2 { color: #4B2A24 !important; }
.requests-section .section-heading p { color: #88756E !important; }
.requests-section .section-note {
    border-color: #C8D9E8 !important;
    background: #EEF4F8 !important;
    color: #49677F !important;
}
.requests-section .opportunity-card {
    border-color: #E3D5CC !important;
    background: #FFFCF8 !important;
    box-shadow: 0 8px 22px rgba(75,42,36,.07) !important;
}
.requests-section .opportunity-card::before {
    background: linear-gradient(180deg, #A96F68 0%, #4B2A24 100%) !important;
}
.requests-section .opportunity-card:hover {
    border-color: #A96F68 !important;
    box-shadow: 0 14px 28px rgba(75,42,36,.12) !important;
}
.requests-section .opportunity-card-top { border-bottom-color: #E3D5CC !important; }
.requests-section .opportunity-card .request-id {
    border-color: #E7C9C5 !important;
    background: #F7E9E6 !important;
    color: #4B2A24 !important;
}
.requests-section .opportunity-card .status-pill {
    border-color: #E8D8B8 !important;
    background: #F0E3C9 !important;
    color: #745D35 !important;
}
.requests-section .opportunity-service-icon {
    border-color: #9EAF91 !important;
    background: #DCE7D8 !important;
    color: #4B2A24 !important;
    box-shadow: 0 5px 13px rgba(75,42,36,.10) !important;
}
.requests-section .opportunity-label { color: #A96F68 !important; }
.requests-section .opportunity-service h3 { color: #4B2A24 !important; }
.requests-section .opportunity-customer {
    border-color: #E7C9C5 !important;
    background: #F8ECE9 !important;
    color: #4B2A24 !important;
}
.requests-section .opportunity-customer i { color: #A96F68 !important; }
.requests-section .opportunity-description {
    border-color: #C9D8C4 !important;
    background: #EDF3EA !important;
    color: #4B5D43 !important;
}
.requests-section .opportunity-details { border-top-color: #E3D5CC !important; }
.requests-section .opportunity-details div {
    border-color: #C8D9E8 !important;
    background: #EEF4F8 !important;
    color: #49677F !important;
}
.requests-section .opportunity-details i { color: #49677F !important; }
.requests-section .opportunity-card-footer { border-left-color: #E3D5CC !important; }
.requests-section .opportunity-footer-note { color: #657B58 !important; }
.requests-section .opportunity-card .btn-quotation {
    border-color: #4B2A24 !important;
    background: #4B2A24 !important;
    color: #FFFCF8 !important;
    box-shadow: 0 7px 16px rgba(75,42,36,.20) !important;
}
.requests-section .opportunity-card .btn-quotation:hover {
    border-color: #65483F !important;
    background: #65483F !important;
}
.requests-section .opportunity-card .btn-quotation:focus-visible { outline-color: rgba(169,111,104,.4) !important; }
</style>



<style id="easehome-dashboard-colour-override">
/* Colour-only update: retain the existing Service Requests layout and dimensions. */
body { background: #F4EEE7 !important; color: #65483F !important; }
.requests-section { background: #FFFCF8 !important; border-color: #E3D5CC !important; }
.requests-section .section-heading > div:first-child::before { background: #A96F68 !important; }
.requests-section .section-heading .table-kicker { color: #49677F !important; }
.requests-section .section-heading h2,
.requests-section .opportunity-service h3 { color: #4B2A24 !important; }
.requests-section .section-heading p { color: #88756E !important; }
.requests-section .section-note { background: #EEF4F8 !important; border-color: #C8D9E8 !important; color: #49677F !important; }
.requests-section .opportunity-card { background: #FFFCF8 !important; border-color: #D8C8BD !important; box-shadow: 0 8px 22px rgba(75,42,36,.08) !important; }
.requests-section .opportunity-card::before { background: linear-gradient(180deg,#A96F68 0%,#4B2A24 100%) !important; }
.requests-section .opportunity-card:hover { border-color: #A96F68 !important; }
.requests-section .opportunity-card-top { border-bottom-color: #E3D5CC !important; }
.requests-section .opportunity-card .request-id { background: #F7E9E6 !important; border-color: #E7C9C5 !important; color: #4B2A24 !important; }
.requests-section .opportunity-card .status-pill { background: #F0E3C9 !important; border-color: #E8D8B8 !important; color: #745D35 !important; }
.requests-section .opportunity-service-icon { background: #DCE7D8 !important; border-color: #9EAF91 !important; color: #4B2A24 !important; box-shadow: 0 5px 13px rgba(75,42,36,.12) !important; }
.requests-section .opportunity-label { color: #A96F68 !important; }
.requests-section .opportunity-customer { background: #F8ECE9 !important; border-color: #E7C9C5 !important; color: #4B2A24 !important; }
.requests-section .opportunity-customer i { color: #A96F68 !important; }
.requests-section .opportunity-description { background: #EDF3EA !important; border-color: #C9D8C4 !important; color: #4B5D43 !important; }
.requests-section .opportunity-description::before { color: #657B58 !important; }
.requests-section .opportunity-details { border-top-color: #E3D5CC !important; }
.requests-section .opportunity-details div { background: #EEF4F8 !important; border-color: #C8D9E8 !important; color: #49677F !important; }
.requests-section .opportunity-details i { color: #49677F !important; }
.requests-section .opportunity-card-footer { border-left-color: #E3D5CC !important; }
.requests-section .opportunity-footer-note { color: #657B58 !important; }
.requests-section .opportunity-card .btn-quotation { background: #4B2A24 !important; border-color: #4B2A24 !important; color: #FFFCF8 !important; box-shadow: 0 7px 16px rgba(75,42,36,.20) !important; }
.requests-section .opportunity-card .btn-quotation:hover { background: #65483F !important; border-color: #65483F !important; }
</style>

<style id="easehome-opportunity-cards-compact">
/* Slightly more compact opportunity cards: reduce empty space without hiding information. */
.requests-section .opportunity-card {
    grid-template-rows: auto auto auto auto !important;
    column-gap: 18px !important;
    row-gap: 8px !important;
    padding: 12px 15px 11px !important;
}
.requests-section .opportunity-card-top {
    padding-bottom: 7px !important;
}
.requests-section .opportunity-service {
    gap: 10px !important;
}
.requests-section .opportunity-service-icon {
    width: 40px !important;
    height: 40px !important;
    flex-basis: 40px !important;
}
.requests-section .opportunity-service h3 {
    font-size: 17px !important;
}
.requests-section .opportunity-customer {
    padding: 7px 10px !important;
    font-size: 12px !important;
}
.requests-section .opportunity-description {
    padding: 7px 10px !important;
    font-size: 11px !important;
    line-height: 1.4 !important;
}
.requests-section .opportunity-description::before {
    margin-bottom: 3px !important;
}
.requests-section .opportunity-card-footer {
    gap: 8px !important;
    padding: 5px 0 5px 13px !important;
}
.requests-section .opportunity-details {
    gap: 7px !important;
    padding-top: 8px !important;
}
.requests-section .opportunity-details div {
    min-height: 32px !important;
    padding: 6px 9px !important;
}
.requests-section .opportunity-card .btn-quotation,
.requests-section .opportunity-card .btn-disabled {
    padding: 8px 12px !important;
}
@media (max-width: 980px) {
    .requests-section .opportunity-card-footer {
        padding: 8px 0 0 !important;
    }
}
@media (max-width: 640px) {
    .requests-section .opportunity-card {
        row-gap: 9px !important;
        padding: 12px !important;
    }
    .requests-section .opportunity-card-footer {
        padding: 8px 0 0 !important;
    }
}
</style>

<style id="easehome-quotations-theme-final">
/* Exact visual palette from the Quotations reference, mapped to Service Requests selectors. */
:root {
    --eh-cream: #FFF8EB;
    --eh-paper: #FFFCF7;
    --eh-burgundy: #55201D;
    --eh-sage: #8D9366;
    --eh-rose: #BD8589;
    --eh-bluegrey: #D9DCE5;
    --eh-muted: #806D65;
    --eh-line: #E7D8CC;
}

/* Overall canvas */
html, body {
    background:
        radial-gradient(circle at 8% 12%, rgba(189,133,137,.14), transparent 25%),
        radial-gradient(circle at 92% 30%, rgba(141,147,102,.12), transparent 27%),
        var(--eh-cream) !important;
    color: var(--eh-burgundy) !important;
}

/* Announcement bar */
.provider-announcement {
    background: linear-gradient(90deg, #55201D 0%, #8D9366 58%, #BD8589 100%) !important;
    color: #FFF8EB !important;
}
.provider-announcement,
.provider-announcement span,
.provider-announcement i {
    color: #FFF8EB !important;
}

/* Navigation */
.topbar {
    background: #FFF8EB !important;
    border-bottom: 2px solid rgba(189,133,137,.45) !important;
}
.nav-brand, .nav-brand span, .nav-brand i,
.center-nav a, .top-icon {
    color: #55201D !important;
}
.center-nav a:hover,
.center-nav a.active {
    color: #8D9366 !important;
}
.center-nav a.active::after {
    background: #BD8589 !important;
}
.topbar .top-actions .top-icon {
    background: #E8D3D1 !important;
    color: #55201D !important;
}
.topbar .top-actions .top-icon:hover {
    background: #55201D !important;
    color: #FFF8EB !important;
}
.topbar .notification-count,
.topbar .top-icon .badge {
    background: #BD8589 !important;
    color: #FFF8EB !important;
}

/* Main hero */
.request-hero {
    background: linear-gradient(118deg, #FFF8EB 0%, #F0E2D5 48%, #D9DCE5 100%) !important;
    border: 1px solid rgba(141,147,102,.48) !important;
    box-shadow: 0 18px 42px rgba(85,32,29,.13) !important;
}
.request-hero::after {
    background: linear-gradient(90deg,
        rgba(255,248,235,.98) 0%,
        rgba(255,248,235,.96) 39%,
        rgba(240,226,213,.82) 54%,
        rgba(85,32,29,.24) 78%,
        rgba(85,32,29,.12) 100%) !important;
}
.hero-copy h2,
.hero-copy h2 em {
    color: #55201D !important;
}
.hero-copy h2 em {
    text-decoration-color: #BD8589 !important;
}
.banner-kicker {
    color: #8D9366 !important;
}
.banner-kicker::before {
    background: #BD8589 !important;
}
.hero-copy p {
    color: #806D65 !important;
}
.hero-note {
    background: rgba(255,248,235,.82) !important;
    border-color: rgba(141,147,102,.42) !important;
    color: #8D9366 !important;
}
.request-total {
    background: #8D9366 !important;
    border-color: #8D9366 !important;
    color: #FFF8EB !important;
    box-shadow: 0 6px 18px rgba(85,32,29,.08) !important;
}
.request-total strong,
.request-total span {
    color: #FFF8EB !important;
}

/* Verification notice */
.verification-alert {
    background: #F3E8D9 !important;
    border-color: #BD8589 !important;
    border-left-color: #8D9366 !important;
    color: #55201D !important;
}
.verification-alert strong,
.verification-alert > i {
    color: #55201D !important;
}

/* Workflow panel */
.request-workflow {
    background: #FFFCF7 !important;
    border: 1px solid rgba(189,133,137,.42) !important;
    box-shadow: 0 10px 28px rgba(85,32,29,.06) !important;
}
.workflow-heading .eyebrow {
    color: #8D9366 !important;
    background: transparent !important;
}
.workflow-heading .eyebrow::before {
    background: #BD8589 !important;
}
.workflow-heading h2,
.workflow-heading h2 em {
    color: #55201D !important;
}
.workflow-step {
    background: #FFF9F0 !important;
    border-color: #E7D8CC !important;
    box-shadow: 0 5px 15px rgba(85,32,29,.04) !important;
}
.workflow-step strong {
    color: #55201D !important;
}
.workflow-step small {
    color: #806D65 !important;
}
.workflow-number {
    color: #BD8589 !important;
}
.workflow-icon {
    background: #D9DCE5 !important;
    color: #55201D !important;
}
.workflow-step:nth-child(3) .workflow-icon {
    background: #F0DAD7 !important;
    color: #55201D !important;
}
.workflow-step:nth-child(5) .workflow-icon {
    background: #E4E7D8 !important;
    color: #687348 !important;
}
.workflow-connector {
    color: #8D9366 !important;
}

/* Available opportunities and request cards */
.requests-section {
    background: #FFFCF7 !important;
    border-color: rgba(189,133,137,.42) !important;
    box-shadow: 0 10px 28px rgba(85,32,29,.07) !important;
}
.requests-section .section-heading,
.requests-section .opportunity-card-top,
.requests-section .opportunity-details {
    border-color: #E8DCD2 !important;
}
.requests-section .section-heading .table-kicker,
.requests-section .section-heading .eyebrow {
    color: #8D9366 !important;
}
.requests-section .section-heading h2,
.requests-section .opportunity-service h3 {
    color: #55201D !important;
}
.requests-section .section-heading p {
    color: #806D65 !important;
}
.requests-section .section-heading > div:first-child::before,
.requests-section .opportunity-card::before {
    background: linear-gradient(180deg, #BD8589, #55201D) !important;
}
.requests-section .section-note {
    background: #E9EAF0 !important;
    border-color: #D9DCE5 !important;
    color: #55201D !important;
}
.requests-section .opportunity-card {
    background: #FFF9F0 !important;
    border-color: #E7D8CC !important;
    box-shadow: 0 8px 22px rgba(85,32,29,.07) !important;
}
.requests-section .opportunity-card:hover {
    border-color: #BD8589 !important;
    box-shadow: 0 14px 28px rgba(85,32,29,.12) !important;
}
.requests-section .opportunity-card .request-id,
.requests-section .opportunity-customer {
    background: #F0DAD7 !important;
    border-color: #BD8589 !important;
    color: #55201D !important;
}
.requests-section .opportunity-label,
.requests-section .opportunity-customer i {
    color: #BD8589 !important;
}
.requests-section .opportunity-card .status-pill {
    background: #F3E8D9 !important;
    border-color: #D8C3A9 !important;
    color: #75583E !important;
}
.requests-section .opportunity-service-icon {
    background: #E4E7D8 !important;
    border-color: #8D9366 !important;
    color: #55201D !important;
}
.requests-section .opportunity-description {
    background: #F0F1F4 !important;
    border-color: #D9DCE5 !important;
    color: #665B58 !important;
}
.requests-section .opportunity-description::before {
    color: #8D9366 !important;
}
.requests-section .opportunity-details div {
    background: #E9EAF0 !important;
    border-color: #D9DCE5 !important;
    color: #55201D !important;
}
.requests-section .opportunity-details i {
    color: #8D9366 !important;
}
.requests-section .opportunity-card-footer {
    border-left-color: #E8DCD2 !important;
}
.requests-section .opportunity-footer-note {
    color: #687348 !important;
}
.requests-section .opportunity-card .btn-quotation {
    background: #55201D !important;
    border-color: #55201D !important;
    color: #FFF8EB !important;
    box-shadow: 0 7px 16px rgba(85,32,29,.20) !important;
}
.requests-section .opportunity-card .btn-quotation:hover {
    background: #8D9366 !important;
    border-color: #8D9366 !important;
    color: #FFF8EB !important;
}
.requests-section .opportunity-card .btn-disabled {
    background: #D9DCE5 !important;
    border-color: #D9DCE5 !important;
    color: #665B58 !important;
}

/* Notification dropdown: blue-grey reference treatment, mapped to actual markup */
#notificationMenu.notification-menu {
    border: 1px solid #D9DCE5 !important;
    border-radius: 14px !important;
    background: #FFFDF8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
}
#notificationMenu .notification-menu-header {
    background: #F7F8FB !important;
    border-bottom: 1px solid #E4E6EC !important;
}
#notificationMenu .notification-menu-header strong,
#notificationMenu .notification-item-top strong,
#notificationMenu .notification-empty strong {
    color: #4E3629 !important;
}
#notificationMenu .notification-menu-header > div span {
    color: #8995A6 !important;
}
#notificationMenu .notification-unread-count {
    background: #E5E9F0 !important;
    color: #61758F !important;
}
#notificationMenu .notification-menu-list {
    background: #FFFDF8 !important;
}
#notificationMenu .notification-item {
    background: #FFFDF8 !important;
    border-bottom: 1px solid #E9EAF0 !important;
}
#notificationMenu .notification-item.unread,
#notificationMenu .notification-item:hover {
    background: #F1F4F8 !important;
}
#notificationMenu .notification-item-icon {
    background: #E5E9F0 !important;
    color: #61758F !important;
}
#notificationMenu .notification-item-content p {
    color: #786B64 !important;
}
#notificationMenu .notification-unread-dot {
    background: #8295AD !important;
}
#notificationMenu .notification-read-label,
#notificationMenu .notification-item-bottom small {
    color: #8995A6 !important;
}
#notificationMenu .mark-notification-form button {
    color: #61758F !important;
}
#notificationMenu .mark-notification-form button:hover {
    color: #344B66 !important;
}
#notificationMenu .notification-menu-footer {
    background: #E9EDF3 !important;
    border-top: 1px solid #D9DCE5 !important;
}
#notificationMenu .notification-menu-footer a {
    color: #4E3629 !important;
}
#notificationMenu .notification-menu-footer a:hover {
    color: #344B66 !important;
}
#notificationMenu .notification-empty {
    color: #8995A6 !important;
}
#notificationMenu .notification-empty i {
    color: #8295AD !important;
}
@media (max-width: 600px) {
    #notificationMenu.notification-menu {
        right: 0 !important;
        max-width: calc(100vw - 24px) !important;
    }
}
</style>


<style id="dashboard-reference-announcement-and-navigation">
/* Exact announcement bar and navigation styling referenced from dashboard.php */
.provider-announcement {
    background: linear-gradient(100deg, #4B2A24 0%, #65483F 48%, #49677F 100%) !important;
    color: #FFFCF8 !important;
}
.provider-announcement,
.provider-announcement span,
.provider-announcement i,
.provider-announcement-item i {
    color: #FFFCF8 !important;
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
    padding: 7px 4.5% !important;
    background: #FFFCF8 !important;
    border-bottom: 1px solid #E3D5CC !important;
}
.topbar .nav-brand {
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    width: fit-content !important;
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
.topbar .nav-brand i { font-size: 19px !important; }
.topbar .center-nav {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: clamp(13px, 2vw, 27px) !important;
    white-space: nowrap !important;
}
.topbar .center-nav a {
    position: relative !important;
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
.topbar .center-nav a:hover,
.topbar .center-nav a.active { color: #49677F !important; }
.topbar .center-nav a.active::after {
    content: '' !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: -8px !important;
    height: 2px !important;
    border-radius: 0 !important;
    background: #A96F68 !important;
}
.topbar .top-actions {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 9px !important;
    margin: 0 !important;
    padding: 0 !important;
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
    box-shadow: none !important;
    transition: .2s ease !important;
}
.topbar .top-actions .top-icon:hover {
    background: #C8D9E8 !important;
    color: #4B2A24 !important;
}
.topbar .top-actions .top-icon i { font-size: 15px !important; }
.topbar .top-actions .top-icon .badge,
.topbar .top-actions .notification-count {
    min-width: 17px !important;
    padding: 3px 5px !important;
    border: 0 !important;
    border-radius: 20px !important;
    background: #E83E52 !important;
    color: #fff !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    line-height: 1 !important;
}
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
</style>

</head>

<body>

<!-- =========================================

     ANNOUNCEMENT BAR

\========================================= -->

<div class="provider-announcement" aria-label="EaseHome provider announcements">
    <div class="provider-announcement-track">
        <div class="provider-announcement-group">
            <div class="provider-announcement-item">
                <i class="bi bi-house-heart-fill"></i>
                <span>Your trusted home maintenance partner</span>
            </div>
            <div class="provider-announcement-item center">
                <span>Grow your service business with EaseHome</span>
                <i class="bi bi-stars"></i>
            </div>
            <div class="provider-announcement-item right">
                <i class="bi bi-shield-check"></i>
                <span>Reliable Services | Trusted Providers</span>
            </div>
        </div>
        <div class="provider-announcement-group" aria-hidden="true">
            <div class="provider-announcement-item">
                <i class="bi bi-house-heart-fill"></i>
                <span>Your trusted home maintenance partner</span>
            </div>
            <div class="provider-announcement-item center">
                <span>Grow your service business with EaseHome</span>
                <i class="bi bi-stars"></i>
            </div>
            <div class="provider-announcement-item right">
                <i class="bi bi-shield-check"></i>
                <span>Reliable Services | Trusted Providers</span>
            </div>
        </div>
    </div>
</div>

<!-- =========================================

     NAVIGATION

\========================================= -->

<header class="topbar">

    <a href="dashboard.php" class="nav-brand">

        <i class="bi bi-house-heart-fill"></i>

        <span>EaseHome</span>

    </a>

    <nav class="center-nav" aria-label="Provider navigation">

        <a href="dashboard.php">Dashboard</a>

        <a href="service_requests.php" class="active">

            Service Requests

        </a>

        <a href="quotations.php">Quotations</a>

        <a href="bookings.php">Bookings</a>


    </nav>

    <div class="top-actions">

        <!-- NOTIFICATIONS -->
        <div class="notification-wrapper">
            <button class="top-icon notification-trigger" id="notificationTrigger" type="button"
                onclick="toggleNotificationMenu(this)" aria-expanded="false" aria-controls="notificationMenu"
                aria-label="Notifications" title="Notifications">
                <i class="bi bi-bell"></i>
                <?php if ($unread_notifications > 0): ?>
                    <span class="notification-count"><?php echo $unread_notifications > 99 ? "99+" : $unread_notifications; ?></span>
                <?php endif; ?>
            </button>
            <div class="notification-menu" id="notificationMenu">
                <div class="notification-menu-header">
                    <div><strong>Notifications</strong><span>Stay updated with your latest activity</span></div>
                    <span class="notification-unread-count"><?php echo (int)$unread_notifications; ?> unread</span>
                </div>
                <div class="notification-menu-list">
                    <?php if ($recent_notifications->num_rows > 0): ?>
                        <?php while ($notification = $recent_notifications->fetch_assoc()): ?>
                            <form method="POST" class="mark-notification-form">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">
                                <input type="hidden" name="notification_id" value="<?php echo (int)$notification["notification_id"]; ?>">
                                <input type="hidden" name="mark_notification" value="1">
                                <div class="notification-item <?php echo (int)$notification["is_read"] === 0 ? "unread" : ""; ?>">
                                    <span class="notification-item-icon"><i class="bi bi-bell"></i></span>
                                    <div class="notification-item-content">
                                        <div class="notification-item-top">
                                            <strong><?php echo htmlspecialchars($notification["title"]); ?></strong>
                                            <?php if ((int)$notification["is_read"] === 0): ?>
                                                <span class="notification-unread-dot" aria-label="Unread"></span>
                                            <?php else: ?>
                                                <span class="notification-read-label">Read</span>
                                            <?php endif; ?>
                                        </div>
                                        <p><?php echo htmlspecialchars($notification["message"]); ?></p>
                                        <div class="notification-item-bottom">
                                            <small><?php echo date("d M Y, h:i A", strtotime($notification["created_at"])); ?></small>
                                            <?php if ((int)$notification["is_read"] === 0): ?>
                                                <button type="submit" name="mark_notification" value="1">Mark as Read</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="notification-empty"><i class="bi bi-bell-slash"></i><strong>No notifications yet</strong><span>New updates will appear here.</span></div>
                    <?php endif; ?>
                </div>
                <div class="notification-menu-footer"><a href="../notifications.php">View All Notifications <i class="bi bi-arrow-right"></i></a></div>
            </div>
        </div>

        <!-- PROFILE -->

        <a

            href="profile.php"

            class="top-icon"

            title="My Profile"

            aria-label="My Profile"

        >

            <i class="bi bi-person"></i>

        </a>

        <!-- LOG OUT -->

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

<!-- =========================================

     MAIN CONTENT

\========================================= -->

<main class="page-shell">

    <!-- =========================================

         HERO SECTION

    ========================================= -->

    <section class="request-hero">

        <!-- LEFT IMAGE -->

        <div

            class="hero-photo"

            role="img"

            aria-label="Warm and welcoming home interior"

        ></div>

        <!-- RIGHT CONTENT -->

        <div class="hero-copy">

            <span class="banner-kicker">

                YOUR NEXT OPPORTUNITY STARTS HERE

            </span>

            <h2>

                Every home deserves<br>

                <em>a helping hand.</em>

            </h2>

            <p>

                Discover service requests from customers

                looking for reliable home maintenance providers.

                Explore the details, prepare your quotation

                and turn your skills into meaningful work.

            </p>

            <div class="hero-note">

                <i class="bi bi-patch-check-fill"></i>

                Find opportunities that match your expertise

            </div>

        </div>

    </section>

    <!-- =========================================

         VERIFICATION NOTICE

    ========================================= -->

    <?php if (!$is_verified): ?>

        <div class="verification-alert" role="alert">

            <i class="bi bi-shield-exclamation"></i>

            <div>

                <strong>

                    Account Verification Pending

                </strong>

                <p>

                    You can browse matching service requests,

                    but you cannot submit quotations until

                    your provider account has been verified

                    by the administrator.

                </p>

            </div>

        </div>

    <?php endif; ?>

    <!-- =========================================

         HOW IT WORKS

    ========================================= -->

    <section class="request-workflow">

        <div class="workflow-heading">

            <span class="eyebrow">

                A SIMPLE WAY TO GET STARTED

            </span>

            <h2>

                From request to <em>new opportunity.</em>

            </h2>

        </div>

        <div class="workflow-steps">

            <!-- STEP 1 -->

            <div class="workflow-step">

                <span class="workflow-number">01</span>

                <span class="workflow-icon">

                    <i class="bi bi-search"></i>

                </span>

                <div>

                    <strong>Explore the details</strong>

                    <small>

                        Review customer requirements,

                        location and preferred date.

                    </small>

                </div>

            </div>

            <div class="workflow-connector">

                <i class="bi bi-arrow-right"></i>

            </div>

            <!-- STEP 2 -->

            <div class="workflow-step">

                <span class="workflow-number">02</span>

                <span class="workflow-icon">

                    <i class="bi bi-file-earmark-text"></i>

                </span>

                <div>

                    <strong>Submit a quotation</strong>

                    <small>

                        Prepare an offer based on

                        the requested service.

                    </small>

                </div>

            </div>

            <div class="workflow-connector">

                <i class="bi bi-arrow-right"></i>

            </div>

            <!-- STEP 3 -->

            <div class="workflow-step">

                <span class="workflow-number">03</span>

                <span class="workflow-icon">

                    <i class="bi bi-house-check"></i>

                </span>

                <div>

                    <strong>Manage your bookings</strong>

                    <small>

                        Follow accepted quotations

                        through your booking records.

                    </small>

                </div>

            </div>

        </div>

    </section>

    <!-- =========================================

         AVAILABLE REQUESTS

    ========================================= -->

    <section class="requests-section">

        <!-- SECTION HEADING -->

        <div class="section-heading">

            <div>

                <span class="table-kicker">

                    YOUR MATCHED REQUESTS

                </span>

                <h2>

                    Available Opportunities

                </h2>

                <p>

                    Explore pending requests that match your registered services.

                </p>

            </div>

            <span class="section-note">

                <i class="bi bi-house-check me-1"></i>

                Matched to your services

            </span>

        </div>

        <!-- REQUEST TABLE -->

        <?php if ($request_count > 0): ?>

            <div class="opportunity-grid">

                <?php while ($request = $requests->fetch_assoc()): ?>

                    <article class="opportunity-card">

                        <div class="opportunity-card-top">
                            <span class="request-id">
                                <?php
                                echo '#SR' . str_pad(
                                    (string) (int) $request["request_id"],
                                    4,
                                    '0',
                                    STR_PAD_LEFT
                                );
                                ?>
                            </span>

                            <span class="status-pill">
                                <?php echo htmlspecialchars(ucfirst($request["status"])); ?>
                            </span>
                        </div>

                        <div class="opportunity-service">
                            <span class="opportunity-service-icon">
                                <i class="bi bi-tools"></i>
                            </span>

                            <div>
                                <span class="opportunity-label">SERVICE NEEDED</span>
                                <h3><?php echo htmlspecialchars($request["category_name"]); ?></h3>
                            </div>
                        </div>

                        <div class="opportunity-customer">
                            <i class="bi bi-person-circle"></i>
                            <span><?php echo htmlspecialchars($request["customer_name"]); ?></span>
                        </div>

                        <p class="opportunity-description">
                            <?php echo htmlspecialchars($request["description"]); ?>
                        </p>

                        <div class="opportunity-details">
                            <div>
                                <i class="bi bi-geo-alt"></i>
                                <span><?php echo htmlspecialchars($request["location"]); ?></span>
                            </div>

                            <div>
                                <i class="bi bi-calendar3"></i>
                                <span>
                                    <?php
                                    echo !empty($request["preferred_date"])
                                        ? date("d M Y", strtotime($request["preferred_date"]))
                                        : "Date not specified";
                                    ?>
                                </span>
                            </div>
                        </div>

                        <div class="opportunity-card-footer">
                            <span class="opportunity-footer-note">
                                <i class="bi bi-check2-circle"></i>
                                Matched to your services
                            </span>

                            <?php if ($is_verified): ?>
                                <a
                                    href="create_quotation.php?request_id=<?php echo (int) $request["request_id"]; ?>"
                                    class="btn-quotation"
                                >
                                    Prepare quotation
                                    <i class="bi bi-arrow-up-right"></i>
                                </a>
                            <?php else: ?>
                                <span
                                    class="btn-disabled"
                                    title="Provider verification is required"
                                >
                                    <i class="bi bi-lock"></i>
                                    Verification required
                                </span>
                            <?php endif; ?>
                        </div>

                    </article>

                <?php endwhile; ?>

            </div>

        <?php else: ?>

            <div class="empty-state">

                <span class="empty-icon">

                    <i class="bi bi-clipboard2-check"></i>

                </span>

                <h3>

                    No Service Requests Available

                </h3>

                <p>

                    There are currently no pending requests matching

                    your registered service categories.

                    New opportunities will appear here when

                    customers submit a request.

                </p>

            </div>

        <?php endif; ?>

    </section>

    <footer class="page-footer">

        EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME

    </footer>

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

</body>

</html>

<?php

$notification_stmt->close();

$stmt->close();

?>
