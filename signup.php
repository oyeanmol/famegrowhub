<?php
require_once __DIR__ . '/includes/functions.php';

$formNotice = '';
$formNoticeType = 'danger';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['_csrf'] ?? '';
    $login = trim($_POST['RegistrationForm']['login'] ?? '');
    $email = trim($_POST['RegistrationForm']['email'] ?? '');
    $mobile = trim($_POST['RegistrationForm']['whatsapp'] ?? $_POST['RegistrationForm']['mobile'] ?? '');
    $mobileDigits = preg_replace('/\D+/', '', $mobile);
    $password = $_POST['RegistrationForm']['password'] ?? '';
    $passwordAgain = $_POST['RegistrationForm']['password_again'] ?? null;

    if (!verify_csrf_token($csrf)) {
        $formNotice = 'Invalid security token. Please refresh the page and try again.';
    } elseif (!verify_recaptcha_if_configured($_POST['g-recaptcha-response'] ?? null)) {
        $formNotice = 'Please complete the reCAPTCHA verification.';
    } elseif ($login === '' || $mobileDigits === '' || $password === '') {
        $formNotice = 'Please fill in Username, Mobile Number, and Password.';
    } elseif (strlen($mobileDigits) < 10 || strlen($mobileDigits) > 15) {
        $formNotice = 'Please enter a valid 10 to 15 digit mobile number.';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $formNotice = 'Please enter a valid email address.';
    } elseif (strpos($login, ' ') !== false) {
        $formNotice = 'Username must not contain spaces.';
    } elseif (strlen($password) < 6) {
        $formNotice = 'Password must be at least 6 characters.';
    } elseif ($passwordAgain !== null && $password !== $passwordAgain) {
        $formNotice = 'Passwords do not match.';
    } else {
        [$ok, $msg] = register_local_user($login, $email, $mobileDigits, $password);
        $formNoticeType = $ok ? 'success' : 'danger';
        $formNotice = $ok ? $msg . ' You can now sign in on the homepage.' : $msg;
    }
}

$pageTitle = 'Sign up - FameGrowHub';
$canonicalUrl = SITE_URL . '/signup';
$activeNav = 'signup';
$preloadHeroSign = false;
$includeSigninModule = false;

require __DIR__ . '/includes/header.php';
?>
<section id="block_53" class="fgh-auth-section">
    <div class="fgh-auth-stage">
        <div class="fgh-auth-orbit" aria-hidden="true"></div>
        <div class="fgh-auth-float fgh-auth-float--ig" aria-hidden="true"><img src="/assets/images/icons/instagram.svg" alt=""></div>
        <div class="fgh-auth-float fgh-auth-float--yt" aria-hidden="true"><img src="/assets/images/icons/youtube.svg" alt=""></div>
        <div class="fgh-auth-float fgh-auth-float--fb" aria-hidden="true"><img src="/assets/images/icons/facebook.svg" alt=""></div>
        <div class="fgh-auth-float fgh-auth-float--tg" aria-hidden="true"><img src="/assets/images/icons/telegram.svg" alt=""></div>

        <div class="fgh-auth-card fgh-auth-card--wide">
            <div class="fgh-auth-brand">
                <img src="/assets/images/famegrowhub-logo.jpg" alt="FameGrowHub Logo" class="fgh-auth-logo">
                <div class="fgh-auth-brand-name">FameGrow<span>Hub</span></div>
                <div class="fgh-auth-brand-sub">Premium SMM Panel</div>
            </div>

            <div class="fgh-auth-heading">
                <h1>Create <span>Account</span></h1>
                <p>Do not use spaces in your username</p>
            </div>

            <?php if (!empty($formNotice)): ?>
                <div class="alert alert-<?php echo e($formNoticeType); ?> mb-3" role="alert">
                    <?php echo e($formNotice); ?>
                </div>
            <?php endif; ?>

            <form action="" method="post">
                <div class="form-group mb-3">
                    <label for="login" class="control-label">Username</label>
                    <div class="fgh-auth-input-wrap">
                        <i class="far fa-user fgh-auth-input-icon" aria-hidden="true"></i>
                        <input type="text" class="form-control" id="login" value="" name="RegistrationForm[login]" placeholder="Username (no spaces)" autocomplete="username" required>
                    </div>
                </div>

                <div class="form-group mb-3">
                    <label for="whatsapp" class="control-label">Mobile Number</label>
                    <div class="fgh-auth-input-wrap">
                        <i class="fas fa-mobile-alt fgh-auth-input-icon" aria-hidden="true"></i>
                        <input type="tel" class="form-control" id="whatsapp" value="" name="RegistrationForm[whatsapp]" placeholder="Enter 10-digit mobile number" inputmode="tel" autocomplete="tel" required>
                    </div>
                </div>

                <div class="form-group mb-3">
                    <label for="password" class="control-label">Password</label>
                    <div class="fgh-auth-input-wrap">
                        <i class="far fa-lock fgh-auth-input-icon" aria-hidden="true"></i>
                        <input type="password" class="form-control" id="password" value="" name="RegistrationForm[password]" placeholder="Create a password (min 6 chars)" autocomplete="new-password" minlength="6" required>
                        <button type="button" class="fgh-auth-eye-btn" aria-label="Toggle password visibility" onclick="var p=document.getElementById('password'); var i=this.querySelector('i'); if(p.type==='password'){p.type='text';i.className='far fa-eye-slash';}else{p.type='password';i.className='far fa-eye';}">
                            <i class="far fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <?php if (defined('RECAPTCHA_SITE_KEY') && RECAPTCHA_SITE_KEY !== ''): ?>
                    <div class="form-group mb-3">
                        <div class="g-recaptcha" data-sitekey="<?php echo e(RECAPTCHA_SITE_KEY); ?>"></div>
                    </div>
                <?php endif; ?>

                <input type="hidden" name="_csrf" value="<?php echo e(get_csrf_token()); ?>">
                <button type="submit" class="btn btn-big-primary fgh-auth-submit mt-2">
                    <i class="fas fa-user-plus" aria-hidden="true"></i> Sign Up
                </button>

                <div class="fgh-auth-footer-link">
                    Already have an account? <a href="/">Sign In</a>
                </div>
            </form>
        </div>
    </div>

    <div class="fgh-auth-trust-strip">
        <div class="fgh-trust-item"><i class="fas fa-bolt" aria-hidden="true"></i><span>Instant Delivery</span></div>
        <div class="fgh-trust-item"><i class="fas fa-headset" aria-hidden="true"></i><span>24/7 Support</span></div>
        <div class="fgh-trust-item"><i class="fas fa-shield-alt" aria-hidden="true"></i><span>Secure &amp; Reliable</span></div>
        <div class="fgh-trust-item"><i class="fas fa-tag" aria-hidden="true"></i><span>Best Prices</span></div>
    </div>
</section>
<?php
require __DIR__ . '/includes/footer.php';
