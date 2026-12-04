-- Shop Package - 쇼핑몰 이미지 한 장 최대 크기
--
-- 상품·분류 안내·기획전·구매후기 이미지가 코드에 5MB 로 고정돼 휴대폰 사진이 자주 걸렸다.
-- 게시판의 첨부 크기 제한처럼 쇼핑몰 설정에서 운영자가 정하게 하고, 기본값은 10MB 로 올린다.
-- 서버(php.ini)의 upload_max_filesize / post_max_size 가 더 작으면 그쪽이 먼저 막는다.

ALTER TABLE shop_config
    ADD COLUMN image_max_size_mb SMALLINT UNSIGNED NOT NULL DEFAULT 10 COMMENT '이미지 한 장 최대 크기 (MB)' AFTER review_require_approval;
