<?php
/*
 * FICHIER : src\Services\Audit.php
 * ROLE : enregistre les actions administratives sensibles dans audit_logs.
 * FONCTION : journalise l'identifiant de l'acteur, l'action, le type et l'identifiant
 *            de l'entite concernees, les details JSON et l'adresse IP distante.
 * UTILISATION : les validations de statut, les changements de role et les actions
 *               sensibles peuvent etre tracees via Audit::record().
 */
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class Audit
{
    /**
     * Enregistre une action sensible pour permettre son suivi administratif.
     */
    public static function record(int $actorId, string $action, string $entity, ?int $entityId, array $details = array()): void
    {
        $statement = Database::connection()->prepare(
            'INSERT INTO audit_logs (actor_id, action, entity_type, entity_id, details, ip_address)
             VALUES (:actor_id, :action, :entity_type, :entity_id, :details, :ip_address)'
        );
        $statement->execute(array(
            'actor_id' => $actorId,
            'action' => $action,
            'entity_type' => $entity,
            'entity_id' => $entityId,
            'details' => json_encode($details, JSON_UNESCAPED_UNICODE),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
        ));
    }
}
