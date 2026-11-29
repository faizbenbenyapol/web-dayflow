</div><!-- /.app-content -->
</main><!-- /.app-main -->

<!-- CDN: Sortable.js — only the pages with drag-and-drop lists need it -->
<?php
$sortablePages = ['notes', 'projects', 'settings', 'tasks'];
if (isset($pageScript) && in_array($pageScript, $sortablePages, true)):
?>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.0/Sortable.min.js" integrity="sha384-eeLEhtwdMwD3X9y+8P3Cn7Idl/M+w8H4uZqkgD/2eJVkWIN1yKzEj6XegJ9dL3q0" crossorigin="anonymous"></script>
<?php endif; ?>
<!-- CDN: Chart.js (loaded only on finance page) -->
<?php if (isset($loadChartJs) && $loadChartJs): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js" integrity="sha384-e6nUZLBkQ86NJ6TVVKAeSaK8jWa3NhkYWZFomE39AvDbQWeie9PlQqM3pmYW5d1g" crossorigin="anonymous"></script>
<?php endif; ?>
<!-- CDN: PDF / File Tools libs (loaded only on file-tools page) -->
<?php if (isset($loadPdfLibs) && $loadPdfLibs): ?>
<script src="https://cdn.jsdelivr.net/npm/pdf-lib@1.17.1/dist/pdf-lib.min.js" integrity="sha384-weMABwrltA6jWR8DDe9Jp5blk+tZQh7ugpCsF3JwSA53WZM9/14PjS5LAJNHNjAI" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/build/pdf.min.js" integrity="sha384-/1qUCSGwTur9vjf/z9lmu/eCUYbpOTgSjmpbMQZ1/CtX2v/WcAIKqRv+U1DUCG6e" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js" integrity="sha384-+mbV2IY1Zk/X1p/nWllGySJSUN8uMs+gUAN10Or95UBH0fpj6GfKgPmgC5EXieXG" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/spark-md5@3.0.2/spark-md5.min.js" integrity="sha384-WAahC3S+69Co45zyyuhCjvdMwo7a42Yn0mM0IgZIUlYNebG24AVkPUltj3BQnM85" crossorigin="anonymous"></script>
<?php endif; ?>
<!-- CDN: QR Code generator (loaded only on transfer page) -->
<?php if (isset($loadQrLib) && $loadQrLib): ?>
<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js" integrity="sha384-lQXOAyZwHXE55JFyrOMB7nY2Wv+m5ZWNtJcHrd1rceRQXAYNLak8ukN5TjBTcIwz" crossorigin="anonymous"></script>
<?php endif; ?>

<!-- Global JS -->
<script src="<?= APP_URL ?>/assets/js/actions.js?v=<?= @filemtime(PUBLIC_ROOT . '/assets/js/actions.js') ?>"></script>
<script src="<?= APP_URL ?>/assets/js/app.js?v=<?= @filemtime(PUBLIC_ROOT . '/assets/js/app.js') ?>"></script>
<script src="<?= APP_URL ?>/assets/js/shell.js?v=<?= @filemtime(PUBLIC_ROOT . '/assets/js/shell.js') ?>"></script>
<script src="<?= APP_URL ?>/assets/js/notifications.js?v=<?= @filemtime(PUBLIC_ROOT . '/assets/js/notifications.js') ?>"></script>
<script src="<?= APP_URL ?>/assets/js/notes-quick.js?v=<?= @filemtime(PUBLIC_ROOT . '/assets/js/notes-quick.js') ?>"></script>

<script nonce="<?= h(Security::nonce()) ?>">
// Service worker: caches the static shell only (CSS/JS/fonts), never pages or
// API responses. Requires a secure context, so it is skipped on plain http
// except on localhost.
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('<?= APP_URL ?>/sw.js').catch(function (err) {
            console.warn('Service worker registration failed:', err);
        });
    });
}
</script>

<!-- Page-specific JS -->
<?php if (isset($pageScript)):
    // Pages whose script comes in several files, loaded in this order after
    // the main one. They are classic scripts, so they share the page's globals.
    $pageScriptParts = [
        'ai'         => ['ai-chat'],
        'finance'    => ['finance-report'],
        'settings'   => ['settings-categories', 'settings-stock-keys', 'settings-menus', 'settings-telegram', 'settings-two-factor', 'settings-push', 'settings-app-shares', 'settings-install', 'settings-drive', 'shares'],
        'projects'   => ['projects-board', 'projects-team', 'projects-share', 'projects-comments', 'projects-files', 'projects-fields', 'projects-software', 'projects-tasklinks', 'projects-marketing', 'projects-finance', 'projects-sprints', 'projects-roadmap', 'projects-releases', 'projects-reports', 'projects-views'],
        'stocks'     => ['stocks-analysis', 'stocks-capital', 'stocks-screenshots'],
        'calculator' => ['calculator-finance', 'calculator-convert', 'calculator-math'],
        'file-tools' => ['file-tools-pdf', 'file-tools-image', 'file-tools-data', 'file-tools-zip'],
    ];
    foreach (array_merge([$pageScript], $pageScriptParts[$pageScript] ?? []) as $script): ?>
<script src="<?= APP_URL ?>/assets/js/<?= h($script) ?>.js?v=<?= @filemtime(PUBLIC_ROOT . '/assets/js/' . $script . '.js') ?>"></script>
<?php endforeach; endif; ?>

<?php if (Auth::isReadOnly()): ?>
<script nonce="<?= h(Security::nonce()) ?>">
// Shared links keep their token in the URL/session. The native mobile Back
// action is intentionally left untouched so a shortcut can close back to the
// phone home screen; reopening the shortcut restores share mode automatically.
(function shareModeRefresh() {
    const INTERVAL = 60000;
    let due = false;

    const shouldHold = () => document.hidden
        || document.querySelector('.modal-backdrop.active')
        || document.querySelector('.df-dialog[open]');

    // Reloading a tab nobody is looking at costs a full page render plus every
    // query behind it, so a hidden or busy tab defers until it is back in use.
    setInterval(function () {
        if (shouldHold()) { due = true; return; }
        window.location.reload();
    }, INTERVAL);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && due && !shouldHold()) window.location.reload();
    });
})();
</script>
<?php endif; ?>

</body>
</html>
