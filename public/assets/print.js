// Boutons « Imprimer » et enregistrement du service worker, sans script dans la page (politique de sécurité des scripts).
document.addEventListener('click', e => { if (e.target.closest('[data-print]')) window.print(); });
if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
