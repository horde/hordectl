<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use Horde\Version\InvalidVersionException;
use Horde\Version\RelaxedSemanticVersion;
use Horde\Version\SemVerV2Comparison;
use Horde\Version\Stability;
use RuntimeException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

class BundleSource
{
    public function resolve(ReleasePolicy $policy): ResolvedBundle
    {
        $source = $this->parseSourceUrl($policy->source);
        if ($source === null) {
            throw new RuntimeException('Invalid bundle source: ' . $policy->source);
        }
        $output = [];
        $status = 0;
        $command = $source['type'] === 'local'
            ? 'git -C ' . escapeshellarg($source['path']) . ' show-ref --dereference'
            : 'git ls-remote ' . escapeshellarg('https://github.com/' . $source['user'] . '/' . $source['repo'] . '.git');
        $this->process->exec('GIT_TERMINAL_PROMPT=0 ' . $command . ' 2>&1', $output, $status);
        if ($status !== 0 && !($source['type'] === 'local' && $status === 1)) {
            throw new RuntimeException('Could not read bundle refs. Check source access and git connectivity.');
        }
        $refs = [];
        foreach ($output as $line) {
            if (preg_match('/^([a-f0-9]{40,64})\\s+(refs\\/(?:heads|tags)\\/\\S+)$/D', $line, $match)) {
                $refs[$match[2]] = $match[1];
            }
        }
        $ref = $policy->strategy;
        if ($ref === 'latest') {
            $eligible = [];
            foreach ($refs as $name => $commit) {
                if (!str_starts_with($name, 'refs/tags/') || str_ends_with($name, '^{}')) {
                    continue;
                }
                $tag = substr($name, 10);
                if (!preg_match('/^v?\\d+\\.\\d+\\.\\d+(?:[-+A-Za-z0-9.]+)?$/D', $tag)) {
                    continue;
                }
                try {
                    $version = new RelaxedSemanticVersion($tag);
                } catch (InvalidVersionException $e) {
                    continue;
                }
                if ((new Stability($version))->stabilityRank >= Stability::getStabilityRank($policy->stability)) {
                    $eligible[$tag] = $version;
                }
            }
            uasort($eligible, new SemVerV2Comparison());
            $ref = array_key_last($eligible);
            if ($ref === null) {
                throw new RuntimeException('No bundle version satisfies minimum stability ' . $policy->stability);
            }
        }
        $tag = $refs['refs/tags/' . $ref . '^{}'] ?? $refs['refs/tags/' . $ref] ?? null;
        $branch = $refs['refs/heads/' . $ref] ?? null;
        if ($tag !== null && $branch !== null) {
            throw new RuntimeException('Ambiguous bundle tag and branch: ' . $ref);
        }
        if ($tag !== null || $branch !== null) {
            return new ResolvedBundle($source, $ref, $tag ?? $branch, $tag === null);
        }
        if (preg_match('/^[a-f0-9]{7,64}$/iD', $ref)) {
            if ($source['type'] === 'local') {
                $output = [];
                $this->process->exec('git -C ' . escapeshellarg($source['path']) . ' rev-parse --verify --end-of-options ' . escapeshellarg($ref . '^{commit}') . ' 2>&1', $output, $status);
                $commit = $status === 0 ? ($output[0] ?? '') : '';
            } else {
                $data = json_decode($this->github($source, '/commits/' . rawurlencode($ref)), true, 512, JSON_THROW_ON_ERROR);
                $commit = $data['sha'] ?? '';
            }
            if (is_string($commit) && preg_match('/^[a-f0-9]{40,64}$/D', $commit)) {
                return new ResolvedBundle($source, $ref, $commit, false);
            }
        }
        throw new RuntimeException('Bundle ref does not exist: ' . $ref);
    }

    public function manifest(ResolvedBundle $bundle): string
    {
        if ($bundle->source['type'] === 'local') {
            $output = [];
            $status = 0;
            $this->process->exec(
                'git -C ' . escapeshellarg($bundle->source['path']) . ' show ' . escapeshellarg($bundle->commit . ':composer.json') . ' 2>&1',
                $output,
                $status,
            );
            if ($status !== 0) {
                throw new RuntimeException('Cannot read composer.json from the resolved bundle commit.');
            }
            return implode("\n", $output) . "\n";
        }
        return $this->github($bundle->source, '/contents/composer.json?ref=' . rawurlencode($bundle->commit), true);
    }

    private function github(array $source, string $path, bool $raw = false): string
    {
        $request = $this->requestFactory->createRequest('GET', 'https://api.github.com/repos/' . $source['user'] . '/' . $source['repo'] . $path)
            ->withHeader('User-Agent', 'hordectl')
            ->withHeader('Accept', $raw ? 'application/vnd.github.raw+json' : 'application/vnd.github+json');
        $token = getenv('GITHUB_TOKEN') ?: getenv('GH_TOKEN');
        if ($token) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }
        $response = $this->httpClient->sendRequest($request);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Bundle metadata request failed: HTTP ' . $response->getStatusCode());
        }
        return (string) $response->getBody();
    }

    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private ProcessRunner $process,
    ) {}

    /**
     * Download file from URL
     *
     * @param string $url URL to download
     * @param string $destination Destination file path
     * @return bool True on success
     */
    public function downloadFile(string $url, string $destination): bool
    {
        $request = $this->requestFactory->createRequest('GET', $url)
            ->withHeader('User-Agent', 'hordectl');
        $response = $this->httpClient->sendRequest($request);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Bundle download failed: HTTP ' . $response->getStatusCode());
        }
        if (file_put_contents($destination, (string) $response->getBody()) === false) {
            throw new RuntimeException('Cannot write downloaded bundle: ' . $destination);
        }
        return true;
    }

    /**
     * Parse source URL into components
     *
     * @param string $source Source URL or path
     * @return array|null ['type' => 'github'|'local', 'user' => string, 'repo' => string] or null if invalid
     */
    public function parseSourceUrl(string $source): ?array
    {
        // Check if it's a GitHub URL
        if (preg_match('#^https?://github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$#', $source, $matches)) {
            return [
                'type' => 'github',
                'user' => $matches[1],
                'repo' => $matches[2],
            ];
        }

        // Check if it's a local path
        if (!str_starts_with($source, 'http://') && !str_starts_with($source, 'https://')) {
            // Expand ~ and relative paths
            if (str_starts_with($source, '~/')) {
                $source = $_SERVER['HOME'] . substr($source, 1);
            } elseif (!str_starts_with($source, '/')) {
                $source = getcwd() . '/' . $source;
            }

            $source = realpath($source);
            if ($source && is_dir($source)) {
                return [
                    'type' => 'local',
                    'path' => $source,
                ];
            }
            return null; // Invalid local path
        }

        // Unsupported URL format
        return null;
    }

    /**
     * Build download URL for bundle
     *
     * @param array $source Parsed source from parseSourceUrl()
     * @param string $version Version/ref to download
     * @return string Download URL
     */
    public function buildDownloadUrl(array $source, string $version): string
    {
        if ($source['type'] === 'github') {
            // GitHub archive URL: https://github.com/[user]/[repo]/archive/[ref].zip
            // TODO: Handle custom gitlab / github enterprise URLs
            return sprintf(
                'https://github.com/%s/%s/archive/%s.zip',
                $source['user'],
                $source['repo'],
                $version
            );
        }

        throw new RuntimeException('Cannot build download URL for non-GitHub source');
    }

}
