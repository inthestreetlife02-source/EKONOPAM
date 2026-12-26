<?php
/*
 * FICHIER : src/Core/Response.php
 * ROLE : produit les reponses HTTP JSON uniformes de l'application.
 * FONCTION : fixe le code HTTP, les en-tetes de securite et de cache, encode les
 *            donnees en UTF-8 puis termine immediatement l'execution de la requete.
 * UTILISATION : tous les controleurs utilisent Response::json() pour centraliser
 *               le format des succes, erreurs de validation et erreurs d'autorisation.
 */
declare(strict_types=1);

namespace App\Core;

final class Response
{
    /**
     * Sérialise une réponse JSON et termine immédiatement la requête.
     */
    public static function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
