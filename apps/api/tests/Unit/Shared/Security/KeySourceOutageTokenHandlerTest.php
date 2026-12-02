<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Security;

use App\Shared\Infrastructure\Security\KeySourceOutageTokenHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The decorator takes over the kernel.reset tag of the OIDC handler of its firewall, so the reset between requests
 * (the cached discovery document and keys) has to reach the handler it decorates.
 */
final class KeySourceOutageTokenHandlerTest extends TestCase
{
    public function testTheResetReachesTheDecoratedHandler(): void
    {
        $inner = new class implements AccessTokenHandlerInterface, ResetInterface {
            public int $resets = 0;

            public function getUserBadgeFrom(string $accessToken): UserBadge
            {
                return new UserBadge('sub');
            }

            public function reset(): void
            {
                ++$this->resets;
            }
        };

        new KeySourceOutageTokenHandler($inner)->reset();

        self::assertSame(1, $inner->resets);
    }

    /**
     * Symfony 8.2 wraps a failed fetch of the discovery document in an AuthenticationException of its own before
     * the BadCredentialsException, so the HTTP client exception is deeper in the chain.
     */
    public function testAnUnreachableIssuerBehindAnotherExceptionIsAnOutage(): void
    {
        $unreachable = new TransportException('Connection refused');
        $inner = self::rejecting(new BadCredentialsException('Invalid credentials.', 0, new AuthenticationException('Cannot fetch.', 0, $unreachable)));

        try {
            new KeySourceOutageTokenHandler($inner)->getUserBadgeFrom('token');
            self::fail('The outage was not reported.');
        } catch (ServiceUnavailableHttpException $exception) {
            self::assertSame($unreachable, $exception->getPrevious());
        }
    }

    public function testATokenRejectedWithoutAnHttpFailureStaysBadCredentials(): void
    {
        $rejection = new BadCredentialsException('Invalid credentials.', 0, new AuthenticationException('Cannot fetch.', 0, new \JsonException('Invalid JSON')));

        $this->expectExceptionObject($rejection);

        new KeySourceOutageTokenHandler(self::rejecting($rejection))->getUserBadgeFrom('token');
    }

    private static function rejecting(\Exception $exception): AccessTokenHandlerInterface
    {
        return new readonly class($exception) implements AccessTokenHandlerInterface {
            public function __construct(private \Exception $exception)
            {
            }

            public function getUserBadgeFrom(string $accessToken): UserBadge
            {
                throw $this->exception;
            }
        };
    }

    public function testAHandlerWithoutStateIsNotReset(): void
    {
        $inner = new class implements AccessTokenHandlerInterface {
            public function getUserBadgeFrom(string $accessToken): UserBadge
            {
                return new UserBadge('sub');
            }
        };

        new KeySourceOutageTokenHandler($inner)->reset();

        $this->expectNotToPerformAssertions();
    }
}
