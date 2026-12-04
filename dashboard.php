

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

$full_name = $_SESSION["full_name"] ?? "Provider";



// CSRF token

if (empty($_SESSION["csrf_token"])) {

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

}



// Mark notification as read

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



    $notification_id = (int)($_POST["notification_id"] ?? 0);



    $stmt = $conn->prepare("

        UPDATE notifications

        SET is_read = 1

        WHERE notification_id = ?

        AND user_id = ?

    ");



    $stmt->bind_param("ii", $notification_id, $user_id);

    $stmt->execute();

    $stmt->close();



    header("Location: dashboard.php");

    exit();

}



// Get provider information

$stmt = $conn->prepare("

    SELECT provider_id, verification_status, service_area, availability

    FROM provider

    WHERE user_id = ?

");



$stmt->bind_param("i", $user_id);

$stmt->execute();



$provider = $stmt->get_result()->fetch_assoc();

$stmt->close();



if (!$provider) {

    die("Provider profile not found.");

}



$provider_id = (int)$provider["provider_id"];



// Matched service requests

$stmt = $conn->prepare("

    SELECT COUNT(*) AS total

    FROM service_request_matches

    WHERE provider_id = ?

");



$stmt->bind_param("i", $provider_id);

$stmt->execute();



$matched_requests = (int)$stmt->get_result()->fetch_assoc()["total"];

$stmt->close();



// Total quotations

$stmt = $conn->prepare("

    SELECT COUNT(*) AS total

    FROM quotations

    WHERE provider_id = ?

");



$stmt->bind_param("i", $provider_id);

$stmt->execute();



$total_quotations = (int)$stmt->get_result()->fetch_assoc()["total"];

$stmt->close();



// Total bookings

$stmt = $conn->prepare("

    SELECT COUNT(*) AS total

    FROM bookings b

    INNER JOIN quotations q

        ON b.quotation_id = q.quotation_id

    WHERE q.provider_id = ?

");



$stmt->bind_param("i", $provider_id);

$stmt->execute();



$total_bookings = (int)$stmt->get_result()->fetch_assoc()["total"];

$stmt->close();



// Review statistics

$stmt = $conn->prepare("

    SELECT

        COUNT(r.review_id) AS total_reviews,

        COALESCE(AVG(r.rating), 0) AS average_rating

    FROM review r

    INNER JOIN bookings b

        ON r.booking_id = b.booking_id

    INNER JOIN quotations q

        ON b.quotation_id = q.quotation_id

    WHERE q.provider_id = ?

");



$stmt->bind_param("i", $provider_id);

$stmt->execute();



$review_stats = $stmt->get_result()->fetch_assoc();

$stmt->close();



$total_reviews = (int)$review_stats["total_reviews"];

$average_rating = (float)$review_stats["average_rating"];



// Recent reviews

$review_sql = "

    SELECT

        r.review_id,

        r.rating,

        r.comment,

        b.booking_id,

        sc.category_name,

        u.full_name AS customer_name

    FROM review r

    INNER JOIN bookings b

        ON r.booking_id = b.booking_id

    INNER JOIN quotations q

        ON b.quotation_id = q.quotation_id

    INNER JOIN service_requests sr

        ON q.request_id = sr.request_id

    INNER JOIN service_categories sc

        ON sr.category_id = sc.category_id

    INNER JOIN customer c

        ON r.customer_id = c.customer_id

    INNER JOIN user u

        ON c.user_id = u.user_id

    WHERE q.provider_id = ?

    ORDER BY r.review_id DESC

    LIMIT 5

";



$review_stmt = $conn->prepare($review_sql);

$review_stmt->bind_param("i", $provider_id);

$review_stmt->execute();



$recent_reviews = $review_stmt->get_result();



// Notification count

$unread_notifications = getUnreadNotificationCount($conn, $user_id);



// Latest five notifications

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



$verification = ucfirst($provider["verification_status"]);

$service_area = htmlspecialchars($provider["service_area"] ?? "");

$availability = htmlspecialchars($provider["availability"] ?? "");

?>



<!DOCTYPE html>

<html lang="en">



<head>



    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">



    <title>Provider Dashboard | EaseHome</title>



    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">



    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">



    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">



    <style>



        body {

            background: #f3f6ff;

        }



        .review-stars {

            color: #ffc107;

            letter-spacing: 2px;

            font-size: 18px;

        }



        /* Notification dropdown */

        .notification-dropdown {

            width: 380px;

            max-width: calc(100vw - 24px);

            border: none;

            border-radius: 14px;

            overflow: hidden;

            padding: 0;

            margin-top: 12px !important;

            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);

        }



        .notification-header {

            background: #ffffff;

            padding: 15px 18px;

            border-bottom: 1px solid #eeeeee;

        }



        .notification-list {

            max-height: 320px;

            overflow-y: auto;

            background: #ffffff;

        }



        .notification-form {

            margin: 0;

            border-bottom: 1px solid #eeeeee;

        }



        .notification-item {

            display: block;

            width: 100%;

            padding: 15px 18px;

            text-align: left;

            background: #ffffff;

            border: none;

            transition: background 0.2s ease;

        }



        .notification-item:hover {

            background: #f5f8ff;

        }



        .notification-item.unread {

            background: #eef5ff;

        }



        .notification-item.unread:hover {

            background: #e3efff;

        }



        .notification-item-title {

            font-size: 14px;

            font-weight: 700;

            color: #173b69;

            margin-bottom: 5px;

        }



        .notification-message {

            font-size: 13px;

            color: #667085;

            line-height: 1.5;

            margin-bottom: 7px;

            white-space: normal;

            overflow-wrap: anywhere;

        }



        .notification-date {

            font-size: 11px;

            color: #98a2b3;

        }



        .notification-footer {

            padding: 12px;

            text-align: center;

            background: #ffffff;

            border-top: 1px solid #eeeeee;

        }



        .notification-footer a {

            color: #0d6efd;

            text-decoration: none;

            font-size: 14px;

            font-weight: 600;

        }



        .notification-footer a:hover {

            text-decoration: underline;

        }



        .notification-bell {

            width: 45px;

            height: 42px;

            display: flex;

            align-items: center;

            justify-content: center;

            border: none;

            border-radius: 9px;

        }



        .notification-bell:hover {

            background: #e9efff;

        }



        .notification-empty {

            padding: 30px 15px;

            text-align: center;

        }



        @media (max-width: 991px) {

            .notification-dropdown {

                width: 100%;

            }



            .navbar-actions {

                padding-top: 12px;

                justify-content: flex-start;

            }

        }



    
        /* =========================================
           EASEHOME PROVIDER DASHBOARD REDESIGN
           Shared customer-dashboard visual language
        ========================================= */

        :root {
            --eh-cream: #fff8e9;
            --eh-paper: #fffdf7;
            --eh-burgundy: #55201d;
            --eh-brown: #8b7168;
            --eh-rose: #bd8589;
            --eh-sage: #8e936b;
            --eh-butter: #eee2b6;
            --eh-pink: #e8c5c4;
            --eh-lavender: #dfe4eb;
            --eh-border: #eadfcf;
        }

        html,
        body {
            min-height: 100%;
        }

        body {
            background: #fff8e9 !important;
            color: #5a342e;
            font-family: 'Nunito', sans-serif;
        }

        .provider-page,
        .provider-information-section,
        .provider-dashboard-footer {
            background-color: #fff8e9 !important;
        }

        /* Navigation: same compact proportions as customer dashboard */
        body > nav.navbar {
            min-height: 57px;
            padding: 0 4.3% !important;
            background: var(--eh-cream) !important;
            border-bottom: 1px solid var(--eh-border);
            box-shadow: none !important;
        }

        body > nav.navbar > .container-fluid {
            min-height: 57px;
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            align-items: center;
            gap: 20px;
            padding: 0;
        }

        body > nav.navbar .navbar-brand {
            justify-self: start;
            margin: 0;
            padding: 0;
            color: var(--eh-burgundy) !important;
            font-family: 'Caveat', cursive;
            font-size: 34px;
            font-weight: 700 !important;
            line-height: 1;
            white-space: nowrap;
        }

        body > nav.navbar .navbar-brand i {
            font-size: 20px;
            margin-right: 4px;
        }

        body > nav.navbar .navbar-toggler {
            border: 1px solid var(--eh-border);
            color: var(--eh-burgundy);
            box-shadow: none;
        }

        body > nav.navbar #providerNavbar {
            justify-self: center;
        }

        body > nav.navbar .navbar-nav {
            align-items: center;
            gap: 26px !important;
        }

        body > nav.navbar .navbar-nav .nav-link {
            position: relative;
            padding: 21px 0 18px !important;
            color: var(--eh-burgundy) !important;
            font-family: 'Nunito', sans-serif;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .55px;
            line-height: 1;
            text-transform: uppercase;
            white-space: nowrap;
        }

        body > nav.navbar .navbar-nav .nav-link i {
            display: none;
        }

        body > nav.navbar .navbar-nav .nav-link::after {
            position: absolute;
            right: 0;
            bottom: 8px;
            left: 0;
            height: 2px;
            background: var(--eh-rose);
            content: "";
            opacity: 0;
            transform: scaleX(.65);
            transition: .2s ease;
        }

        body > nav.navbar .navbar-nav .nav-link:hover,
        body > nav.navbar .navbar-nav .nav-link.active {
            color: var(--eh-sage) !important;
        }

        body > nav.navbar .navbar-nav .nav-link.active::after,
        body > nav.navbar .navbar-nav .nav-link:hover::after {
            opacity: 1;
            transform: scaleX(1);
        }

        body > nav.navbar .navbar-actions {
            justify-self: end;
            gap: 12px !important;
            padding: 0 !important;
        }

        .notification-bell,
        .provider-profile-shortcut,
        .provider-logout {
            position: relative;
            display: inline-flex;
            width: 34px;
            height: 34px;
            align-items: center;
            justify-content: center;
            padding: 0 !important;
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
            color: var(--eh-burgundy) !important;
            box-shadow: none !important;
            text-decoration: none;
        }

        .notification-bell:hover,
        .provider-profile-shortcut:hover,
        .provider-logout:hover {
            color: var(--eh-rose) !important;
            background: transparent !important;
        }

        .notification-bell i,
        .provider-profile-shortcut i,
        .provider-logout i {
            font-size: 17px !important;
        }

        .provider-logout {
            font-size: 0 !important;
        }

        .provider-logout i {
            font-size: 17px !important;
        }

        .notification-bell .badge {
            top: 1px !important;
            left: auto !important;
            right: 0px;
            transform: translate(0, -15%) !important;
            min-width: 17px;
            padding: 3px 5px;
            border-radius: 20px;
            background: #E83E52 !important;
            font-size: 9px;
            line-height: 1;
        }

        .notification-dropdown {
            border: 1px solid var(--eh-border) !important;
            border-radius: 2px !important;
            background: var(--eh-paper) !important;
            box-shadow: 0 12px 30px rgba(85, 32, 29, .10) !important;
        }

        .notification-header,
        .notification-list,
        .notification-footer {
            background: var(--eh-paper) !important;
            border-color: var(--eh-border) !important;
        }

        .notification-header h6,
        .notification-item-title {
            color: var(--eh-burgundy) !important;
        }

        .notification-header .badge,
        .notification-item .badge {
            background: var(--eh-butter) !important;
            color: var(--eh-burgundy) !important;
        }

        .notification-item,
        .notification-item.unread,
        .notification-item:hover,
        .notification-item.unread:hover {
            background: var(--eh-paper) !important;
            color: var(--eh-burgundy);
        }

        .notification-item.unread {
            box-shadow: inset 3px 0 var(--eh-rose);
        }

        .notification-footer a {
            color: var(--eh-burgundy) !important;
        }

        /* Main dashboard canvas */
        .container.py-5 {
            width: 91.5%;
            max-width: 1500px;
            padding: 42px 0 26px !important;
        }

        .container.py-5 > h2 {
            margin: 0 0 7px;
            color: var(--eh-burgundy) !important;
            font-family: 'Playfair Display', Georgia, serif;
            font-size: clamp(30px, 3vw, 43px);
            font-weight: 600 !important;
            letter-spacing: -.6px;
        }

        .container.py-5 > h2 + p {
            margin-bottom: 25px;
            color: var(--eh-brown) !important;
            font-size: 14px;
        }

        .alert.alert-info {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 25px;
            padding: 13px 17px;
            border: 1px solid rgba(141, 147, 102, .28);
            border-left: 4px solid var(--eh-sage);
            border-radius: 0;
            background: #F0EEDC;
            color: var(--eh-burgundy);
            font-size: 13px;
        }

        /* Four dashboard statistics */
        .container.py-5 > .row.g-4 {
            --bs-gutter-x: 18px;
            --bs-gutter-y: 18px;
        }

        .container.py-5 > .row.g-4 > div > .card {
            position: relative;
            min-height: 172px;
            padding: 22px 22px 19px !important;
            overflow: hidden;
            border: 1px solid var(--eh-border) !important;
            border-radius: 0 !important;
            background: var(--eh-paper);
            box-shadow: 0 5px 18px rgba(85, 32, 29, .035) !important;
        }

        .container.py-5 > .row.g-4 > div:nth-child(1) > .card {
            background: #EEE3B8;
        }

        .container.py-5 > .row.g-4 > div:nth-child(2) > .card {
            background: #EBCFCA;
        }

        .container.py-5 > .row.g-4 > div:nth-child(3) > .card {
            background: #DDE0E8;
        }

        .container.py-5 > .row.g-4 > div:nth-child(4) > .card {
            background: #E5E8D7;
        }

        .container.py-5 > .row.g-4 > div > .card > i {
            display: inline-flex;
            width: 38px;
            height: 38px;
            align-items: center;
            justify-content: center;
            color: var(--eh-burgundy) !important;
            font-size: 25px !important;
        }

        .container.py-5 > .row.g-4 > div > .card h5 {
            margin: 13px 0 5px !important;
            color: var(--eh-brown);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .9px;
            text-transform: uppercase;
        }

        .container.py-5 > .row.g-4 > div > .card h3 {
            margin: 0 0 4px;
            color: var(--eh-burgundy);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 34px;
            font-weight: 600;
        }

        .container.py-5 > .row.g-4 > div > .card p {
            color: var(--eh-brown) !important;
            font-size: 12px;
        }

        /* Information and review panels */
        .container.py-5 > .card {
            margin-top: 22px !important;
            padding: 25px 27px !important;
            border: 1px solid var(--eh-border) !important;
            border-radius: 0 !important;
            background: var(--eh-paper);
            box-shadow: 0 5px 18px rgba(85, 32, 29, .035) !important;
        }

        .container.py-5 > .card h5 {
            color: var(--eh-burgundy);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 22px;
            font-weight: 600 !important;
        }

        .container.py-5 > .card p {
            margin-bottom: 10px;
            color: var(--eh-brown);
            font-size: 13px;
            line-height: 1.8;
        }

        .container.py-5 > .card p strong {
            color: var(--eh-burgundy);
            font-weight: 800;
        }

        .container.py-5 > .card .badge.bg-primary {
            padding: 7px 11px;
            border-radius: 0;
            background: var(--eh-butter) !important;
            color: var(--eh-burgundy) !important;
            font-size: 10px;
            letter-spacing: .4px;
        }

        .container.py-5 > .card .border-bottom {
            border-color: var(--eh-border) !important;
        }

        .container.py-5 > .card h6 {
            color: var(--eh-burgundy);
            font-size: 14px;
            font-weight: 800;
        }

        .review-stars {
            color: #B18A38 !important;
            font-size: 16px;
            letter-spacing: 2px;
        }

        .container.py-5 > .card .text-muted {
            color: var(--eh-brown) !important;
        }

        .container.py-5 > .card .text-warning {
            color: #A77B2F !important;
        }

        .container.py-5 > .card .text-secondary {
            color: var(--eh-rose) !important;
        }

        /* Footer added after dashboard content */
        .provider-dashboard-footer {
            width: 91.5%;
            max-width: 1500px;
            margin: 0 auto 0;
            padding: 17px 12px 20px;
            border-top: 1px solid var(--eh-border);
            color: var(--eh-brown);
            font-size: 9px;
            letter-spacing: 1.15px;
            text-align: center;
        }

        @media (max-width: 991px) {
            body > nav.navbar {
                padding: 8px 4.3% !important;
            }

            body > nav.navbar > .container-fluid {
                display: flex;
                flex-wrap: wrap;
            }

            body > nav.navbar .navbar-brand {
                font-size: 31px;
            }

            body > nav.navbar #providerNavbar {
                order: 4;
                flex-basis: 100%;
                width: 100%;
                padding: 8px 0 5px;
            }

            body > nav.navbar .navbar-nav {
                align-items: flex-start;
                gap: 0 !important;
            }

            body > nav.navbar .navbar-nav .nav-link {
                padding: 12px 0 !important;
            }

            body > nav.navbar .navbar-nav .nav-link::after {
                bottom: 4px;
            }

            body > nav.navbar .navbar-actions {
                margin-left: auto;
            }

            .container.py-5 {
                width: 91%;
                padding-top: 30px !important;
            }
        }

        @media (max-width: 575px) {
            .container.py-5 {
                width: 92%;
            }

            .container.py-5 > .row.g-4 > div > .card {
                min-height: 145px;
            }

            .container.py-5 > .card {
                padding: 19px 16px !important;
            }

            .provider-dashboard-footer {
                width: 92%;
                font-size: 8px;
            }
        }


        /* =========================================
           EDITORIAL PROVIDER DASHBOARD
           Inspired by the supplied portfolio layout
        ========================================= */

        .provider-page {
            width: 100%;
            overflow: hidden;
            background: var(--eh-cream);
        }

        .provider-hero {
            width: 91.5%;
            max-width: 1500px;
            min-height: 365px;
            margin: 34px auto 0;
            padding: 38px 5.2%;
            display: grid;
            grid-template-columns: 1.02fr .98fr;
            align-items: center;
            gap: 34px;
            background: var(--eh-paper);
            border: 1px solid var(--eh-border);
        }

        .provider-hero-copy {
            max-width: 560px;
            padding: 10px 0;
        }

        .provider-eyebrow {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-bottom: 26px;
            color: var(--eh-sage);
            font-size: 8px;
            font-weight: 900;
            letter-spacing: 1.25px;
        }

        .eyebrow-mark {
            display: inline-flex;
            width: 25px;
            height: 25px;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: var(--eh-pink);
            color: var(--eh-burgundy);
            font-size: 11px;
        }

        .provider-overline {
            margin: 0 0 9px;
            color: var(--eh-rose);
            font-size: 9px;
            font-weight: 900;
            letter-spacing: 1.6px;
        }

        .provider-hero h1 {
            margin: 0;
            color: var(--eh-burgundy);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: clamp(42px, 5vw, 68px);
            font-weight: 600;
            letter-spacing: -1.8px;
            line-height: .98;
        }

        .provider-hero h1 em,
        .section-intro h2 em,
        .action-band-heading h2 em {
            color: var(--eh-sage);
            font-weight: 500;
        }

        .provider-hero-description {
            max-width: 470px;
            margin: 18px 0 22px;
            color: var(--eh-brown);
            font-size: 13px;
            line-height: 1.8;
        }

        .provider-hero-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 9px;
        }

        .provider-primary-button,
        .provider-secondary-button {
            display: inline-flex;
            min-height: 36px;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 9px 14px;
            font-size: 8px;
            font-weight: 900;
            letter-spacing: .8px;
            text-decoration: none;
            transition: .2s ease;
        }

        .provider-primary-button {
            background: var(--eh-burgundy);
            color: var(--eh-paper);
        }

        .provider-primary-button:hover {
            background: var(--eh-sage);
            color: white;
            transform: translateY(-2px);
        }

        .provider-secondary-button {
            border: 1px solid var(--eh-border);
            background: var(--eh-butter);
            color: var(--eh-burgundy);
        }

        .provider-secondary-button:hover {
            background: var(--eh-pink);
            color: var(--eh-burgundy);
        }

        .provider-verification {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 25px;
            color: var(--eh-brown);
            font-size: 8px;
            font-weight: 800;
            letter-spacing: .8px;
        }

        .provider-verification strong {
            margin-left: 2px;
            padding: 5px 9px;
            background: #E9E8D9;
            color: var(--eh-burgundy);
            font-size: 9px;
            letter-spacing: .3px;
        }

        .verification-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: var(--eh-sage);
        }

        /* CSS-built home-service illustration, so no extra image file is required */
        .provider-hero-art {
            position: relative;
            min-height: 275px;
            overflow: hidden;
            background: #E7DCCB;
            isolation: isolate;
        }

        .provider-hero-art::before {
            position: absolute;
            inset: 0;
            z-index: -2;
            background:
                linear-gradient(90deg, rgba(85,32,29,.08), transparent 48%),
                linear-gradient(0deg, rgba(85,32,29,.13), transparent 50%),
                #D9D0BD;
            content: "";
        }

        .art-sun {
            position: absolute;
            top: 24px;
            right: 35px;
            width: 95px;
            height: 95px;
            border-radius: 50%;
            background: rgba(233,221,175,.8);
        }

        .art-window {
            position: absolute;
            top: 35px;
            right: 11%;
            width: 48%;
            height: 63%;
            display: grid;
            grid-template-columns: 1fr 1fr;
            grid-template-rows: 1fr 1fr;
            gap: 7px;
            padding: 9px;
            border: 9px solid #FFFDF8;
            background: #C9BCA5;
            box-shadow: 10px 10px 0 rgba(85,32,29,.13);
            transform: rotate(2deg);
        }

        .window-pane {
            background:
                linear-gradient(135deg, rgba(255,255,255,.6), transparent 45%),
                #B6B99B;
        }

        .pane-two { background-color: #D9C5A6; }
        .pane-three { background-color: #AAB18C; }
        .pane-four { background-color: #D8D0BD; }

        .art-shelf {
            position: absolute;
            right: 5%;
            bottom: 27%;
            width: 75%;
            height: 10px;
            background: #8B6047;
            box-shadow: 0 7px 0 rgba(85,32,29,.08);
            transform: rotate(-1deg);
        }

        .art-plant {
            position: absolute;
            right: 9%;
            bottom: 30%;
            display: flex;
            width: 48px;
            height: 75px;
            align-items: flex-start;
            justify-content: center;
            color: #66744C;
            font-size: 43px;
            transform: rotate(-10deg);
        }

        .art-toolbox {
            position: absolute;
            left: 11%;
            bottom: 16%;
            width: 43%;
            min-height: 105px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 7px;
            border: 8px solid #FFFDF8;
            background: var(--eh-rose);
            color: var(--eh-burgundy);
            box-shadow: 9px 10px 0 rgba(85,32,29,.15);
            transform: rotate(-4deg);
        }

        .art-toolbox i {
            font-size: 43px;
        }

        .art-toolbox span {
            font-size: 7px;
            font-weight: 1000;
            letter-spacing: 1.4px;
        }

        .art-sticker {
            position: absolute;
            top: 18px;
            left: 18px;
            width: 65px;
            height: 65px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 3px;
            border: 1px dashed var(--eh-burgundy);
            border-radius: 50%;
            background: var(--eh-pink);
            color: var(--eh-burgundy);
            text-align: center;
            transform: rotate(-9deg);
        }

        .art-sticker i { font-size: 17px; }
        .art-sticker span {
            font-size: 6px;
            font-weight: 1000;
            letter-spacing: .8px;
            line-height: 1.15;
        }

        .art-caption {
            position: absolute;
            right: 0;
            bottom: 0;
            left: 0;
            padding: 8px 12px;
            background: rgba(85,32,29,.86);
            color: #FFFDF8;
            font-size: 7px;
            font-weight: 900;
            letter-spacing: 1.6px;
            text-align: center;
        }

        .provider-ticker {
            min-height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 14px;
            padding: 8px 3%;
            background: var(--eh-sage);
            color: var(--eh-paper);
            font-size: 7px;
            font-weight: 900;
            letter-spacing: 1.2px;
            text-align: center;
        }

        .provider-ticker b {
            color: var(--eh-butter);
            font-size: 11px;
        }

        .provider-overview-section,
        .provider-information-section {
            width: 86%;
            max-width: 1300px;
            margin: 0 auto;
            padding: 56px 0 60px;
        }

        .section-intro {
            margin-bottom: 26px;
            text-align: center;
        }

        .section-kicker {
            display: block;
            margin-bottom: 8px;
            color: var(--eh-rose);
            font-size: 8px;
            font-weight: 900;
            letter-spacing: 1.7px;
        }

        .section-intro h2 {
            margin: 0;
            color: var(--eh-burgundy);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: clamp(27px, 3.4vw, 39px);
            font-weight: 600;
        }

        .section-intro p {
            margin: 8px 0 0;
            color: var(--eh-brown);
            font-size: 12px;
        }

        .provider-stat-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .provider-stat-card {
            position: relative;
            min-height: 180px;
            display: grid;
            grid-template-columns: 34% 1fr;
            align-items: center;
            gap: 18px;
            padding: 20px;
            border: 1px solid rgba(85,32,29,.07);
            color: var(--eh-burgundy);
            text-decoration: none;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .provider-stat-card:hover {
            color: var(--eh-burgundy);
            transform: translateY(-4px);
            box-shadow: 0 12px 25px rgba(85,32,29,.09);
        }

        .stat-butter { background: #EEE3B8; }
        .stat-pink { background: #EBCFCA; }
        .stat-blue { background: #DDE0E8; }
        .stat-sage { background: #E5E8D7; }

        .stat-visual {
            min-height: 125px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,253,248,.5);
            color: var(--eh-burgundy);
        }

        .stat-visual i {
            font-size: clamp(34px, 4vw, 54px);
        }

        .stat-card-copy {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
        }

        .stat-label {
            color: var(--eh-brown);
            font-size: 8px;
            font-weight: 900;
            letter-spacing: 1.1px;
        }

        .stat-card-copy > strong {
            margin: 3px 0 2px;
            color: var(--eh-burgundy);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 43px;
            font-weight: 600;
            line-height: 1.1;
        }

        .stat-card-copy > small {
            max-width: 190px;
            color: var(--eh-brown);
            font-size: 10px;
            line-height: 1.5;
        }

        .rating-out-of {
            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            color: var(--eh-brown);
        }

        .stat-arrow {
            position: absolute;
            top: 13px;
            right: 14px;
            color: var(--eh-burgundy);
            font-size: 15px;
        }

        .rating-star {
            position: absolute;
            top: 12px;
            right: 14px;
            color: #A77B2F;
            font-size: 16px;
        }

        .provider-action-band {
            padding: 43px 7% 38px;
            background: #4B291D;
            color: var(--eh-paper);
            text-align: center;
        }

        .action-band-heading > span {
            color: var(--eh-butter);
            font-size: 8px;
            font-weight: 900;
            letter-spacing: 1.8px;
        }

        .action-band-heading h2 {
            margin: 8px 0 7px;
            color: var(--eh-paper);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: clamp(27px, 3vw, 37px);
            font-weight: 500;
        }

        .action-band-heading h2 em {
            color: var(--eh-butter);
        }

        .action-band-heading p {
            margin: 0 0 25px;
            color: rgba(255,253,248,.78);
            font-size: 11px;
        }

        .provider-action-cards {
            width: 100%;
            max-width: 1150px;
            margin: 0 auto 23px;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }

        .action-paper {
            min-height: 130px;
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            justify-content: center;
            gap: 8px;
            padding: 17px;
            color: var(--eh-burgundy);
            text-align: left;
            text-decoration: none;
            box-shadow: 0 5px 0 rgba(0,0,0,.12);
            transition: transform .2s ease;
        }

        .action-paper:hover {
            color: var(--eh-burgundy);
            transform: translateY(-5px) rotate(0deg) !important;
        }

        .action-paper:nth-child(1) { transform: rotate(-1.5deg); }
        .action-paper:nth-child(2) { transform: rotate(1deg); }
        .action-paper:nth-child(3) { transform: rotate(-1deg); }
        .action-paper:nth-child(4) { transform: rotate(1.5deg); }

        .action-paper-cream { background: #F3E8D6; }
        .action-paper-blue { background: #C9D9E8; }
        .action-paper-yellow { background: #F1E7B7; }
        .action-paper-pink { background: #E8C9C4; }

        .action-paper > i {
            font-size: 21px;
        }

        .action-paper strong {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 14px;
            font-weight: 600;
        }

        .action-paper small {
            color: #765F55;
            font-size: 9px;
            line-height: 1.45;
        }

        .action-band-button {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 9px 20px;
            border-radius: 30px;
            background: #C7DDF0;
            color: var(--eh-burgundy);
            font-size: 8px;
            font-weight: 900;
            letter-spacing: .8px;
            text-decoration: none;
        }

        .action-band-button:hover {
            background: var(--eh-butter);
            color: var(--eh-burgundy);
        }

        .provider-info-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
        }

        .provider-info-card {
            display: flex;
            align-items: center;
            gap: 14px;
            min-height: 92px;
            padding: 17px;
            border: 1px solid var(--eh-border);
            background: var(--eh-paper);
        }

        .info-icon {
            width: 42px;
            height: 42px;
            flex: 0 0 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--eh-pink);
            color: var(--eh-burgundy);
            font-size: 18px;
        }

        .provider-info-card:nth-child(2) .info-icon { background: var(--eh-butter); }
        .provider-info-card:nth-child(3) .info-icon { background: #DDE0E8; }

        .provider-info-card > div {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .info-label {
            color: var(--eh-rose);
            font-size: 7px;
            font-weight: 900;
            letter-spacing: 1px;
        }

        .provider-info-card strong {
            color: var(--eh-burgundy);
            font-size: 11px;
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .provider-reviews-section {
            padding: 48px 0 55px;
            background:
                repeating-linear-gradient(
                    90deg,
                    rgba(201,217,232,.65) 0,
                    rgba(201,217,232,.65) 8px,
                    transparent 8px,
                    transparent 16px
                ),
                #F4F6F7;
        }

        .reviews-inner {
            width: 86%;
            max-width: 1300px;
            margin: 0 auto;
            padding: 28px;
            background: rgba(255,253,248,.93);
            border: 1px solid rgba(85,32,29,.08);
        }

        .review-summary {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 13px;
            margin: 0 auto 24px;
            color: var(--eh-burgundy);
        }

        .review-summary-number {
            color: var(--eh-burgundy);
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 38px;
            line-height: 1;
        }

        .review-summary-number span {
            color: var(--eh-brown);
            font-family: 'Nunito', sans-serif;
            font-size: 11px;
        }

        .review-summary-stars {
            color: #A77B2F;
            font-size: 15px;
            letter-spacing: 2px;
        }

        .review-summary small {
            color: var(--eh-brown);
            font-size: 7px;
            font-weight: 900;
            letter-spacing: .8px;
        }

        .provider-review-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 13px;
        }

        .provider-review-card {
            min-height: 185px;
            padding: 21px;
            border: 1px solid var(--eh-border);
            background: var(--eh-paper);
        }

        .review-card-top {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .review-avatar {
            width: 38px;
            height: 38px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: var(--eh-pink);
            color: var(--eh-burgundy);
            font-size: 16px;
        }

        .review-card-top > div:last-child {
            display: flex;
            flex-direction: column;
        }

        .review-card-top strong {
            color: var(--eh-burgundy);
            font-size: 11px;
        }

        .review-card-top small {
            color: var(--eh-brown);
            font-size: 10px;
        }

        .review-card-stars {
            margin: 13px 0 8px;
            color: #A77B2F;
            font-size: 14px;
            letter-spacing: 1px;
        }

        .review-card-stars span {
            margin-left: 5px;
            color: var(--eh-brown);
            font-family: 'Nunito', sans-serif;
            font-size: 10px;
            letter-spacing: 0;
        }

        .provider-review-card p {
            margin: 0 0 13px;
            color: var(--eh-brown);
            font-size: 11px;
            line-height: 1.65;
        }

        .review-booking-reference {
            color: var(--eh-rose);
            font-size: 8px;
            font-weight: 900;
            letter-spacing: .8px;
        }

        .provider-no-reviews {
            padding: 30px 15px;
            text-align: center;
            color: var(--eh-burgundy);
        }

        .provider-no-reviews i {
            display: block;
            margin-bottom: 10px;
            color: var(--eh-rose);
            font-size: 28px;
        }

        .provider-no-reviews strong {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 19px;
            font-weight: 500;
        }

        .provider-no-reviews p {
            margin: 7px 0 0;
            color: var(--eh-brown);
            font-size: 11px;
        }

        .provider-dashboard-footer {
            margin-top: 0 !important;
            background: var(--eh-cream);
        }

        @media (max-width: 900px) {
            .provider-hero {
                width: 92%;
                grid-template-columns: 1fr .9fr;
                gap: 20px;
                padding: 30px 4%;
            }

            .provider-hero-art {
                min-height: 240px;
            }

            .provider-overview-section,
            .provider-information-section,
            .reviews-inner {
                width: 90%;
            }

            .provider-action-cards {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                max-width: 650px;
            }
        }

        @media (max-width: 650px) {
            .provider-hero {
                grid-template-columns: 1fr;
                gap: 22px;
                margin-top: 20px;
                padding: 25px 22px;
            }

            .provider-hero-copy {
                max-width: none;
            }

            .provider-eyebrow {
                gap: 6px;
                margin-bottom: 18px;
                font-size: 7px;
            }

            .provider-hero h1 {
                font-size: clamp(42px, 12vw, 57px);
            }

            .provider-hero-art {
                min-height: 220px;
            }

            .provider-ticker {
                gap: 7px;
                font-size: 6px;
            }

            .provider-overview-section,
            .provider-information-section {
                width: 90%;
                padding: 42px 0;
            }

            .provider-stat-grid {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .provider-stat-card {
                min-height: 145px;
                grid-template-columns: 31% 1fr;
                padding: 14px;
            }

            .stat-visual {
                min-height: 110px;
            }

            .provider-action-band {
                padding: 37px 5% 32px;
            }

            .provider-action-cards {
                gap: 10px;
            }

            .action-paper {
                min-height: 125px;
                padding: 13px;
            }

            .action-paper strong {
                font-size: 12px;
            }

            .provider-info-grid {
                grid-template-columns: 1fr;
            }

            .reviews-inner {
                width: 90%;
                padding: 20px 14px;
            }

            .provider-reviews-section {
                padding: 35px 0;
            }
        }

        @media (max-width: 390px) {
            .provider-action-cards {
                grid-template-columns: 1fr;
            }

            .action-paper {
                min-height: 100px;
            }

            .provider-hero-actions {
                align-items: stretch;
                flex-direction: column;
            }

            .provider-primary-button,
            .provider-secondary-button {
                width: 100%;
            }
        }


        /* Latest requested adjustments */
        .provider-hero-art {
            position: relative;
            min-height: 300px;
            height: 100%;
            overflow: hidden;
            background: #E7DCCB;
            border: 9px solid var(--eh-paper);
            box-shadow: 8px 9px 0 rgba(85,32,29,.12);
            transform: rotate(1deg);
            isolation: isolate;
        }

        .provider-hero-art::before {
            display: none !important;
        }

        .provider-hero-image {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            display: block;
            object-fit: cover;
            object-position: 48% center;
        }

        .hero-image-sticker {
            position: absolute;
            top: 15px;
            right: 15px;
            width: 66px;
            height: 66px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 3px;
            border: 1px dashed var(--eh-burgundy);
            border-radius: 50%;
            background: var(--eh-pink);
            color: var(--eh-burgundy);
            text-align: center;
            transform: rotate(7deg);
        }

        .hero-image-sticker i {
            font-size: 17px;
        }

        .hero-image-sticker span {
            font-size: 6px;
            font-weight: 1000;
            letter-spacing: .7px;
            line-height: 1.15;
        }

        .provider-information-section {
            padding-top: 42px !important;
            padding-bottom: 42px !important;
        }

        .provider-information-section .section-intro {
            margin-bottom: 20px;
        }

        @media (max-width: 650px) {
            .provider-hero-art {
                min-height: 220px;
                height: 220px;
            }
        }





/* EXACT CUSTOMER DASHBOARD NAVIGATION REFERENCE (dashboard.php) */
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
.topbar .nav-brand i {
    color: #55201d !important;
    font-size: 19px !important;
}
.topbar .center-nav {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: clamp(13px, 2vw, 27px) !important;
    white-space: nowrap !important;
}
.topbar .center-nav a {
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
.topbar .center-nav a:hover,
.topbar .center-nav a.active { color: #8d9366 !important; }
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
    background: transparent !important;
    color: #55201d !important;
    font-size: 14px !important;
    text-decoration: none !important;
    box-shadow: none !important;
    transition: .2s ease !important;
}
.topbar .top-actions .top-icon:hover {
    background: #e9c7c5 !important;
    color: #55201d !important;
}
.topbar .top-actions .top-icon i { font-size: 15px !important; }
.topbar .top-actions .top-icon .badge {
    min-width: 17px !important;
    padding: 3px 5px !important;
    border: 0 !important;
    border-radius: 20px !important;
    background: #e83e52 !important;
    color: #fff !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    line-height: 1 !important;
}
.topbar .notification-dropdown {
    top: calc(100% + 9px) !important;
    right: 0 !important;
    width: 340px !important;
    max-width: calc(100vw - 24px) !important;
    padding: 0 !important;
    overflow: hidden !important;
    border: 1px solid #eadfcf !important;
    border-radius: 3px !important;
    background: #fffdf7 !important;
    box-shadow: 0 12px 30px rgba(85,32,29,.12) !important;
}
@media (max-width: 1100px) {
    .topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .topbar .center-nav { gap: 13px !important; }
}
@media (max-width: 850px) {
    .topbar {
        display: flex !important;
        flex-wrap: wrap !important;
        justify-content: space-between !important;
        padding: 11px 18px !important;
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
    .topbar .nav-brand span { font-size: 30px !important; }
    .topbar .center-nav { gap: 10px 14px !important; }
    .topbar .center-nav a { font-size: 9px !important; }
    .topbar .top-actions { gap: 4px !important; }
}



        /* PROVIDER ANNOUNCEMENT BAR: slow continuous right-to-left loop */
        .provider-announcement {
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
           FINAL THEME OVERRIDE
           Match service_request.php: warm cream + brown + blue
        ========================================= */
        :root {
            --eh-cream: #F4EEE7;
            --eh-paper: #FFFCF8;
            --eh-burgundy: #4B2A24;
            --eh-brown: #65483F;
            --eh-rose: #A96F68;
            --eh-sage: #DCE7D8;
            --eh-butter: #F0E3C9;
            --eh-pink: #E7C9C5;
            --eh-lavender: #EEF3F7;
            --eh-border: #E3D5CC;
        }

        html, body {
            min-height: 100%;
            background: #F4EEE7 !important;
            color: #65483F !important;
        }

        body,
        .provider-page,
        .provider-information-section,
        .provider-overview-section,
        .provider-dashboard-footer {
            background: #F4EEE7 !important;
            color: #65483F !important;
        }

        body > nav.navbar,
        .topbar {
            background: #FFFCF8 !important;
            border-color: #E3D5CC !important;
        }

        .provider-announcement {
            background: linear-gradient(100deg, #4B2A24 0%, #65483F 48%, #49677F 100%) !important;
            color: #FFFCF8 !important;
        }

        .provider-hero,
        .reviews-inner,
        .provider-review-card,
        .provider-info-card {
            background: #FFFCF8 !important;
            border-color: #E3D5CC !important;
        }

        .provider-ticker {
            background: #7892A8 !important;
            color: #FFFCF8 !important;
        }

        .provider-ticker b { color: #F0E3C9 !important; }

        .provider-action-band {
            background: #4B2A24 !important;
            color: #FFFCF8 !important;
        }

        .action-paper-cream { background: #F0E3C9 !important; }
        .action-paper-blue { background: #C8D9E8 !important; }
        .action-paper-yellow { background: #DCE7D8 !important; }
        .action-paper-pink { background: #E7C9C5 !important; }

        .provider-reviews-section {
            background:
                repeating-linear-gradient(
                    90deg,
                    rgba(201,217,232,.65) 0,
                    rgba(201,217,232,.65) 8px,
                    transparent 8px,
                    transparent 16px
                ),
                #EEF3F7 !important;
        }

        .provider-hero h1,
        .section-intro h2,
        .provider-dashboard-footer,
        .provider-info-card strong,
        .provider-review-card strong {
            color: #4B2A24;
        }

        .action-band-heading h2 {
            color: #FFFCF8 !important;
        }

        .action-band-heading h2 em {
            color: #F0E3C9 !important;
        }

        .provider-hero-description,
        .section-intro p,
        .provider-info-card .info-label,
        .provider-review-card p {
            color: #65483F;
        }

        .provider-primary-button,
        .action-band-button {
            background: #4B2A24 !important;
            color: #FFFCF8 !important;
        }

        .provider-secondary-button {
            background: #C8D9E8 !important;
            color: #4B2A24 !important;
        }

        .notification-dropdown,
        .notification-header,
        .notification-list,
        .notification-footer,
        .notification-item,
        .notification-item.unread,
        .notification-item:hover,
        .notification-item.unread:hover {
            background: #FFFCF8 !important;
            border-color: #E3D5CC !important;
        }

        .notification-item-title,
        .notification-header strong,
        .notification-footer a {
            color: #4B2A24 !important;
        }

        @media (max-width: 650px) {
            .provider-reviews-section { background: #EEF3F7 !important; }
        }

    

/* BOOKING / QUOTATION PAGE NAVIGATION MATCH */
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
    text-decoration: none !important;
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
    white-space: nowrap !important;
}
.topbar .center-nav a {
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
.topbar .top-actions .top-icon .badge {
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
.topbar .notification-dropdown {
    top: calc(100% + 9px) !important;
    right: 0 !important;
    width: 340px !important;
    max-width: calc(100vw - 24px) !important;
    padding: 0 !important;
    overflow: hidden !important;
    border: 1px solid #E3D5CC !important;
    border-radius: 3px !important;
    background: #FFFCF8 !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.12) !important;
}
.topbar .notification-header,
.topbar .notification-list,
.topbar .notification-footer { background: #FFFCF8 !important; }
.topbar .notification-header { border-bottom: 1px solid #E3D5CC !important; }
.topbar .notification-footer { border-top: 1px solid #E3D5CC !important; }
.topbar .notification-header strong,
.topbar .notification-item-title { color: #4B2A24 !important; }
.topbar .notification-item { color: #4B2A24 !important; }
.topbar .notification-item:hover,
.topbar .notification-item.unread,
.topbar .notification-item.unread:hover { background: #F8EEE9 !important; }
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


        /* Darker, stronger sage emphasis for the italic hero and section words. */
        .provider-hero h1 em,
        .section-intro h2 em,
        .action-band-heading h2 em {
            color: #68764f !important;
            font-weight: 700 !important;
        }

</style>



<style>

/* Navigation matched to the newly supplied Quotations page reference */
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

            background: #fff8e9;

            border-bottom: 1px solid rgba(85,32,29,.2);

        }



        .nav-brand {

            display: inline-flex;

            align-items: center;

            gap: 8px;

            width: fit-content;

            color: #4B2A24;

            white-space: nowrap;

        }



        .nav-brand i { font-size: 19px; }



        .nav-brand span {

            color: #4B2A24;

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

            color: #4B2A24;

            font-size: 9px;

            font-weight: 900;

            letter-spacing: .65px;

            text-transform: uppercase;

            transition: color .2s ease;

        }



        .center-nav a:hover,

        .center-nav a.active { color: #8E936B; }



        .center-nav a.active::after {

            content: "";

            position: absolute;

            left: 0;

            right: 0;

            bottom: -8px;

            height: 2px;

            background: #A96F68;

        }



        .top-actions {

            display: flex;

            justify-content: flex-end;

            align-items: center;

            gap: 9px;

        }



        .top-icon {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            width: 31px;

            height: 31px;

            min-width: 31px;

            border: 0;

            border-radius: 50%;

            background: transparent;

            color: #4B2A24;

            font-size: 15px;

            transition: .2s ease;

        }



        .top-icon:hover {

            background: #E7C9C5;

            color: #4B2A24;

        }



        /* Provider Dashboard notification dropdown */

        .notification-wrapper { position: relative; }

        .notification-bell { position: relative; cursor: pointer; }

        .notification-bell .badge {

            position: absolute;

            top: 1px;

            right: 0px;

            min-width: 17px;

            padding: 3px 5px;

            border: 0;

            border-radius: 20px;

            background: #e83e52;

            color: #fff;

            font-size: 9px;

            line-height: 1;

            transform: translate(0, -15%);

        }

        .notification-dropdown {

            top: calc(100% + 9px) !important;

            right: 0 !important;

            width: 340px;

            max-width: calc(100vw - 24px);

            padding: 0;

            overflow: hidden;

            border: 1px solid #E3D5CC;

            border-radius: 3px;

            background: #FFFCF8;

            box-shadow: 0 12px 30px rgba(85,32,29,.12);

        }

        .notification-header {

            padding: 14px 16px;

            border-bottom: 1px solid #E3D5CC;

            background: #FFFCF8;

            color: #4B2A24;

            font-size: 13px;

        }

        .notification-header .badge {

            background: #4B2A24 !important;

            color: #fff !important;

            font-size: 9px;

        }

        .notification-list {

            max-height: 320px;

            overflow-y: auto;

            background: #FFFCF8;

        }

        .notification-form { margin: 0; border-bottom: 1px solid #E3D5CC; }

        .notification-item {

            display: block;

            width: 100%;

            padding: 13px 16px;

            border: 0;

            background: #FFFCF8;

            color: #4B2A24;

            text-align: left;

            transition: background .2s ease;

        }

        .notification-item:hover { background: #fbf3e7; }

        .notification-item.unread {

            background: #f8eee8;

            box-shadow: inset 3px 0 #A96F68;

        }

        .notification-item-title {

            margin-bottom: 5px;

            color: #4B2A24;

            font-size: 12px;

            font-weight: 800;

        }

        .notification-item .badge {

            background: #F0E3C9 !important;

            color: #4B2A24 !important;

            font-size: 8px;

        }

        .notification-message {

            margin: 0 0 7px;

            color: #88756E;

            font-size: 11px;

            line-height: 1.5;

            white-space: normal;

            overflow-wrap: anywhere;

        }

        .notification-date { color: #9b8a80; font-size: 9px; }

        .notification-empty { padding: 28px 15px; text-align: center; color: #88756E; }

        .notification-footer {

            padding: 11px;

            border-top: 1px solid #E3D5CC;

            background: #FFFCF8;

            text-align: center;

        }

        .notification-footer a {

            color: #4B2A24;

            font-size: 11px;

            font-weight: 800;

            text-decoration: none;

        }

        .notification-footer a:hover { color: #8E936B; }



        
@media (max-width: 1100px) {
    .topbar { padding-right: 3%; padding-left: 3%; gap: 12px; }
    .center-nav { gap: 13px; }
}
@media (max-width: 850px) {
    .topbar { display:flex; flex-wrap:wrap; justify-content:space-between; min-height:auto; padding:11px 18px; gap:12px; }
    .center-nav { order:3; width:100%; justify-content:center; flex-wrap:wrap; gap:12px 20px; padding:5px 0 3px; }
    .top-actions { margin-left:auto; }
}
@media (max-width: 600px) {
    .center-nav { gap:10px 14px; }
    .center-nav a { font-size:9px; }
    .top-actions { gap:4px; }
}

</style>



<style>
/* Match the Quotations page notification button exactly */
.topbar .top-actions .notification-bell {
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
    font-size: 15px !important;
    box-shadow: none !important;
    text-decoration: none !important;
}
.topbar .top-actions .notification-bell:hover {
    background: #C8D9E8 !important;
    color: #4B2A24 !important;
}
.topbar .top-actions .notification-bell > i {
    font-size: 15px !important;
}
.topbar .top-actions .notification-bell > .badge {
    position: absolute !important;
    top: 0 !important;
    right: -3px !important;
    left: auto !important;
    transform: translate(0, -25%) !important;
    min-width: 17px !important;
    padding: 3px 5px !important;
    border: 0 !important;
    border-radius: 20px !important;
    background: #E83E52 !important;
    color: #fff !important;
    font-size: 9px !important;
    line-height: 1 !important;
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

</style>


<style>
/* REVIEW CARD: INCREASE SIZE A LITTLE MORE */
.provider-review-card {
    min-height: 245px !important;
    padding: 28px !important;
}
.provider-review-card .review-card-top {
    gap: 12px !important;
}
.provider-review-card .review-avatar {
    width: 48px !important;
    height: 48px !important;
    font-size: 19px !important;
    flex: 0 0 48px !important;
}
.provider-review-card .review-card-top strong {
    font-size: 13px !important;
}
.provider-review-card .review-card-top small {
    font-size: 11px !important;
}
.provider-review-card .review-card-stars {
    margin: 16px 0 10px !important;
    font-size: 17px !important;
}
.provider-review-card .review-card-stars span {
    font-size: 11px !important;
}
.provider-review-card p {
    margin-bottom: 17px !important;
    font-size: 12.5px !important;
    line-height: 1.75 !important;
}
.provider-review-card .review-booking-reference {
    font-size: 9px !important;
}
</style>



<style>
/* Exact Provider My Profile notification dropdown styling */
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
</style>

<style id="notification-dropdown-blue-grey-override">
/* Match the blue-grey notification dropdown used on the other EaseHome pages.
   Keep this page's existing dropdown position, dimensions and behavior. */
#notificationMenu.notification-menu {
    border: 1px solid #d9dce5 !important;
    border-radius: 14px !important;
    background: #fffdf8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
}
#notificationMenu .notification-menu-header {
    background: #f7f8fb !important;
    border-bottom: 1px solid #e4e6ec !important;
}
#notificationMenu .notification-menu-header strong { color: #4e3629 !important; }
#notificationMenu .notification-menu-header > div span { color: #8995a6 !important; }
#notificationMenu .notification-unread-count { background: #e5e9f0 !important; color: #61758f !important; }
#notificationMenu .notification-menu-list { background: #fffdf8 !important; }
#notificationMenu .notification-item {
    background: #fffdf8 !important;
    border-bottom: 1px solid #e9eaf0 !important;
    border-left: 0 !important;
    box-shadow: none !important;
}
#notificationMenu .notification-item.unread,
#notificationMenu .notification-item:hover { background: #f1f4f8 !important; }
#notificationMenu .notification-item-icon { background: #e5e9f0 !important; color: #61758f !important; }
#notificationMenu .notification-item-top strong { color: #4e3629 !important; }
#notificationMenu .notification-unread-dot { background: #8295ad !important; }
#notificationMenu .notification-read-label,
#notificationMenu .notification-item-bottom small { color: #8995a6 !important; }
#notificationMenu .notification-item-content p { color: #786b64 !important; }
#notificationMenu .mark-notification-form button { color: #61758f !important; }
#notificationMenu .mark-notification-form button:hover { color: #344b66 !important; }
#notificationMenu .notification-empty { color: #8995a6 !important; }
#notificationMenu .notification-empty i { color: #8295ad !important; }
#notificationMenu .notification-empty strong { color: #4e3629 !important; }
#notificationMenu .notification-menu-footer {
    background: #e9edf3 !important;
    border-top: 1px solid #d9dce5 !important;
}
#notificationMenu .notification-menu-footer a { color: #4e3629 !important; }
#notificationMenu .notification-menu-footer a:hover { color: #344b66 !important; }
</style>

</head>



<body>
    <!-- PROVIDER ANNOUNCEMENT BAR -->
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





<!-- NAVIGATION BAR -->

<header class="topbar">

    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="center-nav" aria-label="Provider navigation">
        <a href="dashboard.php" class="active">Dashboard</a>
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
        <a href="profile.php" class="top-icon" aria-label="My Profile" title="My Profile">
            <i class="bi bi-person"></i>
        </a>

        <a href="../logout.php" class="top-icon" aria-label="Log Out" title="Log Out">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>
</header>





<!-- PROVIDER DASHBOARD: EDITORIAL HOME-SERVICE DESIGN -->

<main class="provider-page">

    <!-- HERO -->
    <section class="provider-hero">
        <div class="provider-hero-copy">
            <div class="provider-eyebrow">
                <span>THE EASEHOME PROVIDER DESK</span>
                <span class="eyebrow-mark"><i class="bi bi-house-heart-fill"></i></span>
                <span>GOOD WORK STARTS HERE</span>
            </div>

            <p class="provider-overline">WELCOME BACK, <?php echo htmlspecialchars(strtoupper($full_name)); ?></p>

            <h1>Make every<br><em>home better.</em></h1>

            <p class="provider-hero-description">
                Your skills make a difference. Keep track of customer requests,
                manage your quotations and stay on top of every booking.
            </p>

            <div class="provider-hero-actions">
                <a href="service_requests.php" class="provider-primary-button">
                    <i class="bi bi-arrow-up-right"></i>
                    EXPLORE SERVICE REQUESTS
                </a>
                <a href="bookings.php" class="provider-secondary-button">
                    VIEW BOOKINGS
                </a>
            </div>

            <div class="provider-verification">
                <span class="verification-dot"></span>
                <span>VERIFICATION STATUS</span>
                <strong><?php echo htmlspecialchars($verification); ?></strong>
            </div>
        </div>

        <div class="provider-hero-art">
            <img
                src="../assets/images/provider_dashboard_hero.jpg"
                alt="Home maintenance professional installing a shelf in a warm, welcoming home"
                class="provider-hero-image"
            >
            <div class="hero-image-sticker">
                <i class="bi bi-house-heart-fill"></i>
                <span>CARE FOR<br>EVERY HOME</span>
            </div>
            <div class="art-caption">SKILLED HANDS. HAPPIER HOMES.</div>
        </div>
    </section>

    <!-- DECORATIVE TICKER -->
    <div class="provider-ticker">
        <span>RELIABLE HOME SERVICES</span><b>✳</b>
        <span>QUALITY WORK</span><b>✳</b>
        <span>HAPPY CUSTOMERS</span><b>✳</b>
        <span>EASEHOME PROVIDER COMMUNITY</span><b>✳</b>
        <span>BUILT ON TRUST</span>
    </div>

    <!-- SERVICE INFORMATION -->
    <section class="provider-information-section">
        <div class="section-intro">
            <span class="section-kicker">YOUR PROVIDER PROFILE</span>
            <h2>Set up for <em>success.</em></h2>
            <p>Keep your service details accurate so customers can find the right help.</p>
        </div>

        <div class="provider-info-grid">
            <div class="provider-info-card">
                <span class="info-icon"><i class="bi bi-geo-alt"></i></span>
                <div>
                    <span class="info-label">YOUR SERVICE AREA</span>
                    <strong><?php echo $service_area !== "" ? $service_area : "Not provided yet"; ?></strong>
                </div>
            </div>

            <div class="provider-info-card">
                <span class="info-icon"><i class="bi bi-clock"></i></span>
                <div>
                    <span class="info-label">YOUR AVAILABILITY</span>
                    <strong><?php echo $availability !== "" ? $availability : "Not provided yet"; ?></strong>
                </div>
            </div>

            <div class="provider-info-card">
                <span class="info-icon"><i class="bi bi-patch-check"></i></span>
                <div>
                    <span class="info-label">VERIFICATION</span>
                    <strong><?php echo htmlspecialchars($verification); ?></strong>
                </div>
            </div>
        </div>
    </section>

    <!-- DARK QUICK-ACTION BAND -->
    <section class="provider-action-band">
        <div class="action-band-heading">
            <span>YOUR NEXT GREAT JOB STARTS HERE</span>
            <h2>Keep the good work <em>going.</em></h2>
            <p>Pick up where you left off and give every customer a little more care.</p>
        </div>

        <div class="provider-action-cards">
            <a href="service_requests.php" class="action-paper action-paper-cream">
                <i class="bi bi-search"></i>
                <strong>Find a Service Request</strong>
                <small>Explore jobs matched to your services</small>
            </a>

            <a href="quotations.php" class="action-paper action-paper-blue">
                <i class="bi bi-file-earmark-plus"></i>
                <strong>Manage Quotations</strong>
                <small>Review the quotations you have sent</small>
            </a>

            <a href="bookings.php" class="action-paper action-paper-yellow">
                <i class="bi bi-calendar-check"></i>
                <strong>Manage Bookings</strong>
                <small>Keep upcoming services organised</small>
            </a>

            <a href="profile.php" class="action-paper action-paper-pink">
                <i class="bi bi-person-gear"></i>
                <strong>Update Your Profile</strong>
                <small>Keep your service information current</small>
            </a>
        </div>

        <a href="service_requests.php" class="action-band-button">
            SEE AVAILABLE REQUESTS <i class="bi bi-arrow-up-right"></i>
        </a>
    </section>

    <!-- CUSTOMER REVIEWS -->
    <section class="provider-reviews-section">
        <div class="reviews-inner">
            <div class="section-intro">
                <span class="section-kicker">KIND WORDS FROM CUSTOMERS</span>
                <h2>Good work leaves <em>a good feeling.</em></h2>
                <p>See what customers have shared about their service experience.</p>
            </div>

            <div class="review-summary">
                <div class="review-summary-number"><?php echo number_format($average_rating, 1); ?><span>/5</span></div>
                <div>
                    <div class="review-summary-stars">★★★★★</div>
                    <small>BASED ON <?php echo $total_reviews; ?> CUSTOMER REVIEWS</small>
                </div>
            </div>

            <?php if ($recent_reviews->num_rows > 0): ?>
                <div class="provider-review-grid">
                    <?php while ($review = $recent_reviews->fetch_assoc()): ?>
                        <?php $rating = (int)$review["rating"]; ?>
                        <article class="provider-review-card">
                            <div class="review-card-top">
                                <div class="review-avatar"><i class="bi bi-person-fill"></i></div>
                                <div>
                                    <strong><?php echo htmlspecialchars($review["customer_name"]); ?></strong>
                                    <small><?php echo htmlspecialchars($review["category_name"]); ?></small>
                                </div>
                            </div>

                            <div class="review-card-stars">
                                <?php
                                for ($i = 1; $i <= 5; $i++) {
                                    echo $i <= $rating ? "★" : "☆";
                                }
                                ?>
                                <span><?php echo $rating; ?>/5</span>
                            </div>

                            <p>
                                <?php
                                if (!empty($review["comment"])) {
                                    echo nl2br(htmlspecialchars($review["comment"]));
                                } else {
                                    echo "<em>No written comment provided.</em>";
                                }
                                ?>
                            </p>

                            <small class="review-booking-reference">
                                BOOKING #<?php echo (int)$review["booking_id"]; ?>
                            </small>
                        </article>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div class="provider-no-reviews">
                    <i class="bi bi-chat-square-heart"></i>
                    <strong>Your first review is on its way.</strong>
                    <p>Customer feedback will appear here after a completed service is reviewed.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

</main>

<div class="provider-dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</div>

<style>
/* Keep the notification count attached to the bell's upper-right corner. */
.topbar .top-actions .notification-bell > .badge {
    top: -5px !important;
    right: -4px !important;
    left: auto !important;
    transform: none !important;
}
</style>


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




<style>
/* Keep all EaseHome green accent words readable and consistent. */
.provider-eyebrow {
    color: #68764F !important;
}
.provider-hero h1 em,
.section-intro h2 em,
.action-band-heading h2 em {
    color: #68764F !important;
    font-weight: 700 !important;
}
</style>

</body>

</html>



<?php

$notification_stmt->close();

$review_stmt->close();

$conn->close();

?>
