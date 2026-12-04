
<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

// Check provider login
if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "provider"
) {
    header("Location: ../login.php");
    exit();
}

$user_id = (int)$_SESSION["user_id"];

// Generate CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Get provider information
$stmt = $conn->prepare("
    SELECT provider_id
    FROM provider
    WHERE user_id = ?
");

$stmt->bind_param("i", $user_id);
$stmt->execute();

$provider = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$provider) {
    die("Provider account not found.");
}

$provider_id = (int)$provider["provider_id"];

// Flash messages
$message = $_SESSION["booking_message"] ?? "";
$message_type = $_SESSION["booking_message_type"] ?? "success";

unset(
    $_SESSION["booking_message"],
    $_SESSION["booking_message_type"]
);

// Handle POST requests
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
        die("Invalid request. Please refresh the page.");
    }

    // Mark notification as read
    if (isset($_POST["mark_notification"])) {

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

        header("Location: bookings.php");
        exit();
    }

    // Update booking status
    if (isset($_POST["update_booking"])) {

        $booking_id = (int)($_POST["booking_id"] ?? 0);
        $new_status = $_POST["status"] ?? "";

        $allowed_transitions = [
            "confirmed" => "in_progress",
            "in_progress" => "completed"
        ];

        // Get booking information and verify ownership
        $stmt = $conn->prepare("
            SELECT
                b.status,
                c.user_id AS customer_user_id,
                sc.category_name
            FROM bookings b
            INNER JOIN quotations q
                ON b.quotation_id = q.quotation_id
            INNER JOIN service_requests sr
                ON q.request_id = sr.request_id
            INNER JOIN service_categories sc
                ON sr.category_id = sc.category_id
            INNER JOIN customer c
                ON b.customer_id = c.customer_id
            WHERE b.booking_id = ?
            AND q.provider_id = ?
        ");

        $stmt->bind_param("ii", $booking_id, $provider_id);
        $stmt->execute();

        $booking_record = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$booking_record) {

            $_SESSION["booking_message"] = "Booking not found.";
            $_SESSION["booking_message_type"] = "danger";

        } elseif (
            !isset($allowed_transitions[$booking_record["status"]]) ||
            $allowed_transitions[$booking_record["status"]] !== $new_status
        ) {

            $_SESSION["booking_message"] = "Invalid booking status update.";
            $_SESSION["booking_message_type"] = "danger";

        } else {

            $customer_user_id = (int)$booking_record["customer_user_id"];
            $category_name = $booking_record["category_name"];

            // Set notification title and message
            if ($new_status === "in_progress") {

                $notification_title = "Service Started";

                $notification_message =
                    "Your " . $category_name .
                    " service booking #" . $booking_id .
                    " has been started by your provider.";

            } else {

                $notification_title = "Service Completed";

                $notification_message =
                    "Your " . $category_name .
                    " service booking #" . $booking_id .
                    " has been marked as completed. Please review your service.";

            }

            $notification_type = "booking_update";

            try {

                $conn->begin_transaction();

                // Update booking status
                $stmt = $conn->prepare("
                    UPDATE bookings
                    SET status = ?
                    WHERE booking_id = ?
                ");

                $stmt->bind_param("si", $new_status, $booking_id);
                $stmt->execute();
                $stmt->close();

                // Create notification for the correct customer
                $stmt = $conn->prepare("
                    INSERT INTO notifications
                    (
                        user_id,
                        title,
                        message,
                        type,
                        related_id,
                        is_read
                    )
                    VALUES (?, ?, ?, ?, ?, 0)
                ");

                $stmt->bind_param(
                    "isssi",
                    $customer_user_id,
                    $notification_title,
                    $notification_message,
                    $notification_type,
                    $booking_id
                );

                $stmt->execute();
                $stmt->close();

                // Commit both operations
                $conn->commit();

                $_SESSION["booking_message"] =
                    "Booking status updated successfully. Customer has been notified.";

                $_SESSION["booking_message_type"] = "success";

            } catch (Throwable $e) {

                $conn->rollback();

                error_log("Booking update error: " . $e->getMessage());

                $_SESSION["booking_message"] =
                    "Unable to update booking status. Please try again.";

                $_SESSION["booking_message_type"] = "danger";
            }
        }
    }

    header("Location: bookings.php");
    exit();
}


// Get booking records
$stmt = $conn->prepare("
    SELECT
        b.booking_id,
        b.booking_date,
        b.status AS booking_status,
        q.amount,
        sr.location,
        sr.description,
        sc.category_name,
        u.full_name AS customer_name,
        u.phone_number
    FROM bookings b
    INNER JOIN quotations q
        ON b.quotation_id = q.quotation_id
    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id
    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id
    INNER JOIN customer c
        ON b.customer_id = c.customer_id
    INNER JOIN user u
        ON c.user_id = u.user_id
    WHERE q.provider_id = ?
    ORDER BY b.booking_id DESC
");

$stmt->bind_param("i", $provider_id);
$stmt->execute();

$result = $stmt->get_result();

$bookings = [];

$total = 0;
$confirmed = 0;
$in_progress = 0;
$completed = 0;

while ($row = $result->fetch_assoc()) {

    $bookings[] = $row;
    $total++;

    if ($row["booking_status"] === "confirmed") {
        $confirmed++;
    } elseif ($row["booking_status"] === "in_progress") {
        $in_progress++;
    } elseif ($row["booking_status"] === "completed") {
        $completed++;
    }
}

$stmt->close();


// Get notification information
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

    <title>My Bookings | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

    <style>
:root{--cream:#F4EEE7;--paper:#FFFCF8;--brown:#4B2A24;--brown-soft:#65483F;--muted:#88756E;--blue:#7892A8;--blue-deep:#49677F;--blue-soft:#C8D9E8;--blue-pale:#EEF3F7;--pink:#E7C9C5;--line:#E3D5CC;--sage:#DCE7D8;--gold:#F0E3C9;--rose:#A96F68}
*{box-sizing:border-box}body{margin:0;min-height:100vh;background:#F4EEE7!important;color:var(--brown-soft);font-family:'Nunito',sans-serif;overflow-x:hidden}a{text-decoration:none}
.provider-announcement{display:block;position:relative;width:100%;height:36px;min-height:36px;padding:0;overflow:hidden;white-space:nowrap;background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F);color:#FFF9F2;font-size:10px;font-weight:800;letter-spacing:.25px}
.provider-announcement-track{display:flex;width:200%;height:36px;animation:easehomeProviderAnnouncement 36s linear infinite;will-change:transform}.provider-announcement-group{display:grid;grid-template-columns:1fr 1fr 1fr;align-items:center;gap:16px;flex:0 0 50%;width:50%;height:36px;padding:0 5.2%}.provider-announcement-item{display:flex;align-items:center;gap:8px;min-width:0;white-space:nowrap}.provider-announcement-item.center{justify-content:center;text-align:center}.provider-announcement-item.right{justify-content:flex-end;text-align:right}.provider-announcement-item i{color:#DCEAF5;font-size:13px;flex:0 0 auto}@keyframes easehomeProviderAnnouncement{from{transform:translateX(0)}to{transform:translateX(-50%)}}
.topbar{position:sticky;top:0;z-index:1050;display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;width:100%;min-height:57px;padding:7px 4.5%;background:#FFFCF8;border-bottom:1px solid var(--line)}.nav-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;color:var(--brown)!important;white-space:nowrap}.nav-brand span{font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}.nav-brand i{font-size:19px}.center-nav{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}.center-nav a{position:relative;color:var(--brown);font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;transition:color .2s}.center-nav a:hover,.center-nav a.active{color:var(--blue-deep)}.center-nav a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--rose)}.top-actions{display:flex;justify-content:flex-end;align-items:center;gap:9px}.top-icon{position:relative;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;background:transparent;color:var(--brown);font-size:15px;text-decoration:none}.top-icon:hover{background:var(--pink);color:var(--brown)}.top-icon .badge{min-width:17px;padding:3px 5px;border-radius:20px;background:#e83e52!important;color:#fff;font-size:9px;line-height:1}
.notification-dropdown{top:calc(100% + 9px)!important;right:0!important;width:340px;max-width:calc(100vw - 24px);padding:0;overflow:hidden;border:1px solid var(--line);border-radius:3px;background:var(--paper);box-shadow:0 12px 30px rgba(75,42,36,.12)}.notification-header,.notification-list,.notification-footer{background:var(--paper);border-color:var(--line)}.notification-header{padding:14px 17px;border-bottom:1px solid var(--line)}.notification-header strong{color:var(--brown);font-size:13px}.notification-list{max-height:320px;overflow-y:auto}.notification-item{display:block;width:100%;padding:14px 17px;text-align:left;background:var(--paper);border:0;border-bottom:1px solid var(--line);white-space:normal}.notification-item.unread{background:#FBF3E9;box-shadow:inset 3px 0 var(--rose)}.notification-item:hover{background:#F7EFE3}.notification-message{white-space:normal;overflow-wrap:anywhere;font-size:12px;color:var(--muted)}.notification-footer{padding:12px;text-align:center;border-top:1px solid var(--line)}.notification-footer a{color:var(--brown);font-size:12px;font-weight:800}
.page-shell{position:relative;width:min(1500px,94%);margin:0 auto;padding:57px 0 0}.hero-panel{position:relative;display:grid;grid-template-columns:1fr 1fr;gap:0;min-height:345px;margin-bottom:35px;padding:0;border:0;border-radius:28px;overflow:hidden;background:#FFF9F2;box-shadow:0 12px 32px rgba(75,42,36,.12)}.hero-photo{min-height:345px;background-image:url('https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=1200&q=85');background-size:cover;background-position:center;border:12px solid #FFF9F2;border-radius:28px}.hero-copy{position:relative;display:flex;flex-direction:column;justify-content:center;align-items:flex-start;padding:34px 7% 34px 5%;background:linear-gradient(135deg,#FFF9F2 0%,#F4F7FA 100%)}.eyebrow{display:flex;align-items:center;gap:8px;margin-bottom:14px;color:var(--blue-deep);font-size:10px;font-weight:900;letter-spacing:1.7px;text-transform:uppercase}.eyebrow:before{content:"";width:24px;height:2px;background:var(--blue)}.page-title{max-width:560px;margin:0;color:var(--brown);font-family:'Playfair Display',Georgia,serif;font-size:clamp(30px,3.3vw,46px);line-height:1.12;font-weight:700;letter-spacing:-.7px}.page-title i{display:inline-grid;place-items:center;width:43px;height:43px;margin-right:9px;border-radius:14px;background:#DCEAF5;color:#356B94;font-size:22px;vertical-align:5px}.page-description{max-width:480px;margin:15px 0 20px;color:#78645B;font-size:13px;line-height:1.7}.booking-total{display:inline-flex;align-items:center;gap:10px;padding:9px 14px;border:2px solid #A9C7DE;border-radius:999px;background:#F8FCFF;color:var(--brown)}.booking-total strong{font-family:'Playfair Display',serif;font-size:24px;line-height:1}.booking-total span{font-size:8px;font-weight:900;letter-spacing:.7px;text-transform:uppercase}.hero-sparkle{position:absolute;z-index:2;color:#E6B64D;font-size:28px;pointer-events:none}.sparkle-one{top:24px;right:25px}.sparkle-two{left:47%;top:24px;color:#D99B91;font-size:22px}
.stats-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin:0 0 26px}.stats-grid>.col-md-6{width:auto;padding:0}.stat-card{position:relative;display:flex;align-items:center;gap:13px;min-height:112px;padding:18px;border:1px solid #D8BDAE;border-radius:17px;background:linear-gradient(145deg,#FFFCF8,#F3F6F8);box-shadow:0 7px 19px rgba(75,42,36,.07);overflow:hidden}.stat-card:after{content:"";position:absolute;top:-38px;right:-32px;width:95px;height:95px;border:12px solid rgba(111,159,198,.12);border-radius:50%}.stat-card .fs-2{display:flex!important;width:46px;height:46px;flex:0 0 46px;align-items:center;justify-content:center;margin:0!important;border-radius:15px;background:linear-gradient(145deg,#DCEAF5,#A9C7DE);color:#294F6C!important;font-size:20px!important}.stats-grid>.col-md-6:nth-child(2) .stat-card .fs-2{background:#F1E2D6;color:#65483F!important}.stats-grid>.col-md-6:nth-child(3) .stat-card .fs-2{background:#F0E3C9;color:#795B2D!important}.stats-grid>.col-md-6:nth-child(4) .stat-card .fs-2{background:#DCE7D8;color:#435C45!important}.stat-label{color:var(--muted);font-size:8px;font-weight:900;letter-spacing:.7px;text-transform:uppercase}.stat-number{color:var(--brown);font-family:'Playfair Display',serif;font-size:31px;font-weight:600;line-height:1.2}
.content-card{margin-top:0;padding:24px;border:1px solid #D8BDAE;border-radius:20px;background:linear-gradient(145deg,rgba(255,252,248,.98),rgba(247,250,252,.97));box-shadow:0 8px 20px rgba(75,42,36,.09)}.content-card h4{margin:0 0 6px!important;color:var(--brown);font-family:'Playfair Display',serif;font-size:25px;font-weight:600!important}.content-subtitle{margin:0 0 18px;color:var(--muted);font-size:11px}.table{margin:0;color:var(--brown-soft);font-size:11px;vertical-align:middle}.table thead th{padding:13px 12px;border-bottom:2px solid #E9D8CC;background:#EEF3F7;color:var(--brown);font-size:8px;font-weight:900;letter-spacing:.6px;text-transform:uppercase;white-space:nowrap}.table td{padding:14px 12px;border-color:#EEE5DE}.table tbody tr{background:var(--paper)}.table tbody tr:hover{background:#F3F7FA}.table small{color:var(--muted)!important}.status-badge{display:inline-flex;padding:6px 10px;border-radius:20px;font-size:8px;font-weight:900;text-transform:capitalize;white-space:nowrap}.status-confirmed{background:#E2E9D7;color:#596C40}.status-in_progress{background:#F3E8C4;color:#80652D}.status-completed{background:#E2E9D7;color:#596C40}.btn-warning,.btn-success{border:0;border-radius:999px;padding:8px 12px;font-size:9px;font-weight:900;white-space:nowrap}.btn-warning{background:#E8D4A8;color:#634719}.btn-warning:hover{background:#DDBE78;color:#4B3513}.btn-success{background:#8D9366;color:#fff}.btn-success:hover{background:#49677F;color:#fff}.alert{border:0;border-radius:12px;font-size:12px}.alert-success{background:var(--sage);color:#435C45}.alert-danger{background:#EBCDC8;color:#793F39}.page-footer{margin-top:30px;padding:17px 12px 20px;border-top:1px solid #D8BDAE;color:#56372E;font-size:9px;letter-spacing:1.15px;text-align:center}
@media(max-width:1100px){.topbar{padding-right:3%;padding-left:3%;gap:12px}.center-nav{gap:13px}.stats-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:850px){.topbar{display:flex;flex-wrap:wrap;justify-content:space-between;padding:11px 18px}.center-nav{order:3;width:100%;justify-content:center;flex-wrap:wrap;gap:12px 20px;padding:5px 0 3px}.top-actions{margin-left:auto}.hero-panel{grid-template-columns:1fr}.hero-photo{min-height:250px}.hero-copy{padding:30px}.sparkle-two{left:auto;right:25px}}
@media(max-width:600px){.provider-announcement-group{grid-template-columns:1fr 1fr;padding:0 14px;gap:10px}.provider-announcement-item.right,.provider-announcement-item.center{display:none}.page-shell{width:92%;padding-top:29px}.hero-photo{min-height:210px;border-width:8px}.hero-copy{padding:25px 22px}.page-title{font-size:31px}.hero-panel{margin-bottom:25px;border-radius:20px}.stats-grid{gap:9px}.stat-card{min-height:94px;padding:11px;gap:9px}.stat-card .fs-2{width:35px;height:35px;flex-basis:35px;font-size:16px!important}.stat-number{font-size:26px}.content-card{padding:15px}.center-nav{gap:10px 14px}.center-nav a{font-size:9px}}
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


/* Exact notification dropdown CSS copied from provider/profile.php */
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


        /* Notification dropdown: use the exact original My Profile reference styles */

/* My Profile theme palette */
:root{
 --eh-cream:#fff7e9;--eh-paper:#fffdf8;--eh-burgundy:#55201d;
 --eh-ink:#542b27;--eh-muted:#8b7068;--eh-pink:#e9c7c5;
 --eh-dusty:#bd8589;--eh-butter:#e9ddaf;--eh-sage:#8d9366;
 --eh-blue:#d9dce5;--eh-line:#eadfce;
 --eh-shadow:0 8px 24px rgba(85,32,29,.07);
}
body{background:var(--eh-cream)!important;color:var(--eh-ink)!important}
.provider-announcement{background:linear-gradient(90deg,#55201d 0%,#8b4945 52%,#8d9366 100%)!important;color:#fffdf8!important}
.provider-announcement-item i{color:var(--eh-butter)!important}
.topbar{background:var(--eh-paper)!important;border-bottom:1px solid var(--eh-line)!important}
.nav-brand,.nav-brand span,.nav-brand i{color:var(--eh-burgundy)!important}
.center-nav a{color:var(--eh-burgundy)!important}
.center-nav a:hover,.center-nav a.active{color:var(--eh-dusty)!important}
.center-nav a.active:after{background:var(--eh-dusty)!important}
.top-icon{background:var(--eh-pink)!important;color:var(--eh-burgundy)!important}
.top-icon:hover{background:#dfb4b1!important;color:var(--eh-burgundy)!important}
.top-icon .badge,.notification-count{background:#a94f4a!important;color:#fff!important}
.page-shell{color:var(--eh-ink)!important}
.hero-panel{background:var(--eh-paper)!important;box-shadow:0 12px 32px rgba(85,32,29,.09)!important;border:1px solid var(--eh-line)!important}
.hero-photo{border-color:var(--eh-paper)!important}
.hero-copy{background:linear-gradient(135deg,#fffdf8 0%,#fbf0e9 55%,#f3eee4 100%)!important}
.eyebrow{color:var(--eh-dusty)!important}
.eyebrow:before{background:var(--eh-dusty)!important}
.page-title{color:var(--eh-burgundy)!important}
.page-title i{background:var(--eh-pink)!important;color:var(--eh-burgundy)!important}
.page-description{color:var(--eh-muted)!important}
.booking-total{border:1px solid #d7b0aa!important;background:#fff7f3!important;color:var(--eh-burgundy)!important}
.booking-total strong{color:var(--eh-burgundy)!important}
.hero-sparkle{color:var(--eh-butter)!important}
.sparkle-two{color:var(--eh-dusty)!important}
.stat-card{border:1px solid var(--eh-line)!important;border-radius:18px!important;background:linear-gradient(145deg,#fffdf8,#fbf3eb)!important;box-shadow:var(--eh-shadow)!important}
.stat-card:after{border-color:rgba(189,133,137,.13)!important}
.stat-card .fs-2{background:var(--eh-pink)!important;color:var(--eh-burgundy)!important}
.stats-grid>.col-md-6:nth-child(2) .stat-card .fs-2{background:#f2e2dc!important;color:#80504b!important}
.stats-grid>.col-md-6:nth-child(3) .stat-card .fs-2{background:var(--eh-butter)!important;color:#766333!important}
.stats-grid>.col-md-6:nth-child(4) .stat-card .fs-2{background:#e3e8d8!important;color:#596443!important}
.stat-label{color:var(--eh-muted)!important}
.stat-number{color:var(--eh-burgundy)!important}
.content-card{border:1px solid var(--eh-line)!important;border-radius:20px!important;background:var(--eh-paper)!important;box-shadow:var(--eh-shadow)!important}
.content-card h4{color:var(--eh-burgundy)!important}
.content-subtitle{color:var(--eh-muted)!important}
.section-kicker{background:var(--eh-burgundy)!important;color:#fffdf8!important}
.table{color:var(--eh-ink)!important}
.table thead th{background:#f6e9e2!important;color:var(--eh-burgundy)!important;border-bottom:2px solid #e7cfca!important}
.table td{border-color:#f0e6dc!important}
.table tbody tr{background:var(--eh-paper)!important}
.table tbody tr:hover{background:#fbf1ed!important}
.table small{color:var(--eh-muted)!important}
.status-confirmed{background:#e8eadc!important;color:#626b45!important}
.status-in_progress{background:#f2e8c9!important;color:#80652d!important}
.status-completed{background:#e2e9d7!important;color:#596c40!important}
.btn-warning{background:var(--eh-butter)!important;color:#6c5425!important}
.btn-warning:hover{background:#dfd09a!important;color:#59441d!important}
.btn-success{background:var(--eh-sage)!important;color:#fff!important}
.btn-success:hover{background:#737a50!important;color:#fff!important}
.alert-success{background:#e7eadc!important;color:#596443!important}
.alert-danger{background:#f2dfdc!important;color:#824a45!important}
.page-footer{border-color:var(--eh-line)!important;color:var(--eh-muted)!important}
/* Remove the coloured unread indicator line */
.notification-item.unread{box-shadow:none!important;border-left:0!important}
/* Keep the notification dropdown in the same blue-grey style as My Profile */
.notification-menu{border:1px solid #d9dce5!important;border-radius:14px!important;background:#fffdf8!important;box-shadow:0 14px 36px rgba(78,54,41,.16)!important}
.notification-menu-header{background:#f7f8fb!important;border-bottom:1px solid #e4e6ec!important}
.notification-menu-header strong{color:#4e3629!important}
.notification-menu-header>div span{color:#8995a6!important}
.notification-unread-count{background:#e5e9f0!important;color:#61758f!important}
.notification-item{background:#fffdf8!important;border-bottom:1px solid #e9eaf0!important}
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


/* Richer accent colours while keeping the My Profile palette */
.hero-panel{border-color:#e3c2bd!important}
.hero-copy{background:linear-gradient(135deg,#fffdf8 0%,#f8e5e1 52%,#f1e8d5 100%)!important}
.eyebrow{color:#9a5558!important}
.page-title i{background:#e9c7c5!important;color:#7d3435!important;box-shadow:0 5px 14px rgba(125,52,53,.12)}
.booking-total{border:2px solid #bd8589!important;background:#f8e3e0!important}
.booking-total strong{color:#7d3435!important}
.stat-card:nth-child(1){background:linear-gradient(135deg,#fffdf8,#f4deda)!important;border-color:#d9aaa5!important}
.stat-card:nth-child(2){background:linear-gradient(135deg,#fffdf8,#f5e8c8)!important;border-color:#dfcc91!important}
.stat-card:nth-child(3){background:linear-gradient(135deg,#fffdf8,#e8ebd9)!important;border-color:#bdc49c!important}
.stat-card:nth-child(4){background:linear-gradient(135deg,#fffdf8,#e5e8ef)!important;border-color:#b9c2d2!important}
.stat-number{font-weight:700!important}
.section-kicker{background:#8b4945!important;color:#fffdf8!important}
.content-card h4 i{color:#9a5558!important}
.table thead th{background:#ead5d1!important;color:#55201d!important}
.table tbody tr:hover{background:#f8e9e6!important}
.status-confirmed{background:#e8eadc!important;color:#58643d!important}
.status-in_progress{background:#f1dfae!important;color:#74551d!important}
.status-completed{background:#dce7d8!important;color:#435c45!important}
.btn-warning{background:#e9ddaf!important;color:#624b1e!important;box-shadow:0 3px 9px rgba(116,85,29,.12)}
.btn-success{background:#8d9366!important;color:#fff!important;box-shadow:0 3px 9px rgba(67,92,69,.15)}
.btn-warning:hover{background:#ddc978!important}
.btn-success:hover{background:#737a50!important}



/* Provider dashboard palette: warm cream, deep burgundy, slate blue and soft pastel cards */
:root{
 --dash-cream:#f4eee7;--dash-paper:#fffaf5;--dash-burgundy:#4e2923;
 --dash-blue:#7b97aa;--dash-blue-pale:#dce8ef;--dash-pink:#e8c9c5;
 --dash-butter:#f0e4c8;--dash-sage:#dce6d8;--dash-line:#e4d2c7;
}
body{background:var(--dash-cream)!important;color:var(--dash-burgundy)!important}
.provider-announcement{background:#7892a8!important;color:#fffdf8!important}
.provider-announcement-item i{color:#f0e4c8!important}
.topbar{background:#fffaf5!important;border-bottom-color:var(--dash-line)!important}
.nav-brand,.nav-brand span,.nav-brand i,.center-nav a{color:var(--dash-burgundy)!important}
.center-nav a:hover,.center-nav a.active{color:var(--dash-blue)!important}
.center-nav a.active:after{background:var(--dash-blue)!important}
.top-icon{background:var(--dash-pink)!important;color:var(--dash-burgundy)!important}
.top-icon:hover{background:#d9b1ad!important;color:var(--dash-burgundy)!important}
.page-shell{color:var(--dash-burgundy)!important}
.hero-panel{background:#fffaf5!important;border:1px solid var(--dash-line)!important;box-shadow:0 10px 28px rgba(78,41,35,.09)!important}
.hero-photo{border-color:#fffaf5!important}
.hero-copy{background:linear-gradient(135deg,#fffaf5 0%,#f5e9df 100%)!important}
.eyebrow,.eyebrow:before{color:#9b625d!important;background-color:#9b625d!important}
.page-title,.booking-total strong{color:var(--dash-burgundy)!important}
.page-title i{background:var(--dash-pink)!important;color:var(--dash-burgundy)!important}
.page-description{color:#806b63!important}
.booking-total{border:1px solid #d7b6ad!important;background:var(--dash-butter)!important;color:var(--dash-burgundy)!important}
.hero-sparkle{color:#b98a52!important}.sparkle-two{color:#b97978!important}
.stats-grid .stat-card{border:1px solid var(--dash-line)!important;border-radius:3px!important;box-shadow:0 5px 14px rgba(78,41,35,.06)!important}
.stats-grid>.col-md-6:nth-child(1) .stat-card{background:var(--dash-butter)!important;border-color:#e0cfaa!important}
.stats-grid>.col-md-6:nth-child(2) .stat-card{background:#cbdce8!important;border-color:#b8cbd9!important}
.stats-grid>.col-md-6:nth-child(3) .stat-card{background:var(--dash-sage)!important;border-color:#c5d4c0!important}
.stats-grid>.col-md-6:nth-child(4) .stat-card{background:var(--dash-pink)!important;border-color:#d9b6b2!important}
.stat-card:after{border-color:rgba(78,41,35,.08)!important}
.stat-card .fs-2{background:rgba(255,255,255,.55)!important;color:var(--dash-burgundy)!important}
.stats-grid>.col-md-6:nth-child(2) .stat-card .fs-2,.stats-grid>.col-md-6:nth-child(3) .stat-card .fs-2,.stats-grid>.col-md-6:nth-child(4) .stat-card .fs-2{background:rgba(255,255,255,.55)!important;color:var(--dash-burgundy)!important}
.stat-label{color:#71574f!important}.stat-number{color:var(--dash-burgundy)!important}
.content-card{border:1px solid var(--dash-line)!important;border-radius:2px!important;background:#fffaf5!important;box-shadow:0 8px 20px rgba(78,41,35,.06)!important;padding:24px!important}
.content-card h4{color:var(--dash-burgundy)!important}
.content-card h4 i{color:var(--dash-blue)!important}
.content-subtitle{color:#806b63!important}
.section-kicker{background:var(--dash-burgundy)!important;color:#fffaf5!important}
.table{background:#fffaf5!important;color:var(--dash-burgundy)!important}
.table thead th{background:#cbdce8!important;color:var(--dash-burgundy)!important;border-bottom:2px solid #aebfcd!important}
.table td{border-color:#eadfd7!important}
.table tbody tr,.table tbody tr:nth-child(even){background:#fffaf5!important}
.table tbody tr:hover{background:#f8eee9!important}
.table small{color:#806b63!important}
.status-confirmed{background:var(--dash-sage)!important;color:#435c45!important}
.status-in_progress{background:var(--dash-butter)!important;color:#74551d!important}
.status-completed{background:#cbdce8!important;color:#36556b!important}
.btn-warning{background:#e9d49b!important;color:#60481c!important;box-shadow:none!important}
.btn-warning:hover{background:#ddc47d!important;color:#4e3917!important}
.btn-success{background:#7f916b!important;color:#fff!important;box-shadow:none!important}
.btn-success:hover{background:#657653!important;color:#fff!important}
.alert-success{background:var(--dash-sage)!important;color:#435c45!important}
.alert-danger{background:#efd5d1!important;color:#793f39!important}
.page-footer{border-color:var(--dash-line)!important;color:#806b63!important}


/* Announcement bar: compact sizing to match the reference navigation */
.provider-announcement{
    height:36px !important;
    min-height:36px !important;
    background:linear-gradient(100deg,#4b2a24 0%,#65483f 48%,#49677f 100%) !important;
    color:#fffaf4 !important;
    font-size:10px !important;
    font-weight:800 !important;
    letter-spacing:.15px !important;
}
.provider-announcement-track,.provider-announcement-group{height:36px !important;min-height:36px !important}
.provider-announcement-group{padding-left:3.1% !important;padding-right:3.1% !important;gap:14px !important}
.provider-announcement-item{gap:8px !important}
.provider-announcement-item i{color:#d9dce5 !important;font-size:13px !important}
@media(max-width:600px){
    .provider-announcement{height:34px !important;min-height:34px !important;font-size:9px !important}
    .provider-announcement-track,.provider-announcement-group{height:34px !important;min-height:34px !important}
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
        <a href="quotations.php">Quotations</a>
        <a href="bookings.php" class="active">Bookings</a>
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

        <a href="profile.php" class="top-icon" title="My Profile" aria-label="My Profile"><i class="bi bi-person"></i></a>
        <a href="../logout.php" class="top-icon" title="Log Out" aria-label="Log Out"><i class="bi bi-box-arrow-right"></i></a>
    </div>
</header>

<!-- MAIN CONTENT -->

<main class="page-shell">
    <section class="hero-panel">
        <div class="hero-photo" role="img" aria-label="Warm and welcoming home interior"></div>
        <div class="hero-copy">
            <span class="eyebrow">PROVIDER WORKSPACE / BOOKING MANAGEMENT</span>
            <h1 class="page-title"><i class="bi bi-calendar2-check" aria-hidden="true"></i> My Bookings</h1>
            <p class="page-description">Keep every service on track. Review confirmed bookings, follow each job as it progresses and keep customers informed along the way.</p>
            <div class="booking-total"><strong><?php echo $total; ?></strong><span>Total<br>Bookings</span></div>
        </div>
        <span class="hero-sparkle sparkle-one"><i class="bi bi-stars"></i></span>
        <span class="hero-sparkle sparkle-two"><i class="bi bi-heart-fill"></i></span>
    </section>

    <!-- FLASH MESSAGE -->

    <?php if ($message): ?>

        <div class="alert alert-<?php echo htmlspecialchars($message_type); ?> alert-dismissible fade show">

            <?php echo htmlspecialchars($message); ?>

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"></button>

        </div>

    <?php endif; ?>


    <!-- BOOKING STATISTICS -->

    <div class="stats-grid">

        <div class="col-md-6 col-xl-3">

            <div class="stat-card">

                <i class="bi bi-calendar-check fs-2 text-primary mb-3 d-block"></i>

                <div class="stat-label">
                    Total Bookings
                </div>

                <div class="stat-number">
                    <?php echo $total; ?>
                </div>

            </div>

        </div>


        <div class="col-md-6 col-xl-3">

            <div class="stat-card">

                <i class="bi bi-calendar2-check fs-2 text-primary mb-3 d-block"></i>

                <div class="stat-label">
                    Confirmed
                </div>

                <div class="stat-number">
                    <?php echo $confirmed; ?>
                </div>

            </div>

        </div>


        <div class="col-md-6 col-xl-3">

            <div class="stat-card">

                <i class="bi bi-tools fs-2 text-warning mb-3 d-block"></i>

                <div class="stat-label">
                    In Progress
                </div>

                <div class="stat-number">
                    <?php echo $in_progress; ?>
                </div>

            </div>

        </div>


        <div class="col-md-6 col-xl-3">

            <div class="stat-card">

                <i class="bi bi-check-circle fs-2 text-success mb-3 d-block"></i>

                <div class="stat-label">
                    Completed
                </div>

                <div class="stat-number">
                    <?php echo $completed; ?>
                </div>

            </div>

        </div>

    </div>


    <!-- BOOKING HISTORY -->

    <div class="content-card">

        <div class="section-kicker" style="display:inline-block;padding:6px 10px;margin-bottom:9px;border-radius:999px;background:#4B2A24;color:#FFFCF8;font-size:9px;font-weight:900;letter-spacing:1.2px;text-transform:uppercase">SERVICE DIRECTORY</div>
        <h4><i class="bi bi-list-check" style="color:#49677F;margin-right:7px"></i>Booking History</h4>
        <p class="content-subtitle">A complete overview of your confirmed, ongoing and completed service bookings</p>

        <div class="table-responsive">

            <table class="table table-hover align-middle">

                <thead>

                    <tr>
                        <th>Booking ID</th>
                        <th>Customer</th>
                        <th>Service</th>
                        <th>Location</th>
                        <th>Booking Date</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>

                </thead>


                <tbody>

                <?php if (count($bookings) > 0): ?>

                    <?php foreach ($bookings as $booking): ?>

                        <tr>

                            <td class="fw-semibold">
                                #<?php echo (int)$booking["booking_id"]; ?>
                            </td>


                            <td>

                                <strong>
                                    <?php echo htmlspecialchars($booking["customer_name"]); ?>
                                </strong>

                                <br>

                                <small class="text-secondary">
                                    <?php echo htmlspecialchars($booking["phone_number"] ?? ""); ?>
                                </small>

                            </td>


                            <td>

                                <strong>
                                    <?php echo htmlspecialchars($booking["category_name"]); ?>
                                </strong>

                                <br>

                                <small class="text-secondary">
                                    <?php echo htmlspecialchars($booking["description"]); ?>
                                </small>

                            </td>


                            <td>
                                <?php echo htmlspecialchars($booking["location"]); ?>
                            </td>


                            <td>
                                <?php echo date(
                                    "d M Y",
                                    strtotime($booking["booking_date"])
                                ); ?>
                            </td>


                            <td class="fw-semibold">
                                RM <?php echo number_format((float)$booking["amount"], 2); ?>
                            </td>


                            <td>

                                <span class="status-badge status-<?php echo htmlspecialchars($booking["booking_status"]); ?>">

                                    <?php
                                    echo htmlspecialchars(
                                        ucfirst(str_replace(
                                            "_",
                                            " ",
                                            $booking["booking_status"]
                                        ))
                                    );
                                    ?>

                                </span>

                            </td>


                            <td>

                                <?php if ($booking["booking_status"] === "confirmed"): ?>

                                    <form method="POST"
                                          onsubmit="return confirm('Start this service booking?');">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">

                                        <input type="hidden"
                                               name="booking_id"
                                               value="<?php echo (int)$booking["booking_id"]; ?>">

                                        <input type="hidden"
                                               name="status"
                                               value="in_progress">

                                        <button type="submit"
                                                name="update_booking"
                                                value="1"
                                                class="btn btn-sm btn-warning">

                                            <i class="bi bi-play-fill"></i>
                                            Start Service

                                        </button>

                                    </form>

                                <?php elseif ($booking["booking_status"] === "in_progress"): ?>

                                    <form method="POST"
                                          onsubmit="return confirm('Mark this service as completed?');">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">

                                        <input type="hidden"
                                               name="booking_id"
                                               value="<?php echo (int)$booking["booking_id"]; ?>">

                                        <input type="hidden"
                                               name="status"
                                               value="completed">

                                        <button type="submit"
                                                name="update_booking"
                                                value="1"
                                                class="btn btn-sm btn-success">

                                            <i class="bi bi-check-circle"></i>
                                            Complete Service

                                        </button>

                                    </form>

                                <?php elseif ($booking["booking_status"] === "completed"): ?>

                                    <span class="text-success fw-semibold">

                                        <i class="bi bi-check-circle-fill"></i>
                                        Completed

                                    </span>

                                <?php else: ?>

                                    <span class="text-muted">
                                        No further action
                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="8"
                            class="text-center text-secondary py-5">

                            <i class="bi bi-calendar-x fs-1 d-block mb-2"></i>

                            No bookings available yet.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <footer class="page-footer">EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME</footer>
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
$conn->close();
?>
