CREATE TABLE `kptv_request_rate_windows` (
    `scope` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `client_hash` BINARY(32) NOT NULL,
    `request_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `window_end` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`scope`, `client_hash`),
    INDEX `idx_rate_window_end` (`window_end`)
) ENGINE=InnoDB;

DELIMITER ;;
CREATE PROCEDURE `CountRequestInRateWindow` (
    IN `p_scope` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin,
    IN `p_client_hash` CHAR(64) CHARACTER SET ascii,
    IN `p_limit` INT UNSIGNED,
    IN `p_window_seconds` INT UNSIGNED
)
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE `v_now` BIGINT UNSIGNED;
    DECLARE `v_window_end` BIGINT UNSIGNED;
    DECLARE `v_count` INT UNSIGNED;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    DELETE FROM `kptv_request_rate_windows`
    WHERE `window_end` < UNIX_TIMESTAMP() - 3600
    ORDER BY `window_end`
    LIMIT 32;

    START TRANSACTION;

    INSERT INTO `kptv_request_rate_windows` (`scope`, `client_hash`)
    VALUES (`p_scope`, UNHEX(`p_client_hash`))
    ON DUPLICATE KEY UPDATE `client_hash` = VALUES(`client_hash`);

    SELECT `request_count`, `window_end` INTO `v_count`, `v_window_end`
    FROM `kptv_request_rate_windows`
    WHERE `scope` = `p_scope` AND `client_hash` = UNHEX(`p_client_hash`)
    FOR UPDATE;

    SET `v_now` = UNIX_TIMESTAMP();
    IF `v_window_end` <= `v_now` THEN
        SET `v_count` = 1, `v_window_end` = `v_now` + `p_window_seconds`;
    ELSEIF `v_count` <= `p_limit` THEN
        SET `v_count` = `v_count` + 1;
    END IF;

    UPDATE `kptv_request_rate_windows`
    SET `request_count` = `v_count`, `window_end` = `v_window_end`
    WHERE `scope` = `p_scope` AND `client_hash` = UNHEX(`p_client_hash`);

    COMMIT;

    SELECT `v_count` <= `p_limit` AS `allowed`, `v_window_end` - `v_now` AS `retry_after`;
END
;;
DELIMITER ;
