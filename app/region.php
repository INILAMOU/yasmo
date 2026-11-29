<?php
/* Région de l'institut : fuseau horaire de référence, indicatifs téléphoniques, format des montants.
   Tout est réglable dans Paramètres → Identité ; aucune valeur propre à un institut n'est écrite ici. */

const TZ_DEFAUT = 'Europe/Paris';   // seulement avant l'installation, tant qu'aucun fuseau n'est réglé

/* ---------- fuseau horaire de l'institut ---------- */
/** Fuseau de référence de l'institut : toutes les heures enregistrées (créneaux, séances, disponibilités) sont dans ce fuseau. */
function tz_ref(): string
{
    static $ok = [];
    try { $z = installed() ? (string) setting('fuseau_institut', '') : ''; } catch (Throwable $e) { $z = ''; }
    if ($z === '') return TZ_DEFAUT;
    if (!isset($ok[$z])) $ok[$z] = in_array($z, timezone_identifiers_list(), true);
    return $ok[$z] ? $z : TZ_DEFAUT;
}
function apply_timezone(): void { date_default_timezone_set(tz_ref()); }

/** Villes connues, en français : [nom, préposition « de » accordée]. Sinon : dernier segment du fuseau. */
const TZ_VILLES = [
    'Africa/Algiers' => ['Alger', "d'Alger"], 'Africa/Casablanca' => ['Casablanca', 'de Casablanca'], 'Africa/Tunis' => ['Tunis', 'de Tunis'],
    'Africa/Cairo' => ['Le Caire', 'du Caire'], 'Africa/Tripoli' => ['Tripoli', 'de Tripoli'], 'Africa/Nouakchott' => ['Nouakchott', 'de Nouakchott'],
    'Africa/Dakar' => ['Dakar', 'de Dakar'], 'Africa/Abidjan' => ['Abidjan', "d'Abidjan"], 'Africa/Bamako' => ['Bamako', 'de Bamako'],
    'Africa/Douala' => ['Douala', 'de Douala'], 'Africa/Kinshasa' => ['Kinshasa', 'de Kinshasa'], 'Africa/Luanda' => ['Luanda', 'de Luanda'],
    'Africa/Johannesburg' => ['Johannesburg', 'de Johannesburg'], 'Africa/Lagos' => ['Lagos', 'de Lagos'], 'Africa/Nairobi' => ['Nairobi', 'de Nairobi'],
    'Europe/Paris' => ['Paris', 'de Paris'], 'Europe/Brussels' => ['Bruxelles', 'de Bruxelles'], 'Europe/Zurich' => ['Zurich', 'de Zurich'],
    'Europe/Luxembourg' => ['Luxembourg', 'de Luxembourg'], 'Europe/Monaco' => ['Monaco', 'de Monaco'], 'Europe/London' => ['Londres', 'de Londres'],
    'Europe/Dublin' => ['Dublin', 'de Dublin'], 'Europe/Berlin' => ['Berlin', 'de Berlin'], 'Europe/Madrid' => ['Madrid', 'de Madrid'],
    'Europe/Rome' => ['Rome', 'de Rome'], 'Europe/Amsterdam' => ['Amsterdam', "d'Amsterdam"], 'Europe/Lisbon' => ['Lisbonne', 'de Lisbonne'],
    'Europe/Vienna' => ['Vienne', 'de Vienne'], 'Europe/Stockholm' => ['Stockholm', 'de Stockholm'], 'Europe/Oslo' => ['Oslo', "d'Oslo"],
    'Europe/Copenhagen' => ['Copenhague', 'de Copenhague'], 'Europe/Warsaw' => ['Varsovie', 'de Varsovie'], 'Europe/Athens' => ['Athènes', "d'Athènes"],
    'Europe/Istanbul' => ['Istanbul', "d'Istanbul"], 'Europe/Moscow' => ['Moscou', 'de Moscou'],
    'Asia/Riyadh' => ['Riyad', 'de Riyad'], 'Asia/Dubai' => ['Dubaï', 'de Dubaï'], 'Asia/Qatar' => ['Doha', 'de Doha'], 'Asia/Kuwait' => ['Koweït', 'de Koweït'],
    'Asia/Bahrain' => ['Bahreïn', 'de Bahreïn'], 'Asia/Muscat' => ['Mascate', 'de Mascate'], 'Asia/Amman' => ['Amman', "d'Amman"],
    'Asia/Beirut' => ['Beyrouth', 'de Beyrouth'], 'Asia/Baghdad' => ['Bagdad', 'de Bagdad'], 'Asia/Damascus' => ['Damas', 'de Damas'],
    'Asia/Jerusalem' => ['Jérusalem', 'de Jérusalem'], 'Asia/Karachi' => ['Karachi', 'de Karachi'], 'Asia/Kolkata' => ['Inde', "de l'Inde"],
    'Asia/Kuala_Lumpur' => ['Kuala Lumpur', 'de Kuala Lumpur'], 'Asia/Jakarta' => ['Jakarta', 'de Jakarta'], 'Asia/Singapore' => ['Singapour', 'de Singapour'],
    'America/Montreal' => ['Montréal', 'de Montréal'], 'America/Toronto' => ['Toronto', 'de Toronto'], 'America/New_York' => ['New York', 'de New York'],
    'America/Chicago' => ['Chicago', 'de Chicago'], 'America/Los_Angeles' => ['Los Angeles', 'de Los Angeles'], 'America/Vancouver' => ['Vancouver', 'de Vancouver'],
    'America/Sao_Paulo' => ['São Paulo', 'de São Paulo'], 'America/Martinique' => ['Martinique', 'de la Martinique'], 'America/Guadeloupe' => ['Guadeloupe', 'de la Guadeloupe'],
    'Indian/Reunion' => ['La Réunion', 'de La Réunion'], 'Indian/Mayotte' => ['Mayotte', 'de Mayotte'], 'Australia/Sydney' => ['Sydney', 'de Sydney'],
    'UTC' => ['UTC', 'UTC'],
];
/** « l'institut », « Paris »… : nom court de la ville du fuseau de l'institut (en-têtes de colonnes « Créneaux (Paris) »). */
function tz_city(?string $tz = null): string
{
    $tz ??= tz_ref();
    return TZ_VILLES[$tz][0] ?? str_replace('_', ' ', substr($tz, (int) strrpos($tz, '/') + 1));
}
/** « heure de Paris », « heure du Caire », « heure d'Amman »… */
function heure_ref(?string $tz = null): string
{
    $tz ??= tz_ref();
    if (isset(TZ_VILLES[$tz])) return $tz === 'UTC' ? 'heure UTC' : 'heure ' . TZ_VILLES[$tz][1];
    $c = tz_city($tz);
    return 'heure ' . (preg_match('/^[aeiouyhâéèêîôûAEIOUYHÉÈÊÎÔÛ]/u', $c) ? "d'" : 'de ') . $c;
}
/** Décalage en minutes entre l'heure locale d'un fuseau et l'heure de l'institut, à une date donnée. */
function offset_vs_institut(string $tz, ?string $date = null): int
{
    $d = new DateTimeImmutable(($date ?? today()) . ' 12:00', new DateTimeZone('UTC'));
    return intdiv((new DateTimeZone($tz))->getOffset($d) - (new DateTimeZone(tz_ref()))->getOffset($d), 60);
}
/** Ancien nom (installations d'avant la version standard). */
function offset_vs_ref(string $tz, ?string $date = null): int { return offset_vs_institut($tz, $date); }
/** Une saisie « exprimée en heure de l'institut » : wish_tz vaut « ref » (ou « alger » dans les anciennes données). */
function wish_is_ref($v): bool { return $v === 'ref' || $v === 'ref'; }

/* ---------- indicatifs : pays et fuseau ---------- */
/** Indicatif → [fuseau, pays]. Les indicatifs les plus longs sont testés en premier. */
const INDICATIFS = [
    '+213' => ['Africa/Algiers', 'Algérie'], '+212' => ['Africa/Casablanca', 'Maroc'], '+216' => ['Africa/Tunis', 'Tunisie'],
    '+218' => ['Africa/Tripoli', 'Libye'], '+222' => ['Africa/Nouakchott', 'Mauritanie'], '+20' => ['Africa/Cairo', 'Égypte'],
    '+221' => ['Africa/Dakar', 'Sénégal'], '+223' => ['Africa/Bamako', 'Mali'], '+225' => ['Africa/Abidjan', "Côte d'Ivoire"],
    '+226' => ['Africa/Ouagadougou', 'Burkina Faso'], '+227' => ['Africa/Niamey', 'Niger'], '+228' => ['Africa/Lome', 'Togo'],
    '+229' => ['Africa/Porto-Novo', 'Bénin'], '+224' => ['Africa/Conakry', 'Guinée'], '+237' => ['Africa/Douala', 'Cameroun'],
    '+241' => ['Africa/Libreville', 'Gabon'], '+242' => ['Africa/Brazzaville', 'Congo'], '+243' => ['Africa/Kinshasa', 'RD Congo'],
    '+244' => ['Africa/Luanda', 'Angola'], '+235' => ['Africa/Ndjamena', 'Tchad'], '+253' => ['Africa/Djibouti', 'Djibouti'],
    '+269' => ['Indian/Comoro', 'Comores'], '+261' => ['Indian/Antananarivo', 'Madagascar'], '+230' => ['Indian/Mauritius', 'Maurice'],
    '+262' => ['Indian/Reunion', 'La Réunion / Mayotte'], '+234' => ['Africa/Lagos', 'Nigeria'], '+254' => ['Africa/Nairobi', 'Kenya'],
    '+27' => ['Africa/Johannesburg', 'Afrique du Sud'], '+249' => ['Africa/Khartoum', 'Soudan'], '+252' => ['Africa/Mogadishu', 'Somalie'],
    '+33' => ['Europe/Paris', 'France'], '+32' => ['Europe/Brussels', 'Belgique'], '+41' => ['Europe/Zurich', 'Suisse'],
    '+352' => ['Europe/Luxembourg', 'Luxembourg'], '+377' => ['Europe/Monaco', 'Monaco'], '+44' => ['Europe/London', 'Royaume-Uni'],
    '+353' => ['Europe/Dublin', 'Irlande'], '+49' => ['Europe/Berlin', 'Allemagne'], '+34' => ['Europe/Madrid', 'Espagne'],
    '+39' => ['Europe/Rome', 'Italie'], '+31' => ['Europe/Amsterdam', 'Pays-Bas'], '+351' => ['Europe/Lisbon', 'Portugal'],
    '+43' => ['Europe/Vienna', 'Autriche'], '+46' => ['Europe/Stockholm', 'Suède'], '+47' => ['Europe/Oslo', 'Norvège'],
    '+45' => ['Europe/Copenhagen', 'Danemark'], '+48' => ['Europe/Warsaw', 'Pologne'], '+30' => ['Europe/Athens', 'Grèce'],
    '+90' => ['Europe/Istanbul', 'Turquie'], '+7' => ['Europe/Moscow', 'Russie'],
    '+966' => ['Asia/Riyadh', 'Arabie saoudite'], '+971' => ['Asia/Dubai', 'Émirats'], '+974' => ['Asia/Qatar', 'Qatar'],
    '+965' => ['Asia/Kuwait', 'Koweït'], '+973' => ['Asia/Bahrain', 'Bahreïn'], '+968' => ['Asia/Muscat', 'Oman'],
    '+962' => ['Asia/Amman', 'Jordanie'], '+961' => ['Asia/Beirut', 'Liban'], '+964' => ['Asia/Baghdad', 'Irak'],
    '+963' => ['Asia/Damascus', 'Syrie'], '+970' => ['Asia/Gaza', 'Palestine'], '+967' => ['Asia/Aden', 'Yémen'],
    '+92' => ['Asia/Karachi', 'Pakistan'], '+91' => ['Asia/Kolkata', 'Inde'], '+60' => ['Asia/Kuala_Lumpur', 'Malaisie'],
    '+62' => ['Asia/Jakarta', 'Indonésie'], '+65' => ['Asia/Singapore', 'Singapour'], '+1' => ['America/Toronto', 'Canada / États-Unis'],
    '+55' => ['America/Sao_Paulo', 'Brésil'], '+596' => ['America/Martinique', 'Martinique'], '+590' => ['America/Guadeloupe', 'Guadeloupe'],
    '+594' => ['America/Cayenne', 'Guyane'], '+61' => ['Australia/Sydney', 'Australie'],
];
/** Indicatifs triés du plus long au plus court (pour reconnaître +213 avant +2…). */
function indicatifs_tries(): array
{
    static $t = null;
    if ($t === null) { $t = INDICATIFS; uksort($t, fn($a, $b) => strlen($b) <=> strlen($a) ?: strcmp($a, $b)); }
    return $t;
}
function indicatif_of(string $tel): ?string
{
    foreach (indicatifs_tries() as $p => $_) if (str_starts_with($tel, $p)) return $p;
    return null;
}
/** Fuseau probable d'un numéro international ; sinon celui de l'institut. */
function tz_from_tel(string $tel): string
{
    $p = indicatif_of($tel);
    return $p ? INDICATIFS[$p][0] : tz_ref();
}
function pays_from_tz(string $tz): string
{
    foreach (INDICATIFS as [$z, $pays]) if ($z === $tz) return $pays;
    return ['America/Montreal' => 'Canada', 'America/New_York' => 'États-Unis', 'Indian/Mayotte' => 'Mayotte'][$tz] ?? '';
}
/** Indicatif appliqué aux numéros d'enseignants saisis sans indicatif (à défaut : celui des familles). */
function ind_enseignants(): string { return (string) (setting('indicatif_enseignants', '') ?: setting('indicatif_defaut', '')); }
function norm_tel(string $raw, ?string &$alerte = null, ?string $indicatif = null): string
{
    $t = preg_replace('/[^\d+]/', '', $raw);
    if ($t === '') return '';
    if (str_starts_with($t, '00')) $t = '+' . substr($t, 2);
    if (!str_starts_with($t, '+')) {
        $ind = $indicatif ?? (string) setting('indicatif_defaut', '');
        if (preg_match('/^0\d{9}$/', $t) && $ind !== '') {
            $t = $ind . substr($t, 1);
            $alerte = "Indicatif supposé ($ind)";
        } elseif (strlen($t) >= 10 && indicatif_of('+' . $t)) {
            $t = '+' . $t;
        } else {
            $alerte = 'Numéro sans indicatif';
        }
    }
    return $t;
}

/* ---------- montants ---------- */
/** Devise des élèves (forfaits, paiements, frais) : symbole ou code, tel que réglé. */
function devise_eleves(): string { return trim((string) setting('devise_eleves', '')); }
/** Formate un montant : séparateurs et position du symbole selon les réglages de l'institut. $short : sans « ,00 ». */
function money_fmt($n, string $sym, bool $short = false): string
{
    $n = (float) $n;
    $dec = setting('separateur_decimal', ',') === '.' ? '.' : ',';
    $grp = $dec === ',' ? ' ' : ',';
    $s = number_format($n, 2, $dec, $grp);
    if ($short) $s = rtrim(rtrim($s, '0'), $dec);
    if ($sym === '') return $s;
    if (setting('devise_position', 'apres') === 'avant') return $sym . (preg_match('/^[A-Za-z]/', $sym) ? ' ' : '') . $s;
    return $s . ' ' . $sym;
}
/** Montant élève : « 40,00 EUR », « $40.00 », « 4 000,00 DA »… selon les réglages. */
function money($n): string { return money_fmt($n, devise_eleves()); }
/** Montant élève sans décimales inutiles : « 40 EUR », « 3,5 EUR ». */
function money_short($n): string { return money_fmt($n, devise_eleves(), true); }
/** Données de format pour les scripts de la page (montants calculés dans le navigateur). */
function money_js(): string
{
    return json_encode(['sym' => devise_eleves(), 'pos' => setting('devise_position', 'apres') === 'avant' ? 'avant' : 'apres',
        'dec' => setting('separateur_decimal', ',') === '.' ? '.' : ','], JSON_UNESCAPED_UNICODE);
}
/** Nombre saisi (« 1 234,50 », « 40 EUR », « 40.5 ») → float. */
function num($v): float
{
    $s = preg_replace('/[^\d,.\-]/u', '', (string) $v);
    if (str_contains($s, ',') && str_contains($s, '.')) $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace('.', '', $s) : str_replace(',', '', $s);
    return (float) str_replace(',', '.', $s);
}
