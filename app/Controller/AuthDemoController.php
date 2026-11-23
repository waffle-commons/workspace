<?php

declare(strict_types=1);

namespace Workspace\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\Exception\AuthenticationException;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Auth\UserIdentityInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundException;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;
use Workspace\Factory\AuthKeys;
use Workspace\Factory\SecretFactory;

/**
 * Démonstration du Pont d'Authentification Universel (RFC-021).
 *
 * Met en scène, de bout en bout :
 *   - l'émission d'un JWT HS256 de démonstration (`POST /auth/demo-token`),
 *   - une route protégée lisant l'identité vérifiée (`GET /api/me`) — le
 *     middleware d'authentification a déjà validé le Bearer / la clé API /
 *     l'assertion AVANT que ce contrôleur ne s'exécute,
 *   - la propagation sortante : toute requête proxifiée vers le monolithe
 *     hérité (route catch-all du HomeController) porte automatiquement
 *     l'assertion signée X-Wfl-Assert-User quand une identité est active.
 */
#[Route(path: '/', name: 'auth_demo_')]
final class AuthDemoController extends BaseController
{
    /**
     * Émet un JWT HS256 de démonstration, signé avec la clé JWT dérivée du secret du pont.
     * `$authKeys` sont les clés du kernel, résolues une fois au démarrage et injectées :
     * celles que vérifie le pont, y compris quand le secret, absent en dev, est tiré au
     * hasard (S-A04-03).
     *
     * Usage :
     *   TOKEN=$(curl -sk -X POST https://localhost:8443/auth/demo-token | jq -r .token)
     *   curl -sk https://localhost:8443/api/me -H "Authorization: Bearer $TOKEN"
     *
     * NOTE : une vraie application délègue l'émission à un IdP (Google,
     * Keycloak…) via le client OAuth2/OIDC du composant auth — cette route
     * n'existe que pour rendre la démo autoporteuse, sans IdP externe.
     *
     * @throws RenderingException
     * @throws RouteNotFoundException Hors `dev` et `test` : la route n'existe pas (404).
     */
    // `#[PublicAccess]` est indispensable — c'est l'action qui délivre le jeton,
    // elle ne peut donc pas en exiger un. Mais elle SIGNE avec la clé JWT que
    // vérifie le kernel : laissée joignable en production, elle serait une
    // fabrique de jetons anonyme. Elle est donc refusée hors développement
    // (voir le garde ci-dessous), et une vraie application supprime purement et
    // simplement cette route au profit de son IdP.
    #[Route(path: 'auth/demo-token', methods: [Routing::METHOD_POST], name: 'token')]
    #[PublicAccess]
    public function demoToken(ConfigInterface $config, AuthKeys $authKeys): ResponseInterface
    {
        // Fail-closed : hors `dev` et `test`, cette route n'existe pas. Un
        // environnement absent ou inconnu compte comme la production
        // (SecretFactory::isProduction()). Le 404 (plutôt qu'un 403) évite de
        // révéler qu'un émetteur de jetons est présent dans le binaire déployé.
        if (SecretFactory::isProduction($config->getString('waffle.env') ?? '')) {
            throw new RouteNotFoundException('No route found for "POST /auth/demo-token".');
        }

        // S-A04-03 : la clé JWT dérivée du secret du pont, celle que vérifie le kernel ;
        // jamais le secret lui-même, qui ne signe rien, ni une clé tirée à chaque requête.
        $secret = $authKeys->jwt;
        $now = time();

        $claims = [
            'sub' => 'demo-user',
            'email' => 'demo@waffle.dev',
            'roles' => ['ROLE_DEMO'],
            'iss' => $config->getString('waffle.auth.jwt.issuer') ?? 'https://waffle-dev.local',
            'aud' => $config->getString('waffle.auth.jwt.audience') ?? 'waffle-workspace',
            'iat' => $now,
            'exp' => $now + 300,
        ];

        // Assemblage JWS compact : base64url(en-tête).base64url(payload).base64url(HMAC).
        $encode = static fn(string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $signingInput =
            $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.'
            . $encode(json_encode($claims, JSON_THROW_ON_ERROR));
        $token = $signingInput . '.' . $encode(hash_hmac('sha256', $signingInput, $secret, binary: true));

        return $this->jsonResponse(data: [
            'token' => $token,
            'type' => 'Bearer',
            'expires_in' => 300,
            'hint' => 'curl -sk https://localhost:8443/api/me -H "Authorization: Bearer <token>"',
        ]);
    }

    /**
     * Route protégée : renvoie l'identité vérifiée par le pont.
     *
     * Le middleware d'authentification (RFC-021 §3.2) a publié l'identité en
     * attribut `_auth_identity` ; son absence signifie « requête anonyme » et
     * cette route répond alors 401 — fail-closed, sans repli silencieux.
     *
     * @throws AuthenticationException Si aucune identité vérifiée n'est présente (401).
     * @throws RenderingException
     */
    #[Route(path: 'api/me', methods: [Routing::METHOD_GET], name: 'me')]
    #[PublicAccess]
    public function me(ServerRequestInterface $request): ResponseInterface
    {
        $identity = $request->getAttribute(AuthConstant::REQUEST_ATTRIBUTE);
        if (!$identity instanceof UserIdentityInterface) {
            throw new AuthenticationException(
                'Authentification requise : fournissez un Bearer JWT, une clé API ou une assertion de passerelle.',
            );
        }

        return $this->jsonResponse(data: [
            'subject' => $identity->subject,
            'email' => $identity->email,
            'roles' => $identity->roles,
            'authenticated_by' => 'universal-authentication-bridge',
        ]);
    }
}
