<?php
/*
 * FICHIER : src/Core/Database.php
 * ROLE : centralise la connexion PDO a la base de donnees MySQL.
 * FONCTION : lit les variables DB_HOST, DB_PORT, DB_NAME, DB_USER et DB_PASSWORD,
 *            cree une seule connexion partagee et configure les exceptions PDO,
 *            utf8mb4 et les resultats sous forme de tableaux associatifs.
 * UTILISATION : tous les composants accedent a la base via Database::connection().
 * SECURITE : l'erreur MySQL detaillee est journalisee cote serveur et remplacee
 *            par un message generique avant propagation a l'application.
 */
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

final class Database
{
    private static $connection;

    /**
     * Retourne la connexion PDO partagée, configurée pour MySQL et les exceptions.
     */
    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $name = getenv('DB_NAME') ?: 'ekonopam';
        $user = getenv('DB_USER') ?: 'root';
        $password = getenv('DB_PASSWORD') ?: '';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);

        try {
            self::$connection = new PDO($dsn, $user, $password, array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ));
        } catch (PDOException $exception) {
            error_log('Connexion MySQL impossible : ' . $exception->getMessage());
            throw new \RuntimeException('La base de données est momentanément indisponible.');
        }

        return self::$connection;
    }
}
