<?php
/**
 * 개인정보처리방침 표준 초안 틀
 *
 * 섹션은 개인정보 보호법 제30조·시행령 제31조의 기재사항 순서를 따른다.
 * 문구를 고치면 PolicyDraftBuilderTest 의 기대 문장도 확인한다.
 *
 * @var \Mublo\Contract\Policy\PolicyFacts $facts
 * @var callable(string): bool $has
 * @var callable(string, ?string=): string $var  회사 정보 → 치환 변수 또는 【입력 필요】
 * @var callable(): string $site
 * @var callable(string): string $e
 */
$no = 0;
$section = static function (string $title) use (&$no): string {
    $no++;
    return '<h3>' . $no . '. ' . $title . "</h3>\n";
};
?>
<p><?= $var('name') ?>(이하 "회사")는 「개인정보 보호법」 제30조에 따라 이용자의 개인정보를 보호하고 이와 관련한 고충을 신속하게 처리할 수 있도록 다음과 같이 개인정보처리방침을 정하여 공개합니다. 이 방침은 회사가 운영하는 <?= $site() ?>({#홈페이지})에 적용됩니다.</p>

<?= $section('처리하는 개인정보의 항목, 처리 목적 및 보유기간') ?>
<p>회사는 다음 목적을 위하여 필요한 최소한의 개인정보를 처리하며, 목적이 바뀌는 경우에는 「개인정보 보호법」 제18조에 따라 별도의 동의를 받는 등 필요한 조치를 합니다. 보유기간이 끝나면 지체 없이 파기합니다.</p>
<table>
    <thead>
        <tr><th>처리 목적</th><th>처리 항목</th><th>구분</th><th>보유기간</th></tr>
    </thead>
    <tbody>
<?php foreach ($facts->collections as $c): ?>
        <tr><td><?= $e($c->purpose) ?></td><td><?= $e(implode(', ', $c->items)) ?></td><td><?= $c->required ? '필수' : '선택' ?></td><td><?= $e($c->retention) ?></td></tr>
<?php endforeach; ?>
    </tbody>
</table>
<p>선택 항목은 입력하지 않아도 서비스를 이용할 수 있습니다.</p>
<?php if ($facts->legalRetentions !== []): ?>
<p>다만 다음 기록은 관계 법령에 따라 정해진 기간 동안 보존합니다.</p>
<table>
    <thead>
        <tr><th>보존 기록</th><th>보존 기간</th><th>근거 법령</th></tr>
    </thead>
    <tbody>
<?php foreach ($facts->legalRetentions as $r): ?>
        <tr><td><?= $e($r->record) ?></td><td><?= $e($r->period) ?></td><td><?= $e($r->law) ?></td></tr>
<?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?= $section('개인정보의 파기 절차 및 방법') ?>
<p>회사는 보유기간이 지나거나 처리 목적을 달성한 개인정보를 지체 없이 파기합니다. 관계 법령에 따라 보존해야 하는 경우에는 다른 개인정보와 분리하여 보관하고, 그 기간이 끝나면 파기합니다.</p>
<ul>
    <li>전자적 파일 형태의 정보는 복구할 수 없는 방법으로 삭제합니다.</li>
    <li>종이에 출력된 정보는 분쇄하거나 소각합니다.</li>
</ul>

<?= $section('개인정보의 제3자 제공') ?>
<?php if ($facts->thirdParties === []): ?>
<p>회사는 이용자의 개인정보를 위 1번에서 정한 목적 범위 안에서만 처리하며, 이용자의 동의나 법률의 특별한 규정이 있는 경우를 제외하고는 제3자에게 제공하지 않습니다.</p>
<?php else: ?>
<p>회사는 이용자의 동의나 법률의 특별한 규정이 있는 경우에만 개인정보를 제3자에게 제공하며, 현재 제공하는 내용은 다음과 같습니다.</p>
<table>
    <thead>
        <tr><th>제공받는 자</th><th>이용 목적</th><th>제공 항목</th><th>보유기간</th></tr>
    </thead>
    <tbody>
<?php foreach ($facts->thirdParties as $t): ?>
        <tr><td><?= $e($t->recipient) ?></td><td><?= $e($t->purpose) ?></td><td><?= $e(implode(', ', $t->items)) ?></td><td><?= $e($t->retention) ?></td></tr>
<?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?= $section('개인정보 처리의 위탁') ?>
<?php if ($facts->processors === []): ?>
<p>회사는 현재 개인정보 처리 업무를 외부에 위탁하지 않습니다. 위탁하게 되는 경우 위탁받는 자와 업무 내용을 이 방침을 통해 알립니다.</p>
<?php else: ?>
<p>회사는 원활한 서비스 제공을 위하여 다음과 같이 개인정보 처리 업무를 위탁하고 있으며, 위탁 계약 시 개인정보가 안전하게 관리되도록 필요한 사항을 정하고 감독합니다.</p>
<table>
    <thead>
        <tr><th>위탁받는 자</th><th>위탁 업무</th></tr>
    </thead>
    <tbody>
<?php foreach ($facts->processors as $p): ?>
        <tr><td><?= $e($p->company) ?></td><td><?= $e($p->task) ?></td></tr>
<?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?= $section('이용자와 법정대리인의 권리와 행사 방법') ?>
<p>이용자는 언제든지 회사에 대하여 개인정보의 열람, 정정, 삭제, 처리정지를 요구하거나 동의를 철회할 수 있습니다. 회원 정보는 사이트의 회원정보 수정 화면에서 직접 열람·정정할 수 있고, 회원 탈퇴로 동의를 철회할 수 있습니다. 그 밖의 요구는 아래 개인정보 보호책임자에게 서면, 전화 또는 이메일로 하시면 회사는 지체 없이 조치합니다. 법정대리인이나 위임을 받은 자를 통해서도 권리를 행사할 수 있습니다.</p>
<p>회사는 만 14세 미만 아동의 회원 가입을 받지 않습니다.</p>

<?= $section('개인정보의 안전성 확보 조치') ?>
<ul>
    <li>비밀번호는 복호화할 수 없도록 일방향 암호화하여 저장합니다.</li>
    <li>암호화가 필요한 회원 정보는 암호화하여 저장합니다.</li>
    <li>개인정보를 다루는 관리자를 최소한으로 지정하고 관리자 권한을 등급별로 제한합니다.</li>
    <li>반복된 로그인 실패를 차단하여 무단 접근을 막습니다.</li>
</ul>

<?= $section('개인정보 자동 수집 장치의 설치·운영 및 거부') ?>
<?php if ($facts->cookies === []): ?>
<p>회사는 이용자의 정보를 저장하고 수시로 불러오는 쿠키를 사용하지 않습니다.</p>
<?php else: ?>
<p>회사는 다음 용도로 쿠키(웹사이트가 이용자의 브라우저에 보내는 작은 정보)와 브라우저 저장소를 사용합니다.</p>
<ul>
<?php foreach ($facts->cookies as $cookie): ?>
    <li><?= $e($cookie) ?></li>
<?php endforeach; ?>
</ul>
<p>이용자는 브라우저 설정에서 쿠키 저장을 거부하거나 저장된 쿠키를 삭제할 수 있습니다. 다만 로그인에 필요한 쿠키를 거부하면 로그인이 필요한 서비스를 이용할 수 없습니다.</p>
<?php endif; ?>

<?= $section('개인정보 보호책임자') ?>
<p>회사는 개인정보 처리에 관한 업무를 총괄하고 관련 불만 처리와 피해 구제를 위하여 아래와 같이 개인정보 보호책임자를 지정하고 있습니다.</p>
<ul>
    <li>개인정보 보호책임자: <?= $var('privacy_officer') ?></li>
    <li>이메일: <?= $var('privacy_email', 'email') ?></li>
    <li>전화번호: <?= $var('tel') ?></li>
</ul>

<?= $section('권익침해 구제 방법') ?>
<p>개인정보 침해에 대한 피해 구제나 상담이 필요한 경우 아래 기관에 문의할 수 있습니다.</p>
<ul>
    <li>개인정보분쟁조정위원회: 1833-6972 (www.kopico.go.kr)</li>
    <li>개인정보침해신고센터: (국번 없이) 118 (privacy.kisa.or.kr)</li>
    <li>대검찰청: (국번 없이) 1301 (www.spo.go.kr)</li>
    <li>경찰청: (국번 없이) 182 (ecrm.police.go.kr)</li>
</ul>

<?= $section('개인정보처리방침의 변경') ?>
<p>이 개인정보처리방침은 {#적용일자}부터 적용됩니다. 내용이 바뀌는 경우 시행 전에 사이트를 통해 알립니다.</p>
