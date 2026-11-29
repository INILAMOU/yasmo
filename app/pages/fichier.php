<?php
/* Affiche un justificatif à une personne autorisée (administration, ou la famille concernée). */
$u = require_role('admin', 'famille', 'enseignant');
// un seul fichier par demande : plusieurs paramètres à la fois permettraient de contourner le contrôle du poste
if (count(array_filter(['ar', 'r', 'cand', 'pay', 'tk', 'sup', 'hv', 'dev', 'rendu'], fn($k) => get($k) !== null && get($k) !== '')) > 1) { http_response_code(400); exit('Demande invalide.'); }
// administration : le justificatif suit les droits du poste (demande, paiement, candidature, absence)
if ($u['role'] === 'admin' && !is_director()) {
    $need = get('r') ? 'demandes' : (get('pay') ? 'finances' : (get('cand') ? 'enseignantes' : (get('ar') ? 'absences' : null)));
    if ($need && !can($need) && !($need === 'finances' && can('demandes'))) { http_response_code(403); exit('Accès non autorisé pour votre poste.'); }
}
$path = $mime = null;
if ($sid = (int) get('sup')) {
    // Support de cours : administration, enseignante concernée, ou famille de l'élève (jamais la bibliothèque des formations pour les familles).
    $sp = row('SELECT * FROM supports WHERE id = ?', [$sid]);
    if (!$sp || !$sp['file_path'] || !support_visible($sp, $u)) { http_response_code(404); exit('Fichier introuvable.'); }
    $full = realpath(STORAGE . '/supports/' . $sp['file_path']); $base = realpath(STORAGE . '/supports');
    if (!$full || !$base || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) { http_response_code(404); exit('Fichier introuvable.'); }
    $ext = pathinfo($full, PATHINFO_EXTENSION);
    $inline = in_array($ext, ['pdf', 'jpg', 'png', 'webp', 'mp3', 'm4a', 'ogg', 'wav'], true);
    $fname = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $sp['title'])) ?: 'support';
    header('Content-Type: ' . ($sp['mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($full));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $fname . '.' . $ext . '"');
    header('Cache-Control: private, max-age=600');
    readfile($full);
    exit;
}
// Devoirs : la consigne (dev) et le travail rendu (rendu) — enseignante concernée, famille de l'élève, administration.
foreach (['dev', 'rendu'] as $hk) if ($hid = (int) get($hk)) {
    $hf = homework_file_for($hk, $hid, $u);
    $full = $hf ? realpath(STORAGE . '/devoirs/' . $hf[0]) : false; $base = realpath(STORAGE . '/devoirs');
    if (!$full || !$base || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) { http_response_code(404); exit('Fichier introuvable.'); }
    $ext = pathinfo($full, PATHINFO_EXTENSION);
    $fname = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $hf[2])) ?: 'devoir';
    header('Content-Type: ' . ($hf[1] ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($full));
    header('Content-Disposition: ' . (in_array($ext, ['pdf', 'jpg', 'png', 'webp', 'mp3', 'm4a', 'ogg', 'wav', 'webm', 'aac', 'mp4'], true) ? 'inline' : 'attachment') . '; filename="' . $fname . '.' . $ext . '"');
    header('Cache-Control: private, max-age=600');
    readfile($full);
    exit;
}
// Justificatif d'une demande d'absence : administration, ou l'enseignante / la famille qui l'a envoyé.
if ($aid = (int) get('ar')) {
    $ar = row('SELECT * FROM absence_requests WHERE id = ?', [$aid]);
    if ($ar && ($u['role'] === 'admin' || ($u['role'] === 'enseignant' && (int) $ar['teacher_id'] === (int) $u['id']) || ($u['role'] === 'famille' && (int) $ar['family_id'] === (int) $u['id']))) [$path, $mime] = [$ar['proof_path'], $ar['proof_mime']];
} elseif ($u['role'] === 'enseignant') { http_response_code(404); exit('Fichier introuvable.'); }
if ($path) {
    // justificatif d'absence déjà trouvé
} elseif ($rid = (int) get('r')) {
    $r = row('SELECT proof_path, proof_mime, family_id, phone FROM requests WHERE id = ?', [$rid]);
    if ($r && ($u['role'] === 'admin' || (int) $r['family_id'] === $u['id'])) [$path, $mime] = [$r['proof_path'], $r['proof_mime']];
} elseif (($cid = (int) get('cand')) && $u['role'] === 'admin') {
    $r = row('SELECT file_path, file_mime FROM teacher_applications WHERE id = ?', [$cid]);
    if ($r) [$path, $mime] = [$r['file_path'], $r['file_mime']];
} elseif ($tk = (int) get('tk')) {   // pièce jointe d'un ticket
    if ($tf = ticket_file_for($tk, $u)) [$path, $mime] = $tf;
} elseif ($pid = (int) get('pay')) {
    $r = row('SELECT pa.proof_path, pa.proof_mime, s.family_id FROM payments pa JOIN students s ON s.id = pa.student_id WHERE pa.id = ?', [$pid]);
    if ($r && ($u['role'] === 'admin' || (int) $r['family_id'] === $u['id'])) [$path, $mime] = [$r['proof_path'], $r['proof_mime']];
}
$full = $path ? realpath(STORAGE . '/justificatifs/' . $path) : false;
$base = realpath(STORAGE . '/justificatifs');
if (!$full || !$base || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) { http_response_code(404); exit('Fichier introuvable.'); }
header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
header('Content-Length: ' . filesize($full));
header('Content-Disposition: inline; filename="justificatif.' . pathinfo($full, PATHINFO_EXTENSION) . '"');
header('Cache-Control: private, max-age=600');
readfile($full);
