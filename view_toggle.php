<!-- 🔀 ปุ่มเลือกมุมมอง: มือถือ / คอมพิวเตอร์ (บังคับ layout ไม่ขึ้นกับขนาดจอจริง) -->
<div class="view-toggle-wrap no-print">
    <button type="button" class="view-toggle-option" data-mode="mobile" id="btnViewMobile">📱 มือถือ</button>
    <button type="button" class="view-toggle-option" data-mode="desktop" id="btnViewDesktop">💻 คอมพิวเตอร์</button>
</div>
<script>
(function () {
    var body = document.body;
    var viewportMeta = document.querySelector('meta[name="viewport"]');
    var btnMobile = document.getElementById('btnViewMobile');
    var btnDesktop = document.getElementById('btnViewDesktop');

    function applyMode(mode) {
        body.classList.remove('force-mobile', 'force-desktop');
        if (mode === 'mobile') {
            body.classList.add('force-mobile');
            if (viewportMeta) viewportMeta.setAttribute('content', 'width=device-width, initial-scale=1');
        } else {
            body.classList.add('force-desktop');
            if (viewportMeta) viewportMeta.setAttribute('content', 'width=1280');
        }
        btnMobile.classList.toggle('active', mode === 'mobile');
        btnDesktop.classList.toggle('active', mode === 'desktop');
        try { localStorage.setItem('ac_view_mode', mode); } catch (e) {}
    }

    var saved = 'desktop';
    try {
        saved = localStorage.getItem('ac_view_mode') || (window.innerWidth < 768 ? 'mobile' : 'desktop');
    } catch (e) {
        saved = (window.innerWidth < 768 ? 'mobile' : 'desktop');
    }
    applyMode(saved);

    btnMobile.addEventListener('click', function () { applyMode('mobile'); });
    btnDesktop.addEventListener('click', function () { applyMode('desktop'); });
})();
</script>
