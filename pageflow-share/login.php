<?php
// login.php - PageFlow User Login
require_once __DIR__ . '/app/bootstrap.php';

use PageFlow\Http\Redirect;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;
use PageFlow\Validation\ErrorBag;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, 'account.login')) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        exit;
    }

    $identityInput = $_POST['username'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $identity = is_string($identityInput) ? trim($identityInput) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    $identityIsBounded = strlen($identity) <= 254 && !str_contains($identity, "\0");
    $errors = new ErrorBag();

    if (!$identityIsBounded
        || $identity === ''
        || $password === ''
        || !pageflow_auth()->attempt($identity, $password)
    ) {
        $errors->add('credentials', 'Invalid username/email or password.');
        Flash::putForm($errors, ['username' => $identityIsBounded ? $identity : '']);
        Redirect::afterPost('login.php');
    }

    Flash::add('success', 'You are now signed in.');
    Redirect::afterPost('index.php');
}

$loginForm = Flash::pullForm();
$loginMessages = Flash::pull();
$loginErrors = $loginForm['errors'];
$loginInput = $loginForm['input'];
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in</title></head>
<body>
<div class="pf-auth-layout">
    <section class="pf-auth-intro" aria-labelledby="auth-intro-title">
        <div>
            <p class="pf-eyebrow" style="color:#dfe1ff!important;">Welcome back</p>
            <h1 id="auth-intro-title">Return to your reading flow.</h1>
            <p>Sign in to manage your loans, receipts, branch activity, messages, and personal library history.</p>
        </div>
        <ul class="pf-auth-benefits">
            <li>Keep borrowing and purchase history together</li>
            <li>Review statements and branch activity</li>
            <li>Stay connected with library news and messages</li>
        </ul>
    </section>
    <section class="pf-auth-card card" aria-labelledby="login-title">
        <p class="pf-eyebrow">Your account</p>
        <h2 id="login-title">Sign in to PageFlow</h2>
        <p>Use your username or email address.</p>
        <?php foreach ($loginErrors->all() as $messages): ?>
            <?php foreach ($messages as $message): ?><div class="error" role="alert"><?= e($message) ?></div><?php endforeach; ?>
        <?php endforeach; ?>
        <?php foreach ($loginMessages as $message): ?>
            <div class="<?= $message['type'] === 'error' ? 'error' : 'notice' ?>" role="status"><?= e($message['message']) ?></div>
        <?php endforeach; ?>
        <form method="post">
            <?= Csrf::field('account.login') ?>
            <div class="pf-field">
                <label for="login-identity">Username or email</label>
                <input id="login-identity" type="text" name="username" value="<?= e_attr(is_string($loginInput['username'] ?? null) ? $loginInput['username'] : '') ?>" required autocomplete="username">
            </div>
            <div class="pf-field">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;"><label for="login-password">Password</label><a href="forgot_password.php" style="font-size:.82rem;">Forgot password?</a></div>
                <input id="login-password" type="password" name="password" required autocomplete="current-password">
            </div>
            <button type="submit" style="width:100%;">Sign in</button>
        </form>
        <div class="pf-form-footer"><span>New to PageFlow?</span><a href="register.php">Create an account</a></div>
    </section>
</div>
</body>
</html>
