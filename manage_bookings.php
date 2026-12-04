
<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

// Safe output helper
if (!function_exists("e")) {
    function e($value): string {
        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
    }
}

// Admin access protection
if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "admin"
) {
    header("Location: ../login.php");
    exit();
}

$current_page = basename($_SERVER["PHP_SELF"]);
$admin_name = $_SESSION["full_name"] ?? "Administrator";
$unread_notifications = getUnreadNotificationCount($conn, (int)$_SESSION["user_id"]);

// Fetch the latest five notifications for the logged-in administrator.
$notification_stmt = $conn->prepare("
    SELECT notification_id, title, message, type, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 5
");
$recent_notifications = false;
if ($notification_stmt) {
    $admin_user_id = (int)$_SESSION["user_id"];
    $notification_stmt->bind_param("i", $admin_user_id);
    $notification_stmt->execute();
    $recent_notifications = $notification_stmt->get_result();
    $notification_stmt->close();
}

// CSRF protection
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$update_message = $_SESSION["booking_message"] ?? "";
$update_type = $_SESSION["booking_message_type"] ?? "success";

unset(
    $_SESSION["booking_message"],
    $_SESSION["booking_message_type"]
);

// Handle booking status update
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
        die("Invalid request. Please refresh the page.");
    }

    $booking_id = (int)($_POST["booking_id"] ?? 0);
    $new_status = $_POST["new_status"] ?? "";

    $allowed_transitions = [
        "confirmed" => ["in_progress", "cancelled"],
        "in_progress" => ["completed", "cancelled"]
    ];

    if ($booking_id <= 0) {

        $_SESSION["booking_message"] = "Invalid booking.";
        $_SESSION["booking_message_type"] = "danger";

    } else {

        $check = $conn->prepare("
            SELECT status
            FROM bookings
            WHERE booking_id = ?
        ");

        $check->bind_param("i", $booking_id);
        $check->execute();

        $booking_record = $check->get_result()->fetch_assoc();
        $check->close();

        if (!$booking_record) {

            $_SESSION["booking_message"] = "Booking not found.";
            $_SESSION["booking_message_type"] = "danger";

        } else {

            $current_status = $booking_record["status"];

            if (
                !isset($allowed_transitions[$current_status]) ||
                !in_array(
                    $new_status,
                    $allowed_transitions[$current_status],
                    true
                )
            ) {

                $_SESSION["booking_message"] = "Invalid booking status update.";
                $_SESSION["booking_message_type"] = "danger";

            } else {

                $update = $conn->prepare("
                    UPDATE bookings
                    SET status = ?
                    WHERE booking_id = ?
                ");

                $update->bind_param("si", $new_status, $booking_id);

                if ($update->execute() && $update->affected_rows === 1) {

                    $_SESSION["booking_message"] =
                        "Booking status updated successfully.";

                    $_SESSION["booking_message_type"] = "success";

                } else {

                    $_SESSION["booking_message"] =
                        "Unable to update booking status.";

                    $_SESSION["booking_message_type"] = "danger";
                }

                $update->close();
            }
        }
    }

    // Preserve current search and filter after updating
    $redirect_url = "manage_bookings.php?" . http_build_query([
        "search" => $_POST["search"] ?? "",
        "status" => $_POST["status"] ?? "all"
    ]);

    header("Location: " . $redirect_url);
    exit();
}

// Search and filter
$search = trim($_GET["search"] ?? "");
$status_filter = $_GET["status"] ?? "all";

$allowed_statuses = [
    "all",
    "confirmed",
    "in_progress",
    "completed",
    "cancelled"
];

if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = "all";
}

// Retrieve bookings
$sql = "
    SELECT
        b.booking_id,
        b.booking_date,
        b.status AS booking_status,
        b.created_at,

        q.amount,

        sr.description,
        sr.location,

        sc.category_name,

        customer_user.full_name AS customer_name,

        provider_user.full_name AS provider_name,

        (
            SELECT p.payment_status
            FROM payments p
            WHERE p.booking_id = b.booking_id
            ORDER BY p.payment_id DESC
            LIMIT 1
        ) AS payment_status

    FROM bookings b

    INNER JOIN quotations q
        ON b.quotation_id = q.quotation_id

    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id

    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id

    INNER JOIN customer c
        ON b.customer_id = c.customer_id

    INNER JOIN user customer_user
        ON c.user_id = customer_user.user_id

    INNER JOIN provider pr
        ON q.provider_id = pr.provider_id

    INNER JOIN user provider_user
        ON pr.user_id = provider_user.user_id

    WHERE (
        CAST(b.booking_id AS CHAR) LIKE ?
        OR customer_user.full_name LIKE ?
        OR provider_user.full_name LIKE ?
        OR sc.category_name LIKE ?
    )
";

$search_value = "%" . $search . "%";

$params = [
    $search_value,
    $search_value,
    $search_value,
    $search_value
];

$types = "ssss";

if ($status_filter !== "all") {
    $sql .= " AND b.status = ?";
    $params[] = $status_filter;
    $types .= "s";
}

$sql .= " ORDER BY b.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();

$bookings = $stmt->get_result();
$total_bookings = $bookings->num_rows;

// Booking status counts for the summary cards
$status_counts = [
    "confirmed" => 0,
    "in_progress" => 0,
    "completed" => 0,
    "cancelled" => 0
];

// Count statuses from all bookings
$count_result = $conn->query("
    SELECT status, COUNT(*) AS total
    FROM bookings
    GROUP BY status
");

if ($count_result) {
    while ($count_row = $count_result->fetch_assoc()) {
        if (isset($status_counts[$count_row["status"]])) {
            $status_counts[$count_row["status"]] = (int)$count_row["total"];
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Bookings | EaseHome</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
<style>
:root{--cream:#F4EEE7;--paper:#FFFCF8;--brown:#4B2A24;--brown-soft:#65483F;--muted:#88756E;--blue:#7892A8;--blue-deep:#49677F;--blue-soft:#C8D9E8;--blue-pale:#EEF3F7;--pink:#E7C9C5;--rose:#A96F68;--line:#E3D5CC;--sage:#DCE7D8;--gold:#F0E3C9}
*{box-sizing:border-box}html,body{min-height:100%;}body{margin:0;background:var(--cream);color:var(--brown-soft);font-family:'Nunito',sans-serif;overflow-x:hidden}a{text-decoration:none}
/* Announcement bar: continuous right-to-left movement */
.admin-announcement{
    width:100%;
    height:36px;
    min-height:36px;
    overflow:hidden;
    background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F);
    color:#FFF9F2;
    font-family:'Nunito',sans-serif;
    font-size:10px;
    font-weight:800;
    letter-spacing:.25px;
    white-space:nowrap;
}
.announcement-track{
    display:flex;
    width:200%;
    height:36px;
    animation:easehomeAnnouncementMarquee 36s linear infinite;
    will-change:transform;
}
.announcement-group{
    display:grid;
    grid-template-columns:1fr 1fr 1fr;
    align-items:center;
    gap:16px;
    flex:0 0 50%;
    width:50%;
    height:36px;
    padding:0 5.5%;
}
.admin-announcement-item{
    display:flex;
    align-items:center;
    gap:8px;
    min-width:0;
    white-space:nowrap;
}
.admin-announcement-item:first-child{justify-content:flex-start}
.admin-announcement-item.center{justify-content:center;text-align:center}
.admin-announcement-item.right{justify-content:flex-end;text-align:right}
.admin-announcement-item i{color:#DCEAF5;font-size:13px;flex:0 0 auto}
@keyframes easehomeAnnouncementMarquee{
    from{transform:translateX(0)}
    to{transform:translateX(-50%)}
}
@media(max-width:900px){
    .announcement-group{padding:0 22px;gap:12px}
    .announcement-group{grid-template-columns:1fr 1fr 1fr}
}
@media(max-width:600px){
    .announcement-track{animation-duration:36s}
    .announcement-group{padding:0 14px;gap:10px}
    .admin-announcement-item{gap:6px}
    .admin-announcement-item.center{display:none}
    .announcement-group{grid-template-columns:1fr 1fr}
    .admin-announcement-item.right{justify-content:flex-end}
}
/* Shared EaseHome admin navigation */

.admin-topbar{position:sticky;top:0;z-index:1050;display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;width:100%;min-height:57px;padding:7px 4.5%;margin:0;background:var(--paper);border-bottom:1px solid var(--line)}
.admin-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;color:var(--brown)!important;white-space:nowrap}.admin-brand span{font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1;color:var(--brown)}.admin-brand i{font-size:19px;color:var(--brown)}
.admin-navlinks{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}.admin-navlinks a{position:relative;padding:0;color:var(--brown);font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;transition:color .2s}.admin-navlinks a:hover,.admin-navlinks a.active{color:var(--blue-deep)}.admin-navlinks a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--rose)}
.admin-navright{display:flex;align-items:center;justify-content:flex-end;gap:9px}.admin-navright a{display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;border-radius:50%;background:var(--pink);color:var(--brown);font-size:15px;transition:.2s}.admin-navright a:hover{background:var(--blue-soft)}
.page-shell{width:min(1450px,92%);margin:0 auto;padding:42px 0 0}.page-intro{display:block;margin-bottom:28px}
.eyebrow{display:flex;align-items:center;gap:9px;margin-bottom:10px;color:var(--blue-deep);font-size:10px;font-weight:900;letter-spacing:1.8px;text-transform:uppercase}
.eyebrow:before{content:"";width:30px;height:2px;background:var(--blue)}
.heading-row{display:flex;align-items:center;gap:15px}
.heading-icon{display:grid;place-items:center;flex:0 0 36px;width:36px;height:36px;color:var(--blue);font-size:29px;line-height:1}
.page-intro h1{margin:0;color:var(--brown);font-family:'Playfair Display',serif;font-size:clamp(29px,2.5vw,38px);font-weight:600;letter-spacing:-.55px;line-height:1.12}
.page-intro p{max-width:650px;margin:7px 0 0;color:var(--muted);font-size:13px;line-height:1.6}
.intro-mark{display:none}
/* Summary strip */
.summary-strip{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:22px}.metric-card{position:relative;display:flex;align-items:center;gap:14px;min-height:104px;padding:18px 20px;overflow:hidden;border:1px solid var(--line);border-radius:15px;background:var(--paper);box-shadow:0 5px 16px rgba(75,42,36,.045)}.metric-icon{display:grid;place-items:center;width:43px;height:43px;flex:0 0 43px;border-radius:13px;background:var(--blue-pale);color:var(--blue-deep);font-size:19px}.metric-card:nth-child(2) .metric-icon{background:#F5E8E4;color:#94645D}.metric-card:nth-child(3) .metric-icon{background:var(--sage);color:#52694F}.metric-card:nth-child(4) .metric-icon{background:var(--gold);color:#80652F}.metric-label{margin-bottom:3px;color:var(--muted);font-size:10px;font-weight:900;letter-spacing:.6px;text-transform:uppercase}.metric-value{color:var(--brown);font-family:'Playfair Display',serif;font-size:27px;font-weight:700;line-height:1.1}.metric-note{margin-top:3px;color:var(--muted);font-size:10px}
/* Search panel */
.surface{border:1px solid var(--line);border-radius:17px;background:var(--paper);box-shadow:0 6px 22px rgba(75,42,36,.045)}.filter-panel{padding:22px 24px;margin-bottom:22px}.section-heading{display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:16px}.section-heading h2{margin:0;color:var(--brown);font-size:16px;font-weight:900}.section-heading p{margin:4px 0 0;color:var(--muted);font-size:11px}.filter-grid{display:grid;grid-template-columns:minmax(240px,1.7fr) minmax(170px,.8fr) auto;gap:13px;align-items:end}.form-label{margin-bottom:7px;color:var(--brown);font-size:11px;font-weight:900}.form-control,.form-select{min-height:43px;border:1px solid var(--line);border-radius:10px;background:#FFFAF6;color:var(--brown-soft);font-family:'Nunito',sans-serif;font-size:12px}.form-control:focus,.form-select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(120,146,168,.15)}.filter-actions{display:flex;gap:8px}.btn-search,.btn-reset{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:43px;padding:0 17px;border-radius:10px;font-family:'Nunito',sans-serif;font-size:11px;font-weight:900;white-space:nowrap}.btn-search{border:1px solid var(--brown);background:var(--brown);color:#fff}.btn-search:hover{background:#654238;color:#fff}.btn-reset{border:1px solid var(--line);background:var(--paper);color:var(--brown)}.btn-reset:hover{background:var(--blue-pale);color:var(--blue-deep)}
/* Booking list */
.bookings-panel{padding:22px 24px 8px}.list-head{display:flex;align-items:center;justify-content:space-between;gap:15px;padding-bottom:17px;border-bottom:1px solid var(--line)}.list-head h2{margin:0;color:var(--brown);font-size:17px;font-weight:900}.list-head p{margin:4px 0 0;color:var(--muted);font-size:11px}.result-count{padding:7px 12px;border-radius:30px;background:var(--blue-pale);color:var(--blue-deep);font-size:10px;font-weight:900;white-space:nowrap}
.booking-card{display:grid;grid-template-columns:minmax(170px,1.1fr) minmax(150px,1fr) minmax(145px,.9fr) minmax(130px,.8fr) minmax(130px,.8fr) minmax(145px,.9fr);gap:17px;align-items:center;padding:19px 2px;border-bottom:1px solid var(--line)}.booking-card:last-child{border-bottom:0}.booking-main{display:flex;align-items:flex-start;gap:11px;min-width:0}.booking-symbol{display:grid;place-items:center;width:38px;height:38px;flex:0 0 38px;border-radius:12px;background:var(--blue-pale);color:var(--blue-deep);font-size:16px}.booking-id{color:var(--brown);font-size:12px;font-weight:900}.booking-date{margin-top:4px;color:var(--muted);font-size:10px}.field-label{margin-bottom:5px;color:#9A8981;font-size:9px;font-weight:900;letter-spacing:.65px;text-transform:uppercase}.field-value{color:var(--brown-soft);font-size:11px;font-weight:800;overflow-wrap:anywhere}.field-sub{margin-top:3px;color:var(--muted);font-size:10px;overflow-wrap:anywhere}.status-stack{display:flex;flex-direction:column;align-items:flex-start;gap:6px}.custom-badge{display:inline-flex;align-items:center;gap:5px;padding:6px 9px;border-radius:30px;font-size:9px;font-weight:900;white-space:nowrap}.badge-confirmed,.badge-paid{background:#DCE7D8;color:#435C45}.badge-progress,.badge-pending{background:var(--blue-pale);color:var(--blue-deep)}.badge-completed{background:#E5EBDD;color:#52694F}.badge-cancelled,.badge-failed{background:#F3DEDA;color:#874D46}.badge-unknown{background:#E9E0D8;color:#65544D}.payment-label{color:var(--muted);font-size:9px;font-weight:800}.action-form{min-width:0}.action-select{width:100%;min-height:33px;margin-bottom:6px;padding:5px 8px;border:1px solid var(--line);border-radius:8px;background:#FFFAF6;color:var(--brown);font-family:'Nunito',sans-serif;font-size:10px}.btn-update{display:inline-flex;align-items:center;justify-content:center;gap:5px;width:100%;min-height:32px;border:0;border-radius:8px;background:var(--brown);color:white;font-family:'Nunito',sans-serif;font-size:10px;font-weight:900}.btn-update:hover{background:var(--blue-deep);color:#fff}.no-action{color:var(--muted);font-size:10px}.empty-state{padding:55px 20px;text-align:center;color:var(--muted)}.empty-state i{display:block;margin-bottom:10px;color:var(--blue);font-size:30px}.empty-state strong{display:block;margin-bottom:5px;color:var(--brown);font-size:14px}
.alert{border:0;border-radius:11px;padding:13px 16px;font-size:12px;font-weight:800}.alert-success{background:var(--sage);color:#435C45}.alert-danger{background:#F3DEDA;color:#874D46}.alert-warning{background:var(--gold);color:#795B2D}
.footer-wrap{width:min(1450px,92%);margin:22px auto 0;padding:15px 0 20px;border-top:1px solid var(--line);text-align:center;color:var(--muted);font-size:9px;letter-spacing:.8px}
@media(max-width:1100px){.admin-topbar{grid-template-columns:1fr auto;gap:12px}.admin-navlinks{grid-column:1/-1;grid-row:2;flex-wrap:wrap;padding:5px 0 3px}.admin-navright{grid-column:2;grid-row:1}.booking-card{grid-template-columns:repeat(3,minmax(0,1fr));gap:15px}.action-form{max-width:190px}}
@media(max-width:700px){.admin-topbar{padding:9px 16px}.admin-brand span{font-size:29px}.admin-navlinks{justify-content:flex-start;overflow-x:auto;flex-wrap:nowrap;width:100%;gap:17px;padding:7px 0}.admin-navlinks a{font-size:8px}.admin-navright{gap:5px}.page-shell{width:92%;padding-top:28px}.page-intro p{font-size:12px}.heading-row{gap:13px}.heading-icon{flex-basis:32px;width:32px;font-size:26px}.summary-strip{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.metric-card{min-height:86px;padding:13px}.metric-icon{width:36px;height:36px;flex-basis:36px;font-size:16px}.metric-value{font-size:23px}.filter-panel,.bookings-panel{padding:17px 15px}.filter-grid{grid-template-columns:1fr}.filter-actions>*{flex:1}.booking-card{grid-template-columns:1fr 1fr;gap:13px;padding:16px 0}.booking-main{grid-column:1/-1}.action-form{max-width:none}.footer-wrap{width:92%}}
@media(max-width:390px){.summary-strip{grid-template-columns:1fr}.booking-card{grid-template-columns:1fr}.booking-main{grid-column:auto}.page-intro h1{font-size:26px}}

/* Manage Users page hero treatment */
.main {
    width: min(1440px, 100%);
    margin: 0 auto;
    padding: 34px clamp(16px, 3.5vw, 48px) 0;
}
.page-heading {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 20px;
    margin: 10px 0 25px;
    padding: 22px 26px;
    border: 1px solid var(--line);
    border-radius: 16px;
    background: var(--paper);
    box-shadow: 0 6px 20px rgba(75,42,36,.045);
}
.heading-kicker {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    color: var(--blue-deep);
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 1.7px;
    text-transform: uppercase;
}
.heading-kicker:before {
    content: "";
    width: 24px;
    height: 2px;
    background: var(--blue);
}
.page-heading h1 {
    margin: 0;
    color: var(--brown);
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(29px, 3.4vw, 42px);
    font-weight: 600;
    letter-spacing: -.5px;
    line-height: 1.2;
}
.page-heading h1 i {
    margin-right: 8px;
    color: var(--blue);
    font-size: .82em;
    vertical-align: 2px;
}
.page-heading p {
    margin: 8px 0 0;
    color: var(--muted);
    font-size: 13px;
}
.heading-note {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    border: 1px solid var(--line);
    border-radius: 999px;
    background: var(--paper);
    color: var(--brown-soft);
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
}
.heading-note i {
    color: var(--blue);
    font-size: 15px;
}
@media(max-width:700px) {
    .main { width: 100%; padding: 28px 4% 0; }
    .page-heading { align-items: flex-start; flex-direction: column; gap: 12px; margin: 6px 0 22px; padding: 18px 17px; }
    .page-heading h1 { font-size: 29px; }
    .page-heading p { font-size: 12px; line-height: 1.6; }
    .heading-note { padding: 8px 12px; font-size: 10px; }
}

/* BOOKING DIRECTORY: polished, colourful EaseHome redesign */
body {
    background:
        radial-gradient(ellipse at 3% 13%, rgba(192,45,121,.17), transparent 31rem),
        radial-gradient(ellipse at 97% 22%, rgba(73,103,127,.22), transparent 32rem),
        radial-gradient(ellipse at 78% 94%, rgba(120,145,118,.16), transparent 27rem),
        linear-gradient(135deg,#F8F0EA 0%,#F1EAE5 52%,#F5F0EA 100%) !important;
    background-attachment: fixed !important;
}
.admin-topbar { box-shadow:0 5px 18px rgba(45,54,72,.07); backdrop-filter:blur(12px); }
.page-shell { padding-top:30px !important; }
.page-heading {
    position:relative; isolation:isolate; overflow:hidden;
    display:flex; align-items:center !important; justify-content:space-between;
    min-height:145px; padding:23px 30px !important; margin:8px 0 22px !important;
    border:1px solid rgba(255,255,255,.42) !important; border-radius:19px !important;
    background:linear-gradient(112deg,#B83278 0%,#874A9E 48%,#315F91 100%) !important;
    box-shadow:0 15px 32px rgba(91,45,112,.19) !important;
}
.page-heading:before,.page-heading:after {
    content:""; position:absolute; z-index:-1; border:1px solid rgba(255,255,255,.27);
    border-radius:50%; pointer-events:none;
}
.page-heading:before { width:270px;height:270px;right:12%;top:-190px;box-shadow:0 0 0 22px rgba(255,255,255,.065),0 0 0 48px rgba(255,255,255,.04); }
.page-heading:after { width:210px;height:210px;right:-48px;bottom:-145px;box-shadow:0 0 0 17px rgba(255,255,255,.07),0 0 0 37px rgba(255,255,255,.04); }
.page-heading > div,.page-heading .heading-note { position:relative;z-index:1; }
.heading-kicker { color:#FCE5F0 !important; letter-spacing:1.9px !important; }
.heading-kicker:before { background:#FFD0E7 !important;width:27px;height:3px; }
.page-heading h1 { color:#fff !important;font-size:clamp(30px,3.2vw,40px) !important; }
.page-heading h1 i { color:#FFE0EE !important; }
.page-heading p { color:rgba(255,255,255,.88) !important;font-size:12.5px !important; }
.heading-note { color:#fff !important;background:rgba(24,39,66,.27) !important;border:1px solid rgba(255,255,255,.48) !important;backdrop-filter:blur(9px);box-shadow:inset 0 1px 0 rgba(255,255,255,.16); }
.heading-note i { color:#FFD0E7 !important; }
.summary-strip { gap:13px !important;margin-bottom:20px !important; }
.metric-card { min-height:100px !important;border:1px solid rgba(255,255,255,.32) !important;border-radius:16px !important;box-shadow:0 10px 22px rgba(55,48,68,.12) !important;transition:transform .2s ease,box-shadow .2s ease; }
.metric-card:hover { transform:translateY(-3px);box-shadow:0 14px 27px rgba(55,48,68,.17) !important; }
.metric-card:nth-child(1) { background:linear-gradient(135deg,#4B2A24,#765047) !important; }
.metric-card:nth-child(2) { background:linear-gradient(135deg,#A43B68,#C45C83) !important; }
.metric-card:nth-child(3) { background:linear-gradient(135deg,#365B78,#6286A0) !important; }
.metric-card:nth-child(4) { background:linear-gradient(135deg,#526D55,#82966F) !important; }
.metric-card .metric-label,.metric-card .metric-value,.metric-card .metric-note { color:#FFFCF8 !important; }
.metric-card .metric-label { opacity:.83; }
.metric-card .metric-icon { width:46px;height:46px;flex-basis:46px;background:rgba(255,255,255,.16) !important;border:1px solid rgba(255,255,255,.26);color:#fff !important;font-size:20px; }
.surface { border:1px solid #E2D4CD !important;border-radius:18px !important;background:rgba(255,252,248,.94) !important;box-shadow:0 12px 27px rgba(75,42,36,.07) !important; }
.filter-panel { padding:21px 23px !important;border-top:4px solid #7892A8 !important; }
.section-heading h2,.list-head h2 { color:#40211D !important;font-family:'Playfair Display',Georgia,serif;font-size:19px !important; }
.section-heading p,.list-head p { color:#88756E !important; }
.form-control,.form-select,.action-select { border-color:#D8C8C0 !important;background:#FFFAF7 !important; }
.form-control:focus,.form-select:focus,.action-select:focus { border-color:#7892A8 !important;box-shadow:0 0 0 3px rgba(120,146,168,.17) !important; }
.btn-search { background:linear-gradient(110deg,#4B2A24,#765047) !important;box-shadow:0 5px 12px rgba(75,42,36,.16); }
.btn-search:hover { background:linear-gradient(110deg,#365B78,#49677F) !important; }
.btn-reset { border-color:#D8C8C0 !important;background:#F8EFEB !important; }
.btn-reset:hover { background:#E3ECF3 !important; }
.bookings-panel { padding:20px 23px 8px !important; }
.list-head { padding-bottom:16px !important;border-bottom:1px solid #E7DAD3 !important; }
.result-count { background:#E3ECF3 !important;color:#365B78 !important;border:1px solid #C8D9E8; }
.booking-card { position:relative;gap:14px !important;padding:20px 10px !important;border-bottom:1px solid #E9DED7 !important;transition:background .18s ease; }
.booking-card:hover { background:linear-gradient(90deg,rgba(227,236,243,.50),rgba(255,252,248,0)); }
.booking-card:before { content:"";position:absolute;left:0;top:20px;bottom:20px;width:3px;border-radius:4px;background:linear-gradient(180deg,#B83278,#7892A8);opacity:.75; }
.booking-symbol { width:42px;height:42px;flex-basis:42px;border-radius:13px;background:#E3ECF3 !important;color:#365B78 !important;box-shadow:0 4px 10px rgba(54,91,120,.10); }
.booking-id { color:#40211D !important;font-size:12px !important; }
.field-label { color:#9A6B72 !important;letter-spacing:.75px !important; }
.field-value { color:#4B2A24 !important; }
.custom-badge { padding:6px 10px !important; }
.btn-update { background:linear-gradient(110deg,#4B2A24,#765047) !important;box-shadow:0 4px 10px rgba(75,42,36,.13); }
.btn-update:hover { background:linear-gradient(110deg,#365B78,#49677F) !important; }
.empty-state { border-radius:14px;background:linear-gradient(135deg,#F7EEF2,#EDF3F7);margin-top:17px; }
.footer-wrap { border-color:#DCCBC2 !important;color:#8A7770 !important; }
/* Matching blue-grey administrator notification dropdown */
.admin-navright .admin-notification-wrap { position:relative !important;display:inline-flex !important;align-items:center !important;flex:0 0 31px !important;width:31px !important;height:31px !important; }
.admin-navright .admin-notification-toggle { position:relative !important;display:inline-flex !important;align-items:center !important;justify-content:center !important;width:31px !important;height:31px !important;min-width:31px !important;padding:0 !important;border:0 !important;border-radius:50% !important;background:#E7C9C5 !important;color:#4B2A24 !important;cursor:pointer !important; }
.admin-navright .admin-notification-toggle:hover,.admin-navright .admin-notification-toggle[aria-expanded="true"] { background:#DDB3AD !important;color:#4B2A24 !important; }
.admin-navright .admin-notification-toggle > i { font-size:15px !important; }
.admin-notification-badge { position:absolute !important;top:-5px !important;right:-7px !important;display:grid !important;place-items:center !important;min-width:16px !important;height:16px !important;padding:0 4px !important;border:2px solid #FFFCF8 !important;border-radius:20px !important;background:#A96F68 !important;color:#fff !important;font:800 8px 'Nunito',sans-serif !important; }
.admin-navright .dropdown-menu.admin-notification-menu { position:absolute !important;inset:100% 0 auto auto !important;transform:translate3d(0,12px,0) !important;width:360px !important;max-width:calc(100vw - 24px) !important;min-width:0 !important;margin:0 !important;padding:0 !important;border:1px solid #D9E0E8 !important;border-radius:13px !important;overflow:hidden !important;background:#FFFCF8 !important;box-shadow:0 12px 30px rgba(75,42,36,.16) !important;z-index:2000 !important; }
.admin-notification-heading { display:flex !important;align-items:center !important;justify-content:space-between !important;gap:12px !important;padding:14px 16px !important;background:#E7EDF2 !important;border-bottom:1px solid #C8D9E8 !important; }
.admin-notification-heading strong { display:block;color:#4B2A24;font:700 14px 'Playfair Display',serif; }
.admin-notification-heading small { display:block;margin-top:2px;color:#88756E;font:600 10px 'Nunito',sans-serif; }
.admin-notification-heading > span { padding:5px 9px;border-radius:20px;background:#C8D9E8;color:#49677F;font:800 9px 'Nunito',sans-serif;white-space:nowrap; }
.admin-notification-list { max-height:330px !important;overflow-y:auto !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item { position:relative !important;display:flex !important;align-items:flex-start !important;justify-content:flex-start !important;gap:11px !important;width:100% !important;min-width:0 !important;height:auto !important;min-height:0 !important;padding:13px 14px !important;border:0 !important;border-bottom:1px solid #E9DED6 !important;border-radius:0 !important;background:#FFFCF8 !important;color:#65483F !important;text-align:left !important;white-space:normal !important;text-decoration:none !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item:hover,.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item.unread { background:#EEF3F7 !important;color:#4B2A24 !important; }
.admin-notification-icon { flex:0 0 34px;width:34px;height:34px;display:grid;place-items:center;border-radius:10px;background:#DCE7EF;color:#49677F; }
.admin-notification-copy { min-width:0;flex:1;display:block; }
.admin-notification-copy strong { display:block;margin-bottom:3px;color:#4B2A24;font:800 11px 'Nunito',sans-serif; }
.admin-notification-copy > span { display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;color:#786B64;font:500 10px/1.5 'Nunito',sans-serif; }
.admin-notification-copy small { display:block;margin-top:5px;color:#8995A6;font:600 9px 'Nunito',sans-serif; }
.admin-notification-dot { flex:0 0 7px;width:7px;height:7px;margin-top:5px;border-radius:50%;background:#6F91AC; }
.admin-notification-empty { display:flex;flex-direction:column;align-items:center;gap:8px;padding:27px 15px;color:#88756E;font:600 11px 'Nunito',sans-serif;text-align:center; }
.admin-notification-empty i { color:#7892A8;font-size:23px; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer { position:relative !important;display:block !important;width:100% !important;min-width:0 !important;height:auto !important;min-height:0 !important;margin:0 !important;padding:12px 15px !important;border:0 !important;border-radius:0 !important;background:#E7EDF2 !important;color:#4B2A24 !important;font:900 10px/1.5 'Nunito',sans-serif !important;text-align:center !important;white-space:normal !important;text-decoration:none !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer:hover { background:#DCE7EF !important;color:#49677F !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer i { display:inline !important;font-size:11px !important; }
@media(max-width:700px) { .page-heading { min-height:0;padding:21px 19px !important;align-items:flex-start !important;flex-direction:column;gap:12px; }.summary-strip { grid-template-columns:repeat(2,minmax(0,1fr)); }.booking-card { padding:17px 8px !important; }.admin-navright .dropdown-menu.admin-notification-menu { width:min(360px,calc(100vw - 24px)) !important;right:-40px !important; } }
@media(max-width:390px) { .summary-strip { grid-template-columns:1fr; } }

</style>

<style id="brown-booking-summary-cards">
/* Give all four booking summary cards a consistent EaseHome brown treatment */
.summary-strip .metric-card {
    background: linear-gradient(135deg, #4B2A24 0%, #65483F 100%) !important;
    border: 1px solid rgba(75,42,36,.28) !important;
    box-shadow: 0 7px 18px rgba(75,42,36,.12) !important;
}
.summary-strip .metric-label { color: #E8DAD4 !important; }
.summary-strip .metric-value { color: #FFFCF8 !important; }
.summary-strip .metric-note { color: #E6DAD5 !important; }
.summary-strip .metric-icon,
.summary-strip .metric-card:nth-child(2) .metric-icon,
.summary-strip .metric-card:nth-child(3) .metric-icon,
.summary-strip .metric-card:nth-child(4) .metric-icon {
    background: rgba(255,255,255,.13) !important;
    border: 1px solid rgba(255,255,255,.20) !important;
    color: #F4EEE7 !important;
}
</style>


<style id="bold-booking-status-boxes">
/* Bold, colour-coded booking summary cards */
.summary-strip .metric-card {
    border: 1px solid transparent !important;
    box-shadow: 0 8px 20px rgba(75,42,36,.13) !important;
}
.summary-strip .metric-card:nth-child(1) {
    background: linear-gradient(135deg, #4B2A24 0%, #70483E 100%) !important;
    border-color: #4B2A24 !important;
}
.summary-strip .metric-card:nth-child(2) {
    background: linear-gradient(135deg, #985B53 0%, #B8786D 100%) !important;
    border-color: #985B53 !important;
}
.summary-strip .metric-card:nth-child(3) {
    background: linear-gradient(135deg, #3F617A 0%, #5D819A 100%) !important;
    border-color: #3F617A !important;
}
.summary-strip .metric-card:nth-child(4) {
    background: linear-gradient(135deg, #526D55 0%, #789176 100%) !important;
    border-color: #526D55 !important;
}
.summary-strip .metric-card .metric-label,
.summary-strip .metric-card .metric-value,
.summary-strip .metric-card .metric-note {
    color: #FFFCF8 !important;
}
.summary-strip .metric-card .metric-icon {
    background: rgba(255,252,248,.16) !important;
    color: #FFFCF8 !important;
    border: 1px solid rgba(255,252,248,.25) !important;
}
</style>

<style id="booking-directory-readable-compact">
/* Make booking information easier to read while reducing excess card height. */
.bookings-panel {
    padding: 17px 22px 5px !important;
}
.list-head {
    padding-bottom: 13px !important;
}
.list-head h2 {
    font-size: 20px !important;
}
.list-head p {
    font-size: 12px !important;
}
.result-count {
    padding: 8px 13px !important;
    font-size: 11px !important;
}
.booking-card {
    gap: 16px !important;
    padding: 14px 10px !important;
    grid-template-columns: minmax(175px,1.05fr) minmax(150px,1fr) minmax(150px,1fr) minmax(145px,.95fr) minmax(165px,1fr) minmax(145px,.9fr) !important;
}
.booking-card:before {
    top: 14px !important;
    bottom: 14px !important;
}
.booking-symbol {
    width: 44px !important;
    height: 44px !important;
    flex-basis: 44px !important;
    font-size: 18px !important;
}
.booking-id {
    font-size: 14px !important;
}
.booking-date {
    margin-top: 5px !important;
    font-size: 11px !important;
}
.field-label {
    margin-bottom: 6px !important;
    font-size: 10px !important;
    letter-spacing: .8px !important;
}
.field-value {
    font-size: 13px !important;
    line-height: 1.35 !important;
}
.field-sub {
    margin-top: 4px !important;
    font-size: 11px !important;
}
.status-stack {
    gap: 6px !important;
}
.custom-badge {
    padding: 7px 10px !important;
    font-size: 10px !important;
}
.no-action {
    font-size: 11px !important;
}
.action-select {
    font-size: 11px !important;
}
.btn-update {
    min-height: 35px !important;
    font-size: 11px !important;
}
@media(max-width:1100px) {
    .booking-card {
        grid-template-columns: repeat(3,minmax(0,1fr)) !important;
        gap: 15px !important;
        padding: 16px 8px !important;
    }
}
@media(max-width:700px) {
    .bookings-panel { padding: 16px 14px 5px !important; }
    .booking-card { grid-template-columns: 1fr 1fr !important; gap: 13px !important; }
    .booking-main { grid-column: 1 / -1; }
    .field-label { font-size: 9px !important; }
    .field-value { font-size: 12px !important; }
}
@media(max-width:390px) {
    .booking-card { grid-template-columns: 1fr !important; }
    .booking-main { grid-column: auto; }
}
</style>

</head>
<body>
<div class="admin-announcement" role="note" aria-label="EaseHome service information">
    <div class="announcement-track">
        <div class="announcement-group">
            <div class="admin-announcement-item">
                <i class="bi bi-house-heart-fill" aria-hidden="true"></i>
                <span>Your trusted home maintenance partner</span>
            </div>
            <div class="admin-announcement-item center">
                <span>Manage your EaseHome service directory with care</span>
                <i class="bi bi-stars" aria-hidden="true"></i>
            </div>
            <div class="admin-announcement-item right">
                <i class="bi bi-shield-check" aria-hidden="true"></i>
                <span>Reliable Providers&nbsp; | &nbsp;Safe &amp; Secure</span>
            </div>
        </div>
        <div class="announcement-group" aria-hidden="true">
            <div class="admin-announcement-item">
                <i class="bi bi-house-heart-fill" aria-hidden="true"></i>
                <span>Your trusted home maintenance partner</span>
            </div>
            <div class="admin-announcement-item center">
                <span>Manage your EaseHome service directory with care</span>
                <i class="bi bi-stars" aria-hidden="true"></i>
            </div>
            <div class="admin-announcement-item right">
                <i class="bi bi-shield-check" aria-hidden="true"></i>
                <span>Reliable Providers&nbsp; | &nbsp;Safe &amp; Secure</span>
            </div>
        </div>
    </div>
</div>
<header class="admin-topbar">
    <a class="admin-brand" href="dashboard.php"><i class="bi bi-house-heart-fill"></i><span>EaseHome</span></a>
    <nav class="admin-navlinks" aria-label="Administrator navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="manage_users.php">Users</a>
        <a href="manage_providers.php">Providers</a>
        <a href="manage_categories.php">Categories</a>
        <a class="active" href="manage_bookings.php">Bookings</a>
        <a href="manage_complaints.php">Complaints</a>
    </nav>
    <div class="admin-navright">
        <div class="admin-notification-wrap dropdown">
            <button class="admin-notification-toggle" type="button" id="adminNotificationDropdown"
                    data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
                    aria-label="Open notifications" title="Notifications">
                <i class="bi bi-bell" aria-hidden="true"></i>
                <?php if ($unread_notifications > 0): ?>
                    <span class="admin-notification-badge"><?php echo $unread_notifications > 99 ? "99+" : (int)$unread_notifications; ?></span>
                <?php endif; ?>
            </button>
            <div class="dropdown-menu dropdown-menu-end admin-notification-menu" aria-labelledby="adminNotificationDropdown">
                <div class="admin-notification-heading">
                    <div><strong>Notifications</strong><small>Here's what's happening</small></div>
                    <span><?php echo (int)$unread_notifications; ?> new</span>
                </div>
                <div class="admin-notification-list">
                    <?php if ($recent_notifications && $recent_notifications->num_rows > 0): ?>
                        <?php while ($notification = $recent_notifications->fetch_assoc()): ?>
                            <a class="admin-notification-item <?php echo !(int)$notification['is_read'] ? 'unread' : ''; ?>" href="../notifications.php">
                                <span class="admin-notification-icon"><i class="bi bi-bell" aria-hidden="true"></i></span>
                                <span class="admin-notification-copy">
                                    <strong><?php echo htmlspecialchars($notification['title'] ?? 'Notification', ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <span><?php echo htmlspecialchars($notification['message'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                                    <small><?php echo !empty($notification['created_at']) ? htmlspecialchars(date('d M Y, g:i A', strtotime($notification['created_at'])), ENT_QUOTES, 'UTF-8') : ''; ?></small>
                                </span>
                                <?php if (!(int)$notification['is_read']): ?><i class="admin-notification-dot" aria-label="Unread"></i><?php endif; ?>
                            </a>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="admin-notification-empty"><i class="bi bi-bell-slash" aria-hidden="true"></i><span>You're all caught up. No notifications yet.</span></div>
                    <?php endif; ?>
                </div>
                <a class="admin-notification-footer" href="../notifications.php">View all notifications <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </div>
        </div>
        <a href="../logout.php" title="Log out" aria-label="Log out"><i class="bi bi-box-arrow-right"></i></a>
    </div>
</header>

<main class="main">
    <section class="page-heading">
        <div>
            <div class="heading-kicker">ADMINISTRATION / BOOKING DIRECTORY</div>
            <h1><i class="bi bi-calendar2-check" aria-hidden="true"></i> Manage Bookings</h1>
            <p>Review customer bookings, monitor service appointments and track payment progress.</p>
        </div>
        <div class="heading-note">
            <i class="bi bi-calendar2-check" aria-hidden="true"></i>
            Booking management workspace
        </div>
    </section>

    <?php if ($update_message !== ""): ?>
        <div class="alert alert-<?php echo e($update_type); ?> alert-dismissible fade show" role="alert">
            <?php echo e($update_message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <section class="summary-strip">
        <article class="metric-card">
            <div class="metric-icon"><i class="bi bi-calendar2-week"></i></div>
            <div><div class="metric-label">Matching bookings</div><div class="metric-value"><?php echo number_format($total_bookings); ?></div><div class="metric-note">Current search results</div></div>
        </article>
        <article class="metric-card">
            <div class="metric-icon"><i class="bi bi-calendar-check"></i></div>
            <div><div class="metric-label">Confirmed</div><div class="metric-value"><?php echo number_format($status_counts["confirmed"]); ?></div><div class="metric-note">Ready for service</div></div>
        </article>
        <article class="metric-card">
            <div class="metric-icon"><i class="bi bi-hourglass-split"></i></div>
            <div><div class="metric-label">In progress</div><div class="metric-value"><?php echo number_format($status_counts["in_progress"]); ?></div><div class="metric-note">Currently underway</div></div>
        </article>
        <article class="metric-card">
            <div class="metric-icon"><i class="bi bi-check2-circle"></i></div>
            <div><div class="metric-label">Completed</div><div class="metric-value"><?php echo number_format($status_counts["completed"]); ?></div><div class="metric-note">Successfully finished</div></div>
        </article>
    </section>

    <section class="surface filter-panel">
        <div class="section-heading">
            <div><h2>Find a booking</h2><p>Search by booking ID, customer, provider or service category.</p></div>
        </div>
        <form method="GET" action="manage_bookings.php" class="filter-grid">
            <div>
                <label class="form-label" for="searchBookings">Search bookings</label>
                <input id="searchBookings" type="text" name="search" class="form-control" placeholder="Enter a name, booking ID or service..." value="<?php echo e($search); ?>">
            </div>
            <div>
                <label class="form-label" for="bookingStatus">Booking status</label>
                <select id="bookingStatus" name="status" class="form-select">
                    <option value="all" <?php echo $status_filter === "all" ? "selected" : ""; ?>>All statuses</option>
                    <option value="confirmed" <?php echo $status_filter === "confirmed" ? "selected" : ""; ?>>Confirmed</option>
                    <option value="in_progress" <?php echo $status_filter === "in_progress" ? "selected" : ""; ?>>In Progress</option>
                    <option value="completed" <?php echo $status_filter === "completed" ? "selected" : ""; ?>>Completed</option>
                    <option value="cancelled" <?php echo $status_filter === "cancelled" ? "selected" : ""; ?>>Cancelled</option>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="btn-search"><i class="bi bi-search"></i> Search</button>
                <a href="manage_bookings.php" class="btn-reset" title="Reset filters"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
            </div>
        </form>
    </section>

    <section class="surface bookings-panel">
        <div class="list-head">
            <div><h2>Booking directory</h2><p>Review service details, payment status and update booking progress.</p></div>
            <span class="result-count"><?php echo number_format($total_bookings); ?> records</span>
        </div>

        <?php if ($total_bookings > 0): ?>
            <?php while ($booking = $bookings->fetch_assoc()): ?>
                <article class="booking-card">
                    <div class="booking-main">
                        <div class="booking-symbol"><i class="bi bi-calendar2-check"></i></div>
                        <div><div class="booking-id">Booking #<?php echo (int)$booking["booking_id"]; ?></div><div class="booking-date"><?php echo !empty($booking["booking_date"]) ? date("d M Y", strtotime($booking["booking_date"])) : "Date not set"; ?></div></div>
                    </div>
                    <div><div class="field-label">Customer</div><div class="field-value"><?php echo e($booking["customer_name"]); ?></div></div>
                    <div><div class="field-label">Provider</div><div class="field-value"><?php echo e($booking["provider_name"]); ?></div></div>
                    <div><div class="field-label">Service</div><div class="field-value"><?php echo e($booking["category_name"]); ?></div><div class="field-sub"><?php echo e($booking["location"]); ?></div></div>
                    <div>
                        <div class="field-label">Amount & status</div>
                        <div class="field-value">RM <?php echo number_format((float)$booking["amount"], 2); ?></div>
                        <div class="status-stack" style="margin-top:7px">
                            <?php
                            $booking_status = $booking["booking_status"];
                            $status_class = "badge-unknown";
                            if ($booking_status === "confirmed") $status_class = "badge-confirmed";
                            elseif ($booking_status === "in_progress") $status_class = "badge-progress";
                            elseif ($booking_status === "completed") $status_class = "badge-completed";
                            elseif ($booking_status === "cancelled") $status_class = "badge-cancelled";
                            ?>
                            <span class="custom-badge <?php echo $status_class; ?>"><?php echo e(ucwords(str_replace("_", " ", $booking_status))); ?></span>
                            <?php $payment_status = $booking["payment_status"]; ?>
                            <?php if ($payment_status === "paid"): ?>
                                <span class="custom-badge badge-paid"><i class="bi bi-check-circle"></i> Paid</span>
                            <?php elseif ($payment_status === "pending" || $payment_status === null): ?>
                                <span class="custom-badge badge-pending"><i class="bi bi-clock"></i> Payment pending</span>
                            <?php elseif ($payment_status === "failed"): ?>
                                <span class="custom-badge badge-failed"><i class="bi bi-x-circle"></i> Payment failed</span>
                            <?php else: ?>
                                <span class="custom-badge badge-unknown"><?php echo e(ucfirst((string)$payment_status)); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div>
                        <div class="field-label">Manage status</div>
                        <?php if ($booking_status === "confirmed" || $booking_status === "in_progress"): ?>
                            <form method="POST" action="manage_bookings.php?<?php echo e(http_build_query(["search" => $search, "status" => $status_filter])); ?>" class="action-form" onsubmit="return confirm('Are you sure you want to update this booking status?');">
                                <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION["csrf_token"]); ?>">
                                <input type="hidden" name="booking_id" value="<?php echo (int)$booking["booking_id"]; ?>">
                                <input type="hidden" name="search" value="<?php echo e($search); ?>">
                                <input type="hidden" name="status" value="<?php echo e($status_filter); ?>">
                                <select name="new_status" class="action-select" required>
                                    <?php if ($booking_status === "confirmed"): ?>
                                        <option value="in_progress">Move to in progress</option>
                                        <option value="cancelled">Cancel booking</option>
                                    <?php else: ?>
                                        <option value="completed">Mark completed</option>
                                        <option value="cancelled">Cancel booking</option>
                                    <?php endif; ?>
                                </select>
                                <button type="submit" class="btn-update"><i class="bi bi-arrow-repeat"></i> Update</button>
                            </form>
                        <?php else: ?>
                            <span class="no-action">No further action</span>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endwhile; ?>
        <?php else: ?>
            <div class="empty-state"><i class="bi bi-calendar-x"></i><strong>No bookings found</strong>Try changing your search keyword or booking status filter.</div>
        <?php endif; ?>
    </section>
</main>

<footer class="footer-wrap">EaseHome Administrator Panel · Home maintenance, made easier.</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php
$bookings->free();
$stmt->close();
$conn->close();
?>
