<?php

namespace HybridauthTest\Hybridauth\Provider;

use Hybridauth\Exception\UnexpectedApiResponseException;
use Hybridauth\HttpClient\HttpClientInterface;
use Hybridauth\Provider\AnyOAuth;
use Hybridauth\Storage\StorageImpl;
use Hybridauth\User\Profile;

class AnyOAuthTest extends \PHPUnit\Framework\TestCase
{
    public function test_getUserProfile()
    {
        $anyOAuth = $this->getMockBuilder(AnyOAuth::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['apiRequest'])
            ->getMock();
        $anyOAuth->expects($this->once())
            ->method('apiRequest')
            ->with('v1/profile')
            ->willReturn([
                'subject' => 'sub_123',
                'name' => 'Ada Lovelace',
                'username' => 'ada',
                'email' => 'ada@example.com',
                'emailVerified' => true,
                'avatarUrl' => 'https://example.com/ada.png',
                'provider' => 'github',
            ]);

        $profile = new Profile();
        $profile->identifier = 'sub_123';
        $profile->displayName = 'Ada Lovelace';
        $profile->email = 'ada@example.com';
        $profile->emailVerified = 'ada@example.com';
        $profile->photoURL = 'https://example.com/ada.png';

        $this->assertEquals($profile, $anyOAuth->getUserProfile());
    }

    public function test_getUserProfileFallbacks()
    {
        $anyOAuth = $this->getMockBuilder(AnyOAuth::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['apiRequest'])
            ->getMock();
        $anyOAuth->expects($this->once())
            ->method('apiRequest')
            ->willReturn([
                'subject' => 'sub_456',
                'username' => 'grace',
                'email' => 'grace@example.com',
            ]);

        $profile = new Profile();
        $profile->identifier = 'sub_456';
        $profile->displayName = 'grace';
        $profile->email = 'grace@example.com';
        $profile->emailVerified = '';

        $this->assertEquals($profile, $anyOAuth->getUserProfile());
    }

    public function test_getUserProfileWithoutSubjectThrows()
    {
        $anyOAuth = $this->getMockBuilder(AnyOAuth::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['apiRequest'])
            ->getMock();
        $anyOAuth->expects($this->once())
            ->method('apiRequest')
            ->willReturn([
                'email' => 'ada@example.com',
            ]);

        $this->expectException(UnexpectedApiResponseException::class);
        $anyOAuth->getUserProfile();
    }

    public function test_authorizationUrlIncludesPkceAndProvider()
    {
        $httpClient = $this->createStub(HttpClientInterface::class);
        $storage = new StorageImpl();
        $anyOAuth = new AnyOAuth([
            'callback' => 'https://example.com/auth/callback',
            'keys' => [
                'id' => 'client-id',
                'secret' => 'client-secret',
            ],
            'provider' => 'github',
        ], $httpClient, $storage);

        $method = new \ReflectionMethod(AnyOAuth::class, 'getAuthorizeUrl');
        $url = $method->invoke($anyOAuth);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $verifier = $storage->get('AnyOAuth.pkce_code_verifier');

        $this->assertStringStartsWith('https://api.anyoauth.com/authorize?', $url);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('https://example.com/auth/callback', $query['redirect_uri']);
        $this->assertSame('profile', $query['scope']);
        $this->assertSame('github', $query['provider']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertNotEmpty($verifier);
        $this->assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            $query['code_challenge']
        );
        $this->assertSame($storage->get('AnyOAuth.authorization_state'), $query['state']);
    }

    public function test_invalidProviderFallsBackToGoogle()
    {
        $httpClient = $this->createStub(HttpClientInterface::class);
        $storage = new StorageImpl();
        $anyOAuth = new AnyOAuth([
            'callback' => 'https://example.com/auth/callback',
            'keys' => [
                'id' => 'client-id',
                'secret' => 'client-secret',
            ],
            'provider' => 'invalid',
        ], $httpClient, $storage);

        $method = new \ReflectionMethod(AnyOAuth::class, 'getAuthorizeUrl');
        $url = $method->invoke($anyOAuth);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('google', $query['provider']);
    }

    public function test_exchangeCodeSendsPkceVerifierAndCleansUp()
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $storage = new StorageImpl();
        $storage->set('AnyOAuth.pkce_code_verifier', 'VERIFIER');
        $anyOAuth = new AnyOAuth([
            'callback' => 'https://example.com/auth/callback',
            'keys' => [
                'id' => 'client-id',
                'secret' => 'client-secret',
            ],
        ], $httpClient, $storage);

        $httpClient->expects($this->once())
            ->method('request')
            ->with(
                'https://api.anyoauth.com/v1/token',
                'POST',
                $this->callback(function ($parameters) {
                    return $parameters === [
                        'client_id' => 'client-id',
                        'client_secret' => 'client-secret',
                        'grant_type' => 'authorization_code',
                        'redirect_uri' => 'https://example.com/auth/callback',
                        'code_verifier' => 'VERIFIER',
                        'code' => 'AUTH_CODE',
                    ];
                }),
                []
            )
            ->willReturn(json_encode(['access_token' => 'aop_token', 'token_type' => 'Bearer']));

        $httpClient->expects($this->once())
            ->method('getResponseClientError')
            ->willReturn(false);
        $httpClient->expects($this->once())
            ->method('getResponseHttpCode')
            ->willReturn(200);

        $method = new \ReflectionMethod(AnyOAuth::class, 'exchangeCodeForAccessToken');
        $response = $method->invoke($anyOAuth, 'AUTH_CODE');

        $this->assertStringContainsString('aop_token', $response);
        $this->assertNull($storage->get('AnyOAuth.pkce_code_verifier'));
    }
}
