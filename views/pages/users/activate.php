<?php

/**
 * Account activation confirmation
 *
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

$token = $_GET['v'] ?? '';
$email = $_GET['e'] ?? '';
$valid = is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token)
    && is_string($email) && \KPT\Validate::email($email);

KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet">Activate Your Account</h2>
<p id="kptv-activation-invalid" hidden>This activation link is invalid. <a href="/users/register">Request a new link</a>.</p>
<form action="/validate" method="post" id="kptv-account-activation"<?php echo $valid ? '' : ' hidden'; ?>>
    <?php echo \KPT\Token::field('csrf'); ?>
    <input type="hidden" name="v" value="<?php echo $valid ? htmlspecialchars($token, ENT_QUOTES, 'UTF-8') : ''; ?>">
    <input type="hidden" name="e" value="<?php echo $valid ? htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : ''; ?>">
    <button class="uk-button uk-button-primary uk-border-rounded" type="submit">Activate Your Account</button>
</form>
<?php if (!$valid) : ?>
    <noscript><p>Enable JavaScript to open your activation link.</p></noscript>
<?php endif; ?>
<script>
    (() => {
        const form = document.getElementById('kptv-account-activation');
        const tokenField = form.elements.namedItem('v');
        const emailField = form.elements.namedItem('e');
        const params = new URLSearchParams(window.location.hash.slice(1));
        const token = tokenField.value || params.get('v') || '';
        const email = emailField.value || params.get('e') || '';

        if (!/^[a-f0-9]{64}$/.test(token) || !email) {
            document.getElementById('kptv-activation-invalid').hidden = false;
            return;
        }

        tokenField.value = token;
        emailField.value = email;
        form.hidden = false;
        if (window.location.hash) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    })();
</script>
<?php KPTV::pull_footer(); ?>
