<?php
/**
 * صفحة الهوتسبوت على أجهزة MikroTik: «صفحة جاهزة» و«صفحتي»، والنشر والاسترجاع على كل الأجهزة.
 * @var App\Core\View $v @var array $routers @var array $settings @var ?array $ready @var ?array $custom @var array $sizes
 * @var array $customSettings @var ?array $detect @var array $selectors @var string $tab @var string $panel @var string $sdkName @var string $previewHtml
 * @var array $bundle @var array $missing @var array $linkedPages @var array $report @var array $uploadLimits @var array $cats
 */
use App\Services\HotspotBundle;
use App\Services\HotspotPage;
use App\Services\HotspotThemes;

$v->title = 'صفحة الدخول';
$v->style('css/pages/hotspot-page.css');
$v->script('js/hotspot-page.js');
$isReady = $tab === 'ready';
$kb = static fn (int $b): string => number_format($b / 1024, 1) . 'KB';
$val = static fn (string $k) => old($k, (string) $settings[$k]);
$hasCustom = $custom && (string) $custom['original'] !== '';
$modeLabel = ['ready' => 'صفحة جاهزة', 'custom' => 'صفحتي'];
$stateBadge = [
    'deployed' => ['منشورة', 'badge-success'], 'failed' => ['فشل النشر', 'badge-danger'],
    'restored' => ['مسترجعة', 'badge-outline'], 'restore_failed' => ['فشل الاسترجاع', 'badge-danger'],
];
$chk = static fn (bool $okay, string $label) => '<span class="hp-chip ' . ($okay ? 'is-ok' : 'is-no') . '">' . icon($okay ? 'circle-check' : 'circle-x') . e($label) . '</span>';
$roleLabel = [
    'login' => 'صفحة الدخول', 'alogin' => 'بعد الدخول', 'status' => 'الحالة', 'logout' => 'الخروج', 'error' => 'الخطأ',
    'redirect' => 'صفحة MikroTik', 'rlogin' => 'صفحة MikroTik', 'radvert' => 'صفحة MikroTik', 'flogout' => 'صفحة MikroTik',
    'page' => 'صفحة', 'style' => 'أنماط', 'script' => 'سكربت', 'image' => 'صورة', 'font' => 'خط', 'text' => 'نص', 'media' => 'وسائط',
];
$roleIcon = ['style' => 'brush', 'script' => 'code-xml', 'image' => 'image', 'font' => 'type', 'text' => 'file-text', 'media' => 'circle-play'];
$folderFiles = $bundle;
if ($hasCustom) {
    array_unshift($folderFiles, ['id' => 0, 'path' => 'login.html', 'role' => 'login', 'size' => strlen((string) $custom['original'])]);
}
$folderBytes = array_sum(array_map(static fn (array $f): int => (int) $f['size'], $folderFiles));
$previewPages = array_values(array_filter(['login', 'alogin', 'status', 'logout', 'error'], static fn (string $p): bool => in_array($p . '.html', array_column($folderFiles, 'path'), true)));
$pageLabel = ['login' => 'الدخول', 'alogin' => 'بعد الدخول', 'status' => 'الحالة', 'logout' => 'الخروج', 'error' => 'الخطأ'];
$accept = '.zip,' . implode(',', array_map(static fn (string $x): string => '.' . $x, array_keys(HotspotBundle::TYPES)));
?>
<?php if ($panel === '' || !preg_match('#^https?://#', $panel)): ?>
  <div class="notice notice-warning mb-3"><?= icon('triangle-alert') ?><div>الرابط العام للنظام غير مضبوط.<?php if (can('settings.manage')): ?> <a href="<?= e(url('/settings#hotspot')) ?>">الإعدادات</a><?php endif; ?></div></div>
<?php endif; ?>

<nav class="tabs hp-modes" data-tabs data-hp-modes>
  <button type="button" class="tab<?= $isReady ? ' is-active' : '' ?>" data-tab="ready"><?= icon('layout-template') ?>صفحة جاهزة</button>
  <button type="button" class="tab<?= $isReady ? '' : ' is-active' ?>" data-tab="custom"><?= icon('file-code-2') ?>صفحتي</button>
</nav>

<div class="tab-panel<?= $isReady ? ' is-active' : '' ?>" data-tab-panel="ready">
  <div class="hp-grid">
    <form class="panel hp-form" method="post" action="<?= e(url('/hotspot/page/ready')) ?>" enctype="multipart/form-data" data-hp-ready data-preview="<?= e(url('/hotspot/page/preview')) ?>">
      <?= csrf_field() ?>
      <div class="panel-head"><h2><?= icon('palette') ?>التصميم</h2></div>
      <div class="panel-body">
        <div class="hp-templates" role="radiogroup" aria-label="التصميم">
          <?php foreach (HotspotPage::TEMPLATES as $key => $label): ?>
          <label class="hp-tpl">
            <input type="radio" name="template" value="<?= e($key) ?>"<?= old('template', $settings['template']) === $key ? ' checked' : '' ?>>
            <span class="hp-thumb hp-thumb-<?= e($key) ?>" aria-hidden="true"><i></i><b></b><em></em><s></s></span>
            <span class="hp-tpl-name"><?= e($label) ?></span>
          </label>
          <?php endforeach; ?>
        </div>

        <div class="hp-fields">
          <div class="field">
            <label for="hp-name">اسم الشبكة</label>
            <input class="input" id="hp-name" name="name" maxlength="60" value="<?= e($val('name')) ?>" required>
            <?= error_html('name') ?>
          </div>
          <div class="field">
            <label for="hp-tagline">الوصف</label>
            <input class="input" id="hp-tagline" name="tagline" maxlength="80" value="<?= e($val('tagline')) ?>">
            <?= error_html('tagline') ?>
          </div>
          <div class="field">
            <label for="hp-phone">الهاتف</label>
            <input class="input" id="hp-phone" name="phone" inputmode="tel" dir="ltr" maxlength="25" value="<?= e($val('phone')) ?>">
            <?= error_html('phone') ?>
          </div>
          <div class="field">
            <label for="hp-wa">واتساب</label>
            <input class="input" id="hp-wa" name="whatsapp" inputmode="tel" dir="ltr" maxlength="25" value="<?= e($val('whatsapp')) ?>">
            <?= error_html('whatsapp') ?>
          </div>
        </div>

        <div class="field">
          <span class="field-label">اللون</span>
          <div class="hp-colors" role="radiogroup" aria-label="اللون">
            <label class="hp-color hp-color-auto" title="لون التصميم"><input type="radio" name="color" value="auto"<?= $settings['color'] === '' ? ' checked' : '' ?>><span><?= icon('sparkles', 'icon-sm') ?></span></label>
            <?php foreach (HotspotPage::COLORS as $c): ?>
            <label class="hp-color" style="--c:<?= e($c) ?>"><input type="radio" name="color" value="<?= e($c) ?>"<?= $settings['color'] === $c ? ' checked' : '' ?>><span></span></label>
            <?php endforeach; ?>
            <label class="hp-color hp-color-any" title="لون آخر"><input type="color" name="color_any" value="<?= e($settings['color'] !== '' ? $settings['color'] : HotspotPage::COLORS[0]) ?>" data-hp-color-any><span><?= icon('palette', 'icon-sm') ?></span></label>
          </div>
        </div>

        <div class="hp-fields">
          <div class="field">
            <label for="hp-font">الخط</label>
            <select class="input" id="hp-font" name="font">
              <option value="">خط التصميم</option>
              <?php foreach (HotspotThemes::FONTS as $fk => $f): ?>
              <option value="<?= e($fk) ?>"<?= $settings['font'] === $fk ? ' selected' : '' ?>><?= e($f[0]) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label for="hp-ticker">نص الشريط</label>
            <input class="input" id="hp-ticker" name="ticker" maxlength="160" value="<?= e($val('ticker')) ?>">
            <?= error_html('ticker') ?>
          </div>
        </div>

        <div class="hp-fields">
          <div class="field">
            <label for="hp-logo">الشعار</label>
            <div class="hp-file">
              <?php if ($settings['logo'] !== ''): ?><span class="hp-logo-now"><?= upload_img($settings['logo'], 'alt="" width="40" height="40"') ?></span><?php endif; ?>
              <input class="input" type="file" id="hp-logo" name="logo" accept="image/png,image/jpeg,image/webp">
            </div>
            <label class="switch mt-1"><input type="checkbox" name="logo_plain" value="1"<?= $settings['logo_plain'] ? ' checked' : '' ?>><span class="track"></span><span>خلفية شفافة للشعار</span></label>
            <?php if ($settings['logo'] !== ''): ?><label class="switch mt-1"><input type="checkbox" name="remove_logo" value="1"><span class="track"></span><span>حذف الشعار</span></label><?php endif; ?>
            <?= error_html('logo') ?>
          </div>
          <div class="field">
            <label for="hp-bg">خلفية الرأس</label>
            <input class="input" type="file" id="hp-bg" name="bg" accept="image/png,image/jpeg,image/webp">
            <?php if ($settings['bg'] !== ''): ?><label class="switch mt-1"><input type="checkbox" name="remove_bg" value="1"><span class="track"></span><span>حذف الخلفية</span></label><?php endif; ?>
            <?= error_html('bg') ?>
          </div>
        </div>

        <div class="field">
          <label for="hp-footer">نص التذييل</label>
          <textarea class="input" id="hp-footer" name="footer" rows="2" maxlength="300"><?= e($val('footer')) ?></textarea>
          <?= error_html('footer') ?>
        </div>

        <div class="hp-box">
          <label class="switch"><input type="checkbox" name="pay_on" value="1" data-hp-toggle="pay"<?= $settings['pay_on'] ? ' checked' : '' ?>><span class="track"></span><span><?= icon('wallet', 'icon-sm') ?>زر الدفع</span></label>
          <div class="hp-fields mt-2" data-hp-part="pay"<?= $settings['pay_on'] ? '' : ' hidden' ?>>
            <div class="field">
              <label for="hp-pay-label">نص الزر</label>
              <input class="input" id="hp-pay-label" name="pay_label" maxlength="40" value="<?= e($val('pay_label')) ?>">
              <?= error_html('pay_label') ?>
            </div>
            <div class="field">
              <label for="hp-pay-link">الرابط</label>
              <input class="input" id="hp-pay-link" name="pay_link" dir="ltr" maxlength="300" inputmode="url" value="<?= e($val('pay_link')) ?>">
              <?= error_html('pay_link') ?>
            </div>
            <div class="field">
              <label for="hp-pay-icon">أيقونة الزر</label>
              <div class="hp-file">
                <?php if ($settings['pay_icon'] !== ''): ?><span class="hp-logo-now"><?= upload_img($settings['pay_icon'], 'alt="" width="40" height="40"') ?></span><?php endif; ?>
                <input class="input" type="file" id="hp-pay-icon" name="pay_icon" accept="image/png,image/jpeg,image/webp">
              </div>
              <?php if ($settings['pay_icon'] !== ''): ?><label class="switch mt-1"><input type="checkbox" name="remove_pay_icon" value="1"><span class="track"></span><span>حذف الأيقونة</span></label><?php endif; ?>
              <?= error_html('pay_icon') ?>
            </div>
          </div>
        </div>

        <div class="hp-box">
          <label class="switch"><input type="checkbox" name="show_prices" value="1" data-hp-toggle="cards"<?= $settings['show_prices'] ? ' checked' : '' ?>><span class="track"></span><span><?= icon('credit-card', 'icon-sm') ?>البطاقات</span></label>
          <div class="hp-cards mt-2" data-hp-part="cards"<?= $settings['show_prices'] ? '' : ' hidden' ?>>
            <?php foreach ($cats as $cat): $cid = (string) $cat['id']; $cs = $settings['cards'][$cid] ?? ['on' => true, 'badge' => '', 'desc' => '']; ?>
            <div class="hp-card-row">
              <label class="switch"><input type="checkbox" name="cards[<?= e($cid) ?>][on]" value="1"<?= $cs['on'] ? ' checked' : '' ?>><span class="track"></span><span class="hp-card-name"><?= e($cat['name']) ?></span><span class="hp-card-price"><?= e(money($cat['price'])) ?></span></label>
              <input class="input input-sm" name="cards[<?= e($cid) ?>][badge]" maxlength="24" value="<?= e($cs['badge']) ?>" placeholder="الشارة" aria-label="الشارة">
              <input class="input input-sm" name="cards[<?= e($cid) ?>][desc]" maxlength="160" value="<?= e($cs['desc']) ?>" placeholder="الوصف" aria-label="الوصف">
            </div>
            <?php endforeach; ?>
            <?php if (!$cats): ?><p class="text-muted">لا توجد بطاقات تظهر في الهوتسبوت.</p><?php endif; ?>
            <?= error_html('cards') ?>
          </div>
        </div>

        <div class="hp-switches">
          <label class="switch"><input type="checkbox" name="show_ads" value="1"<?= $settings['show_ads'] ? ' checked' : '' ?>><span class="track"></span><span>الإعلانات</span></label>
        </div>
        <?= error_html('page') ?>
        <div class="hp-size" data-hp-size>
          <span>login.html <b data-size-login><?= e($kb($sizes['login'])) ?></b> / <?= (int) (HotspotPage::LOGIN_BUDGET / 1024) ?>KB</span>
          <span>المجلد <b data-size-folder><?= e($kb($sizes['folder'])) ?></b> / <?= (int) (HotspotPage::FOLDER_BUDGET / 1024) ?>KB</span>
        </div>
        <div class="form-actions"><button class="btn btn-primary"><?= icon('save') ?>حفظ</button></div>
      </div>
    </form>

    <div class="hp-stage">
      <div class="hp-stage-bar">
        <div class="segmented seg-sm hp-pages" data-hp-pages>
          <button type="button" class="is-active" data-page="login">الدخول</button>
          <button type="button" data-page="alogin">بعد الدخول</button>
          <button type="button" data-page="status">الحالة</button>
          <button type="button" data-page="logout">الخروج</button>
          <button type="button" data-page="error">الخطأ</button>
        </div>
        <button type="button" class="btn btn-sm" data-hp-ready-all><?= icon('layout-grid') ?>كل الصفحات</button>
      </div>
      <div class="hp-phone"><div class="hp-screen"><iframe title="المعاينة" sandbox="allow-scripts" data-hp-frame srcdoc="<?= e($previewHtml) ?>"></iframe></div></div>
    </div>
  </div>
</div>

<div class="tab-panel<?= $isReady ? '' : ' is-active' ?>" data-tab-panel="custom">
  <div class="hp-grid">
    <div class="stack">
      <form class="panel" method="post" action="<?= e(url('/hotspot/page/custom')) ?>" enctype="multipart/form-data" data-hp-upload
        data-max-files="<?= (int) $uploadLimits['files'] ?>" data-max-bytes="<?= (int) $uploadLimits['bytes'] ?>">
        <?= csrf_field() ?>
        <div class="panel-head"><h2><?= icon('file-code-2') ?>صفحتي</h2>
          <?php if ($folderFiles): ?>
          <div class="panel-tools">
            <a class="btn btn-sm" href="<?= e(url('/hotspot/page/custom/zip/orig')) ?>"><?= icon('download') ?>الأصلية</a>
            <?php if ($hasCustom): ?><a class="btn btn-sm" href="<?= e(url('/hotspot/page/custom/zip/linked')) ?>"><?= icon('download') ?>المربوطة</a><?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
        <div class="panel-body">
          <?php if ($hasCustom): ?>
          <dl class="kv">
            <dt>الملف</dt><dd><span class="mono text-sm"><?= e((string) $custom['original_name']) ?></span> · <?= e(number_format(strlen((string) $custom['original']) / 1024, 1)) ?>KB</dd>
            <dt>المصدر</dt><dd><?= $custom['original_from'] === 'upload' ? 'رفع' : e((string) $custom['original_from']) ?> · <?= e(time_ago((string) ($custom['updated_at'] ?? $custom['created_at']))) ?></dd>
          </dl>
          <div class="hp-detect">
            <?= $chk((bool) $detect['form'], 'نموذج الدخول') ?>
            <?= $chk((bool) $detect['code'] || !empty($selectors['code']), 'حقل الكود') ?>
            <?= $chk((bool) $detect['password'], 'كلمة المرور') ?>
            <?= $chk((bool) $detect['submit'] || !empty($selectors['submit']), 'زر الدخول') ?>
            <?php if ($detect['linked']): ?><span class="hp-chip is-warn"><?= icon('triangle-alert') ?>مربوطة يدوياً بـ SNHotspot.login</span><?php endif; ?>
          </div>
          <?php endif; ?>
          <div class="field">
            <label for="hp-files">ملفات الصفحة أو ملف zip</label>
            <label class="hp-drop" data-hp-drop>
              <input type="file" id="hp-files" name="files[]" multiple accept="<?= e($accept) ?>" required data-hp-files>
              <span class="hp-drop-icon" aria-hidden="true"><?= icon('cloud-upload') ?></span>
              <span class="hp-drop-text" data-hp-picked>login.html · status.html · alogin.html · logout.html · error.html · css · img · zip</span>
            </label>
            <input type="file" class="hp-folder-input" name="folder[]" multiple webkitdirectory tabindex="-1" aria-hidden="true" data-hp-folder>
            <?= error_html('files') ?><?= error_html('page') ?>
          </div>
          <div class="hp-progress" data-hp-progress hidden><div class="hp-progress-bar"><i data-hp-bar></i></div><span data-hp-count></span></div>
          <div class="form-actions">
            <button class="btn btn-primary" data-hp-send><?= icon('upload') ?>رفع</button>
            <button type="button" class="btn" data-hp-folder-open hidden><?= icon('folder') ?>مجلد</button>
          </div>
        </div>
      </form>

      <?php if ($folderFiles): ?>
      <div class="panel" data-hp-folder-list>
        <div class="panel-head">
          <h3><?= icon('folder') ?>المجلد <span class="sub">الملفات: <?= num(count($folderFiles)) ?> · <?= e($kb($folderBytes)) ?></span></h3>
          <div class="panel-tools">
            <?php if (array_filter(array_column($folderFiles, 'path'), [HotspotBundle::class, 'galleryPage'])): ?>
            <button type="button" class="btn btn-sm" data-hp-preview-all><?= icon('layout-grid') ?>معاينة الصفحات</button>
            <?php else: ?>
            <button type="button" class="btn btn-sm" data-hp-preview="<?= e((string) $folderFiles[0]['path']) ?>"><?= icon('eye') ?>معاينة</button>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/hotspot/page/custom/delete')) ?>" data-confirm="حذف صفحتي وكل ملفاتها من النظام؟ الأجهزة المنشورة عليها تبقى كما هي.">
              <?= csrf_field() ?><button class="btn btn-sm btn-ghost text-danger"><?= icon('trash-2') ?>حذف الكل</button>
            </form>
          </div>
        </div>
        <ul class="hp-files">
          <?php foreach ($folderFiles as $f): $role = (string) $f['role']; $isPage = isset(HotspotBundle::PAGES[(string) $f['path']]); $linked = $linkedPages[(string) $f['path']] ?? null; ?>
          <?php $dl = (int) $f['id'] > 0 ? url('/hotspot/page/custom/file/' . (int) $f['id']) : url('/hotspot/page/custom/download/orig'); ?>
          <li class="hp-file<?= $isPage ? ' is-page' : '' ?>" data-hp-file="<?= e((string) $f['path']) ?>" data-download="<?= e($dl) ?>" data-role="<?= e($roleLabel[$role] ?? '') ?>"<?= HotspotBundle::galleryPage((string) $f['path']) ? ' data-gallery' : '' ?>>
            <span class="hp-file-icon" aria-hidden="true"><?= icon($isPage || $role === 'page' ? 'file-code-2' : ($roleIcon[$role] ?? 'file-text')) ?></span>
            <span class="hp-file-main">
              <button type="button" class="hp-file-path mono" dir="ltr" data-hp-preview="<?= e((string) $f['path']) ?>"><?= e((string) $f['path']) ?></button>
              <span class="hp-file-meta"><?= e($roleLabel[$role] ?? '') ?> · <?= e($kb((int) $f['size'])) ?>
                <?php if ($linked === true): ?><span class="hp-chip is-ok"><?= icon('link') ?>مربوطة</span><?php elseif ($linked === false): ?><span class="hp-chip is-warn"><?= icon('link') ?>مربوطة يدوياً</span><?php endif; ?>
              </span>
            </span>
            <span class="hp-file-tools">
              <button type="button" class="btn btn-ghost btn-icon btn-sm" data-hp-preview="<?= e((string) $f['path']) ?>" title="معاينة" aria-label="معاينة <?= e((string) $f['path']) ?>"><?= icon('eye') ?></button>
              <a class="btn btn-ghost btn-icon btn-sm" href="<?= e($dl) ?>" title="تنزيل" aria-label="تنزيل <?= e((string) $f['path']) ?>"><?= icon('download') ?></a>
              <?php if ((int) $f['id'] > 0): ?>
              <form method="post" action="<?= e(url('/hotspot/page/custom/file/' . (int) $f['id'] . '/delete')) ?>" data-confirm="حذف <?= e((string) $f['path']) ?> من صفحتي؟">
                <?= csrf_field() ?><button class="btn btn-ghost btn-icon btn-sm text-danger" title="حذف" aria-label="حذف <?= e((string) $f['path']) ?>"><?= icon('trash-2') ?></button>
              </form>
              <?php endif; ?>
            </span>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php if (!$hasCustom || $missing || !empty($report['skipped']) || !empty($report['converted']) || !empty($report['login_from'])): ?>
        <div class="panel-body hp-notes">
          <?php if (!$hasCustom): ?><div class="hp-note is-warn"><?= icon('triangle-alert') ?><span>غير موجود:</span><code class="hp-ref" dir="ltr">login.html</code></div><?php endif; ?>
          <?php if ($hasCustom && !empty($report['login_from'])): ?><div class="hp-note"><?= icon('circle-check') ?><span>صفحة الدخول:</span><code class="hp-ref" dir="ltr"><?= e((string) $report['login_from']) ?></code></div><?php endif; ?>
          <?php if ($missing): ?>
          <div class="hp-note is-warn"><?= icon('triangle-alert') ?><span>غير موجودة في المجلد:</span>
            <?php foreach (array_slice(array_keys($missing), 0, 20) as $m): ?><code class="hp-ref" dir="ltr" title="<?= e(implode('، ', $missing[$m])) ?>"><?= e((string) $m) ?></code><?php endforeach; ?>
          </div>
          <?php endif; ?>
          <?php if (!empty($report['converted'])): ?>
          <div class="hp-note"><?= icon('circle-check') ?><span>حُوّلت إلى UTF-8:</span><?php foreach ((array) $report['converted'] as $c): ?><code class="hp-ref" dir="ltr"><?= e((string) $c) ?></code><?php endforeach; ?></div>
          <?php endif; ?>
          <?php if (!empty($report['skipped'])): ?>
          <details class="hp-report">
            <summary><?= icon('info') ?>لم تُحفظ <?= num(count((array) $report['skipped'])) ?></summary>
            <ul><?php foreach ((array) $report['skipped'] as $x): ?><li><code dir="ltr"><?= e((string) ($x[0] ?? '')) ?></code> <span><?= e((string) ($x[1] ?? '')) ?></span></li><?php endforeach; ?></ul>
          </details>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <form class="panel" method="post" action="<?= e(url('/hotspot/page/custom/read')) ?>">
        <?= csrf_field() ?>
        <div class="panel-head"><h3><?= icon('router') ?>من جهاز MikroTik</h3></div>
        <div class="panel-body">
          <div class="field">
            <label for="hp-read-router">جهاز MikroTik</label>
            <select class="input" id="hp-read-router" name="router">
              <?php foreach ($routers as $r): ?><option value="<?= (int) $r['id'] ?>"><?= e($r['name']) ?></option><?php endforeach; ?>
            </select>
            <?= error_html('router') ?>
          </div>
          <div class="form-actions"><button class="btn"<?= $routers ? '' : ' disabled' ?> data-confirm="قراءة مجلد صفحة الهوتسبوت من جهاز MikroTik بدل ملفات صفحتي الحالية؟" data-confirm-type="primary"><?= icon('cloud-download') ?>قراءة الصفحة</button></div>
        </div>
      </form>

      <?php if ($hasCustom): ?>
      <form class="panel" method="post" action="<?= e(url('/hotspot/page/custom/selectors')) ?>" data-hp-selectors>
        <?= csrf_field() ?>
        <div class="panel-head"><h3><?= icon('mouse-pointer-2') ?>الحقول</h3></div>
        <div class="panel-body">
          <?php foreach (['code' => 'حقل الكود', 'password' => 'كلمة المرور', 'submit' => 'زر الدخول', 'form' => 'نموذج الدخول'] as $k => $label): ?>
          <div class="hp-sel">
            <span class="hp-sel-label"><?= e($label) ?></span>
            <input type="hidden" name="<?= $k ?>" value="<?= e((string) ($selectors[$k] ?? '')) ?>" data-sel="<?= $k ?>">
            <code class="hp-sel-val" dir="ltr" data-sel-show="<?= $k ?>"><?= e((string) ($selectors[$k] ?? '')) ?: 'تلقائي' ?></code>
          </div>
          <?php endforeach; ?>
          <?= error_html('code') ?><?= error_html('submit') ?>
          <label class="switch mt-2"><input type="checkbox" name="show_ads" value="1"<?= !empty($customSettings['show_ads']) ? ' checked' : '' ?>><span class="track"></span><span>الإعلانات</span></label>
          <div class="form-actions">
            <button type="button" class="btn" data-hp-pick-open><?= icon('mouse-pointer-2') ?>تحديد بالنقر</button>
            <button class="btn btn-primary"><?= icon('save') ?>حفظ</button>
          </div>
        </div>
      </form>
      <?php endif; ?>
    </div>

    <div class="hp-stage">
      <?php if ($hasCustom): ?>
      <?php if (count($previewPages) > 1): ?>
      <div class="segmented seg-sm hp-pages" data-hp-custom-pages>
        <?php foreach ($previewPages as $i => $pg): ?><button type="button"<?= $i === 0 ? ' class="is-active"' : '' ?> data-page="<?= e($pg) ?>"><?= e($pageLabel[$pg]) ?></button><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="hp-steps" data-hp-steps hidden>
        <span class="hp-step" data-step="code"><i>1</i>حقل الكود</span>
        <span class="hp-step" data-step="submit"><i>2</i>زر الدخول</span>
        <button type="button" class="btn btn-sm btn-ghost" data-hp-pick-done><?= icon('check') ?>تم</button>
      </div>
      <div class="hp-phone"><div class="hp-screen">
        <iframe title="صفحتي" sandbox="allow-scripts" data-hp-picker data-preview="<?= e(url('/hotspot/page/custom/preview')) ?>"
          data-source="<?= e(url('/hotspot/page/custom/source')) ?>" data-start="<?= e(url('/hotspot/page/pick/start')) ?>" data-state="<?= e(url('/hotspot/page/pick/state')) ?>"></iframe>
      </div></div>
      <?php else: ?>
      <div class="hp-phone hp-phone-empty"><div class="hp-screen"><div class="empty"><?= icon('file-code-2') ?><div class="empty-title">login.html</div></div></div></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<dialog class="modal modal-lg hp-pv" id="m-hp-preview" data-hp-preview-dialog data-url="<?= e(url('/hotspot/page/custom/preview')) ?>" aria-labelledby="hp-pv-title">
  <div class="modal-head">
    <h3 id="hp-pv-title"><?= icon('eye') ?><span class="hp-pv-name" data-hp-pv-name></span><span class="hp-pv-meta" data-hp-pv-meta></span></h3>
    <button type="button" class="btn btn-sm btn-ghost" data-hp-pv-all aria-label="كل الصفحات" hidden><?= icon('layout-grid') ?><span class="hp-pv-all-text">كل الصفحات</span></button>
    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="إغلاق"><?= icon('x') ?></button>
  </div>
  <div class="modal-body hp-pv-body" data-hp-pv-body></div>
  <div class="modal-foot hp-pv-foot">
    <button type="button" class="btn btn-sm" data-hp-pv-prev aria-label="الملف السابق"><?= icon('chevron-right') ?>السابق</button>
    <span class="hp-pv-mid"><span class="hp-pv-count" data-hp-pv-count></span><a class="btn btn-sm btn-ghost" href="#" data-hp-pv-download><?= icon('download') ?>تنزيل</a></span>
    <button type="button" class="btn btn-sm" data-hp-pv-next aria-label="الملف التالي">التالي<?= icon('chevron-left') ?></button>
  </div>
</dialog>

<form class="panel mt-3" method="post" action="<?= e(url('/hotspot/page/deploy')) ?>" data-bulk-scope>
  <?= csrf_field() ?>
  <input type="hidden" name="mode" value="<?= e($tab) ?>" data-hp-mode>
  <div class="panel-head">
    <h2><?= icon('router') ?>أجهزة MikroTik</h2>
    <div class="panel-tools">
      <button class="btn btn-primary btn-sm" data-confirm="استبدال صفحة الهوتسبوت على أجهزة MikroTik المحددة (أو كلها)؟" data-confirm-type="primary"><?= icon('cloud-upload') ?>نشر</button>
      <button class="btn btn-sm" formaction="<?= e(url('/hotspot/page/restore')) ?>" data-confirm="إرجاع صفحة الهوتسبوت السابقة على أجهزة MikroTik المحددة (أو كلها)؟"><?= icon('undo-2') ?>استرجاع</button>
    </div>
  </div>
  <?= error_html('routers') ?><?= error_html('panel') ?>
  <?php if (!$routers): ?>
    <div class="empty"><?= icon('router') ?><div class="empty-title">لا توجد أجهزة MikroTik</div></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th class="w-check"><input type="checkbox" data-select-all title="تحديد الكل"></th><th>جهاز MikroTik</th><th>الصفحة</th><th>المجلد</th><th>آخر عملية</th></tr></thead>
      <tbody>
      <?php foreach ($routers as $r): ?>
        <tr<?= $r['is_active'] ? '' : ' class="is-muted"' ?>>
          <td class="w-check"><input type="checkbox" name="routers[]" value="<?= (int) $r['id'] ?>" data-row-check<?= $r['is_active'] ? '' : ' disabled' ?>></td>
          <td><div class="flex items-center gap-2"><span class="status-dot <?= $r['status'] === 'online' ? 'is-online' : ($r['status'] === 'offline' ? 'is-offline' : 'is-unknown') ?>"></span><span class="cell-title"><?= e($r['name']) ?></span></div></td>
          <td><?= $r['d_mode'] && $r['d_status'] === 'deployed' ? e($modeLabel[$r['d_mode']] ?? '') : '<span class="text-muted">—</span>' ?></td>
          <td><span class="mono text-sm"><?= e((string) ($r['d_dir'] ?? '')) ?: '—' ?></span></td>
          <td class="text-sm">
            <?php if ($r['d_status']): [$lbl, $cls] = $stateBadge[$r['d_status']] ?? ['', 'badge-outline']; ?>
              <span class="badge <?= $cls ?>"><?= e($lbl) ?></span> <span class="text-muted"><?= e(time_ago((string) ($r['d_restored'] ?: $r['d_at']))) ?></span>
              <?php if ($r['d_status'] === 'failed' || str_starts_with((string) $r['d_message'], 'تعذّر')): ?><div class="hp-why"><?= e((string) $r['d_message']) ?></div><?php endif; ?>
            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</form>
