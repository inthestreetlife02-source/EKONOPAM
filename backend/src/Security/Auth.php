<?php
/*
 * FICHIER : src\Security\Auth.php
 * ROLE : authentifie les sessions Bearer et controle les autorisations par role.
 * FONCTION : valide l'en-tête Authorization, recherche le SHA-256 du jeton,
 *            verifie son expiration et l'etat actif de l'utilisateur.
 * CONTROLE : requireRole() complete user() en interdisant les routes reservées
 *            aux roles non autorises avec les réponses HTTP appropriées.
 */
declare(strict_types=1);

namespace App\Security;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

final class Auth
{
    /**
     * Vérifie le jeton Bearer, l'état du compte et la date d'expiration.
     */
    public static function user(Request $request): array
    {
        $header = $request->header('Authorization');
        if (!$header || !preg_match('/^Bearer\s+([A-Za-z0-9_-]+)$/i', $header, $match)) {
            Response::json(array('error' => 'Authentification requise.'), 401);
        }

        $pdo = Database::connection();
        $statement = $pdo->prepare(
            'SELECT u.id, u.full_name, u.email, u.role, u.status
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash AND s.expires_at > NOW()
             LIMIT 1'
        );
        $statement->execute(array('token_hash' => hash('sha256', $match[1])));
        $user = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$user || $user['status'] !== 'active') {
            Response::json(array('error' => 'Session invalide ou compte désactivé.'), 401);
        }

        return $user;
    }

    /**
     * Confirme que le rôle connecté fait partie des rôles autorisés à cette action.
     */
    public static function requireRole(Request $request, array $roles): array
    {
        $user = self::user($request);
        if (!in_array($user['role'], $roles, true)) {
            Response::json(array('error' => 'Accès interdit pour ce rôle.'), 403);
        }
        return $user;
    }
}

