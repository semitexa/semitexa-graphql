<?php

declare(strict_types=1);

namespace Semitexa\Graphql\Tests\Unit\Runtime;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\AuthBootstrapperInterface;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthenticationMode;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Graphql\Application\Service\Runtime\RequestAuthMemo;

final class RequestAuthMemoTest extends TestCase
{
    /**
     * A field of another class in between leaves that class's outcome in the
     * auth context; the cached answer for this field is written back, or its
     * handler would read the other one.
     */
    #[Test]
    public function a_cached_outcome_is_written_back_into_the_auth_context(): void
    {
        $user = $this->createStub(AuthenticatableInterface::class);
        $context = new MemoContextDouble();
        $memo = new RequestAuthMemo(new MemoBootstrapperDouble($context, [\stdClass::class => AuthResult::success($user)]), $context);

        $memo->handle(new \stdClass());
        $memo->handle(new \ArrayObject());
        self::assertNull($context->user, 'the other class authenticated nobody');

        self::assertSame($user, $memo->handle(new \stdClass())?->user);
        self::assertSame($user, $context->user);
        self::assertSame(2, $memo->checks());
    }

    #[Test]
    public function a_refusal_is_kept_and_a_defect_is_not(): void
    {
        $bootstrapper = new MemoBootstrapperDouble(null, [], new \RuntimeException('bad token'));
        $memo = new RequestAuthMemo($bootstrapper, null);
        $refused = 0;
        for ($i = 0; $i < 3; $i++) {
            try {
                $memo->handle(new \stdClass());
            } catch (\RuntimeException $e) {
                self::assertSame('bad token', $e->getMessage());
                $refused++;
            }
        }
        self::assertSame(3, $refused, 'every call is refused');
        self::assertSame(1, $bootstrapper->asked);

        $broken = new MemoBootstrapperDouble(null, [], new \TypeError('a bug'));
        $memo = new RequestAuthMemo($broken, null);
        $thrown = 0;
        for ($i = 0; $i < 2; $i++) {
            try {
                $memo->handle(new \stdClass());
            } catch (\TypeError) {
                $thrown++;
            }
        }
        self::assertSame(2, $thrown, 'the defect reaches the caller each time');
        self::assertSame(2, $broken->asked);
    }
}

final class MemoContextDouble implements AuthContextInterface
{
    public ?AuthenticatableInterface $user = null;

    public function getUser(): ?AuthenticatableInterface
    {
        return $this->user;
    }

    public function isGuest(): bool
    {
        return $this->user === null;
    }

    public function setUser(?AuthenticatableInterface $user): void
    {
        $this->user = $user;
    }

    public function setAuthResult(AuthResult $result): void
    {
        $this->user = $result->user;
    }

    public function resetToGuest(): void
    {
        $this->user = null;
    }

    public static function get(): ?AuthContextInterface
    {
        return null;
    }

    public static function getOrFail(): AuthContextInterface
    {
        throw new \LogicException('not used');
    }
}

final class MemoBootstrapperDouble implements AuthBootstrapperInterface
{
    public int $asked = 0;

    /** @param array<class-string, AuthResult> $answers */
    public function __construct(
        private readonly ?MemoContextDouble $context,
        private readonly array $answers,
        private readonly ?\Throwable $throws = null,
    ) {}

    public function isEnabled(): bool
    {
        return true;
    }

    public function handle(object $payload, AuthenticationMode $mode = AuthenticationMode::Mandatory): ?AuthResult
    {
        $this->asked++;
        if ($this->throws !== null) {
            throw $this->throws;
        }
        $this->context?->resetToGuest();
        $answer = $this->answers[$payload::class] ?? null;
        if ($answer !== null) {
            $this->context?->setAuthResult($answer);
        }

        return $answer;
    }
}
