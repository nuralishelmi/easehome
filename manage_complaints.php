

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



$message = "";

$message_type = "success";



// CSRF protection

if (empty($_SESSION["csrf_token"])) {

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

}



// Update complaint status and notify customer

if ($_SERVER["REQUEST_METHOD"] === "POST") {



    $complaint_id = (int)($_POST["complaint_id"] ?? 0);

    $new_status = $_POST["status"] ?? "";

    $csrf_token = $_POST["csrf_token"] ?? "";



    $allowed_statuses = [

        "pending",

        "in_progress",

        "resolved"

    ];



    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {

        die("Invalid request. Please refresh the page.");

    }



    if (

        $complaint_id <= 0 ||

        !in_array($new_status, $allowed_statuses, true)

    ) {



        $message = "Invalid complaint update.";

        $message_type = "danger";



    } else {



        // Get complaint owner and current status

        $stmt = $conn->prepare("

            SELECT

                co.status,

                u.user_id

            FROM complaint co

            INNER JOIN customer c

                ON co.customer_id = c.customer_id

            INNER JOIN user u

                ON c.user_id = u.user_id

            WHERE co.complaint_id = ?

        ");



        $stmt->bind_param("i", $complaint_id);

        $stmt->execute();



        $complaint_data = $stmt->get_result()->fetch_assoc();

        $stmt->close();



        if (!$complaint_data) {



            $message = "Complaint not found.";

            $message_type = "danger";



        } elseif ($complaint_data["status"] === "resolved") {



            // Resolved complaints are final and cannot be changed again.

            $message = "This complaint has already been resolved. Its status can no longer be changed.";

            $message_type = "warning";



        } elseif ($complaint_data["status"] === $new_status) {



            $message = "No changes were made to the complaint status.";



        } else {



            $customer_user_id = (int)$complaint_data["user_id"];



            // Prepare notification content

            if ($new_status === "in_progress") {



                $notification_title = "Complaint Status Updated";



                $notification_message =

                    "Your complaint #" . $complaint_id .

                    " is now being reviewed by our team.";



            } elseif ($new_status === "resolved") {



                $notification_title = "Complaint Resolved";



                $notification_message =

                    "Your complaint #" . $complaint_id .

                    " has been resolved. Thank you for your patience.";



            } else {



                $notification_title = "Complaint Status Updated";



                $notification_message =

                    "Your complaint #" . $complaint_id .

                    " status has been changed to Pending.";

            }



            $notification_type = "complaint_update";



            // Update complaint and create notification together

            $conn->begin_transaction();



            try {



                $update = $conn->prepare("

                    UPDATE complaint

                    SET status = ?

                    WHERE complaint_id = ?

                ");



                $update->bind_param(

                    "si",

                    $new_status,

                    $complaint_id

                );



                if (!$update->execute()) {

                    throw new Exception("Unable to update complaint.");

                }



                $update->close();



                // Insert customer notification

                $notify = $conn->prepare("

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



                $notify->bind_param(

                    "isssi",

                    $customer_user_id,

                    $notification_title,

                    $notification_message,

                    $notification_type,

                    $complaint_id

                );



                if (!$notify->execute()) {

                    throw new Exception("Unable to create notification.");

                }



                $notify->close();



                $conn->commit();



                $message = "Complaint status updated successfully. Customer has been notified.";



            } catch (Exception $e) {



                $conn->rollback();



                $message = "Unable to update complaint or create notification. Please try again.";

                $message_type = "danger";

            }

        }

    }

}



// Search and filter

$search = trim($_GET["search"] ?? "");

$status_filter = $_GET["status"] ?? "all";



$allowed_filters = [

    "all",

    "pending",

    "in_progress",

    "resolved"

];



if (!in_array($status_filter, $allowed_filters, true)) {

    $status_filter = "all";

}



// Retrieve complaints

$sql = "

    SELECT

        co.complaint_id,

        co.booking_id,

        co.description,

        co.status,

        c.customer_id,

        u.full_name AS customer_name,

        u.email AS customer_email



    FROM complaint co



    INNER JOIN customer c

        ON co.customer_id = c.customer_id



    INNER JOIN user u

        ON c.user_id = u.user_id



    WHERE (

        CAST(co.complaint_id AS CHAR) LIKE ?

        OR u.full_name LIKE ?

        OR u.email LIKE ?

        OR CAST(co.booking_id AS CHAR) LIKE ?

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

    $sql .= " AND co.status = ?";

    $params[] = $status_filter;

    $types .= "s";

}



$sql .= " ORDER BY co.complaint_id DESC";



$stmt = $conn->prepare($sql);

$stmt->bind_param($types, ...$params);

$stmt->execute();



$complaints = $stmt->get_result();

$total_complaints = $complaints->num_rows;



// Complaint status summary across all complaints

$complaint_counts = [

    "pending" => 0,

    "in_progress" => 0,

    "resolved" => 0

];



$count_result = $conn->query("

    SELECT status, COUNT(*) AS total

    FROM complaint

    GROUP BY status

");



if ($count_result) {

    while ($count_row = $count_result->fetch_assoc()) {

        if (isset($complaint_counts[$count_row["status"]])) {

            $complaint_counts[$count_row["status"]] = (int)$count_row["total"];

        }

    }

}

?>



<!DOCTYPE html>

<html lang="en">



<head>



    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">



    <title>Manage Complaints | EaseHome</title>



    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"

          rel="stylesheet">



    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"

          rel="stylesheet">



    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&family=Nunito:wght@400;500;600;700;800;900&display=swap"

          rel="stylesheet">



    <style>

        :root {

            --cream:#F4EEE7;

            --paper:#FFFCF8;

            --brown:#4B2A24;

            --brown-soft:#65483F;

            --muted:#88756E;

            --blue:#7892A8;

            --blue-deep:#49677F;

            --blue-soft:#C8D9E8;

            --blue-pale:#EEF3F7;

            --pink:#E7C9C5;

            --line:#E3D5CC;

            --sage:#DCE7D8;

            --gold:#F0E3C9;

        }

        *{box-sizing:border-box}

        body{

            margin:0;min-height:100vh;background:var(--cream);color:var(--brown-soft);

            font-family:'Nunito',sans-serif;overflow-x:hidden

        }

        a{text-decoration:none}

        .top-navbar{

            position:sticky;top:0;z-index:1050;display:grid;

            grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;

            width:100%;min-height:57px;padding:7px 4.5%;background:var(--paper);

            border-bottom:1px solid rgba(75,42,36,.20);box-shadow:none

        }

        .nav-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;margin:0;padding:0;white-space:nowrap}

        .nav-brand i{color:var(--brown);font-size:19px}

        .nav-brand span{color:var(--brown);font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}

        .nav-menu{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}

        .nav-menu a{

            position:relative;display:inline-flex;align-items:center;gap:0;padding:0;

            border-radius:0;background:transparent!important;color:var(--brown);

            font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;

            text-transform:uppercase;transition:color .2s

        }

        .nav-menu a:hover,.nav-menu a.active{color:var(--blue-deep)}

        .nav-menu a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--blue)}

        .nav-menu a i{display:none}

        .nav-actions{display:flex;align-items:center;justify-content:flex-end;gap:9px}

        .logout-btn{

            display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;

            min-width:31px;padding:0;border:0;border-radius:50%;background:var(--pink);

            color:var(--brown);font-size:0;transition:.2s

        }

        .logout-btn:hover{background:var(--blue-soft);color:var(--brown)}

        .logout-btn i{font-size:15px}

        .main{width:min(1440px,100%);margin:0 auto;padding:34px clamp(16px,3.5vw,48px) 0}

        .page-heading{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;margin:10px 0 25px}

        .page-heading h1{

            display:flex;align-items:center;gap:10px;margin:0;color:var(--brown);

            font-family:'Playfair Display',Georgia,serif;font-size:clamp(26px,2.8vw,36px);

            font-weight:600;letter-spacing:-.5px

        }

        .page-heading h1 i{color:var(--blue);font-size:.82em;vertical-align:2px}

        .page-heading p{margin:8px 0 0;color:var(--muted);font-size:13px}

        .page-kicker{

            display:flex;align-items:center;gap:8px;margin-bottom:8px;color:var(--blue-deep);

            font-size:10px;font-weight:900;letter-spacing:1.7px;text-transform:uppercase

        }

        .page-kicker:before{content:"";width:24px;height:2px;background:var(--blue)}

        .alert{border:0;border-radius:12px;padding:13px 17px;margin-bottom:18px;font-size:13px;font-weight:800}

        .alert-success{background:var(--sage);color:#435C45}

        .alert-danger{background:#EBCDC8;color:#793F39}

        .alert-warning{background:var(--gold);color:#795B2D}

        .summary-card{

            position:relative;display:flex;align-items:center;justify-content:space-between;

            min-height:145px;overflow:hidden;padding:22px 27px;border-radius:14px;

            background:var(--brown);color:white;box-shadow:0 7px 18px rgba(75,42,36,.12)

        }

        .summary-card:after{

            content:"";position:absolute;width:210px;height:210px;right:42px;top:-125px;

            border:1px solid rgba(255,255,255,.16);border-radius:50%;

            box-shadow:0 0 0 24px rgba(255,255,255,.035),0 0 0 48px rgba(255,255,255,.025)

        }

        .summary-card h3{margin:0 0 12px;color:#E4EDF3;font-size:11px;font-weight:900;letter-spacing:1.1px;text-transform:uppercase}

        .summary-number{color:#fff;font-family:'Playfair Display',Georgia,serif;font-size:49px;font-weight:700;line-height:1}

        .summary-note{margin-top:9px;color:#E6DAD5;font-size:11px}

        .summary-icon{

            position:relative;z-index:1;right:auto;bottom:auto;display:grid;place-items:center;

            width:76px;height:76px;border:1px solid rgba(255,255,255,.25);border-radius:20px;

            background:rgba(255,255,255,.10);color:#D8E6F0;font-size:34px;opacity:1;transform:rotate(3deg)

        }

        .mini-stat{

            display:flex;align-items:center;gap:13px;min-height:95px;padding:17px;

            background:var(--paper);border:1px solid var(--line);border-radius:13px;

            box-shadow:0 5px 18px rgba(75,42,36,.045)

        }

        .mini-stat-icon{

            display:flex;align-items:center;justify-content:center;width:43px;height:43px;flex-shrink:0;

            border-radius:12px;background:var(--blue-pale);color:var(--blue-deep);font-size:20px

        }

        .mini-stat-label{margin-bottom:3px;color:var(--muted);font-size:11px;font-weight:900}

        .mini-stat-number{color:var(--brown);font-size:22px;font-weight:900;line-height:1.1}

        .panel{

            padding:21px;border:1px solid var(--line);border-radius:13px;background:var(--paper);

            margin-bottom:18px;box-shadow:0 5px 18px rgba(75,42,36,.045)

        }

        .panel-title{margin:0 0 5px;color:var(--brown);font-size:16px;font-weight:900}

        .panel-subtitle{margin:0 0 18px;color:var(--muted);font-size:11px}

        .form-label{margin-bottom:7px;color:var(--brown-soft);font-size:11px;font-weight:900}

        .form-control,.form-select{

            min-height:41px;padding:9px 11px;border:1px solid #D9E2E9;border-radius:8px;

            background:#F7FAFC;color:var(--brown);font-family:'Nunito',sans-serif;font-size:12px

        }

        .form-control:focus,.form-select:focus{border-color:var(--blue);background:#fff;box-shadow:0 0 0 3px rgba(120,146,168,.15)}

        .form-control::placeholder{color:#A79B96}

        .btn-search{

            min-height:41px;padding:9px 14px;border:0;border-radius:8px;background:var(--blue-deep);

            color:#fff;font-family:'Nunito',sans-serif;font-size:12px;font-weight:900

        }

        .btn-search:hover{background:var(--brown);color:#fff}

        .btn-reset{

            display:flex;align-items:center;justify-content:center;min-height:41px;padding:8px 12px;

            border:1px solid var(--line);border-radius:8px;background:#fff;color:var(--brown-soft);

            font-size:12px;font-weight:800

        }

        .btn-reset:hover{background:var(--pink);color:var(--brown)}

        .table{--bs-table-bg:transparent;margin:0;font-size:11px;vertical-align:middle}

        .table thead th{

            padding:13px 11px;border-bottom:1px solid #D5E0E8;background:#EAF1F6;

            color:#526C80;font-size:9px;font-weight:900;letter-spacing:.75px;white-space:nowrap

        }

        .table tbody td{padding:14px 11px;border-color:#EEE5DE;color:var(--brown-soft)}

        .table tbody tr{transition:background .15s ease}

        .table tbody tr:hover{background:#F2F6F9}

        .table tbody tr:last-child td{border-bottom:0}

        .complaint-id{color:var(--blue-deep);font-weight:900;white-space:nowrap}

        .customer-name{color:var(--brown);font-weight:900}

        .customer-email{color:#796A64;font-size:10px}

        .complaint-description{min-width:250px;max-width:350px;color:var(--muted);line-height:1.6;overflow-wrap:anywhere}

        .custom-badge{display:inline-block;padding:6px 10px;border-radius:30px;font-size:9px;font-weight:900;white-space:nowrap}

        .badge-pending{background:var(--gold);color:#795B2D}

        .badge-progress{background:#E8DFEA;color:#5D4B65}

        .badge-resolved{background:var(--sage);color:#435C45}

        .badge-unknown{background:#E9E0D8;color:#65544D}

        .action-select{

            width:100%;min-width:130px;min-height:38px;margin-bottom:7px;padding:7px 9px;

            border:1px solid #D9E2E9;border-radius:8px;background:#F7FAFC;color:var(--brown);

            font-family:'Nunito',sans-serif;font-size:11px

        }

        .action-select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(120,146,168,.15);outline:none}

        .btn-update{

            display:inline-flex;align-items:center;justify-content:center;gap:5px;width:100%;min-height:35px;

            padding:7px 10px;border:0;border-radius:8px;background:var(--brown);color:#fff;

            font-family:'Nunito',sans-serif;font-size:11px;font-weight:900;transition:.2s

        }

        .btn-update:hover{background:var(--blue-deep);color:#fff}

        .empty-state{padding:45px 20px!important;color:var(--muted)!important;text-align:center}

        .empty-state i{display:block;margin-bottom:10px;color:var(--blue);font-size:35px}

        .empty-state strong{display:block;margin-bottom:5px;color:var(--brown);font-size:14px}

        .footer-note{padding:15px 0 17px;border-top:1px solid var(--line);color:var(--muted);font-size:10px;letter-spacing:.7px;text-align:center}

        @media(max-width:1100px){

            .top-navbar{padding-right:3%;padding-left:3%;gap:12px}

            .nav-menu{gap:13px}

        }

        @media(max-width:850px){

            .top-navbar{display:flex;flex-wrap:wrap;justify-content:space-between;padding:11px 18px}

            .nav-menu{order:3;width:100%;justify-content:center;flex-wrap:wrap;gap:12px 20px;padding:5px 0 3px}

            .nav-actions{margin-left:auto}

        }

        @media(max-width:650px){

            .top-navbar{padding:11px 14px}

            .nav-brand span{font-size:30px}

            .nav-menu{justify-content:flex-start;gap:10px 14px}

            .nav-menu a{font-size:9px}

            .nav-actions{gap:4px}

            .main{padding:25px 13px 0}

            .page-heading{align-items:flex-start;flex-direction:column;margin-top:4px}

            .summary-card{min-height:130px;padding:19px}

            .summary-number{font-size:42px}

            .summary-icon{width:60px;height:60px;font-size:27px}

            .panel{padding:16px}

            .table{min-width:950px}

            .mini-stat{min-height:80px}

        }



        /* Navigation matched to Manage Users */

        .top-navbar{

            position:sticky;top:0;z-index:1050;

            display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;

            width:100%;min-height:57px;padding:7px 4.5%;margin:0;

            background:#FFFCF8;border-bottom:1px solid rgba(75,42,36,.20);box-shadow:none;

        }

        .nav-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;margin:0;padding:0;color:#4B2A24!important;white-space:nowrap;text-decoration:none}

        .nav-brand span{color:#4B2A24;font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1}

        .nav-brand i{color:#4B2A24;font-size:19px}

        .nav-menu{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}

        .nav-menu a{position:relative;display:inline-flex;align-items:center;gap:0;padding:0;border-radius:0;background:transparent!important;color:#4B2A24;font-family:'Nunito',sans-serif;font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;text-decoration:none;transition:color .2s}

        .nav-menu a:hover,.nav-menu a.active{background:transparent!important;color:#49677F}

        .nav-menu a.active{box-shadow:none}

        .nav-menu a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:#7892A8}

        .nav-menu a i{display:none}

        .nav-actions{display:flex;align-items:center;justify-content:flex-end;gap:9px}

        .nav-icon-btn{position:relative;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;background:#E7C9C5;color:#4B2A24;font-size:14px;text-decoration:none;transition:.2s}

        .nav-icon-btn:hover{background:#C8D9E8;color:#4B2A24}

        .nav-icon-btn i{font-size:15px;line-height:1}

        @media(max-width:1100px){.top-navbar{padding-right:3%;padding-left:3%;gap:12px}.nav-menu{gap:13px}}

        @media(max-width:850px){.top-navbar{display:flex;flex-wrap:wrap;justify-content:space-between;padding:11px 18px}.nav-menu{order:3;width:100%;justify-content:center;flex-wrap:wrap;gap:12px 20px;padding:5px 0 3px}.nav-actions{margin-left:auto}}

        @media(max-width:650px){.top-navbar{padding:11px 14px}.nav-brand span{font-size:30px}.nav-menu{justify-content:flex-start;gap:10px 14px}.nav-menu a{font-size:9px}.nav-actions{gap:4px}}



    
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



        /* COMPLAINT PAGE VISUAL REFRESH: richer contrast and clearer hierarchy */
        body{
            background:
                radial-gradient(circle at 92% 9%,rgba(120,146,168,.16),transparent 25%),
                radial-gradient(circle at 5% 34%,rgba(231,201,197,.22),transparent 23%),
                #F1E9E1;
        }
        .main{padding-top:30px}
        .page-heading{
            position:relative;isolation:isolate;overflow:hidden;
            min-height:142px;margin:10px 0 22px;padding:25px 30px;
            align-items:center;border:1px solid rgba(255,255,255,.22);border-radius:18px;
            background:linear-gradient(112deg,#4B2A24 0%,#65483F 54%,#49677F 100%);
            box-shadow:0 12px 28px rgba(75,42,36,.16);
        }
        .page-heading:after{
            content:"";position:absolute;z-index:-1;width:240px;height:240px;right:8%;top:-145px;
            border:1px solid rgba(255,255,255,.20);border-radius:50%;
            box-shadow:0 0 0 22px rgba(255,255,255,.045),0 0 0 48px rgba(255,255,255,.035),0 0 0 76px rgba(255,255,255,.025);
        }
        .page-kicker{color:#DCEAF5;margin-bottom:10px}
        .page-kicker:before{background:#E7C9C5}
        .page-heading h1{color:#FFFCF8;font-size:clamp(27px,3vw,38px)}
        .page-heading h1 i{color:#E7C9C5}
        .page-heading p{color:#F0E3D9;font-size:12px;margin-top:7px}
        .summary-card{
            min-height:132px;padding:21px 26px;border:1px solid rgba(255,255,255,.18);
            border-radius:16px;background:linear-gradient(115deg,#49677F 0%,#38566E 52%,#4B2A24 100%);
            box-shadow:0 10px 24px rgba(57,78,96,.17);
        }
        .summary-card:after{right:10%;top:-142px;border-color:rgba(255,255,255,.20)}
        .summary-card h3{color:#E7EEF4;letter-spacing:1.35px}
        .summary-number{font-size:46px}
        .summary-note{color:#E6EDF2}
        .summary-icon{border-radius:18px;background:rgba(255,255,255,.13);color:#F2DAD4}
        .mini-stat{
            position:relative;overflow:hidden;min-height:100px;padding:17px 18px;
            border:1px solid #E4D6CC;border-radius:15px;background:#FFFCF8;
            box-shadow:0 7px 18px rgba(75,42,36,.07);transition:transform .2s,box-shadow .2s;
        }
        .mini-stat:hover{transform:translateY(-3px);box-shadow:0 12px 22px rgba(75,42,36,.11)}
        .mini-stat:after{content:"";position:absolute;left:0;top:0;bottom:0;width:4px;background:#D3B27A}
        .mini-stat:nth-child(2) .mini-stat-icon{background:#EDE5EF;color:#66516F}
        .mini-stat:nth-child(2):after{background:#927A9A}
        .mini-stat:nth-child(3) .mini-stat-icon{background:#E1EADF;color:#4F6C51}
        .mini-stat:nth-child(3):after{background:#7B987A}
        .mini-stat-icon{width:46px;height:46px;border-radius:14px;background:#F4E5E0;color:#8A5148;font-size:19px}
        .mini-stat-label{color:#806D65;font-size:10px;letter-spacing:.55px;text-transform:uppercase}
        .mini-stat-number{font-family:'Playfair Display',Georgia,serif;font-size:27px}
        .panel{
            padding:23px;border:1px solid #E1D2C8;border-radius:16px;background:#FFFCF8;
            box-shadow:0 8px 22px rgba(75,42,36,.065);
        }
        .panel-title{font-size:16px;letter-spacing:.1px}
        .panel-subtitle{color:#907C73;font-size:11px}
        .form-control,.form-select,.action-select{
            border-color:#D8C9BF;background:#FBF7F2;
        }
        .form-control:focus,.form-select:focus,.action-select:focus{
            border-color:#7892A8;background:#fff;box-shadow:0 0 0 3px rgba(73,103,127,.13)
        }
        .btn-search{background:linear-gradient(110deg,#49677F,#38566E);box-shadow:0 4px 10px rgba(73,103,127,.18)}
        .btn-search:hover{background:#4B2A24}
        .btn-reset{background:#F5EAE5;border-color:#E7D3CB}
        .btn-reset:hover{background:#E7C9C5}
        .table-responsive{border:1px solid #E7DCD4;border-radius:12px;overflow-x:auto}
        .table thead th{
            padding:14px 12px;border-bottom:0;background:linear-gradient(100deg,#4B2A24,#49677F);
            color:#FFF9F2;font-size:9px;letter-spacing:.85px;
        }
        .table tbody td{padding:15px 12px;border-color:#EEE4DC}
        .table tbody tr:nth-child(even){background:#FAF5F0}
        .table tbody tr:hover{background:#F0F4F7}
        .complaint-id{color:#49677F}
        .customer-name{font-size:11px}
        .complaint-description{color:#75645D}
        .custom-badge{padding:7px 11px;letter-spacing:.2px}
        .badge-pending{background:#F3E5C9;color:#795B2D}
        .badge-progress{background:#E9E0EE;color:#5D4B65}
        .badge-resolved{background:#DFEADD;color:#435C45}
        .btn-update{background:linear-gradient(110deg,#4B2A24,#65483F);box-shadow:0 3px 8px rgba(75,42,36,.12)}
        .btn-update:hover{background:#49677F}
        .footer-note{border-color:#DCCDC3;color:#8B776E}
        @media(max-width:650px){
            .page-heading{min-height:125px;padding:20px;border-radius:15px}
            .summary-card{padding:18px}
            .panel{padding:16px}
        }



        /* ALTERNATIVE EASEHOME DESIGN: warm editorial layout with brown and blue accents */
        body{
            background:#F3EDE7;
            background-image:linear-gradient(135deg,rgba(120,146,168,.055) 0%,transparent 42%),
                             radial-gradient(circle at 96% 18%,rgba(231,201,197,.18),transparent 22%);
        }
        .main{padding-top:28px}
        .page-heading{
            min-height:0;margin:8px 0 22px;padding:22px 26px;
            align-items:center;overflow:visible;isolation:auto;
            border:1px solid #E1D3C9;border-left:5px solid #49677F;border-radius:12px;
            background:#FFFCF8;box-shadow:0 6px 18px rgba(75,42,36,.055);
        }
        .page-heading:after{display:none}
        .page-kicker{margin-bottom:7px;color:#49677F;font-size:9px;letter-spacing:1.5px}
        .page-kicker:before{width:19px;background:#7892A8}
        .page-heading h1{color:#4B2A24;font-size:clamp(25px,2.5vw,32px);letter-spacing:-.35px}
        .page-heading h1 i{
            display:grid;place-items:center;width:42px;height:42px;border-radius:12px;
            background:#EAF0F4;color:#49677F;font-size:19px;
        }
        .page-heading p{margin:7px 0 0 52px;color:#88756E;font-size:12px}

        .summary-card{
            min-height:112px;padding:19px 24px;border:0;border-radius:12px;
            background:#4B2A24;box-shadow:0 7px 18px rgba(75,42,36,.12);
        }
        .summary-card:after{
            right:8%;top:-158px;border-color:rgba(255,255,255,.13);
            box-shadow:0 0 0 22px rgba(255,255,255,.025),0 0 0 45px rgba(255,255,255,.02);
        }
        .summary-card h3{margin-bottom:7px;color:#DCEAF5;font-size:9px;letter-spacing:1.4px}
        .summary-number{font-size:39px}
        .summary-note{margin-top:5px;color:#E7DAD4;font-size:10px}
        .summary-icon{
            width:58px;height:58px;border:1px solid rgba(255,255,255,.2);border-radius:15px;
            background:#65483F;color:#DCEAF5;font-size:25px;transform:none;
        }

        .mini-stat{
            min-height:88px;padding:15px 17px;border:1px solid #E4D8CF;border-radius:12px;
            background:#FFFCF8;box-shadow:0 5px 14px rgba(75,42,36,.045);
        }
        .mini-stat:hover{transform:translateY(-2px);box-shadow:0 8px 17px rgba(75,42,36,.08)}
        .mini-stat:after{width:3px;background:#D3B27A}
        .mini-stat:nth-child(2):after{background:#7892A8}
        .mini-stat:nth-child(3):after{background:#8CA18A}
        .mini-stat-icon{width:40px;height:40px;border-radius:11px;background:#F3E5E0;color:#65483F;font-size:17px}
        .mini-stat:nth-child(2) .mini-stat-icon{background:#EAF0F4;color:#49677F}
        .mini-stat:nth-child(3) .mini-stat-icon{background:#E6ECE3;color:#536D54}
        .mini-stat-label{color:#88756E;font-size:9px;letter-spacing:.8px}
        .mini-stat-number{color:#4B2A24;font-family:'Playfair Display',Georgia,serif;font-size:25px}

        .panel{
            padding:20px;border:1px solid #E2D5CC;border-radius:12px;
            background:#FFFCF8;box-shadow:0 6px 17px rgba(75,42,36,.05);
        }
        .panel-title{font-size:15px;color:#4B2A24}
        .panel-subtitle{margin-bottom:16px;color:#88756E}
        .form-label{color:#65483F;font-size:10px;letter-spacing:.2px}
        .form-control,.form-select,.action-select{
            border:1px solid #DCCFC6;border-radius:8px;background:#F8F4EF;color:#4B2A24;
        }
        .form-control:focus,.form-select:focus,.action-select:focus{
            border-color:#7892A8;background:#fff;box-shadow:0 0 0 3px rgba(120,146,168,.14);
        }
        .btn-search{border-radius:8px;background:#49677F;box-shadow:none}
        .btn-search:hover{background:#4B2A24}
        .btn-reset{border-color:#E2D5CC;background:#F4EAE5;color:#65483F}
        .btn-reset:hover{background:#E7C9C5;color:#4B2A24}

        .table-responsive{border:1px solid #E5DAD2;border-radius:10px;overflow-x:auto}
        .table thead th{
            padding:13px 11px;border:0;border-bottom:2px solid #7892A8;
            background:#4B2A24;color:#FFF9F2;font-size:9px;letter-spacing:.7px;
        }
        .table tbody td{padding:13px 11px;border-color:#EEE5DE;color:#65483F}
        .table tbody tr:nth-child(even){background:#F8F3EE}
        .table tbody tr:hover{background:#EDF2F5}
        .complaint-id{color:#49677F}
        .customer-name{color:#4B2A24}
        .complaint-description{color:#806F68}
        .custom-badge{padding:6px 10px;border:1px solid transparent;font-size:9px}
        .badge-pending{border-color:#E8D8B7;background:#F6EBD4;color:#795B2D}
        .badge-progress{border-color:#D9CDE0;background:#EEE7F1;color:#5D4B65}
        .badge-resolved{border-color:#D0DFCD;background:#E7EFE4;color:#435C45}
        .btn-update{border-radius:7px;background:#65483F;box-shadow:none}
        .btn-update:hover{background:#49677F}
        .footer-note{border-color:#E1D3C9;color:#88756E}
        @media(max-width:650px){
            .page-heading{padding:17px 16px}
            .page-heading p{margin-left:0}
            .summary-card{min-height:100px;padding:16px 18px}
            .summary-number{font-size:34px}
            .panel{padding:15px}
        }


        /* Editorial customer-care inspired layout */
        .main{padding-top:30px}
        .complaint-hero{
            position:relative;isolation:isolate;display:grid;grid-template-columns:minmax(0,1fr) 190px;
            align-items:center;min-height:260px;margin:12px 0 26px;padding:38px clamp(24px,5vw,66px);
            overflow:hidden;border:1px solid #E4D9D0;border-radius:5px 5px 28px 5px;
            background:linear-gradient(112deg,#FFFCF8 0%,#F8F3ED 62%,#EAF1F6 100%);
            box-shadow:0 12px 32px rgba(75,42,36,.055)
        }
        .hero-copy{position:relative;z-index:2;max-width:720px;text-align:center;grid-column:1/3}
        .hero-eyebrow{display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:15px;color:var(--blue-deep);font-size:9px;font-weight:900;letter-spacing:2px}
        .hero-eyebrow span{width:24px;height:1px;background:var(--blue)}
        .hero-copy h1{margin:0;color:var(--brown);font-family:'Playfair Display',Georgia,serif;font-size:clamp(34px,4.3vw,52px);font-weight:500;letter-spacing:-1.3px;line-height:1.1}
        .hero-copy h1 em{color:var(--blue-deep);font-weight:500}
        .hero-copy p{max-width:550px;margin:13px auto 0;color:#806F68;font-size:12px;line-height:1.8}
        .hero-bottomline{display:inline-flex;align-items:center;gap:8px;margin-top:17px;padding:8px 15px;border:1px solid #D9E3EA;border-radius:30px;background:rgba(255,255,255,.65);color:var(--brown-soft);font-size:10px;font-weight:800}
        .hero-bottomline i{color:var(--blue-deep);font-size:10px}
        .hero-total{position:absolute;z-index:2;right:34px;bottom:20px;display:flex;flex-direction:column;align-items:flex-end;color:var(--brown)}
        .total-label{color:var(--blue-deep);font-size:8px;font-weight:900;letter-spacing:1.2px}
        .hero-total strong{font-family:'Playfair Display',Georgia,serif;font-size:27px;line-height:1.1}
        .total-caption{color:var(--muted);font-size:9px}
        .hero-art{position:absolute;inset:0;z-index:0;pointer-events:none;opacity:.9}
        .art-circle{position:absolute;left:8%;top:50%;display:grid;place-items:center;width:82px;height:82px;transform:translateY(-50%) rotate(-8deg);border:1px solid #C9D8E3;border-radius:28px 28px 28px 7px;background:rgba(255,255,255,.62);color:var(--blue-deep);font-size:34px;box-shadow:0 8px 20px rgba(73,103,127,.08)}
        .art-spark{position:absolute;display:grid;place-items:center;color:#9BB0C1}
        .spark-one{left:23%;top:20%;font-size:19px}.spark-two{right:19%;top:25%;font-size:25px;color:#9B7A6D}
        .art-line{position:absolute;left:5%;right:5%;bottom:18px;height:1px;background:linear-gradient(90deg,transparent,#C9D8E3 15%,#C9D8E3 85%,transparent)}
        .hero-orbit{position:absolute;z-index:0;border:1px solid rgba(120,146,168,.20);border-radius:50%;pointer-events:none}
        .hero-orbit-one{width:260px;height:260px;right:7%;top:-150px;box-shadow:0 0 0 20px rgba(120,146,168,.035),0 0 0 40px rgba(120,146,168,.025)}
        .hero-orbit-two{width:170px;height:170px;left:27%;bottom:-135px;border-color:rgba(101,72,63,.16)}
        .mini-stat{min-height:100px;padding:18px 20px;border-radius:4px 14px 14px 14px;background:#FFFCF8;box-shadow:0 8px 22px rgba(75,42,36,.045)}
        .mini-stat:nth-child(1){border-top:3px solid #C9A66B}.mini-stat:nth-child(2){border-top:3px solid var(--blue)}.mini-stat:nth-child(3){border-top:3px solid #91A68D}
        .mini-stat-icon{border-radius:50%;background:#EEF3F7}
        .panel{padding:23px 24px;border-radius:5px 16px 16px 16px;background:#FFFCF8;box-shadow:0 9px 25px rgba(75,42,36,.045)}
        .panel-title{font-family:'Playfair Display',Georgia,serif;font-size:19px;font-weight:600;letter-spacing:-.2px}
        .panel-subtitle{font-size:11px;line-height:1.6}
        .table thead th{background:#E8EFF4;color:#49677F;border-bottom:2px solid #C8D9E8}
        .table tbody tr:nth-child(even){background:#FCF8F3}
        .table tbody tr:hover{background:#F0F5F8}
        .footer-note{padding:22px 0 28px;color:#8C7B74;font-size:10px;text-align:center;letter-spacing:.25px}
        @media(max-width:768px){
            .complaint-hero{min-height:245px;grid-template-columns:1fr;padding:32px 18px 54px}
            .hero-copy{grid-column:1}.hero-copy h1{font-size:36px}.hero-total{right:18px;bottom:12px}
            .art-circle{left:5%;top:18%;width:48px;height:48px;border-radius:17px;font-size:21px}
            .spark-one{left:auto;right:9%;top:16%}.spark-two{right:8%;top:auto;bottom:27%}
            .hero-copy p{max-width:420px}.hero-bottomline{font-size:9px}
        }

        /* FINAL NAVIGATION OVERRIDE: keep this page identical to the other admin pages */
        body nav.top-navbar{
            position:sticky!important;top:0!important;z-index:1050!important;
            display:grid!important;grid-template-columns:1fr auto 1fr!important;
            align-items:center!important;gap:24px!important;width:100%!important;
            height:57px!important;min-height:57px!important;padding:7px 4.5%!important;
            margin:0!important;background:#FFFCF8!important;
            border:0!important;border-bottom:1px solid rgba(75,42,36,.20)!important;
            border-radius:0!important;box-shadow:none!important;
        }
        body nav.top-navbar .nav-brand{display:inline-flex!important;align-items:center!important;gap:8px!important;width:fit-content!important;margin:0!important;padding:0!important;background:transparent!important;color:#4B2A24!important;text-decoration:none!important;white-space:nowrap!important}
        body nav.top-navbar .nav-brand span{color:#4B2A24!important;font-family:'Caveat',cursive!important;font-size:31px!important;font-weight:700!important;line-height:1!important}
        body nav.top-navbar .nav-brand i{display:inline-block!important;color:#4B2A24!important;font-size:19px!important}
        body nav.top-navbar .nav-menu{display:flex!important;justify-content:center!important;align-items:center!important;gap:clamp(13px,2vw,27px)!important;white-space:nowrap!important;width:auto!important;padding:0!important;margin:0!important}
        body nav.top-navbar .nav-menu a{position:relative!important;display:inline-flex!important;align-items:center!important;padding:0!important;margin:0!important;border:0!important;border-radius:0!important;background:transparent!important;color:#4B2A24!important;font-family:'Nunito',sans-serif!important;font-size:9px!important;font-weight:900!important;letter-spacing:.65px!important;line-height:1.2!important;text-transform:uppercase!important;text-decoration:none!important;box-shadow:none!important}
        body nav.top-navbar .nav-menu a:hover,body nav.top-navbar .nav-menu a.active{background:transparent!important;color:#49677F!important}
        body nav.top-navbar .nav-menu a.active:after{content:''!important;position:absolute!important;left:0!important;right:0!important;bottom:-8px!important;height:2px!important;background:#7892A8!important}
        body nav.top-navbar .nav-menu a i{display:none!important}
        body nav.top-navbar .nav-actions{display:flex!important;align-items:center!important;justify-content:flex-end!important;gap:9px!important;margin:0!important}
        body nav.top-navbar .nav-icon-btn{position:relative!important;display:inline-flex!important;align-items:center!important;justify-content:center!important;width:31px!important;height:31px!important;min-width:31px!important;max-width:31px!important;padding:0!important;margin:0!important;border:0!important;border-radius:50%!important;background:#E7C9C5!important;color:#4B2A24!important;font-size:14px!important;text-decoration:none!important}
        body nav.top-navbar .nav-icon-btn:hover{background:#C8D9E8!important;color:#4B2A24!important}
        body nav.top-navbar .nav-icon-btn i{display:inline-block!important;font-size:15px!important;line-height:1!important}
        @media(max-width:1100px){body nav.top-navbar{padding-right:3%!important;padding-left:3%!important;gap:12px!important}body nav.top-navbar .nav-menu{gap:13px!important}}
        @media(max-width:850px){body nav.top-navbar{display:flex!important;flex-wrap:wrap!important;justify-content:space-between!important;height:auto!important;min-height:57px!important;padding:11px 18px!important}body nav.top-navbar .nav-menu{order:3!important;width:100%!important;justify-content:center!important;flex-wrap:wrap!important;gap:12px 20px!important;padding:5px 0 3px!important}body nav.top-navbar .nav-actions{margin-left:auto!important}}
        @media(max-width:650px){body nav.top-navbar{padding:11px 14px!important}body nav.top-navbar .nav-brand span{font-size:30px!important}body nav.top-navbar .nav-menu{justify-content:flex-start!important;gap:10px 14px!important}body nav.top-navbar .nav-menu a{font-size:9px!important}body nav.top-navbar .nav-actions{gap:4px!important}}

        /* Center the editorial message and use home-appliance illustrations */
        .complaint-hero{grid-template-columns:1fr!important;}
        .hero-copy{grid-column:1!important;justify-self:center!important;width:min(100%,820px)!important;max-width:820px!important;text-align:center!important;}
        .hero-art{opacity:1!important;}
        .appliance-art{position:absolute;display:block;width:92px;height:112px;color:#7892A8;opacity:.78;filter:drop-shadow(0 7px 10px rgba(75,42,36,.06));}
        .appliance-art svg{display:block;width:100%;height:100%;overflow:visible}
        .appliance-art .fill{fill:#EAF1F6;stroke:#7892A8;stroke-width:2.2;stroke-linejoin:round}
        .appliance-art .line{fill:none;stroke:#4B2A24;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
        .appliance-art .blue-line{fill:none;stroke:#7892A8;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}
        .appliance-washer{left:5.5%;top:27%;width:84px;height:100px;transform:rotate(-5deg)}
        .appliance-fridge{right:7%;top:15%;width:75px;height:112px;transform:rotate(4deg)}
        .appliance-vacuum{left:17%;bottom:4%;width:78px;height:92px;transform:rotate(5deg)}
        .appliance-aircon{right:18%;bottom:5%;width:105px;height:72px;transform:rotate(-3deg)}
        .hero-copy h1{position:relative;z-index:3}
        .hero-copy p,.hero-eyebrow,.hero-bottomline{position:relative;z-index:3}
        @media(max-width:768px){
            .appliance-art{opacity:.35;width:54px;height:70px}
            .appliance-washer{left:3%;top:8%}.appliance-fridge{right:3%;top:8%}
            .appliance-vacuum{left:4%;bottom:3%}.appliance-aircon{right:4%;bottom:4%}
            .hero-copy{width:100%!important}
        }

    

        /* COMPLAINT SEARCH + TABLE: targeted layout rules */
        .main > .complaints-search-panel,
        .main > .complaints-table-panel{
            margin:0 0 20px;
            padding:24px 26px;
            background:#FFFCF8;
            border:1px solid #E5D8CE;
            border-radius:18px;
            box-shadow:0 8px 24px rgba(75,42,36,.045);
        }
        .main > .complaints-search-panel .panel-title,
        .main > .complaints-table-panel .panel-title{
            margin:0 0 5px;
            color:#4B2A24;
            font-size:19px;
        }
        .main > .complaints-search-panel .panel-subtitle,
        .main > .complaints-table-panel .panel-subtitle{
            margin:0;
            color:#806B60;
            font-size:12px;
        }
        .main > .complaints-search-panel form{margin-top:20px;}
        .main > .complaints-search-panel form > .row{
            display:grid!important;
            grid-template-columns:minmax(300px,1.7fr) minmax(210px,.9fr) minmax(170px,.65fr);
            align-items:end;
            gap:16px;
            margin:0!important;
        }
        .main > .complaints-search-panel form > .row > [class*="col-"]{
            width:auto!important;
            max-width:none!important;
            padding:0!important;
            margin:0!important;
        }
        .main > .complaints-search-panel .form-label{
            display:block;
            margin:0 0 8px;
            color:#4B2A24;
            font-size:11px;
            font-weight:800;
        }
        .main > .complaints-search-panel .form-control,
        .main > .complaints-search-panel .form-select{
            width:100%;
            height:44px;
            border:1px solid #DDCEC3;
            border-radius:10px;
            background:#FBF7F2;
            color:#4B2A24;
            font-size:12px;
            box-shadow:none;
        }
        .main > .complaints-search-panel .form-control:focus,
        .main > .complaints-search-panel .form-select:focus{
            border-color:#7896AD;
            box-shadow:0 0 0 3px rgba(120,150,173,.14);
        }
        .main > .complaints-search-panel form .d-flex{display:flex!important;gap:9px;}
        .main > .complaints-search-panel .btn-search,
        .main > .complaints-search-panel .btn-reset{
            height:44px;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            border-radius:10px;
        }
        .main > .complaints-search-panel .btn-search{
            min-width:110px;
            padding:0 18px;
            background:#49677F;
            color:#fff;
            font-size:12px;
            font-weight:800;
            border:0;
        }
        .main > .complaints-search-panel .btn-search:hover{background:#38566E;}
        .main > .complaints-search-panel .btn-reset{
            width:44px;
            min-width:44px;
            border:1px solid #D9C9BE;
            background:#F5EDE6;
            color:#65483F;
        }
        .main > .complaints-table-panel{padding:24px 26px 26px;}
        .main > .complaints-table-panel > .d-flex{margin-bottom:16px!important;}
        .main > .complaints-table-panel .table-responsive{
            width:100%;
            border:1px solid #E4D8CF;
            border-radius:12px;
            overflow-x:auto;
            background:#FFFCF8;
        }
        .main > .complaints-table-panel table{
            width:100%!important;
            min-width:900px;
            margin:0;
            table-layout:fixed;
            border-collapse:separate;
            border-spacing:0;
        }
        .main > .complaints-table-panel table thead th{
            padding:14px 12px;
            background:#E8EFF3;
            color:#49677F;
            border-bottom:1px solid #C9D8E2;
            font-size:10px;
            font-weight:900;
            letter-spacing:.7px;
            text-align:left;
            white-space:normal;
        }
        .main > .complaints-table-panel table thead th:nth-child(1){width:10%;}
        .main > .complaints-table-panel table thead th:nth-child(2){width:17%;}
        .main > .complaints-table-panel table thead th:nth-child(3){width:11%;}
        .main > .complaints-table-panel table thead th:nth-child(4){width:34%;}
        .main > .complaints-table-panel table thead th:nth-child(5){width:12%;}
        .main > .complaints-table-panel table thead th:nth-child(6){width:16%;}
        .main > .complaints-table-panel table tbody td{
            padding:17px 12px;
            vertical-align:middle;
            color:#594238;
            border-bottom:1px solid #F0E7E0;
            font-size:12px;
            line-height:1.55;
            overflow-wrap:anywhere;
        }
        .main > .complaints-table-panel table tbody tr:last-child td{border-bottom:0;}
        .main > .complaints-table-panel table tbody tr:hover td{background:#FBF7F2;}
        .main > .complaints-table-panel .customer-name{font-size:12px;font-weight:800;color:#4B2A24;}
        .main > .complaints-table-panel .customer-email{font-size:10px;color:#8A766A;}
        .main > .complaints-table-panel .complaint-description{font-size:12px;line-height:1.65;}
        .main > .complaints-table-panel table tbody td:last-child form{
            display:flex;
            flex-direction:column;
            gap:8px;
            width:100%;
            max-width:190px;
            margin:0;
        }
        .main > .complaints-table-panel .action-select{width:100%;height:40px;font-size:11px;border-radius:9px;}
        .main > .complaints-table-panel .btn-update{width:100%;height:38px;font-size:11px;border-radius:9px;}
        @media(max-width:900px){
            .main > .complaints-search-panel form > .row{grid-template-columns:1fr 1fr;}
            .main > .complaints-search-panel form > .row > div:first-child{grid-column:1/-1;}
        }
        @media(max-width:600px){
            .main > .complaints-search-panel,
            .main > .complaints-table-panel{padding:18px 15px;}
            .main > .complaints-search-panel form > .row{grid-template-columns:1fr;gap:13px;}
            .main > .complaints-search-panel form > .row > div:first-child{grid-column:auto;}
            .main > .complaints-search-panel form .d-flex{width:100%;}
            .main > .complaints-search-panel .btn-search{flex:1;}
        }



        .resolved-lock{
            display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;
            min-height:72px;padding:10px 12px;border:1px solid #D8C9BE;border-radius:10px;
            background:#F3EAE3;color:#65483F;text-align:center;
        }
        .resolved-lock span{display:inline-flex;align-items:center;gap:6px;font-size:11px;font-weight:900;}
        .resolved-lock span i{font-size:12px;color:#49677F;}
        .resolved-lock small{color:#88756E;font-size:9px;font-weight:700;letter-spacing:.35px;text-transform:uppercase;}

        /* Shared navigation copied from Manage Bookings reference */
        .admin-topbar{
            position:sticky;top:0;z-index:1050;display:grid;
            grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;
            width:100%;min-height:57px;padding:7px 4.5%;margin:0;
            background:var(--paper);border-bottom:1px solid var(--line);
        }
        .admin-brand{display:inline-flex;align-items:center;gap:8px;width:fit-content;color:var(--brown)!important;white-space:nowrap;text-decoration:none}
        .admin-brand span{font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1;color:var(--brown)}
        .admin-brand i{font-size:19px;color:var(--brown)}
        .admin-navlinks{display:flex;justify-content:center;align-items:center;gap:clamp(13px,2vw,27px);white-space:nowrap}
        .admin-navlinks a{position:relative;padding:0;color:var(--brown);font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;text-transform:uppercase;text-decoration:none;transition:color .2s}
        .admin-navlinks a:hover,.admin-navlinks a.active{color:var(--blue-deep)}
        .admin-navlinks a.active:after{content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--rose, #A96F68)}
        .admin-navright{display:flex;align-items:center;justify-content:flex-end;gap:9px}
        .admin-navright a{display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;min-width:31px;border-radius:50%;background:var(--pink);color:var(--brown);font-size:15px;text-decoration:none;transition:.2s}
        .admin-navright a:hover{background:var(--blue-soft);color:var(--brown)}
        @media(max-width:1100px){
            .admin-topbar{grid-template-columns:1fr auto;gap:12px}
            .admin-navlinks{grid-column:1/-1;grid-row:2;flex-wrap:wrap;padding:5px 0 3px}
            .admin-navright{grid-column:2;grid-row:1}
        }
        @media(max-width:700px){
            .admin-topbar{padding:9px 16px}
            .admin-brand span{font-size:29px}
            .admin-navlinks{justify-content:flex-start;overflow-x:auto;flex-wrap:nowrap;width:100%;gap:17px;padding:7px 0}
            .admin-navlinks a{font-size:8px}
            .admin-navright{gap:5px}
        }


        /* STATUS SUMMARY CARDS: consistent EaseHome brown palette */
        .main .mini-stat{
            border-top:3px solid #65483F !important;
            border-left:1px solid #E4D8CF !important;
            background:#FFFCF8 !important;
        }
        .main .mini-stat:after{
            background:#65483F !important;
        }
        .main .mini-stat:nth-child(1),
        .main .mini-stat:nth-child(2),
        .main .mini-stat:nth-child(3){
            border-top-color:#65483F !important;
        }
        .main .mini-stat:nth-child(1):after,
        .main .mini-stat:nth-child(2):after,
        .main .mini-stat:nth-child(3):after{
            background:#65483F !important;
        }
        .main .mini-stat-icon,
        .main .mini-stat:nth-child(1) .mini-stat-icon,
        .main .mini-stat:nth-child(2) .mini-stat-icon,
        .main .mini-stat:nth-child(3) .mini-stat-icon{
            background:#F1E6E0 !important;
            color:#4B2A24 !important;
            border:1px solid #E2CFC5 !important;
        }
        .main .mini-stat-label{
            color:#80645B !important;
        }
        .main .mini-stat-number{
            color:#4B2A24 !important;
        }



        /* FINAL COLOUR POLISH: preserve the existing complaints layout */
        .complaint-hero{
            background:
                radial-gradient(circle at 9% 18%, rgba(231,201,197,.52), transparent 25%),
                radial-gradient(circle at 91% 12%, rgba(200,217,232,.62), transparent 29%),
                linear-gradient(112deg,#FFFCF8 0%,#F8F0EA 52%,#EDF3F6 100%) !important;
            border-color:#DCCBC1 !important;
            box-shadow:0 12px 30px rgba(75,42,36,.075), inset 0 3px 0 #E7C9C5 !important;
        }
        .complaint-hero .hero-orbit-one{
            border-color:rgba(73,103,127,.25) !important;
            box-shadow:0 0 0 20px rgba(120,146,168,.07),0 0 0 40px rgba(120,146,168,.045) !important;
        }
        .complaint-hero .hero-orbit-two{
            border-color:rgba(169,111,104,.24) !important;
        }
        .complaint-hero .hero-eyebrow{color:#49677F !important;}
        .complaint-hero .hero-eyebrow span{background:#C58F87 !important;}
        .complaint-hero .hero-copy h1 em{color:#7892A8 !important;}
        .complaint-hero .hero-bottomline{
            border-color:#E4C9C2 !important;
            background:rgba(255,252,248,.82) !important;
            color:#65483F !important;
            box-shadow:0 4px 12px rgba(75,42,36,.045);
        }
        .complaint-hero .hero-bottomline i{color:#B77C74 !important;}
        .appliance-art .fill{fill:#F5E8E4 !important;stroke:#7892A8 !important;}
        .appliance-art .line{stroke:#65483F !important;}
        .appliance-art .blue-line{stroke:#6687A0 !important;}
        .appliance-fridge .fill,.appliance-aircon .fill{fill:#EAF1F6 !important;}
        .appliance-vacuum .fill{fill:#F1E6D9 !important;}
        .appliance-art{filter:drop-shadow(0 8px 12px rgba(73,103,127,.12)) !important;}

        .main > .row.mb-4 .mini-stat{
            background:linear-gradient(135deg,#FFFCF8 0%,#F8F1EB 100%) !important;
            border:1px solid #E4D5CB !important;
            border-top:3px solid #65483F !important;
            box-shadow:0 7px 18px rgba(75,42,36,.065) !important;
        }
        .main > .row.mb-4 .mini-stat:nth-child(2){
            background:linear-gradient(135deg,#FFFCF8 0%,#EEF3F7 100%) !important;
            border-top-color:#7892A8 !important;
        }
        .main > .row.mb-4 .mini-stat:nth-child(3){
            background:linear-gradient(135deg,#FFFCF8 0%,#EDF2E9 100%) !important;
            border-top-color:#879B80 !important;
        }
        .main > .row.mb-4 .mini-stat-icon{
            background:#F1E3DE !important;color:#65483F !important;border:1px solid #E5CEC5 !important;
        }
        .main > .row.mb-4 .mini-stat:nth-child(2) .mini-stat-icon{
            background:#E4EDF3 !important;color:#49677F !important;border-color:#CADBE6 !important;
        }
        .main > .row.mb-4 .mini-stat:nth-child(3) .mini-stat-icon{
            background:#E5EDE1 !important;color:#526B50 !important;border-color:#D0DDCA !important;
        }
        .complaints-search-panel{
            border-top:3px solid #7892A8 !important;
            background:linear-gradient(135deg,#FFFCF8 0%,#F9F6F2 100%) !important;
        }
        .complaints-table-panel{
            border-top:3px solid #C58F87 !important;
            background:linear-gradient(135deg,#FFFCF8 0%,#FBF7F3 100%) !important;
        }
        .complaints-search-panel .panel-title:before{
            content:"";display:inline-block;width:7px;height:7px;margin:0 9px 2px 0;
            border-radius:50%;background:#7892A8;
        }
        .complaints-table-panel .panel-title:before{
            content:"";display:inline-block;width:7px;height:7px;margin:0 9px 2px 0;
            border-radius:50%;background:#C58F87;
        }
        .complaints-table-panel .table thead th{
            background:linear-gradient(100deg,#E9EFF3,#F3E7E3) !important;
            color:#49677F !important;border-bottom:2px solid #C58F87 !important;
        }
        .complaints-table-panel .table tbody tr:nth-child(even){background:#FAF5F0 !important;}
        .complaints-table-panel .table tbody tr:hover{background:#EDF3F6 !important;}
        .complaints-table-panel .table-responsive{border-color:#E1D2C8 !important;}
        .complaints-table-panel .custom-badge{box-shadow:inset 0 0 0 1px rgba(75,42,36,.07);}
        .footer-note{background:linear-gradient(90deg,transparent,#F1E7E1 50%,transparent);}

        @media(max-width:768px){
            .complaint-hero{background:
                radial-gradient(circle at 10% 10%,rgba(231,201,197,.4),transparent 30%),
                radial-gradient(circle at 90% 15%,rgba(200,217,232,.48),transparent 32%),
                #FFFCF8 !important;}
        }



        /* Stronger status colours for the three complaint summary cards */
        .main > .row.mb-4 > div:nth-child(1) .mini-stat{
            background:linear-gradient(135deg,#A95F55 0%,#87463F 100%) !important;
            border:1px solid #A95F55 !important;
            border-top:0 !important;
            box-shadow:0 9px 20px rgba(135,70,63,.18) !important;
        }
        .main > .row.mb-4 > div:nth-child(2) .mini-stat{
            background:linear-gradient(135deg,#587D99 0%,#385A75 100%) !important;
            border:1px solid #587D99 !important;
            border-top:0 !important;
            box-shadow:0 9px 20px rgba(56,90,117,.18) !important;
        }
        .main > .row.mb-4 > div:nth-child(3) .mini-stat{
            background:linear-gradient(135deg,#789174 0%,#526D50 100%) !important;
            border:1px solid #789174 !important;
            border-top:0 !important;
            box-shadow:0 9px 20px rgba(82,109,80,.18) !important;
        }
        .main > .row.mb-4 > div:nth-child(1) .mini-stat:after,
        .main > .row.mb-4 > div:nth-child(2) .mini-stat:after,
        .main > .row.mb-4 > div:nth-child(3) .mini-stat:after{display:none !important;}
        .main > .row.mb-4 .mini-stat-label,
        .main > .row.mb-4 .mini-stat-number{color:#FFFCF8 !important;}
        .main > .row.mb-4 .mini-stat-label{opacity:.94 !important;letter-spacing:.85px !important;}
        .main > .row.mb-4 .mini-stat-number{font-size:29px !important;}
        .main > .row.mb-4 .mini-stat-icon{
            background:rgba(255,252,248,.16) !important;
            color:#FFFCF8 !important;
            border:1px solid rgba(255,252,248,.28) !important;
        }
        .main > .row.mb-4 .mini-stat:hover{transform:translateY(-3px);filter:saturate(1.08);}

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




        /* FINAL COMPLAINTS PAGE REDESIGN: bold, warm colour with a clearer hierarchy */
        body{
            background:
                radial-gradient(ellipse at 4% 18%,rgba(190,112,103,.20),transparent 28%),
                radial-gradient(ellipse at 96% 42%,rgba(83,125,153,.19),transparent 30%),
                linear-gradient(135deg,#F4EAE3 0%,#F3F0EB 52%,#E9EFF2 100%) !important;
        }
        .main{padding-top:26px !important;}
        .complaint-hero{
            min-height:190px !important; margin:10px 0 22px !important; padding:30px 32px !important;
            border:1px solid rgba(255,255,255,.5) !important; border-radius:20px 6px 20px 6px !important;
            background:linear-gradient(112deg,#8F3F56 0%,#6D3D55 48%,#355D7B 100%) !important;
            box-shadow:0 14px 30px rgba(76,43,57,.19),inset 0 3px 0 rgba(255,255,255,.22) !important;
        }
        .complaint-hero:before{content:"";position:absolute;inset:0;z-index:0;pointer-events:none;
            background:radial-gradient(circle at 15% 110%,rgba(255,214,194,.19),transparent 30%),
                       radial-gradient(circle at 88% 0%,rgba(191,218,238,.20),transparent 30%);}
        .complaint-hero .hero-eyebrow{color:#F6DAD5 !important;letter-spacing:2.1px !important;}
        .complaint-hero .hero-eyebrow span{background:#F2B7AC !important;}
        .complaint-hero .hero-copy h1{color:#FFFCF8 !important;font-size:clamp(32px,3.6vw,45px) !important;}
        .complaint-hero .hero-copy h1 em{color:#F4C7B9 !important;}
        .complaint-hero .hero-copy p{color:#F6E9E7 !important;max-width:600px !important;}
        .complaint-hero .hero-bottomline{border-color:rgba(255,255,255,.28) !important;background:rgba(255,255,255,.13) !important;color:#FFFCF8 !important;backdrop-filter:blur(5px);}
        .complaint-hero .hero-bottomline i{color:#FFD3C5 !important;}
        .complaint-hero .hero-orbit-one,.complaint-hero .hero-orbit-two{border-color:rgba(255,255,255,.25) !important;}
        .appliance-art{opacity:.48 !important;filter:drop-shadow(0 8px 12px rgba(20,35,50,.15)) !important;}
        .appliance-art .fill,.appliance-fridge .fill,.appliance-aircon .fill,.appliance-vacuum .fill{fill:#F6E7E2 !important;stroke:#D5E5EF !important;}
        .appliance-art .line{stroke:#6D3D55 !important;} .appliance-art .blue-line{stroke:#527B98 !important;}
        .main > .row.mb-4{margin-bottom:22px !important;}
        .main > .row.mb-4 .mini-stat{min-height:94px !important;border:0 !important;border-radius:13px 5px 13px 5px !important;}
        .main > .row.mb-4 > div:nth-child(1) .mini-stat{background:linear-gradient(120deg,#A84E55,#873D4A) !important;}
        .main > .row.mb-4 > div:nth-child(2) .mini-stat{background:linear-gradient(120deg,#527D9B,#355D7B) !important;}
        .main > .row.mb-4 > div:nth-child(3) .mini-stat{background:linear-gradient(120deg,#718D6A,#4D6C53) !important;}
        .main > .row.mb-4 .mini-stat-number{font-family:'Playfair Display',Georgia,serif !important;font-size:30px !important;}
        .complaints-search-panel,.complaints-table-panel{border:1px solid #E1D0C7 !important;border-radius:15px 5px 15px 5px !important;box-shadow:0 9px 24px rgba(75,42,36,.075) !important;}
        .complaints-search-panel{border-top:4px solid #527D9B !important;background:linear-gradient(125deg,#FFFCF8,#F0F5F7) !important;}
        .complaints-table-panel{border-top:4px solid #A84E55 !important;background:linear-gradient(125deg,#FFFCF8,#F9F1ED) !important;}
        .complaints-search-panel .panel-title,.complaints-table-panel .panel-title{font-family:'Playfair Display',Georgia,serif !important;font-size:20px !important;}
        .complaints-table-panel .table thead th{background:linear-gradient(100deg,#E7EEF3,#F3E3E0) !important;color:#3F627C !important;border-bottom:2px solid #B87578 !important;}
        .complaints-table-panel .table tbody tr:nth-child(even){background:#F8F2ED !important;}
        .complaints-table-panel .table tbody tr:hover td{background:#EAF1F5 !important;}
        .complaints-table-panel .table tbody td{font-size:12px !important;}
        .complaints-table-panel .btn-update{background:linear-gradient(110deg,#8F3F56,#6D3D55) !important;}
        .complaints-table-panel .btn-update:hover{background:#355D7B !important;}
        .footer-note{background:linear-gradient(90deg,transparent,rgba(184,117,120,.10),transparent) !important;}
        @media(max-width:768px){.complaint-hero{min-height:175px !important;padding:25px 18px 48px !important;}}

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




<!-- ADMIN NAVIGATION -->



<header class="admin-topbar">
    <a class="admin-brand" href="dashboard.php">
        <i class="bi bi-house-heart-fill"></i><span>EaseHome</span>
    </a>
    <nav class="admin-navlinks" aria-label="Administrator navigation">
        <a href="dashboard.php" class="<?php echo $current_page === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a>
        <a href="manage_users.php" class="<?php echo $current_page === 'manage_users.php' ? 'active' : ''; ?>">Users</a>
        <a href="manage_providers.php" class="<?php echo $current_page === 'manage_providers.php' ? 'active' : ''; ?>">Providers</a>
        <a href="manage_categories.php" class="<?php echo $current_page === 'manage_categories.php' ? 'active' : ''; ?>">Categories</a>
        <a href="manage_bookings.php" class="<?php echo $current_page === 'manage_bookings.php' ? 'active' : ''; ?>">Bookings</a>
        <a href="manage_complaints.php" class="<?php echo $current_page === 'manage_complaints.php' ? 'active' : ''; ?>">Complaints</a>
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



    <!-- EDITORIAL COMPLAINT HERO -->
    <section class="complaint-hero">
        <div class="hero-orbit hero-orbit-one"></div>
        <div class="hero-orbit hero-orbit-two"></div>
        <div class="hero-art" aria-hidden="true">
            <span class="appliance-art appliance-washer">
                <svg viewBox="0 0 100 120" role="img" aria-label="Washing machine illustration">
                    <rect class="fill" x="13" y="7" width="74" height="104" rx="10"/>
                    <path class="line" d="M14 30h72"/><circle class="blue-line" cx="28" cy="19" r="3"/><circle class="blue-line" cx="40" cy="19" r="3"/>
                    <circle class="fill" cx="50" cy="69" r="27"/><circle class="blue-line" cx="50" cy="69" r="20"/>
                    <path class="line" d="M37 69c5-10 17-13 26-5M40 82c8 5 17 3 22-4"/>
                </svg>
            </span>
            <span class="appliance-art appliance-fridge">
                <svg viewBox="0 0 90 130" role="img" aria-label="Refrigerator illustration">
                    <rect class="fill" x="13" y="5" width="64" height="119" rx="8"/>
                    <path class="blue-line" d="M14 53h62"/><path class="line" d="M65 23v18M65 65v23"/>
                    <path class="line" d="M25 15h27M25 63h25"/>
                    <circle cx="28" cy="103" r="3" fill="#C9A66B"/>
                </svg>
            </span>
            <span class="appliance-art appliance-vacuum">
                <svg viewBox="0 0 100 120" role="img" aria-label="Vacuum cleaner illustration">
                    <path class="blue-line" d="M48 14l-8 52"/><path class="line" d="M45 13l15 3M39 65l-17 28"/>
                    <path class="fill" d="M20 76c-8 0-13 7-13 15v8h43v-8c0-8-6-15-14-15z"/>
                    <path class="fill" d="M28 77l9-18 20 7-5 21z"/>
                    <path class="line" d="M12 100h45M67 27c13 4 19 14 16 26"/>
                    <circle class="fill" cx="19" cy="103" r="5"/><circle class="fill" cx="48" cy="103" r="5"/>
                </svg>
            </span>
            <span class="appliance-art appliance-aircon">
                <svg viewBox="0 0 130 90" role="img" aria-label="Air conditioner illustration">
                    <path class="fill" d="M12 12h106v43H12z" rx="9"/>
                    <path class="line" d="M24 25h81M24 34h81M27 45c18 7 57 7 76 0"/>
                    <path class="blue-line" d="M37 61c-4 7-4 13 0 19M65 61c-4 7-4 13 0 19M93 61c-4 7-4 13 0 19"/>
                    <circle cx="104" cy="20" r="3" fill="#C9A66B"/>
                </svg>
            </span>
            <span class="art-line"></span>
        </div>
        <div class="hero-copy">
            <div class="hero-eyebrow"><span></span> ADMINISTRATION / CUSTOMER CARE <span></span></div>
            <h1>Every concern <em>matters.</em></h1>
            <p>Listen closely, respond thoughtfully, and help make every home service experience better.</p>
            <div class="hero-bottomline"><i class="bi bi-heart-fill"></i> Here to make things right, one request at a time</div>
        </div>
       
    </section>

    <!-- UPDATE MESSAGE -->



    <?php if ($message !== ""): ?>



        <div class="alert alert-<?php echo e($message_type); ?> alert-dismissible fade show"

             role="alert">



            <?php echo e($message); ?>



            <button type="button"

                    class="btn-close"

                    data-bs-dismiss="alert"

                    aria-label="Close">

            </button>



        </div>



    <?php endif; ?>



    <!-- COMPLAINT STATUS SUMMARY -->



    <div class="row g-3 mb-4">



        <div class="col-6 col-lg-4">



            <div class="mini-stat">



                <div class="mini-stat-icon">

                    <i class="bi bi-clock-history"></i>

                </div>



                <div>

                    <div class="mini-stat-label">Pending</div>



                    <div class="mini-stat-number">

                        <?php echo number_format($complaint_counts["pending"]); ?>

                    </div>

                </div>



            </div>



        </div>



        <div class="col-6 col-lg-4">



            <div class="mini-stat">



                <div class="mini-stat-icon">

                    <i class="bi bi-hourglass-split"></i>

                </div>



                <div>

                    <div class="mini-stat-label">In Progress</div>



                    <div class="mini-stat-number">

                        <?php echo number_format($complaint_counts["in_progress"]); ?>

                    </div>

                </div>



            </div>



        </div>



        <div class="col-6 col-lg-4">



            <div class="mini-stat">



                <div class="mini-stat-icon">

                    <i class="bi bi-check-circle"></i>

                </div>



                <div>

                    <div class="mini-stat-label">Resolved</div>



                    <div class="mini-stat-number">

                        <?php echo number_format($complaint_counts["resolved"]); ?>

                    </div>

                </div>



            </div>



        </div>



    </div>



    <!-- SEARCH AND FILTER -->



    <section class="panel complaints-search-panel">



        <h2 class="panel-title">

            Search and Filter Complaints

        </h2>



        <p class="panel-subtitle">

            Find complaints by complaint ID, booking ID, customer name or email.

        </p>



        <form method="GET" action="manage_complaints.php">



            <div class="row g-3 align-items-end">



                <div class="col-md-6">



                    <label class="form-label">

                        Search Complaints

                    </label>



                    <input

                        type="text"

                        name="search"

                        class="form-control"

                        placeholder="Complaint ID, booking ID or customer..."

                        value="<?php echo e($search); ?>"

                    >



                </div>



                <div class="col-md-3">



                    <label class="form-label">

                        Complaint Status

                    </label>



                    <select name="status" class="form-select">



                        <option value="all"

                            <?php echo $status_filter === "all" ? "selected" : ""; ?>>

                            All Statuses

                        </option>



                        <option value="pending"

                            <?php echo $status_filter === "pending" ? "selected" : ""; ?>>

                            Pending

                        </option>



                        <option value="in_progress"

                            <?php echo $status_filter === "in_progress" ? "selected" : ""; ?>>

                            In Progress

                        </option>



                        <option value="resolved"

                            <?php echo $status_filter === "resolved" ? "selected" : ""; ?>>

                            Resolved

                        </option>



                    </select>



                </div>



                <div class="col-md-3">



                    <div class="d-flex gap-2">



                        <button type="submit"

                                class="btn-search flex-grow-1">



                            <i class="bi bi-search"></i>

                            Search



                        </button>



                        <a href="manage_complaints.php"

                           class="btn-reset"

                           title="Reset filters">



                            <i class="bi bi-arrow-counterclockwise"></i>



                        </a>



                    </div>



                </div>



            </div>



        </form>



    </section>



    <!-- COMPLAINT TABLE -->



    <section class="panel complaints-table-panel">



        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">



            <div>



                <h2 class="panel-title">

                    Customer Complaints

                </h2>



                <p class="panel-subtitle mb-0">

                    Review complaint details and update their resolution status.

                </p>



            </div>



            <span class="custom-badge badge-pending">

                <?php echo number_format($total_complaints); ?> Complaints

            </span>



        </div>



        <div class="table-responsive">



            <table class="table table-hover align-middle">



                <thead>



                    <tr>

                        <th>COMPLAINT ID</th>

                        <th>CUSTOMER</th>

                        <th>BOOKING ID</th>

                        <th>DESCRIPTION</th>

                        <th>STATUS</th>

                        <th>UPDATE STATUS</th>

                    </tr>



                </thead>



                <tbody>



                <?php if ($total_complaints > 0): ?>



                    <?php while ($complaint = $complaints->fetch_assoc()): ?>



                        <tr>



                            <!-- Complaint ID -->



                            <td class="complaint-id">

                                #<?php echo (int)$complaint["complaint_id"]; ?>

                            </td>



                            <!-- Customer -->



                            <td>



                                <div class="customer-name">

                                    <?php echo e($complaint["customer_name"]); ?>

                                </div>



                                <div class="customer-email">

                                    <?php echo e($complaint["customer_email"]); ?>

                                </div>



                            </td>



                            <!-- Booking ID -->



                            <td class="complaint-id">

                                #<?php echo (int)$complaint["booking_id"]; ?>

                            </td>



                            <!-- Description -->



                            <td class="complaint-description">

                                <?php echo nl2br(e($complaint["description"])); ?>

                            </td>



                            <!-- Current Status -->



                            <td>



                                <?php if ($complaint["status"] === "pending"): ?>



                                    <span class="custom-badge badge-pending">

                                        <i class="bi bi-clock"></i>

                                        Pending

                                    </span>



                                <?php elseif ($complaint["status"] === "in_progress"): ?>



                                    <span class="custom-badge badge-progress">

                                        <i class="bi bi-hourglass-split"></i>

                                        In Progress

                                    </span>



                                <?php elseif ($complaint["status"] === "resolved"): ?>



                                    <span class="custom-badge badge-resolved">

                                        <i class="bi bi-check-circle"></i>

                                        Resolved

                                    </span>



                                <?php else: ?>



                                    <span class="custom-badge badge-unknown">

                                        <?php echo e(ucfirst($complaint["status"])); ?>

                                    </span>



                                <?php endif; ?>



                            </td>



                            <!-- Update Status -->



                            <td style="min-width:170px;">



                                <?php if ($complaint["status"] === "resolved"): ?>

                                    <div class="resolved-lock" title="Resolved complaints cannot be changed">
                                        <span><i class="bi bi-lock-fill"></i> Resolved</span>
                                        <small>Final status</small>
                                    </div>

                                <?php else: ?>

                                <form method="POST"

                                      action="manage_complaints.php?<?php echo e(http_build_query([

                                          "search" => $search,

                                          "status" => $status_filter

                                      ])); ?>"

                                      onsubmit="return confirm('Are you sure you want to update this complaint status?');">



                                    <input

                                        type="hidden"

                                        name="csrf_token"

                                        value="<?php echo e($_SESSION["csrf_token"]); ?>"

                                    >



                                    <input

                                        type="hidden"

                                        name="complaint_id"

                                        value="<?php echo (int)$complaint["complaint_id"]; ?>"

                                    >



                                    <select

                                        name="status"

                                        class="action-select"

                                        required

                                    >



                                        <option value="pending"

                                            <?php echo $complaint["status"] === "pending" ? "selected" : ""; ?>>

                                            Pending

                                        </option>



                                        <option value="in_progress"

                                            <?php echo $complaint["status"] === "in_progress" ? "selected" : ""; ?>>

                                            In Progress

                                        </option>



                                        <option value="resolved"

                                            <?php echo $complaint["status"] === "resolved" ? "selected" : ""; ?>>

                                            Resolved

                                        </option>



                                    </select>



                                    <button type="submit" class="btn-update">



                                        <i class="bi bi-save"></i>

                                        Update



                                    </button>



                                </form>

                                <?php endif; ?>



                            </td>



                        </tr>



                    <?php endwhile; ?>



                <?php else: ?>



                    <tr>



                        <td colspan="6" class="empty-state">



                            <i class="bi bi-inbox"></i>



                            <strong>No complaints found</strong>



                            Try changing your search keyword or complaint status filter.



                        </td>



                    </tr>



                <?php endif; ?>



                </tbody>



            </table>



        </div>

    </section>

    <div class="footer-note">

        EaseHome Administrator Panel · Home maintenance, made easier.

    </div>

</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>

</html>

<?php

$complaints->free();

$stmt->close();

$conn->close();

?>
