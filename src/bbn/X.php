<?php

namespace bbn;

use Exception;
use Error;
use InvalidArgumentException;
use Throwable;
use stdClass;
use ZipArchive;
use function dgettext;
use function floatval;
use function array_key_exists;
use function func_get_args;
use function is_string;
use function is_object;
use function is_array;
use function is_resource;
use function get_class;
use function defined;
use function count;
use function sprintf;
use function gettype;

/**
 * A container of tools.
 *
 * @author Thomas Nabet <thomas.nabet@gmail.com>
 * @copyright BBN Solutions
 * @since Apr 4, 2011, 23:23:55 +0000
 * @license   http://opensource.org/licenses/MIT MIT
 * @version 0.2r89
 * @todo Merge the output objects and combine JS strings.
 * @todo Stop to rely only on sqlite and offer file-based or any db-based solution.
 * @todo Look into the check function and divide it
 */


class X
{

  private static $_counters = [];

  private static $_last_curl;

  private static $_cli;

  private static $_textdomain;

  /**
   * @param string $name
   */
  private static function _init_count(string $name = 'num'): void
  {
    if (!isset(self::$_counters[$name])) {
      self::$_counters[$name] = 0;
    }
  }


  /**
   * @param string $name
   * @param int    $i
   */
  public static function increment(string $name = 'num', int $i = 1)
  {
    self::_init_count($name);
    self::$_counters[$name] += $i;
  }


  /**
   * @param string $name
   * @param int    $i
   */
  public static function decrement(string $name = 'num', int $i = 1)
  {
    self::_init_count($name);
    self::$_counters[$name] -= $i;
  }


  /**
   * @param string $name
   * @return mixed
   */
  public static function count(string $name = 'num', bool $delete = false): int
  {
    self::_init_count($name);
    $tmp = self::$_counters[$name];
    if ($delete) {
      unset(self::$_counters[$name]);
    }

    return $tmp;
  }


  /**
   * @param bool $delete
   * @return array
   */
  public static function countAll(bool $delete = false): array
  {
    $tmp = self::$_counters;
    if ($delete) {
      self::$_counters = [];
    }

    return $tmp;
  }


  /**
   * @return string
   */
  public static function tDom(): string
  {
    if (!self::$_textdomain) {
      $td = 'bbn';
      $f = self::dirname(__DIR__) . '/version.txt';
      if (is_file($f)) {
        $td .= file_get_contents($f);
      }

      self::$_textdomain = $td;
    }

    return self::$_textdomain;
  }


  /**
   * @param string $string
   * @return string
   */
  public static function _(string $string): string
  {
    $res = dgettext(X::tDom(), $string);
    $args = func_get_args();
    if (count($args) > 1) {
      array_shift($args);
      return sprintf($res, ...$args);
    }

    return $res;
  }

  /**
   * Returns a microtime with 4 digit after the dot
   *
   * @return void
   */
  public static function microtime(): float
  {
    return round(microtime(true), 4);
  }


  /**
   * Returns true if each string argument is defined as a constant
   *
   * @param string $name
   * @return bool
   */
  public static function isDefined(string $name): bool
  {
    foreach (func_get_args() as $a) {
      if (!is_string($a) || !defined($a)) {
        return false;
      }
    }

    return true;
  }


  /**
   * Saves logs to a file.
   *
   * @param mixed  $st   Item to log.
   * @param string $file Filename, default: "misc".
   * @return void
   */
  public static function log($st, string $file = 'misc'): void
  {
    if (!defined('BBN_DATA_PATH')) {
      return;
    }

    $basePath = rtrim(constant('BBN_DATA_PATH'), '/\\') . '/logs/';

    if (!is_dir($basePath)) {
      return;
    }

    $maxLen = defined('BBN_X_MAX_LOG_FILE')
      ? (int)constant('BBN_X_MAX_LOG_FILE')
      : 1048576;

    $logFile  = $basePath . $file . '.log';
    $oldFile  = $basePath . $file . '.old';
    $lockFile = $basePath . $file . '.lock';

    /*
    * Get the caller.
    *
    * debug_backtrace()[0] is this method itself;
    * [1] normally contains the actual caller.
    */
    $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
    $caller = $backtrace[1] ?? $backtrace[0];
    $dump = self::getDump($st);

    $r = sprintf(
      "[%s]\t%s - line %s%s%s",
      date('d/m/Y H:i:s'),
      $caller['file'] ?? 'unknown',
      $caller['line'] ?? 'unknown',
      $dump,
      PHP_EOL
    );

    // CLI output
    if (PHP_SAPI === 'cli') {
      global $argv;

      if (($argv[2] ?? null) === 'log') {
        echo $dump . PHP_EOL;
      }
    }

    /*
    * Always use the same lock for writing + rotation.
    *
    * Otherwise a process can append while another process is reading,
    * truncating or zipping the files.
    */
    $fp = fopen($lockFile, 'c');

    if (!$fp) {
      // Last-resort logging.
      file_put_contents($logFile, $r, FILE_APPEND);
      return;
    }

    try {
      if (!flock($fp, LOCK_EX)) {
        file_put_contents($logFile, $r, FILE_APPEND);
        return;
      }

      /*
      * filesize() is cached by PHP.
      * Always clear it before checking files modified in this request.
      */
      clearstatcache(true, $logFile);

      $logSize = is_file($logFile) ? filesize($logFile) : 0;

      if (($logSize !== false) && ($logSize >= $maxLen)) {
        /*
        * Move the existing log into .old.
        * copy-and-truncate
        */
        $source = fopen($logFile, 'rb');
        $dest   = fopen($oldFile, 'wb');

        $copied = $source && $dest && stream_copy_to_stream($source, $dest) !== false;
        if ($copied) {
          file_put_contents($logFile, $r);
        }
        else {
          file_put_contents($logFile, $r, FILE_APPEND); // safe fallback
        }

        if ($source) {
          fclose($source);
        }

        if ($dest) {
          fclose($dest);
        }
        /*
        * Important: clear the stat cache after modifying .old.
        */
        clearstatcache(true, $oldFile);
        self::rotateOldLogToZip($file, $maxLen * 10);
      }
      else {
        file_put_contents($logFile, $r, FILE_APPEND);
      }
    }
    finally {
      flock($fp, LOCK_UN);
      fclose($fp);
    }
  }


  /**
   * Handles zipping and rotating zip files for the .old log.
   *
   * Must be called while holding the log lock.
   *
   * @param string $file          Base filename
   * @param int    $zipThreshold  Size at which .old is compressed
   * @return void
   */
  private static function rotateOldLogToZip(
    string $file,
    int $zipThreshold
  ): void
  {
    if (!defined('BBN_DATA_PATH')) {
      return;
    }

    $basePath = rtrim(constant('BBN_DATA_PATH'), '/\\') . '/logs/';
    $oldFile  = $basePath . $file . '.old';

    /*
    * CRITICAL:
    *
    * filesize() uses PHP's stat cache, so without this it may return
    * the size from before the latest append.
    */
    clearstatcache(true, $oldFile);

    if (!is_file($oldFile)) {
      return;
    }

    $size = filesize($oldFile);

    if (($size !== false) && ($size >= $zipThreshold)) {
      self::performZipRotation($basePath, $file, $oldFile);
    }
  }


  /**
   * Compresses the current .old log and rotates existing ZIP archives.
   *
   * Must be called while holding the log lock.
   *
   * @param string $basePath Base logs directory
   * @param string $file     Base filename
   * @param string $oldFile  Full path to .old file
   * @return void
   */
  private static function performZipRotation(
    string $basePath,
    string $file,
    string $oldFile
  ): void
  {
    if (!class_exists(ZipArchive::class)) {
      error_log(
        'Cannot rotate log: ZipArchive extension is not installed'
      );
      return;
    }

    if (!is_file($oldFile)) {
      return;
    }

    $maxZips = 5;

    /*
    * Create the ZIP under a temporary name FIRST.
    *
    * Do not rotate/delete existing ZIPs until we know compression
    * succeeded.
    */
    $tmpZip = $basePath . $file . '-new.zip';

    if (file_exists($tmpZip)) {
      unlink($tmpZip);
    }

    $zip = new ZipArchive();

    $result = $zip->open(
      $tmpZip,
      ZipArchive::CREATE | ZipArchive::OVERWRITE
    );

    if ($result !== true) {
      error_log(
        "Failed to create ZIP archive {$tmpZip}; ZipArchive error: {$result}"
      );
      return;
    }

    /*
    * Store it inside the archive as <file>.log.
    */
    if (!$zip->addFile($oldFile, $file . '.log')) {
      $zip->close();
      @unlink($tmpZip);

      error_log(
        "Failed to add {$oldFile} to ZIP archive"
      );

      return;
    }

    /*
    * close() is what actually finishes writing the ZIP.
    */
    if (!$zip->close()) {
      @unlink($tmpZip);

      error_log(
        "Failed to finalize ZIP archive {$tmpZip}"
      );

      return;
    }

    /*
    * Verify that we really got a ZIP before touching old archives.
    */
    clearstatcache(true, $tmpZip);

    if (!is_file($tmpZip) || !filesize($tmpZip)) {
      @unlink($tmpZip);

      error_log(
        "ZIP archive {$tmpZip} was not created correctly"
      );

      return;
    }

    /*
    * Compression succeeded.
    *
    * Now rotate:
    *
    * file-5.zip -> deleted
    * file-4.zip -> file-5.zip
    * ...
    * file-1.zip -> file-2.zip
    * file-new.zip -> file-1.zip
    */

    $oldestZip = $basePath . $file . '-' . $maxZips . '.zip';

    if (is_file($oldestZip)) {
      if (!unlink($oldestZip)) {
        @unlink($tmpZip);
        error_log("Failed to delete {$oldestZip}");
        return;
      }
    }

    for ($i = $maxZips - 1; $i >= 1; $i--) {
      $src = $basePath . $file . '-' . $i . '.zip';
      $dst = $basePath . $file . '-' . ($i + 1) . '.zip';

      if (is_file($src)) {
        if (!rename($src, $dst)) {
          @unlink($tmpZip);
          error_log("Failed to rotate {$src} to {$dst}");
          return;
        }
      }
    }

    $newZip = $basePath . $file . '-1.zip';

    if (!rename($tmpZip, $newZip)) {
      @unlink($tmpZip);
      error_log("Failed to rename {$tmpZip} to {$newZip}");
      return;
    }

    /*
    * Delete .old ONLY after the completed ZIP has been installed.
    */
    if (!unlink($oldFile)) {
      error_log(
        "ZIP {$newZip} created successfully but could not delete {$oldFile}"
      );
    }

    clearstatcache(true, $oldFile);
  }


  /**
   * Puts the PHP errors into a JSON file.
   *
   * @param int|Exception|Error $errno   The error number, default: 0.
   * @param string              $errstr     The error text.
   * @param ?string             $errfile The file in which the error occurred.
   * @param ?int                $errline The line number where the error occurred.
   * @return void
   */
  public static function logError(int|Exception|Error $errno, string $errstr = '', ?string $errfile = null, ?int $errline = null): void
  {
    // Respect error_reporting level
    if ($errno instanceof \Exception || $errno instanceof \Error) {
        $code = (int)$errno->getCode();
        if (!(error_reporting() & $code)) {
            return;
        }
        $errfile = $errno->getFile();
        $errline = $errno->getLine();
        $errstr  = $errno->getMessage();
        $errno   = $code;
    } else {
        if (!(error_reporting() & $errno)) {
            return;
        }
    }

    // Build backtrace (strip app path prefix for readability)
    $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20);
    foreach ($backtrace as &$b) {
        if (!empty($b['file'])) {
            $b['file'] = str_replace(constant('BBN_APP_PATH'), '', $b['file']);
        }
    }
    unset($b);

    // Generate a unique microtimestamp-based filename component
    [$micro, $tst] = X::split(microtime(), ' ');
    $mic = $tst . substr($micro, 2, -2); // e.g., "1700000000" + "123456"

    $logsDir   = Mvc::getDataPath() . 'logs';
    $bitsDir   = Mvc::getTmpPath() . 'logs/bits';
    $lockFile  = Mvc::getTmpPath() . 'logs/_php_error.lock';
    $summaryFile = $logsDir . '/_php_error.json';

    // Ensure directories exist
    if (!is_dir($bitsDir)) {
        @mkdir($bitsDir, 0777, true);
    }
    if (!is_dir(dirname($lockFile))) {
        @mkdir(dirname($lockFile), 0777, true);
    }

    // --- Step 1: Write the individual error "bit" file ---
    $unitNum = 1;
    $unitFileMask = $bitsDir . '/' . $mic . '-%d.json';
    $fp = null;

    do {
        $unitFile = sprintf($unitFileMask, $unitNum);
        $fp = @fopen($unitFile, 'x'); // exclusive create — fails if exists
        if ($fp === false) {
            $unitNum++;
            // Safety: don't loop forever
            if ($unitNum > 1000) {
                error_log("logError: could not allocate unit file after 1000 attempts");
                return;
            }
        }
    } while ($fp === false);

    $bitData = [
        'errno'     => $errno,
        'errstr'    => $errstr,
        'errfile'   => str_replace(constant('BBN_APP_PATH'), '', (string)$errfile),
        'errline'   => $errline,
        'time'      => $mic,           // full microtimestamp string for ordering
        'backtrace' => $backtrace,
    ];

    fwrite($fp, json_encode($bitData, JSON_UNESCAPED_SLASHES));
    fclose($fp);

    // --- Step 2: Acquire lock and synthesize bits into summary file ---
    self::synthesizeBits($bitsDir, $summaryFile, $lockFile);
}

/**
 * Acquires an exclusive lock, processes all bit files in the bits directory,
 * merges them into the summary JSON, then releases the lock.
 */
private static function synthesizeBits(string $bitsDir, string $summaryFile, string $lockFile): void
{
    // Open (or create) the lock file for exclusive locking
    $lockFp = @fopen($lockFile, 'c'); // 'c' = open/create without truncating
    if ($lockFp === false) {
        error_log("logError: failed to open lock file: " . $lockFile);
        return;
    }

    // Try to acquire exclusive non-blocking lock first
    $acquired = flock($lockFp, LOCK_EX | LOCK_NB);

    if (!$acquired) {
        // Another process holds the lock. 
        // Option A: Just leave the bit file for that process to pick up (preferred).
        // The other process will scan all bits when it finishes.
        fclose($lockFp);
        return;
    }

    try {
        // Write our PID + timestamp into the lock file for stale detection
        fwrite($lockFp, json_encode([
            'pid'      => getmypid(),
            'time'     => time(),
            'hostname' => gethostname(),
        ]));
        fflush($lockFp);

        // Load existing summary (if any)
        $summary = null;
        if (is_file($summaryFile)) {
            $raw = @file_get_contents($summaryFile);
            if ($raw !== false && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['data'], $decoded['order'])) {
                    $summary = $decoded;
                }
            }
        }

        if (!is_array($summary)) {
            $summary = ['data' => [], 'order' => []];
        }

        // Scan all bit files
        $files = scandir($bitsDir);
        if ($files === false) {
            return;
        }

        foreach ($files as $filename) {
            if ($filename === '.' || $filename === '..') {
                continue;
            }
            if (!str_ends_with($filename, '.json')) {
                continue;
            }

            $bitPath = $bitsDir . '/' . $filename;
            $rawBit  = @file_get_contents($bitPath);
            if ($rawBit === false || $rawBit === '') {
                // Empty or unreadable — remove it to avoid reprocessing
                @unlink($bitPath);
                continue;
            }

            $bit = json_decode($rawBit, true);
            if (!is_array($bit) || !isset(
                $bit['errno'], $bit['errstr'], $bit['errfile'], 
                $bit['errline'], $bit['time'], $bit['backtrace']
            )) {
                // Malformed bit — remove it
                @unlink($bitPath);
                continue;
            }

            // Compute a stable hash for deduplication
            $hash = md5(implode('|', [
                (string)$bit['errno'],
                $bit['errstr'],
                $bit['errfile'],
                (string)$bit['errline'],
            ]));

            // Convert microtimestamp to human-readable date
            $timeStr  = $bit['time'];           // e.g., "1700000000123456"
            $unixSecs = (int)substr($timeStr, 0, -6); // first 10 chars ≈ seconds
            $dateStr  = date('Y-m-d H:i:s', $unixSecs);

            if (isset($summary['data'][$hash])) {
                // Update existing entry
                $entry = &$summary['data'][$hash];
                $entry['last_date']   = $dateStr;
                $entry['count']       = ($entry['count'] ?? 0) + 1;
                $entry['backtrace']   = $bit['backtrace']; // latest backtrace

                // Update order: move to most recent position if newer
                $existingTimeKey = null;
                foreach ($summary['order'] as $timeKey => $h) {
                    if ($h === $hash) {
                        $existingTimeKey = $timeKey;
                        break;
                    }
                }

                if ($existingTimeKey !== null && (string)$timeStr > (string)$existingTimeKey) {
                    unset($summary['order'][$existingTimeKey]);
                    $summary['order'][(string)$timeStr] = $hash;
                } elseif ($existingTimeKey === null) {
                    // Hash exists in data but not in order — add it
                    $summary['order'][(string)$timeStr] = $hash;
                }
            } else {
                // New entry
                $summary['data'][$hash] = [
                    'first_date' => $dateStr,
                    'last_date'  => $dateStr,
                    'time'       => (string)$timeStr,
                    'count'      => 1,
                    'type'       => $bit['errno'],
                    'error'      => $bit['errstr'],
                    'file'       => $bit['errfile'],
                    'line'       => $bit['errline'],
                    'backtrace'  => $bit['backtrace'],
                ];
                $summary['order'][(string)$timeStr] = $hash;
            }

            // Remove the bit file — it has been processed
            @unlink($bitPath);
        }

        // Rebuild ordered data array (sorted by time descending)
        krsort($summary['order']);
        $orderedData = [];
        foreach ($summary['order'] as $timeKey => $hash) {
            if (isset($summary['data'][$hash])) {
                $orderedData[$hash] = $summary['data'][$hash];
            }
        }
        $summary['data'] = $orderedData;

        // Write summary atomically: write to temp, then rename
        $tmpSummary = $summaryFile . '.tmp.' . getmypid();
        if (file_put_contents($tmpSummary, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            error_log("logError: failed to write temp summary file");
            @unlink($tmpSummary);
            return;
        }

        // Atomic rename (on POSIX systems)
        if (!rename($tmpSummary, $summaryFile)) {
            error_log("logError: failed to rename temp summary to final");
            @unlink($tmpSummary);
        }

    } catch (\Throwable $e) {
        // Never die() in an error handler — log and continue
        error_log('logError synthesis failed: ' . $e->getMessage());
    } finally {
        // Release lock and close file handle
        flock($lockFp, LOCK_UN);
        fclose($lockFp);

        // Optionally remove the lock file (not strictly necessary with flock)
        @unlink($lockFile);
    }
}

  public static function logException(Throwable $err): void
  {
    self::logError($err);
  }

  public static function percent(float | int $val, float | int $total, int $decimals = 2)
  {
    if (!floatval($total)) {
      $total = 100;
    }

    return round(floatval($val) / floatval($total) * 100, $decimals);
  }

  /**
   * Check if an array or an object has the given property
   *
   * ```php
   *
   * $arr = [
   *  'a' => 1,
   *  'b' => '',
   *  'c' => 0
   *  ];
   *
   * X::hasProp($arr, 'a');
   * // (bool) true
   *
   * X::hasProp($arr, 'b');
   * // (bool) true
   *
   * X::hasProp($arr, 'b', true);
   * // (bool) false
   *
   * X::hasProp($arr, 'c');
   * // (bool) true
   *
   * X::hasProp($arr, 'c', true);
   * // (bool) false
   *
   * X::hasProp($arr, 'd');
   * // (bool) false
   *
   * X::hasProp('string', 'd');
   * // null
   *
   * ```
   *
   * @param array|object $obj
   * @param string       $prop
   * @return boolean|null
   */
  public static function hasProp(array|stdClass $obj, string $prop, bool $check_empty = false): ?bool
  {
    if (is_array($obj)) {
      return array_key_exists($prop, $obj) && (!$check_empty || !empty($obj[$prop]));
    } elseif (is_object($obj)) {
      return property_exists($obj, $prop) && (!$check_empty || !empty($obj->$prop));
    }

    return null;
  }


  /**
   * Check if an array or an object has the given properties
   *
   * ```php
   * $arr = [
   *    'a' => 1,
   *    'b' => '',
   *    'c' => 0
   *  ];
   *
   * X::hasProps($arr, ['a', 'b', 'c']);
   * // (bool) true
   *
   * X::hasProps($arr, ['a', 'b', 'c'], true);
   * // (bool) false
   *
   * * X::hasProps('string', ['a']);
   * // null
   *
   * ```
   *
   * @param array|object $obj
   * @param array        $props
   * @return boolean|null
   */
  public static function hasProps($obj, array $props, bool $check_empty = false): ?bool
  {
    foreach ($props as $p) {
      $test = self::hasProp($obj, $p, $check_empty);
      if ($test === null) {
        return null;
      } elseif (!$test) {
        return false;
      }
    }

    return true;
  }


  /**
   * Check if an array or an object has the given property.
   *
   * ```php
   * $arr = [
   *    'a' => ['d' => [], 'e'],
   *    'b' => 'g',
   *    'c' => 0
   *  ];
   *
   * X::hasDeepProp($arr, ['a']);
   * // (bool) true
   *
   * X::hasDeepProp($arr, ['a'], true);
   * // (bool) true
   *
   * X::hasDeepProp($arr, ['a', 'd']);
   * // (bool) true
   *
   * X::hasDeepProp($arr, ['a', 'd'], true);
   * // (bool) false
   *
   * X::hasDeepProp($arr, ['a', 'e']);
   * // (bool) false
   *
   * X::hasDeepProp($arr, ['b']);
   * // (bool) true
   *
   * X::hasDeepProp($arr, ['b'], true);
   * // (bool) true
   *
   * X::hasDeepProp($arr, ['b', 'g']);
   * // (bool) false
   *
   * X::hasDeepProp($arr, ['c']);
   * // (bool) true
   *
   * X::hasDeepProp($arr, ['c'], true);
   * // (bool) false
   *
   * ```
   *
   * @param array|object $obj
   * @param array $prop_path
   * @param bool $check_empty
   * @return boolean|null
   */
  public static function hasDeepProp(
    $obj,
    array $prop_path,
    bool $check_empty = false
  ): ?bool {
    $o = &$obj;
    foreach ($prop_path as $p) {
      if (is_array($o)) {
        if (!array_key_exists($p, $o)) {
          return false;
        }

        if ($check_empty && !$o[$p]) {
          return false;
        }

        $o = &$o[$p];
      } elseif (is_object($o)) {
        if (!property_exists($o, $p)) {
          return false;
        }

        if ($check_empty && !$o->$p) {
          return false;
        }

        $o = &$o->$p;
      } else {
        return false;
      }
    }

    return true;
  }


  /**
   *
   * ```php
   *
   * X::makeStoragePath('foo/bar', 'd/m/Y');
   * // (string) "/foo/bar/27/06/2021/1/"
   *
   *  X::makeStoragePath('foo/bar');
   * // (string) "/foo/bar/2021/06/27/1/"
   *
   * X::makeStoragePath('foo/bar', 'Y/m/d', 1); // path contains a "1" dir which contains 2 dirs or files
   * // (string) "/foo/bar/2021/06/27/2/"
   *
   * ```
   * @param string $path
   * @param string $format
   * @param int $max
   * @return string|null
   */
  public static function makeStoragePath(
    string $path,
    string $format = 'Y/m/d',
    int $max = 100
  ): ?string {
    if (empty($format)) {
      $format = 'Y/m/d';
    }

    if (!$max) {
      $max = 100;
    }

    // One dir per $format
    $spath = date($format);
    if ($spath) {
      $path = $path . (Str::sub($path, -1) === '/' ? '' : '/') . $spath;
      clearstatcache();
      if (!is_dir($path)) {
        @mkdir($path, 0777, true);
      }

      if (is_dir($path)) {
        $dirs = X::filter(scandir($path), fn($a) => ($a !== '.') && ($a !== '..') && is_dir("$path/$a"));
        $num = count($dirs);
        if ($num) {
          // Dir or files
          if (is_dir("$path/$num")) {
            $files = array_filter(scandir("$path/$num"), fn($a) => !is_dir("$path/$num/$a"));
            $num_files = count($files);
            if ($num_files >= $max) {
              $num++;
            }
          }
        } else {
          $num = 1;
        }

        if (!is_dir("$path/$num")) {
          @mkdir("$path/$num", 0777, true);
        }

        if (!is_dir("$path/$num")) {
          return null;
        }

        return "$path/$num/";
      }
    }

    return null;
  }


  /**
   * Deletes the for form the given path and date format if it's empty.
   *
   * @param string $path
   * @param string $format
   * @return int|null
   */
  public static function cleanStoragePath(
    string $path,
    $format = 'Y/m/d'
  ): ?int {
    if (empty($format)) {
      $format = 'Y/m/d';
    }

    if (!is_dir($path)) {
      return null;
    }

    $limit = count(self::split($format, '/')) + 1;
    $res   = 0;
    while ($limit > 0) {
      $scan = array_filter(scandir($path), fn($a) => $a !== '.' && $a !== '..');
      if (!count($scan)) {
        $limit--;
        $res++;
        $path = self::dirname($path);
      } else {
        break;
      }
    }

    return $res;
  }


  /**
   * Returns to a merged object from two or more objects.
   * Property values from later objects overwrite the previous objects.
   *
   * ```php
   * class A {
   *  public $a = 10;
   *  public $b = 20;
   * };
   *
   * class B {
   *  public $c = 30;
   *  public $d = 40;
   * };
   *
   * * class C {
   *  public $c = 35;
   *  public $e = 50;
   * };
   *
   * $obj1 = new A;
   * $obj2 = new B;
   * $obj3 = new C;
   *
   * X::mergeObjects($obj1, $obj2, $obj3);
   * // object {'a': 10, 'b': 20, 'c': 35, 'd': 40, 'e': 50}
   * ```
   *
   * @param object $o1 The first object to merge.
   * @param object $o2 The second object to merge.
   * @return object The merged object.
   * @throws Exception
   */
  public static function mergeObjects(object ...$objects): object
  {
    $count = count($objects);

    if ($count === 0) {
      return new stdClass();
    }

    $result = clone $objects[0];
    return self::mergeObjectsInPlace($result, ...array_slice($objects, 1));
  }

  public static function mergeObjectsInPlace(object &$target, object ...$sources): object
  {
    foreach ($sources as $source) {
      self::mergeTwoObjectsInPlace($target, $source);
    }

    return $target;
  }

  private static function mergeTwoObjectsInPlace(object &$target, object $source): void
  {
    foreach (get_object_vars($source) as $key => $value2) {

      if (!property_exists($target, $key)) {
        $target->$key = $value2;
        continue;
      }

      $value1 = $target->$key;

      if (is_object($value1) && is_object($value2)) {
        self::mergeTwoObjectsInPlace($value1, $value2);
      }
      elseif (is_array($value1) && is_array($value2)) {
        $target->$key = self::mergeArrays($value1, $value2);
      }
      else {
        $target->$key = $value2;
      }
    }
  }

  /**
   * Merges two or more arrays into one.
   * Values from later array overwrite the previous array.
   *
   * ```php
   * X::mergeArrays([1, 'Test'], [2, 'Example']);
   * // array [1, 'Test', 2, 'Example']
   *
   * $arr1 = ['a' => 1, 'b' => 2];
   * $arr2 = ['b' => 3, 'c' => 4, 'd' => 5];
   * $arr3 = ['e' => 6, 'b' => 33];
   *
   * X::mergeArrays($arr1, $arr2, $arr3)
   * // (array) ['a' => 1, 'b' => 33, 'c' => 4, 'd' => 5, 'e' => 6]
   *
   * ```
   *
   * @param array $a1 The first array to merge.
   * @param array $a2 The second array to merge.
   * @return array The merged array.
   * @throws Exception
   */
  public static function mergeArrays(array ...$arrays): array
  {
    $count = count($arrays);

    if ($count === 0) {
      return [];
    }

    $res = array_shift($arrays);
    return self::mergeArraysInPlace($res, ...$arrays);
  }

  public static function mergeArraysInPlace(array &$a1, array ...$arrays): array
  {
    foreach ($arrays as $a2) {
      if (
        !(!array_is_list($a1) || empty($a1)) &&
        !(!array_is_list($a2) || empty($a2))
      ) {
          $a1 = array_merge($a1, $a2);
          continue;
      }

      foreach ($a2 as $k => $v2) {
        if (
          array_key_exists($k, $a1) &&
          is_array($a1[$k]) &&
          is_array($v2) &&
          (empty($a1[$k]) || !array_is_list($a1[$k])) &&
          (empty($v2) || !array_is_list($v2))
        ) {
          self::mergeArraysInPlace($a1[$k], $v2);
        } else {
          $a1[$k] = $v2;
        }
      }
    }

    return $a1;
  }

  public static function extend(iterable &$obj, iterable ...$others): array|stdClass
  {
    if (is_object($obj)) {
      return self::mergeObjectsInPlace($obj, ...$others);
    }

    return self::mergeArraysInPlace($obj, ...$others);
  }

  public static function extendOut(array|stdClass &$obj, array|stdClass ...$others): array|stdClass
  {
    if (is_object($obj)) {
      foreach ($others as $o) {
        if (!is_object($o)) {
          throw new Exception('The provided argument must be an object, ' . gettype($o) . ' given.');
        }

        foreach ($o as $k => $v) {
          if (!property_exists($obj, $k)) {
            $obj->$k = $v;
          }
        }
      }
    } else if (is_array($obj)) {
      foreach ($others as $o) {
        if (!is_array($o)) {
          throw new Exception('The provided argument must be an array, ' . gettype($o) . ' given.');
        }

        foreach ($o as $k => $v) {
          if (!array_key_exists($k, $obj)) {
            $obj[$k] = $v;
          }
        }
      }
    } else {
      throw new Exception('The provided argument must be an object or an array, ' . gettype($obj) . ' given.');
    }

    return $obj;
  }

  public static function getColumnValues(array $arr, string $column, array $filter = []): array
  {
    $res = [];
    if (!empty($filter)) {
      $arr = self::filter($arr, $filter);
    }
    foreach ($arr as $a) {
      if (is_array($a) && array_key_exists($column, $a)) {
        $res[] = $a[$column];
      }
    }

    return $res;
  }


  /**
   * Flattens a multi-dimensional array for the given children index name.
   *
   * ```php
   *
   * $arr = [
   *    [
   *      'name'  => 'John Doe',
   *      'age'   => '35',
   *      'children' => [
   *          ['name' => 'Carol', 'age' => '4'],
   *          ['name' => 'Jack', 'age' => '6'],
   *       ]
   *    ],
   *    [
   *      'name'  => 'Paul',
   *      'age'   => '33',
   *      'children' => [
   *          ['name' => 'Alan', 'age' => '8'],
   *          ['name' => 'Allison 'age' => '2'],
   *       ]
   *    ],
   *  ];
   *
   * X::flatten($arr, 'children');
   * /* (array)
   * [
   *   ['name' => 'John Doe', 'age' => '35'],
   *   ['name' => 'Paul', 'age' => '33'],
   *   ['name' => 'Carol', 'age' => '4'],
   *   ['name' => 'Jack', 'age' => '6'],
   *   ['name' => 'Alan', 'age' => '8'],
   *   ['name' => 'Allison', 'age' => '2']
   *  ]
   *
   * ```
   *
   * @param array $arr
   * @param string $children
   * @return array
   */
  public static function flatten(array $arr, string $children)
  {
    $toAdd = [];
    $res = self::rmap(
      function ($a) use (&$toAdd, $children) {
        if (isset($a[$children]) && is_array($a[$children])) {
          foreach ($a[$children] as &$c) {
            $toAdd[] = $c;
          }

          unset($c);
          unset($a[$children]);
        }

        return $a;
      },
      $arr,
      $children
    );
    if (count($toAdd)) {
      array_push($res, ...$toAdd);
    }

    return $res;
  }


  /**
   * Converts a JSON string or an array into an object.
   *
   * ```php
   * X::toObject([[1, 'Test'], [2, 'Example']]);
   * // (object) {[1, 'Test'], [2, 'Example']}
   * ```
   *
   * @param mixed $ar The array or JSON to convert.
   * @return stdClass|null
   */
  public static function toObject($ar): ?stdClass
  {
    if (is_string($ar)) {
      $ar = json_decode($ar);
    } elseif (is_array($ar)) {
      $ar = json_decode(json_encode($ar));
    }

    return (object)$ar;
  }


  /**
   * Converts a JSON string or an object into an array.
   *
   * ```php
   * $file = new stdClass();
   * $file->foo = "bar";
   * $file->bar = "foo";
   * X::toArray($file);
   * /* array [
   *     'foo' => 'bar',
   *     'bar' => 'foo'
   * ]
   * ```
   *
   * @param mixed $obj The object or JSON to convert.
   * @return false|null|array
   */
  public static function toArray($obj): ?array
  {
    $obj = is_string($obj) ? $obj : json_encode($obj);
    return json_decode($obj, true) ?: [];
  }


  /**
   *
   * Converts the provided iterable to a json string.
   *
   * ```php
   * $arr = [
   *    'a' => 1,
   *    'b' => ['c' => 2,'d' => 3],
   *    'c' => 'let data = "{"foo":"bar"}"'
   * ];
   *
   * X::jsObject($arr);
   * /* (string)
   * {
   *   "a": 1,
   *   "b": {
   *      "c": 2,
   *      "d": 3
   *      },
   *   "c": "let data = \"{\"foo\":\"bar\"}\""
   * }
   * ```
   *
   * @param iterable $obj
   * @return string
   */
  public static function jsObject(iterable $obj): string
  {
    $value_arr    = [];
    $replace_keys = [];

    //$obj = X::convertUids($obj);
    $transform = function ($o, $idx = 0) use (&$transform, &$value_arr, &$replace_keys) {
      foreach ($o as $key => &$value) {
        $idx++;
        if (is_array($value) || is_object($value)) {
          $value = $transform($value, $idx);
        } elseif (
          is_string($value)
          // Look for values starting with 'function('
          && (Str::pos(trim($value), 'function(') === 0)
        ) {
          // Store function string.
          $value_arr[] = $value;
          // Replace function string in $foo with a ‘unique’ special key.
          $value = "%bbn%$key%bbn%$idx%bbn%";
          // Later on, we’ll look for the value, and replace it.
          $replace_keys[] = '"' . $value . '"';
        }
      }

      return $o;
    };
    // Now encode the array to json format
    $json = json_encode($transform($obj), JSON_PRETTY_PRINT);
    /* $json looks like:
    {
      “number”:1,
      “float”:1.5,
      “array”:[1,2],
      “string”:”bar”,
      “function”:”%bbn%function%bbn%5%bbn%”
    }
    */
    // Replace the special keys with the original string.
    return count($replace_keys) ? str_replace($replace_keys, $value_arr, $json) : $json;
  }


  /**
   * Indents a flat JSON string to make it human-readable.
   *
   * ```php
   * echo X::indentJson('{"firstName": "John", "lastName": "Smith", "age": 25}');
   * /*
   * {
   *   "firstName": "John",
   *   "lastName": "Smith",
   *   "isAlive": true,
   *   "age": 25
   * }
   * ```
   *
   * @param string $json The original JSON string to process.
   * @return string Indented version of the original JSON string.
   */
  public static function indentJson(string $json): string
  {
    $result      = '';
    $pos         = 0;
    $strLen      = Str::len($json);
    $indentStr   = '  ';
    $newLine     = "\n";
    $prevChar    = '';
    $outOfQuotes = true;

    for ($i = 0; $i <= $strLen; $i++) {
      // Grab the next character in the string.
      $char = Str::sub($json, $i, 1);

      // Are we inside a quoted string?
      if ($char == '"' && $prevChar != '\\') {
        $outOfQuotes = !$outOfQuotes;

        // If this character is the end of an element,
        // output a new line and indent the next line.
      } elseif (($char == '}' || $char == ']') && $outOfQuotes) {
        $result .= $newLine;
        $pos--;
        for ($j = 0; $j < $pos; $j++) {
          $result .= $indentStr;
        }
      }

      // Add the character to the result string.
      $result .= $char;

      // If the last character was the beginning of an element,
      // output a new line and indent the next line.
      if (($char == ',' || $char == '{' || $char == '[') && $outOfQuotes) {
        $result .= $newLine;
        if ($char == '{' || $char == '[') {
          $pos++;
        }

        for ($j = 0; $j < $pos; $j++) {
          $result .= $indentStr;
        }
      }

      $prevChar = $char;
    }

    return $result;
  }


  /**
   * Returns an object or an array cleaned of all empty values.
   * @todo Add a preserve_keys option?
   *
   * ```php
   * X::removeEmpty(['Allison', 'Mike', '', 'John', ' ']);
   * // array [0 => 'Allison', 1 => 'Mike', 3 => 'John', 4 => ' ']
   *
   * X::removeEmpty(['Allison', 'Mike', '', 'John', ' '], 1));
   * // array [0 => 'Allison', 1 => 'Mike', 3 => 'John']
   * ```
   *
   * @param array|object $arr          An object or array to clean.
   * @param bool         $remove_space If "true" the spaces are removed, default: "false".
   * @return array|object The cleaned result.
   */
  public static function removeEmpty($arr, $remove_space = false)
  {
    $isAssoc = !array_is_list($arr);
    foreach ($arr as $k => $v) {
      if (is_object($arr)) {
        if (is_array($v) || is_object($v)) {
          $arr->$k = self::removeEmpty($v, $remove_space);
        } else {
          if (empty($v)) {
            if (isset($arr->$k)) {
              unset($arr->$k);
            }
          } else {
            $arr->$k = $v;
          }
        }
      } else {
        if (is_array($v) || is_object($v)) {
          $arr[$k] = self::removeEmpty($v, $remove_space);
        } elseif ($remove_space && is_string($v)) {
          $arr[$k] = trim($arr[$k]);
        }

        if (empty($arr[$k])) {
          unset($arr[$k]);
        }
      }
    }
    if (!$isAssoc) {
      $arr = array_values($arr);
    }

    return $arr;
  }


  /**
   * Converts an indexed array into a numeric array where the original index is a property.
   * @todo the name is not fitted
   *
   * ```php
   * X::toGroups([25 => 'Allison', 33 => 'Mike', 19 => 'John']);
   * // array [['value' => 25, 'text' => 'Allison'], ['value' => 33, 'text' => 'Francis'], ['value' => 19, 'text' => 'John']]
   *
   * X::toGroups(['Allison', 'Mike', 'John'],'id', 'name');
   * // array [['id' => 25, 'name' => 'Allison'], ['id' => 33, 'name' => 'Francis'], ['id' => 19, 'name' => 'John']]
   * ```
   *
   * @param array  $arr     The original array.
   * @param string $keyname Alias for the index.
   * @param string $valname Alias for the value.
   * @return array Groups array.
   */
  public static function toGroups(array $arr, $keyname = 'value', $valname = 'text'): array
  {
    $r = [];
    foreach ($arr as $k => $v) {
      $r[] = [$keyname => $k, $valname => $v];
    }

    return $r;
  }


  /**
   * Checks if the given array is associative.

   * ```php
   * X::isAssoc(['id' => 0, 'name' => 'Allison']);
   *
   * X::isAssoc(['Allison', 'John', 'Bert']);
   *
   * X::isAssoc([0 => "Allison", 1 => "John", 2 => "Bert"]);
   *
   * X::isAssoc([0 => "Allison", 1 => "John", 3 => "Bert"]);
   *
   * // boolean true
   * // boolean false
   * // boolean false
   * // boolean true
   * ```
   *
   * @param array $r The array to check.
   * @return bool
   */
  public static function isAssoc(array $r): bool
  {
    return !array_is_list($r);
  }


  /**
   * @return bool
   */
  public static function isCli(): bool
  {
    if (!isset(self::$_cli)) {
      self::$_cli = (php_sapi_name() === 'cli');
    }

    return self::$_cli;
  }


  /**
   * Returns a dump of the given variable.
   *
   * @param mixed $a      The variable to dump.
   * @param int $maxLevel The maximum level of recursion. 
   * @return string
   */
  public static function getRawDump($a, int $maxDepth = 0, int $maxLength = 0): string
  {
    $r = $a;
    if (is_null($a)) {
      $r = 'null';
    } elseif ($a === false) {
      $r = 'false';
    } elseif ($a === true) {
      $r = 'true';
    } elseif ($a === 0) {
      $r = '0';
    } elseif ($a === '') {
      $r = '""';
    } elseif ($a === []) {
      $r = '[]';
    } elseif (!$a) {
      $r = '0';
    } elseif (!is_string($a) && is_callable($a)) {
      $r = 'Function';
    } elseif (is_object($a)) {
      $n = get_class($a);
      if ($n === 'stdClass') {
        $r = Str::export($a, false, $maxDepth, $maxLength);
      } else {
        $r = "$n Object";
      }
    } elseif (is_array($a)) {
      $r = Str::export($a, false, $maxDepth, $maxLength);
    } elseif (is_resource($a)) {
      $r = 'Resource ' . get_resource_type($a);
    } elseif (Str::isBuid($a)) {
      $tmp = bin2hex($a);
      if (Str::len($tmp) === 32) {
        $r = '0x' . bin2hex($a);
      }
    }

    return $r . PHP_EOL;
  }


  public static function cleanDump(...$args): void
  {
    foreach ($args as $a) {
      echo self::getRawDump($a);
    }
  }


  public static function cleanHdump(...$args): void
  {
    echo self::getRawHdump(...$args);
  }


  public static function singleDump($a, int $maxDepth = 4, int $maxLength = 20): void
  {
    echo self::getRawDump($a, $maxDepth, $maxLength);
  }


  public static function singleHdump($a, int $maxDepth = 4, int $maxLength = 20): void
  {
    echo nl2br(str_replace("  ", "&nbsp;&nbsp;", htmlentities(self::getRawDump($a, $maxDepth, $maxLength))), false);
  }


  /**
   * Returns a dump of the given variable.
   *
   * @param mixed
   * @return string
   */
  public static function getDump(...$args): string
  {
    $dump = '';
    foreach ($args as $a) {
      $dump .= self::getRawDump($a);
    }

    $backtrace = debug_backtrace();
    $st = '';
    foreach ($backtrace as $b) {
      if (!isset($b['file'])) {
        continue;
      }

      if (isset($b['class']) && $b['file'] !== __FILE__) {
        $st = $b['file'] . ';' . $b['line'] . PHP_EOL;
        break;
      }
    }
    if (empty($st)) {
      $st   = __FILE__ . ';' . __LINE__ . PHP_EOL;
    }
    return $st . $dump;
  }


  /**
   * Returns an HTML dump of the given variable.
   *
   * @param mixed
   * @return string
   */
  public static function getHdump(...$args): string
  {
    return nl2br(str_replace("  ", "&nbsp;&nbsp;", htmlentities(self::getDump(...$args))), false);
  }


  /**
   * Returns an HTML dump of the given variable.
   *
   * @param mixed
   * @return string
   */
  public static function getRawHdump(...$args): string
  {
    return nl2br(str_replace("  ", "&nbsp;&nbsp;", htmlentities(self::getRawDump(...$args))), false);
  }


  public static function dumpDetector(): void
  {
    $arr = ['hddump', 'ddump', 'hdump', 'adump', 'dump'];
    $res = null;
    $realBacktrace = [];
    foreach ($arr as $fn) {
      $backtrace = array_filter(
        $realBacktrace,
        function ($a) use ($fn) {
          return $a['function'] === $fn;
        }
      );
      if (count($backtrace)) {
        $res = end($backtrace);
        break;
      }
    }

    if ($res) {
      self::log($res['file'] . ' (' . $res['line'] . ')', 'dumpDetector');
    }
  }


  /**
   * Dumps the given variable.
   *
   * @param mixed
   * @return void
   *
   */
  public static function dump(...$args): void
  {
    self::dumpDetector();
    echo self::getDump(...$args);
  }


  /**
   * Dumps the given variable and dies.
   *
   * @param mixed
   * @return void
   *
   */
  public static function ddump(...$args): void
  {
    self::dumpDetector();
    echo self::getDump(...$args);
    die();
  }


  /**
   * Dumps the given variable in HTML.
   *
   * @param mixed
   * @return void
   */
  public static function hdump(...$args): void
  {
    self::dumpDetector();
    echo self::getHdump(...$args);
  }


  /**
   * Dumps the given variable in HTML and dies.
   *
   * @param mixed
   * @return void
   */
  public static function hddump(...$args): void
  {
    self::dumpDetector();
    echo self::getHdump(...$args);
    die();
  }


  /**
   * Adaptive dump, i.e. dumps in text if CLI, HTML otherwise.
   *
   * @param mixed
   * @return void
   */
  public static function adump(...$args): void
  {
    self::dumpDetector();
    self::isCli() ? self::dump(...$args) : self::hdump(...$args);
  }


  /**
   * Returns the pathinfo, working with multibytes strings.
   *
   * @param string $file
   * @param string $options
   * @return string
   */
  public static function pathinfo(string $path, $options = null)
  {
    $ret = ['dirname' => '', 'basename' => '', 'extension' => '', 'filename' => ''];
    if (Str::pos($path, '://')) {
      $isAbsolute = true;
      [$protocol, $remain] = X::split($path, '://');
      $bits = X::split($remain, '/');
      array_shift($bits);
    } else {
      $bits = self::split($path, '/');
      $isAbsolute = Str::sub($path, 0, 1) === '/';
    }

    $pbits = [];
    foreach ($bits as $b) {
      if (!empty($b)) {
        $pbits[] = $b;
      }
    }

    if (!empty($pbits)) {
      $ret['filename'] = array_pop($pbits);
      $ret['dirname'] = X::join($pbits, '/');
      if ($isAbsolute) {
        $ret['dirname'] = '/' . $ret['dirname'];
      }

      $fbits = X::split($ret['filename'], '.');
      if (count($fbits) > 1) {
        $ret['extension'] = array_pop($fbits);
        $ret['basename'] = X::join($fbits, '/');
      } else {
        $ret['basename'] = $ret['filename'];
      }
    }

    switch ($options) {
      case PATHINFO_DIRNAME:
      case 'dirname':
        return $ret['dirname'];
      case PATHINFO_BASENAME:
      case 'basename':
        return $ret['basename'];
      case PATHINFO_EXTENSION:
      case 'extension':
        return $ret['extension'];
      case PATHINFO_FILENAME:
      case 'filename':
        return $ret['filename'];
      default:
        return $ret;
    }
  }


  /**
   * Returns the basename, working with multibytes strings.
   *
   * @param string $file
   * @param string $suffix
   * @return string
   */
  public static function basename(string $path, string $suffix = ''): string
  {
    $res = self::pathinfo($path, 'filename');
    if ($res && $suffix && (Str::sub($res, -Str::len($suffix)) === $suffix)) {
      return Str::sub($res, 0, -Str::len($suffix));
    }

    return $res;
  }


  /**
   * Returns the dirname, working with multibytes strings.
   *
   * @param string $file
   * @param string $suffix
   * @return string
   */
  public static function dirname(string $path): string
  {
    return self::pathinfo($path, 'dirname');
  }


  /**
   * Returns the extension of a path, working with multibytes strings.
   *
   * @param string $file
   * @param string $suffix
   * @return string
   */
  public static function extension(string $path): string
  {
    return self::pathinfo($path, 'extension');
  }


  /**
   * Returns the filename, working with multibytes strings.
   *
   * @param string $file
   * @param string $suffix
   * @return string
   */
  public static function filename(string $path): string
  {
    return self::pathinfo($path, 'filename');
  }


  /**
   * Returns the HTML code for creating the &lt;option&gt; tag(s) based on an array.
   * If the array is indexed, the index will be used as value
   *
   * ```php
   * X::buildOptions(['yes', 'no']);
   * // string "<option value="yes">yes</option><option value="no">no</option>"
   * X::buildOptions(['yes', 'no'], 'no');
   * // string "<option value="yes">yes</option><option value="no" selected="selected">no</option>"
   * X::buildOptions(['yes', 'no'], 'no', 'LabelForEmpty');
   * // string "<option value="">LabelForEmpty</option><option value="yes">yes</option><option value="no" selected="selected">no</option>"
   * X::dump(X::buildOptions([3 => "Allison", 4 => "Mike", 5 => "Andrew"], 5, 'Who?'));
   * // string "<option  value="">Who?</option><option  value="3">Allison</option><option  value="4">Mike</option><option  value="5"  selected="selected">Andrew</option>"
   * ```
   *
   * @param array   $values      The source array for the options
   * @param mixed   $selected    The selected value
   * @param boolean $empty_label A label for empty value
   * @return string The HTML code.
   */
  public static function buildOptions(array $values, $selected = '', $empty_label = false): string
  {
    $r = '';
    if ($empty_label !== false) {
      $r .= '<option value="">' . $empty_label . '</option>';
    }

    $is_assoc = !array_is_list($values);
    foreach ($values as $k => $v) {
      if (is_array($v) && count($v) == 2) {
        $value = $v[0];
        $title = $v[1];
      } elseif (!isset($values[0]) && $is_assoc) {
        $value = $k;
        $title = $v;
      } else {
        $value = $title = $v;
      }

      if (isset($value, $title)) {
        $r .= '<option value="' . $value . '"' .
          ($value == $selected ? ' selected="selected"' : '') .
          '>' . $title . '</option>';
      }

      unset($value, $title);
    }

    return $r;
  }


  /**
   * Converts a numeric array into an associative one, alternating key and value.
   *
   * ```php
   * X::toKeypair(['Test', 'TestFile', 'Example', 'ExampleFile']);
   * // string ['Test' => 'TestFile', 'Example' => 'ExampleFile']
   * ```
   *
   * @param array $arr       The array. It must contain an even number of values
   * @param bool  $protected If false no index protection will be performed
   * @return false|array
   */
  public static function toKeypair(array $arr, bool $protected = true)
  {
    $num = count($arr);
    $res = [];
    if (($num % 2) === 0) {
      $i = 0;
      while (isset($arr[$i])) {
        if (!is_string($arr[$i]) || ($protected && preg_match('/[^0-9A-Za-z\-_]/', Str::cast($arr[$i])))) {
          return false;
        }

        $res[$arr[$i]] = $arr[$i + 1];
        $i            += 2;
      }
    }

    return $res;
  }


  /**
   * Returns the maximum value of a given property from a 2 dimensions array.
   * @todo Add a custom callable as last parameter
   *
   * ```php
   * X::maxWithKey([
   *  ['age' => 1, 'name' => 'Michelle'],
   *  ['age' => 8, 'name' => 'John'],
   *  ['age' => 45, 'name' => 'Sarah'],
   *  ['age' => 45, 'name' => 'Camilla'],
   *  ['age' => 2, 'name' => 'Allison']
   * ], 'age');
   * // int  45
   * ```
   *
   * @param array  $ar  A multidimensional array
   * @param string $key Where to check the property value from
   * @return mixed
   */
  public static function maxWithKey(array $ar, $key)
  {
    if (count($ar) == 0) {
      return null;
    }

    $max = current($ar)[$key] ?? null;

    if (!$max) {
      return null;
    }

    foreach ($ar as $a) {
      if (is_float($a[$key]) || is_float($max)) {
        if (self::compareFloats($a[$key], $max, '>')) {
          $max = $a[$key];
        }
      } elseif ($a[$key] > $max) {
        $max = $a[$key];
      }
    }

    return $max;
  }


  /**
   * Returns the minimum value of an index from a multidimensional array.
   *
   * ```php
   * X::minWithKey([
   *  ['age' => 1, 'name' => 'Michelle'],
   *  ['age' => 8, 'name' => 'John'],
   *  ['age' => 45, 'name' => 'Sarah'],
   *  ['age' => 45, 'name' => 'Camilla'],
   *  ['age' => 2, 'name' => 'Allison']
   * ], 'age');
   * // int  1
   * ```
   *
   * @param array  $array A multidimensional array.
   * @param string $key   The index where to search.
   * @return mixed value
   */
  public static function minWithKey(array $array, $key)
  {
    if (count($array) == 0) {
      return null;
    }

    $min = $array[0][$key] ?? null;

    if (!$min) {
      return null;
    }

    foreach ($array as $a) {
      if ($a[$key] < $min) {
        $min = $a[$key];
      }
    }

    return $min;
  }


  /**
   * Gets the backtrace and dumps or logs it into a file.
   *
   * ```php
   * X::dump(X::debug());
   * ```
   * @param string $file The file to debug
   * @return void
   */
  public static function debug($file = '')
  {
    $debug = array_map(
      function ($a) {
        if (isset($a['object'])) {
          unset($a['object']);
        }

        return $a;
      },
      debug_backtrace()
    );
    if (empty($file)) {
      self::hdump($debug);
    } else {
      self::log($debug, $file);
    }
  }


  /**
   * Applies the given function at all levels of a multidimensional array (if defined param $item).
   *
   * ```php
   * $ar = [
   *        ['age' => 45,
   *          'name' => 'John',
   *          'children' => [
   *            ['age' => 8, 'name' => 'Carol'],
   *            ['age' => 24, 'name' => 'Jack'],
   *          ]
   *        ],
   *        ['age' => 44, 'name' => 'Benjamin'],
   *        ['age' => 60, 'name' => 'Paul', 'children' =>
   *          [
   *            ['age' => 36, 'name' => 'Mike'],
   *            ['age' => 46, 'name' => 'Alan', 'children' =>
   *              ['age' => 8, 'name' => 'Allison'],
   *            ]
   *          ]
   *        ]
   *      ];
   * X::hdump(X::map(function($a) {
   *  if ($a['age']>20) {
   *    $a['name'] = 'Mr. '.$a['name'];
   *  }
   *  return $a;
   * }, $ar,'children'));
   * /* array [
   *            [
   *              "age"  =>  45,
   *              "name"  =>  "Mr.  John",
   *              "children"  =>  [
   *                [
   *                  "age"  =>  8,
   *                  "name"  =>  "Carol",
   *                ],
   *                [
   *                  "age"  =>  24,
   *                  "name"  =>  "Mr.  Jack",
   *                ],
   *              ],
   *            ],
   *            [
   *              "age"  =>  44,
   *              "name"  =>  "Mr.  Benjamin",
   *            ],
   *            [
   *              "age"  =>  60,
   *              "name"  =>  "Mr.  Paul",
   *              "children"  =>  [
   *                [
   *                  "age"  =>  36,
   *                  "name"  =>  "Mr.  Mike",
   *                ],
   *                [
   *                  "age"  =>  46,
   *                  "name"  =>  "Mr.  Alan",
   *                  "children"  =>  [
   *                    "age"  =>  8,
   *                    "name"  =>  "Allison",
   *                  ],
   *                ],
   *            ],
   *          ]
   *
   * ```
   * @param callable    $fn    The function to be applied to the items of the array
   * @param array       $ar
   * @param string|null $items If null the function will be applied just to the item of the parent array
   * @return array
   */
  public static function map(callable $fn, array $ar, string|null $items = null): array
  {
    $res = [];
    foreach ($ar as $key => $a) {
      $is_false = $a === false;
      $r        = $fn($a, $key);
      if ($is_false) {
        $res[] = $r;
      } elseif ($r !== false) {
        if (is_array($r) && $items && isset($r[$items]) && is_array($r[$items])) {
          $r[$items] = self::map($fn, $r[$items], $items);
        }

        $res[] = $r;
      }
    }

    return $res;
  }




  /**
   * Applies the given function at all levels of a multidimensional array after picking the items (if defined param $item).
   *
   * ```php
   * $ar = [
   *        ['age' => 45,
   *          'name' => 'John',
   *          'children' => [
   *            ['age' => 8, 'name' => 'Carol'],
   *            ['age' => 24, 'name' => 'Jack'],
   *          ]
   *        ],
   *        ['age' => 44, 'name' => 'Benjamin'],
   *        ['age' => 60, 'name' => 'Paul', 'children' =>
   *          [
   *            ['age' => 36, 'name' => 'Mike'],
   *            ['age' => 46, 'name' => 'Alan', 'children' =>
   *              ['age' => 8, 'name' => 'Allison'],
   *            ]
   *          ]
   *        ]
   *      ];
   * X::hdump(X::map(function($a) {
   *  if ($a['age']>20) {
   *    $a['name'] = 'Mr. '.$a['name'];
   *  }
   *  return $a;
   * }, $ar,'children'));
   * /* array [
   *            [
   *              "age"  =>  45,
   *              "name"  =>  "Mr.  John",
   *              "children"  =>  [
   *                [
   *                  "age"  =>  8,
   *                  "name"  =>  "Carol",
   *                ],
   *                [
   *                  "age"  =>  24,
   *                  "name"  =>  "Mr.  Jack",
   *                ],
   *              ],
   *            ],
   *            [
   *              "age"  =>  44,
   *              "name"  =>  "Mr.  Benjamin",
   *            ],
   *            [
   *              "age"  =>  60,
   *              "name"  =>  "Mr.  Paul",
   *              "children"  =>  [
   *                [
   *                  "age"  =>  36,
   *                  "name"  =>  "Mr.  Mike",
   *                ],
   *                [
   *                  "age"  =>  46,
   *                  "name"  =>  "Mr.  Alan",
   *                  "children"  =>  [
   *                    "age"  =>  8,
   *                    "name"  =>  "Allison",
   *                  ],
   *                ],
   *            ],
   *          ]
   *
   * ```
   * @param callable    $fn    The function to be applied to the items of the array
   * @param array       $ar
   * @param string|null $items If null the function will be applied just to the item of the parent array
   * @return array
   */
  public static function rmap(callable $fn, array $ar, string|null $items = null): array
  {
    $res = [];
    foreach ($ar as $key => $a) {
      if (is_array($a) && $items && isset($a[$items]) && is_array($a[$items])) {
        $a[$items] = self::map($fn, $a[$items], $items);
      }
      $is_false = $a === false;
      $r        = $fn($a, $key);
      if ($is_false) {
        $res[] = $r;
      } elseif ($r !== false) {
        $res[] = $r;
      }
    }

    return $res;
  }


  /**
   * @param array $where
   * @param bool  $full
   * @return array|null
   */
  public static function treatConditions(array $where): ?array
  {
    if (!isset($where['conditions'])) {
      $where['conditions'] = $where;
    }

    if (isset($where['conditions']) && is_array($where['conditions'])) {
      if (!isset($where['logic']) || (strtoupper($where['logic']) !== 'OR')) {
        $where['logic'] = 'AND';
      }

      $res = [
        'conditions' => [],
        'logic' => $where['logic']
      ];
      foreach ($where['conditions'] as $key => $f) {
        $is_array = is_array($f);
        if (
          $is_array
          && array_key_exists('conditions', $f)
          && is_array($f['conditions'])
        ) {
          $res['conditions'][] = self::treatConditions($f);
        } else {
          if (is_string($key)) {
            // 'id_user' => [1, 2] Will do OR
            if (!$is_array) {
              if (null === $f) {
                $f = [
                  'field' => $key,
                  'operator' => 'isnull'
                ];
              } else {
                $f = [
                  'field' => $key,
                  'operator' => '=',
                  'value' => $f
                ];
              }
            } elseif (isset($f[0])) {
              $tmp = [
                'conditions' => [],
                'logic' => 'OR'
              ];
              foreach ($f as $v) {
                if (null === $v) {
                  $tmp['conditions'][] = [
                    'field' => $key,
                    'operator' => 'isnull'
                  ];
                } else {
                  $tmp['conditions'][] = [
                    'field' => $key,
                    'operator' => '=',
                    'value' => $v
                  ];
                }
              }

              $res['conditions'][] = $tmp;
            }
          } elseif ($is_array && array_is_list($f) && count($f) >= 2) {
            $tmp = [
              'field' => $f[0],
              'operator' => $f[1]
            ];
            if (isset($f[3])) {
              $tmp['exp'] = $f[3];
            } elseif (array_key_exists(2, $f)) {
              if (is_array($f[2])) {
                $tmp = [
                  'conditions' => [],
                  'logic' => 'AND'
                ];
                foreach ($f[2] as $v) {
                  if (null === $v) {
                    $tmp['conditions'][] = [
                      'field' => $f[0],
                      'operator' => 'isnotnull'
                    ];
                  } else {
                    $tmp['conditions'][] = [
                      'field' => $f[0],
                      'operator' => $f[1],
                      'value' => $v
                    ];
                  }
                }

                $res['conditions'][] = $tmp;
              } elseif ($f[2] === null) {
                $tmp['operator'] = $f[2] === '!=' ? 'isnotnull' : 'isnull';
              } else {
                $tmp['value'] = $f[2];
              }
            }

            $f = $tmp;
          }

          if (isset($f['field'])) {
            if (!isset($f['operator'])) {
              $f['operator'] = 'eq';
            }

            $res['conditions'][] = $f;
          }
        }
      }

      return $res;
    }

    return null;
  }

  private static function normalizeString($v): string
  {
    return Str::changeCase(Str::removeAccents((string)$v), 'lower');
  }

  private static function canonicalOperator(string $operator): string
  {
    static $map = [
      '===' => 'strict_eq',
      '=' => 'strict_eq',
      'equal' => 'strict_eq',
      'eq' => 'strict_eq',
      'is' => 'strict_eq',

      '!==' => 'strict_neq',
      'notequal' => 'strict_neq',
      'neq' => 'strict_neq',
      'isnot' => 'strict_neq',

      '!=' => 'neq',
      'different' => 'neq',

      'contains' => 'icontains',
      'contain' => 'icontains',
      'icontains' => 'icontains',
      'icontain' => 'icontains',

      'doesnotcontain' => 'not_icontains',
      'donotcontain' => 'not_icontains',

      'starts' => 'starts',
      'start' => 'starts',

      'startswith' => 'istarts',
      'startsi' => 'istarts',
      'starti' => 'istarts',
      'istarts' => 'istarts',
      'istart' => 'istarts',

      'endswith' => 'iends',
      'endsi' => 'iends',
      'endi' => 'iends',
      'iends' => 'iends',
      'iend' => 'iends',

      'like' => 'like',
      'gt' => 'gt',
      '>' => 'gt',
      'gte' => 'gte',
      '>=' => 'gte',
      'lt' => 'lt',
      '<' => 'lt',
      'lte' => 'lte',
      '<=' => 'lte',
      'isnull' => 'isnull',
      'isnotnull' => 'isnotnull',
      'isempty' => 'isempty',
      'isnotempty' => 'isnotempty',
      '==' => 'loose_eq',

      'between' => 'between'
    ];

    $operator = strtolower($operator);
    return $map[$operator] ?? 'loose_eq';
  }

  public static function compare($v1, $v2, $operator): bool
  {
    $op = self::canonicalOperator($operator);
    switch ($op) {
      case 'strict_eq':
        return $v1 === $v2;

      case 'strict_neq':
        return $v1 !== $v2;

      case 'neq':
        return $v1 != $v2;

      case 'icontains':
        if ($v1 === null || $v2 === null || $v1 === '' || $v2 === '') {
          return false;
        }
        return str_contains(
          Str::changeCase($v1, 'lower'),
          Str::changeCase($v2, 'lower')
        );

      case 'not_icontains':
        if ($v1 === null || $v2 === null || $v1 === '' || $v2 === '') {
          return false;
        }
        return !str_contains(
          Str::changeCase($v1, 'lower'),
          Str::changeCase($v2, 'lower')
        );

      case 'starts':
        if ($v1 === null || $v2 === null || $v1 === '' || $v2 === '') {
          return false;
        }
        return str_starts_with((string)$v1, (string)$v2);

      case 'istarts':
        if ($v1 === null || $v2 === null || $v1 === '' || $v2 === '') {
          return false;
        }
        return str_starts_with(
          Str::changeCase($v1, 'lower'),
          Str::changeCase($v2, 'lower')
        );

      case 'iends':
        if ($v1 === null || $v2 === null || $v1 === '' || $v2 === '') {
          return false;
        }
        return str_ends_with(
          Str::changeCase($v1, 'lower'),
          Str::changeCase($v2, 'lower')
        );

      case 'like':
        if ($v1 === null || $v2 === null || $v1 === '' || $v2 === '') {
          return false;
        }
        return Str::changeCase($v1, 'lower') === Str::changeCase($v2, 'lower');

      case 'gt':
        return $v1 > $v2;

      case 'gte':
        return $v1 >= $v2;

      case 'lt':
        return $v1 < $v2;

      case 'lte':
        return $v1 <= $v2;

      case 'isnull':
        return $v1 === null;

      case 'isnotnull':
        return $v1 !== null;

      case 'isempty':
        return empty($v1);

      case 'isnotempty':
        return !empty($v1);

      case 'between':
        if (!is_array($v2) || count($v2) !== 2) {
          return false;
        }

        return $v1 >= $v2[0] && $v1 <= $v2[1];

      case 'loose_eq':
      default:
        if (is_array($v1) && is_array($v2)) {
          $k1 = array_keys($v1);
          $k2 = array_keys($v2);
          sort($k1);
          sort($k2);
          if ($k1 != $k2) {
            return false;
          }

          $s1 = [];
          foreach ($k1 as $k) {
            $s1[] = $v1[$k];
          }

          $s2 = [];
          foreach ($k2 as $k) {
            $s2[] = $v2[$k];
          }

          return json_encode([$k1, $s1]) === json_encode([$k2, $s2]);
        }

        return $v1 == $v2;
    }
  }

  public static function compareConditions(array $data, array $filter): bool
  {
    if (
      !isset($filter['conditions']) ||
      !is_array($filter['conditions']) ||
      empty($filter['logic'])
    ) {
      throw new Exception(X::_(
        "Error in compareConditions: the filter should be an object with conditions and logic properties and conditions should be an array of arrays"
      ));
    }

    $isAnd = strtoupper($filter['logic'] ?? '') !== 'OR';
    foreach ($filter['conditions'] as $condition) {
      if (!is_array($condition)) {
        throw new Exception(X::_("Error in compareConditions: each condition should be an array"));
      }

      if (isset($condition['conditions']) && is_array($condition['conditions'])) {
        $matched = self::compareConditions($data, $condition);
      }
      else {
        if (!isset($condition['field'])) {
          self::log($filter, 'bad_filter');
          throw new Exception(X::_("Field is mandatory in filter"));
        }

        $matched = self::compare(
          $data[$condition['field']] ?? null,
          $condition['value'] ?? null,
          $condition['operator'] ?? '='
        );
      }

      if ($isAnd) {
        if (!$matched) {
          return false;
        }
      }
      else {
        if ($matched) {
          return true;
        }
      }
    }

    return $isAnd;
  }


  /**
   * Returns the array's first index, which satisfies the 'where' condition.
   *
   * ```php
   * X::hdump(X::search([[
   *    'id' => 1,
   *    'name' => 'Andrew',
   *    'fname' => 'Williams'
   *    ], [
   *   'id' => 2,
   *    'name' => 'Albert',
   *    'fname' => 'Taylor'
   *    ], [
   *    'id' => 3,
   *    'name' => 'Mike',
   *    'fname' => 'Smith'
   *    ], [
   *    'id' => 4,
   *    'name' => 'John',
   *    'fname' => 'White'
   *    ]], ['id' => 4]));
   * // int 3
   * X::hdump(X::search([[
   *    'id' => 1,
   *    'name' => 'Andrew',
   *    'fname' => 'Williams'
   *    ], [
   *   'id' => 2,
   *    'name' => 'Albert',
   *    'fname' => 'Taylor'
   *    ], [
   *    'id' => 3,
   *    'name' => 'Mike',
   *    'fname' => 'Smith'
   *    ], [
   *    'id' => 4,
   *    'name' => 'John',
   *    'fname' => 'White'
   *    ]], ['name' => 'Albert', 'fname' => 'Taylor']));
   * // int 1
   * ```
   *
   * @param array $ar    The search within the array
   * @param array|callable $where The where condition
   * @return null|int
   */
  public static function search(array $ar, $where, int $from = 0)
  {
    if (!array_is_list($ar)) {
      //throw new Exception(self::_("The first parameter of search function should be an indexed array"));
    }

    if (!empty($where)) {
      if (is_array($where)) {
        $where = self::treatConditions($where);
      }

      $callable = is_callable($where);
      foreach ($ar as $i => $v) {
        if (!$from || ($i >= $from)) {
          $ok = 1;
          if ($callable) {
            $ok = (bool)$where($v);
          } elseif (!is_array($where)) {
            $ok = $v === $where;
          } else {
            $v = (array)$v;
            $ok = self::compareConditions($v, $where);
          }

          if ($ok) {
            return $i;
          }
        }
      }
    }

    return null;
  }


  /**
   * Alias of search function.
   */
  public static function find(array $ar, $where, int $from = 0)
  {
    return self::search($ar, $where, $from);
  }


  /**
   * Filters the given array which satisfies the 'where' condition.
   *
   * ```php
   * $arr = [
   *    ['id' => 1, 'first_name' => 'John', 'last_name' => 'Doe'],
   *    ['id' => 11, 'first_name' => 'Andrew', 'last_name' => 'Williams'],
   *    ['id' => 99, 'first_name' => 'Albert', 'last_name' => 'Taylor'],
   *    ['id' => 550, 'first_name' => 'Mike', 'last_name' => 'Smith'],
   *    ['id' => 7, 'first_name' => 'Mike', 'last_name' => 'Williams'],
   * ];
   *
   * X::filter($arr, ['first_name' => 'Mike']);
   * // (array) [
   * //     ['id' => 550, 'first_name' => 'Mike', 'last_name' => 'Smith'],
   * //     ['id' => 7, 'first_name' => 'Mike', 'last_name' => 'Williams']
   * // ]
   *
   * X::filter($arr, function ($item) {
   *    return $item['first_name'] === 'Mike' && $item['last_name'] === 'Smith';
   * });
   * // (array) [['id' => 550, 'first_name' => 'Mike', 'last_name' => 'Smith']]
   *
   *
   * ```
   *
   * @param array $ar
   * @param array|callable $where
   * @return array
   */
  public static function filter(array $ar, $where): array
  {
    if (empty($where)) {
      return $ar;
    }

    if (is_array($where)) {
      $where = self::treatConditions($where);
    }

    $callable = is_callable($where);
    $isArrayFilter = is_array($where);

    $res = [];
    foreach ($ar as $item) {
      $ok = false;

      if ($callable) {
        $ok = (bool)$where($item);
      } elseif (!$isArrayFilter) {
        $ok = ($item === $where);
      } else {
        $ok = self::compareConditions((array)$item, $where);
      }

      if ($ok) {
        $res[] = $item;
      }
    }

    return $res;
  }

  /**
   * Filters the given array which satisfies the 'where' condition.
   *
   * ```php
   * $arr = [
   *    ['id' => 1, 'first_name' => 'John', 'last_name' => 'Doe'],
   *    ['id' => 11, 'first_name' => 'Andrew', 'last_name' => 'Williams'],
   *    ['id' => 99, 'first_name' => 'Albert', 'last_name' => 'Taylor'],
   *    ['id' => 550, 'first_name' => 'Mike', 'last_name' => 'Smith'],
   *    ['id' => 7, 'first_name' => 'Mike', 'last_name' => 'Williams'],
   * ];
   *
   * X::getRows($arr, ['last_name' => 'Williams']);
   * // (array) [
   * //     ['id' => 11, 'first_name' => 'Andrew', 'last_name' => 'Williams'],
   * //     ['id' => 7, 'first_name' => 'Mike', 'last_name' => 'Williams'],
   * // ]
   *
   * X::getRows($arr, function ($item) {
   *    return $item['first_name'] === 'Mike' && $item['last_name'] === 'Smith';
   * });
   * // (array) [['id' => 550, 'first_name' => 'Mike', 'last_name' => 'Smith']]
   * ```
   *
   * @param array $ar
   * @param array|callable $where
   * @return array
   */
  public static function getRows(array $ar, $where = null, array|null $order = null, int $limit = 0, int $start = 0): array
  {
    $res = $ar;
    if ($where) {
      $res = self::filter($res, $where);
    }

    if ($order) {
      self::sortBy($res, $order);
    }

    if ($start) {
      array_splice($res, 0, $start);
    }

    if ($limit) {
      return array_splice($res, 0, $limit);
    }

    return $res;
  }


  /**
   * Returns the sum of all values of the given field in the given array
   * Using an optional where condition to filter the result.
   *
   * ```php
   * $arr = [
   *    ['age' => 19, 'first_name' => 'John', 'last_name' => 'Doe'],
   *    ['age' => 11, 'first_name' => 'Andrew', 'last_name' => 'Williams'],
   *    ['age' => 25, 'first_name' => 'Albert', 'last_name' => 'Taylor'],
   *    ['age' => 36.5, 'first_name' => 'Mike', 'last_name' => 'Smith'],
   *    ['age' => 33, 'first_name' => 'Andrew', 'last_name' => 'Smith'],
   * ];
   *
   * X::sum($arr, 'age');
   * // (float) 19 + 11 + 25 + 36.5 + 33
   *
   * X::sum($arr, 'age', ['first_name' => 'Andrew']);
   * // (float) 11 + 33
   *
   * X::sum($arr, 'age', function ($item) {
   *     return $item['first_name'] === 'John' || $item['first_name'] === 'Mike';
   *  });
   * // (float) 19 + 36.5
   * ```
   *
   * @param array $ar
   * @param string $field
   * @param array|callable|null $where
   * @return float
   */
  public static function sum(array $ar, string $field, $where = null): float
  {
    $tot = (float)0;
    if ($res = $where ? self::filter($ar, $where) : $ar) {
      foreach ($res as $r) {
        $r    = (array)$r;
        $tot += (float)($r[$field]);
      }
    }

    return $tot;
  }


  /**
   * Returns the first row of an array that satisfies the where parameters ({@link find()).
   *
   * ```php
   * X::dump(X::getRow([[
   *    'id' => 1,
   *    'name' => 'Andrew',
   *    'fname' => 'Williams'
   *    ], [
   *   'id' => 2,
   *    'name' => 'Albert',
   *    'fname' => 'Taylor'
   *    ], [
   *    'id' => 3,
   *    'name' => 'Mike',
   *    'fname' => 'Smith'
   *    ], [
   *    'id' => 4,
   *    'name' => 'John',
   *    'fname' => 'White'
   *    ]], ['name' => 'Albert']));
   * // array [ "id" => 2, "name" => "Albert", "fname" => "Taylor", ]
   * ```
   *
   * @param array $r     The array
   * @param array|callable $where The where condition
   * @return bool|mixed
   *
   */
  public static function getRow(array $r, $where)
  {
    if (($res = self::search($r, $where)) !== null) {
      return $r[$res];
    }

    return null;
  }


  /**
   * Returns the first value of a specific field of an array that satisfies the where condition.
   *
   * ```php
   * X::dump(X::getField([[
   *    'id' => 1,
   *    'name' => 'Andrew',
   *    'fname' => 'Williams'
   *    ], [
   *   'id' => 2,
   *    'name' => 'Albert',
   *    'fname' => 'Taylor'
   *    ], [
   *    'id' => 3,
   *    'name' => 'Mike',
   *    'fname' => 'Smith'
   *    ], [
   *    'id' => 4,
   *    'name' => 'John',
   *    'fname' => 'White'
   *    ]], ['name' => 'Albert'],'id'));
   * // int 2
   * ```
   *
   * @param array  $r     The array
   * @param array|callable  $where The where condition
   * @param string $field The field where to look for
   * @return bool|mixed
   */
  public static function getField(array $r, $where, string $field)
  {
    if (($res = self::getRow($r, $where)) && isset($res[$field])) {
      return $res[$field];
    }

    return false;
  }


  /**
   * Returns a reference to a subarray targeted by an array $keys.
   *
   * ```php
   * $ar = [
   *  'session' => [
   *    'user' => [
   *      'profile' => [
   *        'admin' => [
   *          'email' => 'test@test.com'
   *        ]
   *      ]
   *    ]
   *  ]
   * ];
   * X::hdump(X::pick($ar,['session', 'user', 'profile', 'admin', 'email']));
   * // string test@test.com
   *
   * X::hdump(X::pick($ar,['session', 'user', 'profile', 'admin']));
   * // ["email"  =>  "test@test.com",]
   * ```
   * @param array $ar   The array
   * @param array $keys The array's keys
   * @return array|mixed
   */
  public static function pick(array $ar, array $keys)
  {
    while (count($keys)) {
      $r = array_shift($keys);
      if (is_array($ar) && array_key_exists($r, $ar)) {
        $ar = $ar[$r];
        if (!count($keys)) {
          return $ar;
        }
      }
    }
  }


  /**
   * Sorts the items of an array.
   *
   * ```php
   * $var = [3, 2, 5, 6, 1];
   * X::sort($var);
   * X::hdump($var);
   * // array [1,2,3,5,6]
   * ```
   *
   * @param $ar array The reference of the array to sort
   * @return void
   */
  public static function sort(array &$ar, bool $backward = false)
  {
    usort(
      $ar,
      function ($a, $b) use ($backward) {
        if (!Str::isNumber($a, $b)) {
          $a = str_replace('.', '0', str_replace('_', '1', Str::changeCase($a, 'lower')));
          $b = str_replace('.', '0', str_replace('_', '1', Str::changeCase($b, 'lower')));
          return $backward ? strcmp($b, $a) : strcmp($a, $b);
        }

        if ($a > $b) {
          return $backward ? -1 : 1;
        } elseif ($a == $b) {
          return 0;
        }

        return $backward ? 1 : -1;
      }
    );
  }


  /**
   * Sorts the items of an indexed array based on a given $key.
   *
   * ```php
   *  $v = [
   *    ['age'=>10, 'name'=>'thomas'],
   *    ['age'=>22, 'name'=>'John'],
   *    ['age'=>37, 'name'=>'Michael']
   *  ];
   *  X::sortBy($v,'name','desc');
   *  X::hdump($v);
   *  X::sortBy($v,'name','asc');
   *  X::hdump($v);
   *  X::sortBy($v,'age','asc');
   *  X::hdump($v);
   *  X::sortBy($v,'age','desc');
   *  X::hdump($v);
   * ```
   *
   * @param array            $ar  The array of data to sort
   * @param string|int|array $key The key to sort by
   * @param string           $dir The direction of the sort ('asc'|'desc')
   * @return array The sorted array
   * @throws Exception
   */
  public static function sortBy(array &$ar, string|int|array $key, string $dir = ''): array
  {
    $blackOrder = [false, null, 0, '', []];
    if (empty($key)) {
      return $ar;
    }

    // Process arguments
    if (is_array($key)) {
      $args = [];
      if (!array_is_list($key)) {
        foreach ($key as $k => $v) {
          if (!is_string($v) || !$k) {
            throw new Exception(X::_("Invalid order for sortBy"));
          }

          $args[] = ['key' => $k, 'dir' => strtolower($v) === 'desc' ? 'desc' : 'asc'];
        }
      }
      else {
        foreach ($key as $v) {
          if (!is_array($v)) {
            throw new Exception(X::_("Invalid order for sortBy"));
          }

          if (!isset($v['key']) && !isset($v['field'])) {
            throw new Exception(X::_("Invalid order for sortBy"));
          }

          $arg = [
            'key' => $v['key'] ?? $v['field'],
            'dir' => strtolower($v['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc'
          ];
          if (!$arg['key']) {
            throw new Exception(X::_("Invalid order for sortBy"));
          }

          $args[] = $arg;
        }
      }
    }
    else {
      $args = [['key' => $key, 'dir' => strtolower($dir) === 'desc' ? 'desc' : 'asc']];
    }

    usort(
      $ar,
      function ($a, $b) use ($args, $blackOrder) {
        foreach ($args as $arg) {
          $key = $arg['key'];
          if (!$key) {
            throw new Exception(X::_("the order must have a field or key and a dir key"));
          }

          $dir = $arg['dir'];
          if (!is_array($key)) {
            $key = [$key];
          }

          if (!is_array($a)) {
            throw new Exception(X::_("A is not an array"));
          }
          if (!is_array($b)) {
            throw new Exception(X::_("B is not an array"));
          }
          $v1 = self::pick($a, $key);
          $v2 = self::pick($b, $key);
          if ($v1 === $v2) {
            continue;
          }

          // Handle null/empty values
          if ($v1 === null || $v1 === '') {
            if ($v2 !== null && $v2 !== '') {
              return -1;
            }
            $pos1 = array_search($v1, $blackOrder, true);
            $pos2 = array_search($v2, $blackOrder, true);
            if ($pos1 !== false && $pos2 !== false) {
              return $pos1 - $pos2;
            }
          } elseif ($v2 === null || $v2 === '') {
            return 1;
          }

          $t1 = gettype($v1);
          $t2 = gettype($v2);
          // Handle arrays and objects
          if ($t1 === 'array') {
            if ($t2 !== 'array') {
              return 1;
            }
            $v1 = json_encode($v1);
            $v2 = json_encode($v2);
          } elseif ($t1 === 'object') {
            if ($t2 !== 'object') {
              return 1;
            }
            $v1 = json_encode($v1);
            $v2 = json_encode($v2);
          }

          // Compare values
          if ($dir === 'desc') {
            [$v1, $v2] = [$v2, $v1];
          }

          if (is_numeric($v1) && is_numeric($v2)) {
            return $v1 <=> $v2;
          }

          if ($t1 !== $t2) {
            return strcmp($t1, $t2);
          }

          if ($t1 === 'string') {
            // String comparison with case normalization
            $v1 = str_replace(['.', '_'], ['0', '1'], $v1);
            $v2 = str_replace(['.', '_'], ['0', '1'], $v2);
          }
        
          $res = strcmp($v1, $v2);
          if ($res !== 0) {
            return $res;
          }
        }

        return 0;
      }
    );

    return $ar;
  }
  /**
   * Checks if the operating system, from which PHP is executed, is Windows or not.
   * ```php
   * X::dump(X::isWindows());
   * // boolean false
   * ```
   *
   * @return bool
   */
  public static function isWindows(): bool
  {
    return strtoupper(Str::sub(PHP_OS, 0, 3)) == 'WIN';
  }


  /**
   * Makes a Curl call towards a URL and returns the result as a string.
   *
   * ```php
   *  $url = 'https://www.omdbapi.com/';
   *  $param = ['t'=>'la vita è bella'];
   *  X::hdump(X::curl($url,$param, ['POST' => false]));
   *
   * // object {
   * //   "Title":"La  vita  è  bella",
   * //   "Year":"1943",
   * //   "Rated":"N/A",
   * //   "Released":"26  May  1943",
   * //   "Runtime":"76  min",
   * //   "Genre":"Comedy"
   * //   "imdbRating":"7.9",
   * //   "imdbVotes":"50",
   * //   "imdbID":"tt0036502",
   * //   "Type":"movie",
   * //   "Response":"True"
   * // }
   * ```
   *
   * @param string $url
   * @param array  $param
   * @param array  $options
   * @return mixed
   */
  public static function curl(string $url, $param = null, array $options = ['post' => 1])
  {
    $ch               = curl_init();
    self::$_last_curl = $ch;
    $defined          = array_map('strtolower', array_keys($options));

    if (!in_array('returntransfer', $defined)) {
      curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    }

    if (is_object($param)) {
      $param = self::toArray($param);
    }

    if (defined('BBN_IS_SSL') && defined('BBN_IS_DEV') && BBN_IS_SSL && BBN_IS_DEV) {
      if (!in_array('ssl_verifypeer', $defined)) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
      }

      if (!in_array('ssl_verifyhost', $defined)) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
      }

      //curl_setopt($ch, CURLOPT_SAFE_UPLOAD, false);
    }

    $options = array_change_key_case($options, CASE_UPPER);
    foreach ($options as $opt => $val) {
      if (defined('CURLOPT_' . $opt)) {
        curl_setopt($ch, constant('CURLOPT_' . $opt), $val);
      }
    }

    if ($param) {
      if (!empty($options['POST'])) {
        if (!in_array('url', $defined)) {
          curl_setopt($ch, CURLOPT_URL, $url);
        }

        if (!in_array('postfields', $defined)) {
          curl_setopt($ch, CURLOPT_POSTFIELDS, $param);
        }
      } elseif (!empty($options['DELETE'])) {
        //die($url.'?'.http_build_query($param));
        if (!in_array('url', $defined)) {
          curl_setopt($ch, CURLOPT_URL, $url . '?' . http_build_query($param));
        }

        if (!in_array('customrequest', $defined)) {
          curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }
      } elseif (!in_array('url', $defined)) {
        curl_setopt($ch, CURLOPT_URL, $url . '?' . http_build_query($param));
      }
    } else {
      if (!in_array('url', $defined)) {
        curl_setopt($ch, CURLOPT_URL, $url);
      }

      if (!empty($options['DELETE']) && !in_array('customrequest', $defined)) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
      }
    }

    $r = curl_exec($ch);
    if (!$r) {
      self::log(["PROBLEME AVEC L'URL $url", curl_error($ch), curl_getinfo($ch)], 'curl');
    }

    return $r;
  }


  public static function lastCurlError()
  {
    if (self::$_last_curl) {
      return curl_error(self::$_last_curl);
    }

    return null;
  }


  public static function lastCurlCode()
  {
    if (self::$_last_curl) {
      $infos = curl_getinfo(self::$_last_curl);
      if ($infos) {
        return $infos['http_code'];
      }
    }

    return null;
  }


  public static function lastCurlInfo()
  {
    if (self::$_last_curl) {
      return curl_getinfo(self::$_last_curl);
    }

    return null;
  }


  /**
   * Returns the given array or object as a tree structure ready for a JS tree.
   *
   * ```php
   * X::hdump(X::getTree([['id' => 1,'name' => 'Andrew','fname' => 'Williams','children' =>[['name' => 'Emma','age' => 6],['name' => 'Giorgio','age' => 9]]], ['id' => 2,'name' => 'Albert','fname' => 'Taylor','children' =>[['name' => 'Esther','age' => 6],['name' => 'Paul','age' => 9]]], ['id' => 3,'name' => 'Mike','fname' => 'Smith','children' =>[['name' => 'Sara','age' => 6],['name' => 'Fred','age' => 9]]]]));
   * /* array [
   *    [ "text" => 0, "items" => [ [ "text" => "id: 1", ], [ "text" => "name: Andrew", ], [ "text" => "fname: Williams", ], [ "text" => "children", "items" => [ [ "text" => 0, "items" => [ [ "text" => "name: Emma", ], [ "text" => "age: 6", ], ], ], [ "text" => 1, "items" => [ [ "text" => "name: Giorgio", ], [ "text" => "age: 9", ], ], ], ], ], ], ], [ "text" => 1, "items" => [ [ "text" => "id: 2", ], [ "text" => "name: Albert", ], [ "text" => "fname: Taylor", ], [ "text" => "children", "items" => [ [ "text" => 0, "items" => [ [ "text" => "name: Esther", ], [ "text" => "age: 6", ], ], ], [ "text" => 1, "items" => [ [ "text" => "name: Paul", ], [ "text" => "age: 9", ], ], ], ], ], ], ], [ "text" => 2, "items" => [ [ "text" => "id: 3", ], [ "text" => "name: Mike", ], [ "text" => "fname: Smith", ], [ "text" => "children", "items" => [ [ "text" => 0, "items" => [ [ "text" => "name: Sara", ], [ "text" => "age: 6", ], ], ], [ "text" => 1, "items" => [ [ "text" => "name: Fred", ], [ "text" => "age: 9", ], ], ], ], ], ], ], ]
   * ```
   *
   * @param array $ar
   * @return array
   */
  public static function getTree($ar): array
  {
    $res = [];
    foreach ($ar as $k => $a) {
      $r = ['text' => $k];
      if (is_object($a)) {
        $a = self::toArray($a);
      }

      if (is_array($a)) {
        $r['items'] = self::getTree($a);
      } elseif (is_null($a)) {
        $r['text'] .= ': null';
      } elseif ($a === false) {
        $r['text'] .= ': false';
      } elseif ($a === true) {
        $r['text'] .= ': true';
      } else {
        $r['text'] .= ': ' . (string)$a;
      }

      array_push($res, $r);
    }

    return $res;
  }

  /**
   * Moves an index in the given array to a new index.
   *
   * ```php
   * $arr = [
   *    ['a' => 1, 'b' => 2],
   *    ['c' => 3, 'd' => 4],
   *    ['e' => 5, 'f' => 6]
   * ];
   *
   * X::move($arr, 0, 2);
   * // (array) [
   * //    ['c' => 3, 'd' => 4],
   * //    ['e' => 5, 'f' => 6],
   * //    ['a' => 1, 'b' => 2]
   * // ]
   * ```
   *
   * @param array $ar
   * @param int $old_index
   * @param int $new_index
   */
  public static function move(array &$ar, int $old_index, int $new_index): void
  {
    $out = array_splice($ar, $old_index, 1);
    array_splice($ar, $new_index, 0, $out);
  }


  /**
   * Returns a view of an array or object as a JS tree.
   *
   * ```php
   * X::dump(X::makeTree([['id' => 1,'name' => 'Andrew','fname' => 'Williams','children' =>[['name' => 'Emma','age' => 6],['name' => 'Giorgio','age' => 9]]], ['id' => 2,'name' => 'Albert','fname' => 'Taylor','children' =>[['name' => 'Esther','age' => 6],['name' => 'Paul','age' => 9]]], ['id' => 3,'name' => 'Mike','fname' => 'Smith','children' =>[['name' => 'Sara','age' => 6],['name' => 'Fred','age' => 9]]]]));
   * /* string
   *    0
   *      id: 1
   *      name: Andrew
   *      fname: Williams
   *      children:
   *        0
   *          name: Emma
   *          age: 6
   *        1
   *          name: Giorgio
   *          age: 9
   *    1
   *      id: 2
   *      name: Albert
   *      fname: Taylor
   *      children
   *        0
   *          name: Esther
   *          age: 6
   *        1
   *          name: Paul
   *          age: 9
   *    2
   *      id: 3
   *      name: Mike
   *      fname: Smith
   *      children
   *      0
   *        name: Sara
   *        age: 6
   *      1
   *        name: Fred
   *        age: 9
   * ```
   *
   * @param array $ar
   * @return string
   */
  public static function makeTree(array $ar): string
  {
    return "<bbn-tree :source='" . Str::escapeSquotes(json_encode(self::getTree($ar))) . "'></bbn-tree>";
  }


  /**
   * Formats a CSV line(s) and returns it as an array.
   * Adapted from http://us3.php.net/manual/en/function.fputcsv.php#87120
   *
   * ```php
   *  X::dump(X::fromCsv(
   *      '"141";"10/11/2002";"350.00";"1311742251"
   *      "142";"12/12/2002";"349.00";"1311742258"'
   * ));
   * // [ [ "141", "10/11/2002", "350.00", "1311742251", ], [ "142", "12/12/2002", "349.00", "1311742258", ], ]
   * ```
   *
   * @param string $st  The Csv string to format
   * @param string $del Deimiter
   * @param string $enc Enclosure
   * @param string $sep Separator
   * @return array
   */
  public static function fromCsv(string $st, $del = ';', $enc = '"', $sep = PHP_EOL): array
  {
    $r     = [];
    $lines = explode($sep, $st);
    foreach ($lines as $line) {
      $r[] = str_getcsv($line, $del, $enc, "\\");
    }

    return $r;
  }


  /**
   * Formats an array as a CSV string.
   * Adapted from http://us3.php.net/manual/en/function.fputcsv.php#87120
   *
   * ```php
   * X::dump(X::toCsv([["John", "Mike", "David", "Clara"],["White", "Red", "Green", "Blue"]]));
   * // John;Mike;David;Clara
   * // White;Red;Green;Blue
   * ```
   *
   * @param array  $data            The array to format
   * @param string $delimiter
   * @param string $enclosure
   * @param string $separator
   * @param bool   $encloseAll
   * @param bool   $nullToMysqlNull
   * @return string
   */


  public static function toCsv(array $data, $delimiter = ';', $enclosure = '"', $separator = PHP_EOL, $encloseAll = false, $nullToMysqlNull = false): string
  {
    $delimiter_esc = preg_quote($delimiter, '/');
    $enclosure_esc = preg_quote($enclosure, '/');

    $lines = [];
    foreach ($data as $d) {
      $output = [];
      foreach ($d as $field) {
        if ($field === null && $nullToMysqlNull) {
          $output[] = 'NULL';
          continue;
        }

        // Enclose fields containing $delimiter, $enclosure or whitespace
        if ($encloseAll || preg_match("/(?:$delimiter_esc|$enclosure_esc|\s)/", $field)) {
          $output[] = $enclosure . str_replace($enclosure, '\\' . $enclosure, $field) . $enclosure;
        } else {
          $output[] = $field;
        }
      }

      $lines[] = implode($delimiter, $output);
    }

    return self::join($lines, $separator);
  }


  /**
   * Checks if two files are the same.
   *
   * @param string $file1
   * @param string $file2
   * @param bool $strict
   * @return bool
   * @throws Exception
   */
  public static function isSame(string $file1, string $file2, $strict = false): bool
  {
    if (!is_file($file1) || !is_file($file2)) {
      throw new Exception("Boo! One of the files given to the X::is_same function doesn't exist");
    }

    $same = filesize($file1) === filesize($file2);
    if (!$strict || !$same) {
      return $same;
    }

    return filemtime($file1) === filemtime($file2);
  }


  /**
   * Retrieves values from the given array based on the given keys.
   *
   * ```php
   * $arr = ['a' => ['e' => 33, 'f' => 'foo'], 'b' => 2, 'c' => 3, 'd' => ['g' => 11]];
   *
   * X::retrieveArrayVar(['a', 'e'], $arr);
   * // (int) 33
   *
   * X::retrieveArrayVar(['a', 'f'], $arr);
   * // (string) "foo"
   *
   * X::retrieveArrayVar(['d'], $arr);
   * // (array) ['g' => 11]
   * ```
   *
   * @param array $props
   * @param array $ar
   * @return array|mixed
   * @throws Exception
   */
  public static function retrieveArrayVar(array $props, array &$ar)
  {
    $cur = &$ar;
    foreach ($props as $p) {
      if (is_array($cur) && array_key_exists($p, $cur)) {
        $cur = &$cur[$p];
      } else {
        throw new Exception("Impossible to find the value in the array");
      }
    }

    return $cur;
  }


  /**
   * Retrieves values from the given object based on the given properties.
   *
   * ```php
   * $obj = (object)['a' => (object)['e' => 33, 'f' => 'foo'], 'b' => 2, 'c' => 3, 'd' => (object)['g' => 11]];
   *
   *  X::retrieveObjectVar(['a', 'e'], $obj);
   * // (int) 33
   *
   * X::retrieveObjectVar(['a', 'f'], $obj);
   * // (string) foo
   *
   * X::retrieveObjectVar(['d'], $obj);
   * // (object) {'g' : 11}
   * ```
   *
   * @param array $props
   * @param object $obj
   * @return object
   * @throws Exception
   */
  public static function retrieveObjectVar(array $props, object $obj)
  {
    $cur = $obj;
    foreach ($props as $p) {
      if (is_object($cur) && property_exists($cur, $p)) {
        $cur = $cur->{$p};
      } else {
        throw new Exception("Impossible to find the value in the object");
      }
    }

    return $cur;
  }


  /**
   * Counts the properties of an object.
   *
   * ```php
   * $obj = (object)[
   *      'a' => 1,
   *      'b' => false,
   *      'c' => null
   * ];
   *
   * X::countProperties($obj);
   * // (int) 3
   *
   * ```
   *
   * @parma $obj
   * @return int
   */
  public static function countProperties(object $obj): int
  {
    return count(get_object_vars($obj));
  }


  /**
   * Creates an Excel file from a given array.
   *
   * @param array $data
   * @param string $file The file path
   * @param bool $with_titles Set it to false if you don't want the columns titles. Default true
   * @param array $cfg
   * @return bool
   * @throws \PhpOffice\PhpSpreadsheetException
   * @throws \PhpOffice\PhpSpreadsheet\WriterException
   */
  public static function toExcel(array $data, string $file, bool $with_titles = true, array $cfg = []): bool
  {
    if (!class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
      throw new Exception(X::_("You need the PhpOffice library to use this function"));
    }

    if ($cfg) {
      foreach ($data as $i => $d) {
        $t = [];
        foreach ($cfg['fields'] as $c) {
          if (isset($c['field'])) {
            $t[$c['field']] = $d[$c['field']] ?? null;
          }
        }
        $data[$i] = $t;
      }
    }

    $excel    = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet    = $excel->getActiveSheet();
    $ow       = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($excel);
    $can_save = false;
    if (empty($cfg)) {
      $todo    = [];
      $checked = false;
      foreach ($data as $d) {
        if (!$checked && !array_is_list($d)) {
          if ($with_titles) {
            $line1 = [];
            $line2 = [];
            foreach ($d as $k => $v) {
              $line1[] = $k;
              $line2[] = '';
            }

            $todo[] = $line1;
            $todo[] = $line2;
          }

          $checked = true;
        }

        $todo[] = array_values($d);
      }

      if (count($todo)) {
        $sheet->fromArray($todo, null, 'A1');
        $excel->getDefaultStyle()->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
        $can_save = true;
      }
    } else {
      if (
        isset($cfg['map'], $cfg['map']['callable'])
        && is_callable($cfg['map']['callable'])
      ) {
        array_walk($data, $cfg['map']['callable'], !empty($cfg['map']['params']) && is_array($cfg['map']['params']) ? $cfg['map']['params'] : []);
      }

      $dates = array_values(
        array_filter(
          $cfg['fields'],
          fn($c) => empty($c['hidden'])
            && (($c['type'] === 'date')
              || ($c['type'] === 'datetime')
              || ($c['type'] === 'isodate'))
        )
      );

      array_walk($data, function (&$item) use ($cfg, $dates): void {
        foreach ($cfg['fields'] as $field) {
          if (
            !isset($field['field'])
            || !isset($item[$field['field']])
          ) {
            continue;
          }

          if (!empty($field['hidden'])) {
            unset($item[$field['field']]);
          } else if (X::search($dates, ['field' => $field['field']]) !== null) {
            $item[$field['field']] = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($item[$field['field']]);
          }
        }
      });
      $end = count($data) + ($with_titles ? 1 : 0);
      $visible = array_values(array_filter($cfg['fields'], fn($field) => empty($field['hidden'])));
      foreach ($visible as $i => $field) {
        // Get cell object
        $cell = $sheet->getCell([$i + 1, $with_titles ? 2 : 1]);
        // Get colum name
        $column = $cell->getColumn();
        // Set auto width to the column
        $sheet->getColumnDimension($column)->setAutoSize(true);
        // Cell style object
        $style = $sheet->getStyle($column . ($with_titles ? '2' : '1') . ':' . $column . $end);
        // Get number format object
        $format = $style->getNumberFormat();
        // Set the vertical alignment to center
        $style->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);
        // Set the correct data type
        switch ($field['type']) {
          case 'integer':
            // Set code's format to number
            $format->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_NUMBER);
            break;
          case 'decimal':
            // Set code's format to decimal
            $format->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_NUMBER_00);
            break;
          case 'money':
            // Set code's format to currency
            $format->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_CURRENCY_EUR);
            break;
          case 'isodate':
            // Set code's format to ISO date
            $format->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_YYYYMMDD);
            // Set the horizontal alignment to center
            $style->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            break;
          case 'date':
            // Set code's format to date
            $format->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DDMMYYYY);
            // Set the horizontal alignment to center
            $style->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            break;
          case 'datetime':
            // Set code's format to datetime
            $format->setFormatCode('dd/mm/yyyy hh:mm');
            // Set the horizontal alignment to center
            $style->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            break;
          case 'boolean':
            // Set the horizontal alignment to center
            $style->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            break;
          case 'phone':
            // Set the custom format
            $format->setFormatCode('+#');
            break;
          case 'string':
          default:
            // Set code's format to text
            $format->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
            // Set wrap text
            $style->getAlignment()->setWrapText(true);
            break;
        }

        if ($with_titles) {
          $cell  = $sheet->getCell([$i + 1, 1]);
          $style = $cell->getStyle();
          // Set code's format to text
          $style->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
          // Set the horizontal alignment to center
          $style->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
          // Set bold to true
          $style->getFont()->setBold(true);
          // Set the column's title
          $cell->setValue($field['title'] ?? $field['field']);
        }
      }


      $sheet->fromArray($data, null, 'A' . ($with_titles ? '2' : '1'));
      $can_save = true;
    }

    if ($can_save) {
      try {
        $ow->save($file);
      } catch (Exception $e) {
        return false;
      }

      return is_file($file);
    }

    return false;
  }


  /**
   * Generate a random number between $min and $max using a given step.
   *
   * Examples:
   *  randomNum(4, 8, 0.01) → 6.87
   *  randomNum(1, 10, 1)   → 7
   *
   * @param int|float $min
   * @param int|float $max
   * @param int|float $step
   * @return int|float
   */
  public static function randomNum(int|float $min, int|float $max, int|float $step = 1): int|float
  {
    if ($step <= 0) {
      throw new InvalidArgumentException('Step must be greater than 0.');
    }

    if ($min > $max) {
      throw new InvalidArgumentException('Min must be less than or equal to max.');
    }

    // Determine decimal precision from step
    $decimals = 0;
    if (is_float($step)) {
      $stepStr = rtrim(rtrim(sprintf('%.14F', $step), '0'), '.');
      if (str_contains($stepStr, '.')) {
        $decimals = strlen(substr(strrchr($stepStr, '.'), 1));
      }
    }

    $factor = 10 ** $decimals;

    $minInt  = (int) round($min * $factor);
    $maxInt  = (int) round($max * $factor);
    $stepInt = (int) round($step * $factor);

    $stepsCount = intdiv($maxInt - $minInt, $stepInt);

    $randomStep = random_int(0, $stepsCount);

    $result = $minInt + ($randomStep * $stepInt);

    $final = $result / $factor;

    // Return int if no decimals
    return $decimals === 0 ? (int) $final : $final;
  }


  /**
   * Makes a UID.
   *
   * @param bool $binary Set it to true if you want a binary UID
   * @param bool $hypens Set it to true if you want hypens to seperate the UID
   * @return string|bynary
   */
  public static function makeUid($binary = false, $hyphens = false): string
  {
    $tmp = sprintf(
      $hyphens ? '%04x%04x-%04x-%04x-%04x-%04x%04x%04x' : '%04x%04x%04x%04x%04x%04x%04x%04x',
      // 32 bits for "time_low"
      mt_rand(0, 0xffff),
      mt_rand(0, 0xffff),
      // 16 bits for "time_mid"
      mt_rand(0, 0xffff),
      // 16 bits for "time_hi_and_version",
      // four most significant bits holds version number 4
      mt_rand(0, 0x0fff) | 0x4000,
      // 16 bits, 8 bits for "clk_seq_hi_res",
      // 8 bits for "clk_seq_low",
      // two most significant bits holds zero and one for variant DCE1.1
      mt_rand(0, 0x3fff) | 0x8000,
      // 48 bits for "node"
      mt_rand(0, 0xffff),
      mt_rand(0, 0xffff),
      mt_rand(0, 0xffff)
    );
    return $binary ? hex2bin($tmp) : $tmp;
  }


  /**
   * Converts a hex UID to a binary UID. You can also give an array or an object to convert the array's items or the object's properties.
   *
   * ```php
   *
   * X::convertUids('b39e594c261e4bba85f4994bc08657dc');
   * // (string) b"³žYL&\x1EKº…ô™KÀ†WÜ"
   *
   * X::convertUids(['b39e594c261e4bba85f4994bc08657dc, 'b39e594c261e4bba85f4994bc08657dc]);
   * // (array) [b"³žYL&\x1EKº…ô™KÀ†WÜ", b"³žYL&\x1EKº…ô™KÀ†WÜ"]
   *
   * X::convertUids((object)['uid' => 'b39e594c261e4bba85f4994bc08657dc, 'uid2' => 'b39e594c261e4bba85f4994bc08657dc]);
   * // (object) {'uid': b"³žYL&\x1EKº…ô™KÀ†WÜ", 'uid2': b"³žYL&\x1EKº…ô™KÀ†WÜ"}
   *
   * ```
   *
   * @param string|array|object $st
   * @return string
   */
  public static function convertUids($st)
  {
    if (is_array($st) || is_object($st)) {
      foreach ($st as &$s) {
        $s = self::convertUids($s);
      }
    } elseif (Str::isUid($st)) {
      $st = hex2bin($st);
    }

    return $st;
  }


  /**
   * Compares two float numbers with the given operator.
   *
   * ```php
   * X::compareFloats(2.0, 4.0, '<');
   * // (bool) true
   *
   *  X::compareFloats(2.56222223, 2.56222223, '<=')
   * // (bool) true
   *
   * X::compareFloats(2.5623, 2.5623, '<')
   * // (bool) false
   * ```
   *
   * @param float  $v1 Value 1
   * @param float  $v2 Value 2
   * @param string $op Operator
   * @param int    $pr Precision
   * @return boolean
   */
  public static function compareFloats($v1, $v2, string $op = '===', int $pr = 4): bool
  {
    $v1 = round((float)$v1 * pow(10, $pr));
    $v2 = round((float)$v2 * pow(10, $pr));
    switch ($op) {
      case '===':
        return $v1 === $v2;
      case '==':
        return $v1 == $v2;
      case '>=':
        return $v1 >= $v2;
      case '<=':
        return $v1 <= $v2;
      case '>':
        return $v1 > $v2;
      case '<':
        return $v1 < $v2;
    }

    return false;
  }

  public static function fixJson($json)
  {
    $newJSON = '';

    $jsonLength = Str::len($json);
    $escaped = false;
    $opened_b = 0;
    $opened_cb = 0;
    $unescaped = false;
    $squotes = false;
    $dquotes = false;
    $current = '';
    $end_value = false;
    $end_prop = false;
    $last_quotes = '';
    $prop = false;
    $last_char = '';
    for ($i = 0; $i < $jsonLength; $i++) {
      //var_dump($a);
      $add = '';
      $a = $json[$i];
      switch ($a) {
        case '\\':
          if ($escaped) {
            $escaped = false;
            $unescaped = true;
          } else {
            $escaped = true;
          }
          break;
        case '"':
          if (!$escaped && !$squotes) {
            $dquotes = !$dquotes;
            $last_quotes = '"';
          }
          break;
        case "'":
          if (!$escaped && !$dquotes) {
            $squotes = !$squotes;
            $last_quotes = "'";
          }
          break;
        case '{':
          if (!$dquotes && !$squotes) {
            $opened_cb++;
            $last_quotes = "";
          }
          break;
        case '}':
          if (!$dquotes && !$squotes) {
            $opened_cb--;
            $end_value = true;
            if ($last_char === ',') {
              $newJSON = Str::sub($newJSON, 0, -1);
            }
          }
          break;
        case '[':
          if (!$dquotes && !$squotes) {
            $opened_b++;
            $last_quotes = "";
          }
          break;
        case ']':
          if (!$dquotes && !$squotes) {
            $opened_b--;
            $end_value = true;
            if ($last_char === ',') {
              $newJSON = Str::sub($newJSON, 0, -1);
            }
          }
          break;
        case ':':
          if (!$dquotes && !$squotes) {
            $end_prop = true;
          }
          break;
        case ',':
          if (!$dquotes && !$squotes) {
            $end_value = true;
          }
          break;
        case '/':
          if ($last_char !== '\\') {
            //$current .= '\\';
          }
          break;
        default:
          if ($escaped) {
            $escaped = false;
          }
          if ($unescaped) {
            $unescaped = false;
          }
      }
      if ($end_prop) {
        if ($last_quotes === '"') {
          $add .= $current;
        } elseif ($last_quotes === "'") {
          $current = trim($current);
          $add .= '"' . Str::escapeDquote(Str::unescapeSquote(Str::sub($current, 1, -1))) . '":';
        } else {
          $add .= '"' . Str::escapeDquote($current) . '":';
        }

        $end_prop = false;
      } elseif ($end_value) {
        if ($current) {
          if ($last_quotes) {
            $current = trim($current);
            $add .= '"' . Str::escapeDquote(Str::sub($current, 1, -1)) . '"';
          } else {
            $add .= Str::escapeDquote($current);
          }

          if ($a !== ' ') {
            $add .= $a;
          }
        } else {
          $current .= $a;
        }
        $last_quotes = "";
        $end_value = false;
      } elseif (!$dquotes && !$squotes && (($a === '[') || ($a === '{'))) {
        $add .= $a;
      } elseif ($dquotes || $squotes || ($a !== ' ')) {
        $current .= $a;
      }

      if ($add) {
        $newJSON .= $add;
        $current = '';
      }

      if ($a !== ' ') {
        $last_char = $a;
      }
    }

    if ($current) {
      $newJSON .= $current;
    }

    return $newJSON;
  }


  /**
   * Encodes an array's values to the base64 encoding scheme. You can also convert the resulting array into a JSON string (default).
   *
   * ```php
   *
   * X::jsonBase64Encode(['a' => 'Hello World!', 'b' => 2]);
   * // (string) '{"a":"SGVsbG8gV29ybGQh","b":2}'
   *
   * X::jsonBase64Encode(['a' => 'Hello World!'], false);
   * // (array) ['a' => 'SGVsbG8gV29ybGQh']
   *
   * ```
   *
   * @param array   $arr
   * @param boolean $json
   * @return string|array
   */
  public static function jsonBase64Encode(array $arr, $json = true)
  {
    $res = [];
    foreach ($arr as $i => $a) {
      if (is_array($a)) {
        $res[$i] = self::jsonBase64Encode($a, false);
      } elseif (is_string($a)) {
        $res[$i] = base64_encode($a);
      } else {
        $res[$i] = $a;
      }
    }

    return $json ? json_encode($res) : $res;
  }


  /**
   * Decodes the base64 array's values. You can also give a JSON string of an array.
   *
   * ```php
   *
   * X::jsonBase64Decode(['a' => 'SGVsbG8gV29ybGQh', 'b' => ['c' => base64_encode('Rm9v')]]);
   * // (array) ['a' => 'Hello World!', 'b' => ['c' => 'Foo']]
   *
   * X::jsonBase64Decode('{"a":"SGVsbG8gV29ybGQh","b":{"c":"Rm9v"}}');
   * // (array) ['a' => 'Hello World!', 'b' => ['c' => 'Foo']]
   *
   * ```
   *
   * @param string|array $st
   * @return array|null
   */
  public static function jsonBase64Decode($st): ?array
  {
    $res = is_string($st) ? json_decode($st, true) : $st;
    if (is_array($res)) {
      foreach ($res as $i => $a) {
        if (is_array($a)) {
          $res[$i] = self::jsonBase64Decode($a);
        } elseif (is_string($a)) {
          $res[$i] = base64_decode($a);
        } else {
          $res[$i] = $a;
        }
      }

      return $res;
    }

    return null;
  }


  /**
   * Creates an associative array based on the first array's value.
   *
   * ```php
   * $arr = [
   *          [
   *            'a' => 'foo',
   *            'b' => 'bar'
   *          ],
   *          [
   *            'a' => 'foo2',
   *            'b' => 'bar2'
   *          ]
   *        ];
   *
   * X::indexByFirstVal($arr);
   * // (array) ['foo' => 'bar', 'foo2' => 'bar2']
   * ```
   *
   * @param array $ar
   * @return array
   */
  public static function indexByFirstVal(array $ar): array
  {
    if (empty($ar) || !isset($ar[0]) || !count($ar[0])) {
      return $ar;
    }

    $cols     = array_keys($ar[0]);
    $idx      = array_shift($cols);
    $num_cols = count($cols);
    $res      = [];
    foreach ($ar as $d) {
      $index = $d[$idx];
      unset($d[$idx]);
      $res[$index] = $num_cols > 1 ? $d : $d[$cols[0]];
    }

    return $res;
  }


  /**
   * Join array elements with a string
   *
   * ```php
   *
   * X::join(['foo', 'bar']);
   * // (string) "foobar"
   *
   * X::join(['foo', 'bar'], ' ');
   * // (string) "foo bar"
   *
   * ```
   *
   * @param array $ar
   * @param string $glue
   * @return string
   */
  public static function join(array $ar, string $glue = ''): string
  {
    return implode($glue, $ar);
  }


  /**
   * Split a string by a string
   *
   * ```php
   *
   * X::concat('foo bar', ' ');
   * // (array) ['foo', 'bar']
   *
   * X::concat('foo,bar', ',');
   * // (array) ['foo', 'bar']
   *
   * ```
   *
   * @param string $st
   * @param string $separator
   * @return array
   */
  public static function concat(string $st, string $separator): array
  {
    return explode($separator, $st);
  }


  /**
   * Split a string by a string
   *
   * ```php
   *
   * X::split('foo bar', ' ');
   * // (array) ['foo', 'bar']
   *
   * X::split('foo,bar', ',');
   * // (array) ['foo', 'bar']
   *
   * ```
   *
   * @param string $st
   * @param string $separator
   * @return array
   */
  public static function split(string $st, string $separator): array
  {
    if ($separator === '') {
      return [$st];
    }

    $result = mb_split(preg_quote($separator, '/'), $st);
    return is_array($result) ? array_values($result) : [];
  }


  /**
   * Searches from start to end.
   *
   * ```php
   *
   * X::indexOf(['a', 'b', 'c'], 'b');
   * // (int) 1
   *
   * X::indexOf(['a', 'b', 'c'], 'b', 2);
   * // (int) -1
   *
   * X::indexOf('foobar', 'bar');
   * // (int) 3
   *
   * X::indexOf('foobar', 'bar', 4);
   * // (int) -1
   *
   * ```
   *
   * @param $subject
   * @param $search
   * @param int $start
   * @return int
   */
  public static function indexOf($subject, $search, int $start = 0): int
  {
    $res = false;
    if (is_array($subject)) {
      $i = 0;
      foreach ($subject as $s) {
        if (($i >= $start) && ($s === $search)) {
          $res = $i;
          break;
        } else {
          $i++;
        }
      }
    } elseif (is_string($subject)) {
      $res = Str::pos($subject, $search, $start);
    }

    return $res === false ? -1 : $res;
  }


  /**
   * Searches from end to start
   *
   * ```php
   *
   * X::lastIndexOf(['a', 'b', 'c', 'd'], 'c', 3);
   * // (int) 1
   *
   * X::lastIndexOf('foobar', 'bar');
   * // (int) 3
   *
   * X::lastIndexOf('foobar', 'bar', 4);
   * // (int) -1
   *
   * X::lastIndexOf('foobarbar', 'bar');
   * // (int) 6
   *
   * ```
   * @param $subject
   * @param $search
   * @param int|null $start
   * @return int
   */
  public static function lastIndexOf($subject, $search, ?int $start = null): int
  {
    $res = false;
    if (is_array($subject)) {
      $i = count($subject) - 1;
      if ($i) {
        if ($start > 0) {
          if ($start > $i) {
            return -1;
          }

          $i = $start;
        } elseif ($start < 0) {
          $i -= $start;
          if ($i < 0) {
            return -1;
          }
        }

        foreach ($subject as $s) {
          if (($i <= $start) && ($s === $search)) {
            $res = $i;
            break;
          } else {
            $i--;
          }
        }
      }
    } elseif (is_string($subject)) {
      if ($start > 0) {
        $start = Str::len($subject) - (Str::len($subject) - $start);
      }

      $res = Str::rpos($subject, $search, $start);
    }

    return $res === false ? -1 : $res;
  }


  /**
   * ```php
   *
   * X::output(1, true, null, 'foo', ['a', 'b'], (object)['a' => 1, 'b' => ['c' => 2, 'd' => 3]]);
   * // (string)
   * // "1
   * // true
   * // null
   * // foo
   * //
   * // [
   * //   "a",
   * //   "b",
   * // ]
   * //
   * //
   * // {
   * //   "a": 1,
   * //   "b": {
   * //     "c": 2,
   * //     "d": 3,
   * //   },
   * // }
   *
   *
   * "
   *
   * ```
   */
  public static function output()
  {
    $wrote = false;
    foreach (func_get_args() as $a) {
      if ($a === null) {
        $st = 'null';
      } elseif ($a === true) {
        $st = 'true';
      } elseif ($a === false) {
        $st = 'false';
      } elseif (Str::isNumber($a)) {
        $st = $a;
      } elseif (!is_string($a)) {
        $st = self::getDump($a);
      } else {
        $st = $a;
      }

      if ($st) {
        $wrote = true;
        echo $st . PHP_EOL;
      }
    }

    if ($wrote) {
      //ob_end_flush();
    }
  }


  /**
   * Converts an array of associative arrays into a JSONL string.
   *
   * This function takes an array of associative arrays and converts each array element into a JSON string. 
   * Each JSON string is separated by a newline character, creating a JSONL (JSON Lines) format string.
   *
   * @param array $arr The array of associative arrays to be converted into JSONL.
   * @return string A JSONL string where each line is a JSON-encoded representation of an element from the input array.
   */
  public static function toJsonl(array $arr)
  {
    $res = '';
    foreach ($arr as $a) {
      $res .= json_encode($a) . PHP_EOL;
    }

    return $res;
  }


  /**
   * Converts a JSONL string into an array of associative arrays.
   *
   * This function parses a JSONL string, where each line is a JSON-encoded string, into an array of associative arrays. 
   * It throws an exception if any line in the JSONL string cannot be decoded into JSON.
   *
   * @param string $str The JSONL string to be converted into an array of associative arrays.
   * @return array An array of associative arrays decoded from the JSONL string.
   * @throws Exception if a line in the JSONL string cannot be decoded into JSON.
   */
  public static function fromJsonl(string $str)
  {
    $res = [];
    $lines = explode(PHP_EOL, $str);
    foreach ($lines as $line) {
      $ar = json_decode($line, true);
      if ($ar === null && json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception("Error decoding JSON line");
      }

      $res[] = $ar;
    }

    return $res;
  }

  /**
   * Generate a normalized MD5 hash of any variable.
   *
   * - Scalars → hashed directly
   * - Arrays → associative keys sorted recursively
   * - stdClass → converted to array and normalized
   * - Other objects → returned unchanged
   *
   * @param mixed $value
   * @return string
   */
  public static function makeHash($value): string
  {
    // If it's an object but NOT stdClass → return as-is
    if (is_object($value) && !($value instanceof stdClass)) {
      throw new Exception("Only stdClass objects can be hashed");
    }

    $normalized = self::normalizeData($value);

    return hash('xxh3', serialize($normalized));
  }

  /**
   * Recursively normalize arrays and stdClass objects.
   */
  public static function normalizeData($value)
  {
    // Convert stdClass to array
    if ($value instanceof stdClass) {
      $value = (array) $value;
    }

    if (is_array($value)) {

      // Detect associative array
      if (!array_is_list($value)) {
        ksort($value); // normalize key order
      }

      foreach ($value as $k => $v) {
        $value[$k] = self::normalizeData($v);
      }
    }

    return $value;
  }


  /**
   * @param $name
   * @param $arguments
   * @return mixed|null
   */
  public static function __callStatic($name, $arguments)
  {
    if ((Str::pos($name, 'is_') === 0) && function_exists($name)) {
      $res = null;
      foreach ($arguments as $a) {
        $res = $name($a);
        if (!$res) {
          return $res;
        }
      }

      return $res;
    }

    if (!method_exists(self::class, $name)) {
      throw new Exception(self::_("Undefined Method $name"));
    }
  }
}
