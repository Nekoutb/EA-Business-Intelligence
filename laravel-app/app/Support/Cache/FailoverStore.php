<?php
declare(strict_types=1);

namespace App\Support\Cache;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;

/**
 * Efficiency step 6: the cache lives in Valkey; if Valkey cannot be reached,
 * the app keeps working on the file cache instead of failing every page.
 *
 * A failed call marks the primary store down for $retryAfter seconds (per
 * PHP process), during which every call goes straight to the fallback, so
 * an outage costs one timeout, not one per cache call. Saved pages computed
 * during an outage live in the file cache and are recomputed once Valkey is
 * back; nothing is lost that cannot be rebuilt.
 *
 * config/cache.php: 'failover' => ['driver' => 'failover', 'stores' => ['redis', 'file']]
 */
final class FailoverStore implements Store, LockProvider
{
    /** @var array<string,int> primary store name => unix time it may be retried */
    private static array $downUntil = [];

    public function __construct(
        private Repository $primary,
        private Repository $fallback,
        private string $primaryName,
        private int $retryAfter = 30,
    ) {}

    /** The store answering right now (for checks and the admin page). */
    public function active(): string
    {
        return $this->primaryDown() ? 'fallback' : 'primary';
    }

    private function primaryDown(): bool
    {
        return (self::$downUntil[$this->primaryName] ?? 0) > time();
    }

    private function call(string $method, array $args): mixed
    {
        if (!$this->primaryDown()) {
            try {
                return $this->primary->getStore()->{$method}(...$args);
            } catch (\Throwable $e) {
                self::$downUntil[$this->primaryName] = time() + $this->retryAfter;
                try {
                    \Illuminate\Support\Facades\Log::warning('cache: primary store unreachable, using the fallback', [
                        'store' => $this->primaryName, 'error' => mb_substr($e->getMessage(), 0, 200),
                    ]);
                } catch (\Throwable $ignored) {}
            }
        }
        return $this->fallback->getStore()->{$method}(...$args);
    }

    public function get($key) { return $this->call('get', [$key]); }
    public function many(array $keys) { return $this->call('many', [$keys]); }
    public function put($key, $value, $seconds) { return $this->call('put', [$key, $value, $seconds]); }
    public function putMany(array $values, $seconds) { return $this->call('putMany', [$values, $seconds]); }
    public function increment($key, $value = 1) { return $this->call('increment', [$key, $value]); }
    public function decrement($key, $value = 1) { return $this->call('decrement', [$key, $value]); }
    public function forever($key, $value) { return $this->call('forever', [$key, $value]); }
    public function forget($key) { return $this->call('forget', [$key]); }
    public function flush() { return $this->call('flush', []); }
    public function getPrefix() { return $this->call('getPrefix', []); }

    public function lock($name, $seconds = 0, $owner = null)
    {
        return $this->call('lock', [$name, $seconds, $owner]);
    }

    public function restoreLock($name, $owner)
    {
        return $this->call('restoreLock', [$name, $owner]);
    }

    /** Tests only. */
    public static function reset(): void
    {
        self::$downUntil = [];
    }
}
