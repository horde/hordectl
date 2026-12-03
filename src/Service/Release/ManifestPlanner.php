<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use Horde\Composer\ComposerJsonFile;
use Horde\Version\DevelopmentAlternatives;
use InvalidArgumentException;
use stdClass;

final class ManifestPlanner
{
    public function plan(string $active, string $published, ReleasePolicy $policy, ?string $branch): string
    {
        $target = new ComposerJsonFile('active composer.json', $active);
        $source = new ComposerJsonFile('published composer.json', $published);
        foreach (['conflict', 'replace', 'provide', 'repositories', 'autoload', 'autoload-dev', 'scripts', 'config'] as $field) {
            $required = $source->get($field);
            if ($required !== null && $required != $target->get($field)) {
                throw new InvalidArgumentException("Bundle changes $field; reconcile it explicitly before updating.");
            }
        }
        foreach (['require', 'require-dev'] as $section) {
            $requirements = $source->get($section, new stdClass());
            $existing = $target->get($section, new stdClass());
            if (!$requirements instanceof stdClass || !$existing instanceof stdClass) {
                throw new InvalidArgumentException("$section must be a JSON object.");
            }
            foreach (get_object_vars($requirements) as $package => $constraint) {
                if (!is_string($constraint)) {
                    throw new InvalidArgumentException("Invalid constraint for $package.");
                }
                if ($branch !== null) {
                    try {
                        if ($policy->stability !== 'dev' || str_starts_with($package, 'horde/')) {
                            $constraint = (new DevelopmentAlternatives())->rewrite(
                                $constraint,
                                $policy->stability === 'dev' && str_starts_with($package, 'horde/') ? $branch : null,
                            );
                        }
                    } catch (\Horde\Version\InvalidVersionException $e) {
                        throw new InvalidArgumentException("$package: " . $e->getMessage(), 0, $e);
                    }
                }
                $existing->{$package} = $constraint;
            }
            if (get_object_vars($existing) || $target->get($section) !== null || $source->get($section) !== null) {
                $target->set($section, $existing);
            }
        }
        foreach (['minimum-stability', 'prefer-stable'] as $field) {
            $target->remove($field);
            if ($source->get($field) !== null) {
                $target->set($field, $source->get($field));
            }
        }
        if ($branch !== null) {
            $target->setMinimumStability($policy->stability);
        }
        $policy->write($target);
        return $target . "\n";
    }
}
