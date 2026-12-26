<?php
/*
 * FICHIER : src\Controllers\AuthController.php
 * ROLE : implemente les operations d'identite accessibles depuis l'API.
 * FONCTION : valide les inscriptions membres, hache les mots de passe, ouvre les
 *            sessions avec jeton aleatoire, fournit le profil courant et ferme
 *            les sessions existantes lorsque l'utilisateur se déconnecte.
 * SECURITE : les mots de passe ne sont jamais enregistrés en clair et les jetons
 *            stockes en base sont seulement sous forme de condensat SHA-256.
 */
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Security\Auth;
use App\Services\Audit;
use PDO;
use Throwable;

final class AuthController
{
    /**
     * Crée un nouveau compte membre et son compte financier à solde nul.
     */
    public function register(Request $request): void
    {
        $name = trim((string) $request->input('full_name', ''));
        $email = strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->input('password', '');

        if ($name === '' || strlen($name) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 190 || strlen($password) < 10 || strlen($password) > 72) {
            Response::json(array('error' => 'Nom, courriel valide et mot de passe de 10 à 72 octets requis.'), 422);
        }

        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                "INSERT INTO users (full_name, email, password_hash, role, status)
                 VALUES (:name, :email, :password_hash, 'member', 'active')"
            );
            $statement->execute(array(
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ));
            $userId = (int) $pdo->lastInsertId();

            $account = $pdo->prepare(
                "INSERT INTO accounts (user_id, account_number, currency, balance, status)
                 VALUES (:user_id, :account_number, 'XOF', 0.00, 'active')"
            );
            $account->execute(array(
                'user_id' => $userId,
                'account_number' => 'EK' . strtoupper(bin2hex(random_bytes(6))),
            ));
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $exception->getCode() === '23000') {
                Response::json(array('error' => 'Cette adresse courriel est déjà utilisée.'), 409);
            }
            throw $exception;
        }

        Response::json(array('message' => 'Compte membre créé. Vous pouvez vous connecter.'), 201);
    }

    /**
     * Vérifie les identifiants et renvoie un jeton Bearer aléatoire à conserver côté client.
     */
    public function login(Request $request): void
    {
        $email = strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->input('password', '');
        $pdo = Database::connection();
        $statement = $pdo->prepare('SELECT id, password_hash, role, status FROM users WHERE email = :email LIMIT 1');
        $statement->execute(array('email' => $email));
        $user = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash']) || $user['status'] !== 'active') {
            Response::json(array('error' => 'Identifiants invalides ou compte inactif.'), 401);
        }

        $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $hours = max(1, (int) (getenv('TOKEN_TTL_HOURS') ?: 12));
        $insert = $pdo->prepare(
            'INSERT INTO sessions (user_id, token_hash, expires_at)
             VALUES (:user_id, :token_hash, TIMESTAMPADD(HOUR, :hours, NOW()))'
        );
        $insert->bindValue(':user_id', (int) $user['id'], PDO::PARAM_INT);
        $insert->bindValue(':token_hash', hash('sha256', $token));
        $insert->bindValue(':hours', $hours, PDO::PARAM_INT);
        $insert->execute();

        Audit::record((int) $user['id'], 'auth.login', 'user', (int) $user['id']);
        Response::json(array('token_type' => 'Bearer', 'access_token' => $token, 'expires_in_hours' => $hours));
    }

    /** Retourne l'identité et le rôle du compte connecté. */
    public function me(Request $request): void
    {
        $user = Auth::user($request);
        Response::json(array('user' => $user));
    }

    /** Révoque la session associée au jeton présenté. */
    public function logout(Request $request): void
    {
        Auth::user($request);
        $header = (string) $request->header('Authorization');
        preg_match('/^Bearer\s+([A-Za-z0-9_-]+)$/i', $header, $match);
        $statement = Database::connection()->prepare('DELETE FROM sessions WHERE token_hash = :token_hash');
        $statement->execute(array('token_hash' => hash('sha256', $match[1])));
        Response::json(array('message' => 'Session fermée.'));
    }
}
