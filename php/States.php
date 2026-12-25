<?php

declare(strict_types=1);

namespace Fleet;

use Generator;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Node;
use Throwable;

/**
 * What every server does and uses, from one question to each node instead of one for each server. Nodes are asked at the same time, and
 * one that is away costs a few seconds at most. For looking only: before anything is done to a server the panel's own services ask again.
 */
final class States
{
    private const int SECONDS = 12;

    private const int BYTES = 64 * 1024 * 1024;

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, array{0: string, 1: int, 2: float, 3: int}>|null> node: uuid: state, memory in bytes, processor in percent, disk in bytes. Null: no answer.
     */
    public static function of(array $ids, bool $fresh = false): array
    {
        $found = [];
        $ask = [];
        foreach (array_unique($ids) as $id) {
            $kept = $fresh ? null : Cache::get("fleetx:states:$id");
            is_array($kept) ? $found[$id] = $kept['servers'] : $ask[] = $id;
        }
        $nodes = $ask === [] ? [] : Node::query()->whereKey($ask)->get()->keyBy('id')->all();
        // Ten at a time, so that a panel with a hundred nodes does not hold a hundred answers at once.
        foreach (array_chunk($nodes, 10, true) as $some) {
            foreach (self::ask($some) as $id => $answer) {
                $found[$id] = $answer instanceof Response && $answer->successful() ? self::read($answer) : null;
                Cache::put("fleetx:states:$id", ['servers' => $found[$id]], self::SECONDS);
            }
        }

        return $found + array_fill_keys($ids, null);
    }

    /** Which of these nodes answer. @param list<int> $ids @return array<int, bool> */
    public static function answer(array $ids): array
    {
        return array_map(is_array(...), self::of($ids));
    }

    public static function forget(int $node): void
    {
        Cache::forget("fleetx:states:$node");
    }

    /** One word for what a server is doing: the panel's own marks first, then what the node says. */
    public static function word(?string $status, bool $moving, ?string $live): string
    {
        return match (true) {
            $moving => 'moving',
            $status === 'suspended' => 'suspended',
            $status === 'installing' => 'installing',
            $status === 'install_failed', $status === 'reinstall_failed' => 'failed',
            $status === 'restoring_backup' => 'restoring',
            in_array($live, ['running', 'starting', 'stopping'], true) => $live,
            $live === null => 'unknown',
            default => 'offline',
        };
    }

    /** @param array<int, Node> $nodes @return array<int, mixed> */
    private static function ask(array $nodes): array
    {
        try {
            return Http::pool(fn (Pool $pool): array => array_map(fn (Node $node) => $pool->as((string) $node->id)->withToken($node->getDecryptedKey())->acceptJson()
                ->connectTimeout(3)->timeout(10)->withOptions(['verify' => App::isProduction()])->get($node->getConnectionAddress().'/api/servers'), array_values($nodes)));
        } catch (Throwable $trouble) {
            report($trouble);

            return array_fill_keys(array_keys($nodes), null);
        }
    }

    /** @return array<string, array{0: string, 1: int, 2: float, 3: int}>|null */
    private static function read(Response $answer): ?array
    {
        $body = trim($answer->body());
        if ($body === 'null') {
            return [];
        }
        if (strlen($body) > self::BYTES || ! str_starts_with($body, '[') || ! str_ends_with($body, ']')) {
            return null;
        }
        $servers = [];
        foreach (self::pieces($body) as $one) {
            $uuid = $one['configuration']['uuid'] ?? null;
            if (is_string($uuid)) {
                $use = is_array($one['utilization'] ?? null) ? $one['utilization'] : [];
                $servers[$uuid] = [is_string($one['state'] ?? null) ? $one['state'] : 'offline', (int) ($use['memory_bytes'] ?? 0), round((float) ($use['cpu_absolute'] ?? 0), 1), (int) ($use['disk_bytes'] ?? 0)];
            }
        }

        return $servers;
    }

    /** The answer holds the whole configuration of every server. Read in pieces it never takes much memory. @return Generator<int, array<string, mixed>> */
    private static function pieces(string $body): Generator
    {
        $end = strlen($body) - 1;
        for ($at = 1; $at < $end; $at = $next + 1) {
            // Up to a place between two servers. Where a text of somebody only looks like one, the piece cannot be read and the next place is taken.
            $next = $at + 131072;
            do {
                $next = $next < $end ? strpos($body, '},{"', $next) : false;
                $next = $next === false ? $end : $next + 1;
                $piece = json_decode('['.substr($body, $at, $next - $at).']', true, 64);
            } while ($piece === null && $next < $end);
            foreach (is_array($piece) ? $piece : [] as $one) {
                if (is_array($one)) {
                    yield $one;
                }
            }
        }
    }
}
