/* =====================================================================
 * 블록 에디터 — AI 사이트 편집 패널
 *
 * 요청 → 변경안·미리보기(스테이지에 미리보기 토큰) → 적용 / 취소, 최근 묶음 되돌리기.
 * 서버: /admin/block-editor/site-edit/* (SiteEditController). 사이트 AI 설정이 있을 때만
 * 뷰가 이 스크립트를 싣는다. blockeditor.js 뒤에 동기 로드한다(window.MubloBlockEditor).
 *
 * AI 요청은 운영자 토큰을 쓰므로 자동 재시도하지 않는다 — MubloRequest.requestJson 대신
 * fetch 를 직접 쓰고 CSRF 토큰만 빌려 온다.
 * ===================================================================== */
(function () {
    'use strict';

    const editor = window.MubloBlockEditor;
    const panel = document.getElementById('bkeSiteAi');
    const toggle = document.getElementById('bkeSiteAiBtn');
    if (!editor || !panel || !toggle) return;

    const PREVIEW_QUERY = '_mublo_site_preview';
    const els = {
        close: document.getElementById('bkeSiteAiClose'),
        where: document.getElementById('bkeSiteAiWhere'),
        target: document.getElementById('bkeSiteAiTarget'),
        prompt: document.getElementById('bkeSiteAiPrompt'),
        run: document.getElementById('bkeSiteAiRun'),
        status: document.getElementById('bkeSiteAiStatus'),
        result: document.getElementById('bkeSiteAiResult'),
        historyWrap: document.getElementById('bkeSiteAiHistoryWrap'),
        history: document.getElementById('bkeSiteAiHistory'),
        banner: document.getElementById('bkeSiteAiBanner'),
        images: document.getElementById('bkeSiteAiImages'),
        gallery: document.getElementById('bkeSiteAiGallery'),
        upload: document.getElementById('bkeSiteAiUpload'),
        picked: document.getElementById('bkeSiteAiPicked'),
    };
    const MAX_PICKED = 5;
    const TOOL_LABELS = {
        'block.add': '블록 추가', 'block.update': '블록 수정', 'block.move': '블록 이동', 'block.toggle': '블록 표시',
        'block.remove': '블록 삭제', 'block.duplicate': '블록 복제', 'page.add': '페이지 추가', 'page.update': '페이지 수정', 'menu.add': '메뉴 추가', 'menu.update': '메뉴 수정',
        'menu.move': '메뉴 이동', 'menu.remove': '메뉴 빼기', 'menu_list.update': '푸터·유틸리티 메뉴', 'site.update': '사이트 설정', 'company.update': '회사 정보', 'seo.update': '검색·SNS 정보', 'site.images': '로고·아이콘 이미지', 'theme.apply': '스킨',
        'board_group.add': '게시판 그룹 추가', 'board.add': '게시판 추가', 'board.update': '게시판 수정',
        'faq_category.add': 'FAQ 분류 추가', 'faq_category.update': 'FAQ 분류 수정', 'faq.add': 'FAQ 추가', 'faq.update': 'FAQ 수정',
        'popup.add': '팝업 추가', 'popup.update': '팝업 수정', 'banner.add': '배너 추가', 'banner.update': '배너 수정',
        'frame.update': '헤더·푸터 바꾸기', 'frame.revert': '헤더·푸터 스킨으로',
    };
    const FRAME_LABELS = { header: '헤더', footer: '푸터' };
    const PLACEHOLDERS = {
        '': els.prompt.placeholder,
        header: '예: 헤더 배경을 남색으로 바꾸고 로고 옆에 "무료 배송" 문구를 넣어줘',
        footer: '예: 푸터를 두 단으로 나눠 왼쪽엔 회사 정보, 오른쪽엔 고객센터 전화번호를 크게 보여줘',
    };
    const STATUS_LABELS = { validated: '검증됨', previewed: '미리보기', applied: '적용됨', restored: '되돌림', archived: '보관' };

    let pending = null;   // 미리보는 중인 묶음 {change_set_id, ...}
    let busy = false;
    let images = null;    // 자료함의 이미지(블록 에디터 AI 참고 자료와 같은 목록), 처음 펼칠 때 불러온다
    let picked = [];      // 이번 요청에 고른 이미지 id(고른 순서)

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    async function call(method, url, body = null, timeoutMs = 30000) {
        const headers = { 'X-Requested-With': 'XMLHttpRequest' };
        const options = { method, headers, signal: AbortSignal.timeout(timeoutMs) };
        if (method !== 'GET') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = await MubloRequest.getCsrfToken();
            options.body = JSON.stringify(body ?? {});
        }
        let response;
        try {
            response = await fetch(url, options);
        } catch (error) {
            throw new Error(error?.name === 'TimeoutError' ? '응답이 너무 오래 걸립니다. 잠시 뒤 다시 시도해 주세요.' : '서버에 연결하지 못했습니다.');
        }
        let json = null;
        try { json = await response.json(); } catch (e) { /* JSON 이 아닌 오류 페이지 */ }
        if (!json || json.success !== true) {
            throw new Error(json?.message || ('요청을 처리하지 못했습니다. (' + response.status + ')'));
        }
        return json.data || {};
    }

    function setStatus(text, kind = '') {
        els.status.textContent = text;
        els.status.className = 'bke-siteai__status' + (kind ? ' is-' + kind : '');
    }

    function setBusy(on, label) {
        busy = on;
        els.run.disabled = on;
        els.prompt.disabled = on;
        els.target.disabled = on;
        els.run.innerHTML = on
            ? '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ' + esc(label)
            : '<i class="bi bi-send"></i> 변경안 만들기';
        els.result.querySelectorAll('button').forEach(b => { b.disabled = on; });
    }

    function updateWhere() {
        const frame = els.target.value;
        els.prompt.placeholder = PLACEHOLDERS[frame] ?? PLACEHOLDERS[''];
        if (frame) {
            els.where.innerHTML = '모든 화면에 공통으로 보이는 <strong>사이트 ' + esc(FRAME_LABELS[frame]) + '</strong>를 고칩니다. 메뉴 항목은 블록 에디터 메뉴에서, 로고·사이트 이름·회사 정보는 함께 고칠 수 있습니다. 스크립트는 다루지 않습니다.';
            return;
        }
        const ctx = editor.context();
        els.where.innerHTML = ctx
            ? '지금 보고 있는 화면: <strong>' + esc(ctx.label) + '</strong> — 새 블록은 이 화면에 넣습니다. 새 페이지·메뉴·게시판·사이트 이름·회사 정보·검색 노출 정보·로고와 아이콘·스킨과 켜 둔 FAQ·팝업·배너도 고칠 수 있습니다.'
            : '왼쪽에서 화면을 고르면 그 화면을 기준으로 고칩니다.';
    }

    function open() {
        panel.style.display = '';
        toggle.classList.add('active');
        updateWhere();
        els.prompt.focus();
        loadHistory();
    }

    function close() {
        panel.style.display = 'none';
        toggle.classList.remove('active');
    }

    /* ---------------- 이미지 고르기 ---------------- */
    // 자료함은 HTML 블록 AI 와 같은 주소(/admin/block-editor/ai-assets*)를 쓴다. AI 에는 id·이름·크기만 간다.

    async function loadImages() {
        try {
            const data = await call('GET', '/admin/block-editor/ai-assets');
            images = (data.assets || []).filter(a => a.kind === 'image');
            picked = picked.filter(id => images.some(a => a.id === id));
        } catch (error) {
            images = null;
            els.gallery.innerHTML = '<span class="text-danger small">' + esc(error.message) + '</span>';
            return;
        }
        renderImages();
    }

    function sizeOf(asset) {
        const m = asset.metadata || {};
        return m.width && m.height ? m.width + '×' + m.height : '';
    }

    function renderImages() {
        if (images) {
            els.gallery.innerHTML = images.length
                ? images.map(a =>
                    '<button type="button" class="bke-siteai__thumb' + (picked.includes(a.id) ? ' is-picked' : '') + '" data-pick="' + esc(a.id) + '"'
                    + ' title="' + esc((a.title || a.name) + ' ' + sizeOf(a)) + '" aria-pressed="' + (picked.includes(a.id) ? 'true' : 'false') + '">'
                    + '<img src="' + esc(a.preview_url) + '" alt="' + esc(a.title || a.name) + '" loading="lazy"></button>'
                ).join('')
                : '<span class="text-muted small">올린 이미지가 없습니다.</span>';
        }
        els.picked.innerHTML = picked.map(id => {
            const a = (images || []).find(x => x.id === id);
            return a
                ? '<span class="bke-siteai__chip"><img src="' + esc(a.preview_url) + '" alt=""><span>' + esc(a.title || a.name) + ' ' + esc(sizeOf(a)) + '</span>'
                    + '<button type="button" data-unpick="' + esc(id) + '" title="빼기" aria-label="빼기">&times;</button></span>'
                : '';
        }).join('');
    }

    function togglePick(id) {
        if (picked.includes(id)) {
            picked = picked.filter(x => x !== id);
        } else if (picked.length >= MAX_PICKED) {
            setStatus('이미지는 한 번에 ' + MAX_PICKED + '개까지 고를 수 있습니다.', 'error');
            return;
        } else {
            picked.push(id);
        }
        renderImages();
    }

    async function uploadImages(files) {
        if (!files.length) return;
        const fd = new FormData();
        fd.append('_token', await MubloRequest.getCsrfToken());
        files.forEach(file => fd.append('files[]', file));
        setStatus('이미지를 올리는 중…');
        try {
            const response = await fetch('/admin/block-editor/ai-assets-upload', {
                method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: AbortSignal.timeout(120000),
            });
            let json = null;
            try { json = await response.json(); } catch (e) { /* JSON 이 아닌 오류 페이지 */ }
            if (!json || json.success !== true) throw new Error(json?.message || ('이미지를 올리지 못했습니다. (' + response.status + ')'));
            await loadImages();
            (json.data || []).forEach(a => {
                if (a.kind === 'image' && !picked.includes(a.id) && picked.length < MAX_PICKED) picked.push(a.id);
            });
            renderImages();
            setStatus(json.message || '이미지를 올렸습니다.', 'ok');
        } catch (error) {
            setStatus(error?.name === 'TimeoutError' ? '올리기가 너무 오래 걸립니다.' : error.message, 'error');
        }
    }

    /* ---------------- 미리보기 ---------------- */

    function startPreview(token) {
        editor.lockOverlay(true);
        els.banner.style.display = '';
        editor.loadStage(PREVIEW_QUERY + '=' + encodeURIComponent(token));
    }

    function endPreview() {
        editor.lockOverlay(false);
        els.banner.style.display = 'none';
        editor.loadStage(PREVIEW_QUERY + '=off');
    }

    function renderResult(data) {
        const ops = data.operations || [];
        const warnings = data.warnings || [];
        let html = '';
        if (data.reply) html += '<p class="bke-siteai__reply">' + esc(data.reply) + '</p>';
        if (ops.length) {
            html += '<ol class="bke-siteai__ops">' + ops.map(op =>
                '<li><span class="bke-siteai__tool">' + esc(TOOL_LABELS[op.tool] || op.tool) + '</span> ' + esc(op.note || '') + '</li>'
            ).join('') + '</ol>';
        } else {
            html += '<p class="bke-note">바꿀 내용이 없습니다. 요청을 조금 더 구체적으로 적어 보세요.</p>';
        }
        if (warnings.length) {
            html += '<ul class="bke-siteai__warnings">' + warnings.map(w => '<li>' + esc(w) + '</li>').join('') + '</ul>';
        }
        if (data.change_set_id) {
            html += '<div class="bke-siteai__actions">'
                + '<button type="button" class="bke-btn bke-btn--primary" data-siteai="apply"><i class="bi bi-check2"></i> 적용</button>'
                + '<button type="button" class="bke-btn" data-siteai="cancel">취소</button>'
                + '<span class="bke-note">미리보기는 30분 동안 유지됩니다.</span>'
                + '</div>';
        }
        els.result.innerHTML = html;
        els.result.style.display = '';
    }

    async function runPlan() {
        const prompt = els.prompt.value.trim();
        if (!prompt || busy) {
            if (!prompt) els.prompt.focus();
            return;
        }
        if (pending) endPreview();
        pending = null;
        els.result.style.display = 'none';
        setBusy(true, 'AI 가 변경안을 만드는 중');
        setStatus('');
        try {
            const data = await call('POST', '/admin/block-editor/site-edit/plan', {
                prompt,
                context: editor.context()?.id || '',
                asset_ids: picked,
                frame: els.target.value,
            }, 180000);
            renderResult(data);
            if (data.change_set_id && data.preview_token) {
                pending = data;
                startPreview(data.preview_token);
                setStatus('미리보기를 확인하고 적용하세요.', 'ok');
            } else {
                setStatus('');
            }
        } catch (error) {
            setStatus(error.message, 'error');
        } finally {
            setBusy(false);
        }
    }

    async function applyPending() {
        if (!pending || busy) return;
        setBusy(true, '적용하는 중');
        try {
            await call('POST', '/admin/block-editor/site-edit/apply', { change_set_id: pending.change_set_id });
            pending = null;
            MubloRequest.showToast('적용했습니다. 화면을 새로 불러옵니다.', 'success');
            // 메뉴·블록 트리가 바뀌었을 수 있어 에디터 전체를 다시 그린다(미리보기 쿠키는 서버가 정리).
            setTimeout(() => location.reload(), 600);
        } catch (error) {
            setStatus(error.message, 'error');
            setBusy(false);
        }
    }

    function cancelPending() {
        if (!pending) return;
        pending = null;
        endPreview();
        els.result.style.display = 'none';
        setStatus('미리보기를 끝냈습니다. 사이트는 바뀌지 않았습니다.');
    }

    /* ---------------- 최근 묶음 · 되돌리기 ---------------- */

    async function loadHistory() {
        try {
            const data = await call('GET', '/admin/block-editor/site-edit/history');
            const sets = data.change_sets || [];
            if (!sets.length) {
                els.history.innerHTML = '<div class="bke-note">아직 없습니다.</div>';
                return;
            }
            els.history.innerHTML = sets.map(cs =>
                '<div class="bke-siteai__set">'
                + '<div class="bke-siteai__set-title">' + esc(cs.summary || '(제목 없음)') + '</div>'
                + '<div class="bke-siteai__set-meta">' + esc(STATUS_LABELS[cs.status] || cs.status)
                + ' · 작업 ' + esc(cs.operation_count) + '개 · ' + esc(cs.applied_at || cs.created_at || '')
                + (cs.source === 'api' ? ' · 외부 앱' : '') + '</div>'
                + (cs.status === 'applied'
                    ? '<button type="button" class="bke-btn bke-btn--warn" data-siteai="restore" data-id="' + esc(cs.change_set_id) + '">되돌리기</button>'
                    : '')
                + '</div>'
            ).join('');
        } catch (error) {
            els.history.innerHTML = '<div class="text-danger small">' + esc(error.message) + '</div>';
        }
    }

    function restore(id) {
        MubloRequest.showConfirm('이 변경 묶음 전체를 적용 전으로 되돌릴까요? 그 뒤 같은 곳을 다시 고쳤다면 되돌리지 않습니다.', async () => {
            try {
                await call('POST', '/admin/block-editor/site-edit/restore', { change_set_id: id });
                MubloRequest.showToast('되돌렸습니다. 화면을 새로 불러옵니다.', 'success');
                setTimeout(() => location.reload(), 600);
            } catch (error) {
                MubloRequest.showAlert(error.message, 'error');
            }
        }, { type: 'warning', confirmText: '되돌리기', cancelText: '닫기' });
    }

    /* ---------------- 이벤트 ---------------- */

    toggle.addEventListener('click', () => (panel.style.display === 'none' ? open() : close()));
    els.close.addEventListener('click', close);
    els.run.addEventListener('click', runPlan);
    els.target.addEventListener('change', updateWhere);
    els.prompt.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) runPlan();
    });
    els.result.addEventListener('click', (e) => {
        const action = e.target.closest('[data-siteai]')?.dataset.siteai;
        if (action === 'apply') applyPending();
        if (action === 'cancel') cancelPending();
    });
    els.images.addEventListener('toggle', () => {
        if (els.images.open && images === null) loadImages();
    });
    els.gallery.addEventListener('click', (e) => {
        const button = e.target.closest('[data-pick]');
        if (button && !busy) togglePick(Number(button.dataset.pick));
    });
    els.picked.addEventListener('click', (e) => {
        const button = e.target.closest('[data-unpick]');
        if (button && !busy) togglePick(Number(button.dataset.unpick));
    });
    els.upload.addEventListener('change', async (e) => {
        const files = Array.from(e.target.files || []);
        e.target.value = '';
        await uploadImages(files);
    });
    els.history.addEventListener('click', (e) => {
        const button = e.target.closest('[data-siteai="restore"]');
        if (button) restore(button.dataset.id);
    });
    // 트리에서 다른 화면을 고르면 설명을 맞춘다(미리보기는 쿠키로 이어진다).
    document.getElementById('bkeTree')?.addEventListener('click', () => setTimeout(updateWhere, 0));
    window.addEventListener('beforeunload', () => {
        // 적용하지 않고 떠나면 미리보기 쿠키를 남기지 않는다.
        if (pending) fetch('/?' + PREVIEW_QUERY + '=off', { keepalive: true, credentials: 'same-origin' }).catch(() => {});
    });
})();
