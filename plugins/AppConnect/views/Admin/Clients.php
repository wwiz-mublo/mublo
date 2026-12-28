<?php
/**
 * 앱 연결 — 연결된 앱 목록·등록/수정 모달·연결 끊기·삭제
 *
 * @var string $pageTitle
 * @var bool $allowed
 * @var string $deniedMessage
 * @var list<array<string, mixed>> $clients
 * @var array{totalItems:int,currentPage:int,totalPages:int,perPage:int} $pagination
 * @var array{status:string,permission:string,search_field:string,search_keyword:string} $filters
 * @var array{field:string,order:string} $currentSort
 * @var array<string, array<string, mixed>> $features 기능별 권한 단계(PermissionCatalog::FEATURES)
 * @var string $siteUrl
 */
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES);
$listUrl = '/admin/app-connect/clients';

// 일시 2행 렌더 (1행: 일자, 2행: 시간)
$renderDateTime = static function (mixed $value, string $empty = '-') use ($e): string {
    if ($value === null || $value === '') {
        return '<span class="text-muted">' . $e($empty) . '</span>';
    }
    [$date, $time] = explode(' ', (string) $value, 2) + [1 => ''];
    return '<div>' . $e($date) . '</div><div class="text-muted small">' . $e(substr($time, 0, 8)) . '</div>';
};

if ($allowed) {
    $activeFilters = array_filter($filters, static fn (string $value): bool => $value !== '');
    $columns = $this->columns()
        ->rowNumber('번호', ['id_key' => 'client_id', '_th_attr' => ['style' => 'width:60px'], '_td_attr' => ['class' => 'text-nowrap']])
        ->add('name', '앱 이름', ['sortable' => true])
        ->add('client_id', '클라이언트 ID', [
            'render' => static fn (array $row): string => '<code>' . $e($row['client_id']) . '</code>',
            '_td_attr' => ['class' => 'text-nowrap'],
        ])
        ->add('permissions', '허용한 작업', [
            'render' => static fn (array $row): string => $row['permissions'] === [] ? '없음' : implode('<br>', array_map($e, $row['permissions'])),
        ])
        ->add('status', '상태', [
            'render' => static function (array $row): string {
                [$color, $label] = $row['revoked_at'] === null ? ['success', '연결됨'] : ['secondary', '연결 끊김'];
                return '<span class="badge bg-' . $color . '-subtle text-' . $color . '-emphasis border border-' . $color . '-subtle">' . $label . '</span>';
            },
            '_th_attr' => ['style' => 'width:100px'],
            '_td_attr' => ['class' => 'text-nowrap'],
        ])
        ->add('created_at', '등록일시', [
            'sortable' => true,
            'render' => static fn (array $row): string => $renderDateTime($row['created_at']),
            '_th_attr' => ['style' => 'width:120px'],
            '_td_attr' => ['class' => 'text-nowrap'],
        ])
        ->add('last_used_at', '마지막 사용', [
            'sortable' => true,
            'render' => static fn (array $row): string => $renderDateTime($row['last_used_at'], '아직 없음'),
            '_th_attr' => ['style' => 'width:120px'],
            '_td_attr' => ['class' => 'text-nowrap'],
        ])
        ->actions('actions', '관리', static fn (array $row): string => $row['revoked_at'] !== null
            ? '<button type="button" class="btn btn-sm btn-default" data-apc-delete="' . $e($row['client_id']) . '" data-apc-name="' . $e($row['name']) . '">삭제</button>' :
            '<button type="button" class="btn btn-sm btn-default" data-apc-edit="' . $e($row['client_id']) . '" data-apc-name="' . $e($row['name'])
            . '" data-apc-levels="' . $e(json_encode((object) $row['levels'])) . '">수정</button> '
            . '<button type="button" class="btn btn-sm btn-default" data-apc-revoke="' . $e($row['client_id']) . '" data-apc-name="' . $e($row['name']) . '">연결 끊기</button>',
            ['_th_attr' => ['style' => 'width:160px'], '_td_attr' => ['class' => 'text-nowrap']])
        ->build();
}
?>
<div class="page-container">
    <div class="page-title">
        <div class="page-title-text">
            <h3><?= $e($pageTitle) ?></h3>
            <p>이 사이트에 연결할 외부 앱을 등록하고, 앱마다 할 수 있는 일을 정합니다.</p>
        </div>
        <?php if ($allowed): ?>
        <div class="page-title-actions">
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#apc-modal">
                <i class="bi bi-plus-lg"></i> 앱 등록
            </button>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$allowed): ?>
    <div class="page-block"><div class="alert alert-warning"><?= $e($deniedMessage) ?></div></div>
    <?php else: ?>
    <div class="page-block">
        <form method="get" name="fsearch" id="fsearch" class="mb-2">
            <div class="row align-items-center gy-2 gy-xl-0">
                <div class="col-auto">
                    <span class="ov">
                        <span class="ov-txt"><a href="<?= $listUrl ?>">전체</a></span>
                        <span class="ov-num"><b><?= number_format($pagination['totalItems']) ?></b> 개</span>
                    </span>
                </div>
                <div class="col col-xl-auto ms-xl-auto">
                    <div class="row gx-2">
                        <div class="col col-xl-auto">
                            <select name="status" class="form-select form-select-sm" aria-label="상태" onchange="this.form.submit()">
                                <option value="">상태: 전체</option>
                                <?php foreach (['active' => '연결됨', 'revoked' => '연결 끊김'] as $value => $label): ?>
                                <option value="<?= $value ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col col-xl-auto">
                            <select name="permission" class="form-select form-select-sm" aria-label="허용한 작업" onchange="this.form.submit()">
                                <option value="">허용한 작업: 전체</option>
                                <?php foreach ($features as $key => $feature): foreach ($feature['levels'] as $levelKey => $level): $value = "{$key}:{$levelKey}"; ?>
                                <option value="<?= $e($value) ?>"<?= $filters['permission'] === $value ? ' selected' : '' ?>><?= $e("{$feature['label']}: {$level['label']}") ?></option>
                                <?php endforeach; endforeach; ?>
                            </select>
                        </div>
                        <div class="col col-xl-auto">
                            <select name="search_field" class="form-select form-select-sm" aria-label="검색 필드">
                                <option value="">검색 필드</option>
                                <?php foreach (['name' => '앱 이름', 'client_id' => '클라이언트 ID'] as $value => $label): ?>
                                <option value="<?= $value ?>"<?= $filters['search_field'] === $value ? ' selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col col-xl-auto">
                            <div class="search-wrapper">
                                <label for="search_keyword" class="visually-hidden">검색</label>
                                <input type="text" name="search_keyword" id="search_keyword" class="form-control form-control-sm"
                                       placeholder="검색어 입력" value="<?= $e($filters['search_keyword']) ?>">
                                <i class="bi bi-search search-icon"></i>
                                <?php if ($filters['search_keyword'] !== ''): ?>
                                <i class="bi bi-x-lg search-reset-icon" onclick="location.href='<?= $listUrl ?>'"></i>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-sm btn-default"><i class="bi bi-search"></i> 검색</button>
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <div class="table-responsive">
            <?= $this->listRenderHelper
                ->setColumns($columns)
                ->setRows($clients)
                ->setPagination($pagination)
                ->setSkin('table/basic')
                ->setWrapAttr(['class' => 'table table-hover align-middle'])
                ->setEmptyText($activeFilters === [] ? "아직 등록한 앱이 없습니다.\n오른쪽 위의 앱 등록을 눌러 추가하세요." : '조건에 맞는 앱이 없습니다.')
                ->setSort($currentSort['field'] ?: null, $currentSort['order'], $activeFilters)
                ->showHeader(true)
                ->render() ?>
        </div>

        <?php if ($pagination['totalPages'] > 1): ?>
        <div class="row gx-2 justify-content-between align-items-center my-2">
            <div class="col-auto"></div>
            <div class="col-auto"><?= $this->pagination($pagination) ?></div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($allowed): ?>
<!-- 앱 등록·수정 모달. 등록은 입력 → 발급값 표시, 수정은 입력만. 한 번만 보이는 비밀값을 잃지 않도록 바깥 클릭·Esc 로 닫지 않는다. -->
<div class="modal fade" id="apc-modal" tabindex="-1" aria-labelledby="apc-modal-title" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog">
        <form class="modal-content" id="apc-form">
            <div class="modal-header">
                <h5 class="modal-title" id="apc-modal-title">앱 등록</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="닫기" data-apc-step="input"></button>
            </div>
            <div class="modal-body" data-apc-step="input">
                <div class="alert alert-info small py-2 mb-3" id="apc-edit-note" hidden>저장하면 바로 적용되고, 비밀값은 그대로 쓸 수 있습니다. 권한을 넓혔으면 앱을 다시 시작해 주세요.</div>
                <div class="mb-3">
                    <label class="form-label" for="apc-name">앱 이름 <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="apc-name" maxlength="100" required
                           placeholder="예: 사이트 에디터 - 사무실 PC" aria-describedby="apc-name-help">
                    <div class="form-text" id="apc-name-help">기기마다 따로 등록하는 것을 권장합니다. 같은 값을 여러 기기에 넣으면 연결을 끊을 때 모두 함께 끊깁니다.</div>
                </div>
                <div class="form-label" id="apc-permissions-title">허용할 작업 <span class="text-danger">*</span></div>
                <div class="alert alert-info small py-2 mb-2">앱이 쓸 기능만 고르고 나머지는 허용 안 함으로 두세요.</div>
                <ul class="list-group" aria-labelledby="apc-permissions-title">
                    <?php foreach ($features as $key => $feature): ?>
                    <li class="list-group-item">
                        <div class="row gx-3 gy-2 align-items-center">
                            <div class="col-sm">
                                <label for="apc-feature-<?= $e($key) ?>"><?= $e($feature['label']) ?></label>
                                <div class="form-text mt-0" id="apc-feature-<?= $e($key) ?>-help"><?= $e($feature['description']) ?></div>
                            </div>
                            <div class="col-sm-5">
                                <select class="form-select form-select-sm" id="apc-feature-<?= $e($key) ?>" data-apc-feature="<?= $e($key) ?>"
                                        aria-describedby="apc-feature-<?= $e($key) ?>-help">
                                    <option value="">허용 안 함</option>
                                    <?php foreach ($feature['levels'] as $value => $level): ?>
                                    <option value="<?= $e($value) ?>"><?= $e($level['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="modal-body" data-apc-step="issued" hidden>
                <div class="alert alert-warning">비밀값은 지금 한 번만 보입니다. 이 창을 닫기 전에 앱에 아래 세 가지를 입력해 주세요.</div>
                <?php foreach (['site' => '사이트 주소', 'client' => '클라이언트 ID', 'secret' => '비밀값'] as $key => $label): ?>
                <div class="mb-3">
                    <label class="form-label" for="apc-out-<?= $key ?>"><?= $label ?></label>
                    <div class="input-group">
                        <input type="text" class="form-control font-monospace" id="apc-out-<?= $key ?>" readonly autocomplete="off"
                               value="<?= $key === 'site' ? $e($siteUrl) : '' ?>">
                        <button type="button" class="btn btn-default" data-apc-copy="apc-out-<?= $key ?>"><i class="bi bi-clipboard"></i> 복사</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="modal-footer" data-apc-step="input">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">취소</button>
                <button type="submit" class="btn btn-primary btn-sm" id="apc-submit">등록</button>
            </div>
            <div class="modal-footer" data-apc-step="issued" hidden>
                <button type="button" class="btn btn-primary btn-sm" id="apc-done">앱에 입력했습니다</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('apc-modal');
    var form = document.getElementById('apc-form');
    var submit = document.getElementById('apc-submit');
    var name = document.getElementById('apc-name');

    var editing = '';

    function setMode(clientId) {
        editing = clientId;
        document.getElementById('apc-modal-title').textContent = editing ? '앱 수정' : '앱 등록';
        document.getElementById('apc-edit-note').hidden = !editing;
        document.getElementById('apc-name-help').hidden = !!editing;
        submit.textContent = editing ? '저장' : '등록';
    }

    modal.addEventListener('shown.bs.modal', function () { name.focus(); });
    // 닫고 다시 열면 빈 등록 양식으로 시작한다
    modal.addEventListener('hidden.bs.modal', function () { form.reset(); setMode(''); });

    document.querySelectorAll('[data-apc-edit]').forEach(function (button) {
        button.addEventListener('click', function () {
            // 앞서 보낸 요청의 응답을 기다리는 중이면 양식을 바꾸지 않는다
            if (submit.disabled) return;
            var levels = JSON.parse(button.dataset.apcLevels);
            setMode(button.dataset.apcEdit);
            name.value = button.dataset.apcName;
            form.querySelectorAll('[data-apc-feature]').forEach(function (select) {
                select.value = levels[select.dataset.apcFeature] || '';
            });
            bootstrap.Modal.getOrCreateInstance(modal).show();
        });
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        var permissions = {};
        form.querySelectorAll('[data-apc-feature]').forEach(function (select) {
            permissions[select.dataset.apcFeature] = select.value;
        });
        if (editing) {
            MubloRequest.requestJson('/admin/app-connect/clients/update', {
                client_id: editing,
                name: name.value,
                permissions: permissions
            }).then(function () { location.reload(); }).catch(function () { submit.disabled = false; });
            return;
        }
        MubloRequest.requestJson('/admin/app-connect/clients', {
            name: name.value,
            permissions: permissions
        }).then(function (response) {
            document.getElementById('apc-out-client').value = response.data.client_id;
            document.getElementById('apc-out-secret').value = response.data.secret;
            document.getElementById('apc-modal-title').textContent = '앱을 등록했습니다';
            form.querySelectorAll('[data-apc-step]').forEach(function (part) {
                part.hidden = part.dataset.apcStep !== 'issued';
            });
            // 응답이 오기 전에 창을 닫았어도 비밀값은 보여 준다
            bootstrap.Modal.getOrCreateInstance(modal).show();
        }).catch(function () {
            // 오류 안내는 MubloRequest 가 띄운다
            submit.disabled = false;
        });
    });

    // 새 앱이 보이도록 검색 조건 없이 목록을 다시 연다
    document.getElementById('apc-done').addEventListener('click', function () { location.href = '<?= $listUrl ?>'; });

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

    document.querySelectorAll('[data-apc-delete]').forEach(function (button) {
        button.addEventListener('click', function () {
            MubloRequest.showConfirm('"' + button.dataset.apcName + '" 앱을 목록에서 삭제할까요?\n등록 기록이 사라지고 되돌릴 수 없습니다.', function () {
                MubloRequest.requestJson('/admin/app-connect/clients/delete', {client_id: button.dataset.apcDelete})
                    .then(function () { location.reload(); })
                    .catch(function () {});
            }, {type: 'warning', confirmText: '삭제'});
        });
    });
});
</script>
<?php endif; ?>
