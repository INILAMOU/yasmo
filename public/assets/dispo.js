// Formations et disponibilités jour par jour : ouverture des détails, résumé de chaque jour, recopie des horaires,
// vérifications avant envoi (sauf dans le formulaire en étapes, qui vérifie lui-même étape par étape).
(function () {
  const txt = el => el ? el.textContent.replace(/\s+/g, ' ').trim() : '';
  const chipText = input => { const sp = input.nextElementSibling; return txt(sp.querySelector('b') || sp); };
  const toMin = v => { const m = /^(\d{1,2}):(\d{2})/.exec(v || ''); return m ? +m[1] * 60 + +m[2] : null; };
  const isPicked = s => !!s.querySelector('.topics input:checked');
  const dayOn = d => d.querySelector('.day-head input').checked;

  function refresh(root) {
    root = root || document;
    root.querySelectorAll('[data-subject]').forEach(s => s.classList.toggle('picked', isPicked(s)));
    const days = [...root.querySelectorAll('[data-day]')];
    const onDays = days.filter(dayOn);
    days.forEach(d => {
      d.classList.toggle('on', dayOn(d));
      const ms = [...d.querySelectorAll('.moments input:checked')].map(chipText);
      const de = d.querySelector('[name$="[de]"]').value, a = d.querySelector('[name$="[a]"]').value;
      if (de && a) ms.push(`${de}–${a}`);
      d.querySelector('.day-sum').textContent = dayOn(d) ? ms.join(', ') : '';
      d.querySelector('[data-copy-day]').hidden = !(dayOn(d) && onDays.length > 1 && ms.length);
    });
  }

  function clearErr(box) { box.classList.remove('invalid'); const m = box.nextElementSibling; if (m && m.classList.contains('wiz-err')) m.remove(); }
  function boxErr(box, msg) {
    box.classList.add('invalid');
    let m = box.nextElementSibling;
    if (!(m && m.classList.contains('wiz-err'))) { m = document.createElement('p'); m.className = 'wiz-err'; m.setAttribute('role', 'alert'); box.after(m); }
    m.textContent = msg;
  }
  /** Vérifie formations et/ou jours dans root ; renvoie le premier élément en erreur, ou null. */
  function check(root, opts) {
    opts = opts || {};
    let first = null;
    const fail = (box, msg) => { boxErr(box, msg); first = first || box; };
    root.querySelectorAll('.subjects.invalid, .days.invalid, .day-card.invalid').forEach(clearErr);
    const subjBox = root.querySelector('.subjects');
    const subjects = [...root.querySelectorAll('[data-subject]')];
    if (subjBox && !subjects.some(isPicked)) fail(subjBox, 'Choisissez au moins une formation.');
    const daysBox = root.querySelector('.days');
    if (daysBox) {
      const on = [...root.querySelectorAll('[data-day]')].filter(dayOn);
      if (!on.length && !opts.daysOptional) fail(daysBox, 'Cochez au moins un jour.');
      on.forEach(d => {
        const de = toMin(d.querySelector('[name$="[de]"]').value), a = toMin(d.querySelector('[name$="[a]"]').value);
        const name = txt(d.querySelector('.day-head span'));
        if ((de === null) !== (a === null)) fail(d, `${name} : indiquez l'heure de début et l'heure de fin.`);
        else if (de !== null && a <= de) fail(d, `${name} : l'heure de fin doit être après l'heure de début.`);
        else if (de === null && !d.querySelector('.moments input:checked')) fail(d, `${name} : choisissez au moins un moment, ou des heures précises.`);
      });
      const allSubjects = [...(root.closest('form') || document).querySelectorAll('[data-subject]')];
      const maxSessions = Math.max(0, ...allSubjects.filter(isPicked).map(sj => +(sj.querySelector('[name$="[sessions]"]:checked') || { value: 1 }).value));
      if (on.length && on.length < maxSessions) fail(daysBox, `Pour ${maxSessions} séances par semaine, cochez au moins ${maxSessions} jours (un jour par séance).`);
    }
    return first;
  }

  document.addEventListener('change', e => {
    if (!e.target.closest('[data-subject],[data-day]')) return;
    refresh(e.target.closest('form'));
    const box = e.target.closest('.invalid');
    if (box) clearErr(box);
    const parent = e.target.closest('.subjects.invalid, .days.invalid');
    if (parent) clearErr(parent);
  });
  document.addEventListener('input', e => { if (e.target.type === 'time' && e.target.closest('[data-day]')) refresh(e.target.closest('form')); });
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-copy-day]');
    if (!b) return;
    const form = b.closest('form'), src = b.closest('[data-day]');
    const ms = [...src.querySelectorAll('.moments input')].map(i => i.checked);
    const de = src.querySelector('[name$="[de]"]').value, a = src.querySelector('[name$="[a]"]').value;
    [...form.querySelectorAll('[data-day]')].filter(d => d !== src && dayOn(d)).forEach(d => {
      d.querySelectorAll('.moments input').forEach((i, k) => { i.checked = ms[k]; });
      d.querySelector('[name$="[de]"]').value = de; d.querySelector('[name$="[a]"]').value = a;
      clearErr(d);
    });
    refresh(form);
    b.textContent = 'Recopié ✓'; setTimeout(() => { b.textContent = 'Mêmes horaires pour les autres jours cochés'; }, 1500);
  });
  // Formulaires simples (espace famille, saisie par l'administration) : vérification à l'envoi.
  document.addEventListener('submit', e => {
    const form = e.target;
    if (!form.matches('[data-dispo-form]')) return;
    const first = check(form, { daysOptional: form.hasAttribute('data-days-optional') });
    if (first) { e.preventDefault(); first.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  });

  document.documentElement.classList.add('js');
  try { const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; document.querySelectorAll('[data-tz]').forEach(i => { i.value = tz; }); } catch (e) {}
  window.elanisDispo = { refresh, check, clearErr, chipText, isPicked, dayOn, txt };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => refresh()); else refresh();
})();
