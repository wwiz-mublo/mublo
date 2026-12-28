-- 이 사이트에 등록한 외부 앱
CREATE TABLE IF NOT EXISTS `plugin_app_connect_clients` (
    `id`                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `domain_id`         BIGINT UNSIGNED NOT NULL,
    `client_id`         VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '앱이 X-Mublo-Client 로 보내는 값',
    `name`              VARCHAR(100) NOT NULL COMMENT '관리자가 구분하려고 적은 이름',
    `scopes`            TEXT         NOT NULL COMMENT 'JSON 배열: 허용한 권한 범위(site_editor.read 등)',
    `secret_ciphertext` TEXT         NOT NULL COMMENT '서명 검증에 원문이 필요해 암호화 저장',
    `created_by`        BIGINT UNSIGNED NULL,
    `created_at`        DATETIME     NOT NULL,
    `last_used_at`      DATETIME     NULL,
    `revoked_at`        DATETIME     NULL,

    UNIQUE KEY `uk_plugin_app_connect_client` (`domain_id`, `client_id`),
    CONSTRAINT `fk_plugin_app_connect_clients_domain`
        FOREIGN KEY (`domain_id`) REFERENCES `domain_configs`(`domain_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 한 번 쓴 요청 번호(nonce). 서명 시각이 유효한 동안만 보관한다
CREATE TABLE IF NOT EXISTS `plugin_app_connect_nonces` (
    `domain_id`  BIGINT UNSIGNED NOT NULL,
    `client_id`  VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `nonce`      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `expires_at` BIGINT UNSIGNED NOT NULL COMMENT 'Unix 시각(초)',

    PRIMARY KEY (`domain_id`, `client_id`, `nonce`),
    KEY `idx_plugin_app_connect_nonce_expiry` (`expires_at`),
    CONSTRAINT `fk_plugin_app_connect_nonces_domain`
        FOREIGN KEY (`domain_id`) REFERENCES `domain_configs`(`domain_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
