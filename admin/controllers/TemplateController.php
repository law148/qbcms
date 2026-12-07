<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\PluginManager;

/**
 * 模板在线编辑控制器
 *
 * 功能：
 * - index:   模板目录树 + 文件列表
 * - edit:    编辑指定模板文件（GET 展示表单，POST 保存）
 * - preview: 预览模板文件（GET，展示渲染结果）
 * - restore: 恢复上一版（POST，从备份目录恢复）
 *
 * 安全约束：
 * 1. 默认仅超级管理员可用（权限点 template_edit）
 * 2. 只允许操作 template/ 目录内 .html 文件
 * 3. include 路径限制：通过模板标签闭合校验拦截路径穿越
 * 4. 保存前自动备份到 data/backup/template/，保留最近 20 份备份
 * 5. 保存前进行标签闭合校验（{qbcms:...}、{include:...}、{if}、{foreach}、{var:...}）
 * 6. 路径注入防护：realpath 校验 + 前缀匹配 + 后缀白名单
 */
class TemplateController extends Controller
{
    private $templateDir;
    private $backupDir;
    private $maxBackups = 20;
    private $allowedExt = ['html', 'htm', 'css', 'js'];

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
        // 不依赖 ROOT_PATH 常量（新装生成的 config.php 可能未定义），直接用 __DIR__ 计算项目根目录
        $rootDir = dirname(__DIR__, 2);
        $this->templateDir = $rootDir . '/template';
        $this->backupDir   = $rootDir . '/data/backup/template';
    }

    /**
     * 会员公共模板伪主题（映射到 MEMBER_TEMPLATE_PATH）
     * 在主题下拉中展示为 "__member__"，编辑/保存/恢复均落到 static/member 公共目录
     */
    private function memberThemeName() {
        return '__member__';
    }

    /**
     * 插件模板伪主题前缀（如 __plugin_album），映射到 app/plugins/{name}/templates
     */
    private function pluginThemePrefix() {
        return '__plugin_';
    }

    /**
     * 获取某主题对应模板文件根目录（含公共会员模板与插件模板伪主题）
     */
    private function themeBaseDir($theme) {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) return false;
        if ($theme === $this->memberThemeName()) {
            return defined('MEMBER_TEMPLATE_PATH') ? MEMBER_TEMPLATE_PATH : false;
        }
        // 插件模板伪主题：__plugin_{name} → app/plugins/{name}/templates
        $prefix = $this->pluginThemePrefix();
        if (strpos($theme, $prefix) === 0) {
            $name = substr($theme, strlen($prefix));
            if ($name === '' || strpos($name, '..') !== false) return false;
            $pluginDir = (defined('APP_PATH') ? APP_PATH : dirname(__DIR__, 2) . '/app') . '/plugins/' . $name;
            $dir = $pluginDir . '/templates';
            return is_dir($dir) ? $dir : false;
        }
        return $this->templateDir . '/' . $theme;
    }

    /**
     * 模板目录树 + 文件列表
     */
    public function index() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        // 默认展开 default 主题
        $theme = input('theme', 'default', 'get');
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) {
            $theme = 'default';
        }
        $themeDir = $this->themeBaseDir($theme);

        $tree = [];
        $themeList = [];

        // 扫描所有主题
        if (is_dir($this->templateDir)) {
            $dh = opendir($this->templateDir);
            while (($entry = readdir($dh)) !== false) {
                if ($entry === '.' || $entry === '..' || !is_dir($this->templateDir . '/' . $entry)) continue;
                $themeList[] = $entry;
            }
            closedir($dh);
        }
        // 会员公共模板伪主题（static/member）
        if (defined('MEMBER_TEMPLATE_PATH') && is_dir(MEMBER_TEMPLATE_PATH)) {
            $themeList[] = $this->memberThemeName();
        }

        // 插件模板伪主题（已启用插件且含 templates/ 目录）
        $pluginLabels = [];
        try {
            $pm = new PluginManager();
            $enabled = $pm->getEnabled();
            foreach ($enabled as $pName => $pMeta) {
                $pDir = (defined('APP_PATH') ? APP_PATH : dirname(__DIR__, 2) . '/app') . '/plugins/' . $pName . '/templates';
                if (is_dir($pDir)) {
                    $themeName = $this->pluginThemePrefix() . $pName;
                    $themeList[] = $themeName;
                    $pluginLabels[$themeName] = ($pMeta['title'] ?? $pName) . '（插件模板）';
                }
            }
        } catch (\Throwable $e) {
            // 插件表异常时不阻塞主题列表（插件模板主题缺失）
        }

        // 当前主题目录树（伪主题目录不存在时由 buildTree 返回空）
        if ($themeDir !== false && is_dir($themeDir)) {
            $tree = $this->buildTree($themeDir, $theme);
        }

        $this->adminDisplay('template_index', [
            'themes'        => $themeList,
            'current'       => $theme,
            'tree'          => $tree,
            'pluginLabels'  => $pluginLabels,
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑模板文件（GET 展示 / POST 保存）
     */
    public function edit() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $file = input('file', '', 'get');
        $theme = input('theme', 'default', 'get');

        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false) {
            $this->adminDisplay('error', [
                'message' => '文件路径非法或不在模板目录内',
                'admin'   => $this->getAdmin(),
            ]);
            return;
        }

        // POST 保存
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            return $this->handleSave($resolved, $file, $theme);
        }

        // GET 展示编辑表单
        $content = file_exists($resolved) ? file_get_contents($resolved) : '';
        $backups = $this->getBackupList($theme, $file);
        $warnings = [];

        // 预检查 include 路径（公共会员模板按主题片段渲染，include 校验放行 vi validateIncludes）
        preg_match_all('/\{include:([^}]+)\}/', $content, $matches);
        if (!empty($matches[1]) && $theme !== $this->memberThemeName()) {
            $themeReal = realpath($this->themeBaseDir($theme));
            foreach ($matches[1] as $incFile) {
                if ($themeReal === false) continue;
                $incPath = $themeReal . '/' . $incFile;
                $incReal = realpath($incPath);
                if ($incReal === false || !$this->isPathInside($incReal, $themeReal)) {
                    $warnings[] = '包含文件路径可能越界: ' . $incFile;
                }
            }
        }

        $this->adminDisplay('template_edit', [
            'file'      => $file,
            'theme'     => $theme,
            'content'   => $content,
            'backups'   => $backups,
            'warnings'  => $warnings,
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 恢复上一版（POST / Ajax）
     */
    public function restore() {
        if (!$this->hasPermission('template_edit')) {
            $this->json(['success' => false, 'message' => '无权限执行恢复操作']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        $file = input('file', '', 'post');
        $theme = input('theme', 'default', 'post');
        $backupName = input('backup', '', 'post');

        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false) {
            $this->json(['success' => false, 'message' => '文件路径非法']);
            return;
        }

        $backupFile = $this->resolveBackupPath($backupName, $theme);
        if ($backupFile === false || !file_exists($backupFile)) {
            $this->json(['success' => false, 'message' => '备份文件不存在或路径非法']);
            return;
        }

        // 恢复前再次备份当前版本（回退保险）
        $this->createBackup($resolved, $theme, $file);

        if (!copy($backupFile, $resolved)) {
            $this->json(['success' => false, 'message' => '恢复失败']);
            return;
        }

        $this->json(['success' => true, 'message' => '已恢复到选定版本']);
    }

    /**
     * 预览模板文件（GET）
     */
    public function preview() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $file = input('file', '', 'get');
        $theme = input('theme', 'default', 'get');

        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false) {
            http_response_code(404);
            echo '文件不存在或路径非法';
            return;
        }

        $content = file_exists($resolved) ? file_get_contents($resolved) : '';

        // 输出纯文本预览（不执行 PHP，仅展示原始代码）
        header('Content-Type: text/plain; charset=utf-8');
        echo $content;
        exit;
    }

    /* ==================== 私有方法 ==================== */

    /**
     * 处理保存逻辑（POST）
     */
    private function handleSave($resolved, $file, $theme) {
        $content = input('content', '', 'post');
        // 校验 content 字段存在
        if (!isset($_POST['content'])) {
            $this->json(['success' => false, 'message' => '内容不能为空']);
            return;
        }

        // 标签闭合校验
        $validation = $this->validateTemplateTags($content);
        if (!$validation['valid']) {
            $this->json([
                'success' => false,
                'message' => '标签语法错误: ' . $validation['message'],
                'line'    => $validation['line'] ?? null,
            ]);
            return;
        }

        // include 路径校验
        $includeCheck = $this->validateIncludes($content, $theme);
        if (!$includeCheck['valid']) {
            $this->json([
                'success' => false,
                'message' => '包含路径错误: ' . $includeCheck['message'],
            ]);
            return;
        }

        // 保存前自动备份
        $this->createBackup($resolved, $theme, $file);

        // 写入文件
        $bytes = file_put_contents($resolved, $content);
        if ($bytes === false) {
            $this->json(['success' => false, 'message' => '文件写入失败，请检查目录权限']);
            return;
        }

        $this->json([
            'success'   => true,
            'message'   => '保存成功',
            'backup'    => true,
            'bytes'     => $bytes,
        ]);
    }

    /**
     * 构建目录树（递归）
     */
    private function buildTree($dir, $theme, $prefix = '') {
        $items = [];
        if (!is_dir($dir)) return $items;

        $dh = opendir($dir);
        if (!$dh) return $items;

        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            $relative = $prefix ? $prefix . '/' . $entry : $entry;

            if (is_dir($path)) {
                $sub = $this->buildTree($path, $theme, $relative);
                $items[] = [
                    'name'    => $entry,
                    'type'    => 'dir',
                    'path'    => $relative,
                    'children'=> $sub,
                ];
            } else {
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                if (!in_array($ext, $this->allowedExt)) continue;
                $items[] = [
                    'name'    => $entry,
                    'type'    => 'file',
                    'path'    => $relative,
                    'size'    => $this->formatSize(filesize($path)),
                    'mtime'   => date('Y-m-d H:i:s', filemtime($path)),
                    'ext'     => $ext,
                ];
            }
        }
        closedir($dh);

        // 目录在前，文件在后，均按名称排序
        usort($items, function ($a, $b) {
            if ($a['type'] !== $b['type']) return $a['type'] === 'dir' ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });

        return $items;
    }

    /**
     * 解析并校验模板文件路径
     * @return string|false
     */
    private function resolveTemplatePath($relative, $theme = 'default') {
        if (empty($relative)) return false;
        // 只允许 .html/.htm/.css/.js
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowedExt)) return false;

        // 防路径注入
        $relative = str_replace('\\', '/', $relative);
        if (strpos($relative, '..') !== false) return false;
        if (strpos($relative, './') !== false) return false;
        if ($relative[0] === '/') return false;

        $themeDir = realpath($this->themeBaseDir($theme));
        if ($themeDir === false) return false;

        $path = realpath($themeDir . '/' . $relative);
        if ($path === false) {
            // 文件不存在时检查父目录是否在范围内
            $dir = realpath(dirname($themeDir . '/' . $relative));
            if ($dir === false || !$this->isPathInside($dir, $themeDir)) return false;
            return $themeDir . '/' . $relative;
        }

        if (!$this->isPathInside($path, $themeDir)) return false;
        if (!is_file($path) && !is_writable(dirname($path))) return false;

        return $path;
    }

    /**
     * 校验模板标签闭合
     * @return array ['valid' => bool, 'message' => string, 'line' => int|null]
     */
    private function validateTemplateTags($content) {
        $lines = explode("\n", $content);
        $stack = [];
        $lineNum = 1;

        // 逐行扫描
        foreach ($lines as $line) {
            // 匹配成对标签：{qbcms:xxx ...} ... {/qbcms:xxx}
            // 先找开标签
            if (preg_match_all('/\{qbcms:(\w+)[^}]*\}/', $line, $openMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($openMatches[1] as $match) {
                    $tag = $match[0];
                    // 排除自闭合或伪标签（如 guestbook_pagination 不需要闭合）
                    $noClose = [
                        'guestbook_pagination', 'pagination',
                        // 站点变量（单标签，直接替换，无需闭合）
                        'site_name', 'site_keywords', 'site_description',
                        'site_name_global', 'site_keywords_global', 'site_description_global',
                        'site_email', 'site_qq', 'site_wechat', 'site_url', 'site_icp', 'site_beian',
                        'site_copyright', 'site_status', 'site_close_reason', 'site_logo', 'site_stats_code',
                        'contact_phone', 'contact_address', 'contact_wechat_qrcode',
                        'guestbook_name', 'guestbook_url', 'guestbook_keywords', 'guestbook_description', 'guestbook_image',
                        'page_url',
                    ];
                    // slider 单形式（含 name 属性）无需闭合，闭合形式（如 id 属性）需配对
                    if ($tag === 'slider' && strpos($line, 'name=') !== false) {
                        continue;
                    }
                    if (!in_array($tag, $noClose)) {
                        $stack[] = ['tag' => $tag, 'line' => $lineNum];
                    }
                }
            }
            // 找闭标签
            if (preg_match_all('/\{\/qbcms:(\w+)\}/', $line, $closeMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($closeMatches[1] as $match) {
                    $tag = $match[0];
                    if (empty($stack)) {
                        return ['valid' => false, 'message' => '多余的闭合标签 {/qbcms:' . $tag . '}', 'line' => $lineNum];
                    }
                    $last = array_pop($stack);
                    if ($last['tag'] !== $tag) {
                        return [
                            'valid'   => false,
                            'message' => '标签不匹配：开启 {qbcms:' . $last['tag'] . '}（第' . $last['line'] . '行）与关闭 {/qbcms:' . $tag . '}（第' . $lineNum . '行）不配对',
                            'line'    => $lineNum,
                        ];
                    }
                }
            }
            $lineNum++;
        }

        if (!empty($stack)) {
            $last = end($stack);
            return ['valid' => false, 'message' => '标签未闭合：{qbcms:' . $last['tag'] . '}（第' . $last['line'] . '行）', 'line' => $last['line']];
        }

        // 检查 {if} / {/if} 配对（简单计数）
        $ifOpen = substr_count($content, '{if');
        $ifClose = substr_count($content, '{/if}');
        if ($ifOpen !== $ifClose) {
            return ['valid' => false, 'message' => '{if} 与 {/if} 数量不匹配（开启 ' . $ifOpen . '，关闭 ' . $ifClose . '）'];
        }

        // 检查 {foreach} / {/foreach} 配对
        $forOpen = substr_count($content, '{foreach');
        $forClose = substr_count($content, '{/foreach}');
        if ($forOpen !== $forClose) {
            return ['valid' => false, 'message' => '{foreach} 与 {/foreach} 数量不匹配（开启 ' . $forOpen . '，关闭 ' . $forClose . '）'];
        }

        return ['valid' => true, 'message' => ''];
    }

    /**
     * 校验 include 路径不越界
     */
    private function validateIncludes($content, $theme) {
        preg_match_all('/\{include:([^}]+)\}/', $content, $matches);
        if (empty($matches[1])) return ['valid' => true, 'message' => ''];

        if ($theme === $this->memberThemeName()) {
            // 公共会员模板：允许 include 命中任一主题目录或公共目录的片段（head/header/footer）
            // 校验范围：禁止穿越与绝对路径即可，目录归属由渲染期解析
            foreach ($matches[1] as $incFile) {
                $incFile = trim($incFile);
                if (strpos($incFile, '..') !== false || strpos($incFile, './') !== false || $incFile[0] === '/') {
                    return ['valid' => false, 'message' => '包含路径非法: ' . $incFile];
                }
            }
            return ['valid' => true, 'message' => ''];
        }

        $themeDir = realpath($this->themeBaseDir($theme));
        if ($themeDir === false) return ['valid' => false, 'message' => '主题目录不存在'];

        foreach ($matches[1] as $incFile) {
            $incFile = trim($incFile);
            if (strpos($incFile, '..') !== false) {
                return ['valid' => false, 'message' => '包含路径禁止穿越: ' . $incFile];
            }
            $incPath = realpath($themeDir . '/' . $incFile);
            if ($incPath === false) {
                // 文件不存在，检查目录是否在范围内
                $incDir = realpath(dirname($themeDir . '/' . $incFile));
                if ($incDir === false || !$this->isPathInside($incDir, $themeDir)) {
                    return ['valid' => false, 'message' => '包含路径越界: ' . $incFile];
                }
            } else {
                if (!$this->isPathInside($incPath, $themeDir)) {
                    return ['valid' => false, 'message' => '包含路径越界: ' . $incFile];
                }
            }
        }

        return ['valid' => true, 'message' => ''];
    }

    /**
     * 创建模板备份
     * @param string $filePath 模板物理路径
     * @param string $theme    主题名
     * @param string $key      备份标识（模板相对路径，如 member/login.html；目录分隔符转为 __ 防同名冲突）
     */
    private function createBackup($filePath, $theme, $key) {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) return;
        if (!is_dir($this->backupDir)) {
            @mkdir($this->backupDir, 0755, true);
        }
        $backupBase = realpath($this->backupDir);
        if ($backupBase === false) return;
        $themeBackupDir = $backupBase . '/' . $theme;
        if (!is_dir($themeBackupDir)) {
            @mkdir($themeBackupDir, 0755, true);
        }
        $themeBackupDir = realpath($themeBackupDir);
        if ($themeBackupDir === false || !$this->isPathInside($themeBackupDir, $backupBase)) return;

        $backupKey = str_replace('/', '__', $key);
        $backupName = $backupKey . '_' . date('Ymd_His') . '.bak';
        $backupPath = $themeBackupDir . '/' . $backupName;

        if (file_exists($filePath)) {
            copy($filePath, $backupPath);
        }

        $this->cleanupBackups($theme, $key);
    }

    /**
     * 获取某文件的备份列表（按时间倒序）
     * @param string $theme 主题名
     * @param string $key   模板相对路径（如 member/login.html），目录分隔符转为 __
     */
    private function getBackupList($theme, $key) {
        $dir = $this->backupDir . '/' . $theme;
        if (!is_dir($dir)) return [];

        $files = [];
        $dh = opendir($dir);
        if (!$dh) return [];

        $prefix = str_replace('/', '__', $key) . '_';
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || substr($entry, 0, strlen($prefix)) !== $prefix) continue;
            $path = $dir . '/' . $entry;
            if (!is_file($path)) continue;
            $files[] = [
                'name'  => $entry,
                'time'  => date('Y-m-d H:i:s', filemtime($path)),
                'size'  => $this->formatSize(filesize($path)),
            ];
        }
        closedir($dh);

        usort($files, function($a, $b) {
            return strcmp($b['name'], $a['name']);
        });

        return $files;
    }

    /**
     * 清理超期备份，保留最近 N 个
     */
    private function cleanupBackups($theme, $key) {
        $backups = $this->getBackupList($theme, $key);
        if (count($backups) <= $this->maxBackups) return;

        $toDelete = array_slice($backups, $this->maxBackups);
        $dir = $this->backupDir . '/' . $theme;
        foreach ($toDelete as $item) {
            @unlink($dir . '/' . $item['name']);
        }
    }

    /**
     * 判断路径是否位于指定目录内（SEC-15）
     *
     * 统一分隔符后按“目录 + 分隔符”比较，避免 /theme/default2 被误判为
     * /theme/default 的子路径；路径等于目录本身时视为在目录内。
     *
     * @param  string $path
     * @param  string $dir
     * @return bool
     */
    private function isPathInside($path, $dir) {
        $path = rtrim(str_replace('\\', '/', (string)$path), '/');
        $dir  = rtrim(str_replace('\\', '/', (string)$dir), '/');
        if ($path === '' || $dir === '') {
            return false;
        }
        return $path === $dir || strpos($path, $dir . '/') === 0;
    }

    /**
     * 解析并校验备份文件路径
     */
    private function resolveBackupPath($name, $theme) {
        if (empty($name)) return false;
        if (preg_match('/\.\./', $name)) return false;
        if (!preg_match('/^[\w\-\.]+_\d{8}_\d{6}\.bak$/', $name)) return false;

        $dir = realpath($this->backupDir . '/' . $theme);
        if ($dir === false) return false;

        $path = realpath($dir . '/' . $name);
        if ($path === false) return false;
        if (!$this->isPathInside($path, $dir)) return false;
        if (!is_file($path)) return false;

        return $path;
    }

    /**
     * 格式化文件大小
     */
    private function formatSize($bytes) {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 2) . ' KB';
        if ($bytes < 1073741824) return round($bytes / 1048576, 2) . ' MB';
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
