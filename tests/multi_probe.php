<?php
/* Sonde des tests « plusieurs instituts » : s'exécute DANS un institut (YESMOU_INSTITUT=nom php tests/multi_probe.php commande). */
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
$cmd = $argv[1] ?? '';
switch ($cmd) {
    case 'ajouter-famille':   // données propres à cet institut
        insert('families', ['phone' => $argv[2], 'parent_name' => $argv[3], 'created_at' => now_utc()]);
        echo "ok\n"; break;
    case 'noms-familles':
        echo implode('|', array_column(rows('SELECT parent_name FROM families ORDER BY id'), 'parent_name')) . "\n"; break;
    case 'nom':
        echo institut() . "\n"; break;
    case 'cle':               // empreinte de la clé de l'institut (jamais la clé elle-même)
        echo substr(hash('sha256', (string) config('app_key')), 0, 16) . "\n"; break;
    case 'dossier':
        echo STORAGE . "\n"; break;
    case 'autre-institut':    // garde-fou : ouvrir un second institut dans la même exécution doit échouer
        try { tenant_boot(tenant_row($argv[2])); echo "OUVERT\n"; } catch (LogicException $e) { echo "REFUSE\n"; }
        break;
    case 'sans-institut':     // en mode plusieurs instituts, db() sans institut doit échouer
        echo "non\n"; break;
    case 'version-schema':
        echo setting('schema_version', '?') . "\n"; break;
    case 'regler-version':
        set_setting('schema_version', $argv[2]); echo "ok\n"; break;
    case 'justificatif':      // crée un fichier dans le dossier de l'institut
        @mkdir(STORAGE . '/justificatifs/2026-12', 0750, true);
        file_put_contents(STORAGE . '/justificatifs/2026-12/preuve-' . tenant()['slug'] . '.txt', 'secret ' . tenant()['slug']);
        echo "ok\n"; break;
    case 'liste-justificatifs':
        echo implode('|', array_map('basename', glob(STORAGE . '/justificatifs/*/*') ?: [])) . "\n"; break;
    case 'sauvegardes':
        echo count(glob(STORAGE . '/backups/yasmo-*.sql.gz') ?: []) . "\n"; break;
    case 'supprimer-familles':
        q('DELETE FROM families'); echo "ok\n"; break;
    case 'ecrire-fichier':    // nom, contenu : dans les justificatifs de cet institut
        @mkdir(STORAGE . '/justificatifs/2026-12', 0750, true);
        file_put_contents(STORAGE . '/justificatifs/2026-12/' . $argv[2], $argv[3]); echo "ok\n"; break;
    case 'lire-fichier':
        $p = STORAGE . '/justificatifs/2026-12/' . $argv[2]; echo is_file($p) ? file_get_contents($p) : 'ABSENT'; echo "\n"; break;
    case 'supprimer-fichier':
        @unlink(STORAGE . '/justificatifs/2026-12/' . $argv[2]); echo "ok\n"; break;
    default:
        fwrite(STDERR, "commande inconnue\n"); exit(2);
}
