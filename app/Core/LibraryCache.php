<?php
/**
 * LibraryCache — 文件库递归列举结果的缓存与失效（P1 性能）
 *
 * 背景
 * ----
 * 后台「从文件库选择」需要一次性递归列举上传目录下的图片；图片量增大后，每次打开弹窗
 * 都重新遍历 + 组装 + 排序会明显拖慢。这里把列举结果缓存到 cache/library/，并按下述规则复用：
 *
 * 失效规则
 * --------
 *   1) 「目录 mtime 指纹」判定：每次请求只扫浅层目录（见 MAX_DIR_DEPTH）算出指纹，与缓存记录比对；
 *      指纹一致即数据未变 → 直接复用缓存列表，跳过全量文件遍历；
 *   2) 指纹不一致（新增/删除文件或日期目录等导致近层目录 mtime 变化）→ 立即重新遍历并刷新缓存；
 *   3) 每个库根（uploads 根或会员根）对应一个缓存文件；源文件内容变更时其所在目录 mtime 同样变化，
 *      因此「按 mtime 失效」覆盖新增、删除与覆盖写入。
 *
 * 说明：指纹只覆盖浅层目录（默认 3 层，足以覆盖 subdir + 年/月/日 与 member/{ID}/年/月/日 结构），
 *       成本远低于遍历全部文件与逐文件 stat；深层新增文件会改变其近层目录的 mtime，从而触发重建。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

final class LibraryCache
{
    /** 目录 mtime 指纹的扫描深度 */
    const MAX_DIR_DEPTH = 3;

    /** 单次列举的最大文件数（保护超大站点） */
    const MAX_FILES = 20000;

    /**
     * 缓存目录绝对路径（不带末尾斜杠）
     * @return string
     */
    public static function dir()
    {
        $cache = defined('CACHE_PATH')
            ? (string)CACHE_PATH
            : (dirname(dirname(__DIR__)) . '/cache');
        return str_replace('\\', '/', rtrim($cache, '/')) . '/library';
    }

    /**
     * 递归列举目录下的图片文件（带缓存）
     *
     * @param string $absRoot 绝对目录路径（uploads 根或会员根）
     * @param string $key     缓存键（区分库根，如 'lib|E:/.../uploads/member/4/'）
     * @param array  $exts    允许的图片扩展名
     * @return array [ ['filename' => 相对该根的路径, 'filesize' => int, 'mtime' => int], ... ]
     */
    public static function enumerate($absRoot, $key, array $exts)
    {
        $absRoot = str_replace('\\', '/', rtrim((string)$absRoot, '/'));
        if ($absRoot === '' || !is_dir($absRoot)) {
            return [];
        }

        $cacheFile = self::dir() . '/' . md5($key) . '.json';
        $cached = self::read($cacheFile);

        // 目录 mtime 指纹：只扫浅层目录，成本远低于遍历全部文件；
        // 指纹一致即数据未变，直接复用缓存列表（跳过全量遍历）。
        $fingerprint = self::dirFingerprint($absRoot);
        if ($cached !== null && isset($cached['fingerprint']) && (string)$cached['fingerprint'] === $fingerprint) {
            return self::normalizeList($cached['list']);
        }

        // 指纹不一致（或首次）：重新遍历并刷新缓存
        $list = self::walk($absRoot, $exts);
        self::write($cacheFile, ['built_at' => time(), 'fingerprint' => $fingerprint, 'list' => $list]);
        return self::normalizeList($list);
    }

    /**
     * 读取缓存文件
     * @param string $file
     * @return array|null
     */
    private static function read($file)
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['list']) || !is_array($data['list'])) {
            return null;
        }
        $data['built_at'] = isset($data['built_at']) ? (int)$data['built_at'] : 0;
        $data['fingerprint'] = isset($data['fingerprint']) ? (string)$data['fingerprint'] : '';
        return $data;
    }

    /**
     * 原子写入缓存文件
     * @param string $file
     * @param array  $data
     */
    private static function write($file, array $data)
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }
        if (@file_put_contents($tmp, $json) === false) {
            return;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /**
     * 目录 mtime 指纹（只扫到 MAX_DIR_DEPTH 层，成本远低于全量遍历）
     * @param string $absRoot
     * @return string
     */
    private static function dirFingerprint($absRoot)
    {
        $parts = [];
        self::collectDirMtimes($absRoot, 0, self::MAX_DIR_DEPTH, $parts);
        sort($parts);
        return md5(implode('|', $parts));
    }

    /**
     * 收集浅层目录的 mtime
     * @param string $dir
     * @param int    $depth
     * @param int    $maxDepth
     * @param array  $parts
     */
    private static function collectDirMtimes($dir, $depth, $maxDepth, array &$parts)
    {
        if (!is_dir($dir)) {
            return;
        }
        $parts[] = $depth . ':' . (int)@filemtime($dir);
        if ($depth >= $maxDepth) {
            return;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path)) {
                self::collectDirMtimes($path, $depth + 1, $maxDepth, $parts);
            }
        }
    }

    /**
     * 实际遍历（全量）
     * @param string $absRoot
     * @param array  $exts
     * @return array
     */
    private static function walk($absRoot, array $exts)
    {
        $out = [];
        $prefixLen = strlen($absRoot) + 1;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absRoot, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $base = $item->getFilename();
            if ($base === '' || $base[0] === '.') {
                continue;
            }
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            if (!in_array($ext, $exts, true)) {
                continue;
            }
            $out[] = [
                'filename' => str_replace('\\', '/', substr($item->getPathname(), $prefixLen)),
                'filesize' => (int)$item->getSize(),
                'mtime'    => (int)$item->getMTime(),
            ];
            if (count($out) >= self::MAX_FILES) {
                break;
            }
        }
        return $out;
    }

    /**
     * 规整缓存读出的列表（防御损坏数据）
     * @param array $list
     * @return array
     */
    private static function normalizeList($list)
    {
        $out = [];
        foreach ((array)$list as $row) {
            if (!is_array($row) || !isset($row['filename'])) {
                continue;
            }
            $out[] = [
                'filename' => (string)$row['filename'],
                'filesize' => isset($row['filesize']) ? (int)$row['filesize'] : 0,
                'mtime'    => isset($row['mtime']) ? (int)$row['mtime'] : 0,
            ];
        }
        return $out;
    }
}