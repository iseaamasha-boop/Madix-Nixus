<div class="auth">
  <div class="card">
    <div class="brand"><img src="/assets/logo.svg" alt=""><span>MADIX Guard<small>حماية الجوال وتتبعه</small></span></div>
    <h1 style="text-align:center;font-size:1.2rem">تسجيل الدخول إلى لوحة التحكم</h1>
    <?php foreach ($flashes as [$type, $msg]): ?>
      <div class="flash <?= $type === 'ok' ? 'ok' : 'error' ?>" role="alert"><?= e($msg) ?></div>
    <?php endforeach ?>
    <?php if ($expired): ?><div class="flash error" role="alert">انتهت الجلسة، سجّل الدخول من جديد.</div><?php endif ?>
    <?php if ($noUsers): ?>
      <div class="flash error" role="alert">لا يوجد حساب بعد. أنشئه على الخادم بالأمر: <code>php cli/guard.php user:create admin</code></div>
    <?php endif ?>
    <form method="post" action="/login" autocomplete="on">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="field">
        <label for="username">اسم المستخدم</label>
        <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" required dir="ltr">
      </div>
      <div class="field">
        <label for="password">كلمة المرور</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required dir="ltr">
      </div>
      <button class="btn primary block" type="submit">دخول</button>
    </form>
  </div>
</div>
