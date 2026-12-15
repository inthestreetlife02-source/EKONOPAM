<?php
/*
 * FICHIER : src/Core/Router.php
 * ROLE : associe les methodes HTTP et les chemins aux gestionnaires applicatifs.
 * FONCTION : enregistre les routes GET, POST, PATCH et PUT, reconnaît les
 *            parametres {id}, extrait les valeurs et appelle le bon controleur.
 * COMPORTEMENT : gere les requetes OPTIONS pour CORS, retourne 404 pour une route
 *                inconnue et transmet les erreurs aux gestionnaires existants.
 */
declare(strict_types=1);

namespace App\Core;

final class Router
{
    private $routes = array();

    /** Enregistre une route GET. */
    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    /** Enregistre une route POST. */
    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    /** Enregistre une route PATCH. */
    public function patch(string $path, callable $handler): void
    {
        $this->add('PATCH', $path, $handler);
    }

    /** Enregistre une route PUT. */
    public function put(string $path, callable $handler): void
    {
        $this->add('PUT', $path, $handler);
    }

    /** Ajoute une route à la table de routage. */
    private function add(string $method, string $path, callable $handler): void
    {
        $this->routes[] = array($method, $path, $handler);
    }

    /**
     * Trouve la route correspondante, extrait ses paramètres et appelle son contrôleur.
     */
    public function dispatch(Request $request): void
    {
        if ($request->method() === 'OPTIONS') {
            $origin = getenv('CORS_ORIGIN') ?: 'http://localhost:3000';
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Headers: Authorization, Content-Type');
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, OPTIONS');
            http_response_code(204);
            exit;
        }

        foreach ($this->routes as $route) {
            list($method, $template, $handler) = $route;
            $names = array();
            $pattern = preg_replace_callback('/\{([a-zA-Z][a-zA-Z0-9_]*)\}/', function ($match) use (&$names) {
                $names[] = $match[1];
                return '([^/]+)';
            }, $template);

            if ($method !== $request->method()
                || !preg_match('#^' . $pattern . '$#', $request->path(), $matches)) {
                continue;
            }

            $params = array();
            foreach ($names as $index => $name) {
                $params[$name] = rawurldecode($matches[$index + 1]);
            }

            call_user_func($handler, $request, $params);
            return;
        }

        Response::json(array('error' => 'Route introuvable.'), 404);
    }
}
