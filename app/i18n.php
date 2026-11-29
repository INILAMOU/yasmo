<?php
/*
 * Traductions : le texte français du code est la clé. t('Enregistrer') rend le texte français tel quel,
 * ou sa traduction si la langue active en a une (lang/<code>.php : tableau « texte français » => « traduction »).
 * Squelette posé en phase 1 ; les écrans seront convertis au fil de la phase 3 (français / anglais).
 */
const LANGUES = ['fr' => 'Français', 'en' => 'English'];

function langue(): string
{
    $l = (string) setting('langue', 'fr');
    return isset(LANGUES[$l]) ? $l : 'fr';
}
function lang_table(string $l): array
{
    static $cache = [];
    if (!isset($cache[$l])) {
        $f = ROOT . '/lang/' . $l . '.php';
        $cache[$l] = is_file($f) ? (array) (require $f) : [];
    }
    return $cache[$l];
}
/** Texte dans la langue active. $vars : remplace {nom} par la valeur. Sans traduction : le texte français. */
function t(string $fr, array $vars = []): string
{
    $txt = lang_table(langue())[$fr] ?? $fr;
    foreach ($vars as $k => $v) $txt = str_replace('{' . $k . '}', (string) $v, $txt);
    return $txt;
}
