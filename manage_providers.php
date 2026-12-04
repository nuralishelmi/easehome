
<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

// Escape output safely throughout this page.
// The function_exists check prevents redeclaration if another included file defines it.
if (!function_exists("e")) {
    function e($value): string {
        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
    }
}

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

$message = "";
$message_type = "success";

// CSRF protection
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Handle provider approval or rejection
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $provider_id = (int)($_POST["provider_id"] ?? 0);
    $action = $_POST["action"] ?? "";
    $csrf_token = $_POST["csrf_token"] ?? "";

    $allowed_actions = [
        "approve" => "verified",
        "reject" => "rejected"
    ];

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
        die("Invalid request. Please refresh the page.");
    }

    if ($provider_id <= 0 || !isset($allowed_actions[$action])) {

        $message = "Invalid request.";
        $message_type = "danger";

    } else {

        $new_status = $allowed_actions[$action];

        // Get provider's user ID and current verification status
        $stmt = $conn->prepare("
            SELECT user_id, verification_status
            FROM provider
            WHERE provider_id = ?
        ");

        $stmt->bind_param("i", $provider_id);
        $stmt->execute();

        $provider_data = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$provider_data) {

            $message = "Provider not found.";
            $message_type = "danger";

        } elseif ($provider_data["verification_status"] !== "pending") {

            $message = "Provider not found or no longer pending.";
            $message_type = "warning";

        } else {

            $provider_user_id = (int)$provider_data["user_id"];

            // Prepare notification content
            if ($action === "approve") {

                $notification_title = "Account Verified";

                $notification_message =
                    "Congratulations! Your provider account has been approved. You can now submit quotations for available service requests.";

            } else {

                $notification_title = "Verification Unsuccessful";

                $notification_message =
                    "Your provider verification was not approved. Please contact support for assistance.";

            }

            $notification_type = "verification_update";

            // Update provider and create notification together
            $conn->begin_transaction();

            try {

                $update = $conn->prepare("
                    UPDATE provider
                    SET verification_status = ?
                    WHERE provider_id = ?
                    AND verification_status = 'pending'
                ");

                $update->bind_param("si", $new_status, $provider_id);

                if (!$update->execute()) {
                    throw new Exception("Unable to update provider status.");
                }

                if ($update->affected_rows !== 1) {
                    throw new Exception("Provider status has already changed.");
                }

                $update->close();

                // Insert notification for provider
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
                    $provider_user_id,
                    $notification_title,
                    $notification_message,
                    $notification_type,
                    $provider_id
                );

                if (!$notify->execute()) {
                    throw new Exception("Unable to create provider notification.");
                }

                $notify->close();

                $conn->commit();

                $message = $action === "approve"
                    ? "Provider approved successfully. Provider has been notified."
                    : "Provider rejected successfully. Provider has been notified.";

            } catch (Exception $e) {

                $conn->rollback();

                $message = "Unable to update provider or create notification. Please try again.";
                $message_type = "danger";
            }
        }
    }
}

// Search and filter
$search = trim($_GET["search"] ?? "");
$status_filter = $_GET["status"] ?? "all";

$allowed_statuses = [
    "all",
    "pending",
    "verified",
    "rejected"
];

if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = "all";
}

// Retrieve providers
$sql = "
    SELECT
        p.provider_id,
        p.user_id,
        p.verification_status,
        p.service_area,
        p.availability,
        u.full_name,
        u.email,
        u.phone_number
    FROM provider p
    INNER JOIN user u
        ON p.user_id = u.user_id
    WHERE (
        u.full_name LIKE ?
        OR u.email LIKE ?
        OR p.service_area LIKE ?
    )
";

$search_value = "%" . $search . "%";

$params = [
    $search_value,
    $search_value,
    $search_value
];

$types = "sss";

if ($status_filter !== "all") {

    $sql .= " AND p.verification_status = ?";

    $params[] = $status_filter;
    $types .= "s";
}

$sql .= " ORDER BY p.provider_id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();

$providers = $stmt->get_result();
$total_providers = $providers->num_rows;

// Status totals for the overview strip.
$status_counts = ["pending" => 0, "verified" => 0, "rejected" => 0];

$count_result = $conn->query("
    SELECT verification_status, COUNT(*) AS total
    FROM provider
    GROUP BY verification_status
");

if ($count_result) {
    while ($count_row = $count_result->fetch_assoc()) {
        $key = (string)$count_row["verification_status"];

        if (array_key_exists($key, $status_counts)) {
            $status_counts[$key] = (int)$count_row["total"];
        }
    }

    $count_result->free();
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Providers | EaseHome</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

<style>
:root {
    --cream: #F4EEE7;
    --paper: #FFFCF8;
    --brown: #4B2A24;
    --brown-soft: #65483F;
    --muted: #88756E;
    --blue: #7892A8;
    --blue-soft: #C8D9E8;
    --blue-pale: #EEF3F7;
    --pink: #E7C9C5;
    --line: #E3D5CC;
    --sage: #DCE7D8;
    --gold: #F0E3C9;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--cream);
    color: var(--brown-soft);
    font-family: 'Nunito', sans-serif;
    overflow-x: hidden;
}

a {
    text-decoration: none;
}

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

/* PAGE LAYOUT */

.page-shell {
    width: min(1480px, 92%);
    margin: 0 auto;
    padding: 42px 0 12px;
}

.page-intro {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 25px;
}

.eyebrow {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    color: var(--blue);
    font-size: 10px;
    font-weight: 900;
    letter-spacing: 1.7px;
    text-transform: uppercase;
}

.eyebrow:before {
    content: "";
    width: 24px;
    height: 2px;
    background: var(--blue);
}

.page-intro h1 {
    display: flex;
    align-items: center;
    gap: 0;
    margin: 0;
    color: var(--brown);
    font-family: 'Playfair Display', Georgia, serif;
    font-size: clamp(26px, 3vw, 36px);
    font-weight: 600;
    letter-spacing: -.5px;
}

.page-intro h1 > i {
    margin-right: 8px;
    color: var(--blue);
    font-size: .82em;
    vertical-align: 2px;
}

.page-intro p {
    margin: 8px 0 0;
    color: var(--muted);
    font-size: 13px;
}

.intro-mark {
    display: flex;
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

.intro-mark i {
    color: var(--blue);
    font-size: 15px;
}

/* ALERTS */

.alert {
    border: 0;
    border-radius: 12px;
    padding: 13px 17px;
    margin-bottom: 18px;
    font-size: 13px;
    font-weight: 800;
}

.alert-success {
    background: var(--sage);
    color: #435C45;
}

.alert-danger {
    background: #EBCDC8;
    color: #793F39;
}

.alert-warning {
    background: var(--gold);
    color: #795B2D;
}

/* OVERVIEW CARDS */

.overview {
    display: grid;
    grid-template-columns: 1.25fr repeat(3, 1fr);
    gap: 13px;
    margin-bottom: 20px;
}

.overview-total,
.overview-stat {
    position: relative;
    min-height: 112px;
    padding: 19px 20px;
    border: 1px solid var(--line);
    border-radius: 15px;
    background: var(--paper);
    overflow: hidden;
}

.overview-total {
    display: flex;
    align-items: center;
    justify-content: space-between;
    background: var(--brown);
    border-color: var(--brown);
    color: #FFFCF8;
}

.overview-total small,
.overview-stat small {
    display: block;
    margin-bottom: 7px;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.1px;
    text-transform: uppercase;
    opacity: .78;
}

.overview-total strong {
    display: block;
    font-family: 'Playfair Display', serif;
    font-size: 34px;
    line-height: 1;
}

.overview-total p {
    margin: 7px 0 0;
    color: #E9DCD5;
    font-size: 10px;
}

.overview-total i {
    color: #C8D9E8;
    font-size: 39px;
    opacity: .9;
}

.overview-stat {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.overview-stat strong {
    display: block;
    color: var(--brown);
    font-family: 'Playfair Display', serif;
    font-size: 29px;
    line-height: 1;
}

.overview-stat small {
    color: var(--muted);
}

.overview-stat .stat-icon {
    display: grid;
    place-items: center;
    width: 37px;
    height: 37px;
    border-radius: 12px;
    background: var(--blue-pale);
    color: var(--blue);
    font-size: 17px;
}

.overview-stat.pending .stat-icon {
    background: var(--gold);
    color: #85672F;
}

.overview-stat.verified .stat-icon {
    background: var(--sage);
    color: #526A4C;
}

.overview-stat.rejected .stat-icon {
    background: #F4E1DE;
    color: #9A5A54;
}

/* FILTER AND PROVIDER DIRECTORY */

.workspace {
    display: grid;
    grid-template-columns: 280px minmax(0, 1fr);
    gap: 18px;
    align-items: start;
}

.filter-panel {
    position: sticky;
    top: 77px;
    padding: 21px;
    border: 1px solid var(--line);
    border-radius: 15px;
    background: var(--paper);
    box-shadow: 0 5px 18px rgba(75,42,36,.045);
}

.panel-kicker {
    margin-bottom: 6px;
    color: var(--blue);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: 1.3px;
    text-transform: uppercase;
}

.filter-panel h2 {
    margin: 0;
    color: var(--brown);
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 20px;
    font-weight: 600;
}

.filter-panel > p {
    margin: 6px 0 18px;
    color: var(--muted);
    font-size: 11px;
    line-height: 1.6;
}

.form-label {
    margin-bottom: 7px;
    color: var(--brown);
    font-size: 11px;
    font-weight: 900;
}

.form-control,
.form-select {
    min-height: 43px;
    padding: 10px 12px;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: #FFFCF8;
    color: var(--brown-soft);
    font-family: 'Nunito', sans-serif;
    font-size: 12px;
}

.form-control:focus,
.form-select:focus {
    border-color: var(--blue);
    box-shadow: 0 0 0 3px rgba(120,146,168,.16);
}

.form-control::placeholder {
    color: #AA9992;
}

.btn-search {
    width: 100%;
    min-height: 42px;
    margin-top: 15px;
    border: 0;
    border-radius: 9px;
    background: var(--brown);
    color: #FFFCF8;
    font-size: 12px;
    font-weight: 900;
}

.btn-search:hover {
    background: #654238;
    color: white;
}

.reset-link {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 6px;
    margin-top: 12px;
    color: var(--blue);
    font-size: 11px;
    font-weight: 900;
}

.filter-divider {
    height: 1px;
    margin: 18px 0;
    background: var(--line);
}

.filter-hint {
    display: flex;
    gap: 9px;
    align-items: flex-start;
    color: var(--muted);
    font-size: 10px;
    line-height: 1.6;
}

.filter-hint i {
    color: var(--blue);
    font-size: 14px;
}

/* PROVIDER RESULTS */

.results-area {
    min-width: 0;
}

.results-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin: 2px 0 13px;
}

.results-head h2 {
    margin: 0;
    color: var(--brown);
    font-family: 'Playfair Display', Georgia, serif;
    font-size: 21px;
    font-weight: 600;
}

.results-head p {
    margin: 4px 0 0;
    color: var(--muted);
    font-size: 11px;
}

.result-count {
    padding: 7px 11px;
    border-radius: 999px;
    background: var(--blue-pale);
    color: #49677F;
    font-size: 10px;
    font-weight: 900;
    white-space: nowrap;
}

.provider-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 13px;
}

.provider-card {
    position: relative;
    min-width: 0;
    padding: 18px;
    border: 1px solid var(--line);
    border-radius: 14px;
    background: var(--paper);
    box-shadow: 0 4px 14px rgba(75,42,36,.04);
    transition: transform .18s ease, box-shadow .18s ease;
}

.provider-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(75,42,36,.08);
}

.provider-top {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding-bottom: 14px;
    border-bottom: 1px solid #EEE5DE;
}

.avatar {
    display: grid;
    place-items: center;
    flex: 0 0 43px;
    width: 43px;
    height: 43px;
    border-radius: 13px;
    background: var(--blue-pale);
    color: var(--brown);
    font-family: 'Playfair Display', serif;
    font-size: 17px;
    font-weight: 700;
}

.provider-identity {
    min-width: 0;
    flex: 1;
}

.provider-identity h3 {
    margin: 2px 0 4px;
    color: var(--brown);
    font-size: 14px;
    font-weight: 900;
    overflow-wrap: anywhere;
}

.provider-id {
    display: inline-flex;
    align-items: center;
    width: fit-content;
    margin-top: 2px;
    padding: 4px 8px;
    border: 1px solid #E8CEC6;
    border-radius: 6px;
    background: #F7EAE6;
    color: #8F554D;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .8px;
}

.status-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 6px 9px;
    border-radius: 999px;
    font-size: 9px;
    font-weight: 900;
    white-space: nowrap;
}

.badge-verified {
    background: var(--sage);
    color: #435C45;
}

.badge-pending {
    background: var(--gold);
    color: #795B2D;
}

.badge-rejected {
    background: #EBCDC8;
    color: #793F39;
}

.badge-unknown {
    background: #E9E0D8;
    color: #65544D;
}

.provider-details {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px 10px;
    padding: 15px 0;
}

.detail-item {
    min-width: 0;
}

.detail-item.wide {
    grid-column: 1 / -1;
}

.detail-item small {
    display: block;
    margin-bottom: 4px;
    color: var(--muted);
    font-size: 8px;
    font-weight: 900;
    letter-spacing: .8px;
    text-transform: uppercase;
}

.detail-item span {
    display: block;
    color: var(--brown-soft);
    font-size: 11px;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.detail-item span i {
    margin-right: 5px;
    color: var(--blue);
}

.provider-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    padding-top: 12px;
    border-top: 1px solid #EEE5DE;
}

.btn-approve,
.btn-reject {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    min-height: 34px;
    padding: 7px 12px;
    border: 0;
    border-radius: 8px;
    font-family: 'Nunito', sans-serif;
    font-size: 10px;
    font-weight: 900;
    white-space: nowrap;
    transition: .2s;
}

.btn-approve {
    background: var(--sage);
    color: #435C45;
}

.btn-approve:hover {
    background: #C9D9C4;
    color: #354B36;
}

.btn-reject {
    background: #F4E1DE;
    color: #914E48;
}

.btn-reject:hover {
    background: #EBCDC8;
    color: #793F39;
}

.no-action {
    color: var(--muted);
    font-size: 10px;
    font-weight: 700;
}

/* EMPTY STATE */

.empty-state {
    grid-column: 1 / -1;
    padding: 55px 20px;
    border: 1px dashed #C8D9E8;
    border-radius: 14px;
    background: var(--paper);
    text-align: center;
}

.empty-state i {
    display: block;
    margin-bottom: 12px;
    color: var(--blue);
    font-size: 32px;
}

.empty-state strong {
    display: block;
    margin-bottom: 5px;
    color: var(--brown);
    font-family: 'Playfair Display', serif;
    font-size: 18px;
}

.empty-state p {
    margin: 0;
    color: var(--muted);
    font-size: 11px;
}

/* FOOTER: MATCHES MANAGE USERS */

.footer-note {
    display: block;
    width: 100%;
    margin: 0;
    padding: 15px 0 8px;
    border-top: 1px solid var(--line);
    color: var(--muted);
    font-family: 'Nunito', sans-serif;
    font-size: 10px;
    font-weight: 400;
    letter-spacing: .7px;
    line-height: 1.5;
    text-align: center;
}

/* RESPONSIVE */

@media (max-width: 1100px) {
    .admin-topbar {
        padding-right: 3%;
        padding-left: 3%;
        gap: 12px;
    }

    .admin-navlinks {
        gap: 13px;
    }

    .overview {
        grid-template-columns: repeat(3, 1fr);
    }

    .overview-total {
        grid-column: 1 / -1;
    }

    .workspace {
        grid-template-columns: 245px minmax(0, 1fr);
    }
}

@media (max-width: 850px) {
    .admin-topbar {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        padding: 11px 18px;
    }

    .admin-navlinks {
        order: 3;
        width: 100%;
        justify-content: center;
        flex-wrap: wrap;
        gap: 12px 20px;
        padding: 5px 0 3px;
    }

    .admin-navright {
        margin-left: auto;
    }

    .workspace {
        grid-template-columns: 1fr;
    }

    .filter-panel {
        position: static;
    }

    .provider-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 600px) {
    .admin-brand span {
        font-size: 30px;
    }

    .admin-navlinks {
        gap: 10px 14px;
    }

    .admin-navlinks a {
        font-size: 9px;
    }

    .admin-navright {
        gap: 4px;
    }

    .page-shell {
        width: 92%;
        padding-top: 29px;
    }

    .page-intro {
        align-items: flex-start;
        flex-direction: column;
    }

    .intro-mark {
        font-size: 10px;
    }

    .overview {
        grid-template-columns: 1fr 1fr;
        gap: 9px;
    }

    .overview-total {
        grid-column: 1 / -1;
    }

    .overview-stat {
        min-height: 94px;
        padding: 14px;
    }

    .overview-stat strong {
        font-size: 25px;
    }

    .provider-grid {
        grid-template-columns: 1fr;
    }

    .results-head {
        align-items: flex-start;
    }

    .provider-details {
        gap: 10px;
    }

    .filter-panel {
        padding: 17px;
    }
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

</style>

    <style id="easehome-pastel-page-background">
        body {
            position: relative;
            isolation: isolate;
            background: #F4EEE7 !important;
        }

        body::before {
            content: "";
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            background:
                radial-gradient(ellipse 46% 42% at 2% 8%,
                    rgba(231, 201, 197, .72) 0%,
                    rgba(231, 201, 197, .38) 38%,
                    transparent 76%),
                radial-gradient(ellipse 43% 44% at 98% 12%,
                    rgba(190, 211, 192, .72) 0%,
                    rgba(220, 231, 216, .42) 42%,
                    transparent 78%),
                radial-gradient(ellipse 48% 45% at 0% 92%,
                    rgba(183, 205, 224, .68) 0%,
                    rgba(200, 217, 232, .36) 42%,
                    transparent 78%),
                radial-gradient(ellipse 46% 42% at 100% 94%,
                    rgba(231, 201, 197, .56) 0%,
                    rgba(231, 201, 197, .28) 42%,
                    transparent 78%),
                #F4EEE7;
        }

        .page-shell {
            position: relative;
            z-index: 1;
        }
    </style>


<style id="manage-providers-layout-redesign">
/* Redesigned page composition: hero, compact stats, horizontal filters, directory cards */
.page-shell {
    width: min(1360px, 92%);
    padding: 34px 0 34px;
}

.page-intro {
    position: relative;
    isolation: isolate;
    align-items: center;
    min-height: 190px;
    padding: 34px 38px;
    margin: 0 0 22px;
    overflow: hidden;
    border: 1px solid rgba(75,42,36,.12);
    border-radius: 24px;
    background: linear-gradient(112deg, #4B2A24 0%, #65483F 62%, #49677F 125%);
    box-shadow: 0 16px 34px rgba(75,42,36,.13);
}
.page-intro::after {
    content: "";
    position: absolute;
    z-index: -1;
    width: 300px;
    height: 300px;
    right: 11%;
    top: -165px;
    border: 1px solid rgba(255,252,248,.16);
    border-radius: 50%;
    box-shadow: 0 0 0 28px rgba(255,252,248,.035), 0 0 0 58px rgba(255,252,248,.025);
}
.page-intro > div:first-child { max-width: 760px; }
.page-intro .eyebrow { color: #E8C9C3; letter-spacing: 2px; }
.page-intro .eyebrow:before { background: #E8C9C3; }
.page-intro h1 {
    color: #FFFCF8;
    font-size: clamp(30px, 3.3vw, 43px);
    letter-spacing: -.8px;
}
.page-intro h1 > i { color: #DCE7D8; }
.page-intro p {
    max-width: 620px;
    margin-top: 10px;
    color: rgba(255,252,248,.78);
    font-size: 13px;
    line-height: 1.7;
}
.intro-mark {
    position: relative;
    z-index: 1;
    padding: 12px 16px;
    border: 1px solid rgba(255,252,248,.24);
    background: rgba(255,252,248,.12);
    color: #FFFCF8;
    backdrop-filter: blur(8px);
}
.intro-mark i { color: #DCE7D8; }

.alert { box-shadow: 0 5px 16px rgba(75,42,36,.06); }

/* A more balanced overview strip */
.overview {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}
.overview-total, .overview-stat {
    min-height: 122px;
    padding: 21px 22px;
    border-radius: 18px;
    box-shadow: 0 7px 20px rgba(75,42,36,.045);
}
.overview-total {
    background: linear-gradient(135deg, #4B2A24, #76564B);
}
.overview-total strong { font-size: 39px; }
.overview-total i { font-size: 43px; color: #E7C9C5; }
.overview-stat { border-color: rgba(227,213,204,.9); }
.overview-stat strong { font-size: 34px; }
.overview-stat .stat-icon {
    width: 43px; height: 43px; border-radius: 14px; font-size: 18px;
}

/* Search becomes a full-width toolbar above the provider directory */
.workspace {
    display: flex;
    flex-direction: column;
    gap: 22px;
}
.filter-panel {
    position: static;
    width: 100%;
    padding: 22px 24px 18px;
    border-radius: 19px;
    box-shadow: 0 8px 24px rgba(75,42,36,.055);
}
.filter-panel h2 { font-size: 23px; }
.filter-panel > p { margin: 5px 0 17px; font-size: 12px; }
.filter-panel form {
    display: grid;
    grid-template-columns: minmax(260px, 1.6fr) minmax(190px, .9fr) auto auto;
    align-items: end;
    gap: 13px;
}
.filter-panel form .mb-3 { margin-bottom: 0 !important; }
.form-control, .form-select {
    min-height: 46px;
    border-radius: 11px;
    background: #FFFDFC;
}
.btn-search {
    width: auto;
    min-width: 145px;
    min-height: 46px;
    margin: 0;
    padding: 0 19px;
    border-radius: 11px;
    background: #4B2A24;
}
.reset-link {
    min-height: 46px;
    margin: 0;
    padding: 0 8px;
    white-space: nowrap;
}
.filter-divider { margin: 15px 0 12px; }
.filter-hint {
    align-items: center;
    padding: 10px 13px;
    border-radius: 10px;
    background: #F2F5F1;
    color: #647361;
    font-size: 11px;
}
.filter-hint i { color: #71896D; }

/* Directory heading and three-column profile cards */
.results-area { width: 100%; }
.results-head {
    margin: 0 0 15px;
    padding: 0 2px;
}
.results-head h2 { font-size: 25px; }
.results-head p { font-size: 12px; }
.result-count {
    padding: 9px 14px;
    border: 1px solid #D9E4EC;
    background: #EEF3F7;
    font-size: 11px;
}
.provider-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
}
.provider-card {
    display: flex;
    flex-direction: column;
    min-height: 100%;
    padding: 19px;
    border: 1px solid rgba(227,213,204,.95);
    border-radius: 18px;
    box-shadow: 0 7px 20px rgba(75,42,36,.055);
}
.provider-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 14px 28px rgba(75,42,36,.10);
}
.provider-top {
    align-items: center;
    min-height: 67px;
    padding-bottom: 15px;
}
.avatar {
    flex-basis: 49px;
    width: 49px;
    height: 49px;
    border-radius: 16px;
    background: linear-gradient(145deg, #EAF0F4, #DCE7D8);
    color: #4B2A24;
    font-size: 19px;
}
.provider-identity h3 { font-size: 14px; line-height: 1.4; }
.status-badge { padding: 7px 10px; font-size: 9px; }
.provider-details {
    flex: 1;
    gap: 13px 11px;
    padding: 17px 0;
}
.detail-item {
    padding: 9px 10px;
    border-radius: 10px;
    background: #F8F4EF;
}
.detail-item.wide { grid-column: 1 / -1; }
.detail-item small { font-size: 8px; letter-spacing: .9px; }
.detail-item span { font-size: 11px; line-height: 1.5; }
.detail-item span i { color: #7892A8; }
.provider-actions {
    min-height: 48px;
    margin-top: auto;
    padding-top: 13px;
}
.provider-actions form { flex: 1; }
.btn-approve, .btn-reject {
    width: 100%;
    min-height: 39px;
    border-radius: 10px;
    font-size: 11px;
}
.no-action {
    display: inline-flex;
    align-items: center;
    min-height: 36px;
    padding: 0 11px;
    border-radius: 9px;
    background: #F2F5F1;
    color: #647361;
}
.empty-state {
    padding: 65px 20px;
    border-radius: 18px;
    box-shadow: 0 7px 20px rgba(75,42,36,.04);
}
.footer-note {
    margin-top: 30px;
    padding: 17px 0 4px;
    border-top: 1px solid rgba(227,213,204,.85);
    color: #88756E;
    text-align: center;
    font-size: 10px;
    letter-spacing: .25px;
}

/* Responsive layout */
@media (max-width: 1100px) {
    .provider-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .filter-panel form {
        grid-template-columns: minmax(220px, 1.3fr) minmax(180px, 1fr);
    }
    .btn-search { width: 100%; }
    .reset-link { justify-content: flex-start; }
}
@media (max-width: 760px) {
    .page-shell { width: min(94%, 620px); padding-top: 24px; }
    .page-intro {
        align-items: flex-start;
        flex-direction: column;
        min-height: 0;
        padding: 27px 23px;
        border-radius: 19px;
    }
    .intro-mark { font-size: 10px; }
    .overview { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .overview-total { grid-column: 1 / -1; }
    .filter-panel { padding: 19px; }
    .filter-panel form { grid-template-columns: 1fr; gap: 12px; }
    .btn-search { width: 100%; }
    .reset-link { justify-content: center; }
    .provider-grid { grid-template-columns: 1fr; }
}
@media (max-width: 420px) {
    .overview-stat { padding: 14px; }
    .overview-stat strong { font-size: 28px; }
    .provider-card { padding: 16px; }
    .provider-top { flex-wrap: wrap; }
}
</style>


<style id="manage-providers-hero-slightly-smaller">
/* Slightly reduce the hero banner without changing its visual style */
.page-intro {
    min-height: 168px !important;
    padding: 27px 32px !important;
    margin-bottom: 19px !important;
}
.page-intro h1 {
    font-size: clamp(28px, 3vw, 39px) !important;
}
.page-intro p {
    margin-top: 7px !important;
}
.intro-mark {
    padding: 10px 14px !important;
    font-size: 10px !important;
}
@media (max-width: 760px) {
    .page-intro {
        min-height: 0 !important;
        padding: 23px 20px !important;
    }
}
</style>


<style id="manage-providers-hero-footer-spacing">
/* Slightly reduce the hero banner once more */
.page-intro {
    min-height: 145px !important;
    padding: 23px 30px !important;
    margin-bottom: 17px !important;
    border-radius: 21px !important;
}
.page-intro h1 {
    font-size: clamp(27px, 2.9vw, 37px) !important;
}
.page-intro p {
    margin-top: 7px !important;
    font-size: 12px !important;
    line-height: 1.55 !important;
}
.intro-mark {
    padding: 9px 13px !important;
    font-size: 10px !important;
}

/* Remove the excessive blank area beneath the page content */
.page-shell {
    padding-bottom: 10px !important;
}
.footer-note {
    margin-top: 16px !important;
    padding: 11px 0 8px !important;
}
html, body {
    min-height: 100%;
}
@media (max-width: 760px) {
    .page-intro {
        min-height: 0 !important;
        padding: 21px 19px !important;
        margin-bottom: 15px !important;
    }
    .page-shell {
        padding-bottom: 8px !important;
    }
}
</style>


<style id="provider-directory-card-color-enhancement">
/* Soft colour accents for provider directory cards */
.provider-card {
    background: linear-gradient(145deg, #FFFCF8 0%, #FFF9F6 100%) !important;
    border: 1px solid #E5D4CB !important;
    border-top: 4px solid #7892A8 !important;
    box-shadow: 0 7px 19px rgba(75,42,36,.055) !important;
}
.provider-card:nth-child(4n+2) {
    border-top-color: #B77D78 !important;
    background: linear-gradient(145deg, #FFFCF8 0%, #FFF8F7 100%) !important;
}
.provider-card:nth-child(4n+3) {
    border-top-color: #8CA184 !important;
    background: linear-gradient(145deg, #FFFCF8 0%, #F8FBF6 100%) !important;
}
.provider-card:nth-child(4n+4) {
    border-top-color: #C3A36E !important;
    background: linear-gradient(145deg, #FFFCF8 0%, #FFFBF2 100%) !important;
}
.provider-card:hover {
    border-color: #C8D9E8 !important;
    box-shadow: 0 12px 25px rgba(75,42,36,.09) !important;
}
.provider-card:nth-child(4n+2):hover { border-color: #E7C9C5 !important; }
.provider-card:nth-child(4n+3):hover { border-color: #DCE7D8 !important; }
.provider-card:nth-child(4n+4):hover { border-color: #F0E3C9 !important; }

.provider-card .avatar {
    background: linear-gradient(145deg, #E7EFF3, #DCE7D8) !important;
    color: #4B2A24 !important;
    box-shadow: inset 0 0 0 1px rgba(75,42,36,.04);
}
.provider-card:nth-child(4n+2) .avatar {
    background: linear-gradient(145deg, #F5E5E2, #E7C9C5) !important;
}
.provider-card:nth-child(4n+3) .avatar {
    background: linear-gradient(145deg, #EAF0E5, #DCE7D8) !important;
}
.provider-card:nth-child(4n+4) .avatar {
    background: linear-gradient(145deg, #F7EEDB, #F0E3C9) !important;
}

.provider-card .detail-item {
    background: #F0F4F6 !important;
    border: 1px solid rgba(120,146,168,.09);
}
.provider-card .detail-item:nth-child(2n) {
    background: #F5F1EC !important;
}
.provider-card .detail-item.wide {
    background: #F1F5EF !important;
}
.provider-card .detail-item small {
    color: #7D7069 !important;
}
.provider-card .detail-item span i {
    color: #66859C !important;
}
.provider-card .provider-top,
.provider-card .provider-actions {
    border-color: #E9DED6 !important;
}
.provider-card .status-badge.badge-verified {
    background: #DCE7D8 !important;
    color: #435C45 !important;
}
.provider-card .status-badge.badge-pending {
    background: #F0E3C9 !important;
    color: #795B2D !important;
}
.provider-card .status-badge.badge-rejected {
    background: #EBCDC8 !important;
    color: #793F39 !important;
}
.provider-card .no-action {
    background: #EAF1E8 !important;
    color: #5D7358 !important;
    border-radius: 10px;
}
</style>



<style id="easehome-matching-dashboard-footer">
/* Match the reduced-spacing footer used on Manage Users and Manage Providers */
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
    margin: 64px 0 0 !important;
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
        margin-top: 48px !important;
    }
}
</style>


<style id="manage-providers-footer-card-gap">
/* Give the provider cards a little more breathing room before the footer. */
.footer-note {
    margin-top: 38px !important;
}
@media (max-width: 760px) {
    .footer-note { margin-top: 30px !important; }
}
</style>


<style id="manage-providers-full-complaints-theme">
:root{--eh-cream:#F1E9E1;--eh-paper:#FFFCF8;--eh-brown:#4B2A24;--eh-brown-soft:#65483F;--eh-muted:#88756E;--eh-blue:#7892A8;--eh-blue-deep:#49677F;--eh-pink:#E7C9C5;--eh-line:#E3D5CC;--eh-sage:#DCE7D8;--eh-gold:#F0E3C9}
html,body{background:#F1E9E1!important;color:#65483F!important;font-family:'Nunito',sans-serif!important}
body{background-image:radial-gradient(circle at 92% 9%,rgba(120,146,168,.16),transparent 25%),radial-gradient(circle at 5% 34%,rgba(231,201,197,.22),transparent 23%)!important}
/* Announcement and navigation */
.announcement-bar,.admin-announcement{background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F)!important;color:#FFF9F2!important}
.announcement-bar i,.admin-announcement i{color:#DCEAF5!important}
.admin-topbar{background:#FFFCF8!important;border-bottom:1px solid #E3D5CC!important;box-shadow:none!important}
.admin-brand,.admin-brand span,.admin-brand i{color:#4B2A24!important}
.admin-navlinks a{color:#4B2A24!important}
.admin-navlinks a:hover,.admin-navlinks a.active{color:#49677F!important}
.admin-navlinks a.active:after{background:#7892A8!important}
.admin-navright a{background:#E7C9C5!important;color:#4B2A24!important}
.admin-navright a:hover{background:#C8D9E8!important}
/* Page canvas and complaints-style light hero */
.page-shell{color:#65483F!important}
.page-intro{background:radial-gradient(circle at 9% 18%,rgba(231,201,197,.52),transparent 25%),radial-gradient(circle at 91% 12%,rgba(200,217,232,.62),transparent 29%),linear-gradient(112deg,#FFFCF8 0%,#F8F0EA 52%,#EDF3F6 100%)!important;border:1px solid #DCCBC1!important;border-radius:18px!important;box-shadow:0 12px 30px rgba(75,42,36,.075),inset 0 3px 0 #E7C9C5!important;color:#4B2A24!important}
.page-intro:after{border-color:rgba(73,103,127,.25)!important;box-shadow:0 0 0 20px rgba(120,146,168,.07),0 0 0 40px rgba(120,146,168,.045),0 0 0 68px rgba(120,146,168,.025)!important}
.page-intro .eyebrow{color:#49677F!important}.page-intro .eyebrow:before{background:#C58F87!important}
.page-intro h1{color:#4B2A24!important}.page-intro h1>i{color:#7892A8!important}
.page-intro p{color:#88756E!important}.intro-mark{background:rgba(255,252,248,.82)!important;border:1px solid #E4C9C2!important;color:#65483F!important;box-shadow:0 4px 12px rgba(75,42,36,.045)!important}.intro-mark i{color:#B77C74!important}
/* Feedback messages */
.alert{border:0!important;border-radius:12px!important;box-shadow:0 5px 14px rgba(75,42,36,.045)!important}
.alert-success{background:#DCE7D8!important;color:#435C45!important}.alert-danger{background:#EBCDC8!important;color:#793F39!important}.alert-warning{background:#F0E3C9!important;color:#795B2D!important}
/* Summary cards use the complaints palette */
.overview{gap:14px!important}
.overview-total,.overview-stat{border:1px solid #E1D2C8!important;border-radius:16px!important;box-shadow:0 7px 18px rgba(75,42,36,.065)!important}
.overview-total{background:linear-gradient(135deg,#4B2A24,#76564B)!important;color:#FFFCF8!important}
.overview-total small,.overview-total strong,.overview-total p{color:#FFFCF8!important}.overview-total i{color:#E7C9C5!important}
.overview-stat{background:#FFFCF8!important;color:#4B2A24!important}
.overview-stat.pending{border-top:3px solid #C58F87!important}.overview-stat.verified{border-top:3px solid #879B80!important}.overview-stat.rejected{border-top:3px solid #7892A8!important}
.overview-stat small{color:#88756E!important}.overview-stat strong{color:#4B2A24!important}
.overview-stat .stat-icon{border-radius:13px!important}
.overview-stat.pending .stat-icon{background:#F5E8E4!important;color:#A95F55!important}
.overview-stat.verified .stat-icon{background:#E5EDE1!important;color:#526B50!important}
.overview-stat.rejected .stat-icon{background:#EAF1F6!important;color:#49677F!important}
/* Search and filter workspace */
.filter-panel{background:linear-gradient(135deg,#FFFCF8,#F9F6F2)!important;border:1px solid #E1D2C8!important;border-top:3px solid #7892A8!important;border-radius:16px!important;box-shadow:0 8px 22px rgba(75,42,36,.065)!important}
.panel-kicker{color:#49677F!important}.filter-panel h2{color:#4B2A24!important}.filter-panel>p{color:#907C73!important}
.form-label{color:#65483F!important}.form-control,.form-select{border-color:#D8C9BF!important;background:#FBF7F2!important;color:#4B2A24!important;border-radius:10px!important}
.form-control:focus,.form-select:focus{border-color:#7892A8!important;background:#fff!important;box-shadow:0 0 0 3px rgba(73,103,127,.13)!important}
.form-control::placeholder{color:#A79B96!important}
.btn-search{background:linear-gradient(110deg,#4B2A24,#65483F)!important;color:#fff!important;border:0!important;box-shadow:0 4px 10px rgba(75,42,36,.15)!important}.btn-search:hover{background:#49677F!important}
.reset-link{color:#49677F!important}.filter-divider{border-color:#E3D5CC!important}.filter-hint{background:#F2F5F1!important;color:#647361!important;border-radius:10px!important}.filter-hint i{color:#71896D!important}
/* Provider directory cards */
.results-head{border-bottom-color:#E3D5CC!important}.results-head h2{color:#4B2A24!important}.results-head p{color:#907C73!important}
.result-count{background:#EAF1F6!important;border:1px solid #CADBE6!important;color:#49677F!important;border-radius:999px!important}
.provider-card{background:linear-gradient(135deg,#FFFCF8 0%,#F9F6F2 100%)!important;border:1px solid #E1D2C8!important;border-left:4px solid #7892A8!important;border-radius:15px!important;box-shadow:0 7px 18px rgba(75,42,36,.065)!important}
.provider-card:nth-child(4n+2){border-left-color:#C58F87!important}.provider-card:nth-child(4n+3){border-left-color:#879B80!important}.provider-card:nth-child(4n+4){border-left-color:#D3B27A!important}
.provider-card:hover{background:#FFFCF8!important;border-color:#DCCBC1!important;box-shadow:0 12px 22px rgba(75,42,36,.11)!important}
.avatar{background:#EAF1F6!important;border:1px solid #CADBE6!important;color:#49677F!important}
.provider-identity h3{color:#4B2A24!important}.provider-id{color:#88756E!important}
.status-badge{border-radius:999px!important}.badge-verified{background:#E5EDE1!important;color:#526B50!important;border:1px solid #D0DDCA!important}.badge-pending{background:#F5E8E4!important;color:#A95F55!important;border:1px solid #E5CEC5!important}.badge-rejected{background:#EAF1F6!important;color:#49677F!important;border:1px solid #CADBE6!important}.badge-unknown{background:#F3EAE3!important;color:#65483F!important;border:1px solid #E4D5CB!important}
.provider-details{border-top-color:#EEE4DC!important}.detail-item small{color:#88756E!important}.detail-item span{color:#65483F!important}.detail-item span i{color:#7892A8!important}
.provider-actions{border-top-color:#EEE4DC!important}.btn-approve{background:#E5EDE1!important;color:#526B50!important;border:1px solid #D0DDCA!important}.btn-approve:hover{background:#DCE7D8!important}.btn-reject{background:#F7E8E5!important;color:#914E48!important;border:1px solid #E8C9C2!important}.btn-reject:hover{background:#EBCDC8!important}.no-action{background:#F3EAE3!important;color:#88756E!important}
.empty-state{background:#FFFCF8!important;border:1px dashed #D8C9BF!important;border-radius:14px!important}.empty-state i{color:#7892A8!important}.empty-state strong{color:#4B2A24!important}.empty-state p{color:#88756E!important}
.footer-note,.footer{border-top-color:#DCCDC3!important;color:#8B776E!important;background:transparent!important}
@media(max-width:850px){.filter-panel{background:linear-gradient(135deg,#FFFCF8,#F9F6F2)!important}.overview-stat{background:#FFFCF8!important}}
@media(max-width:600px){.page-intro{background:linear-gradient(135deg,#FFFCF8,#F2F5F7)!important}}
</style>


<style id="manage-providers-bold-page-redesign">
/* Bold EaseHome pink-and-blue refresh. Provider profile cards remain unchanged. */
.page-intro {
    background:
        radial-gradient(circle at 86% 12%, rgba(255,255,255,.18), transparent 22%),
        linear-gradient(112deg, #B52E78 0%, #82418F 48%, #285B91 100%) !important;
    border: 1px solid rgba(255,255,255,.38) !important;
    box-shadow: 0 16px 34px rgba(91,45,112,.20) !important;
}
.page-intro::after {
    border-color: rgba(255,255,255,.34) !important;
    box-shadow: 0 0 0 28px rgba(255,255,255,.075), 0 0 0 58px rgba(255,255,255,.045) !important;
}
.page-intro .eyebrow,
.page-intro .eyebrow:before { color:#FFE0EF !important; background-color:#FFE0EF !important; }
.page-intro h1,
.page-intro h1 > i { color:#FFFFFF !important; }
.page-intro p { color:rgba(255,255,255,.92) !important; }
.intro-mark {
    background:rgba(25,42,76,.30) !important;
    border:1px solid rgba(255,255,255,.55) !important;
    color:#FFFFFF !important;
    box-shadow:0 5px 16px rgba(30,35,72,.12) !important;
}
.intro-mark i { color:#FFD7EA !important; }

/* Overview strip gets a more vivid colour rhythm. */
.overview-total {
    background:linear-gradient(135deg,#B52E78 0%,#803B83 58%,#496B9A 100%) !important;
    border-color:#A34483 !important;
    box-shadow:0 9px 22px rgba(143,54,123,.17) !important;
}
.overview-total i { color:#FFD6E9 !important; }
.overview-stat {
    background:linear-gradient(145deg,#FFFCF8,#F4F7FB) !important;
    border-color:#D8DDEB !important;
}
.overview-stat.pending { border-top:4px solid #D65A9A !important; }
.overview-stat.verified { border-top:4px solid #638DB8 !important; }
.overview-stat.rejected { border-top:4px solid #9272B5 !important; }
.overview-stat.pending .stat-icon { background:#F8E1ED !important; color:#B52E78 !important; }
.overview-stat.verified .stat-icon { background:#E1ECF6 !important; color:#376B9C !important; }
.overview-stat.rejected .stat-icon { background:#EEE5F5 !important; color:#79509B !important; }

/* Search/filter and directory headings use the same accent family. */
.filter-panel {
    border:1px solid #D9DCEB !important;
    border-top:4px solid #B52E78 !important;
    background:linear-gradient(135deg,#FFFCF8 0%,#F7F3FA 100%) !important;
    box-shadow:0 9px 24px rgba(73,73,119,.075) !important;
}
.panel-kicker,.reset-link { color:#A63C83 !important; }
.filter-panel h2,.form-label { color:#354F78 !important; }
.form-control:focus,.form-select:focus {
    border-color:#B85A9A !important;
    box-shadow:0 0 0 3px rgba(181,46,120,.13) !important;
}
.btn-search {
    background:linear-gradient(105deg,#B52E78,#496D9D) !important;
    box-shadow:0 5px 13px rgba(116,57,128,.18) !important;
}
.btn-search:hover { background:linear-gradient(105deg,#982363,#345A8A) !important; }
.filter-hint { background:#EEF3F9 !important; color:#536C8C !important; }
.filter-hint i { color:#B34C8D !important; }
.results-head h2 { color:#354F78 !important; }
.result-count {
    background:#F6E4EF !important;
    border:1px solid #E8C4D9 !important;
    color:#A23878 !important;
}
.empty-state { border-color:#D8B7D0 !important; background:#FFFCF8 !important; }
.empty-state i { color:#A94A91 !important; }

/* Notification dropdown: same size, alignment, empty state and blue-grey styling as Manage Users. */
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



<style id="manage-providers-hero-overview-new-colors">
/* New bold teal-and-blue palette for the hero and four overview cards only. */
.page-intro {
    background:
        radial-gradient(circle at 86% 12%, rgba(255,255,255,.18), transparent 22%),
        linear-gradient(112deg, #087E83 0%, #176C9A 52%, #263F78 100%) !important;
    border: 1px solid rgba(255,255,255,.42) !important;
    box-shadow: 0 16px 34px rgba(22,83,112,.22) !important;
}
.page-intro::after {
    border-color: rgba(255,255,255,.38) !important;
    box-shadow: 0 0 0 28px rgba(255,255,255,.085), 0 0 0 58px rgba(255,255,255,.05) !important;
}
.page-intro .eyebrow,
.page-intro .eyebrow:before { color:#D7FFF5 !important; background-color:#D7FFF5 !important; }
.page-intro h1,
.page-intro h1 > i { color:#FFFFFF !important; }
.page-intro p { color:rgba(255,255,255,.94) !important; }
.intro-mark {
    background:rgba(13,42,76,.34) !important;
    border:1px solid rgba(255,255,255,.58) !important;
    color:#FFFFFF !important;
    box-shadow:0 5px 16px rgba(12,38,70,.16) !important;
}
.intro-mark i { color:#BDF4E8 !important; }

/* Four overview cards: distinct saturated accents with readable contrast. */
.overview-total {
    background:linear-gradient(135deg,#087E83 0%,#176C9A 58%,#263F78 100%) !important;
    border-color:#176C9A !important;
    color:#FFFFFF !important;
    box-shadow:0 9px 22px rgba(22,83,112,.19) !important;
}
.overview-total small,
.overview-total strong,
.overview-total p { color:#FFFFFF !important; }
.overview-total i { color:#BDF4E8 !important; }
.overview-stat {
    background:linear-gradient(145deg,#FFFCF8 0%,#F2F7F8 100%) !important;
    border-color:#D5E2E7 !important;
}
.overview-stat.pending { border-top:4px solid #E39A36 !important; }
.overview-stat.verified { border-top:4px solid #159B83 !important; }
.overview-stat.rejected { border-top:4px solid #D66B63 !important; }
.overview-stat.pending .stat-icon { background:#FFF0D8 !important; color:#A96816 !important; }
.overview-stat.verified .stat-icon { background:#DDF4ED !important; color:#087E68 !important; }
.overview-stat.rejected .stat-icon { background:#FBE5E2 !important; color:#B64E48 !important; }
@media(max-width:600px) {
    .page-intro { background:linear-gradient(135deg,#087E83 0%,#176C9A 52%,#263F78 100%) !important; }
}
</style>


<style id="manage-providers-hero-eyebrow-line-fix">
/* Keep the eyebrow text visible; only its decorative pseudo-element gets a background. */
.page-intro .eyebrow {
    display: inline-flex !important;
    align-items: center !important;
    width: fit-content !important;
    max-width: 100% !important;
    gap: 10px !important;
    padding: 0 !important;
    background: transparent !important;
    color: #FFFFFF !important;
    -webkit-text-fill-color: #FFFFFF !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    letter-spacing: 1.7px !important;
    line-height: 1.4 !important;
    opacity: 1 !important;
    visibility: visible !important;
}
.page-intro .eyebrow::before {
    content: "" !important;
    display: inline-block !important;
    flex: 0 0 24px !important;
    width: 24px !important;
    min-width: 24px !important;
    max-width: 24px !important;
    height: 4px !important;
    min-height: 4px !important;
    background: #D7FFF5 !important;
    border: 0 !important;
}
</style>



<style id="manage-providers-decorative-page-background">
/* Add quiet decorative detail to the page canvas without covering or shifting content. */
body::before {
    background:
        radial-gradient(circle at 9% 13%, rgba(231,201,197,.58) 0 2px, transparent 3px),
        radial-gradient(circle at 13% 18%, rgba(120,146,168,.34) 0 3px, transparent 4px),
        radial-gradient(circle at 91% 22%, rgba(8,126,131,.22) 0 2px, transparent 3px),
        radial-gradient(circle at 87% 28%, rgba(38,63,120,.20) 0 4px, transparent 5px),
        radial-gradient(ellipse at 4% 8%, rgba(231,201,197,.54), transparent 27%),
        radial-gradient(ellipse at 96% 10%, rgba(120,146,168,.34), transparent 30%),
        radial-gradient(ellipse at 3% 92%, rgba(200,217,232,.48), transparent 28%),
        radial-gradient(ellipse at 98% 88%, rgba(220,231,216,.58), transparent 30%),
        repeating-linear-gradient(135deg, rgba(73,103,127,.025) 0 1px, transparent 1px 17px),
        #F1E9E1 !important;
}

/* Large faint corner rings create depth while staying behind the page panels. */
body::after {
    content: "";
    position: fixed;
    inset: 0;
    z-index: 0;
    pointer-events: none;
    opacity: .55;
    background:
        radial-gradient(circle at -2% 38%, transparent 0 78px, rgba(181,46,120,.10) 79px 80px, transparent 81px 108px, rgba(181,46,120,.07) 109px 110px, transparent 111px),
        radial-gradient(circle at 103% 72%, transparent 0 105px, rgba(38,91,145,.10) 106px 107px, transparent 108px 139px, rgba(8,126,131,.08) 140px 141px, transparent 142px);
}

.page-shell {
    position: relative;
    z-index: 1;
}

@media (max-width: 600px) {
    body::after { opacity: .3; }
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
        <a href="manage_users.php">Users</a>
        <a class="active" href="manage_providers.php">Providers</a>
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

<main class="page-shell">

    <section class="page-intro">
        <div>
            <div class="eyebrow">ADMINISTRATION / PROVIDER DIRECTORY</div>

            <h1>
                <i class="bi bi-people" aria-hidden="true"></i>
                Manage Providers
            </h1>

            <p>
                Review provider profiles, check service coverage and manage verification applications.
            </p>
        </div>

        <div class="intro-mark">
            <i class="bi bi-shield-check"></i>
            Provider verification workspace
        </div>
    </section>

    <?php if ($message !== ""): ?>

        <div class="alert alert-<?php echo e($message_type); ?> alert-dismissible fade show" role="alert">

            <?php echo e($message); ?>

            <button
                type="button"
                class="btn-close"
                data-bs-dismiss="alert"
                aria-label="Close">
            </button>

        </div>

    <?php endif; ?>

    <!-- PROVIDER OVERVIEW -->

    <section class="overview" aria-label="Provider overview">

        <div class="overview-total">
            <div>
                <small>Matching providers</small>

                <strong>
                    <?php echo number_format($total_providers); ?>
                </strong>

                <p>Based on your current search and filter</p>
            </div>

            <i class="bi bi-people-fill"></i>
        </div>

        <div class="overview-stat pending">
            <div>
                <small>Pending</small>
                <strong>
                    <?php echo number_format($status_counts["pending"]); ?>
                </strong>
            </div>

            <span class="stat-icon">
                <i class="bi bi-hourglass-split"></i>
            </span>
        </div>

        <div class="overview-stat verified">
            <div>
                <small>Verified</small>
                <strong>
                    <?php echo number_format($status_counts["verified"]); ?>
                </strong>
            </div>

            <span class="stat-icon">
                <i class="bi bi-patch-check"></i>
            </span>
        </div>

        <div class="overview-stat rejected">
            <div>
                <small>Rejected</small>
                <strong>
                    <?php echo number_format($status_counts["rejected"]); ?>
                </strong>
            </div>

            <span class="stat-icon">
                <i class="bi bi-x-circle"></i>
            </span>
        </div>

    </section>

    <!-- MAIN CONTENT -->

    <section class="workspace">

        <!-- SEARCH AND FILTER SIDEBAR -->

        <aside class="filter-panel">

            <div class="panel-kicker">Directory tools</div>

            <h2>Find a provider</h2>

            <p>
                Search by provider name, email address or service area.
                Narrow the directory by verification status.
            </p>

            <form method="GET" action="manage_providers.php">

                <div class="mb-3">
                    <label class="form-label" for="provider-search">
                        Search keyword
                    </label>

                    <input
                        id="provider-search"
                        type="text"
                        name="search"
                        class="form-control"
                        placeholder="Name, email or area..."
                        value="<?php echo e($search); ?>">
                </div>

                <div>
                    <label class="form-label" for="provider-status">
                        Verification status
                    </label>

                    <select
                        id="provider-status"
                        name="status"
                        class="form-select">

                        <option value="all" <?php echo $status_filter === "all" ? "selected" : ""; ?>>
                            All statuses
                        </option>

                        <option value="pending" <?php echo $status_filter === "pending" ? "selected" : ""; ?>>
                            Pending
                        </option>

                        <option value="verified" <?php echo $status_filter === "verified" ? "selected" : ""; ?>>
                            Verified
                        </option>

                        <option value="rejected" <?php echo $status_filter === "rejected" ? "selected" : ""; ?>>
                            Rejected
                        </option>

                    </select>
                </div>

                <button type="submit" class="btn-search">
                    <i class="bi bi-search me-1"></i>
                    Apply filters
                </button>

                <a href="manage_providers.php" class="reset-link">
                    <i class="bi bi-arrow-counterclockwise"></i>
                    Clear all filters
                </a>

            </form>

            <div class="filter-divider"></div>

            <div class="filter-hint">
                <i class="bi bi-info-circle"></i>

                <span>
                    Only pending provider applications can be approved or rejected.
                    Completed verification decisions remain visible in the directory.
                </span>
            </div>

        </aside>

        <!-- PROVIDER DIRECTORY -->

        <section class="results-area">

            <div class="results-head">

                <div>
                    <h2>Provider directory</h2>

                    <p>
                        Provider profiles and current verification status
                    </p>
                </div>

                <span class="result-count">
                    <?php echo number_format($total_providers); ?> results
                </span>

            </div>

            <div class="provider-grid">

                <?php if ($total_providers > 0): ?>

                    <?php while ($provider = $providers->fetch_assoc()): ?>

                        <?php
                            $provider_name = (string)($provider["full_name"] ?? "Provider");

                            $initials = strtoupper(substr(trim($provider_name), 0, 1));

                            $provider_status = (string)($provider["verification_status"] ?? "unknown");

                            $status_class = $provider_status === "verified"
                                ? "badge-verified"
                                : ($provider_status === "pending"
                                    ? "badge-pending"
                                    : ($provider_status === "rejected"
                                        ? "badge-rejected"
                                        : "badge-unknown"));
                        ?>

                        <article class="provider-card">

                            <div class="provider-top">

                                <div class="avatar">
                                    <?php echo e($initials); ?>
                                </div>

                                <div class="provider-identity">

                                    <h3>
                                        <?php echo e($provider_name); ?>
                                    </h3>

                                    <span class="provider-id">
                                        PRV-<?php echo str_pad((string)(int)$provider["provider_id"], 4, "0", STR_PAD_LEFT); ?>
                                    </span>

                                </div>

                                <span class="status-badge <?php echo e($status_class); ?>">

                                    <?php if ($provider_status === "verified"): ?>

                                        <i class="bi bi-check-circle-fill"></i>

                                    <?php elseif ($provider_status === "pending"): ?>

                                        <i class="bi bi-clock-fill"></i>

                                    <?php elseif ($provider_status === "rejected"): ?>

                                        <i class="bi bi-x-circle-fill"></i>

                                    <?php endif; ?>

                                    <?php echo e(ucfirst($provider_status)); ?>

                                </span>

                            </div>

                            <div class="provider-details">

                                <div class="detail-item wide">

                                    <small>Email address</small>

                                    <span>
                                        <i class="bi bi-envelope"></i>
                                        <?php echo e($provider["email"]); ?>
                                    </span>

                                </div>

                                <div class="detail-item">

                                    <small>Phone number</small>

                                    <span>
                                        <i class="bi bi-telephone"></i>
                                        <?php echo e($provider["phone_number"] ?? "Not provided"); ?>
                                    </span>

                                </div>

                                <div class="detail-item">

                                    <small>Availability</small>

                                    <span>
                                        <i class="bi bi-calendar-week"></i>
                                        <?php echo e($provider["availability"] ?? "Not specified"); ?>
                                    </span>

                                </div>

                                <div class="detail-item wide">

                                    <small>Service area</small>

                                    <span>
                                        <i class="bi bi-geo-alt"></i>
                                        <?php echo e($provider["service_area"] ?? "Not specified"); ?>
                                    </span>

                                </div>

                            </div>

                            <div class="provider-actions">

                                <?php if ($provider_status === "pending"): ?>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Approve this provider?');">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?php echo e($_SESSION["csrf_token"]); ?>">

                                        <input
                                            type="hidden"
                                            name="provider_id"
                                            value="<?php echo (int)$provider["provider_id"]; ?>">

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="approve">

                                        <button type="submit" class="btn-approve">
                                            <i class="bi bi-check-lg"></i>
                                            Approve
                                        </button>

                                    </form>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Reject this provider?');">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?php echo e($_SESSION["csrf_token"]); ?>">

                                        <input
                                            type="hidden"
                                            name="provider_id"
                                            value="<?php echo (int)$provider["provider_id"]; ?>">

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="reject">

                                        <button type="submit" class="btn-reject">
                                            <i class="bi bi-x-lg"></i>
                                            Reject
                                        </button>

                                    </form>

                                <?php else: ?>

                                    <span class="no-action">
                                        <i class="bi bi-check2-circle me-1"></i>
                                        No action required
                                    </span>

                                <?php endif; ?>

                            </div>

                        </article>

                    <?php endwhile; ?>

                <?php else: ?>

                    <div class="empty-state">

                        <i class="bi bi-search"></i>

                        <strong>No providers found</strong>

                        <p>
                            Try changing your search keyword or verification filter.
                        </p>

                    </div>

                <?php endif; ?>

            </div>

        </section>

    </section>

    <!-- FOOTER -->

    <footer class="footer">EaseHome Administrator Panel · Home maintenance, made easier. ♡</footer>

</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$stmt->close();
$conn->close();
?>
