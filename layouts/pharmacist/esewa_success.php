```php
<?php

session_start();

require_once __DIR__ . '/../../config/conn.php';

/*
|--------------------------------------------------------------------------
| LOGIN CHECK
|--------------------------------------------------------------------------
*/

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| PHARMACIST CHECK
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['user_role']) ||
    strtolower($_SESSION['user_role']) !== 'pharmacist'
) {
    header("Location: ../dashboard.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| DATABASE CHECK
|--------------------------------------------------------------------------
*/

if (!isset($conn) || !$conn) {
    die("Database connection failed.");
}

/*
|--------------------------------------------------------------------------
| ESEWA CONFIGURATION
|--------------------------------------------------------------------------
*/

$product_code = 'EPAYTEST';

$secret_key = '8gBm/:&EnhH.1/q';

/*
|--------------------------------------------------------------------------
| GET ESEWA RESPONSE
|--------------------------------------------------------------------------
|
| eSewa sends the successful response as a Base64 encoded
| "data" parameter.
|
|--------------------------------------------------------------------------
*/

$encoded_data = $_GET['data'] ?? '';

if (empty($encoded_data)) {
    die("No payment response was received from eSewa.");
}

/*
|--------------------------------------------------------------------------
| DECODE ESEWA RESPONSE
|--------------------------------------------------------------------------
*/

$decoded_data = base64_decode($encoded_data, true);

if ($decoded_data === false) {
    die("Invalid eSewa response.");
}

/*
|--------------------------------------------------------------------------
| CONVERT JSON TO ARRAY
|--------------------------------------------------------------------------
*/

$response = json_decode($decoded_data, true);

if (!is_array($response)) {
    die("Invalid payment response format.");
}

/*
|--------------------------------------------------------------------------
| CHECK REQUIRED RESPONSE FIELDS
|--------------------------------------------------------------------------
*/

$required_fields = [
    'status',
    'signature',
    'transaction_code',
    'total_amount',
    'transaction_uuid',
    'product_code',
    'signed_field_names'
];

foreach ($required_fields as $field) {

    if (!isset($response[$field])) {

        die(
            "Invalid eSewa response. Missing field: " .
            htmlspecialchars($field)
        );
    }
}

/*
|--------------------------------------------------------------------------
| RESPONSE VALUES
|--------------------------------------------------------------------------
*/

$payment_status       = $response['status'];
$transaction_code     = $response['transaction_code'];
$returned_amount      = (float) $response['total_amount'];
$returned_uuid        = $response['transaction_uuid'];
$returned_product     = $response['product_code'];
$signed_field_names   = $response['signed_field_names'];
$returned_signature   = $response['signature'];

/*
|--------------------------------------------------------------------------
| ONLY ACCEPT COMPLETE
|--------------------------------------------------------------------------
*/

if ($payment_status !== 'COMPLETE') {

    $_SESSION['error_message'] =
        "eSewa payment was not completed.";

    header("Location: esewa_failure.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| VERIFY PRODUCT CODE
|--------------------------------------------------------------------------
*/

if ($returned_product !== $product_code) {
    die("Invalid eSewa product code.");
}

/*
|--------------------------------------------------------------------------
| VERIFY RESPONSE SIGNATURE
|--------------------------------------------------------------------------
|
| eSewa sends signed_field_names such as:
|
| transaction_code,status,total_amount,
| transaction_uuid,product_code,signed_field_names
|
| We rebuild the exact message using those fields.
|
|--------------------------------------------------------------------------
*/

$signed_fields = explode(',', $signed_field_names);

$signature_message_parts = [];

foreach ($signed_fields as $field) {

    $field = trim($field);

    if (!array_key_exists($field, $response)) {

        die(
            "Invalid eSewa signature data. Missing field: " .
            htmlspecialchars($field)
        );
    }

    $signature_message_parts[] =
        $field . '=' . $response[$field];
}

$signature_message = implode(
    ',',
    $signature_message_parts
);

/*
|--------------------------------------------------------------------------
| GENERATE EXPECTED SIGNATURE
|--------------------------------------------------------------------------
*/

$expected_signature = base64_encode(
    hash_hmac(
        'sha256',
        $signature_message,
        $secret_key,
        true
    )
);

/*
|--------------------------------------------------------------------------
| COMPARE SIGNATURES
|--------------------------------------------------------------------------
*/

if (!hash_equals(
    $expected_signature,
    $returned_signature
)) {

    die("eSewa payment signature verification failed.");
}

/*
|--------------------------------------------------------------------------
| GET PHARMACY
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT id
    FROM pharmacies
    WHERE user_id = ?
      AND status = 'active'
    LIMIT 1
");

$stmt->bind_param("i", $user_id);

$stmt->execute();

$result = $stmt->get_result();

$pharmacy = $result->fetch_assoc();

$stmt->close();

if (!$pharmacy) {
    die("No active pharmacy is associated with this account.");
}

$pharmacy_id = (int) $pharmacy['id'];

/*
|--------------------------------------------------------------------------
| GET ORDER
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        id,
        p_id,
        status,
        payment_method,
        payment_status,
        transaction_id,
        transaction_uuid
    FROM orders
    WHERE id = (
        SELECT id
        FROM orders
        WHERE p_id = ?
          AND payment_method = 'esewa'
          AND transaction_uuid = ?
        ORDER BY id DESC
        LIMIT 1
    )
    AND p_id = ?
    LIMIT 1
");

$stmt->bind_param(
    "isi",
    $pharmacy_id,
    $returned_uuid,
    $pharmacy_id
);

$stmt->execute();

$result = $stmt->get_result();

$order = $result->fetch_assoc();

$stmt->close();

/*
|--------------------------------------------------------------------------
| ORDER NOT FOUND
|--------------------------------------------------------------------------
*/

if (!$order) {
    die("The payment order could not be found.");
}

$order_id = (int) $order['id'];

/*
|--------------------------------------------------------------------------
| VERIFY TRANSACTION UUID
|--------------------------------------------------------------------------
*/

if (
    empty($order['transaction_uuid']) ||
    !hash_equals(
        $order['transaction_uuid'],
        $returned_uuid
    )
) {

    die("Transaction UUID verification failed.");
}

/*
|--------------------------------------------------------------------------
| VERIFY PAYMENT METHOD
|--------------------------------------------------------------------------
*/

if ($order['payment_method'] !== 'esewa') {
    die("This order is not an eSewa payment.");
}

/*
|--------------------------------------------------------------------------
| CALCULATE DATABASE ORDER TOTAL
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        COALESCE(
            SUM(oi.quantity * oi.unit_price),
            0
        ) AS total_amount
    FROM supplier_orders so

    INNER JOIN orders_items oi
        ON oi.supplier_order_id = so.id

    WHERE so.order_id = ?
");

$stmt->bind_param(
    "i",
    $order_id
);

$stmt->execute();

$result = $stmt->get_result();

$total = $result->fetch_assoc();

$stmt->close();

$database_total = (float) $total['total_amount'];

/*
|--------------------------------------------------------------------------
| VERIFY PAYMENT AMOUNT
|--------------------------------------------------------------------------
*/

if (
    abs(
        $database_total -
        $returned_amount
    ) > 0.01
) {

    die(
        "Payment amount verification failed."
    );
}

/*
|--------------------------------------------------------------------------
| VERIFY TRANSACTION WITH ESEWA
|--------------------------------------------------------------------------
|
| This is an additional server-side verification.
|
| UAT endpoint:
|
| https://uat.esewa.com.np/api/epay/transaction/status/
|
|--------------------------------------------------------------------------
*/

$status_url =
    'https://uat.esewa.com.np/api/epay/transaction/status/?' .
    'product_code=' . urlencode($product_code) .
    '&total_amount=' . urlencode(
        number_format($database_total, 2, '.', '')
    ) .
    '&transaction_uuid=' . urlencode($returned_uuid);

/*
|--------------------------------------------------------------------------
| CURL REQUEST
|--------------------------------------------------------------------------
*/

$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => $status_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2
]);

$verification_response = curl_exec($ch);

$curl_error = curl_error($ch);

$http_code = curl_getinfo(
    $ch,
    CURLINFO_HTTP_CODE
);

curl_close($ch);

/*
|--------------------------------------------------------------------------
| ESEWA VERIFICATION REQUEST FAILED
|--------------------------------------------------------------------------
*/

if (
    $verification_response === false ||
    !empty($curl_error)
) {

    die(
        "Unable to verify payment with eSewa. " .
        htmlspecialchars($curl_error)
    );
}

/*
|--------------------------------------------------------------------------
| DECODE VERIFICATION RESPONSE
|--------------------------------------------------------------------------
*/

$verification_data =
    json_decode(
        $verification_response,
        true
    );

if (!is_array($verification_data)) {

    die(
        "Invalid verification response from eSewa."
    );
}

/*
|--------------------------------------------------------------------------
| CHECK ESEWA VERIFICATION STATUS
|--------------------------------------------------------------------------
*/

$verification_status =
    $verification_data['status'] ?? '';

$verification_reference =
    $verification_data['refId']
    ?? $verification_data['ref_id']
    ?? null;

if ($verification_status !== 'COMPLETE') {

    $_SESSION['error_message'] =
        "eSewa could not confirm the payment. " .
        "Payment status: " .
        $verification_status;

    header(
        "Location: esewa_failure.php?order_id=" .
        $order_id
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| VERIFY AMOUNT AGAIN
|--------------------------------------------------------------------------
*/

$verified_amount =
    isset($verification_data['totalAmount'])
        ? (float) $verification_data['totalAmount']
        : (
            isset($verification_data['total_amount'])
                ? (float) $verification_data['total_amount']
                : $database_total
        );

if (
    abs(
        $database_total -
        $verified_amount
    ) > 0.01
) {

    die(
        "Verified payment amount does not match the order."
    );
}

/*
|--------------------------------------------------------------------------
| START DATABASE TRANSACTION
|--------------------------------------------------------------------------
*/

$conn->begin_transaction();

try {

    /*
    |--------------------------------------------------------------------------
    | LOCK ORDER
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare("
        SELECT
            id,
            status,
            payment_status,
            payment_method,
            transaction_uuid
        FROM orders
        WHERE id = ?
          AND p_id = ?
        FOR UPDATE
    ");

    $stmt->bind_param(
        "ii",
        $order_id,
        $pharmacy_id
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $locked_order = $result->fetch_assoc();

    $stmt->close();

    if (!$locked_order) {
        throw new Exception(
            "Order could not be found."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CHECK UUID AGAIN
    |--------------------------------------------------------------------------
    */

    if (
        empty($locked_order['transaction_uuid']) ||
        !hash_equals(
            $locked_order['transaction_uuid'],
            $returned_uuid
        )
    ) {

        throw new Exception(
            "Transaction UUID does not match."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | IDEMPOTENCY CHECK
    |--------------------------------------------------------------------------
    |
    | If payment was already processed, don't reduce stock again.
    |
    |--------------------------------------------------------------------------
    */

    if (
        $locked_order['payment_status'] === 'paid'
    ) {

        $conn->commit();

        $_SESSION['success_message'] =
            "Payment for Order #" .
            $order_id .
            " has already been confirmed.";

        header(
            "Location: order_success.php?order_id=" .
            $order_id
        );

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | MAKE SURE THIS IS ESEWA
    |--------------------------------------------------------------------------
    */

    if (
        $locked_order['payment_method'] !== 'esewa'
    ) {

        throw new Exception(
            "Invalid payment method."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET ORDER ITEMS AND LOCK STOCK
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare("
        SELECT
            oi.id AS order_item_id,
            oi.quantity,
            oi.sm_id,
            sm.batch_id,
            b.quantity AS available_quantity,
            b.status AS batch_status,
            m.brand_name
        FROM orders_items oi

        INNER JOIN supplier_orders so
            ON so.id = oi.supplier_order_id

        INNER JOIN supplier_medicine sm
            ON sm.id = oi.sm_id

        INNER JOIN batches b
            ON b.id = sm.batch_id

        INNER JOIN medicines m
            ON m.id = b.medicine_id

        WHERE so.order_id = ?
        FOR UPDATE
    ");

    $stmt->bind_param(
        "i",
        $order_id
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $items = [];

    while ($item = $result->fetch_assoc()) {
        $items[] = $item;
    }

    $stmt->close();

    if (count($items) === 0) {

        throw new Exception(
            "No order items were found."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CHECK STOCK
    |--------------------------------------------------------------------------
    */

    foreach ($items as $item) {

        $quantity = (int) $item['quantity'];

        $available_quantity =
            (int) $item['available_quantity'];

        if (
            $item['batch_status'] !== 'active'
        ) {

            throw new Exception(
                "The medicine " .
                $item['brand_name'] .
                " is no longer active."
            );
        }

        if (
            $available_quantity < $quantity
        ) {

            throw new Exception(
                "Insufficient stock for " .
                $item['brand_name'] .
                "."
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | REDUCE STOCK
    |--------------------------------------------------------------------------
    */

    foreach ($items as $item) {

        $batch_id =
            (int) $item['batch_id'];

        $quantity =
            (int) $item['quantity'];

        $stmt = $conn->prepare("
            UPDATE batches
            SET
                quantity = quantity - ?
            WHERE id = ?
              AND quantity >= ?
        ");

        $stmt->bind_param(
            "iii",
            $quantity,
            $batch_id,
            $quantity
        );

        if (
            !$stmt->execute() ||
            $stmt->affected_rows !== 1
        ) {

            $stmt->close();

            throw new Exception(
                "Unable to update stock."
            );
        }

        $stmt->close();
    }

    $transaction_reference =
        !empty($verification_reference)
            ? $verification_reference
            : $transaction_code;

    $stmt = $conn->prepare("
        UPDATE orders
        SET
            payment_status = 'paid',
            transaction_id = ?,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
          AND p_id = ?
          AND payment_method = 'esewa'
          AND payment_status = 'pending'
    ");

    $stmt->bind_param(
        "sii",
        $transaction_reference,
        $order_id,
        $pharmacy_id
    );

    if (
        !$stmt->execute() ||
        $stmt->affected_rows !== 1
    ) {

        $stmt->close();

        throw new Exception(
            "Unable to update payment status."
        );
    }

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | COMMIT
    |--------------------------------------------------------------------------
    */

    $conn->commit();

    /*
    |--------------------------------------------------------------------------
    | SUCCESS MESSAGE
    |--------------------------------------------------------------------------
    */

    $_SESSION['success_message'] =
        "Payment successful! Order #" .
        $order_id .
        " has been confirmed.";

    /*
    |--------------------------------------------------------------------------
    | REDIRECT TO ORDER SUCCESS
    |--------------------------------------------------------------------------
    */

    header(
        "Location: order_success?order_id=" .
        $order_id
    );

    exit;

} catch (Exception $e) {

    /*
    |--------------------------------------------------------------------------
    | ROLLBACK
    |--------------------------------------------------------------------------
    */

    $conn->rollback();

    $_SESSION['error_message'] =
        $e->getMessage();

    header(
        "Location: esewa_failure.php?order_id=" .
        $order_id
    );

    exit;
}
