/* McNutt Finance — progressive enhancement only. Every form works without JavaScript. */
(function () {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const money = (cents) => {
    const neg = cents < 0; const abs = Math.abs(Math.round(cents));
    return (neg ? '-$' : '$') + Math.floor(abs / 100).toLocaleString('en-US') + '.' + String(abs % 100).padStart(2, '0');
  };
  const num = (v) => { const n = parseFloat(String(v || '').replace(/[,$\s]/g, '')); return Number.isFinite(n) ? n : 0; };
  const halfUp = (x) => Math.sign(x) * Math.round(Math.abs(x) + 1e-9);
  const toCents = (v) => halfUp(num(v) * 100);

  // ---------- Menus (details) ----------
  document.addEventListener('click', (e) => {
    $$('details[data-menu][open]').forEach((d) => { if (!d.contains(e.target)) d.removeAttribute('open'); });
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') $$('details[data-menu][open]').forEach((d) => { d.removeAttribute('open'); $('summary', d)?.focus(); });
  });
  $$('details[data-menu]').forEach((d) => d.addEventListener('toggle', () => { if (d.open) $('input[data-filter]', d)?.focus(); }));

  // ---------- Generic helpers ----------
  $$('[data-filter]').forEach((input) => input.addEventListener('input', () => {
    const q = input.value.toLowerCase();
    $$(input.dataset.filter).forEach((el) => { el.hidden = q && !el.textContent.toLowerCase().includes(q); });
  }));
  $$('[data-autosubmit]').forEach((el) => el.addEventListener('change', () => el.form && el.form.submit()));
  $$('[data-back]').forEach((a) => a.addEventListener('click', (e) => { if (history.length > 1) { e.preventDefault(); history.back(); } }));
  $$('[data-check-all]').forEach((all) => all.addEventListener('change', () => {
    $$('input[name="' + all.dataset.checkAll + '"]').forEach((c) => { c.checked = all.checked; c.dispatchEvent(new Event('change', { bubbles: true })); });
  }));
  document.addEventListener('submit', (e) => {
    if (e.defaultPrevented) return;
    const form = e.target;
    const btn = e.submitter;
    const msg = (btn && btn.dataset.confirm) || form.dataset.confirm;
    if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
    if (btn && !btn.name) { setTimeout(() => { btn.disabled = true; }, 0); }
  });
  $$('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(b.dataset.copy); const t = b.textContent; b.textContent = 'Copied'; setTimeout(() => { b.textContent = t; }, 1500); } catch (_) { /* clipboard unavailable */ }
    if (b.dataset.trackUrl) {
      const body = new FormData();
      body.append('event', 'payment_details_copied');
      body.append('detail', b.dataset.track || '');
      body.append('_token', $('meta[name="csrf-token"]')?.content || '');
      fetch(b.dataset.trackUrl, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => {});
    }
  }));

  // ---------- Repeating line tables ----------
  function wireLines(scope, onChange) {
    const table = $('[data-lines]', scope);
    const tpl = $('#line-template', scope) || $('#line-template');
    if (!table || !tpl) return;
    const tbody = $('tbody', table);
    let next = $$('tr[data-line]', tbody).length + 1000;
    const add = () => {
      const html = tpl.innerHTML.replace(/__I__/g, String(next++));
      tbody.insertAdjacentHTML('beforeend', html);
      const row = tbody.lastElementChild;
      onChange && onChange(row);
      $('input, select, textarea', row)?.focus();
      return row;
    };
    $$('[data-add-line]', scope).forEach((b) => b.addEventListener('click', add));
    tbody.addEventListener('click', (e) => {
      const rm = e.target.closest('[data-remove-line]');
      if (!rm) return;
      if (table.hasAttribute('data-allow-empty') || $$('tr[data-line]', tbody).length > 1) rm.closest('tr').remove(); else $$('input, textarea', rm.closest('tr')).forEach((i) => { if (i.type !== 'hidden') i.value = ''; });
      onChange && onChange();
    });
    scope.addEventListener('keydown', (e) => { if (e.altKey && e.key === 'Enter') { e.preventDefault(); add(); } });
    return { add };
  }

  // ---------- Invoice editor ----------
  const editor = $('[data-invoice-editor]');
  if (editor) {
    const catalog = JSON.parse($('#catalog-data')?.textContent || '{}');
    const taxes = JSON.parse($('#tax-data')?.textContent || '{}');
    const clientSel = $('[data-client-select]', editor);
    const out = (k, v) => { const el = $('[data-out="' + k + '"]', editor); if (el) el.textContent = v; };
    const recalc = () => {
      const rows = $$('tr[data-line]', editor);
      const exempt = clientSel?.selectedOptions[0]?.dataset.exempt === '1';
      const amounts = rows.map((r) => halfUp(num($('[data-qty]', r)?.value) * num($('[data-price]', r)?.value) * 100));
      const subtotal = amounts.reduce((a, b) => a + b, 0);
      const type = $('[name="discount_type"]', editor)?.value;
      const dv = $('[name="discount_value"]', editor)?.value;
      let discount = type === 'percent' ? halfUp(subtotal * num(dv) / 100) : type === 'amount' ? Math.min(toCents(dv), subtotal) : 0;
      // Largest-remainder allocation, ties by order (mirrors the server).
      const alloc = amounts.map(() => 0);
      if (subtotal > 0 && discount > 0) {
        const exact = amounts.map((a) => (discount * a) / subtotal);
        exact.forEach((x, i) => { alloc[i] = Math.floor(x + 1e-9); });
        let left = discount - alloc.reduce((a, b) => a + b, 0);
        exact.map((x, i) => [x - Math.floor(x + 1e-9), i]).sort((a, b) => b[0] - a[0]).forEach(([, i]) => { if (left > 0) { alloc[i]++; left--; } });
      }
      let tax = 0;
      rows.forEach((r, i) => {
        const net = amounts[i] - alloc[i];
        const rate = exempt ? 0 : num(taxes[$('[data-tax]', r)?.value] || 0);
        tax += halfUp(net * rate / 100);
        const cell = $('[data-amount]', r); if (cell) cell.textContent = money(amounts[i]);
      });
      out('subtotal', money(subtotal)); out('discount', discount ? '−' + money(discount) : money(0)); out('tax', money(tax)); out('total', money(subtotal - discount + tax));
    };
    const wireRow = (row) => {
      if (!row) return recalc();
      $('[data-product]', row)?.addEventListener('change', (e) => {
        const p = catalog[e.target.value]; if (!p) return recalc();
        $('[data-name]', row).value = p.name || '';
        if (!$('[data-desc]', row).value) $('[data-desc]', row).value = p.description || '';
        $('[data-price]', row).value = p.price;
        const tax = $('[data-tax]', row); if (tax) tax.value = p.tax_rate_id || '';
        const inc = $('[data-income]', row); if (inc && p.income_account_id) inc.value = p.income_account_id;
        recalc();
      });
      recalc();
    };
    wireLines(editor, wireRow);
    $$('tr[data-line]', editor).forEach(wireRow);
    editor.addEventListener('input', () => { recalc(); markDirty(); });
    editor.addEventListener('change', () => { recalc(); markDirty(); });

    // Autosave existing drafts.
    let dirty = false; let saving = false;
    const note = $('[data-dirty-note]', editor);
    function markDirty() { dirty = true; if (note) { note.hidden = false; note.textContent = 'Unsaved changes.'; } }
    const isExisting = /\/invoices\/\d+$/.test(editor.getAttribute('action') || '');
    if (isExisting) {
      setInterval(async () => {
        if (!dirty || saving || !editor.checkValidity()) return;
        saving = true; dirty = false;
        try {
          const res = await fetch(editor.action, { method: 'POST', body: new FormData(editor), headers: { 'X-Autosave': '1', Accept: 'application/json' }, credentials: 'same-origin' });
          const data = await res.json().catch(() => ({}));
          if (res.ok && data.ok) {
            const lv = $('[name="lock_version"]', editor); if (lv) lv.value = data.lock_version;
            if (note) note.textContent = 'Draft autosaved at ' + new Date().toLocaleTimeString();
          } else { dirty = true; if (note) note.textContent = data.error || 'Autosave failed — use Save draft.'; }
        } catch (_) { dirty = true; } finally { saving = false; }
      }, 20000);
      window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
      editor.addEventListener('submit', () => { dirty = false; });
    }
    recalc();
  }

  // ---------- Invoice terms ----------
  {
    const termsBox = $('[data-terms-box]');
    const terms = termsBox && $('[data-terms]', termsBox);
    const clientSel = $('#client_id');
    if (terms && clientSel) {
      const defaults = () => clientSel.selectedOptions[0]?.dataset.terms || $('[data-terms-reset]', termsBox).dataset.standard || '';
      let auto = terms.value.trim() === defaults().trim();
      terms.addEventListener('input', () => { auto = terms.value.trim() === defaults().trim(); });
      // Follow the client's default terms until the user customizes them.
      clientSel.addEventListener('change', () => {
        if (auto) terms.value = defaults();
        const out = $('[data-payment-terms-out]', termsBox); const pt = clientSel.selectedOptions[0]?.dataset.paymentTerms;
        if (out && pt) out.textContent = pt;
      });
      $('[data-terms-reset]', termsBox).addEventListener('click', () => {
        if (terms.value.trim() && terms.value.trim() !== defaults().trim() && !window.confirm('Replace the terms on this invoice with the default terms?')) return;
        terms.value = defaults(); auto = true; terms.dispatchEvent(new Event('change', { bubbles: true }));
      });
    }
  }

  // ---------- Recurring schedule form ----------
  {
  const rec = $('[data-recurring-form]');
  if (rec) {
    const catalog = JSON.parse($('#catalog-data')?.textContent || '{}');
    const perYear = { week: 52, month: 12, quarter: 4, year: 1 };
    const out = (k, v) => { const el = $('[data-out="' + k + '"]', rec); if (el) el.textContent = v; };
    const recalc = () => {
      const rows = $$('tr[data-line]', rec);
      $('[data-lines-wrap]', rec).hidden = rows.length === 0;
      $('[data-lines-empty]', rec).hidden = rows.length > 0;
      let period = 0;
      rows.forEach((r) => { const a = halfUp(num($('[data-qty]', r)?.value) * num($('[data-price]', r)?.value) * 100); period += a; const c = $('[data-amount]', r); if (c) c.textContent = money(a); });
      const interval = Math.max(1, Math.round(num($('[data-interval]', rec)?.value) || 1));
      out('period', money(period)); out('annual', money(Math.round(period * (perYear[$('[data-cadence]', rec)?.value] || 12) / interval)));
    };
    const wireRow = (row) => {
      if (!row) return recalc();
      $('[data-product]', row)?.addEventListener('change', (e) => {
        const p = catalog[e.target.value]; if (!p) return recalc();
        $('[data-name]', row).value = p.name || '';
        if (!$('[data-desc]', row).value) $('[data-desc]', row).value = p.description || '';
        $('[data-price]', row).value = p.price;
        const tax = $('[data-tax]', row); if (tax) tax.value = p.tax_rate_id || '';
        recalc();
      });
      recalc();
    };
    wireLines(rec, wireRow);
    $$('tr[data-line]', rec).forEach(wireRow);
    rec.addEventListener('input', recalc); rec.addEventListener('change', recalc);
    rec.addEventListener('submit', (e) => {
      if (!$$('tr[data-line]', rec).some((r) => $('[data-name]', r).value.trim() || $('[data-product]', r).value)) {
        e.preventDefault(); alert('Add at least one service or product.');
      }
    }, true);
    recalc();
  }
  }

  // ---------- Expense lines ----------
  $$('form').forEach((form) => {
    if ($('[data-expense-amount]', form)) {
      const total = () => { const el = $('[data-expense-total]', form); if (el) el.textContent = money($$('[data-expense-amount]', form).reduce((a, i) => a + toCents(i.value), 0)); };
      wireLines(form, total); form.addEventListener('input', total); total();
    }
    if (form.hasAttribute('data-journal-form')) {
      const sum = () => {
        const dr = $$('[data-jd]', form).reduce((a, i) => a + toCents(i.value), 0);
        const cr = $$('[data-jc]', form).reduce((a, i) => a + toCents(i.value), 0);
        $('[data-jdr]', form).textContent = money(dr); $('[data-jcr]', form).textContent = money(cr);
        const d = $('[data-jdiff]', form); d.textContent = dr === cr ? (dr ? '✓ Balanced' : '') : 'Out of balance by ' + money(Math.abs(dr - cr));
        d.className = dr === cr ? 'font-semibold text-emerald-700' : 'font-semibold text-red-700';
      };
      wireLines(form, sum); form.addEventListener('input', sum); sum();
    }
  });

  // ---------- Payment allocation ----------
  const pay = $('[data-payment-form]');
  if (pay) {
    const amount = $('[data-amount]', pay);
    const update = () => {
      const applied = $$('[data-alloc]', pay).reduce((a, i) => a + toCents(i.value), 0);
      const el = $('[data-unapplied]', pay); if (el) { const u = toCents(amount.value) - applied; el.textContent = money(u); el.className = u < 0 ? 'text-red-700' : ''; }
    };
    $('[data-auto-apply]', pay)?.addEventListener('click', () => {
      let left = toCents(amount.value);
      $$('[data-alloc]', pay).forEach((i) => { const take = Math.max(0, Math.min(left, parseInt(i.dataset.balance, 10))); i.value = take ? (take / 100).toFixed(2) : ''; left -= take; });
      update();
    });
    pay.addEventListener('input', update); update();
  }

  // ---------- Reconciliation ----------
  const rec = $('[data-reconcile]');
  if (rec) {
    const opening = parseInt(rec.dataset.opening, 10); const closing = parseInt(rec.dataset.closing, 10); const sign = parseInt(rec.dataset.sign, 10);
    const update = () => {
      const cleared = opening + sign * $$('input[name="lines[]"]:checked', rec).reduce((a, c) => a + parseInt(c.dataset.amount, 10), 0);
      const c = $('[data-cleared]', rec); const d = $('[data-difference]', rec);
      if (c) c.textContent = money(cleared);
      if (d) { d.textContent = money(closing - cleared); d.className = closing === cleared ? 'text-emerald-700' : 'text-red-700'; }
    };
    rec.addEventListener('change', update); update();
  }

  // ---------- Money movement ----------
  const mv = $('[data-movement-form]');
  if (mv) {
    const kind = $('[data-movement-kind]', mv);
    const sync = () => {
      const k = kind.value;
      $('[data-from]', mv).hidden = ['owner_contribution', 'loan_proceeds'].includes(k);
      $('[data-to]', mv).hidden = ['owner_draw', 'loan_payment'].includes(k);
    };
    kind.addEventListener('change', sync); sync();
  }

  // ---------- Contract billing milestones ----------
  {
    const ms = $('[data-milestones]');
    if (ms) {
      const sync = () => {
        const n = $$('tr[data-line]', ms).length;
        $('[data-lines-wrap]', ms).hidden = n === 0;
        $('[data-lines-empty]', ms).hidden = n > 0;
      };
      wireLines(ms, sync);
    }
  }

  // ---------- Contract form: client signer contacts ----------
  const signerSrc = $('[data-signer-source]');
  const slots = $$('[data-signer-slot]');
  const fillSlot = (slot, c) => ['name', 'email', 'title'].forEach((k) => { const i = $('[data-signer-field="' + k + '"]', slot); if (i) i.value = c ? (c[k] || '') : ''; });
  slots.forEach((slot) => $('[data-signer-pick]', slot)?.addEventListener('change', (e) => {
    const o = e.target.selectedOptions[0];
    if (o && o.value !== '') fillSlot(slot, { name: o.dataset.name, email: o.dataset.email, title: o.dataset.title });
  }));
  if (signerSrc) {
    let prev = signerSrc.value;
    signerSrc.addEventListener('change', () => {
      if (signerSrc.dataset.confirmChange && prev && !window.confirm(signerSrc.dataset.confirmChange)) { signerSrc.value = prev; return; }
      const changed = prev !== '' && prev !== signerSrc.value; prev = signerSrc.value;
      let contacts = [];
      try { contacts = JSON.parse(signerSrc.selectedOptions[0]?.dataset.contacts || '[]'); } catch (_) { contacts = []; }
      slots.forEach((slot, idx) => {
        const pick = $('[data-signer-pick]', slot); if (!pick) return;
        pick.replaceChildren(new Option(contacts.length ? 'Pick a client contact…' : 'No contacts with an email on this client', ''));
        const groups = {};
        contacts.forEach((c, k) => {
          const label = c.signer ? 'Signers' : 'Other contacts';
          if (!groups[label]) { groups[label] = document.createElement('optgroup'); groups[label].label = label; pick.append(groups[label]); }
          const o = new Option(c.name + ' — ' + c.email, String(k)); o.dataset.name = c.name; o.dataset.email = c.email; o.dataset.title = c.title || ''; groups[label].append(o);
        });
        // A different client's signers must not carry over.
        if (changed) fillSlot(slot, null);
        const email = $('[data-signer-field="email"]', slot);
        if (idx === 0 && contacts[0] && contacts[0].signer && !email.value) { fillSlot(slot, contacts[0]); pick.value = '0'; }
      });
    });
  }

  // ---------- Selects that depend on the chosen client (agreements) ----------
  $$('[data-client-filtered]').forEach((sel) => {
    const src = $(sel.dataset.clientFiltered); if (!src) return;
    const apply = () => {
      Array.from(sel.options).forEach((o) => { if (!o.dataset.client) return; const ok = o.dataset.client === src.value; o.hidden = !ok; o.disabled = !ok; });
      if (sel.selectedOptions[0]?.disabled) sel.value = '';
    };
    src.addEventListener('change', apply); apply();
  });

  // ---------- Recipient pickers follow the chosen client ----------
  $$('[data-recipient-picker][data-client-select]').forEach((picker) => {
    const src = $(picker.dataset.clientSelect); const box = $('[data-recipient-options]', picker);
    if (!src || !box) return;
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text) n.textContent = text; return n; };
    src.addEventListener('change', () => {
      let opts = [];
      try { opts = JSON.parse(src.selectedOptions[0]?.dataset.recipients || '[]'); } catch (_) { opts = []; }
      box.replaceChildren();
      if (!opts.length) { box.append(el('p', 'px-1 py-1 text-xs text-slate-500', 'This client has no contacts with an email address. Add one in the client profile, or type an address below.')); return; }
      opts.forEach((o) => {
        const label = el('label', 'flex flex-wrap items-center gap-x-2 gap-y-0.5 rounded px-1 py-1 text-sm hover:bg-slate-50');
        const cb = el('input', 'check'); cb.type = 'checkbox'; cb.name = 'recipient_emails[]'; cb.value = o.email; cb.checked = !!o.billing;
        label.append(cb, el('span', 'font-medium text-slate-800', o.label), el('span', 'text-slate-500', o.email));
        if (o.billing) label.append(el('span', 'chip chip-blue', 'Billing'));
        box.append(label);
      });
    });
  });

  // ---------- Contract term: open-ended disables the end date ----------
  $$('[data-open-ended]').forEach((cb) => {
    const end = $('[data-term-end]', cb.closest('[data-term]')); if (!end) return;
    const sync = () => { end.disabled = cb.checked; if (cb.checked) end.value = ''; };
    cb.addEventListener('change', sync); sync();
  });

  // ---------- Report range ----------
  const range = $('[data-range]');
  if (range) { const sync = () => $$('[data-custom]').forEach((i) => { i.closest('div').hidden = range.value !== 'custom'; }); range.addEventListener('change', sync); sync(); }

  // ---------- Rich text editor (contracts & templates) ----------
  const RTE_TAGS = { P: 1, BR: 1, HR: 1, H1: 1, H2: 1, H3: 1, H4: 1, STRONG: 1, B: 1, EM: 1, I: 1, U: 1, S: 1, SUB: 1, SUP: 1, UL: 1, OL: 1, LI: 1, BLOCKQUOTE: 1, TABLE: 1, THEAD: 1, TBODY: 1, TR: 1, TH: 1, TD: 1, A: 1, SPAN: 1 };
  const RTE_DROP = { SCRIPT: 1, STYLE: 1, IFRAME: 1, OBJECT: 1, EMBED: 1, META: 1, LINK: 1, TITLE: 1, HEAD: 1, IMG: 1, SVG: 1 };
  const FONT_SIZES = { 1: '0.75em', 2: '0.85em', 3: '', 4: '1.25em', 5: '1.5em', 6: '2em', 7: '2em' };
  // Mirrors App\Support\RichTextStyleSanitizer: only text color and font size survive.
  const rteStyle = (el) => {
    const out = [];
    const c = el.style.color; if (c && /^(#[0-9a-f]{3,6}|rgb\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*\))$/i.test(c)) out.push('color: ' + c);
    const s = el.style.fontSize; if (s && /^(x-small|small|medium|large|x-large|xx-large|\d{1,2}(\.\d)?(px|pt)|\d(\.\d{1,3})?em)$/.test(s)) out.push('font-size: ' + s);
    const w = el.style.fontWeight; if (/^(normal|bold|400|700)$/.test(w)) out.push('font-weight: ' + w);
    const fs = el.style.fontStyle; if (/^(normal|italic)$/.test(fs)) out.push('font-style: ' + fs);
    return out.join('; ');
  };
  // Paste cleanup only; the server sanitizes again with a strict whitelist.
  const cleanHtml = (html) => {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const walk = (node) => {
      Array.from(node.childNodes).forEach((n) => {
        if (n.nodeType === 8) { n.remove(); return; }
        if (n.nodeType !== 1) return;
        if (RTE_DROP[n.tagName]) { n.remove(); return; }
        walk(n);
        if (n.tagName === 'FONT') {
          const span = doc.createElement('span');
          if (n.getAttribute('color')) span.style.color = n.getAttribute('color');
          if (FONT_SIZES[n.getAttribute('size')]) span.style.fontSize = FONT_SIZES[n.getAttribute('size')];
          if (n.style.color) span.style.color = n.style.color;
          span.append(...Array.from(n.childNodes)); n.replaceWith(span); n = span;
        }
        if (!RTE_TAGS[n.tagName]) { n.replaceWith(...Array.from(n.childNodes)); return; }
        const style = n.tagName === 'SPAN' ? rteStyle(n) : '';
        Array.from(n.attributes).forEach((a) => {
          const keep = (n.tagName === 'A' && a.name === 'href' && /^(https?:|mailto:)/i.test(a.value)) || ((n.tagName === 'TD' || n.tagName === 'TH') && /^(colspan|rowspan)$/.test(a.name));
          if (!keep) n.removeAttribute(a.name);
        });
        if (n.tagName === 'SPAN') { if (style) n.setAttribute('style', style); else n.replaceWith(...Array.from(n.childNodes)); }
      });
    };
    walk(doc.body);
    return doc.body.innerHTML;
  };
  $$('[data-rte]').forEach((wrap) => {
    const src = $('[data-rte-source]', wrap); const bar = $('[data-rte-toolbar]', wrap);
    if (!src || !bar || !document.execCommand) return;
    const disabled = wrap.hasAttribute('data-rte-disabled');
    const ed = document.createElement('div');
    ed.className = 'rte-content prose-doc';
    ed.contentEditable = disabled ? 'false' : 'true';
    ed.setAttribute('role', 'textbox'); ed.setAttribute('aria-multiline', 'true');
    ed.setAttribute('aria-label', src.getAttribute('aria-label') || $('label[for="' + src.id + '"]')?.textContent || 'Document text');
    ed.innerHTML = src.value.trim() ? cleanHtml(src.value) : '<p><br></p>';
    const required = src.required; src.required = false;
    src.insertAdjacentElement('beforebegin', ed);
    // Raw HTML stays available behind an "Advanced" toggle and syncs back into the editor.
    const adv = document.createElement('details'); adv.className = 'rte-advanced';
    const sum = document.createElement('summary'); sum.textContent = 'Advanced: edit HTML';
    adv.append(sum); ed.insertAdjacentElement('afterend', adv); adv.append(src);
    src.addEventListener('input', () => { ed.innerHTML = cleanHtml(src.value) || '<p><br></p>'; });
    if (!disabled) bar.hidden = false;
    const sync = () => { src.value = ed.textContent.trim() || ed.querySelector('hr,li') ? ed.innerHTML : ''; };
    let saved = null;
    const restore = () => {
      ed.focus();
      if (saved) { const s = window.getSelection(); s.removeAllRanges(); s.addRange(saved); }
    };
    const exec = (cmd, val = null) => { restore(); document.execCommand(cmd, false, val); sync(); refresh(); };
    // Browsers emit <font> for color/size; normalize to the <span style> the server keeps.
    const normalizeFonts = () => {
      $$('font', ed).forEach((f) => {
        const span = document.createElement('span');
        if (f.getAttribute('color')) span.style.color = f.getAttribute('color');
        if (FONT_SIZES[f.getAttribute('size')]) span.style.fontSize = FONT_SIZES[f.getAttribute('size')];
        span.append(...Array.from(f.childNodes));
        f.replaceWith(span);
      });
      $$('span', ed).forEach((s) => { const st = rteStyle(s); if (st) s.setAttribute('style', st); else s.replaceWith(...Array.from(s.childNodes)); });
    };
    const applyStyle = (cmd, val, size) => {
      restore();
      document.execCommand('styleWithCSS', false, false);
      document.execCommand(cmd, false, val);
      if (size !== undefined) {
        $$('font[size="7"]', ed).forEach((f) => {
          const sp = document.createElement('span');
          if (size) sp.style.fontSize = size;
          if (f.getAttribute('color')) sp.style.color = f.getAttribute('color');
          sp.append(...Array.from(f.childNodes));
          // Relative (em) sizes would compound if nested.
          $$('span', sp).forEach((inner) => { inner.style.fontSize = ''; });
          f.replaceWith(sp);
        });
      }
      normalizeFonts(); sync(); refresh();
    };
    const refresh = () => {
      $$('[data-cmd]', bar).forEach((b) => { try { b.setAttribute('aria-pressed', document.queryCommandState(b.dataset.cmd) ? 'true' : 'false'); } catch (_) { /* unsupported */ } });
      const block = (document.queryCommandValue('formatBlock') || 'p').toLowerCase().replace(/[<>]/g, '');
      const sel = $('[data-rte-block]', bar); if (sel) sel.value = ['h2', 'h3', 'blockquote'].includes(block) ? block : 'p';
    };
    try { document.execCommand('defaultParagraphSeparator', false, 'p'); document.execCommand('styleWithCSS', false, false); } catch (_) { /* older browsers */ }
    // Keep the editor's selection when toolbar buttons are tapped.
    bar.addEventListener('mousedown', (e) => { if (e.target.closest('button')) e.preventDefault(); });
    bar.addEventListener('click', (e) => {
      const b = e.target.closest('[data-cmd]'); if (!b) return;
      if (b.dataset.cmd === 'createLink') {
        const url = window.prompt('Link address (https://…)', 'https://');
        if (url && /^(https?:\/\/|mailto:)/i.test(url)) exec('createLink', url);
        return;
      }
      exec(b.dataset.cmd);
    });
    $('[data-rte-block]', bar)?.addEventListener('change', (e) => exec('formatBlock', '<' + e.target.value + '>'));
    $('[data-rte-size]', bar)?.addEventListener('change', (e) => { applyStyle('fontSize', '7', e.target.value); e.target.value = ''; });
    const color = $('[data-rte-color]', bar);
    color?.addEventListener('input', () => { const sw = $('[data-rte-swatch]', bar); if (sw) sw.style.background = color.value; });
    color?.addEventListener('change', () => applyStyle('foreColor', color.value));
    $$('[data-rte-color-preset]', bar).forEach((b) => b.addEventListener('click', () => applyStyle('foreColor', b.dataset.rteColorPreset)));
    $('[data-rte-field]', bar)?.addEventListener('change', (e) => { if (e.target.value) exec('insertText', '{{' + e.target.value + '}}'); e.target.value = ''; });
    ed.addEventListener('input', sync);
    ed.addEventListener('keyup', refresh); ed.addEventListener('mouseup', refresh);
    document.addEventListener('selectionchange', () => {
      const s = window.getSelection();
      if (s.rangeCount && ed.contains(s.anchorNode)) saved = s.getRangeAt(0).cloneRange();
      if (document.activeElement === ed) refresh();
    });
    ed.addEventListener('paste', (e) => {
      const cd = e.clipboardData; if (!cd) return;
      e.preventDefault();
      const html = cd.getData('text/html');
      if (html) document.execCommand('insertHTML', false, cleanHtml(html));
      else document.execCommand('insertText', false, cd.getData('text/plain'));
      sync();
    });
    ed.addEventListener('drop', (e) => e.preventDefault());
    src.form?.addEventListener('submit', (e) => {
      sync();
      if (required && !src.value) { e.preventDefault(); alert('Please enter the document text.'); ed.focus(); }
    }, true);
    wrap.rte = { set: (html) => { ed.innerHTML = cleanHtml(html) || '<p><br></p>'; sync(); }, isEmpty: () => !ed.textContent.trim() };
  });
  // Choosing a template loads its text into the agreement editor.
  const tplSel = $('[data-template-select]');
  if (tplSel) tplSel.addEventListener('change', () => {
    const body = tplSel.selectedOptions[0]?.dataset.body; const wrap = $('[data-rte]', tplSel.form);
    if (!body || !wrap?.rte) return;
    if (!wrap.rte.isEmpty() && !window.confirm('Replace the agreement text with this template?')) return;
    wrap.rte.set(body);
  });

  // ---------- Signature ----------
  $$('[data-sign-form]').forEach((form) => {
    const typed = $('[data-typed-name]', form); const preview = $('[data-sig-preview]', form);
    typed?.addEventListener('input', () => { preview.textContent = typed.value; });
    const canvas = $('[data-sig-canvas]', form); const data = $('[data-sig-data]', form);
    const ctx = canvas.getContext('2d'); let drawing = false; let drawn = false; let last = null;
    // Size the backing store to the displayed size (crisp on high-DPI phones); only while empty so rotation never loses a signature.
    const fit = () => {
      const r = canvas.getBoundingClientRect(); if (!r.width || drawn) return;
      const dpr = Math.min(window.devicePixelRatio || 1, 3);
      canvas.width = Math.round(r.width * dpr); canvas.height = Math.round(r.height * dpr);
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      ctx.lineWidth = 2.6; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#111827'; ctx.fillStyle = '#111827';
    };
    const pos = (e) => { const r = canvas.getBoundingClientRect(); return [e.clientX - r.left, e.clientY - r.top]; };
    canvas.addEventListener('pointerdown', (e) => {
      e.preventDefault(); fit(); drawing = true; canvas.setPointerCapture(e.pointerId);
      last = pos(e); ctx.beginPath(); ctx.arc(last[0], last[1], ctx.lineWidth / 2, 0, Math.PI * 2); ctx.fill(); drawn = true;
    });
    canvas.addEventListener('pointermove', (e) => {
      if (!drawing) return; e.preventDefault();
      const events = e.getCoalescedEvents ? e.getCoalescedEvents() : [e];
      events.forEach((ev) => {
        const p = pos(ev); const mid = [(last[0] + p[0]) / 2, (last[1] + p[1]) / 2];
        ctx.beginPath(); ctx.moveTo(last[0], last[1]); ctx.quadraticCurveTo(last[0], last[1], mid[0], mid[1]); ctx.lineTo(p[0], p[1]); ctx.stroke();
        last = p;
      });
    });
    ['pointerup', 'pointercancel', 'pointerleave'].forEach((ev) => canvas.addEventListener(ev, () => { drawing = false; }));
    const clear = () => { drawn = false; ctx.save(); ctx.setTransform(1, 0, 0, 1, 0, 0); ctx.clearRect(0, 0, canvas.width, canvas.height); ctx.restore(); data.value = ''; fit(); };
    $('[data-sig-clear]', form).addEventListener('click', clear);
    window.addEventListener('resize', fit);
    const kinds = $$('[data-sig-kind]', form);
    const sync = () => {
      const kind = kinds.find((k) => k.checked)?.value || 'draw';
      $('[data-sig-draw]', form).hidden = kind !== 'draw'; $('[data-sig-type]', form).hidden = kind !== 'type';
      const saved = $('[data-sig-saved]', form); if (saved) saved.hidden = kind !== 'saved';
      if (kind === 'draw') requestAnimationFrame(fit);
    };
    kinds.forEach((k) => k.addEventListener('change', sync)); sync();
    form.addEventListener('submit', (e) => {
      if (kinds.find((k) => k.checked)?.value === 'draw') {
        if (!drawn) { e.preventDefault(); e.stopImmediatePropagation(); alert('Please draw your signature or switch to a typed signature.'); return; }
        // Export at a fixed size so the PNG stays small regardless of screen density.
        const out = document.createElement('canvas'); out.width = 600; out.height = Math.max(120, Math.round(600 * canvas.height / canvas.width));
        out.getContext('2d').drawImage(canvas, 0, 0, out.width, out.height);
        data.value = out.toDataURL('image/png');
      }
    }, true);
  });

  // Conditional fields: <select data-show-source> toggles [data-show-for="a b"] blocks in the same form.
  {
    $$('[data-show-source]').forEach((src) => {
      const scope = src.closest('form') || document;
      const apply = () => $$('[data-show-for]', scope).forEach((el) => {
        const on = el.dataset.showFor.split(' ').includes(src.value);
        el.hidden = !on;
        $$('input, select, textarea', el).forEach((i) => { i.disabled = !on; });
      });
      src.addEventListener('change', apply);
      apply();
    });
  }

  // Repeating blocks: [data-repeater] with <template data-repeater-template> (rows use __I__), [data-repeater-add],
  // and [data-repeater-remove] inside each [data-repeater-item]. [data-limit-presets] suggests limit labels per coverage type.
  {
    $$('[data-repeater]').forEach((root) => {
      const tpl = $('template[data-repeater-template]', root);
      const list = $('[data-repeater-list]', root);
      if (!tpl || !list) return;
      const presets = JSON.parse(root.dataset.limitPresets || '{}');
      let next = Date.now() % 1000000;
      const suggest = (item, type) => {
        const labels = $$('[data-limit-label]', item);
        // Only fill labels that are empty or were filled in by a previous suggestion.
        if (labels.some((l) => l.value.trim() && !l.dataset.auto)) return;
        labels.forEach((l, i) => { const v = (presets[type] || [])[i] || ''; l.value = v; if (v) l.dataset.auto = '1'; else delete l.dataset.auto; });
      };
      root.addEventListener('input', (e) => { if (e.target.matches('[data-limit-label]')) delete e.target.dataset.auto; });
      $('[data-repeater-add]', root)?.addEventListener('click', () => {
        list.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__I__/g, String(next++)));
        const item = list.lastElementChild;
        const type = $('[data-coverage-type]', item);
        if (type) suggest(item, type.value);
        $('input, select', item)?.focus();
      });
      root.addEventListener('click', (e) => { const rm = e.target.closest('[data-repeater-remove]'); if (rm) rm.closest('[data-repeater-item]').remove(); });
      root.addEventListener('change', (e) => { if (e.target.matches('[data-coverage-type]')) suggest(e.target.closest('[data-repeater-item]'), e.target.value); });
    });
  }

  // Attestation preview follows the signer, title and insured fields.
  {
    const text = $('[data-attest-text]');
    if (text) {
      const form = text.closest('form');
      const val = (n) => ($('[name="' + n + '"]', form)?.value || '').trim();
      const update = () => {
        text.textContent = text.dataset.attestText.replace(/\{name\}/g, val('signer_name') || '[name]')
          .replace(/\{title\}/g, val('signer_title') ? ', ' + val('signer_title') : '').replace(/\{insured\}/g, val('insured_name') || '[insured]');
        $$('[data-attest-name]', form).forEach((el) => { el.textContent = val('signer_name') || '[name]'; });
      };
      ['signer_name', 'signer_title', 'insured_name'].forEach((n) => $('[name="' + n + '"]', form)?.addEventListener('input', update));
    }
  }

  // Choosing a client project fills in its client.
  {
    $$('[data-project-select]').forEach((sel) => {
      const client = $(sel.dataset.projectSelect);
      if (!client) return;
      sel.addEventListener('change', () => {
        const c = sel.selectedOptions[0]?.dataset.client;
        if (c) client.value = c;
      });
    });
  }

  // Select-all checkbox for tables: [data-check-all="group"] toggles [data-check="group"].
  {
    $$('[data-check-all]').forEach((all) => {
      const boxes = () => $$('[data-check="' + all.dataset.checkAll + '"]').filter((b) => !b.disabled && !b.closest('[hidden]'));
      all.addEventListener('change', () => boxes().forEach((b) => { b.checked = all.checked; }));
    });
  }

  // Live IRS mileage quote: form[data-mileage-rates='[{"from":"YYYY-MM-DD","millis":700}]'].
  {
    $$('[data-mileage-rates]').forEach((form) => {
      const rates = JSON.parse(form.dataset.mileageRates || '[]').sort((a, b) => (a.from < b.from ? 1 : -1));
      const out = $('[data-mileage-quote]', form);
      const date = $('[name="trip_date"]', form), miles = $('[name="miles"]', form), round = $('[name="round_trip"][type="checkbox"]', form);
      const update = () => {
        const r = rates.find((x) => x.from <= date.value);
        const m = Math.round((parseFloat(miles.value) || 0) * (round.checked ? 2 : 1) * 10) / 10;
        if (!r) { out.textContent = 'No IRS rate known for this date.'; return; }
        const cents = Math.round(Math.round(m * 10) * r.millis / 100);
        const latest = rates[0];
        const provisional = r === latest && date.value.slice(0, 4) > r.from.slice(0, 4);
        out.textContent = m + ' mi × ' + (r.millis / 10) + '¢ = $' + (cents / 100).toFixed(2) + (provisional ? ' (provisional: uses the ' + r.from.slice(0, 4) + ' rate until the IRS publishes ' + date.value.slice(0, 4) + ')' : '');
      };
      [date, miles, round].forEach((el) => el && el.addEventListener('input', update));
      round && round.addEventListener('change', update);
      update();
    });
  }

  // Mileage places, driving distance and tolls: form[data-mileage-route] with [data-place-input] From/To fields.
  {
    const form = $('[data-mileage-route]');
    if (form) {
      const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
      const places = JSON.parse($('#mileage-places')?.textContent || '[]');
      const [fromIn, toIn] = $$('[data-place-input]', form);
      const milesIn = $('[name="miles"]', form);
      const dateIn = $('[name="trip_date"]', form);
      const round = $('[name="round_trip"][type="checkbox"]', form);
      const status = $('[data-route-status]', form);
      const openBtn = $('[data-route-box] [data-tolls-open]', form);
      const dlg = $('#toll-dialog');
      const summary = $('[data-tolls-summary]', form);
      const actionIn = $('[data-tolls-action]', form);
      const removeBox = $('[data-tolls-remove]', form);
      const linkedHtml = ($('[data-tolls-text]', form)?.innerHTML || '').trim();
      const passLabel = { cash: 'cash / toll-by-mail', pass: 'E-ZPass' };
      const dur = (m) => (m >= 60 ? Math.floor(m / 60) + ' h ' : '') + (m % 60) + ' min';
      let routes = null; let lastKey = ''; let pending = null; let routesDate = '';
      let pass = form.dataset.tollPass || 'cash';
      let pick = 0; let units = []; let applied = null;

      // ----- Autocomplete -----
      const wire = (input) => {
        const list = document.getElementById(input.getAttribute('aria-controls'));
        let items = []; let active = -1; let remote = []; let ctrl = null; let timer = null;
        const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); active = -1; };
        const local = (q) => {
          const toks = q.toLowerCase().split(/\s+/).filter(Boolean);
          return places.filter((p) => { const h = (p.label + ' ' + p.detail).toLowerCase(); return toks.every((t) => h.includes(t)); }).slice(0, 8);
        };
        const render = () => {
          const q = input.value.trim();
          items = [...local(q), ...remote.map((r) => ({ ...r, group: 'Address search' }))];
          if (!items.length) { close(); return; }
          let html = ''; let group = null;
          items.forEach((it, i) => {
            if (it.group !== group) { group = it.group; html += '<li class="ac-group" role="presentation">' + esc(group) + '</li>'; }
            html += '<li class="ac-opt" role="option" id="' + list.id + '-' + i + '" data-i="' + i + '" aria-selected="' + (i === active) + '"><span class="ac-label">' + esc(it.label) + '</span>' + (it.detail ? '<span class="ac-detail">' + esc(it.detail) + '</span>' : '') + '</li>';
          });
          list.innerHTML = html; list.hidden = false; input.setAttribute('aria-expanded', 'true');
        };
        const search = () => {
          const q = input.value.trim();
          clearTimeout(timer); ctrl?.abort(); remote = [];
          render();
          if (q.length < 3) return;
          timer = setTimeout(async () => {
            ctrl = new AbortController();
            try {
              const res = await fetch(form.dataset.placesUrl + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: ctrl.signal });
              const d = await res.json();
              if (input.value.trim() !== q) return;
              const seen = new Set(local(q).map((p) => p.value.toLowerCase()));
              remote = (d.results || []).filter((r) => !seen.has(r.value.toLowerCase()));
              if (document.activeElement === input) render();
            } catch (_) { /* aborted or offline — saved places still work */ }
          }, 300);
        };
        const choose = (i) => {
          const it = items[i]; if (!it) return;
          input.value = it.value;
          if (it.lat != null) input.dataset.coords = it.lat + ',' + it.lon; else delete input.dataset.coords;
          close(); calc();
        };
        const move = (d) => {
          if (list.hidden) { render(); return; }
          active = (active + d + items.length) % items.length;
          $$('.ac-opt', list).forEach((o) => o.setAttribute('aria-selected', String(Number(o.dataset.i) === active)));
          const cur = document.getElementById(list.id + '-' + active);
          if (cur) { input.setAttribute('aria-activedescendant', cur.id); cur.scrollIntoView({ block: 'nearest' }); }
        };
        input.addEventListener('input', () => { delete input.dataset.coords; active = -1; search(); });
        input.addEventListener('focus', () => { if (!input.value.trim()) render(); });
        input.addEventListener('keydown', (e) => {
          if (e.key === 'ArrowDown') { e.preventDefault(); move(1); } else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); } else if (e.key === 'Enter' && !list.hidden && active >= 0) { e.preventDefault(); choose(active); } else if (e.key === 'Escape' && !list.hidden) { e.stopPropagation(); close(); }
        });
        input.addEventListener('blur', () => setTimeout(() => { close(); calc(); }, 150));
        list.addEventListener('mousedown', (e) => { const o = e.target.closest('.ac-opt'); if (o) { e.preventDefault(); choose(Number(o.dataset.i)); } });
      };
      [fromIn, toIn].forEach((i) => i && wire(i));

      // ----- Driving distance -----
      const tollsOf = (r) => r.tolls[round?.checked ? 'round_trip' : 'one_way'][pass];
      const keyOf = () => [fromIn.value.trim(), toIn.value.trim(), fromIn.dataset.coords, toIn.dataset.coords].join('|');
      const showStatus = () => {
        const r = routes[applied ? applied.pick : 0];
        const t = tollsOf(r);
        status.innerHTML = '<strong>' + r.miles + ' mi</strong> one way · ' + dur(r.minutes) + (r.via ? ' via ' + esc(r.via) : '') + ' · '
          + (t ? 'est. tolls <strong>' + money(t) + '</strong>' : (routes.some((x) => x.tolls.items.length) ? 'no tolls on this route' : 'no tolls'));
        openBtn.hidden = !routes.some((x) => x.tolls.items.length);
      };
      // Editing (or a re-shown form): keep the saved miles until a place changes.
      if (fromIn.value.trim() && toIn.value.trim()) {
        lastKey = keyOf();
        status.textContent = 'Change a place to recalculate the distance.';
        openBtn.hidden = false;
      }
      const calc = async (force, fill = true) => {
        const from = fromIn.value.trim(); const to = toIn.value.trim();
        const key = keyOf();
        if (!from || !to) return null;
        if (key === lastKey && !force) return pending;
        const changed = key !== lastKey;
        lastKey = key;
        status.textContent = 'Calculating driving distance…';
        const qs = new URLSearchParams({ from, to, date: dateIn?.value || '' });
        const day = dateIn?.value || '';
        if (fromIn.dataset.coords) qs.set('from_coords', fromIn.dataset.coords);
        if (toIn.dataset.coords) qs.set('to_coords', toIn.dataset.coords);
        pending = (async () => {
          try {
            const res = await fetch(form.dataset.routeUrl + '?' + qs, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const d = await res.json();
            if (key !== lastKey) return null;
            if (!res.ok || !d.routes?.length) { routes = null; openBtn.hidden = true; status.textContent = d.message || 'Couldn’t calculate the route — enter the miles manually.'; return null; }
            routes = d.routes; routesDate = day;
            if (changed && applied) resetApplied('Route changed — choose tolls again.');
            if (fill) { milesIn.value = routes[0].miles; milesIn.dispatchEvent(new Event('input', { bubbles: true })); }
            showStatus();
            return routes;
          } catch (_) { status.textContent = 'Route lookup unavailable — enter the miles manually.'; return null; }
        })();
        return pending;
      };

      // ----- Toll scenarios modal -----
      const count = (it) => (it.outbound ? 1 : 0) + (round?.checked && it.return ? 1 : 0);
      const resetUnits = () => { units = routes[pick].tolls.items.map((it) => it[pass]); };
      const total = () => routes[pick].tolls.items.reduce((s, it, i) => s + count(it) * (units[i] || 0), 0);
      const renderScenarios = () => {
        const cheapest = Math.min(...routes.map(tollsOf));
        $('[data-toll-scenarios]', dlg).innerHTML = routes.map((r, i) => {
          const t = tollsOf(r);
          const tags = [i === 0 ? '<span class="chip chip-blue">Fastest</span>' : '', t === 0 ? '<span class="chip chip-green">No tolls</span>' : (t === cheapest && routes.length > 1 ? '<span class="chip chip-green">Lowest tolls</span>' : '')].join(' ');
          const names = r.tolls.items.map((it) => esc(it.facility)).join(', ');
          return '<label class="pay-tile"><input class="sr-only" type="radio" name="_toll_route" form="toll-none" value="' + i + '"' + (i === pick ? ' checked' : '') + '><span class="pay-radio" aria-hidden="true"></span>'
            + '<span class="min-w-0 flex-1"><span class="flex flex-wrap items-center gap-2 font-medium">' + esc(r.label) + ' ' + tags + '</span>'
            + '<span class="block text-sm text-slate-500">' + r.miles + ' mi · ' + dur(r.minutes) + (r.via ? ' via ' + esc(r.via) : '') + '</span>'
            + (names ? '<span class="block text-xs text-slate-500">' + names + '</span>' : '') + '</span>'
            + '<span class="text-right font-semibold tabular-nums">' + money(t) + '</span></label>';
        }).join('');
      };
      const renderItems = () => {
        const its = routes[pick].tolls.items;
        $('[data-toll-items]', dlg).innerHTML = its.length ? its.map((it, i) => {
          const n = count(it);
          return '<tr class="' + (n ? '' : 'text-slate-400') + '"><td>' + esc(it.facility) + (it.detail ? '<div class="text-xs text-slate-500">' + esc(it.detail) + '</div>' : '') + (it.generic ? '<div class="text-xs text-amber-700">Unlisted toll road — check the amount</div>' : '')
            + (it.stale ? '<div class="text-xs text-amber-700">Price last verified ' + esc(new Date(it.verified + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', year: 'numeric' })) + ' — may be out of date</div>' : '') + '</td>'
            + '<td class="num">' + n + '×</td>'
            + '<td class="num"><input class="input w-24 text-right tabular-nums" type="number" min="0" step="0.01" data-unit="' + i + '" value="' + ((units[i] || 0) / 100).toFixed(2) + '" aria-label="' + esc(it.facility) + ' toll each"></td>'
            + '<td class="num" data-line="' + i + '">' + money(n * (units[i] || 0)) + '</td></tr>';
        }).join('') : '<tr><td colspan="4" class="text-slate-500">No tolls on this route.</td></tr>';
        $('[data-toll-total]', dlg).textContent = money(total());
        $('[data-toll-trip]', dlg).textContent = round?.checked ? '(round trip, ' + passLabel[pass] + ')' : '(one way, ' + passLabel[pass] + ')';
      };
      const openModal = async () => {
        // Toll prices depend on the trip date; refresh them (not the miles) if it changed.
        if (!routes || routesDate !== (dateIn?.value || '')) { await calc(true, false); if (!routes) return; }
        if (applied && applied.routes === routes) { pick = applied.pick; pass = applied.pass; units = applied.units.slice(); } else { pick = 0; resetUnits(); }
        $$('input[name="_toll_pass"]', dlg).forEach((r) => { r.checked = r.value === pass; });
        renderScenarios(); renderItems();
        dlg.showModal();
      };
      $$('[data-tolls-open]', form).forEach((b) => b.addEventListener('click', openModal));
      dlg.addEventListener('change', (e) => {
        if (e.target.name === '_toll_route') { pick = Number(e.target.value); resetUnits(); renderItems(); }
        if (e.target.name === '_toll_pass') { pass = e.target.value; resetUnits(); renderScenarios(); renderItems(); }
      });
      dlg.addEventListener('input', (e) => {
        const i = e.target.dataset.unit; if (i == null) return;
        units[i] = toCents(e.target.value);
        $('[data-line="' + i + '"]', dlg).textContent = money(count(routes[pick].tolls.items[i]) * units[i]);
        $('[data-toll-total]', dlg).textContent = money(total());
      });

      // ----- Applying tolls to the form -----
      const writeFields = () => {
        const r = applied.routes[applied.pick];
        const rows = r.tolls.items.map((it, i) => ({ it, n: count(it), unit: applied.units[i] || 0 })).filter((x) => x.n && x.unit > 0);
        $('[data-tolls-fields]', form).innerHTML = rows.map((x, i) => '<input type="hidden" name="tolls[' + i + '][name]" value="' + esc(x.it.facility + (x.it.detail ? ' · ' + x.it.detail : '') + (x.n > 1 ? ' ×' + x.n : '')) + '">'
          + '<input type="hidden" name="tolls[' + i + '][amount]" value="' + (x.n * x.unit / 100).toFixed(2) + '">').join('')
          + '<input type="hidden" name="toll_payment_account_id" value="' + esc(applied.account) + '">'
          + '<input type="hidden" name="toll_route" value="' + esc(r.label + (r.via ? ' via ' + r.via : '') + ', ' + r.miles + ' mi each way' + (round?.checked ? ' (round trip)' : '')) + '">';
        const sum = rows.reduce((s, x) => s + x.n * x.unit, 0);
        actionIn.disabled = false; actionIn.value = 'set';
        if (removeBox) removeBox.checked = false;
        $('[data-tolls-text]', form).innerHTML = rows.length
          ? '<strong>Tolls to ' + (linkedHtml ? 'update' : 'add') + ':</strong> ' + money(sum) + ' <span class="text-slate-500">— ' + rows.map((x) => esc(x.it.facility)).join(', ') + ' · ' + passLabel[applied.pass] + '. Saved and linked when you ' + (linkedHtml ? 'save' : 'record') + ' the trip.</span>'
          : '<strong>No tolls</strong> <span class="text-slate-500">— ' + (linkedHtml ? 'linked tolls will be removed when you save.' : 'nothing will be added.') + '</span>';
        summary.hidden = false;
      };
      $('[data-toll-apply]', dlg).addEventListener('click', () => {
        applied = { routes, pick, pass, units: units.slice(), account: $('[data-toll-account]', dlg).value };
        const r = routes[pick];
        if (Number(milesIn.value) !== r.miles) { milesIn.value = r.miles; milesIn.dispatchEvent(new Event('input', { bubbles: true })); }
        writeFields();
        showStatus();
        dlg.close();
      });
      // Forget chosen tolls; an already-linked toll expense is kept unless "Remove linked tolls" is ticked.
      function resetApplied(note) {
        applied = null; actionIn.disabled = true; actionIn.value = '';
        $('[data-tolls-fields]', form).innerHTML = '';
        if (linkedHtml) { $('[data-tolls-text]', form).innerHTML = linkedHtml + (note ? ' <span class="text-amber-700">' + esc(note) + '</span>' : ''); } else if (note) { $('[data-tolls-text]', form).innerHTML = '<span class="text-amber-700">' + esc(note) + '</span>'; summary.hidden = false; } else { summary.hidden = true; }
      }
      $('[data-tolls-clear]', form)?.addEventListener('click', () => resetApplied());
      removeBox?.addEventListener('change', () => { if (removeBox.checked) resetApplied(); });
      round?.addEventListener('change', () => {
        if (applied) writeFields();
        if (routes) showStatus();
      });
    }
  }

  // ---------- Bank name lookup (routing / SWIFT) ----------
  {
    const box = $('[data-bank-lookup]');
    if (box) {
      const name = $('[data-lookup-name]', box); const status = $('[data-lookup-status]', box);
      const lookup = async (kind) => {
        const input = $(kind === 'routing' ? '[data-lookup-routing]' : '[data-lookup-swift]', box);
        const v = (input?.value || '').replace(/[\s-]/g, '');
        if (!v) return;
        status.textContent = 'Looking up…';
        try {
          const res = await fetch(box.dataset.lookupUrl + '?' + kind + '=' + encodeURIComponent(v), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
          const d = await res.json();
          if (!d.valid) { status.textContent = d.message || 'Not valid.'; input.setAttribute('aria-invalid', 'true'); return; }
          input.removeAttribute('aria-invalid');
          if (d.bank_name) { name.value = d.bank_name; status.textContent = 'Directory match' + (d.location ? ' · ' + d.location : ''); } else { status.textContent = d.message || 'Bank not found — enter the name.'; }
        } catch (_) { status.textContent = 'Lookup unavailable — enter the bank name.'; }
      };
      $$('[data-lookup-btn]', box).forEach((b) => b.addEventListener('click', () => lookup(b.dataset.lookupBtn)));
      const rn = $('[data-lookup-routing]', box);
      rn?.addEventListener('change', () => { if (rn.value.replace(/\D/g, '').length === 9) lookup('routing'); });
    }
  }

  // ---------- Payment methods follow the client's allowed methods ----------
  {
    const sel = $('[data-methods-client]');
    if (sel) {
      const client = $(sel.dataset.methodsClient);
      const boxes = $$('input[data-method-option]', sel);
      const note = $('[data-methods-note]', sel);
      const apply = (initial) => {
        const raw = client?.selectedOptions[0]?.dataset.methods;
        const allowed = raw ? JSON.parse(raw) : null;
        boxes.forEach((b) => {
          const ok = !allowed || allowed.includes(b.value);
          b.disabled = !ok;
          if (!ok) b.checked = false; else if (!initial && sel.dataset.fresh === '1') b.checked = true;
          b.closest('label')?.classList.toggle('opacity-50', !ok);
        });
        if (note) note.hidden = !allowed || boxes.every((b) => allowed.includes(b.value));
      };
      client?.addEventListener('change', () => apply(false));
      apply(true);
    }
  }

  // ---------- Modal dialogs: [data-dialog-open="id"], [data-dialog-close], backdrop click, reopen after validation errors ----------
  {
    $$('[data-dialog-open]').forEach((b) => b.addEventListener('click', () => document.getElementById(b.dataset.dialogOpen)?.showModal()));
    $$('dialog [data-dialog-close]').forEach((b) => b.addEventListener('click', () => b.closest('dialog').close()));
    $$('dialog.modal').forEach((d) => d.addEventListener('click', (e) => { if (e.target === d) d.close(); }));
    $$('dialog[data-open]').forEach((d) => d.showModal());
  }

  // ---------- Fee → net ----------
  $$('[data-fee-form]').forEach((f) => {
    const out = $('[data-net-out]', f);
    const update = () => { if (out) out.textContent = money(toCents($('[data-gross]', f)?.value) - toCents($('[data-fee]', f)?.value)); };
    f.addEventListener('input', update); update();
  });

  // ---------- Public invoice: "I've sent this" jumps to the report form with the method chosen ----------
  {
    const report = $('details#report');
    $$('[data-report-method]').forEach((a) => a.addEventListener('click', (e) => {
      if (!report) return;
      e.preventDefault();
      const m = $('select[name="method"]', report); if (m) m.value = a.dataset.reportMethod;
      report.open = true; report.scrollIntoView({ behavior: 'smooth', block: 'start' });
      $('input[name="amount"]', report)?.focus({ preventScroll: true });
    }));
    const reportSelect = report && $('select[name="method"]', report);
    $$('input[name="paymethod"]').forEach((r) => r.addEventListener('change', () => {
      if (reportSelect && $$('option', reportSelect).some((o) => o.value === r.value)) reportSelect.value = r.value;
    }));
  }
})();
