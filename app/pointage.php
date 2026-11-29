<?php
/** Libellés et horodatage liés au pointage des séances. */
function marked_by_label(?string $by): string
{
    return match ($by) {
        'enseignante' => "par l'enseignante", 'administration' => "par l'administration", 'famille' => 'par la famille',
        'automatique' => 'automatiquement', default => 'auteur non enregistré',
    };
}
function session_start_ts(array $s): int { return strtotime(sprintf('%s %02d:%02d:00', $s['date'], intdiv((int) $s['start_min'], 60), (int) $s['start_min'] % 60)); }
