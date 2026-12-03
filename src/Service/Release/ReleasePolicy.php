<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use Horde\Composer\ComposerJsonFile;
use InvalidArgumentException;
use stdClass;

final class ReleasePolicy
{
    public function __construct(
        public readonly string $strategy = 'latest',
        public readonly string $stability = 'stable',
        public readonly string $source = 'https://github.com/horde/bundle',
        public readonly bool $pinned = false,
    ) {
        if (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./+-]*$#D', $strategy)) {
            throw new InvalidArgumentException('Invalid bundle selector: ' . $strategy);
        }
        if (!in_array($stability, ['stable', 'rc', 'beta', 'alpha', 'dev'], true)) {
            throw new InvalidArgumentException('Invalid minimum stability: ' . $stability);
        }
        $url = parse_url($source);
        if ($source === '' || $url === false || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new InvalidArgumentException('Bundle source must not contain credentials, query parameters or fragments.');
        }
    }

    public static function read(ComposerJsonFile $manifest, ?string $strategy = null, ?string $stability = null, ?string $source = null): self
    {
        $extra = $manifest->get('extra', new stdClass());
        if (!$extra instanceof stdClass) {
            throw new InvalidArgumentException('composer.json extra must be an object.');
        }
        $saved = property_exists($extra, 'hordectl') ? $extra->hordectl : new stdClass();
        if (!$saved instanceof stdClass) {
            throw new InvalidArgumentException('composer.json extra.hordectl must be an object.');
        }
        foreach (['strategy', 'minimum-stability', 'source'] as $field) {
            if (property_exists($saved, $field) && !is_string($saved->{$field})) {
                throw new InvalidArgumentException('Invalid extra.hordectl.' . $field);
            }
        }
        if (property_exists($saved, 'pinned') && !is_bool($saved->pinned)) {
            throw new InvalidArgumentException('Invalid extra.hordectl.pinned');
        }
        // Validate stored values even when an override was supplied.
        $stored = new self($saved->strategy ?? 'latest', $saved->{'minimum-stability'} ?? 'stable', $saved->source ?? 'https://github.com/horde/bundle', $saved->pinned ?? false);
        return new self($strategy ?? $stored->strategy, $stability ?? $stored->stability, $source ?? $stored->source, $stored->pinned);
    }

    public function write(ComposerJsonFile $manifest, bool $pinned = false): void
    {
        $extra = $manifest->get('extra', new stdClass());
        if (!$extra instanceof stdClass || (property_exists($extra, 'hordectl') && !$extra->hordectl instanceof stdClass)) {
            throw new InvalidArgumentException('Invalid extra.hordectl metadata.');
        }
        $extra->hordectl ??= new stdClass();
        $extra->hordectl->strategy = $this->strategy;
        $extra->hordectl->{'minimum-stability'} = $this->stability;
        $extra->hordectl->source = $this->source;
        $extra->hordectl->pinned = $pinned;
        $manifest->set('extra', $extra);
    }
}
