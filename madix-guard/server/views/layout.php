<?php
/** @var string $content */
$path = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/';
$active = static fn (string $prefix): string => ($prefix === '/' ? ($path === '/' || str_starts_with($path, '/devices')) : str_starts_with($path, $prefix)) ? 'active' : '';
?><!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf" content="<?= e($csrf) ?>">
<meta name="theme-color" content="#2453d6">
<title><?= e($title ?? 'لوحة التحكم') ?> · MADIX Guard</title>
<link rel="icon" href="/assets/logo.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/app.css?v=<?= e(GUARD_VERSION) ?>">
<?php if (!empty($map)): ?><link rel="stylesheet" href="/assets/vendor/maplibre-gl.css?v=4"><?php endif ?>
</head>
<body>
<header class="topbar">
  <div class="inner">
    <a class="brand" href="/"><img src="/assets/logo.svg" alt=""><span>MADIX Guard<small>حماية الجوال وتتبعه</small></span></a>
    <nav class="nav" aria-label="القائمة">
      <a href="/" class="<?= $active('/') ?>">الأجهزة</a>
      <a href="/commands" class="<?= $active('/commands') ?>">قائمة الأوامر</a>
      <a href="/settings" class="<?= $active('/settings') ?>">الإعدادات</a>
      <form method="post" action="/logout"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button type="submit">خروج</button></form>
    </nav>
  </div>
</header>
<main class="page">
<?php foreach ($flashes as [$type, $msg]): ?>
  <div class="flash <?= $type === 'ok' ? 'ok' : 'error' ?>" role="<?= $type === 'ok' ? 'status' : 'alert' ?>"><?= e($msg) ?></div>
<?php endforeach ?>
<?= $content ?>
</main>
<footer class="footer">MADIX Guard <?= e(GUARD_VERSION) ?> · <?= e(parse_url($app->config->baseUrl(), PHP_URL_HOST) ?: '') ?></footer>
<?php if (!empty($qr)): ?><script src="/assets/vendor/qrcode.js"></script><?php endif ?>
<?php if (!empty($map)): ?><script src="/assets/vendor/maplibre-gl.js?v=4"></script><script src="/assets/map.js?v=<?= e(GUARD_VERSION) ?>"></script><?php endif ?>
<script src="/assets/app.js?v=<?= e(GUARD_VERSION) ?>"></script>
</body>
</html>
