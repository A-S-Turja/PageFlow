<?php
// Compatibility endpoint retained while administrator provisioning is quarantined.
http_response_code(410);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrator Registration Unavailable - PageFlow</title>
    <link rel="stylesheet" href="assets/style.css">
    <style>
        body { background:#f8f8fa; font-family:sans-serif; }
        .notice-box { max-width:480px; margin:40px auto; background:#fff; border-radius:16px; box-shadow:0 2px 8px #0001; padding:32px; text-align:center; }
        .notice-box a { color:#ff3366; font-weight:600; }
    </style>
</head>
<body>
    <main class="notice-box">
        <h1>Administrator registration unavailable</h1>
        <p>Public administrator registration has been disabled for security maintenance.</p>
        <p>Public registration creates standard user accounts only.</p>
        <a href="register.php">Return to registration</a>
    </main>
</body>
</html>
