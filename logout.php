<?php
   require_once __DIR__.'/includes/cart-functions.php';
   // Only allow logout through POST.
   if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: index.php");
        exit;
   }

   // Verify CSRF token.
   if (!cart_verify_csrf()) {
        http_response_code(403);
        exit("Invalid logout request.");
   }

   // Remove customer authentication data.
   unset(
        $_SESSION['user_id'],
        $_SESSION['user_name'],
        $_SESSION['user_email']
   );

   // Regenerate session ID.
    session_regenerate_id(true);

    // Redirect to login page.
    header("Location: login.php");
    exit;
?>