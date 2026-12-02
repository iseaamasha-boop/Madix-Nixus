<?php

use Guard\Services\Commands;
use Guard\Services\Format;

$id = (int) $device['id'];
$active = $device['state'] === 'active';
$mode = $device['reported_mode'] ?? 'normal';
$modeNames = ['normal' => 'الوضع العادي', 'guard' => 'وضع الحراسة', 'silent' => 'وضع السرقة الصامت', 'lost' => 'وضع السرقة الظاهر'];
$modeClass = ['normal' => 'ok', 'guard' => 'warn', 'silent' => 'danger', 'lost' => 'danger'][$mode] ?? 'ok';
$cmd = static function (string $label, string $type, array $fields = [], string $class = '', string $confirm = '') use ($csrf, $id): string {
    $h = '<form method="post" action="/devices/' . $id . '/command" data-ajax' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>'
        . '<input type="hidden" name="_csrf" value="' . e($csrf) . '"><input type="hidden" name="type" value="' . e($type) . '">';
    foreach ($fields as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    return $h . '<button class="btn ' . $class . '" type="submit">' . e($label) . '</button></form>';
};
$check = static function (string $label, ?bool $ok, string $hint = ''): string {
    $mark = $ok === null ? '<span class="mark no">?</span>' : ($ok ? '<span class="mark yes">✓</span>' : '<span class="mark no">!</span>');
    return '<li>' . $mark . '<span>' . e($label) . ($hint !== '' && $ok === false ? ' <small>— ' . e($hint) . '</small>' : '') . '</span></li>';
};
$perm = $status['permissions'] ?? [];
$statusNames = Commands::STATUS_NAMES;
$statusClass = ['done' => 'ok', 'failed' => 'danger', 'expired' => '', 'cancelled' => '', 'pending' => 'warn', 'sent' => 'primary', 'received' => 'primary'];
?>
<div class="page-head">
  <h1><?= e($device['name']) ?></h1>
  <?php if ($active): ?><span class="badge <?= $modeClass ?>"><span class="dot"></span><span data-live="mode"><?= e($modeNames[$mode] ?? $mode) ?></span></span>
  <?php elseif ($device['state'] === 'pending'): ?><span class="badge warn">بانتظار الربط</span>
  <?php else: ?><span class="badge">ملغى</span><?php endif ?>
  <div class="actions">
    <?php if ($device['state'] !== 'revoked'): ?>
    <form method="post" action="/devices/<?= $id ?>/pair"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn" type="submit"><?= $active ? 'إعادة الربط بجوال جديد' : 'رمز ربط جديد' ?></button></form>
    <?php endif ?>
  </div>
</div>

<?php if ($pair): ?>
<section class="card" id="pair" aria-labelledby="pair-title">
  <div class="card-head"><h2 id="pair-title">ربط الجوال</h2><span class="end badge warn">ينتهي خلال <span data-expires="<?= (int) $pair['exp'] ?>"></span></span></div>
  <div class="pair-box">
    <div class="qr" data-qr="<?= e($pairLink) ?>" aria-label="رمز QR للربط"></div>
    <div>
      <p>رمز الربط:</p>
      <p class="code-big"><?= e(substr($pair['code'], 0, 4) . '-' . substr($pair['code'], 4)) ?></p>
      <ol class="steps">
        <li>على الجوال الثاني نزّل التطبيق<?php if ($apk): ?> من <a href="/app"><?= e($app->url('app')) ?></a><?php endif ?> وثبّته.</li>
        <li>امسح رمز QR بكاميرا الجوال (يفتح التطبيق مباشرة)، أو افتح التطبيق واكتب الرمز.</li>
        <li>عنوان الخادم في التطبيق: <code><?= e($app->config->baseUrl()) ?></code></li>
        <li>بعد الربط فعّل صلاحية «مالك الجهاز» كما يشرح التطبيق.</li>
      </ol>
      <button class="btn small" type="button" data-copy="<?= e($pair['code']) ?>">نسخ الرمز</button>
    </div>
  </div>
</section>
<?php elseif ($device['state'] === 'pending'): ?>
<section class="card"><p>الجهاز بانتظار الربط. اضغط «رمز ربط جديد» لعرض رمز QR.</p></section>
<?php endif ?>

<?php if ($active || $device['state'] === 'revoked'): ?>
<div class="device-layout" style="margin-top:1rem">
  <div>
    <section class="card" aria-labelledby="map-title">
      <div class="card-head">
        <h2 id="map-title">الخريطة والمسار</h2>
        <span class="end muted" data-live="last"><?= $device['last_lat'] !== null ? 'آخر موقع ' . e($format->ago(intdiv((int) $device['last_loc_t'], 1000))) : '' ?></span>
      </div>
      <div class="map-wrap">
        <div id="map" data-track="/devices/<?= $id ?>/track" data-hours="24" role="region" aria-label="خريطة الجهاز"></div>
        <div class="map-tools">
          <button class="btn small" type="button" data-hours="1">ساعة</button>
          <button class="btn small" type="button" data-hours="6">6 ساعات</button>
          <button class="btn small on" type="button" data-hours="24">يوم</button>
          <button class="btn small" type="button" data-hours="168">أسبوع</button>
          <button class="btn small" type="button" data-layer="sat">قمر صناعي</button>
          <button class="btn small" type="button" data-center>آخر موقع</button>
        </div>
        <?php if ($device['last_lat'] === null): ?><div class="map-empty"><p>لا توجد مواقع بعد.<br>تظهر هنا فور وصول أول موقع من الجوال.</p></div><?php endif ?>
      </div>
      <div class="live-line">
        <span>آخر اتصال: <b data-live="seen"><?= e($format->ago((int) $device['last_seen_at'])) ?></b></span>
        <span><b data-live="battery"><?= e(Format::battery($device['battery'], $device['charging'])) ?></b></span>
        <span>الشبكة: <b data-live="network"><?= e(Format::network($device['network'])) ?></b></span>
        <span><b data-live="tracking"><?= !empty($status['tracking']) ? 'تتبع مباشر كل ' . (int) $status['tracking'] . ' ث' : 'التتبع المباشر متوقف' ?></b></span>
        <span>النقاط: <b data-live="count">0</b></span>
      </div>
    </section>

    <section class="card" aria-labelledby="events-title">
      <h2 id="events-title">الأحداث</h2>
      <?php if (!$events): ?><p class="muted">لا توجد أحداث بعد.</p><?php else: ?>
      <ul class="timeline">
        <?php foreach ($events as $ev): $text = $app->events()->describe($ev, null, true); if ($text === null) { continue; } ?>
          <li><time><?= e($format->timeMs((int) $ev['t'], 'm-d H:i')) ?></time><span><?= e($text) ?></span></li>
        <?php endforeach ?>
      </ul>
      <?php endif ?>
    </section>

    <section class="card" aria-labelledby="photos-title">
      <h2 id="photos-title">الصور</h2>
      <?php if (!$photos): ?><p class="muted">لا توجد صور. تُلتقط تلقائياً عند محاولة فتح خاطئة، أو بأمر «صورة».</p><?php else: ?>
      <div class="photos">
        <?php foreach ($photos as $p): ?>
          <a href="/photos/<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><img src="/photos/<?= (int) $p['id'] ?>" alt="صورة <?= e($p['camera'] === 'front' ? 'أمامية' : 'خلفية') ?>" loading="lazy">
          <small><?= e(['intruder' => 'محاولة فتح', 'unlock' => 'فتح القفل', 'command' => 'بطلبك'][$p['reason']] ?? $p['reason']) ?> · <?= e($format->timeMs((int) $p['t'], 'm-d H:i')) ?></small></a>
        <?php endforeach ?>
      </div>
      <?php endif ?>
    </section>

    <section class="card" aria-labelledby="history-title">
      <h2 id="history-title">سجل الأوامر</h2>
      <?php if (!$history): ?><p class="muted">لم تُرسل أوامر بعد.</p><?php else: ?>
      <div class="table-wrap"><table>
        <thead><tr><th>الوقت</th><th>الأمر</th><th>الحالة</th><th>المصدر</th><th>النتيجة</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
          <tr>
            <td><?= e($format->time((int) $h['created_at'], 'm-d H:i')) ?></td>
            <td><?= e(Commands::label($h['type'])) ?><?php if ($h['type'] === 'mode' && isset($h['args']['mode'])): ?> <small>(<?= e($modeNames[$h['args']['mode']] ?? '') ?>)</small><?php endif ?></td>
            <td><span class="badge <?= $statusClass[$h['status']] ?? '' ?>"><?= e($statusNames[$h['status']] ?? $h['status']) ?></span></td>
            <td><?= e(['panel' => 'اللوحة', 'telegram' => 'تيليجرام', 'system' => 'النظام'][$h['source']] ?? $h['source']) ?></td>
            <td><small><?php
                $r = $h['result'];
                if ($h['status'] === 'failed') { echo e($format->commandError($r)); }
                elseif (isset($r['lat'], $r['lng'])) { echo '<a href="' . e(Format::mapLink((float) $r['lat'], (float) $r['lng'])) . '" target="_blank" rel="noopener">الموقع</a> ' . e(Format::accuracy($r['acc'] ?? null)); }
                elseif (isset($r['photo_id'])) { echo '<a href="/photos/' . (int) $r['photo_id'] . '" target="_blank" rel="noopener">الصورة</a>'; }
            ?></small></td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table></div>
      <?php endif ?>
    </section>
  </div>

  <div>
    <?php if ($active): ?>
    <section class="card" aria-labelledby="cmd-title">
      <div class="card-head"><h2 id="cmd-title">الأوامر</h2></div>
      <p class="muted" style="font-size:.88rem"><?= e($eta) ?></p>
      <div class="cmd-grid">
        <?= $cmd('📍 الموقع الآن', 'locate', [], 'primary') ?>
        <?= $cmd('🛰️ تتبع مباشر', 'track', ['interval' => 30]) ?>
        <?= $cmd('إيقاف التتبع', 'track', ['interval' => 0]) ?>
        <?= $cmd('🔊 صفارة دقيقة', 'alarm', ['seconds' => 60]) ?>
        <?= $cmd('إيقاف الصفارة', 'alarm', ['stop' => 1]) ?>
        <?= $cmd('🔒 قفل الشاشة', 'lock') ?>
        <?= $cmd('📷 صورة أمامية', 'photo', ['camera' => 'front']) ?>
        <?= $cmd('📷 صورة خلفية', 'photo', ['camera' => 'back']) ?>
        <?= $cmd('📡 معلومات الشبكة', 'info') ?>
        <?= $cmd('🔄 مزامنة', 'sync') ?>
      </div>

      <h3 style="margin-top:1.1rem">الأوضاع</h3>
      <div class="cmd-grid">
        <?= $cmd('🚨 سرقة صامت', 'mode', ['mode' => 'silent'], 'ghost-danger', 'تشغيل وضع السرقة الصامت؟ يتتبع الجوال بكثافة دون أي إشارة للسارق.') ?>
        <?= $cmd('⛔ سرقة ظاهر', 'mode', ['mode' => 'lost'], 'ghost-danger', 'تشغيل وضع السرقة الظاهر؟ ستظهر على الجوال شاشة «هذا الجوال مسروق» ويُقفل بالكامل.') ?>
        <?= $cmd('👁️ حراسة', 'mode', ['mode' => 'guard']) ?>
        <?= $cmd('✅ الوضع العادي', 'mode', ['mode' => 'normal']) ?>
      </div>

      <h3 style="margin-top:1.1rem">رسالة على شاشة القفل</h3>
      <form method="post" action="/devices/<?= $id ?>/command" data-ajax>
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="type" value="message">
        <div class="field"><input name="text" type="text" maxlength="200" placeholder="مثلاً: هذا الجوال مسروق، أعده مقابل مكافأة" aria-label="نص الرسالة"></div>
        <div class="field"><input name="number" type="tel" maxlength="20" value="<?= e((string) $app->settings()->get('contact_number', '')) ?>" placeholder="رقم للتواصل (اختياري)" aria-label="رقم التواصل" dir="ltr"></div>
        <div class="btns"><button class="btn" type="submit">إرسال الرسالة</button><button class="btn" type="submit" name="clear" value="1">إزالة الرسالة</button></div>
      </form>
    </section>

    <details class="danger-zone card" id="danger-cmds">
      <summary>أوامر الخطر (تحتاج رمز المالك)</summary>
      <?php if (!$ownerPinSet): ?><p class="flash error" style="margin-top:.8rem">حدّد رمز المالك أولاً من <a href="/settings#pins">الإعدادات</a>.</p><?php endif ?>
      <form method="post" action="/devices/<?= $id ?>/command" data-ajax data-reset style="margin-top:.9rem">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="type" value="passcode">
        <h3>تغيير رمز قفل الشاشة</h3>
        <div class="inline-form">
          <div class="field"><label for="pc-pin">رمز المالك</label><input id="pc-pin" name="pin" type="password" inputmode="numeric" autocomplete="off" required dir="ltr"></div>
          <div class="field"><label for="pc-new">الرمز الجديد للشاشة</label><input id="pc-new" name="new" type="text" inputmode="numeric" pattern="[0-9]{4,16}" autocomplete="off" required dir="ltr"></div>
          <button class="btn" type="submit">تغيير</button>
        </div>
      </form>
      <?php foreach ([['wipe_data', 'حذف البيانات الحساسة', 'يحذف بيانات التطبيقات المحددة في الإعدادات ويبقى التتبع يعمل.', 'حذف بيانات التطبيقات الحساسة؟'], ['wipe', 'المسح الكامل', 'يعيد الجوال لإعدادات المصنع ويتوقف التتبع. يبقى مقفلاً بحساب Google.', 'مسح الجوال بالكامل؟ لا يمكن التراجع.'], ['release', 'إلغاء صلاحية مالك الجهاز', 'للصيانة فقط: يزيل الحماية ليمكن حذف التطبيق.', 'إلغاء صلاحية مالك الجهاز؟ تتوقف الحماية من الحذف وإعادة الضبط.']] as [$type, $label, $hint, $confirm]): ?>
      <form method="post" action="/devices/<?= $id ?>/command" data-ajax data-reset data-confirm="<?= e($confirm) ?>" style="margin-top:.9rem">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="type" value="<?= e($type) ?>">
        <h3><?= e($label) ?></h3>
        <p class="muted" style="font-size:.86rem"><?= e($hint) ?></p>
        <div class="inline-form">
          <div class="field"><label for="pin-<?= e($type) ?>">رمز المالك</label><input id="pin-<?= e($type) ?>" name="pin" type="password" inputmode="numeric" autocomplete="off" required dir="ltr"></div>
          <button class="btn danger" type="submit"><?= e($label) ?></button>
        </div>
      </form>
      <?php endforeach ?>
    </details>
    <?php endif ?>

    <section class="card" aria-labelledby="prot-title">
      <h2 id="prot-title">حالة الحماية</h2>
      <?php if (!$status): ?><p class="muted">تظهر بعد أول مزامنة من الجوال.</p><?php else: ?>
      <ul class="checklist">
        <?= $check('صلاحية مالك الجهاز (Device Owner)', $status['device_owner'] ?? null, 'فعّلها بأمر ADB كما في التطبيق') ?>
        <?= $check('موانع الحماية مطبّقة', $status['hardening'] ?? null) ?>
        <?= $check('الموقع مفعّل', $status['location_enabled'] ?? null) ?>
        <?= $check('إذن الموقع في الخلفية', $perm['background_location'] ?? null) ?>
        <?= $check('إذن الكاميرا', $perm['camera'] ?? null) ?>
        <?= $check('أذونات الرسائل SMS', $perm['sms'] ?? null) ?>
        <?= $check('قفل شاشة برمز', $status['screen_secure'] ?? null, 'ضع رمزاً لقفل الشاشة') ?>
        <?= $check('تغيير الرمز عن بُعد جاهز', $status['reset_token'] ?? null, 'افتح قفل الجوال مرة بعد التثبيت') ?>
        <?= $check('مستثنى من توفير البطارية', $status['battery_exempt'] ?? null) ?>
        <?= $check('إشعارات Firebase', !empty($device['fcm_token']) ? true : ($app->fcm()->configured() ? false : null), 'لم يسجّل الجوال بعد') ?>
      </ul>
      <dl class="kv" style="margin-top:.9rem">
        <dt>الجهاز</dt><dd><?= e(trim(($device['manufacturer'] ?? '') . ' ' . ($device['model'] ?? ''))) ?> · Android <?= e($device['android'] ?? '?') ?></dd>
        <dt>التطبيق</dt><dd><?= e($device['app_version'] ?? '—') ?></dd>
        <dt>الشريحة</dt><dd><?php
            $sims = $status['sims'] ?? null;
            if ($sims === null) { echo '—'; }
            elseif (!$sims) { echo '<span class="badge danger">لا توجد شريحة</span>'; }
            else { echo e(implode('، ', array_map(static fn ($s) => trim(($s['carrier'] ?? '?') . ' ' . ($s['number'] ?? '')), $sims))); }
        ?></dd>
        <dt>آخر عنوان</dt><dd><code><?= e($device['last_ip'] ?? '—') ?></code></dd>
        <dt>تاريخ الربط</dt><dd><?= e($format->time((int) $device['paired_at'])) ?></dd>
      </dl>
      <?php endif ?>
    </section>

    <section class="card" id="settings" aria-labelledby="settings-title">
      <h2 id="settings-title">إعدادات الجهاز</h2>
      <form method="post" action="/devices/<?= $id ?>/settings">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <div class="field"><label for="s-name">الاسم</label><input id="s-name" name="name" type="text" maxlength="80" value="<?= e($device['name']) ?>"></div>
        <div class="grid grid-2" style="gap:.6rem">
          <div class="field"><label for="s-in">إرسال الموقع عادةً كل (دقيقة)</label><input id="s-in" name="interval_normal_min" type="number" min="5" max="60" value="<?= (int) round($settings['interval_normal'] / 60) ?>"></div>
          <div class="field"><label for="s-il">التتبع المباشر كل (ثانية)</label><input id="s-il" name="interval_live" type="number" min="10" max="300" value="<?= (int) $settings['interval_live'] ?>"></div>
          <div class="field"><label for="s-ip">صورة الدخيل بعد محاولات خاطئة</label><input id="s-ip" name="intruder_photo_after" type="number" min="0" max="10" value="<?= (int) $settings['intruder_photo_after'] ?>"><div class="hint">0 = بلا تصوير</div></div>
          <div class="field"><label for="s-si">SMS بالموقع في وضع السرقة كل (دقيقة)</label><input id="s-si" name="sms_interval_stolen" type="number" min="0" max="240" value="<?= (int) $settings['sms_interval_stolen'] ?>"><div class="hint">عند انقطاع الإنترنت فقط · 0 = إيقاف</div></div>
          <div class="field"><label for="s-sc">أقصى عدد رسائل SMS يومياً</label><input id="s-sc" name="sms_daily_cap" type="number" min="0" max="100" value="<?= (int) $settings['sms_daily_cap'] ?>"></div>
          <div class="field"><label for="s-st">تنبيه الغياب بعد (ساعة)</label><input id="s-st" name="stale_hours" type="number" min="1" max="168" value="<?= (int) $settings['stale_hours'] ?>"><div class="hint">في وضع السرقة: بعد 15 دقيقة</div></div>
        </div>
        <div class="field"><label class="check"><input type="checkbox" name="auto_silent_on_sim_change" value="1" <?= $settings['auto_silent_on_sim_change'] ? 'checked' : '' ?>>وضع السرقة الصامت تلقائياً عند تغيير الشريحة</label></div>
        <div class="field"><label class="check"><input type="checkbox" name="sms_alerts" value="1" <?= $settings['sms_alerts'] ? 'checked' : '' ?>>تنبيهات SMS للأرقام الموثوقة</label></div>
        <div class="field"><label class="check"><input type="checkbox" name="hardening" value="1" <?= $settings['hardening'] ? 'checked' : '' ?>>موانع الحماية (الطيران، الوضع الآمن، إعادة الضبط، إطفاء الموقع)</label></div>
        <div class="field"><label class="check"><input type="checkbox" name="block_adb" value="1" <?= $settings['block_adb'] ? 'checked' : '' ?>>منع وضع المطوّر وADB</label></div>
        <div class="field"><label for="s-wp">تطبيقات «حذف البيانات الحساسة» (سطر لكل حزمة)</label><textarea id="s-wp" name="wipe_packages" dir="ltr" rows="5"><?= e(implode("\n", $settings['wipe_packages'])) ?></textarea></div>
        <div class="field"><label for="s-frp">معرّف حساب Google لحماية FRP (اختياري، Android 11+)</label><input id="s-frp" name="frp_accounts" type="text" dir="ltr" value="<?= e(implode(', ', $settings['frp_accounts'])) ?>"><div class="hint">رقم معرّف الحساب، ليُطلب حسابك بعد أي إعادة ضبط من وضع الاسترداد.</div></div>
        <button class="btn primary" type="submit">حفظ الإعدادات</button>
      </form>
    </section>

  </div>
</div>
<?php endif ?>

<details class="danger-zone card" id="danger" style="margin-top:1rem">
      <summary>إدارة الربط</summary>
      <?php if ($device['state'] === 'active'): ?>
      <form method="post" action="/devices/<?= $id ?>/revoke" style="margin-top:.8rem">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <p class="muted">إلغاء الربط يمنع هذا التطبيق من الاتصال بالخادم. اكتب اسم الجهاز للتأكيد.</p>
        <div class="inline-form"><div class="field"><input name="confirm" type="text" placeholder="<?= e($device['name']) ?>" aria-label="اسم الجهاز للتأكيد"></div><button class="btn danger" type="submit">إلغاء الربط</button></div>
      </form>
      <?php else: ?>
      <form method="post" action="/devices/<?= $id ?>/delete" style="margin-top:.8rem">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <p class="muted">حذف الجهاز يمسح كل مواقعه وأحداثه وصوره من الخادم. اكتب اسم الجهاز للتأكيد.</p>
        <div class="inline-form"><div class="field"><input name="confirm" type="text" placeholder="<?= e($device['name']) ?>" aria-label="اسم الجهاز للتأكيد"></div><button class="btn danger" type="submit">حذف نهائي</button></div>
      </form>
      <?php endif ?>
</details>
