// Candidature enseignante : formulaire en étapes et raccourcis de disponibilités. Sans JavaScript, tout s'affiche et le formulaire fonctionne.
(function () {
  const form = document.getElementById('candForm');
  if (!form) return;
  document.documentElement.classList.add('js');
  const steps = [...form.querySelectorAll('.wiz-step')];
  const dots = [...document.querySelectorAll('[data-step-dot]')];
  const prev = form.querySelector('[data-prev]'), next = form.querySelector('[data-next]'), submit = form.querySelector('[data-submit]');
  let cur = 0;
  const err = document.querySelector('.flash.bad');
  if (err) { const t = err.textContent; cur = /contrat|signer|RIB|RIP|CCP|compte|titulaire|chiffres/i.test(t) ? 4 : /formation|niveau/i.test(t) ? 1 : /disponibilit|plage/i.test(t) ? 2 : /WhatsApp|accept|ouverte|connexion/i.test(t) ? 3 : 0; }

  function show(i, scroll) {
    cur = i;
    steps.forEach((s, k) => s.classList.toggle('on', k === i));
    dots.forEach((d, k) => { d.classList.toggle('on', k === i); d.classList.toggle('done', k < i); });
    prev.hidden = i === 0; next.hidden = i === steps.length - 1; submit.hidden = i !== steps.length - 1;
    if (scroll) form.closest('.wiz-card').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  function valid(i) {
    const fields = [...steps[i].querySelectorAll('input,select,textarea')];
    for (const f of fields) if (!f.checkValidity()) { f.reportValidity(); return false; }
    if (i === 1 && !steps[i].querySelector('input[name="courses[]"]:checked')) { alert('Choisissez au moins une formation que vous enseignez.'); return false; }
    return true;
  }
  next.addEventListener('click', () => { if (valid(cur)) show(cur + 1, true); });
  prev.addEventListener('click', () => show(cur - 1, true));
  dots.forEach((d, k) => d.addEventListener('click', () => { if (k < cur || valid(cur)) show(k, true); }));
  show(cur, false);

  // Raccourcis Matin / Après-midi / Soir : remplissent la première plage libre du jour ; un second appui l'efface.
  form.querySelectorAll('[data-cd]').forEach(day => {
    const bar = day.querySelector('[data-presets]'); bar.hidden = false;
    const slots = [...day.querySelectorAll('.cd-slot')].map(s => { const t = s.querySelectorAll('input[type=time]'); return { from: t[0], to: t[1] }; });
    const btns = [...bar.querySelectorAll('button')];
    const sync = () => btns.forEach(b => { const [f, t] = b.dataset.p.split('-'); b.classList.toggle('on', slots.some(s => s.from.value === f && s.to.value === t)); });
    btns.forEach(b => b.addEventListener('click', () => {
      const [f, t] = b.dataset.p.split('-');
      const same = slots.find(s => s.from.value === f && s.to.value === t);
      if (same) { same.from.value = ''; same.to.value = ''; }
      else { const free = slots.find(s => !s.from.value && !s.to.value); if (free) { free.from.value = f; free.to.value = t; } }
      sync();
    }));
    day.addEventListener('input', sync); sync();
  });
})();
