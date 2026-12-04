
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


// CSRF PROTECTION FOR NOTIFICATION ACTIONS
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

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

// GET BOOKING ID
$booking_id = isset($_GET["booking_id"])
    ? (int)$_GET["booking_id"]
    : (int)($_POST["booking_id"] ?? 0);

if ($booking_id <= 0) {
    header("Location: my_bookings.php");
    exit();
}


// HANDLE NOTIFICATION MARK-AS-READ ACTION
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_notification"])) {
    $submitted_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $submitted_token)) {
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

    header("Location: " . htmlspecialchars($_SERVER["PHP_SELF"]) . "?booking_id=" . $booking_id);
    exit();
}

$message = "";
$message_type = "danger";

// GET BOOKING INFORMATION
$booking_sql = "
    SELECT
        b.booking_id,
        b.booking_date,
        sr.request_id,
        b.status,
        sc.category_name,
        sr.location,
        u.full_name AS provider_name
    FROM bookings b
    INNER JOIN quotations q
        ON b.quotation_id = q.quotation_id
    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id
    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id
    INNER JOIN provider p
        ON q.provider_id = p.provider_id
    INNER JOIN user u
        ON p.user_id = u.user_id
    WHERE b.booking_id = ?
    AND b.customer_id = ?
";

$booking_stmt = $conn->prepare($booking_sql);
$booking_stmt->bind_param("ii", $booking_id, $customer_id);
$booking_stmt->execute();

$booking = $booking_stmt->get_result()->fetch_assoc();
$booking_stmt->close();

if (!$booking) {
    die("Booking not found.");
}

// ONLY COMPLETED BOOKINGS CAN BE REVIEWED
if ($booking["status"] !== "completed") {
    die("Only completed bookings can be reviewed.");
}

// CHECK EXISTING REVIEW
$check_stmt = $conn->prepare(
    "SELECT review_id
     FROM review
     WHERE booking_id = ?
     AND customer_id = ?"
);

$check_stmt->bind_param("ii", $booking_id, $customer_id);
$check_stmt->execute();

$existing_review = $check_stmt->get_result()->fetch_assoc();
$check_stmt->close();

if ($existing_review) {
    die("You have already submitted a review for this booking.");
}

// HANDLE REVIEW SUBMISSION
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $rating = (int)($_POST["rating"] ?? 0);
    $comment = trim($_POST["comment"] ?? "");

    if ($rating < 1 || $rating > 5) {

        $message = "Please select a rating between 1 and 5 stars.";

    } elseif (strlen($comment) > 5000) {

        $message = "Your comment must not exceed 5000 characters.";

    } else {

        $insert_sql = "
            INSERT INTO review
            (customer_id, booking_id, rating, comment)
            VALUES (?, ?, ?, ?)
        ";

        $insert_stmt = $conn->prepare($insert_sql);

        $insert_stmt->bind_param(
            "iiis",
            $customer_id,
            $booking_id,
            $rating,
            $comment
        );

        if ($insert_stmt->execute()) {

            $insert_stmt->close();

            header("Location: my_bookings.php?review=success");
            exit();

        } else {

            $message = "Unable to submit your review. Please try again.";

            $insert_stmt->close();
        }
    }
}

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

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Write Review | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700;800&family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&display=swap"
          rel="stylesheet">

    <style>

        :root {
            --cream: #F5EEE5;
            --soft-cream: #FFFAF0;
            --olive: #65613F;
            --green: #8D8B4C;
            --yellow: #C1BC77;
            --pink: #F7DDD5;
            --brown: #6B403B;
            --muted: #8B7772;
            --border: #EAE1DC;
            --white: #FFFFFF;
            --dusty-rose: #D8A4AF;
        
    --burgundy: #55201d;
    --sage: #8d9366;
    --blue: #d9dce5;
    --line: #eadfce;}

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background-color: var(--cream);
            background-image: repeating-linear-gradient(
                90deg,
                rgba(255, 255, 255, 0.16) 0px,
                rgba(255, 255, 255, 0.16) 40px,
                rgba(225, 213, 198, 0.10) 40px,
                rgba(225, 213, 198, 0.10) 80px
            );
            background-attachment: fixed;
            color: var(--brown);
            font-family: 'Nunito', sans-serif;
        }

        a {
            text-decoration: none;
        }

        /* NAVIGATION */
        .page-navbar {
            background: var(--soft-cream);
            min-height: 85px;
            padding: 14px 5%;
            display: flex;
            align-items: center;
            justify-content: flex-start;
            box-shadow: 0 3px 15px rgba(107, 64, 59, 0.07);
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .navbar-brand {
            color: var(--brown) !important;
            font-family: 'Caveat', cursive;
            font-size: 34px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .navbar-brand i {
            font-size: 27px;
        }

        /* MAIN CONTENT */
        .page-container {
            max-width: 850px;
            margin: auto;
            padding: 50px 5% 70px;
        }

        /* PAGE HEADER */
        .page-heading {
            margin-bottom: 28px;
        }

        .page-heading h1 {
            font-family: 'Caveat', cursive;
            font-size: clamp(36px, 4vw, 48px);
            font-weight: 700;
            color: var(--brown);
            margin-bottom: 8px;
        }

        .page-heading p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
            margin: 0;
        }

        /* ALERT */
        .custom-alert {
            border: none;
            border-radius: 11px;
            padding: 14px 16px;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 22px;
            background: var(--pink);
            color: #984E4B;
        }

        /* BOOKING INFORMATION CARD */
        .booking-card,
        .review-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 27px;
            box-shadow: 0 7px 25px rgba(107, 64, 59, 0.06);
        }

        .booking-card {
            margin-bottom: 22px;
        }

        .card-heading {
            display: flex;
            align-items: center;
            gap: 12px;
            padding-bottom: 19px;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border);
        }

        .heading-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            background: var(--pink);
            color: var(--brown);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .card-heading h4 {
            color: var(--brown);
            font-size: 16px;
            font-weight: 800;
            margin: 0 0 4px;
        }

        .card-heading p {
            color: var(--muted);
            font-size: 11px;
            margin: 0;
        }

        /* BOOKING DETAILS */
        .booking-details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px 25px;
        }

        .detail-label {
            display: block;
            color: var(--muted);
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .5px;
            margin-bottom: 5px;
        }

        .detail-value {
            color: var(--brown);
            font-size: 13px;
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .detail-value i {
            color: var(--green);
            margin-right: 5px;
        }

        /* REVIEW FORM */
        .form-label {
            color: var(--brown);
            font-size: 12px;
            font-weight: 800;
            margin-bottom: 10px;
        }

        /* STAR RATING */
        .rating {
            display: flex;
            flex-direction: row-reverse;
            justify-content: flex-end;
            gap: 8px;
            width: fit-content;
        }

        .rating input {
            display: none;
        }

        .rating label {
            font-size: 42px;
            color: #D8D0C8;
            cursor: pointer;
            transition: color .2s, transform .2s;
            line-height: 1;
        }

        .rating label:hover,
        .rating label:hover ~ label,
        .rating input:checked ~ label {
            color: #D6A84F;
        }

        .rating label:hover {
            transform: scale(1.12);
        }

        .rating-hint {
            color: var(--muted);
            font-size: 11px;
            margin-top: 9px;
        }

        /* TEXTAREA */
        .form-control {
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #FFFEFC;
            color: var(--brown);
            padding: 12px 14px;
            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            transition: .2s;
        }

        .form-control:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(141, 139, 76, 0.12);
            background: var(--white);
        }

        textarea.form-control {
            min-height: 140px;
            resize: vertical;
            line-height: 1.7;
        }

        .form-hint {
            color: var(--muted);
            font-size: 10px;
            margin-top: 7px;
        }

        /* INFORMATION NOTICE */
        .info-notice {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            background: var(--soft-cream);
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 14px 15px;
            color: var(--brown);
            font-size: 11px;
            line-height: 1.7;
            margin-top: 23px;
        }

        .info-notice i {
            color: var(--green);
            font-size: 17px;
            flex-shrink: 0;
        }

        /* SUBMIT BUTTON */
        .submit-button {
            width: 100%;
            min-height: 49px;
            background: var(--olive);
            border: 1px solid var(--olive);
            border-radius: 11px;
            color: var(--white);
            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            font-weight: 800;
            margin-top: 23px;
            transition: .2s;
        }

        .submit-button:hover {
            background: var(--green);
            border-color: var(--green);
            color: var(--white);
            transform: translateY(-1px);
        }

        .submit-button i {
            margin-right: 7px;
        }

        /* RESPONSIVE */
        @media (max-width: 768px) {

            .page-navbar {
                min-height: 72px;
                padding: 12px 5%;
            }

            .navbar-brand {
                font-size: 29px;
            }

            .page-container {
                padding: 35px 4% 50px;
            }

            .page-heading h1 {
                font-size: 38px;
            }

            .booking-card,
            .review-card {
                padding: 22px 19px;
            }

        }

        @media (max-width: 480px) {

            .page-heading h1 {
                font-size: 34px;
            }

            .page-heading p {
                font-size: 12px;
            }

            .booking-card,
            .review-card {
                padding: 19px 15px;
                border-radius: 15px;
            }

            .booking-details {
                grid-template-columns: 1fr;
                gap: 14px;
            }

            .rating label {
                font-size: 38px;
            }

        }

    
        /* EASEHOME CUSTOMER ANNOUNCEMENT BAR: slow continuous right-to-left loop */
        .customer-announcement {
            width: 100%; height: 36px; min-height: 36px; overflow: hidden;
            background: linear-gradient(90deg, #4B2A24, #65483F 55%, #49677F);
            color: #FFF9F2; font-family: 'Nunito', sans-serif; font-size: 10px;
            font-weight: 800; letter-spacing: .25px; white-space: nowrap;
        }
        .customer-announcement-track {
            display: flex; width: 200%; height: 36px;
            animation: easehomeCustomerAnnouncement 36s linear infinite;
            will-change: transform;
        }
        .customer-announcement-group {
            display: grid; grid-template-columns: 1fr 1fr 1fr; align-items: center;
            gap: 16px; flex: 0 0 50%; width: 50%; height: 36px; padding: 0 5.2%;
        }
        .customer-announcement-item {
            display: flex; align-items: center; gap: 8px; min-width: 0; white-space: nowrap;
        }
        .customer-announcement-item:first-child { justify-content: flex-start; }
        .customer-announcement-item.center { justify-content: center; text-align: center; }
        .customer-announcement-item.right { justify-content: flex-end; text-align: right; }
        .customer-announcement-item i { color: #DCEAF5; font-size: 13px; flex: 0 0 auto; }
        @keyframes easehomeCustomerAnnouncement { from { transform: translateX(0); } to { transform: translateX(-50%); } }
        @media (max-width: 900px) {
            .customer-announcement-group { padding: 0 22px; gap: 12px; }
            .customer-announcement-item.right { display: none; }
        }
        @media (max-width: 600px) {
            .customer-announcement-group { padding: 0 14px; gap: 10px; grid-template-columns: 1fr 1fr; }
            .customer-announcement-item { gap: 6px; }
            .customer-announcement-item.center { display: none; }
        }

/* EASEHOME CUSTOMER DASHBOARD-ALIGNED WRITE REVIEW REDESIGN */
:root {
    --eh-cream:#fff7e9; --eh-paper:#fffdf8; --eh-burgundy:#55201d;
    --eh-ink:#542b27; --eh-muted:#8b7068; --eh-pink:#e9c7c5;
    --eh-dusty:#bd8589; --eh-butter:#e9ddaf; --eh-sage:#8d9366;
    --eh-blue:#d9dce5; --eh-line:#eadfce;
    --eh-shadow:0 8px 24px rgba(85,32,29,.07);
}
html,body{margin:0;min-height:100%;background:var(--eh-cream)!important;color:var(--eh-ink);font-family:'Nunito',sans-serif;overflow-x:hidden}
body{background-image:radial-gradient(circle at 8% 25%,rgba(233,199,197,.24),transparent 24%),radial-gradient(circle at 92% 55%,rgba(217,220,229,.38),transparent 27%)!important;background-attachment:fixed}
a{text-decoration:none}
.customer-announcement{height:36px;min-height:36px;overflow:hidden;background:linear-gradient(90deg,#55201d,#76504a 52%,#65738a);color:#fff9f2;font-size:10px;font-weight:800;letter-spacing:.25px;white-space:nowrap}
.customer-announcement-track{display:flex;width:200%;height:36px;animation:ehReviewTicker 36s linear infinite}
.customer-announcement-group{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:center;gap:16px;flex:0 0 50%;width:50%;height:36px;padding:0 5.2%}
.customer-announcement-item{display:flex;align-items:center;gap:8px;min-width:0;white-space:nowrap}
.customer-announcement-item:first-child{justify-content:flex-start}
.customer-announcement-item.center{justify-content:center;text-align:center}
.customer-announcement-item.right{justify-content:flex-end;text-align:right}
.customer-announcement-item i{color:#dfe5f0;font-size:13px;flex:0 0 auto}
@keyframes ehReviewTicker{from{transform:translateX(0)}to{transform:translateX(-50%)}}
.dashboard-layout{width:100%;min-height:100vh}
.topbar{position:sticky;top:0;z-index:1050;display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;width:100%;min-height:68px;padding:10px 5.2%;background:rgba(255,247,233,.98);border-bottom:1px solid rgba(85,32,29,.18);box-shadow:0 3px 12px rgba(85,32,29,.045)}
.nav-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;color:var(--eh-burgundy);white-space:nowrap}
.nav-brand i{font-size:22px}.nav-brand span{font-family:'Caveat',cursive;font-size:34px;font-weight:700;line-height:1;color:var(--eh-burgundy)}
.center-nav{display:flex;justify-content:center;align-items:center;gap:clamp(14px,2.2vw,30px);white-space:nowrap}
.center-nav a{position:relative;color:var(--eh-burgundy);font-size:10px;font-weight:900;letter-spacing:.45px;text-transform:uppercase}
.center-nav a:hover,.center-nav a.active{color:var(--eh-sage)}
.center-nav a.active:after{content:"";position:absolute;left:0;right:0;bottom:-9px;height:2px;background:var(--eh-dusty)}
.top-actions{display:flex;justify-content:flex-end;align-items:center;gap:9px}
.top-actions a{display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%;background:var(--eh-pink);color:var(--eh-burgundy);font-size:15px;transition:.2s}
.top-actions a:hover{background:var(--eh-blue);color:var(--eh-burgundy)}
.page-container{width:min(1040px,90%);max-width:none;margin:0 auto;padding:44px 0 65px}
.page-heading{position:relative;display:flex;align-items:center;justify-content:space-between;gap:24px;min-height:190px;padding:34px 42px;margin-bottom:25px;overflow:hidden;background:var(--eh-paper);border:1px solid var(--eh-line);box-shadow:var(--eh-shadow)}
.page-heading:after{content:"✳";position:absolute;right:7%;top:4px;font-size:155px;line-height:1;color:rgba(189,133,137,.14);transform:rotate(14deg);pointer-events:none}
.page-heading:before{content:"";position:absolute;right:17%;bottom:-75px;width:210px;height:210px;border-radius:50%;background:rgba(217,220,229,.55)}
.page-heading h1{position:relative;z-index:1;margin:0 0 9px;color:var(--eh-burgundy);font-family:'Playfair Display',Georgia,serif;font-size:clamp(34px,4vw,48px);font-weight:500;line-height:1.1}
.page-heading p{position:relative;z-index:1;max-width:520px;margin:0;color:var(--eh-muted);font-size:12px;line-height:1.8}
.page-heading:after{z-index:0}
.page-heading .heading-kicker{display:block;margin-bottom:10px;color:var(--eh-sage);font-size:9px;font-weight:900;letter-spacing:1.7px;text-transform:uppercase}
.page-heading .heading-side{position:relative;z-index:1;display:flex;align-items:center;justify-content:center;width:105px;height:105px;flex:0 0 105px;border:1px solid rgba(189,133,137,.5);border-radius:50%;background:var(--eh-pink);color:var(--eh-burgundy);font-size:39px;box-shadow:0 8px 18px rgba(85,32,29,.08)}
.booking-card,.review-card{position:relative;background:var(--eh-paper)!important;border:1px solid var(--eh-line)!important;border-radius:3px!important;padding:28px 31px!important;box-shadow:var(--eh-shadow)!important}
.booking-card{margin-bottom:20px;border-top:4px solid var(--eh-sage)!important}
.review-card{border-top:4px solid var(--eh-dusty)!important}
.card-heading{display:flex;align-items:center;gap:13px;padding-bottom:18px;margin-bottom:20px;border-bottom:1px solid var(--eh-line)}
.heading-icon{width:43px;height:43px;border-radius:2px;background:var(--eh-blue)!important;color:var(--eh-burgundy)!important;display:flex;align-items:center;justify-content:center;font-size:19px}
.booking-card .heading-icon{background:var(--eh-butter)!important}
.review-card .heading-icon{background:var(--eh-pink)!important}
.card-heading h4{margin:0 0 4px;color:var(--eh-burgundy);font-family:'Playfair Display',Georgia,serif;font-size:20px;font-weight:600}
.card-heading p{margin:0;color:var(--eh-muted);font-size:10px}
.booking-details{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.booking-details>div{min-width:0;padding:15px 14px;background:#fbf6ec;border:1px solid var(--eh-line);border-left:3px solid var(--eh-dusty)}
.booking-details>div:nth-child(2){background:#f0f0f4;border-left-color:#8992a7}
.booking-details>div:nth-child(3){background:#f5f1df;border-left-color:var(--eh-sage)}
.booking-details>div:nth-child(4){background:#f8ece9;border-left-color:var(--eh-dusty)}
.detail-label{display:block;margin-bottom:7px;color:var(--eh-muted);font-size:8px;font-weight:900;letter-spacing:1px;text-transform:uppercase}
.detail-value{color:var(--eh-burgundy);font-size:12px;font-weight:900;overflow-wrap:anywhere}
.detail-value i{color:var(--eh-sage);margin-right:5px}
.form-label{margin-bottom:10px;color:var(--eh-burgundy);font-size:11px;font-weight:900;letter-spacing:.3px}
.rating{display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:9px;width:fit-content;padding:13px 17px;background:#fbf6ec;border:1px solid var(--eh-line)}
.rating input{display:none}
.rating label{font-size:39px;color:#d8d0c8;cursor:pointer;line-height:1;transition:color .2s,transform .2s}
.rating label:hover,.rating label:hover~label,.rating input:checked~label{color:#d4a64d}
.rating label:hover{transform:scale(1.12)}
.rating-hint,.form-hint{color:var(--eh-muted);font-size:10px;margin-top:9px}
.form-control{border:1px solid var(--eh-line)!important;border-radius:2px!important;background:#fffefa!important;color:var(--eh-ink)!important;padding:13px 15px!important;font-family:'Nunito',sans-serif;font-size:12px!important;box-shadow:none!important}
.form-control:focus{border-color:var(--eh-sage)!important;box-shadow:0 0 0 3px rgba(141,147,102,.14)!important}
textarea.form-control{min-height:145px;resize:vertical;line-height:1.8}
.info-notice{display:flex;align-items:flex-start;gap:12px;padding:15px 17px;margin-top:22px;background:#eef0f4;border:1px solid #d9dce5;border-left:4px solid #8992a7;border-radius:2px;color:var(--eh-ink);font-size:10px;line-height:1.8}
.info-notice i{color:#68758e;font-size:17px;flex-shrink:0}
.info-notice strong{color:var(--eh-burgundy);font-size:10px;letter-spacing:.5px;text-transform:uppercase}
.custom-alert{border:0!important;border-left:4px solid var(--eh-dusty)!important;border-radius:2px!important;padding:13px 16px!important;background:var(--eh-pink)!important;color:var(--eh-burgundy)!important;font-size:11px;font-weight:800}
.submit-button{width:100%;min-height:48px;margin-top:22px;border:1px solid var(--eh-burgundy)!important;border-radius:2px!important;background:var(--eh-burgundy)!important;color:#fff!important;font-family:'Nunito',sans-serif;font-size:10px!important;font-weight:900!important;letter-spacing:1px;text-transform:uppercase;transition:.2s}
.submit-button:hover{background:var(--eh-sage)!important;border-color:var(--eh-sage)!important;color:#fff!important;transform:translateY(-1px)}
.dashboard-footer{padding:17px 0 22px!important;margin-top:20px;border-top:1px solid var(--eh-line);color:var(--eh-muted);font-size:8px;letter-spacing:1px;text-align:center}
@media(max-width:900px){.topbar{display:flex;flex-wrap:wrap;justify-content:space-between;gap:12px}.center-nav{order:3;width:100%;flex-wrap:wrap;gap:13px 20px}.booking-details{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){.customer-announcement-group{grid-template-columns:1fr 1fr;padding:0 14px;gap:10px}.customer-announcement-item.center,.customer-announcement-item.right{display:none}.page-container{width:92%;padding:25px 0 42px}.page-heading{min-height:0;padding:27px 22px}.page-heading .heading-side{width:68px;height:68px;flex-basis:68px;font-size:27px}.page-heading h1{font-size:33px}.booking-card,.review-card{padding:21px 17px!important}.booking-details{grid-template-columns:1fr 1fr;gap:8px}.booking-details>div{padding:12px 10px}.rating label{font-size:34px}}


/* EXACT SHARED CUSTOMER NAVIGATION + FOOTER, MATCHED TO SUBMIT COMPLAINT */
.topbar{position:sticky!important;top:0!important;z-index:1050!important;display:grid!important;grid-template-columns:1fr auto 1fr!important;align-items:center!important;gap:24px!important;width:100%!important;min-height:72px!important;padding:8px 4.3%!important;margin:0!important;background:#FFF8EB!important;border-bottom:1px solid rgba(85,32,29,.16)!important;box-shadow:none!important}
.nav-brand{display:inline-flex!important;align-items:center!important;gap:8px!important;width:fit-content!important;margin:0!important;color:var(--eh-burgundy)!important;font-family:'Caveat',cursive!important;font-size:35px!important;font-weight:700!important;line-height:1!important;white-space:nowrap!important}
.nav-brand i{font-size:22px!important;color:var(--eh-burgundy)!important}
.center-nav{display:flex!important;justify-content:center!important;align-items:center!important;gap:clamp(20px,2.1vw,34px)!important;white-space:nowrap!important}
.center-nav a{position:relative!important;display:inline-flex!important;align-items:center!important;padding:10px 0!important;color:var(--eh-burgundy)!important;font-family:'Nunito',sans-serif!important;font-size:11px!important;font-weight:900!important;letter-spacing:.55px!important;line-height:1!important;text-transform:uppercase!important;text-decoration:none!important}
.center-nav a:hover{color:var(--eh-sage)!important}.center-nav a.active{color:var(--eh-burgundy)!important}
.center-nav a.active:after{content:'';position:absolute;left:0;right:0;bottom:-9px;height:2px;background:var(--eh-dusty)}
.top-actions{display:flex!important;align-items:center!important;justify-content:flex-end!important;gap:18px!important;margin:0!important;padding:0!important}
.top-actions .top-icon{position:relative!important;display:inline-flex!important;align-items:center!important;justify-content:center!important;width:24px!important;height:30px!important;min-width:24px!important;padding:0!important;border:0!important;border-radius:0!important;background:transparent!important;color:var(--eh-burgundy)!important;font-size:15px!important;text-decoration:none!important}
.top-actions .top-icon:hover{background:transparent!important;color:#A45C55!important}
.dashboard-footer{width:100%!important;margin-top:15px!important;padding:19px 10px 22px!important;background:rgba(255,248,237,.7)!important;border-top:1px solid var(--eh-line)!important;color:var(--eh-muted)!important;font-size:9px!important;letter-spacing:1.1px!important;text-align:center!important}
@media(max-width:900px){.topbar{display:flex!important;flex-wrap:wrap!important;justify-content:space-between!important;padding:11px 18px!important}.center-nav{order:3!important;width:100%!important;justify-content:center!important;flex-wrap:wrap!important;gap:12px 20px!important;padding:5px 0 3px!important}.top-actions{margin-left:auto!important}}
@media(max-width:600px){.nav-brand{font-size:30px!important}.center-nav{gap:10px 14px!important}.center-nav a{font-size:9px!important}.top-actions{gap:4px!important}}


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


.dashboard-footer {
    width:91%; margin:8px auto 0; padding:14px 10px 17px;
    border-top:1px solid var(--line); color:var(--muted);
    text-align:center; font-size:9px; letter-spacing:1.1px;
}

/* Exact final navigation and footer rules copied from complaint.php */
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
.nav-brand span {
    font-family: 'Caveat', cursive !important;
    font-size: 34px !important;
    font-weight: 700 !important;
}
.center-nav { gap: clamp(14px, 2.2vw, 30px) !important; }
.center-nav a {
    color: #55201d !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    letter-spacing: .45px !important;
    text-transform: uppercase !important;
}
.center-nav a:hover, .center-nav a.active { color: #8d9366 !important; }
.center-nav a.active::after { background: #bd8589 !important; }
.top-actions { display:flex !important; align-items:center !important; justify-content:flex-end !important; gap:18px !important; }
.top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 24px !important;
    height: 30px !important;
    min-width: 24px !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: transparent !important;
    color: #55201d !important;
    font-size: 15px !important;
}
.top-icon:hover { background: transparent !important; color: #a45c55 !important; }
.top-icon .badge {
    position: absolute !important;
    top: -8px !important;
    right: -8px !important;
    min-width: 19px !important;
    height: 19px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 0 4px !important;
    border: 2px solid #fff8eb !important;
    border-radius: 50% !important;
    background: #e63946 !important;
    color: #fff !important;
    font-size: 10px !important;
    font-weight: 900 !important;
}
.dashboard-footer {
    width: 100% !important;
    margin: 15px auto 0 !important;
    padding: 19px 10px 22px !important;
    border-top: 1px solid #eadfce !important;
    background: transparent !important;
    color: #8b7068 !important;
    text-align: center !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    font-weight: 400 !important;
    letter-spacing: 1.1px !important;
}
@media (max-width: 900px) {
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


/* FINAL EXACT REFERENCE OVERRIDES */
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

    



/* Exact footer styling from complaint.php */
.dashboard-footer {
    width: 100% !important;
    margin: 15px 0 0 !important;
    padding: 19px 10px 22px !important;
    border-top: 1px solid #EADFCF !important;
    color: #8B7068 !important;
    background: transparent !important;
    text-align: center !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 9px !important;
    font-weight: 400 !important;
    letter-spacing: .8px !important;
}


/* FINAL SHARED CUSTOMER HEADER: aligned to the supplied customer-page reference */
body::before{
 content:"";position:fixed;top:0;left:0;right:0;height:6px;z-index:2000;
 pointer-events:none;background:linear-gradient(90deg,#55201d 0%,#65738a 100%);
}
.topbar{
 position:sticky!important;top:6px!important;z-index:1050!important;
 display:grid!important;grid-template-columns:1fr auto 1fr!important;
 align-items:center!important;gap:24px!important;width:100%!important;
 min-height:70px!important;padding:8px 4.3%!important;margin:0!important;
 background:#fffdf9!important;border-bottom:1px solid #eadfce!important;
 box-shadow:none!important;
}
.nav-brand{
 display:inline-flex!important;align-items:center!important;gap:9px!important;
 width:fit-content!important;margin:0!important;padding:0!important;
 color:#55201d!important;text-decoration:none!important;
}
.nav-brand i{font-size:22px!important;color:#55201d!important}
.nav-brand span{
 font-family:'Caveat',cursive!important;font-size:36px!important;
 font-weight:700!important;line-height:1!important;color:#55201d!important;
}
.center-nav{
 display:flex!important;justify-content:center!important;align-items:center!important;
 flex-wrap:nowrap!important;gap:clamp(22px,2.2vw,39px)!important;
 width:auto!important;margin:0!important;padding:0!important;white-space:nowrap!important;
}
.center-nav a{
 position:relative!important;display:inline-flex!important;align-items:center!important;
 padding:12px 0!important;margin:0!important;background:transparent!important;
 color:#55201d!important;font-family:'Nunito',sans-serif!important;
 font-size:11px!important;font-weight:900!important;letter-spacing:.55px!important;
 line-height:1!important;text-transform:uppercase!important;text-decoration:none!important;
}
.center-nav a:hover{color:#8d9366!important}
.center-nav a.active{color:#55201d!important}
.center-nav a.active::after{
 content:""!important;position:absolute!important;left:0!important;right:0!important;
 bottom:0!important;height:3px!important;background:#bd8589!important;
}
.top-actions{
 display:flex!important;align-items:center!important;justify-content:flex-end!important;
 gap:22px!important;margin:0!important;padding:0!important;
}
.top-actions .top-icon{
 position:relative!important;display:inline-flex!important;align-items:center!important;
 justify-content:center!important;width:40px!important;height:40px!important;
 min-width:40px!important;padding:0!important;border:0!important;border-radius:50%!important;
 background:#e7c9c5!important;color:#55201d!important;font-size:16px!important;
 text-decoration:none!important;box-shadow:none!important;
}
.top-actions .top-icon:hover{background:#c8d9e8!important;color:#4b2a24!important}
.top-actions .top-icon .badge{
 position:absolute!important;top:-5px!important;right:-5px!important;
 left:auto!important;transform:none!important;min-width:20px!important;height:20px!important;
 display:flex!important;align-items:center!important;justify-content:center!important;
 padding:0 5px!important;border:2px solid #fffdf9!important;border-radius:50%!important;
 background:#e63946!important;color:white!important;font-size:10px!important;
}
@media(max-width:900px){
 .topbar{display:flex!important;flex-wrap:wrap!important;justify-content:space-between!important;padding:10px 18px!important}
 .center-nav{order:3!important;width:100%!important;justify-content:center!important;flex-wrap:wrap!important;gap:12px 20px!important;padding:5px 0 3px!important}
 .top-actions{margin-left:auto!important;gap:12px!important}
}


/* FINAL CUSTOMER NAVIGATION MATCH: based on supplied dashboard screenshot */
.topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    display: grid !important;
    grid-template-columns: 1fr auto 1fr !important;
    align-items: center !important;
    gap: 24px !important;
    width: 100% !important;
    min-height: 71px !important;
    height: 71px !important;
    padding: 6px 4.3% !important;
    margin: 0 !important;
    box-sizing: border-box !important;
    background: #fffcf8 !important;
    border-top: 0 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
.topbar::before {
    content: "" !important;
    position: absolute !important;
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    height: 5px !important;
    background: linear-gradient(90deg, #55201d 0%, #76504a 48%, #65738a 100%) !important;
}
.nav-brand {
    display: inline-flex !important;
    align-items: center !important;
    justify-self: start !important;
    gap: 9px !important;
    width: fit-content !important;
    margin: 0 !important;
    padding-top: 4px !important;
    color: #55201d !important;
    font-family: 'Caveat', cursive !important;
    font-size: 35px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
    white-space: nowrap !important;
    text-decoration: none !important;
}
.nav-brand i {
    color: #55201d !important;
    font-family: bootstrap-icons !important;
    font-size: 21px !important;
}
.nav-brand span { font-family: 'Caveat', cursive !important; font-size: 35px !important; }
.center-nav {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    justify-self: center !important;
    gap: clamp(22px, 2vw, 36px) !important;
    height: 100% !important;
    margin: 0 !important;
    padding: 5px 0 0 !important;
    white-space: nowrap !important;
}
.center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    height: 100% !important;
    padding: 0 0 1px !important;
    color: #55201d !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    letter-spacing: .55px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
}
.center-nav a:hover { color: #65738a !important; }
.center-nav a.active { color: #65738a !important; }
.center-nav a.active::after {
    content: "" !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    height: 2px !important;
    background: #bd8589 !important;
}
.top-actions {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    justify-self: end !important;
    gap: 13px !important;
    margin: 0 !important;
    padding: 4px 0 0 !important;
}
.top-actions .top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 39px !important;
    height: 39px !important;
    min-width: 39px !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e9c7c5 !important;
    color: #55201d !important;
    font-size: 16px !important;
    line-height: 1 !important;
    text-decoration: none !important;
    box-shadow: none !important;
}
.top-actions .top-icon i { color: #55201d !important; font-size: 16px !important; }
.top-actions .top-icon .badge {
    position: absolute !important;
    top: -5px !important;
    right: -4px !important;
    left: auto !important;
    transform: none !important;
    min-width: 21px !important;
    height: 21px !important;
    padding: 3px 5px !important;
    border: 2px solid #fffcf8 !important;
    border-radius: 50% !important;
    background: #e63946 !important;
    color: #fff !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    line-height: 13px !important;
}
@media (max-width: 900px) {
    .topbar { gap: 12px !important; padding-left: 3% !important; padding-right: 3% !important; }
    .center-nav { gap: 16px !important; }
    .center-nav a { font-size: 9px !important; }
}
@media (max-width: 760px) {
    .topbar { height: auto !important; min-height: 71px !important; display: flex !important; flex-wrap: wrap !important; justify-content: space-between !important; padding: 8px 18px !important; }
    .center-nav { order: 3 !important; width: 100% !important; height: 34px !important; flex-wrap: wrap !important; gap: 12px 18px !important; padding: 0 !important; }
    .top-actions { margin-left: auto !important; }
}



/* FINAL SHARED CUSTOMER COMPONENTS: exact complaint.php reference */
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

/* Footer copied from complaint.php */
.dashboard-footer {
    width: 100%;
    margin: 15px 0 0;
    padding: 19px 10px 22px;
    border-top: 1px solid #E1D3C9;
    color: #88756E;
    text-align: center;
    font-family: 'Nunito', sans-serif;
    font-size: 9px;
    letter-spacing: .8px;
}


/* FINAL VISUAL MATCH: customer navigation from the supplied screenshot */
header.topbar {
    position: relative !important;
    top: auto !important;
    display: grid !important;
    grid-template-columns: minmax(250px, 1fr) auto minmax(250px, 1fr) !important;
    align-items: center !important;
    column-gap: 28px !important;
    width: 100% !important;
    height: 86px !important;
    min-height: 86px !important;
    padding: 4px 4.35% 0 !important;
    margin: 0 !important;
    background: #fffcf8 !important;
    border: 0 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
    box-sizing: border-box !important;
}
header.topbar::before {
    content: "" !important;
    position: absolute !important;
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    height: 4px !important;
    background: linear-gradient(90deg, #55201d 0%, #76504a 52%, #65738a 100%) !important;
}
header.topbar .nav-brand {
    justify-self: start !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 9px !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #4b2a24 !important;
    text-decoration: none !important;
    white-space: nowrap !important;
}
header.topbar .nav-brand span {
    display: inline-block !important;
    margin: 0 !important;
    color: #4b2a24 !important;
    font-family: 'Caveat', cursive !important;
    font-size: 37px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
header.topbar .nav-brand i {
    display: inline-block !important;
    color: #4b2a24 !important;
    font-size: 21px !important;
    line-height: 1 !important;
}
header.topbar .center-nav {
    justify-self: center !important;
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: center !important;
    gap: clamp(25px, 2.1vw, 40px) !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
    white-space: nowrap !important;
}
header.topbar .center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    height: 82px !important;
    margin: 0 !important;
    padding: 0 0 1px !important;
    color: #4b2a24 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    letter-spacing: .55px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
}
header.topbar .center-nav a:hover,
header.topbar .center-nav a.active {
    color: #49677f !important;
}
header.topbar .center-nav a.active::after {
    content: "" !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 8px !important;
    height: 2px !important;
    background: #a96f68 !important;
}
header.topbar .top-actions {
    justify-self: end !important;
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 13px !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
}
header.topbar .top-actions .top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 39px !important;
    height: 39px !important;
    min-width: 39px !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e7c9c5 !important;
    color: #4b2a24 !important;
    font-size: 16px !important;
    line-height: 1 !important;
    text-decoration: none !important;
    box-shadow: none !important;
}
header.topbar .top-actions .top-icon:hover {
    background: #c8d9e8 !important;
    color: #4b2a24 !important;
}
header.topbar .top-actions .top-icon .badge {
    position: absolute !important;
    top: -4px !important;
    right: -4px !important;
    left: auto !important;
    transform: none !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    min-width: 21px !important;
    height: 21px !important;
    padding: 0 5px !important;
    border: 2px solid #fffcf8 !important;
    border-radius: 50% !important;
    background: #e63745 !important;
    color: #fff !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    line-height: 1 !important;
}
@media (max-width: 1050px) {
    header.topbar {
        grid-template-columns: auto 1fr auto !important;
        column-gap: 18px !important;
        padding-left: 3% !important;
        padding-right: 3% !important;
    }
    header.topbar .center-nav { gap: 17px !important; }
    header.topbar .center-nav a { font-size: 9px !important; }
    header.topbar .nav-brand span { font-size: 33px !important; }
    header.topbar .top-actions { gap: 8px !important; }
}
@media (max-width: 760px) {
    header.topbar {
        height: auto !important;
        min-height: 0 !important;
        grid-template-columns: 1fr auto !important;
        row-gap: 10px !important;
        padding: 14px 4% 10px !important;
    }
    header.topbar .nav-brand span { font-size: 32px !important; }
    header.topbar .center-nav {
        grid-column: 1 / -1 !important;
        grid-row: 2 !important;
        justify-self: center !important;
        flex-wrap: wrap !important;
        width: 100% !important;
        gap: 12px 20px !important;
    }
    header.topbar .center-nav a { height: 30px !important; font-size: 9px !important; }
    header.topbar .center-nav a.active::after { bottom: 0 !important; }
    header.topbar .top-actions .top-icon { width: 35px !important; height: 35px !important; min-width: 35px !important; }
}

</style>


<style>
/* Bold blue hero treatment: color-only change, preserving the existing layout */
.page-heading {
    background: linear-gradient(125deg, #49677f 0%, #3d5a72 58%, #344f66 100%) !important;
    border: 1px solid #344f66 !important;
    border-left: 6px solid #e9ddaf !important;
    box-shadow: 0 12px 28px rgba(52, 79, 102, .20) !important;
}
.page-heading::before {
    display: block !important;
    background: rgba(255, 255, 255, .09) !important;
}
.page-heading::after {
    display: block !important;
    color: rgba(255, 255, 255, .09) !important;
}
.page-heading h1 { color: #fffdf8 !important; }
.page-heading p { color: rgba(255, 253, 248, .88) !important; }
.page-heading .heading-kicker { color: #e9ddaf !important; }
.page-heading .heading-side {
    background: #e9ddaf !important;
    border-color: rgba(255, 253, 248, .58) !important;
    color: #344f66 !important;
    box-shadow: 0 9px 22px rgba(24, 42, 57, .20) !important;
}
</style>

<style>


/* REVIEW FORM REDESIGN: balanced rating and comment panels */
.review-card{
    padding:30px 34px 32px!important;
    border-top:5px solid var(--eh-dusty)!important;
    border-radius:10px!important;
    background:linear-gradient(145deg,#fffdf8 0%,#fffaf2 100%)!important;
}
.review-card .card-heading{
    align-items:center!important;
    gap:16px!important;
    padding-bottom:22px!important;
    margin-bottom:25px!important;
    border-bottom:1px solid #eadfce!important;
}
.review-card .heading-icon{
    width:54px!important;height:54px!important;flex:0 0 54px!important;
    border-radius:16px!important;
    background:linear-gradient(145deg,#e9c7c5,#f3dfd8)!important;
    color:#55201d!important;font-size:21px!important;
    box-shadow:0 5px 13px rgba(85,32,29,.08)!important;
}
.review-card .card-heading h4{font-size:24px!important;letter-spacing:-.35px!important}
.review-card .card-heading p{font-size:11px!important}
.review-card form{
    display:grid!important;
    grid-template-columns:minmax(245px,.34fr) minmax(0,1fr)!important;
    gap:20px 22px!important;
    align-items:stretch!important;
}
.review-card form>.mb-4,
.review-card form>.mb-3{margin:0!important;min-width:0!important}
.review-card form>.mb-4{
    padding:21px 20px!important;
    border:1px solid #eadfce!important;
    border-radius:12px!important;
    background:#fbf6ec!important;
}
.review-card form>.mb-3{
    padding:21px 21px 17px!important;
    border:1px solid #e6e0d7!important;
    border-radius:12px!important;
    background:#fffefa!important;
}
.review-card .form-label{
    display:block!important;margin-bottom:15px!important;
    color:#55201d!important;font-size:12px!important;font-weight:900!important;
}
.review-card .rating{
    display:flex!important;flex-direction:row-reverse!important;
    justify-content:flex-end!important;gap:5px!important;
    width:100%!important;padding:12px 10px!important;
    border:1px solid #eadfce!important;border-radius:9px!important;
    background:#fffdf8!important;
}
.review-card .rating label{font-size:37px!important;line-height:1!important;color:#d8d0c8!important}
.review-card .rating label:hover,
.review-card .rating label:hover~label,
.review-card .rating input:checked~label{color:#d2a34a!important}
.review-card .rating-hint{display:block!important;margin-top:13px!important;font-size:10px!important;line-height:1.6!important;color:#8b7068!important}
.review-card textarea.form-control{
    min-height:155px!important;height:calc(100% - 34px)!important;
    border:1px solid #eadfce!important;border-radius:9px!important;
    background:#fffdf8!important;padding:15px 16px!important;
    font-size:12px!important;line-height:1.8!important;
}
.review-card textarea.form-control:focus{border-color:#8d9366!important;box-shadow:0 0 0 3px rgba(141,147,102,.13)!important}
.review-card .form-hint{display:block!important;margin-top:9px!important;font-size:10px!important}
.review-card .info-notice{
    grid-column:1/-1!important;align-self:stretch!important;
    margin:0!important;padding:16px 19px!important;
    border:1px solid #d9dce5!important;border-left:5px solid #8d9366!important;
    border-radius:12px!important;background:linear-gradient(100deg,#f5f3eb,#f1f2f6)!important;
    color:#542b27!important;font-size:11px!important;line-height:1.8!important;
}
.review-card .info-notice i{color:#8d9366!important;font-size:19px!important;margin-top:2px!important}
.review-card .info-notice strong{display:inline-block!important;margin-bottom:2px!important;color:#55201d!important;font-size:10px!important;letter-spacing:.8px!important}
.review-card .submit-button{
    grid-column:1/-1!important;margin:0!important;min-height:54px!important;
    border:1px solid #55201d!important;border-radius:11px!important;
    background:#55201d!important;color:#fffdf8!important;
    font-size:11px!important;letter-spacing:1px!important;
    box-shadow:0 7px 16px rgba(85,32,29,.13)!important;
}
.review-card .submit-button:hover{background:#8d9366!important;border-color:#8d9366!important;transform:translateY(-2px)!important}
@media(max-width:700px){
    .review-card{padding:23px 19px!important}
    .review-card form{grid-template-columns:1fr!important;gap:15px!important}
    .review-card form>.mb-4,.review-card form>.mb-3{padding:17px!important}
    .review-card textarea.form-control{height:auto!important;min-height:145px!important}
    .review-card .card-heading h4{font-size:21px!important}
}
@media(max-width:420px){
    .review-card .heading-icon{width:46px!important;height:46px!important;flex-basis:46px!important}
    .review-card .card-heading{gap:12px!important}
    .review-card .card-heading h4{font-size:19px!important}
    .review-card .rating{gap:2px!important}
    .review-card .rating label{font-size:33px!important}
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



<!-- NAVIGATION -->
<div class="dashboard-layout">
<!-- NAVIGATION - SAME STRUCTURE AS DASHBOARD.PHP -->
<header class="topbar">

    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="center-nav" aria-label="Customer navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_requests.php">My Requests</a>
        <a href="my_bookings.php" class="active" aria-current="page">My Bookings</a>
        <a href="view_quotations.php">Quotations</a>
        <a href="submit_complaint.php">Complaints</a>
    </nav>

    <div class="top-actions">
        <!-- NOTIFICATIONS DROPDOWN -->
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
                                            <input type="hidden" name="booking_id" value="<?php echo (int)$booking_id; ?>">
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

    <!-- PAGE HEADER -->
    <div class="page-heading">
        <div><span class="heading-kicker">CUSTOMER FEEDBACK · EASEHOME</span>
        <h1>Write a Review</h1>

        <p>
            Share your experience and help other customers
            make informed decisions.
        </p></div><div class="heading-side"><i class="bi bi-chat-heart"></i></div>
    </div>


    <!-- ERROR MESSAGE -->
    <?php if ($message !== ""): ?>

        <div class="alert custom-alert">

            <i class="bi bi-exclamation-circle-fill me-2"></i>

            <?php echo htmlspecialchars($message); ?>

        </div>

    <?php endif; ?>


    <!-- BOOKING INFORMATION -->
    <div class="booking-card">

        <div class="card-heading">

            <div class="heading-icon">
                <i class="bi bi-calendar-check"></i>
            </div>

            <div>

                <h4>Booking Information</h4>

                <p>
                    Review the completed service below.
                </p>

            </div>

        </div>


        <div class="booking-details">

            <div>

                <span class="detail-label">
                    Service Request ID
                </span>

                <div class="detail-value">
                    #SR<?php echo str_pad((string)(int)$booking["request_id"], 4, "0", STR_PAD_LEFT); ?>
                </div>

            </div>


            <div>

                <span class="detail-label">
                    Service
                </span>

                <div class="detail-value">
                    <?php echo htmlspecialchars($booking["category_name"]); ?>
                </div>

            </div>


            <div>

                <span class="detail-label">
                    Provider
                </span>

                <div class="detail-value">
                    <?php echo htmlspecialchars($booking["provider_name"]); ?>
                </div>

            </div>


            <div>

                <span class="detail-label">
                    Location
                </span>

                <div class="detail-value">
                    <i class="bi bi-geo-alt"></i>
                    <?php echo htmlspecialchars($booking["location"]); ?>
                </div>

            </div>

        </div>

    </div>


    <!-- REVIEW FORM -->
    <div class="review-card">

        <div class="card-heading">

            <div class="heading-icon">
                <i class="bi bi-star-fill"></i>
            </div>

            <div>

                <h4>How Was Your Experience?</h4>

                <p>
                    Your feedback helps us improve our services.
                </p>

            </div>

        </div>


        <form method="POST">

            <input
                type="hidden"
                name="booking_id"
                value="<?php echo (int)$booking_id; ?>"
            >


            <!-- STAR RATING -->
            <div class="mb-4">

                <label class="form-label">
                    Your Rating
                </label>

                <div class="rating">

                    <input
                        type="radio"
                        id="star5"
                        name="rating"
                        value="5"
                        required
                        <?php echo (($_POST["rating"] ?? "") == "5") ? "checked" : ""; ?>
                    >

                    <label for="star5" title="Excellent">
                        ★
                    </label>


                    <input
                        type="radio"
                        id="star4"
                        name="rating"
                        value="4"
                        <?php echo (($_POST["rating"] ?? "") == "4") ? "checked" : ""; ?>
                    >

                    <label for="star4" title="Very Good">
                        ★
                    </label>


                    <input
                        type="radio"
                        id="star3"
                        name="rating"
                        value="3"
                        <?php echo (($_POST["rating"] ?? "") == "3") ? "checked" : ""; ?>
                    >

                    <label for="star3" title="Good">
                        ★
                    </label>


                    <input
                        type="radio"
                        id="star2"
                        name="rating"
                        value="2"
                        <?php echo (($_POST["rating"] ?? "") == "2") ? "checked" : ""; ?>
                    >

                    <label for="star2" title="Fair">
                        ★
                    </label>


                    <input
                        type="radio"
                        id="star1"
                        name="rating"
                        value="1"
                        <?php echo (($_POST["rating"] ?? "") == "1") ? "checked" : ""; ?>
                    >

                    <label for="star1" title="Poor">
                        ★
                    </label>

                </div>

                <small class="rating-hint">
                    1 star = Poor &nbsp; | &nbsp; 5 stars = Excellent
                </small>

            </div>


            <!-- COMMENT -->
            <div class="mb-3">

                <label class="form-label">
                    Your Comments
                    <span class="text-muted fw-normal">(Optional)</span>
                </label>

                <textarea
                    name="comment"
                    class="form-control"
                    rows="5"
                    maxlength="5000"
                    placeholder="Share your experience with this service provider..."
                ><?php echo htmlspecialchars($_POST["comment"] ?? ""); ?></textarea>

                <small class="form-hint">
                    Tell us what went well or what could be improved.
                    Maximum 5,000 characters.
                </small>

            </div>


            <!-- INFORMATION NOTICE -->
            <div class="info-notice">

                <i class="bi bi-info-circle-fill"></i>

                <div>
                    <strong>One Review Per Booking</strong><br>

                    You can submit only one review for each completed booking.
                    Please make sure your rating and comments are accurate
                    before submitting.
                </div>

            </div>


            <!-- SUBMIT BUTTON -->
            <button type="submit" class="btn submit-button">

                <i class="bi bi-send-fill"></i>
                Submit Review

            </button>

        </form>

    </div>

</div>

<footer class="dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<style id="write-review-notification-and-navigation-final-fix">
/* Keep the customer navigation consistent with the other EaseHome pages. */
header.topbar {
    position: sticky !important; top: 0 !important; z-index: 1050 !important;
    display: grid !important; grid-template-columns: 1fr auto 1fr !important;
    align-items: center !important; width: 100% !important; min-height: 68px !important;
    padding: 8px 4.3% !important; margin: 0 !important;
    background: #fffcf8 !important; border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
header.topbar .center-nav { display:flex !important; align-items:center !important; justify-content:center !important; gap: 34px !important; white-space:nowrap !important; }
header.topbar .center-nav a { position:relative !important; display:inline-flex !important; align-items:center !important; padding: 15px 0 !important; color:#4b2a24 !important; text-decoration:none !important; font-family:'Nunito',sans-serif !important; font-size:11px !important; font-weight:900 !important; letter-spacing:.55px !important; text-transform:uppercase !important; }
header.topbar .center-nav a.active, header.topbar .center-nav a:hover { color:#49677f !important; }
header.topbar .center-nav a.active:after { content:'' !important; position:absolute !important; left:0 !important; right:0 !important; bottom:5px !important; height:2px !important; background:#a96f68 !important; }
header.topbar .top-actions { position:relative !important; display:flex !important; align-items:center !important; justify-content:flex-end !important; gap:12px !important; min-width:0 !important; }
header.topbar .notification-dropdown-wrapper { position:relative !important; display:inline-flex !important; z-index:1100 !important; }
header.topbar .notification-toggle { cursor:pointer !important; }
header.topbar .notification-menu {
    position:absolute !important; top:calc(100% + 10px) !important; right:0 !important; left:auto !important;
    width:340px !important; min-width:340px !important; max-width:calc(100vw - 28px) !important;
    margin:0 !important; padding:0 !important; display:none; white-space:normal !important;
    border:1px solid #d9dce5 !important; border-radius:14px !important;
    background:#fffdf8 !important; box-shadow:0 14px 36px rgba(78,54,41,.16) !important;
    overflow:hidden !important; z-index:2000 !important;
}
header.topbar .notification-menu.show { display:block !important; }
header.topbar .notification-menu, header.topbar .notification-menu * { box-sizing:border-box !important; }
header.topbar .notification-menu-heading { display:flex !important; justify-content:space-between !important; align-items:center !important; padding:15px 17px 12px !important; color:#4e3629 !important; font:900 13px 'Nunito',sans-serif !important; border-bottom:1px solid #e4e6ec !important; background:#f7f8fb !important; }
header.topbar .notification-menu-heading small { color:#71839b !important; font-size:10px !important; }
header.topbar .notification-menu-list { display:block !important; width:100% !important; max-height:330px !important; overflow-y:auto !important; background:#fffdf8 !important; }
header.topbar .notification-menu-item { display:flex !important; align-items:flex-start !important; gap:10px !important; width:100% !important; padding:12px 15px !important; color:#4e3629 !important; text-decoration:none !important; border-bottom:1px solid #e9eaf0 !important; white-space:normal !important; }
header.topbar .notification-menu-item:hover, header.topbar .notification-menu-item.unread { background:#f1f4f8 !important; color:#4e3629 !important; }
header.topbar .notification-menu-icon { display:flex !important; align-items:center !important; justify-content:center !important; flex:0 0 38px !important; width:38px !important; height:38px !important; border-radius:50% !important; background:#e5e9f0 !important; color:#61758f !important; font-size:17px !important; }
header.topbar .notification-menu-copy { display:flex !important; flex:1 1 auto !important; min-width:0 !important; flex-direction:column !important; gap:3px !important; }
header.topbar .notification-menu-copy strong { color:#4e3629 !important; font-size:11px !important; font-weight:900 !important; }
header.topbar .notification-menu-copy span { color:#786b64 !important; font-size:10px !important; line-height:1.45 !important; overflow-wrap:anywhere !important; }
header.topbar .notification-menu-copy small { color:#8995a6 !important; font-size:9px !important; }
header.topbar .notification-mark-form { margin-top:8px !important; }
header.topbar .notification-mark-read { display:inline-flex !important; align-items:center !important; gap:5px !important; padding:5px 11px !important; border:1px solid #d9dce5 !important; border-radius:20px !important; background:transparent !important; color:#61758f !important; font-family:'Nunito',sans-serif !important; font-size:10px !important; font-weight:800 !important; line-height:1.4 !important; box-shadow:none !important; }
header.topbar .notification-mark-read:hover, header.topbar .notification-mark-read:focus { border-color:#8295ad !important; background:#e9edf3 !important; color:#344b66 !important; }
header.topbar .notification-read-badge { display:inline-flex !important; align-items:center !important; gap:4px !important; width:fit-content !important; margin-top:8px !important; padding:5px 10px !important; border-radius:20px !important; background:#e9edf3 !important; color:#61758f !important; font-size:10px !important; font-weight:800 !important; }
header.topbar .notification-unread-dot { flex:0 0 7px !important; width:7px !important; height:7px !important; margin-top:5px !important; border-radius:50% !important; background:#8295ad !important; }
header.topbar .notification-empty { display:flex !important; flex-direction:column !important; align-items:center !important; gap:7px !important; padding:25px 15px !important; color:#786b64 !important; font:11px 'Nunito',sans-serif !important; }
header.topbar .notification-empty i { color:#71839b !important; font-size:21px !important; }
header.topbar .notification-view-all { display:flex !important; justify-content:center !important; align-items:center !important; gap:7px !important; width:100% !important; min-height:42px !important; padding:12px !important; margin:0 !important; white-space:nowrap !important; text-align:center !important; color:#4e3629 !important; background:#e9edf3 !important; font:800 10px 'Nunito',sans-serif !important; text-decoration:none !important; }
header.topbar .notification-view-all:hover { color:#344b66 !important; background:#dce3ed !important; }
@media(max-width:480px) { header.topbar .notification-menu { position:fixed !important; top:62px !important; right:12px !important; left:auto !important; width:340px !important; min-width:0 !important; max-width:calc(100vw - 24px) !important; } }


/* ==========================================================
   FINAL CUSTOMER REFERENCE OVERRIDES
   Match the My Requests announcement bar, navigation and
   notification dropdown without changing the review content.
========================================================== */
html, body {
    margin: 0 !important;
    padding: 0 !important;
    overflow-x: hidden !important;
}
.customer-announcement {
    display: block !important;
    position: relative !important;
    width: 100% !important;
    height: 36px !important;
    min-height: 36px !important;
    max-height: 36px !important;
    margin: 0 !important;
    padding: 0 !important;
    overflow: hidden !important;
    background: linear-gradient(90deg, #4B2A24, #65483F 55%, #49677F) !important;
    color: #FFF9F2 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 800 !important;
    letter-spacing: .25px !important;
    line-height: 36px !important;
    white-space: nowrap !important;
}
.customer-announcement-track {
    display: flex !important;
    width: 200% !important;
    height: 36px !important;
    min-height: 36px !important;
    animation: ehReviewTicker 36s linear infinite !important;
}
.customer-announcement-group {
    display: grid !important;
    grid-template-columns: 1fr 1fr 1fr !important;
    align-items: center !important;
    gap: 16px !important;
    flex: 0 0 50% !important;
    width: 50% !important;
    height: 36px !important;
    min-height: 36px !important;
    padding: 0 5.2% !important;
    line-height: 1 !important;
}
.customer-announcement-item {
    display: flex !important;
    align-items: center !important;
    gap: 8px !important;
    min-width: 0 !important;
    height: 36px !important;
    white-space: nowrap !important;
    line-height: 1 !important;
}
.customer-announcement-item:first-child { justify-content: flex-start !important; }
.customer-announcement-item.center { justify-content: center !important; text-align: center !important; }
.customer-announcement-item.right { justify-content: flex-end !important; text-align: right !important; }
.customer-announcement-item i { color: #DCEAF5 !important; font-size: 13px !important; flex: 0 0 auto !important; }
@keyframes ehReviewTicker { from { transform: translateX(0); } to { transform: translateX(-50%); } }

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
    height: 57px !important;
    padding: 7px 4.5% !important;
    margin: 0 !important;
    background: #FFFCF8 !important;
    border-bottom: 1px solid #E3D5CC !important;
    box-shadow: none !important;
}
header.topbar .nav-brand {
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    color: #4B2A24 !important;
}
header.topbar .nav-brand span {
    color: #4B2A24 !important;
    font-family: 'Caveat', cursive !important;
    font-size: 31px !important;
    font-weight: 700 !important;
}
header.topbar .nav-brand i { color: #4B2A24 !important; font-size: 19px !important; }
header.topbar .center-nav {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: clamp(20px, 2.1vw, 34px) !important;
    white-space: nowrap !important;
}
header.topbar .center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    padding: 15px 0 !important;
    color: #4B2A24 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    letter-spacing: .55px !important;
    line-height: 1.2 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
}
header.topbar .center-nav a:hover,
header.topbar .center-nav a.active { color: #49677F !important; }
header.topbar .center-nav a.active:after {
    content: '' !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 5px !important;
    height: 2px !important;
    background: #A96F68 !important;
}
header.topbar .top-actions {
    position: relative !important;
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 12px !important;
    min-width: 0 !important;
}
header.topbar .top-actions .top-icon {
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
}
header.topbar .top-actions .top-icon:hover { background: #C8D9E8 !important; color: #4B2A24 !important; }
header.topbar .notification-dropdown-wrapper { position: relative !important; display: inline-flex !important; z-index: 1100 !important; }
header.topbar .notification-menu {
    position: absolute !important;
    top: calc(100% + 10px) !important;
    right: 0 !important;
    left: auto !important;
    width: 340px !important;
    min-width: 340px !important;
    max-width: calc(100vw - 28px) !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 1px solid #D9DCE5 !important;
    border-radius: 14px !important;
    background: #FFFDF8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
    overflow: hidden !important;
    z-index: 2000 !important;
}
header.topbar .notification-menu,
header.topbar .notification-menu * { box-sizing: border-box !important; }
header.topbar .notification-menu-heading {
    display: flex !important;
    justify-content: space-between !important;
    align-items: center !important;
    padding: 15px 17px 12px !important;
    color: #4E3629 !important;
    font: 900 13px 'Nunito', sans-serif !important;
    border-bottom: 1px solid #E4E6EC !important;
    background: #F7F8FB !important;
}
header.topbar .notification-menu-heading small { color: #71839B !important; font-size: 10px !important; }
header.topbar .notification-menu-list {
    display: block !important;
    width: 100% !important;
    max-height: 330px !important;
    overflow-y: auto !important;
    background: #FFFDF8 !important;
}
header.topbar .notification-menu-item {
    display: flex !important;
    align-items: flex-start !important;
    gap: 10px !important;
    width: 100% !important;
    padding: 12px 15px !important;
    color: #4E3629 !important;
    text-decoration: none !important;
    border-bottom: 1px solid #E9EAF0 !important;
    white-space: normal !important;
    background: #FFFDF8 !important;
}
header.topbar .notification-menu-item:hover,
header.topbar .notification-menu-item.unread { background: #F1F4F8 !important; color: #4E3629 !important; }
header.topbar .notification-menu-icon {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    flex: 0 0 38px !important;
    width: 38px !important;
    height: 38px !important;
    border-radius: 50% !important;
    background: #E5E9F0 !important;
    color: #61758F !important;
    font-size: 17px !important;
}
header.topbar .notification-menu-copy {
    display: flex !important;
    flex: 1 1 auto !important;
    min-width: 0 !important;
    flex-direction: column !important;
    gap: 3px !important;
}
header.topbar .notification-menu-copy strong { color: #4E3629 !important; font-size: 11px !important; font-weight: 900 !important; }
header.topbar .notification-menu-copy span { color: #786B64 !important; font-size: 10px !important; line-height: 1.45 !important; overflow-wrap: anywhere !important; }
header.topbar .notification-menu-copy small { color: #8995A6 !important; font-size: 9px !important; }
header.topbar .notification-mark-form { margin-top: 8px !important; }
header.topbar .notification-mark-read {
    display: inline-flex !important;
    align-items: center !important;
    gap: 5px !important;
    padding: 5px 11px !important;
    border: 1px solid #D9DCE5 !important;
    border-radius: 20px !important;
    background: transparent !important;
    color: #61758F !important;
    font: 800 10px 'Nunito', sans-serif !important;
    line-height: 1.4 !important;
    box-shadow: none !important;
}
header.topbar .notification-read-badge {
    display: inline-flex !important;
    align-items: center !important;
    gap: 4px !important;
    width: fit-content !important;
    margin-top: 8px !important;
    padding: 5px 10px !important;
    border-radius: 20px !important;
    background: #E9EDF3 !important;
    color: #61758F !important;
    font-size: 10px !important;
    font-weight: 800 !important;
}
header.topbar .notification-unread-dot { flex: 0 0 7px !important; width: 7px !important; height: 7px !important; margin-top: 5px !important; border-radius: 50% !important; background: #8295AD !important; }
header.topbar .notification-empty { display: flex !important; flex-direction: column !important; align-items: center !important; gap: 7px !important; padding: 25px 15px !important; color: #786B64 !important; font: 11px 'Nunito', sans-serif !important; }
header.topbar .notification-view-all {
    display: flex !important;
    justify-content: center !important;
    align-items: center !important;
    gap: 7px !important;
    width: 100% !important;
    min-height: 42px !important;
    padding: 12px !important;
    margin: 0 !important;
    border: 0 !important;
    border-radius: 0 !important;
    white-space: nowrap !important;
    text-align: center !important;
    color: #4E3629 !important;
    background: #E9EDF3 !important;
    font: 800 10px 'Nunito', sans-serif !important;
    text-decoration: none !important;
}
header.topbar .notification-view-all:hover { color: #344B66 !important; background: #DCE3ED !important; }
@media (max-width: 900px) {
    .customer-announcement-group { padding: 0 22px !important; gap: 12px !important; }
    .customer-announcement-item.right { display: none !important; }
    header.topbar { display: flex !important; flex-wrap: wrap !important; justify-content: space-between !important; height: auto !important; min-height: 57px !important; padding: 11px 18px !important; gap: 12px !important; }
    header.topbar .center-nav { order: 3 !important; width: 100% !important; justify-content: center !important; flex-wrap: wrap !important; gap: 12px 20px !important; padding: 5px 0 3px !important; }
    header.topbar .top-actions { margin-left: auto !important; }
}
@media (max-width: 600px) {
    .customer-announcement-group { grid-template-columns: 1fr 1fr !important; padding: 0 14px !important; gap: 10px !important; }
    .customer-announcement-item.center, .customer-announcement-item.right { display: none !important; }
    header.topbar .nav-brand span { font-size: 30px !important; }
    header.topbar .center-nav { gap: 10px 14px !important; }
    header.topbar .center-nav a { font-size: 9px !important; }
}
@media (max-width: 480px) {
    header.topbar .notification-menu {
        position: fixed !important;
        top: 62px !important;
        right: 12px !important;
        left: auto !important;
        width: 340px !important;
        min-width: 0 !important;
        max-width: calc(100vw - 24px) !important;
    }
}



/* FINAL NAVIGATION CORRECTION: match the customer dashboard header proportions */
header.topbar {
    position: relative !important;
    top: auto !important;
    z-index: 1050 !important;
    display: grid !important;
    grid-template-columns: minmax(250px, 1fr) auto minmax(250px, 1fr) !important;
    align-items: center !important;
    column-gap: 28px !important;
    width: 100% !important;
    height: 87px !important;
    min-height: 87px !important;
    padding: 5px 4.3% 0 !important;
    margin: 0 !important;
    box-sizing: border-box !important;
    background: #fffcf8 !important;
    border: 0 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
header.topbar::before {
    content: "" !important;
    position: absolute !important;
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    height: 5px !important;
    background: linear-gradient(90deg, #55201d 0%, #76504a 52%, #65738a 100%) !important;
}
header.topbar .nav-brand {
    justify-self: start !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 9px !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #4b2a24 !important;
    text-decoration: none !important;
    white-space: nowrap !important;
}
header.topbar .nav-brand span {
    display: inline-block !important;
    margin: 0 !important;
    color: #4b2a24 !important;
    font-family: 'Caveat', cursive !important;
    font-size: 37px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
header.topbar .nav-brand i {
    display: inline-block !important;
    color: #4b2a24 !important;
    font-size: 21px !important;
    line-height: 1 !important;
}
header.topbar .center-nav {
    justify-self: center !important;
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: center !important;
    gap: clamp(28px, 2.2vw, 42px) !important;
    width: max-content !important;
    height: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    white-space: nowrap !important;
}
header.topbar .center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    height: 100% !important;
    margin: 0 !important;
    padding: 0 0 1px !important;
    color: #4b2a24 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 13px !important;
    font-weight: 900 !important;
    letter-spacing: .35px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
}
header.topbar .center-nav a:hover,
header.topbar .center-nav a.active {
    color: #49677f !important;
}
header.topbar .center-nav a.active::after {
    content: "" !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 10px !important;
    height: 3px !important;
    background: #a96f68 !important;
}
header.topbar .top-actions {
    justify-self: end !important;
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 15px !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
}
header.topbar .top-actions .top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 40px !important;
    height: 40px !important;
    min-width: 40px !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e7c9c5 !important;
    color: #4b2a24 !important;
    font-size: 16px !important;
    line-height: 1 !important;
    text-decoration: none !important;
    box-shadow: none !important;
}
header.topbar .top-actions .top-icon:hover {
    background: #c8d9e8 !important;
    color: #4b2a24 !important;
}
header.topbar .top-actions .top-icon .badge {
    position: absolute !important;
    top: -4px !important;
    right: -4px !important;
    left: auto !important;
    transform: none !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    min-width: 21px !important;
    height: 21px !important;
    padding: 0 5px !important;
    border: 2px solid #fffcf8 !important;
    border-radius: 50% !important;
    background: #e63745 !important;
    color: #fff !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    line-height: 1 !important;
}
@media (max-width: 1100px) {
    header.topbar {
        grid-template-columns: auto 1fr auto !important;
        column-gap: 18px !important;
        padding-left: 3% !important;
        padding-right: 3% !important;
    }
    header.topbar .center-nav { gap: 17px !important; }
    header.topbar .center-nav a { font-size: 10px !important; }
}
@media (max-width: 760px) {
    header.topbar {
        height: auto !important;
        min-height: 0 !important;
        grid-template-columns: 1fr auto !important;
        row-gap: 10px !important;
        padding: 14px 4% 10px !important;
    }
    header.topbar .nav-brand span { font-size: 32px !important; }
    header.topbar .center-nav {
        grid-column: 1 / -1 !important;
        grid-row: 2 !important;
        justify-self: center !important;
        flex-wrap: wrap !important;
        width: 100% !important;
        height: auto !important;
        gap: 12px 20px !important;
    }
    header.topbar .center-nav a { height: 30px !important; font-size: 9px !important; }
    header.topbar .center-nav a.active::after { bottom: 0 !important; }
    header.topbar .top-actions .top-icon {
        width: 35px !important;
        height: 35px !important;
        min-width: 35px !important;
    }
}



/* COMPACT HEADER: keep the navigation at the same slim height as the customer reference */
header.topbar {
    height: 72px !important;
    min-height: 72px !important;
    padding: 5px 4.3% 0 !important;
    align-items: center !important;
}
header.topbar .nav-brand span { font-size: 33px !important; }
header.topbar .nav-brand i { font-size: 19px !important; }
header.topbar .center-nav { height: 100% !important; gap: clamp(22px, 2.1vw, 36px) !important; }
header.topbar .center-nav a { font-size: 11px !important; }
header.topbar .center-nav a.active::after { bottom: 7px !important; height: 2px !important; }
header.topbar .top-actions { gap: 12px !important; }
header.topbar .top-actions .top-icon {
    width: 36px !important;
    height: 36px !important;
    min-width: 36px !important;
}
@media (max-width: 760px) {
    header.topbar {
        height: auto !important;
        min-height: 72px !important;
    }
}



/* FINAL PIXEL-SIZE NAVIGATION MATCH TO THE FIRST REFERENCE SCREENSHOT */
header.topbar {
    height: 64px !important;
    min-height: 64px !important;
    padding: 0 4.3% !important;
    margin: 0 !important;
    align-items: center !important;
    background: #fffcf8 !important;
}
header.topbar::before {
    height: 0 !important;
    display: none !important;
}
header.topbar .nav-brand span {
    font-size: 35px !important;
}
header.topbar .nav-brand i {
    font-size: 20px !important;
}
header.topbar .center-nav {
    height: 64px !important;
    gap: clamp(26px, 2.2vw, 40px) !important;
}
header.topbar .center-nav a {
    font-size: 12px !important;
}
header.topbar .center-nav a.active::after {
    bottom: 0 !important;
    height: 2px !important;
}
header.topbar .top-actions {
    gap: 14px !important;
}
header.topbar .top-actions .top-icon {
    width: 38px !important;
    height: 38px !important;
    min-width: 38px !important;
    background: #e7c9c5 !important;
}
header.topbar .top-actions .top-icon:hover {
    background: #c8d9e8 !important;
}
@media (max-width: 760px) {
    header.topbar {
        height: auto !important;
        min-height: 64px !important;
        padding: 10px 4% !important;
    }
    header.topbar .center-nav { height: auto !important; }
}



/* ===== EXACT COMPACT CUSTOMER HEADER FROM THE FIRST REFERENCE SCREENSHOT ===== */
html body header.topbar {
    position: sticky !important;
    top: 0 !important;
    z-index: 1050 !important;
    display: grid !important;
    grid-template-columns: minmax(220px, 1fr) auto minmax(220px, 1fr) !important;
    align-items: center !important;
    gap: 24px !important;
    width: 100% !important;
    height: 64px !important;
    min-height: 64px !important;
    padding: 6px 4.3% 0 !important;
    margin: 0 !important;
    box-sizing: border-box !important;
    background: #fffcf8 !important;
    border: 0 !important;
    border-bottom: 1px solid #e3d5cc !important;
    box-shadow: none !important;
}
html body header.topbar::before {
    content: "" !important;
    position: absolute !important;
    display: block !important;
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    width: 100% !important;
    height: 6px !important;
    background: linear-gradient(90deg, #55201d 0%, #76504a 52%, #65738a 100%) !important;
    pointer-events: none !important;
}
html body header.topbar > .nav-brand {
    justify-self: start !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #4b2a24 !important;
    text-decoration: none !important;
    white-space: nowrap !important;
}
html body header.topbar > .nav-brand span {
    display: inline-block !important;
    margin: 0 !important;
    color: #4b2a24 !important;
    font-family: 'Caveat', cursive !important;
    font-size: 35px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
}
html body header.topbar > .nav-brand i {
    display: inline-block !important;
    margin: 0 !important;
    color: #4b2a24 !important;
    font-size: 20px !important;
    line-height: 1 !important;
}
html body header.topbar > .center-nav {
    justify-self: center !important;
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: center !important;
    gap: clamp(25px, 2.2vw, 40px) !important;
    width: max-content !important;
    height: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    white-space: nowrap !important;
}
html body header.topbar > .center-nav a {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    height: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    color: #4b2a24 !important;
    font-family: 'Nunito', sans-serif !important;
    font-size: 12px !important;
    font-weight: 900 !important;
    letter-spacing: .35px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
    text-decoration: none !important;
}
html body header.topbar > .center-nav a:hover,
html body header.topbar > .center-nav a.active {
    color: #49677f !important;
}
html body header.topbar > .center-nav a.active::after {
    content: "" !important;
    position: absolute !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    height: 2px !important;
    background: #a96f68 !important;
}
html body header.topbar > .top-actions {
    justify-self: end !important;
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 14px !important;
    width: max-content !important;
    margin: 0 !important;
    padding: 0 !important;
}
html body header.topbar .top-actions .top-icon {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 38px !important;
    height: 38px !important;
    min-width: 38px !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #e7c9c5 !important;
    color: #4b2a24 !important;
    font-size: 16px !important;
    line-height: 1 !important;
    box-shadow: none !important;
}
html body header.topbar .top-actions .top-icon:hover {
    background: #c8d9e8 !important;
    color: #4b2a24 !important;
}
html body header.topbar .top-actions .top-icon > i {
    font-size: 16px !important;
}
html body header.topbar .top-actions .top-icon .badge {
    position: absolute !important;
    top: -4px !important;
    right: -4px !important;
    left: auto !important;
    transform: none !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    min-width: 20px !important;
    height: 20px !important;
    padding: 0 5px !important;
    border: 2px solid #fffcf8 !important;
    border-radius: 50% !important;
    background: #e63946 !important;
    color: #fff !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    line-height: 1 !important;
}
@media (max-width: 1100px) {
    html body header.topbar {
        grid-template-columns: minmax(170px, 1fr) auto minmax(120px, 1fr) !important;
        gap: 14px !important;
        padding-left: 3% !important;
        padding-right: 3% !important;
    }
    html body header.topbar > .center-nav { gap: 17px !important; }
    html body header.topbar > .center-nav a { font-size: 10px !important; }
}
@media (max-width: 850px) {
    html body header.topbar {
        display: flex !important;
        flex-wrap: wrap !important;
        justify-content: space-between !important;
        height: auto !important;
        min-height: 64px !important;
        padding: 10px 18px !important;
        gap: 10px !important;
    }
    html body header.topbar > .center-nav {
        order: 3 !important;
        width: 100% !important;
        height: auto !important;
        flex-wrap: wrap !important;
        justify-content: center !important;
        gap: 12px 20px !important;
        padding: 5px 0 3px !important;
    }
    html body header.topbar > .center-nav a { height: 25px !important; font-size: 10px !important; }
    html body header.topbar > .center-nav a.active::after { bottom: 0 !important; }
    html body header.topbar > .top-actions { margin-left: auto !important; }
}
@media (max-width: 600px) {
    html body header.topbar > .nav-brand span { font-size: 30px !important; }
    html body header.topbar > .center-nav { gap: 10px 14px !important; }
    html body header.topbar > .center-nav a { font-size: 9px !important; }
    html body header.topbar .top-actions { gap: 4px !important; }
    html body header.topbar .top-actions .top-icon {
        width: 34px !important;
        height: 34px !important;
        min-width: 34px !important;
    }
}



/* FINAL COMPACT NAVIGATION SIZE */
html body header.topbar {
    height: 58px !important;
    min-height: 58px !important;
    padding: 6px 4.3% 0 !important;
    gap: 18px !important;
}
html body header.topbar::before {
    height: 5px !important;
}
html body header.topbar > .nav-brand span {
    font-size: 30px !important;
}
html body header.topbar > .nav-brand i {
    font-size: 17px !important;
}
html body header.topbar > .center-nav {
    height: 100% !important;
    gap: clamp(20px, 1.8vw, 31px) !important;
}
html body header.topbar > .center-nav a {
    font-size: 10px !important;
    letter-spacing: .3px !important;
}
html body header.topbar > .center-nav a.active::after {
    bottom: 0 !important;
    height: 2px !important;
}
html body header.topbar > .top-actions {
    gap: 10px !important;
}
html body header.topbar .top-actions .top-icon {
    width: 32px !important;
    height: 32px !important;
    min-width: 32px !important;
    font-size: 14px !important;
}
html body header.topbar .top-actions .top-icon > i {
    font-size: 14px !important;
}
html body header.topbar .top-actions .top-icon .badge {
    top: -4px !important;
    right: -4px !important;
    min-width: 18px !important;
    height: 18px !important;
    font-size: 9px !important;
}
@media (max-width: 850px) {
    html body header.topbar {
        height: auto !important;
        min-height: 58px !important;
    }
    html body header.topbar > .center-nav {
        height: auto !important;
    }
}



/* EXTRA-SMALL CUSTOMER NAVIGATION */
html body header.topbar {
    height: 52px !important;
    min-height: 52px !important;
    padding: 5px 4.3% 0 !important;
    gap: 14px !important;
}
html body header.topbar::before { height: 4px !important; }
html body header.topbar > .nav-brand { gap: 6px !important; }
html body header.topbar > .nav-brand span { font-size: 26px !important; }
html body header.topbar > .nav-brand i { font-size: 15px !important; }
html body header.topbar > .center-nav {
    height: 100% !important;
    gap: clamp(16px, 1.55vw, 25px) !important;
}
html body header.topbar > .center-nav a {
    font-size: 9px !important;
    letter-spacing: .2px !important;
}
html body header.topbar > .center-nav a.active::after {
    height: 2px !important;
    bottom: 0 !important;
}
html body header.topbar > .top-actions { gap: 8px !important; }
html body header.topbar .top-actions .top-icon {
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
    font-size: 12px !important;
}
html body header.topbar .top-actions .top-icon > i { font-size: 12px !important; }
html body header.topbar .top-actions .top-icon .badge {
    top: -4px !important;
    right: -4px !important;
    min-width: 16px !important;
    height: 16px !important;
    padding: 0 3px !important;
    font-size: 8px !important;
    border-width: 1.5px !important;
}
@media (max-width: 850px) {
    html body header.topbar {
        height: auto !important;
        min-height: 52px !important;
    }
    html body header.topbar > .center-nav { height: auto !important; }
}



/* TIGHTER NOTIFICATION BELL-TO-DROPDOWN SPACING */
html body header.topbar .notification-dropdown-wrapper {
    position: relative !important;
    align-self: center !important;
    margin: 0 !important;
    padding: 0 !important;
}
html body header.topbar .notification-menu {
    margin-top: 4px !important;
}
@media (max-width: 480px) {
    html body header.topbar .notification-menu {
        position: fixed !important;
        top: 60px !important;
        right: 12px !important;
        left: auto !important;
        width: calc(100vw - 24px) !important;
        min-width: 0 !important;
        max-width: 430px !important;
        margin: 0 !important;
        transform: none !important;
    }
}



/* ALIGN NOTIFICATION PANEL TOP EDGE WITH THE BOTTOM NAVIGATION BORDER */
html body header.topbar .notification-dropdown-wrapper {
    position: static !important;
}
html body header.topbar .notification-menu {
    position: fixed !important;
    top: 56px !important;
    right: 4.3% !important;
    left: auto !important;
    margin: 0 !important;
    transform: none !important;
    z-index: 3000 !important;
}
@media (max-width: 480px) {
    html body header.topbar .notification-menu {
        top: 56px !important;
        right: 18px !important;
        left: auto !important;
        width: min(340px, calc(100vw - 36px)) !important;
        min-width: 0 !important;
        max-width: calc(100vw - 36px) !important;
    }
}



/* SLIGHTLY LOWER THE NOTIFICATION DROPDOWN */
html body header.topbar .notification-menu {
    top: 61px !important;
}
@media (max-width: 480px) {
    html body header.topbar .notification-menu {
        top: 61px !important;
    }
}



/* ALIGN DROPDOWN TOP WITH THE LOWER WHITE HORIZONTAL PAGE LINE */
html body header.topbar .notification-menu {
    top: 93px !important;
}
@media (max-width: 480px) {
    html body header.topbar .notification-menu {
        top: 93px !important;
    }
}

</style>

</body>
</html>

<?php
$conn->close();
?>
