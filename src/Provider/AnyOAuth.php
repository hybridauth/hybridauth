<?php
/*!
* Hybridauth
* https://hybridauth.github.io | https://github.com/hybridauth/hybridauth
*  (c) 2017 Hybridauth authors | https://hybridauth.github.io/license.html
*/

namespace Hybridauth\Provider;

use Hybridauth\Adapter\OAuth2;
use Hybridauth\Data;
use Hybridauth\Exception\UnexpectedApiResponseException;
use Hybridauth\User;

/**
 * AnyOAuth OAuth 2.0 provider adapter.
 *
 * AnyOAuth is an OAuth 2.0 broker for Google, GitHub and passwordless email.
 * It requires PKCE (S256).
 *
 * Example:
 *
 *   $config = [
 *       'callback' => 'https://example.com/auth/callback',
 *       'keys' => [
 *           'id' => 'client-id',
 *           'secret' => 'client-secret',
 *       ],
 *       'provider' => 'google', // optional: google (default), github or email
 *       'scope' => 'profile',
 *   ];
 *
 *   $adapter = new Hybridauth\Provider\AnyOAuth($config);
 *
 * @see https://anyoauth.com/integrations/
 */
class AnyOAuth extends OAuth2
{
    const AUTHORIZE_URL  = 'https://api.anyoauth.com/authorize';
    const ACCESS_TOKEN_URL = 'https://api.anyoauth.com/v1/token';
    const PROFILE_URL    = 'https://api.anyoauth.com/v1/profile';

    /**
     * {@inheritdoc}
     */
    protected $scope = 'profile';

    /**
     * {@inheritdoc}
     */
    protected $apiBaseUrl = 'https://api.anyoauth.com/';

    /**
     * {@inheritdoc}
     */
    protected $authorizeUrl = self::AUTHORIZE_URL;

    /**
     * {@inheritdoc}
     */
    protected $accessTokenUrl = self::ACCESS_TOKEN_URL;

    /**
     * {@inheritdoc}
     */
    protected $apiDocumentation = 'https://anyoauth.com/integrations/';

    /**
     * Upstream provider AnyOAuth should use.
     *
     * @var string
     */
    protected $upstreamProvider = 'google';

    /**
     * {@inheritdoc}
     */
    protected function configure()
    {
        parent::configure();

        $provider = $this->config->exists('provider') ? $this->config->get('provider') : 'google';
        if (!in_array($provider, ['google', 'github', 'email'], true)) {
            $provider = 'google';
        }
        $this->upstreamProvider = $provider;
    }

    /**
     * {@inheritdoc}
     */
    protected function initialize()
    {
        parent::initialize();

        $this->AuthorizeUrlParameters['provider'] = $this->upstreamProvider;

        if ($this->isRefreshTokenAvailable()) {
            $this->tokenRefreshParameters += [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ];
        }
    }

    /**
     * Build the authorization URL with PKCE S256 and the upstream provider.
     *
     * @param array $parameters
     *
     * @return string
     */
    protected function getAuthorizeUrl($parameters = [])
    {
        $codeVerifier = $this->generateCodeVerifier();
        $codeChallenge = $this->generateCodeChallenge($codeVerifier);
        $this->storeData('pkce_code_verifier', $codeVerifier);

        $params = !empty($parameters)
            ? $parameters
            : array_replace(
                (array)$this->AuthorizeUrlParameters,
                (array)$this->config->get('authorize_url_parameters')
            );

        $params['provider'] = $this->upstreamProvider;
        $params['code_challenge'] = $codeChallenge;
        $params['code_challenge_method'] = 'S256';

        if ($this->supportRequestState) {
            if (!isset($params['state'])) {
                $params['state'] = 'HA-' . str_shuffle('ABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890');
            }

            $this->storeData('authorization_state', $params['state']);
        }

        $queryParams = http_build_query($params, '', '&', $this->AuthorizeUrlParametersEncType);
        return $this->authorizeUrl . '?' . $queryParams;
    }

    /**
     * {@inheritdoc}
     */
    protected function exchangeCodeForAccessToken($code)
    {
        $codeVerifier = $this->getStoredData('pkce_code_verifier');
        if (!empty($codeVerifier)) {
            $this->tokenExchangeParameters['code_verifier'] = $codeVerifier;
        }

        $response = parent::exchangeCodeForAccessToken($code);
        $this->deleteStoredData('pkce_code_verifier');

        return $response;
    }

    /**
     * {@inheritdoc}
     */
    public function getUserProfile()
    {
        $response = $this->apiRequest('v1/profile');
        $data = new Data\Collection($response);

        $subject = $data->get('subject');
        if (!is_string($subject) || trim($subject) === '') {
            throw new UnexpectedApiResponseException('AnyOAuth API returned no subject.');
        }

        $email = $data->get('email');
        $username = $data->get('username');
        $name = $data->get('name');

        $userProfile = new User\Profile();

        $userProfile->identifier = $subject;
        $userProfile->displayName = $name ?: ($username ?: ($email ?: $subject));
        $userProfile->email = $email;
        $userProfile->emailVerified = ($email && $data->get('emailVerified')) ? $email : '';
        $userProfile->photoURL = $data->get('avatarUrl');

        return $userProfile;
    }

    /**
     * @return string
     */
    protected function generateCodeVerifier()
    {
        return rtrim(strtr(base64_encode($this->secureRandomBytes(32)), '+/', '-_'), '=');
    }

    /**
     * @param  string $verifier
     * @return string
     */
    protected function generateCodeChallenge($verifier)
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param  int $length
     * @return string
     * @throws \RuntimeException
     */
    protected function secureRandomBytes($length)
    {
        if (function_exists('random_bytes')) {
            return random_bytes($length);
        }

        $strong = false;
        $bytes = openssl_random_pseudo_bytes($length, $strong);

        if ($bytes === false || !$strong) {
            throw new \RuntimeException('Unable to generate cryptographically secure random bytes.');
        }

        return $bytes;
    }
}
