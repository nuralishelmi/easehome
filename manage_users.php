

<?php

if (session_status() === PHP_SESSION_NONE) {

    session_start();

}



require_once "../config/database.php";
require_once "../includes/notification_helper.php";



// ADMIN ACCESS CHECK

if (

    !isset($_SESSION["user_id"]) ||

    !isset($_SESSION["role"]) ||

    $_SESSION["role"] !== "admin"

) {

    header("Location: ../login.php");

    exit();

}



$current_page = basename($_SERVER["PHP_SELF"]);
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



// SEARCH AND ROLE FILTER

$search = trim($_GET["search"] ?? "");

$role_filter = $_GET["role"] ?? "all";



$allowed_roles = ["all", "customer", "provider", "admin"];



if (!in_array($role_filter, $allowed_roles, true)) {

    $role_filter = "all";

}



// FETCH USERS

$sql = "

    SELECT

        u.user_id,

        u.full_name,

        u.email,

        u.phone_number,

        u.role,

        u.created_at,

        p.verification_status

    FROM user u

    LEFT JOIN provider p

        ON u.user_id = p.user_id

    WHERE (

        u.full_name LIKE ?

        OR u.email LIKE ?

        OR u.phone_number LIKE ?

    )

";



$params = [];

$types = "";



$search_value = "%" . $search . "%";



$params[] = $search_value;

$params[] = $search_value;

$params[] = $search_value;



$types .= "sss";



if ($role_filter !== "all") {

    $sql .= " AND u.role = ?";

    $params[] = $role_filter;

    $types .= "s";

}



$sql .= " ORDER BY u.created_at DESC";



$stmt = $conn->prepare($sql);



if (!$stmt) {

    error_log("Manage users query failed: " . $conn->error);

    die("Unable to load user records.");

}



$stmt->bind_param($types, ...$params);

$stmt->execute();



$users = $stmt->get_result();

$total_displayed = $users->num_rows;

// Build a role breakdown from the same filtered result set.
$role_counts = [
    "customer" => 0,
    "provider" => 0,
    "admin" => 0
];

while ($count_row = $users->fetch_assoc()) {
    $count_role = strtolower((string)($count_row["role"] ?? ""));
    if (array_key_exists($count_role, $role_counts)) {
        $role_counts[$count_role]++;
    }
}

// Rewind so the original table can display every matching account.
$users->data_seek(0);



// ESCAPE OUTPUT

function e($value) {

    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");

}

?>



<!DOCTYPE html>

<html lang="en">



<head>



    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">



    <title>Manage Users | EaseHome</title>



    <!-- BOOTSTRAP -->

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"

          rel="stylesheet">



    <!-- BOOTSTRAP ICONS -->

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"

          rel="stylesheet">



    <!-- GOOGLE FONTS -->

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap"

          rel="stylesheet">



    <style>

        :root {

            --brown: #4B2A24;

            --brown-soft: #65483F;

            --brown-muted: #88756E;

            --blue: #7892A8;

            --blue-deep: #49677F;

            --blue-soft: #DCE7EF;

            --blue-pale: #EEF3F7;

            --cream: #F4EEE7;

            --paper: #FFFCF8;

            --line: #E3D5CC;

            --pink: #E7C9C5;

            --green: #DCE7D8;

            --gold: #F0E3C9;

        }



        * { box-sizing: border-box; }

        body {

            margin: 0;

            min-height: 100vh;

            background: var(--cream);

            color: var(--brown-soft);

            font-family: 'Nunito', sans-serif;

        }

        a { text-decoration: none; }



        /* ADMIN NAVIGATION */

.admin-topbar {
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
    background: #FFFCF8;
    border-bottom: 1px solid var(--line);
}

.admin-brand {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    width: fit-content;
    margin: 0;
    padding: 0;
    color: var(--brown) !important;
    white-space: nowrap;
    text-decoration: none;
}

.admin-brand span {
    color: var(--brown);
    font-family: 'Caveat', cursive;
    font-size: 31px;
    font-weight: 700;
    line-height: 1;
}

.admin-brand i {
    color: var(--brown);
    font-size: 19px;
}

.admin-navlinks {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: clamp(13px, 2vw, 27px);
    white-space: nowrap;
}

.admin-navlinks a {
    position: relative;
    padding: 0;
    color: var(--brown);
    font-family: 'Nunito', sans-serif;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .65px;
    line-height: 1.2;
    text-transform: uppercase;
    text-decoration: none;
    transition: color .2s;
}

.admin-navlinks a:hover,
.admin-navlinks a.active {
    color: var(--blue);
}

.admin-navlinks a.active:after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    bottom: -8px;
    height: 2px;
    background: #A96F68;
}

.admin-navright {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 9px;
}

.admin-navright a {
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
    background: #E7C9C5;
    color: var(--brown);
    font-size: 14px;
    text-decoration: none;
    transition: .2s;
}

.admin-navright a:hover {
    background: var(--blue-soft);
    color: var(--brown);
}

.admin-navright a i {
    font-size: 15px;
}

/* Page shell */

        .main {

            width: min(1440px, 100%);

            margin: 0 auto;

            padding: 34px clamp(16px, 3.5vw, 48px) 0;

        }

        /* Page introduction, matched to the redesigned Manage Providers page */

        .page-heading {

            display:flex;

            align-items:flex-end;

            justify-content:space-between;

            gap:20px;

            margin:10px 0 25px;

        }

        .heading-kicker {

            display:flex;

            align-items:center;

            gap:8px;

            margin-bottom:8px;

            color:var(--blue-deep);

            font-size:10px;

            font-weight:900;

            letter-spacing:1.7px;

            text-transform:uppercase;

        }

        .heading-kicker:before {

            content:"";

            width:24px;

            height:2px;

            background:var(--blue);

        }

        .page-heading h1 {

            margin:0;

            color:var(--brown);

            font-family:'Playfair Display',Georgia,serif;

            font-size:clamp(26px,3vw,36px);

            font-weight:600;

            letter-spacing:-.5px;

        }

        .page-heading h1 i {

            margin-right:8px;

            color:var(--blue);

            font-size:.82em;

            vertical-align:2px;

        }

        .page-heading p {

            margin:8px 0 0;

            color:var(--brown-muted);

            font-size:13px;

        }

        .heading-note {

            display:inline-flex;

            align-items:center;

            gap:10px;

            padding:10px 14px;

            border:1px solid var(--line);

            border-radius:999px;

            background:var(--paper);

            color:var(--brown-soft);

            font-size:11px;

            font-weight:800;

            white-space:nowrap;

        }

        .heading-note i {

            color:var(--blue);

            font-size:15px;

        }



        /* Main composition: left overview, right search controls */

        /* Refined brown user-account overview */
        .overview-grid {
            display: grid;
            grid-template-columns: minmax(280px, .78fr) minmax(420px, 1.22fr);
            gap: 17px;
            margin-bottom: 18px;
            align-items: stretch;
        }

        .summary-card {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-self: stretch;
            min-width: 0;
            min-height: 0;
            overflow: hidden;
            padding: 17px 18px;
            border: 1px solid rgba(255,255,255,.16);
            border-left: 5px solid #7892A8;
            border-radius: 14px;
            background: linear-gradient(145deg, #4B2A24 0%, #56342C 58%, #43251F 100%);
            color: #FFFCF8;
            box-shadow: 0 7px 19px rgba(75,42,36,.14);
        }

        .summary-top {
            position: relative;
            z-index: 1;
            display: flex;
            align-items: center;
            gap: 13px;
            padding-bottom: 13px;
            border-bottom: 1px solid rgba(255,255,255,.22);
        }

        .summary-icon {
            display: grid;
            flex: 0 0 48px;
            place-items: center;
            width: 48px;
            height: 48px;
            border: 1px solid rgba(255,255,255,.25);
            border-radius: 13px;
            background: rgba(255,255,255,.10);
            color: #DCE7EF;
            font-size: 21px;
        }

        .summary-copy {
            display: flex;
            flex: 1;
            min-width: 0;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .summary-text { min-width: 0; }

        .summary-card h3 {
            margin: 0 0 4px;
            color: #F7EDE6;
            font-size: 11px;
            font-weight: 900;
            letter-spacing: .65px;
            text-transform: uppercase;
        }

        .summary-number {
            display: grid;
            flex: 0 0 52px;
            place-items: center;
            width: 52px;
            height: 52px;
            border: 1px solid #7892A8;
            border-radius: 13px;
            background: rgba(120,146,168,.13);
            color: #FFFCF8;
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 31px;
            font-weight: 700;
            line-height: 1;
        }

        .summary-note {
            margin: 0;
            color: #DCCBC2;
            font-size: 10px;
            line-height: 1.4;
        }

        .role-breakdown {
            position: relative;
            z-index: 1;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 9px;
            padding-top: 13px;
        }

        .role-stat {
            position: relative;
            display: flex;
            min-width: 0;
            min-height: 126px;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
            padding: 12px 11px 11px;
            border: 1px solid rgba(255,255,255,.22);
            border-radius: 12px;
            background: linear-gradient(145deg, rgba(133,103,92,.78), rgba(101,72,63,.94));
        }

        .role-stat:after {
            content: "";
            position: absolute;
            width: 105px;
            height: 65px;
            right: -42px;
            bottom: -43px;
            border: 1px solid rgba(220,231,239,.18);
            border-radius: 50%;
            box-shadow: 0 0 0 10px rgba(220,231,239,.035);
            pointer-events: none;
        }

        .role-stat-top {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
        }

        .role-stat-icon {
            display: grid;
            flex: 0 0 31px;
            place-items: center;
            width: 31px;
            height: 31px;
            border-right: 2px solid #91AEC2;
            padding-right: 8px;
            color: #F8F1EB;
            font-size: 19px;
        }

        .role-stat-label {
            display: block;
            color: #F5EAE3;
            font-size: 9px;
            font-weight: 900;
            letter-spacing: .5px;
            text-transform: uppercase;
        }

        .role-stat-value {
            position: relative;
            z-index: 1;
            display: block;
            margin: 7px 0 0 39px;
            color: #FFFCF8;
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 34px;
            font-weight: 700;
            line-height: 1;
        }

        .filter-panel, .users-panel {

            padding: 21px;

            border: 1px solid var(--line);

            border-radius: 13px;

            background: var(--paper);

            box-shadow: 0 5px 18px rgba(75,42,36,.045);

        }

        .panel-heading {

            display: flex;

            align-items: flex-start;

            justify-content: space-between;

            gap: 12px;

            margin-bottom: 15px;

        }

        .panel-title {

            margin: 0 0 4px;

            color: var(--brown);

            font-size: 16px;

            font-weight: 900;

        }

        .panel-subtitle { margin: 0; color: var(--brown-muted); font-size: 11px; }

        .filter-panel .form-label {

            margin-bottom: 6px;

            color: var(--brown-soft);

            font-size: 11px;

            font-weight: 900;

        }

        .form-control, .form-select {

            min-height: 41px;

            padding: 9px 11px;

            border: 1px solid #D9E2E9;

            border-radius: 8px;

            background: #F7FAFC;

            color: var(--brown);

            font-family: 'Nunito', sans-serif;

            font-size: 12px;

        }

        .form-control:focus, .form-select:focus {

            border-color: var(--blue);

            background: white;

            box-shadow: 0 0 0 3px rgba(120,146,168,.15);

        }

        .form-control::placeholder { color: #A79B96; }

        .btn-search {

            min-height: 41px;

            padding: 9px 14px;

            border: 0;

            border-radius: 8px;

            background: var(--blue-deep);

            color: white;

            font-family: 'Nunito', sans-serif;

            font-size: 12px;

            font-weight: 900;

        }

        .btn-search:hover { background: var(--brown); color: white; }

        .btn-reset {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            min-height: 41px;

            padding: 8px 12px;

            border: 1px solid var(--line);

            border-radius: 8px;

            background: white;

            color: var(--brown-soft);

            font-size: 12px;

            font-weight: 800;

        }

        .btn-reset:hover { background: var(--pink); color: var(--brown); }



        /* User directory table */

        .users-panel { margin-bottom: 18px; padding: 0; overflow: hidden; }

        .users-panel-head {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 14px;

            padding: 20px 22px 17px;

            border-bottom: 1px solid var(--line);

            background: #FFFEFC;

        }

        .count-badge {

            display: inline-flex;

            align-items: center;

            gap: 6px;

            padding: 7px 11px;

            border: 1px solid #C9D8E3;

            border-radius: 30px;

            background: var(--blue-pale);

            color: var(--blue-deep);

            font-size: 10px;

            font-weight: 900;

            white-space: nowrap;

        }

        .table-responsive { padding: 0 15px 8px; }

        .table {

            --bs-table-bg: transparent;

            margin: 0;

            font-size: 11px;

            vertical-align: middle;

        }

        .table thead th {

            padding: 13px 11px;

            border-bottom: 1px solid #D5E0E8;

            background: #EAF1F6;

            color: #526C80;

            font-size: 9px;

            font-weight: 900;

            letter-spacing: .75px;

            white-space: nowrap;

        }

        .table tbody td {

            padding: 14px 11px;

            border-color: #EEE5DE;

            color: var(--brown-soft);

        }

        .table tbody tr { transition: background .15s ease; }

        .table tbody tr:hover { background: #F2F6F9; }

        .table tbody tr:last-child td { border-bottom: 0; }

        .user-id {

            color: var(--blue-deep);

            font-weight: 900;

            white-space: nowrap;

        }

        .user-name { color: var(--brown); font-weight: 900; }

        .user-email, .user-phone { color: #796A64; }

        .custom-badge {

            display: inline-block;

            padding: 6px 10px;

            border-radius: 30px;

            font-size: 9px;

            font-weight: 900;

            white-space: nowrap;

        }

        .badge-admin { background: #E8DFEA; color: #5D4B65; }

        .badge-provider { background: #E7C9C5; color: #744740; }

        .badge-customer { background: #DCE7EF; color: #405F77; }

        .badge-verified { background: #DCE7D8; color: #435C45; }

        .badge-pending { background: #F0E3C9; color: #795B2D; }

        .badge-rejected { background: #EBCDC8; color: #793F39; }

        .badge-unknown { background: #E9E0D8; color: #65544D; }

        .not-applicable { color: #9B8C85; font-size: 10px; }

        .empty-state {

            padding: 55px 20px !important;

            color: var(--brown-muted) !important;

            text-align: center;

        }

        .empty-state i {

            display: block;

            margin-bottom: 10px;

            color: var(--blue);

            font-size: 34px;

        }

        .empty-state strong {

            display: block;

            margin-bottom: 5px;

            color: var(--brown);

            font-size: 14px;

        }

        .footer-note {

            padding: 15px 0 17px;

            border-top: 1px solid var(--line);

            color: var(--brown-muted);

            font-size: 10px;

            letter-spacing: .7px;

            text-align: center;

        }



        @media (max-width: 560px) {
            .overview-grid { grid-template-columns: 1fr; }
            .summary-note { max-width: 240px; }
            .role-breakdown { gap: 7px; }
            .role-stat { min-height: 104px; padding: 9px 7px; }
            .role-stat-top { gap: 5px; }
            .role-stat-icon { flex-basis: 26px; width: 26px; font-size: 16px; padding-right: 5px; }
            .role-stat-label { font-size: 8px; letter-spacing: .2px; }
            .role-stat-value { margin-left: 31px; font-size: 27px; }
        }

        @media (max-width: 1100px) {

            .top-navbar { padding-right: 3%; padding-left: 3%; gap: 12px; }

            .nav-menu { gap: 13px; }

            .overview-grid { grid-template-columns: 1fr; }

        }

        @media (max-width: 850px) {

            .top-navbar { display:flex; flex-wrap:wrap; justify-content:space-between; padding:11px 18px; }

            .nav-menu { order:3; width:100%; justify-content:center; flex-wrap:wrap; gap:12px 20px; padding:5px 0 3px; }

            .nav-actions { margin-left:auto; }

        }

        @media (max-width: 650px) {

            .top-navbar { padding:11px 14px; }

            .nav-brand span { font-size:30px; }

            .nav-menu { justify-content:flex-start; gap:10px 14px; }

            .nav-menu a { font-size:9px; }

            .nav-actions { gap:4px; }

            .main { padding: 25px 13px 0; }

            .page-heading { align-items: flex-start; flex-direction: column; margin-top: 4px; }

            .heading-note { white-space: normal; }

            .summary-card { min-height: 0; padding: 15px; gap: 12px; }
            .summary-number { flex-basis: 44px; width: 44px; height: 44px; font-size: 27px; }
            .summary-icon { flex-basis: 42px; width: 42px; height: 42px; font-size: 19px; }
            .role-stat { min-height: 112px; padding: 10px 8px; }
            .role-stat-value { margin-left: 36px; font-size: 29px; }

            .filter-panel { padding: 17px; }

            .users-panel-head { padding: 17px; align-items: flex-start; flex-direction: column; }

            .table { min-width: 900px; }

            .table-responsive { padding-inline: 10px; }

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


        /* PROFESSIONAL USER DIRECTORY REFINEMENT */
        body {
            background:
                radial-gradient(circle at 8% 8%, rgba(220,231,239,.42), transparent 25rem),
                linear-gradient(180deg, #F7F2EC 0%, #F2EBE4 100%);
        }
        .top-navbar {
            min-height: 64px;
            padding: 9px clamp(18px, 4.5vw, 70px);
            background: rgba(255,252,248,.96);
            border-bottom: 1px solid rgba(75,42,36,.12);
            box-shadow: 0 4px 18px rgba(75,42,36,.045);
            backdrop-filter: blur(12px);
        }
        .nav-menu a { font-size: 9.5px; letter-spacing: .8px; }
        .nav-menu a.active:after { bottom: -10px; height: 3px; border-radius: 4px; }
        .main { padding-top: 39px; }
        .page-heading {
            position: relative;
            padding: 25px 28px;
            margin: 0 0 22px;
            overflow: hidden;
            border: 1px solid #E6D9D0;
            border-radius: 17px;
            background: linear-gradient(112deg, rgba(255,252,248,.98), rgba(248,243,237,.94));
            box-shadow: 0 10px 28px rgba(75,42,36,.055);
        }
        .page-heading:after {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            right: -65px;
            top: -112px;
            border: 1px solid rgba(120,146,168,.22);
            border-radius: 50%;
            box-shadow: 0 0 0 18px rgba(120,146,168,.045), 0 0 0 38px rgba(120,146,168,.035);
            pointer-events: none;
        }
        .page-heading > div { position: relative; z-index: 1; }
        .page-heading h1 { font-size: clamp(29px,3.2vw,39px); }
        .page-heading p { font-size: 13px; max-width: 620px; }
        .heading-note {
            position: relative;
            z-index: 1;
            padding: 11px 15px;
            border-color: #D6E1E9;
            background: #F0F5F8;
            color: #49677F;
            box-shadow: inset 0 1px 0 rgba(255,255,255,.8);
        }
        .overview-grid { gap: 19px; margin-bottom: 21px; }
        .summary-card {
            min-height: 225px;
            padding: 21px;
            border-left-width: 4px;
            border-left-color: #A9C0D0;
            border-radius: 16px;
            background: linear-gradient(145deg, #4B2A24 0%, #5A3931 58%, #3E241F 100%);
            box-shadow: 0 12px 26px rgba(75,42,36,.16);
        }
        .summary-top { padding-bottom: 16px; }
        .summary-icon {
            border-radius: 14px;
            background: rgba(220,231,239,.14);
            color: #DCE7EF;
        }
        .summary-number {
            width: 58px; height: 58px; flex-basis: 58px;
            border-color: rgba(190,211,225,.7);
            background: rgba(190,211,225,.15);
            font-size: 33px;
        }
        .role-breakdown { gap: 10px; padding-top: 15px; }
        .role-stat {
            min-height: 105px;
            padding: 12px;
            border-color: rgba(255,255,255,.24);
            border-radius: 13px;
            background: linear-gradient(145deg, rgba(255,252,248,.16), rgba(220,231,239,.10));
        }
        .role-stat-icon {
            border-right: 0;
            padding: 0;
            color: #DCE7EF;
        }
        .role-stat-value { margin: 7px 0 0 39px; font-size: 31px; }
        .filter-panel {
            padding: 23px;
            border-color: #E4D8CF;
            border-radius: 16px;
            box-shadow: 0 10px 25px rgba(75,42,36,.055);
        }
        .panel-heading { margin-bottom: 19px; }
        .panel-title { font-size: 17px; letter-spacing: -.15px; }
        .panel-subtitle { font-size: 12px; }
        .filter-panel .form-label { font-size: 10px; letter-spacing: .55px; text-transform: uppercase; }
        .form-control, .form-select {
            min-height: 44px;
            border-color: #D8E1E7;
            border-radius: 10px;
            background: #F7FAFC;
            font-size: 12px;
        }
        .btn-search {
            min-height: 44px;
            border-radius: 10px;
            background: #49677F;
            box-shadow: 0 5px 12px rgba(73,103,127,.16);
        }
        .btn-reset { min-height: 44px; border-radius: 10px; }
        .users-panel {
            border-color: #E3D7CE;
            border-radius: 17px;
            background: #FFFCF8;
            box-shadow: 0 12px 30px rgba(75,42,36,.065);
        }
        .users-panel-head {
            padding: 21px 24px 18px;
            background: linear-gradient(110deg,#FFFCF8,#F8F4EF);
        }
        .count-badge {
            padding: 8px 13px;
            border-color: #D3E0E9;
            border-radius: 999px;
            background: #EEF3F7;
        }
        .table-responsive { padding: 0 19px 12px; }
        .table { font-size: 12px; }
        .table thead th {
            padding: 15px 13px;
            border-bottom: 1px solid #D7E1E8;
            background: #EDF3F7;
            color: #49677F;
            font-size: 9px;
            letter-spacing: .9px;
        }
        .table tbody td {
            padding: 16px 13px;
            border-color: #EFE6DF;
            font-size: 11.5px;
        }
        .table tbody tr { transition: background .18s ease, box-shadow .18s ease; }
        .table tbody tr:hover { background: #F6F8F9; }
        .user-identity { display: inline-flex; align-items: center; gap: 10px; min-width: 150px; }
        .user-avatar {
            display: inline-grid;
            flex: 0 0 32px;
            width: 32px;
            height: 32px;
            place-items: center;
            border: 1px solid #E7D3CE;
            border-radius: 10px;
            background: #F3E5E1;
            color: #7C4B43;
            font-size: 14px;
        }
        .user-name { color: #4B2A24; font-weight: 900; }
        .user-id {
            display: inline-block;
            padding: 5px 8px;
            border-radius: 7px;
            background: #F0F4F7;
            color: #49677F;
            font-size: 10px;
        }
        .custom-badge { padding: 7px 10px; }
        .footer-note {
            margin-top: 4px;
            padding: 17px 0 20px;
            color: #927F75;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: .55px;
        }
        @media (max-width: 850px) {
            .page-heading { align-items: flex-start; flex-direction: column; }
            .heading-note { white-space: normal; }
        }
        @media (max-width: 650px) {
            .main { padding-top: 24px; }
            .page-heading { padding: 21px 18px; }
            .summary-card { padding: 17px; }
            .filter-panel { padding: 18px; }
            .users-panel-head { padding: 18px; }
            .table-responsive { padding-inline: 10px; }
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





    <!-- Soft decorative EaseHome background accents -->
    <style>
        body {
            background-color: #F4EEE7 !important;
            background-image:
                radial-gradient(ellipse at 4% 8%, rgba(231,201,197,.42) 0, rgba(231,201,197,0) 30%),
                radial-gradient(ellipse at 96% 17%, rgba(220,231,216,.52) 0, rgba(220,231,216,0) 28%),
                radial-gradient(ellipse at 2% 88%, rgba(200,217,232,.48) 0, rgba(200,217,232,0) 32%),
                radial-gradient(ellipse at 98% 92%, rgba(231,201,197,.30) 0, rgba(231,201,197,0) 30%) !important;
            background-attachment: fixed !important;
        }
        .main { position: relative; z-index: 1; }
        .main::before {
            content: ''; position: absolute; z-index: -1; pointer-events: none;
            top: 8px; left: 2%; width: 96%; height: 100%;
            border-radius: 28px;
            background: linear-gradient(135deg, rgba(255,252,248,.22), rgba(255,255,255,0));
        }
    </style>


<style id="manage-users-compact-footer">
/* Tighten the footer and the space beneath it */
.main {
    padding-bottom: 4px !important;
}
.footer-note {
    margin-top: 8px !important;
    padding: 9px 0 5px !important;
    line-height: 1.35 !important;
}
@media (max-width: 650px) {
    .main {
        padding-bottom: 3px !important;
    }
    .footer-note {
        margin-top: 7px !important;
        padding: 8px 0 4px !important;
    }
}
</style>


<style id="manage-users-dashboard-footer">
/* Match the Administrator Dashboard footer */
.footer-note {
    margin-top: 25px !important;
    padding: 0 !important;
    border: 0 !important;
    background: transparent !important;
    color: #927D76 !important;
    font-size: 11px !important;
    font-weight: 400 !important;
    letter-spacing: normal !important;
    line-height: normal !important;
    text-align: center !important;
}
</style>


<style id="dashboard-footer-reference">
/* Footer copied from the supplied admin dashboard.php reference */
footer.footer {
    display: block !important;
    position: relative !important;
    left: 50% !important;
    transform: translateX(-50%) !important;
    box-sizing: border-box !important;
    width: calc(100vw - 172px) !important;
    max-width: none !important;
    min-height: 0 !important;
    height: auto !important;
    margin: 0 !important;
    padding: 16px 12px 14px !important;
    border-top: 1px solid #E3D5CC !important;
    border-right: 0 !important;
    border-bottom: 0 !important;
    border-left: 0 !important;
    background: transparent !important;
    color: #65483F !important;
    font-size: 9px !important;
    letter-spacing: 1.15px !important;
    line-height: normal !important;
    text-align: center !important;
}

@media (max-width: 650px) {
    footer.footer {
        width: calc(100vw - 32px) !important;
    }
}
</style>


<style id="manage-users-bold-dashboard-redesign">
/* Bold EaseHome administrator palette, coordinated with the dashboard */
:root {
    --mu-ink: #40211D;
    --mu-wine: #612C2B;
    --mu-wine-light: #8B4948;
    --mu-blue: #49677F;
    --mu-blue-light: #7892A8;
    --mu-blue-pale: #E3ECF3;
    --mu-rose: #E7C9C5;
    --mu-sage: #DCE7D8;
    --mu-gold: #F0E3C9;
}
body {
    background:
        radial-gradient(ellipse at 4% 12%, rgba(231,201,197,.62), transparent 28rem),
        radial-gradient(ellipse at 96% 28%, rgba(120,146,168,.30), transparent 30rem),
        radial-gradient(ellipse at 78% 94%, rgba(220,231,216,.42), transparent 26rem),
        linear-gradient(135deg,#F7F0E8 0%,#EFE7DF 55%,#F6EFE8 100%) !important;
}
.main { padding-top: 34px !important; }
.page-heading {
    min-height: 176px;
    align-items: center !important;
    padding: 30px 34px !important;
    border: 0 !important;
    border-radius: 19px !important;
    background: linear-gradient(112deg,#4B2A24 0%,#623632 53%,#49677F 100%) !important;
    box-shadow: 0 16px 34px rgba(65,37,34,.19), inset 0 1px 0 rgba(255,255,255,.13) !important;
}
.page-heading:before {
    content:""; position:absolute; width:270px; height:270px; right:10%; top:-185px;
    border:1px solid rgba(255,252,248,.23); border-radius:50%;
    box-shadow:0 0 0 22px rgba(255,252,248,.055),0 0 0 48px rgba(255,252,248,.035);
    pointer-events:none;
}
.page-heading:after {
    width:220px !important; height:220px !important; right:-65px !important; top:auto !important; bottom:-145px !important;
    border-color:rgba(255,252,248,.28) !important;
    box-shadow:0 0 0 18px rgba(255,252,248,.065),0 0 0 39px rgba(255,252,248,.04) !important;
}
.heading-kicker { color:#DCE7EF !important; letter-spacing:2px !important; }
.heading-kicker:before { background:#E7C9C5 !important; height:3px !important; }
.page-heading h1 { color:#FFFCF8 !important; font-size:clamp(31px,3.4vw,42px) !important; }
.page-heading h1 i { color:#E7C9C5 !important; }
.page-heading p { color:rgba(255,252,248,.82) !important; font-size:13px !important; }
.heading-note {
    border:1px solid rgba(255,255,255,.28) !important;
    background:rgba(255,252,248,.13) !important; color:#FFFCF8 !important;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.12) !important;
    backdrop-filter:blur(8px);
}
.heading-note i { color:#E7C9C5 !important; }
.overview-grid { gap:20px !important; margin-bottom:22px !important; }
.summary-card {
    border:1px solid rgba(255,255,255,.20) !important;
    border-left:5px solid #A9C0D0 !important;
    background:linear-gradient(145deg,#3F211E 0%,#633A32 62%,#49677F 125%) !important;
    box-shadow:0 15px 30px rgba(75,42,36,.20) !important;
}
.summary-icon { background:rgba(220,231,239,.19) !important; color:#EAF2F7 !important; }
.summary-number { background:linear-gradient(145deg,#7892A8,#49677F) !important; border:1px solid rgba(255,255,255,.38) !important; box-shadow:0 6px 15px rgba(0,0,0,.14); }
.role-stat:nth-child(1) { background:linear-gradient(145deg,#8B4948,#6D3937) !important; }
.role-stat:nth-child(2) { background:linear-gradient(145deg,#66839A,#49677F) !important; }
.role-stat:nth-child(3) { background:linear-gradient(145deg,#7D8965,#596747) !important; }
.role-stat { border:1px solid rgba(255,255,255,.25) !important; box-shadow:inset 0 1px 0 rgba(255,255,255,.12); }
.filter-panel {
    position:relative; overflow:hidden;
    border:1px solid #D8C7BD !important; border-top:4px solid #7892A8 !important;
    border-radius:17px !important; background:linear-gradient(145deg,#FFFCF8,#F7F0E9) !important;
    box-shadow:0 13px 28px rgba(75,42,36,.09) !important;
}
.filter-panel:after {
    content:""; position:absolute; right:-48px; bottom:-76px; width:170px; height:170px;
    border:1px solid rgba(120,146,168,.20); border-radius:50%;
    box-shadow:0 0 0 16px rgba(120,146,168,.045),0 0 0 34px rgba(120,146,168,.03); pointer-events:none;
}
.filter-panel > * { position:relative; z-index:1; }
.panel-heading > i { display:grid; place-items:center; width:42px; height:42px; border-radius:12px; background:#E3ECF3; color:#49677F !important; }
.form-control,.form-select { border:1px solid #C8D8E3 !important; background:#F5F8FA !important; }
.form-control:focus,.form-select:focus { border-color:#49677F !important; box-shadow:0 0 0 4px rgba(73,103,127,.15) !important; }
.btn-search { background:linear-gradient(110deg,#49677F,#36536B) !important; box-shadow:0 7px 15px rgba(73,103,127,.24) !important; }
.btn-search:hover { background:linear-gradient(110deg,#612C2B,#4B2A24) !important; }
.btn-reset { border-color:#D9C8BE !important; background:#FFFCF8 !important; }
.btn-reset:hover { background:#E7C9C5 !important; }
.users-panel {
    border:1px solid #D9C9BF !important; border-radius:18px !important;
    background:#FFFCF8 !important; box-shadow:0 15px 32px rgba(75,42,36,.10) !important;
}
.users-panel-head {
    position:relative; overflow:hidden;
    padding:22px 25px 19px !important;
    border-bottom:0 !important;
    background:linear-gradient(105deg,#4B2A24 0%,#654038 58%,#49677F 120%) !important;
}
.users-panel-head:after {
    content:""; position:absolute; width:160px; height:160px; right:25px; top:-112px;
    border:1px solid rgba(255,255,255,.22); border-radius:50%;
    box-shadow:0 0 0 15px rgba(255,255,255,.045),0 0 0 31px rgba(255,255,255,.025); pointer-events:none;
}
.users-panel-head > div,.users-panel-head > span { position:relative; z-index:1; }
.users-panel-head .panel-title { color:#FFFCF8 !important; font-size:18px !important; }
.users-panel-head .panel-subtitle { color:rgba(255,252,248,.76) !important; }
.count-badge { border:1px solid rgba(255,255,255,.32) !important; background:#DCE7EF !important; color:#36536B !important; }
.table thead th {
    border-bottom:0 !important; background:#DCE7EF !important; color:#3E5C73 !important;
    padding-top:16px !important; padding-bottom:16px !important;
}
.table tbody tr:nth-child(even) { background:#FCF8F4; }
.table tbody tr:hover { background:#EDF3F7 !important; }
.user-id-cell { vertical-align: middle !important; white-space: nowrap; }
.user-id { display:inline-block; padding:6px 9px !important; border:1px solid #D7E2E9; border-radius:7px; background:#EAF1F6 !important; color:#49677F !important; line-height:1.4; }
.user-avatar { border-color:#D8B8B2 !important; background:linear-gradient(145deg,#F0DAD6,#E7C9C5) !important; color:#6A3833 !important; }
.badge-admin { background:#E8DFEA !important; color:#5D4B65 !important; }
.badge-provider { background:#E7C9C5 !important; color:#744740 !important; }
.badge-customer { background:#DCE7EF !important; color:#405F77 !important; }
.badge-verified { background:#DCE7D8 !important; color:#435C45 !important; }
.badge-pending { background:#F0E3C9 !important; color:#795B2D !important; }
.footer { color:#806D65 !important; }
@media(max-width:850px) {
    .page-heading { min-height:0; padding:25px 23px !important; }
}
@media(max-width:650px) {
    .page-heading { padding:22px 18px !important; }
    .users-panel-head { padding:18px !important; }
}
</style>



<style id="manage-users-blue-theme-override">
/* Replace the brown palette with a stronger blue / slate palette. */
:root {
    --brown: #29485E;
    --brown-soft: #3E5C73;
    --brown-muted: #718596;
    --blue: #7892A8;
    --blue-deep: #365B78;
    --blue-soft: #DCE7EF;
    --blue-pale: #EEF3F7;
    --line: #D7E2E9;
}
body { color: #3E5C73 !important; }
.admin-topbar { background: #FFFCF8 !important; border-bottom-color: #D7E2E9 !important; }
.admin-brand, .admin-brand span, .admin-brand i,
.admin-navlinks a, .admin-navlinks a:hover, .admin-navlinks a.active {
    color: #29485E !important;
}
.admin-navlinks a.active:after { background: #7892A8 !important; }
.admin-navright a { background: #DCE7EF !important; color: #29485E !important; }
.admin-navright a:hover { background: #B9CDDC !important; color: #29485E !important; }
.admin-announcement {
    background: linear-gradient(90deg, #29485E 0%, #49677F 55%, #7892A8 100%) !important;
}
.page-heading {
    border-color: #D7E2E9 !important;
    background: linear-gradient(112deg, #FFFCF8 0%, #EDF3F7 100%) !important;
    box-shadow: 0 10px 28px rgba(41,72,94,.09) !important;
}
.page-heading h1, .panel-title, .summary-card h3,
.user-name, .empty-state strong { color: #29485E !important; }
.page-heading p, .panel-subtitle, .summary-note,
.user-email, .user-phone, .not-applicable { color: #718596 !important; }
.heading-kicker, .page-heading h1 i, .heading-note i { color: #49677F !important; }
.heading-kicker:before { background: #7892A8 !important; }
.heading-note {
    border-color: #C8D8E3 !important;
    background: #EAF1F6 !important;
    color: #365B78 !important;
}
.summary-card {
    border-left-color: #A9C0D0 !important;
    background: linear-gradient(145deg, #29485E 0%, #365B78 58%, #223D52 100%) !important;
    box-shadow: 0 12px 26px rgba(41,72,94,.18) !important;
}
.summary-card h3 { color: #F3F7FA !important; }
.summary-note { color: #D6E2EA !important; }
.summary-icon {
    border-color: rgba(220,231,239,.35) !important;
    background: rgba(220,231,239,.15) !important;
    color: #DCE7EF !important;
}
.summary-number {
    border-color: #A9C0D0 !important;
    background: rgba(220,231,239,.16) !important;
    color: #FFFCF8 !important;
}
.role-stat {
    border-color: rgba(255,255,255,.26) !important;
    background: linear-gradient(145deg, rgba(120,146,168,.62), rgba(54,91,120,.96)) !important;
}
.role-stat-label, .role-stat-icon { color: #F4F8FB !important; }
.filter-panel, .users-panel {
    border-color: #D7E2E9 !important;
    box-shadow: 0 10px 25px rgba(41,72,94,.07) !important;
}
.users-panel-head {
    border-bottom-color: #D7E2E9 !important;
    background: linear-gradient(110deg, #FFFCF8, #EDF3F7) !important;
}
.form-control, .form-select {
    border-color: #C8D8E3 !important;
    background: #F5F8FA !important;
    color: #29485E !important;
}
.form-control:focus, .form-select:focus {
    border-color: #7892A8 !important;
    box-shadow: 0 0 0 3px rgba(73,103,127,.16) !important;
}
.btn-search {
    background: #365B78 !important;
    color: #fff !important;
    box-shadow: 0 5px 12px rgba(54,91,120,.20) !important;
}
.btn-search:hover { background: #29485E !important; }
.btn-reset { color: #365B78 !important; border-color: #C8D8E3 !important; }
.btn-reset:hover { background: #EAF1F6 !important; }
.table thead th {
    border-bottom-color: #C8D8E3 !important;
    background: #DCE7EF !important;
    color: #365B78 !important;
}
.table tbody td { border-color: #E2EAF0 !important; }
.table tbody tr:hover { background: #F1F5F8 !important; }
.user-avatar {
    border-color: #C8D8E3 !important;
    background: #E3ECF3 !important;
    color: #365B78 !important;
}
.user-id { background: #EAF1F6 !important; color: #365B78 !important; }
.badge-provider { background: #DCE7EF !important; color: #365B78 !important; }
.badge-admin { background: #E8DFEA !important; color: #5D4B65 !important; }
.footer-note, footer.footer { color: #718596 !important; border-top-color: #D7E2E9 !important; }
</style>


<style id="manage-users-dashboard-announcement-bold-hero">
/* Match the Admin Dashboard announcement bar and give the hero a bolder pink-blue finish. */
.admin-announcement {
    background: linear-gradient(90deg, #4B2A24 0%, #65483F 55%, #49677F 100%) !important;
    color: #FFF9F2 !important;
}
.admin-announcement-item i { color: #DCEAF5 !important; }
.page-heading {
    position: relative !important;
    isolation: isolate;
    overflow: hidden !important;
    border: 1px solid rgba(255,255,255,.28) !important;
    background: linear-gradient(112deg, #B83278 0%, #874A9E 48%, #315F91 100%) !important;
    box-shadow: 0 16px 34px rgba(75,42,86,.22) !important;
}
.page-heading:before {
    content: "";
    position: absolute;
    z-index: -1;
    width: 270px; height: 270px;
    right: 12%; top: -190px;
    border: 1px solid rgba(255,255,255,.28);
    border-radius: 50%;
    box-shadow: 0 0 0 22px rgba(255,255,255,.07), 0 0 0 48px rgba(255,255,255,.045);
    pointer-events: none;
}
.page-heading:after {
    border-color: rgba(255,255,255,.30) !important;
    box-shadow: 0 0 0 18px rgba(255,255,255,.07), 0 0 0 39px rgba(255,255,255,.045) !important;
}
.page-heading .heading-kicker,
.page-heading .heading-kicker:before,
.page-heading h1,
.page-heading h1 i,
.page-heading p,
.page-heading .heading-note,
.page-heading .heading-note i {
    color: #FFFFFF !important;
}
.page-heading .heading-kicker:before { background: #FFD0E7 !important; }
.page-heading .heading-note {
    border-color: rgba(255,255,255,.42) !important;
    background: rgba(255,255,255,.16) !important;
    box-shadow: inset 0 1px 0 rgba(255,255,255,.18) !important;
    backdrop-filter: blur(8px);
}
@media (max-width: 650px) {
    .page-heading { background: linear-gradient(135deg, #B83278 0%, #874A9E 52%, #315F91 100%) !important; }
}
</style>


<style id="manage-users-hero-text-contrast-fix">
/* High-contrast hero text: keep the bold pink/blue design readable. */
.page-heading {
    background-color: #365B78 !important;
    background-image: linear-gradient(112deg, #A92F70 0%, #69418F 48%, #244F78 100%) !important;
}
.page-heading .heading-kicker,
.page-heading .heading-kicker:before,
.page-heading h1,
.page-heading h1 i,
.page-heading p,
.page-heading .heading-note,
.page-heading .heading-note i {
    color: #FFFFFF !important;
    opacity: 1 !important;
    text-shadow: 0 1px 2px rgba(25, 20, 45, .18);
}
.page-heading .heading-kicker:before {
    background: #FFD1E8 !important;
}
.page-heading .heading-note {
    background: rgba(24, 39, 66, .30) !important;
    border-color: rgba(255,255,255,.55) !important;
}
</style>



<style id="registered-accounts-bold-pink-blue">
/* Make the Registered Accounts heading stand out with the page's bold pink/blue palette. */
.users-panel-head {
    background: linear-gradient(105deg, #E5EFF8 0%, #F8E5EF 100%) !important;
    border-bottom: 1px solid #D8B8D0 !important;
}
.users-panel-head .panel-title {
    color: #244F78 !important;
    font-weight: 900 !important;
    text-shadow: 0 1px 0 rgba(255,255,255,.7);
}
.users-panel-head .panel-subtitle {
    color: #A92F70 !important;
    font-weight: 800 !important;
}
.users-panel-head .count-badge {
    border-color: #D9A9C5 !important;
    background: #F4D8E8 !important;
    color: #8F285F !important;
}
</style>


<style id="manage-users-pink-logout-bold-hero">
/* Pink logout control, coordinated with the bold pink/blue user-directory hero. */
.admin-navright > a[href="../logout.php"] {
    background: #F0BFD3 !important;
    color: #7F2855 !important;
    border: 1px solid #E6A8C3 !important;
    box-shadow: 0 3px 9px rgba(169, 47, 112, .12) !important;
}
.admin-navright > a[href="../logout.php"]:hover {
    background: #E99ABB !important;
    color: #642044 !important;
    border-color: #D978A4 !important;
}

/* Stronger, more saturated pink-to-blue hero while retaining readable white text. */
.page-heading {
    background: linear-gradient(112deg, #C02D79 0%, #913B91 47%, #245B91 100%) !important;
    border: 1px solid rgba(255,255,255,.38) !important;
    box-shadow: 0 17px 36px rgba(91, 45, 112, .24) !important;
}
.page-heading:before {
    border-color: rgba(255,255,255,.34) !important;
    box-shadow: 0 0 0 22px rgba(255,255,255,.085),
                0 0 0 48px rgba(255,255,255,.055) !important;
}
.page-heading:after {
    border-color: rgba(255,255,255,.36) !important;
    box-shadow: 0 0 0 18px rgba(255,255,255,.085),
                0 0 0 39px rgba(255,255,255,.055) !important;
}
.page-heading .heading-kicker:before {
    background: #FFD0E7 !important;
}
.page-heading .heading-note {
    background: rgba(24, 39, 66, .34) !important;
    border-color: rgba(255,255,255,.58) !important;
}
@media (max-width: 650px) {
    .page-heading {
        background: linear-gradient(135deg, #C02D79 0%, #913B91 50%, #245B91 100%) !important;
    }
}
</style>


<style id="manage-users-full-width-table-header">
/* Let the blue table header span the full white Registered Accounts panel. */
.users-panel .table-responsive {
    padding-left: 0 !important;
    padding-right: 0 !important;
}
.users-panel .table {
    width: 100% !important;
    margin-bottom: 0 !important;
}
.users-panel .table thead th:first-child {
    padding-left: 17px !important;
}
.users-panel .table thead th:last-child {
    padding-right: 17px !important;
}
@media (max-width: 650px) {
    .users-panel .table-responsive {
        padding-left: 0 !important;
        padding-right: 0 !important;
    }
}
</style>


<style id="manage-users-full-width-table-header">
/* Let the blue table header span the full white Registered Accounts panel. */
.users-panel .table-responsive { padding-left: 0 !important; padding-right: 0 !important; }
.users-panel .table { width: 100% !important; margin-bottom: 0 !important; }
.users-panel .table thead th:first-child { padding-left: 17px !important; }
.users-panel .table thead th:last-child { padding-right: 17px !important; }
@media (max-width: 650px) { .users-panel .table-responsive { padding-left: 0 !important; padding-right: 0 !important; } }
</style>


<style id="manage-users-hero-height-match">
/* Match the compact desktop hero height used on the other admin pages. */
.page-heading {
    min-height: 145px !important;
    height: 145px !important;
    padding: 20px 34px !important;
    margin-bottom: 22px !important;
    align-items: center !important;
}
@media (max-width: 850px) {
    .page-heading {
        height: auto !important;
        min-height: 145px !important;
        padding: 20px 23px !important;
    }
}
@media (max-width: 650px) {
    .page-heading {
        min-height: 0 !important;
        height: auto !important;
        padding: 22px 18px !important;
    }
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

    <a class="admin-brand" href="dashboard.php">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="admin-navlinks" aria-label="Administrator navigation">
        <a href="dashboard.php">Dashboard</a>
        <a class="active" href="manage_users.php" aria-current="page">Users</a>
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



<main class="main">



    <section class="page-heading">

        <div>

            <div class="heading-kicker">ADMINISTRATION / USER DIRECTORY</div>

            <h1><i class="bi bi-people"></i> User Directory</h1>

            <p>Review registered accounts, identify user roles and check provider verification.</p>

        </div>

        <div class="heading-note">

            <i class="bi bi-people"></i>

            User management workspace

        </div>

    </section>



    <div class="overview-grid">



        <section class="summary-card" aria-label="Matching user accounts summary">

            <div class="summary-top">

                <div class="summary-icon"><i class="bi bi-person-lines-fill" aria-hidden="true"></i></div>

                <div class="summary-copy">

                    <div class="summary-text">

                        <h3>Matching user accounts</h3>

                        <p class="summary-note">Accounts matching your current search and role filter</p>

                    </div>

                    <div class="summary-number"><?php echo number_format($total_displayed); ?></div>

                </div>

            </div>

            <div class="role-breakdown" aria-label="Account breakdown by role">
                <div class="role-stat">
                    <div class="role-stat-top">
                        <span class="role-stat-icon"><i class="bi bi-person" aria-hidden="true"></i></span>
                        <span class="role-stat-label">Customers</span>
                    </div>
                    <span class="role-stat-value"><?php echo number_format($role_counts["customer"]); ?></span>
                </div>

                <div class="role-stat">
                    <div class="role-stat-top">
                        <span class="role-stat-icon"><i class="bi bi-person-workspace" aria-hidden="true"></i></span>
                        <span class="role-stat-label">Providers</span>
                    </div>
                    <span class="role-stat-value"><?php echo number_format($role_counts["provider"]); ?></span>
                </div>

                <div class="role-stat">
                    <div class="role-stat-top">
                        <span class="role-stat-icon"><i class="bi bi-shield-star" aria-hidden="true"></i></span>
                        <span class="role-stat-label">Admins</span>
                    </div>
                    <span class="role-stat-value"><?php echo number_format($role_counts["admin"]); ?></span>
                </div>
            </div>

        </section>



        <section class="filter-panel">

            <div class="panel-heading">

                <div>

                    <h2 class="panel-title">Find an account</h2>

                    <p class="panel-subtitle">Search by name, email, phone or role.</p>

                </div>

                <i class="bi bi-funnel" style="color:#7892A8;font-size:21px;"></i>

            </div>



            <form method="GET" action="manage_users.php">

                <div class="row g-2 align-items-end">

                    <div class="col-12">

                        <label class="form-label">Search users</label>

                        <input

                            type="text"

                            name="search"

                            class="form-control"

                            placeholder="Name, email or phone number..."

                            value="<?php echo e($search); ?>"

                        >

                    </div>



                    <div class="col-7">

                        <label class="form-label">User role</label>

                        <select name="role" class="form-select">

                            <option value="all" <?php echo $role_filter === "all" ? "selected" : ""; ?>>All roles</option>

                            <option value="customer" <?php echo $role_filter === "customer" ? "selected" : ""; ?>>Customer</option>

                            <option value="provider" <?php echo $role_filter === "provider" ? "selected" : ""; ?>>Service Provider</option>

                            <option value="admin" <?php echo $role_filter === "admin" ? "selected" : ""; ?>>Administrator</option>

                        </select>

                    </div>



                    <div class="col-5">

                        <div class="d-flex gap-2">

                            <button type="submit" class="btn btn-search flex-grow-1">

                                <i class="bi bi-search"></i> Search

                            </button>

                            <a href="manage_users.php" class="btn-reset" title="Reset filters" aria-label="Reset filters">

                                <i class="bi bi-arrow-counterclockwise"></i>

                            </a>

                        </div>

                    </div>

                </div>

            </form>

        </section>



    </div>



    <section class="users-panel">

        <div class="users-panel-head">

            <div>

                <h2 class="panel-title">Registered accounts</h2>

                <p class="panel-subtitle">Account details and provider verification status.</p>

            </div>

            <span class="count-badge">

                <i class="bi bi-people-fill"></i>

                <?php echo number_format($total_displayed); ?> Accounts

            </span>

        </div>



        <div class="table-responsive">

            <table class="table table-hover align-middle">

                <thead>

                    <tr>

                        <th>USER ID</th>

                        <th>FULL NAME</th>

                        <th>EMAIL ADDRESS</th>

                        <th>PHONE NUMBER</th>

                        <th>ROLE</th>

                        <th>VERIFICATION</th>

                        <th>REGISTERED DATE</th>

                    </tr>

                </thead>



                <tbody>

                <?php if ($total_displayed > 0): ?>

                    <?php while ($user = $users->fetch_assoc()): ?>

                        <tr>

                            <td class="user-id-cell"><span class="user-id">#<?php echo (int)$user["user_id"]; ?></span></td>

                            <td class="user-name">
                                <span class="user-identity">
                                    <span class="user-avatar"><i class="bi bi-person-fill"></i></span>
                                    <span><?php echo e($user["full_name"]); ?></span>
                                </span>
                            </td>

                            <td class="user-email"><?php echo e($user["email"]); ?></td>

                            <td class="user-phone"><?php echo e($user["phone_number"]); ?></td>



                            <td>

                                <?php if ($user["role"] === "admin"): ?>

                                    <span class="custom-badge badge-admin">Administrator</span>

                                <?php elseif ($user["role"] === "provider"): ?>

                                    <span class="custom-badge badge-provider">Provider</span>

                                <?php else: ?>

                                    <span class="custom-badge badge-customer">Customer</span>

                                <?php endif; ?>

                            </td>



                            <td>

                                <?php if ($user["role"] === "provider"): ?>

                                    <?php $verification = $user["verification_status"] ?? "unknown"; ?>



                                    <?php if ($verification === "verified"): ?>

                                        <span class="custom-badge badge-verified">

                                            <i class="bi bi-check-circle"></i> Verified

                                        </span>

                                    <?php elseif ($verification === "pending"): ?>

                                        <span class="custom-badge badge-pending">

                                            <i class="bi bi-clock"></i> Pending

                                        </span>

                                    <?php elseif ($verification === "rejected"): ?>

                                        <span class="custom-badge badge-rejected">

                                            <i class="bi bi-x-circle"></i> Rejected

                                        </span>

                                    <?php else: ?>

                                        <span class="custom-badge badge-unknown"><?php echo e(ucfirst($verification)); ?></span>

                                    <?php endif; ?>

                                <?php else: ?>

                                    <span class="not-applicable">Not applicable</span>

                                <?php endif; ?>

                            </td>



                            <td>

                                <?php

                                    echo !empty($user["created_at"])

                                        ? e(date("d M Y", strtotime($user["created_at"])))

                                        : "N/A";

                                ?>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="7" class="empty-state">

                            <i class="bi bi-person-x"></i>

                            <strong>No users found</strong>

                            Try changing your search keyword or role filter.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>



    <footer class="footer">

        EaseHome Administrator Panel · Home maintenance, made easier. 

    </footer>



</main>





<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>



</body>

</html>



<?php

$users->free();

$stmt->close();

$conn->close();

?>
