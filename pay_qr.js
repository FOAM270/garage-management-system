/* pay_qr.js — วาด QR จาก data-payload ลงใน .pay-qr (ต้องโหลด qrcode-generator มาก่อน) */
(function () {
  'use strict';
  var styled = false;

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function injectStyle() {
    if (styled) return;
    styled = true;
    var st = document.createElement('style');
    st.textContent =
      '.pay-qr{background:#fff;padding:10px;border-radius:10px;width:min(240px,100%);margin:0 auto;display:block;box-sizing:border-box}' +
      '.pay-qr svg{width:100%;height:auto;display:block}' +
      '.pay-qr-fail{color:#222;font-size:.8rem;text-align:center;padding:10px;line-height:1.5}';
    document.head.appendChild(st);
  }

  function fail(el) {
    el.innerHTML = '<div class="pay-qr-fail">โหลดตัวสร้าง QR ไม่ได้ (ต้องเชื่อมต่ออินเทอร์เน็ต)<br>' +
      'โอนเข้าพร้อมเพย์ <b>' + esc(el.getAttribute('data-pp') || '') + '</b><br>' +
      'ยอด <b>' + esc(el.getAttribute('data-amount') || '') + '</b> บาท</div>';
  }

  function draw(el) {
    injectStyle();
    var text = el.getAttribute('data-payload');
    if (!text) return;
    if (typeof window.qrcode !== 'function') { fail(el); return; }
    try {
      var qr = window.qrcode(0, 'M');
      qr.addData(text);
      qr.make();
      var n = qr.getModuleCount(), quiet = 2, size = n + quiet * 2, d = [];
      for (var r = 0; r < n; r++) {
        for (var c = 0; c < n; c++) {
          if (qr.isDark(r, c)) d.push('M' + (c + quiet) + ' ' + (r + quiet) + 'h1v1h-1z');
        }
      }
      el.innerHTML =
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + size + ' ' + size + '" ' +
        'shape-rendering="crispEdges" role="img" aria-label="QR พร้อมเพย์">' +
        '<rect width="' + size + '" height="' + size + '" fill="#fff"/>' +
        '<path fill="#000" d="' + d.join('') + '"/></svg>';
    } catch (e) { fail(el); }
  }

  function drawAll(root) {
    var list = (root || document).querySelectorAll('.pay-qr');
    for (var i = 0; i < list.length; i++) draw(list[i]);
  }

  window.PayQR = { draw: draw, drawAll: drawAll };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { drawAll(); });
  } else { drawAll(); }
})();
