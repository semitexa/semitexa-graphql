<?php

declare(strict_types=1);

namespace Semitexa\Graphql\Application\Service\Runtime;

use Semitexa\Core\Auth\AuthBootstrapperInterface;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Auth\AuthenticationMode;
use Semitexa\Core\Auth\AuthResult;

/**
 * One GraphQL document authenticates its caller once per payload class.
 *
 * The gate runs the pre-hydration auth gate for every root field, and each run
 * asked the bootstrapper again: one document of a thousand aliases was a
 * thousand credential checks (a session read, a token lookup, a password hash)
 * for one request. The credentials are the request's, so the answer is too.
 *
 * Kept by payload class, because a handler may answer by the payload it is
 * given (a webhook handler only for webhook payloads). A cached outcome is
 * written back into the auth context, as the bootstrapper wrote it the first
 * time: a field of another class in between left that class's outcome there,
 * and the handler of this field reads the context. A refusal is kept too, and
 * thrown again: a thousand aliases with a bad token are one check of it.
 *
 * So within one document a field sees the caller the first field of its class
 * saw: a sign-out between two aliases does not refuse the second. A new
 * request (and each re-run tick of a subscription, which rebuilds its
 * request) asks again.
 *
 * @internal Built by {@see GraphqlOperationGate} for one request.
 */
final class RequestAuthMemo implements AuthBootstrapperInterface
{
    /** @var array<string, AuthResult|\Exception|null> payload class and mode => what the bootstrapper answered */
    private array $outcomes = [];

    public function __construct(
        private readonly AuthBootstrapperInterface $bootstrapper,
        private readonly ?AuthContextInterface $context,
    ) {}

    public function isEnabled(): bool
    {
        return $this->bootstrapper->isEnabled();
    }

    public function handle(object $payload, AuthenticationMode $mode = AuthenticationMode::Mandatory): ?AuthResult
    {
        $key = $payload::class . '|' . $mode->name;
        if (!array_key_exists($key, $this->outcomes)) {
            try {
                return $this->outcomes[$key] = $this->bootstrapper->handle($payload, $mode);
            } catch (\Exception $refused) {
                // An \Error is a defect, and a cancelled coroutine is a caller
                // who left: neither is an answer about the credentials.
                if (!self::isCancellation($refused)) {
                    $this->outcomes[$key] = $refused;
                }
                throw $refused;
            }
        }

        $outcome = $this->outcomes[$key];
        if ($outcome instanceof \Exception) {
            throw $outcome;
        }
        $this->restore($outcome);

        return $outcome;
    }

    /** How many credential checks ran: one per payload class and mode asked. */
    public function checks(): int
    {
        return count($this->outcomes);
    }

    private static function isCancellation(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \Swoole\Coroutine\CanceledException) {
                return true;
            }
        }

        return false;
    }

    private function restore(?AuthResult $outcome): void
    {
        $context = $this->context;
        if ($context === null) {
            return;
        }
        if ($outcome !== null && $outcome->success) {
            if (method_exists($context, 'setAuthResult')) {
                $context->setAuthResult($outcome);
            } else {
                $context->setUser($outcome->user);
            }

            return;
        }
        if (method_exists($context, 'resetToGuest')) {
            $context->resetToGuest();
        } else {
            $context->setUser(null);
        }
    }
}
