
<?php
session_start();

require_once "../config/database.php";
require_once "../includes/notification_helper.php";

// =====================================
// CUSTOMER LOGIN CHECK
// =====================================

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["role"]) ||
    $_SESSION["role"] !== "customer"
) {
    header("Location: ../login.php");
    exit();
}

$user_id = (int) $_SESSION["user_id"];
$full_name = $_SESSION["full_name"] ?? "Customer";

// =====================================
// NOTIFICATIONS
// =====================================

$unread_notifications = getUnreadNotificationCount($conn, $user_id);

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

// =====================================
// GET CUSTOMER ID
// =====================================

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

$customer_id = (int) $customer["customer_id"];

// =====================================
// DATE VALIDATION
// =====================================

$today = date("Y-m-d");

$selected_date = $_GET["date"] ?? "";

if ($selected_date !== "") {

    $date_object = DateTime::createFromFormat(
        "!Y-m-d",
        $selected_date
    );

    if (
        !$date_object ||
        $date_object->format("Y-m-d") !== $selected_date ||
        $selected_date < $today
    ) {
        $selected_date = "";
    }
}

// =====================================
// GET SERVICE CATEGORIES
// =====================================

$categories = $conn->query("
    SELECT category_id, category_name
    FROM service_categories
    ORDER BY category_name ASC
");

if (!$categories) {
    die("Unable to retrieve service categories.");
}

$category_list = [];

while ($category = $categories->fetch_assoc()) {
    $category_list[] = $category;
}

// =====================================
// FORM VARIABLES
// =====================================

$message = "";

$form_category = "";
$form_description = "";
$form_location = "";
$form_date = $selected_date;

// Show a compact success popup after returning to this page.
$show_success_popup = (($_GET["request"] ?? "") === "success");

// =====================================
// NOTIFICATION DROPDOWN: CSRF + MARK AS READ
// =====================================

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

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

    header("Location: create_request.php" . (!empty($_GET["date"]) ? "?date=" . urlencode($_GET["date"]) : ""));
    exit();
}

// =====================================
// HANDLE SERVICE REQUEST SUBMISSION
// =====================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $category_id = (int) ($_POST["category_id"] ?? 0);

    $description = trim($_POST["description"] ?? "");

    $location = trim($_POST["location"] ?? "");

    $preferred_date = $_POST["preferred_date"] ?? "";

    // Validate date

    $date_object = DateTime::createFromFormat(
        "!Y-m-d",
        $preferred_date
    );

    $valid_date = (
        $date_object &&
        $date_object->format("Y-m-d") === $preferred_date &&
        $preferred_date >= $today
    );

    if ($category_id <= 0) {

        $message = "Please select a home service category.";

    } elseif (empty($description)) {

        $message = "Please describe the problem before submitting.";

    } elseif (empty($location)) {

        $message = "Please enter the service location.";

    } elseif (!$valid_date) {

        $message = "Please choose a valid preferred service date (today or a future date).";

    } else {

        // Verify selected category

        $check = $conn->prepare("
            SELECT category_id, category_name
            FROM service_categories
            WHERE category_id = ?
        ");

        $check->bind_param("i", $category_id);
        $check->execute();

        $selected_category = $check->get_result()->fetch_assoc();

        $check->close();

        if (!$selected_category) {

            $message = "Invalid service category.";

        } else {

            try {

                $conn->begin_transaction();

                // 1. INSERT SERVICE REQUEST

                $stmt = $conn->prepare("
                    INSERT INTO service_requests
                    (
                        customer_id,
                        category_id,
                        description,
                        location,
                        preferred_date,
                        status
                    )
                    VALUES (?, ?, ?, ?, ?, 'pending')
                ");

                $stmt->bind_param(
                    "iisss",
                    $customer_id,
                    $category_id,
                    $description,
                    $location,
                    $preferred_date
                );

                $stmt->execute();

                $request_id = (int) $conn->insert_id;

                $stmt->close();

                // 2. FIND VERIFIED PROVIDERS

                $provider_stmt = $conn->prepare("
                    SELECT DISTINCT
                        p.provider_id,
                        p.user_id
                    FROM provider_services ps
                    INNER JOIN provider p
                        ON ps.provider_id = p.provider_id
                    WHERE ps.category_id = ?
                    AND p.verification_status = 'verified'
                ");

                $provider_stmt->bind_param("i", $category_id);

                $provider_stmt->execute();

                $matched_providers = $provider_stmt->get_result();

                // 3. PREPARE MATCHING STATEMENT

                $match_stmt = $conn->prepare("
                    INSERT INTO service_request_matches
                    (
                        request_id,
                        provider_id,
                        match_status
                    )
                    VALUES (?, ?, 'pending')
                ");

                // 4. PREPARE NOTIFICATION STATEMENT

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

                $title = "New Service Request";

                $notification_type = "service_request";

                // 5. MATCH PROVIDERS AND SEND NOTIFICATIONS

                while ($provider = $matched_providers->fetch_assoc()) {

                    $matched_provider_id =
                        (int) $provider["provider_id"];

                    $provider_user_id =
                        (int) $provider["user_id"];

                    // Create matching record

                    $match_stmt->bind_param(
                        "ii",
                        $request_id,
                        $matched_provider_id
                    );

                    $match_stmt->execute();

                    // Create provider notification

                    $notification_message =
                        "A new " .
                        $selected_category["category_name"] .
                        " service request is available in " .
                        $location . ".";

                    $notification_stmt->bind_param(
                        "isssi",
                        $provider_user_id,
                        $title,
                        $notification_message,
                        $notification_type,
                        $request_id
                    );

                    $notification_stmt->execute();
                }

                $provider_stmt->close();

                $match_stmt->close();

                $notification_stmt->close();

                // 6. COMMIT DATABASE CHANGES

                $conn->commit();

                // 7. REDIRECT CUSTOMER

                header("Location: create_request.php?request=success");
                exit();

            } catch (Throwable $e) {

                $conn->rollback();

                error_log(
                    "Service request error: " . $e->getMessage()
                );

                $message = "Unable to submit your request. Please try again.";
            }
        }
    }

    // Restore submitted values

    $form_category = $_POST["category_id"] ?? "";

    $form_description = $_POST["description"] ?? "";

    $form_location = $_POST["location"] ?? "";

    $form_date = $_POST["preferred_date"] ?? "";
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Create Service Request | EaseHome</title>

    <!-- BOOTSTRAP -->

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <!-- BOOTSTRAP ICONS -->

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >

    <!-- GOOGLE FONTS -->

    <link
        href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&display=swap"
        rel="stylesheet"
    >

    <style>

        /* =====================================
           EASEHOME THEME
        ===================================== */

        :root {

            --cream: #fffcf8;
            --soft-cream: #fff8f2;

            --olive: #4b2a24;
            --green: #49677f;
            --yellow: #c8d9e8;

            --pink: #e7c9c5;
            --dusty-rose: #a96f68;

            --brown: #4b2a24;
            --muted: #8a7770;

            --border: #e3d5cc;
            --white: #FFFFFF;

            --coral: #a96f68;
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
        }

        body {

            margin: 0;

            min-height: 100vh;

            background-color: var(--cream);

            background-image:
                radial-gradient(
                    circle at 88% 8%,
                    rgba(216,164,175,.13),
                    transparent 24%
                ),
                repeating-linear-gradient(
                    90deg,
                    rgba(255,255,255,.16) 0,
                    rgba(255,255,255,.16) 40px,
                    rgba(225,213,198,.10) 40px,
                    rgba(225,213,198,.10) 80px
                );

            background-attachment: fixed;

            color: var(--brown);

            font-family: 'Nunito', sans-serif;

            overflow-x: hidden;
        }

        a {
            text-decoration: none;
        }


        /* =====================================
           TOP NAVIGATION
        ===================================== */

        .page-navbar {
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
            background: #fffcf8;
            border-bottom: 1px solid rgba(85,32,29,.16);
            box-shadow: none;
        }

        /* LOGO */

        .navbar-brand {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            width: fit-content;
            color: #55201D !important;
            font-family: 'Caveat', cursive;
            font-size: 35px;
            font-weight: 700;
            line-height: 1;
            white-space: nowrap;
            margin: 0;
        }

        .navbar-brand i {
            font-size: 22px;
            color: #55201D;
        }

        /* CENTRED NAVIGATION */

        .navbar-menu {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: clamp(20px, 2.1vw, 34px);
            white-space: nowrap;
        }

        .navbar-menu a {
            position: relative;
            display: inline-flex;
            align-items: center;
            padding: 10px 0;
            color: #55201D;
            font-size: 11px;
            font-weight: 900;
            letter-spacing: .55px;
            line-height: 1;
            text-transform: uppercase;
            transition: color .2s ease;
        }

        .navbar-menu a:hover {
            color: #8D9366;
        }

        /* ACTIVE PAGE */

        .navbar-menu a.active {
            color: #55201D;
        }

        .navbar-menu a.active::after {
            content: "";
            position: absolute;
            left: 0;
            right: 0;
            bottom: -9px;
            height: 2px;
            background: #BD8589;
        }

        /* RIGHT NAVIGATION ICONS */

        .nav-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 18px;
            margin: 0;
            padding: 0;
        }

        .nav-icon {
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
            color: #55201D;
            font-size: 15px;
            transition: color .2s ease;
        }

        .nav-icon:hover {
            background: transparent;
            color: #a96f68;
        }

        .notification-badge {
            position: absolute;
            top: -8px;
            right: -8px;
            min-width: 19px;
            height: 19px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 4px;
            border-radius: 50%;
            background: #E63946;
            color: white;
            font-size: 10px;
            font-weight: 900;
            border: 2px solid #fffcf8;
        }

        /* MOBILE MENU */

        .navbar-toggler {

            display: none;

            background: transparent;

            border: 1px solid var(--border);

            border-radius: 10px;

            padding: 7px 11px;

            color: #4b2a24;

            font-size: 22px;
        }


        /* =====================================
           MAIN PAGE CONTAINER
        ===================================== */

        .request-container {

            max-width: 1260px;

            margin: 0 auto;

            padding: 24px 30px 45px;
        }


        /* =====================================
           BREADCRUMB
        ===================================== */

        .breadcrumb-area {

            display: flex;

            align-items: center;

            gap: 9px;

            margin-bottom: 17px;

            color: var(--muted);

            font-size: 11px;

            font-weight: 700;
        }

        .breadcrumb-area a {

            color: var(--muted);
        }

        .breadcrumb-area a:hover {

            color: var(--green);
        }

        .breadcrumb-area .current {

            color: var(--coral);
        }


        /* =====================================
           HERO SECTION
        ===================================== */

        .hero-card {

            display: grid;

            grid-template-columns: 1fr 1fr;

            align-items: center;

            gap: 30px;

            padding: 20px;

            background: var(--soft-cream);

            border: 1px solid var(--border);

            border-radius: 19px;

            box-shadow:
                0 9px 28px rgba(107,64,59,.06);

            margin-bottom: 22px;
        }

        /* HERO IMAGE */

        .hero-image-wrapper {

            position: relative;

            height: 290px;

            overflow: hidden;

            border-radius: 15px;

            background: var(--pink);
        }

        .hero-image-wrapper img {

            width: 100%;

            height: 100%;

            object-fit: cover;

            display: block;

            transition: opacity .3s ease;
        }

        .image-caption {

            position: absolute;

            bottom: 15px;

            left: 15px;

            background: rgba(255,250,240,.94);

            color: var(--brown);

            border: 1px solid var(--border);

            padding: 8px 13px;

            border-radius: 30px;

            font-size: 10px;

            font-weight: 800;
        }

        .image-caption i {

            color: var(--coral);

            margin-right: 5px;
        }

        /* HERO CONTENT */

        .hero-content {

            padding: 8px 15px 8px 0;
        }

        .hero-eyebrow {

            display: flex;

            align-items: center;

            flex-wrap: wrap;

            gap: 9px;

            margin-bottom: 13px;
        }

        .hero-eyebrow span {

            color: var(--green);

            font-size: 9px;

            font-weight: 900;

            letter-spacing: 1.3px;

            text-transform: uppercase;
        }

        .hero-tag {

            background: var(--pink);

            color: var(--brown);

            border-radius: 20px;

            padding: 5px 10px;

            font-size: 8px;

            font-weight: 900;

            letter-spacing: .4px;
        }

        .hero-content h1 {

            color: var(--brown);

            font-family: Georgia, serif;

            font-size: clamp(30px, 3vw, 43px);

            font-weight: 700;

            line-height: 1.08;

            margin-bottom: 12px;
        }

        .hero-content h1 em {

            display: block;

            color: var(--coral);

            font-weight: 500;
        }

        .hero-description {

            color: var(--muted);

            font-size: 12px;

            line-height: 1.8;

            max-width: 470px;

            margin-bottom: 17px;
        }

        /* CATEGORY SELECT */

        .category-label {

            display: block;

            color: var(--brown);

            font-size: 11px;

            font-weight: 900;

            margin-bottom: 7px;
        }

        .category-select {

            width: 100%;

            height: 46px;

            border: 1px solid var(--border);

            border-radius: 10px;

            padding: 0 13px;

            background: #fff8f2;

            color: var(--brown);

            font-family: 'Nunito', sans-serif;

            font-size: 12px;

            font-weight: 700;

            outline: none;

            transition: .2s;
        }

        .category-select:focus {

            border-color: var(--green);

            box-shadow: 0 0 0 3px rgba(141,139,76,.12);
        }

        /* TRUST BADGES */

        .trust-badges {

            display: flex;

            align-items: center;

            flex-wrap: wrap;

            gap: 9px;

            margin-top: 12px;

            margin-bottom: 17px;
        }

        .trust-badge {

            display: inline-flex;

            align-items: center;

            gap: 6px;

            border: 1px solid var(--border);

            border-radius: 30px;

            padding: 6px 11px;

            background: white;

            color: var(--muted);

            font-size: 10px;

            font-weight: 700;
        }

        .trust-badge i {

            color: var(--coral);

        }

        /* HERO BUTTON */

        .continue-btn {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            gap: 12px;

            padding: 12px 20px;

            border: none;

            border-radius: 30px;

            background: var(--brown);

            color: white;

            font-size: 11px;

            font-weight: 900;

            transition: .2s;
        }

        .continue-btn:hover {

            background: var(--olive);

            color: white;

            transform: translateY(-2px);
        }


        /* =====================================
           INFORMATION BANNER
        ===================================== */

        .care-banner {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 20px;

            padding: 20px 24px;

            background: linear-gradient(
                110deg,
                #e7c9c5,
                #c8d9e8
            );

            border-radius: 16px;

            margin-bottom: 28px;

            overflow: hidden;
        }

        .care-banner h3 {

            font-family: Georgia, serif;

            font-style: italic;

            color: var(--coral);

            font-size: 23px;

            font-weight: 700;

            margin-bottom: 5px;
        }

        .care-banner p {

            color: var(--brown);

            font-size: 11px;

            line-height: 1.7;

            margin: 0;

            max-width: 650px;
        }

        .care-banner-art {

            min-width: 200px;

            height: 75px;

            display: flex;

            align-items: center;

            justify-content: center;

            border-radius: 12px;

            background: rgba(255,250,240,.75);
        }

        .care-banner-art i {

            color: var(--coral);

            font-size: 39px;
        }


        /* =====================================
           FORM SECTION HEADING
        ===================================== */

        .form-heading {

            display: flex;

            align-items: flex-end;

            justify-content: space-between;

            gap: 15px;

            margin-bottom: 15px;
        }

        .section-eyebrow {

            display: flex;

            align-items: center;

            gap: 8px;

            color: var(--green);

            font-size: 9px;

            font-weight: 900;

            letter-spacing: 1.2px;

            text-transform: uppercase;

            margin-bottom: 8px;
        }

        .section-eyebrow::before {

            content: "";

            width: 18px;

            height: 2px;

            background: var(--coral);
        }

        .form-heading h2 {

            font-family: Georgia, serif;

            font-size: 27px;

            font-weight: 700;

            color: var(--brown);

            margin: 0 0 5px;
        }

        .form-heading p {

            font-size: 11px;

            color: var(--muted);

            margin: 0;
        }

        .step-badge {

            padding: 7px 12px;

            border-radius: 20px;

            background: var(--pink);

            color: var(--coral);

            font-size: 9px;

            font-weight: 900;

            white-space: nowrap;
        }


        /* =====================================
           REQUEST FORM CARD
        ===================================== */

        .request-form-card {

            padding: 25px;

            background: var(--soft-cream);

            border: 1px solid var(--border);

            border-radius: 17px;

            box-shadow: 0 8px 25px rgba(107,64,59,.05);
        }

        .form-group {

            margin-bottom: 19px;
        }

        .form-label {

            display: flex;

            align-items: center;

            gap: 8px;

            color: var(--brown);

            font-size: 11px;

            font-weight: 900;

            margin-bottom: 9px;
        }

        .form-label i {

            color: var(--coral);

            font-size: 13px;
        }

        .required {

            color: var(--coral);
        }

        .form-control {

            width: 100%;

            border: 1px solid #e3d5cc;

            border-radius: 9px;

            padding: 12px 13px;

            background: #fff8f2;

            color: var(--brown);

            font-family: 'Nunito', sans-serif;

            font-size: 12px;

            transition: .2s;
        }

        .form-control::placeholder {

            color: #a99790;

            font-size: 11px;
        }

        .form-control:focus {

            border-color: var(--green);

            box-shadow: 0 0 0 3px rgba(141,139,76,.12);

            background: white;

            outline: none;
        }

        textarea.form-control {

            resize: vertical;

            line-height: 1.7;

            min-height: 75px;
        }

        .form-hint {

            display: block;

            color: var(--muted);

            font-size: 9px;

            line-height: 1.6;

            margin-top: 6px;
        }

        /* TWO COLUMN FIELDS */

        .form-row {

            display: grid;

            grid-template-columns: 1fr 1fr;

            gap: 20px;
        }

        /* SELECTED DATE */

        .selected-date {

            display: flex;

            align-items: center;

            gap: 9px;

            padding: 12px 14px;

            background: #f5e9e5;

            border: 1px solid #e3d5cc;

            border-radius: 9px;

            color: var(--brown);

            font-size: 11px;

            margin-bottom: 18px;
        }

        .selected-date i {

            color: var(--green);

            font-size: 17px;
        }

        /* ERROR */

        .custom-alert {

            background: var(--pink);

            color: #4b2a24;

            border: 1px solid #e7c9c5;

            border-radius: 10px;

            padding: 13px 15px;

            font-size: 11px;

            font-weight: 800;

            margin-bottom: 20px;
        }

        /* SUBMIT BUTTON */

        .submit-btn {

            width: 100%;

            display: flex;

            align-items: center;

            justify-content: center;

            gap: 10px;

            border: none;

            border-radius: 30px;

            padding: 14px;

            background: var(--brown);

            color: white;

            font-family: 'Nunito', sans-serif;

            font-size: 11px;

            font-weight: 900;

            transition: .2s;
        }

        .submit-btn:hover {

            background: var(--olive);

            color: white;

            transform: translateY(-2px);
        }

        .bottom-note {

            text-align: center;

            color: var(--muted);

            font-size: 9px;

            line-height: 1.7;

            margin-top: 13px;
        }

        .bottom-note i {

            color: var(--green);

            margin-right: 4px;
        }


        /* =====================================
           FOOTER
        ===================================== */

        .page-footer {

            width: 100%;

            min-height: 70px;

            display: flex;

            align-items: center;

            justify-content: center;

            padding: 18px 20px;

            background: var(--soft-cream);

            border-top: 1px solid var(--border);

            color: var(--muted);

            text-align: center;

            font-size: 9px;

            font-weight: 700;

            letter-spacing: 1.2px;

            text-transform: uppercase;
        }


        /* =====================================
           RESPONSIVE DESIGN
        ===================================== */

        @media (max-width: 1000px) {

            .navbar-menu {
                gap: 17px;
            }

            .navbar-menu a {
                font-size: 11px;
            }

            .hero-card {
                gap: 20px;
            }

            .hero-content h1 {
                font-size: 34px;
            }

        }

        @media (max-width: 768px) {

            .page-navbar {
                display: flex;
                min-height: 72px;
                padding: 9px 4%;
            }

            .navbar-brand {
                font-size: 30px;
            }

            .navbar-toggler {
                display: block;
            }

            .navbar-menu {

                display: none;

                position: absolute;

                top: 100%;

                left: 0;

                right: 0;

                flex-direction: column;

                align-items: stretch;

                gap: 5px;

                padding: 15px 5%;

                background: var(--soft-cream);

                border-bottom: 1px solid var(--border);

                box-shadow: 0 8px 15px rgba(107,64,59,.07);
            }

            .navbar-menu.show {
                display: flex;
            }

            .navbar-menu a {
                padding: 11px 5px;
                font-size: 13px;
            }

            .navbar-menu a.active::after {
                width: 35px;
            }

            .nav-actions {
                margin-left: auto;
                margin-right: 10px;
            }

            .nav-icon {
                width: 24px;
                height: 30px;
                min-width: 24px;
                font-size: 14px;
            }

            .request-container {
                padding: 22px 4% 40px;
            }

            .hero-card {
                grid-template-columns: 1fr;
                padding: 16px;
            }

            .hero-image-wrapper {
                height: 270px;
            }

            .hero-content {
                padding: 10px 5px;
            }

            .hero-content h1 {
                font-size: 37px;
            }

            .care-banner {
                padding: 18px;
            }

        }

        @media (max-width: 576px) {

            .navbar-brand {
                font-size: 27px;
            }

            .navbar-brand i {
                font-size: 22px;
            }

            .nav-actions {
                gap: 12px;
            }

            .hero-image-wrapper {
                height: 215px;
            }

            .hero-content h1 {
                font-size: 32px;
            }

            .hero-description {
                font-size: 11px;
            }

            .care-banner {
                align-items: flex-start;
            }

            .care-banner h3 {
                font-size: 19px;
            }

            .care-banner p {
                font-size: 10px;
            }

            .care-banner-art {
                display: none;
            }

            .form-heading h2 {
                font-size: 23px;
            }

            .step-badge {
                font-size: 8px;
            }

            .request-form-card {
                padding: 18px 15px;
            }

            .form-row {
                grid-template-columns: 1fr;
                gap: 0;
            }

        }


        /* =====================================================
           NAVIGATION MATCHED TO customer/dashboard.php
           Keep these values aligned with the dashboard reference.
        ===================================================== */
        .page-navbar {
            position: sticky !important;
            top: 0;
            z-index: 1050;
            display: grid !important;
            grid-template-columns: 1fr auto 1fr !important;
            align-items: center;
            gap: 24px;
            width: 100%;
            min-height: 57px !important;
            padding: 7px 4.5% !important;
            margin: 0;
            background: #fff8e9 !important;
            border-bottom: 1px solid rgba(85,32,29,.2) !important;
            box-shadow: none !important;
        }

        .navbar-brand {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            width: fit-content;
            margin: 0;
            padding: 0;
            color: #55201d !important;
            font-family: 'Caveat', cursive !important;
            font-size: 31px !important;
            font-weight: 700;
            line-height: 1;
            white-space: nowrap;
        }

        .navbar-brand i {
            color: #55201d !important;
            font-size: 19px !important;
        }

        .navbar-menu {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: clamp(13px, 2vw, 27px) !important;
            white-space: nowrap;
        }

        .navbar-menu a {
            position: relative;
            display: inline-flex;
            align-items: center;
            padding: 10px 0;
            color: #55201d !important;
            font-family: 'Nunito', sans-serif;
            font-size: 9px !important;
            font-weight: 900 !important;
            letter-spacing: .65px !important;
            line-height: 1;
            text-transform: uppercase;
            transition: color .2s ease;
        }

        .navbar-menu a:hover,
        .navbar-menu a.active {
            color: #55201d !important;
        }

        .navbar-menu a.active::after {
            content: "";
            position: absolute;
            left: 0;
            right: 0;
            bottom: -8px !important;
            height: 2px !important;
            background: #bd8589 !important;
        }

        .nav-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 9px !important;
            margin: 0;
            padding: 0;
        }

        .nav-icon {
            position: relative;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 31px !important;
            height: 31px !important;
            min-width: 31px !important;
            padding: 0;
            border: 0 !important;
            border-radius: 0 !important;
            background: transparent !important;
            color: #55201d !important;
            font-size: 14px !important;
            box-shadow: none !important;
            transition: .2s ease;
        }

        .nav-icon:hover {
            background: #e7c9c5 !important;
            color: #55201d !important;
        }

        .notification-badge {
            position: absolute;
            top: -5px;
            right: -5px;
            display: flex;
            align-items: center;
            justify-content: center;
            min-width: 19px;
            height: 19px;
            padding: 0 4px;
            border: 2px solid #fff8e9;
            border-radius: 50%;
            background: #e63946;
            color: #fff;
            font-size: 10px;
            font-weight: 900;
            line-height: 1;
        }

        @media (max-width: 1000px) {
            .page-navbar {
                padding-right: 3% !important;
                padding-left: 3% !important;
                gap: 12px;
            }

            .navbar-menu {
                gap: 13px !important;
            }

            .navbar-menu a {
                font-size: 9px !important;
            }
        }

        @media (max-width: 768px) {
            .page-navbar {
                display: flex !important;
                flex-wrap: wrap;
                min-height: 57px !important;
                padding: 7px 4% !important;
            }

            .navbar-brand {
                font-size: 30px !important;
            }

            .navbar-brand i {
                font-size: 19px !important;
            }

            .navbar-toggler {
                margin-left: 8px;
            }

            .navbar-menu {
                order: 3;
                width: 100%;
                justify-content: center;
                flex-wrap: wrap;
                gap: 12px 20px !important;
            }

            .navbar-menu a {
                padding: 9px 0;
                font-size: 9px !important;
            }

            .navbar-menu a.active::after {
                bottom: 0 !important;
                width: 100%;
            }

            .nav-actions {
                margin-left: auto;
                margin-right: 0;
                gap: 9px !important;
            }
        }

    

        /* =====================================
           COMPACT FOOTER (MATCH MY REQUESTS)
        ===================================== */
        .request-container {
            padding-bottom: 22px !important;
        }

        /* Match the footer treatment used on the customer dashboard */
        .dashboard-footer {
            margin-top: 12px;
            padding: 18px 0 0;
            border-top: 1px solid var(--eh-line);
            color: var(--eh-muted);
            font-size: 9px;
            letter-spacing: .4px;
            text-align: center;
        }

        /* Subtle background accents, keeping the dashboard cream base */
        body {
            background-color: var(--cream) !important;
            background-image:
                radial-gradient(circle at 8% 18%, rgba(231, 201, 197, .24), transparent 26%),
                radial-gradient(circle at 94% 72%, rgba(200, 217, 232, .26), transparent 28%) !important;
            background-attachment: fixed;
        }

        @media (max-width: 768px) {
            .request-container {
                padding-bottom: 18px !important;
            }
            .dashboard-footer {
                padding: 16px 0 0 !important;
                font-size: 8px !important;
                letter-spacing: .35px !important;
            }
        }

    
        /* EASEHOME CUSTOMER ANNOUNCEMENT BAR: slow continuous right-to-left loop */
        .customer-announcement {
            width: 100%;
            height: 36px;
            min-height: 36px;
            overflow: hidden;
            background: linear-gradient(90deg, #4b2a24, #65483f 55%, #49677f);
            color: #fffcf8;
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
        .customer-announcement-item i { color: #c8d9e8; font-size: 13px; flex: 0 0 auto; }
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
            background: #fffcf8 !important;
            border-bottom: 1px solid #e3d5cc !important;
            box-shadow: none !important;
        }
        .topbar .nav-brand {
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            width: fit-content !important;
            margin: 0 !important;
            padding: 0 !important;
            color: #4b2a24 !important;
            white-space: nowrap !important;
            text-decoration: none !important;
        }
        .topbar .nav-brand span {
            color: #4b2a24 !important;
            font-family: 'Caveat', cursive !important;
            font-size: 31px !important;
            font-weight: 700 !important;
            line-height: 1 !important;
        }
        .topbar .nav-brand i { color: #4b2a24 !important; font-size: 19px !important; }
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
            color: #4b2a24 !important;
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
        .topbar .center-nav a.active { color: #49677f !important; }
        .topbar .center-nav a.active::after {
            content: '' !important;
            position: absolute !important;
            left: 0 !important;
            right: 0 !important;
            bottom: -8px !important;
            height: 2px !important;
            background: #a96f68 !important;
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
            background: #e7c9c5 !important;
            color: #4b2a24 !important;
            font-size: 14px !important;
            text-decoration: none !important;
            box-shadow: none !important;
            transition: .2s ease !important;
        }
        .topbar .top-actions .top-icon:hover {
            background: #c8d9e8 !important;
            color: #4b2a24 !important;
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

    
        /* EXACT CUSTOMER DASHBOARD FOOTER REFERENCE */
        .dashboard-footer {
            display: block !important;
            width: 100vw !important;
            max-width: none !important;
            min-height: 0 !important;
            height: auto !important;
            margin-top: 12px !important;
            margin-left: calc(50% - 50vw) !important;
            padding: 17px 5.2vw 22px !important;
            box-sizing: border-box !important;
            border-top: 1px solid #EADFCF !important;
            background: transparent !important;
            color: #8B7168 !important;
            font-family: 'Nunito', sans-serif !important;
            font-size: 8px !important;
            font-weight: 400 !important;
            letter-spacing: 1px !important;
            line-height: normal !important;
            text-align: center !important;
        }

        @media (max-width: 820px) {
            .dashboard-footer {
                width: 100vw !important;
                margin-left: calc(50% - 50vw) !important;
            }
        }

        @media (max-width: 600px) {
            .dashboard-footer {
                padding: 16px 16px 22px !important;
            }
        }

        /* Keep the page background softly decorative, without stripes or patterns. */
        body {
            background-color: #FFF8E9 !important;
            background-image:
                radial-gradient(circle at 8% 18%, rgba(231, 201, 197, .20), transparent 26%),
                radial-gradient(circle at 94% 72%, rgba(200, 217, 232, .22), transparent 28%) !important;
            background-attachment: fixed !important;
        }


        /* =====================================================
           EASEHOME EDITORIAL POLISH
           Decorative enhancement only. Existing layout, form
           structure, PHP processing and footer remain unchanged.
        ===================================================== */
        body {
            position: relative;
            isolation: isolate;
            background-color: #FFF8E9 !important;
            background-image:
                radial-gradient(ellipse at 5% 14%, rgba(231, 201, 197, .30) 0, rgba(231, 201, 197, 0) 30%),
                radial-gradient(ellipse at 96% 46%, rgba(200, 217, 232, .34) 0, rgba(200, 217, 232, 0) 29%),
                radial-gradient(ellipse at 42% 100%, rgba(231, 201, 197, .14) 0, rgba(231, 201, 197, 0) 34%) !important;
            background-attachment: fixed !important;
        }

        /* Fine decorative halo behind the page content */
        .hero-card {
            position: relative;
            isolation: isolate;
            overflow: hidden;
            background:
                radial-gradient(circle at 96% 7%, rgba(200,217,232,.24), transparent 25%),
                radial-gradient(circle at 4% 100%, rgba(231,201,197,.18), transparent 28%),
                var(--soft-cream) !important;
            box-shadow: 0 12px 34px rgba(75,42,36,.065), 0 2px 7px rgba(75,42,36,.025) !important;
        }
        .hero-card::after {
            content: "✦";
            position: absolute;
            top: 17px;
            right: 22px;
            z-index: 0;
            color: rgba(169,111,104,.28);
            font-size: 28px;
            line-height: 1;
            pointer-events: none;
        }
        .hero-content,
        .hero-image-wrapper { position: relative; z-index: 1; }
        .hero-image-wrapper {
            box-shadow: 0 10px 24px rgba(75,42,36,.10);
        }
        .hero-image-wrapper::after {
            content: "";
            position: absolute;
            inset: 0;
            border: 1px solid rgba(255,252,248,.38);
            border-radius: inherit;
            pointer-events: none;
        }
        .hero-eyebrow span { letter-spacing: 1.45px; }
        .hero-tag {
            box-shadow: inset 0 0 0 1px rgba(169,111,104,.10);
        }
        .hero-content h1 { letter-spacing: -.7px; }

        /* A little more presence for the home-care message */
        .care-banner {
            position: relative;
            border: 1px solid rgba(169,111,104,.10);
            box-shadow: 0 8px 22px rgba(75,42,36,.045);
        }
        .care-banner::before,
        .care-banner::after {
            content: "";
            position: absolute;
            border: 1px solid rgba(255,252,248,.48);
            border-radius: 50%;
            pointer-events: none;
        }
        .care-banner::before {
            width: 116px;
            height: 116px;
            right: 155px;
            top: -68px;
        }
        .care-banner::after {
            width: 74px;
            height: 74px;
            right: 185px;
            bottom: -49px;
        }
        .care-banner > div { position: relative; z-index: 1; }
        .care-banner-art {
            border: 1px solid rgba(255,252,248,.65);
            box-shadow: 0 5px 15px rgba(75,42,36,.045);
        }
        .care-banner-art i { filter: drop-shadow(0 3px 2px rgba(75,42,36,.10)); }

        /* Form heading and step marker */
        .form-heading { margin-top: 2px; }
        .section-eyebrow {
            letter-spacing: 1.5px;
        }
        .form-heading h2 {
            letter-spacing: -.45px;
        }
        .step-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            border: 1px solid rgba(169,111,104,.16);
            box-shadow: 0 3px 9px rgba(75,42,36,.035);
        }
        .step-badge::before {
            content: "02";
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: #A96F68;
            color: #FFFCF8;
            font-size: 8px;
            font-weight: 900;
        }

        /* Give the request form a more intentional card finish */
        .request-form-card {
            position: relative;
            overflow: hidden;
            border: 1px solid rgba(227,213,204,.95) !important;
            background:
                radial-gradient(circle at 100% 0%, rgba(200,217,232,.13), transparent 28%),
                #FFFCF8 !important;
            box-shadow: 0 12px 30px rgba(75,42,36,.055) !important;
        }
        .request-form-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, #E7C9C5, #C8D9E8);
        }
        .request-form-card > * { position: relative; z-index: 1; }
        .form-label {
            letter-spacing: .1px;
        }
        .form-label i {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 23px;
            height: 23px;
            border-radius: 8px;
            background: rgba(231,201,197,.38);
            color: #A96F68;
            font-size: 12px;
        }
        .form-control,
        .category-select {
            border-color: #E3D5CC;
            background-color: rgba(255,248,242,.82);
            transition: border-color .2s ease, box-shadow .2s ease, background .2s ease, transform .2s ease;
        }
        .form-control:hover,
        .category-select:hover {
            border-color: #C9A7A1;
            background-color: #FFFCF8;
        }
        .form-control:focus,
        .category-select:focus {
            border-color: #49677F !important;
            box-shadow: 0 0 0 3px rgba(200,217,232,.42) !important;
            background: #FFFCF8 !important;
        }
        textarea.form-control { min-height: 88px; }
        .form-hint { padding-left: 2px; }
        .selected-date {
            border-color: rgba(73,103,127,.20);
            background: linear-gradient(100deg, rgba(200,217,232,.32), rgba(231,201,197,.22));
        }
        .submit-btn {
            box-shadow: 0 7px 16px rgba(75,42,36,.13);
            letter-spacing: .35px;
        }
        .submit-btn:hover {
            box-shadow: 0 10px 20px rgba(75,42,36,.16);
        }
        .bottom-note {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            padding-top: 12px;
            border-top: 1px solid rgba(227,213,204,.65);
        }
        .bottom-note i { font-size: 12px; }

        @media (max-width: 768px) {
            .hero-card::after { top: 10px; right: 12px; font-size: 22px; }
            .care-banner::before { right: 12px; }
            .care-banner::after { right: 45px; }
            .step-badge { margin-top: 8px; }
        }




        /* Notification dropdown: same format as the My Requests / View Quotations reference */
        .topbar .notification-toggle { cursor: pointer !important; }
        .topbar .notification-menu {
            width: 340px;
            max-width: calc(100vw - 28px);
            padding: 0;
            margin-top: 12px !important;
            border: 1px solid #d9dce5;
            border-radius: 14px;
            background: #fffdf8;
            box-shadow: 0 14px 36px rgba(78,54,41,.16);
            overflow: hidden;
            z-index: 1100;
        }
        .topbar .notification-menu-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px 17px 12px;
            color: #4e3629;
            font: 900 13px 'Nunito',sans-serif;
            border-bottom: 1px solid #e4e6ec;
            background: #f7f8fb;
        }
        .topbar .notification-menu-heading small { color: #71839b; font-size: 10px; }
        .topbar .notification-menu-list { max-height: 330px; overflow-y: auto; background: #fffdf8; }
        .topbar .notification-menu-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px 15px;
            color: #4e3629;
            text-decoration: none;
            border-bottom: 1px solid #e9eaf0;
            white-space: normal;
        }
        .topbar .notification-menu-item:hover,
        .topbar .notification-menu-item.unread { background: #f1f4f8; color: #4e3629; }
        .topbar .notification-menu-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 38px;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: #e5e9f0;
            color: #61758f;
            font-size: 17px;
        }
        .topbar .notification-menu-copy { display: flex; flex: 1; min-width: 0; flex-direction: column; gap: 3px; }
        .topbar .notification-menu-copy strong { font-size: 11px; font-weight: 900; color: #4e3629; }
        .topbar .notification-menu-copy span { color: #786b64; font-size: 10px; line-height: 1.45; overflow-wrap: anywhere; }
        .topbar .notification-menu-copy small { color: #8995a6; font-size: 9px; }
        .topbar .notification-unread-dot { width: 7px; height: 7px; flex: 0 0 7px; margin-top: 5px; border-radius: 50%; background: #8295ad; }
        .topbar .notification-empty {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 7px;
            padding: 25px 15px;
            color: #786b64;
            font: 11px 'Nunito',sans-serif;
        }
        .topbar .notification-empty i { color: #71839b; font-size: 21px; }
        .topbar .notification-view-all {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            padding: 12px;
            color: #4e3629;
            background: #e9edf3;
            font: 800 10px 'Nunito',sans-serif;
            text-decoration: none;
            white-space: nowrap;
        }
        .topbar .notification-view-all:hover { color: #344b66; background: #dce3ed; }
        .topbar .notification-mark-form { margin-top: 8px; }
        .topbar .notification-mark-read {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 5px 11px;
            border: 1px solid #d9dce5 !important;
            border-radius: 20px !important;
            background: transparent !important;
            color: #61758f !important;
            font-family: 'Nunito',sans-serif;
            font-size: 10px !important;
            font-weight: 800 !important;
            line-height: 1.4;
            box-shadow: none !important;
        }
        .topbar .notification-mark-read:hover,
        .topbar .notification-mark-read:focus {
            border-color: #8295ad !important;
            background: #e9edf3 !important;
            color: #344b66 !important;
        }
        .topbar .notification-read-badge {
            display: inline-flex !important;
            align-items: center;
            gap: 4px;
            width: fit-content;
            margin-top: 8px;
            padding: 5px 10px;
            border-radius: 20px;
            background: #e9edf3;
            color: #61758f !important;
            font-size: 10px !important;
            font-weight: 800;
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


        /* Compact success popup: does not cover or shift the page */
        .request-success-toast {
            position: fixed;
            top: 76px;
            left: 50%;
            z-index: 2000;
            display: flex;
            align-items: center;
            gap: 11px;
            width: min(390px, calc(100vw - 30px));
            padding: 13px 17px;
            border: 1px solid #c8d9c8;
            border-radius: 12px;
            background: #fffdf8;
            box-shadow: 0 8px 24px rgba(75, 42, 36, .14);
            color: #4b2a24;
            opacity: 0;
            transform: translate(-50%, -12px);
            animation: requestToastIn .35s ease forwards;
        }
        .success-toast-icon {
            display: inline-flex;
            flex: 0 0 31px;
            width: 31px;
            height: 31px;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #e1eee1;
            color: #47734c;
            font-size: 17px;
        }
        .success-toast-copy { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
        .success-toast-copy strong { font-size: 12px; font-weight: 900; line-height: 1.35; }
        .success-toast-copy small { color: #8a7770; font-size: 10px; line-height: 1.4; }
        .request-success-toast.is-closing { animation: requestToastOut .55s ease forwards; }
        @keyframes requestToastIn {
            from { opacity: 0; transform: translate(-50%, -12px); }
            to { opacity: 1; transform: translate(-50%, 0); }
        }
        @keyframes requestToastOut {
            from { opacity: 1; transform: translate(-50%, 0); }
            to { opacity: 0; transform: translate(-50%, -10px); }
        }
        @media (max-width: 576px) {
            .request-success-toast { top: 68px; padding: 11px 13px; }
            .success-toast-copy strong { font-size: 11px; }
            .success-toast-copy small { font-size: 9px; }
        }


/* FINAL NOTIFICATION DROPDOWN OVERRIDE
   Match dashboard blue-grey notification styling and remove unread side stripe. */
.topbar .notification-dropdown-wrapper { position: relative !important; z-index: 1100 !important; }
.topbar .notification-toggle { cursor: pointer !important; }
.topbar .notification-menu {
    width: 340px !important;
    max-width: calc(100vw - 28px) !important;
    padding: 0 !important;
    margin-top: 12px !important;
    border: 1px solid #d9dce5 !important;
    border-radius: 14px !important;
    background: #fffdf8 !important;
    box-shadow: 0 14px 36px rgba(78,54,41,.16) !important;
    overflow: hidden !important;
    z-index: 1100 !important;
}
.topbar .notification-menu-heading {
    display: flex !important;
    justify-content: space-between !important;
    align-items: center !important;
    padding: 15px 17px 12px !important;
    color: #4e3629 !important;
    font: 900 13px 'Nunito',sans-serif !important;
    border-bottom: 1px solid #e4e6ec !important;
    background: #f7f8fb !important;
}
.topbar .notification-menu-heading small { color: #71839b !important; font-size: 10px !important; }
.topbar .notification-menu-list { max-height: 330px !important; overflow-y: auto !important; background: #fffdf8 !important; }
.topbar .notification-menu-item,
.topbar .notification-menu-item.unread {
    display: flex !important;
    align-items: flex-start !important;
    gap: 10px !important;
    padding: 12px 15px !important;
    color: #4e3629 !important;
    border-bottom: 1px solid #e9eaf0 !important;
    border-left: 0 !important;
    box-shadow: none !important;
    white-space: normal !important;
}
.topbar .notification-menu-item:hover,
.topbar .notification-menu-item.unread { background: #f1f4f8 !important; color: #4e3629 !important; }
.topbar .notification-menu-icon {
    display: flex !important; align-items: center !important; justify-content: center !important;
    flex: 0 0 38px !important; width: 38px !important; height: 38px !important;
    border-radius: 50% !important; background: #e5e9f0 !important;
    color: #61758f !important; font-size: 17px !important;
}
.topbar .notification-menu-copy { display: flex !important; flex: 1 !important; min-width: 0 !important; flex-direction: column !important; gap: 3px !important; }
.topbar .notification-menu-copy strong { font-size: 11px !important; font-weight: 900 !important; color: #4e3629 !important; }
.topbar .notification-menu-copy span { color: #786b64 !important; font-size: 10px !important; line-height: 1.45 !important; overflow-wrap: anywhere !important; }
.topbar .notification-menu-copy small { color: #8995a6 !important; font-size: 9px !important; }
.topbar .notification-unread-dot { width: 7px !important; height: 7px !important; flex: 0 0 7px !important; margin-top: 5px !important; border-radius: 50% !important; background: #8295ad !important; }
.topbar .notification-empty { display: flex !important; flex-direction: column !important; align-items: center !important; gap: 7px !important; padding: 25px 15px !important; color: #786b64 !important; font: 11px 'Nunito',sans-serif !important; }
.topbar .notification-empty i { color: #71839b !important; font-size: 21px !important; }
.topbar .notification-view-all { display: flex !important; justify-content: center !important; align-items: center !important; gap: 7px !important; padding: 12px !important; color: #4e3629 !important; background: #e9edf3 !important; font: 800 10px 'Nunito',sans-serif !important; text-decoration: none !important; white-space: nowrap !important; }
.topbar .notification-view-all:hover { color: #344b66 !important; background: #dce3ed !important; }
.topbar .notification-mark-form { margin-top: 8px !important; }
.topbar .notification-mark-read { display: inline-flex !important; align-items: center !important; gap: 5px !important; padding: 5px 11px !important; border: 1px solid #d9dce5 !important; border-radius: 20px !important; background: transparent !important; color: #61758f !important; font-family: 'Nunito',sans-serif !important; font-size: 10px !important; font-weight: 800 !important; line-height: 1.4 !important; box-shadow: none !important; }
.topbar .notification-mark-read:hover, .topbar .notification-mark-read:focus { border-color: #8295ad !important; background: #e9edf3 !important; color: #344b66 !important; }
.topbar .notification-read-badge { display: inline-flex !important; align-items: center !important; gap: 4px !important; width: fit-content !important; margin-top: 8px !important; padding: 5px 10px !important; border-radius: 20px !important; background: #e9edf3 !important; color: #61758f !important; font-size: 10px !important; font-weight: 800 !important; }
@media (max-width: 480px) {
    .topbar .notification-menu { position: fixed !important; top: 62px !important; right: 12px !important; left: auto !important; transform: none !important; }
}

</style>

</head>


<body>

<?php if ($show_success_popup): ?>
    <div class="request-success-toast" id="requestSuccessToast" role="status" aria-live="polite">
        <span class="success-toast-icon"><i class="bi bi-check-lg"></i></span>
        <span class="success-toast-copy">
            <strong>Request submitted successfully!</strong>
            <small>Your service request has been sent to matching providers.</small>
        </span>
    </div>
<?php endif; ?>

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




<!-- =====================================
     NAVIGATION
===================================== -->

<header class="topbar">
    <a href="dashboard.php" class="nav-brand">
        <i class="bi bi-house-heart-fill"></i>
        <span>EaseHome</span>
    </a>

    <nav class="center-nav" aria-label="Customer navigation">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_requests.php" class="active" aria-current="page">My Requests</a>
        <a href="my_bookings.php">My Bookings</a>
        <a href="view_quotations.php">Quotations</a>
        <a href="submit_complaint.php">Complaints</a>
    </nav>

    <div class="top-actions">
        <!-- NOTIFICATIONS DROPDOWN: MATCHED TO VIEW QUOTATIONS REFERENCE -->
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



<!-- =====================================
     MAIN CONTENT
===================================== -->

<main class="request-container">


    <!-- BREADCRUMB -->

    <div class="breadcrumb-area">

        <a href="dashboard.php">

            <i class="bi bi-house"></i>

            Home

        </a>

        <i class="bi bi-chevron-right"></i>

        <span class="current">
            Create a Service Request
        </span>

    </div>



    <!-- =================================
         HERO SECTION
    ================================== -->

    <section class="hero-card">


        <!-- LEFT: SERVICE IMAGE -->

        <div class="hero-image-wrapper">

            <img
                src="../assets/images/easehome-login-bg.png"
                id="serviceHeroImage"
                alt="Home maintenance service"
            >

            <div class="image-caption">

                <i class="bi bi-heart-fill"></i>

                A little care for your home

            </div>

        </div>



        <!-- RIGHT: HERO CONTENT -->

        <div class="hero-content">


            <div class="hero-eyebrow">

                <span>
                    A LITTLE HELP FOR EVERY CORNER
                </span>

                <div class="hero-tag">
                    CHOOSE YOUR SERVICE
                </div>

            </div>


            <h1>

                Home care, made a little

                <em>easier.</em>

            </h1>


            <p class="hero-description">

                Create a service request for your home maintenance
                needs, and let us connect you with the right and
                verified service providers.

            </p>



            <!-- SERVICE CATEGORY -->

            <div id="categoryForm">

                <label class="category-label" for="categorySelect">

                    Select a Home Service Category

                </label>


                <select
                    name="category_id"
                    id="categorySelect"
                    class="category-select"
                    form="serviceRequestForm"
                    required
                >

                    <option value="">
                        Choose a service category
                    </option>

                    <?php foreach ($category_list as $category): ?>

                        <option
                            value="<?php echo (int) $category["category_id"]; ?>"
                            <?php
                            echo (
                                (string) $form_category ===
                                (string) $category["category_id"]
                            ) ? "selected" : "";
                            ?>
                        >

                            <?php
                            echo htmlspecialchars(
                                $category["category_name"]
                            );
                            ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>



            <!-- TRUST BADGES -->

            <div class="trust-badges">

                <div class="trust-badge">

                    <i class="bi bi-geo-alt-fill"></i>

                    At Your Convenience

                </div>


                <div class="trust-badge">

                    <i class="bi bi-shield-check"></i>

                    Verified Providers

                </div>

            </div>



            <!-- CONTINUE BUTTON -->

            <button
                type="button"
                class="continue-btn"
                id="continueButton"
            >

                CONTINUE TO DETAILS

                <i class="bi bi-arrow-right"></i>

            </button>

        </div>

    </section>



    <!-- =================================
         CARE INFORMATION BANNER
    ================================== -->

    <section class="care-banner">


        <div>

            <h3>
                A little care goes a long way.
            </h3>

            <p>

                Share the details clearly and help the right
                service provider understand what your home needs.
                Your next home improvement starts with one simple request.

            </p>

        </div>


        <div class="care-banner-art">

            <i class="bi bi-house-heart-fill"></i>

        </div>

    </section>



    <!-- =================================
         FORM SECTION HEADING
    ================================== -->

    <div class="form-heading" id="requestDetails">


        <div>

            <div class="section-eyebrow">
                THE DETAILS
            </div>

            <h2>
                Tell us what you need
            </h2>

            <p>
                A few more details will help us match your request.
            </p>

        </div>


        <span class="step-badge">
            Step 02 · Your request
        </span>

    </div>



    <!-- =================================
         SERVICE REQUEST FORM
    ================================== -->

    <div class="request-form-card">


        <!-- ERROR MESSAGE -->

        <?php if (!empty($message)): ?>

            <div class="alert custom-alert">

                <i class="bi bi-exclamation-circle-fill me-2"></i>

                <?php echo htmlspecialchars($message); ?>

            </div>

        <?php endif; ?>



        <!-- SELECTED DATE MESSAGE -->

        <?php if ($form_date !== ""): ?>

            <div class="selected-date">

                <i class="bi bi-calendar-check"></i>

                <div>

                    Selected preferred date:

                    <strong>

                        <?php
                        echo htmlspecialchars(
                            date("d F Y", strtotime($form_date))
                        );
                        ?>

                    </strong>

                </div>

            </div>

        <?php endif; ?>



        <!-- ACTUAL SUBMISSION FORM -->

        <form method="POST" id="serviceRequestForm">


            <!-- DESCRIPTION -->

            <div class="form-group">

                <label class="form-label">

                    <i class="bi bi-clipboard-check"></i>

                    Describe the Problem

                    <span class="required">*</span>

                </label>


                <textarea
                    name="description"
                    class="form-control"
                    rows="3"
                    placeholder="Tell us what happened and what needs attention..."
                    required
                ><?php echo htmlspecialchars($form_description); ?></textarea>


                <small class="form-hint">

                    Include useful details so providers can better
                    understand your requirements.

                </small>

            </div>



            <!-- LOCATION AND DATE -->

            <div class="form-row">


                <!-- LOCATION -->

                <div class="form-group">

                    <label class="form-label">

                        <i class="bi bi-geo-alt"></i>

                        Service Location

                        <span class="required">*</span>

                    </label>


                    <textarea
                        name="location"
                        class="form-control"
                        rows="2"
                        placeholder="Enter the full address where the service is needed..."
                        required
                    ><?php echo htmlspecialchars($form_location); ?></textarea>


                    <small class="form-hint">

                        Provide the address where the maintenance
                        service will take place.

                    </small>

                </div>



                <!-- PREFERRED DATE -->

                <div class="form-group">

                    <label class="form-label">

                        <i class="bi bi-calendar-event"></i>

                        Preferred Service Date

                        <span class="required">*</span>

                    </label>


                    <input
                        type="date"
                        name="preferred_date"
                        class="form-control"
                        min="<?php echo $today; ?>"
                        value="<?php echo htmlspecialchars($form_date); ?>"
                        required
                    >


                    <small class="form-hint">

                        Choose today or a future date that works
                        best for you.

                    </small>

                </div>

            </div>



            <!-- SUBMIT BUTTON -->

            <button
                type="submit"
                class="submit-btn"
            >

                SUBMIT SERVICE REQUEST

                <i class="bi bi-arrow-right"></i>

            </button>



            <!-- BOTTOM NOTE -->

            <div class="bottom-note">

                <i class="bi bi-shield-check"></i>

                Your request will be shared with verified service
                providers offering the selected service category.

            </div>


        </form>

    </div>


</main>



<!-- =====================================
     FOOTER
===================================== -->

<footer class="dashboard-footer">

    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME

</footer>



<!-- =====================================
     JAVASCRIPT
===================================== -->

<script>

// =====================================
// MOBILE NAVIGATION
// =====================================

const navbarToggle = document.getElementById("navbarToggle");
const navbarMenu = document.getElementById("navbarMenu");

// Attach the mobile navigation handler only when both elements exist.
if (navbarToggle && navbarMenu) {
    navbarToggle.addEventListener("click", function () {
        navbarMenu.classList.toggle("show");

        const expanded = navbarMenu.classList.contains("show");
        navbarToggle.setAttribute("aria-expanded", String(expanded));
        navbarToggle.innerHTML = expanded
            ? '<i class="bi bi-x-lg"></i>'
            : '<i class="bi bi-list"></i>';
    });
}


// =====================================
// DYNAMIC SERVICE IMAGES
// =====================================

// Change these image paths to match
// the images inside your project.

const serviceImages = {

    "plumbing":
        "../assets/images/service-plumbing.png",

    "electrical":
        "../assets/images/service-electrical.png",

    "cleaning":
        "../assets/images/service-cleaning.png",

    "painting":
        "../assets/images/service-painting.png",

    "repair":
        "../assets/images/service-repair.png",

    "air conditioning":
        "../assets/images/service-air-conditioning.png",

    "carpentry":
        "../assets/images/service-pest-control.png",

    "carpentry":
        "../assets/images/service-gardening.png",

    "default":
        "../assets/images/easehome-login-bg.png"

};


// =====================================
// CHANGE IMAGE BASED ON CATEGORY
// =====================================

const categorySelect =
    document.getElementById("categorySelect");

const heroImage =
    document.getElementById("serviceHeroImage");

function updateServiceImage() {

    const selectedText = categorySelect
        .options[categorySelect.selectedIndex]
        .text
        .toLowerCase();

    let imagePath = serviceImages.default;


    // Find matching service image

    for (const keyword in serviceImages) {

        if (
            keyword !== "default" &&
            selectedText.includes(keyword)
        ) {

            imagePath = serviceImages[keyword];

            break;

        }

    }


    // Update hero image

    heroImage.style.opacity = "0.4";

    heroImage.onload = function () {

        heroImage.style.opacity = "1";

    };

    heroImage.onerror = function () {

        if (
            heroImage.src !==
            new URL(serviceImages.default, window.location.href).href
        ) {

            heroImage.src = serviceImages.default;

        }

        heroImage.style.opacity = "1";

    };

    heroImage.src = imagePath;

}


// =====================================
// CATEGORY SELECTION
// =====================================

categorySelect.addEventListener("change", function () {

    updateServiceImage();

});


// =====================================
// CONTINUE TO DETAILS
// =====================================

document.getElementById("continueButton")
    .addEventListener("click", function () {

        if (categorySelect.value === "") {

            alert("Please select a service category first.");

            categorySelect.focus();

            return;

        }


        const detailsSection = document.getElementById("requestDetails");
        if (detailsSection) {
            const navOffset = document.querySelector(".topbar")?.offsetHeight || 0;
            const targetTop = detailsSection.getBoundingClientRect().top
                + window.pageYOffset - navOffset - 18;

            window.scrollTo({
                top: Math.max(0, targetTop),
                behavior: "smooth"
            });
        }

    });


// =====================================
// INITIALIZE SELECTED CATEGORY
// =====================================

if (categorySelect.value !== "") {

    updateServiceImage();

}


// =====================================
// FORM SUBMISSION VALIDATION
// =====================================

document.getElementById("serviceRequestForm")
    .addEventListener("submit", function (event) {

        if (categorySelect.value === "") {

            event.preventDefault();

            alert("Please select a service category.");

            categorySelect.focus();

            return;

        }

    });

</script>


<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// Close the success popup automatically after 3 seconds with a smooth fade.
document.addEventListener("DOMContentLoaded", function () {
    const toast = document.getElementById("requestSuccessToast");
    if (!toast) return;
    window.setTimeout(function () {
        toast.classList.add("is-closing");
        window.setTimeout(function () {
            toast.remove();
            // Remove the success query so refreshing will not show it again.
            if (window.history && window.history.replaceState) {
                const url = new URL(window.location.href);
                url.searchParams.delete("request");
                window.history.replaceState({}, document.title, url.pathname + url.search + url.hash);
            }
        }, 600);
    }, 3000);
});
</script>

</body>

</html>


<?php

$conn->close();

?>
