UPDATE `kptv_users`
SET `login_attempts` = 0
WHERE `login_attempts` IS NULL OR `login_attempts` < 0;

ALTER TABLE `kptv_users`
    MODIFY `login_attempts` INT UNSIGNED NOT NULL DEFAULT 0;
