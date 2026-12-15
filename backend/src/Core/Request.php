<?php
/*
 * FICHIER : src/Core/Request.php
 * ROLE : represente une requete HTTP sous une interface lisible par les controleurs.
 * FONCTION : normalise la methode, le chemin, les parametres GET, le corps JSON
 *            ou de formulaire, les en-tetes, les fichiers multipart et leurs acces.
 * VALIDATION : refuse les corps non JSON et non-array avec une reponse HTTP 400;
 *              les valeurs par defaut evitent les acces non initialises dans les API.
 */
declare(strict_types=1);

namespace App\Core;

final class Request
{
    private $method;
    private $path;
    private $query;
    private $body;
    private $headers;
    private $files;

    private function __construct(
        string $method,
        string $path,
        array $query,
        array $body,
        array $headers,
        array $files
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->query = $query;
        $this->body = $body;
        $this->headers = $headers;
        $this->files = $files;
    }

    /**
     * Construit une requête à partir des variables HTTP fournies par PHP.
     */
    public static function fromGlobals(): self
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $rawBody = file_get_contents('php://input');
        $decoded = $_POST;
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

        // Les formulaires multipart sont déjà décodés par PHP, y compris $_FILES.
        if ($rawBody !== false && $rawBody !== ''
            && stripos($contentType, 'multipart/form-data') === false
            && stripos($contentType, 'application/x-www-form-urlencoded') === false) {
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                Response::json(array('error' => 'Le corps doit être un objet JSON valide.'), 400);
            }
        }

        $headers = function_exists('getallheaders') ? getallheaders() : array();
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') === 0) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = $value;
            }
        }

        return new self(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            rtrim((string) $uri, '/') ?: '/',
            $_GET,
            $decoded,
            $headers,
            $_FILES
        );
    }

    /** Retourne la méthode HTTP normalisée. */
    public function method(): string
    {
        return $this->method;
    }

    /** Retourne le chemin sans paramètres de requête. */
    public function path(): string
    {
        return $this->path;
    }

    /** Lit un champ du corps JSON avec une valeur par défaut. */
    public function input(string $key, $default = null)
    {
        return $this->body[$key] ?? $default;
    }

    /** Lit un paramètre de l'URL. */
    public function query(string $key, $default = null)
    {
        return $this->query[$key] ?? $default;
    }

    /** Retourne tous les champs du corps JSON. */
    public function all(): array
    {
        return $this->body;
    }

    /** Retourne un en-tête HTTP sans dépendre de sa casse. */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return (string) $value;
            }
        }
        return null;
    }

    /** Retourne un fichier envoyé en multipart/form-data. */
    public function file(string $name): ?array
    {
        return isset($this->files[$name]) && is_array($this->files[$name])
            ? $this->files[$name]
            : null;
    }
}
