<?php

namespace App\Middleware;

use App\Audit\Auditor;
use App\Models\User;
use App\Services\SessionTracker;
use App\Utils\JWTHandler;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

class AuthMiddleware
{
    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        // Prova a leggere l'header Authorization in diversi modi
        // (necessario per compatibilità con Apache + FastCGI/mod_php)
        $authHeader = $request->getHeaderLine('Authorization');

        // Fallback 1: Controlla $_SERVER['HTTP_AUTHORIZATION']
        if (empty($authHeader) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
        }

        // Fallback 2: Controlla REDIRECT_HTTP_AUTHORIZATION (mod_rewrite)
        if (empty($authHeader) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        if (empty($authHeader)) {
            $response = new SlimResponse();
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'No authorization token provided'
            ]));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(401);
        }

        // Estrai il token (formato: "Bearer <token>")
        $token = str_replace('Bearer ', '', $authHeader);

        $claims = JWTHandler::claims($token);
        $decoded = $claims->data ?? null;

        if (!$decoded) {
            $response = new SlimResponse();
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Invalid or expired token'
            ]));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(401);
        }

        // Carica l'utente dal database
        $user = User::find($decoded->id);

        if (!$user) {
            $response = new SlimResponse();
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'User not found'
            ]));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(401);
        }

        // Aggiungi l'utente alla richiesta (e al registro attività)
        $request = $request->withAttribute('user', $user)->withAttribute('token', $token);
        Auditor::get()->setUser($user);

        // Sessione del token per "La giornata": ultima attività al massimo una volta al minuto
        $server = $request->getServerParams();
        SessionTracker::touch($user, $token, isset($claims->exp) ? (int) $claims->exp : null,
            $server['REMOTE_ADDR'] ?? null, $request->getHeaderLine('User-Agent'));

        return $handler->handle($request);
    }
}
