/* ระบบบริหารจัดการครุภัณฑ์ — สคริปต์หน้าจอ (ไม่พึ่งไลบรารีภายนอก) */
(function () {
  'use strict';

  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var csrf = ($('meta[name="csrf-token"]') || {}).content || '';

  // กดย้อนกลับหลังออกจากระบบ: โหลดหน้าใหม่เพื่อให้เซิร์ฟเวอร์ตรวจสิทธิ์อีกครั้ง
  window.addEventListener('pageshow', function (e) { if (e.persisted) window.location.reload(); });

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // ---------- เมนูซ้าย (มือถือ) ----------
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-toggle-sidebar]')) document.body.classList.toggle('nav-open');
    if (e.target.closest('[data-close-sidebar]')) document.body.classList.remove('nav-open');
  });

  // ---------- เมนูผู้ใช้ ----------
  document.addEventListener('click', function (e) {
    var menu = $('[data-user-menu]');
    if (!menu) return;
    if (e.target.closest('[data-user-btn]')) { menu.classList.toggle('open'); return; }
    if (!e.target.closest('.user-drop')) menu.classList.remove('open');
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { var m = $('[data-user-menu]'); if (m) m.classList.remove('open'); }
  });

  // ---------- ข้อความแจ้งผล ----------
  $$('.flash').forEach(function (f) {
    var x = $('.flash-x', f);
    if (x) x.addEventListener('click', function () { f.remove(); });
    if (f.classList.contains('flash-success')) setTimeout(function () { f.style.transition = 'opacity .4s'; f.style.opacity = '0'; setTimeout(function () { f.remove(); }, 400); }, 6000);
  });

  // ---------- หน้าต่างยืนยัน ----------
  var confirmDlg = null;
  function askConfirm(message, okText, danger) {
    return new Promise(function (resolve) {
      if (!confirmDlg) {
        confirmDlg = document.createElement('dialog');
        confirmDlg.className = 'modal';
        confirmDlg.innerHTML = '<div class="modal-body"><div class="confirm-ico"><svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><path d="M12 16h.01"/></svg></div><p class="confirm-text"></p></div>' +
          '<div class="modal-foot"><button type="button" class="btn" data-v="0">ยกเลิก</button><button type="button" class="btn btn-primary" data-v="1">ยืนยัน</button></div>';
        document.body.appendChild(confirmDlg);
      }
      var um = $('[data-user-menu]'); if (um) um.classList.remove('open');
      $('.confirm-text', confirmDlg).textContent = message;
      var ok = $('[data-v="1"]', confirmDlg);
      ok.textContent = okText || 'ยืนยัน';
      ok.className = 'btn ' + (danger ? 'btn-danger' : 'btn-primary');
      var done = function (v) {
        confirmDlg.removeEventListener('click', onClick);
        confirmDlg.removeEventListener('cancel', onCancel);
        if (confirmDlg.open) confirmDlg.close();
        resolve(v);
      };
      var onClick = function (e) {
        var b = e.target.closest('[data-v]');
        if (b) done(b.getAttribute('data-v') === '1');
        else if (e.target === confirmDlg) done(false);
      };
      var onCancel = function (e) { e.preventDefault(); done(false); };
      confirmDlg.addEventListener('click', onClick);
      confirmDlg.addEventListener('cancel', onCancel);
      confirmDlg.showModal();
      setTimeout(function () { $('[data-v="0"]', confirmDlg).focus(); }, 30);
    });
  }
  window.askConfirm = askConfirm;

  // ฟอร์มหรือปุ่มที่มี data-confirm ต้องกดยืนยันก่อนส่ง
  document.addEventListener('submit', function (e) {
    var form = e.target;
    var btn = e.submitter || null;
    var msg = (btn && btn.getAttribute('data-confirm')) || form.getAttribute('data-confirm');
    if (!msg || form.dataset.confirmed === '1') { form.dataset.confirmed = ''; lockSubmit(form, btn); return; }
    e.preventDefault();
    var okText = (btn && btn.getAttribute('data-confirm-ok')) || form.getAttribute('data-confirm-ok');
    var danger = !!((btn && btn.classList.contains('btn-danger')) || form.hasAttribute('data-danger'));
    askConfirm(msg, okText, danger).then(function (yes) {
      if (!yes) return;
      form.dataset.confirmed = '1';
      if (btn && btn.name) {
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = btn.name; h.value = btn.value;
        form.appendChild(h);
      }
      if (btn && btn.getAttribute('formaction')) form.action = btn.getAttribute('formaction');
      HTMLFormElement.prototype.submit.call(form);
      lockSubmit(form, btn);
    });
  }, true);

  // กันกดส่งซ้ำ
  function lockSubmit(form, btn) {
    if (form.hasAttribute('data-no-lock')) return;
    setTimeout(function () {
      $$('button[type=submit], input[type=submit]', form).forEach(function (b) { b.disabled = true; });
    }, 0);
    setTimeout(function () {
      $$('button[type=submit], input[type=submit]', form).forEach(function (b) { b.disabled = false; });
    }, 8000);
  }

  // ---------- เปิด/ปิด dialog ----------
  document.addEventListener('click', function (e) {
    var opener = e.target.closest('[data-open]');
    if (opener) {
      var d = document.getElementById(opener.getAttribute('data-open'));
      if (d && d.showModal) {
        e.preventDefault();
        // เติมค่าในฟอร์มจาก data-fill='{"name":"value"}'
        var fill = opener.getAttribute('data-fill');
        if (fill) {
          try {
            var obj = JSON.parse(fill);
            Object.keys(obj).forEach(function (k) {
              var el = d.querySelector('[name="' + k + '"]');
              if (!el) return;
              if (el.type === 'checkbox') el.checked = !!Number(obj[k]); else el.value = obj[k] == null ? '' : obj[k];
            });
          } catch (err) { /* ignore */ }
        }
        // ช่องที่ใช้เฉพาะตอนสร้างใหม่ (เช่น ชื่อผู้ใช้/รหัสผ่าน)
        var idField = d.querySelector('[name="id"]');
        var isNew = !idField || !idField.value;
        $$('[data-new-only]', d).forEach(function (sec) {
          sec.classList.toggle('hidden', !isNew);
          $$('input,select', sec).forEach(function (f) { f.disabled = !isNew; f.required = isNew; if (isNew) f.value = ''; });
        });
        var t = opener.getAttribute('data-title');
        if (t && $('.modal-head h3', d)) $('.modal-head h3', d).textContent = t;
        d.showModal();
        var first = d.querySelector('input:not([type=hidden]),select,textarea');
        if (first) setTimeout(function () { first.focus(); }, 30);
      }
    }
    var closer = e.target.closest('[data-close]');
    if (closer) { var dd = closer.closest('dialog'); if (dd) dd.close(); }
  });

  // ---------- แสดง/ซ่อนรหัสผ่าน ----------
  document.addEventListener('click', function (e) {
    var t = e.target.closest('.pw-toggle');
    if (!t) return;
    var inp = t.parentNode.querySelector('input');
    inp.type = inp.type === 'password' ? 'text' : 'password';
    t.setAttribute('aria-pressed', inp.type === 'text' ? 'true' : 'false');
  });

  // ---------- ตัวกรองคู่มือ ----------
  document.addEventListener('change', function (e) { if (e.target.matches('[data-manual-filter]')) window.location.search = '?for=' + encodeURIComponent(e.target.value); });

  // ---------- พิมพ์ ----------
  document.addEventListener('click', function (e) { if (e.target.closest('[data-print]')) window.print(); });

  // ---------- ส่งฟอร์มเมื่อเปลี่ยนตัวเลือก ----------
  document.addEventListener('change', function (e) {
    if (e.target.matches('[data-autosubmit]')) e.target.form.submit();
  });

  // ---------- เลือกทั้งหมด ----------
  document.addEventListener('change', function (e) {
    var all = e.target.closest('[data-check-all]');
    if (!all) return;
    $$('input[type=checkbox][name="' + all.getAttribute('data-check-all') + '"]').forEach(function (c) { c.checked = all.checked; });
  });

  // ---------- แสดงตัวอย่างรูปก่อนอัปโหลด ----------
  document.addEventListener('change', function (e) {
    var inp = e.target.closest('input[type=file][data-preview]');
    if (!inp || !inp.files || !inp.files[0]) return;
    var img = document.getElementById(inp.getAttribute('data-preview'));
    if (!img) return;
    var f = inp.files[0];
    if (f.size > 5 * 1024 * 1024) { alert('รูปภาพต้องมีขนาดไม่เกิน 5 MB'); inp.value = ''; return; }
    img.src = URL.createObjectURL(f);
    img.classList.remove('hidden');
  });

  // ---------- เพิ่มแถวจาก <template> ----------
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-add-row]');
    if (b) {
      var tpl = document.getElementById(b.getAttribute('data-add-row'));
      var target = document.getElementById(b.getAttribute('data-target'));
      if (tpl && target) {
        var node = tpl.content.firstElementChild.cloneNode(true);
        target.appendChild(node);
        var f = node.querySelector('input,select');
        if (f) f.focus();
        target.dispatchEvent(new Event('rows-changed', { bubbles: true }));
      }
    }
    var r = e.target.closest('[data-remove-row]');
    if (r) {
      var row = r.closest('tr, .row-item');
      var parent = row && row.parentNode;
      if (row) row.remove();
      if (parent) parent.dispatchEvent(new Event('rows-changed', { bubbles: true }));
    }
  });

  // ---------- คำนวณยอดรวม (ฟอร์มจัดซื้อ) ----------
  function recalc(root) {
    var total = 0;
    $$('tr', root).forEach(function (tr) {
      var q = parseFloat(($('[data-qty]', tr) || {}).value) || 0;
      var p = parseFloat(String(($('[data-price]', tr) || {}).value || '').replace(/,/g, '')) || 0;
      var cell = $('[data-line-total]', tr);
      if (cell) cell.textContent = (q * p).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      total += q * p;
    });
    var out = document.querySelector('[data-grand-total]');
    if (out) out.textContent = total.toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  $$('[data-calc]').forEach(function (root) {
    root.addEventListener('input', function () { recalc(root); });
    root.addEventListener('rows-changed', function () { recalc(root); });
    recalc(root);
  });

  // ---------- ค้นหาครุภัณฑ์อัตโนมัติ ----------
  // <input data-asset-search data-api="..."> ภายใน .ac-wrap — เมื่อเลือกจะเติม [data-asset-id], [data-asset-name], [data-price] ในแถว/กล่องเดียวกัน
  var acTimer = null;
  document.addEventListener('input', function (e) {
    var inp = e.target.closest('[data-asset-search]');
    if (!inp) return;
    var wrap = inp.closest('.ac-wrap');
    var scope = inp.closest('tr, .ac-scope') || wrap;
    var hid = $('[data-asset-id]', scope);
    if (hid) hid.value = '';
    clearTimeout(acTimer);
    var q = inp.value.trim();
    var list = $('.ac-list', wrap);
    if (q.length < 2) { if (list) list.remove(); return; }
    acTimer = setTimeout(function () {
      fetch(inp.getAttribute('data-api') + '&q=' + encodeURIComponent(q), { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (list) list.remove();
          list = document.createElement('div');
          list.className = 'ac-list';
          var items = (data && data.items) || [];
          if (!items.length) list.innerHTML = '<button type="button" disabled>ไม่พบรายการ</button>';
          items.forEach(function (it) {
            var b = document.createElement('button');
            b.type = 'button';
            b.innerHTML = '<b>' + esc(it.code) + '</b> ' + esc(it.name) + (it.location ? ' <small>· ' + esc(it.location) + '</small>' : '');
            b.addEventListener('click', function () {
              inp.value = it.code + ' ' + it.name;
              if (hid) hid.value = it.id;
              var nm = $('[data-asset-name]', scope); if (nm) nm.value = it.name;
              var pr = $('[data-price]', scope); if (pr && !pr.value) pr.value = it.price || '';
              list.remove();
              inp.dispatchEvent(new CustomEvent('asset-picked', { bubbles: true, detail: it }));
              var calc = inp.closest('[data-calc]'); if (calc) recalc(calc);
            });
            list.appendChild(b);
          });
          wrap.appendChild(list);
        })
        .catch(function () { /* ignore */ });
    }, 250);
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.ac-wrap')) $$('.ac-list').forEach(function (l) { l.remove(); });
  });

  // ---------- เรียก API แบบ POST (ใช้กับปุ่มเล็ก ๆ) ----------
  window.apiPost = function (url, data) {
    var fd = new FormData();
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    fd.append('_csrf', csrf);
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); });
  };

  // ---------- แสดงช่องตามประเภท (data-show-when="field=value1,value2") ----------
  function applyShowWhen() {
    $$('[data-show-when]').forEach(function (el) {
      var parts = el.getAttribute('data-show-when').split('=');
      var src = document.querySelector('[name="' + parts[0] + '"]:checked') || document.querySelector('select[name="' + parts[0] + '"]');
      var val = src ? src.value : '';
      var show = parts[1].split(',').indexOf(val) !== -1;
      el.classList.toggle('hidden', !show);
      // ช่องที่ซ่อนอยู่จะไม่ถูกส่งไปกับฟอร์ม
      var fields = el.matches('input,select,textarea') ? [el] : $$('input,select,textarea', el);
      fields.forEach(function (f) {
        f.disabled = !show;
        if (f.hasAttribute('data-req')) f.required = show;
      });
    });
  }
  document.addEventListener('change', function (e) { if (e.target.name) applyShowWhen(); });
  applyShowWhen();
})();
