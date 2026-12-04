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



// CSRF protection for marking notifications as read

if (empty($_SESSION["csrf_token"])) {

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

}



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

    $notification_update = $conn->prepare("

        UPDATE notifications

        SET is_read = 1

        WHERE notification_id = ?

        AND user_id = ?

    ");

    $notification_update->bind_param("ii", $notification_id, $user_id);

    $notification_update->execute();

    $notification_update->close();



    header("Location: quotations.php");

    exit();

}



$provider_stmt = $conn->prepare(

    "SELECT provider_id

     FROM provider

     WHERE user_id = ?"

);



$provider_stmt->bind_param("i", $user_id);

$provider_stmt->execute();



$provider = $provider_stmt->get_result()->fetch_assoc();

$provider_stmt->close();



if (!$provider) {

    die("Provider profile not found.");

}



$provider_id = (int)$provider["provider_id"];



$sql = "

    SELECT

        q.quotation_id,

        q.amount,

        q.status AS quotation_status,

        sr.request_id,

        sr.description,

        sr.location,

        sr.preferred_date,

        sr.status AS request_status,

        sc.category_name,

        u.full_name AS customer_name,

        b.booking_id

    FROM quotations q

    INNER JOIN service_requests sr

        ON q.request_id = sr.request_id

    INNER JOIN service_categories sc

        ON sr.category_id = sc.category_id

    INNER JOIN customer c

        ON sr.customer_id = c.customer_id

    INNER JOIN user u

        ON c.user_id = u.user_id

    LEFT JOIN bookings b

        ON b.quotation_id = q.quotation_id

    WHERE q.provider_id = ?

    ORDER BY q.quotation_id DESC

";



$stmt = $conn->prepare($sql);

$stmt->bind_param("i", $provider_id);

$stmt->execute();



$result = $stmt->get_result();



$total_quotations = 0;

$pending_count = 0;

$accepted_count = 0;

$rejected_count = 0;



$quotations = [];



while ($row = $result->fetch_assoc()) {



    $quotations[] = $row;

    $total_quotations++;



    $status = strtolower($row["quotation_status"]);



    if ($status === "pending") {

        $pending_count++;

    } elseif ($status === "accepted") {

        $accepted_count++;

    } elseif ($status === "rejected") {

        $rejected_count++;

    }

}



// Notification count and latest five notifications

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

    <title>My Quotations | EaseHome</title>



    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Caveat:wght@500;600;700&display=swap" rel="stylesheet">



    <style>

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

            --eh-blue: #dfe4eb;

            --eh-line: #eadfcf;

        }



        * { box-sizing: border-box; }

        html, body { min-height: 100%; }



        body {

            margin: 0;

            background: var(--eh-cream);

            color: var(--eh-ink);

            font-family: 'Nunito', sans-serif;

            overflow-x: hidden;

        }



        a { text-decoration: none; }



        /* Exact compact customer-dashboard navigation proportions */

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

            color: var(--eh-burgundy);

            white-space: nowrap;

        }



        .nav-brand i { font-size: 19px; }



        .nav-brand span {

            color: var(--eh-burgundy);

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

            text-transform: uppercase;

            transition: color .2s ease;

        }



        .center-nav a:hover,

        .center-nav a.active { color: var(--eh-sage); }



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

            display: inline-flex;

            align-items: center;

            justify-content: center;

            width: 31px;

            height: 31px;

            min-width: 31px;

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



        /* Provider Dashboard notification dropdown */

        .notification-wrapper { position: relative; }

        .notification-bell { position: relative; cursor: pointer; }

        .notification-bell .badge {

            position: absolute;

            top: 0;

            right: -3px;

            min-width: 17px;

            padding: 3px 5px;

            border: 0;

            border-radius: 20px;

            background: #e83e52;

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

            overflow: hidden;

            border: 1px solid var(--eh-line);

            border-radius: 3px;

            background: var(--eh-paper);

            box-shadow: 0 12px 30px rgba(85,32,29,.12);

        }

        .notification-header {

            padding: 14px 16px;

            border-bottom: 1px solid var(--eh-line);

            background: var(--eh-paper);

            color: var(--eh-burgundy);

            font-size: 13px;

        }

        .notification-header .badge {

            background: var(--eh-burgundy) !important;

            color: #fff !important;

            font-size: 9px;

        }

        .notification-list {

            max-height: 320px;

            overflow-y: auto;

            background: var(--eh-paper);

        }

        .notification-form { margin: 0; border-bottom: 1px solid var(--eh-line); }

        .notification-item {

            display: block;

            width: 100%;

            padding: 13px 16px;

            border: 0;

            background: var(--eh-paper);

            color: var(--eh-burgundy);

            text-align: left;

            transition: background .2s ease;

        }

        .notification-item:hover { background: #fbf3e7; }

        .notification-item.unread {

            background: #f8eee8;

            box-shadow: inset 3px 0 var(--eh-dusty);

        }

        .notification-item-title {

            margin-bottom: 5px;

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

        .notification-date { color: #9b8a80; font-size: 9px; }

        .notification-empty { padding: 28px 15px; text-align: center; color: var(--eh-muted); }

        .notification-footer {

            padding: 11px;

            border-top: 1px solid var(--eh-line);

            background: var(--eh-paper);

            text-align: center;

        }

        .notification-footer a {

            color: var(--eh-burgundy);

            font-size: 11px;

            font-weight: 800;

            text-decoration: none;

        }

        .notification-footer a:hover { color: var(--eh-sage); }



        /* Main layout */

        .page-shell {

            width: min(1320px, 91%);

            margin: 0 auto;

            padding: 35px 0 0;

        }



        .page-intro {

            display: flex;

            justify-content: space-between;

            align-items: flex-end;

            gap: 22px;

            padding-bottom: 20px;

            border-bottom: 1px solid var(--eh-line);

        }



        .eyebrow {

            display: inline-block;

            margin-bottom: 9px;

            color: var(--eh-sage);

            font-size: 9px;

            font-weight: 900;

            letter-spacing: 1.8px;

            text-transform: uppercase;

        }



        .page-title {

            margin: 0;

            color: var(--eh-burgundy);

            font-family: 'Playfair Display', Georgia, serif;

            font-size: clamp(31px, 4vw, 44px);

            font-weight: 600;

            letter-spacing: -.7px;

            line-height: 1.12;

        }



        .page-description {

            max-width: 620px;

            margin: 8px 0 0;

            color: var(--eh-muted);

            font-size: 12px;

            line-height: 1.7;

        }



        .quotation-total {

            display: inline-flex;

            align-items: center;

            gap: 9px;

            flex-shrink: 0;

            padding: 10px 14px;

            border: 1px solid rgba(85,32,29,.1);

            background: var(--eh-butter);

            color: var(--eh-burgundy);

        }



        .quotation-total strong {

            font-family: 'Playfair Display', Georgia, serif;

            font-size: 25px;

            line-height: 1;

        }



        .quotation-total span {

            font-size: 8px;

            font-weight: 900;

            letter-spacing: .65px;

            line-height: 1.35;

            text-transform: uppercase;

        }



        /* Editorial feature banner */

        .quotation-banner {

            position: relative;

            display: grid;

            grid-template-columns: 1.1fr .9fr;

            align-items: center;

            min-height: 195px;

            margin-top: 23px;

            padding: 25px 5%;

            overflow: hidden;

            background: #59643b;

            color: #fffaf0;

            isolation: isolate;

        }



        .quotation-banner::before {

            position: absolute;

            z-index: -1;

            top: -115px;

            right: 20%;

            width: 280px;

            height: 280px;

            border: 1px solid rgba(255,250,240,.17);

            border-radius: 50%;

            content: "";

        }



        .banner-kicker {

            display: block;

            margin-bottom: 8px;

            color: var(--eh-butter);

            font-size: 8px;

            font-weight: 900;

            letter-spacing: 1.6px;

        }



        .quotation-banner h2 {

            margin: 0;

            color: #fffaf0;

            font-family: 'Playfair Display', Georgia, serif;

            font-size: clamp(27px, 3.2vw, 38px);

            font-weight: 600;

            line-height: 1.08;

        }



        .quotation-banner h2 em {

            color: var(--eh-butter);

            font-weight: 500;

        }



        .quotation-banner p {

            max-width: 470px;

            margin: 10px 0 0;

            color: rgba(255,250,240,.82);

            font-size: 10px;

            line-height: 1.75;

        }



        .banner-art {

            position: relative;

            min-height: 145px;

            display: flex;

            align-items: center;

            justify-content: center;

        }



        .banner-art-ring {

            position: absolute;

            width: 145px;

            height: 145px;

            border: 1px solid rgba(255,250,240,.25);

            border-radius: 50%;

        }



        .banner-art-paper {

            position: relative;

            z-index: 2;

            width: 104px;

            height: 124px;

            display: flex;

            flex-direction: column;

            align-items: center;

            justify-content: center;

            gap: 9px;

            border: 7px solid #fffaf0;

            background: var(--eh-pink);

            color: var(--eh-burgundy);

            box-shadow: 9px 9px 0 rgba(39,31,20,.16);

            transform: rotate(-6deg);

        }



        .banner-art-paper i { font-size: 39px; }

        .banner-art-paper span {

            font-size: 7px;

            font-weight: 1000;

            letter-spacing: 1px;

        }



        .banner-art-sticker {

            position: absolute;

            z-index: 3;

            right: 13%;

            bottom: 3px;

            width: 57px;

            height: 57px;

            display: flex;

            align-items: center;

            justify-content: center;

            border: 5px solid #fffaf0;

            border-radius: 50%;

            background: var(--eh-butter);

            color: var(--eh-burgundy);

            font-size: 22px;

            transform: rotate(9deg);

        }



        .banner-sparkle {

            position: absolute;

            color: var(--eh-pink);

            font-size: 18px;

        }



        .banner-sparkle.one { top: 17px; right: 12%; }

        .banner-sparkle.two { bottom: 16px; left: 48%; color: var(--eh-butter); }



        /* Summary cards */

        .summary-section { margin: 25px 0 0; }



        .summary-heading {

            display: flex;

            justify-content: space-between;

            align-items: flex-end;

            gap: 12px;

            margin-bottom: 13px;

        }



        .summary-heading h2 {

            margin: 0;

            color: var(--eh-burgundy);

            font-family: 'Playfair Display', Georgia, serif;

            font-size: 21px;

            font-weight: 600;

        }



        .summary-heading p {

            margin: 4px 0 0;

            color: var(--eh-muted);

            font-size: 10px;

        }



        .summary-grid {

            display: grid;

            grid-template-columns: repeat(4, minmax(0, 1fr));

            gap: 13px;

        }



        .summary-card {

            min-height: 117px;

            display: flex;

            align-items: center;

            gap: 13px;

            padding: 16px;

            border: 1px solid rgba(85,32,29,.07);

        }



        .summary-card.total { background: #eee3b8; }

        .summary-card.pending { background: #e8c5c4; }

        .summary-card.accepted { background: #e4e8d8; }

        .summary-card.rejected { background: #dfe4eb; }



        .summary-icon {

            width: 40px;

            height: 40px;

            flex: 0 0 40px;

            display: flex;

            align-items: center;

            justify-content: center;

            background: rgba(255,253,247,.55);

            color: var(--eh-burgundy);

            font-size: 19px;

        }



        .summary-copy {

            display: flex;

            flex-direction: column;

            gap: 2px;

        }



        .summary-copy span {

            color: var(--eh-muted);

            font-size: 7px;

            font-weight: 900;

            letter-spacing: .8px;

            text-transform: uppercase;

        }



        .summary-copy strong {

            color: var(--eh-burgundy);

            font-family: 'Playfair Display', Georgia, serif;

            font-size: 30px;

            font-weight: 600;

            line-height: 1.1;

        }



        /* History table */

        .history-card {

            margin-top: 25px;

            padding: 22px;

            border: 1px solid var(--eh-line);

            background: var(--eh-paper);

            box-shadow: 0 8px 24px rgba(85,32,29,.035);

        }



        .history-heading {

            display: flex;

            justify-content: space-between;

            align-items: flex-end;

            gap: 15px;

            margin-bottom: 16px;

        }



        .history-heading h2 {

            margin: 0;

            color: var(--eh-burgundy);

            font-family: 'Playfair Display', Georgia, serif;

            font-size: 22px;

            font-weight: 600;

        }



        .history-heading p {

            margin: 5px 0 0;

            color: var(--eh-muted);

            font-size: 10px;

        }



        .history-note {

            color: var(--eh-sage);

            font-size: 8px;

            font-weight: 900;

            letter-spacing: .7px;

            text-transform: uppercase;

            white-space: nowrap;

        }



        .table-responsive {

            border: 1px solid var(--eh-line);

            border-radius: 3px;

        }



        .quotation-table {

            min-width: 940px;

            margin: 0;

            color: var(--eh-ink);

            font-size: 10px;

            vertical-align: middle;

        }



        .quotation-table thead th {

            padding: 13px 12px;

            border-bottom: 1px solid #e5d8c8;

            background: #f1e8d8;

            color: var(--eh-burgundy);

            font-size: 8px;

            font-weight: 900;

            letter-spacing: .7px;

            text-transform: uppercase;

            white-space: nowrap;

        }



        .quotation-table tbody td {

            padding: 15px 12px;

            border-color: #efe6d9;

            color: #74584f;

            line-height: 1.5;

        }



        .quotation-table tbody tr { background: #fffdf7; transition: background .18s ease; }

        .quotation-table tbody tr:hover { background: #fbf3e7; }

        .quotation-table tbody tr:last-child td { border-bottom: 0; }



        .quotation-id {

            color: var(--eh-burgundy);

            font-weight: 900;

            white-space: nowrap;

        }



        .customer-name,

        .service-name {

            color: var(--eh-burgundy);

            font-weight: 800;

        }



        .location-cell { min-width: 130px; }

        .location-cell i { margin-right: 4px; color: var(--eh-dusty); }

        .date-cell { white-space: nowrap; }

        .amount-cell {

            color: var(--eh-burgundy) !important;

            font-weight: 900;

            white-space: nowrap;

        }



        .status-pill {

            display: inline-flex;

            align-items: center;

            gap: 6px;

            padding: 6px 10px;

            border-radius: 20px;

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



        .status-pending { background: #f3e8c4; color: #80652d; }

        .status-accepted { background: #e2e9d7; color: #596c40; }

        .status-rejected { background: #f0dedd; color: #985b5d; }

        .status-other { background: #e9e6df; color: #746b62; }



        .booking-reference {

            display: inline-flex;

            align-items: center;

            gap: 5px;

            color: #63774b;

            font-size: 9px;

            font-weight: 900;

            white-space: nowrap;

        }



        .booking-waiting,

        .booking-none {

            color: var(--eh-muted);

            font-size: 9px;

        }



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

            color: var(--eh-burgundy);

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

            max-width: 400px;

            margin: 0 auto 15px;

            color: var(--eh-muted);

            font-size: 10px;

            line-height: 1.7;

        }



        .browse-button {

            display: inline-flex;

            align-items: center;

            gap: 7px;

            padding: 9px 13px;

            background: var(--eh-burgundy);

            color: #fffaf0;

            font-size: 9px;

            font-weight: 900;

            transition: .2s ease;

        }



        .browse-button:hover { background: var(--eh-sage); color: white; }



        .page-footer {

            margin-top: 32px;

            padding: 16px 0 21px;

            border-top: 1px solid var(--eh-line);

            color: var(--eh-muted);

            font-size: 8px;

            letter-spacing: 1px;

            text-align: center;

        }



        @media (max-width: 1000px) {

            .topbar { gap: 12px; padding-right: 3%; padding-left: 3%; }

            .center-nav { gap: 13px; }

            .center-nav a { font-size: 8px; }

            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }

        }



        @media (max-width: 820px) {

            .topbar {

                display: flex;

                flex-wrap: wrap;

                justify-content: space-between;

                padding: 9px 18px;

            }

            .center-nav {

                order: 3;

                width: 100%;

                justify-content: center;

                flex-wrap: wrap;

                gap: 12px 20px;

                padding: 5px 0 3px;

            }

            .top-actions { margin-left: auto; }

            .page-shell { padding-top: 28px; }

        }



        @media (max-width: 600px) {

            .nav-brand span { font-size: 29px; }

            .center-nav { justify-content: flex-start; gap: 11px 16px; }

            .center-nav a { font-size: 8px; }

            .page-shell { width: calc(100% - 28px); padding-top: 24px; }

            .page-intro { align-items: flex-start; flex-direction: column; gap: 15px; }

            .page-title { font-size: 32px; }

            .quotation-banner { grid-template-columns: 1fr; padding: 22px; }

            .banner-art { min-height: 120px; }

            .summary-grid { gap: 9px; }

            .summary-card { min-height: 100px; padding: 11px; gap: 9px; }

            .summary-icon { width: 34px; height: 34px; flex-basis: 34px; font-size: 16px; }

            .summary-copy strong { font-size: 25px; }

            .summary-copy span { font-size: 6px; }

            .history-card { padding: 14px; }

            .history-heading { align-items: flex-start; flex-direction: column; }

        }



        @media (max-width: 380px) {

            .summary-grid { grid-template-columns: 1fr; }

            .summary-card { min-height: 82px; }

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

        .page-shell{position:relative;width:min(1500px,94%);margin:0 auto;padding:42px 0 0}

        .page-intro{display:flex;justify-content:space-between;align-items:flex-end;gap:22px;margin-bottom:22px;padding:9px 0 20px;border-bottom:1px solid #E3D5CC}

        .eyebrow{display:flex;align-items:center;gap:8px;color:#49677F;font-size:10px;font-weight:900;letter-spacing:1.7px;text-transform:uppercase}

        .eyebrow:before{content:"";width:24px;height:2px;background:#7892A8}

        .page-title{margin:0;color:#4B2A24;font-family:'Playfair Display',Georgia,serif;font-size:clamp(30px,3.3vw,46px);font-weight:700;line-height:1.12}

        .page-description{margin:8px 0 0;color:#88756E;font-size:13px;line-height:1.7}

        .quotation-total{display:inline-flex;align-items:center;gap:10px;padding:9px 14px;border:2px solid #A9C7DE;border-radius:999px;background:#F8FCFF;color:#4B2A24}

        .quotation-total strong{font-family:'Playfair Display',serif;font-size:24px;line-height:1}

        .quotation-total span{font-size:8px;font-weight:900;letter-spacing:.7px;text-transform:uppercase}

        .quotation-banner.booking-style-hero{

            display:grid;grid-template-columns:1fr 1fr;gap:0;min-height:345px;

            margin:22px 0 28px;padding:0;overflow:hidden;border:0;border-radius:28px;

            background:#FFFCF8;box-shadow:0 12px 32px rgba(75,42,36,.12);

        }

        .booking-style-hero .hero-photo{

            min-height:345px;background-image:url('https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=1200&q=85');

            background-size:cover;background-position:center;border:12px solid #FFFCF8;border-radius:28px;

        }

        .booking-style-hero .hero-copy{

            display:flex;flex-direction:column;justify-content:center;align-items:flex-start;

            padding:34px 7% 34px 5%;background:linear-gradient(135deg,#FFFCF8 0%,#F3F6F8 100%);

        }

        .booking-style-hero .banner-kicker{margin-bottom:14px;color:#49677F;font-size:10px;font-weight:900;letter-spacing:1.5px}

        .booking-style-hero h2{margin:0;color:#4B2A24;font-family:'Playfair Display',Georgia,serif;font-size:clamp(28px,3.2vw,40px);font-weight:700;line-height:1.12}

        .booking-style-hero h2 em{color:#49677F;font-weight:500}

        .booking-style-hero p{max-width:480px;margin:15px 0 17px;color:#78645B;font-size:13px;line-height:1.7}

        .hero-note{display:flex;align-items:center;gap:7px;color:#49677F;font-size:10px;font-weight:900;letter-spacing:.35px}

        .summary-section{margin:25px 0 0}

        .summary-heading h2,.history-heading h2{color:#4B2A24;font-family:'Playfair Display',Georgia,serif}

        .summary-heading p,.history-heading p{color:#88756E}

        .summary-card{min-height:112px;border:1px solid #D8BDAE;border-radius:17px;box-shadow:0 7px 19px rgba(75,42,36,.07)}

        .summary-card.total{background:linear-gradient(145deg,#FFFCF8,#F3F6F8)}

        .summary-card.pending{background:linear-gradient(145deg,#FBF2E8,#F1E2D6)}

        .summary-card.accepted{background:linear-gradient(145deg,#FFFCF8,#E4EBDD)}

        .summary-card.rejected{background:linear-gradient(145deg,#FFFCF8,#EEF3F7)}

        .summary-icon{border-radius:15px;background:linear-gradient(145deg,#DCEAF5,#A9C7DE);color:#294F6C}

        .summary-copy span{color:#88756E}

        .summary-copy strong{color:#4B2A24;font-family:'Playfair Display',Georgia,serif}

        .history-card{padding:24px;border:1px solid #D8BDAE;border-radius:20px;background:linear-gradient(145deg,rgba(255,252,248,.98),rgba(247,250,252,.97));box-shadow:0 8px 20px rgba(75,42,36,.09)}

        .history-heading{margin-bottom:16px}

        .history-heading h2{font-size:25px}

        .table-responsive{border:1px solid #E3D5CC;border-radius:10px}

        .quotation-table thead th{padding:13px 12px;border-bottom:2px solid #E9D8CC;background:#EEF3F7;color:#4B2A24}

        .quotation-table tbody td{padding:14px 12px;border-color:#EEE5DE;color:#65483F}

        .quotation-table tbody tr{background:#FFFCF8}

        .quotation-table tbody tr:hover{background:#F3F7FA}

        .quotation-id,.customer-name,.service-name,.amount-cell{color:#4B2A24!important}

        .status-pending{background:#F3E8C4;color:#80652D}

        .status-accepted{background:#E2E9D7;color:#596C40}

        .status-rejected{background:#F0DEDD;color:#985B5D}

        .booking-reference{color:#596C40}

        .browse-button{border-radius:999px;background:#4B2A24}

        .browse-button:hover{background:#49677F}

        .page-footer{border-top:1px solid #D8BDAE;color:#56372E}

        @media(max-width:1000px){.topbar{gap:12px;padding-right:3%;padding-left:3%}.center-nav{gap:13px}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}

        @media(max-width:850px){.topbar{display:flex;flex-wrap:wrap;justify-content:space-between;padding:11px 18px}.center-nav{order:3;width:100%;justify-content:center;flex-wrap:wrap;gap:12px 20px;padding:5px 0 3px}.top-actions{margin-left:auto}.quotation-banner.booking-style-hero{grid-template-columns:1fr}.booking-style-hero .hero-photo{min-height:250px}.booking-style-hero .hero-copy{padding:30px}}

        @media(max-width:600px){.page-shell{width:92%;padding-top:29px}.page-intro{align-items:flex-start;flex-direction:column}.quotation-banner.booking-style-hero{border-radius:20px}.booking-style-hero .hero-photo{min-height:210px;border-width:8px}.booking-style-hero .hero-copy{padding:25px 22px}.booking-style-hero h2{font-size:31px}.summary-grid{gap:9px}.summary-card{min-height:100px;padding:11px;gap:9px}.summary-copy strong{font-size:25px}.history-card{padding:14px}}



/* =========================================================
   EASEHOME PROVIDER - QUOTATIONS PAGE REDESIGN
   Keeps existing PHP, database queries and notification flow.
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
    --eh-sage: #AAB58B;
    --eh-blue: #DCE8F0;
    --eh-blue-deep: #49677F;
    --eh-line: #E3D5CC;
}

html, body { min-height: 100%; }
body {
    background:
        radial-gradient(circle at 8% 14%, rgba(231,201,197,.20), transparent 25%),
        var(--eh-cream) !important;
    color: var(--eh-ink) !important;
    font-family: 'Nunito', sans-serif !important;
}

/* Announcement strip remains a single, seamless continuous loop */
.provider-announcement {
    height: 36px !important;
    min-height: 36px !important;
    background: linear-gradient(90deg,#4B2A24 0%,#65483F 54%,#49677F 100%) !important;
}
.provider-announcement-track {
    width: 200% !important;
    animation: easehomeProviderAnnouncement 36s linear infinite !important;
}
.provider-announcement-group { flex: 0 0 50% !important; width: 50% !important; }

/* Navigation */
.topbar {
    min-height: 60px !important;
    padding: 8px 4.5% !important;
    background: rgba(255,252,248,.97) !important;
    border-bottom: 1px solid var(--eh-line) !important;
    backdrop-filter: blur(12px);
}
.nav-brand span { color: var(--eh-burgundy) !important; }
.center-nav a { color: var(--eh-burgundy) !important; }
.center-nav a.active, .center-nav a:hover { color: var(--eh-blue-deep) !important; }
.center-nav a.active::after { background: var(--eh-dusty) !important; }
.top-icon { color: var(--eh-burgundy) !important; }
.top-icon:hover { background: var(--eh-pink) !important; }
.notification-dropdown {
    border: 1px solid var(--eh-line) !important;
    border-radius: 16px !important;
    background: var(--eh-paper) !important;
    box-shadow: 0 16px 38px rgba(75,42,36,.14) !important;
}
.notification-header, .notification-list, .notification-footer { background: var(--eh-paper) !important; }
.notification-item { background: var(--eh-paper) !important; }
.notification-item.unread { background: #F9EFEB !important; }

/* Page heading */
.page-shell {
    width: min(1420px, 93%) !important;
    padding: 34px 0 0 !important;
}
.page-intro {
    align-items: center !important;
    margin-bottom: 22px !important;
    padding: 5px 0 20px !important;
    border-bottom: 1px solid var(--eh-line) !important;
}
.eyebrow {
    color: var(--eh-blue-deep) !important;
    font-size: 9px !important;
    letter-spacing: 1.7px !important;
}
.eyebrow::before { background: #8CA8BC !important; }
.page-title {
    color: var(--eh-burgundy) !important;
    font-size: clamp(34px, 4vw, 48px) !important;
    letter-spacing: -.8px !important;
}
.page-description {
    max-width: 640px !important;
    color: var(--eh-muted) !important;
    font-size: 13px !important;
}
.quotation-total {
    gap: 10px !important;
    padding: 10px 17px !important;
    border: 1.5px solid #A9C7DE !important;
    border-radius: 999px !important;
    background: #F7FBFE !important;
    color: var(--eh-burgundy) !important;
}
.quotation-total strong { font-size: 26px !important; }
.quotation-total span { font-size: 8px !important; }

/* Hero: calm editorial panel, not a large dark block */
.quotation-banner.booking-style-hero {
    grid-template-columns: 1.02fr .98fr !important;
    min-height: 285px !important;
    margin: 22px 0 30px !important;
    padding: 10px !important;
    overflow: hidden !important;
    border: 1px solid #E7D8CE !important;
    border-radius: 25px !important;
    background: linear-gradient(115deg,#FFFCF8 0%,#F4F7F9 100%) !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.07) !important;
}
.booking-style-hero .hero-photo {
    min-height: 263px !important;
    border: 0 !important;
    border-radius: 18px !important;
    background-position: center 55% !important;
}
.booking-style-hero .hero-copy {
    padding: 28px clamp(24px,4vw,54px) !important;
    background: transparent !important;
}
.booking-style-hero .banner-kicker {
    margin-bottom: 12px !important;
    color: var(--eh-blue-deep) !important;
    font-size: 9px !important;
    letter-spacing: 1.5px !important;
}
.booking-style-hero h2 {
    color: var(--eh-burgundy) !important;
    font-size: clamp(27px,3vw,39px) !important;
    line-height: 1.15 !important;
}
.booking-style-hero h2 em { color: var(--eh-blue-deep) !important; }
.booking-style-hero p {
    margin: 12px 0 15px !important;
    color: #79665E !important;
    font-size: 12px !important;
    line-height: 1.8 !important;
}
.hero-note {
    padding: 8px 12px !important;
    border: 1px solid #D8E3EA !important;
    border-radius: 999px !important;
    background: #F2F7FA !important;
    color: var(--eh-blue-deep) !important;
    font-size: 9px !important;
}

/* Overview cards */
.summary-section { margin-top: 28px !important; }
.summary-heading { margin-bottom: 14px !important; }
.summary-heading h2, .history-heading h2 {
    color: var(--eh-burgundy) !important;
    font-size: 24px !important;
}
.summary-heading p, .history-heading p {
    color: var(--eh-muted) !important;
    font-size: 11px !important;
}
.summary-grid {
    grid-template-columns: repeat(4,minmax(0,1fr)) !important;
    gap: 14px !important;
}
.summary-card {
    position: relative !important;
    min-height: 112px !important;
    padding: 17px !important;
    gap: 13px !important;
    overflow: hidden !important;
    border: 1px solid #E7D9D0 !important;
    border-radius: 17px !important;
    background: var(--eh-paper) !important;
    box-shadow: 0 7px 19px rgba(75,42,36,.055) !important;
}
.summary-card::after {
    position: absolute;
    content: "";
    right: -20px;
    bottom: -31px;
    width: 88px;
    height: 88px;
    border: 1px solid rgba(75,42,36,.07);
    border-radius: 50%;
}
.summary-card.total { border-top: 3px solid #A9C7DE !important; }
.summary-card.pending { border-top: 3px solid #D8A7A0 !important; }
.summary-card.accepted { border-top: 3px solid #AAB58B !important; }
.summary-card.rejected { border-top: 3px solid #B9C6D2 !important; }
.summary-icon {
    width: 43px !important;
    height: 43px !important;
    flex: 0 0 43px !important;
    border-radius: 14px !important;
    background: var(--eh-blue) !important;
    color: var(--eh-blue-deep) !important;
    font-size: 18px !important;
}
.summary-card.pending .summary-icon { background: #F6E7E3 !important; color: #A96F68 !important; }
.summary-card.accepted .summary-icon { background: #E9EEDC !important; color: #718052 !important; }
.summary-card.rejected .summary-icon { background: #EDF1F5 !important; color: #647D91 !important; }
.summary-copy span {
    color: var(--eh-muted) !important;
    font-size: 8px !important;
    letter-spacing: .7px !important;
}
.summary-copy strong {
    color: var(--eh-burgundy) !important;
    font-size: 31px !important;
}

/* Quotation history */
.history-card {
    margin-top: 29px !important;
    padding: clamp(17px,2.3vw,27px) !important;
    border: 1px solid #E4D5CB !important;
    border-radius: 22px !important;
    background: linear-gradient(145deg,#FFFCF8 0%,#F8FAFB 100%) !important;
    box-shadow: 0 10px 26px rgba(75,42,36,.065) !important;
}
.history-heading {
    align-items: center !important;
    margin-bottom: 19px !important;
}
.history-heading h2 { margin-top: 3px !important; font-size: 25px !important; }
.history-note {
    padding: 9px 13px !important;
    border: 1px solid #D8E3EA !important;
    border-radius: 999px !important;
    background: #F2F7FA !important;
    color: var(--eh-blue-deep) !important;
    font-size: 8px !important;
}
.table-responsive {
    overflow-x: auto !important;
    border: 1px solid #E9DED6 !important;
    border-radius: 13px !important;
    background: #FFFCF8 !important;
}
.quotation-table {
    min-width: 900px !important;
    font-size: 11px !important;
}
.quotation-table thead th {
    padding: 15px 13px !important;
    border-bottom: 1px solid #E4D6CC !important;
    background: #EEF3F7 !important;
    color: var(--eh-burgundy) !important;
    font-size: 8px !important;
    letter-spacing: .8px !important;
}
.quotation-table tbody td {
    padding: 16px 13px !important;
    border-color: #F0E7E0 !important;
    color: #70594F !important;
    font-size: 10px !important;
}
.quotation-table tbody tr { background: #FFFCF8 !important; }
.quotation-table tbody tr:nth-child(even) { background: #FBF8F4 !important; }
.quotation-table tbody tr:hover { background: #F1F6F9 !important; }
.quotation-id {
    display: inline-block !important;
    padding: 6px 8px !important;
    border-radius: 7px !important;
    background: #F6EAE5 !important;
    color: var(--eh-burgundy) !important;
}
.customer-name, .service-name {
    color: var(--eh-burgundy) !important;
    font-size: 11px !important;
    font-weight: 900 !important;
}
.location-cell { min-width: 145px !important; }
.location-cell i, .date-cell i { color: var(--eh-blue-deep) !important; }
.date-cell { min-width: 115px !important; white-space: nowrap !important; }
.amount-cell {
    color: var(--eh-burgundy) !important;
    font-size: 11px !important;
    font-weight: 900 !important;
}
.status-pill {
    padding: 7px 11px !important;
    font-size: 8px !important;
}
.status-pending { background: #F5EACB !important; color: #80652D !important; }
.status-accepted { background: #E5ECD9 !important; color: #596C40 !important; }
.status-rejected { background: #F3E2DF !important; color: #985B5D !important; }
.status-other { background: #E9EEF2 !important; color: #60788B !important; }
.booking-reference { color: #65794C !important; }
.booking-waiting, .booking-none { color: var(--eh-muted) !important; }

/* Empty state */
.empty-state {
    padding: 48px 20px !important;
    border: 1px dashed #DCCBC0 !important;
    border-radius: 16px !important;
    background: #FBF8F4 !important;
}
.empty-icon {
    width: 66px !important;
    height: 66px !important;
    background: #E5EEF4 !important;
    color: var(--eh-blue-deep) !important;
}
.empty-state h3 {
    color: var(--eh-burgundy) !important;
    font-size: 24px !important;
}
.empty-state p { color: var(--eh-muted) !important; font-size: 11px !important; }
.browse-button {
    padding: 11px 17px !important;
    border-radius: 999px !important;
    background: var(--eh-burgundy) !important;
}
.browse-button:hover { background: var(--eh-blue-deep) !important; }
.page-footer {
    margin-top: 34px !important;
    padding: 18px 0 24px !important;
    border-color: #E1D3C9 !important;
    color: var(--eh-muted) !important;
}

/* Responsive */
@media (max-width: 900px) {
    .quotation-banner.booking-style-hero { min-height: 250px !important; }
    .booking-style-hero .hero-photo { min-height: 230px !important; }
    .summary-grid { grid-template-columns: repeat(2,minmax(0,1fr)) !important; }
}
@media (max-width: 700px) {
    .page-shell { width: 92% !important; padding-top: 25px !important; }
    .page-intro { align-items: flex-start !important; flex-direction: column !important; gap: 14px !important; }
    .quotation-banner.booking-style-hero {
        grid-template-columns: 1fr !important;
        margin-top: 18px !important;
        border-radius: 20px !important;
    }
    .booking-style-hero .hero-photo { min-height: 205px !important; }
    .booking-style-hero .hero-copy { padding: 23px 20px !important; }
    .history-heading { align-items: flex-start !important; flex-direction: column !important; }
    .history-card { padding: 15px !important; border-radius: 17px !important; }
}
@media (max-width: 420px) {
    .summary-grid { grid-template-columns: 1fr 1fr !important; gap: 9px !important; }
    .summary-card { min-height: 94px !important; padding: 11px !important; gap: 8px !important; }
    .summary-icon { width: 34px !important; height: 34px !important; flex-basis: 34px !important; }
    .summary-copy strong { font-size: 25px !important; }
    .summary-copy span { font-size: 7px !important; }
}



/* =========================================================
   SECOND DESIGN PASS: stronger editorial dashboard layout
   ========================================================= */

/* Give the page a more intentional, spacious composition */
.page-shell {
    width: min(1460px, 94%) !important;
    padding-top: 38px !important;
}
.page-intro {
    position: relative !important;
    padding: 9px 0 24px 20px !important;
    border-bottom: 1px solid #DDCFC5 !important;
}
.page-intro::before {
    content: "";
    position: absolute;
    left: 0;
    top: 10px;
    bottom: 25px;
    width: 4px;
    border-radius: 8px;
    background: linear-gradient(180deg,#AAB58B,#A9C7DE);
}
.page-title {
    font-size: clamp(38px,4.2vw,53px) !important;
    letter-spacing: -1.3px !important;
}
.page-description {
    max-width: 680px !important;
    font-size: 13px !important;
}

/* Feature panel with a more deliberate image-to-copy balance */
.quotation-banner.booking-style-hero {
    grid-template-columns: 1.08fr .92fr !important;
    min-height: 310px !important;
    padding: 9px !important;
    border-radius: 28px !important;
    background: linear-gradient(120deg,#FFFCF8 0%,#F1F6F9 100%) !important;
    box-shadow: 0 15px 35px rgba(75,42,36,.075) !important;
}
.booking-style-hero .hero-photo {
    min-height: 290px !important;
    border-radius: 21px !important;
    background-position: center !important;
}
.booking-style-hero .hero-copy {
    position: relative;
    padding: 35px clamp(26px,4vw,58px) !important;
}
.booking-style-hero .hero-copy::after {
    content: "“";
    position: absolute;
    right: 28px;
    bottom: -42px;
    color: rgba(169,199,222,.24);
    font-family: Georgia,serif;
    font-size: 180px;
    line-height: 1;
    pointer-events: none;
}
.booking-style-hero .banner-kicker {
    display: inline-flex !important;
    align-items: center;
    gap: 9px;
}
.booking-style-hero .banner-kicker::before {
    content: "";
    width: 24px;
    height: 2px;
    background: #8EA9BD;
}
.booking-style-hero h2 {
    max-width: 480px;
    font-size: clamp(31px,3.4vw,44px) !important;
}
.booking-style-hero p {
    max-width: 440px !important;
    font-size: 13px !important;
}

/* Summary section becomes a unified dashboard band */
.summary-section {
    margin-top: 34px !important;
}
.summary-heading {
    margin-bottom: 17px !important;
}
.summary-heading h2 {
    font-size: 27px !important;
}
.summary-grid {
    gap: 13px !important;
}
.summary-card {
    min-height: 126px !important;
    padding: 20px !important;
    border-radius: 19px !important;
    box-shadow: 0 8px 20px rgba(75,42,36,.055) !important;
}
.summary-card::after {
    right: -12px;
    bottom: -39px;
    width: 112px;
    height: 112px;
}
.summary-icon {
    width: 48px !important;
    height: 48px !important;
    flex-basis: 48px !important;
    border-radius: 16px !important;
    font-size: 20px !important;
}
.summary-copy span {
    font-size: 8px !important;
    letter-spacing: 1px !important;
}
.summary-copy strong {
    font-size: 36px !important;
}

/* Quotation history is presented as individual record cards.
   The original table data and PHP loop remain unchanged. */
.history-card {
    margin-top: 36px !important;
    padding: clamp(18px,2.5vw,31px) !important;
    border-radius: 25px !important;
}
.history-heading {
    margin-bottom: 22px !important;
}
.history-heading h2 {
    font-size: 28px !important;
}
.history-heading .eyebrow {
    margin-bottom: 7px !important;
}
.table-responsive {
    overflow: visible !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: transparent !important;
}
.quotation-table {
    display: block !important;
    min-width: 0 !important;
    width: 100% !important;
    border-collapse: separate !important;
    border-spacing: 0 11px !important;
}
.quotation-table thead {
    display: block !important;
}
.quotation-table thead tr {
    display: grid !important;
    grid-template-columns: .78fr 1.05fr 1.15fr 1.25fr 1.05fr .9fr .85fr .9fr !important;
    gap: 8px !important;
    align-items: center !important;
    padding: 0 15px 5px !important;
}
.quotation-table thead th {
    display: block !important;
    padding: 8px 5px !important;
    border: 0 !important;
    background: transparent !important;
    color: #8A766C !important;
    font-size: 8px !important;
    letter-spacing: .8px !important;
    white-space: nowrap !important;
}
.quotation-table tbody {
    display: grid !important;
    gap: 11px !important;
}
.quotation-table tbody tr {
    display: grid !important;
    grid-template-columns: .78fr 1.05fr 1.15fr 1.25fr 1.05fr .9fr .85fr .9fr !important;
    gap: 8px !important;
    align-items: center !important;
    min-height: 91px !important;
    padding: 13px 15px !important;
    border: 1px solid #E7D9D0 !important;
    border-left: 4px solid #A9C7DE !important;
    border-radius: 16px !important;
    background: #FFFCF8 !important;
    box-shadow: 0 6px 17px rgba(75,42,36,.045) !important;
    transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease !important;
}
.quotation-table tbody tr:hover {
    transform: translateY(-2px);
    border-color: #C9D9E4 !important;
    background: #FFFFFF !important;
    box-shadow: 0 11px 23px rgba(75,42,36,.075) !important;
}
.quotation-table tbody td {
    display: block !important;
    min-width: 0 !important;
    padding: 8px 5px !important;
    border: 0 !important;
    overflow-wrap: anywhere !important;
    font-size: 10px !important;
    line-height: 1.5 !important;
}
.quotation-table tbody td::before {
    display: none;
}
.quotation-id {
    font-size: 10px !important;
}
.customer-name, .service-name {
    display: inline-block;
    font-size: 11px !important;
    line-height: 1.45 !important;
}
.location-cell {
    min-width: 0 !important;
    color: #5E7180 !important;
    font-weight: 700 !important;
}
.date-cell {
    min-width: 0 !important;
    color: #5E7180 !important;
    font-weight: 700 !important;
    white-space: normal !important;
}
.amount-cell {
    font-size: 12px !important;
}
.status-pill {
    font-size: 8px !important;
    padding: 7px 10px !important;
}
.booking-reference {
    padding: 6px 8px;
    border-radius: 8px;
    background: #EDF2E7;
}
.history-note {
    padding: 10px 15px !important;
}

/* Clearer empty-state treatment */
.empty-state {
    padding: 58px 20px !important;
    border: 1px dashed #D8C7BB !important;
    border-radius: 19px !important;
    background:
        radial-gradient(circle at 50% 0%,rgba(220,232,240,.55),transparent 48%),
        #FBF8F4 !important;
}
.empty-icon {
    width: 72px !important;
    height: 72px !important;
    margin-bottom: 17px !important;
    border-radius: 22px !important;
    transform: rotate(-5deg);
}

/* Tablet and mobile: turn each record into a readable compact card */
@media (max-width: 1100px) {
    .quotation-table thead tr {
        grid-template-columns: .8fr 1fr 1.1fr 1.2fr .9fr .8fr .8fr .8fr !important;
    }
    .quotation-table tbody tr {
        grid-template-columns: .8fr 1fr 1.1fr 1.2fr .9fr .8fr .8fr .8fr !important;
    }
}
@media (max-width: 820px) {
    .quotation-table thead { display: none !important; }
    .quotation-table tbody tr {
        grid-template-columns: repeat(2,minmax(0,1fr)) !important;
        gap: 7px 13px !important;
        padding: 15px !important;
        min-height: 0 !important;
    }
    .quotation-table tbody td {
        padding: 7px 4px !important;
    }
    .quotation-table tbody td::before {
        display: block !important;
        margin-bottom: 4px;
        color: #8A766C;
        font-size: 7px;
        font-weight: 900;
        letter-spacing: .8px;
        text-transform: uppercase;
    }
    .quotation-table tbody td:nth-child(1)::before { content: "Quotation ID"; }
    .quotation-table tbody td:nth-child(2)::before { content: "Customer"; }
    .quotation-table tbody td:nth-child(3)::before { content: "Service"; }
    .quotation-table tbody td:nth-child(4)::before { content: "Location"; }
    .quotation-table tbody td:nth-child(5)::before { content: "Preferred date"; }
    .quotation-table tbody td:nth-child(6)::before { content: "Amount"; }
    .quotation-table tbody td:nth-child(7)::before { content: "Status"; }
    .quotation-table tbody td:nth-child(8)::before { content: "Booking"; }
}
@media (max-width: 700px) {
    .page-shell { width: 92% !important; padding-top: 24px !important; }
    .page-intro { padding-left: 15px !important; }
    .page-title { font-size: 36px !important; }
    .quotation-banner.booking-style-hero {
        grid-template-columns: 1fr !important;
        padding: 8px !important;
    }
    .booking-style-hero .hero-photo { min-height: 215px !important; }
    .booking-style-hero .hero-copy { padding: 24px 20px !important; }
    .summary-grid { grid-template-columns: repeat(2,minmax(0,1fr)) !important; }
    .summary-card { min-height: 105px !important; padding: 13px !important; }
    .summary-icon { width: 38px !important; height: 38px !important; flex-basis: 38px !important; }
    .summary-copy strong { font-size: 29px !important; }
    .history-card { padding: 15px !important; }
    .history-heading h2 { font-size: 24px !important; }
}
@media (max-width: 390px) {
    .quotation-table tbody tr { grid-template-columns: 1fr 1fr !important; }
    .summary-card { gap: 8px !important; }
    .summary-icon { width: 33px !important; height: 33px !important; flex-basis: 33px !important; }
    .summary-copy span { font-size: 6px !important; }
    .summary-copy strong { font-size: 25px !important; }
}



/* =========================================================
   NO-PHOTO HERO: EDITORIAL QUOTATION DASHBOARD
   Replaces the photographic banner with a typographic layout.
   ========================================================= */

.quotation-dashboard-hero {
    position: relative !important;
    display: grid !important;
    grid-template-columns: minmax(0, 1.25fr) minmax(280px, .75fr) !important;
    align-items: stretch !important;
    gap: clamp(24px, 4vw, 58px) !important;
    min-height: 290px !important;
    margin: 24px 0 32px !important;
    padding: clamp(28px, 4vw, 52px) !important;
    overflow: hidden !important;
    border: 1px solid #E2D5C8 !important;
    border-radius: 27px !important;
    background:
        radial-gradient(circle at 92% 12%, rgba(200,217,232,.62), transparent 17rem),
        linear-gradient(120deg, #FFFCF8 0%, #F4EEE7 58%, #EEF3F5 100%) !important;
    box-shadow: 0 14px 34px rgba(75,42,36,.075) !important;
}

.quotation-dashboard-hero::before {
    content: "";
    position: absolute;
    width: 310px;
    height: 310px;
    right: 24%;
    bottom: -245px;
    border: 1px solid rgba(75,42,36,.10);
    border-radius: 50%;
    pointer-events: none;
}

.quotation-hero-copy {
    position: relative;
    z-index: 1;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
}

.quotation-dashboard-hero .banner-kicker {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    margin-bottom: 15px;
    color: #49677F !important;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.8px;
}

.quotation-dashboard-hero .banner-kicker::before {
    content: "";
    width: 25px;
    height: 2px;
    border-radius: 2px;
    background: #A96F68;
}

.quotation-dashboard-hero h2 {
    margin: 0;
    color: #4B2A24 !important;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(32px, 3.6vw, 47px) !important;
    font-weight: 700;
    line-height: 1.12;
    letter-spacing: -.6px;
}

.quotation-dashboard-hero h2 em {
    color: #7F8C5D !important;
    font-weight: 500;
}

.quotation-dashboard-hero p {
    max-width: 590px;
    margin: 16px 0 19px;
    color: #79665E !important;
    font-size: 12px;
    line-height: 1.85;
}

.quotation-hero-footer {
    display: flex;
    flex-wrap: wrap;
    gap: 9px 18px;
}

.quotation-hero-footer span {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: #49677F;
    font-size: 9px;
    font-weight: 900;
}

.quotation-hero-footer i {
    color: #8E986C;
    font-size: 13px;
}

.quotation-hero-aside {
    position: relative;
    z-index: 1;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-width: 0;
    padding: 22px 23px 18px;
    border: 1px solid rgba(255,255,255,.88);
    border-radius: 20px;
    background: rgba(255,252,248,.78);
    box-shadow: 0 8px 22px rgba(75,42,36,.055);
    backdrop-filter: blur(8px);
}

.hero-aside-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.hero-aside-label {
    color: #88756E;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.4px;
}

.hero-aside-top i {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 37px;
    height: 37px;
    border-radius: 12px;
    background: #E3EAF0;
    color: #49677F;
    font-size: 17px;
}

.hero-main-number {
    margin: 14px 0 18px;
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(42px, 5vw, 58px);
    font-weight: 700;
    line-height: 1;
}

.hero-main-number span {
    display: block;
    margin-top: 7px;
    color: #88756E;
    font-family: 'Nunito', sans-serif;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .4px;
}

.hero-mini-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
    padding-top: 13px;
    border-top: 1px solid #E9DED5;
}

.hero-mini-stats div {
    display: flex;
    flex-direction: column;
    gap: 3px;
}

.hero-mini-stats strong {
    color: #4B2A24;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 20px;
    line-height: 1;
}

.hero-mini-stats span {
    color: #88756E;
    font-size: 8px;
    font-weight: 800;
}

.hero-aside-caption {
    margin-top: 13px;
    color: #8E986C;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: .45px;
}

@media (max-width: 850px) {
    .quotation-dashboard-hero {
        grid-template-columns: 1fr !important;
        gap: 22px !important;
    }

    .quotation-hero-aside {
        min-height: 190px;
    }
}

@media (max-width: 600px) {
    .quotation-dashboard-hero {
        margin: 18px 0 25px !important;
        padding: 24px 19px !important;
        border-radius: 20px !important;
    }

    .quotation-dashboard-hero h2 {
        font-size: 32px !important;
    }

    .quotation-dashboard-hero p {
        font-size: 11px;
    }

    .quotation-hero-aside {
        padding: 17px;
    }
}



/* =========================================================
   QUOTATION HISTORY: REFINED RECORD STRIPS
   Clearer hierarchy for customer, service, amount and status.
   ========================================================= */
.history-card{
    padding: clamp(20px,2.5vw,34px) !important;
    border:1px solid #E4D7CE !important;
    border-radius:24px !important;
    background:linear-gradient(145deg,#FFFCF8 0%,#F7F9FA 100%) !important;
    box-shadow:0 12px 30px rgba(75,42,36,.065) !important;
}
.history-heading{
    display:flex !important;
    align-items:center !important;
    justify-content:space-between !important;
    gap:18px !important;
    margin-bottom:22px !important;
}
.history-heading h2{
    margin:2px 0 0 !important;
    color:#4B2A24 !important;
    font-family:'Playfair Display',Georgia,serif !important;
    font-size:clamp(25px,2.5vw,31px) !important;
    font-weight:700 !important;
}
.history-heading p{
    margin:6px 0 0 !important;
    color:#88756E !important;
    font-size:12px !important;
}
.history-note{
    display:inline-flex !important;
    align-items:center !important;
    gap:7px !important;
    padding:10px 15px !important;
    border:1px solid #D5E2EA !important;
    border-radius:999px !important;
    background:#F1F6F9 !important;
    color:#49677F !important;
    font-size:9px !important;
    font-weight:900 !important;
    letter-spacing:.7px !important;
}
.table-responsive{
    overflow-x:auto !important;
    border:0 !important;
    border-radius:0 !important;
    background:transparent !important;
}
.quotation-table{
    display:block !important;
    width:100% !important;
    min-width:1050px !important;
    margin:0 !important;
    border-collapse:separate !important;
    border-spacing:0 12px !important;
}
.quotation-table thead,
.quotation-table tbody{display:block !important;width:100% !important}
.quotation-table thead tr,
.quotation-table tbody tr{
    display:grid !important;
    grid-template-columns:.72fr 1.05fr 1.35fr 1.35fr 1.08fr .92fr .9fr .9fr !important;
    align-items:center !important;
    gap:9px !important;
}
.quotation-table thead tr{padding:0 17px 2px !important}
.quotation-table thead th{
    display:block !important;
    padding:8px 5px !important;
    border:0 !important;
    background:transparent !important;
    color:#8A766C !important;
    font-size:8px !important;
    font-weight:1000 !important;
    letter-spacing:.9px !important;
    white-space:nowrap !important;
}
.quotation-table tbody{
    display:grid !important;
    gap:0 !important;
}
.quotation-table tbody tr{
    min-height:88px !important;
    padding:12px 17px !important;
    border:1px solid #E6D8CE !important;
    border-left:4px solid #A9C7DE !important;
    border-radius:17px !important;
    background:#FFFCF8 !important;
    box-shadow:0 5px 16px rgba(75,42,36,.045) !important;
    transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease !important;
}
.quotation-table tbody tr:hover{
    transform:translateY(-2px) !important;
    border-color:#C8D9E8 !important;
    background:#FFFFFF !important;
    box-shadow:0 10px 22px rgba(75,42,36,.08) !important;
}
.quotation-table tbody td{
    display:block !important;
    min-width:0 !important;
    padding:9px 5px !important;
    border:0 !important;
    background:transparent !important;
    color:#70594F !important;
    font-size:11px !important;
    line-height:1.45 !important;
    overflow-wrap:anywhere !important;
}
.quotation-table tbody td:not(:last-child){
    border-right:1px solid #F0E7E0 !important;
}
.quotation-table tbody td::before{display:none !important}
.quotation-id{
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    min-width:42px !important;
    padding:8px 10px !important;
    border:1px solid #EAD8D0 !important;
    border-radius:9px !important;
    background:#F7EAE5 !important;
    color:#4B2A24 !important;
    font-size:12px !important;
    font-weight:1000 !important;
}
.customer-name,.service-name{
    display:inline-block !important;
    color:#4B2A24 !important;
    font-size:12px !important;
    font-weight:1000 !important;
    line-height:1.4 !important;
}
.location-cell{
    color:#49677F !important;
    font-size:10px !important;
    font-weight:800 !important;
}
.location-cell i,.date-cell i{
    margin-right:5px !important;
    color:#7897AE !important;
}
.date-cell{
    color:#49677F !important;
    font-size:10px !important;
    font-weight:900 !important;
    white-space:nowrap !important;
}
.amount-cell{
    color:#4B2A24 !important;
    font-size:13px !important;
    font-weight:1000 !important;
    white-space:nowrap !important;
}
.status-pill{
    padding:8px 11px !important;
    font-size:9px !important;
    font-weight:1000 !important;
}
.booking-reference{
    display:inline-flex !important;
    align-items:center !important;
    gap:5px !important;
    padding:7px 9px !important;
    border-radius:9px !important;
    background:#EDF2E7 !important;
    color:#596C40 !important;
    font-size:10px !important;
    font-weight:1000 !important;
}
.booking-none,.booking-waiting{
    display:inline-block !important;
    color:#88756E !important;
    font-size:10px !important;
    font-weight:700 !important;
}
@media(max-width:1100px){
    .quotation-table{min-width:980px !important}
    .quotation-table thead tr,.quotation-table tbody tr{
        grid-template-columns:.7fr .95fr 1.2fr 1.2fr 1fr .85fr .85fr .85fr !important;
    }
}
@media(max-width:820px){
    .quotation-table{min-width:0 !important}
    .quotation-table thead{display:none !important}
    .quotation-table tbody tr{
        grid-template-columns:repeat(2,minmax(0,1fr)) !important;
        gap:8px 14px !important;
        min-height:0 !important;
        padding:15px !important;
    }
    .quotation-table tbody td{
        padding:8px 5px !important;
        border-right:0 !important;
        border-bottom:1px solid #F0E7E0 !important;
    }
    .quotation-table tbody td::before{
        display:block !important;
        margin-bottom:5px !important;
        color:#8A766C !important;
        font-size:8px !important;
        font-weight:1000 !important;
        letter-spacing:.8px !important;
        text-transform:uppercase !important;
    }
    .quotation-table tbody td:nth-child(1)::before{content:"Quotation ID"}
    .quotation-table tbody td:nth-child(2)::before{content:"Customer"}
    .quotation-table tbody td:nth-child(3)::before{content:"Service"}
    .quotation-table tbody td:nth-child(4)::before{content:"Location"}
    .quotation-table tbody td:nth-child(5)::before{content:"Preferred date"}
    .quotation-table tbody td:nth-child(6)::before{content:"Amount"}
    .quotation-table tbody td:nth-child(7)::before{content:"Status"}
    .quotation-table tbody td:nth-child(8)::before{content:"Booking"}
    .history-heading{align-items:flex-start !important;flex-direction:column !important}
}
@media(max-width:420px){
    .quotation-table tbody tr{grid-template-columns:1fr 1fr !important}
    .history-card{padding:15px !important}
}



/* =========================================================
   QUOTATION HISTORY - ALTERNATIVE LAYOUT (THREE-ZONE CARDS)
   ========================================================= */
.history-card{
    padding:clamp(20px,2.8vw,36px)!important;
    border:1px solid #E3D4C9!important;
    border-radius:26px!important;
    background:#FFFCF8!important;
    box-shadow:0 14px 34px rgba(75,42,36,.07)!important;
}
.history-heading{margin-bottom:24px!important;align-items:flex-end!important}
.history-heading h2{font-size:clamp(26px,2.8vw,34px)!important;font-weight:700!important}
.history-heading p{font-size:12px!important}
.history-note{background:#EEF4F7!important;border:1px solid #D7E4EC!important;color:#49677F!important;padding:10px 15px!important;border-radius:999px!important}
.table-responsive{overflow:visible!important;border:0!important;background:transparent!important}
.quotation-table{display:block!important;width:100%!important;min-width:0!important;margin:0!important;border-collapse:separate!important;border-spacing:0 13px!important}
.quotation-table thead{display:none!important}
.quotation-table tbody{display:grid!important;gap:13px!important;width:100%!important}
.quotation-table tbody tr{
    display:grid!important;
    grid-template-columns:minmax(0,1.12fr) minmax(0,1fr) minmax(190px,.82fr)!important;
    grid-template-rows:repeat(3,minmax(27px,auto))!important;
    grid-template-areas:"id location amount" "customer date status" "service date booking";
    align-items:center!important;
    gap:5px 22px!important;
    min-height:142px!important;
    padding:20px 24px!important;
    border:1px solid #E7DAD1!important;
    border-radius:19px!important;
    border-left:5px solid #9DB9CC!important;
    background:linear-gradient(105deg,#FFFCF8 0%,#FFFCF8 68%,#F2F6F8 100%)!important;
    box-shadow:0 6px 18px rgba(75,42,36,.045)!important;
    transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease!important;
}
.quotation-table tbody tr:hover{transform:translateY(-3px)!important;border-color:#C7D8E3!important;box-shadow:0 13px 25px rgba(75,42,36,.09)!important}
.quotation-table tbody td{
    display:block!important;min-width:0!important;padding:3px 0!important;border:0!important;background:transparent!important;
    color:#70594F!important;font-size:11px!important;line-height:1.45!important;overflow-wrap:anywhere!important;
}
.quotation-table tbody td::before{display:block!important;margin-bottom:4px!important;color:#9A877D!important;font-size:7px!important;font-weight:1000!important;letter-spacing:1px!important;text-transform:uppercase!important}
.quotation-table tbody td:nth-child(1){grid-area:id}
.quotation-table tbody td:nth-child(1)::before{content:"OFFER REFERENCE"}
.quotation-table tbody td:nth-child(2){grid-area:customer}
.quotation-table tbody td:nth-child(2)::before{content:"CUSTOMER"}
.quotation-table tbody td:nth-child(3){grid-area:service}
.quotation-table tbody td:nth-child(3)::before{content:"SERVICE TYPE"}
.quotation-table tbody td:nth-child(4){grid-area:location}
.quotation-table tbody td:nth-child(4)::before{content:"SERVICE LOCATION"}
.quotation-table tbody td:nth-child(5){grid-area:date}
.quotation-table tbody td:nth-child(5)::before{content:"PREFERRED DATE"}
.quotation-table tbody td:nth-child(6){grid-area:amount}
.quotation-table tbody td:nth-child(6)::before{content:"QUOTATION AMOUNT"}
.quotation-table tbody td:nth-child(7){grid-area:status}
.quotation-table tbody td:nth-child(7)::before{content:"CUSTOMER RESPONSE"}
.quotation-table tbody td:nth-child(8){grid-area:booking}
.quotation-table tbody td:nth-child(8)::before{content:"BOOKING REFERENCE"}
.quotation-id{display:inline-flex!important;padding:7px 11px!important;border-radius:8px!important;background:#F4E8E2!important;color:#4B2A24!important;font-size:12px!important;font-weight:1000!important}
.customer-name,.service-name{color:#4B2A24!important;font-size:13px!important;font-weight:1000!important;line-height:1.35!important}
.location-cell,.date-cell{color:#49677F!important;font-size:11px!important;font-weight:800!important;white-space:normal!important}
.location-cell i,.date-cell i{color:#7897AE!important;margin-right:6px!important}
.amount-cell{color:#4B2A24!important;font-family:'Playfair Display',Georgia,serif!important;font-size:20px!important;font-weight:700!important;white-space:nowrap!important}
.status-pill{padding:8px 12px!important;font-size:9px!important;font-weight:1000!important}
.booking-reference{display:inline-flex!important;padding:7px 10px!important;border-radius:9px!important;background:#EAF0E4!important;color:#596C40!important;font-size:10px!important;font-weight:1000!important}
.booking-none,.booking-waiting{font-size:10px!important;color:#88756E!important;font-weight:700!important}
@media(max-width:1000px){
 .quotation-table tbody tr{grid-template-columns:minmax(0,1fr) minmax(0,1fr)!important;grid-template-rows:auto!important;grid-template-areas:"id amount" "customer status" "service booking" "location date"!important;gap:13px 22px!important;padding:18px!important}
}
@media(max-width:600px){
 .history-card{padding:16px!important;border-radius:19px!important}
 .history-heading{align-items:flex-start!important;flex-direction:column!important;gap:12px!important}
 .quotation-table tbody tr{grid-template-columns:1fr 1fr!important;gap:12px 14px!important;padding:16px!important;border-radius:15px!important}
 .quotation-table tbody td{font-size:10px!important}
 .customer-name,.service-name{font-size:11px!important}
 .amount-cell{font-size:17px!important}
}
@media(max-width:380px){.quotation-table tbody tr{grid-template-columns:1fr!important;grid-template-areas:"id" "customer" "service" "location" "date" "amount" "status" "booking"!important}}



/* =========================================================
   HERO STAT PANEL: CLEANER, BETTER-BALANCED HIERARCHY
   ========================================================= */
.quotation-hero-aside {
    display: grid !important;
    grid-template-rows: auto auto auto auto !important;
    align-content: start !important;
    justify-content: stretch !important;
    gap: 0 !important;
    min-height: 0 !important;
    padding: 22px 24px 19px !important;
    border: 1px solid #E5DCD4 !important;
    border-radius: 20px !important;
    background: rgba(255,252,248,.92) !important;
    box-shadow: 0 8px 22px rgba(75,42,36,.045) !important;
    backdrop-filter: none !important;
}
.hero-aside-top {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 12px !important;
    margin-bottom: 17px !important;
}
.hero-aside-label {
    color: #88756E !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: 1.25px !important;
}
.hero-aside-top i {
    width: 34px !important;
    height: 34px !important;
    border-radius: 11px !important;
    background: #E8EFF4 !important;
    color: #49677F !important;
    font-size: 15px !important;
}
.hero-main-number {
    display: flex !important;
    align-items: baseline !important;
    flex-wrap: wrap !important;
    column-gap: 11px !important;
    row-gap: 2px !important;
    margin: 0 0 16px !important;
    color: #4B2A24 !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: clamp(38px, 4vw, 48px) !important;
    font-weight: 700 !important;
    line-height: .98 !important;
}
.hero-main-number span {
    display: inline-block !important;
    margin: 0 !important;
    color: #88756E !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 800 !important;
    letter-spacing: 0 !important;
    line-height: 1.4 !important;
}
.hero-mini-stats {
    display: grid !important;
    grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
    gap: 0 !important;
    padding: 13px 0 0 !important;
    border-top: 1px solid #E9DED5 !important;
}
.hero-mini-stats div {
    display: flex !important;
    flex-direction: column !important;
    align-items: flex-start !important;
    gap: 4px !important;
    min-width: 0 !important;
    padding: 0 10px !important;
    border-right: 1px solid #EEE5DE !important;
}
.hero-mini-stats div:first-child { padding-left: 0 !important; }
.hero-mini-stats div:last-child {
    padding-right: 0 !important;
    border-right: 0 !important;
}
.hero-mini-stats strong {
    color: #4B2A24 !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: 21px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
.hero-mini-stats span {
    color: #88756E !important;
    font-size: 9px !important;
    font-weight: 800 !important;
    line-height: 1.3 !important;
}
.hero-aside-caption {
    display: inline-flex !important;
    align-items: center !important;
    gap: 6px !important;
    width: fit-content !important;
    margin-top: 14px !important;
    padding: 6px 9px !important;
    border-radius: 7px !important;
    background: #F0F3E9 !important;
    color: #718052 !important;
    font-size: 8px !important;
    font-weight: 900 !important;
    letter-spacing: .25px !important;
}
@media (max-width: 850px) {
    .quotation-hero-aside {
        min-height: 0 !important;
        padding: 20px !important;
    }
}
@media (max-width: 600px) {
    .quotation-hero-aside { padding: 17px !important; }
    .hero-main-number { font-size: 42px !important; }
    .hero-mini-stats div { padding: 0 8px !important; }
}



/* =========================================================
   SPRING EDITORIAL QUOTATIONS
   Inspired by a soft boutique / seasonal collection layout.
   ========================================================= */
body {
    background: #F7F1E2 !important;
    color: #51483D !important;
}
.spring-quotation-page {
    width: min(1320px, 92%) !important;
    padding-top: 25px !important;
}
.spring-hero {
    position: relative;
    display: grid;
    grid-template-columns: 1.1fr .9fr;
    align-items: center;
    min-height: 300px;
    padding: 38px clamp(28px, 6vw, 82px);
    overflow: hidden;
    border: 1px solid #E6DDC8;
    background: #FFFAF0;
    box-shadow: 0 8px 22px rgba(85,72,49,.045);
}
.spring-hero::before,
.spring-hero::after {
    position: absolute;
    content: "";
    pointer-events: none;
}
.spring-hero::before {
    inset: 12px;
    border: 1px solid rgba(142,151,111,.24);
}
.spring-hero::after {
    left: 0;
    right: 0;
    bottom: 18px;
    height: 7px;
    border-top: 1px solid #C8D6C8;
    border-bottom: 1px solid #C8D6C8;
    background: repeating-linear-gradient(90deg,transparent 0 18px,rgba(142,151,111,.12) 18px 20px);
}
.spring-hero-content {
    position: relative;
    z-index: 2;
    max-width: 570px;
    text-align: center;
    justify-self: center;
}
.spring-kicker {
    display: inline-block;
    margin-bottom: 17px;
    color: #8A9270;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.8px;
}
.spring-hero h1 {
    margin: 0;
    color: #77845F;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(35px,4.2vw,53px);
    font-weight: 500;
    line-height: 1.08;
}
.spring-hero h1 em {
    color: #A77C72;
    font-weight: 500;
}
.spring-hero p {
    max-width: 440px;
    margin: 16px auto 17px;
    color: #84796C;
    font-size: 12px;
    line-height: 1.8;
}
.spring-hero-count {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 14px;
    border: 1px solid #D9E1D4;
    border-radius: 999px;
    background: #F2F5EB;
    color: #71805C;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .3px;
}
.spring-create-quotation-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    margin: 16px auto 0;
    padding: 12px 20px;
    border: 1px solid #4B2A24;
    border-radius: 999px;
    background: #4B2A24;
    color: #FFF8E9;
    font-size: 11px;
    font-weight: 900;
    letter-spacing: .35px;
    text-decoration: none;
    box-shadow: 0 7px 16px rgba(75,42,36,.14);
    transition: transform .2s ease, background .2s ease, box-shadow .2s ease;
}
.spring-create-quotation-link:hover {
    color: #FFF8E9;
    background: #65483F;
    border-color: #65483F;
    transform: translateY(-2px);
    box-shadow: 0 10px 20px rgba(75,42,36,.18);
}
.spring-create-quotation-link i { font-size: 13px; }


.spring-hero-art {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 235px;
}
.art-circle {
    position: absolute;
    width: 220px;
    height: 220px;
    border: 1px solid #D7E0D2;
    border-radius: 50%;
    background: radial-gradient(circle, #F4F2E4 0 48%, transparent 49%);
}
.art-paper {
    position: relative;
    z-index: 2;
    display: flex;
    flex-direction: column;
    align-items: center;
    width: 138px;
    height: 172px;
    padding: 18px 17px;
    background: #FFFFFF;
    border: 1px solid #E7DCCB;
    box-shadow: 9px 12px 0 rgba(132,145,106,.16);
    transform: rotate(5deg);
}
.paper-mini-title {
    color: #8C9671;
    font-size: 7px;
    font-weight: 1000;
    letter-spacing: 1.5px;
}
.art-paper > i {
    margin: 12px 0 11px;
    color: #A77C72;
    font-size: 37px;
}
.paper-line {
    width: 75%;
    height: 4px;
    margin: 4px 0;
    border-radius: 5px;
    background: #E9E4D8;
}
.paper-line.long { width: 100%; }
.paper-line.short { width: 48%; }
.paper-stamp {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 25px;
    height: 25px;
    margin-top: 8px;
    border: 1px solid #C5D2B9;
    border-radius: 50%;
    color: #81916A;
}
.art-flower {
    position: absolute;
    z-index: 3;
    color: #B7C4A5;
    font-size: 43px;
}
.flower-one { top: 18px; right: 14%; transform: rotate(-15deg); }
.flower-two { bottom: 14px; left: 14%; color: #D6B6A9; font-size: 34px; }
.spring-hero-decoration {
    position: absolute;
    color: rgba(174,190,159,.32);
    font-size: 54px;
}
.decor-left { left: 25px; bottom: 28px; transform: rotate(-18deg); }
.decor-right { right: 25px; top: 25px; color: rgba(205,171,157,.3); }

.quotation-status-nav {
    display: grid;
    grid-template-columns: repeat(4,1fr);
    gap: 10px;
    margin: 18px 0 35px;
}
.status-nav-item {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 48px;
    padding: 9px 14px;
    border: 1px solid transparent;
    border-radius: 999px;
}
.status-nav-item.all { background: #84916C; color: #fffdf5; }
.status-nav-item.pending { background: #F2D7C8; color: #76584C; }
.status-nav-item.accepted { background: #E9E3B9; color: #6D704D; }
.status-nav-item.rejected { background: #D7E3DD; color: #587265; }
.status-nav-label {
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .25px;
}
.status-nav-item strong {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    height: 22px;
    padding: 0 6px;
    border-radius: 50%;
    background: rgba(255,255,255,.55);
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 13px;
}
.quotation-collection { padding: 0 0 10px; }
.collection-heading {
    margin-bottom: 22px;
    text-align: center;
}
.collection-brand {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    margin-bottom: 8px;
    color: #8A9270;
    font-family: 'Caveat', cursive;
    font-size: 18px;
    font-weight: 700;
}
.collection-brand i { font-size: 13px; }
.collection-heading h2 {
    margin: 0;
    color: #625247;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(25px,3vw,33px);
    font-weight: 500;
}
.collection-heading p {
    margin: 7px 0 0;
    color: #918477;
    font-size: 11px;
}
.quotation-collection-grid {
    display: grid;
    grid-template-columns: repeat(3,minmax(0,1fr));
    gap: 19px;
}
.quotation-product-card {
    min-width: 0;
    overflow: hidden;
    border: 1px solid #E8DDCC;
    background: #FFFCF5;
    box-shadow: 0 7px 18px rgba(85,72,49,.045);
    transition: transform .2s ease, box-shadow .2s ease;
}
.quotation-product-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 13px 25px rgba(85,72,49,.09);
}
.quotation-card-art {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    height: 155px;
    overflow: hidden;
    background:
        radial-gradient(circle at 80% 15%,rgba(255,255,255,.55) 0 28px,transparent 29px),
        linear-gradient(135deg,#DCE6D8,#EFF0DF 54%,#F3DDD2);
}
.quotation-product-card:nth-child(3n+2) .quotation-card-art {
    background: linear-gradient(135deg,#F1DCD1,#F8EBDD 55%,#DCE5D9);
}
.quotation-product-card:nth-child(3n) .quotation-card-art {
    background: linear-gradient(135deg,#D9E5E8,#E9EBD9 58%,#F2E0D5);
}
.card-number {
    position: absolute;
    top: 13px;
    left: 14px;
    padding: 6px 9px;
    border-radius: 999px;
    background: rgba(255,252,245,.82);
    color: #716B56;
    font-size: 8px;
    font-weight: 1000;
    letter-spacing: .8px;
}
.card-flower {
    position: absolute;
    right: 20px;
    bottom: -9px;
    color: rgba(255,255,255,.55);
    font-size: 82px;
    transform: rotate(13deg);
}
.card-service-icon {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 82px;
    height: 82px;
    border: 1px solid rgba(255,255,255,.9);
    border-radius: 50%;
    background: rgba(255,252,245,.72);
    color: #87936F;
    font-size: 34px;
}
.card-art-caption {
    position: absolute;
    right: 13px;
    bottom: 12px;
    color: rgba(89,91,69,.72);
    font-family: 'Caveat', cursive;
    font-size: 14px;
}
.quotation-card-content { padding: 17px 17px 15px; }
.quotation-card-topline {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.customer-label {
    color: #9A8C7D;
    font-size: 8px;
    font-weight: 1000;
    letter-spacing: 1.1px;
}
.quotation-card-topline .status-pill {
    padding: 6px 9px !important;
    font-size: 8px !important;
}
.quotation-customer {
    margin: 9px 0 2px;
    color: #59473C;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 21px;
    font-weight: 600;
    line-height: 1.2;
}
.quotation-service {
    margin: 0;
    color: #87916D;
    font-size: 10px;
    font-weight: 900;
}
.quotation-card-details {
    display: grid;
    gap: 8px;
    margin: 15px 0 14px;
    padding: 12px 0;
    border-top: 1px solid #EEE5D7;
    border-bottom: 1px solid #EEE5D7;
}
.quotation-card-details div {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    color: #817568;
    font-size: 10px;
    line-height: 1.45;
}
.quotation-card-details i {
    flex: 0 0 13px;
    color: #9AA582;
    font-size: 12px;
}
.quotation-card-bottom {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 8px;
}
.quotation-price {
    display: flex;
    flex-direction: column;
    gap: 3px;
}
.quotation-price span {
    color: #A18F7E;
    font-size: 7px;
    font-weight: 1000;
    letter-spacing: 1px;
}
.quotation-price strong {
    color: #59473C;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 21px;
    font-weight: 700;
    white-space: nowrap;
}
.quotation-booking { text-align: right; }
.quotation-booking .booking-reference {
    display: inline-flex !important;
    padding: 6px 8px !important;
    border-radius: 999px !important;
    background: #E8EEDC !important;
    color: #66764F !important;
    font-size: 8px !important;
}
.quotation-booking .booking-waiting,
.quotation-booking .booking-none {
    display: inline-block;
    color: #94877A;
    font-size: 8px;
    font-weight: 800;
}
.spring-empty-state {
    padding: 55px 20px;
    border: 1px solid #E8DDCC;
    background: #FFFCF5;
    text-align: center;
}
.empty-flower {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 65px;
    height: 65px;
    margin-bottom: 14px;
    border-radius: 50%;
    background: #E8EEDC;
    color: #87936F;
    font-size: 27px;
}
.spring-empty-state h3 {
    color: #625247;
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 25px;
}
.spring-empty-state p {
    max-width: 430px;
    margin: 8px auto 17px;
    color: #918477;
    font-size: 11px;
    line-height: 1.7;
}
.spring-browse-button {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    padding: 10px 16px;
    border-radius: 999px;
    background: #84916C;
    color: #fffdf5;
    font-size: 9px;
    font-weight: 900;
}
.spring-browse-button:hover { background: #687653; color: #fffdf5; }
.spring-quotation-page .page-footer {
    margin-top: 36px !important;
    border-color: #E4DAC8 !important;
    color: #8E8375 !important;
}
@media (max-width: 950px) {
    .quotation-collection-grid { grid-template-columns: repeat(2,minmax(0,1fr)); }
    .spring-hero { grid-template-columns: 1fr .75fr; }
}
@media (max-width: 700px) {
    .spring-quotation-page { width: 94% !important; padding-top: 16px !important; }
    .spring-hero { grid-template-columns: 1fr; padding: 32px 22px 20px; }
    .spring-hero-art { min-height: 185px; }
    .art-circle { width: 175px; height: 175px; }
    .art-paper { transform: rotate(3deg) scale(.88); }
    .quotation-status-nav { grid-template-columns: repeat(2,minmax(0,1fr)); gap: 8px; margin-bottom: 28px; }
    .status-nav-item { min-height: 43px; padding: 8px 10px; }
    .quotation-collection-grid { grid-template-columns: 1fr; gap: 14px; }
    .quotation-card-art { height: 145px; }
}
@media (min-width: 701px) and (max-width: 950px) {
    .quotation-collection-grid { grid-template-columns: repeat(2,minmax(0,1fr)); }
}



/* =========================================================
   EASEHOME CONSISTENT THEME - NO FLORAL DECORATIONS
   ========================================================= */
body {
    background: #F4EEE7 !important;
    color: #65483F !important;
}
.spring-hero {
    border-color: #E3D5CC !important;
    background: linear-gradient(115deg,#FFFCF8 0%,#F4F7F9 100%) !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.07) !important;
}
.spring-hero::before {
    border-color: rgba(73,103,127,.18) !important;
}
.spring-hero::after {
    height: 5px !important;
    border-top: 1px solid #C8D9E8 !important;
    border-bottom: 1px solid #C8D9E8 !important;
    background: linear-gradient(90deg,rgba(169,199,222,.10),rgba(73,103,127,.06)) !important;
}
.spring-kicker { color: #49677F !important; }
.spring-hero h1 { color: #4B2A24 !important; }
.spring-hero h1 em { color: #49677F !important; }
.spring-hero p { color: #88756E !important; }
.spring-hero-count {
    border-color: #D5E2EA !important;
    background: #F1F6F9 !important;
    color: #49677F !important;
}
.spring-hero-art { min-height: 235px; }
.art-circle {
    width: 220px !important;
    height: 220px !important;
    border-color: #C8D9E8 !important;
    border-radius: 22px !important;
    background: linear-gradient(145deg,rgba(220,232,240,.45),rgba(255,252,248,.35)) !important;
    transform: rotate(8deg);
}
.art-paper {
    border-color: #E3D5CC !important;
    background: #FFFCF8 !important;
    box-shadow: 10px 12px 0 rgba(73,103,127,.12) !important;
    transform: rotate(-4deg) !important;
}
.paper-mini-title { color: #49677F !important; }
.art-paper > i { color: #4B2A24 !important; }
.paper-line { background: #E3D5CC !important; }
.paper-stamp {
    border-color: #AAB58B !important;
    color: #718052 !important;
}
.spring-hero-decoration { display: none !important; }
.art-flower, .card-flower, .collection-brand i, .empty-flower {
    display: none !important;
}

.quotation-status-nav { gap: 10px !important; }
.status-nav-item {
    border: 1px solid #E3D5CC !important;
    border-radius: 12px !important;
}
.status-nav-item.all {
    background: #4B2A24 !important;
    color: #FFFCF8 !important;
}
.status-nav-item.pending {
    background: #F6EAE5 !important;
    color: #8C5D58 !important;
}
.status-nav-item.accepted {
    background: #E9EEDC !important;
    color: #596C40 !important;
}
.status-nav-item.rejected {
    background: #EAF0F4 !important;
    color: #49677F !important;
}
.status-nav-item strong {
    background: rgba(255,255,255,.7) !important;
}
.collection-brand {
    color: #49677F !important;
    font-family: 'Nunito',sans-serif !important;
    font-size: 9px !important;
    font-weight: 900 !important;
    letter-spacing: 1.4px !important;
    text-transform: uppercase !important;
}
.collection-heading h2 {
    color: #4B2A24 !important;
    font-family: 'Playfair Display',Georgia,serif !important;
    font-weight: 700 !important;
}
.collection-heading p { color: #88756E !important; }

.quotation-product-card {
    border-color: #E3D5CC !important;
    border-radius: 17px !important;
    background: #FFFCF8 !important;
    box-shadow: 0 8px 20px rgba(75,42,36,.06) !important;
}
.quotation-product-card:hover {
    box-shadow: 0 13px 26px rgba(75,42,36,.10) !important;
}
.quotation-card-art {
    background: linear-gradient(135deg,#DCE8F0 0%,#F1F6F9 52%,#E9EBDD 100%) !important;
}
.quotation-product-card:nth-child(3n+2) .quotation-card-art {
    background: linear-gradient(135deg,#F2E4DF 0%,#F8F1EC 55%,#EAF0F4 100%) !important;
}
.quotation-product-card:nth-child(3n) .quotation-card-art {
    background: linear-gradient(135deg,#E5EBDD 0%,#F3F5EF 55%,#E4EDF3 100%) !important;
}
.card-number {
    border: 1px solid rgba(227,213,204,.9) !important;
    background: rgba(255,252,248,.92) !important;
    color: #4B2A24 !important;
}
.card-service-icon {
    border-color: rgba(255,255,255,.95) !important;
    background: rgba(255,252,248,.82) !important;
    color: #49677F !important;
}
.card-art-caption { color: #49677F !important; }
.quotation-card-content { background: #FFFCF8 !important; }
.customer-label { color: #88756E !important; }
.quotation-customer { color: #4B2A24 !important; }
.quotation-service { color: #49677F !important; }
.quotation-card-details {
    border-color: #E3D5CC !important;
}
.quotation-card-details div { color: #70594F !important; }
.quotation-card-details i { color: #7897AE !important; }
.quotation-price span { color: #88756E !important; }
.quotation-price strong { color: #4B2A24 !important; }
.quotation-booking .booking-reference {
    background: #E5ECD9 !important;
    color: #596C40 !important;
}
.spring-empty-state {
    border-color: #E3D5CC !important;
    border-radius: 18px !important;
    background: #FFFCF8 !important;
}
.spring-empty-state h3 { color: #4B2A24 !important; }
.spring-empty-state p { color: #88756E !important; }
.empty-flower {
    border-radius: 16px !important;
    background: #EAF0F4 !important;
    color: #49677F !important;
}
.spring-browse-button {
    border-radius: 999px !important;
    background: #4B2A24 !important;
}
.spring-browse-button:hover { background: #49677F !important; }
.spring-quotation-page .page-footer {
    border-color: #E3D5CC !important;
    color: #88756E !important;
}
@media (max-width: 700px) {
    .art-circle { width: 175px !important; height: 175px !important; }
}


        /* Navigation matched to the provider Bookings reference */
        .topbar{
            position:sticky !important;top:0 !important;z-index:1050 !important;
            display:grid !important;grid-template-columns:1fr auto 1fr !important;
            align-items:center !important;gap:24px !important;width:100% !important;
            min-height:57px !important;padding:7px 4.5% !important;margin:0 !important;
            background:#FFFCF8 !important;border-bottom:1px solid #E3D5CC !important;
            box-shadow:none !important;
        }
        .nav-brand{display:inline-flex !important;align-items:center !important;gap:8px !important;
            width:fit-content !important;margin:0 !important;padding:0 !important;color:#4B2A24 !important;
            white-space:nowrap !important;text-decoration:none !important}
        .nav-brand span{font-family:'Caveat',cursive !important;font-size:31px !important;
            font-weight:700 !important;line-height:1 !important;color:#4B2A24 !important}
        .nav-brand i{font-size:19px !important;color:#4B2A24 !important}
        .center-nav{display:flex !important;justify-content:center !important;align-items:center !important;
            gap:clamp(13px,2vw,27px) !important;white-space:nowrap !important}
        .center-nav a{position:relative !important;padding:0 !important;color:#4B2A24 !important;
            font-family:'Nunito',sans-serif !important;font-size:9px !important;font-weight:900 !important;
            letter-spacing:.65px !important;line-height:1.2 !important;text-transform:uppercase !important;
            text-decoration:none !important;transition:color .2s !important}
        .center-nav a:hover,.center-nav a.active{color:#49677F !important}
        .center-nav a.active:after{content:"" !important;position:absolute !important;left:0 !important;right:0 !important;
            bottom:-8px !important;height:2px !important;border-radius:0 !important;background:#A96F68 !important}
        .top-actions{display:flex !important;align-items:center !important;justify-content:flex-end !important;
            gap:9px !important;margin:0 !important}
        .top-icon{position:relative !important;display:inline-flex !important;align-items:center !important;
            justify-content:center !important;width:31px !important;height:31px !important;min-width:31px !important;
            padding:0 !important;border:0 !important;border-radius:50% !important;background:#E7C9C5 !important;
            color:#4B2A24 !important;font-size:14px !important;text-decoration:none !important;transition:.2s !important}
        .top-icon:hover{background:#C8D9E8 !important;color:#4B2A24 !important}
        .top-icon i{font-size:15px !important}
        @media(max-width:1100px){.topbar{padding-right:3% !important;padding-left:3% !important;gap:12px !important}.center-nav{gap:13px !important}}
        @media(max-width:850px){.topbar{display:flex !important;flex-wrap:wrap !important;justify-content:space-between !important;
            min-height:auto !important;padding:11px 18px !important;gap:12px !important}
            .center-nav{order:3 !important;width:100% !important;justify-content:center !important;flex-wrap:wrap !important;
            gap:12px 20px !important;padding:5px 0 3px !important}.top-actions{margin-left:auto !important}}
        @media(max-width:600px){.center-nav{gap:10px 14px !important}.center-nav a{font-size:9px !important}.top-actions{gap:4px !important}}



/* Exact announcement bar and navigation styling from the uploaded Bookings reference */
.provider-announcement{display:block;position:relative;width:100%;height:36px;min-height:36px;padding:0;overflow:hidden;white-space:nowrap;background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F);color:#FFF9F2;font-size:10px;font-weight:800;letter-spacing:.25px}
.provider-announcement-track{display:flex;width:200%;height:36px;animation:easehomeProviderAnnouncement 36s linear infinite;will-change:transform}.provider-announcement-group{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:center;gap:16px;flex:0 0 50%;width:50%;height:36px;padding:0 5.2%}.provider-announcement-item{display:flex;align-items:center;gap:8px;min-width:0;white-space:nowrap}.provider-announcement-item.center{justify-content:center;text-align:center}.provider-announcement-item.right{justify-content:flex-end;text-align:right}.provider-announcement-item i{color:#DCEAF5;font-size:13px;flex:0 0 auto}@keyframes easehomeProviderAnnouncement{from{transform:translateX(0)}to{transform:translateX(-50%)}}
.topbar{position:sticky;top:0;z-index:1050;display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;width:100%;min-height:57px;padding:7px 4.5%;background:#FFFCF8;border-bottom:1px solid var(--line)}.nav-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;color:var(--brown)!important;white-space:nowrap}.nav-brand span{font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}.nav-brand i{font-size:19px}.center-nav{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}.center-nav a{position:relative;color:var(--brown);font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;transition:color .2s}.center-nav a:hover,.center-nav a.active{color:var(--blue-deep)}.center-nav a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--rose)}.top-actions{display:flex;justify-content:flex-end;align-items:center;gap:9px}.top-icon{position:relative;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;background:transparent;color:var(--brown);font-size:15px;text-decoration:none}.top-icon:hover{background:var(--pink);color:var(--brown)}.top-icon .badge{min-width:17px;padding:3px 5px;border-radius:20px;background:#e83e52!important;color:#fff;font-size:9px;line-height:1}
.notification-dropdown{top:calc(100% + 9px)!important;right:0!important;width:340px;max-width:calc(100vw - 24px);padding:0;overflow:hidden;border:1px solid var(--line);border-radius:3px;background:var(--paper);box-shadow:0 12px 30px rgba(75,42,36,.12)}.notification-header,.notification-list,.notification-footer{background:var(--paper);border-color:var(--line)}.notification-header{padding:14px 17px;border-bottom:1px solid var(--line)}.notification-header strong{color:var(--brown);font-size:13px}.notification-list{max-height:320px;overflow-y:auto}.notification-item{display:block;width:100%;padding:14px 17px;text-align:left;background:var(--paper);border:0;border-bottom:1px solid var(--line);white-space:normal}.notification-item.unread{background:#FBF3E9;box-shadow:inset 3px 0 var(--rose)}.notification-item:hover{background:#F7EFE3}.notification-message{white-space:normal;overflow-wrap:anywhere;font-size:12px;color:var(--muted)}.notification-footer{padding:12px;text-align:center;border-top:1px solid var(--line)}.notification-footer a{color:var(--brown);font-size:12px;font-weight:800}
/* Navigation corrected to match the Manage Categories reference */
.topbar{
    position:sticky !important;
    top:0 !important;
    z-index:1050 !important;
    display:grid !important;
    grid-template-columns:1fr auto 1fr !important;
    align-items:center !important;
    gap:24px !important;
    width:100% !important;
    min-height:57px !important;
    padding:7px 4.5% !important;
    margin:0 !important;
    background:#FFFCF8 !important;
    border-bottom:1px solid #E3D5CC !important;
    box-shadow:none !important;
}
.nav-brand{display:inline-flex !important;align-items:center !important;gap:8px !important;width:fit-content !important;margin:0 !important;padding:0 !important;color:#4B2A24 !important;white-space:nowrap !important;text-decoration:none !important}
.nav-brand span{font-family:'Caveat',cursive !important;font-size:31px !important;font-weight:700 !important;line-height:1 !important;color:#4B2A24 !important}
.nav-brand i{font-size:19px !important;color:#4B2A24 !important}
.center-nav{display:flex !important;justify-content:center !important;align-items:center !important;gap:clamp(13px,2vw,27px) !important;white-space:nowrap !important}
.center-nav a{position:relative !important;padding:0 !important;color:#4B2A24 !important;font-family:'Nunito',sans-serif !important;font-size:9px !important;font-weight:900 !important;letter-spacing:.65px !important;line-height:1.2 !important;text-transform:uppercase !important;text-decoration:none !important;transition:color .2s !important}
.center-nav a:hover,.center-nav a.active{color:#49677F !important}
.center-nav a.active:after{content:"" !important;position:absolute !important;left:0 !important;right:0 !important;bottom:-8px !important;height:2px !important;border-radius:0 !important;background:#A96F68 !important}
.top-actions{display:flex !important;align-items:center !important;justify-content:flex-end !important;gap:9px !important;margin:0 !important}
.top-icon{position:relative !important;display:inline-flex !important;align-items:center !important;justify-content:center !important;width:31px !important;height:31px !important;min-width:31px !important;padding:0 !important;border:0 !important;border-radius:50% !important;background:#E7C9C5 !important;color:#4B2A24 !important;font-size:14px !important;text-decoration:none !important;transition:.2s !important}
.top-icon:hover{background:#C8D9E8 !important;color:#4B2A24 !important}
.top-icon i{font-size:15px !important}
@media(max-width:1100px){.topbar{padding-right:3% !important;padding-left:3% !important;gap:12px !important}.center-nav{gap:13px !important}}
@media(max-width:850px){.topbar{display:flex !important;flex-wrap:wrap !important;justify-content:space-between !important;min-height:auto !important;padding:11px 18px !important;gap:12px !important}.center-nav{order:3 !important;width:100% !important;justify-content:center !important;flex-wrap:wrap !important;gap:12px 20px !important;padding:5px 0 3px !important}.top-actions{margin-left:auto !important}}
@media(max-width:600px){.center-nav{gap:10px 14px !important}.center-nav a{font-size:9px !important}.top-actions{gap:4px !important}}
</style>



<style>
/* Navigation copied from the Dashboard reference: Quotations active */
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
    border-left: 4px solid #9b6558 !important;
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
   BOLD PROVIDER DASHBOARD THEME - QUOTATION CARDS ONLY
   Palette matches provider dashboard: burgundy, cream, rose, sage.
========================================================= */
.quotation-product-card {
    border: 2px solid #55201D !important;
    border-radius: 16px !important;
    background: #FFFDF7 !important;
    color: #55201D !important;
    box-shadow: 0 10px 24px rgba(85,32,29,.13) !important;
    transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease !important;
}
.quotation-product-card:hover {
    transform: translateY(-5px);
    border-color: #BD8589 !important;
    box-shadow: 0 17px 32px rgba(85,32,29,.20) !important;
}
.quotation-product-card .quotation-card-art {
    background: radial-gradient(circle at 82% 18%,rgba(238,226,182,.24) 0 42px,transparent 43px),
                linear-gradient(135deg,#55201D 0%,#71332F 58%,#8B7168 100%) !important;
}
.quotation-product-card:nth-child(3n+2) .quotation-card-art {
    background: radial-gradient(circle at 82% 18%,rgba(255,248,233,.22) 0 42px,transparent 43px),
                linear-gradient(135deg,#6B3433 0%,#8B4F52 58%,#BD8589 100%) !important;
}
.quotation-product-card:nth-child(3n) .quotation-card-art {
    background: radial-gradient(circle at 82% 18%,rgba(238,226,182,.25) 0 42px,transparent 43px),
                linear-gradient(135deg,#46513A 0%,#687653 58%,#8E936B 100%) !important;
}
.quotation-product-card .card-number {
    border: 1px solid rgba(255,248,233,.65) !important;
    border-radius: 999px !important;
    background: #FFF8E9 !important;
    color: #55201D !important;
    font-size: 9px !important;
    font-weight: 1000 !important;
    letter-spacing: 1px !important;
}
.quotation-product-card .card-flower { color: rgba(255,248,233,.13) !important; }
.quotation-product-card .card-service-icon {
    width: 88px !important;
    height: 88px !important;
    border: 2px solid rgba(255,248,233,.82) !important;
    background: rgba(255,248,233,.16) !important;
    color: #EEE2B6 !important;
    font-size: 37px !important;
    box-shadow: 0 8px 20px rgba(35,15,13,.14) !important;
}
.quotation-product-card .card-art-caption {
    color: #FFF8E9 !important;
    font-weight: 900 !important;
    letter-spacing: 1.2px !important;
    text-shadow: 0 2px 8px rgba(35,15,13,.25);
}
.quotation-product-card .quotation-card-content {
    background: #FFFDF7 !important;
    padding: 19px 18px 17px !important;
}
.quotation-product-card .customer-label {
    color: #8B7168 !important;
    font-size: 9px !important;
    font-weight: 1000 !important;
    letter-spacing: 1.25px !important;
}
.quotation-product-card .quotation-customer {
    color: #55201D !important;
    font-size: 23px !important;
    font-weight: 800 !important;
    line-height: 1.15 !important;
}
.quotation-product-card .quotation-service {
    color: #8E936B !important;
    font-size: 11px !important;
    font-weight: 1000 !important;
    letter-spacing: .25px !important;
}
.quotation-product-card .quotation-card-details {
    border-top: 2px solid #EADFCF !important;
    border-bottom: 2px solid #EADFCF !important;
}
.quotation-product-card .quotation-card-details div {
    color: #6F5148 !important;
    font-size: 11px !important;
    font-weight: 700 !important;
}
.quotation-product-card .quotation-card-details i {
    color: #BD8589 !important;
    font-size: 13px !important;
}
.quotation-product-card .quotation-price span {
    color: #8B7168 !important;
    font-size: 8px !important;
    font-weight: 1000 !important;
    letter-spacing: 1.2px !important;
}
.quotation-product-card .quotation-price strong {
    color: #55201D !important;
    font-size: 24px !important;
    font-weight: 800 !important;
}
.quotation-product-card .quotation-booking .booking-reference {
    border: 1px solid #8E936B !important;
    background: #E5EBD9 !important;
    color: #596C40 !important;
    font-size: 9px !important;
    font-weight: 1000 !important;
}
.quotation-product-card .quotation-booking .booking-waiting,
.quotation-product-card .quotation-booking .booking-none {
    color: #8B7168 !important;
    font-size: 9px !important;
    font-weight: 800 !important;
}
.quotation-product-card .status-pill {
    padding: 7px 10px !important;
    border-radius: 999px !important;
    font-size: 9px !important;
    font-weight: 1000 !important;
    letter-spacing: .2px !important;
}
.quotation-product-card .status-pill.status-accepted {
    background: #E5EBD9 !important;
    color: #596C40 !important;
}
.quotation-product-card .status-pill.status-rejected {
    background: #F3E2DF !important;
    color: #985B5D !important;
}
.quotation-product-card .status-pill.status-pending {
    background: #F5EACB !important;
    color: #80652D !important;
}

</style>

<style>
/* THEME ONLY: retain the original provider quotations page layout and dimensions */
:root {
  --eh-cream: #fff8f2 !important;
  --eh-paper: #fffdfb !important;
  --eh-burgundy: #4b2a24 !important;
  --eh-ink: #4b2a24 !important;
  --eh-muted: #88756e !important;
  --eh-pink: #e7c9c5 !important;
  --eh-dusty: #a96f68 !important;
  --eh-butter: #c8d9e8 !important;
  --eh-sage: #49677f !important;
  --eh-blue: #c8d9e8 !important;
  --eh-line: #e3d5cc !important;
}
body, .spring-quotation-page { background: #fff8f2 !important; color: #4b2a24 !important; }
.topbar { background: #fff8f2 !important; border-bottom-color: #e3d5cc !important; }
.nav-brand, .nav-brand span, .nav-brand i, .center-nav a { color: #4b2a24 !important; }
.center-nav a:hover, .center-nav a.active { color: #49677f !important; }
.center-nav a.active::after { background: #49677f !important; }
.quotation-banner { background: #49677f !important; color: #fffdfb !important; }
.quotation-banner h2, .quotation-banner p { color: #fffdfb !important; }
.quotation-banner h2 em, .banner-kicker { color: #c8d9e8 !important; }
.booking-style-hero { background: #fffdfb !important; box-shadow: 0 12px 32px rgba(75,42,36,.10) !important; }
.booking-style-hero .hero-photo { border-color: #fffdfb !important; }
.booking-style-hero .hero-copy { background: linear-gradient(135deg,#fffdfb 0%,#edf3f7 100%) !important; }
.booking-style-hero .banner-kicker, .booking-style-hero h2 em, .hero-note { color: #49677f !important; }
.booking-style-hero h2, .summary-heading h2, .history-heading h2 { color: #4b2a24 !important; }
.booking-style-hero p, .summary-heading p, .history-heading p { color: #88756e !important; }
.summary-card { border-color: #e3d5cc !important; box-shadow: 0 7px 19px rgba(75,42,36,.06) !important; }
.summary-card.total { background: #c8d9e8 !important; }
.summary-card.pending { background: #f0d9d4 !important; }
.summary-card.accepted { background: #dce9e4 !important; }
.summary-card.rejected { background: #e9e2df !important; }
.summary-icon { background: rgba(255,253,251,.72) !important; color: #49677f !important; }
.summary-copy span, .summary-copy small { color: #78645b !important; }
.quotation-status-nav .status-nav-item { border-color: #e3d5cc !important; }
.status-nav-item.all { background: #49677f !important; color: #fffdfb !important; }
.status-nav-item.pending { background: #f0d9d4 !important; color: #70443f !important; }
.status-nav-item.accepted { background: #dce9e4 !important; color: #42685d !important; }
.status-nav-item.rejected { background: #e9e2df !important; color: #66534d !important; }
.status-nav-item strong { background: rgba(255,255,255,.65) !important; }
.collection-brand { color: #49677f !important; }
.collection-heading h2 { color: #4b2a24 !important; }
.collection-heading p { color: #88756e !important; }
.quotation-product-card { border-color: #e3d5cc !important; background: #fffdfb !important; box-shadow: 0 7px 18px rgba(75,42,36,.06) !important; }
.quotation-product-card:hover { box-shadow: 0 13px 25px rgba(75,42,36,.11) !important; }
.quotation-card-art { background: radial-gradient(circle at 80% 15%,rgba(255,255,255,.6) 0 28px,transparent 29px),linear-gradient(135deg,#c8d9e8,#e7eef3 54%,#f0d9d4) !important; }
.quotation-product-card:nth-child(3n+2) .quotation-card-art { background: linear-gradient(135deg,#f0d9d4,#f7e9e5 55%,#dce9e4) !important; }
.quotation-product-card:nth-child(3n) .quotation-card-art { background: linear-gradient(135deg,#dce9e4,#e7eef3 58%,#f0d9d4) !important; }
.card-number { background: rgba(255,253,251,.88) !important; color: #49677f !important; }
.card-service-icon { background: rgba(255,253,251,.82) !important; color: #49677f !important; }
.card-art-caption { color: rgba(75,42,36,.72) !important; }
.customer-label { color: #88756e !important; }
.quotation-customer { color: #4b2a24 !important; }
.quotation-service { color: #49677f !important; }
.quotation-card-details { border-color: #e3d5cc !important; }
.quotation-card-details div { color: #78645b !important; }
.quotation-card-details i { color: #49677f !important; }
.quotation-price span { color: #88756e !important; }
.quotation-price strong { color: #4b2a24 !important; }
.quotation-booking .booking-reference { background: #dce9e4 !important; color: #42685d !important; }
.quotation-booking .booking-waiting, .quotation-booking .booking-none { color: #88756e !important; }
.spring-empty-state { border-color: #e3d5cc !important; background: #fffdfb !important; }
.empty-flower { background: #c8d9e8 !important; color: #49677f !important; }
.spring-empty-state h3 { color: #4b2a24 !important; }
.spring-empty-state p { color: #88756e !important; }
.spring-browse-button { background: #49677f !important; color: #fffdfb !important; }
.spring-browse-button:hover { background: #38566e !important; color: #fffdfb !important; }


/* Slightly richer colour accents: keep the existing layout and soft palette */
.quotation-product-card {
    border-color: #d9b9ad !important;
    box-shadow: 0 7px 22px rgba(91, 48, 42, 0.08) !important;
}
.quotation-product-card:nth-child(3n+1) .quotation-card-art {
    background: linear-gradient(125deg, #71352f 0%, #81483f 58%, #987064 100%) !important;
}
.quotation-product-card:nth-child(3n+2) .quotation-card-art {
    background: linear-gradient(125deg, #efd0c9 0%, #f3ded8 55%, #d5e5df 100%) !important;
}
.quotation-product-card:nth-child(3n) .quotation-card-art {
    background: linear-gradient(125deg, #d0e3de 0%, #dce9ee 58%, #efd8d2 100%) !important;
}
.card-number {
    color: #71352f !important;
}
.card-service-icon {
    color: #49677f !important;
    box-shadow: 0 5px 16px rgba(75, 54, 45, 0.10) !important;
}
.quotation-customer {
    color: #55251f !important;
}
.quotation-service {
    color: #587b70 !important;
}
.quotation-card-details i {
    color: #bd766d !important;
}
.quotation-price strong {
    color: #55251f !important;
}
.quotation-product-card .status-accepted {
    background: #e2ead4 !important;
    color: #526b36 !important;
}
.quotation-product-card .status-rejected {
    background: #f4dfdc !important;
    color: #9b514d !important;
}
.quotation-product-card .status-pending {
    background: #f5e8c9 !important;
    color: #85601e !important;
}
.quotation-booking .booking-reference {
    background: #e0e9d4 !important;
    border-color: #a8b887 !important;
    color: #4f6735 !important;
}



        /* EXACT NOTIFICATION DROPDOWN CSS COPIED FROM SERVICE REQUESTS PAGE */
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
.notification-item{display:flex;gap:11px;padding:13px 15px;border-bottom:1px solid #f0e9e1;border-left:0;box-shadow:none;background:#fffdf8}
.notification-item.unread{background:#f8f7f2;border-left:0;box-shadow:inset 3px 0 #A96F68}
.notification-item:not(.unread){border-left:0!important;box-shadow:none!important}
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


/* Remove the notification panel's outer frame. Keep the brown accent on unread items only. */
.topbar .notification-menu {
    border: 0 !important;
    border-left: 0 !important;
}
</style>


<style>
/* Notification dropdown: exact blue-grey My Profile reference style */
.notification-menu{
    border:1px solid #d9dce5!important;
    border-radius:14px!important;
    background:#fffdf8!important;
    box-shadow:0 14px 36px rgba(78,54,41,.16)!important;
}
.notification-menu-header{
    background:#f7f8fb!important;
    border-bottom:1px solid #e4e6ec!important;
}
.notification-menu-header strong{color:#4e3629!important}
.notification-menu-header>div span{color:#8995a6!important}
.notification-unread-count{background:#e5e9f0!important;color:#61758f!important}
.notification-item{
    background:#fffdf8!important;
    border-bottom:1px solid #e9eaf0!important;
}
.notification-item.unread,.notification-item:hover{background:#f1f4f8!important}
.notification-item-icon{background:#e5e9f0!important;color:#61758f!important}
.notification-item-top strong{color:#4e3629!important}
.notification-unread-dot{background:#8295ad!important}
.notification-read-label,.notification-item-bottom small{color:#8995a6!important}
.notification-item-content p{color:#786b64!important}
.mark-notification-form button{color:#61758f!important}
.mark-notification-form button:hover{color:#344b66!important}
.notification-empty{color:#8995a6!important}
.notification-empty i{color:#8295ad!important}
.notification-empty strong{color:#4e3629!important}
.notification-menu-footer{background:#e9edf3!important}
.notification-menu-footer a{color:#4e3629!important}
.notification-menu-footer a:hover{color:#344b66!important}
</style>


<style id="notification-dropdown-final-override">
/* Force the same blue-grey notification treatment on this page's actual markup. */
#notificationMenu.notification-menu {
  position:absolute!important; top:calc(100% + 12px)!important; right:0!important;
  width:340px!important; max-width:calc(100vw - 28px)!important; padding:0!important;
  overflow:hidden!important; border:1px solid #d9dce5!important; border-radius:14px!important;
  background:#fffdf8!important; box-shadow:0 14px 36px rgba(78,54,41,.16)!important;
}
#notificationMenu .notification-menu-header {
  display:flex!important; align-items:center!important; justify-content:space-between!important;
  gap:10px!important; padding:14px 17px!important; background:#f7f8fb!important;
  border-bottom:1px solid #e4e6ec!important;
}
#notificationMenu .notification-menu-header strong { color:#4e3629!important; }
#notificationMenu .notification-menu-header>div span { color:#8995a6!important; }
#notificationMenu .notification-unread-count {
  background:#e5e9f0!important; color:#61758f!important; border-radius:20px!important;
}
#notificationMenu .notification-menu-list { max-height:345px!important; overflow-y:auto!important; background:#fffdf8!important; }
#notificationMenu .mark-notification-form { margin:0!important; }
#notificationMenu .notification-item {
  display:flex!important; gap:13px!important; width:100%!important; padding:14px 15px!important;
  background:#fffdf8!important; border:0!important; border-bottom:1px solid #e9eaf0!important;
  color:#4e3629!important; text-align:left!important;
}
#notificationMenu .notification-item.unread,
#notificationMenu .notification-item:hover { background:#f1f4f8!important; }
#notificationMenu .notification-item-icon {
  flex:0 0 40px!important; width:40px!important; height:40px!important;
  display:grid!important; place-items:center!important; border-radius:12px!important;
  background:#e5e9f0!important; color:#61758f!important;
}
#notificationMenu .notification-item-content { min-width:0!important; flex:1!important; }
#notificationMenu .notification-item-top strong { color:#4e3629!important; }
#notificationMenu .notification-item-content p { color:#786b64!important; }
#notificationMenu .notification-unread-dot { background:#8295ad!important; }
#notificationMenu .notification-read-label,
#notificationMenu .notification-item-bottom small { color:#8995a6!important; }
#notificationMenu .mark-notification-form button {
  border:0!important; background:transparent!important; color:#61758f!important;
  font-size:10px!important; font-weight:900!important;
}
#notificationMenu .mark-notification-form button:hover { color:#344b66!important; }
#notificationMenu .notification-menu-footer {
  padding:12px 15px!important; background:#e9edf3!important;
  border-top:1px solid #d9dce5!important; text-align:center!important;
}
#notificationMenu .notification-menu-footer a { color:#4e3629!important; font-weight:900!important; }
#notificationMenu .notification-menu-footer a:hover { color:#344b66!important; }
@media(max-width:600px) { #notificationMenu.notification-menu { right:0!important; width:calc(100vw - 24px)!important; } }
</style>

<style id="notification-dropdown-right-spacing-fix">
/* Shift the dropdown further left so it sits comfortably inside the page. */
#notificationMenu.notification-menu {
    right: 58px !important;
    max-width: calc(100vw - 76px) !important;
}
@media (max-width: 600px) {
    #notificationMenu.notification-menu {
        right: 48px !important;
        width: min(340px, calc(100vw - 76px)) !important;
        max-width: calc(100vw - 76px) !important;
    }
}
</style>


    <style>
        /* Notification dropdown: shift it further left on desktop. */
        .notification-menu {
            right: 95px !important;
            left: auto !important;
        }

        /* Remove the brown accent line from unread notification items. */
        .notification-item.unread {
            border-left: 0 !important;
            box-shadow: none !important;
        }

        @media (max-width: 600px) {
            .notification-menu {
                right: 12px !important;
                max-width: calc(100vw - 24px) !important;
            }
        }
    </style>



    <style id="easehome-dashboard-palette-refresh">
        /* Bold accents using the actual EaseHome Provider Dashboard palette */
        :root {
            --eh-dashboard-cream: #FFF8EB;
            --eh-dashboard-burgundy: #55201D;
            --eh-dashboard-sage: #8D9366;
            --eh-dashboard-rose: #BD8589;
            --eh-dashboard-bluegrey: #D9DCE5;
        }

        body {
            background:
                radial-gradient(circle at 8% 12%, rgba(189,133,137,.18), transparent 25%),
                radial-gradient(circle at 92% 30%, rgba(141,147,102,.16), transparent 27%),
                var(--eh-dashboard-cream) !important;
            color: var(--eh-dashboard-burgundy) !important;
        }

        .provider-announcement {
            background: linear-gradient(90deg, #55201D 0%, #8D9366 58%, #BD8589 100%) !important;
        }

        .topbar {
            background: #FFF8EB !important;
            border-bottom: 2px solid rgba(189,133,137,.45) !important;
        }
        .nav-brand, .nav-brand span, .center-nav a, .top-icon {
            color: #55201D !important;
        }
        .center-nav a.active { color: #8D9366 !important; }
        .center-nav a.active::after { background: #BD8589 !important; }
        .top-icon:hover { color: #FFF8EB !important; background: #55201D !important; }

        .spring-hero {
            background: linear-gradient(118deg, #FFF8EB 0%, #F0E2D5 48%, #D9DCE5 100%) !important;
            border: 1px solid rgba(141,147,102,.48) !important;
            box-shadow: 0 18px 42px rgba(85,32,29,.13) !important;
        }
        .spring-hero h1, .spring-hero h1 em { color: #55201D !important; }
        .spring-hero h1 em { text-decoration-color: #BD8589 !important; }
        .spring-kicker { color: #8D9366 !important; }
        .spring-hero-count {
            background: #8D9366 !important;
            color: #FFF8EB !important;
            border-color: #8D9366 !important;
        }
        .spring-create-quotation-link, .spring-browse-button {
            background: #55201D !important;
            color: #FFF8EB !important;
            border: 1px solid #55201D !important;
            box-shadow: 0 7px 16px rgba(85,32,29,.20) !important;
        }
        .spring-create-quotation-link:hover, .spring-browse-button:hover {
            background: #8D9366 !important;
            border-color: #8D9366 !important;
            color: #FFF8EB !important;
        }
        .art-circle { background: #BD8589 !important; }
        .art-paper { border-color: #8D9366 !important; }
        .paper-stamp { background: #55201D !important; color: #FFF8EB !important; }
        .art-flower { color: #8D9366 !important; }

        /* Stronger dashboard-colour overview tiles */
        .status-nav-item.all { background: #55201D !important; color: #FFF8EB !important; }
        .status-nav-item.pending { background: #D9DCE5 !important; color: #55201D !important; }
        .status-nav-item.accepted { background: #8D9366 !important; color: #FFF8EB !important; }
        .status-nav-item.rejected { background: #BD8589 !important; color: #55201D !important; }

        .collection-brand { color: #8D9366 !important; }
        .collection-heading h2 { color: #55201D !important; }
        .collection-heading h2::after { background: #BD8589 !important; }
        .quotation-product-card {
            border: 1px solid rgba(141,147,102,.38) !important;
            box-shadow: 0 10px 26px rgba(85,32,29,.09) !important;
        }
        .quotation-product-card:hover {
            border-color: #BD8589 !important;
            box-shadow: 0 17px 34px rgba(85,32,29,.15) !important;
        }
        .quotation-product-card .quotation-card-art {
            background: linear-gradient(135deg, #55201D 0%, #8D9366 100%) !important;
        }
        .quotation-product-card:nth-child(3n+2) .quotation-card-art {
            background: linear-gradient(135deg, #BD8589 0%, #55201D 100%) !important;
        }
        .quotation-product-card:nth-child(3n) .quotation-card-art {
            background: linear-gradient(135deg, #8D9366 0%, #D9DCE5 100%) !important;
        }
        .quotation-price strong { color: #55201D !important; }
        .status-pill.status-pending { background: #D9DCE5 !important; color: #55201D !important; }
        .status-pill.status-accepted { background: #8D9366 !important; color: #FFF8EB !important; }
        .status-pill.status-rejected { background: #BD8589 !important; color: #55201D !important; }
        .page-footer { border-top-color: rgba(189,133,137,.55) !important; }

        /* Preserve the requested notification position and remove its unread stripe */
        .notification-dropdown, .notification-menu { right: 95px !important; }
        .notification-item.unread {
            background: #F5E8E5 !important;
            box-shadow: none !important;
            border-left: 0 !important;
        }
        @media (max-width: 600px) {
            .notification-dropdown, .notification-menu {
                right: 12px !important;
                max-width: calc(100vw - 24px) !important;
            }
        }
    </style>


<style id="dashboard-reference-announcement-bar">
/* Announcement bar matched to dashboard.php */
.provider-announcement {
    width: 100% !important;
    height: 36px !important;
    min-height: 36px !important;
    overflow: hidden !important;
    background: linear-gradient(90deg, #4B2A24, #65483F 55%, #49677F) !important;
    color: #FFF9F2 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 800 !important;
    letter-spacing: .25px !important;
    white-space: nowrap !important;
}
.provider-announcement-track {
    display: flex !important;
    width: 200% !important;
    height: 36px !important;
    animation: easehomeProviderAnnouncement 36s linear infinite !important;
    will-change: transform;
}
.provider-announcement-group {
    display: grid !important;
    grid-template-columns: 1fr 1fr 1fr !important;
    align-items: center !important;
    gap: 16px !important;
    flex: 0 0 50% !important;
    width: 50% !important;
    height: 36px !important;
    padding: 0 5.2% !important;
}
.provider-announcement-item {
    display: flex !important;
    align-items: center !important;
    gap: 8px !important;
    min-width: 0 !important;
    white-space: nowrap !important;
}
.provider-announcement-item:first-child { justify-content: flex-start !important; }
.provider-announcement-item.center { justify-content: center !important; text-align: center !important; }
.provider-announcement-item.right { justify-content: flex-end !important; text-align: right !important; }
.provider-announcement-item i {
    color: #DCEAF5 !important;
    font-size: 13px !important;
    flex: 0 0 auto !important;
}
@keyframes easehomeProviderAnnouncement {
    from { transform: translateX(0); }
    to { transform: translateX(-50%); }
}
@media (max-width: 900px) {
    .provider-announcement-group { padding: 0 22px !important; gap: 12px !important; }
    .provider-announcement-item.right { display: none !important; }
}
@media (max-width: 600px) {
    .provider-announcement-group {
        padding: 0 14px !important;
        gap: 10px !important;
        grid-template-columns: 1fr 1fr !important;
    }
    .provider-announcement-item { gap: 6px !important; }
    .provider-announcement-item.center { display: none !important; }
}
</style>

</head>



<body>



    <!-- PROVIDER ANNOUNCEMENT BAR -->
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
    <a href="dashboard.php" class="nav-brand"><i class="bi bi-house-heart-fill"></i><span>EaseHome</span></a>
    <nav class="center-nav" aria-label="Provider navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="service_requests.php">Service Requests</a>
        <a href="quotations.php" class="active">Quotations</a>
        <a href="bookings.php">Bookings</a>
    </nav>
    <div class="top-actions">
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

        <a href="profile.php" class="top-icon" title="My Profile" aria-label="My Profile"><i class="bi bi-person"></i></a>
        <a href="../logout.php" class="top-icon" title="Log Out" aria-label="Log Out"><i class="bi bi-box-arrow-right"></i></a>
    </div>
</header>



<main class="page-shell spring-quotation-page">

    <section class="spring-hero">
        <div class="spring-hero-decoration decor-left"><i class="bi bi-file-earmark-check"></i></div>
        <div class="spring-hero-decoration decor-right"><i class="bi bi-file-earmark-text"></i></div>
        <div class="spring-hero-content">
            <span class="spring-kicker">A LITTLE ORGANISATION GOES A LONG WAY</span>
            <h1>Your offers,<br><em>beautifully in order.</em></h1>
            <p>Keep track of every quotation, follow customer decisions and see which offers are blossoming into bookings.</p>
            <span class="spring-hero-count">
                <i class="bi bi-file-earmark-check"></i>
                <?php echo $total_quotations; ?> quotation<?php echo $total_quotations === 1 ? '' : 's'; ?> submitted
            </span>
            <a href="service_requests.php" class="spring-create-quotation-link">
                <i class="bi bi-plus-circle-fill"></i>
                Create Quotation
            </a>
        </div>
        <div class="spring-hero-art" aria-hidden="true">
            <div class="art-circle"></div>
            <div class="art-paper">
                <span class="paper-mini-title">EASEHOME</span>
                <i class="bi bi-file-earmark-text"></i>
                <span class="paper-line long"></span>
                <span class="paper-line"></span>
                <span class="paper-line short"></span>
                <span class="paper-stamp"><i class="bi bi-check-lg"></i></span>
            </div>
            <span class="art-flower flower-one"><i class="bi bi-file-earmark-check"></i></span>
            <span class="art-flower flower-two"><i class="bi bi-file-earmark-text"></i></span>
        </div>
    </section>

    <nav class="quotation-status-nav" aria-label="Quotation status overview">
        <div class="status-nav-item all">
            <span class="status-nav-label">All offers</span>
            <strong><?php echo $total_quotations; ?></strong>
        </div>
        <div class="status-nav-item pending">
            <span class="status-nav-label">Pending</span>
            <strong><?php echo $pending_count; ?></strong>
        </div>
        <div class="status-nav-item accepted">
            <span class="status-nav-label">Accepted</span>
            <strong><?php echo $accepted_count; ?></strong>
        </div>
        <div class="status-nav-item rejected">
            <span class="status-nav-label">Not accepted</span>
            <strong><?php echo $rejected_count; ?></strong>
        </div>
    </nav>

    <section class="quotation-collection">
        <div class="collection-heading">
            <div class="collection-brand">
                <i class="bi bi-file-earmark-text"></i>
                <span>EaseHome · Provider journal</span>
                <i class="bi bi-file-earmark-text"></i>
            </div>
            <h2>Your quotation collection</h2>
            <p>Every offer has a story. Here's where each one stands.</p>
        </div>

        <?php if (count($quotations) > 0): ?>
            <div class="quotation-collection-grid">
                <?php foreach ($quotations as $quotation): ?>
                    <?php
                        $status = strtolower($quotation["quotation_status"]);
                        $status_class = "status-other";
                        if ($status === "pending") {
                            $status_class = "status-pending";
                        } elseif ($status === "accepted") {
                            $status_class = "status-accepted";
                        } elseif ($status === "rejected") {
                            $status_class = "status-rejected";
                        }
                    ?>
                    <article class="quotation-product-card">
                        <div class="quotation-card-art">
                            <span class="card-number">OFFER NO. <?php echo (int)$quotation["quotation_id"]; ?></span>
                            <span class="card-flower"><i class="bi bi-file-earmark-check"></i></span>
                            <span class="card-service-icon"><i class="bi bi-house-heart"></i></span>
                            <span class="card-art-caption">A service offer by EaseHome</span>
                        </div>

                        <div class="quotation-card-content">
                            <div class="quotation-card-topline">
                                <span class="customer-label">CUSTOMER</span>
                                <span class="status-pill <?php echo $status_class; ?>">
                                    <?php echo htmlspecialchars(ucfirst($status)); ?>
                                </span>
                            </div>

                            <h3 class="quotation-customer">
                                <?php echo htmlspecialchars($quotation["customer_name"]); ?>
                            </h3>
                            <p class="quotation-service">
                                <?php echo htmlspecialchars($quotation["category_name"]); ?>
                            </p>

                            <div class="quotation-card-details">
                                <div>
                                    <i class="bi bi-geo-alt"></i>
                                    <span><?php echo htmlspecialchars($quotation["location"]); ?></span>
                                </div>
                                <div>
                                    <i class="bi bi-calendar3"></i>
                                    <span>
                                        <?php
                                            echo !empty($quotation["preferred_date"])
                                                ? date("d M Y", strtotime($quotation["preferred_date"]))
                                                : "Date not specified";
                                        ?>
                                    </span>
                                </div>
                            </div>

                            <div class="quotation-card-bottom">
                                <div class="quotation-price">
                                    <span>YOUR OFFER</span>
                                    <strong>RM <?php echo number_format((float)$quotation["amount"], 2); ?></strong>
                                </div>
                                <div class="quotation-booking">
                                    <?php if (!empty($quotation["booking_id"])): ?>
                                        <span class="booking-reference"><i class="bi bi-check-circle-fill"></i> Booking #<?php echo (int)$quotation["booking_id"]; ?></span>
                                    <?php elseif ($status === "pending"): ?>
                                        <span class="booking-waiting">Awaiting response</span>
                                    <?php else: ?>
                                        <span class="booking-none">No booking</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="spring-empty-state">
                <span class="empty-flower"><i class="bi bi-file-earmark-check"></i></span>
                <h3>Your collection starts here</h3>
                <p>You haven't submitted any quotations yet. Explore available service requests and send your first offer.</p>
                <a href="service_requests.php" class="spring-browse-button">
                    Explore service requests <i class="bi bi-arrow-right"></i>
                </a>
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

$conn->close();

?>
