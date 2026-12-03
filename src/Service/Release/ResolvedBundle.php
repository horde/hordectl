<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

final class ResolvedBundle
{
    public function __construct(
        public readonly array $source,
        public readonly string $ref,
        public readonly string $commit,
        public readonly bool $branch,
    ) {}
}
