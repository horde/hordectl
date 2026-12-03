<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use Horde\Composer\ComposerJsonFile;
use Horde\Composer\InstalledPackageSet;
use RuntimeException;
use stdClass;

final class PinPlanner
{
    public function plan(string $active, InstalledPackageSet $inventory): string
    {
        $manifest = new ComposerJsonFile('active composer.json', $active);
        $policy = ReleasePolicy::read($manifest);
        foreach (['require', 'require-dev'] as $section) {
            $requirements = $manifest->get($section, new stdClass());
            if (!$requirements instanceof stdClass) {
                throw new RuntimeException("$section must be a JSON object.");
            }
            foreach (get_object_vars($requirements) as $name => $constraint) {
                if (!str_contains($name, '/')) {
                    continue;
                }
                $package = $inventory->get($name);
                $version = $package['version'];
                if (str_starts_with($version, 'dev-') || str_ends_with($version, '-dev')) {
                    $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? '';
                    if (!preg_match('/^[a-f0-9]{40,64}$/iD', $reference) || !str_starts_with($version, 'dev-')) {
                        throw new RuntimeException("Cannot express an immutable development pin for $name. Use a named branch and commit.");
                    }
                    $version .= '#' . $reference;
                }
                $requirements->{$name} = $version;
            }
            if ($manifest->get($section) !== null) {
                $manifest->set($section, $requirements);
            }
        }
        $policy->write($manifest, true);
        return $manifest . "\n";
    }
}
