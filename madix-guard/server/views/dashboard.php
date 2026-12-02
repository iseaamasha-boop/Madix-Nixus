<?php

use Guard\Services\Format;

$modeBadge = static function (?string $mode): string {
    return match ($mode) {
        'silent' => '<span class="badge danger"><span class="dot"></span>وضع السرقة الصامت</span>',
        'lost' => '<span class="badge danger"><span class="dot"></span>وضع السرقة الظاهر</span>',
        'guard' => '<span class="badge warn"><span class="dot"></span>وضع الحراسة</span>',
        default => '<span class="badge ok"><span class="dot"></span>الوضع العادي</span>',
    };
};
$done = count(array_filter($setup, static fn ($s) => $s[1]));
?>
<div class="page-head">
  <h1>الأجهزة</h1>
  <div class="actions"><a class="btn" href="/commands">قائمة الأوامر</a></div>
</div>

<?php if ($done < count($setup)): ?>
<section class="card" aria-labelledby="setup-title">
  <div class="card-head"><h2 id="setup-title">خطوات التجهيز</h2><span class="end badge primary"><?= $done ?> من <?= count($setup) ?></span></div>
  <ul class="checklist">
    <?php foreach ($setup as [$label, $ok, $href]): ?>
      <li><span class="mark <?= $ok ? 'yes' : 'no' ?>"><?= $ok ? '✓' : '!' ?></span><?php if ($ok): ?><span><?= e($label) ?></span><?php else: ?><a href="<?= e($href) ?>"><?= e($label) ?></a><?php endif ?></li>
    <?php endforeach ?>
  </ul>
</section>
<?php endif ?>

<div class="grid grid-3" style="margin-top:1rem">
<?php foreach ($devices as $d): $s = json_in($d['status_json'] ?? null) ?? []; ?>
  <article class="card device-card">
    <div class="card-head" style="margin:0">
      <a class="name" href="/devices/<?= (int) $d['id'] ?>"><?= e($d['name']) ?></a>
      <span class="end">
        <?php if ($d['state'] === 'pending'): ?><span class="badge warn">بانتظار الربط</span>
        <?php elseif ($d['state'] === 'revoked'): ?><span class="badge">ملغى</span>
        <?php else: ?><?= $modeBadge($d['reported_mode']) ?><?php endif ?>
      </span>
    </div>
    <?php if ($d['state'] === 'active'): ?>
    <dl class="kv">
      <dt>آخر اتصال</dt><dd><?= e($format->ago((int) $d['last_seen_at'])) ?></dd>
      <dt>البطارية</dt><dd><?= e(Format::battery($d['battery'], $d['charging'])) ?></dd>
      <dt>الشبكة</dt><dd><?= e(Format::network($d['network'])) ?><?= !empty($s['wifi_ssid']) ? ' · ' . e($s['wifi_ssid']) : '' ?></dd>
      <dt>آخر موقع</dt><dd><?php if ($d['last_lat'] !== null): ?><a href="<?= e(Format::mapLink((float) $d['last_lat'], (float) $d['last_lng'])) ?>" target="_blank" rel="noopener"><?= e($format->ago(intdiv((int) $d['last_loc_t'], 1000))) ?></a> <?= e(Format::accuracy($d['last_acc'])) ?><?php else: ?>—<?php endif ?></dd>
      <dt>الجهاز</dt><dd><?= e(trim(($d['manufacturer'] ?? '') . ' ' . ($d['model'] ?? ''))) ?: '—' ?></dd>
    </dl>
    <?php elseif ($d['state'] === 'pending'): ?>
      <p class="muted">ثبّت التطبيق على الجوال ثم اربطه برمز من صفحة الجهاز.</p>
    <?php endif ?>
    <div class="btns" style="margin-top:auto"><a class="btn primary small" href="/devices/<?= (int) $d['id'] ?>">فتح الجهاز</a></div>
  </article>
<?php endforeach ?>

  <section class="card" id="add" aria-labelledby="add-title">
    <h2 id="add-title">إضافة جهاز</h2>
    <p class="muted">أعطِ الجهاز اسماً، ثم امسح رمز QR من الجوال أو اكتب رمز الربط في التطبيق.</p>
    <form method="post" action="/devices">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="field">
        <label for="dev-name">اسم الجهاز</label>
        <input id="dev-name" name="name" type="text" maxlength="80" required placeholder="مثلاً: الجوال الثاني">
      </div>
      <button class="btn primary" type="submit">إضافة وإنشاء رمز ربط</button>
    </form>
  </section>
</div>
