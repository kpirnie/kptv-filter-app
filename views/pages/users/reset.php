<?php

/**
 * Password reset confirmation
 *
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

defined('KPTV_PATH') || die('Direct Access is not allowed!');

header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

KPTV::pull_header();
?>
<h2 class="kptv-heading uk-heading-bullet">Reset Your Password</h2>
<?php if (isset($resetError)) : ?>
    <?php KPTV::show_message('danger', htmlspecialchars($resetError, ENT_QUOTES, 'UTF-8')); ?>
<?php endif; ?>
<p>Choose a new password. Resetting it signs out existing sessions.</p>
<p id="kptv-reset-invalid" hidden>This reset link is invalid. <a href="/users/forgot">Request a new link</a>.</p>
<form action="/users/reset" method="post" class="uk-form-stacked" id="kptv-password-reset" hidden>
    <?php echo \KPT\Token::field('csrf'); ?>
    <input type="hidden" name="reset_token" value="<?php echo htmlspecialchars($resetToken ?? '', ENT_QUOTES, 'UTF-8'); ?>">
    <div class="uk-margin">
        <label class="uk-form-label" for="frmNewPassword1">New password</label>
        <input class="uk-input" id="frmNewPassword1" name="frmNewPassword1" type="password" autocomplete="new-password" required>
    </div>
    <div class="uk-margin">
        <label class="uk-form-label" for="frmNewPassword2">Confirm new password</label>
        <input class="uk-input" id="frmNewPassword2" name="frmNewPassword2" type="password" autocomplete="new-password" required>
    </div>
    <button class="uk-button uk-button-primary uk-border-rounded" type="submit">Reset Your Password</button>
</form>
<noscript><p>Enable JavaScript to open your password reset link.</p></noscript>
<script>
    (() => {
        const form = document.getElementById('kptv-password-reset');
        const input = form.elements.namedItem('reset_token');
        const token = input.value || window.location.hash.slice(1);

        if (!/^[a-f0-9]{64}$/.test(token)) {
            document.getElementById('kptv-reset-invalid').hidden = false;
            return;
        }

        input.value = token;
        form.hidden = false;
        if (window.location.hash) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    })();
</script>
<?php
KPTV::pull_footer();
