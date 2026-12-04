

<?php

if (session_status() === PHP_SESSION_NONE) {

    session_start();

}



require_once "../config/database.php";
require_once "../includes/notification_helper.php";



// ADMIN LOGIN CHECK

if (

    !isset($_SESSION["user_id"]) ||

    !isset($_SESSION["role"]) ||

    $_SESSION["role"] !== "admin"

) {

    header("Location: ../login.php");

    exit();

}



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




// SAFE COUNT FUNCTION

function getCount($conn, $sql)

{

    $result = $conn->query($sql);



    if (!$result) {

        error_log("Dashboard query failed: " . $conn->error);

        return 0;

    }



    $row = $result->fetch_row();

    return (int)($row[0] ?? 0);

}



// DASHBOARD STATISTICS

$total_users = getCount($conn, "SELECT COUNT(*) FROM user");



$total_customers = getCount(

    $conn,

    "SELECT COUNT(*) FROM user WHERE role = 'customer'"

);



$total_providers = getCount(

    $conn,

    "SELECT COUNT(*) FROM provider"

);



$total_requests = getCount(

    $conn,

    "SELECT COUNT(*) FROM service_requests"

);



$total_bookings = getCount(

    $conn,

    "SELECT COUNT(*) FROM bookings"

);



$total_complaints = getCount(

    $conn,

    "SELECT COUNT(*) FROM complaint"

);



// PENDING TASKS

$pending_providers = getCount(

    $conn,

    "SELECT COUNT(*) FROM provider WHERE verification_status = 'pending'"

);



$pending_complaints = getCount(

    $conn,

    "SELECT COUNT(*) FROM complaint WHERE status = 'pending'"

);



// BOOKING STATUS

$confirmed_bookings = getCount(

    $conn,

    "SELECT COUNT(*) FROM bookings WHERE status = 'confirmed'"

);



$in_progress_bookings = getCount(

    $conn,

    "SELECT COUNT(*) FROM bookings WHERE status = 'in_progress'"

);



$completed_bookings = getCount(

    $conn,

    "SELECT COUNT(*) FROM bookings WHERE status = 'completed'"

);



$cancelled_bookings = getCount(

    $conn,

    "SELECT COUNT(*) FROM bookings WHERE status = 'cancelled'"

);



$booking_status_labels = [

    "Confirmed",

    "In Progress",

    "Completed",

    "Cancelled"

];



$booking_status_data = [

    $confirmed_bookings,

    $in_progress_bookings,

    $completed_bookings,

    $cancelled_bookings

];



// RECENT SERVICE REQUESTS

$request_sql = "

    SELECT

        sr.request_id,

        sr.location,

        sr.status,

        sr.created_at,

        sc.category_name,

        u.full_name AS customer_name

    FROM service_requests sr

    INNER JOIN customer c

        ON sr.customer_id = c.customer_id

    INNER JOIN user u

        ON c.user_id = u.user_id

    INNER JOIN service_categories sc

        ON sr.category_id = sc.category_id

    ORDER BY sr.created_at DESC

    LIMIT 5

";



$recent_requests = $conn->query($request_sql);



if (!$recent_requests) {

    error_log("Recent requests query failed: " . $conn->error);

}



// RECENT BOOKINGS

$booking_sql = "

    SELECT

        b.booking_id,

        b.booking_date,

        b.status,

        b.created_at,

        q.amount,

        customer_user.full_name AS customer_name,

        provider_user.full_name AS provider_name,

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

    INNER JOIN user customer_user

        ON c.user_id = customer_user.user_id

    INNER JOIN provider p

        ON q.provider_id = p.provider_id

    INNER JOIN user provider_user

        ON p.user_id = provider_user.user_id

    ORDER BY b.created_at DESC

    LIMIT 5

";



$recent_bookings = $conn->query($booking_sql);



if (!$recent_bookings) {

    error_log("Recent bookings query failed: " . $conn->error);

}



// RECENT COMPLAINTS

$complaint_sql = "

    SELECT

        co.complaint_id,

        co.booking_id,

        co.description,

        co.status,

        u.full_name AS customer_name

    FROM complaint co

    INNER JOIN customer c

        ON co.customer_id = c.customer_id

    INNER JOIN user u

        ON c.user_id = u.user_id

    ORDER BY co.complaint_id DESC

    LIMIT 5

";



$recent_complaints = $conn->query($complaint_sql);



if (!$recent_complaints) {

    error_log("Recent complaints query failed: " . $conn->error);

}



// ESCAPE OUTPUT

function e($value)

{

    return htmlspecialchars(

        (string)$value,

        ENT_QUOTES,

        "UTF-8"

    );

}



// STATUS STYLING

function statusClass($status)

{

    switch ($status) {

        case "confirmed":

        case "verified":

        case "completed":

        case "resolved":

        case "accepted":

            return "status-success";



        case "pending":

            return "status-pending";



        case "in_progress":

            return "status-progress";



        case "cancelled":

        case "rejected":

            return "status-danger";



        default:

            return "status-neutral";

    }

}



$chartLabelsJson = json_encode($booking_status_labels);

$chartDataJson = json_encode($booking_status_data);



?>

<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Administrator Dashboard | EaseHome</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>

:root{--cream:#FFF8EB;--paper:#FFFDF8;--olive:#55201D;--sage:#8D9366;--pink:#E9C7C5;--rose:#BD8589;--red:#55201D;--brown:#8B7068;--muted:#8B7068;--line:#EADFCF;--butter:#E9DDAF;--blue:#D9DCE5}

*{box-sizing:border-box}body{margin:0;background:var(--cream);color:var(--brown);font-family:'Nunito',sans-serif;overflow-x:hidden}

a{text-decoration:none;color:inherit}

.announcement{height:22px;background:var(--brown);color:#fff;font-size:9px;font-weight:900;letter-spacing:1.5px;text-align:center;padding:4px 10px;text-transform:uppercase}

.topnav{height:57px;background:#FFF8EB;display:flex;align-items:center;justify-content:space-between;padding:0 clamp(18px,5vw,72px);border-bottom:1px solid var(--line);position:relative;z-index:2}

.brand{font-family:'Caveat',cursive;font-size:34px;font-weight:700;color:var(--brown)!important;white-space:nowrap}.brand i{font-size:22px;color:var(--sage);margin-right:5px}

.navlinks{display:flex;gap:clamp(12px,2.2vw,30px);align-items:center}.navlinks a{font-size:9px;font-weight:900;letter-spacing:.8px;text-transform:uppercase;color:#8B7068;padding:9px 0;position:relative}.navlinks a.active,.navlinks a:hover{color:var(--olive)}.navlinks a.active:after{content:"";position:absolute;bottom:0;left:0;width:100%;height:2px;background:var(--rose)}

.navright{display:flex;gap:9px}.navright a{width:31px;height:31px;border-radius:50%;display:grid;place-items:center;background:#E9C7C5;color:#55201D}

main{width:100%;max-width:none;margin:0;padding:0 8px 58px}

html,body{width:100%;max-width:100%;}

main > .hero,main > .logos,main > .section-banner{width:auto;}

.hero{min-height:275px;margin:0 -8px 0;padding:34px clamp(28px,8vw,110px);background:radial-gradient(ellipse at 15% 20%,#fffdf7 0,transparent 35%),radial-gradient(ellipse at 80% 75%,#C6D5E4 0,transparent 48%),linear-gradient(110deg,#EEE2B6,#E8C5C4 55%,#FFF8E9);display:grid;grid-template-columns: minmax(180px, .85fr) 1.15fr;align-items:center;gap:42px;position:relative;overflow:hidden}

.hero:after{content:"";position:absolute;inset:0;background-image:radial-gradient(rgba(255,255,255,.55) 1px,transparent 1px);background-size:13px 13px;opacity:.3;pointer-events:none}

.hero-art{width:min(220px,100%);aspect-ratio:1;border-radius:50%;padding:11px;background:repeating-conic-gradient(var(--sage) 0 10deg,#FFF8E9 10deg 20deg);margin:auto;position:relative;z-index:1}

.hero-inner{width:100%;height:100%;border-radius:50%;background:linear-gradient(145deg,#BD8589,#E8C5C4 50%,#8E936B);display:grid;place-items:center;border:5px solid #fff9eb;color:#fff;font-size:74px;text-shadow:0 3px 12px #775c4e}

.hero-copy{position:relative;z-index:1}.eyebrow{font-size:9px;letter-spacing:2px;font-weight:900;color:var(--olive);text-transform:uppercase}.hero h1{font-family:'Caveat',cursive;font-size:clamp(38px,5vw,62px);line-height:.95;color:var(--olive);margin:8px 0}.hero p{font-size:13px;line-height:1.8;color:#6e6b58;max-width:470px;margin:12px 0 18px}.btn-coral{display:inline-block;background:var(--brown);color:white;padding:10px 19px;font-size:10px;font-weight:900;letter-spacing:1px;text-transform:uppercase;box-shadow:4px 4px 0 rgba(85,32,29,.13)}.btn-coral:hover{background:var(--brown);color:#fff}

.logos{padding:22px 0 25px;text-align:center;background:var(--paper);margin:0 -8px 34px}.logos small{display:block;font-size:8px;letter-spacing:2px;color:#b49c87;font-weight:900;margin-bottom:13px}.logo-row{display:flex;justify-content:center;align-items:center;gap:clamp(20px,5vw,65px);flex-wrap:wrap;color:var(--olive);font-family:Georgia,serif;font-weight:900;font-size:14px;letter-spacing:-.5px}.logo-row span:nth-child(2n){font-family:'Caveat';font-size:21px}

.section-banner{margin:0 -8px 30px;padding:35px clamp(22px,6vw,75px) 38px;background-color:#BD8589;background-image:linear-gradient(rgba(85,32,29,.18) 2px,transparent 2px),linear-gradient(90deg,rgba(85,32,29,.18) 2px,transparent 2px);background-size:32px 32px;position:relative;clip-path:polygon(0 2%,4% 1%,9% 3%,15% 1%,22% 2%,29% 0,36% 2%,43% 1%,50% 3%,57% 1%,65% 2%,72% 0,80% 2%,88% 1%,95% 3%,100% 1%,100% 97%,94% 99%,87% 97%,79% 100%,70% 98%,62% 100%,54% 98%,46% 100%,37% 98%,28% 100%,19% 98%,10% 100%,0 97%)}

.section-title{text-align:center;font-family:'Caveat';font-size:44px;color:#fff9eb;text-shadow:0 2px 3px rgba(85,32,29,.18);margin:0 0 24px}

.stat-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:17px;position:relative;z-index:1}

.stat-card{background:#FFFDF7;border:3px solid #BD8589;border-radius:12px;padding:18px 15px 16px;min-height:142px;box-shadow:5px 6px 0 rgba(117,54,55,.12);position:relative;transition:.2s}.stat-card:hover{transform:translateY(-5px) rotate(-1deg)}.stat-card .icon{width:39px;height:39px;border-radius:50%;display:grid;place-items:center;background:var(--butter);font-size:19px;color:var(--olive);margin:0 auto 10px}.stat-card:nth-child(2) .icon{background:#E8C5C4}.stat-card:nth-child(3) .icon{background:#E4E8D7}.stat-card:nth-child(3){background:#DFE4EB;border-color:#BFCBD8}.stat-card:nth-child(3) .icon{background:#C6D5E4}.stat-card:nth-child(4) .icon{background:#DFE4EB}.stat-card h3{text-align:center;font-size:10px;font-weight:900;letter-spacing:.7px;text-transform:uppercase;margin:0 0 6px}.stat-number{text-align:center;font-family:'Playfair Display',serif;font-size:29px;font-weight:700;color:var(--olive)}.stat-note{text-align:center;font-size:9px;color:var(--muted);margin-top:3px}

.content-grid{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(280px,.8fr);gap:24px;align-items:start}.paper-card{background:var(--paper);border:1px solid var(--line);padding:22px;border-radius:5px;box-shadow:0 8px 22px rgba(85,32,29,.05);margin-bottom:20px;position:relative}.paper-card:before{content:"";position:absolute;top:-5px;left:18px;width:74px;height:12px;background:rgba(226,196,164,.45);transform:rotate(-2deg)}

.card-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:5px}.card-title{font-family:'Playfair Display',serif;font-size:20px;color:var(--olive);margin:0}.card-sub{font-size:11px;color:var(--muted);margin:5px 0 15px}.view-all{font-size:10px;font-weight:900;color:var(--rose);white-space:nowrap}.table{--bs-table-bg:transparent;margin:0;font-size:11px;vertical-align:middle}.table thead th{font-size:9px;letter-spacing:.7px;color:#a18c7b;border-bottom:1px solid var(--line);padding:11px 8px;white-space:nowrap}.table tbody td{padding:12px 8px;border-color:#f0e8dc;color:var(--brown)}.table tbody tr:hover{background:#fff8ed}.table-name{font-weight:900}.muted{font-size:9px;color:var(--muted);margin-top:3px}.status-pill{display:inline-block;padding:5px 9px;border-radius:20px;font-size:9px;font-weight:900;text-transform:capitalize;white-space:nowrap}.status-success{background:#e3ead4;color:#526333}.status-pending{background:#fff0cf;color:#89651c}.status-progress{background:#e5e0ee;color:#67517e}.status-danger{background:#f8dddd;color:#a13f3f}.status-neutral{background:#eee9e4;color:#756a60}.empty-state{text-align:center;color:var(--muted)!important;padding:22px!important}

.attention{background:#F0F1E7}.attention-item{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 0;border-bottom:1px dashed #d8d8c0}.attention-item:last-child{border:0}.attention-item strong{font-size:12px;display:block}.attention-item small{font-size:10px;color:var(--muted)}.attention-item a{display:block;font-size:10px;color:var(--rose);font-weight:900;margin-top:4px}.attention-count{width:38px;height:38px;border-radius:50%;display:grid;place-items:center;background:#E8C5C4;color:var(--brown);font-weight:900}

.chart-wrap{height:225px;position:relative}.about-strip{display:grid;grid-template-columns:1fr 1fr;gap:25px;align-items:center;margin:28px 0 10px;padding:20px 25px;background:#fffdf7;border-radius:8px}.about-copy h2{font-family:'Caveat';font-size:38px;color:var(--olive);margin:0 0 7px}.about-copy p{font-size:11px;line-height:1.8;color:var(--muted);margin:0}.about-art{min-height:150px;border:9px solid #C6D5E4;border-radius:12px;background:repeating-linear-gradient(45deg,#DFE4EB 0 10px,#8E936B 10px 20px);display:grid;place-items:center}.about-art span{background:#FFFDF7;padding:20px 25px;font-family:'Caveat';font-size:28px;color:var(--rose);transform:rotate(-4deg);box-shadow:0 4px 12px #6b5a4a22}

.footer{text-align:center;font-size:10px;letter-spacing:1.05px;color:var(--brown);padding:22px 16px 18px;min-height:0;height:auto;margin-top:10px;border-top:1px solid var(--line);background:var(--cream);line-height:1.5}

@media(max-width:900px){.stat-grid{grid-template-columns:repeat(2,1fr)}.content-grid{grid-template-columns:1fr}.hero{gap:20px}.about-strip{grid-template-columns:1fr}}

@media(max-width:600px){.topnav{height:auto;min-height:58px;flex-wrap:wrap;gap:10px;padding:12px 18px}.navlinks{order:3;width:100%;overflow:auto;justify-content:flex-start;padding-bottom:4px}.hero{grid-template-columns:1fr;text-align:center;padding:28px 25px}.hero-art{width:155px}.hero p{margin-left:auto;margin-right:auto}.logos{padding:18px}.section-banner{padding:30px 18px}.stat-grid{gap:10px}.stat-card{padding:14px 8px;min-height:130px}.paper-card{padding:16px}.card-title{font-size:18px}main{padding-left:12px;padding-right:12px;padding-bottom:48px}.hero,.logos,.section-banner{margin-left:-12px;margin-right:-12px}}



/* ADMIN NAVIGATION: matched to the uploaded Provider Dashboard reference */

.admin-topbar{

    position:sticky;top:0;z-index:1050;

    display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;

    width:100%;min-height:57px;padding:7px 4.5%;margin:0;

    background:#FFF8EB;border-bottom:1px solid rgba(85,32,29,.2);

}

.admin-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;margin:0;padding:0;color:#55201D!important;white-space:nowrap;text-decoration:none}

.admin-brand span{color:#55201D;font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}

.admin-brand i{color:#55201D;font-size:19px}

.admin-navlinks{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}

.admin-navlinks a{position:relative;padding:0;color:#55201D;font-family:'Nunito',sans-serif;font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;text-decoration:none;transition:color .2s}

.admin-navlinks a:hover,.admin-navlinks a.active{color:#8D9366}

.admin-navlinks a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:#BD8589}

.admin-navright{display:flex;align-items:center;justify-content:flex-end;gap:9px}

.admin-navright a{position:relative;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;background:transparent;color:#55201D;font-size:14px;text-decoration:none;transition:.2s}

.admin-navright a:hover{background:#E9C7C5;color:#55201D}

.admin-navright a i{font-size:15px}

.footer{min-height:150px;margin-top:24px;padding:58px 0 48px;background:var(--cream);border-top:1px solid var(--line);color:var(--brown);font-size:10px;letter-spacing:1.15px;text-align:center}

@media(max-width:1100px){

 .admin-topbar{padding-right:3%;padding-left:3%;gap:12px}

 .admin-navlinks{gap:13px}

}

@media(max-width:850px){

 .admin-topbar{display:flex;flex-wrap:wrap;justify-content:space-between;padding:11px 18px}

 .admin-navlinks{order:3;width:100%;justify-content:center;flex-wrap:wrap;gap:12px 20px;padding:5px 0 3px}

 .admin-navright{margin-left:auto}

}

@media(max-width:600px){

 .admin-brand span{font-size:30px}

 .admin-navlinks{gap:10px 14px}

 .admin-navlinks a{font-size:9px}

 .admin-navright{gap:4px}

 .footer{min-height:135px;padding:48px 0 38px}

}





/* FINAL VISUAL FIX: stronger blue accents + compact footer */

.stat-grid > .stat-card:nth-child(3) {

    background: #DFE4EB !important;

    border-color: #B9C8D8 !important;

}

.stat-grid > .stat-card:nth-child(3) .icon {

    background: #C6D5E4 !important;

}

.stat-grid > .stat-card:nth-child(4) {

    background: #E7EDF3 !important;

    border-color: #C6D5E4 !important;

}

.stat-grid > .stat-card:nth-child(4) .icon {

    background: #C6D5E4 !important;

}

.stat-grid > .stat-card:nth-child(3) .stat-number,

.stat-grid > .stat-card:nth-child(4) .stat-number {

    color: #55201D !important;

}

.footer {

    display: flex !important;

    align-items: center !important;

    justify-content: center !important;

    min-height: 0 !important;

    height: 64px !important;

    margin-top: 8px !important;

    padding: 12px 16px !important;

    line-height: 1.4 !important;

}





/* RESTORE THE ORIGINAL SIDE MARGINS FOR LOWER DASHBOARD CONTENT */

.content-grid {

    width: calc(100% - 36px) !important;

    max-width: 1500px !important;

    margin-left: auto !important;

    margin-right: auto !important;

}

@media (max-width: 600px) {

    .content-grid {

        width: calc(100% - 16px) !important;

    }

}





/* FINAL FOOTER SPACING FIX */

footer.footer {

    min-height: 0 !important;

    height: auto !important;

    margin: 0 !important;

    padding: 7px 16px !important;

    line-height: 1.3 !important;

}

main {

    padding-bottom: 0 !important;

}





/* ADMIN DASHBOARD: provider dashboard colour reference */

:root {

    --cream: #F8F2E8;

    --paper: #FFFDF8;

    --olive: #55291F;

    --sage: #8D9366;

    --pink: #E8C7C4;

    --rose: #C58D86;

    --red: #4B281E;

    --brown: #6F5046;

    --muted: #8B756C;

    --line: #E8D9C8;

    --butter: #F1E5B8;

    --blue: #C9D9E6;

}

body {

    background: #F8F2E8 !important;

    color: #6F5046;

}

.announcement, .btn-coral {

    background: #4B281E !important;

}

.topnav, .admin-topbar {

    background: #FFFDF8 !important;

    border-color: #E8D9C8 !important;

}

.brand, .brand i, .admin-brand, .admin-brand span,

.navlinks a, .admin-navlinks a {

    color: #55291F !important;

}

.navlinks a.active, .navlinks a:hover,

.admin-navlinks a.active, .admin-navlinks a:hover {

    color: #8D9366 !important;

}

.navlinks a.active:after, .admin-navlinks a.active:after {

    background: #C58D86 !important;

}

.navright a, .admin-navright a {

    background: #E8C7C4 !important;

    color: #55291F !important;

}

.hero {

    background:

      radial-gradient(ellipse at 15% 20%, #FFFDF8 0, transparent 35%),

      radial-gradient(ellipse at 80% 75%, #C9D9E6 0, transparent 48%),

      linear-gradient(110deg, #F1E5B8, #E8C7C4 55%, #F8F2E8) !important;

}

.hero-art {

    background: repeating-conic-gradient(#8D9366 0 10deg, #FFFDF8 10deg 20deg) !important;

}

.hero-inner {

    background: linear-gradient(145deg, #C58D86, #E8C7C4 50%, #8D9366) !important;

}

.hero h1, .eyebrow, .card-title, .stat-number, .about-copy h2 {

    color: #55291F !important;

}

.section-banner {

    background-color: #4B281E !important;

    background-image:

      linear-gradient(rgba(255,255,255,.10) 1px, transparent 1px),

      linear-gradient(90deg, rgba(255,255,255,.10) 1px, transparent 1px) !important;

    background-size: 30px 30px !important;

}

.section-title {

    color: #FFFDF8 !important;

}

.stat-grid > .stat-card:nth-child(1) {

    background: #F3E8D5 !important;

    border-color: #E8D9C8 !important;

}

.stat-grid > .stat-card:nth-child(2) {

    background: #C9D9E6 !important;

    border-color: #B8CBD9 !important;

}

.stat-grid > .stat-card:nth-child(3) {

    background: #F1E5B8 !important;

    border-color: #E4D69F !important;

}

.stat-grid > .stat-card:nth-child(4) {

    background: #E8C7C4 !important;

    border-color: #DDB5B2 !important;

}

.stat-grid > .stat-card .icon {

    background: rgba(255,253,248,.72) !important;

    color: #55291F !important;

}

.paper-card, .about-strip {

    background: #FFFDF8 !important;

    border-color: #E8D9C8 !important;

}

.attention {

    background: #E8EEF2 !important;

}

.attention-count {

    background: #E8C7C4 !important;

    color: #55291F !important;

}

.view-all, .attention-item a {

    color: #B87975 !important;

}

.status-success { background: #E4E9D5 !important; color: #58613D !important; }

.status-pending { background: #F5E9C7 !important; color: #806323 !important; }

.status-progress { background: #DCE6EF !important; color: #4D657B !important; }

.status-danger { background: #F1DDDA !important; color: #8B4945 !important; }

.about-art {

    border-color: #C9D9E6 !important;

    background: repeating-linear-gradient(45deg, #DCE6ED 0 10px, #8D9366 10px 20px) !important;

}

.footer {

    background: #F8F2E8 !important;

    border-color: #E8D9C8 !important;

    color: #6F5046 !important;

}





/* PROFESSIONAL ADMIN DASHBOARD REFINEMENT */

body {

    background: #F8F2E8 !important;

    color: #6F5046;

}



/* Cleaner, more structured welcome area */

.hero {

    min-height: 245px !important;

    padding: 32px clamp(24px, 7vw, 92px) !important;

    gap: 36px !important;

    background:

        linear-gradient(115deg, rgba(241,229,184,.78), rgba(232,199,196,.58) 52%, rgba(201,217,230,.72)) !important;

}

.hero:after { display: none !important; }

.hero-art {

    width: min(190px, 100%) !important;

    padding: 8px !important;

    background: #FFFDF8 !important;

    border: 2px solid #8D9366 !important;

    box-shadow: 0 10px 28px rgba(75,40,30,.10) !important;

}

.hero-inner {

    border: 0 !important;

    background: linear-gradient(145deg, #C58D86, #E8C7C4 58%, #C9D9E6) !important;

    color: #FFFDF8 !important;

    text-shadow: none !important;

}

.hero h1 {

    font-family: 'Playfair Display', Georgia, serif !important;

    font-size: clamp(32px, 4vw, 48px) !important;

    font-weight: 600 !important;

    line-height: 1.12 !important;

    letter-spacing: -.5px !important;

}

.hero p {

    max-width: 560px !important;

    font-size: 13px !important;

    line-height: 1.75 !important;

    color: #6F5046 !important;

}

.btn-coral {

    border-radius: 5px !important;

    box-shadow: none !important;

    padding: 11px 18px !important;

    letter-spacing: .8px !important;

}



/* Refined information strip */

.logos {

    padding: 17px 20px 19px !important;

    margin-bottom: 26px !important;

    border-bottom: 1px solid #E8D9C8 !important;

}

.logos small {

    font-size: 8px !important;

    letter-spacing: 1.8px !important;

    color: #8B756C !important;

}

.logo-row {

    font-family: 'Nunito', sans-serif !important;

    font-size: 11px !important;

    font-weight: 900 !important;

    letter-spacing: .8px !important;

    color: #55291F !important;

}

.logo-row span:nth-child(2n) {

    font-family: 'Nunito', sans-serif !important;

    font-size: 14px !important;

    color: #8D9366 !important;

}



/* Replace scrapbook grid with a clean admin summary panel */

.section-banner {

    clip-path: none !important;

    border-radius: 12px !important;

    margin: 0 18px 26px !important;

    padding: 26px clamp(18px, 3vw, 38px) 30px !important;

    background: #4B281E !important;

    background-image: none !important;

    box-shadow: 0 8px 22px rgba(75,40,30,.10) !important;

}

.section-title {

    font-family: 'Playfair Display', Georgia, serif !important;

    font-size: clamp(23px, 2.4vw, 29px) !important;

    font-weight: 600 !important;

    letter-spacing: 0 !important;

    text-shadow: none !important;

    margin-bottom: 22px !important;

}

.stat-grid { gap: 14px !important; }

.stat-card {

    min-height: 136px !important;

    border-width: 1px !important;

    border-radius: 10px !important;

    padding: 18px 14px !important;

    box-shadow: 0 4px 12px rgba(75,40,30,.07) !important;

    transition: transform .18s ease, box-shadow .18s ease !important;

}

.stat-card:hover {

    transform: translateY(-3px) !important;

    box-shadow: 0 8px 18px rgba(75,40,30,.11) !important;

}

.stat-card .icon {

    width: 36px !important;

    height: 36px !important;

    font-size: 16px !important;

    margin-bottom: 11px !important;

}

.stat-card h3 {

    font-size: 9px !important;

    letter-spacing: .9px !important;

}

.stat-number { font-size: 27px !important; }



/* Cleaner dashboard cards and tables */

.content-grid {

    gap: 20px !important;

}

.paper-card {

    border: 1px solid #E8D9C8 !important;

    border-radius: 10px !important;

    padding: 21px !important;

    box-shadow: 0 4px 16px rgba(75,40,30,.045) !important;

    background: #FFFDF8 !important;

}

.paper-card:before { display: none !important; }

.card-title {

    font-family: 'Playfair Display', Georgia, serif !important;

    font-size: 19px !important;

    font-weight: 600 !important;

}

.card-sub {

    font-size: 11px !important;

    line-height: 1.55 !important;

    margin-bottom: 13px !important;

}

.table thead th {

    background: #F7F1E8 !important;

    color: #806B61 !important;

    font-size: 8px !important;

    letter-spacing: .85px !important;

    border-bottom: 1px solid #E8D9C8 !important;

}

.table tbody td {

    padding: 13px 8px !important;

    border-color: #EEE5DA !important;

}

.table tbody tr:hover { background: #F8F3EA !important; }

.status-pill {

    padding: 5px 10px !important;

    font-size: 9px !important;

    letter-spacing: .1px !important;

}

.attention {

    background: #EEF3F6 !important;

}

.attention-item {

    padding: 13px 0 !important;

    border-bottom-color: #D7E1E8 !important;

}

.attention-count {

    width: 34px !important;

    height: 34px !important;

    font-size: 12px !important;

}

.chart-wrap { min-height: 220px !important; }



/* More restrained footer */

footer.footer {

    border-top: 1px solid #E8D9C8 !important;

    margin-top: 4px !important;

    padding: 12px 16px !important;

    font-size: 9px !important;

    letter-spacing: .8px !important;

    background: #F8F2E8 !important;

}



/* Responsive spacing */

@media (max-width: 900px) {

    .section-banner { margin-left: 12px !important; margin-right: 12px !important; }

}

@media (max-width: 600px) {

    .hero { min-height: 0 !important; padding: 26px 20px !important; }

    .hero-art { width: 145px !important; }

    .section-banner { padding: 22px 14px !important; margin: 0 0 20px !important; }

    .paper-card { padding: 16px !important; }

    .stat-card { min-height: 125px !important; }

}





/* RICHER LOWER DASHBOARD PANELS: improve contrast without changing layout */

.content-grid .paper-card {

    background: #FFFCF6 !important;

    border: 1px solid #DCC8B4 !important;

    box-shadow: 0 5px 16px rgba(75,40,30,.075) !important;

}

.content-grid .card-title {

    color: #4B281E !important;

}

.content-grid .card-sub {

    color: #80675C !important;

}

.content-grid .table thead th {

    background: #EFE3D3 !important;

    color: #62483D !important;

    border-bottom: 1px solid #DCC8B4 !important;

}

.content-grid .table tbody td {

    color: #60463B !important;

    border-color: #E8D9C8 !important;

}

.content-grid .table tbody tr:hover {

    background: #F5EBDD !important;

}

.content-grid .table-name {

    color: #4B281E !important;

}

.content-grid .muted {

    color: #866F63 !important;

}

.content-grid .view-all,

.content-grid .attention-item a {

    color: #9B5E58 !important;

}

.content-grid .attention {

    background: #DCE8F0 !important;

    border-color: #B8CBD9 !important;

}

.content-grid .attention-item {

    border-bottom-color: #B9CBD8 !important;

}

.content-grid .attention-item strong {

    color: #4B281E !important;

}

.content-grid .attention-item small {

    color: #6C625F !important;

}

.content-grid .attention-count {

    background: #E8C7C4 !important;

    color: #4B281E !important;

    box-shadow: 0 2px 6px rgba(75,40,30,.08);

}

.content-grid .status-success {

    background: #DCE6C9 !important;

    color: #46552F !important;

}

.content-grid .status-pending {

    background: #F3E2B5 !important;

    color: #765719 !important;

}

.content-grid .status-progress {

    background: #C9D9E6 !important;

    color: #38566E !important;

}

.content-grid .status-danger {

    background: #EBC9C5 !important;

    color: #793E39 !important;

}

.content-grid .status-neutral {

    background: #E8DED2 !important;

    color: #655449 !important;

}

.content-grid .chart-wrap {

    filter: saturate(1.12);

}

@media (max-width: 600px) {

    .content-grid .paper-card {

        background: #FFFCF6 !important;

    }

}





/* CUSTOMER DASHBOARD OLIVE GREEN ACCENTS */

:root {

    --user-olive: #65613F;

    --user-green: #8D8B4C;

    --user-yellow: #C1BC77;

    --user-pink: #F7DDD5;

    --user-cacao: #6B403B;

    --user-cream: #F5EEE5;

}

.content-grid .paper-card {

    border-color: #DCD5C2 !important;

}

.content-grid .card-title,

.content-grid .table-name,

.content-grid .attention-item strong {

    color: #65613F !important;

}

.content-grid .card-sub,

.content-grid .muted {

    color: #817967 !important;

}

.content-grid .table thead th {

    background: #EEEBDD !important;

    color: #65613F !important;

    border-bottom-color: #DCD5C2 !important;

}

.content-grid .table tbody tr:hover {

    background: #F3F1E7 !important;

}

.content-grid .attention {

    background: #E9EAD9 !important;

    border-color: #D1D2B8 !important;

}

.content-grid .attention-item {

    border-bottom-color: #D1D2B8 !important;

}

.content-grid .attention-item small {

    color: #77745B !important;

}

.content-grid .attention-item a,

.content-grid .view-all {

    color: #8D8B4C !important;

}

.content-grid .attention-count {

    background: #C1BC77 !important;

    color: #4F4C32 !important;

}

.content-grid .status-success {

    background: #E1E6D2 !important;

    color: #53603B !important;

}

.content-grid .status-pending {

    background: #F1E8C7 !important;

    color: #766A32 !important;

}

.content-grid .status-progress {

    background: #E3E5D7 !important;

    color: #65613F !important;

}

.content-grid .status-danger {

    background: #F7DDD5 !important;

    color: #814F48 !important;

}

.content-grid .status-neutral {

    background: #EAE5D9 !important;

    color: #6B6250 !important;

}

.content-grid .chart-wrap {

    filter: saturate(1.08);

}





/* BOLDER OLIVE PALETTE: stronger colour, contrast and definition */

:root {

    --user-olive: #454728;

    --user-green: #73783A;

    --user-yellow: #B1A94F;

    --user-pink: #E7B9AE;

    --user-cacao: #55291F;

}

.content-grid .paper-card {

    border-color: #C8C5A3 !important;

    box-shadow: 0 6px 18px rgba(69,71,40,.10) !important;

}

.content-grid .card-title,

.content-grid .table-name,

.content-grid .attention-item strong {

    color: #454728 !important;

}

.content-grid .card-sub,

.content-grid .muted {

    color: #6F6B50 !important;

}

.content-grid .table thead th {

    background: #DCDDAD !important;

    color: #454728 !important;

    border-bottom: 1px solid #BFC18A !important;

    font-weight: 900 !important;

}

.content-grid .table tbody td {

    color: #554F3B !important;

    border-color: #E0DEC7 !important;

}

.content-grid .table tbody tr:hover {

    background: #F0F0D9 !important;

}

.content-grid .attention {

    background: #DDE2C0 !important;

    border-color: #BFC59A !important;

}

.content-grid .attention-item {

    border-bottom-color: #BFC59A !important;

}

.content-grid .attention-item small {

    color: #626747 !important;

}

.content-grid .attention-item a,

.content-grid .view-all {

    color: #626B2F !important;

    font-weight: 900 !important;

}

.content-grid .attention-count {

    background: #73783A !important;

    color: #FFFFFF !important;

    font-weight: 900 !important;

}

.content-grid .status-success {

    background: #C9D6A8 !important;

    color: #35431F !important;

}

.content-grid .status-pending {

    background: #E8D98F !important;

    color: #5F4D13 !important;

}

.content-grid .status-progress {

    background: #D4DEC1 !important;

    color: #45552E !important;

}

.content-grid .status-danger {

    background: #E7B9AE !important;

    color: #713D35 !important;

}

.content-grid .status-neutral {

    background: #DDDCC7 !important;

    color: #514F37 !important;

}

.content-grid .chart-wrap {

    filter: saturate(1.28) contrast(1.04);

}

/* Stronger olive emphasis for the summary section */

.section-banner {

    background: #454728 !important;

    background-image: none !important;

}

.section-title {

    color: #F8F2E8 !important;

}

.stat-grid > .stat-card:nth-child(1) {

    background: #EEE9D0 !important;

    border-color: #D8D0A2 !important;

}

.stat-grid > .stat-card:nth-child(2) {

    background: #D7DFC0 !important;

    border-color: #BFCB9A !important;

}

.stat-grid > .stat-card:nth-child(3) {

    background: #E8E1A8 !important;

    border-color: #D1C779 !important;

}

.stat-grid > .stat-card:nth-child(4) {

    background: #E7BFB3 !important;

    border-color: #D9A99B !important;

}

.stat-grid > .stat-card .icon {

    color: #454728 !important;

    background: rgba(255,255,255,.72) !important;

}







/* =========================================================

   EASEHOME ADMIN DASHBOARD: BROWN + BLUE THEME

   Visual override only. Existing PHP and dashboard layout

   remain unchanged.

========================================================= */

:root {

    --cream: #F4EEE7;

    --paper: #FFFCF8;

    --olive: #4B2A24;

    --sage: #7892A8;

    --pink: #E7C9C5;

    --rose: #A96F68;

    --red: #4B2A24;

    --brown: #65483F;

    --muted: #88756E;

    --line: #E3D5CC;

    --butter: #E7DCCB;

    --blue: #C8D9E8;

}



body {

    background: #F4EEE7 !important;

    color: #65483F !important;

}



/* Navigation */

.admin-topbar, .topnav {

    background: #FFFCF8 !important;

    border-color: #E3D5CC !important;

}

.admin-brand, .admin-brand span, .admin-brand i,

.admin-navlinks a, .brand, .brand i, .navlinks a {

    color: #4B2A24 !important;

}

.admin-navlinks a:hover, .admin-navlinks a.active,

.navlinks a:hover, .navlinks a.active {

    color: #6F91AC !important;

}

.admin-navlinks a.active:after, .navlinks a.active:after {

    background: #A96F68 !important;

}

.admin-navright a, .navright a {

    background: #E7C9C5 !important;

    color: #4B2A24 !important;

}

.admin-navright a:hover, .navright a:hover {

    background: #C8D9E8 !important;

}



/* Hero and primary action */

.hero {

    background:

        radial-gradient(ellipse at 15% 20%, #FFFCF8 0, transparent 35%),

        radial-gradient(ellipse at 82% 75%, #C8D9E8 0, transparent 48%),

        linear-gradient(110deg, #E7DCCB, #E7C9C5 54%, #F4EEE7) !important;

}

.hero-art {

    background: repeating-conic-gradient(#7892A8 0 10deg, #FFFCF8 10deg 20deg) !important;

    border-color: #7892A8 !important;

}

.hero-inner {

    background: linear-gradient(145deg, #4B2A24, #A96F68 58%, #7892A8) !important;

}

.hero h1, .eyebrow, .card-title, .stat-number, .about-copy h2 {

    color: #4B2A24 !important;

}

.hero p { color: #65483F !important; }

.announcement, .btn-coral, .section-banner {

    background: #4B2A24 !important;

}

.btn-coral:hover { background: #654238 !important; }



/* Information strip */

.logos {

    background: #FFFCF8 !important;

    border-color: #E3D5CC !important;

}

.logos small { color: #88756E !important; }

.logo-row { color: #4B2A24 !important; }

.logo-row span:nth-child(2n) { color: #6F91AC !important; }



/* Summary panel and metric cards */

.section-banner {

    background-image: none !important;

    box-shadow: 0 8px 22px rgba(75,42,36,.12) !important;

}

.section-title { color: #FFFCF8 !important; }

.stat-grid > .stat-card:nth-child(1) {

    background: #EADFD2 !important;

    border-color: #D8C6B8 !important;

}

.stat-grid > .stat-card:nth-child(2) {

    background: #C8D9E8 !important;

    border-color: #AFC5D8 !important;

}

.stat-grid > .stat-card:nth-child(3) {

    background: #DCE6ED !important;

    border-color: #B8CBD9 !important;

}

.stat-grid > .stat-card:nth-child(4) {

    background: #E7C9C5 !important;

    border-color: #D7B2AD !important;

}

.stat-grid > .stat-card .icon {

    background: rgba(255,252,248,.82) !important;

    color: #4B2A24 !important;

}

.stat-card h3 { color: #4B2A24 !important; }

.stat-number { color: #4B2A24 !important; }

.stat-note { color: #725D55 !important; }



/* Main dashboard cards and tables */

.paper-card, .content-grid .paper-card, .about-strip {

    background: #FFFCF8 !important;

    border-color: #E3D5CC !important;

    box-shadow: 0 5px 16px rgba(75,42,36,.07) !important;

}

.paper-card:before { display: none !important; }

.card-title, .content-grid .card-title {

    color: #4B2A24 !important;

}

.card-sub, .content-grid .card-sub {

    color: #88756E !important;

}

.table thead th, .content-grid .table thead th {

    background: #E7EDF2 !important;

    color: #4B2A24 !important;

    border-bottom-color: #C8D9E8 !important;

}

.table tbody td, .content-grid .table tbody td {

    color: #65483F !important;

    border-color: #E9DED6 !important;

}

.table tbody tr:hover, .content-grid .table tbody tr:hover {

    background: #EEF3F7 !important;

}

.table-name, .content-grid .table-name {

    color: #4B2A24 !important;

}

.muted, .content-grid .muted {

    color: #88756E !important;

}

.view-all, .attention-item a {

    color: #8E5D57 !important;

}



/* Admin attention panel */

.attention, .content-grid .attention {

    background: #DCE7EF !important;

    border-color: #B8CBD9 !important;

}

.attention-item {

    border-bottom-color: #B8CBD9 !important;

}

.attention-item strong { color: #4B2A24 !important; }

.attention-item small { color: #6F6C70 !important; }

.attention-count {

    background: #4B2A24 !important;

    color: #FFFCF8 !important;

    box-shadow: 0 2px 7px rgba(75,42,36,.12);

}



/* Status labels */

.status-success {

    background: #DCE7D8 !important;

    color: #435C45 !important;

}

.status-pending {

    background: #F0E3C9 !important;

    color: #795B2D !important;

}

.status-progress {

    background: #C8D9E8 !important;

    color: #38566E !important;

}

.status-danger {

    background: #EBCDC8 !important;

    color: #793F39 !important;

}

.status-neutral {

    background: #E9E0D8 !important;

    color: #65544D !important;

}



/* Booking chart and optional illustration */

.about-art {

    border-color: #7892A8 !important;

    background: repeating-linear-gradient(45deg, #DCE7EF 0 10px, #AFC5D8 10px 20px) !important;

}

.about-art span {

    color: #4B2A24 !important;

}

.content-grid .chart-wrap { filter: saturate(1.12) contrast(1.02); }



/* Footer: match the Provider Dashboard footer width and spacing */

footer.footer {

    display: block !important;

    width: 91.5% !important;

    max-width: 1500px !important;

    min-height: 0 !important;

    height: auto !important;

    margin: 0 auto !important;

    padding: 17px 12px 20px !important;

    border-top: 1px solid #E3D5CC !important;

    border-right: 0 !important;

    border-bottom: 0 !important;

    border-left: 0 !important;

    background: #F4EEE7 !important;

    color: #65483F !important;

    font-size: 9px !important;

    letter-spacing: 1.15px !important;

    line-height: normal !important;

    text-align: center !important;

}



/* Keep existing responsive layout intact */

@media (max-width: 600px) {

    .hero { background: linear-gradient(145deg, #E7DCCB, #E7C9C5 55%, #C8D9E8) !important; }

}





/* =========================================================

   SHARED ADMIN NAVIGATION

   Match the navigation styling used across EaseHome admin pages.

========================================================= */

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

.admin-brand i {

    color: #4B2A24 !important;

    font-size: 19px !important;

}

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

.admin-navlinks a.active {

    color: #49677F !important;

}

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

}

.admin-navright a {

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

    transition: *background* .2s ease, color .2s ease !important;

}

.admin-navright a:hover {

    background: #C8D9E8 !important;

    color: #4B2A24 !important;

}

.admin-navright a i { font-size: 15px !important; }



@media (max-width: 1100px) {

    .admin-topbar {

        padding-right: 3% !important;

        padding-left: 3% !important;

        gap: 12px !important;

    }

    .admin-navlinks { gap: 13px !important; }

}

@media (max-width: 850px) {

    .admin-topbar {

        display: flex !important;

        flex-wrap: wrap !important;

        justify-content: space-between !important;

        padding: 11px 18px !important;

    }

    .admin-navlinks {

        order: 3 !important;

        width: 100% !important;

        justify-content: center !important;

        flex-wrap: wrap !important;

        gap: 12px 20px !important;

        padding: 5px 0 3px !important;

    }

    .admin-navright { margin-left: auto !important; }

}

@media (max-width: 600px) {

    .admin-brand span { font-size: 30px !important; }

    .admin-navlinks { gap: 10px 14px !important; }

    .admin-navlinks a { font-size: 9px !important; }

    .admin-navright { gap: 4px !important; }

}





/* PHOTO ENHANCEMENTS: warm home image and service highlights */
.hero-art.hero-photo {
    width: min(250px, 100%) !important;
    aspect-ratio: 1 / 1 !important;
    padding: 0 !important;
    overflow: hidden !important;
    border: 6px solid #FFFCF8 !important;
    border-radius: 50% !important;
    background: #C8D9E8 !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.16) !important;
}
.hero-art.hero-photo img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    border-radius: 50%;
}
.service-showcase {
    width: calc(100% - 36px);
    max-width: 1500px;
    margin: 0 auto 28px;
    padding: 21px 22px 22px;
    border: 1px solid #E3D5CC;
    border-radius: 12px;
    background: #FFFCF8;
    box-shadow: 0 5px 16px rgba(75,42,36,.055);
}
.service-showcase-heading {
    display: flex;
    align-items: end;
    justify-content: space-between;
    gap: 18px;
    margin-bottom: 15px;
}
.service-eyebrow {
    color: #6F91AC;
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.5px;
}
.service-showcase-heading h2 {
    margin: 3px 0 0;
    color: #4B2A24;
    font: 600 21px/1.2 'Playfair Display', Georgia, serif;
}
.service-showcase-heading p {
    margin: 0 0 2px;
    color: #88756E;
    font-size: 10px;
}
.service-photo-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0,1fr));
    gap: 13px;
}
.service-photo-card {
    position: relative;
    height: 142px;
    overflow: hidden;
    border-radius: 8px;
    background: #C8D9E8;
}
.service-photo-card img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform .35s ease;
}
.service-photo-card:hover img { transform: scale(1.045); }
.service-photo-card:after {
    content: "";
    position: absolute;
    inset: 35% 0 0;
    background: linear-gradient(transparent, rgba(45,31,27,.66));
    pointer-events: none;
}
.service-photo-caption {
    position: absolute;
    z-index: 1;
    left: 13px;
    bottom: 11px;
    display: flex;
    align-items: center;
    gap: 7px;
    color: #fff;
    font-size: 11px;
    font-weight: 900;
    letter-spacing: .3px;
}
.service-photo-caption i { font-size: 13px; }
@media (max-width: 600px) {
    .hero-art.hero-photo { width: 150px !important; }
    .service-showcase { width: calc(100% - 16px); padding: 16px; }
    .service-showcase-heading { display: block; }
    .service-showcase-heading p { margin-top: 6px; }
    .service-photo-grid { grid-template-columns: 1fr; }
    .service-photo-card { height: 155px; }
}



/* FONT SIZE REFINEMENT: slightly larger text for easier dashboard reading */
.content-grid .card-title {
    font-size: 21px !important;
}
.content-grid .card-sub {
    font-size: 12px !important;
    line-height: 1.6 !important;
}
.content-grid .view-all {
    font-size: 11px !important;
}
.content-grid .table thead th {
    font-size: 9px !important;
}
.content-grid .table tbody td {
    font-size: 12px !important;
}
.content-grid .table-name {
    font-size: 12px !important;
}
.content-grid .muted {
    font-size: 10px !important;
}
.content-grid .status-pill {
    font-size: 10px !important;
    padding: 6px 11px !important;
}
.content-grid .attention-item strong {
    font-size: 13px !important;
}
.content-grid .attention-item small {
    font-size: 11px !important;
}
.content-grid .attention-item a {
    font-size: 11px !important;
}
.content-grid .attention-count {
    font-size: 13px !important;
}

/* TOP ANNOUNCEMENT BAR: slow continuous right-to-left movement */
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
.admin-announcement-item{display:flex;align-items:center;gap:8px;min-width:0;white-space:nowrap;}
.admin-announcement-item:first-child{justify-content:flex-start;}
.admin-announcement-item.center{justify-content:center;text-align:center;}
.admin-announcement-item.right{justify-content:flex-end;text-align:right;}
.admin-announcement-item i{color:#DCEAF5;font-size:13px;flex:0 0 auto;}
@keyframes easehomeAnnouncementMarquee{
    from{transform:translateX(0);}
    to{transform:translateX(-50%);}
}
@media(max-width:900px){
    .announcement-group{padding:0 22px;gap:12px;}
    .admin-announcement-item.right{display:none;}
}
@media(max-width:600px){
    .announcement-group{padding:0 14px;gap:10px;grid-template-columns:1fr 1fr;}
    .admin-announcement-item{gap:6px;}
    .admin-announcement-item.center{display:none;}
}



/* ADMIN NOTIFICATION DROPDOWN: isolate all dropdown links from nav icon rules. */
.admin-navright .admin-notification-wrap {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    flex: 0 0 31px !important;
    width: 31px !important;
    height: 31px !important;
}
.admin-navright .admin-notification-toggle {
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
    cursor: pointer !important;
}
.admin-navright .admin-notification-toggle:hover,
.admin-navright .admin-notification-toggle[aria-expanded="true"] {
    background: #C8D9E8 !important;
}
.admin-navright .admin-notification-toggle > i { font-size: 15px !important; }
.admin-notification-badge {
    position: absolute !important;
    top: -5px !important;
    right: -7px !important;
    display: grid !important;
    place-items: center !important;
    min-width: 16px !important;
    height: 16px !important;
    padding: 0 4px !important;
    border: 2px solid #FFFCF8 !important;
    border-radius: 20px !important;
    background: #A96F68 !important;
    color: #fff !important;
    font: 800 8px 'Nunito', sans-serif !important;
}
.admin-navright .dropdown-menu.admin-notification-menu {
    position: absolute !important;
    inset: 100% 0 auto auto !important;
    transform: translate3d(0, 12px, 0) !important;
    width: 360px !important;
    max-width: calc(100vw - 24px) !important;
    min-width: 0 !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 1px solid #D9E0E8 !important;
    border-radius: 13px !important;
    overflow: hidden !important;
    background: #FFFCF8 !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.16) !important;
    z-index: 2000 !important;
}
.admin-notification-heading {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 12px !important;
    padding: 14px 16px !important;
    background: #E7EDF2 !important;
    border-bottom: 1px solid #C8D9E8 !important;
}
.admin-notification-heading strong { display:block; color:#4B2A24; font:700 14px 'Playfair Display',serif; }
.admin-notification-heading small { display:block; margin-top:2px; color:#88756E; font:600 10px 'Nunito',sans-serif; }
.admin-notification-heading > span { padding:5px 9px; border-radius:20px; background:#C8D9E8; color:#49677F; font:800 9px 'Nunito',sans-serif; white-space:nowrap; }
.admin-notification-list { max-height:330px !important; overflow-y:auto !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item {
    position: relative !important;
    display: flex !important;
    align-items: flex-start !important;
    justify-content: flex-start !important;
    gap: 11px !important;
    width: 100% !important;
    min-width: 0 !important;
    height: auto !important;
    min-height: 0 !important;
    padding: 13px 14px !important;
    border: 0 !important;
    border-bottom: 1px solid #E9DED6 !important;
    border-radius: 0 !important;
    background: #FFFCF8 !important;
    color: #65483F !important;
    text-align: left !important;
    white-space: normal !important;
    text-decoration: none !important;
}
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item:hover,
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item.unread {
    background: #EEF3F7 !important;
    color: #4B2A24 !important;
}
.admin-notification-icon { flex:0 0 34px; width:34px; height:34px; display:grid; place-items:center; border-radius:10px; background:#DCE7EF; color:#49677F; }
.admin-notification-copy { min-width:0; flex:1; display:block; }
.admin-notification-copy strong { display:block; margin-bottom:3px; color:#4B2A24; font:800 11px 'Nunito',sans-serif; }
.admin-notification-copy > span { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; color:#786B64; font:500 10px/1.5 'Nunito',sans-serif; }
.admin-notification-copy small { display:block; margin-top:5px; color:#8995A6; font:600 9px 'Nunito',sans-serif; }
.admin-notification-dot { flex:0 0 7px; width:7px; height:7px; margin-top:5px; border-radius:50%; background:#6F91AC; }
.admin-notification-empty { display:flex; flex-direction:column; align-items:center; gap:8px; padding:27px 15px; color:#88756E; font:600 11px 'Nunito',sans-serif; text-align:center; }
.admin-notification-empty i { color:#7892A8; font-size:23px; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer {
    position: relative !important;
    display: block !important;
    width: 100% !important;
    min-width: 0 !important;
    height: auto !important;
    min-height: 0 !important;
    margin: 0 !important;
    padding: 12px 15px !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: #E7EDF2 !important;
    color: #4B2A24 !important;
    font: 900 10px/1.5 'Nunito',sans-serif !important;
    text-align: center !important;
    white-space: normal !important;
    text-decoration: none !important;
}
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer:hover { background:#DCE7EF !important; color:#49677F !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer i { display:inline !important; font-size:11px !important; }
@media(max-width:600px) {
    .admin-navright .dropdown-menu.admin-notification-menu { width:min(360px,calc(100vw - 24px)) !important; right:-40px !important; }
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

<a class="active" href="dashboard.php">Dashboard</a>

<a href="manage_users.php">Users</a>

<a href="manage_providers.php">Providers</a>

<a href="manage_categories.php">Categories</a>

<a href="manage_bookings.php">Bookings</a>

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

<main>

<section class="hero">

<div class="hero-art hero-photo"><img src="https://images.unsplash.com/photo-1600585154340-be6161a56a0c?auto=format&amp;fit=crop&amp;w=800&amp;q=85" alt="Warm, welcoming modern home interior"></div>

<div class="hero-copy">

<div class="eyebrow">THE EASEHOME ADMINISTRATOR'S CORNER</div>

<h1>Keeping every home<br>in good hands.</h1>

<p>Welcome back, <?php echo e($admin_name); ?>! Here's your little overview of what's happening across EaseHome. Keep an eye on the people, services and details that make every home feel cared for.</p>

</div>

</section>

<section class="logos">

<small>THE LITTLE THINGS THAT KEEP EASEHOME RUNNING</small>

<div class="logo-row"><span>HOME CARE</span><span>♡</span><span>TRUSTED HANDS</span><span>✿</span><span>HAPPY HOMES</span></div>

</section>

<section class="section-banner">

<h2 class="section-title">Your EaseHome at a glance...</h2>

<div class="stat-grid">

<a href="manage_users.php" class="stat-card"><div class="icon"><i class="bi bi-people"></i></div><h3>Total Users</h3><div class="stat-number"><?php echo number_format($total_users); ?></div><div class="stat-note"><?php echo number_format($total_customers); ?> registered customers</div></a>

<a href="manage_providers.php" class="stat-card"><div class="icon"><i class="bi bi-tools"></i></div><h3>Service Providers</h3><div class="stat-number"><?php echo number_format($total_providers); ?></div><div class="stat-note">Registered provider accounts</div></a>

<a href="manage_bookings.php" class="stat-card"><div class="icon"><i class="bi bi-clipboard-check"></i></div><h3>Service Requests</h3><div class="stat-number"><?php echo number_format($total_requests); ?></div><div class="stat-note">Requests submitted by customers</div></a>

<a href="manage_bookings.php" class="stat-card"><div class="icon"><i class="bi bi-calendar2-check"></i></div><h3>Total Bookings</h3><div class="stat-number"><?php echo number_format($total_bookings); ?></div><div class="stat-note">Service appointments created</div></a>

</div>

</section>

<div class="content-grid">

<div>

<section class="paper-card">

<div class="card-head"><h2 class="card-title">Fresh from the request board</h2><a class="view-all" href="manage_bookings.php">VIEW ALL →</a></div>

<p class="card-sub">The latest service requests submitted by customers.</p>

<div class="table-responsive"><table class="table"><thead><tr><th>REQUEST</th><th>CUSTOMER / SERVICE</th><th>STATUS</th></tr></thead><tbody>

<?php if ($recent_requests && $recent_requests->num_rows): while ($request=$recent_requests->fetch_assoc()): ?>

<tr><td><span class="table-name">#SR<?php echo str_pad((int)$request['request_id'],4,'0',STR_PAD_LEFT); ?></span><div class="muted"><?php echo !empty($request['created_at'])?e(date('d M Y',strtotime($request['created_at']))):''; ?></div></td><td><span class="table-name"><?php echo e($request['customer_name']); ?></span><div class="muted"><?php echo e($request['category_name']); ?> · <?php echo e($request['location']); ?></div></td><td><span class="status-pill <?php echo statusClass($request['status']); ?>"><?php echo e(str_replace('_',' ',$request['status'])); ?></span></td></tr>

<?php endwhile; else: ?><tr><td colspan="3" class="empty-state">No service requests just yet.</td></tr><?php endif; ?>

</tbody></table></div>

</section>

<section class="paper-card">

<div class="card-head"><h2 class="card-title">Bookings in the making</h2><a class="view-all" href="manage_bookings.php">VIEW ALL →</a></div>

<p class="card-sub">A peek at the latest appointments across EaseHome.</p>

<div class="table-responsive"><table class="table"><thead><tr><th>BOOKING</th><th>CUSTOMER / PROVIDER</th><th>STATUS</th></tr></thead><tbody>

<?php if ($recent_bookings && $recent_bookings->num_rows): while ($booking=$recent_bookings->fetch_assoc()): ?>

<tr><td><span class="table-name">#<?php echo (int)$booking['booking_id']; ?></span><div class="muted">RM <?php echo number_format((float)$booking['amount'],2); ?></div></td><td><span class="table-name"><?php echo e($booking['customer_name']); ?></span><div class="muted"><?php echo e($booking['category_name']); ?> · <?php echo e($booking['provider_name']); ?></div></td><td><span class="status-pill <?php echo statusClass($booking['status']); ?>"><?php echo e(str_replace('_',' ',$booking['status'])); ?></span></td></tr>

<?php endwhile; else: ?><tr><td colspan="3" class="empty-state">No bookings recorded yet.</td></tr><?php endif; ?>

</tbody></table></div>

</section>

<section class="paper-card">

<div class="card-head"><h2 class="card-title">Notes from the help desk</h2><a class="view-all" href="manage_complaints.php">MANAGE →</a></div>

<p class="card-sub">Recent customer complaints and support matters.</p>

<div class="table-responsive"><table class="table"><thead><tr><th>COMPLAINT</th><th>CUSTOMER</th><th>DESCRIPTION</th><th>STATUS</th></tr></thead><tbody>

<?php if ($recent_complaints && $recent_complaints->num_rows): while ($complaint=$recent_complaints->fetch_assoc()): $description=(string)$complaint['description']; ?>

<tr><td><span class="table-name">#<?php echo (int)$complaint['complaint_id']; ?></span><div class="muted">Booking #<?php echo (int)$complaint['booking_id']; ?></div></td><td><?php echo e($complaint['customer_name']); ?></td><td><?php echo e(function_exists('mb_strimwidth')?mb_strimwidth($description,0,100,'…'):substr($description,0,100)); ?></td><td><span class="status-pill <?php echo statusClass($complaint['status']); ?>"><?php echo e(str_replace('_',' ',$complaint['status'])); ?></span></td></tr>

<?php endwhile; else: ?><tr><td colspan="4" class="empty-state">No complaints recorded.</td></tr><?php endif; ?>

</tbody></table></div>

</section>

</div>

<aside>

<section class="paper-card attention">

<h2 class="card-title">A few things to check...</h2><p class="card-sub">Items waiting for administrator attention.</p>

<div class="attention-item"><div><strong>Provider verification</strong><small>Applications awaiting review</small><a href="manage_providers.php">Review providers →</a></div><div class="attention-count"><?php echo number_format($pending_providers); ?></div></div>

<div class="attention-item"><div><strong>Pending complaints</strong><small>Customer issues to review</small><a href="manage_complaints.php">Review complaints →</a></div><div class="attention-count"><?php echo number_format($pending_complaints); ?></div></div>

<div class="attention-item"><div><strong>Total complaints</strong><small>All complaints recorded</small><a href="manage_complaints.php">View all →</a></div><div class="attention-count"><?php echo number_format($total_complaints); ?></div></div>

</section>

<section class="paper-card">

<h2 class="card-title">Booking overview</h2><p class="card-sub">A little snapshot of booking status.</p><div class="chart-wrap"><canvas id="bookingStatusChart"></canvas></div>

</section>

</aside>

</div>

<footer class="footer">EaseHome Administrator Panel · Home maintenance, made easier.</footer>

</main>

<script>

const bookingLabels=<?php echo $chartLabelsJson ?: '[]'; ?>;

const bookingValues=<?php echo $chartDataJson ?: '[]'; ?>;

const canvas=document.getElementById('bookingStatusChart');

if(canvas && typeof Chart!=='undefined'){new Chart(canvas,{type:'doughnut',data:{labels:bookingLabels,datasets:[{data:bookingValues,backgroundColor:['#73783A','#B1A94F','#E7B9AE','#454728'],borderColor:'#FFFDF8',borderWidth:4,hoverOffset:6}]},options:{responsive:true,maintainAspectRatio:false,cutout:'65%',plugins:{legend:{position:'bottom',labels:{usePointStyle:true,pointStyle:'circle',padding:14,font:{family:'Nunito',size:10,weight:'700'},color:'#55201d'}}}}});}

</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body></html>
