<?php
// register.php - PageFlow User Registration
use PageFlow\Http\Redirect;
use PageFlow\Account\AccountProvisioningRejected;
use PageFlow\Account\AccountProvisioningService;
use PageFlow\Security\Csrf;
use PageFlow\Support\Flash;
use PageFlow\Validation\ErrorBag;

require_once __DIR__ . '/app/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['_token'] ?? null;
    if (!is_string($token) || !Csrf::validate($token, 'account.register')) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Forbidden';
        exit;
    }
    Csrf::rotate();

    $errors = new ErrorBag();
    $upload_attempted = false;
    $upload_error_indicates_attempt = static function ($error) use (&$upload_error_indicates_attempt): bool {
        if (is_array($error)) {
            foreach ($error as $nested_error) {
                if ($upload_error_indicates_attempt($nested_error)) {
                    return true;
                }
            }
            return false;
        }
        return (int)$error !== UPLOAD_ERR_NO_FILE;
    };
    foreach ($_FILES as $upload) {
        if (!is_array($upload) || !array_key_exists('error', $upload) || $upload_error_indicates_attempt($upload['error'])) {
            $upload_attempted = true;
            break;
        }
    }

    $stringInput = static function (mixed $value, bool $trim = true): string {
        if (!is_string($value)) {
            return '';
        }
        return $trim ? trim($value) : $value;
    };
    $name = $stringInput($_POST['name'] ?? '');
    $username = $stringInput($_POST['username'] ?? '');
    $email = strtolower($stringInput($_POST['email'] ?? ''));
    $phone = $stringInput($_POST['phone'] ?? '');
    $address = $stringInput($_POST['address'] ?? '');
    $password = $stringInput($_POST['password'] ?? '', false);
    $confirm = $stringInput($_POST['confirm'] ?? '', false);

    // Media changes are contained until the safe media service is available.
    if ($upload_attempted || array_key_exists('photo', $_POST) || array_key_exists('photo_url', $_POST)) {
        $errors->add('photo', 'Profile image uploads are temporarily unavailable.');
    }

    if (!$errors->any()) {
        try {
            $service = new AccountProvisioningService($db);
            $service->registerPublicUser([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
                'password' => $password,
                'confirm' => $confirm,
            ]);
            Flash::add('success', 'Registration successful. You can now sign in.');
            Redirect::afterPost('login.php');
        } catch (AccountProvisioningRejected $exception) {
            $errors->add('form', $exception->getMessage());
        } catch (Throwable $e) {
            pageflow_log_runtime_error(
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
                $e->getTraceAsString()
            );
            $errors->add('form', 'Registration is temporarily unavailable. Please try again later.');
        }
    }

    $boundedOldInput = static function (string $value, int $maximumBytes): string {
        return strlen($value) <= $maximumBytes && !str_contains($value, "\0")
            ? $value
            : '';
    };
    Flash::putForm($errors, [
        'name' => $boundedOldInput($name, 120),
        'username' => $boundedOldInput($username, 64),
        'email' => $boundedOldInput($email, 254),
        'phone' => $boundedOldInput($phone, 50),
        'address' => $boundedOldInput($address, 500),
    ], ['confirm']);
    Redirect::afterPost('register.php');
}

$registerForm = Flash::pullForm();
$registerMessages = Flash::pull();
$registerErrors = $registerForm['errors'];
$registerInput = $registerForm['input'];
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Create account</title></head>
<body>
<div class="pf-auth-layout">
    <section class="pf-auth-intro" aria-labelledby="register-intro-title">
        <div>
            <p class="pf-eyebrow" style="color:#dfe1ff!important;">A better library account</p>
            <h1 id="register-intro-title">Make room for your next chapter.</h1>
            <p>Create one reader account for borrowing, statements, messages, news activity, and branch visits.</p>
        </div>
        <ul class="pf-auth-benefits">
            <li>Public registration always creates a reader account</li>
            <li>Your password is stored using secure password hashing</li>
            <li>Profile photos can be added when secure media is enabled</li>
        </ul>
    </section>
    <section class="pf-auth-card card" aria-labelledby="register-title">
        <p class="pf-eyebrow">Join PageFlow</p>
        <h2 id="register-title">Create your account</h2>
        <p>Fields marked required are needed to open your library account.</p>
        <?php foreach ($registerErrors->all() as $messages): ?>
            <?php foreach ($messages as $message): ?><div class="error" role="alert"><?= e($message) ?></div><?php endforeach; ?>
        <?php endforeach; ?>
        <?php foreach ($registerMessages as $message): ?>
            <div class="<?= $message['type'] === 'error' ? 'error' : 'notice' ?>" role="status"><?= e($message['message']) ?></div>
        <?php endforeach; ?>
        <div class="notice">Profile image upload is currently paused. PageFlow will assign a simple default avatar.</div>
        <form method="post" id="regForm">
            <?= Csrf::field('account.register') ?>
            <div class="pf-field-row">
                <div class="pf-field"><label for="reg-name">Full name</label><input id="reg-name" type="text" name="name" maxlength="120" value="<?= e_attr(is_string($registerInput['name'] ?? null) ? $registerInput['name'] : '') ?>" required autocomplete="name"></div>
                <div class="pf-field"><label for="reg-username">Username</label><input id="reg-username" type="text" name="username" minlength="3" maxlength="64" value="<?= e_attr(is_string($registerInput['username'] ?? null) ? $registerInput['username'] : '') ?>" required autocomplete="username"></div>
            </div>
            <div class="pf-field"><label for="reg-email">Email address</label><input id="reg-email" type="email" name="email" maxlength="254" value="<?= e_attr(is_string($registerInput['email'] ?? null) ? $registerInput['email'] : '') ?>" required autocomplete="email"></div>
            <div class="pf-field-row">
                <div class="pf-field"><label for="reg-phone">Phone <span class="muted">(optional)</span></label><input id="reg-phone" type="text" name="phone" maxlength="50" value="<?= e_attr(is_string($registerInput['phone'] ?? null) ? $registerInput['phone'] : '') ?>" autocomplete="tel"></div>
                <div class="pf-field"><label for="reg-address">Address <span class="muted">(optional)</span></label><input id="reg-address" type="text" name="address" maxlength="500" value="<?= e_attr(is_string($registerInput['address'] ?? null) ? $registerInput['address'] : '') ?>" autocomplete="street-address"></div>
            </div>
            <div class="pf-field-row">
                <div class="pf-field"><label for="reg-password">Password</label><input id="reg-password" type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password"><small class="hint">Use 12–72 characters.</small></div>
                <div class="pf-field"><label for="reg-confirm">Confirm password</label><input id="reg-confirm" type="password" name="confirm" minlength="12" maxlength="72" required autocomplete="new-password"></div>
            </div>
            <button type="submit" style="width:100%;">Create reader account</button>
        </form>
        <div class="pf-form-footer"><span>Already registered?</span><a href="login.php">Sign in</a></div>
    </section>
</div>
</body>
</html>
