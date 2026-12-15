<?php
// Ouvre le bloc PHP permettant d'exécuter les instructions du fichier.

/*
 * FICHIER : src\Controllers\AdminController.php
 * ROLE : contient les opérations d'administration des utilisateurs et du système.
 * FONCTION : liste les comptes, change les états et les rôles, met à jour les
 *            paramètres, consulte l'audit et fournit des statistiques financières.
 * SECURITE : super_admin dispose des accès globaux; user_admin est limité aux membres.
 *            finance_admin peut consulter les statistiques financières.
 */

declare(strict_types=1);
// Active le contrôle strict des types lors des appels entre fonctions.

namespace App\Controllers;
// Place cette classe dans le namespace logique App\Controllers.

use App\Core\Database;
// Importe la classe qui fournit la connexion PDO partagée.
use App\Core\Request;
// Importe la représentation normalisée de la requête HTTP.
use App\Core\Response;
// Importe l'utilitaire qui envoie les réponses JSON.
use App\Security\Auth;
// Importe l'utilitaire qui vérifie l'authentification et les rôles.
use App\Services\Audit;
// Importe l'utilitaire qui écrit les actions administratives dans l'audit.
use PDO;
// Importe la classe PDO afin d'utiliser ses constantes de récupération.

final class AdminController
// Déclare une classe finale : elle ne peut pas avoir de classe enfant.
{
    // Ouvre le corps de la classe.

    private const ADMIN_ROLES = array('super_admin');
    // Définit la liste des rôles autorisés pour les opérations réservées aux super-administrateurs.

    /**
     * Liste les comptes utilisateurs sans retourner les mots de passe ni les jetons.
     */
    public function users(Request $request): void
    // Déclare une méthode publique recevant une requête et ne retournant aucune valeur PHP.
    {
        // Ouvre le corps de la méthode users.

        $actor = Auth::requireRole($request, array('super_admin', 'user_admin'));
        // Exige un utilisateur authentifié ayant le rôle super_admin ou user_admin.

        $sql = 'SELECT id, full_name, email, role, status, created_at FROM users';
        // Crée la requête de base permettant de sélectionner les colonnes visibles des utilisateurs.

        if ($actor['role'] === 'user_admin') {
            // Vérifie si l'administrateur connecté possède le rôle user_admin.
            $sql .= " WHERE role = 'member'";
            // Restreint la liste aux utilisateurs ayant le rôle membre.
        }
        // Ferme la condition user_admin.

        $rows = Database::connection()->query($sql . ' ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
        // Exécute la requête, trie les utilisateurs du plus récent au plus ancien,
        // limite le résultat à 200 lignes et transforme chaque ligne en tableau associatif.

        Response::json(array('users' => $rows));
        // Sérialise la liste des utilisateurs dans une réponse JSON sous la clé users.
    }
    // Ferme la méthode users.

    /**
     * Active ou suspend un compte, sans permettre de désactiver le super-administrateur courant.
     */
    public function changeUserStatus(Request $request, array $params): void
    // Déclare une méthode publique recevant la requête et les paramètres extraits de l'URL.
    {
        // Ouvre le corps de la méthode changeUserStatus.

        $actor = Auth::requireRole($request, array('super_admin', 'user_admin'));
        // Exige un acteur ayant le rôle super_admin ou user_admin.

        $userId = filter_var($params['id'], FILTER_VALIDATE_INT);
        // Convertit et valide l'identifiant cible provenant de la route.

        $status = (string) $request->input('status', '');
        // Lit l'état demandé dans le corps de la requête et le convertit en chaîne.

        if (!$userId || !in_array($status, array('active', 'suspended'), true)) {
            // Vérifie que l'identifiant est valide et que l'état appartient aux deux valeurs autorisées.
            Response::json(array('error' => 'Identifiant ou état utilisateur invalide.'), 422);
            // Termine la requête avec une erreur HTTP 422 si les données sont invalides.
        }
        // Ferme la condition de validation initiale.

        if ((int) $actor['id'] === (int) $userId && $status !== 'active') {
            // Vérifie si un administrateur tente de suspendre son propre compte.
            Response::json(array('error' => 'Vous ne pouvez pas suspendre votre propre compte.'), 422);
            // Interdit cette opération avec une erreur HTTP 422.
        }
        // Ferme la condition d'autoprotection du compte.

        $target = Database::connection()->prepare('SELECT role FROM users WHERE id = :id');
        // Prépare une requête sécurisée permettant de lire le rôle du compte cible.

        $target->execute(array('id' => $userId));
        // Remplace le paramètre SQL nommé :id par l'identifiant validé.

        $targetRole = $target->fetchColumn();
        // Récupère la première colonne du résultat, qui contient le rôle cible.

        if (!$targetRole) {
            // Vérifie si aucun rôle ni aucun utilisateur correspondant n'a été trouvé.
            Response::json(array('error' => 'Utilisateur introuvable.'), 404);
            // Termine la requête avec une erreur HTTP 404.
        }
        // Ferme la condition d'existence du compte cible.

        if ($actor['role'] === 'user_admin' && $targetRole !== 'member') {
            // Vérifie qu'un administrateur utilisateur ne cherche pas à modifier un rôle privilégié.
            Response::json(array('error' => 'Un administrateur utilisateur ne peut modifier que les membres.'), 403);
            // Refuse l'opération avec une erreur HTTP 403.
        }
        // Ferme la condition de restriction pour user_admin.

        $statement = Database::connection()->prepare(
            // Prépare une requête SQL dont les valeurs seront liées séparément.
            'UPDATE users SET status = :status WHERE id = :id'
            // Déclare la mise à jour de l'état du compte ciblé.
        );
        // Termine la préparation de la requête.

        $statement->execute(array('status' => $status, 'id' => $userId));
        // Exécute la mise à jour avec l'état et l'identifiant validés.

        if ($statement->rowCount() === 0) {
            // Vérifie si aucune ligne n'a été modifiée.
            $check = Database::connection()->prepare('SELECT id FROM users WHERE id = :id');
            // Prépare une nouvelle recherche pour déterminer si l'utilisateur existe.
            $check->execute(array('id' => $userId));
            // Exécute la recherche avec l'identifiant cible.
            if (!$check->fetchColumn()) {
                // Vérifie si aucune ligne n'a été trouvée.
                Response::json(array('error' => 'Utilisateur introuvable.'), 404);
                // Retourne une erreur 404 si le compte n'existe réellement pas.
            }
            // Ferme la vérification d'existence après rowCount zéro.
        }
        // Ferme la gestion des lignes non modifiées.

        Audit::record((int) $actor['id'], 'user.status_changed', 'user', (int) $userId, array('status' => $status));
        // Enregistre dans l'audit l'identifiant de l'acteur, l'action, l'entité,
        // l'utilisateur concerné et le nouvel état.

        Response::json(array('id' => (int) $userId, 'status' => $status));
        // Retourne l'identifiant cible et l'état finalement demandé au format JSON.
    }
    // Ferme la méthode changeUserStatus.

    /**
     * Affecte un rôle du système à un autre compte.
     * Cette opération est réservée au super-administrateur.
     */
    public function changeUserRole(Request $request, array $params): void
    // Déclare une méthode publique pour modifier le rôle d'un utilisateur.
    {
        // Ouvre le corps de la méthode changeUserRole.

        $actor = Auth::requireRole($request, self::ADMIN_ROLES);
        // Exige que l'acteur possède un des rôles de la constante ADMIN_ROLES.

        $userId = filter_var($params['id'], FILTER_VALIDATE_INT);
        // Convertit et valide l'identifiant utilisateur extrait de l'URL.

        $role = (string) $request->input('role', '');
        // Lit le nouveau rôle demandé et le convertit en chaîne.

        $roles = array('super_admin', 'finance_admin', 'user_admin', 'verification_admin', 'support_agent', 'member');
        // Définit exhaustivement les rôles acceptés par l'application.

        if (!$userId || !in_array($role, $roles, true)) {
            // Vérifie la validité de l'identifiant et du rôle, avec comparaison stricte.
            Response::json(array('error' => 'Identifiant ou rôle utilisateur invalide.'), 422);
            // Retourne une erreur HTTP 422 si l'une des deux valeurs est invalide.
        }
        // Ferme la condition de validation.

        if ((int) $actor['id'] === (int) $userId) {
            // Compare l'identifiant de l'acteur à celui du compte ciblé.
            Response::json(array('error' => 'Vous ne pouvez pas modifier votre propre rôle.'), 422);
            // Interdit à un administrateur de modifier son propre rôle.
        }
        // Ferme la protection contre la modification personnelle.

        $statement = Database::connection()->prepare('UPDATE users SET role = :role WHERE id = :id');
        // Prépare une requête sécurisée afin de modifier uniquement le rôle ciblé.

        $statement->execute(array('role' => $role, 'id' => $userId));
        // Exécute la mise à jour avec le nouveau rôle et l'identifiant validé.

        if ($statement->rowCount() === 0) {
            // Vérifie si aucune ligne n'a été modifiée.
            $check = Database::connection()->prepare('SELECT id FROM users WHERE id = :id');
            // Prépare une recherche de l'utilisateur pour distinguer l'inexistence de l'identité inchangée.
            $check->execute(array('id' => $userId));
            // Exécute cette recherche.
            if (!$check->fetchColumn()) {
                // Vérifie si aucun identifiant correspondant n'existe.
                Response::json(array('error' => 'Utilisateur introuvable.'), 404);
                // Retourne une erreur 404 lorsque le compte cible n'existe pas.
            }
            // Ferme la vérification d'existence.
        }
        // Ferme la gestion de rowCount.

        Audit::record((int) $actor['id'], 'user.role_changed', 'user', (int) $userId, array('role' => $role));
        // Enregistre le changement de rôle dans le journal d'audit.

        Response::json(array('id' => (int) $userId, 'role' => $role));
        // Retourne l'identifiant ciblé et le nouveau rôle au format JSON.
    }
    // Ferme la méthode changeUserRole.

    /**
     * Retourne les paramètres de fonctionnement non secrets de la plateforme.
     */
    public function settings(Request $request): void
    // Déclare une méthode publique permettant de consulter les paramètres.
    {
        // Ouvre le corps de la méthode settings.

        Auth::requireRole($request, self::ADMIN_ROLES);
        // Exige que l'appelant soit super-administrateur.

        $rows = Database::connection()->query(
            // Obtient la connexion PDO et exécute directement une requête de lecture.
            'SELECT setting_key, setting_value, updated_at FROM app_settings ORDER BY setting_key'
            // Sélectionne la clé, la valeur et la date de modification, puis trie les clés.
        )->fetchAll(PDO::FETCH_ASSOC);
        // Transforme toutes les lignes retournées en tableaux associatifs PHP.

        Response::json(array('settings' => $rows));
        // Retourne les paramètres sous la clé JSON settings.
    }
    // Ferme la méthode settings.

    /**
     * Crée ou met à jour un paramètre sans interpoler directement sa valeur dans le SQL.
     */
    public function updateSetting(Request $request, array $params): void
    // Déclare une méthode publique permettant de créer ou modifier un paramètre.
    {
        // Ouvre le corps de la méthode updateSetting.

        $actor = Auth::requireRole($request, self::ADMIN_ROLES);
        // Exige un super-administrateur et récupère ses informations.

        $key = (string) $params['key'];
        // Récupère la clé du paramètre depuis les paramètres d'URL.

        $value = $request->input('value');
        // Récupère la nouvelle valeur depuis le corps JSON ou formulaire.

        if (!preg_match('/^[a-z][a-z0-9_.-]{1,79}$/', $key) || !is_scalar($value)) {
            // Vérifie que la clé suit le format autorisé et que la valeur est scalaire.
            Response::json(array('error' => 'Clé ou valeur de paramètre invalide.'), 422);
            // Retourne une erreur HTTP 422 si une donnée est invalide.
        }
        // Ferme la condition de validation.

        $statement = Database::connection()->prepare(
            // Prépare une insertion ou mise à jour sécurisée dans app_settings.
            'INSERT INTO app_settings (setting_key, setting_value, updated_by)
             VALUES (:setting_key, :setting_value, :updated_by)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
             updated_by = VALUES(updated_by), updated_at = NOW()'
            // Insère une nouvelle clé ou remplace la valeur et l'auteur si la clé existe.
        );
        // Termine la préparation de la requête.

        $statement->execute(array(
            // Exécute la requête préparée.
            'setting_key' => $key, 'setting_value' => (string) $value, 'updated_by' => $actor['id'],
            // Transmet la clé, la valeur convertie en chaîne et l'identifiant de l'acteur.
        ));
        // Ferme le tableau des paramètres d'exécution.

        Audit::record((int) $actor['id'], 'setting.updated', 'app_setting', null, array('key' => $key));
        // Enregistre l'action administrative avec uniquement la clé modifiée dans les détails.

        Response::json(array('key' => $key, 'value' => (string) $value));
        // Retourne la clé et la valeur effective au format JSON.
    }
    // Ferme la méthode updateSetting.

    /**
     * Consulte les opérations administratives récentes avec pagination bornée.
     */
    public function auditLog(Request $request): void
    // Déclare une méthode publique permettant de lire le journal d'audit.
    {
        // Ouvre le corps de la méthode auditLog.

        Auth::requireRole($request, self::ADMIN_ROLES);
        // Exige que l'appelant soit super-administrateur.

        $limit = min(200, max(1, (int) $request->query('limit', 50)));
        // Lit la limite demandée, applique au moins 1 puis au plus 200, avec 50 par défaut.

        $rows = Database::connection()->query(
            // Exécute une requête sur la connexion PDO.
            'SELECT a.id, a.actor_id, u.full_name AS actor_name, a.action, a.entity_type,
                    a.entity_id, a.details, a.ip_address, a.created_at
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             ORDER BY a.id DESC LIMIT ' . $limit
            // Sélectionne les informations d'audit, joint le nom de l'acteur,
            // trie du plus récent au plus ancien et limite les lignes.
        )->fetchAll(PDO::FETCH_ASSOC);
        // Transforme toutes les lignes reçues en tableaux associatifs.

        Response::json(array('events' => $rows));
        // Retourne les événements d'audit sous la clé JSON events.
    }
    // Ferme la méthode auditLog.

    /**
     * Fournit des totaux agrégés de suivi sans exposer les données personnelles détaillées.
     */
    public function financialReport(Request $request): void
    // Déclare une méthode publique fournissant le rapport financier agrégé.
    {
        // Ouvre le corps de la méthode financialReport.

        Auth::requireRole($request, array('super_admin', 'finance_admin'));
        // Autorise uniquement les super-administrateurs et administrateurs financiers.

        $pdo = Database::connection();
        // Obtient une fois la connexion PDO pour exécuter tous les comptes du rapport.

        $report = array(
            // Crée le tableau associatif contenant toutes les statistiques.
            'members' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'member'")->fetchColumn(),
            // Compte les membres et convertit le résultat en entier.
            'accounts_balance' => (string) $pdo->query('SELECT COALESCE(SUM(balance), 0.00) FROM accounts')->fetchColumn(),
            // Additionne tous les soldes sans perte décimale importante et convertit en chaîne.
            'pending_deposits' => (int) $pdo->query("SELECT COUNT(*) FROM deposits WHERE status = 'pending'")->fetchColumn(),
            // Compte les demandes de dépôt encore en attente.
            'pending_withdrawals' => (int) $pdo->query("SELECT COUNT(*) FROM withdrawals WHERE status = 'pending'")->fetchColumn(),
            // Compte les demandes de retrait encore en attente.
            'pending_loans' => (int) $pdo->query("SELECT COUNT(*) FROM loan_applications WHERE status = 'pending'")->fetchColumn(),
            // Compte les demandes de prêt encore en attente.
            'active_investments_amount' => (string) $pdo->query(
                // Prépare la requête additionnant les investissements actifs.
                "SELECT COALESCE(SUM(amount), 0.00) FROM investments WHERE status = 'active'"
                // Additionne les montants ou utilise zéro si aucun investissement actif n'existe.
            )->fetchColumn(),
            // Récupère la somme sous forme de chaîne décimale.
            'generated_at' => date(DATE_ATOM),
            // Ajoute la date et l'heure ISO 8601 correspondant à la génération du rapport.
        );
        // Ferme le tableau associatif du rapport.

        Response::json(array('report' => $report));
        // Retourne toutes les statistiques sous la clé JSON report.
    }
    // Ferme la méthode financialReport.
}
// Ferme la classe AdminController.
