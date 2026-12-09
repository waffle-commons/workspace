<?php

declare(strict_types=1);

namespace Workspace\Controller;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Auth\WebAuthn\WebAuthnUser;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationExceptionInterface;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;
use Workspace\WebAuthn\SharedChallengeStore;
use Workspace\WebAuthn\SharedRegistrationStore;

use function bin2hex;
use function random_bytes;

/**
 * Vitrine WebAuthn / passkeys (AXE 6 / AUTH-01).
 *
 * Câble le bookend de la cérémonie (le {@see WebAuthnCeremony}) sur des routes de
 * démonstration, distinct de l'authenticator entrant {@see WebAuthnAuthenticator}
 * (enregistré dans le tableau d'authenticators du pont). Le cœur cryptographique
 * (`web-auth/webauthn-lib`) ne vit QUE dans l'adaptateur : le contrôleur ne
 * manipule jamais de CBOR/COSE.
 *
 * Les deux cérémonies gardent leurs options côté serveur, dans le stockage partagé
 * par les workers (S-W1-03), contre un identifiant de cérémonie opaque, à usage
 * unique, jamais renvoyées par le client (S-WA-02) :
 *   - `POST /webauthn/register/start`  : options d'attestation (enrôlement) ;
 *   - `POST /webauthn/register/finish` : la réponse de `navigator.credentials.create()`,
 *     vérifiée contre les options gardées (`WebAuthnCeremony::completeRegistration()`),
 *     puis la passkey enregistrée ;
 *   - `POST /webauthn/login/start`     : options d'assertion (connexion), vérifiées
 *     ensuite par le {@see WebAuthnAuthenticator} du pont d'authentification.
 *
 * Chaque cérémonie a son propre en-tête : l'enrôlement voyage dans
 * {@see self::REGISTRATION_HEADER}, la connexion dans
 * {@see AuthConstant::WEBAUTHN_CEREMONY_HEADER}. Le pont d'authentification passe
 * avant le routage et prend toute requête qui porte l'en-tête de connexion : la fin
 * d'enrôlement ne doit donc jamais le porter, sans quoi elle n'atteindrait pas ce
 * contrôleur.
 */
#[Route(path: '/webauthn', name: 'webauthn_')]
final class WebAuthnDemoController extends BaseController
{
    /** En-tête qui nomme la cérémonie d'enrôlement en cours (`ceremony_id` de register/start). */
    public const string REGISTRATION_HEADER = 'X-Wfl-Webauthn-Registration';

    public function __construct(
        private readonly WebAuthnCeremony $ceremony,
        private readonly SharedChallengeStore $challenges,
        private readonly SharedRegistrationStore $registrations,
    ) {}

    /**
     * POST /webauthn/register/start : options d'enrôlement d'une nouvelle passkey,
     * gardées côté serveur contre l'identifiant de cérémonie rendu.
     *
     * @throws RenderingException
     * @throws JsonException
     */
    #[Route(path: 'register/start', methods: [Routing::METHOD_POST], name: 'register_start')]
    #[PublicAccess]
    public function registerStart(): ResponseInterface
    {
        // Handle utilisateur opaque, stable, non-PII (WebAuthn §4) : surrogat
        // aléatoire pour la démo (jamais un email).
        $user = new WebAuthnUser(
            id: bin2hex(random_bytes(16)),
            name: 'demo@waffle.dev',
            displayName: 'Compte de démonstration Waffle',
        );

        $options = $this->ceremony->startRegistration($user);
        $ceremonyId = bin2hex(random_bytes(16));
        $this->registrations->remember($ceremonyId, $options);

        return $this->jsonResponse(data: [
            'ceremony_id' => $ceremonyId,
            'user_handle' => $user->id(),
            'publicKey' => $options->toArray(),
            'note' =>
                'Passez `publicKey` à navigator.credentials.create() côté navigateur, puis renvoyez la réponse '
                    . 'à /webauthn/register/finish avec l\'en-tête '
                    . self::REGISTRATION_HEADER
                    . ': <ceremony_id>.',
        ]);
    }

    /**
     * POST /webauthn/register/finish : vérifie l'attestation contre les options gardées
     * pour la cérémonie nommée par {@see self::REGISTRATION_HEADER}, une seule fois,
     * puis persiste la passkey.
     *
     * Une cérémonie inconnue, consommée ou expirée, une attestation refusée ou un
     * identifiant déjà enregistré échouent en fermé (422).
     *
     * @throws RenderingException
     */
    #[Route(path: 'register/finish', methods: [Routing::METHOD_POST], name: 'register_finish')]
    #[PublicAccess]
    public function registerFinish(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $credential = $this->ceremony->completeRegistration(
                $request->getHeaderLine(self::REGISTRATION_HEADER),
                (string) $request->getBody(),
            );
        } catch (InvalidWebAuthnRegistrationExceptionInterface $e) {
            return $this->jsonResponse(data: [
                'error' => 'attestation_rejected',
                'reason' => $e->getMessage(),
                'note' => 'Sans authentificateur réel ni cérémonie en cours, la vérification est fail-closed.',
            ], status: 422);
        }

        return $this->jsonResponse(data: [
            'credential_id' => $credential->credentialId(),
            'user_handle' => $credential->userHandle(),
            'sign_count' => $credential->signCount(),
        ], status: 201);
    }

    /**
     * POST /webauthn/login/start : options de connexion + identifiant de cérémonie.
     *
     * Les options émises sont gardées dans le magasin de défis partagé, à usage
     * unique, sous un identifiant de cérémonie opaque ; le navigateur le renvoie dans
     * l'en-tête {@see AuthConstant::WEBAUTHN_CEREMONY_HEADER} avec son assertion, que
     * le {@see WebAuthnAuthenticator} rejoue, sur n'importe quel worker.
     *
     * @throws RenderingException
     * @throws JsonException
     */
    #[Route(path: 'login/start', methods: [Routing::METHOD_POST], name: 'login_start')]
    #[PublicAccess]
    public function loginStart(): ResponseInterface
    {
        // Connexion sans nom d'utilisateur (discoverable) : aucune passkey
        // pré-filtrée pour la démo.
        $options = $this->ceremony->startAuthentication(userHandle: '');

        $ceremonyId = bin2hex(random_bytes(16));
        $this->challenges->remember($ceremonyId, $options);

        return $this->jsonResponse(data: [
            'ceremony_id' => $ceremonyId,
            'publicKey' => $options->toArray(),
            'note' =>
                'Renvoyez l\'assertion avec l\'en-tête ' . AuthConstant::WEBAUTHN_CEREMONY_HEADER . ': <ceremony_id>.',
        ]);
    }
}
