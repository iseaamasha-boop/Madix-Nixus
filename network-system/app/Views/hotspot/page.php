<?php
/**
 * صفحة الهوتسبوت على أجهزة MikroTik: «صفحة جاهزة» و«صفحتي»، والنشر والاسترجاع على كل الأجهزة.
 * @var App\Core\View $v @var array $routers @var array $settings @var ?array $ready @var ?array $custom @var array $sizes
 * @var array $customSettings @var ?array $detect @var array $selectors @var string $tab @var string $panel @var string $sdkName @var string $previewHtml
 */
use App\Services\HotspotPage;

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
      <div class="panel-head"><h2><?= icon('palette') ?>القالب</h2></div>
      <div class="panel-body">
        <div class="hp-templates" role="radiogroup" aria-label="القالب">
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
            <label for="hp-wa">واتساب</label>
            <input class="input" id="hp-wa" name="whatsapp" inputmode="tel" dir="ltr" maxlength="25" value="<?= e($val('whatsapp')) ?>">
            <?= error_html('whatsapp') ?>
          </div>
        </div>

        <div class="field">
          <span class="field-label">اللون</span>
          <div class="hp-colors" role="radiogroup" aria-label="اللون">
            <?php foreach (HotspotPage::COLORS as $c): ?>
            <label class="hp-color" style="--c:<?= e($c) ?>"><input type="radio" name="color" value="<?= e($c) ?>"<?= $settings['color'] === $c ? ' checked' : '' ?>><span></span></label>
            <?php endforeach; ?>
            <label class="hp-color hp-color-any" title="لون آخر"><input type="color" name="color_any" value="<?= e($settings['color']) ?>" data-hp-color-any><span><?= icon('palette', 'icon-sm') ?></span></label>
          </div>
        </div>

        <div class="hp-fields">
          <div class="field">
            <label for="hp-logo">الشعار</label>
            <div class="hp-file">
              <?php if ($settings['logo'] !== ''): ?><span class="hp-logo-now"><?= upload_img($settings['logo'], 'alt="" width="40" height="40"') ?></span><?php endif; ?>
              <input class="input" type="file" id="hp-logo" name="logo" accept="image/png,image/jpeg,image/webp">
            </div>
            <?php if ($settings['logo'] !== ''): ?><label class="switch mt-1"><input type="checkbox" name="remove_logo" value="1"><span class="track"></span><span>حذف الشعار</span></label><?php endif; ?>
            <?= error_html('logo') ?>
          </div>
          <div class="field" data-hp-bg<?= $settings['template'] === 'photo' ? '' : ' hidden' ?>>
            <label for="hp-bg">الخلفية</label>
            <input class="input" type="file" id="hp-bg" name="bg" accept="image/png,image/jpeg,image/webp">
            <?php if ($settings['bg'] !== ''): ?><label class="switch mt-1"><input type="checkbox" name="remove_bg" value="1"><span class="track"></span><span>حذف الخلفية</span></label><?php endif; ?>
            <?= error_html('bg') ?>
          </div>
        </div>

        <div class="hp-switches">
          <label class="switch"><input type="checkbox" name="show_prices" value="1"<?= $settings['show_prices'] ? ' checked' : '' ?>><span class="track"></span><span>الأسعار</span></label>
          <label class="switch"><input type="checkbox" name="show_ads" value="1"<?= $settings['show_ads'] ? ' checked' : '' ?>><span class="track"></span><span>الإعلانات</span></label>
        </div>
        <?= error_html('page') ?>
        <div class="hp-size" data-hp-size>
          <span>login.html <b data-size-login><?= e($kb($sizes['login'])) ?></b> / 30KB</span>
          <span>المجلد <b data-size-folder><?= e($kb($sizes['folder'])) ?></b> / 120KB</span>
        </div>
        <div class="form-actions"><button class="btn btn-primary"><?= icon('save') ?>حفظ</button></div>
      </div>
    </form>

    <div class="hp-stage">
      <div class="segmented seg-sm hp-pages" data-hp-pages>
        <button type="button" class="is-active" data-page="login">الدخول</button>
        <button type="button" data-page="alogin">بعد الدخول</button>
        <button type="button" data-page="status">الحالة</button>
        <button type="button" data-page="logout">الخروج</button>
        <button type="button" data-page="error">الخطأ</button>
      </div>
      <div class="hp-phone"><div class="hp-screen"><iframe title="المعاينة" sandbox="allow-scripts" data-hp-frame srcdoc="<?= e($previewHtml) ?>"></iframe></div></div>
    </div>
  </div>
</div>

<div class="tab-panel<?= $isReady ? '' : ' is-active' ?>" data-tab-panel="custom">
  <div class="hp-grid">
    <div class="stack">
      <form class="panel" method="post" action="<?= e(url('/hotspot/page/custom')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="panel-head"><h2><?= icon('file-code-2') ?>صفحتي</h2>
          <?php if ($hasCustom): ?>
          <div class="panel-tools">
            <a class="btn btn-sm" href="<?= e(url('/hotspot/page/custom/download/orig')) ?>"><?= icon('download') ?>الأصل</a>
            <a class="btn btn-sm" href="<?= e(url('/hotspot/page/custom/download/linked')) ?>"><?= icon('download') ?>المربوطة</a>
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
            <label for="hp-page-file">login.html</label>
            <input class="input" type="file" id="hp-page-file" name="page" accept=".html,.htm,text/html" required>
            <?= error_html('page') ?>
          </div>
          <div class="form-actions"><button class="btn btn-primary"><?= icon('upload') ?>رفع</button></div>
        </div>
      </form>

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
          <div class="form-actions"><button class="btn"<?= $routers ? '' : ' disabled' ?>><?= icon('cloud-download') ?>قراءة login.html</button></div>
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
      <div class="hp-steps" data-hp-steps hidden>
        <span class="hp-step" data-step="code"><i>1</i>حقل الكود</span>
        <span class="hp-step" data-step="submit"><i>2</i>زر الدخول</span>
        <button type="button" class="btn btn-sm btn-ghost" data-hp-pick-done><?= icon('check') ?>تم</button>
      </div>
      <div class="hp-phone"><div class="hp-screen">
        <iframe title="صفحتي" sandbox="allow-forms" data-hp-picker
          data-source="<?= e(url('/hotspot/page/custom/source')) ?>" data-start="<?= e(url('/hotspot/page/pick/start')) ?>" data-state="<?= e(url('/hotspot/page/pick/state')) ?>"></iframe>
      </div></div>
      <?php else: ?>
      <div class="hp-phone hp-phone-empty"><div class="hp-screen"><div class="empty"><?= icon('file-code-2') ?><div class="empty-title">login.html</div></div></div></div>
      <?php endif; ?>
    </div>
  </div>
</div>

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
