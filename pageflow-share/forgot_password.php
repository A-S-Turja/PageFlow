<?php

declare(strict_types=1);

http_response_code(503);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Account recovery</title></head>
<body>
<div class="pf-auth-layout">
    <section class="pf-auth-intro" aria-labelledby="recovery-intro-title">
        <div><p class="pf-eyebrow" style="color:#dfe1ff!important;">Account safety</p><h1 id="recovery-intro-title">Recovery should never put your account at risk.</h1><p>PageFlow keeps public recovery paused until a verified delivery channel is configured.</p></div>
        <ul class="pf-auth-benefits"><li>No account information is disclosed</li><li>No password has been changed</li><li>Existing sign-in remains available</li></ul>
    </section>
    <section class="pf-auth-card card" aria-labelledby="recovery-title">
        <span class="badge">Temporarily unavailable</span>
        <h2 id="recovery-title">Password recovery is paused</h2>
        <p>The secure token service is ready, but a real email or other private delivery method still needs to be connected before public recovery can be enabled.</p>
        <div class="notice" role="status">Contact a library administrator when you need help regaining access.</div>
        <div class="pf-hero-actions"><a class="pf-button pf-button-primary" href="login.php">Return to sign in</a><a class="pf-button pf-button-ghost" href="contact.php">Contact the library</a></div>
    </section>
</div>
</body>
</html>
