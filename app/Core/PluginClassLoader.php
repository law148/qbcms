<?php

namespace qbcms\Core;

/**
 * 插件类自动加载解析器
 *
 * 统一解析插件相关的两类命名空间，替代历史上针对内置插件（album）的硬编码映射，
 * 使内置插件与第三方插件走同一套规则：
 *
 *   1. plugin\{name}\{sub}\{Class}
 *      → app/plugins/{name}/{sub}/{Class}.php
 *      其中 {sub} 支持单复数目录容错（model ↔ models、controller ↔ controllers、
 *      view ↔ views、template ↔ templates、asset ↔ assets）；先按字面目录查找，
 *      找不到再尝试其单复数别名，保证 controller/ 与 controllers/ 这类同名目录各自命中。
 *      {name} 目录同时尝试原名与下划线转连字符形式（editor_tinymce ↔ editor-tinymce）。
 *
 *   2. qbcms\Plugin\{Name}\{sub}\{Class}
 *      → app/plugins/{dir}/{sub}/{Class}.php
 *      其中 {dir} 由 {Name} 推导，依次尝试全小写、驼峰转连字符（EditorTinymce →
 *      editor-tinymce）、下划线转连字符三种形式；
 *      qbcms\Plugin\{Name}（无后续段）映射到 app/plugins/{dir}/Plugin.php，即插件主类。
 *
 * 仅返回真实存在的文件路径；无法解析时返回 null，由调用方决定后续行为。
 */
class PluginClassLoader
{
    /**
     * 子目录单复数别名表（字面目录命中优先，别名仅在字面缺失时兜底）
     *
     * @var array<string,string>
     */
    private static $subAliases = [
        'model'      => 'models',
        'models'     => 'model',
        'controller' => 'controllers',
        'controllers' => 'controller',
        'view'       => 'views',
        'views'      => 'view',
        'template'   => 'templates',
        'templates'  => 'template',
        'asset'      => 'assets',
        'assets'     => 'asset',
    ];

    /**
     * 解析类名对应的插件类文件路径
     *
     * @param  string $class 完整类名或已规范化的斜杠形式
     * @return string|null 存在的文件绝对路径；无法解析返回 null
     */
    public static function resolve($class)
    {
        $class = ltrim(str_replace('\\', '/', (string)$class), '/');

        if (strpos($class, 'plugin/') === 0) {
            return self::resolvePlugin(substr($class, strlen('plugin/')));
        }

        if (strpos($class, 'qbcms/Plugin/') === 0) {
            return self::resolveMain(substr($class, strlen('qbcms/Plugin/')));
        }

        return null;
    }

    /**
     * 解析 plugin\{name}\... 命名空间
     *
     * @param  string $rest 去掉 `plugin/` 前缀后的斜杠路径
     * @return string|null
     */
    private static function resolvePlugin($rest)
    {
        $segments = explode('/', $rest);

        // 仅一段：保持历史行为，直接映射到 plugins/{Class}.php
        if (count($segments) < 2) {
            $file = self::pluginBase() . '/' . $rest . '.php';
            return is_file($file) ? $file : null;
        }

        $name = array_shift($segments);
        if ($name === '' || $name === null) {
            return null;
        }

        $dirs = array_values(array_unique([
            $name,
            str_replace('_', '-', $name),
        ]));

        return self::probe($dirs, $segments);
    }

    /**
     * 解析 qbcms\Plugin\{Name}\... 命名空间
     *
     * @param  string $rest 去掉 `qbcms/Plugin/` 前缀后的斜杠路径
     * @return string|null
     */
    private static function resolveMain($rest)
    {
        $segments = explode('/', $rest);
        $name = array_shift($segments);

        if ($name === '' || $name === null) {
            return null;
        }

        $lower = strtolower($name);
        $dirs = array_values(array_unique([
            $lower,
            self::kebab($name),
            str_replace('_', '-', $lower),
        ]));

        // 无后续段：映射到插件主类 Plugin.php
        if (empty($segments)) {
            foreach ($dirs as $dir) {
                $file = self::pluginBase() . '/' . $dir . '/Plugin.php';
                if (is_file($file)) {
                    return $file;
                }
            }
            return null;
        }

        return self::probe($dirs, $segments);
    }

    /**
     * 在给定插件目录候选下探测类文件，字面目录优先、单复数别名兜底
     *
     * @param  array<int,string> $dirs    插件目录名候选
     * @param  array<int,string> $segments 插件目录之后到类名之间的路径段；末段为类名
     * @return string|null
     */
    private static function probe(array $dirs, array $segments)
    {
        $file = array_pop($segments);
        if ($file === '' || $file === null) {
            return null;
        }

        $variants = [$segments];
        if (!empty($segments) && isset(self::$subAliases[$segments[0]])) {
            $alt = $segments;
            $alt[0] = self::$subAliases[$segments[0]];
            $variants[] = $alt;
        }

        foreach ($dirs as $dir) {
            foreach ($variants as $pathSegments) {
                $path = self::pluginBase() . '/' . $dir;
                if (!empty($pathSegments)) {
                    $path .= '/' . implode('/', $pathSegments);
                }
                $path .= '/' . $file . '.php';

                if (is_file($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * 插件根目录（app/plugins）
     *
     * @return string
     */
    private static function pluginBase()
    {
        if (defined('APP_PATH')) {
            return rtrim(APP_PATH, '/\\') . '/plugins';
        }

        return dirname(__DIR__, 2) . '/plugins';
    }

    /**
     * 驼峰名转连字符小写（EditorTinymce → editor-tinymce）
     *
     * @param  string $name
     * @return string
     */
    private static function kebab($name)
    {
        $kebab = preg_replace('/(?<!^)([A-Z])/', '-$1', (string)$name);
        return strtolower($kebab);
    }
}