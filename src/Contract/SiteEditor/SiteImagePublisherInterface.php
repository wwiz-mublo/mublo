<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

/**
 * AI 자산(비공개 자료함의 이미지)을 용도에 맞게 변환해 공개 저장소에 사본을 만든다 — 사이트 편집 도구용.
 *
 * 사본 경로는 변환 결과의 내용 해시로 정해져 같은 자산·용도는 같은 파일이다(미리보기를 여러 번 해도 늘지 않는다).
 * 다시 인코딩하므로 사진의 메타데이터(EXIF 위치 등)는 지워진다. 사본은 지우지 않는다(설정이 가리킬 수 있다).
 */
interface SiteImagePublisherInterface
{
    /** 로고 — 가로 1200px 이하, 투명도 유지, 2MB 이하. gif 는 움직임을 지키려고 그대로 복사 */
    public const PROFILE_LOGO = 'logo';
    /** 파비콘 — 가운데 정사각형 64×64 png */
    public const PROFILE_FAVICON = 'favicon';
    /** 앱 아이콘(홈 화면 추가) — 가운데 정사각형 192×192 png */
    public const PROFILE_APP_ICON = 'app_icon';
    /** 공유 이미지(og:image) — 가운데를 1.91:1 로 잘라 1200×630 jpg */
    public const PROFILE_OG_IMAGE = 'og_image';
    /** 본문 이미지(이미지 블록·배너) — 가로 1920px 이하, 비율 유지, 5MB 이하. gif 는 그대로 복사 */
    public const PROFILE_CONTENT = 'content';

    /** 사본이 놓이는 공개 경로 — 블록 이미지 정리가 이 아래 파일은 지우지 않는다. */
    public const PUBLIC_PATH_PATTERN = '#^/storage/D[0-9]+/site/ai/#';

    /**
     * @return array{url:string,width:int,height:int,warnings:list<string>} url 은 /storage/ 로 시작하는 사이트 경로
     * @throws SiteEditorOperationRejectedException 자산이 없거나(TARGET_NOT_FOUND) 이미지가 아니거나 너무 클 때(OPERATION_INVALID)
     */
    public function publish(int $domainId, int $assetId, string $profile): array;

    /**
     * 변경안 검증 단계용 — 사본을 만들지 않고 자산이 있고 이미지인지만 본다.
     *
     * @throws SiteEditorOperationRejectedException 자산이 없거나(TARGET_NOT_FOUND) 이미지가 아닐 때(OPERATION_INVALID)
     */
    public function assertPublishable(int $domainId, int $assetId): void;
}
