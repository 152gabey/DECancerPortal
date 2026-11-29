<?php
// Sends a patient's photo to the browser, but only to a signed-in user.
// The photos are kept in the "uploads" folder OUTSIDE the website folder, so nobody can open one by typing its address.
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/db.php';

$id = (int) ($_GET['id'] ?? 0);
$stmt = getDb()->prepare('SELECT Photo FROM Patients WHERE Patient_ID = ?');
$stmt->execute([$id]);
$file = (string) $stmt->fetchColumn();

// Only accept the exact file names this site creates (32 random characters + extension)
if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $file, $m)) {
    http_response_code(404);
    exit;
}
$path = __DIR__ . '/../uploads/patient_photos/' . $file;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}

$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . $types[$m[1]]);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($path);
