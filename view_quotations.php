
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

$request_id = isset($_GET["request_id"])
    ? (int)$_GET["request_id"]
    : (int)($_POST["request_id"] ?? 0);

$message = "";
$message_type = "success";

// CSRF PROTECTION
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// HANDLE NOTIFICATION MARK-AS-READ ACTION
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["mark_notification"])) {
    $csrf_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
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

    header("Location: view_quotations.php?request_id=" . $request_id);
    exit();
}

// GET CUSTOMER ID
$stmt = $conn->prepare("
    SELECT customer_id
    FROM customer
    WHERE user_id = ?
");

$stmt->bind_param("i", $user_id);
$stmt->execute();

$customer = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$customer) {
    die("Customer profile not found.");
}

$customer_id = (int)$customer["customer_id"];

// Load all service requests first. Customers can choose which request
// they want to view quotations for using the button on each request card.
$service_requests_stmt = $conn->prepare("
    SELECT
        sr.request_id,
        sr.description,
        sr.location,
        sr.preferred_date,
        sr.status,
        sc.category_name,
        COUNT(q.quotation_id) AS quotation_count
    FROM service_requests sr
    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id
    LEFT JOIN quotations q
        ON q.request_id = sr.request_id
    WHERE sr.customer_id = ?
    GROUP BY
        sr.request_id, sr.description, sr.location,
        sr.preferred_date, sr.status, sc.category_name
    ORDER BY sr.request_id DESC
");
$service_requests_stmt->bind_param("i", $customer_id);
$service_requests_stmt->execute();
$service_requests_result = $service_requests_stmt->get_result();

// HANDLE QUOTATION ACCEPTANCE OR REJECTION
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $quotation_id = (int)($_POST["quotation_id"] ?? 0);
    $action = $_POST["action"] ?? "";
    $csrf_token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
        die("Invalid request. Please refresh the page.");
    }

    if (
        !in_array($action, ["accept", "reject"], true) ||
        $quotation_id <= 0
    ) {
        die("Invalid quotation information.");
    }

    try {

        $conn->begin_transaction();

        // LOCK SERVICE REQUEST
        $request_stmt = $conn->prepare("
            SELECT request_id, status
            FROM service_requests
            WHERE request_id = ?
            AND customer_id = ?
            FOR UPDATE
        ");

        $request_stmt->bind_param(
            "ii",
            $request_id,
            $customer_id
        );

        $request_stmt->execute();

        $service_request = $request_stmt->get_result()->fetch_assoc();
        $request_stmt->close();

        if (!$service_request) {
            throw new Exception("Service request not found.");
        }

        if ($service_request["status"] !== "pending") {
            throw new Exception(
                "This service request has already been accepted or processed."
            );
        }

        // GET SELECTED QUOTATION AND PROVIDER
        $check_stmt = $conn->prepare("
            SELECT
                q.quotation_id,
                q.status,
                q.provider_id,
                sr.preferred_date,
                sc.category_name,
                p.user_id AS provider_user_id
            FROM quotations q
            INNER JOIN service_requests sr
                ON q.request_id = sr.request_id
            INNER JOIN service_categories sc
                ON sr.category_id = sc.category_id
            INNER JOIN provider p
                ON q.provider_id = p.provider_id
            WHERE q.quotation_id = ?
            AND q.request_id = ?
            AND sr.customer_id = ?
            FOR UPDATE
        ");

        $check_stmt->bind_param(
            "iii",
            $quotation_id,
            $request_id,
            $customer_id
        );

        $check_stmt->execute();

        $quotation = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();

        if (!$quotation) {
            throw new Exception("Quotation not found.");
        }

        if ($quotation["status"] !== "pending") {
            throw new Exception(
                "This quotation has already been responded to."
            );
        }

        $provider_user_id = (int)$quotation["provider_user_id"];
        $category_name = $quotation["category_name"];

        if ($action === "accept") {

            // CHECK EXISTING BOOKING
            $booking_check = $conn->prepare("
                SELECT b.booking_id
                FROM bookings b
                INNER JOIN quotations q
                    ON b.quotation_id = q.quotation_id
                WHERE q.request_id = ?
                LIMIT 1
            ");

            $booking_check->bind_param("i", $request_id);
            $booking_check->execute();

            $existing_booking = $booking_check
                ->get_result()
                ->fetch_assoc();

            $booking_check->close();

            if ($existing_booking) {
                throw new Exception(
                    "A booking already exists for this service request."
                );
            }

            // GET OTHER PROVIDERS WITH PENDING QUOTATIONS
            $other_stmt = $conn->prepare("
                SELECT
                    q.quotation_id,
                    p.user_id AS provider_user_id
                FROM quotations q
                INNER JOIN provider p
                    ON q.provider_id = p.provider_id
                WHERE q.request_id = ?
                AND q.quotation_id != ?
                AND q.status = 'pending'
            ");

            $other_stmt->bind_param(
                "ii",
                $request_id,
                $quotation_id
            );

            $other_stmt->execute();

            $other_providers = $other_stmt
                ->get_result()
                ->fetch_all(MYSQLI_ASSOC);

            $other_stmt->close();

            // CREATE BOOKING
            $booking_date = $quotation["preferred_date"];
            $booking_status = "confirmed";

            $insert_stmt = $conn->prepare("
                INSERT INTO bookings
                    (quotation_id, customer_id, booking_date, status)
                VALUES (?, ?, ?, ?)
            ");

            $insert_stmt->bind_param(
                "iiss",
                $quotation_id,
                $customer_id,
                $booking_date,
                $booking_status
            );

            $insert_stmt->execute();

            $booking_id = (int)$conn->insert_id;

            $insert_stmt->close();

            // ACCEPT SELECTED QUOTATION
            $update_selected = $conn->prepare("
                UPDATE quotations
                SET status = 'accepted'
                WHERE quotation_id = ?
                AND status = 'pending'
            ");

            $update_selected->bind_param("i", $quotation_id);
            $update_selected->execute();

            if ($update_selected->affected_rows !== 1) {
                throw new Exception("Unable to accept this quotation.");
            }

            $update_selected->close();

            // REJECT OTHER PENDING QUOTATIONS
            $reject_others = $conn->prepare("
                UPDATE quotations
                SET status = 'rejected'
                WHERE request_id = ?
                AND quotation_id != ?
                AND status = 'pending'
            ");

            $reject_others->bind_param(
                "ii",
                $request_id,
                $quotation_id
            );

            $reject_others->execute();
            $reject_others->close();

            // UPDATE SERVICE REQUEST STATUS
            $update_request = $conn->prepare("
                UPDATE service_requests
                SET status = 'accepted'
                WHERE request_id = ?
            ");

            $update_request->bind_param("i", $request_id);
            $update_request->execute();
            $update_request->close();

            // PREPARE NOTIFICATION STATEMENT
            $notification_stmt = $conn->prepare("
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

            // NOTIFY SELECTED PROVIDER
            $notification_title = "Quotation Accepted";

            $notification_message =
                "A customer has accepted your quotation for " .
                $category_name .
                ". Booking #" . $booking_id .
                " has been created.";

            $notification_type = "quotation_accepted";
            $related_id = $booking_id;

            $notification_stmt->bind_param(
                "isssi",
                $provider_user_id,
                $notification_title,
                $notification_message,
                $notification_type,
                $related_id
            );

            $notification_stmt->execute();

            // NOTIFY OTHER PROVIDERS
            $notification_title = "Quotation Not Selected";
            $notification_type = "quotation_rejected";

            foreach ($other_providers as $other_provider) {

                $other_user_id = (int)$other_provider["provider_user_id"];
                $other_quotation_id = (int)$other_provider["quotation_id"];

                $notification_message =
                    "The customer has selected another provider for the " .
                    $category_name .
                    " service request. Your quotation was not selected.";

                $related_id = $other_quotation_id;

                $notification_stmt->bind_param(
                    "isssi",
                    $other_user_id,
                    $notification_title,
                    $notification_message,
                    $notification_type,
                    $related_id
                );

                $notification_stmt->execute();
            }

            $notification_stmt->close();

            $conn->commit();

            header(
                "Location: view_quotations.php?request_id=" .
                $request_id . "&success=accepted"
            );

            exit();

        } else {

            // REJECT SINGLE QUOTATION
            $update_stmt = $conn->prepare("
                UPDATE quotations
                SET status = 'rejected'
                WHERE quotation_id = ?
                AND status = 'pending'
            ");

            $update_stmt->bind_param("i", $quotation_id);
            $update_stmt->execute();

            if ($update_stmt->affected_rows !== 1) {
                throw new Exception("Unable to reject this quotation.");
            }

            $update_stmt->close();

            // NOTIFY PROVIDER
            $notification_title = "Quotation Rejected";

            $notification_message =
                "The customer has rejected your quotation for " .
                $category_name . ".";

            $notification_type = "quotation_rejected";
            $related_id = $quotation_id;

            $notification_stmt = $conn->prepare("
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

            $notification_stmt->bind_param(
                "isssi",
                $provider_user_id,
                $notification_title,
                $notification_message,
                $notification_type,
                $related_id
            );

            $notification_stmt->execute();
            $notification_stmt->close();

            $conn->commit();

            header(
                "Location: view_quotations.php?request_id=" .
                $request_id . "&success=rejected"
            );

            exit();
        }

    } catch (Throwable $e) {

        $conn->rollback();

        error_log("Quotation response error: " . $e->getMessage());

        $message = $e->getMessage();
        $message_type = "danger";
    }
}

// SUCCESS MESSAGES
if (isset($_GET["success"])) {

    if ($_GET["success"] === "accepted") {

        $message =
            "Quotation accepted successfully! Your booking has been confirmed. Other pending quotations have been rejected.";

    } elseif ($_GET["success"] === "rejected") {

        $message = "You have rejected this quotation.";
        $message_type = "warning";
    }
}

// GET SERVICE REQUEST STATUS
$request_status_stmt = $conn->prepare("
    SELECT status
    FROM service_requests
    WHERE request_id = ?
    AND customer_id = ?
");

$request_status_stmt->bind_param(
    "ii",
    $request_id,
    $customer_id
);

$request_status_stmt->execute();

$request_status = $request_status_stmt
    ->get_result()
    ->fetch_assoc();

$request_status_stmt->close();

if (!$request_status && $request_id > 0) {
    die("Service request not found.");
}

// Keep the quotation page usable even when the customer has not created
// a service request yet. The quotation query will simply return no rows.
if (!$request_status) {
    $request_status = ["status" => "none"];
}

// GET QUOTATIONS
$sql = "
    SELECT
        q.quotation_id,
        q.amount,
        q.status,
        q.provider_id,
        sr.description,
        sr.location,
        sc.category_name
    FROM quotations q
    INNER JOIN service_requests sr
        ON q.request_id = sr.request_id
    INNER JOIN service_categories sc
        ON sr.category_id = sc.category_id
    WHERE q.request_id = ?
    AND sr.customer_id = ?
    ORDER BY q.quotation_id DESC
";

$stmt = $conn->prepare($sql);

$stmt->bind_param(
    "ii",
    $request_id,
    $customer_id
);

$stmt->execute();

$result = $stmt->get_result();

// GET LATEST NOTIFICATIONS FOR THE NAVIGATION DROPDOWN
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

    <title>View Quotations | EaseHome</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <style>

:root {
    --eh-cream: #fff8e9;
    --eh-paper: #fffdf8;
    --eh-burgundy: #55201d;
    --eh-ink: #542b27;
    --eh-muted: #8b7068;
    --eh-pink: #e9c9c6;
    --eh-dusty: #bd8589;
    --eh-butter: #f0e5bd;
    --eh-sage: #8e936b;
    --eh-blue: #dfe4eb;
    --eh-line: #eadfce;
    --eh-shadow: 0 8px 24px rgba(85, 32, 29, .07);
}

* { box-sizing: border-box; }

html, body {
    margin: 0;
    min-height: 100%;
}

body {
    background: var(--eh-cream);
    color: var(--eh-ink);
    font-family: 'Nunito', sans-serif;
    overflow-x: hidden;
}

a { text-decoration: none; }

/* DASHBOARD-MATCHING NAVIGATION */
.page-navbar {
    position: sticky;
    top: 0;
    z-index: 1050;
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: center;
    gap: 22px;
    width: 100%;
    min-height: 66px;
    padding: 7px 4.3%;
    background: #fff8e9;
    border-bottom: 1px solid rgba(75,42,36,.18);
    box-shadow: none;
}

.navbar-brand {
    display: inline-flex;
    align-items: center;
    justify-self: start;
    gap: 8px;
    color: var(--eh-burgundy) !important;
    font-family: 'Caveat', cursive;
    font-size: 34px;
    font-weight: 700;
    line-height: 1;
    white-space: nowrap;
}

.navbar-brand i { font-size: 21px; }

.nav-menu {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: clamp(14px, 2vw, 29px);
    white-space: nowrap;
}

.nav-menu a {
    position: relative;
    padding: 0 0 8px;
    border-radius: 0;
    color: var(--eh-burgundy);
    font-size: 10px;
    font-weight: 900;
    letter-spacing: .65px;
    text-transform: uppercase;
    transition: color .2s ease;
}

.nav-menu a:hover,
.nav-menu a.active { background: transparent; color: var(--eh-sage); box-shadow: none; }

.nav-menu a.active::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 2px;
    background: var(--eh-dusty);
}

.nav-spacer {
    justify-self: end;
    display: flex;
    align-items: center;
    gap: 9px;
}

.nav-icon {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 31px;
    height: 31px;
    color: var(--eh-burgundy);
    font-size: 15px;
    border-radius: 50%;
    transition: .2s ease;
}
.nav-icon:hover { background: var(--eh-pink); color: var(--eh-burgundy); }
.nav-icon .badge { font-family: 'Nunito', sans-serif; font-size: 9px; }

/* PAGE LAYOUT */
.page-container {
    width: min(1500px, 92%);
    max-width: none;
    margin: 0 auto;
    padding: 22px 0 14px;
}

/* EDITORIAL PAGE INTRO */
.page-heading {
    position: relative;
    overflow: hidden;
    margin: 0 0 20px;
    padding: 28px 34px 25px;
    background: var(--eh-burgundy);
    color: var(--eh-paper);
    border: 1px solid rgba(75,42,36,.08);
    text-align: center;
}

.page-heading::before,
.page-heading::after {
    content: "";
    position: absolute;
    width: 230px;
    height: 230px;
    border: 1px solid rgba(255,253,250,.15);
    border-radius: 50%;
    pointer-events: none;
}
.page-heading::before { top: -155px; left: 8%; }
.page-heading::after { right: 8%; bottom: -175px; }

.heading-kicker {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    margin-bottom: 8px;
    color: var(--eh-butter);
    font-size: 8px;
    font-weight: 900;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}
.heading-kicker i {
    display: inline-grid;
    place-items: center;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--eh-pink);
    color: var(--eh-burgundy);
    font-size: 11px;
}
.page-heading h1 {
    position: relative;
    margin: 0 0 7px;
    color: var(--eh-paper);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: clamp(32px, 4.2vw, 49px);
    font-weight: 500;
    line-height: 1.05;
    letter-spacing: -.8px;
}
.page-heading h1 span { color: var(--eh-butter); }
.page-heading p {
    position: relative;
    max-width: 650px;
    margin: 0 auto;
    color: rgba(255,253,250,.92);
    font-size: 12px;
    line-height: 1.7;
}
.request-reference {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    margin-top: 14px;
    padding: 7px 12px;
    background: var(--eh-butter);
    color: var(--eh-burgundy);
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .6px;
}

/* ALERTS AND REQUEST NOTICE */
.custom-alert {
    border: 1px solid transparent;
    border-radius: 0;
    padding: 13px 16px;
    margin: 0 0 16px;
    font-size: 12px;
    font-weight: 800;
}
.alert-success { background: #e8eadb; color: #626b43; border-color: #d4d9c2; }
.alert-warning { background: #f0e5bd; color: #78643a; border-color: #e5d8a8; }
.alert-danger { background: #f2dddd; color: #8b4f50; border-color: #e9c7c5; }

.request-notice {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 14px 17px;
    margin: 0 0 18px;
    background: var(--eh-blue);
    color: var(--eh-ink);
    border: 1px solid #cbd2df;
    border-radius: 0;
    font-size: 11px;
    line-height: 1.65;
}
.request-notice i { font-size: 18px; }

/* QUOTATION COLLECTION */
.quotation-section {
    margin-top: 0;
    padding: 22px 23px;
    background: var(--eh-paper);
    border: 1px solid var(--eh-line);
    border-radius: 0;
    box-shadow: 0 5px 18px rgba(75,42,36,.035);
}

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 18px;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--eh-line);
}
.section-heading h4 {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 24px;
    font-weight: 500;
}
.section-heading p { margin: 5px 0 0; color: var(--eh-muted); font-size: 11px; }
.quotation-count {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 8px 12px;
    background: var(--eh-pink);
    color: var(--eh-burgundy);
    border-radius: 0;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .4px;
}

/* INDIVIDUAL QUOTATION */
.quotation-card {
    position: relative;
    margin: 0 0 13px;
    padding: 0;
    overflow: hidden;
    background: var(--eh-paper);
    border: 1px solid var(--eh-line);
    border-radius: 0;
    transition: border-color .2s ease, box-shadow .2s ease;
}
.quotation-card:last-child { margin-bottom: 0; }
.quotation-card:hover {
    border-color: #e9ddaf;
    box-shadow: 0 5px 16px rgba(75,42,36,.055);
}
.quotation-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 13px 17px;
    background: #f8eeea;
    border-bottom: 1px solid var(--eh-line);
}
.quotation-title {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: 'Nunito', sans-serif;
    font-size: 12px;
    font-weight: 900;
    letter-spacing: .25px;
}
.quotation-title i { color: var(--eh-dusty); }

.status-badge {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 0;
    font-size: 9px;
    font-weight: 900;
    letter-spacing: .25px;
    white-space: nowrap;
}
.status-pending { background: #f0e5bd; color: #78643a; }
.status-accepted { background: #e8eadb; color: #626b43; }
.status-rejected { background: #f2dddd; color: #8b4f50; }
.status-default { background: #f0e9df; color: #74665e; }

.quotation-divider { display: none; }

.quotation-details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 15px 28px;
    padding: 18px 18px 16px;
}
.detail-item { min-width: 0; }
.detail-label {
    display: block;
    margin-bottom: 4px;
    color: var(--eh-dusty);
    font-size: 8px;
    font-weight: 900;
    letter-spacing: .9px;
    text-transform: uppercase;
}
.detail-value {
    color: var(--eh-ink);
    font-family: 'Nunito', sans-serif;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.6;
    overflow-wrap: anywhere;
}
.detail-value i { margin-right: 5px; color: var(--eh-dusty); }

.quotation-price {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin: 0 18px;
    padding: 12px 14px;
    background: var(--eh-blue);
    border-left: 3px solid var(--eh-sage);
}
.price-label {
    display: block;
    color: var(--eh-muted);
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .55px;
    text-transform: uppercase;
}
.price-value {
    margin: 0;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 23px;
    font-weight: 500;
}

/* CUSTOMER ACTIONS */
.quotation-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 9px;
    padding: 15px 18px 17px;
}
.accept-button, .reject-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 9px 14px;
    border-radius: 0;
    font-family: 'Nunito', sans-serif;
    font-size: 10px;
    font-weight: 900;
    letter-spacing: .3px;
    transition: .2s ease;
}
.accept-button {
    background: var(--eh-burgundy);
    color: var(--eh-paper);
    border: 1px solid var(--eh-burgundy);
}
.accept-button:hover { background: var(--eh-sage); border-color: var(--eh-sage); color: white; }
.reject-button {
    background: transparent;
    color: #8b4f50;
    border: 1px solid var(--eh-dusty);
}
.reject-button:hover { background: var(--eh-pink); color: var(--eh-burgundy); }

.response-message {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    margin: 14px 18px 17px;
    padding: 11px 13px;
    border-radius: 0;
    font-size: 10px;
    font-weight: 800;
    line-height: 1.6;
}
.response-accepted { background: #e8eadb; color: #626b43; }
.response-rejected { background: #f2dddd; color: #8b4f50; }

/* EMPTY STATE */
.empty-state { padding: 40px 15px; text-align: center; }
.empty-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 62px;
    height: 62px;
    margin: 0 auto 13px;
    border-radius: 50%;
    background: var(--eh-pink);
    color: var(--eh-burgundy);
    font-size: 25px;
}
.empty-state h5 {
    margin: 0 0 7px;
    color: var(--eh-burgundy);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 21px;
    font-weight: 500;
}
.empty-state p { max-width: 450px; margin: 0 auto; color: var(--eh-muted); font-size: 11px; line-height: 1.7; }

/* COMPACT DASHBOARD FOOTER */
.dashboard-footer {
    width: 92%;
    margin: 12px auto 0;
    padding: 14px 10px 17px;
    border-top: 1px solid var(--eh-line);
    color: var(--eh-muted);
    text-align: center;
    font-size: 8px;
    letter-spacing: 1.2px;
}

/* RESPONSIVE */
@media (max-width: 900px) {
    .page-navbar { grid-template-columns: 1fr auto; gap: 10px; }
    .nav-menu { grid-column: 1 / -1; grid-row: 2; flex-wrap: wrap; padding: 3px 0 5px; }
    .nav-spacer { grid-column: 2; grid-row: 1; }
}
@media (max-width: 650px) {
    .page-navbar { padding: 9px 4%; }
    .navbar-brand { font-size: 30px; }
    .nav-menu { justify-content: flex-start; gap: 12px 17px; }
    .nav-menu a { font-size: 9px; }
    .page-container { width: 93%; padding-top: 15px; }
    .page-heading { padding: 22px 15px; }
    .page-heading h1 { font-size: 34px; }
    .quotation-section { padding: 16px 12px; }
    .quotation-details { gap: 13px 16px; }
}
@media (max-width: 460px) {
    .nav-menu { gap: 10px 13px; }
    .nav-menu a { font-size: 8px; letter-spacing: .35px; }
    .page-heading h1 { font-size: 30px; }
    .quotation-details { grid-template-columns: 1fr; gap: 11px; }
    .quotation-price { align-items: flex-start; flex-direction: column; }
    .quotation-actions { flex-direction: column; }
    .quotation-actions form, .quotation-actions button { width: 100%; }
}


/* EASEHOME CUSTOMER ANNOUNCEMENT BAR: slow continuous right-to-left loop */
.customer-announcement {
    width: 100%;
    height: 36px;
    min-height: 36px;
    overflow: hidden;
    background: #55201d;
    color: #fffdf8;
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
.customer-announcement-item i { color: #f0e5bd; font-size: 13px; flex: 0 0 auto; }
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

/* Customer dashboard navigation */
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
    border-bottom: 1px solid #eadfce !important;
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
.topbar .nav-brand i { color: #55201d !important; font-size: 19px !important; }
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
    background: #e9c2bc !important;
    color: #55201d !important;
    font-size: 14px !important;
    text-decoration: none !important;
    box-shadow: none !important;
    transition: .2s ease !important;
}
.topbar .top-actions .top-icon:hover {
    background: #f0e5bd !important;
    color: #55201d !important;
}
.topbar .top-actions .top-icon i { font-size: 15px !important; }
@media (max-width: 1100px) {
    .topbar { padding-right: 3% !important; padding-left: 3% !important; gap: 12px !important; }
    .topbar .center-nav { gap: 13px !important; }
}
@media (max-width: 850px) {
    .topbar {
        display: flex !important;
        flex-wrap: wrap !important;
        justify-content: space-between !important;
        min-height: auto !important;
        padding: 11px 18px !important;
        gap: 12px !important;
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
    .topbar .center-nav { gap: 10px 14px !important; }
    .topbar .center-nav a { font-size: 9px !important; }
    .topbar .top-actions { gap: 4px !important; }
}

/* Notification dropdown: exact dashboard reference */
.topbar .notification-dropdown-wrapper { position: relative; z-index: 1100; }
.topbar .notification-toggle { cursor: pointer !important; }
.topbar .notification-menu {
    width: 340px; max-width: calc(100vw - 28px); padding: 0;
    margin-top: 12px !important; border: 1px solid #d9dce5;
    border-radius: 14px; background: var(--eh-paper);
    box-shadow: 0 14px 36px rgba(78,54,41,.16);
    overflow: hidden; z-index: 1100;
}
.topbar .notification-menu-heading {
    display: flex; justify-content: space-between; align-items: center;
    padding: 15px 17px 12px; color: #4e3629;
    font: 900 13px 'Nunito',sans-serif;
    border-bottom: 1px solid #e4e6ec; background: #f7f8fb;
}
.topbar .notification-menu-heading small { color: #71839b; font-size: 10px; }
.topbar .notification-menu-list { max-height: 330px; overflow-y: auto; background: var(--eh-paper); }
.topbar .notification-menu-item {
    display: flex; align-items: flex-start; gap: 10px; padding: 12px 15px;
    color: #4e3629; text-decoration: none; border-bottom: 1px solid #e9eaf0;
    white-space: normal;
}
.topbar .notification-menu-item:hover,
.topbar .notification-menu-item.unread { background: #f1f4f8; color: #4e3629; }
.topbar .notification-menu-icon {
    display: flex; align-items: center; justify-content: center;
    flex: 0 0 38px; width: 38px; height: 38px; border-radius: 50%;
    background: #e5e9f0; color: #61758f; font-size: 17px;
}
.topbar .notification-menu-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; gap: 3px; }
.topbar .notification-menu-copy strong { font-size: 11px; font-weight: 900; color: #4e3629; }
.topbar .notification-menu-copy span { color: #786b64; font-size: 10px; line-height: 1.45; overflow-wrap: anywhere; }
.topbar .notification-menu-copy small { color: #8995a6; font-size: 9px; }
.topbar .notification-unread-dot { width: 7px; height: 7px; flex: 0 0 7px; margin-top: 5px; border-radius: 50%; background: #8295ad; }
.topbar .notification-empty {
    display: flex; flex-direction: column; align-items: center; gap: 7px;
    padding: 25px 15px; color: #786b64; font: 11px 'Nunito',sans-serif;
}
.topbar .notification-empty i { color: #71839b; font-size: 21px; }
.topbar .notification-view-all {
    display: flex; justify-content: center; align-items: center; gap: 7px;
    padding: 12px; color: #4e3629; background: #e9edf3;
    font: 800 10px 'Nunito',sans-serif; text-decoration: none;
}
.topbar .notification-view-all:hover { color: #344b66; background: #dce3ed; }
.topbar .notification-mark-form { margin-top: 8px; }
.topbar .notification-mark-read {
    display: inline-flex; align-items: center; gap: 5px; padding: 5px 11px;
    border: 1px solid #d9dce5 !important; border-radius: 20px !important;
    background: transparent !important; color: #61758f !important;
    font-family: 'Nunito',sans-serif; font-size: 10px !important;
    font-weight: 800 !important; line-height: 1.4; box-shadow: none !important;
}
.topbar .notification-mark-read:hover,
.topbar .notification-mark-read:focus {
    border-color: #8295ad !important; background: #e9edf3 !important;
    color: #344b66 !important;
}
.topbar .notification-read-badge {
    display: inline-flex !important; align-items: center; gap: 4px;
    width: fit-content; margin-top: 8px; padding: 5px 10px;
    border-radius: 20px; background: #e9edf3; color: #61758f !important;
    font-size: 10px !important; font-weight: 800;
}
@media (max-width: 480px) {
    .topbar .notification-menu {
        position: fixed !important;
        top: 62px !important;
        right: 12px !important;
        left: auto !important;
        transform: none !important;
    }
}


    
/* Service request selection list on the quotations page */
.service-request-list-section {
    margin: 0 0 24px;
    padding: 28px;
    border: 1px solid var(--eh-line);
    background: var(--eh-paper);
}
.service-request-list-section .section-heading {
    display: flex; justify-content: space-between; align-items: center; gap: 18px;
    padding-bottom: 18px; margin-bottom: 18px; border-bottom: 1px solid var(--eh-line);
}
.service-request-list-section .section-heading h4 { margin: 0 0 5px; color: var(--eh-burgundy); font-family: Georgia,serif; font-size: 25px; }
.service-request-list-section .section-heading p { margin: 0; color: var(--eh-muted); font-size: 13px; }
.service-request-list { display: grid; gap: 13px; }
.service-request-card {
    display: flex; justify-content: space-between; align-items: center; gap: 22px;
    padding: 19px 21px; border: 1px solid var(--eh-line); background: var(--eh-paper);
    transition: border-color .2s ease, box-shadow .2s ease;
}
.service-request-card.selected { border-color: var(--eh-sage); box-shadow: inset 4px 0 0 var(--eh-sage); background: #f2f1e7; }
.service-request-card-main { flex: 1; min-width: 0; }
.service-request-card-topline { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
.service-request-number { color: var(--eh-dusty); font-size: 11px; font-weight: 900; letter-spacing: .06em; text-transform: uppercase; }
.service-request-number i { margin-right: 5px; }
.service-request-status { padding: 5px 10px; border-radius: 20px; background: var(--eh-butter); color: var(--eh-burgundy); font-size: 10px; font-weight: 800; }
.service-request-card h5 { margin: 0 0 5px; color: var(--eh-burgundy); font-family: Georgia,serif; font-size: 19px; }
.service-request-card p { margin: 0 0 11px; color: var(--eh-ink); font-size: 12px; }
.service-request-meta { display: flex; flex-wrap: wrap; gap: 8px 19px; color: var(--eh-muted); font-size: 11px; }
.service-request-meta span { display: inline-flex; align-items: center; gap: 6px; }
.service-request-meta i { color: var(--eh-dusty); }
.view-request-quotations { display: inline-flex; align-items: center; justify-content: center; gap: 9px; flex: 0 0 auto; padding: 11px 16px; border: 1px solid var(--eh-burgundy); background: var(--eh-burgundy); color: #fffaf1; text-decoration: none; font-size: 11px; font-weight: 800; transition: .2s ease; }
.view-request-quotations:hover { background: #6a2b27; color: #fff; transform: translateY(-1px); }
.service-request-empty { margin: 18px 0 25px; }
@media (max-width: 700px) {
    .service-request-list-section { padding: 18px 13px; }
    .service-request-list-section .section-heading { align-items: flex-start; flex-direction: column; }
    .service-request-card { align-items: stretch; flex-direction: column; padding: 16px; }
    .view-request-quotations { width: 100%; }
}

/* Dashboard palette refinements for the service-request selector */
.service-request-list-section .quotation-count {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 8px 12px; background: var(--eh-pink); color: var(--eh-burgundy);
    font-size: 10px; font-weight: 900;
}
.service-request-card:not(.selected):hover {
    border-color: var(--eh-pink); background: #fffaf4;
}
.service-request-status { background: var(--eh-butter); color: var(--eh-burgundy); }
.view-request-quotations { background: var(--eh-burgundy); border-color: var(--eh-burgundy); color: var(--eh-paper); }
.view-request-quotations:hover { background: #6a2b27; border-color: #6a2b27; color: #fffdf8; }


/* FINAL DASHBOARD PALETTE ALIGNMENT */
html, body { background: var(--eh-cream) !important; color: var(--eh-ink) !important; }
.page-heading {
    background: var(--eh-paper) !important;
    color: var(--eh-burgundy) !important;
    border-color: var(--eh-line) !important;
    border-left-color: var(--eh-sage) !important;
}
.page-heading h1 { color: var(--eh-burgundy) !important; }
.page-heading h1 span { color: var(--eh-sage) !important; }
.page-heading p { color: var(--eh-muted) !important; }
.heading-kicker { color: var(--eh-sage) !important; }
.request-reference { background: var(--eh-butter) !important; color: var(--eh-burgundy) !important; box-shadow: none !important; }
.quotation-section, .service-request-list-section { background: var(--eh-paper) !important; border-color: var(--eh-line) !important; }
.quotation-card { background: var(--eh-paper) !important; border-color: var(--eh-line) !important; }
.quotation-top { background: #f5eee4 !important; border-color: var(--eh-line) !important; }
.quotation-price { background: var(--eh-blue) !important; border-left-color: var(--eh-sage) !important; }
.quotation-count, .service-request-list-section .quotation-count { background: var(--eh-pink) !important; color: var(--eh-burgundy) !important; }
.service-request-card.selected { background: #f5f1e5 !important; border-color: var(--eh-sage) !important; }
.service-request-status, .status-pending { background: var(--eh-butter) !important; color: var(--eh-burgundy) !important; }
.accept-button, .view-request-quotations { background: var(--eh-burgundy) !important; border-color: var(--eh-burgundy) !important; color: var(--eh-paper) !important; }
.accept-button:hover, .view-request-quotations:hover { background: #6a302b !important; border-color: #6a302b !important; color: #fffdf8 !important; }
.reject-button { background: var(--eh-paper) !important; border-color: var(--eh-dusty) !important; color: var(--eh-burgundy) !important; }
.reject-button:hover { background: var(--eh-pink) !important; color: var(--eh-burgundy) !important; }

/* ALTERNATE LAYOUT: editorial service desk + side-by-side quotation comparison */
.page-container { width:min(1440px,94%); padding-top:30px; }
.page-heading {
    display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:center;
    column-gap:28px; row-gap:10px; text-align:left;
    min-height:190px; margin-bottom:26px; padding:30px 38px;
    background:var(--eh-paper); color:var(--eh-burgundy);
    border:1px solid var(--eh-line); border-left:8px solid var(--eh-sage);
    border-radius:22px; box-shadow:var(--eh-shadow);
}
.page-heading::before { width:270px; height:270px; top:-175px; left:auto; right:10%; border-color:rgba(142,147,107,.18); }
.page-heading::after { width:190px; height:190px; right:2%; bottom:-145px; border-color:rgba(189,133,137,.20); }
.heading-kicker { grid-column:1; justify-content:flex-start; margin:0; color:var(--eh-sage); }
.page-heading h1 { grid-column:1; margin:0; color:var(--eh-burgundy); font-size:clamp(32px,4vw,46px); line-height:1.08; }
.page-heading h1 span { color:var(--eh-sage); }
.page-heading p { grid-column:1; max-width:620px; margin:0; color:var(--eh-muted); font-size:13px; }
.request-reference {
    grid-column:2; grid-row:1 / span 3; justify-self:end; align-self:center;
    margin:0; padding:13px 17px; border-radius:12px;
    background:var(--eh-burgundy); color:var(--eh-paper); font-size:10px;
    box-shadow:0 8px 18px rgba(85,32,29,.12); z-index:1;
}
.quotation-section {
    padding:26px; border:1px solid var(--eh-line); border-radius:20px;
    background:var(--eh-paper); box-shadow:var(--eh-shadow);
}
.section-heading { align-items:flex-end; margin-bottom:22px; padding-bottom:17px; }
.section-heading h4 { font-size:27px; }
.section-heading p { font-size:12px; }
.quotation-count { padding:9px 14px; border-radius:30px; }
.quotation-card {
    display:grid; grid-template-columns:minmax(0,1fr) 285px; grid-template-rows:auto 1fr auto;
    margin-bottom:17px; border:1px solid var(--eh-line); border-radius:16px;
    background:#fffefa; box-shadow:0 5px 16px rgba(85,32,29,.035);
}
.quotation-card:hover { border-color:var(--eh-pink); box-shadow:0 12px 25px rgba(85,32,29,.08); }
.quotation-top { grid-column:1/-1; padding:16px 21px; background:#f7eee8; border-bottom:1px solid var(--eh-line); }
.quotation-title { font-size:13px; }
.status-badge { border-radius:30px; padding:7px 13px; }
.quotation-details {
    grid-column:1; grid-row:2 / span 2; align-content:start;
    grid-template-columns:repeat(2,minmax(0,1fr)); gap:20px 28px; padding:23px 24px;
}
.detail-label { font-size:9px; }
.detail-value { font-size:12px; }
.quotation-price {
    grid-column:2; grid-row:2; flex-direction:column; align-items:flex-start;
    justify-content:center; gap:10px; margin:20px 20px 0 0; padding:20px;
    border:0; border-left:4px solid var(--eh-sage); border-radius:13px;
    background:var(--eh-blue);
}
.price-label { font-size:9px; }
.price-value { font-size:30px; }
.quotation-actions {
    grid-column:2; grid-row:3; flex-direction:column; gap:9px;
    padding:13px 20px 20px 0;
}
.quotation-actions form, .quotation-actions button { width:100%; }
.accept-button,.reject-button { width:100%; min-height:42px; border-radius:9px; font-size:11px; }
.accept-button { box-shadow:0 5px 12px rgba(85,32,29,.12); }
.reject-button { background:#fffdf8; }
.response-message { grid-column:1/-1; margin:0 20px 18px; border-radius:10px; }
.request-notice { border-radius:12px; padding:16px 19px; }
.empty-state { padding:55px 20px; }
.empty-icon { border-radius:18px; }
.service-request-list-section { padding:26px; border-radius:20px; box-shadow:var(--eh-shadow); }
.service-request-card { border-radius:14px; padding:20px 22px; }
.service-request-card.selected { border-radius:14px; }
.view-request-quotations { border-radius:9px; }

@media(max-width:800px) {
    .page-heading { grid-template-columns:1fr; padding:25px 24px; }
    .heading-kicker,.page-heading h1,.page-heading p,.request-reference { grid-column:1; grid-row:auto; justify-self:start; }
    .request-reference { margin-top:5px; }
    .quotation-card { grid-template-columns:minmax(0,1fr) 230px; }
    .quotation-price { margin-right:14px; }
    .quotation-actions { padding-right:14px; }
}
@media(max-width:600px) {
    .page-container { width:94%; padding-top:16px; }
    .page-heading { min-height:0; padding:22px 18px; border-left-width:5px; border-radius:16px; }
    .page-heading h1 { font-size:31px; }
    .page-heading p { font-size:12px; }
    .quotation-section,.service-request-list-section { padding:17px 13px; border-radius:15px; }
    .quotation-card { display:flex; flex-direction:column; border-radius:13px; }
    .quotation-top { padding:14px 15px; }
    .quotation-details { grid-template-columns:1fr 1fr; padding:17px 15px; gap:14px; }
    .quotation-price { margin:0 15px; padding:15px; }
    .quotation-actions { padding:12px 15px 16px; }
    .response-message { margin:0 15px 15px; }
}
@media(max-width:390px) {
    .quotation-details { grid-template-columns:1fr; }
}



/* FINAL DASHBOARD PALETTE MATCH */
:root {
    --eh-cream: #fff7e9;
    --eh-paper: #fffdf8;
    --eh-burgundy: #55201d;
    --eh-ink: #542b27;
    --eh-muted: #8b7068;
    --eh-pink: #e9c7c5;
    --eh-dusty: #bd8589;
    --eh-butter: #e9ddaf;
    --eh-sage: #8d9366;
    --eh-blue: #d9dce5;
    --eh-line: #eadfce;
}
html, body { background: #FFF8E9 !important; color: #542B27 !important; }
body { background-color: #FFF8E9 !important; }
.page-navbar { background: #FFF8E9 !important; border-bottom-color: #EADFCF !important; }
.page-heading { background: #55201D !important; color: #FFFCF8 !important; }
.heading-kicker { color: #F0E5BD !important; }
.heading-kicker i { background: #E9C9C6 !important; color: #55201D !important; }
.page-heading h1 { color: #FFFCF8 !important; }
.page-heading h1 span { color: #F0E5BD !important; }
.request-reference { background: #F0E5BD !important; color: #55201D !important; }
.quotation-section, .service-request-list-section { background: #FFFCF8 !important; border-color: #EADFCF !important; }
.section-heading { border-bottom-color: #EADFCF !important; }
.section-heading h4, .quotation-title, .detail-value, .price-value { color: #55201D !important; }
.quotation-count { background: #E9C9C6 !important; color: #55201D !important; }
.quotation-card { background: #FFFCF8 !important; border-color: #EADFCF !important; }
.quotation-top { background: #F7EEE8 !important; border-bottom-color: #EADFCF !important; }
.status-pending { background: #F0E5BD !important; color: #55201D !important; }
.status-accepted, .response-accepted, .alert-success { background: #E8EADB !important; color: #626B43 !important; }
.status-rejected, .response-rejected, .alert-danger { background: #F2DDDD !important; color: #8B4F50 !important; }
.quotation-price { background: #DFE4EB !important; border-left-color: #8E936B !important; }
.accept-button, .view-request-quotations { background: #55201D !important; border-color: #55201D !important; color: #FFFCF8 !important; }
.accept-button:hover, .view-request-quotations:hover { background: #6A302B !important; border-color: #6A302B !important; }
.reject-button { background: #FFFCF8 !important; border-color: #BD8589 !important; color: #55201D !important; }
.reject-button:hover { background: #E9C9C6 !important; color: #55201D !important; }
.service-request-card { background: #FFFCF8 !important; border-color: #EADFCF !important; }
.service-request-card.selected { background: #F5F1E5 !important; border-color: #8E936B !important; }
.service-request-status { background: #F0E5BD !important; color: #55201D !important; }
.dashboard-footer { border-top-color: #EADFCF !important; color: #8B7068 !important; }



/* REFINED QUOTATIONS OVERVIEW: wider canvas, stronger card design, dashboard palette */
html, body { background: var(--eh-cream) !important; color: var(--eh-ink) !important; }
.page-container { width: 90.6%; max-width: 1710px; padding: 34px 0 14px; margin: 0 auto; }
.page-heading {
    min-height: 168px; padding: 24px 30px; margin-bottom: 12px;
    border: 1px solid rgba(85,32,29,.10); border-left: 8px solid var(--eh-sage);
    border-radius: 22px; background: linear-gradient(112deg, #55201d 0%, #682a27 68%, #49302a 100%) !important;
    box-shadow: 0 10px 26px rgba(85,32,29,.12); text-align: left;
}
.page-heading::before { top: -160px; left: auto; right: 10%; border-color: rgba(233,221,175,.22); }
.page-heading::after { right: 3%; bottom: -160px; border-color: rgba(233,199,197,.24); }
.heading-kicker { justify-content: flex-start; color: var(--eh-butter) !important; }
.heading-kicker i { background: var(--eh-pink); color: var(--eh-burgundy); }
.page-heading h1 { color: var(--eh-paper) !important; font-size: clamp(34px,4vw,48px); letter-spacing: -.7px; }
.page-heading h1 span { color: var(--eh-butter) !important; }
.page-heading p { max-width: 700px; margin: 0; color: rgba(255,253,248,.82) !important; font-size: 13px; }
.request-reference { border-radius: 14px; padding: 13px 18px; background: var(--eh-butter) !important; color: var(--eh-burgundy) !important; box-shadow: 0 6px 15px rgba(30,10,8,.12); font-size: 10px; }
.custom-alert { border-radius: 12px; }
.request-notice { border-radius: 14px; background: #edf0f4; border-color: var(--eh-blue); }
.service-request-list-section, .quotation-section {
    padding: 18px; border: 1px solid var(--eh-line) !important; border-radius: 18px;
    background: var(--eh-paper) !important; box-shadow: 0 8px 22px rgba(85,32,29,.055);
}
.service-request-list-section .section-heading, .quotation-section .section-heading { padding-bottom: 14px; margin-bottom: 16px; border-bottom-color: var(--eh-line); }
.section-heading h4 { color: var(--eh-burgundy); font-size: 27px; }
.section-heading p { color: var(--eh-muted); font-size: 12px; }
.quotation-count { border-radius: 30px; padding: 9px 14px; background: var(--eh-pink) !important; color: var(--eh-burgundy) !important; }
.service-request-list { gap: 11px; }
.service-request-card {
    position: relative; gap: 22px; padding: 17px 20px; border: 1px solid #e7d8c7 !important;
    border-left: 5px solid var(--eh-pink) !important; border-radius: 15px; background: #fffefa !important;
    box-shadow: 0 3px 10px rgba(85,32,29,.025);
    transition: transform .2s ease, border-color .2s ease, box-shadow .2s ease;
}
.service-request-card:not(.selected):hover { transform: translateY(-2px); border-color: var(--eh-dusty) !important; border-left-color: var(--eh-dusty) !important; background: #fffaf4 !important; box-shadow: 0 9px 20px rgba(85,32,29,.075); }
.service-request-card.selected { border-color: var(--eh-sage) !important; border-left: 5px solid var(--eh-sage) !important; border-radius: 15px; background: #f4f3e9 !important; box-shadow: 0 5px 15px rgba(85,32,29,.055); }
.service-request-card-topline { margin-bottom: 6px; }
.service-request-number { display: inline-flex; align-items: center; gap: 5px; color: var(--eh-dusty); font-size: 10px; letter-spacing: .07em; }
.service-request-status { border-radius: 30px; padding: 6px 11px; background: var(--eh-butter) !important; color: var(--eh-burgundy) !important; }
.service-request-card h5 { color: var(--eh-burgundy); font-size: 20px; margin-bottom: 4px; }
.service-request-card p { color: var(--eh-ink); font-size: 12px; margin-bottom: 9px; }
.service-request-meta { color: var(--eh-muted); gap: 7px 17px; }
.service-request-meta i { color: var(--eh-dusty); }
.view-request-quotations { min-height: 42px; padding: 11px 17px; border: 1px solid var(--eh-burgundy) !important; border-radius: 11px; background: var(--eh-burgundy) !important; color: var(--eh-paper) !important; box-shadow: 0 5px 12px rgba(85,32,29,.12); }
.view-request-quotations:hover { background: var(--eh-sage) !important; border-color: var(--eh-sage) !important; color: #fffdf8 !important; }
.empty-icon { border-radius: 18px; background: var(--eh-pink); color: var(--eh-burgundy); }
.empty-state h5 { color: var(--eh-burgundy); }
.dashboard-footer { border-top-color: var(--eh-line); color: var(--eh-muted); }
.quotation-card { border-radius: 16px; border-color: var(--eh-line); background: var(--eh-paper); }
.quotation-top { background: #f7eee8; border-bottom-color: var(--eh-line); }
.status-badge { border-radius: 30px; }
.status-pending { background: var(--eh-butter); color: var(--eh-burgundy); }
.status-accepted, .response-accepted, .alert-success { background: #e8eadb; color: #626b43; }
.status-rejected, .response-rejected, .alert-danger { background: #f2dddd; color: #8b4f50; }
.quotation-price { background: var(--eh-blue); border-radius: 12px; border-left-color: var(--eh-sage); }
.accept-button, .reject-button { border-radius: 10px; }
.response-message { border-radius: 11px; }
@media (max-width: 800px) { .page-container { width: 93%; padding-top: 22px; } .page-heading { min-height: 0; padding: 24px 22px; } }
@media (max-width: 600px) {
    .page-container { width: 93%; padding-top: 18px; }
    .page-heading { padding: 21px 17px; border-left-width: 5px; border-radius: 16px; }
    .page-heading h1 { font-size: 31px; }
    .service-request-list-section, .quotation-section { padding: 16px 12px; border-radius: 15px; }
    .service-request-card { border-radius: 13px; padding: 15px; }
}



/* COMPACT PAGE SPACING: reduce outer margins and card height */
.page-container {
    width: 99.8% !important;
    max-width: none !important;
    margin: 0 auto !important;
    padding: 6px 0 10px !important;
}
.page-heading {
    min-height: 138px !important;
    margin: 0 0 10px !important;
    padding: 17px 24px !important;
    border-radius: 18px !important;
    column-gap: 20px !important;
    row-gap: 6px !important;
}
.page-heading h1 {
    font-size: clamp(30px, 3.4vw, 40px) !important;
    line-height: 1.02 !important;
}
.page-heading p {
    font-size: 11px !important;
    line-height: 1.45 !important;
}
.heading-kicker {
    margin-bottom: 2px !important;
    font-size: 8px !important;
}
.request-reference {
    padding: 10px 14px !important;
    font-size: 9px !important;
}
.service-request-list-section,
.quotation-section {
    padding: 13px 15px !important;
    margin-top: 0 !important;
    border-radius: 15px !important;
}
.service-request-list-section .section-heading,
.quotation-section .section-heading {
    margin-bottom: 11px !important;
    padding-bottom: 10px !important;
    gap: 8px !important;
}
.service-request-list-section .section-heading h4,
.quotation-section .section-heading h4 {
    font-size: 22px !important;
}
.service-request-list-section .section-heading p,
.quotation-section .section-heading p {
    font-size: 11px !important;
}
.service-request-list {
    gap: 9px !important;
}
.service-request-card {
    gap: 14px !important;
    padding: 11px 14px !important;
    border-radius: 13px !important;
}
.service-request-card-topline {
    margin-bottom: 4px !important;
}
.service-request-number {
    font-size: 9px !important;
}
.service-request-status {
    padding: 5px 9px !important;
    font-size: 9px !important;
}
.service-request-card h5 {
    margin-bottom: 3px !important;
    font-size: 18px !important;
}
.service-request-card p {
    margin-bottom: 7px !important;
    font-size: 11px !important;
}
.service-request-meta {
    gap: 5px 13px !important;
    font-size: 10px !important;
}
.view-request-quotations {
    min-height: 36px !important;
    padding: 8px 13px !important;
    border-radius: 9px !important;
    font-size: 10px !important;
}
@media (max-width: 800px) {
    .page-container {
        width: 99% !important;
        padding: 6px 0 10px !important;
    }
    .page-heading {
        min-height: 0 !important;
        padding: 17px 18px !important;
    }
}
@media (max-width: 600px) {
    .page-container {
        width: 98% !important;
        padding-top: 6px !important;
    }
    .page-heading {
        padding: 16px 14px !important;
        margin-bottom: 9px !important;
    }
    .page-heading h1 {
        font-size: 29px !important;
    }
    .service-request-list-section,
    .quotation-section {
        padding: 12px 10px !important;
    }
    .service-request-card {
        padding: 11px 12px !important;
    }
}


/* FINAL COMPACT, CENTERED CONTENT WIDTH */
.page-container {
    width: min(1280px, 86%) !important;
    max-width: 1280px !important;
    margin: 0 auto !important;
    padding: 18px 0 12px !important;
}
.page-heading {
    min-height: 154px !important;
    margin: 0 0 14px !important;
    padding: 20px 28px !important;
    border-radius: 16px !important;
}
.page-heading h1 {
    font-size: clamp(29px, 3.1vw, 40px) !important;
    line-height: 1.03 !important;
}
.page-heading p {
    font-size: 11px !important;
    line-height: 1.5 !important;
}
.heading-kicker { margin-bottom: 3px !important; }
.request-reference {
    padding: 10px 14px !important;
    font-size: 9px !important;
}
.service-request-list-section,
.quotation-section {
    padding: 17px 18px !important;
    border-radius: 16px !important;
}
.service-request-list-section .section-heading,
.quotation-section .section-heading {
    margin-bottom: 12px !important;
    padding-bottom: 11px !important;
}
.service-request-list-section .section-heading h4,
.quotation-section .section-heading h4 {
    font-size: 22px !important;
}
.service-request-list-section .section-heading p,
.quotation-section .section-heading p {
    font-size: 11px !important;
}
.service-request-list { gap: 9px !important; }
.service-request-card {
    gap: 16px !important;
    padding: 13px 17px !important;
    border-radius: 12px !important;
}
.service-request-card-topline { margin-bottom: 4px !important; }
.service-request-number { font-size: 9px !important; }
.service-request-status { padding: 5px 9px !important; font-size: 9px !important; }
.service-request-card h5 { margin-bottom: 3px !important; font-size: 18px !important; }
.service-request-card p { margin-bottom: 7px !important; font-size: 11px !important; }
.service-request-meta { gap: 5px 14px !important; font-size: 10px !important; }
.view-request-quotations {
    min-height: 36px !important;
    padding: 8px 13px !important;
    border-radius: 9px !important;
    font-size: 10px !important;
}
.dashboard-footer { width: min(1280px, 86%) !important; }

@media (max-width: 800px) {
    .page-container { width: 92% !important; padding-top: 16px !important; }
    .page-heading { min-height: 0 !important; padding: 19px 20px !important; }
}
@media (max-width: 600px) {
    .page-container { width: 94% !important; padding-top: 13px !important; }
    .page-heading { padding: 18px 15px !important; }
    .page-heading h1 { font-size: 29px !important; }
    .service-request-list-section,
    .quotation-section { padding: 14px 11px !important; }
    .service-request-card { padding: 12px !important; }
}

</style>



<style id="butter-yellow-hero-theme">
/* Butter-yellow hero banner with burgundy text for clear contrast */
.page-heading {
    background: linear-gradient(112deg, #e9ddaf 0%, #f1e7c2 58%, #f7edcf 100%) !important;
    border: 1px solid #dfd09b !important;
    border-left: 8px solid #8d9366 !important;
    box-shadow: 0 10px 26px rgba(85, 32, 29, .08) !important;
}
.page-heading h1,
.page-heading h1 span { color: #55201d !important; }
.page-heading p { color: #6d5145 !important; }
.heading-kicker { color: #55201d !important; }
.heading-kicker i { background: #bd8589 !important; color: #55201d !important; }
.page-heading::before { border-color: rgba(141, 147, 102, .28) !important; }
.page-heading::after { border-color: rgba(189, 133, 137, .30) !important; }
.request-reference { background: #55201d !important; color: #fffdf8 !important; }
@media (max-width: 600px) { .page-heading { border-left-width: 5px !important; } }


/* SOFT BLUE BACKGROUND DETAILS */
body {
    position: relative;
    isolation: isolate;
    background-color: var(--eh-cream) !important;
    background-image:
        radial-gradient(ellipse at 4% 18%, rgba(185, 205, 224, .42) 0, rgba(185, 205, 224, .18) 13%, transparent 28%),
        radial-gradient(ellipse at 96% 78%, rgba(190, 207, 224, .38) 0, rgba(190, 207, 224, .16) 15%, transparent 31%),
        radial-gradient(ellipse at 88% 12%, rgba(217, 220, 229, .45) 0, transparent 18%) !important;
}
body::before {
    content: \"\";
    position: fixed;
    inset: 0;
    z-index: -1;
    pointer-events: none;
    opacity: .55;
    background-image:
        radial-gradient(circle, rgba(112, 145, 177, .55) 1.5px, transparent 1.8px),
        radial-gradient(circle, rgba(112, 145, 177, .42) 1.5px, transparent 1.8px),
        radial-gradient(circle at center, transparent 0 76px, rgba(151, 174, 198, .24) 77px 78px, transparent 79px);
    background-size: 22px 22px, 22px 22px, 260px 260px;
    background-position: 28px 150px, calc(100% - 130px) calc(100% - 110px), -90px 45%;
    background-repeat: repeat, repeat, no-repeat;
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



<!-- NAVIGATION MATCHED TO CUSTOMER DASHBOARD -->
<header class="topbar">
    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="center-nav" aria-label="Customer navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_requests.php">My Requests</a>
        <a href="view_quotations.php?request_id=<?php echo $request_id; ?>" class="active" aria-current="page">Quotations</a>
        <a href="my_bookings.php">My Bookings</a>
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
        <a href="my_profile.php" class="top-icon" aria-label="My Profile" title="My Profile">
            <i class="bi bi-person"></i>
        </a>
        <a href="../logout.php" class="top-icon" aria-label="Log Out" title="Log Out">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>
</header>


<!-- MAIN CONTENT -->
<div class="page-container">

    <!-- PAGE INTRO -->
    <div class="page-heading">

        <div class="heading-kicker">
            <span>YOUR EASEHOME SERVICE DESK</span>
            <i class="bi bi-house-heart-fill"></i>
            <span>COMPARE BEFORE YOU CHOOSE</span>
        </div>

        <h1>GOOD CHOICES.<br><span>BETTER HOME CARE.</span></h1>

        <p>
            Review quotations from service providers, compare their prices
            and choose the right care for your home.
        </p>

        <div class="request-reference">
            <i class="bi bi-clipboard-check"></i>
            <?php if ($request_id > 0): ?>
                SERVICE REQUEST #SR<?php echo str_pad((string)$request_id, 4, "0", STR_PAD_LEFT); ?>
            <?php else: ?>
                SELECT A SERVICE REQUEST TO VIEW ITS QUOTATIONS
            <?php endif; ?>
        </div>

    </div>


    <!-- SUCCESS OR ERROR MESSAGE -->
    <?php if ($message !== ""): ?>

        <div class="alert alert-<?php echo htmlspecialchars($message_type); ?> custom-alert">

            <i class="bi bi-info-circle-fill me-2"></i>

            <?php echo htmlspecialchars($message); ?>

        </div>

    <?php endif; ?>


    <?php if ($request_id <= 0): ?>
    <!-- SERVICE REQUEST LIST: shown only on the quotation overview page -->
    <div class="service-request-list-section">
        <div class="section-heading">
            <div>
                <h4>Your Service Requests</h4>
                <p>Select a request below to view the quotations submitted by providers.</p>
            </div>
            <span class="quotation-count">
                <i class="bi bi-clipboard-check me-1"></i>
                <?php echo $service_requests_result->num_rows; ?> Requests
            </span>
        </div>

        <?php if ($service_requests_result->num_rows > 0): ?>
            <div class="service-request-list">
                <?php while ($service_request_row = $service_requests_result->fetch_assoc()): ?>
                    <?php
                        $request_status_label = ucfirst(str_replace("_", " ", (string)$service_request_row["status"]));
                        $request_is_selected = ((int)$service_request_row["request_id"] === $request_id);
                        $request_description = trim((string)$service_request_row["description"]);
                    ?>
                    <article class="service-request-card <?php echo $request_is_selected ? "selected" : ""; ?>">
                        <div class="service-request-card-main">
                            <div class="service-request-card-topline">
                                <span class="service-request-number">
                                    <i class="bi bi-clipboard-check"></i>
                                    Request #SR<?php echo str_pad((string)(int)$service_request_row["request_id"], 4, "0", STR_PAD_LEFT); ?>
                                </span>
                                <span class="service-request-status"><?php echo htmlspecialchars($request_status_label, ENT_QUOTES, "UTF-8"); ?></span>
                            </div>
                            <h5><?php echo htmlspecialchars($service_request_row["category_name"], ENT_QUOTES, "UTF-8"); ?></h5>
                            <p><?php echo htmlspecialchars($request_description !== "" ? $request_description : "No description provided.", ENT_QUOTES, "UTF-8"); ?></p>
                            <div class="service-request-meta">
                                <span><i class="bi bi-geo-alt"></i><?php echo htmlspecialchars($service_request_row["location"] ?: "Location not specified", ENT_QUOTES, "UTF-8"); ?></span>
                                <span><i class="bi bi-calendar3"></i><?php echo !empty($service_request_row["preferred_date"]) ? date("d M Y", strtotime($service_request_row["preferred_date"])) : "Date not specified"; ?></span>
                                <span><i class="bi bi-file-earmark-text"></i><?php echo (int)$service_request_row["quotation_count"]; ?> Quotations</span>
                            </div>
                        </div>
                        <a class="view-request-quotations" href="view_quotations.php?request_id=<?php echo (int)$service_request_row["request_id"]; ?>">
                            <?php echo $request_is_selected ? "Viewing Quotations" : "View Quotations"; ?>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </article>
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <div class="empty-state service-request-empty">
                <div class="empty-icon"><i class="bi bi-clipboard-x"></i></div>
                <h5>No Service Requests Yet</h5>
                <p>Create a service request first. Your requests and their quotations will appear here.</p>
                <a href="create_request.php" class="view-request-quotations">Create Service Request <i class="bi bi-arrow-right"></i></a>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($request_id > 0): ?>

    <!-- ACCEPTED REQUEST NOTICE -->
    <?php if ($request_status["status"] === "accepted"): ?>

        <div class="request-notice">

            <i class="bi bi-check-circle-fill"></i>

            <div>
                <strong>Quotation Already Accepted</strong><br>

                A quotation has already been accepted for this service request.
                No further quotations can be accepted.
            </div>

        </div>

    <?php endif; ?>


    <!-- QUOTATION SECTION -->
    <div class="quotation-section">

        <div class="section-heading">

            <div>

                <h4>Available Quotations</h4>

                <p>
                    Review the details and select the provider you prefer.
                </p>

            </div>

            <span class="quotation-count">

                <i class="bi bi-file-earmark-text me-1"></i>

                <?php echo $result->num_rows; ?> Quotations

            </span>

        </div>


        <?php if ($result->num_rows > 0): ?>

            <?php while ($row = $result->fetch_assoc()): ?>

                <?php

                $status = strtolower($row["status"]);

                $badge_class = "status-default";

                if ($status === "pending") {
                    $badge_class = "status-pending";
                } elseif ($status === "accepted") {
                    $badge_class = "status-accepted";
                } elseif ($status === "rejected") {
                    $badge_class = "status-rejected";
                }

                ?>

                <!-- INDIVIDUAL QUOTATION CARD -->
                <div class="quotation-card">

                    <div class="quotation-top">

                        <h5 class="quotation-title">

                            <i class="bi bi-file-earmark-text me-1"></i>

                            Quotation #<?php echo (int)$row["quotation_id"]; ?>

                        </h5>

                        <span class="status-badge <?php echo $badge_class; ?>">

                            <?php echo htmlspecialchars(ucfirst($status)); ?>

                        </span>

                    </div>


                    <hr class="quotation-divider">


                    <!-- QUOTATION DETAILS -->
                    <div class="quotation-details">

                        <div class="detail-item">

                            <span class="detail-label">
                                Service
                            </span>

                            <div class="detail-value">
                                <?php echo htmlspecialchars($row["category_name"]); ?>
                            </div>

                        </div>


                        <div class="detail-item">

                            <span class="detail-label">
                                Provider ID
                            </span>

                            <div class="detail-value">
                                #<?php echo (int)$row["provider_id"]; ?>
                            </div>

                        </div>


                        <div class="detail-item">

                            <span class="detail-label">
                                Description
                            </span>

                            <div class="detail-value">
                                <?php echo htmlspecialchars($row["description"]); ?>
                            </div>

                        </div>


                        <div class="detail-item">

                            <span class="detail-label">
                                Location
                            </span>

                            <div class="detail-value">

                                <i class="bi bi-geo-alt"></i>

                                <?php echo htmlspecialchars($row["location"]); ?>

                            </div>

                        </div>

                    </div>


                    <!-- QUOTATION PRICE -->
                    <div class="quotation-price">

                        <span class="price-label">
                            Total Quotation Amount
                        </span>

                        <h4 class="price-value">

                            RM <?php echo number_format(
                                (float)$row["amount"],
                                2
                            ); ?>

                        </h4>

                    </div>


                    <!-- PENDING QUOTATION ACTIONS -->
                    <?php if (
                        $status === "pending" &&
                        $request_status["status"] === "pending"
                    ): ?>

                        <div class="quotation-actions">

                            <!-- ACCEPT FORM -->
                            <form method="POST"
                                  onsubmit="return confirm('Accept this quotation? All other pending quotations for this request will be rejected.');">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>"
                                >

                                <input
                                    type="hidden"
                                    name="request_id"
                                    value="<?php echo $request_id; ?>"
                                >

                                <input
                                    type="hidden"
                                    name="quotation_id"
                                    value="<?php echo (int)$row["quotation_id"]; ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="accept"
                                >

                                <button type="submit" class="btn accept-button">

                                    <i class="bi bi-check-circle me-1"></i>
                                    Accept Quotation

                                </button>

                            </form>


                            <!-- REJECT FORM -->
                            <form method="POST"
                                  onsubmit="return confirm('Are you sure you want to reject this quotation?');">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?php echo htmlspecialchars($_SESSION["csrf_token"]); ?>"
                                >

                                <input
                                    type="hidden"
                                    name="request_id"
                                    value="<?php echo $request_id; ?>"
                                >

                                <input
                                    type="hidden"
                                    name="quotation_id"
                                    value="<?php echo (int)$row["quotation_id"]; ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="reject"
                                >

                                <button type="submit" class="btn reject-button">

                                    <i class="bi bi-x-circle me-1"></i>
                                    Reject Quotation

                                </button>

                            </form>

                        </div>


                    <!-- ACCEPTED QUOTATION -->
                    <?php elseif ($status === "accepted"): ?>

                        <div class="response-message response-accepted">

                            <i class="bi bi-check-circle-fill"></i>

                            <span>
                                You have accepted this quotation.
                                Your booking is confirmed.
                            </span>

                        </div>


                    <!-- REJECTED QUOTATION -->
                    <?php elseif ($status === "rejected"): ?>

                        <div class="response-message response-rejected">

                            <i class="bi bi-x-circle-fill"></i>

                            <span>
                                This quotation was not selected for this service request.
                            </span>

                        </div>

                    <?php endif; ?>

                </div>

            <?php endwhile; ?>


        <?php else: ?>

            <!-- EMPTY STATE -->
            <div class="empty-state">

                <div class="empty-icon">

                    <i class="bi bi-file-earmark-x"></i>

                </div>

                <h5>No Quotations Available</h5>

                <p>
                    No providers have submitted quotations for this request yet.
                    Please check again later.
                </p>

            </div>

        <?php endif; ?>

    </div>

    <?php endif; ?>

</div>

<footer class="dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$stmt->close();
$conn->close();
?>
