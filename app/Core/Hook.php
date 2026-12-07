<?php
/**
 * Hook 事件中心
 *
 * 提供类似 WordPress 的 Action / Filter 机制：
 * - Action（动作）：核心在关键点触发，插件注册回调执行副作用（如发通知、记日志）。
 * - Filter（过滤）：核心传递值给插件修改后返回，用于改变数据或行为。
 *
 * 单例模式，全站共用同一实例。
 * 兼容 PHP 7.4+
 */
namespace qbcms\Core;

class Hook
{
    /** @var self|null */
    private static $instance = null;

    /** @var array 监听器列表 event => [[priority, callback, once, id], ...] */
    private $listeners = [];

    /** @var int 内部 ID 计数器 */
    private $idCounter = 0;

    /** @var bool|null 调试模式开关缓存（null=未读取） */
    private static $debugMode = null;

    /** @var string 触发日志文件路径（相对站点根目录） */
    const LOG_FILE = '/data/logs/hook.log';

    /**
     * 获取单例
     * @return self
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 调试模式是否开启（后台「Hook调试」设置）
     * 开启后每次触发事件都会写入日志文件，便于插件开发调试
     * @return bool
     */
    public function isDebugEnabled()
    {
        if (self::$debugMode === null) {
            self::$debugMode = (function_exists('site_config') && \site_config('hook_debug', '0') === '1');
        }
        return self::$debugMode;
    }

    /**
     * 强制刷新调试模式缓存（后台保存设置后调用）
     */
    public function refreshDebug()
    {
        self::$debugMode = null;
        return $this->isDebugEnabled();
    }

    /**
     * 记录一次事件触发日志（仅调试模式开启时生效）
     *
     * @param string $event   事件标识
     * @param int    $count   监听器数量
     * @param array  $args    参数概要
     * @return bool
     */
    private function writeLog($event, $count, array $args = [])
    {
        if (!$this->isDebugEnabled()) {
            return false;
        }

        $root = defined('ROOT_PATH') ? ROOT_PATH : (defined('QBCMS') ? dirname(__DIR__, 2) : dirname(__DIR__, 2));
        $file = $root . self::LOG_FILE;
        $dir  = dirname($file);

        // 目录不存在则自动创建
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        // 日志文件超过 2MB 时轮转一次（备份后重建）
        if (is_file($file) && filesize($file) > 2 * 1024 * 1024) {
            @rename($file, $file . '.old');
        }

        // 参数概要：只保留标量与数组长度，避免记录敏感/冗长数据
        $summary = [];
        foreach ($args as $arg) {
            if (is_scalar($arg) || $arg === null) {
                $summary[] = is_string($arg) ? (strlen($arg) > 80 ? substr($arg, 0, 80) . '...' : $arg) : var_export($arg, true);
            } elseif (is_array($arg)) {
                $summary[] = 'array(' . count($arg) . ')';
            } elseif ($arg instanceof \Closure) {
                $summary[] = 'Closure';
            } elseif (is_object($arg)) {
                $summary[] = 'object(' . get_class($arg) . ')';
            } else {
                $summary[] = gettype($arg);
            }
        }

        $line = '[' . date('Y-m-d H:i:s') . '] event=' . $event
              . ' listeners=' . $count
              . ' args=[' . implode(', ', $summary) . ']'
              . PHP_EOL;

        return @file_put_contents($file, $line, FILE_APPEND) !== false;
    }

    /**
     * 注册事件监听器（Action 或 Filter 共用）
     *
     * @param string   $event    事件标识（如 'article.after_create'）
     * @param callable $callback 回调函数
     * @param int      $priority 优先级（数字越小越先执行，默认 10）
     * @param bool     $once     是否只执行一次后自动移除
     * @return int 监听器 ID（用于后续移除）
     */
    public function addListener($event, callable $callback, $priority = 10, $once = false)
    {
        $event = $this->normalizeEvent($event);
        $id = ++$this->idCounter;

        $this->listeners[$event][] = [
            'priority' => (int)$priority,
            'callback' => $callback,
            'once'     => (bool)$once,
            'id'       => $id,
        ];

        // 每次添加后重新按优先级排序
        $this->sortListeners($event);

        return $id;
    }

    /**
     * 注册一次性监听器（触发一次后自动移除）
     *
     * @param string   $event    事件标识
     * @param callable $callback 回调函数
     * @param int      $priority 优先级（默认 10）
     * @return int 监听器 ID
     */
    public function once($event, callable $callback, $priority = 10)
    {
        return $this->addListener($event, $callback, $priority, true);
    }

    /**
     * 移除指定回调的事件监听器
     *
     * @param string   $event    事件标识
     * @param callable $callback 要移除的回调（传入时用的同一个 callable）
     * @return bool 是否成功移除
     */
    public function removeListener($event, callable $callback)
    {
        $event = $this->normalizeEvent($event);
        if (!isset($this->listeners[$event])) {
            return false;
        }

        $found = false;
        $this->listeners[$event] = array_values(array_filter($this->listeners[$event], function ($item) use ($callback, &$found) {
            // 严格比较闭包不可行，这里用 spl_object_hash 处理对象方法，函数名直接比较
            $same = $this->isSameCallback($item['callback'], $callback);
            if ($same) {
                $found = true;
            }
            return !$same;
        }));

        if (empty($this->listeners[$event])) {
            unset($this->listeners[$event]);
        }

        return $found;
    }

    /**
     * 按 ID 移除监听器
     *
     * @param int $id 监听器 ID
     * @return bool
     */
    public function removeById($id)
    {
        $id = (int)$id;
        foreach ($this->listeners as $event => &$items) {
            $originalCount = count($items);
            $items = array_values(array_filter($items, function ($item) use ($id) {
                return $item['id'] !== $id;
            }));
            if (count($items) < $originalCount) {
                if (empty($items)) {
                    unset($this->listeners[$event]);
                }
                return true;
            }
        }
        return false;
    }

    /**
     * 移除指定事件的所有监听器，或全部事件
     *
     * 为兼容插件按 `plugin.{name}.*` 约定整批注销钩子，本方法额外支持尾部 `*` 通配：
     * 传入 `'plugin.album.*'` 等同移除所有以 `plugin.album.` 为前缀的事件监听。
     *
     * @param string|null $event 事件标识（支持尾部 `*` 通配），null 表示移除全部
     * @return void
     */
    public function removeAll($event = null)
    {
        if ($event === null) {
            $this->listeners = [];
            return;
        }

        $event = $this->normalizeEvent($event);

        // 尾部通配：转交前缀移除，避免退化为不退化的精确匹配（空操作）
        if (substr($event, -1) === '*') {
            $this->removeByPrefix(rtrim($event, '*'));
            return;
        }

        unset($this->listeners[$event]);
    }

    /**
     * 移除所有以指定前缀开头的事件监听器
     *
     * 插件注册的钩子统一采用 `plugin.{name}.{event}` 命名约定，
     * 停用 / 卸载插件时需按前缀整批清除其监听器。
     *
     * @param string $prefix 事件名前缀（小写、点号分隔，如 'plugin.album.'）
     * @return int 被移除的事件数量
     */
    public function removeByPrefix($prefix)
    {
        $prefix = $this->normalizeEvent($prefix);
        if ($prefix === '') {
            return 0;
        }

        $removed = 0;
        foreach (array_keys($this->listeners) as $event) {
            if (strpos($event, $prefix) === 0) {
                unset($this->listeners[$event]);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * 触发 Action（动作事件，不关心返回值）
     *
     * @param string $event  事件标识
     * @param mixed  ...$args 传递给监听器的参数
     * @return void
     */
    public function trigger($event, ...$args)
    {
        $event = $this->normalizeEvent($event);
        if (!isset($this->listeners[$event])) {
            $this->writeLog($event, 0, $args);
            return;
        }

        $toRemove = [];
        foreach ($this->listeners[$event] as $item) {
            call_user_func_array($item['callback'], $args);
            if ($item['once']) {
                $toRemove[] = $item['id'];
            }
        }

        // 移除一次性监听器
        foreach ($toRemove as $id) {
            $this->removeById($id);
        }

        $this->writeLog($event, count($this->listeners[$event] ?? []), $args);
    }

    /**
     * 触发 Filter（过滤事件，每个监听器接收并修改值后返回）
     *
     * @param string $event  事件标识
     * @param mixed  $value  初始值
     * @param mixed  ...$args 额外参数
     * @return mixed 经过所有监听器修改后的最终值
     */
    public function filter($event, $value, ...$args)
    {
        $event = $this->normalizeEvent($event);
        if (!isset($this->listeners[$event])) {
            $this->writeLog($event, 0, $args);
            return $value;
        }

        $toRemove = [];
        foreach ($this->listeners[$event] as $item) {
            $result = call_user_func_array($item['callback'], array_merge([$value], $args));
            // 如果回调返回 null 且没有 return，则保留原值
            if ($result !== null) {
                $value = $result;
            }
            if ($item['once']) {
                $toRemove[] = $item['id'];
            }
        }

        foreach ($toRemove as $id) {
            $this->removeById($id);
        }

        $this->writeLog($event, count($this->listeners[$event] ?? []), $args);

        return $value;
    }

    /**
     * 获取某事件已注册的监听器列表（用于调试）
     *
     * @param string $event 事件标识
     * @return array
     */
    public function getListeners($event)
    {
        $event = $this->normalizeEvent($event);
        return $this->listeners[$event] ?? [];
    }

    /**
     * 获取所有已注册的事件名称
     *
     * @return array
     */
    public function getEvents()
    {
        return array_keys($this->listeners);
    }

    /**
     * 检查某事件是否有监听器
     *
     * @param string $event 事件标识
     * @return bool
     */
    public function hasListeners($event)
    {
        $event = $this->normalizeEvent($event);
        return !empty($this->listeners[$event]);
    }

    /**
     * 获取监听器总数
     *
     * @return int
     */
    public function count()
    {
        $count = 0;
        foreach ($this->listeners as $items) {
            $count += count($items);
        }
        return $count;
    }

    /**
     * 规范化事件名称（统一小写，点号分隔）
     *
     * @param string $event
     * @return string
     */
    private function normalizeEvent($event)
    {
        return strtolower(trim($event));
    }

    /**
     * 按优先级排序监听器（数字小的在前）
     *
     * @param string $event
     */
    private function sortListeners($event)
    {
        usort($this->listeners[$event], function ($a, $b) {
            return $a['priority'] <=> $b['priority'];
        });
    }

    /**
     * 比较两个回调是否相同（支持函数名、类方法、闭包）
     *
     * @param callable $a
     * @param callable $b
     * @return bool
     */
    private function isSameCallback(callable $a, callable $b)
    {
        // 都是字符串（函数名或静态方法）
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }

        // 都是数组（类方法）
        if (is_array($a) && is_array($b)
            && count($a) === 2 && count($b) === 2
            && is_string($a[1]) && is_string($b[1])
        ) {
            return $a[0] === $b[0] && $a[1] === $b[1];
        }

        // 都是闭包
        if ($a instanceof \Closure && $b instanceof \Closure) {
            return spl_object_hash($a) === spl_object_hash($b);
        }

        return false;
    }

    /**
     * 获取触发日志文件路径
     * @return string
     */
    public function logFilePath()
    {
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
        return $root . self::LOG_FILE;
    }

    /**
     * 读取触发日志（倒序，最近的在最前）
     *
     * @param int $maxLines 最多返回行数
     * @return array ['lines' => [...], 'size' => 文件字节数, 'exists' => bool]
     */
    public function readLog($maxLines = 200)
    {
        $file = $this->logFilePath();
        if (!is_file($file)) {
            return ['lines' => [], 'size' => 0, 'exists' => false];
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return ['lines' => [], 'size' => @filesize($file) ?: 0, 'exists' => true];
        }

        // 只保留最后 maxLines 行并反向
        $lines = array_slice($lines, -$maxLines);
        return [
            'lines'  => array_reverse($lines),
            'size'   => filesize($file),
            'exists' => true,
        ];
    }

    /**
     * 清空触发日志
     * @return bool
     */
    public function clearLog()
    {
        $file = $this->logFilePath();
        if (!is_file($file)) {
            return true;
        }
        return @file_put_contents($file, '') !== false;
    }
}
