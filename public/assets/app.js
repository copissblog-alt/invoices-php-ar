// ملف واحد بلا مكتبات. CSP تمنع السكربتات المضمنة، فكل السلوك هنا.
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm]');
    if (b && !confirm(b.dataset.confirm)) e.preventDefault();
    if (e.target.closest('.print')) window.print();
  });

  // رمز QR للفاتورة المبسطة
  document.querySelectorAll('[data-qr]').forEach(function (el) {
    if (typeof qrcode !== 'function') return;
    var q = qrcode(0, 'M');
    q.addData(el.dataset.qr);
    q.make();
    el.innerHTML = q.createSvgTag({ cellSize: 3, margin: 2, scalable: true });
  });

  // نموذج الفاتورة: إضافة البنود وحذفها وحساب المعاينة بأعداد صحيحة كما في الخادم
  var form = document.querySelector('.invoice-form');
  if (!form) return;
  var digits = +form.dataset.currencyDigits || 2, unit = Math.pow(10, digits);
  var AR = { '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4', '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9', '٫': '.', '٬': '', ',': '', '،': '' };
  function norm(s) { return String(s).trim().replace(/[٠-٩٫٬,،]/g, function (c) { return AR[c]; }); }
  function minor(s, scale) {
    var m = /^(\d+)(?:\.(\d+))?$/.exec(norm(s));
    if (!m) return null;
    var frac = (m[2] || '').slice(0, scale).padEnd(scale, '0');
    return parseInt(m[1], 10) * Math.pow(10, scale) + (frac ? parseInt(frac, 10) : 0);
  }
  function divRound(a, b) { var q = Math.trunc(a / b), r = a - q * b; if (Math.abs(r) * 2 >= Math.abs(b)) q += a >= 0 ? 1 : -1; return q; }
  function fmt(v) {
    var s = Math.abs(v), whole = Math.floor(s / unit), frac = String(s % unit).padStart(digits, '0');
    return (v < 0 ? '-' : '') + whole.toLocaleString('en-US') + '.' + frac;
  }
  function calc() {
    var sub = 0;
    form.querySelectorAll('.lines tbody tr').forEach(function (tr) {
      var q = minor(tr.querySelector('.qty').value, 3), p = minor(tr.querySelector('.price').value, digits);
      var a = q !== null && p !== null ? divRound(q * p, 1000) : null;
      tr.querySelector('.amount').textContent = a === null ? '' : fmt(a);
      if (a !== null) sub += a;
    });
    var d = Math.min(minor(form.querySelector('.discount').value || '0', digits) || 0, sub);
    var rate = minor(form.querySelector('.vat').value || '0', 2) || 0;
    var vat = divRound((sub - d) * rate, 10000);
    form.querySelector('[data-t=subtotal]').textContent = fmt(sub);
    form.querySelector('[data-t=vat]').textContent = fmt(vat);
    form.querySelector('[data-t=total]').textContent = fmt(sub - d + vat);
  }
  form.addEventListener('input', calc);
  form.addEventListener('click', function (e) {
    if (e.target.closest('.add-line')) {
      var rows = form.querySelectorAll('.lines tbody tr'), tr = rows[rows.length - 1].cloneNode(true);
      tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      tr.querySelector('.amount').textContent = '';
      form.querySelector('.lines tbody').appendChild(tr);
      tr.querySelector('input').focus();
    }
    var del = e.target.closest('.del');
    if (del) {
      var all = form.querySelectorAll('.lines tbody tr');
      if (all.length > 1) del.closest('tr').remove(); else del.closest('tr').querySelectorAll('input').forEach(function (i) { i.value = ''; });
      calc();
    }
  });
  form.querySelector('[name=currency]').addEventListener('change', function () {
    digits = this.value === 'KWD' ? 3 : 2; unit = Math.pow(10, digits); calc();
  });
  calc();
})();
