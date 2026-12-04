
<?php

require_once __DIR__ . "/toyyibpay.php";

/**
 * Create a ToyyibPay payment bill.
 */
function createToyyibPayBill($paymentDetails)
{
    $url = TOYYIBPAY_BASE_URL . "/index.php/api/createBill";

    $amountInSen = (int) round(
        (float) $paymentDetails["amount"] * 100
    );

    $postData = [
        "userSecretKey" => TOYYIBPAY_SECRET_KEY,
        "categoryCode" => TOYYIBPAY_CATEGORY_CODE,
        "billName" => "EaseHome Payment",
        "billDescription" => "Home Maintenance Service Payment",
        "billPriceSetting" => 1,
        "billPayorInfo" => 1,
        "billAmount" => $amountInSen,
        "billReturnUrl" => $paymentDetails["return_url"],
        "billCallbackUrl" => $paymentDetails["callback_url"],
        "billExternalReferenceNo" => (string) $paymentDetails["payment_id"],
        "billTo" => $paymentDetails["customer_name"],
        "billEmail" => $paymentDetails["customer_email"],
        "billPhone" => $paymentDetails["customer_phone"],
        "billPaymentChannel" => 0,
        "billExpiryDays" => 1
    ];

    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($postData),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false) {
        return [
            "success" => false,
            "message" => "Connection error: " . $curlError
        ];
    }

    $result = json_decode($response, true);

    if (is_array($result) && isset($result[0]["BillCode"])) {
        return [
            "success" => true,
            "bill_code" => $result[0]["BillCode"]
        ];
    }

    return [
        "success" => false,
        "message" => "ToyyibPay bill creation failed.",
        "response" => $response
    ];
}
