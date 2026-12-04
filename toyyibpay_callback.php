<?php

require_once "../config/database.php";
require_once "../config/toyyibpay.php";

$status = $_POST["status"] ?? "";
$order_id = $_POST["order_id"] ?? "";
$refno = $_POST["refno"] ?? "";
$billcode = $_POST["billcode"] ?? "";
$received_hash = $_POST["hash"] ?? "";

if (
    $status === "" ||
    !ctype_digit((string)$order_id) ||
    $refno === "" ||
    $billcode === "" ||
    $received_hash === ""
) {
    http_response_code(400);
    exit("Invalid callback data.");
}

$expected_hash = md5(
    TOYYIBPAY_SECRET_KEY .
    $status .
    $order_id .
    $refno .
    "ok"
);

if (!hash_equals($expected_hash, $received_hash)) {
    http_response_code(403);
    exit("Invalid callback hash.");
}

$stmt = $conn->prepare(
    "SELECT payment_id, amount, payment_status, gateway_bill_code
     FROM payments
     WHERE payment_id = ?
     LIMIT 1"
);

$stmt->bind_param("i", $order_id);
$stmt->execute();

$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (
    !$payment ||
    !hash_equals(
        (string)$payment["gateway_bill_code"],
        (string)$billcode
    )
) {
    http_response_code(404);
    exit("Payment record not found.");
}

if ($payment["payment_status"] === "paid") {
    http_response_code(200);
    exit("Payment already processed.");
}

if ($status === "1") {

    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL => TOYYIBPAY_BASE_URL .
            "/index.php/api/getBillTransactions",
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            "billCode" => $billcode,
            "userSecretKey" => TOYYIBPAY_SECRET_KEY,
            "billpaymentStatus" => "1"
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    $response = curl_exec($ch);
    curl_close($ch);

    $transactions = json_decode($response, true);

    $verified = false;

    if (is_array($transactions)) {
        foreach ($transactions as $transaction) {

            $gateway_amount = (float)(
                $transaction["billpaymentAmount"] ?? 0
            );

            $local_amount = (float)$payment["amount"];

            if (
                ($transaction["billpaymentStatus"] ?? "") === "1" &&
                abs($gateway_amount - $local_amount) < 0.01
            ) {
                $verified = true;
                break;
            }
        }
    }

    if (!$verified) {
        http_response_code(400);
        exit("Payment verification failed.");
    }

    $update = $conn->prepare(
        "UPDATE payments
         SET payment_status = 'paid',
             transaction_reference = ?
         WHERE payment_id = ?
         AND payment_status <> 'paid'"
    );

    $update->bind_param("si", $refno, $order_id);
    $update->execute();
    $update->close();

} elseif ($status === "3") {

    $update = $conn->prepare(
        "UPDATE payments
         SET payment_status = 'failed',
             transaction_reference = ?
         WHERE payment_id = ?
         AND payment_status = 'pending'"
    );

    $update->bind_param("si", $refno, $order_id);
    $update->execute();
    $update->close();
}

// Status 2 is pending. Leave the payment unchanged.

http_response_code(200);
echo "Callback processed.";

$conn->close();

?>
