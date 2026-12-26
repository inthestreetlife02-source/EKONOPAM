<?php
/*
 * FICHIER : src/bootstrap.php
 * ROLE : initialise l'environnement d'execution commun a tous les appels PHP.
 * FONCTION : charge les variables locales du fichier .env en conservant les valeurs
 *            deja definies par le serveur, configure le fuseau horaire puis
 *            enregistre l'autoloader simple des classes du namespace App.
 * DEPENDANCES : aucune librairie tierce; les classes sont chargees depuis src/.
 * CONFIGURATION : APP_TIMEZONE controle le fuseau, tandis que les variables DB_*
 *                 sont lues plus tard par App\Core\Database.
 */
declare(strict_types=1);

// Charge les variables locales du fichier .env; celles du serveur restent prioritaires.
$envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
if (is_file($envFile)) {
    $values = parse_ini_file($envFile, false, INI_SCANNER_RAW);
    if ($values === false) {
        throw new RuntimeException('Le fichier backend/.env est illisible ou mal formé.');
    }
    foreach ($values as $key => $value) {
        if (getenv((string) $key) === false) {
            putenv($key . '=' . $value);
        }
    }
}

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Africa/Porto-Novo');

// Chargement automatique simple, sans dépendance Composer.
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
