<?php
/**
 * 앱 연결 — 등록·목록·연결 끊기
 *
 * @var bool $allowed
 * @var string $deniedMessage
 * @var list<array<string, mixed>> $clients
 * @var array<string, array<string, mixed>> $features 기능별 권한 단계(PermissionCatalog::FEATURES)
 * @var string $siteUrl
 */
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES);
?>
<div class="page-container">
    <div class="page-title">
        <div class="page-title-text">
            <h3>앱 연결</h3>
            <p>PC나 모바일의 외부 앱을 등록하고, 앱마다 할 수 있는 일을 정합니다.</p>
        </div>
    </div>

    <?php if (!$allowed): ?>
    <div class="alert alert-warning"><?= $e($deniedMessage) ?></div>
    <?php else: ?>

    <div class="page-block mb-4">
        <h5 class="mb-3">앱 등록</h5>
        <form id="apc-form" class="row g-3 align-items-end">
            <div class="col-md-5">
                <label class="form-label" for="apc-name">앱 이름</label>
                <input type="text" class="form-control" id="apc-name" maxlength="100" required placeholder="예: 사무실 PC">
            </div>
            <?php foreach ($features as $key => $feature): ?>
            <div class="col-md-4">
                <label class="form-label" for="apc-feature-<?= $e($key) ?>"><?= $e($feature['label']) ?>
                    <small class="text-muted"><?= $e($feature['description']) ?></small></label>
                <select class="form-select" id="apc-feature-<?= $e($key) ?>" data-apc-feature="<?= $e($key) ?>">
                    <option value="">허용 안 함</option>
                    <?php foreach ($feature['levels'] as $value => $level): ?>
                    <option value="<?= $e($value) ?>"><?= $e($level['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endforeach; ?>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100" id="apc-submit">등록하기</button>
            </div>
        </form>

        <div id="apc-issued" class="alert alert-success mt-4 mb-0" tabindex="-1" hidden>
            <strong>앱에 아래 세 가지를 입력해 주세요.</strong>
            <p class="mb-3">비밀값은 지금 한 번만 보입니다. 이 화면을 벗어나면 다시 볼 수 없습니다.</p>
            <?php foreach (['site' => '사이트 주소', 'client' => '클라이언트 ID', 'secret' => '비밀값'] as $key => $label): ?>
            <label class="form-label mb-1" for="apc-out-<?= $key ?>"><?= $label ?></label>
            <div class="input-group mb-2">
                <input type="text" class="form-control font-monospace" id="apc-out-<?= $key ?>" readonly autocomplete="off"
                       value="<?= $key === 'site' ? $e($siteUrl) : '' ?>">
                <button type="button" class="btn btn-outline-secondary" data-apc-copy="apc-out-<?= $key ?>">복사</button>
            </div>
            <?php endforeach; ?>
            <button type="button" class="btn btn-success mt-2" id="apc-done">입력했습니다</button>
        </div>
    </div>

    <div class="page-block">
        <h5 class="mb-3">등록한 앱</h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr><th>앱 이름</th><th>클라이언트 ID</th><th>허용한 작업</th><th>등록</th><th>마지막 사용</th><th></th></tr>
                </thead>
                <tbody>
                    <?php if ($clients === []): ?>
                    <tr><td colspan="6" class="text-center text-muted py-5">등록한 앱이 없습니다.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($clients as $client): $revoked = $client['revoked_at'] !== null; ?>
                    <tr<?= $revoked ? ' class="text-muted"' : '' ?>>
                        <td><?= $e($client['name']) ?></td>
                        <td><code><?= $e($client['client_id']) ?></code></td>
                        <td><?= $client['permissions'] === [] ? '없음' : implode('<br>', array_map($e, $client['permissions'])) ?></td>
                        <td><?= $e(substr((string) $client['created_at'], 0, 16)) ?></td>
                        <td><?= $client['last_used_at'] === null ? '아직 없음' : $e(substr((string) $client['last_used_at'], 0, 16)) ?></td>
                        <td class="text-end">
                            <?php if ($revoked): ?>
                            <span class="badge bg-secondary">연결 끊김</span>
                            <?php else: ?>
                            <button type="button" class="btn btn-sm btn-outline-danger"
                                    data-apc-revoke="<?= $e($client['client_id']) ?>" data-apc-name="<?= $e($client['name']) ?>">연결 끊기</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($allowed): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('apc-form');
    var submit = document.getElementById('apc-submit');
    var issued = document.getElementById('apc-issued');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        submit.disabled = true;
        var permissions = {};
        document.querySelectorAll('[data-apc-feature]').forEach(function (select) {
            permissions[select.dataset.apcFeature] = select.value;
        });
        MubloRequest.requestJson('/admin/app-connect/clients', {
            name: document.getElementById('apc-name').value,
            permissions: permissions
        }).then(function (response) {
            document.getElementById('apc-out-client').value = response.data.client_id;
            document.getElementById('apc-out-secret').value = response.data.secret;
            issued.hidden = false;
            issued.focus();
        }).catch(function () {
            // 오류 안내는 MubloRequest 가 띄운다
            submit.disabled = false;
        });
    });

    // 새로고침하면 비밀값이 화면에서 사라지고 목록에 새 앱이 보인다
    document.getElementById('apc-done').addEventListener('click', function () { location.reload(); });

    document.querySelectorAll('[data-apc-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.dataset.apcCopy);
            input.select();
            // http 사이트에서는 clipboard API 가 없다
            var copied = navigator.clipboard ? navigator.clipboard.writeText(input.value)
                : (document.execCommand('copy') ? Promise.resolve() : Promise.reject());
            copied.then(function () { MubloRequest.showToast('복사했습니다.', 'success'); })
                .catch(function () { MubloRequest.showToast('복사하지 못했습니다. 직접 선택해 복사해 주세요.', 'warning'); });
        });
    });

    document.querySelectorAll('[data-apc-revoke]').forEach(function (button) {
        button.addEventListener('click', function () {
            MubloRequest.showConfirm('"' + button.dataset.apcName + '" 앱의 연결을 끊을까요?\n다시 쓰려면 새로 등록해야 합니다.', function () {
                MubloRequest.requestJson('/admin/app-connect/clients/revoke', {client_id: button.dataset.apcRevoke})
                    .then(function () { location.reload(); })
                    .catch(function () {});
            }, {type: 'warning', confirmText: '연결 끊기'});
        });
    });
});
</script>
<?php endif; ?>
