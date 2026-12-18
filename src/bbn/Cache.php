<?php
namespace bbn;

use bbn\Util\Timer;
use Exception;
use Memcached;

use Traversable;
use Psr\SimpleCache\CacheInterface;
use bbn\Str;
use bbn\X;
use bbn\Models\Cls\Basic;
use Generator;

use function defined;
use function in_array;
use function is_array;
use function mb_ereg_replace;
use function is_object;
use function is_string;
use function count;
use function strlen;

/**
 * Universal caching class: called once per request, it holds the cache system.
 *
 * @author Thomas Nabet <thomas.nabet@gmail.com>
 * @copyright BBN Solutions
 * @since Jan 23, 2016, 23:23:55 +0000
 * @category  Cache
 * @license   http://www.opensource.org/licenses/mit-license.php MIT
 */

class Cache extends Basic implements CacheInterface
{
  private array|string $host;
  private int $port;

  protected const LOCAL_CACHE_LENGTH = 60;    // payload entries
  protected const LOCAL_INFO_LENGTH  = 5;     // __info / __keys metadata
  protected const LOCAL_MISS_LENGTH  = 5;     // negative (absent key) entries
  protected const LOCAL_CACHE_MAX   = 500;   // hard cap on local entries

  protected bool $isRecording = false;

  protected array $recorded = [];

  protected $locks = [];

  protected static bool $is_init = false;

  protected static string $type;

  protected static int $max_wait = 50;

  protected static int $default_ttl = 0;

  protected static int $max_ttl;

  protected static string $sep = '/';

  protected static Cache $instance;

  protected string $path;

  protected mixed $obj;

  protected array $cfg;

  protected string $engine;

  protected int $ttl;

  protected string $prefix;

  protected array $localCache = [];


  /**
   * Makes a unique hash out of whatever value which will be used to check if the value has changed.
   *
   * @param $value
   * @return string The hash
   */
  public static function makeHash(mixed $value): string
  {
    if (is_object($value) || is_array($value) || !$value) {
      $value = serialize($value);
    }

    return hash('xxh3', $value);
  }


  /**
   * Returns the type of cache engine running in the class.
   *
   * @return string The cache engine
   */
  public static function getType(): ?string
  {
    return self::$type;
  }


  /**
   * Returns the type of cache engine running in the class.
   *
   * @return string The cache engine
   */
  public static function getSeparator(): ?string
  {
    return self::$sep;
  }

  public function getObj()
  {
    return $this->obj ?? null;
  }


  /**
   * Returns a length in seconds based on the given parameter, allowing strings such as xl or s to be given as ttl arguments.
   *
   * @param string|int $ttl
   * @return int The corresponding length in seconds.
   */
  public static function ttl($ttl): int
  {
    if (is_null($ttl)) {
      return self::$default_ttl;
    }

    if (Str::isInteger($ttl)) {
      return (int) $ttl;
    }

    if (is_string($ttl)) {
      switch ($ttl) {
        case 'xxs':
          return 30;
        case 'xs':
          return 60;
        case 's':
          return 300;
        case 'm':
          return 3600;
        case 'l':
          return 3600 * 24;
        case 'xl':
          return 3600 * 24 * 7;
        case 'xxl':
          return 3600 * 24 * 30;
      }
    }

    throw new Exception(X::_("Wrong ttl parameter"));
  }


  /**
   * Returns the cache object (and creates one of the given type if it doesn't exist).
   *
   * @param string $engine
   * @return self
   */
  public static function getCache(?string $engine = null): static
  {
    self::_init($engine);
    return self::$instance ?? null;
  }


  /**
   * Alias of get_cache.
   *
   * @param null|string $engine
   * @return self
   */
  public static function getEngine(?string $engine = null): static
  {
    return self::getCache($engine);
  }


  /**
   * Constructor - this is a singleton: it can't be called more then once.
   *
   * @param null|string $engine The type of engine to use
   *
   * @throws Exception
   */



  public function __construct(null|array|string $engine = null)
  {
    self::setMaxTtl();

    /** @todo APC doesn't work */
    $cfg = [];

    // Determine engine and config
    if (!$engine) {
      $engine = defined('BBN_CACHE_ENGINE') ? constant('BBN_CACHE_ENGINE') : 'files';
    } elseif (is_array($engine)) {
      $cfg = $engine;
      $engine = $cfg['engine'] ?? (defined('BBN_CACHE_ENGINE') ? constant('BBN_CACHE_ENGINE') : 'files');
    }

    if (self::$is_init) {
      throw new Exception(
        X::_("Only one cache object can be called. Use static function Cache::getEngine()")
      );
    }

    // Store engine type for later use in reconnect/isConnected
    $this->engine = $engine;
    $this->cfg = $cfg;

    // Attempt to initialize connection based on engine
    if ($engine === 'apc' && function_exists('apcu_clear_cache')) {
      self::_set_type('apc');
      // APC is local, no network connection needed. 
      // We consider it "connected" if the extension exists.
      $this->obj = true; // Placeholder to indicate success
    } elseif ($engine === 'redis' && class_exists("\\Redis")) {
      self::setSeparator(':');

      // Prepare Redis config
      $this->host = $cfg['host'] ?? (defined('BBN_CACHE_HOST') ? constant('BBN_CACHE_HOST') : '127.0.0.1');
      if (substr($this->host, 0, 1) === '[') {
        $this->host = json_decode($this->host);
      }
      $this->port = $cfg['port'] ?? (defined('BBN_CACHE_PORT') ? constant('BBN_CACHE_PORT') : ((int) (getenv('REDIS_PORT') ?: 6379)));

      // Try to connect
      if (!$this->_connectRedis()) {
        throw new Exception(X::_("Failed to connect to Redis. No fallback allowed."));
      }

    } elseif ($engine === 'memcache' && class_exists("Memcached")) {
      $this->host = defined('BBN_CACHE_HOST') ? constant('BBN_CACHE_HOST') : '127.0.0.1';
      $this->port = defined('BBN_CACHE_PORT') ? constant('BBN_CACHE_PORT') : ((int) (getenv('MEMCACHED_PORT') ?: 11211));

      // Try to connect
      if (!$this->_connectMemcache()) {
        throw new Exception(X::_("Failed to connect to Memcached. No fallback allowed."));
      }

    } elseif ($engine === 'files' || $engine === null) {
      // Files engine: check if path is valid
      $path = Mvc::getCachePath();
      if ($path && is_dir($path)) {
        self::_set_type('files');
        $this->obj = new \bbn\File\System();
      } else {
        throw new Exception(X::_("Invalid cache path for files engine. No fallback allowed."));
      }
    } else {
      // Unknown engine or missing extension
      throw new Exception(X::_("Unsupported or unavailable cache engine: %s", $engine));
    }

    self::$is_init = true;
  }

  /**
   * Checks if the current cache instance is connected and ready.
   */
  public function isConnected(): bool
  {
    if ($this->obj === null) {
      return false;
    }

    switch (self::getType()) { // Assuming getType() returns the string type set by _set_type
      case 'redis':
        // For Redis, we can check if the object is still valid.
        // A simple ping or checking if obj is an instance of Redis/RedisCluster
        return $this->obj instanceof \Redis || $this->obj instanceof \RedisCluster;

      case 'memcache':
        return $this->obj instanceof \Memcached && count($this->obj->getServerList()) > 0;

      case 'apc':
        // APC is always "connected" if the extension is loaded
        return function_exists('apcu_clear_cache');

      case 'files':
        return $this->obj instanceof \bbn\File\System && is_dir(Mvc::getCachePath());

      default:
        return false;
    }
  }

  /**
   * Attempts to reconnect the cache engine.
   * Returns true on success, false on failure.
   */
  public function reconnect(): bool
  {
    if ($this->isConnected()) {
      return true; // Already connected
    }

    switch ($this->engine) {
      case 'redis':
        return $this->_connectRedis();

      case 'memcache':
        return $this->_connectMemcache();

      case 'apc':
        // APC doesn't need reconnection, just check if available
        return function_exists('apcu_clear_cache');

      case 'files':
        // Files don't "disconnect", but we can re-instantiate the object
        $path = Mvc::getCachePath();
        if ($path && is_dir($path)) {
          self::_set_type('files');
          $this->obj = new \bbn\File\System();
          return true;
        }
        return false;

      default:
        return false;
    }
  }

  /**
   * Private helper to handle Redis connection logic.
   */
  private function _connectRedis(): bool
  {
    try {
      if (is_array($this->host)) {
        // Cluster mode
        $this->obj = new \RedisCluster(null, $this->host);

        // Optional: Verify cluster is reachable
        if ($this->obj->getServers() === false) {
          return false;
        }
      } else {
        // Single node
        $tmp = new \Redis();
        if (!$tmp->connect($this->host, $this->port, 2.5)) {
          X::log(X::_("Error while connecting to Redis server %s:%d", $this->host, $this->port), 'cache_connection');
          return false;
        }

        $dbIndex = (int) (getenv('REDIS_DB') ?: 0);
        $tmp->select($dbIndex);
        $this->obj = $tmp;
      }

      // Set prefix if configured
      $prefix = $this->cfg['prefix'] ?? (getenv('REDIS_PREFIX') ?: constant('BBN_APP_PREFIX'));
      if ($prefix) {
        if (substr($prefix, -1) !== self::$sep) {
          $prefix .= self::$sep;
        }
        $this->obj->setOption(\Redis::OPT_PREFIX, $prefix);
      }

      self::_set_type('redis');
      return true;

    } catch (Exception $e) {
      X::log(X::_("Error while connecting to Redis server %s:%d: %s", $this->host, $this->port, $e->getMessage()), 'cache_connection');
      return false;
    }
  }

  /**
   * Private helper to handle Memcached connection logic.
   */
  private function _connectMemcache(): bool
  {
    try {
      $this->obj = new \Memcached();

      // Clear existing servers if reconnecting
      $this->obj->resetServerList();

      if (!$this->obj->addServer($this->host, $this->port)) {
        X::log(X::_("Error while adding Memcached server %s:%d", $this->host, $this->port), 'cache_connection');
        return false;
      }

      // Optional: Verify connection by getting a simple key or checking stats
      // For simplicity, we assume addServer success means it's ready.
      // You can uncomment below for stricter check:
      /*
      if ($this->obj->getStats() === false) {
          return false;
      }
      */

      self::_set_type('memcache');
      return true;

    } catch (Exception $e) {
      X::log(X::_("Error while connecting to Memcached: %s", $e->getMessage()), 'cache_connection');
      return false;
    }
  }






  public function getNumHosts(): int
  {
    return isset($this->host) && is_array($this->host) ? count($this->host) : 1;
  }

  public function check(): bool
  {
    if (self::$type === 'files') {
      return $this->obj->isDir($this->path);
    } elseif (self::$type === 'redis') {
      try {
        return is_array($this->host) ? $this->obj->ping($this->host[0]) : $this->obj->ping();
      } catch (Exception $e) {
        return false;
      }
    } elseif (self::$type === 'memcache') {
      try {
        $stats = $this->obj->getStats();
        return is_array($stats) && count($stats) > 0;
      } catch (Exception $e) {
        return false;
      }
    } elseif (self::$type === 'apc') {
      return function_exists('\\apcu_store');
    }

    return false;
  }


  /**
   * Checks whether a valid cache exists for the given item.
   *
   * @param string     $key The name of the item
   * @param null|int|string $ttl  The time-to-live value
   * @return bool
   */
  public function hasRaw($key): bool
  {
    // Locks must always be read live: a cached "locked" would deadlock the process
    $isLock = str_starts_with((string) $key, 'lock' . self::$sep);
    if (!$isLock && ($hit = $this->localRead($key))) {
      return (bool) $hit['has'];
    }

    if (self::$type) {
      switch (self::$type) {
        case 'apc':
          return (bool) call_user_func('\\apcu_exists', $key);
        case 'redis':
          return (bool) $this->obj->exists($key);
        case 'memcache':
          return (bool) $this->obj->get($key);
        case 'files':
          return is_file(self::_file($key, $this->path));
      }
    }

    return false;
  }


  public function has($key): bool
  {
    $t = $this->info($key);
    if (!$t || empty($t['version'])) {
      return false;
    }

    $newKey = "{$key}" . self::$sep . "{$t['version']}";
    if ($this->hasRaw($newKey)) {
      return true;
    }

    // Drop the stale local entries only; backend cleanup belongs to deleteByIndex()/deleteAll()
    $this->localForget($key, $newKey, "{$key}" . self::$sep . "__info");
    return false;
  }

  /**
   * Deletes all the cache from the given path or globally if none is given.
   *
   * @param string|null $st The path of the items to delete
   *
   * @return bool|int
   */
  public function deleteAll(?string $start = null): int
  {
    if (!self::$type) {
      return 0;
    }

    if (empty($start) || ($start === '*')) {
      $this->localCache = [];
      if (self::$type === 'apc') {
        return call_user_func('\\apcu_clear_cache');
      } elseif (self::$type === 'redis') {
        return $this->obj->flushDB(true);
      } elseif (self::$type === 'memcache') {
        return $this->obj->flush();
      } elseif (self::$type === 'files') {
        return $this->obj->delete($this->path, true);
      }
    }

    $st = rtrim(trim((string) $start), '*') . '*';
    $count = 0;
    foreach ($this->find($st) as $keys) {
      if ($this->deleteRaw(...$keys)) {
        $count += count($keys);
      }
    }

    $prefix = rtrim(trim((string) $start), '*');
    foreach (array_keys($this->localCache) as $k) {
      if (($prefix === '') || str_starts_with($k, $prefix)) {
        unset($this->localCache[$k]);
      }
    }

    return $count;
  }


  /**
   * Deletes all the cache globally.
   *
   * @return self
   */
  public function clear(): bool
  {
    return (bool) $this->deleteAll();
  }


  public function isSame(string $key, mixed $data): bool
  {
    $hash = self::makeHash($data);
    return $hash === $this->hash($key);
  }


  /**
   * Checks whether or not the given item is more recent than the given timestamp.
   *
   * @param string   $key The name of the item
   * @param null|int $time The timestamp to which the item's timestamp will be compared
   * @return bool
   */
  public function isAfter(string $key, int $time): bool
  {
    if ($r = $this->getRaw($key)) {
      if (is_array($r) && isset($r['_bbn_cache'])) {
        return $r['timestamp'] > $time;
      }
    }

    return true;
  }


  /**
   * Backend read only, no local cache involved.
   */
  private function fetchRaw(string $key): mixed
  {
    if (!isset(self::$type)) {
      throw new Exception(X::_("The cache engine is not set"));
    }

    switch (self::$type) {
      case 'apc':
        if (!function_exists('\\apcu_exists')) {
          throw new Exception(X::_("The APC extension doesn't seem to be installed"));
        }
        if (call_user_func('\\apcu_exists', $key)) {
          try {
            return call_user_func('\\apcu_fetch', $key);
          } catch (Exception $e) {
            return null;
          }
        }
        return null;

      case 'redis':
        try {
          $tmp = $this->obj->get($key);
        } catch (Exception $e) {
          return null;
        }
        return $tmp ? unserialize($tmp) : null;

      case 'memcache':
        try {
          $tmp = $this->obj->get($key);
          $rc = $this->obj->getResultCode();
        } catch (Exception $e) {
          $this->log(X::_("Error while fetching cache for key %s: %s", $key, $e->getMessage()));
          return null;
        }
        return ($rc === \Memcached::RES_SUCCESS) ? unserialize($tmp) : null;

      case 'files':
        $file = self::_file($key, $this->path);
        if ($this->obj->isFile($file)) {
          $tmp = $this->obj->getContents($file);
          if ($tmp !== false) {
            return unserialize($tmp);
          }
        }
        return null;
    }

    return null;
  }

  /**
   * Returns the cache object (array) as stored.
   *
   * @param string $key The name of the item
   * @param int    $ttl  The cache length
   * @return null|array
   */
  private function getRaw(string $key, bool $fromLocal = true): mixed
  {
      if ($fromLocal && ($hit = $this->localRead($key))) {
        return $hit['value'];
      }

      return $this->fetchRaw($key);
  }

  /**
   * Returns the cache value, false otherwise.
   *
   * @param string $key The name of the item
   * @param mixed  $notFoundValue What to return if the value is not found
   * @return mixed
   */
  public function get($key, $notFoundValue = null): mixed
  {
    if ($notFoundValue && \is_int($notFoundValue)) {
      throw new Exception(X::_("The not found value shouldn't be an integer, you must have forgotten to unset the ttl parameter on get"));
    }

    $info = $this->info($key);
    if (!$info || empty($info['version']) || !isset($info['expire'])) {
      return $notFoundValue;
    }

    if ($info['expire'] <= microtime(true)) {
      $this->delete($key);
      return $notFoundValue;
    }

    $payloadKey = "{$key}" . self::$sep . "{$info['version']}";

    if ($hit = $this->localRead($payloadKey)) {
      return $hit['has'] ? $hit['value'] : $notFoundValue;
    }

    $value = $this->getRaw($payloadKey);

    // Only pay for the existence probe when the value is null (cached null vs. absent key)
    if (($value === null) && !$this->hasRaw($payloadKey)) {
      $this->delete($key);
      return $notFoundValue;
    }

    // The local cache is written only with the FINAL (versioned) backend key
    $this->localWrite($payloadKey, $value, self::LOCAL_CACHE_LENGTH);
    return $value ?? $notFoundValue;
  }

  /**
   * Removes the given item from the cache.
   *
   * @param string $key The name of the item
   * @return bool
   */
  public function delete($key): bool
  {
    if (!$this->setLock($key)) {
      return false;
    }

    try {
      $sep = self::$sep;
      $info = $this->info($key);
      if (!$info || empty($info['version'])) {
        // Best effort cleanup of dangling info key
        $this->deleteRaw("{$key}{$sep}__info");
        return false;
      }

      $payloadKey = "{$key}{$sep}{$info['version']}";
      $infoKey = "{$key}{$sep}__info";
      $resPayload = $this->deleteRaw($payloadKey);
      $resInfo = $this->deleteRaw($infoKey);
      $this->removeKey($key);
      return (bool) ($resPayload || $resInfo);
    } catch (Exception $e) {
      $this->log(X::_("Error while setting cache for key %s: %s", $key, $e->getMessage()));
      return false;
    } finally {
      $this->releaseLock($key);
    }
  }


  /**
   * Removes the given item from the cache.
   *
   * @param string ...$keys The names of the items
   * @return bool
   */
  public function deleteRaw(...$keys): bool
  {
    if (is_array($keys[0])) {
      $keys = $keys[0];
    }

    if (empty($keys)) {
      return false;
    }

    $ret = false;

    if (self::$type) {
      switch (self::$type) {
        case 'apc':
          $ret = call_user_func('\\apcu_delete', $keys);
          break;
        case 'redis':
          $res = $this->obj->del(...$keys);
          $ret = $res;
          break;
        case 'memcache':
          $ret = $this->obj->delete($keys);
          break;
        case 'files':
          $num = 0;
          foreach ($keys as $key) {
            $file = self::_file($key, $this->path);
            if ($this->obj->isFile($file) && $this->obj->delete($file)) {
              $num++;
            }
          }

          $ret = (bool) $num;
          break;
      }

    }

    $this->localForget(...$keys);
    return $ret;
  }

  public function clearLocalCache(): void
  {
    $this->localCache = [];
  }


  public function setRaw($key, $val, $ttl): bool
  {
    $ret = false;
    if (self::$type) {
      if ($this->isRecording) {
        $this->recorded[] = [
          'key' => $key,
          'val' => $val,
          'ttl' => $ttl
        ];
      }
      switch (self::$type) {
        case 'apc':
          if (!function_exists('\\apcu_store')) {
            throw new Exception(X::_("The APC extension doesn't seem to be installed"));
          }

          $ret = call_user_func('\\apcu_store', $key, $val, $ttl ?: self::$max_ttl);
          break;
        case 'redis':
          if ($this->obj->set($key, serialize($val), ['ex' => $ttl ?: self::$max_ttl])) {
            $ret = true;
          }
          break;
        case 'memcache':
          $ret = $this->obj->set(
            $key,
            serialize($val),
            $ttl ?: self::$max_ttl
          );
          break;
        case 'files':
          $file = self::_file($key, $this->path);
          if ($this->obj->createPath(X::dirname($file))) {
            if ($this->obj->putContents($file, serialize($val))) {
              $ret = true;
            }
          }

          break;
      }

      $this->localForget($key);
    }

    return $ret;
  }

  /**
   * Stores the given value in the cache for as long as says the TTL.
   *
   * @param string $key The name of the item
   * @param mixed  $val  The value to be stored in the cache
   * @param int    $ttl  The length in seconds during which the value will be considered as valid
   * @param int    $num  The number of retries
   * @return bool Returns true in case of success false otherwise
   */
  public function set($key, $val, $ttl = null, $num = 0): bool
  {
    $res = false;
    if ($isFree = $this->setLock($key)) {
      try {
        $res = (bool) $this->commit($key, $val, $ttl);
      } catch (Exception $e) {
        $this->log(X::_("Error while setting cache for key %s: %s", $key, $e->getMessage()));
      } finally {
        $this->releaseLock($key);
      }
    }

    if (!$isFree && ($num < self::$max_wait)) {
      usleep(10000);
      return $this->set($key, $val, $ttl, $num + 1);
    }

    return $res;
  }

  /**
   * Returns the cache for the given item, but if expired or absent creates it before by running the provided function.
   *
   * @param callable $fn   The function which returns the value for the cache
   * @param string   $key The name of the item
   * @param int      $ttl  The cache length
   *
   * @return mixed
   * @throws Exception
   */
  public function getSet(callable $fn, string $key, int $ttl = 0, $timeout = 2): mixed
  {
    $end = microtime(true) + $timeout;
    while (microtime(true) < $end) {
      $existing = $this->get($key, null);
      if (($existing !== null) || $this->has($key)) {
        return $existing;
      }

      if ($this->setLock($key, $timeout)) {
        try {
          // Double-check after lock acquisition
          $existing = $this->get($key, null);
          if (($existing !== null) || $this->has($key)) {
            return $existing;
          }

          $data = $fn();
          $this->commit($key, $data, $ttl);
          return $data;
        } catch (Exception $e) {
          $this->log(X::_("Error while building cache for key %s: %s", $key, $e->getMessage()));
          return null;
        } finally {
          $this->releaseLock($key);
        }
      }

      usleep(10000);
    }

    $this->log(X::_("Max attempts reached while trying to get cache for key %s", $key));
    return null;
  }


  public function info(string $key): ?array
  {
    $infoKey = "{$key}" . self::$sep . "__info";
    if ($hit = $this->localRead($infoKey)) {
      return is_array($hit['value']) ? $hit['value'] : null;
    }

    $info = $this->fetchRaw($infoKey);
    $this->localWrite($infoKey, $info, self::LOCAL_INFO_LENGTH); // drop if you want strictly get/set only
    return is_array($info) ? $info : null;
  }

  /**
   * Returns the hash of the given item.
   *
   * @param string $key The name of the item
   * @return null|string
   */
  public function hash($key): ?string
  {
    if ($r = $this->info($key)) {
      return $r['hash'] ?? null;
    }

    return null;
  }

  /**
   * Returns the timestamp of the given item.
   *
   * @param string $key The name of the item
   * @return null|int
   */
  public function timestamp($key): ?int
  {
    if ($r = $this->info($key)) {
      return $r['timestamp'] ?? null;
    }

    return null;
  }

  public function expire($key): ?float
  {
    if ($r = $this->info($key)) {
      return $r['expire'] ?? null;
    }

    return null;
  }

  public function latest($key): ?string
  {
    if ($r = $this->info($key)) {
      return $r['version'] ?? null;
    }

    return null;
  }

  /**
   * Checks if the value of the item corresponds to the given hash.
   *
   * @param string $key The name of the item
   * @param string $hash A MD5 hash to compare with
   * @return bool Returns true if the hashes are different, false otherwise
   */
  public function isChanged(string $key, $value): bool
  {
    return self::makeHash($value) !== $this->hash($key);
  }


  /**
   * Returns the cache value, false otherwise.
   *
   * @param string $key The name of the item
   * @param int    $ttl  The cache length
   * @return mixed
   */
  public function getFull(string $key, bool $local = true): ?array
  {
    $info = $this->info($key);
    if (!$info || empty($info['version']) || !isset($info['expire'])) {
      return null;
    }

    if ($info['expire'] <= microtime(true)) {
      $this->delete($key);
      return null;
    }

    $payloadKey = "{$key}" . self::$sep . "{$info['version']}";

    if ($local && ($hit = $this->localRead($payloadKey))) {
      return $hit ?: null;
    }

    return $this->getRaw($payloadKey);
  }


  /**
   * @return array|null
   */
  public function stat()
  {
    if (self::$type) {
      switch (self::$type) {
        case 'apc':
          return call_user_func('\\apcu_cache_info');
        case 'memcache':
          return $this->obj->getStats();
        case 'files':
          return $this->obj->getFiles($this->path);
      }
    }

    return null;
  }


  /**
   * @param string $dir
   * @return array
   */
  public function items(?string $dir = null): array
  {
    if (self::$type) {
      $emptyDir = empty($dir);
      $sep = self::$sep;
      switch (self::$type) {
        case 'apc':
          $all = call_user_func('\\apcu_cache_info');
          $list = [];
          foreach ($all['cache_list'] as $a) {
            array_push($list, $a['info']);
          }

          return $list;

        case 'redis':
          $list = [];
          $arr_keys = $this->getKeys($dir ?: '');
          foreach ($arr_keys as $str_key) {
            $list[] = $dir ? $dir . $sep . $str_key : $str_key;
          }

          return $list;

        case 'memcache':
          $list = [];
          $arr = $this->getAllKeysMemCache();
          foreach ($arr as $key) {
            if ($emptyDir || (mb_strpos($key, $dir) === 0)) {
              $list[] = $key;
            }
          }

          sort($list);
          return $list;

        case 'files':
          $cache =& $this;
          $list = array_filter(
            array_map(
              function ($a) use ($dir) {
                return ($dir ? "$dir/" : '') . X::basename($a, '.bbn.cache');
              },
              $this->obj->getFiles($this->path . ($dir ? "/$dir" : ''))
            ),
            function ($a) use ($cache) {
              // Only gives valid cache
              return $cache->has($a);
            }
          );
          $dirs = $this->obj->getDirs($this->path . ($dir ? "/$dir" : ''));
          if (count($dirs)) {
            foreach ($dirs as $d) {
              $res = $this->items($dir ? $dir . self::$sep . X::basename($d) : X::basename($d));
              foreach ($res as $r) {
                array_push($list, $r);
              }
            }
          }

          return $list;
      }
    }

    return [];
  }


  public function getMultiple($keys, $default = null): Traversable|array
  {
    if (!is_iterable($keys)) {
      throw new Exception("Keys must be iterable");
    }

    $res = [];
    foreach ($keys as $k) {
      $res[$k] = $this->has($k) ? $this->get($k) : $default;
    }

    return $res;
  }


  public function setMultiple($values, $ttl = null, array &$hashes = []): bool
  {
    $mvc = Mvc::getInstance();
    $sep = $this->getSeparator();
    $rootIndexes = $this->getKeys('');
    $keys = [];
    $todo = [];
    $keysCache = [];
    $nowSec = time();
    $now = microtime(true);
    $next = "{$nowSec}|1";
    $ttl = self::ttl($ttl);
    $realTtl = $ttl ?: self::$max_ttl;
    $mvc->getTimer()->start("cache_multiple_prepare");
    foreach ($values as $key => $val) {
      $bits = X::split($key, $sep);
      if (!count($bits)) {
        continue;
      }

      $rootChild = $bits[0];
      if (!in_array($rootChild, $rootIndexes, true)) {
        $rootIndexes[] = $rootChild;
        $keys['__keys'] = $rootIndexes;
      }

      while (count($bits) > 1) {
        $child = array_pop($bits);
        $cur = X::join($bits, $sep);
        $indexes = $keysCache[$cur] ?? $this->getKeys($cur);
        $keysCache[$cur] ??= $indexes;

        if (!in_array($child, $indexes, true)) {
          $indexes[] = $child;
          $keysCache[$cur] = $indexes;
          $indexKey = $cur . $sep . '__keys';
          $keys[$indexKey] = $indexes;
        }
      }

      $infoKey = "{$key}{$sep}__info";
      $hash = self::makeHash($val);
      $num = 0;
      $payloadKey = "{$key}{$sep}{$next}";
      $hashes[$key] = $hash;
      $info = [
        'num' => $num + 1,
        'hash' => $hash,
        'timestamp' => $now,
        'expire' => $now + $realTtl,
        'ttl' => $ttl,
        'version' => $next
      ];
      $todo[$payloadKey] = serialize($val);
      $todo[$infoKey] = serialize($info);
    }
    $mvc->getTimer()->stop("cache_multiple_prepare");
    $mvc->getTimer()->start("cache_multiple_serialize");
    foreach ($keys as $k => $v) {
      $todo[$k] = serialize($v);
    }
    $mvc->getTimer()->stop("cache_multiple_serialize");
    $mvc->getTimer()->start("cache_multiple_write");
    if (self::$type === 'redis') {
      $this->obj->multi(\Redis::PIPELINE);
      while (count($todo)) {
        $batch = array_splice($todo, 0, 10000);
        $this->obj->mSet($batch);
      }

      $res = (bool) $this->obj->exec();
    } else {
      foreach ($todo as $k => $v) {
        $this->setRaw($k, unserialize($v), 0);
      }

      $res = true;
    }
    $mvc->getTimer()->stop("cache_multiple_write");
    return $res;
  }


  public function deleteMultiple($keys): bool
  {
    $sep = self::$sep;
    $all = [];
    foreach ($keys as $key) {
      if ($info = $this->info($key)) {
        $all[] = "{$key}{$sep}{$info['version']}";
        $all[] = "{$key}{$sep}__info";
        $all[] = $key;
      }
    }

    return $this->deleteRaw($all) ? true : false;
  }

  public function deleteLocalCache(string ...$keys): bool
  {
    if (empty($keys)) {
      return false;
    }

    $ret = false;
    foreach ($keys as $k) {
      if (array_key_exists($k, $this->localCache)) {
        unset($this->localCache[$k]);
        $ret = true;
      }
    }

    return $ret;
  }

  public function getAnew(string $key, $notFoundValue = null): mixed
  {
    $sep = self::$sep;
    if ($hit = $this->localRead("{$key}{$sep}__info")) {
      $info = $hit['value'];
      if (is_array($info) && !empty($info['version'])) {
        $this->localForget("{$key}{$sep}__info", "{$key}{$sep}{$info['version']}", $key);
      }
    }

    return $this->get($key, $notFoundValue);
  }

  public function browse(string $path = ''): array
  {
    if (self::$type) {
      switch (self::$type) {
        case 'apc':
          $all = call_user_func('\\apcu_cache_info');
          $list = [];
          foreach ($all['cache_list'] as $a) {
            array_push($list, $a['info']);
          }

          return $list;
        case 'redis':
          $keys = $this->getKeys($path);
          $list = [];
          $done = [];
          foreach ($keys as $i => $k) {
            $bits = X::split($k, self::$sep);
            $idx = 0;
            if (empty($path)) {
              $name = $bits[0];
            } elseif (mb_strpos($k, $path) === 0) {
              $idx = count(X::split(trim($path, self::$sep), self::$sep));
              $name = $bits[$idx];
            } else {
              continue;
            }

            if ($name) {
              $fullName = trim(trim($path, self::$sep) . self::$sep . $name, self::$sep);
              $num = 0;
              if ($isFolder = $k !== $fullName) {
                $num++;
                $name .= self::$sep;
                $fullName .= self::$sep;
              }
              if (in_array($name, $done)) {
                continue;
              }

              $done[] = $name;
              if ($isFolder) {
                $subdone = [];
                $num += $isFolder ? count(array_filter(
                  $keys,
                  function ($a, $j) use ($i, $fullName, $idx, &$subdone) {
                    if (($i !== $j) && (strpos($a, $fullName) === 0)) {
                      $bits = X::split($a, self::$sep);
                      $subname = $bits[$idx + 1];
                      if (!in_array($subname, $subdone)) {
                        $subdone[] = $subname;
                        return true;
                      }
                    }

                    return false;
                  },
                  ARRAY_FILTER_USE_BOTH
                )) : 0;
              }

              $list[] = [
                'text' => $name,
                'key' => $k,
                'nodePath' => $fullName,
                'items' => [],
                'num' => $num,
                'path' => array_slice(X::split($fullName, self::$sep), 0, -1),
                'folder' => $isFolder
              ];
            }
          }

          return $list;
        case 'memcache':
          $keys = $this->getAllKeysMemCache();
          $list = [];
          $done = [];
          foreach ($keys as $i => $k) {
            $bits = X::split($k, self::$sep);
            $idx = 0;
            if (empty($path)) {
              $name = $bits[0];
            } elseif (mb_strpos($k, $path) === 0) {
              $idx = count(X::split(trim($path, self::$sep), self::$sep));
              $name = $bits[$idx];
            } else {
              continue;
            }

            if ($name) {
              $fullName = trim(trim($path, self::$sep) . self::$sep . $name, self::$sep);
              $num = 0;
              if ($isFolder = $k !== $fullName) {
                $num++;
                $name .= self::$sep;
                $fullName .= self::$sep;
              }
              if (in_array($name, $done)) {
                continue;
              }

              $done[] = $name;
              if ($isFolder) {
                $subdone = [];
                $num += $isFolder ? count(array_filter(
                  $keys,
                  function ($a, $j) use ($i, $fullName, $idx, &$subdone) {
                    if (($i !== $j) && (strpos($a, $fullName) === 0)) {
                      $bits = X::split($a, self::$sep);
                      $subname = $bits[$idx + 1];
                      if (!in_array($subname, $subdone)) {
                        $subdone[] = $subname;
                        return true;
                      }
                    }

                    return false;
                  },
                  ARRAY_FILTER_USE_BOTH
                )) : 0;
              }

              $list[] = [
                'text' => $name,
                'key' => $k,
                'nodePath' => $fullName,
                'items' => [],
                'num' => $num,
                'path' => X::split(dirname($fullName), self::$sep),
                'folder' => $isFolder
              ];
            }
          }

          return $list;
        case 'files':
          $this->obj->cd($this->path);
          $content = $this->obj->getFiles($path ? "/$path" : '', true);
          $all = [];
          if (!empty($content)) {
            foreach ($content as $nodePath) {
              $arr = X::split($nodePath, '/');
              $element = array_last($arr);
              $ele = [
                'text' => $element,
                //'path' => [],
                'nodePath' => $nodePath,
                'items' => [],
                'num' => $this->obj->isDir($nodePath) ? count($this->obj->getFiles($nodePath, true)) : 0,
                'folder' => $this->obj->isDir($nodePath)
              ];


              if ($this->obj->isDir($nodePath)) {
                $paths = $element !== $nodePath ? X::split($nodePath, '/') : [];
                $ele['path'] = count($paths) ? array_splice($paths, 0, count($paths) - 1) : $paths;
              }

              array_push($all, $ele);
            }
          }

          $this->obj->back();
          return $this->obj->getFiles($this->path . ($path ? "/$path" : ''));
      }
    }

    return [];
  }

  protected function commit($key, $val, $ttl): ?string
  {
    $this->addKey($key);
    $ttl = self::ttl($ttl);
    $realTtl = $ttl ?: self::$max_ttl;
    $sep = self::$sep;
    $infoKey = "{$key}{$sep}__info";
    $current = $this->getRaw($infoKey);
    $hash = self::makeHash($val);
    $nowSec = time();
    $now = microtime(true);
    $next = "{$nowSec}|1";
    $oldVersion = null;
    $num = 0;
    if ($current) {
      $num = (int) ($current['num'] ?? 0);
      if (($current['hash'] ?? null) === $hash && !empty($current['version'])) {
        // Same value, keep same version but refresh actual payload TTL too
        $next = $current['version'];
      } else {
        $oldVersion = $current['version'] ?? null;
        if ($oldVersion) {
          [$oldTime, $oldNum] = X::split($oldVersion, '|');
          $versionNum = ((int) $oldNum) + (($oldTime == $nowSec) ? 1 : 0);
          $next = "{$nowSec}|{$versionNum}";
        }
      }

      $num = $current['num'];
    }

    $payloadKey = "{$key}{$sep}{$next}";
    $info = [
      'num' => $num + 1,
      'hash' => $hash,
      'timestamp' => $now,
      'expire' => $now + $realTtl,
      'ttl' => $ttl,
      'version' => $next
    ];

    // Always write payload so TTL stays in sync with metadata
    if (!$this->setRaw($payloadKey, $val, $ttl)) {
      return null;
    }

    if (!$this->setRaw($infoKey, $info, 0)) {
      return null;
    }

    if ($oldVersion && ($oldVersion !== $next)) {
      $this->deleteRaw("{$key}{$sep}{$oldVersion}");
    }

    return $next;
  }

  protected function getLockKey(string $key): string
  {
    $sep = self::$sep;
    return "lock{$sep}{$key}";
  }

  public function hasLock($key): bool
  {
    return $this->hasRaw($this->getLockKey($key));
  }

  public function startRecording(): void
  {
    $this->isRecording = true;
    $this->recorded = [];
  }

  public function stopRecording(): array
  {
    $this->isRecording = false;
    $recorded = $this->recorded;
    $this->recorded = [];
    return $recorded;
  }

  /**
   * @param string $pattern
   * @return Generator
   */
  public function find(?string $pattern): Generator
  {
    if (self::$type) {
      $emptyDir = empty($pattern);
      switch (self::$type) {
        case 'apc':
          $all = call_user_func('\\apcu_cache_info');
          $list = [];
          foreach ($all['cache_list'] as $a) {
            array_push($list, $a['info']);
          }

          return $list;

        case 'redis':
          $list = [];
          $it = null;
          $prefixLength = strlen($this->prefix);
          do {
            $currentList = [];
            // Scan for some keys
            $arr_keys = $pattern ? $this->obj->scan($it, $this->prefix . $pattern . '*') : $this->obj->scan($it);

            // Redis may return empty results, so protect against that
            if (!empty($arr_keys)) {
              foreach ($arr_keys as $str_key) {
                $currentList[] = mb_substr($str_key, $prefixLength);
              }
            }
            yield $currentList;
            array_push($list, ...$currentList);
          } while ($it > 0);

          return $list;

        case 'memcache':
          $list = [];
          $arr = $this->getAllKeysMemCache();
          foreach ($arr as $key) {
            if ($emptyDir || (mb_strpos($key, $pattern) === 0)) {
              $list[] = $key;
            }
          }

          sort($list);
          return $list;

        case 'files':
          $cache =& $this;
          $list = array_filter(
            array_map(
              function ($a) use ($pattern) {
                return ($pattern ? "$pattern/" : '') . X::basename($a, '.bbn.cache');
              },
              $this->obj->getFiles($this->path . ($pattern ? "/$pattern" : ''))
            ),
            function ($a) use ($cache) {
              // Only gives valid cache
              return $cache->has($a);
            }
          );
          $dirs = $this->obj->getDirs($this->path . ($pattern ? "/$pattern" : ''));
          if (count($dirs)) {
            foreach ($dirs as $d) {
              $res = $this->items($pattern ? $pattern . self::$sep . X::basename($d) : X::basename($d));
              foreach ($res as $r) {
                array_push($list, $r);
              }
            }
          }

          return $list;
      }
    }

    return [];
  }


  protected function setLock($key, $length = 2): bool
  {
    $lockKey = $this->getLockKey($key);
    switch (self::$type) {
      case 'apc':
        if (!function_exists('\\apcu_add')) {
          throw new Exception(X::_("The APC extension doesn't seem to be installed"));
        }

        return call_user_func('\\apcu_add', $lockKey, '1', $length);

      case 'redis':
        $token = bin2hex(random_bytes(16));

        $ok = $this->obj->set($lockKey, $token, ['nx', 'ex' => $length]);
        if ($ok) {
          $this->locks[$lockKey] = $token;
          return true;
        }

        return false;

      case 'memcache':
        return $this->obj->add($lockKey, '1', $length);

      case 'files':
        // Best effort only, not truly atomic across processes
        if ($this->hasRaw($lockKey)) {
          return false;
        }

        return $this->setRaw($lockKey, '1', $length);
    }

    return false;
  }

  protected function releaseLock($key): bool
  {
    $lockKey = $this->getLockKey($key);
    switch (self::$type) {
      case 'redis':
        if (isset($this->locks[$lockKey])) {
          $token = $this->locks[$lockKey];
          $script = '
            if redis.call("get", KEYS[1]) == ARGV[1] then
              return redis.call("del", KEYS[1])
            else
              return 0
            end
          ';
          $result = $this->obj->eval($script, [$lockKey, $token], 1);
          unset($this->locks[$lockKey]);
          return $result === 1;
        }
        return false;
      default:
        return $this->deleteRaw($lockKey);
    }

    return $this->deleteRaw($lockKey);
  }

  protected function getKeys(string $path = ''): array
  {
    $sep = $this->getSeparator();
    $indexKey = $path === '' ? '__keys' : $path . $sep . '__keys';
    if ($hit = $this->localRead($indexKey)) {
      return is_array($hit['value']) ? $hit['value'] : [];
    }

    $keys = $this->fetchRaw($indexKey) ?: [];
    $this->localWrite($indexKey, $keys, self::LOCAL_INFO_LENGTH); // drop if you want strictly get/set only
    return $keys;
  }

  protected function deleteKeysIndex(string $path = ''): bool
  {
    $sep = $this->getSeparator();
    $indexKey = $path === '' ? '__keys' : $path . $sep . '__keys';
    return $this->deleteRaw($indexKey);
  }

  protected function addKey(string $key): void
  {
    $sep = $this->getSeparator();
    $bits = X::split($key, $sep);

    if (!count($bits)) {
      return;
    }

    $rootChild = $bits[0];
    $rootIndexes = $this->getKeys('');
    if (!in_array($rootChild, $rootIndexes, true)) {
      $rootIndexes[] = $rootChild;
      $this->setRaw('__keys', $rootIndexes, 0);
    }

    while (count($bits) > 1) {
      $child = array_pop($bits);
      $cur = X::join($bits, $sep);
      $indexes = $this->getKeys($cur);

      if (!in_array($child, $indexes, true)) {
        $indexes[] = $child;
        $indexKey = $cur . $sep . '__keys';
        $this->setRaw($indexKey, $indexes, 0);
      }
    }
  }

  protected function removeKey(string $key): void
  {
    $sep = $this->getSeparator();
    $bits = X::split($key, $sep);

    if (!count($bits)) {
      return;
    }

    $fullBits = $bits;
    while (count($bits) > 1) {
      $child = array_pop($bits);
      $cur = X::join($bits, $sep);
      $indexes = $this->getKeys($cur);

      $pos = array_search($child, $indexes, true);
      if ($pos !== false) {
        array_splice($indexes, $pos, 1);
        $indexKey = $cur . $sep . '__keys';
        if (count($indexes)) {
          $this->setRaw($indexKey, array_values($indexes), 0);
          break;
        } else {
          $this->deleteRaw($indexKey);
        }
      } else {
        break;
      }
    }

    $rootChild = $fullBits[0];
    $rootIndexes = $this->getKeys('');
    $pos = array_search($rootChild, $rootIndexes, true);
    if ($pos !== false) {
      array_splice($rootIndexes, $pos, 1);
      if (count($rootIndexes)) {
        $this->setRaw('__keys', array_values($rootIndexes), 0);
      } else {
        $this->deleteRaw('__keys');
      }
    }
  }


  public function deleteByIndex(string $path = ''): int
  {
    $sep = $this->getSeparator();
    $count = 0;
    $children = $this->getKeys($path);

    foreach ($children as $child) {
      $fullKey = $path === '' ? $child : $path . $sep . $child;
      $subChildren = $this->getKeys($fullKey);

      if (count($subChildren)) {
        $count += $this->deleteByIndex($fullKey);
        $this->deleteKeysIndex($fullKey);
      }

      if ($this->delete($fullKey)) {
        $count++;
      }
    }

    if ($path === '') {
      $this->deleteKeysIndex('');
    }

    return $count;
  }

  /**
   * Reads a local entry, dropping it if expired. Returns [] on miss.
   */
  protected function localRead(string $key): array
  {
    if (!array_key_exists($key, $this->localCache)) {
      return [];
    }
    $entry = $this->localCache[$key];
    if (microtime(true) >= $entry['expire']) {
      unset($this->localCache[$key]);
      return [];
    }
    return $entry;
  }

  protected function localWrite(string $key, mixed $value, int $length): void
  {
    if (!isset($this->localCache[$key]) && count($this->localCache) >= self::LOCAL_CACHE_MAX) {
      $this->localSweep();
    }
    $this->localCache[$key] = [
      'value'  => $value,
      'has'    => ($value !== null),
      'expire' => microtime(true) + $length
    ];
  }

  protected function localForget(string ...$keys): void
  {
    foreach ($keys as $k) {
      unset($this->localCache[$k]);
    }
  }

  protected function localSweep(): void
  {
    $now = microtime(true);
    foreach ($this->localCache as $k => $e) {
      if ($now >= $e['expire']) {
        unset($this->localCache[$k]);
      }
    }
    while (count($this->localCache) >= self::LOCAL_CACHE_MAX) {
      $oldest = null;
      $oldestAt = PHP_FLOAT_MAX;
      foreach ($this->localCache as $k => $e) {
        if ($e['expire'] < $oldestAt) {
          $oldestAt = $e['expire'];
          $oldest = $k;
        }
      }
      unset($this->localCache[$oldest]);
    }
  }

  /** Metadata keys are short-lived so cross-process writes stay visible quickly. */
  protected function localLengthFor(string $key): int
  {
    if (str_ends_with($key, '__info') || str_ends_with($key, '__keys')) {
      return self::LOCAL_INFO_LENGTH;
    }
    return self::LOCAL_CACHE_LENGTH;
  }

  private function getAllKeysMemCache()
  {
    $allKeys = [];
    $sock = fsockopen($this->host, $this->port, $errno, $errstr);
    if ($sock === false) {
      throw new Exception("Error connection to server {$this->host} on port {$this->port}: ({$errno}) {$errstr}");
    }

    if (fwrite($sock, "stats items\n") === false) {
      throw new Exception("Error writing to socket");
    }

    $slabCounts = [];
    while (($line = fgets($sock)) !== false) {
      $line = trim($line);
      if ($line === 'END') {
        break;
      }

      // STAT items:8:number 3
      if (preg_match('!^STAT items:(\d+):number (\d+)$!', $line, $matches)) {
        $slabCounts[$matches[1]] = (int) $matches[2];
      }
    }

    foreach ($slabCounts as $slabNr => $slabCount) {
      if (fwrite($sock, "lru_crawler metadump {$slabNr}\n") === false) {
        throw new Exception('Error writing to socket');
      }

      $count = 0;
      while (($line = fgets($sock)) !== false) {
        $line = trim($line);
        if ($line === 'END') {
          break;
        }

        // key=foobar exp=1596440293 la=1596439293 cas=8492 fetch=no cls=24 size=14908
        if (preg_match('!^key=(\S+)!', $line, $matches)) {
          $name = urldecode($matches[1]);
          if ($this->has($name)) {
            $allKeys[] = $name;
            $count++;
          }
        }
      }

      //        if ($count !== $slabCount) {
//            throw new Exception("Surprise, got {$count} keys instead of {$slabCount} keys");
//        }
    }

    if (fclose($sock) === false) {
      throw new Exception('Error closing socket');
    }

    return $allKeys;
  }

  /**
   * @param ?string $engine
   * @return int
   */
  private static function _init(?string $engine = null): bool
  {
    if (!isset(self::$instance)) {
      $tmp = false;
      try {
        $tmp = new Cache($engine);
      }
      catch (Exception $e) {
        X::logError($e);
      }

      if ($tmp) {
        self::$is_init = 1;
        self::$instance = $tmp;
      }
    }

    return (bool)self::$instance;
  }


  /**
   * @param string $type
   */
  private static function _set_type(string $type): void
  {
    self::$type = $type;
  }


  private static function _sanitize($st)
  {
    $st = mb_ereg_replace("([^\w\s\d\-_~,;\/\[\]\(\).])", '', $st);
    $st = mb_ereg_replace("([\.]{2,})", '', $st);
    return $st;
  }


  /**
   * @param string $dir
   * @param string $path
   * @param bool   $parent
   * @return string
   */
  private static function _dir(string $dir, string $path, $parent = true): string
  {
    if ($parent) {
      $dir = X::dirname($dir);
    }

    if (empty($dir)) {
      return $path;
    } elseif (Str::sub($dir, -1) === '/') {
      $dir = Str::sub($dir, 0, -1);
    }

    return self::_sanitize(
      str_replace(
        '../',
        '',
        str_replace(
          '\\',
          '/',
          str_replace('//', '/', $path . $dir)
        )
      )
    );
  }

  /**
   * @param string $key
   * @param string $path
   * @return string
   */
  public static function _file(string $key, string $path): string
  {
    return self::_dir($key, $path) . '/' . self::_sanitize(X::basename($key)) . '.bbn.cache';
  }

  private static function setMaxTtl(): void
  {
    self::$max_ttl ??= defined('BBN_MAX_TTL') ? constant('BBN_MAX_TTL') : 90 * 24 * 3600;
  }

  private static function setSeparator(string $sep): void
  {
    self::$sep = $sep;
  }

}
