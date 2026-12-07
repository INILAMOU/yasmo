function parseHours(v) { v = String(v || '').trim().toLowerCase(); const m = v.match(/^(\d+)\s*(?:h|:)\s*(\d{1,2})?/); if (m) return +m[1] + (+(m[2] || 0)) / 60; return parseFloat(v.replace(',', '.')) || 0; }
// Petits comportements d'interface, sans bibliothèque.
document.addEventListener('click', e => {
  const copy = e.target.closest('[data-copy]');
  if (copy) {
    const el = document.getElementById(copy.dataset.copy);
    const txt = el ? (el.value ?? el.textContent) : '';
    const done = () => { const o = copy.textContent; copy.textContent = 'Copié'; setTimeout(() => copy.textContent = o, 1500); };
    const show = () => { const d = el && el.closest('details'); if (d) d.open = true; selectText(el); };
    if (navigator.clipboard) navigator.clipboard.writeText(txt).then(done, show);
    else show();
  }
  const open = e.target.closest('[data-open]');
  if (open) { const d = document.getElementById(open.dataset.open); if (d) { d.showModal(); const f = d.querySelector('input:not([type=hidden]),select,textarea'); if (f) f.focus(); } }
  const close = e.target.closest('[data-close]');
  if (close) close.closest('dialog').close();
  const conf = e.target.closest('[data-confirm]');
  if (conf && !confirm(conf.dataset.confirm)) e.preventDefault();
  else if (e.target.closest('[data-print]')) window.print();
  else { const rl = e.target.closest('[data-reload-later]'); if (rl) setTimeout(() => location.reload(), +rl.dataset.reloadLater || 1500); }
});
document.addEventListener('change', e => {
  const t = e.target;
  if (t.matches('[data-autosubmit]')) t.form.submit();
  if (t.matches('[data-toggle]')) {
    const target = document.getElementById(t.dataset.toggle);
    if (target) target.hidden = t.value !== (t.dataset.when || 'new');
  }
  if (t.matches('input[type=file][data-preview]')) {
    const box = document.getElementById(t.dataset.preview), f = t.files[0];
    if (!box) return;
    if (!f) { box.textContent = 'Aucun fichier joint.'; return; }
    if (f.size > 8 * 1024 * 1024) { box.textContent = 'Fichier trop lourd (8 Mo maximum).'; t.value = ''; return; }
    if (f.type.startsWith('image/')) { const img = new Image(); img.src = URL.createObjectURL(f); img.style.maxHeight = '140px'; img.alt = 'Aperçu du justificatif'; box.replaceChildren(img); }
    else box.textContent = 'Fichier joint : ' + f.name;
  }
  if (t.matches('[data-price]')) {
    const form = t.form, h = parseHours(form.querySelector('[name=hours]')?.value), p = parseFloat(t.closest('[data-price]')?.dataset.price || form.dataset.price || 0);
    const out = form.querySelector('[data-amount]'); if (out) out.value = money(h * p);
  }
});
function selectText(el) { if (!el) return; const r = document.createRange(); r.selectNodeContents(el); const s = getSelection(); s.removeAllRanges(); s.addRange(r); }
// Validation d'une demande : montant reçu = forfait + frais d'inscription (si la case est cochée), tant qu'il n'a pas été modifié à la main.
/** Montant au format de l'institut (devise, position du symbole, séparateur décimal : balise vi-money, posée par brand_head()). */
function money(x) {
  let f = { sym: '', pos: 'apres', dec: ',' };
  try { f = JSON.parse(document.querySelector('meta[name=vi-money]').content); } catch (e) { }
  const [int, cents] = (Math.round(x * 100) / 100).toFixed(2).split('.');
  const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, f.dec === ',' ? ' ' : ',');
  const n = grouped + f.dec + cents;
  if (!f.sym) return n;
  return f.pos === 'avant' ? f.sym + (/^[A-Za-z]/.test(f.sym) ? ' ' : '') + n : n + ' ' + f.sym;
}
const eurTxt = money;
document.addEventListener('input', e => { if (e.target.matches('[data-amount-input]')) e.target.dataset.touched = '1'; });
document.addEventListener('change', e => {
  const form = e.target.closest('form[data-autoamount]');
  if (!form || e.target.name !== 'fee') return;
  const total = parseFloat(form.dataset.base || 0) + (e.target.checked ? parseFloat(form.dataset.fee || 0) : 0);
  const out = form.querySelector('[data-total]'); if (out) out.textContent = eurTxt(total);
  const inp = form.querySelector('[data-amount-input]'); if (inp && !inp.dataset.touched) inp.value = total.toFixed(2);
});
// Modification d'un forfait : prix calculé mis à jour avec les heures et la remise.
document.addEventListener('input', e => {
  const form = e.target.closest('form[data-pkg-form]');
  if (!form) return;
  const h = parseHours(form.querySelector('[name=hours]').value), d = parseFloat(form.querySelector('[name=discount]').value || 0);
  const auto = Math.round(parseFloat(form.dataset.rate || 0) * h * (1 - d / 100) * 100) / 100;
  const out = form.querySelector('[data-pkg-auto]'); if (out) out.textContent = eurTxt(auto);
  if (e.target.name === 'price' || e.target.name === 'price_note') { const r = form.querySelector('[name=recalc][value="0"]'); if (r) r.checked = true; }
});
// Téléphone : le bouton « Menu » ouvre ou ferme la liste des rubriques.
(function () {
  const btn = document.querySelector('[data-menu]'), nav = document.getElementById('rail'), top = document.querySelector('header.top');
  if (!btn || !nav) return;
  const setTop = () => document.documentElement.style.setProperty('--top-h', (top ? top.offsetHeight : 58) + 'px');
  const toggle = open => { nav.classList.toggle('open', open); btn.setAttribute('aria-expanded', open ? 'true' : 'false'); setTop(); };
  btn.addEventListener('click', () => toggle(!nav.classList.contains('open')));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && nav.classList.contains('open')) { toggle(false); btn.focus(); } });
  document.addEventListener('click', e => { if (nav.classList.contains('open') && !nav.contains(e.target) && !btn.contains(e.target)) toggle(false); });
  // Choix d'une rubrique : le menu se referme tout de suite (sans attendre la page suivante), avec un repère de chargement.
  nav.addEventListener('click', e => {
    const a = e.target.closest('a[href]');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
    toggle(false);
    btn.classList.add('loading');
    const cur = btn.querySelector('.menu-cur');
    if (cur) cur.textContent = ' · ' + a.childNodes[0].textContent.trim() + '…';
    window.scrollTo(0, 0);
  });
  // Retour arrière : la page revient du cache du navigateur avec le menu fermé.
  window.addEventListener('pageshow', () => { toggle(false); btn.classList.remove('loading'); });
  window.addEventListener('resize', setTop);
  setTop();
})();
// Élève déjà inscrit / nouvel élève (saisie d'une demande, inscription directe)
document.addEventListener('change', e => {
  if (!e.target.matches('[data-who]')) return;
  const f = e.target.form, ex = e.target.value === 'existing';
  const a = f.querySelector('[data-who-existing]'), b = f.querySelector('[data-who-new]');
  if (a) a.hidden = !ex; if (b) b.hidden = ex;
});
// Recherche dans une liste (élève…) : par prénom, nom, code ou téléphone, sans tenir compte des accents ni des majuscules.
document.addEventListener('input', e => {
  const inp = e.target.closest('[data-filter-select]');
  if (!inp) return;
  const sel = inp.closest('form').querySelector('select[name="' + inp.dataset.filterSelect + '"]');
  if (!sel) return;
  const n = t => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  const words = n(inp.value.trim()).split(/\s+/).filter(Boolean);
  let first = null, count = 0;
  [...sel.options].forEach(o => {
    if (!o.value) { o.hidden = words.length > 0; return; }
    const ok = words.every(w => n(o.textContent).includes(w));
    o.hidden = !ok;
    if (ok) { count++; first = first || o; }
  });
  if (sel.selectedOptions[0] && sel.selectedOptions[0].hidden) sel.value = '';
  if (count === 1 && first) { sel.value = first.value; sel.dispatchEvent(new Event('change', { bubbles: true })); }
});
// Séance d'essai : « Autre date… » affiche le choix libre de l'enseignante, de la date et de l'heure.
document.addEventListener('change', e => {
  const s = e.target.closest('[data-trial-pick]');
  if (!s) return;
  const box = s.form.querySelector('[data-trial-manual]');
  if (box) box.hidden = s.value !== 'autre';
});

// Créneaux : « + Ajouter un créneau » affiche la ligne suivante (14 au maximum ; plusieurs le même jour possibles).
document.addEventListener('click', e => {
  const b = e.target.closest('[data-add-slot]');
  if (!b) return;
  const next = b.closest('[data-slot-list]').querySelector('.slot-row[hidden]');
  if (next) { next.hidden = false; next.querySelector('select').focus(); }
  if (!b.closest('[data-slot-list]').querySelector('.slot-row[hidden]')) b.hidden = true;
});

// Validation ou renouvellement à zéro : on prévient avant d'activer un forfait sans paiement.
document.addEventListener('submit', e => {
  const f = e.target.closest('form[data-zero-warn]');
  if (!f) return;
  const a = f.querySelector('[name=amount]');
  if (a && parseFloat(a.value || '0') === 0 && !confirm('Aucun paiement reçu : le forfait sera activé avec un solde dû (visible au tableau de bord). Continuer ?')) e.preventDefault();
}, true);

// Doublon possible (même élève, même formation) : on demande confirmation avant de valider.
document.addEventListener('submit', e => {
  const f = e.target.closest('form[data-dup-warn]');
  if (f && !e.defaultPrevented && !confirm(f.dataset.dupWarn)) e.preventDefault();
}, true);

// Formulaires « data-keep-scroll » (plages de disponibilité…) : après l'envoi, la page revient au même endroit
// au lieu de remonter en haut, et le message de confirmation s'affiche en bas de l'écran.
document.addEventListener('submit', e => {
  const f = e.target.closest('form[data-keep-scroll]');
  if (!f || e.defaultPrevented) return;
  try { sessionStorage.setItem('keepScroll', JSON.stringify({ path: location.pathname + location.search, y: scrollY })); } catch (x) { }
});
(function () {
  let k = null;
  try { k = JSON.parse(sessionStorage.getItem('keepScroll') || 'null'); sessionStorage.removeItem('keepScroll'); } catch (x) { }
  if (!k || k.path !== location.pathname + location.search) return;
  const go = () => {
    scrollTo(0, k.y);
    document.querySelectorAll('.flash:not(.demo)').forEach(fl => {
      if (fl.getBoundingClientRect().bottom > 0) return;
      const t = fl.cloneNode(true); t.classList.add('toast'); document.body.appendChild(t);
      setTimeout(() => t.remove(), 5000);
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
})();

// Devoirs : enregistrer une récitation au micro ; l'enregistrement est mis dans le champ « fichier » du formulaire de rendu.
document.querySelectorAll('[data-recorder]').forEach(box => {
  const start = box.querySelector('[data-rec-start]'), stop = box.querySelector('[data-rec-stop]');
  const status = box.querySelector('[data-rec-status]'), audio = box.querySelector('[data-rec-audio]');
  const input = box.closest('form').querySelector('input[type=file][name=file]');
  if (!window.MediaRecorder || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.DataTransfer) { box.hidden = true; return; }
  let rec = null, chunks = [], t0 = 0, timer = null;
  start.addEventListener('click', async () => {
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const type = ['audio/webm', 'audio/mp4', 'audio/ogg'].find(t => MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(t)) || '';
      rec = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
      chunks = [];
      rec.ondataavailable = e => { if (e.data.size) chunks.push(e.data); };
      rec.onstop = () => {
        stream.getTracks().forEach(tr => tr.stop());
        clearInterval(timer);
        const mime = (rec.mimeType || 'audio/webm').split(';')[0];
        const ext = mime.includes('mp4') ? 'm4a' : (mime.includes('ogg') ? 'ogg' : 'webm');
        const blob = new Blob(chunks, { type: mime });
        if (blob.size > 10 * 1024 * 1024) { status.textContent = 'Enregistrement trop long (10 Mo maximum) : recommencez en plus court.'; return; }
        const dt = new DataTransfer();
        dt.items.add(new File([blob], 'recitation.' + ext, { type: mime }));
        input.files = dt.files;
        audio.src = URL.createObjectURL(blob); audio.hidden = false;
        status.textContent = 'Enregistrement prêt (' + Math.round((Date.now() - t0) / 1000) + ' s) : écoutez-le, puis « Rendre le devoir ».';
        start.hidden = false; start.textContent = '🎙 Recommencer'; stop.hidden = true;
      };
      rec.start();
      t0 = Date.now();
      start.hidden = true; stop.hidden = false; audio.hidden = true;
      timer = setInterval(() => { status.textContent = 'Enregistrement… ' + Math.round((Date.now() - t0) / 1000) + ' s'; }, 500);
    } catch (e) { status.textContent = "Micro inaccessible : autorisez le micro, ou joignez un fichier audio."; }
  });
  stop.addEventListener('click', () => { if (rec && rec.state !== 'inactive') rec.stop(); });
});

// Application installable et notifications sur cet appareil.
if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
// Installer l'application : bouton (Android), étapes (iPhone), menu du navigateur (autres) ; « Plus tard » = 3 jours.
function obWantsInstall() {   // téléphone, application pas encore installée, pas de « Plus tard » récent
  const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  return !standalone && !obLater('install') && /android|iphone|ipad|ipod|mobile/i.test(navigator.userAgent) && !!document.querySelector('[data-onboard-install]');
}
function obLater(k) { try { return Date.now() - (+localStorage.getItem('ob_later_' + k) || 0) < 3 * 86400e3; } catch (e) { return false; } }
(() => {
  const box = document.querySelector('[data-onboard-install]');
  const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const markInstalled = () => {
    try { if (localStorage.getItem('ob_installed')) return; localStorage.setItem('ob_installed', '1'); } catch (e) {}
    const csrf = box?.dataset.csrf || document.querySelector('[data-notif]')?.dataset.csrf; if (!csrf) return;
    const fd = new FormData(); fd.append('_csrf', csrf); fetch('index.php?p=push/installed', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
  };
  if (standalone) { markInstalled(); return; }
  if (!box || obLater('install')) return;
  const part = c => { ['ob-android', 'ob-ios', 'ob-other'].forEach(x => { box.querySelector('.' + x).hidden = x !== c; }); box.hidden = false; };
  let deferred = null;
  if (/iphone|ipad|ipod/i.test(navigator.userAgent)) part('ob-ios');
  window.addEventListener('beforeinstallprompt', e => { e.preventDefault(); deferred = e; part('ob-android'); });
  setTimeout(() => { if (!deferred && box.hidden && !/iphone|ipad|ipod/i.test(navigator.userAgent) && /android|mobile/i.test(navigator.userAgent)) part('ob-other'); }, 2500);
  box.addEventListener('click', async e => {
    if (e.target.closest('[data-ob-install]') && deferred) { deferred.prompt(); const c = await deferred.userChoice; deferred = null; if (c.outcome === 'accepted') { box.hidden = true; markInstalled(); } }
  });
  window.addEventListener('appinstalled', () => { box.hidden = true; markInstalled(); });
})();
document.addEventListener('click', e => {
  const b = e.target.closest('[data-ob-later]'); if (!b) return;
  const k = b.dataset.obLater || 'install';
  try { localStorage.setItem('ob_later_' + k, String(Date.now())); } catch (er) {}
  const box = b.closest('[data-onboard-install], [data-notif]'); if (box) box.hidden = true;
});
document.querySelectorAll('[data-notif]').forEach(async card => {
  const show = cls => ['notif-off', 'notif-ios', 'notif-on', 'notif-denied'].forEach(c => { card.querySelector('.' + c).hidden = c !== cls; });
  const say = (sel, t) => { const m = card.querySelector(sel); if (m) m.textContent = t; };
  const post = async (act, data) => {
    const fd = new FormData(); fd.append('_csrf', card.dataset.csrf);
    Object.entries(data || {}).forEach(([k, v]) => fd.append(k, v));
    const r = await fetch('index.php?p=push/' + act, { method: 'POST', body: fd, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || 'Erreur ' + r.status);
    return j;
  };
  const ios = /iphone|ipad|ipod/i.test(navigator.userAgent);
  const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
    if (ios && !standalone && !card.hasAttribute('data-onboard') && !obWantsInstall()) { card.hidden = false; show('notif-ios'); }
    return;   // navigateur sans notifications : rien à proposer
  }
  const onboard = card.hasAttribute('data-onboard');
  if (onboard && obLater('notif')) return;   // « Plus tard »
  card.hidden = false;
  const reg = await navigator.serviceWorker.ready;
  let sub = await reg.pushManager.getSubscription();
  if (onboard && (sub || Notification.permission === 'denied')) { card.hidden = true; return; }
  if (!sub && obWantsInstall()) { card.hidden = true; return; }   // d'abord installer l'application, ensuite les notifications
  if (onboard && !card.querySelector('[data-ob-later]')) { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn small ghost'; b.dataset.obLater = 'notif'; b.textContent = 'Plus tard'; card.querySelector('.notif-off .row').appendChild(b); }
  if (Notification.permission === 'denied') return show('notif-denied');
  if (sub) { show('notif-on'); post('subscribe', { endpoint: sub.endpoint }).catch(() => {}); } else show('notif-off');
  const key = Uint8Array.from(atob(card.dataset.vapid.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((card.dataset.vapid.length + 3) % 4)), c => c.charCodeAt(0));
  card.querySelector('[data-notif-on]').addEventListener('click', async () => {
    try {
      say('[data-notif-msg]', '…');
      const perm = await Notification.requestPermission();
      if (perm !== 'granted') { show(perm === 'denied' ? 'notif-denied' : 'notif-off'); say('[data-notif-msg]', 'Notifications non autorisées.'); return; }
      sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
      await post('subscribe', { endpoint: sub.endpoint });
      show('notif-on');
      const t = await post('test');
      say('[data-notif-msg2]', t.message || '');
    } catch (e) { say('[data-notif-msg]', 'Activation impossible : ' + e.message); }
  });
  card.querySelector('[data-notif-test]').addEventListener('click', async () => {
    try { say('[data-notif-msg2]', (await post('test')).message || ''); } catch (e) { say('[data-notif-msg2]', e.message); }
  });
  card.querySelector('[data-notif-off]').addEventListener('click', async () => {
    try { if (sub) { await post('unsubscribe', { endpoint: sub.endpoint }); await sub.unsubscribe(); sub = null; } show('notif-off'); say('[data-notif-msg]', 'Notifications désactivées sur cet appareil.'); }
    catch (e) { say('[data-notif-msg2]', e.message); }
  });
});

// message WhatsApp envoyé ou copié depuis une demande : on le note (étiquette « réponse attendue »)
document.addEventListener('click', (ev) => {
  const box = ev.target.closest('.msgbox[data-track]');
  if (!box || !ev.target.closest('a.btn, button')) return;
  const fd = new FormData();
  fd.append('_csrf', box.dataset.csrf); fd.append('act', 'msg_track'); fd.append('id', box.dataset.rid);
  fd.append('kind', box.dataset.track); fd.append('info', box.dataset.info || '');
  const url = 'index.php?p=admin/demandes';
  if (!(navigator.sendBeacon && navigator.sendBeacon(url, fd))) fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
  if (!box.querySelector('.tracked')) { const s = document.createElement('span'); s.className = 'tracked small muted'; s.textContent = ' ✓ envoi noté sur la demande'; box.querySelector('.row').appendChild(s); }
});
// Poste en consultation seule : les boutons qui enregistrent sont désactivés (le serveur refuse de toute façon).
document.querySelectorAll('[data-readonly] form').forEach(f => {
  if ((f.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
  f.querySelectorAll('button:not([type=button]), input[type=submit]').forEach(b => { b.disabled = true; b.title = 'Consultation seule pour votre poste'; });
});
// Salle de cours : le champ « lien » n'apparaît que pour « Autre lien »
document.addEventListener('change', ev => {
  const s = ev.target.closest && ev.target.closest('select[data-room-mode]');
  if (!s) return;
  const i = document.getElementById(s.dataset.roomMode);
  if (i) { i.hidden = s.value !== 'lien'; if (!i.hidden) i.focus(); }
});
// Renouvellement : total = solde dû + heures × tarif ; montant reçu pré-rempli tant qu'il n'est pas modifié ; paiement partiel ou avance signalés.
function renewCalc(form) {
  const h = parseHours(form.querySelector('[name=hours]')?.value), p = parseFloat(form.dataset.price || 0), due = parseFloat(form.dataset.due || 0), step = parseInt(form.dataset.step || 60, 10);
  const price = Math.round(h * p * 100) / 100, total = Math.round((due + price) * 100) / 100;
  const t = form.querySelector('[data-total]'); if (t) t.textContent = eurTxt(total);
  const inp = form.querySelector('[data-amount-input]'); if (inp && !inp.dataset.touched) inp.value = total.toFixed(2);
  const paid = parseFloat(inp?.value || 0), note = form.querySelector('[data-partial]'), m = Math.round(h * 60);
  if (!note) return;
  if (!inp) { note.textContent = m > 0 && m % step ? '⚠ Choisissez un nombre entier de séances.' : ''; return; }
  if (m > 0 && m % step) note.textContent = '⚠ Les séances durent ' + (step % 60 ? (step >= 60 ? Math.floor(step / 60) + ' h ' : '') + (step % 60) + ' min' : step / 60 + ' h') + ' : choisissez un nombre entier de séances.';
  else if (paid < total - 0.004) note.textContent = '· Paiement partiel : il restera ' + eurTxt(total - paid) + ' dû.';
  else if (paid > total + 0.004) note.textContent = '· Avance de ' + eurTxt(paid - total) + ' sur le nouveau forfait.';
  else note.textContent = '';
}
// Renouvellement groupé : total = somme des inscriptions cochées (solde dû + heures × tarif).
function renewMultiCalc(form) {
  let grand = 0;
  form.querySelectorAll('[data-line]').forEach(l => {
    const on = l.querySelector('[data-pick]').checked, h = parseHours(l.querySelector('[data-hours]').value);
    const t = Math.round(((parseFloat(l.dataset.due || 0)) + h * parseFloat(l.dataset.price || 0)) * 100) / 100;
    l.querySelector('[data-line-total]').textContent = on ? eurTxt(t) : '—';
    if (on) grand += t;
  });
  const g = form.querySelector('[data-grand]'); if (g) g.textContent = eurTxt(Math.round(grand * 100) / 100);
}
document.addEventListener('input', e => { const f = e.target.closest('form[data-renew-multi]'); if (f) renewMultiCalc(f); });
document.addEventListener('change', e => { const f = e.target.closest('form[data-renew-multi]'); if (f) renewMultiCalc(f); });
document.querySelectorAll('form[data-renew-multi]').forEach(renewMultiCalc);
document.addEventListener('input', e => { const f = e.target.closest('form[data-renew]'); if (f && (e.target.name === 'hours' || e.target.name === 'amount')) renewCalc(f); });
document.addEventListener('change', e => { const f = e.target.closest('form[data-renew]'); if (f && e.target.name === 'hours') renewCalc(f); });
document.addEventListener('click', e => {
  const b = e.target.closest('[data-set-hours]'); if (!b) return;
  const f = b.closest('form'), i = f?.querySelector('[name=hours]'); if (!i) return;
  i.value = b.dataset.setHours; i.dispatchEvent(new Event('input', { bubbles: true }));
});

/* Photos de téléphone : réduites avant l'envoi (une photo de 50 Mpx pèse 10 à 20 Mo et l'envoi échouait). Les PDF et petits fichiers ne sont pas touchés. */
document.addEventListener('change', async e => {
  const inp = e.target.closest('input[type=file]'); if (!inp || !inp.files || !inp.files.length || inp.dataset.noCompress !== undefined) return;
  const out = new DataTransfer(); let changed = false;
  for (const f of inp.files) {
    if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size < 1.5 * 1048576 || !window.createImageBitmap) { out.items.add(f); continue; }
    try {
      const bmp = await createImageBitmap(f), k = Math.min(1, 2200 / Math.max(bmp.width, bmp.height));
      const cv = document.createElement('canvas'); cv.width = Math.round(bmp.width * k); cv.height = Math.round(bmp.height * k);
      cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
      const blob = await new Promise(r => cv.toBlob(r, 'image/jpeg', 0.85));
      if (blob && blob.size < f.size) { out.items.add(new File([blob], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' })); changed = true; } else out.items.add(f);
    } catch (err) { out.items.add(f); }
  }
  if (changed) inp.files = out.files;
});

// Identité : nuancier ↔ code couleur, aperçu en direct, « Remettre les couleurs Yesmou ».
(() => {
  const form = document.querySelector('[data-brand-form]'); if (!form) return;
  const prev = form.querySelector('[data-brand-preview]');
  const MAP = { couleur_principale: ['--accent', '--sable-clair'], couleur_secondaire: ['--sable'], couleur_texte: ['--ink', '--brun'], couleur_fond: ['--bg'], couleur_accent: ['--henne'], couleur_accent_fond: ['--henne-bg'] };
  const ok = v => /^#[0-9a-f]{6}$/i.test(v);
  const apply = () => {
    if (!prev) return;
    for (const [k, vars] of Object.entries(MAP)) {
      const t = form.querySelector('[name="' + k + '"]'); if (!t || !ok(t.value)) continue;
      for (const v of vars) prev.style.setProperty(v, v === '--sable-clair' ? t.value + '22' : t.value);
    }
    const ft = form.querySelector('[name=police_titres]'), fx = form.querySelector('[name=police_texte]');
    if (ft) prev.style.setProperty('--f-display', '"' + ft.value + '",system-ui,sans-serif');
    if (fx) prev.style.setProperty('--f-body', '"' + fx.value + '",system-ui,sans-serif');
  };
  form.addEventListener('input', e => {
    const t = e.target;
    if (t.dataset.colorFor) { const x = form.querySelector('[name="' + t.dataset.colorFor + '"]'); if (x) x.value = t.value.toUpperCase(); }
    else if (t.dataset.brand && ok(t.value)) { const x = form.querySelector('[data-color-for="' + t.dataset.brand + '"]'); if (x) x.value = t.value; }
    apply();
  });
  form.querySelector('[data-brand-reset]')?.addEventListener('click', e => {
    const vals = JSON.parse(e.currentTarget.dataset.brandReset);
    for (const [k, v] of Object.entries(vals)) {
      const t = form.querySelector('[name="' + k + '"]'), c = form.querySelector('[data-color-for="' + k + '"]');
      if (t) t.value = v; if (c) c.value = v;
    }
    apply();
  });
  apply();
})();
