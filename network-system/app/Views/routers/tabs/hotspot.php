<?php
/**
 * تبويب «الهوتسبوت» في صفحة جهاز MikroTik: صفحة الدخول المنشورة على الجهاز ونشرها واسترجاعها،
 * ملفات مجلد الصفحة على الجهاز، وخوادم الهوتسبوت وملفات تعريفها.
 * @var App\Core\View $v @var array $router @var array $servers @var array $profiles @var array $files
 */
use App\Services\HotspotBundle;
use App\Services\HotspotPage;
use App\Services\HotspotPageDeploy;
use App\Services\HotspotSdk;

$rid = (int) $router['id'];
$byName = [];
foreach ($profiles as $p) {
    $byName[(string) ($p['name'] ?? '')] = $p;
}
// المجلدات التي تخدم منها خوادم الهوتسبوت فعلاً
$dirs = [];
foreach ($servers as $s) {
    $p = $byName[(string) ($s['profile'] ?? 'default')] ?? null;
    $d = $p ? HotspotPageDeploy::servedDir($p) : '';
    if ($d !== '') {
        $dirs[$d] = $d;
    }
}
$dirs = array_values($dirs);
$dir = $dirs[0] ?? '';
$prefix = $dir !== '' ? trim($dir, '/') . '/' : '';
$onRouter = [];
foreach ($files as $f) {
    $onRouter[(string) ($f['name'] ?? '')] = $f;
}
$inDir = [];
foreach ($files as $f) {
    $name = (string) ($f['name'] ?? '');
    if ($prefix !== '' && str_starts_with($name, $prefix) && !in_array((string) ($f['type'] ?? ''), ['directory', 'disk'], true)) {
        $inDir[] = $f + ['rel' => substr($name, strlen($prefix))];
    }
}
usort($inDir, static function (array $a, array $b): int {
    $order = array_flip(array_keys(HotspotBundle::PAGES));
    $x = $order[$a['rel']] ?? 100;
    $y = $order[$b['rel']] ?? 100;
    return $x === $y ? strcmp($a['rel'], $b['rel']) : $x <=> $y;
});
$last = HotspotPageDeploy::last($rid);
$active = HotspotPageDeploy::active($rid);
$deployed = $active ? (array) json_decode((string) ($active['files'] ?? ''), true) : [];
$sdk = HotspotSdk::sdkName();
$hasSdk = isset($onRouter[$prefix . $sdk]) || isset($onRouter[$prefix . HotspotSdk::SDK_FILE]);
$hasCfg = isset($onRouter[$prefix . HotspotSdk::CONFIG_FILE]);
$customRow = HotspotPage::row('custom');
$hasCustom = $customRow && (string) $customRow['original'] !== '';
$canManage = can('hotspot.manage');
$modeLabel = ['ready' => 'صفحة جاهزة', 'custom' => 'صفحتي'];
$stateBadge = [
    'deployed' => ['منشورة', 'badge-success'], 'failed' => ['فشل النشر', 'badge-danger'],
    'restored' => ['مسترجعة', 'badge-outline'], 'restore_failed' => ['فشل الاسترجاع', 'badge-danger'],
];
$roleLabel = [
    'login' => 'صفحة الدخول', 'alogin' => 'بعد الدخول', 'status' => 'الحالة', 'logout' => 'الخروج', 'error' => 'الخطأ',
    'redirect' => 'صفحة MikroTik', 'rlogin' => 'صفحة MikroTik', 'radvert' => 'صفحة MikroTik', 'flogout' => 'صفحة MikroTik',
    'page' => 'صفحة', 'style' => 'أنماط', 'script' => 'سكربت', 'image' => 'صورة', 'font' => 'خط', 'text' => 'نص', 'media' => 'وسائط',
];
// مراجع «صفحتي» غير الموجودة في مجلد الجهاز (حين تكون منشورة عليه)
$missingHere = [];
if ($active && $active['mode'] === 'custom' && $prefix !== '') {
    foreach (array_keys(HotspotBundle::missingNow($customRow)) as $ref) {
        if (!isset($onRouter[$prefix . $ref])) {
            $missingHere[] = (string) $ref;
        }
    }
}
$bytesInDir = array_sum(array_map(static fn (array $f): int => (int) preg_replace('/\D/', '', (string) ($f['size'] ?? '0')), $inDir));
$deployForm = static function (string $mode, string $label, string $iconName, string $cls, string $confirm) use ($rid): string {
    return '<form method="post" action="' . e(url('/hotspot/page/deploy')) . '" data-confirm="' . e($confirm) . '" data-confirm-type="primary">' . csrf_field()
        . '<input type="hidden" name="mode" value="' . e($mode) . '"><input type="hidden" name="routers[]" value="' . $rid . '">'
        . '<button class="btn btn-sm ' . $cls . '">' . icon($iconName) . e($label) . '</button></form>';
};
?>
<div class="panel-body router-hs">
  <div class="stats router-hs-stats">
    <div class="stat"><div class="stat-icon"><?= icon('wifi') ?></div><div class="stat-body"><div class="stat-label">خوادم الهوتسبوت</div><div class="stat-value"><?= num(count($servers)) ?></div><div class="stat-meta"><?= e(implode('، ', array_slice(array_filter(array_map(static fn (array $s): string => (string) ($s['interface'] ?? ''), $servers)), 0, 3))) ?: '—' ?></div></div></div>
    <div class="stat"><div class="stat-icon is-success"><?= icon('activity') ?></div><div class="stat-body"><div class="stat-label">متصلو الهوتسبوت</div><div class="stat-value"><?= num((int) $router['active_hotspot']) ?></div><div class="stat-meta"><a href="<?= e(url('/routers/' . $rid, ['tab' => 'active'])) ?>">المتصلون</a></div></div></div>
    <div class="stat"><div class="stat-icon is-info"><?= icon('folder') ?></div><div class="stat-body"><div class="stat-label">مجلد الصفحة</div><div class="stat-value router-hs-dir mono" dir="ltr"><?= e($dir !== '' ? $dir : '—') ?></div><div class="stat-meta">الملفات: <?= num(count($inDir)) ?> · <?= e(fmt_bytes($bytesInDir)) ?></div></div></div>
    <div class="stat"><div class="stat-icon is-violet"><?= icon('layout-template') ?></div><div class="stat-body"><div class="stat-label">صفحة الدخول</div><div class="stat-value router-hs-mode"><?= $active ? e($modeLabel[$active['mode']] ?? '') : 'صفحة الجهاز' ?></div><div class="stat-meta"><?= $active ? e(time_ago((string) $active['created_at'])) : '—' ?></div></div></div>
  </div>

  <div class="grid grid-main-side">
    <div class="stack">
      <div class="panel">
        <div class="panel-head">
          <h3><?= icon('layout-template') ?>صفحة الدخول</h3>
          <?php if ($canManage): ?>
          <div class="panel-tools router-hs-actions">
            <?php if ($hasCustom): ?><?= $deployForm('custom', 'نشر صفحتي', 'cloud-upload', 'btn-primary', 'نشر صفحتي على ' . $router['name'] . '؟') ?><?php endif; ?>
            <?= $deployForm('ready', 'نشر الصفحة الجاهزة', 'layout-template', $hasCustom ? '' : 'btn-primary', 'نشر الصفحة الجاهزة على ' . $router['name'] . '؟') ?>
            <?php if ($active): ?>
            <form method="post" action="<?= e(url('/hotspot/page/restore')) ?>" data-confirm="إرجاع صفحة الهوتسبوت السابقة على <?= e($router['name']) ?>؟"><?= csrf_field() ?><input type="hidden" name="routers[]" value="<?= $rid ?>"><button class="btn btn-sm"><?= icon('undo-2') ?>استرجاع</button></form>
            <?php endif; ?>
            <a class="btn btn-sm btn-ghost" href="<?= e(url('/hotspot/page')) ?>"><?= icon('pencil') ?>تعديل الصفحة</a>
          </div>
          <?php endif; ?>
        </div>
        <div class="panel-body">
          <dl class="kv">
            <dt>الصفحة</dt><dd><?= $active ? e($modeLabel[$active['mode']] ?? '') : 'صفحة الجهاز' ?></dd>
            <dt>المجلد</dt><dd><span class="mono" dir="ltr"><?= e($active ? (string) $active['dir'] : ($dir !== '' ? $dir : '—')) ?></span></dd>
            <dt>آخر عملية</dt><dd>
              <?php if ($last): [$lbl, $cls] = $stateBadge[$last['status']] ?? ['', 'badge-outline']; ?>
                <span class="badge <?= $cls ?>"><?= e($lbl) ?></span> <span class="text-muted text-sm"><?= e(time_ago((string) ($last['restored_at'] ?: $last['created_at']))) ?></span>
                <?php if ($last['status'] === 'failed' || str_starts_with((string) $last['message'], 'تعذّر')): ?><div class="router-hs-why"><?= e((string) $last['message']) ?></div><?php endif; ?>
              <?php else: ?>—<?php endif; ?>
            </dd>
            <dt>مكتبة الربط</dt><dd>
              <span class="hp-chip <?= $hasSdk ? 'is-ok' : 'is-no' ?>"><?= icon($hasSdk ? 'circle-check' : 'circle-x') ?><?= e($sdk) ?></span>
              <span class="hp-chip <?= $hasCfg ? 'is-ok' : 'is-no' ?>"><?= icon($hasCfg ? 'circle-check' : 'circle-x') ?>sn-config.js</span>
            </dd>
          </dl>
          <?php if ($missingHere): ?>
          <div class="router-hs-missing"><?= icon('triangle-alert') ?><span>غير موجودة على الجهاز:</span><?php foreach (array_slice($missingHere, 0, 12) as $m): ?><code dir="ltr"><?= e($m) ?></code><?php endforeach; ?></div>
          <?php endif; ?>
        </div>
      </div>

      <div class="panel">
        <div class="panel-head"><h3><?= icon('folder') ?>ملفات المجلد <span class="sub mono" dir="ltr"><?= e($dir) ?></span></h3></div>
        <?php if ($inDir): ?>
        <div class="table-wrap">
          <table class="table table-compact">
            <thead><tr><th>اسم الملف</th><th>النوع</th><th class="num">الحجم</th><th class="hide-sm">التاريخ</th></tr></thead>
            <tbody>
            <?php foreach ($inDir as $f):
                $rel = (string) $f['rel'];
                $role = HotspotBundle::role(HotspotBundle::canonical($rel));
                $size = (int) preg_replace('/\D/', '', (string) ($f['size'] ?? '0'));
                $mine = isset($deployed[$prefix . $rel]) && (int) $deployed[$prefix . $rel][1] === $size;
                $system = HotspotBundle::isSystem($rel);
            ?>
              <tr>
                <td><span class="mono" dir="ltr"><?= e($rel) ?></span></td>
                <td class="nowrap"><?= $system ? 'ربط النظام' : e($roleLabel[$role] ?? '—') ?>
                  <?php if ($mine && isset(HotspotBundle::PAGES[$rel]) && in_array(HotspotBundle::PAGES[$rel], HotspotBundle::LINKED, true) && $active['mode'] === 'custom'): ?><span class="hp-chip is-ok"><?= icon('link') ?>مربوطة</span><?php endif; ?>
                </td>
                <td class="num nowrap"><?= e(fmt_bytes($size)) ?></td>
                <td class="nowrap text-sm hide-sm"><?= e((string) ($f['creation-time'] ?? '')) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php else: ?>
        <div class="empty"><?= icon('folder') ?><div><?= $dir === '' ? 'لا يوجد خادم هوتسبوت' : 'لا توجد ملفات' ?></div></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="stack">
      <div class="panel">
        <div class="panel-head"><h3><?= icon('server') ?>خوادم الهوتسبوت</h3></div>
        <?php if ($servers): ?>
        <ul class="router-hs-list">
          <?php foreach ($servers as $s): $p = $byName[(string) ($s['profile'] ?? 'default')] ?? []; $off = ($s['disabled'] ?? 'false') === 'true'; ?>
          <li>
            <div class="router-hs-row"><b><?= e((string) ($s['name'] ?? '')) ?></b><span class="badge <?= $off ? 'badge-outline' : 'badge-success' ?> badge-dot"><?= $off ? 'معطّل' : 'يعمل' ?></span></div>
            <div class="router-hs-meta"><span><?= icon('ethernet-port') ?><?= e((string) ($s['interface'] ?? '—')) ?></span><span><?= icon('settings') ?><?= e((string) ($s['profile'] ?? 'default')) ?></span><?php if (!empty($s['address-pool'])): ?><span><?= icon('network') ?><?= e((string) $s['address-pool']) ?></span><?php endif; ?></div>
            <?php if ($p): ?><div class="router-hs-meta"><span><?= icon('folder') ?><span class="mono" dir="ltr"><?= e(HotspotPageDeploy::servedDir($p) ?: '—') ?></span></span><?php if (!empty($p['dns-name'])): ?><span><?= icon('globe') ?><span dir="ltr"><?= e((string) $p['dns-name']) ?></span></span><?php endif; ?><?php if (!empty($p['login-by'])): ?><span><?= icon('key-round') ?><span dir="ltr"><?= e((string) $p['login-by']) ?></span></span><?php endif; ?></div><?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <div class="empty"><?= icon('wifi-off') ?><div>لا يوجد خادم هوتسبوت</div></div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
