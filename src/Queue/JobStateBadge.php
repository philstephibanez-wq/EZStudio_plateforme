<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * Mapping UNIQUE des états de jobs (FIFO orchestrator + jobs lab) vers le badge UI.
 * Toute l'interface (page admin /jobs, catalogue lab, badges animés) passe par ici :
 * un seul endroit définit les états, les libellés et les classes CSS (charte graphique).
 *
 * États canoniques :
 *  - waiting   : en attente dans la FIFO (batch)
 *  - running   : en cours d'exécution (verrou FIFO : un seul à la fois)
 *  - done      : terminé OK / « fait » (persisté côté lab, bloque les étapes suivantes)
 *  - ko        : terminé en erreur (mail envoyé, la FIFO continue)
 *  - cancelled : annulé
 */
final class JobStateBadge
{
    /**
     * @return array{key:string,label:string,class:string,title:string}
     */
    public static function map(?string $status, bool $hasError = false): array
    {
        $s = strtolower(trim((string) $status));

        if ($hasError || in_array($s, ['failed', 'error', 'ko'], true)) {
            return ['key' => 'ko', 'label' => 'Terminé (KO)', 'class' => 'ezs-badge--state-ko', 'title' => 'Job terminé en erreur — notification mail envoyée, la file continue'];
        }
        return match ($s) {
            'waiting', 'queued', 'pending' => ['key' => 'waiting', 'label' => 'En attente', 'class' => 'ezs-badge--state-queued', 'title' => 'Job en attente dans la FIFO (batch)'],
            'progressing', 'running', 'active' => ['key' => 'running', 'label' => 'En cours', 'class' => 'ezs-badge--state-running', 'title' => 'Job en cours d\'exécution (un seul à la fois)'],
            'ended', 'done', 'completed', 'ok', 'success', 'finished' => ['key' => 'done', 'label' => 'Terminé (fait)', 'class' => 'ezs-badge--state-ok', 'title' => 'Job terminé avec succès — état « fait » persisté'],
            'cancelling', 'cancelled', 'canceled' => ['key' => 'cancelled', 'label' => 'Annulé', 'class' => 'ezs-badge--state-cancelled', 'title' => 'Job annulé'],
            default => ['key' => 'unknown', 'label' => 'Inconnu', 'class' => 'ezs-badge--state-unknown', 'title' => 'État inconnu'],
        };
    }

    /**
     * Mapping direct depuis une ligne job_queue / analysis_jobs (SQLite).
     *
     * @param array<string,mixed> $row
     */
    public static function mapRow(array $row): array
    {
        return self::map(
            (string) ($row['status'] ?? $row['state'] ?? ''),
            (bool) (int) ($row['has_error'] ?? 0)
        );
    }

    /** Rendu HTML du badge (échappé), prêt à l'emploi dans les templates. */
    public static function render(?string $status, bool $hasError = false): string
    {
        $m = self::map($status, $hasError);
        return '<span class="ezs-badge ' . htmlspecialchars($m['class'], ENT_QUOTES) . '" title="'
            . htmlspecialchars($m['title'], ENT_QUOTES) . '">'
            . htmlspecialchars($m['label'], ENT_QUOTES) . '</span>';
    }
}
