
<?php
session_start();

require_once "../config/database.php";

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "provider"
) {
    header("Location: ../login.php");
    exit();
}

$user_id = (int)$_SESSION["user_id"];
$provider_name = $_SESSION["full_name"] ?? "A service provider";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Get provider information
$stmt = $conn->prepare("
    SELECT provider_id, verification_status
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

if ($provider["verification_status"] !== "verified") {
    die("Your account must be verified before submitting quotations.");
}

// Get request ID
$request_id = filter_input(INPUT_GET, "request_id", FILTER_VALIDATE_INT);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $request_id = filter_input(INPUT_POST, "request_id", FILTER_VALIDATE_INT);
}

if (!$request_id || $request_id <= 0) {
    die("Invalid service request.");
}

// Retrieve service request and customer user ID
$stmt = $conn->prepare("
    SELECT
        sr.request_id,
        sr.description,
        sr.location,
        sr.preferred_date,
        sr.status,
        sc.category_name,
        u.user_id AS customer_user_id
    FROM service_requests sr
    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id
    INNER JOIN provider_services ps
        ON sr.category_id = ps.category_id
    INNER JOIN customer c
        ON sr.customer_id = c.customer_id
    INNER JOIN user u
        ON c.user_id = u.user_id
    WHERE sr.request_id = ?
    AND ps.provider_id = ?
    AND sr.status = 'pending'
    LIMIT 1
");

$stmt->bind_param("ii", $request_id, $provider_id);
$stmt->execute();

$request = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$request) {
    die("Service request is unavailable or does not match your service categories.");
}

$customer_user_id = (int)$request["customer_user_id"];
$error = "";

// Load the provider's notification count and latest notifications for the header dropdown.
$count_stmt = $conn->prepare("
    SELECT COUNT(*) AS unread_count
    FROM notifications
    WHERE user_id = ? AND is_read = 0
");
$count_stmt->bind_param("i", $user_id);
$count_stmt->execute();
$unread_notifications = (int)($count_stmt->get_result()->fetch_assoc()["unread_count"] ?? 0);
$count_stmt->close();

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

// Handle marking a notification as read without triggering quotation submission.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_notification"])) {
    $notification_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $notification_token)) {
        die("Invalid request. Please refresh the page.");
    }

    $notification_id = (int)($_POST["notification_id"] ?? 0);

    if ($notification_id > 0) {
        $notification_update = $conn->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE notification_id = ? AND user_id = ?
        ");
        $notification_update->bind_param("ii", $notification_id, $user_id);
        $notification_update->execute();
        $notification_update->close();
    }

    header("Location: create_quotation.php?request_id=" . $request_id);
    exit();
}

// Handle quotation submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf_token = $_POST["csrf_token"] ?? "";
    $amount = filter_input(INPUT_POST, "amount", FILTER_VALIDATE_FLOAT);

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {

        $error = "Invalid form submission. Please try again.";

    } elseif ($amount === false || $amount === null || $amount <= 0 || $amount > 99999999.99) {

        $error = "Please enter a valid quotation amount.";

    } else {

        // Check existing quotation
        $stmt = $conn->prepare("
            SELECT quotation_id
            FROM quotations
            WHERE request_id = ?
            AND provider_id = ?
        ");

        $stmt->bind_param("ii", $request_id, $provider_id);
        $stmt->execute();

        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {

            $error = "You have already submitted a quotation for this request.";

        } else {

            // Save quotation and notification together
            $conn->begin_transaction();

            try {

                // Insert quotation
                $stmt = $conn->prepare("
                    INSERT INTO quotations
                        (request_id, provider_id, amount, status)
                    VALUES (?, ?, ?, 'pending')
                ");

                $stmt->bind_param(
                    "iid",
                    $request_id,
                    $provider_id,
                    $amount
                );

                if (!$stmt->execute()) {
                    throw new Exception("Unable to save quotation.");
                }

                $stmt->close();

                // Prepare notification message
                $category_name = $request["category_name"];

                $notification_title = "New Quotation Received";

                $notification_message =
                    "A provider has submitted a quotation for your " .
                    $category_name .
                    " service request.";

                $notification_type = "quotation";

                // Insert notification for customer
                $notification_stmt = $conn->prepare("
                    INSERT INTO notifications
                        (user_id, title, message, type, related_id)
                    VALUES (?, ?, ?, ?, ?)
                ");

                $notification_stmt->bind_param(
                    "isssi",
                    $customer_user_id,
                    $notification_title,
                    $notification_message,
                    $notification_type,
                    $request_id
                );

                if (!$notification_stmt->execute()) {
                    throw new Exception("Unable to create customer notification.");
                }

                $notification_stmt->close();

                // Save both records
                $conn->commit();

                header("Location: service_requests.php?success=quotation_submitted");
                exit();

            } catch (Throwable $e) {

                $conn->rollback();

                if (isset($stmt) && $stmt instanceof mysqli_stmt) {
                    $stmt->close();
                }

                if (isset($notification_stmt) && $notification_stmt instanceof mysqli_stmt) {
                    $notification_stmt->close();
                }

                $error = "Unable to submit quotation. Please try again.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Create Quotation | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link rel="stylesheet" href="../assets/css/style.css">

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800;900;1000&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

    <style>
    :root {
        --eh-cream: #F4EEE7;
        --eh-paper: #FFFCF8;
        --eh-burgundy: #4B2A24;
        --eh-blue: #49677F;
        --eh-muted: #88756E;
        --eh-border: #E3D5CC;
        --eh-sage: #E9EEDC;
        --eh-pink: #F6EAE5;
        --eh-soft-blue: #EAF0F4;
    }

    body {
        min-height: 100vh;
        background: var(--eh-cream);
        color: var(--eh-burgundy);
        font-family: 'Nunito', 'Segoe UI', sans-serif;
    }

    .navbar {
        min-height: 72px;
        background: rgba(255,252,248,.96) !important;
        border-bottom: 1px solid var(--eh-border);
        box-shadow: 0 4px 16px rgba(75,42,36,.045) !important;
    }

    .navbar-brand {
        color: var(--eh-burgundy) !important;
        font-size: 19px;
        letter-spacing: -.3px;
    }

    .navbar-brand i { color: var(--eh-blue); }

    .main-content {
        max-width: 1120px;
        margin: 0 auto;
        padding-top: 42px !important;
        padding-bottom: 60px !important;
    }

    .back-link {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 14px;
        border: 1px solid var(--eh-border);
        border-radius: 999px;
        background: var(--eh-paper);
        color: var(--eh-blue);
        font-size: 11px;
        font-weight: 900;
        text-decoration: none;
        transition: .2s ease;
    }

    .back-link:hover {
        background: var(--eh-soft-blue);
        color: var(--eh-burgundy);
        transform: translateY(-1px);
    }

    .page-heading {
        margin: 26px 0 25px;
    }

    .eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 9px;
        margin-bottom: 10px;
        color: var(--eh-blue);
        font-size: 9px;
        font-weight: 1000;
        letter-spacing: 1.6px;
        text-transform: uppercase;
    }

    .eyebrow::before {
        content: "";
        width: 27px;
        height: 1px;
        background: #9DB7C9;
    }

    .page-title {
        margin: 0;
        color: var(--eh-burgundy);
        font-family: 'Playfair Display', Georgia, serif;
        font-size: clamp(32px,4vw,43px);
        font-weight: 700;
        letter-spacing: -.7px;
    }

    .page-subtitle {
        margin: 8px 0 0;
        color: var(--eh-muted);
        font-size: 13px;
    }

    .request-card,
    .quotation-form-card {
        overflow: hidden;
        border: 1px solid var(--eh-border);
        border-radius: 22px;
        background: var(--eh-paper);
        box-shadow: 0 10px 28px rgba(75,42,36,.055);
    }

    .card-heading {
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 22px 25px;
        border-bottom: 1px solid #EEE5DE;
        background: linear-gradient(100deg,#FFFCF8,#F5F8FA);
    }

    .heading-icon {
        display: inline-flex;
        flex: 0 0 42px;
        align-items: center;
        justify-content: center;
        width: 42px;
        height: 42px;
        border: 1px solid #D7E3EA;
        border-radius: 13px;
        background: var(--eh-soft-blue);
        color: var(--eh-blue);
        font-size: 18px;
    }

    .card-heading h2 {
        margin: 0;
        color: var(--eh-burgundy);
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 20px;
        font-weight: 700;
    }

    .card-heading p {
        margin: 3px 0 0;
        color: var(--eh-muted);
        font-size: 10px;
    }

    .request-card-body { padding: 25px; }

    .request-meta-grid {
        display: grid;
        grid-template-columns: repeat(2,minmax(0,1fr));
        gap: 13px;
    }

    .request-meta-item {
        min-width: 0;
        padding: 15px 16px;
        border: 1px solid #EAE1D9;
        border-radius: 14px;
        background: #FFFEFC;
    }

    .request-meta-item.description {
        grid-column: 1 / -1;
        background: #F8FAFB;
        border-color: #DDE7ED;
    }

    .detail-label {
        display: block;
        margin-bottom: 7px;
        color: var(--eh-muted);
        font-size: 9px;
        font-weight: 1000;
        letter-spacing: .9px;
        text-transform: uppercase;
    }

    .detail-value {
        margin: 0;
        color: var(--eh-burgundy);
        font-size: 13px;
        font-weight: 900;
        line-height: 1.65;
        overflow-wrap: anywhere;
    }

    .request-id-value {
        display: inline-flex;
        align-items: center;
        padding: 5px 10px;
        border-radius: 8px;
        background: var(--eh-pink);
        color: var(--eh-burgundy);
        font-size: 12px;
        font-weight: 1000;
    }

    .quotation-form-card { margin-top: 22px; }

    .quotation-form-body { padding: 26px; }

    .amount-label {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 10px;
        color: var(--eh-burgundy);
        font-size: 12px;
        font-weight: 1000;
    }

    .amount-label small {
        color: var(--eh-muted);
        font-size: 9px;
        font-weight: 800;
    }

    .amount-input-group {
        overflow: hidden;
        border: 1px solid #DCCFC6;
        border-radius: 14px;
        background: #FFFFFF;
        transition: border-color .2s ease, box-shadow .2s ease;
    }

    .amount-input-group:focus-within {
        border-color: #8BA7BA;
        box-shadow: 0 0 0 4px rgba(73,103,127,.10);
    }

    .amount-input-group .input-group-text {
        min-width: 67px;
        justify-content: center;
        border: 0;
        border-right: 1px solid #E8DED7;
        border-radius: 0;
        background: #F5F1EC;
        color: var(--eh-burgundy);
        font-size: 13px;
        font-weight: 1000;
    }

    .amount-input-group .form-control {
        min-height: 58px;
        padding: 13px 16px;
        border: 0;
        border-radius: 0;
        color: var(--eh-burgundy);
        font-size: 18px;
        font-weight: 900;
        box-shadow: none;
    }

    .amount-input-group .form-control::placeholder {
        color: #B2A69D;
        font-size: 12px;
        font-weight: 600;
    }

    .field-hint {
        display: block;
        margin-top: 9px;
        color: var(--eh-muted);
        font-size: 10px;
    }

    .submission-note {
        display: flex;
        align-items: flex-start;
        gap: 11px;
        margin: 22px 0 0;
        padding: 14px 16px;
        border: 1px solid #D9E4EA;
        border-radius: 13px;
        background: #F1F6F9;
        color: #526D80;
        font-size: 11px;
        line-height: 1.65;
    }

    .submission-note i {
        margin-top: 1px;
        color: var(--eh-blue);
        font-size: 15px;
    }

    .alert-danger {
        border: 1px solid #E9C9C4;
        border-radius: 13px;
        background: #FBF0EE;
        color: #8A4944;
        font-size: 12px;
    }

    .form-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        margin-top: 25px;
        padding-top: 20px;
        border-top: 1px solid #EEE5DE;
    }

    .btn-cancel,
    .btn-submit {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-height: 43px;
        padding: 10px 18px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 1000;
        text-decoration: none;
        transition: .2s ease;
    }

    .btn-cancel {
        border: 1px solid #DCCFC6;
        background: #FFFCF8;
        color: var(--eh-muted);
    }

    .btn-cancel:hover {
        border-color: #AABBC7;
        background: #F1F6F9;
        color: var(--eh-blue);
    }

    .btn-submit {
        border: 1px solid var(--eh-burgundy);
        background: var(--eh-burgundy);
        color: #FFFCF8;
    }

    .btn-submit:hover {
        border-color: var(--eh-blue);
        background: var(--eh-blue);
        color: #FFFFFF;
        transform: translateY(-1px);
    }

    @media (max-width: 650px) {
        .main-content {
            padding: 25px 16px 45px !important;
        }
        .request-card,
        .quotation-form-card { border-radius: 17px; }
        .card-heading,
        .request-card-body,
        .quotation-form-body { padding: 19px; }
        .request-meta-grid { grid-template-columns: 1fr; }
        .request-meta-item.description { grid-column: auto; }
        .form-actions { flex-direction: column-reverse; }
        .btn-cancel,
        .btn-submit { width: 100%; }
        .amount-label { align-items: flex-start; flex-direction: column; gap: 3px; }
    }


/* Navigation and announcement bar matching provider dashboard reference */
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
    margin: 0;
    background: #FFF8E9;
    border-bottom: 1px solid rgba(85,32,29,.2);
}
.topbar .nav-brand {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    width: fit-content;
    margin: 0;
    padding: 0;
    color: #55201D;
    text-decoration: none;
    white-space: nowrap;
}
.topbar .nav-brand span {
    color: #55201D;
    font-family: 'Caveat', cursive;
    font-size: 31px;
    font-weight: 700;
    line-height: 1;
}
.topbar .nav-brand i { color: #55201D; font-size: 19px; }
.topbar .center-nav {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: clamp(13px, 2vw, 27px);
    white-space: nowrap;
}
.topbar .center-nav a {
    position: relative;
    padding: 0;
    color: #55201D;
    font-family: 'Nunito', sans-serif;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .65px;
    line-height: 1.2;
    text-transform: uppercase;
    text-decoration: none;
    transition: color .2s ease;
}
.topbar .center-nav a:hover,
.topbar .center-nav a.active { color: #8D9366; }
.topbar .center-nav a.active::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: -8px;
    height: 2px;
    background: #BD8589;
}
.topbar .top-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 9px;
    margin: 0;
    padding: 0;
}
.topbar .top-actions .top-icon {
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
    color: #55201D;
    font-size: 14px;
    text-decoration: none;
    transition: .2s ease;
}
.topbar .top-actions .top-icon:hover {
    background: #E9C7C5;
    color: #55201D;
}
.topbar .top-actions .top-icon i { font-size: 15px; }

.provider-announcement {
    width: 100%;
    height: 36px;
    min-height: 36px;
    overflow: hidden;
    background: linear-gradient(100deg, #4B2A24 0%, #65483F 48%, #49677F 100%);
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
.provider-announcement:hover .provider-announcement-track { animation-play-state: paused; }

@media (max-width: 1100px) {
    .topbar { padding-right: 3%; padding-left: 3%; gap: 12px; }
    .topbar .center-nav { gap: 13px; }
}
@media (max-width: 850px) {
    .topbar {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        padding: 11px 18px;
    }
    .topbar .center-nav {
        order: 3;
        width: 100%;
        justify-content: center;
        flex-wrap: wrap;
        gap: 12px 20px;
        padding: 5px 0 3px;
    }
    .topbar .top-actions { margin-left: auto; }
    .provider-announcement-group { padding: 0 22px; gap: 12px; }
    .provider-announcement-item.right { display: none; }
}
@media (max-width: 600px) {
    .topbar .nav-brand span { font-size: 30px; }
    .topbar .center-nav { gap: 10px 14px; }
    .topbar .center-nav a { font-size: 9px; }
    .topbar .top-actions { gap: 4px; }
    .provider-announcement-group {
        padding: 0 14px;
        gap: 10px;
        grid-template-columns: 1fr 1fr;
    }
    .provider-announcement-item { gap: 6px; }
    .provider-announcement-item.center { display: none; }
}


    /* Exact provider My Profile notification dropdown styling */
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



/* Exact shared provider navigation styling from provider/profile.php */
.topbar{position:sticky!important;top:0!important;z-index:1050!important;display:grid!important;grid-template-columns:1fr auto 1fr!important;align-items:center!important;gap:24px!important;width:100%!important;min-height:57px!important;padding:7px 4.5%!important;margin:0!important;background:rgba(255,253,248,.98)!important;border-bottom:1px solid #eadfce!important;box-shadow:0 3px 12px rgba(85,32,29,.035)!important}
.nav-brand{display:inline-flex!important;align-items:center!important;gap:8px!important;width:fit-content!important;margin:0!important;padding:0!important;color:#55201d!important;white-space:nowrap!important;text-decoration:none!important}
.nav-brand span{font-family:'Caveat',cursive!important;font-size:31px!important;font-weight:700!important;line-height:1!important;color:#55201d!important}
.nav-brand i{font-size:19px!important;color:#55201d!important}
.center-nav{display:flex!important;justify-content:center!important;align-items:center!important;gap:clamp(13px,2vw,27px)!important;white-space:nowrap!important}
.center-nav a{position:relative!important;padding:0!important;color:#55201d!important;font-family:'Nunito',sans-serif!important;font-size:9px!important;font-weight:900!important;letter-spacing:.65px!important;line-height:1.2!important;text-transform:uppercase!important;text-decoration:none!important;transition:color .2s!important}
.center-nav a:hover,.center-nav a.active{color:#49677f!important}
.center-nav a.active:after{content:''!important;position:absolute!important;left:0!important;right:0!important;bottom:-8px!important;height:2px!important;border-radius:2px!important;background:#bd8589!important}
.top-actions{display:flex!important;align-items:center!important;justify-content:flex-end!important;gap:9px!important;margin:0!important;padding:0!important}
.top-actions .top-icon{position:relative!important;display:inline-flex!important;align-items:center!important;justify-content:center!important;width:33px!important;height:33px!important;min-width:33px!important;padding:0!important;border:0!important;border-radius:50%!important;background:#f3dfdc!important;color:#55201d!important;font-size:14px!important;text-decoration:none!important;transition:.2s!important;cursor:pointer}
.top-actions .top-icon:hover,.top-actions .top-icon.active{background:#d9dce5!important;color:#55201d!important}
.top-actions .top-icon i{font-size:15px!important}
@media(max-width:1100px){.topbar{padding-right:3%!important;padding-left:3%!important;gap:12px!important}.center-nav{gap:13px!important}.center-nav a{font-size:8px!important}}
@media(max-width:850px){.topbar{display:flex!important;flex-wrap:wrap!important;justify-content:space-between!important;min-height:auto!important;padding:11px 18px!important;gap:12px!important}.center-nav{order:3!important;width:100%!important;justify-content:center!important;flex-wrap:wrap!important;gap:12px 20px!important;padding:5px 0 3px!important}.top-actions{margin-left:auto!important}}
@media(max-width:600px){.topbar{padding:9px 4%!important}.nav-brand span{font-size:28px!important}.center-nav{gap:10px 14px!important}.center-nav a{font-size:8px!important}.top-actions{gap:5px!important}}

/* Decorative page background: adds depth without moving or resizing page content. */
html { background: #f5efe7; }
body {
    position: relative;
    isolation: isolate;
    background:
        radial-gradient(ellipse at 8% 18%, rgba(189,133,137,.19) 0, rgba(189,133,137,0) 31%),
        radial-gradient(ellipse at 92% 28%, rgba(73,103,127,.19) 0, rgba(73,103,127,0) 33%),
        radial-gradient(ellipse at 76% 92%, rgba(141,147,102,.16) 0, rgba(141,147,102,0) 29%),
        linear-gradient(135deg, #f8f2eb 0%, #f1eae2 52%, #f7f1e9 100%) !important;
}
body::before {
    content: "";
    position: fixed;
    inset: 0;
    z-index: -1;
    pointer-events: none;
    opacity: .58;
    background-image:
        radial-gradient(circle, rgba(73,103,127,.22) 1px, transparent 1.6px),
        radial-gradient(circle, rgba(189,133,137,.18) 1px, transparent 1.6px);
    background-size: 27px 27px, 35px 35px;
    background-position: 0 0, 14px 17px;
    mask-image: linear-gradient(115deg, transparent 0%, rgba(0,0,0,.62) 16%, transparent 39%, transparent 66%, rgba(0,0,0,.5) 88%, transparent 100%);
}
body::after {
    content: "";
    position: fixed;
    top: 105px;
    right: -105px;
    z-index: -1;
    width: 310px;
    height: 310px;
    border: 1px solid rgba(73,103,127,.15);
    border-radius: 50%;
    pointer-events: none;
    box-shadow: 0 0 0 24px rgba(73,103,127,.045), 0 0 0 50px rgba(73,103,127,.032), 0 0 0 78px rgba(73,103,127,.022);
}

/* Create Quotation page redesign. Shared provider navigation and notification menu remain unchanged. */
body{background:#f5efe7!important}
.quotation-page-shell{width:min(1220px,calc(100% - 64px));margin:0 auto;padding:34px 0 58px}
.quotation-hero{position:relative;display:flex;align-items:center;justify-content:space-between;min-height:208px;overflow:hidden;padding:35px 48px;border:1px solid rgba(255,255,255,.35);border-radius:25px;background:linear-gradient(112deg,#4b2925 0%,#68453e 53%,#49677f 100%);box-shadow:0 15px 35px rgba(75,42,36,.13);color:#fffaf4}
.quotation-hero:after{content:"";position:absolute;width:310px;height:310px;right:115px;top:-190px;border:1px solid rgba(255,255,255,.13);border-radius:50%;box-shadow:0 0 0 28px rgba(255,255,255,.035),0 0 0 58px rgba(255,255,255,.025)}
.hero-copy{position:relative;z-index:1;max-width:680px}.hero-kicker{display:inline-flex;align-items:center;gap:8px;margin-bottom:12px;color:#e9d5c8;font-size:9px;font-weight:1000;letter-spacing:1.8px}.quotation-hero h1{margin:0;color:#fffaf4;font-family:'Playfair Display',Georgia,serif;font-size:clamp(32px,4vw,45px);font-weight:700;letter-spacing:-.6px}.quotation-hero p{max-width:570px;margin:10px 0 17px;color:#f0e3db;font-size:12px;line-height:1.7}.hero-pills{display:flex;flex-wrap:wrap;gap:9px}.hero-pills span{display:inline-flex;align-items:center;gap:7px;padding:7px 11px;border:1px solid rgba(255,255,255,.2);border-radius:30px;background:rgba(255,255,255,.09);color:#fffaf4;font-size:9px;font-weight:800}.hero-art{position:relative;z-index:1;display:grid;place-items:center;width:155px;height:140px;margin-right:25px}.hero-art-circle{display:grid;place-items:center;width:105px;height:105px;border:1px solid rgba(255,255,255,.38);border-radius:30px;background:rgba(255,255,255,.13);color:#fff8ef;font-size:43px;transform:rotate(7deg);box-shadow:0 12px 30px rgba(25,15,13,.15)}.hero-art-spark{position:absolute;color:#f1d7b2;font-size:26px}.spark-one{top:4px;right:12px}.spark-two{bottom:8px;left:5px;font-size:19px}
.page-intro-row{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;margin:34px 2px 20px}.section-eyebrow{color:#8d9366;font-size:9px;font-weight:1000;letter-spacing:1.7px}.page-intro-row h2{margin:5px 0 4px;color:#4b2a24;font-family:'Playfair Display',Georgia,serif;font-size:25px;font-weight:700}.page-intro-row p{margin:0;color:#88756e;font-size:11px}.page-intro-row .back-link{flex-shrink:0;padding:10px 15px}
.quotation-error{display:flex;align-items:center;gap:10px;padding:13px 16px;border-radius:13px;font-weight:800}
.quotation-layout{display:grid;grid-template-columns:minmax(0,1.08fr) minmax(340px,.82fr);align-items:start;gap:20px}.request-card,.quotation-form-card{overflow:hidden;border:1px solid #e5d8ce;border-radius:21px;background:#fffdf9;box-shadow:0 9px 27px rgba(75,42,36,.055)}.redesigned-request-card,.redesigned-form-card{margin:0}.card-heading{position:relative;align-items:center;padding:21px 23px;background:linear-gradient(110deg,#fffaf3,#f0f4f5);border-bottom:1px solid #eee5de}.heading-icon{width:43px;height:43px;flex-basis:43px;border-radius:14px;background:#e4e9ed;color:#49677f}.card-kicker{display:block;margin-bottom:4px;color:#8d9366;font-size:8px;font-weight:1000;letter-spacing:1.25px}.card-heading h2{font-size:19px}.card-heading p{font-size:10px}.request-status{display:inline-flex;align-items:center;gap:6px;margin-left:auto;padding:7px 10px;border-radius:30px;background:#edf0df;color:#687344;font-size:9px;font-weight:900;white-space:nowrap}.request-status i{font-size:6px}.request-card-body{padding:22px}.request-id-strip{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;padding:11px 13px;border:1px solid #ecdeda;border-radius:12px;background:#fbf3f0}.request-id-strip span{color:#8b7068;font-size:10px;font-weight:800}.request-id-strip strong{padding:5px 9px;border-radius:7px;background:#e9c7c5;color:#55201d;font-size:11px}.redesigned-meta-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}.redesigned-meta-grid .request-meta-item{display:flex;align-items:flex-start;gap:11px;min-height:83px;padding:13px;border:1px solid #ebe3db;border-radius:13px;background:#fffefa}.redesigned-meta-grid .detail-icon{display:grid;place-items:center;flex:0 0 33px;width:33px;height:33px;border-radius:10px;background:#e8edf0;color:#49677f;font-size:14px}.redesigned-meta-grid .location-icon{background:#f4e5e0;color:#a35e58}.redesigned-meta-grid .date-icon{background:#e9eedc;color:#77804f}.redesigned-meta-grid .detail-label{margin:1px 0 5px;font-size:8px;letter-spacing:.8px}.redesigned-meta-grid .detail-value{font-size:11px;line-height:1.55}.redesigned-meta-grid .request-meta-item.description{display:block;grid-column:1/-1;min-height:unset;padding:16px;background:#f4f7f8;border-color:#dce6eb}.redesigned-description .detail-value{font-weight:700;white-space:normal}.request-tip{display:flex;gap:10px;margin-top:15px;padding:13px;border:1px solid #e6e8d8;border-radius:12px;background:#f5f5eb;color:#74754f;font-size:10px;line-height:1.6}.request-tip i{color:#92965f;font-size:15px}.request-tip strong{display:block;margin-bottom:2px;color:#626b42;font-size:10px}
.form-card-top{position:relative;padding:24px 25px 20px;background:linear-gradient(135deg,#f0f4f5,#fffaf4);border-bottom:1px solid #eee5de}.form-icon-large{display:grid;place-items:center;width:46px;height:46px;margin-bottom:13px;border-radius:14px;background:#49677f;color:#fff;font-size:20px;box-shadow:0 7px 15px rgba(73,103,127,.2)}.form-step{position:absolute;top:27px;right:24px;color:#9b8980;font-size:8px;font-weight:1000;letter-spacing:1.2px}.form-step b{display:inline-grid;place-items:center;width:23px;height:23px;margin-left:6px;border-radius:50%;background:#e9c7c5;color:#55201d;font-size:9px}.form-card-top h2{margin:0;color:#4b2a24;font-family:'Playfair Display',Georgia,serif;font-size:22px;font-weight:700}.form-card-top p{margin:6px 0 0;color:#88756e;font-size:10px}.quotation-form-body{padding:24px}.amount-label{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:9px;color:#4b2a24;font-size:11px;font-weight:1000}.amount-label small{color:#88756e;font-size:9px;font-weight:800}.amount-input-group{border:1px solid #d9cbc1;border-radius:13px;background:#fff;box-shadow:0 3px 9px rgba(75,42,36,.025)}.amount-input-group:focus-within{border-color:#7895a8;box-shadow:0 0 0 4px rgba(73,103,127,.1)}.amount-input-group .input-group-text{min-width:68px;background:#f0e9e2;color:#55201d;font-size:14px}.amount-input-group .form-control{min-height:59px;font-size:21px}.field-hint{display:block;margin-top:9px;color:#8b7c73;font-size:9px;line-height:1.6}.field-hint i{margin-right:4px;color:#7895a8}.price-example{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:19px;padding:14px;border:1px solid #dce5e9;border-radius:12px;background:#f1f6f8}.price-example span{display:flex;align-items:center;gap:7px;color:#607b8d;font-size:10px;font-weight:900}.price-example strong{color:#49677f;font-size:17px;font-weight:1000}.submission-note{margin-top:17px;padding:13px;border:1px solid #e8e4d4;border-radius:12px;background:#f7f6ed;color:#77734f;font-size:10px;line-height:1.65}.submission-note i{color:#8d9366}.form-actions{margin-top:20px;padding-top:17px}.btn-cancel,.btn-submit{min-height:42px;padding:10px 16px;font-size:10px}.btn-submit{background:#55201d;border-color:#55201d;box-shadow:0 5px 12px rgba(85,32,29,.13)}.btn-submit:hover{background:#49677f;border-color:#49677f}.quotation-bottom-note{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:24px;color:#9a8980;font-size:10px}.quotation-bottom-note i{color:#bd8589;font-size:9px}
@media(max-width:900px){.quotation-layout{grid-template-columns:1fr}.quotation-form-card{max-width:none}.hero-art{margin-right:0}}
@media(max-width:600px){.quotation-page-shell{width:calc(100% - 30px);padding:22px 0 40px}.quotation-hero{min-height:unset;padding:27px 23px;border-radius:19px}.hero-art{width:80px;height:90px;margin-left:8px}.hero-art-circle{width:65px;height:65px;border-radius:20px;font-size:28px}.hero-art-spark{font-size:17px}.quotation-hero p{font-size:11px}.page-intro-row{align-items:flex-start;flex-direction:column;margin-top:26px}.page-intro-row h2{font-size:22px}.quotation-layout{gap:15px}.card-heading,.request-card-body,.quotation-form-body{padding:17px}.card-heading h2{font-size:17px}.request-status{font-size:8px;padding:6px 8px}.redesigned-meta-grid{grid-template-columns:1fr}.redesigned-meta-grid .request-meta-item.description{grid-column:auto}.form-card-top{padding:21px 19px 18px}.form-step{right:18px}.form-actions{flex-direction:column-reverse}.btn-cancel,.btn-submit{width:100%}.amount-label{align-items:flex-start;flex-direction:column;gap:3px}.quotation-bottom-note{text-align:center;line-height:1.6}}


/* Slightly more compact quotation layout, matching the scale of other provider pages. */
.quotation-page-shell{width:min(1160px,calc(100% - 72px))!important;padding-top:27px!important;padding-bottom:34px!important}
.page-intro-row{margin-top:25px!important;margin-bottom:16px!important}
.quotation-layout{gap:17px!important;grid-template-columns:minmax(0,1.08fr) minmax(330px,.82fr)!important}
.request-card,.quotation-form-card{border-radius:19px!important}
.card-heading{padding:17px 20px!important}
.heading-icon{width:39px!important;height:39px!important;flex-basis:39px!important}
.request-card-body{padding:18px!important}
.request-id-strip{margin-bottom:11px!important;padding:9px 12px!important}
.redesigned-meta-grid{gap:9px!important}
.redesigned-meta-grid .request-meta-item{min-height:72px!important;padding:11px!important}
.redesigned-meta-grid .detail-icon{width:30px!important;height:30px!important;flex-basis:30px!important}
.redesigned-meta-grid .request-meta-item.description{padding:13px!important}
.request-tip{margin-top:12px!important;padding:11px 12px!important}
.form-card-top{padding:20px 22px 17px!important}
.form-icon-large{width:41px!important;height:41px!important;margin-bottom:10px!important}
.form-card-top h2{font-size:20px!important}
.quotation-form-body{padding:20px!important}
.amount-input-group .form-control{min-height:52px!important}
.price-example{margin-top:15px!important;padding:13px 15px!important}
.submission-note{margin-top:14px!important;padding:11px 12px!important}
.form-actions{margin-top:16px!important;padding-top:14px!important}
.quotation-bottom-note{margin-top:18px!important}
.provider-dashboard-footer{margin-top:0!important;padding:20px 15px!important;background:#F4EEE7!important;color:#65483F!important;text-align:center!important;font-family:'Nunito',sans-serif!important;font-size:9px!important;font-weight:900!important;letter-spacing:1.15px!important}
@media(max-width:900px){.quotation-page-shell{width:calc(100% - 44px)!important}.quotation-layout{grid-template-columns:1fr!important}}
@media(max-width:600px){.quotation-page-shell{width:calc(100% - 30px)!important;padding-top:20px!important;padding-bottom:25px!important}.card-heading,.request-card-body,.quotation-form-body{padding:16px!important}.form-card-top{padding:19px 17px 16px!important}}



/* Fresh streamlined quotation workspace redesign */
.quotation-hero{display:none!important}
.quotation-page-shell{width:min(1120px,calc(100% - 56px))!important;padding:34px 0 28px!important}
.page-intro-row{margin:0 0 24px!important;align-items:center!important;padding:0 2px 18px;border-bottom:1px solid #e5d8ce}
.page-intro-row h2{font-size:clamp(25px,3vw,32px)!important;letter-spacing:-.45px}
.page-intro-row p{font-size:11px!important}
.section-eyebrow{display:inline-flex;align-items:center;gap:8px;color:#78845a!important;font-size:8px!important;letter-spacing:1.8px!important}
.section-eyebrow:before{content:"";width:22px;height:2px;background:#bd8589;border-radius:4px}
.page-intro-row .back-link{background:#fffdf9!important;border-color:#e3d5cc!important;color:#49677f!important;padding:10px 16px!important}
.quotation-layout{grid-template-columns:minmax(0,1.12fr) minmax(340px,.88fr)!important;gap:18px!important;align-items:stretch!important}
.request-card,.quotation-form-card{border:1px solid #e6d9cf!important;border-radius:18px!important;background:#fffdfa!important;box-shadow:0 8px 24px rgba(75,42,36,.055)!important}
.card-heading{padding:19px 21px!important;background:#f0f4f5!important;border-bottom:1px solid #dfe7eb!important}
.heading-icon{width:40px!important;height:40px!important;flex-basis:40px!important;background:#49677f!important;color:#fff!important;border:0!important;border-radius:12px!important}
.card-kicker{color:#7d895c!important;font-size:8px!important;letter-spacing:1.35px!important}
.card-heading h2{font-size:19px!important}
.card-heading p{font-size:10px!important}
.request-status{background:#edf0df!important;color:#657044!important}
.request-card-body{padding:20px!important}
.request-id-strip{background:#f8f1ed!important;border-color:#eadbd3!important;border-radius:11px!important}
.request-id-strip strong{background:#e9c7c5!important;color:#55201d!important}
.redesigned-meta-grid{gap:10px!important}
.redesigned-meta-grid .request-meta-item{min-height:78px!important;padding:12px!important;border-radius:12px!important;background:#fff!important}
.redesigned-meta-grid .detail-icon{border-radius:10px!important}
.redesigned-meta-grid .detail-label{color:#89756c!important;font-size:8px!important}
.redesigned-meta-grid .detail-value{font-size:11px!important;color:#432923!important}
.redesigned-meta-grid .request-meta-item.description{background:#f1f5f7!important;border-color:#dbe5ea!important}
.request-tip{margin-top:13px!important;background:#f4f5eb!important;border-color:#e5e7d6!important;color:#74774f!important}
.form-card-top{padding:22px 23px 19px!important;background:linear-gradient(135deg,#4b2a24 0%,#65483f 60%,#49677f 100%)!important;border:0!important}
.form-icon-large{width:42px!important;height:42px!important;margin-bottom:14px!important;border:1px solid rgba(255,255,255,.25)!important;background:rgba(255,255,255,.14)!important;color:#fff!important;box-shadow:none!important}
.form-step{color:#f1dcd0!important;top:25px!important;right:22px!important}
.form-step b{background:#e9c7c5!important;color:#55201d!important}
.form-card-top h2{color:#fffaf4!important;font-size:23px!important}
.form-card-top p{color:#f0e3db!important;font-size:10px!important}
.quotation-form-body{padding:22px!important}
.amount-label{font-size:11px!important}
.amount-label small{color:#88756e!important}
.amount-input-group{border:1px solid #ddcec4!important;border-radius:12px!important;overflow:hidden!important}
.amount-input-group .input-group-text{background:#f2eae3!important;color:#55201d!important;border-right:1px solid #e6dcd4!important}
.amount-input-group .form-control{min-height:54px!important;font-size:19px!important}
.price-example{margin-top:16px!important;background:#edf3f6!important;border-color:#d9e4e9!important;border-radius:12px!important}
.price-example strong{font-size:18px!important}
.submission-note{background:#f7f5eb!important;border-color:#e8e3d2!important;border-radius:12px!important}
.form-actions{display:flex!important;justify-content:flex-end!important;gap:9px!important}
.btn-cancel,.btn-submit{min-height:41px!important;padding:9px 16px!important;border-radius:999px!important;font-size:10px!important}
.btn-submit{background:#55201d!important;border-color:#55201d!important}
.btn-submit:hover{background:#49677f!important;border-color:#49677f!important}
.quotation-bottom-note{margin:20px 0 2px!important;font-size:10px!important}
.provider-dashboard-footer{padding:19px 15px!important;background:#f4eee7!important;border-top:1px solid #e7dbd1!important;color:#65483f!important}
@media(max-width:900px){.quotation-layout{grid-template-columns:1fr!important}.quotation-form-card{max-width:none!important}}
@media(max-width:600px){.quotation-page-shell{width:calc(100% - 30px)!important;padding:23px 0 24px!important}.page-intro-row{align-items:flex-start!important;flex-direction:column!important;gap:13px!important;margin-bottom:17px!important;padding-bottom:15px!important}.page-intro-row h2{font-size:24px!important}.page-intro-row .back-link{align-self:flex-start}.quotation-layout{gap:14px!important}.card-heading{padding:16px!important}.request-card-body,.quotation-form-body{padding:16px!important}.form-card-top{padding:20px 18px 17px!important}.form-actions{flex-direction:column-reverse!important}.btn-cancel,.btn-submit{width:100%!important}.redesigned-meta-grid{grid-template-columns:1fr!important}.redesigned-meta-grid .request-meta-item.description{grid-column:auto!important}}


/* Keep the shared provider footer light, not bold. */
.provider-dashboard-footer{font-weight:500!important;letter-spacing:.55px!important}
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


<style id="quotation-background-decoration">
/* Subtle decorative background accents. The page layout and existing palette stay intact. */
body {
    background-color: #f5efe7 !important;
    background-image:
        radial-gradient(ellipse at 8% 18%, rgba(189,133,137,.13) 0, rgba(189,133,137,0) 27%),
        radial-gradient(ellipse at 92% 34%, rgba(73,103,127,.12) 0, rgba(73,103,127,0) 29%),
        radial-gradient(ellipse at 72% 96%, rgba(141,147,102,.10) 0, rgba(141,147,102,0) 25%),
        linear-gradient(135deg, #f8f3ec 0%, #f5efe7 52%, #f2eee9 100%) !important;
    background-attachment: fixed !important;
}
</style>


<style id="bold-background-and-service-request-id">
/* Stronger colour treatment, using only the existing EaseHome palette. */
body {
    background:
        radial-gradient(ellipse at 7% 19%, rgba(189, 133, 137, .34) 0, rgba(189, 133, 137, 0) 34%),
        radial-gradient(ellipse at 94% 25%, rgba(73, 103, 127, .30) 0, rgba(73, 103, 127, 0) 35%),
        radial-gradient(ellipse at 78% 94%, rgba(141, 147, 102, .25) 0, rgba(141, 147, 102, 0) 32%),
        linear-gradient(125deg, #f5e9e3 0%, #eee8e3 48%, #e9edf0 100%) !important;
}
body::before {
    opacity: .78 !important;
    background-image:
        radial-gradient(circle, rgba(73, 103, 127, .34) 1.25px, transparent 1.8px),
        radial-gradient(circle, rgba(189, 133, 137, .28) 1.2px, transparent 1.8px) !important;
    background-size: 25px 25px, 33px 33px !important;
}
body::after {
    border-color: rgba(85, 32, 29, .18) !important;
    box-shadow:
        0 0 0 24px rgba(189, 133, 137, .09),
        0 0 0 50px rgba(73, 103, 127, .075),
        0 0 0 78px rgba(141, 147, 102, .06) !important;
}
.request-id-strip {
    background: linear-gradient(105deg, #f5e2df 0%, #f1e7df 52%, #e8eef2 100%) !important;
    border-color: #d9b8b5 !important;
}
.request-id-strip strong {
    background: #55201d !important;
    color: #fffaf4 !important;
    padding: 7px 11px !important;
    border-radius: 8px !important;
    letter-spacing: .35px;
    box-shadow: 0 3px 9px rgba(85, 32, 29, .18);
}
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

<!-- PROVIDER NAVIGATION BAR -->
<header class="topbar">
    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="center-nav" aria-label="Provider navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="service_requests.php" class="active" aria-current="page">Service Requests</a>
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
                                                <input type="hidden" name="request_id" value="<?php echo (int)$request_id; ?>">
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

<main class="quotation-page-shell">
    <section class="quotation-hero">
        <div class="hero-copy">
            <span class="hero-kicker"><i class="bi bi-stars"></i> PROVIDER WORKSPACE</span>
            <h1>Create your quotation</h1>
            <p>Review the service request, set a fair price and send your offer to the customer.</p>
            <div class="hero-pills">
                <span><i class="bi bi-shield-check"></i> Secure submission</span>
                <span><i class="bi bi-chat-square-heart"></i> Customer review</span>
            </div>
        </div>
        <div class="hero-art" aria-hidden="true">
            <div class="hero-art-circle"><i class="bi bi-file-earmark-check"></i></div>
            <span class="hero-art-spark spark-one">✦</span>
            <span class="hero-art-spark spark-two">✧</span>
        </div>
    </section>

    <div class="page-intro-row">
        <div>
            <span class="section-eyebrow">QUOTE PREPARATION</span>
            <h2>Let's put your offer together</h2>
            <p>Use the request details below to prepare an accurate quotation.</p>
        </div>
    </div>

    <?php if ($error !== ""): ?>
        <div class="alert alert-danger quotation-error" role="alert">
            <i class="bi bi-exclamation-circle-fill"></i>
            <span><?php echo htmlspecialchars($error); ?></span>
        </div>
    <?php endif; ?>

    <div class="quotation-layout">
        <section class="request-card redesigned-request-card">
            <div class="card-heading">
                <span class="heading-icon"><i class="bi bi-clipboard2-check"></i></span>
                <div>
                    <span class="card-kicker">CUSTOMER INFORMATION</span>
                    <h2>Service request details</h2>
                    <p>Everything you need to understand the job.</p>
                </div>
                <span class="request-status"><i class="bi bi-circle-fill"></i> Pending</span>
            </div>

            <div class="request-card-body">
                <div class="request-id-strip">
                    <span><i class="bi bi-hash"></i> Request reference</span>
                    <strong>#SR<?php echo str_pad((int)$request["request_id"], 4, '0', STR_PAD_LEFT); ?></strong>
                </div>
                <div class="request-meta-grid redesigned-meta-grid">
                    <div class="request-meta-item category-item">
                        <span class="detail-icon"><i class="bi bi-tools"></i></span>
                        <div><span class="detail-label">SERVICE CATEGORY</span>
                        <p class="detail-value"><?php echo htmlspecialchars($request["category_name"]); ?></p></div>
                    </div>
                    <div class="request-meta-item">
                        <span class="detail-icon location-icon"><i class="bi bi-geo-alt"></i></span>
                        <div><span class="detail-label">SERVICE LOCATION</span>
                        <p class="detail-value"><?php echo htmlspecialchars($request["location"]); ?></p></div>
                    </div>
                    <div class="request-meta-item">
                        <span class="detail-icon date-icon"><i class="bi bi-calendar-event"></i></span>
                        <div><span class="detail-label">PREFERRED DATE</span>
                        <p class="detail-value"><?php echo date("d M Y", strtotime($request["preferred_date"])); ?></p></div>
                    </div>
                    <div class="request-meta-item description redesigned-description">
                        <span class="detail-label">CUSTOMER'S DESCRIPTION</span>
                        <p class="detail-value"><?php echo nl2br(htmlspecialchars($request["description"])); ?></p>
                    </div>
                </div>
                <div class="request-tip"><i class="bi bi-lightbulb-fill"></i><span><strong>Provider tip</strong> Review the location, requested date and problem description before deciding on your quotation amount.</span></div>
            </div>
        </section>

        <section class="quotation-form-card redesigned-form-card">
            <div class="form-card-top">
                <div class="form-icon-large"><i class="bi bi-receipt-cutoff"></i></div>
                <span class="form-step">YOUR OFFER <b>01</b></span>
                <h2>Set your quotation</h2>
                <p>Enter the total price for completing this service.</p>
            </div>
            <div class="quotation-form-body">
                <form method="POST">
                    <input type="hidden" name="request_id" value="<?php echo (int)$request_id; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>">
                    <label for="amount" class="amount-label">
                        <span>Quotation amount</span>
                        <small>Malaysian Ringgit (MYR)</small>
                    </label>
                    <div class="input-group amount-input-group">
                        <span class="input-group-text">RM</span>
                        <input type="number" class="form-control" id="amount" name="amount" placeholder="0.00" min="0.01" max="99999999.99" step="0.01" required value="<?php echo isset($_POST["amount"]) ? htmlspecialchars($_POST["amount"]) : ""; ?>">
                    </div>
                    <small class="field-hint"><i class="bi bi-info-circle"></i> Include the estimated cost of labour, materials and other relevant charges.</small>
                    <div class="price-example">
                        <span><i class="bi bi-wallet2"></i> Your proposed total</span>
                        <strong id="quotationPreview">RM 0.00</strong>
                    </div>
                    <div class="submission-note">
                        <i class="bi bi-send-check-fill"></i>
                        <span>Your quotation will be sent to the customer for review. They can choose to accept or decline your offer.</span>
                    </div>
                    <div class="form-actions">
                        <a href="service_requests.php" class="btn-cancel">Cancel</a>
                        <button type="submit" class="btn-submit"><i class="bi bi-send-fill"></i> Submit quotation</button>
                    </div>
                </form>
            </div>
        </section>
    </div>

</main>

<footer class="provider-dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>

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
<script>
(function(){
    const amountInput = document.getElementById('amount');
    const preview = document.getElementById('quotationPreview');
    if (!amountInput || !preview) return;
    const updatePreview = () => {
        const amount = Number.parseFloat(amountInput.value);
        preview.textContent = 'RM ' + (Number.isFinite(amount) && amount > 0 ? amount.toLocaleString('en-MY', {minimumFractionDigits:2, maximumFractionDigits:2}) : '0.00');
    };
    amountInput.addEventListener('input', updatePreview);
    updatePreview();
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
