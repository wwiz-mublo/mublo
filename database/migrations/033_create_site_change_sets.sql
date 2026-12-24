-- 사이트 편집 엔진의 변경 묶음(change set) 저장소.
-- 사이트 상태 자체는 기존 블록·메뉴·설정 테이블이 가진다. 이 테이블들은 변경안, 적용 전 상태(되돌리기용),
-- 미리보기 최종 상태만 보관한다. change_set_id 는 site_revisions.correlation_id 와 같은 값이다.

CREATE TABLE IF NOT EXISTS `site_change_sets` (
    `change_set_id` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `domain_id` BIGINT UNSIGNED NOT NULL,
    `status` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `plan_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `plan_json` LONGTEXT NOT NULL,
    `summary` VARCHAR(500) NOT NULL DEFAULT '',
    `source` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_member_id` BIGINT UNSIGNED NULL,
    `guard_json` LONGTEXT NULL,
    `result_json` LONGTEXT NULL,
    `applied_site_revision` BIGINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `previewed_at` DATETIME NULL,
    `applied_at` DATETIME NULL,
    `restored_at` DATETIME NULL,
    PRIMARY KEY (`change_set_id`),
    INDEX `idx_site_change_set_plan` (`domain_id`, `plan_hash`, `status`),
    INDEX `idx_site_change_set_status` (`domain_id`, `status`, `created_at`),
    CONSTRAINT `fk_site_change_set_domain`
        FOREIGN KEY (`domain_id`) REFERENCES `domain_configs`(`domain_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='사이트 편집 변경 묶음';

CREATE TABLE IF NOT EXISTS `site_change_set_resources` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `change_set_id` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `domain_id` BIGINT UNSIGNED NOT NULL,
    `seq` INT UNSIGNED NOT NULL,
    `resource_id` VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resource_type` VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `restore_phase` SMALLINT NOT NULL DEFAULT 0,
    `change_json` LONGTEXT NOT NULL,
    `after_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    UNIQUE KEY `uk_site_change_set_resource` (`change_set_id`, `resource_id`),
    INDEX `idx_site_change_set_resource_domain` (`domain_id`, `resource_id`),
    CONSTRAINT `fk_site_change_set_resource_set`
        FOREIGN KEY (`change_set_id`) REFERENCES `site_change_sets`(`change_set_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_site_change_set_resource_domain`
        FOREIGN KEY (`domain_id`) REFERENCES `domain_configs`(`domain_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='변경 묶음이 바꾼 자원별 적용 전 상태(되돌리기용)';

CREATE TABLE IF NOT EXISTS `site_edit_previews` (
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `change_set_id` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `domain_id` BIGINT UNSIGNED NOT NULL,
    `state_json` LONGTEXT NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`token_hash`),
    INDEX `idx_site_edit_preview_expires` (`expires_at`),
    INDEX `idx_site_edit_preview_change_set` (`change_set_id`),
    CONSTRAINT `fk_site_edit_preview_set`
        FOREIGN KEY (`change_set_id`) REFERENCES `site_change_sets`(`change_set_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_site_edit_preview_domain`
        FOREIGN KEY (`domain_id`) REFERENCES `domain_configs`(`domain_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='변경 묶음 미리보기의 최종 상태(짧은 수명 토큰)';
