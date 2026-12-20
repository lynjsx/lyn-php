<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Project;

/** What `lyn serve` knows about a port: whether a server has it, and whether that is this project's dev server. */
final class DevServer
{
    /** Answered by the dev server alone (a project's own server has no such address), and only to this machine */
    public const PATH = '/_lyn/project';

    /** Names the project: a hash, so that the address gives away no path */
    public const HEADER = 'X-Lyn-Project';

    /** @param Project|string $source the project, or the path of a single .lyn file */
    public static function projectId(Project|string $source): string
    {
        $paths = $source instanceof Project
            ? [realpath($source->basePath()) ?: $source->basePath(), ...array_keys($source->sources())]
            : [$source];
        return substr(hash('sha256', implode("\n", $paths)), 0, 16);
    }

    /** Answers a request for PATH in the dev server's router; false for any other request. */
    public static function answerProject(string $projectId): bool
    {
        if (strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') !== self::PATH) {
            return false;
        }
        if (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
            header(self::HEADER . ': ' . $projectId);
            http_response_code(204);
        } else {
            http_response_code(403);
        }
        return true;
    }

    /** Whether a server has the port: one that answers, or one that keeps `lyn serve` from listening. */
    public static function isTaken(string $host, int $port): bool
    {
        if ($port < 1 || $port > 65535) {
            return false; // php -S says what is wrong with it
        }
        if (self::answers($host, $port)) {
            return true;
        }
        $socket = @stream_socket_server("tcp://{$host}:{$port}", $errno);
        if ($socket !== false) {
            fclose($socket);
            return false;
        }
        return $errno === (defined('SOCKET_EADDRINUSE') ? SOCKET_EADDRINUSE : ['Darwin' => 48, 'BSD' => 48, 'Windows' => 10048][PHP_OS_FAMILY] ?? 98);
    }

    /** Whether something accepts connections there. */
    public static function answers(string $host, int $port): bool
    {
        $socket = @stream_socket_client('tcp://' . self::reachable($host) . ":{$port}", $errno, $error, 0.5);
        if ($socket === false) {
            return false;
        }
        fclose($socket);
        return true;
    }

    /** Whether the server there is the dev server of the project $projectId. */
    public static function serves(string $host, int $port, string $projectId): bool
    {
        $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0]]);
        $stream = @fopen('http://' . self::reachable($host) . ":{$port}" . self::PATH, 'r', false, $context);
        if ($stream === false) {
            return false;
        }
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (strcasecmp((string) $header, self::HEADER . ': ' . $projectId) === 0) {
                return true;
            }
        }
        return false;
    }

    /** An address to connect to: 0.0.0.0 and [::] stand for every address of this machine. */
    private static function reachable(string $host): string
    {
        return ['0.0.0.0' => '127.0.0.1', '[::]' => '[::1]'][$host] ?? $host;
    }
}
