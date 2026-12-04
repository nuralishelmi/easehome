<?php
session_start();

require_once "../config/database.php";
require_once "../config/toyyibpay.php";

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? '') !== "customer") {
    header("Location: ../login.php");
    exit();
}

$user_id = (int) $_SESSION["user_id"];
$booking_id = isset($_GET["booking_id"]) ? (int) $_GET["booking_id"] : (int) ($_POST["booking_id"] ?? 0);
if ($booking_id <= 0) {
    http_response_code(400);
    exit("Invalid booking.");
}

$customer_stmt = $conn->prepare("SELECT customer_id FROM customer WHERE user_id = ?");
$customer_stmt->bind_param("i", $user_id);
$customer_stmt->execute();
$customer = $customer_stmt->get_result()->fetch_assoc();
$customer_stmt->close();
if (!$customer) {
    exit("Customer profile not found.");
}
$customer_id = (int) $customer["customer_id"];

$message = '';
$message_type = 'danger';
$success = false;

/** Send a form-encoded POST request to the ToyyibPay Sandbox API. */
function toyyibpayPost(string $endpoint, array $data): array
{
    if (!function_exists('curl_init')) {
        throw new Exception('PHP cURL is not enabled. Enable the cURL extension in your XAMPP php.ini and restart Apache.');
    }

    $ch = curl_init(rtrim(TOYYIBPAY_BASE_URL, '/') . '/index.php/api/' . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $data,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response = curl_exec($ch);
    $curl_error = curl_error($ch);
    $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        throw new Exception('Could not connect to ToyyibPay: ' . $curl_error);
    }
    if ($http_code < 200 || $http_code >= 300) {
        throw new Exception('ToyyibPay returned HTTP ' . $http_code . '. Please try again.');
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        throw new Exception('ToyyibPay returned an unexpected response. Please check your Sandbox credentials and try again.');
    }
    return $decoded;
}

function verifyToyyibPayBill(string $bill_code): array
{
    $transactions = toyyibpayPost('getBillTransactions', [
        'userSecretKey' => TOYYIBPAY_SECRET_KEY,
        'billCode' => $bill_code,
    ]);

    if (isset($transactions['status']) && strtolower((string) $transactions['status']) === 'error') {
        throw new Exception('ToyyibPay could not verify this bill.');
    }
    if (isset($transactions[0]) && is_array($transactions[0])) {
        return $transactions[0];
    }
    return [];
}

/**
 * Check whether DuitNow QR has been activated for this ToyyibPay merchant account.
 * If the check fails, keep FPX available and do not request the QR channel.
 */
function isDuitNowQrActivated(): bool
{
    try {
        $result = toyyibpayPost('checkDuitNowQRStatus', [
            'userSecretKey' => TOYYIBPAY_SECRET_KEY,
        ]);

        return isset($result['status'], $result['duitnowqr_activated'])
            && strtolower((string) $result['status']) === 'success'
            && $result['duitnowqr_activated'] === true;
    } catch (Throwable $e) {
        return false;
    }
}

$duitnow_qr_activated = false;
if (
    TOYYIBPAY_SECRET_KEY !== 'PASTE_YOUR_SANDBOX_USER_SECRET_KEY_HERE'
    && TOYYIBPAY_CATEGORY_CODE !== 'PASTE_YOUR_SANDBOX_CATEGORY_CODE_HERE'
) {
    $duitnow_qr_activated = isDuitNowQrActivated();
}

// Fetch this customer's booking and quoted amount.
$booking_sql = "SELECT b.booking_id, b.booking_date, b.status AS booking_status, q.amount,
                       sc.category_name, sr.location, u.full_name AS provider_name
                FROM bookings b
                INNER JOIN quotations q ON b.quotation_id = q.quotation_id
                INNER JOIN service_requests sr ON q.request_id = sr.request_id
                INNER JOIN service_categories sc ON sr.category_id = sc.category_id
                INNER JOIN provider p ON q.provider_id = p.provider_id
                INNER JOIN user u ON p.user_id = u.user_id
                WHERE b.booking_id = ? AND b.customer_id = ?";
$booking_stmt = $conn->prepare($booking_sql);
$booking_stmt->bind_param("ii", $booking_id, $customer_id);
$booking_stmt->execute();
$booking = $booking_stmt->get_result()->fetch_assoc();
$booking_stmt->close();
if (!$booking) {
    exit("Booking not found.");
}

// Handle ToyyibPay's return redirect. Never trust status_id alone: verify with the API.
if (isset($_GET['billcode']) && is_string($_GET['billcode']) && $_GET['billcode'] !== '') {
    $returned_bill_code = trim($_GET['billcode']);
    try {
        $existing_stmt = $conn->prepare("SELECT payment_id, amount, payment_status, transaction_reference, gateway_bill_code
                                         FROM payments WHERE booking_id = ? ORDER BY payment_id DESC LIMIT 1");
        $existing_stmt->bind_param('i', $booking_id);
        $existing_stmt->execute();
        $existing_payment = $existing_stmt->get_result()->fetch_assoc();
        $existing_stmt->close();

        if (!$existing_payment) {
            throw new Exception('No payment record was found for this booking.');
        }

        // Prefer the dedicated gateway_bill_code column; fall back to transaction_reference
        // for payment records created before this improvement.
        $stored_bill_code = !empty($existing_payment['gateway_bill_code'])
            ? (string) $existing_payment['gateway_bill_code']
            : (string) $existing_payment['transaction_reference'];

        if ($stored_bill_code === '' || !hash_equals($stored_bill_code, $returned_bill_code)) {
            throw new Exception('The returned bill does not match this booking.');
        }

        $verified_transaction = verifyToyyibPayBill($returned_bill_code);
        $verified_status = (string) ($verified_transaction['billpaymentStatus'] ?? '');
        $verified_amount = (float) ($verified_transaction['billpaymentAmount'] ?? 0);
        $expected_amount = (float) $existing_payment['amount'];

        if ($verified_status === '1' && abs($verified_amount - $expected_amount) < 0.01) {
            $new_status = 'paid';
            $success = true;
            $message = 'ToyyibPay has confirmed your payment successfully.';
            $message_type = 'success';
        } elseif ($verified_status === '3') {
            $new_status = 'failed';
            $message = 'The payment was not successful. You may try again.';
            $message_type = 'warning';
        } else {
            $new_status = 'pending';
            $message = 'Your payment is still pending. Please refresh this page in a moment to check again.';
            $message_type = 'info';
        }

        $update_stmt = $conn->prepare("UPDATE payments SET payment_status = ? WHERE payment_id = ?");
        $payment_id = (int) $existing_payment['payment_id'];
        $update_stmt->bind_param('si', $new_status, $payment_id);
        $update_stmt->execute();
        $update_stmt->close();
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'danger';
    }
}

// Create a ToyyibPay Sandbox bill when the customer submits the payment form.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (TOYYIBPAY_SECRET_KEY === 'PASTE_YOUR_SANDBOX_USER_SECRET_KEY_HERE' ||
            TOYYIBPAY_CATEGORY_CODE === 'PASTE_YOUR_SANDBOX_CATEGORY_CODE_HERE') {
            throw new Exception('Please add your ToyyibPay Sandbox Secret Key and Category Code in config/toyyibpay.php first.');
        }

        $booking_check_stmt = $conn->prepare("SELECT b.status, q.amount FROM bookings b
                                              INNER JOIN quotations q ON b.quotation_id = q.quotation_id
                                              WHERE b.booking_id = ? AND b.customer_id = ?");
        $booking_check_stmt->bind_param('ii', $booking_id, $customer_id);
        $booking_check_stmt->execute();
        $booking_check = $booking_check_stmt->get_result()->fetch_assoc();
        $booking_check_stmt->close();

        if (!$booking_check || strtolower((string) $booking_check['status']) !== 'confirmed') {
            throw new Exception('This booking is not available for payment.');
        }

        $amount = (float) $booking_check['amount'];
        if ($amount <= 0) {
            throw new Exception('The booking amount is invalid.');
        }

        $latest_stmt = $conn->prepare("SELECT payment_id, payment_status FROM payments
                                       WHERE booking_id = ? ORDER BY payment_id DESC LIMIT 1");
        $latest_stmt->bind_param('i', $booking_id);
        $latest_stmt->execute();
        $latest_payment = $latest_stmt->get_result()->fetch_assoc();
        $latest_stmt->close();

        if ($latest_payment && strtolower((string) $latest_payment['payment_status']) === 'paid') {
            throw new Exception('This booking has already been paid.');
        }

        $external_reference = 'EH' . $booking_id . '-' . strtoupper(bin2hex(random_bytes(4)));
        $bill_name = 'EaseHome Booking ' . $booking_id;
        $bill_description = 'Payment for EaseHome home maintenance booking ' . $booking_id;
        $return_url = TOYYIBPAY_RETURN_URL . '?booking_id=' . $booking_id;

        $bill_data = [
            'userSecretKey' => TOYYIBPAY_SECRET_KEY,
            'categoryCode' => TOYYIBPAY_CATEGORY_CODE,
            'billName' => substr($bill_name, 0, 30),
            'billDescription' => substr($bill_description, 0, 100),
            'billPriceSetting' => '1',
            'billPayorInfo' => '0',
            'billAmount' => (string) round($amount * 100),
            'billReturnUrl' => $return_url,
            'billExternalReferenceNo' => $external_reference,
            'billPaymentChannel' => '0',
            'billExpiryDays' => '1',
        ];

        // DuitNow QR is included only when ToyyibPay confirms that it is
        // activated for this merchant account. The merchant bears the QR fee.
        if ($duitnow_qr_activated) {
            $bill_data['enableDuitNowQR'] = '1';
            $bill_data['chargeDuitNowQR'] = '0';
        }

        $created_bill = toyyibpayPost('createBill', $bill_data);

        $bill_code = (string) ($created_bill[0]['BillCode'] ?? '');
        if ($bill_code === '') {
            $api_message = $created_bill['msg'] ?? $created_bill['status'] ?? 'Bill creation failed.';
            throw new Exception('ToyyibPay could not create the bill: ' . (is_scalar($api_message) ? (string) $api_message : 'Please check your Sandbox credentials.'));
        }

        // transaction_reference stores the ToyyibPay Bill Code for return verification.
        if ($latest_payment) {
            $payment_id = (int) $latest_payment['payment_id'];
            $save_stmt = $conn->prepare("UPDATE payments SET amount = ?, payment_status = 'pending', transaction_reference = ?, gateway_bill_code = ? WHERE payment_id = ?");
            $save_stmt->bind_param('dssi', $amount, $bill_code, $bill_code, $payment_id);
        } else {
            $save_stmt = $conn->prepare("INSERT INTO payments (booking_id, amount, payment_status, transaction_reference, gateway_bill_code) VALUES (?, ?, 'pending', ?, ?)");
            $save_stmt->bind_param('idss', $booking_id, $amount, $bill_code, $bill_code);
        }
        $save_stmt->execute();
        $save_stmt->close();

        header('Location: ' . rtrim(TOYYIBPAY_BASE_URL, '/') . '/' . rawurlencode($bill_code));
        exit();
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'danger';
    }
}

// Load latest local payment record for display.
$payment_stmt = $conn->prepare("SELECT payment_id, payment_status, transaction_reference, gateway_bill_code FROM payments
                                WHERE booking_id = ? ORDER BY payment_id DESC LIMIT 1");
$payment_stmt->bind_param('i', $booking_id);
$payment_stmt->execute();
$payment = $payment_stmt->get_result()->fetch_assoc();
$payment_stmt->close();
$is_paid = $payment && strtolower((string) $payment['payment_status']) === 'paid';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment | EaseHome</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --eh-brown: #55201D;
            --eh-brown-light: #6B3933;
            --eh-rose: #A96F68;
            --eh-rose-soft: #F8EEEE;
            --eh-blue: #52657D;
            --eh-blue-soft: #DFE4EB;
            --eh-cream: #FFF8E9;
            --eh-paper: #F7F1E7;
            --eh-line: #E8DFD2;
            --eh-text: #49342F;
            --eh-muted: #88766E;
            --eh-olive: #8E936B;
            --eh-butter: #F0E5BD;
            --eh-blush: #E9C9C6;
        }

        * { box-sizing: border-box; }

        body {
            position: relative;
            isolation: isolate;
            margin: 0;
            min-height: 100vh;
            overflow-x: hidden;
            background:
                radial-gradient(ellipse at 8% 17%, rgba(233,201,198,.38) 0, rgba(233,201,198,0) 27%),
                radial-gradient(ellipse at 94% 74%, rgba(142,147,107,.20) 0, rgba(142,147,107,0) 29%),
                radial-gradient(ellipse at 75% 5%, rgba(223,228,235,.55) 0, rgba(223,228,235,0) 25%),
                #F7F1E7;
            color: var(--eh-text);
            font-family: "Nunito", Arial, sans-serif;
        }

        body::before,
        body::after {
            content: "";
            position: fixed;
            z-index: -1;
            pointer-events: none;
            border-radius: 50%;
        }

        body::before {
            width: 390px;
            height: 390px;
            top: 205px;
            left: -235px;
            border: 1px solid rgba(169,111,104,.20);
            box-shadow: 0 0 0 24px rgba(233,201,198,.07), 0 0 0 52px rgba(233,201,198,.05), 0 0 0 82px rgba(233,201,198,.035);
        }

        body::after {
            width: 460px;
            height: 460px;
            right: -300px;
            bottom: -170px;
            border: 1px solid rgba(142,147,107,.24);
            box-shadow: 0 0 0 28px rgba(142,147,107,.07), 0 0 0 58px rgba(142,147,107,.045), 0 0 0 92px rgba(142,147,107,.03);
        }

        .payment-topline {
            height: 6px;
            background: linear-gradient(90deg, #55201D 0%, #6B3933 58%, #8E936B 100%);
        }

        .customer-announcement {
            height: 32px !important;
            min-height: 32px !important;
            max-height: 32px !important;
            overflow: hidden !important;
            background: linear-gradient(90deg, #55201D, #6B3933 58%, #8E936B);
            color: #FFF8E9;
            font-size: 10px !important;
            line-height: 32px !important;
            font-weight: 800;
            letter-spacing: .2px;
        }

        .customer-announcement-track {
            display: flex;
            width: 200%;
            height: 32px !important;
            animation: easehomeCustomerAnnouncement 36s linear infinite;
        }

        .customer-announcement-group {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            align-items: center;
            gap: 16px;
            flex: 0 0 50%;
            width: 50%;
            height: 32px !important;
            padding: 0 5.2%;
        }

        .customer-announcement-item {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
            white-space: nowrap;
        }

        .customer-announcement-item:nth-child(2) { justify-content: center; }
        .customer-announcement-item:nth-child(3) { justify-content: flex-end; }
        .customer-announcement-item i { color: #F0E5BD; font-size: 12px; }

        @keyframes easehomeCustomerAnnouncement {
            from { transform: translateX(0); }
            to { transform: translateX(-50%); }
        }

        .payment-nav {
            height: 56px !important;
            min-height: 56px !important;
            max-height: 56px !important;
            padding: 5px 4.5% !important;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            background: rgba(255,248,233,.98);
            border-bottom: 1px solid rgba(85,32,29,.18);
        }

        .payment-brand {
            display: inline-flex;
            align-items: center;
            gap: 11px;
            color: var(--eh-brown);
            text-decoration: none;
            font-family: "Caveat", cursive;
            font-size: 27px !important;
            line-height: 1 !important;
            font-weight: 700;
            letter-spacing: 0;
        }

        .payment-brand-mark {
            width: 31px !important;
            height: 31px !important;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--eh-blush);
            color: var(--eh-brown);
            font-size: 16px;
        }

        .back-bookings {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            padding: 8px 13px !important;
            min-height: 34px !important;
            border: 1px solid #E9C9C6;
            border-radius: 999px;
            color: var(--eh-brown);
            background: #fff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 750;
            transition: .2s ease;
        }

        .back-bookings:hover {
            color: var(--eh-brown);
            background: var(--eh-blue-soft);
            border-color: var(--eh-blue-soft);
        }

        .payment-shell {
            position: relative;
            z-index: 1;
            width: min(1120px, 92%);
            margin: 0 auto;
            padding: 42px 0 65px;
        }

        .payment-heading {
            margin-bottom: 28px;
        }

        .payment-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            margin-bottom: 10px;
            color: var(--eh-olive);
            font-size: 10px;
            font-weight: 900;
            letter-spacing: 1.8px;
            text-transform: uppercase;
        }

        .payment-eyebrow::before {
            content: "";
            width: 25px;
            height: 3px;
            background: var(--eh-olive);
            border-radius: 5px;
        }

        .payment-heading h1 {
            margin: 0;
            color: var(--eh-brown);
            font-family: "Playfair Display", Georgia, serif;
            font-size: clamp(34px, 4vw, 47px);
            font-weight: 700;
            letter-spacing: -1.2px;
        }

        .payment-heading p {
            margin: 9px 0 0;
            color: var(--eh-muted);
            font-size: 15px;
        }

        /* Compact checkout stepper: contained, aligned and consistent with the customer dashboard */
        .payment-progress {
            display: flex !important;
            align-items: center !important;
            gap: 0 !important;
            width: min(510px, 100%) !important;
            margin-top: 20px !important;
            padding: 11px 15px !important;
            border: 1px solid rgba(85,32,29,.10) !important;
            border-radius: 14px !important;
            background: rgba(255,252,248,.78) !important;
            box-shadow: 0 5px 16px rgba(75,42,36,.045) !important;
        }

        .progress-step {
            display: flex !important;
            flex: 1 1 0 !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 7px !important;
            min-width: 0 !important;
            color: #9A8D85 !important;
            font-size: 11px !important;
            line-height: 1 !important;
            font-weight: 800 !important;
            white-space: nowrap !important;
        }

        .progress-step .step-number {
            position: static !important;
            inset: auto !important;
            width: 23px !important;
            min-width: 23px !important;
            height: 23px !important;
            margin: 0 !important;
            padding: 0 !important;
            display: inline-grid !important;
            place-items: center !important;
            border: 0 !important;
            border-radius: 50% !important;
            background: #E8DED6 !important;
            color: #77675E !important;
            font-size: 10px !important;
            line-height: 1 !important;
            box-shadow: none !important;
        }

        .progress-step.active { color: var(--eh-brown) !important; }
        .progress-step.active .step-number {
            background: var(--eh-brown) !important;
            color: #fff !important;
            box-shadow: 0 3px 8px rgba(85,32,29,.18) !important;
        }

        .progress-step.completed { color: var(--eh-olive) !important; }
        .progress-step.completed .step-number {
            background: #E8EADB !important;
            color: #626A43 !important;
        }

        .progress-line {
            flex: 0 0 38px !important;
            width: 38px !important;
            height: 2px !important;
            margin: 0 7px !important;
            border-radius: 5px !important;
            background: #E5DAD0 !important;
        }

        .payment-alert {
            padding: 15px 18px;
            margin: 0 0 22px;
            border: 1px solid #E7C9B8;
            border-radius: 14px;
            background: #FFF5ED;
            color: #79503F;
            font-size: 13px;
        }

        .payment-alert.success {
            border-color: #C5DCCB;
            background: #EFF7F0;
            color: #356447;
        }

        .payment-layout {
            display: grid;
            grid-template-columns: minmax(0, 1.12fr) minmax(330px, .88fr);
            gap: 22px;
            align-items: start;
        }

        .payment-card {
            overflow: hidden;
            border: 1px solid var(--eh-line);
            border-radius: 22px;
            background: var(--eh-cream);
            box-shadow: 0 12px 30px rgba(75,42,36,.07);
        }

        .card-heading {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 22px 25px;
            border-bottom: 1px solid #EFE6DF;
        }

        .card-heading-icon {
            width: 43px;
            height: 43px;
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            border-radius: 14px;
            background: var(--eh-rose-soft);
            color: var(--eh-brown);
            font-size: 19px;
        }

        .card-heading h2 {
            margin: 0;
            color: var(--eh-brown);
            font-size: 17px;
            font-weight: 850;
        }

        .card-heading p {
            margin: 3px 0 0;
            color: var(--eh-muted);
            font-size: 12px;
        }

        .booking-content { padding: 23px 25px 25px; }

        .booking-reference {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 13px 15px;
            margin-bottom: 20px;
            border-radius: 13px;
            background: #F0E5BD;
        }

        .booking-reference span {
            color: var(--eh-muted);
            font-size: 12px;
            font-weight: 700;
        }

        .booking-reference strong {
            color: var(--eh-brown);
            font-size: 14px;
        }

        .booking-details {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px 16px;
        }

        .detail-item { min-width: 0; }
        .detail-label {
            display: block;
            margin-bottom: 5px;
            color: #97877D;
            font-size: 10px;
            font-weight: 850;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .detail-value {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #49382F;
            font-size: 14px;
            font-weight: 750;
            overflow-wrap: anywhere;
        }

        .detail-value i {
            color: var(--eh-rose);
            font-size: 15px;
        }

        .amount-panel {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-top: 25px;
            padding: 18px 19px;
            border: 1px solid #D8E2E8;
            border-radius: 15px;
            background: linear-gradient(115deg, #DFE4EB, #F0E5BD 130%);
        }

        .amount-panel span {
            display: block;
            color: var(--eh-muted);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .8px;
            text-transform: uppercase;
        }

        .amount-panel strong {
            display: block;
            margin-top: 3px;
            color: var(--eh-brown);
            font-size: 29px;
            font-weight: 900;
            letter-spacing: -.7px;
        }

        .amount-icon {
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            border-radius: 14px;
            background: #E9C9C6;
            color: var(--eh-brown);
            font-size: 20px;
        }

        .gateway-content { padding: 23px 25px 25px; }

        .gateway-banner {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 16px;
            margin-bottom: 18px;
            border: 1px solid #D1D8E2;
            border-radius: 15px;
            background: #DFE4EB;
        }

        .gateway-logo {
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            border-radius: 14px;
            background: #fff;
            color: var(--eh-blue);
            font-size: 22px;
            box-shadow: 0 3px 10px rgba(63,97,122,.09);
        }

        .gateway-banner strong {
            display: block;
            color: var(--eh-blue);
            font-size: 14px;
            font-weight: 850;
        }

        .gateway-banner small {
            display: block;
            margin-top: 3px;
            color: #6E818E;
            font-size: 11px;
            line-height: 1.5;
        }

        .sandbox-note {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 14px;
            margin-bottom: 19px;
            border: 1px solid #E2D19A;
            border-radius: 13px;
            background: #F0E5BD;
            color: #765C22;
            font-size: 12px;
            line-height: 1.6;
        }

        .sandbox-note i { margin-top: 1px; font-size: 15px; }

        .secure-note {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 18px;
            color: #7F746D;
            font-size: 11px;
        }

        .secure-note i { color: #66866D; font-size: 15px; }

        .pay-button {
            width: 100%;
            min-height: 55px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 14px 18px;
            border: 0;
            border-radius: 13px;
            background: var(--eh-brown);
            color: #fffaf5;
            font-size: 14px;
            font-weight: 850;
            box-shadow: 0 8px 17px rgba(75,42,36,.18);
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .pay-button:hover {
            transform: translateY(-2px);
            box-shadow: 0 11px 22px rgba(75,42,36,.24);
            color: #fff;
        }

        .pay-button:disabled {
            opacity: .7;
            cursor: not-allowed;
            transform: none;
        }

        .paid-state {
            padding: 32px 24px;
            text-align: center;
        }

        .paid-state .paid-icon {
            width: 68px;
            height: 68px;
            display: grid;
            place-items: center;
            margin: 0 auto 16px;
            border-radius: 50%;
            background: #E8EADB;
            color: #626A43;
            font-size: 30px;
        }

        .paid-state h3 {
            color: var(--eh-brown);
            font-size: 20px;
            font-weight: 850;
        }

        .paid-state p {
            color: var(--eh-muted);
            font-size: 13px;
        }

        .reference-code {
            display: inline-block;
            padding: 9px 12px;
            border-radius: 9px;
            background: #F0E5BD;
            color: var(--eh-brown);
            font-size: 12px;
            font-weight: 750;
            overflow-wrap: anywhere;
        }

        .return-button {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 17px;
            padding: 11px 17px;
            border-radius: 11px;
            background: var(--eh-brown);
            color: #FFF8E9;
            text-decoration: none;
            font-size: 12px;
            font-weight: 800;
        }

        .payment-footnote {
            margin-top: 22px;
            color: #998C83;
            font-size: 11px;
            text-align: center;
        }

        @media (max-width: 900px) {
            .customer-announcement-group { padding: 0 22px; gap: 12px; }
            .customer-announcement-item:nth-child(3) { display: none; }
            .payment-nav { height: 54px !important; min-height: 54px !important; max-height: 54px !important; }
        }

        @media (max-width: 820px) {
            .payment-layout { grid-template-columns: 1fr; }
        }

        @media (max-width: 560px) {
            .customer-announcement-group { grid-template-columns: 1fr 1fr; padding: 0 14px; gap: 10px; }
            .customer-announcement-item:nth-child(2) { display: none; }
            .payment-nav { height: 54px !important; min-height: 54px !important; max-height: 54px !important; padding: 4px 4% !important; }
            .payment-brand { font-size: 23px !important; }
            .back-bookings { padding: 9px 11px; font-size: 11px; }
            .payment-shell { width: 92%; padding: 32px 0 45px; }
            .payment-progress { width: 100% !important; padding: 9px 8px !important; }
            .progress-step { gap: 5px !important; font-size: 9px !important; }
            .progress-step .step-number { width: 20px !important; min-width: 20px !important; height: 20px !important; }
            .progress-line { flex-basis: 18px !important; width: 18px !important; margin: 0 4px !important; }
            .card-heading, .booking-content, .gateway-content { padding-left: 18px; padding-right: 18px; }
            .booking-details { gap: 17px 10px; }
            .detail-value { font-size: 12px; }
            .amount-panel strong { font-size: 25px; }
        }

        /* Slightly more compact checkout content */
        .payment-shell {
            width: min(1060px, 90%) !important;
            padding-top: 34px !important;
            padding-bottom: 30px !important;
        }
        .payment-heading { margin-bottom: 22px !important; }
        .payment-heading h1 { font-size: clamp(32px, 3.5vw, 42px) !important; }
        .payment-heading p { margin-top: 6px !important; font-size: 14px !important; }
        .payment-progress {
            width: min(455px, 100%) !important;
            margin-top: 15px !important;
            padding: 8px 12px !important;
        }
        .progress-step { font-size: 10px !important; }
        .progress-step .step-number {
            width: 21px !important;
            min-width: 21px !important;
            height: 21px !important;
        }
        .progress-line { flex-basis: 30px !important; width: 30px !important; }
        .payment-layout { gap: 18px !important; }
        .card-heading { padding: 18px 21px !important; }
        .booking-content, .gateway-content { padding: 19px 21px 21px !important; }
        .booking-details { gap: 16px 14px !important; }
        .amount-panel { margin-top: 20px !important; padding: 15px 17px !important; }
        .gateway-banner { padding: 13px !important; margin-bottom: 14px !important; }
        .sandbox-note { padding: 11px 13px !important; margin-bottom: 15px !important; }
        .pay-button { min-height: 50px !important; }

        /* Footer follows the Customer Dashboard footer styling */
        .dashboard-footer {
            width: 92% !important;
            margin: 12px auto 0 !important;
            padding: 14px 10px 17px !important;
            border-top: 1px solid #E3D5CC !important;
            color: #8A7770 !important;
            text-align: center !important;
            font-family: 'Nunito', sans-serif !important;
            font-size: 8px !important;
            letter-spacing: 1.2px !important;
            font-weight: 700 !important;
        }

        @media (max-width: 560px) {
            .payment-shell { width: 92% !important; padding: 28px 0 25px !important; }
            .payment-heading h1 { font-size: 32px !important; }
            .dashboard-footer { width: 92% !important; }
        }
    </style>
</head>

<body>
<div class="customer-announcement" aria-label="EaseHome announcements">
    <div class="customer-announcement-track">
        <div class="customer-announcement-group">
            <div class="customer-announcement-item"><i class="bi bi-house-heart-fill"></i><span>Your trusted home maintenance partner</span></div>
            <div class="customer-announcement-item"><span>Home care, made easier with EaseHome</span><i class="bi bi-stars"></i></div>
            <div class="customer-announcement-item"><i class="bi bi-shield-check"></i><span>Reliable Services | Trusted Providers</span></div>
        </div>
        <div class="customer-announcement-group" aria-hidden="true">
            <div class="customer-announcement-item"><i class="bi bi-house-heart-fill"></i><span>Your trusted home maintenance partner</span></div>
            <div class="customer-announcement-item"><span>Home care, made easier with EaseHome</span><i class="bi bi-stars"></i></div>
            <div class="customer-announcement-item"><i class="bi bi-shield-check"></i><span>Reliable Services | Trusted Providers</span></div>
        </div>
    </div>
</div>
<div class="payment-topline"></div>

<nav class="payment-nav">
    <a class="payment-brand" href="../index.php">
        <span class="payment-brand-mark"><i class="bi bi-house-heart-fill"></i></span>
        <span>EaseHome</span>
    </a>
    <a href="my_bookings.php" class="back-bookings">
        <i class="bi bi-arrow-left"></i>
        <span>My Bookings</span>
    </a>
</nav>

<main class="payment-shell">
    <section class="payment-heading">
        <div class="payment-eyebrow">SECURE CHECKOUT</div>
        <h1>Complete your payment</h1>
        <p>One last step to confirm your home service booking.</p>

        <div class="payment-progress" aria-label="Checkout progress">
            <div class="progress-step completed">
                <span class="step-number"><i class="bi bi-check"></i></span>
                Booking
            </div>
            <span class="progress-line"></span>
            <div class="progress-step active">
                <span class="step-number">2</span>
                Payment
            </div>
            <span class="progress-line"></span>
            <div class="progress-step">
                <span class="step-number">3</span>
                Confirmation
            </div>
        </div>
    </section>

    <?php if ($message !== ''): ?>
        <div class="payment-alert <?php echo $message_type === 'success' ? 'success' : ''; ?>" role="alert">
            <i class="bi bi-info-circle-fill me-2"></i>
            <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <div class="payment-layout">
        <section class="payment-card">
            <div class="card-heading">
                <span class="card-heading-icon"><i class="bi bi-house-check"></i></span>
                <div>
                    <h2>Booking summary</h2>
                    <p>Review your service details before payment</p>
                </div>
            </div>

            <div class="booking-content">
                <div class="booking-reference">
                    <span>BOOKING REFERENCE</span>
                    <strong>#<?php echo (int)$booking["booking_id"]; ?></strong>
                </div>

                <div class="booking-details">
                    <div class="detail-item">
                        <span class="detail-label">Service</span>
                        <span class="detail-value"><i class="bi bi-tools"></i><?php echo htmlspecialchars($booking["category_name"], ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="detail-item">
                        <span class="detail-label">Provider</span>
                        <span class="detail-value"><i class="bi bi-person-check"></i><?php echo htmlspecialchars($booking["provider_name"], ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="detail-item">
                        <span class="detail-label">Service location</span>
                        <span class="detail-value"><i class="bi bi-geo-alt"></i><?php echo htmlspecialchars($booking["location"], ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="detail-item">
                        <span class="detail-label">Booking date</span>
                        <span class="detail-value"><i class="bi bi-calendar3"></i><?php echo !empty($booking["booking_date"]) ? date("d M Y", strtotime($booking["booking_date"])) : "Not specified"; ?></span>
                    </div>
                </div>

                <div class="amount-panel">
                    <div>
                        <span>Total amount due</span>
                        <strong>RM <?php echo number_format((float)$booking["amount"], 2); ?></strong>
                    </div>
                    <span class="amount-icon"><i class="bi bi-receipt"></i></span>
                </div>
            </div>
        </section>

        <section class="payment-card">
            <div class="card-heading">
                <span class="card-heading-icon"><i class="bi bi-shield-lock"></i></span>
                <div>
                    <h2>Payment method</h2>
                    <p>Powered by ToyyibPay</p>
                </div>
            </div>

            <?php if ($is_paid): ?>
                <div class="paid-state">
                    <span class="paid-icon"><i class="bi bi-check-lg"></i></span>
                    <h3>Payment completed</h3>
                    <p>Your payment has been successfully verified. Thank you for choosing EaseHome.</p>
                    <?php if (!empty($payment["gateway_bill_code"]) || !empty($payment["transaction_reference"])): ?>
                        <div class="reference-code">
                            Reference: <?php echo htmlspecialchars(!empty($payment["gateway_bill_code"]) ? $payment["gateway_bill_code"] : $payment["transaction_reference"], ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    <div>
                        <a href="my_bookings.php" class="return-button">
                            <i class="bi bi-arrow-left"></i> Back to My Bookings
                        </a>
                    </div>
                </div>

            <?php elseif (strtolower((string)$booking["booking_status"]) === "confirmed"): ?>
                <div class="gateway-content">
                    <div class="gateway-banner">
                        <span class="gateway-logo"><i class="bi bi-credit-card-2-front"></i></span>
                        <div>
                            <strong>ToyyibPay Secure Checkout</strong>
                            <small>
                                <?php if ($duitnow_qr_activated): ?>
                                    Online Banking and DuitNow QR are available through ToyyibPay Sandbox.
                                <?php else: ?>
                                    Online Banking is available. DuitNow QR will appear once it is activated for this merchant account.
                                <?php endif; ?>
                            </small>
                        </div>
                    </div>

                    <?php if ($duitnow_qr_activated): ?>
                        <div class="secure-note">
                            <i class="bi bi-qr-code"></i>
                            <span>DuitNow QR is enabled for this checkout, alongside Online Banking.</span>
                        </div>
                    <?php else: ?>
                        <div class="secure-note">
                            <i class="bi bi-info-circle"></i>
                            <span>DuitNow QR is not activated on this Sandbox merchant account yet. Online Banking remains available.</span>
                        </div>
                    <?php endif; ?>

                    <div class="secure-note">
                        <i class="bi bi-shield-check"></i>
                        <span>Your payment will be processed securely by ToyyibPay.</span>
                    </div>

                    <form method="POST" action="payment.php?booking_id=<?php echo (int)$booking_id; ?>">
                        <input type="hidden" name="booking_id" value="<?php echo (int)$booking_id; ?>">
                        <button type="submit" class="pay-button">
                            <i class="bi bi-lock-fill"></i>
                            Continue to ToyyibPay
                            <span class="ms-1">· RM <?php echo number_format((float)$booking["amount"], 2); ?></span>
                            <i class="bi bi-arrow-right ms-1"></i>
                        </button>
                    </form>
                </div>

            <?php else: ?>
                <div class="gateway-content">
                    <div class="payment-alert mb-0">
                        <i class="bi bi-exclamation-circle-fill me-2"></i>
                        This booking is not currently available for payment.
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </div>

</main>

<footer class="dashboard-footer">
    EASEHOME · A LITTLE MORE CARE FOR THE PLACE YOU CALL HOME
</footer>
</body>
</html>

<?php
$conn->close();
?>
