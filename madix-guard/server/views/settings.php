<?php
$field = static fn (string $name, string $label, string $value = '', string $type = 'text', array $attrs = []): string =>
    '<div class="field"><label for="f-' . e($name) . '">' . e($label) . '</label><input id="f-' . e($name) . '" name="' . e($name) . '" type="' . e($type) . '" value="' . e($value) . '"'
    . implode('', array_map(static fn ($k, $v) => ' ' . e($k) . '="' . e((string) $v) . '"', array_keys($attrs), $attrs)) . '></div>';
$hidden = '<input type="hidden" name="_csrf" value="' . e($csrf) . '">';
?>
<div class="page-head"><h1>الإعدادات</h1></div>

<div class="grid grid-2">
  <section class="card" id="pins" aria-labelledby="pins-title">
    <h2 id="pins-title">رموز الحماية</h2>
    <p class="muted">رمز المالك لأوامر الخطر وللخروج من شاشة وضع السرقة على الجوال. رمز الرسائل لأوامر SMS. يصل الجوال منهما بصمة مشفرة فقط.</p>
    <form method="post" action="/settings/pins" autocomplete="off">
      <?= $hidden ?>
      <h3>رمز المالك <?= $ownerPinSet ? '<span class="badge ok">محدد</span>' : '<span class="badge warn">غير محدد</span>' ?></h3>
      <?php if ($ownerPinSet): ?><?= $field('owner_pin_current', 'رمز المالك الحالي', '', 'password', ['inputmode' => 'numeric', 'dir' => 'ltr']) ?><?php endif ?>
      <div class="grid grid-2" style="gap:.6rem">
        <?= $field('owner_pin', 'رمز المالك الجديد (6–16 رقماً)', '', 'password', ['inputmode' => 'numeric', 'dir' => 'ltr', 'pattern' => '[0-9٠-٩]{6,16}']) ?>
        <?= $field('owner_pin_confirm', 'تأكيد رمز المالك', '', 'password', ['inputmode' => 'numeric', 'dir' => 'ltr']) ?>
      </div>
      <h3>رمز الرسائل SMS <?= $smsCodeSet ? '<span class="badge ok">محدد</span>' : '<span class="badge warn">غير محدد</span>' ?></h3>
      <?= $field('sms_code', 'رمز الرسائل الجديد (4–12 رقماً، مختلف عن رمز المالك)', '', 'password', ['inputmode' => 'numeric', 'dir' => 'ltr', 'pattern' => '[0-9٠-٩]{4,12}']) ?>
      <button class="btn primary" type="submit">حفظ الرموز</button>
    </form>
  </section>

  <section class="card" id="alerts" aria-labelledby="alerts-title">
    <h2 id="alerts-title">التنبيهات وشاشة القفل</h2>
    <form method="post" action="/settings/alerts">
      <?= $hidden ?>
      <div class="field">
        <label for="f-trusted">الأرقام الموثوقة (سطر لكل رقم، حتى 5)</label>
        <textarea id="f-trusted" name="trusted_numbers" dir="ltr" rows="3" placeholder="+970599000000"><?= e($trusted) ?></textarea>
        <div class="hint">يرسل لها الجوال SMS عند تغيير الشريحة (من شريحة السارق)، وعند البطارية الحرجة في وضع السرقة.</div>
      </div>
      <?= $field('lock_message', 'رسالة شاشة القفل في وضع السرقة', $lockMessage, 'text', ['maxlength' => 200, 'placeholder' => 'هذا الجوال مسروق ومراقب. أعده مقابل مكافأة.']) ?>
      <?= $field('contact_number', 'رقم التواصل الظاهر على الشاشة', $contactNumber, 'tel', ['dir' => 'ltr', 'maxlength' => 20]) ?>
      <?= $field('sms_prefix', 'بادئة أوامر SMS', $smsPrefix, 'text', ['dir' => 'ltr', 'maxlength' => 6]) ?>
      <button class="btn primary" type="submit">حفظ</button>
    </form>
  </section>

  <section class="card" id="telegram" aria-labelledby="tg-title">
    <div class="card-head"><h2 id="tg-title">تيليجرام</h2><span class="end"><?= $telegram ? '<span class="badge ok">متصل' . (is_array($bot) ? ' · @' . e($bot['username'] ?? '') : '') . '</span>' : '<span class="badge warn">غير متصل</span>' ?></span></div>
    <?php if (!$telegram): ?>
      <ol class="steps">
        <li>افتح <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> في تيليجرام وأرسل <code>/newbot</code>.</li>
        <li>اختر اسماً للبوت، وانسخ الرمز الذي يعطيك إياه.</li>
        <li>الصقه هنا. يضبط الخادم الـ Webhook وقائمة الأوامر تلقائياً.</li>
      </ol>
      <form method="post" action="/settings/telegram" autocomplete="off">
        <?= $hidden ?>
        <?= $field('token', 'رمز البوت', '', 'password', ['dir' => 'ltr', 'required' => 'required', 'placeholder' => '123456789:AA...']) ?>
        <button class="btn primary" type="submit">ربط البوت</button>
      </form>
    <?php else: ?>
      <?php if ($link): ?>
        <div class="pair-box" style="margin-bottom:1rem">
          <?php if (!empty($link['url'])): ?><div class="qr" data-qr="<?= e($link['url']) ?>"></div><?php endif ?>
          <div>
            <p>افتح الرابط من حسابك في تيليجرام واضغط «Start»، أو أرسل للبوت:</p>
            <p class="code-big" style="font-size:1.3rem">/start <?= e($link['code']) ?></p>
            <?php if (!empty($link['url'])): ?><p><a class="btn primary" href="<?= e($link['url']) ?>" target="_blank" rel="noopener">فتح البوت وربط المحادثة</a></p><?php endif ?>
            <p class="muted">صالح لمدة <span data-expires="<?= (int) $link['exp'] ?>"></span></p>
          </div>
        </div>
      <?php endif ?>
      <h3>المحادثات المربوطة</h3>
      <?php if (!$chats): ?><p class="muted">لا توجد محادثة مربوطة. أنشئ رمز ربط.</p><?php else: ?>
        <ul class="timeline">
        <?php foreach ($chats as $c): ?>
          <li><span><?= e($c['title'] ?: (string) $c['chat_id']) ?> <small class="mono"><?= e((string) $c['chat_id']) ?></small></span>
            <form method="post" action="/settings/telegram-unlink" style="margin-inline-start:auto" data-confirm="إلغاء ربط هذه المحادثة؟"><?= $hidden ?><input type="hidden" name="chat" value="<?= (int) $c['id'] ?>"><button class="btn small" type="submit">إلغاء الربط</button></form></li>
        <?php endforeach ?>
        </ul>
      <?php endif ?>
      <div class="btns" style="margin-top:.8rem">
        <form method="post" action="/settings/telegram-link"><?= $hidden ?><button class="btn primary" type="submit">رمز ربط محادثة</button></form>
        <form method="post" action="/settings/telegram-test"><?= $hidden ?><button class="btn" type="submit">رسالة تجربة</button></form>
        <form method="post" action="/settings/telegram-off" data-confirm="فصل البوت وإلغاء ربط كل المحادثات؟"><?= $hidden ?><button class="btn ghost-danger" type="submit">فصل البوت</button></form>
      </div>
    <?php endif ?>
  </section>

  <section class="card" id="firebase" aria-labelledby="fb-title">
    <div class="card-head"><h2 id="fb-title">Firebase (اختياري)</h2><span class="end"><?= $firebaseReady ? '<span class="badge ok">جاهز</span>' : '<span class="badge">غير مفعّل</span>' ?></span></div>
    <p class="muted">بدونه تصل الأوامر في المزامنة التالية (كل 15 دقيقة عادةً، وكل 30 ثانية في وضع السرقة). معه تصل فوراً.</p>
    <details>
      <summary>طريقة الإعداد</summary>
      <ol class="steps">
        <li>أنشئ مشروعاً في <a href="https://console.firebase.google.com" target="_blank" rel="noopener">Firebase Console</a>.</li>
        <li>أضف تطبيق Android باسم الحزمة <code>org.madix.guard</code>، ثم انسخ من ملف google-services.json القيم: api_key وmobilesdk_app_id وproject_id وproject_number.</li>
        <li>من «إعدادات المشروع ← حسابات الخدمة» أنشئ مفتاحاً خاصاً جديداً (JSON) والصق محتواه هنا.</li>
      </ol>
    </details>
    <form method="post" action="/settings/firebase" autocomplete="off">
      <?= $hidden ?>
      <div class="grid grid-2" style="gap:.6rem">
        <?= $field('api_key', 'API key', (string) ($firebase['api_key'] ?? ''), 'text', ['dir' => 'ltr']) ?>
        <?= $field('app_id', 'App ID (mobilesdk_app_id)', (string) ($firebase['app_id'] ?? ''), 'text', ['dir' => 'ltr']) ?>
        <?= $field('project_id', 'Project ID', (string) ($firebase['project_id'] ?? ''), 'text', ['dir' => 'ltr']) ?>
        <?= $field('sender_id', 'Sender ID (project_number)', (string) ($firebase['sender_id'] ?? ''), 'text', ['dir' => 'ltr']) ?>
      </div>
      <div class="field"><label for="f-sa">ملف حساب الخدمة (JSON)<?= $firebaseReady ? ' — اتركه فارغاً للإبقاء على الحالي' : '' ?></label><textarea id="f-sa" name="service_account" dir="ltr" rows="4" spellcheck="false"></textarea></div>
      <div class="btns"><button class="btn primary" type="submit">حفظ والتحقق</button></div>
    </form>
    <?php if ($firebaseReady): ?><form method="post" action="/settings/firebase-off" style="margin-top:.5rem" data-confirm="إزالة إعدادات Firebase؟"><?= $hidden ?><button class="btn small ghost-danger" type="submit">إزالة</button></form><?php endif ?>
  </section>

  <section class="card" id="account" aria-labelledby="acc-title">
    <h2 id="acc-title">الحساب</h2>
    <p class="muted">المستخدم: <b dir="ltr"><?= e($user['username']) ?></b> · آخر دخول: <?= e($format->time((int) $user['last_login_at'])) ?></p>
    <h3>التحقق بخطوتين <?= (int) $user['totp_enabled'] === 1 ? '<span class="badge ok">مفعّل</span>' : '<span class="badge warn">غير مفعّل</span>' ?></h3>
    <?php if ($totpSecret): ?>
      <div class="pair-box">
        <div class="qr" data-qr="<?= e($totpUri) ?>"></div>
        <div>
          <p>امسح الرمز بتطبيق المصادقة (Google Authenticator أو غيره)، أو أدخل المفتاح يدوياً:</p>
          <p><code style="word-break:break-all"><?= e(trim(chunk_split($totpSecret, 4, ' '))) ?></code></p>
          <form method="post" action="/settings/totp" class="inline-form"><?= $hidden ?>
            <div class="field"><label for="f-code">الرمز من التطبيق</label><input id="f-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required dir="ltr"></div>
            <button class="btn primary" type="submit">تفعيل</button>
          </form>
        </div>
      </div>
    <?php else: ?>
      <form method="post" action="/settings/totp-off" class="inline-form" data-confirm="إيقاف التحقق بخطوتين؟"><?= $hidden ?>
        <?= $field('current', 'كلمة المرور للتأكيد', '', 'password', ['dir' => 'ltr', 'required' => 'required']) ?>
        <button class="btn ghost-danger" type="submit">إيقاف</button>
      </form>
    <?php endif ?>
    <h3 style="margin-top:1rem">تغيير كلمة المرور</h3>
    <form method="post" action="/settings/password" autocomplete="off"><?= $hidden ?>
      <?= $field('current', 'كلمة المرور الحالية', '', 'password', ['dir' => 'ltr', 'required' => 'required', 'autocomplete' => 'current-password']) ?>
      <div class="grid grid-2" style="gap:.6rem">
        <?= $field('new', 'الجديدة (10 أحرف على الأقل)', '', 'password', ['dir' => 'ltr', 'required' => 'required', 'minlength' => 10, 'autocomplete' => 'new-password']) ?>
        <?= $field('confirm', 'تأكيدها', '', 'password', ['dir' => 'ltr', 'required' => 'required', 'autocomplete' => 'new-password']) ?>
      </div>
      <button class="btn" type="submit">تغيير كلمة المرور</button>
    </form>
  </section>

  <section class="card" id="general" aria-labelledby="gen-title">
    <h2 id="gen-title">عام</h2>
    <form method="post" action="/settings/general"><?= $hidden ?>
      <?= $field('timezone', 'المنطقة الزمنية', $timezone, 'text', ['dir' => 'ltr', 'list' => 'tz-list']) ?>
      <datalist id="tz-list"><option value="Asia/Gaza"><option value="Asia/Hebron"><option value="Asia/Jerusalem"><option value="Asia/Amman"><option value="Asia/Riyadh"><option value="Europe/Istanbul"><option value="UTC"></datalist>
      <?= $field('retention_days', 'مدة الاحتفاظ بالمواقع والصور (يوم)', (string) $retention, 'number', ['min' => 7, 'max' => 3650]) ?>
      <button class="btn primary" type="submit">حفظ</button>
    </form>
    <p class="muted" style="margin-top:.8rem">المهام الدورية: <?= $cronAt ? 'آخر تشغيل ' . e($format->ago($cronAt)) : '<span class="badge danger">لم تعمل بعد</span>' ?></p>
  </section>
</div>

<section class="card" id="audit" aria-labelledby="audit-title" style="margin-top:1rem">
  <h2 id="audit-title">سجل العمليات</h2>
  <div class="table-wrap"><table>
    <thead><tr><th>الوقت</th><th>بواسطة</th><th>العملية</th><th>الجهاز</th><th>العنوان</th></tr></thead>
    <tbody>
    <?php foreach ($audit as $a): ?>
      <tr><td><?= e($format->time((int) $a['at'], 'm-d H:i')) ?></td><td><small class="mono"><?= e($a['actor']) ?></small></td><td><small class="mono"><?= e($a['action']) ?></small></td><td><?= $a['device_id'] ? (int) $a['device_id'] : '—' ?></td><td><small class="mono"><?= e($a['ip'] ?? '') ?></small></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</section>
