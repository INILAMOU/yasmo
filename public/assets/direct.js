function parseHours(v) { v = String(v || '').trim().toLowerCase(); const m = v.match(/^(\d+)\s*(?:h|:)\s*(\d{1,2})?/); if (m) return +m[1] + (+(m[2] || 0)) / 60; return parseFloat(v.replace(',', '.')) || 0; }
function hoursTxt(h) { const t = Math.round(h * 60), hh = Math.floor(t / 60), mm = t % 60; return mm ? hh + ' h ' + String(mm).padStart(2, '0') : hh + ' h'; }
// Inscription directe : élève existant ou nouveau, recherche d'enseignante, montant calculé automatiquement.
(function () {
  const form = document.getElementById('directForm');
  if (!form) return;
  const data = JSON.parse(document.getElementById('directData').textContent);
  const $ = s => form.querySelector(s);
  const eur = x => money(x);   // format de l'institut (app.js)

  function who() {
    const ex = form.querySelector('[data-who]:checked').value === 'existing';
    $('[data-who-existing]').hidden = !ex; $('[data-who-new]').hidden = ex;
    return ex;
  }
  function picked() {
    const s = [...form.querySelectorAll('[data-subject]')].find(x => x.querySelector('.topics input:checked'));
    if (!s) return null;
    return { sid: s.dataset.subject, topics: [...s.querySelectorAll('.topics input:checked')].map(i => i.value),
      type: (s.querySelector('[name$="[type]"]:checked') || {}).value || 'Individuel' };
  }

  // Recherche d'enseignante : par nom, et seulement celles qui proposent la formation cochée.
  const sel = $('[data-teacher-select]'), search = $('[data-teacher-search]'), only = $('[data-teacher-only]'), count = $('[data-teacher-count]');
  const norm = t => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  function filterTeachers() {
    const q = norm(search.value.trim()), p = picked();
    let n = 0;
    [...sel.options].forEach(o => {
      const courses = (o.dataset.courses || '').split(',');
      const okName = !q || norm(o.textContent).includes(q);
      const okCourse = !only.checked || !p || p.topics.every(t => courses.includes(t));
      o.hidden = !(okName && okCourse);
      if (!o.hidden) n++;
    });
    if (sel.selectedOptions[0] && sel.selectedOptions[0].hidden) sel.value = '';
    count.textContent = n ? `${n} enseignante(s)` : (p && only.checked ? 'Aucune enseignante ne propose cette formation (décochez le filtre pour toutes les voir).' : 'Aucune enseignante trouvée.');
  }

  // Montant : tarif × heures × (1 − remise) + frais d'inscription si demandés.
  const amount = $('[data-amount-input]');
  function compute() {
    const ex = who();
    const sid = $('[name=student_id]').value;
    const feeKnownPaid = ex && sid && String(data.feePaid[sid]) === '1';
    $('[data-fee-box]').hidden = feeKnownPaid;
    $('[data-fee-paid]').hidden = !feeKnownPaid;
    const feeOn = !feeKnownPaid && $('[name=fee]').checked;
    const p = picked();
    const group = $('[name=group_id]');
    const rate = p ? ((data.prices[p.sid] || {})[p.type] || 0) : 0;
    const hours = parseHours($('[name=hours]').value), disc = parseFloat($('[name=discount]').value || 0);
    const pkg = Math.round(rate * hours * (1 - disc / 100) * 100) / 100;
    const fee = feeOn ? data.fee : 0;
    $('[data-total]').textContent = p ? eur(pkg + fee) : '—';
    $('[data-total-detail]').textContent = p ? `(forfait ${eur(pkg)} = ${eur(rate)} × ${hoursTxt(hours)}${disc ? ' − ' + disc + ' %' : ''}${fee ? ' + frais ' + eur(fee) : ''})` : '(choisissez la formation)';
    if (p && !amount.dataset.touched) amount.value = (pkg + fee).toFixed(2);
  }

  form.addEventListener('input', e => {
    if (e.target === amount) { amount.dataset.touched = '1'; return; }   // saisi à la main : on ne l'écrase plus
    if (e.target === search) filterTeachers(); else compute();
  });
  form.addEventListener('change', () => { filterTeachers(); compute(); });
  filterTeachers(); compute();
})();
