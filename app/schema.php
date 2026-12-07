<?php
/** Définition des tables : une seule source, traduite pour MariaDB/MySQL ou SQLite (tests). */
function schema(): array
{
    $code = ['code', 'str:16', 'unique'];
    return [
        'settings' => [['k', 'str:64', 'primary'], ['v', 'text']],
        'templates' => [['k', 'str:64', 'primary'], ['label', 'str:120'], ['body', 'text']],
        'admins' => [['id', 'pk'], ['role_id', 'int'], ['email', 'str:190', 'unique'], ['name', 'str:120'], ['password_hash', 'str:255'], ['active', 'bool1'],
            ['totp_secret', 'str:64'], ['totp_enabled', 'bool'], ['recovery_codes', 'text'], ['created_at', 'datetime']],
        'subjects' => [['id', 'pk'], ['name', 'str:80', 'unique'], ['price_ind', 'dec'], ['price_bin', 'dec'], ['price_col', 'dec'], ['sort', 'int']],
        'courses' => [['id', 'pk'], ['subject_id', 'int', 'ref:subjects'], ['name', 'str:120', 'unique'], ['sort', 'int']],
        'teachers' => [['id', 'pk'], $code, ['name', 'str:120'], ['phone', 'str:32'], ['status', 'str:20'], ['max_students', 'int'],
            ['levels', 'str:120'], ['audiences', 'str:120'], ['types', 'str:120'], ['genders', 'str:60'], ['country', 'str:60'],
            ['notes', 'text'], ['zoom_link', 'str:500'], ['meet_link', 'str:500'], ['room_pref', 'str:10'], ['access_hash', 'str:255'], ['title', 'str:20'], ['created_at', 'datetime'], ['email', 'str:190'], ['languages', 'str:120'], ['bio', 'text']],
        'teacher_courses' => [['teacher_id', 'int', 'ref:teachers'], ['course_id', 'int', 'ref:courses'], ['@primary', 'teacher_id,course_id']],
        'teacher_rates' => [['teacher_id', 'int', 'ref:teachers'], ['subject_id', 'int', 'ref:subjects'], ['type', 'str:20'], ['rate', 'dec'], ['@primary', 'teacher_id,subject_id,type']],
        'class_groups' => [['id', 'pk'], $code, ['teacher_id', 'int', 'ref:teachers'], ['course_id', 'int', 'ref:courses'], ['level', 'str:20'], ['type', 'str:20'],
            ['slots', 'text'], ['minutes', 'int'], ['zoom_link', 'str:500'], ['room_pref', 'str:10'], ['status', 'str:20'], ['created_at', 'datetime'], ['@index', 'teacher_id']],
        'availabilities' => [['id', 'pk'], ['teacher_id', 'int', 'ref:teachers'], ['weekday', 'int'], ['start_min', 'int'], ['end_min', 'int'], ['@index', 'teacher_id']],
        'families' => [['id', 'pk'], ['phone', 'str:32', 'unique'], ['parent_name', 'str:120'], ['email', 'str:190'], ['access_hash', 'str:255'], ['created_at', 'datetime'], ['phone2', 'str:32']],
        'students' => [['id', 'pk'], $code, ['family_id', 'int', 'ref:families'], ['name', 'str:120'], ['first_name', 'str:80'], ['last_name', 'str:80'], ['email', 'str:190'], ['age', 'int'], ['gender', 'str:20'],
            ['audience', 'str:20'], ['country', 'str:60'], ['tz', 'str:40'], ['fee_paid', 'bool'], ['status', 'str:20'], ['notes', 'text'], ['created_at', 'datetime']],
        'enrollments' => [['id', 'pk'], $code, ['student_id', 'int', 'ref:students'], ['course_id', 'int', 'ref:courses'], ['topics_label', 'str:255'], ['level', 'str:20'], ['type', 'str:20'],
            ['teacher_id', 'int', 'ref:teachers'], ['group_id', 'int'], ['created_on', 'date'], ['status', 'str:20'], ['pause_reason', 'str:255'], ['pause_until', 'date'], ['paused_on', 'date'], ['end_reason', 'str:60'], ['ended_on', 'date'], ['zoom_link', 'str:500'], ['room_pref', 'str:10'], ['renew_reminded_at', 'datetime'], ['@index', 'teacher_id'], ['@index', 'student_id'], ['@index', 'group_id']],
        'packages' => [['id', 'pk'], $code, ['enrollment_id', 'int', 'ref:enrollments'], ['hours', 'dec'], ['minutes', 'int'], ['start_date', 'date'],
            ['discount', 'dec'], ['price', 'dec'], ['price_note', 'str:255'], ['status', 'str:20'], ['created_at', 'datetime'], ['carry_in_min', 'int'], ['carry_out_min', 'int'], ['kind', 'str:20'], ['@index', 'enrollment_id']],
        'schedules' => [['id', 'pk'], $code, ['package_id', 'int', 'ref:packages'], ['enrollment_id', 'int', 'ref:enrollments'], ['teacher_id', 'int', 'ref:teachers'],
            ['slots', 'text'], ['minutes', 'int'], ['@index', 'enrollment_id']],
        'sessions' => [['id', 'pk'], ['code', 'str:16', 'unique'], ['schedule_id', 'int', 'ref:schedules'], ['package_id', 'int', 'ref:packages'],
            ['enrollment_id', 'int', 'ref:enrollments'], ['student_id', 'int', 'ref:students'], ['teacher_id', 'int', 'ref:teachers'], ['subject_id', 'int', 'ref:subjects'],
            ['date', 'date'], ['start_min', 'int'], ['minutes', 'int'], ['status', 'str:40'], ['rescheduled_from', 'int'], ['reason', 'str:255'],
            ['marked_at', 'datetime'], ['marked_by', 'str:20'], ['actual_min', 'int'], ['makeup_min', 'int'], ['makeup_note', 'str:250'], ['absence_id', 'int'], ['report_content', 'text'], ['report_progress', 'str:20'], ['report_comment', 'text'], ['report_homework', 'text'],
            ['@index', 'date'], ['@index', 'teacher_id'], ['@index', 'package_id']],
        'requests' => [['id', 'pk'], $code, ['kind', 'str:20'], ['source', 'str:120'], ['source_key', 'str:190', 'unique'], ['received_at', 'datetime'],
            ['status', 'str:30'], ['name', 'str:120'], ['first_name', 'str:80'], ['last_name', 'str:80'], ['phone', 'str:32'], ['email', 'str:190'], ['parent_name', 'str:120'], ['audience', 'str:20'],
            ['gender', 'str:20'], ['age', 'int'], ['level', 'str:20'], ['course_id', 'int'], ['course_label', 'str:190'], ['type', 'str:20'],
            ['sessions_week', 'int'], ['minutes', 'int'], ['days', 'str:40'], ['wish_min', 'int'], ['wish_ranges', 'text'], ['topics', 'str:255'], ['offset_min', 'int'], ['wish_text', 'text'],
            ['alert', 'text'], ['options', 'text'], ['choice', 'int'], ['hours', 'dec'], ['discount', 'dec'], ['amount', 'dec'], ['method', 'str:30'],
            ['start_date', 'date'], ['proof_path', 'str:255'], ['proof_mime', 'str:60'], ['enrollment_id', 'int'], ['student_id', 'int'],
            ['family_id', 'int'], ['access_enc', 'text'], ['access_at', 'datetime'], ['result', 'text'], ['raw', 'text'], ['history', 'text'], ['trial', 'bool'], ['held_until', 'datetime'], ['bundle', 'str:40'], ['choice_ok', 'int'], ['last_msg', 'str:30'], ['last_msg_info', 'str:120'], ['last_msg_at', 'datetime'], ['msg_waiting', 'bool'], ['pay_token', 'str:40'], ['group_new', 'int'], ['@index', 'status']],
        'trials' => [['id', 'pk'], $code, ['request_id', 'int'], ['student_id', 'int'], ['name', 'str:120'], ['phone', 'str:32'], ['offset_min', 'int'], ['teacher_id', 'int', 'ref:teachers'],
            ['course_id', 'int'], ['course_label', 'str:190'], ['date', 'date'], ['start_min', 'int'], ['minutes', 'int'], ['status', 'str:20'], ['notes', 'text'],
            ['marked_at', 'datetime'], ['created_at', 'datetime'], ['paid', 'bool'], ['joint_of', 'int'], ['marked_by', 'str:20'], ['rescheduled_at', 'datetime'], ['reschedule_reason', 'str:250'], ['@index', 'date'], ['@index', 'teacher_id'], ['@index', 'request_id']],
        'absences' => [['id', 'pk'], ['kind', 'str:20'], ['teacher_id', 'int'], ['enrollment_id', 'int'], ['start_date', 'date'], ['end_date', 'date'], ['reason', 'str:255'],
            ['declared_by', 'str:20'], ['declared_at', 'datetime'], ['created_at', 'datetime'], ['@index', 'teacher_id'], ['@index', 'enrollment_id']],
        'supports' => [['id', 'pk'], ['scope', 'str:20'], ['course_id', 'int'], ['enrollment_id', 'int'], ['group_id', 'int'], ['title', 'str:255'], ['note', 'str:500'], ['url', 'str:500'],
            ['file_path', 'str:255'], ['mime', 'str:100'], ['size', 'int'], ['author_role', 'str:20'], ['author_id', 'int'], ['created_at', 'datetime'], ['status', 'str:20'], ['review_note', 'str:255'], ['reviewed_at', 'datetime'], ['@index', 'course_id'], ['@index', 'enrollment_id']],
        'absence_requests' => [['id', 'pk'], $code, ['who', 'str:20'], ['teacher_id', 'int'], ['enrollment_id', 'int'], ['family_id', 'int'], ['start_date', 'date'], ['end_date', 'date'],
            ['reason', 'str:500'], ['proof_path', 'str:255'], ['proof_mime', 'str:100'], ['status', 'str:20'], ['decision_note', 'str:500'], ['decided_at', 'datetime'], ['absence_id', 'int'],
            ['created_at', 'datetime'], ['@index', 'status'], ['@index', 'teacher_id']],
        'homework' => [['id', 'pk'], $code, ['teacher_id', 'int'], ['enrollment_id', 'int'], ['group_id', 'int'], ['course_id', 'int'], ['title', 'str:255'], ['instructions', 'text'],
            ['due_date', 'date'], ['url', 'str:500'], ['file_path', 'str:255'], ['mime', 'str:100'], ['created_at', 'datetime'], ['@index', 'teacher_id'], ['@index', 'enrollment_id']],
        'homework_submissions' => [['id', 'pk'], ['homework_id', 'int'], ['student_id', 'int'], ['enrollment_id', 'int'], ['status', 'str:20'], ['note', 'text'], ['file_path', 'str:255'],
            ['mime', 'str:100'], ['size', 'int'], ['submitted_at', 'datetime'], ['comment', 'text'], ['commented_at', 'datetime'], ['@index', 'homework_id'], ['@index', 'student_id']],
        'teacher_profile_requests' => [['id', 'pk'], ['teacher_id', 'int', 'ref:teachers'], ['payload', 'text'], ['status', 'str:20'], ['created_at', 'datetime'], ['decided_at', 'datetime'], ['reason', 'str:250'], ['@index', 'teacher_id']],
        'slot_requests' => [['id', 'pk'], ['enrollment_id', 'int', 'ref:enrollments'], ['teacher_id', 'int', 'ref:teachers'], ['slots', 'text'], ['minutes', 'int'], ['from_date', 'date'], ['reason', 'text'], ['status', 'str:20'], ['admin_reason', 'text'], ['created_at', 'datetime'], ['decided_at', 'datetime'], ['who', 'str:20'], ['kind', 'str:20'], ['family_id', 'int'], ['wish_ranges', 'str:255'], ['days', 'str:40'], ['reason_cat', 'str:40'], ['keep_slots', 'bool'], ['new_teacher_id', 'int'], ['@index', 'status']],
        'tickets' => [['id', 'pk'], $code, ['who', 'str:20'], ['user_id', 'int'], ['category', 'str:20'], ['subject', 'str:150'], ['status', 'str:40'], ['priority', 'str:10'], ['session_id', 'int'], ['device', 'str:255'], ['assigned_admin', 'int'], ['last_actor', 'str:12'], ['created_at', 'datetime'], ['updated_at', 'datetime'], ['first_reply_at', 'datetime'], ['resolved_at', 'datetime'], ['closed_at', 'datetime'], ['@index', 'status']],
        'ticket_messages' => [['id', 'pk'], ['ticket_id', 'int', 'ref:tickets'], ['author', 'str:20'], ['author_id', 'int'], ['body', 'text'], ['internal', 'bool'], ['file_path', 'str:255'], ['file_mime', 'str:60'], ['created_at', 'datetime'], ['@index', 'ticket_id']],
        'admin_roles' => [['id', 'pk'], ['name', 'str:60'], ['perms', 'text'], ['contacts', 'bool'], ['is_director', 'bool'], ['created_at', 'datetime']],
        'admin_devices' => [['id', 'pk'], ['admin_id', 'int', 'ref:admins'], ['token_hash', 'str:64', 'unique'], ['label', 'str:190'], ['ip', 'str:64'], ['created_at', 'datetime'], ['last_used_at', 'datetime'], ['expires_at', 'datetime'], ['revoked_at', 'datetime'], ['@index', 'admin_id']],
        'teacher_offers' => [['id', 'pk'], ['request_id', 'int', 'ref:requests'], ['teacher_id', 'int', 'ref:teachers'], ['windows', 'text'], ['status', 'str:20'], ['created_at', 'datetime'], ['answered_at', 'datetime'], ['@index', 'teacher_id']],
        'teacher_applications' => [['id', 'pk'], $code, ['name', 'str:120'], ['phone', 'str:32'], ['email', 'str:190'], ['country', 'str:60'], ['gender', 'str:20'], ['courses', 'text'], ['levels', 'str:120'], ['audiences', 'str:120'], ['types', 'str:120'],
            ['dispo', 'text'], ['languages', 'str:120'], ['bio', 'text'], ['file_path', 'str:190'], ['file_mime', 'str:60'], ['status', 'str:20'], ['received_at', 'datetime'], ['decided_at', 'datetime'], ['reason', 'str:250'], ['teacher_id', 'int'], ['admin_notes', 'text'], ['@index', 'status']],
        'session_report_history' => [['id', 'pk'], ['session_id', 'int'], ['saved_at', 'datetime'], ['saved_by', 'str:20'], ['report_content', 'text'], ['report_progress', 'str:20'], ['report_comment', 'text'], ['report_homework', 'text'], ['actual_min', 'int'], ['@index', 'session_id']],
        'push_subs' => [['id', 'pk'], ['role', 'str:20'], ['user_id', 'int'], ['endpoint', 'text'], ['endpoint_hash', 'str:64', 'unique'], ['ua', 'str:200'], ['created_at', 'datetime'], ['last_ok', 'datetime'], ['@index', 'user_id']],
        'push_queue' => [['id', 'pk'], ['sub_id', 'int'], ['tag', 'str:60'], ['title', 'str:120'], ['body', 'str:300'], ['url', 'str:255'], ['created_at', 'datetime'], ['delivered_at', 'datetime'], ['@index', 'sub_id']],
        'payments' => [['id', 'pk'], $code, ['student_id', 'int', 'ref:students'], ['package_id', 'int'], ['paid_on', 'date'], ['amount', 'dec'],
            ['method', 'str:30'], ['kind', 'str:40'], ['proof_path', 'str:255'], ['proof_mime', 'str:60'], ['note', 'str:255'], ['created_at', 'datetime'], ['no_proof_reason', 'str:255'], ['@index', 'package_id']],
        'payroll_runs' => [['id', 'pk'], ['month', 'str:7'], ['teacher_id', 'int', 'ref:teachers'], ['hours', 'dec'], ['amount', 'dec'], ['details', 'text'], ['closed_at', 'datetime']],
        'audit_log' => [['id', 'pk'], ['at', 'datetime'], ['actor', 'str:120'], ['action', 'str:80'], ['detail', 'text']],
        'login_attempts' => [['id', 'pk'], ['ip', 'str:64'], ['account', 'str:190'], ['kind', 'str:20'], ['at', 'datetime'], ['@index', 'ip'], ['@index', 'account']],
    ];
}

function schema_sql(string $driver): array
{
    $out = [];
    foreach (schema() as $table => $cols) {
        $defs = [];
        $extra = [];
        foreach ($cols as $c) {
            [$name, $type] = $c;
            $opt = $c[2] ?? '';
            if ($name === '@primary') { $defs[] = "PRIMARY KEY ($type)"; continue; }
            if ($name === '@index') { $extra[] = "CREATE INDEX idx_{$table}_" . str_replace(',', '_', $type) . " ON $table ($type)"; continue; }
            if ($type === 'pk') {
                $defs[] = $driver === 'sqlite' ? "$name INTEGER PRIMARY KEY AUTOINCREMENT" : "$name INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY";
                continue;
            }
            $sqlType = match (true) {
                str_starts_with($type, 'str:') => 'VARCHAR(' . substr($type, 4) . ')',
                $type === 'text' => $driver === 'sqlite' ? 'TEXT' : 'MEDIUMTEXT',
                $type === 'int' => $driver === 'sqlite' ? 'INTEGER' : 'INT',
                $type === 'dec' => 'DECIMAL(10,2)',
                $type === 'date' => $driver === 'sqlite' ? 'TEXT' : 'DATE',
                $type === 'datetime' => $driver === 'sqlite' ? 'TEXT' : 'DATETIME',
                $type === 'bool', $type === 'bool1' => $driver === 'sqlite' ? 'INTEGER' : 'TINYINT(1)',
            };
            $line = "$name $sqlType" . ($type === 'bool' ? ' NOT NULL DEFAULT 0' : ($type === 'bool1' ? ' NOT NULL DEFAULT 1' : ' NULL'));
            if ($opt === 'primary') $line = "$name $sqlType NOT NULL PRIMARY KEY";
            if ($opt === 'unique') $line .= ' UNIQUE';
            $defs[] = $line;
        }
        $sql = "CREATE TABLE IF NOT EXISTS $table (\n  " . implode(",\n  ", $defs) . "\n)";
        if ($driver !== 'sqlite') $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $out[] = $sql;
        foreach ($extra as $x) $out[] = $driver === 'sqlite' ? str_replace('CREATE INDEX', 'CREATE INDEX IF NOT EXISTS', $x) : $x;
    }
    return $out;
}

/** Valeurs de départ d'un nouvel institut : neutres, sans aucune donnée propre à un institut. L'assistant de configuration les règle ensuite. */
function seed_defaults(): void
{
    $settings = [
        'nom_institut' => '', 'frais_inscription' => '0', 'seuil_renouvellement' => '2',
        'semaines_forfait' => '4', 'indicatif_defaut' => '', 'indicatif_enseignants' => '', 'modalites_paiement' => '', 'lien_cours' => '',
        'date_demarrage' => today(), 'max_binome' => '2', 'max_collectif' => '6', 'schema_version' => '1', 'relance_jours' => '3',
        'coordonnees_paiement' => '',
        'essai_actif' => '1', 'essai_formulaire' => '1', 'duree_essai' => '30', 'prix_essai' => '0', 'remu_essai' => '', 'rapports_famille' => '0',
        'delai_conge_eleve' => '48', 'seuil_absence_longue' => '14', 'prix_essai_supp' => '', 'age_max_garcons' => '', 'duree_reservation' => '3',
        'notifications' => '1', 'rappel_minutes' => '15', 'garde_creneau_fin' => '14',
        // région et identité visuelle
        'fuseau_institut' => TZ_DEFAUT, 'devise_eleves' => '€', 'devise_salaires' => '€', 'devise_position' => 'apres', 'separateur_decimal' => ',',
        'logo' => '', 'logo_carre' => '', 'couleurs_avancees' => '',
        // listes, vocabulaire et messages
        'pack_messages' => 'neutre', 'terme_enseignant' => 'enseignant', 'plages_horaires' => json_encode(PLAGES_DEFAUT, JSON_UNESCAPED_UNICODE),
        'moyens_paiement' => json_encode(MODES_DEFAUT, JSON_UNESCAPED_UNICODE), 'niveaux' => json_encode(NIVEAUX_DEFAUT, JSON_UNESCAPED_UNICODE),
        'publics' => json_encode(PUBLICS_DEFAUT, JSON_UNESCAPED_UNICODE), 'types_libelles' => '', 'journee_debut' => '360', 'journee_fin' => '1320',
        'heure_souhaitee_defaut' => '1080', 'cookie_session' => 'yasmo',
        // assistant de configuration : une nouvelle installation commence à l'étape 1
        'config_etape' => '1',
    ] + BRAND_DEFAUT;
    foreach ($settings as $k => $v) if (setting($k) === null) set_setting($k, $v);

    $pack = MESSAGE_PACKS[(string) setting('pack_messages', 'neutre')] ?? MESSAGE_PACKS['neutre'];
    foreach ($pack['messages'] as $k => [$label, $body]) if (!val('SELECT COUNT(*) FROM templates WHERE k = ?', [$k])) insert('templates', ['k' => $k, 'label' => $label, 'body' => $body]);
    try { if (function_exists('seed_roles')) seed_roles(); } catch (Throwable $e) { }
}

/** Version du schéma Yesmou. Une nouvelle installation crée directement toutes les tables ; chaque évolution future ajoutera ici une étape numérotée. */
const SCHEMA_VERSION = 1;

/** Met à jour la base d'un institut (ne fait rien si elle est déjà à jour). */
function migrate(): void
{
    $v = (int) setting('schema_version', '1');
    if ($v >= SCHEMA_VERSION) return;
    set_setting('schema_version', (string) SCHEMA_VERSION);
}

function add_column_if_missing(string $table, string $col, string $def): void
{
    $sqlite = (config('db')['driver'] ?? 'mysql') === 'sqlite';
    $has = $sqlite ? array_filter(rows("PRAGMA table_info($table)"), fn($c) => $c['name'] === $col) : rows("SHOW COLUMNS FROM $table LIKE '$col'");
    if (!$has) db()->exec("ALTER TABLE $table ADD COLUMN $col $def");
}
