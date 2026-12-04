<?php

declare(strict_types=1);

namespace Semitexa\Graphql\Tests\Fixture\Access;

/**
 * tk-authorization-absent-gates-refuse: its access attribute names a class no package
 * provides, as it reads when the package that declares it is not installed.
 * PHP keeps such an attribute's name and never loads it until newInstance(),
 * so only a gate that reads names sees it.
 */
#[\Semitexa\NotInstalled\Attribute\AsProtectedPayload(path: '/access/absent-protected', methods: ['GET'])]
final class AbsentAccessPayloadFixture extends PublicParentPayloadFixture
{
}
