<?php
// Ends the session (signs the user out) and goes back to the login page.
session_start();
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/audit.php';

// Record the sign-out while we still know who it is (logging must never stop the sign-out)
if (isset($_SESSION['user_id'])) {
    try {
        audit_log(getDb(), 'logout', 'user', $_SESSION['user_id']);
    } catch (Throwable $e) {
        error_log('Logout audit failed: ' . $e->getMessage());
    }
}

$_SESSION = [];
session_destroy();
header('Location: login.php');
exit;