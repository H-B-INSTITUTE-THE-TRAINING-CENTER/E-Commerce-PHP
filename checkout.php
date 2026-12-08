<?php
    error_reporting(E_ALL);
    ini_set('display_errors', '1');

    require_once __DIR__ . '/config/database.php';
    require_once __DIR__ . '/includes/functions.php';
    require_once __DIR__ . '/includes/cart-functions.php';

    // Retrieve cart from session.
    $cart = $_SESSION['cart'] ?? [];

    // Redirect if cart is empty.
    if (empty($cart)) {
        header("Location: cart.php");
    }

    // Initialize checkout variables.
    $cartProducts = [];
    $subtotal = 0;

    // Retrieve products from database.
    foreach ($cart as $productId => $quantity) {
        $productId = (int)$productId;
        $quantity = (int)$quantity;

        if ($productId < 1 || $quantity < 1) {
            continue;
        }

        $statement = mysqli_prepare(
            $conn,
            "SELECT id, name, price, discount, stock, image, status
                FROM products
                WHERE id = ? AND status = 1"
        );

        mysqli_stmt_bind_param($statement, "i", $productId);
        mysqli_stmt_execute($statement);

        $result = mysqli_stmt_get_result($statement);
        $product = mysqli_fetch_assoc($result);

        mysqli_stmt_close($statement);

        // Skip unavailable products.
        if (!$product || (int)$product['stock'] < 1) {
            continue;
        }

        // Validate cart quantity against stock.
        if ($quantity > (int)$product['stock']) {
            $quantity = (int)$product['stock'];
        }

        $product['quantity'] = $quantity;

        // Calculate discounted price.
        $product['final_price'] = calculateDiscountedPrice($product['price'], $product['discount']);

        // Calculate line total.
        $product['line_total'] = $product['final_price'] * $quantity;
        $subtotal += $product['line_total'];
        $cartProducts[] = $product;
    }
    // Redirect if no valid products remain.
    if (empty($cartProducts)) {
        unset($_SESSION['cart']);
        header("Location: cart.php");
        exit;
    }
    


    // ==================================
    // SERVER-SIDE VALIDATION
    // ==================================

    $errors = [];
    $validationPassed = false;

    // Preserve submitted values if validation fails.
    $oldInput = [
        'customer_name' => '',
        'customer_email' => '',
        'customer_phone' => '',
        'shipping_address' => '',
        'shipping_city' => '',
        'shipping_state' => '',
        'shipping_pincode' => '',
        'payment_method' => ''
    ];
    
    // Process submitted checkout form.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Read only string values from POST.
        foreach ($oldInput as $field => $default) {
            if (isset($_POST[$field]) && is_string($_POST[$field])) {
                $oldInput[$field] = trim($_POST[$field]);
            }
        }

        $name = $oldInput['customer_name'];
        $email = $oldInput['customer_email'];
        $phone = $oldInput['customer_phone'];
        $address = $oldInput['shipping_address'];
        $city = $oldInput['shipping_city'];
        $state = $oldInput['shipping_state'];
        $pincode = $oldInput['shipping_pincode'];
        $paymentMethod = $oldInput['payment_method'];
        
        // 1. Verify CSRF token.
        if (!cart_verify_csrf()) {
            $errors[] = "Invalid or expired form submission. Please try again.";
        }

        // 2. Validate customer name.
        if (strlen($name) < 2 || strlen($name) > 150) {
            $errors[] = "Name must contain between 2 and 150 characters.";
        }

        // 3. Validate email.
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors[] = "Please enter a valid email address.";
        }


        // 4. Validate Indian mobile number.
        if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {
            $errors[] = "Please enter a valid 10-digit Indian mobile number.";
        }

        // 5. Validate shipping address.
        if (strlen($address) < 5 || strlen($address) > 2000) {
            $errors[] = "Address must contain between 5 and 2000 characters.";
        }

        // 6. Validate city.
        if ($city === '' || strlen($city) > 100) {
            $errors[] = "Please enter a valid city.";
        }

        // 7. Validate state.
        if ($state === '' || strlen($state) > 100) {
            $errors[] = "Please enter a valid state.";
        }

        // 8. Validate PIN code.
        if (!preg_match('/^[0-9]{6}$/', $pincode)) {
            $errors[] = "PIN code must contain exactly 6 digits.";
        }

        // 9. Validate payment method.
        if ($paymentMethod !== 'cod') {
            $errors[] = "Invalid payment method selected.";
        }

        // 10. Verify cart is still available.
        if (empty($cartProducts)) {
            $errors[] = "Your shopping cart is empty or unavailable.";
        }

        // All validation checks passed.
        // ==================================
        // ORDER PROCESSING
        // ==================================
        if (empty($errors)) {
            try {
                // Enable strict MySQLi error handling.
                mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

                // Start database transaction.
                mysqli_begin_transaction($conn);

                // ----------------------------------
                // 1. REVALIDATE PRODUCTS AND STOCK
                // ----------------------------------

                $orderItems = [];
                $orderSubtotal = 0;

                foreach ($cart as $productId => $cartQuantity) {
                    if (!is_scalar($cartQuantity)) {
                        throw new DomainException("Invalid cart quantity.");
                    }

                    $productId = filter_var($productId, FILTER_VALIDATE_INT);
                    $quantity = filter_var($cartQuantity, FILTER_VALIDATE_INT);

                    if (!$productId || $productId < 1 || !$quantity || $quantity < 1) {
                        throw new DomainException("Invalid product or quantity in cart.");
                    }

                    // Lock the product row until transaction completes.
                    $statement = mysqli_prepare($conn, 
                        "SELECT id, name, price, discount, stock, status
                        FROM products
                        WHERE id = ? AND status = 1
                        FOR UPDATE"
                    );


                    mysqli_stmt_bind_param($statement,"i",$productId);
                    mysqli_stmt_execute($statement);

                    $result = mysqli_stmt_get_result($statement);
                    $product = mysqli_fetch_assoc($result);

                    mysqli_stmt_close($statement);

                    if (!$product) {
                        throw new DomainException("A product in your cart is no longer available.");
                    }

                    // Verify current stock.
                    if ((int)$product['stock'] < $quantity) {
                        throw new DomainException("Insufficient stock for ".$product['name'].". Available quantity: ".(int)$product['stock']);
                    }

                    // Recalculate current price from database.
                    $unitPrice = round(
                        (float)calculateDiscountedPrice(
                            $product['price'],
                            $product['discount']
                        ),2
                    );

                    $lineTotal = round($unitPrice * $quantity,2);

                    $orderSubtotal += $lineTotal;

                    $orderItems[] = [
                        'product_id' => (int)$product['id'],
                        'product_name' => $product['name'],
                        'unit_price' => $unitPrice,
                        'quantity' => $quantity,
                        'line_toal' => $lineTotal
                    ];
                    
                    if (empty($orderItems)) {
                        throw new DomainException("Your cart does not contain any avilable products.");
                    }

                    // ----------------------------------
                    // 2. CALCULATE ORDER TOTAL
                    // ----------------------------------

                    $orderSubtotal = round($orderSubtotal,2);
                    
                    // Free shipping for this version.
                    $shippingCharge = 0.00;

                    // No additional order discount.
                    $orderDiscount = 0.00;

                    $toalAmount = round($orderSubtotal + $shippingCharge - $orderDiscount,2);

                    // ----------------------------------
                    // 3. GENERATE UNIQUE ORDER NUMBER
                    // ----------------------------------

                    $orderNumber = date('Ymd').strtoupper(bin2hex(random_bytes(5)));

                    // ----------------------------------
                    // 4. INSERT INTO ORDERS TABLE
                    // ----------------------------------

                    $orderStatement = mysqli_prepare(
                        $conn,
                        "INSERT INTO orders (
                            order_number,
                            customer_name,
                            customer_email,
                            customer_phone,
                            shipping_address,
                            shipping_city,
                            shipping_state,
                            shipping_pincode,
                            subtotal,
                            shipping_charge,
                            discount,
                            total_amount,
                            payment_method,
                            payment_status,
                            order_status
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );

                    $paymentStatus = 'pending';
                    $orderStatus = 'pending';

                    mysqli_stmt_bind_param($orderStatement,
                        "isssssssddddsss",
                        $orderNumber,
                        $name,
                        $email,
                        $phone,
                        $address,
                        $city,
                        $state,
                        $pincode,
                        $subtotal,
                        $shippingCharge,
                        $orderDiscount,
                        $toalAmount,
                        $paymentMethod,
                        $paymentStatus,
                        $orderStatus
                    );

                    mysqli_stmt_execute($orderStatement);

                    // Get newly created order ID.
                    $orderId = mysqli_insert_id($conn);

                    mysqli_stmt_close($orderStatement);

                    // ----------------------------------
                    // 5. INSERT INTO ORDER_ITEMS TABLE
                    // ----------------------------------
                    $itemStatement = mysqli_prepare(
                        $conn,
                        "INSERT INTO order_items(
                            order_id,
                            product_id,
                            product_name,
                            unit_price,
                            quantity,
                            line_total
                        ) VALUES (?,?,?,?,?,?)"
                    );

                    foreach($orderItems as $item){
                        $itemProductID = $item['product_id'];
                        $itemName = $item['product_name'];
                        $itemPrice = $item['unit_price'];
                        $itemQuantity = $item['quantity'];
                        $itemTotal = $item['line_toal'];

                        mysqli_stmt_bind_param(
                            $itemStatement,
                            "iisdid",
                            $orderId,
                            $itemProductID,
                            $itemName,
                            $itemPrice,
                            $itemQuantity,
                            $itemTotal
                        );

                        mysqli_stmt_execute($itemStatement);
                    }

                    mysqli_stmt_close($itemStatement);

                    // ----------------------------------
                    // 6. UPDATE PRODUCT STOCK
                    // ----------------------------------

                    $stockStatement = mysqli_prepare(
                        $conn,
                        "UPDATE products
                        SET stock = stock - ?
                        WHERE id = ? AND status = 1 AND stock >= ?"
                    );
                    
                    foreach($orderItems as $item){
                        $itemQuantity = $item['quantity'];
                        $itemProductID = $item['product_id'];

                        mysqli_stmt_bind_param(
                            $stockStatement,
                            "iii",
                            $itemQuantity,
                            $itemProductID,
                            $itemQuantity
                        );

                        mysqli_stmt_execute($stockStatement);
                        // Ensure exactly one product was updated.
                        if (mysqli_stmt_affected_rows($stockStatement) !== 1) {
                            throw new DomainException("Stock could not be updated please try again.");
                        }
                    }
                    mysqli_stmt_close($stockStatement);

                    // ----------------------------------
                    // 7. COMMIT TRANSACTION
                    // ----------------------------------

                    mysqli_commit($conn);

                    // Clear cart only after successful commit.
                    unset($_SESSION['cart']);

                    // Store order number for confirmation page.
                    $_SESSION['last_order_number'] = $orderNumber;

                    // Redirect after successful order.
                    header("Location: order-success.php");
                    exit;
                }

            } catch (DomainException $e) {
                // Roll back if a business validation fails.
                mysqli_rollback($conn);

                $errors[] = $e->getMessage();
            }catch(Throwable $e){
                // Roll back any database operation failure.
                mysqli_rollback($conn);

                // Keep technical details in server logs.
                error_log("Order processing error: ".$e->getMessage());
                die("Order processing error: ".$e->getMessage());

                $errors[] = "We could not process your order. Please try again.";
            }
        }
    }
?>
<!doctype html>
<html lang="en" data-bs-theme="light">

<head>
    <title>Checkout - Online Store</title>
    <!-- Required meta tags -->
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />

    <!-- Bootstrap CSS v5.3.8 -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
        rel="stylesheet"
        integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB"
        crossorigin="anonymous" />
</head>

<body class="bg-light">
    <div class="container py-5">
        <h1 class="mb-2">Checkout</h1>
        <p class="text-muted mb-4">Complete your details to place your order.</p>
        <?php if(!empty($errors)): ?>
            <div class="alert alert-danger">
                <strong>Please correct the following errors:</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach($errors as $error): ?>
                        <li>
                            <?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <?php if($validationPassed): ?>
            <div class="alert alert-success">
                Customer information validated successfully!
                Your order has not been placed yet.
            </div>
        <?php endif; ?>
        <form action="checkout.php" method="post">
            <!-- CSRF Protection -->
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(cart_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="row g-4">
                <!-- LEFT: CUSTOMER INFORMATION -->
                <div class="col-lg-7">
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-white">
                            <h5 class="mb-0">1. Customer Information</h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3">
                                <label class="form-label">Full Name *</label>
                                <input type="text" class="form-control" name="customer_name" placeholder="Enter your full name" maxlength="150" autocomplete="name" required>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="customer_email" class="form-label">Email address *</label>
                                    <input type="email" class="form-control" id="customer_email" name="customer_email" placeholder="example@email.com" maxlength="150" autocomplete="email" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="customer_phone" class="form-label">Mobile Number *</label>
                                    <input type="tel" class="form-control" id="customer_phone" name="customer_phone" placeholder="Enter mobile number" maxlength="20" autocomplete="tel" required>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-white">
                            <h5 class="mb-0">2. Shipping Address</h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3">
                                <label for="shipping_address" class="form-label">House / Street Address *</label>
                                <textarea class="form-control" id="shipping_address" name="shipping_address" rows="3" placeholder="Enter hourse number, street, area..." autocomplete="street-address" required></textarea>
                            </div>
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="shipping_city">City *</label>
                                    <input type="text" class="form-control" id="shipping_city" name="shipping_city" placeholder="Enter City" maxlength="100" autocomplete="address-level2" required>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="shipping_state">State *</label>
                                    <input type="text" class="form-control" id="shipping_state" name="shipping_state" placeholder="Enter State" maxlength="100" autocomplete="address-level1" required>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="shipping_pincode">PIN Code *</label>
                                    <input type="text" class="form-control" id="shipping_pincode" name="shipping_pincode" placeholder="6-digit PIN code" maxlength="10" autocomplete="postal-code" required>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- PAYMENT METHOD -->
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-white">
                            <h5 class="mb-0">3. Payment Method</h5>
                        </div>
                        <div class="card-body">
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="payment_method" id="cod" value="cod" checked>
                                <label for="cod" class="form-check-label">
                                    <strong>Cash On Delivery (COD)</strong>
                                    <div class="text-muted small">
                                        Pay when your order is delivered.
                                    </div>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- RIGHT: ORDER SUMMARY -->
                <div class="col-lg-5">
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-white">
                            <h5 class="mb-0">4. Order Summary</h5>
                        </div>
                        <div class="card-body">
                            <?php foreach ($cartProducts as $item): ?>
                                <div class="d-flex justify-content-between mb-3">
                                    <div>
                                        <strong>
                                            <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>
                                        </strong>
                                    </div>
                                    <div class="text-muted small">
                                        Quantity: <?= (int)$item['quantity'] ?>
                                    </div>
                                    <div class="text-end">
                                        ₹<?= number_format($item['line_total'], 2) ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <hr>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Subtotal</span>
                                <strong>₹<?= number_format($subtotal, 2) ?></strong>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Shipping</span>
                                <strong>₹0.00</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <h5>Grand Total</h5>
                                <h5 class="text-success">
                                    ₹<?= number_format($subtotal, 2) ?>
                                </h5>
                            </div>
                            <button
                                type="submit"
                                class="btn btn-primary btn-lg w-100">
                                Continue to Place Order
                            </button>

                            <a
                                href="cart.php"
                                class="btn btn-outline-secondary w-100 mt-2">
                                Back to Cart
                            </a>
                        </div>
                    </div>
                </div>

            </div>
    </div>
    </form>
    </div>

    <script
        src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI"
        crossorigin="anonymous"></script>
</body>

</html>