// Formulaire d'inscription en étapes. Sans JavaScript, tout s'affiche et le formulaire fonctionne quand même.
(function () {
  const form = document.getElementById('wiz');
  const embedded = window.parent !== window;
  const tell = msg => { if (embedded) window.parent.postMessage(Object.assign({ elanis: true }, msg), '*'); };

  // Hauteur envoyée à la page du site qui affiche le formulaire, pour que le cadre s'ajuste.
  if (embedded && 'ResizeObserver' in window) {
    new ResizeObserver(() => tell({ height: Math.ceil(document.documentElement.scrollHeight) })).observe(document.body);
  }
  if (!form) { tell({ top: true }); return; }

  // Fuseau du navigateur : rend la conversion d'heure exacte même si le numéro est d'un autre pays.
  try { document.getElementById('tz').value = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}

  document.documentElement.classList.add('js');
  const steps = [...form.querySelectorAll('.wiz-step')];
  const dots = [...document.querySelectorAll('[data-step-dot]')];
  const prev = form.querySelector('[data-prev]'), next = form.querySelector('[data-next]'), submit = form.querySelector('[data-submit]');
  const subjects = [...form.querySelectorAll('[data-subject]')];
  const days = [...form.querySelectorAll('[data-day]')];
  const txt = el => el ? el.textContent.replace(/\s+/g, ' ').trim() : '';
  const chipText = input => window.elanisDispo.chipText(input);
  let cur = 0;

  // En cas d'erreur renvoyée par le serveur, revenir à l'étape concernée.
  const err = document.getElementById('wizError');
  if (err) {
    const t = err.textContent;
    cur = /formation/i.test(t) ? 1 : /jour/i.test(t) ? 2 : /âge|nom de l'élève/i.test(t) ? 0 : /WhatsApp|conditions|ouverte/i.test(t) ? 3 : 0;
  }

  const D = window.elanisDispo;
  const isPicked = D.isPicked;
  const refresh = () => D.refresh(form);

  /* ---------- navigation ---------- */
  function show(i, focus) {
    cur = i;
    steps.forEach((s, k) => s.classList.toggle('on', k === i));
    dots.forEach((d, k) => { d.classList.toggle('on', k === i); d.classList.toggle('done', k < i); });
    prev.hidden = i === 0;
    next.hidden = i === steps.length - 1;
    submit.hidden = i !== steps.length - 1;
    if (i === steps.length - 1) recap();
    if (focus) {
      const card = form.closest('.wiz-card');
      if (embedded) tell({ top: true }); else if (card.getBoundingClientRect().top < 0) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
      const f = steps[i].querySelector('input:not([type=hidden]):not([type=radio]):not([type=checkbox]):not([type=time]),textarea');
      if (f && !f.value) f.focus({ preventScroll: true });
    }
  }

  /* ---------- vérifications ---------- */
  function clearErr(box) { box.classList.remove('invalid'); const m = box.nextElementSibling; if (m && m.classList.contains('wiz-err')) m.remove(); }
  function boxErr(box, msg) {
    box.classList.add('invalid');
    let m = box.nextElementSibling;
    if (!(m && m.classList.contains('wiz-err'))) { m = document.createElement('p'); m.className = 'wiz-err'; m.setAttribute('role', 'alert'); box.after(m); }
    m.textContent = msg;
  }

  function valid(i) {
    const s = steps[i];
    let first = null;
    const fail = (box, msg) => { boxErr(box, msg); first = first || box; };
    s.querySelectorAll('.chs.invalid').forEach(clearErr);

    if (s.querySelector('.subjects, .days')) { const f = D.check(s); if (f) first = f; }
    // radios obligatoires
    new Set([...s.querySelectorAll('input[type=radio][required]')].map(r => r.name)).forEach(name => {
      if (!s.querySelector(`input[name="${name}"]:checked`)) fail(s.querySelector(`input[name="${name}"]`).closest('.chs'), 'Choisissez une réponse.');
    });
    // champs simples
    s.querySelectorAll('input:not([type=radio]):not([type=checkbox]):not([type=hidden]):not([type=time]),textarea').forEach(f => {
      if (f.closest('[hidden]')) return;
      if (f.name === 'phone') f.setCustomValidity(f.value.replace(/\D/g, '').length >= 8 ? '' : 'Indiquez le numéro complet avec l\'indicatif du pays, par exemple +33 6 12 34 56 78.');
      if (!f.checkValidity() && !first) { first = f; f.reportValidity(); }
    });
    // âge maximum des garçons (réglage de l'institut)
    const ageF = s.querySelector('[name=age]'), boy = s.querySelector('input[name=gender][value=Masculin]');
    const maxB = parseInt(form.dataset.ageMaxGarcons || '0', 10);
    if (ageF && boy && maxB > 0 && boy.checked && parseInt(ageF.value, 10) > maxB && !first) fail(boy.closest('.chs'), `Pour les garçons, nos cours sont ouverts jusqu'à ${maxB} ans. Pour un élève plus âgé, écrivez-nous sur WhatsApp : nous vous orienterons.`);
    const acc = s.querySelector('[name=accept]');
    if (acc && !acc.checked && !first) { first = acc; acc.reportValidity(); }
    if (first && first.scrollIntoView) first.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return !first;
  }

  next.addEventListener('click', () => { if (valid(cur)) show(cur + 1, true); });
  prev.addEventListener('click', () => show(cur - 1, true));
  form.addEventListener('submit', e => {
    for (let i = 0; i < steps.length; i++) if (!valid(i)) { e.preventDefault(); show(i, true); valid(i); return; }
    submit.disabled = true; submit.textContent = 'Envoi…';
  });
  form.addEventListener('change', e => {
    const box = e.target.closest('.chs.invalid');
    if (box) clearErr(box);
    if (e.target.name === 'pour') parentField();
  });
  // Entrée dans un champ : passe à l'étape suivante au lieu d'envoyer.
  form.addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.tagName === 'INPUT' && cur < steps.length - 1) { e.preventDefault(); next.click(); }
  });

  function parentField() {
    const child = form.querySelector('input[name=pour][value=enfant]').checked;
    const f = form.querySelector('[data-parent-field]');
    f.hidden = !child;
    f.querySelector('input').required = child;
  }

  function recap() {
    const box = document.getElementById('recap');
    const val = n => (form.elements[n] && form.elements[n].value) || '';
    const pick = (root, sel) => { const i = root.querySelector(sel + ':checked'); return i ? chipText(i) : ''; };
    const rows = [['Élève', `${val('name')}${val('age') ? ', ' + val('age') + ' ans' : ''}`]];
    subjects.filter(isPicked).forEach(sj => {
      const topics = [...sj.querySelectorAll('.topics input:checked')].map(chipText);
      const subj = txt(sj.querySelector('.subject-head b'));
      const title = topics.length > 1 || topics[0] !== subj ? `${subj} : ${topics.join(', ')}` : subj;
      rows.push([title, `${pick(sj, '[name$="[type]"]')} · ${pick(sj, '[name$="[level]"]')} · ${pick(sj, '[name$="[sessions]"]')} × ${pick(sj, '[name$="[minutes]"]')} par semaine`]);
    });
    const dd = days.filter(D.dayOn).map(d => `${txt(d.querySelector('.day-head span')).slice(0, 3)} : ${d.querySelector('.day-sum').textContent || 'toute la journée'}`);
    rows.push(['Disponibilités', dd.join(' · ')]);
    const tr = form.querySelector('[name=trial]');
    if (tr && tr.checked) rows.push(["Séance d'essai", 'Oui, avant de s\'engager']);
    const dl = document.createDocumentFragment();
    rows.forEach(([k, v]) => { const dt = document.createElement('dt'), d = document.createElement('dd'); dt.textContent = k; d.textContent = v || '—'; dl.append(dt, d); });
    box.replaceChildren(dl);
    box.hidden = false;
  }

  parentField();
  refresh();
  show(cur, false);
})();
