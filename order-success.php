<?php
    error_reporting(E_ALL);
    ini_set('display_errors', '1');

    require_once __DIR__.'/config/database.php';
    require_once __DIR__.'/includes/cart-functions.php';
    
    // Retrieve the last successfully placed order number.
    $orderNumber = $_SESSION['last_order_number'] ?? '';

    // Prevent direct access without a valid order number.
    if (empty($orderNumber)) {
        header("Location: product-db.php");
        exit;
    }

    // Retrieve order details.
    $orderStatement = mysqli_prepare(
        $conn,
        "SELECT *
        FROM orders
        WHERE order_number = ?
        LIMIT 1"
    );

    mysqli_stmt_bind_param($orderStatement,"s",$orderNumber);
    mysqli_stmt_execute($orderStatement);

    $orderResult = mysqli_stmt_get_result($orderStatement);
    $order = mysqli_fetch_assoc($orderResult);

    mysqli_stmt_close($orderStatement);

    // Redirect if order does not exist.
    if (!$order) {
        unset($_SESSION['last_order_number']);
        header("Location: product-db.php");
        exit;
    }

    // Retrieve purchased products.
    $orderItems = [];

    $itemStatement = mysqli_prepare(
        $conn,
        "SELECT product_name, unit_price, quantity, line_total
        FROM order_items
        WHERE order_id = ?
        ORDER BY id ASC"
    );

    $orderId = (int)$order['id'];

    mysqli_stmt_bind_param($itemStatement,"i",$orderId);
    mysqli_stmt_execute($itemStatement);

    $itemResult = mysqli_stmt_get_result($itemStatement);

    while ($item = mysqli_fetch_assoc($itemResult)) {
        $orderItems[] = $item;
    }

    mysqli_stmt_close($itemStatement);

    // Helper for safely displaying text.
    function e(string $value): string{
        return htmlspecialchars((string)$value,ENT_QUOTES,"UTF-8");
    }

?>