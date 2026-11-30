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
// ลิงก์แชร์พาโทเคนมากับ URL ส่วนสคริปต์ด้านล่างเพียงอ่านหน้าใหม่
// ไม่ยุ่งกับประวัติเบราว์เซอร์ (การเดินเมนูจัดการแยกด้านล่าง)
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

// เดินระหว่างเมนูที่แชร์ด้วย location.replace เพื่อไม่ให้ประวัติเบราว์เซอร์
// เพิ่มขึ้น กด Back ครั้งเดียวจึงออกจากแอปได้เลย (เดิม Back ถูกปล่อยไว้)
// ปล่อยคลิกปุ่มกลาง/modifier/target=_blank และลิงก์ดาวน์โหลดให้ทำงานปกติ
(function shareModeHistory() {
    // หน้าที่ต้องออกจากโหมดแชร์หรือเข้าสู่ระบบ: ไม่เติม ?share= กลับเข้าไป
    const NO_SHARE = ['/exit-share', '/login', '/register'];

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0) return;
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

        const link = e.target.closest('a[href]');
        if (!link) return;

        const href = link.getAttribute('href');
        if (!href || href.charAt(0) === '#') return;
        if (/^(mailto|tel|javascript):/i.test(href)) return;

        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;

        // ลิงก์ API คือไฟล์ดาวน์โหลด ไม่ใช่หน้าในแอป: เติมโทเคนให้แล้วปล่อย
        // ให้เบราว์เซอร์เปิดตามปกติ (ไม่ preventDefault) ผู้ใช้ที่ล็อกอินอยู่
        // จึงดาวน์โหลดได้แม้เซสชันจะไม่จำโทเคนของลิงก์
        if (url.pathname.indexOf('/api/') !== -1) {
            link.href = withShare(link.href);
            return;
        }

        if (link.hasAttribute('download') || link.hasAttribute('data-act')) return;
        if (link.target && link.target !== '_self') return;

        // ลิงก์หน้าที่ไม่ได้พา ?share= มา (เช่น "โน้ตทั้งหมด" ในหน้าบรรณาธิการ)
        // ต้องถูกเติมโทเคนก่อน ไม่งั้นผู้ใช้ที่ล็อกอินอยู่จะหลุดออกจากโหมดแชร์
        const leaves = NO_SHARE.some(p => url.pathname === p || url.pathname.endsWith(p));

        e.preventDefault();
        location.replace(leaves ? url.href : withShare(url.href));
    });
})();
</script>
<?php endif; ?>

</body>
</html>
