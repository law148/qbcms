<?php
/**
 * 编辑器统一加载器（阶段1：委托 qbcms\Core\Editor 驱动管理器）
 *
 * 内置驱动仅 kindeditor（默认），UEditor / TinyMCE 由 app/plugins 下插件提供；
 * 驱动的资源标签与初始化脚本统一由 Editor 管理器按 site_config('editor_type')
 * 解析（无效或插件缺失时自动回落）。
 *
 * 用法（在视图末尾 </form> 之后）：
 *   <?php require __DIR__ . '/editor.php'; ?>
 *   <?php editor_scripts(); ?>
 *   <script>
 *   <?php editor_init('textarea[name="content"]', ['height' => '400px']); ?>
 *   </script>
 *
 * 或简写：
 *   <?php editor_full('content', 'textarea[name="content"]', ['height' => '400px']); ?>
 */

if (!class_exists(\qbcms\Core\Editor::class)) {
    $__editorCore = dirname(__DIR__, 2) . '/app/Core/Editor.php';
    if (is_file($__editorCore)) {
        require_once $__editorCore;
    }
    unset($__editorCore);
}

if (!function_exists('editor_scripts')) {
    /**
     * 输出当前生效编辑器所需的 CSS/JS 标签
     */
    function editor_scripts() {
        echo \qbcms\Core\Editor::assetsHTML();
    }
}

if (!function_exists('editor_init')) {
    /**
     * 输出编辑器初始化 JS 代码（纯 JS，不含 <script> 标签）
     *
     * @param string      $selector  CSS 选择器，如 'textarea[name="content"]'
     * @param array       $options   可选：height, upload_url 等
     * @param string|null $id        DOM id（透传给驱动；也兼容传入已注册驱动 id）
     */
    function editor_init($selector, $options = [], $id = null) {
        echo \qbcms\Core\Editor::initJS($selector, $options, $id);
    }
}

if (!function_exists('editor_full')) {
    /**
     * 一键输出：先输出 scripts，再输出 <script> 包裹的 init
     *
     * @param string|null $id         DOM id（可复用为选择器）
     * @param string      $selector   CSS 选择器
     * @param array       $options
     */
    function editor_full($id, $selector, $options = []) {
        echo \qbcms\Core\Editor::render($selector, $id, $options);
    }
}