<div class="auth">
  <div class="card">
    <div class="brand"><img src="/assets/logo.svg" alt=""><span>MADIX Guard</span></div>
    <h1 style="text-align:center;font-size:1.2rem">التحقق بخطوتين</h1>
    <p class="muted" style="text-align:center">اكتب الرمز المكوّن من 6 أرقام من تطبيق المصادقة.</p>
    <?php foreach ($flashes as [$type, $msg]): ?>
      <div class="flash <?= $type === 'ok' ? 'ok' : 'error' ?>" role="alert"><?= e($msg) ?></div>
    <?php endforeach ?>
    <form method="post" action="/login/2fa">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="field">
        <label for="code">الرمز</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required dir="ltr" autofocus style="text-align:center;font-size:1.4rem;letter-spacing:.3em">
      </div>
      <button class="btn primary block" type="submit">تحقق</button>
    </form>
    <p style="text-align:center;margin-top:1rem"><a href="/login">رجوع</a></p>
  </div>
</div>
