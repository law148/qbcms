<?php
/**
 * 模板管理视图 - 目录树
 *
 * @var array  $themes       所有主题列表
 * @var string $current     当前主题
 * @var array  $tree         目录树
 * @var array  $pluginLabels 插件模板主题显示名（theme => 标签）
 * @var array  $admin        当前管理员信息
 */
?>

<div class="page-header">
    <div class="page-header-left">
        <h2><span class="icon">&#128209;</span> 模板管理</h2>
        <p class="page-desc">在线编辑模板文件。仅允许编辑 template/ 目录下的 .html/.css/.js 文件，保存前自动备份并校验标签语法。</p>
    </div>
</div>

<!-- 主题切换 -->
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-body" style="display:flex;align-items:center;gap:12px;">
        <label style="font-size:14px;color:#64748b;">当前主题：</label>
        <select id="theme-selector" class="form-select-inline" style="width:auto;min-width:150px;" onchange="switchTheme(this.value)">
            <?php foreach ($themes as $t): ?>
                <?php
                    if (isset($pluginLabels[$t])) {
                        $label = $pluginLabels[$t];
                    } elseif ($t === '__member__') {
                        $label = '公共会员模板';
                    } else {
                        $label = e($t);
                    }
                ?>
                <option value="<?php echo e($t); ?>" <?php echo $t === $current ? 'selected' : ''; ?>><?php echo $label; ?></option>
            <?php endforeach; ?>
        </select>
        <span style="font-size:13px;color:#94a3b8;">共 <?php echo count($themes); ?> 个主题</span>
    </div>
</div>

<!-- 目录树 -->
<div class="panel">
    <div class="panel-header">
        <h3>文件目录（<?php echo isset($pluginLabels[$current]) ? $pluginLabels[$current] : ($current === '__member__' ? '公共会员模板' : e($current)); ?>）</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($tree)): ?>
            <div class="empty-hint" style="text-align:center;padding:48px 0;color:#888;">
                <p>主题目录为空或不存在</p>
            </div>
        <?php else: ?>
            <div class="template-tree">
                <?php echo renderTree($tree, $current); ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<style>
.template-tree { font-family: 'SF Mono', Monaco, monospace; font-size: 13px; line-height: 1.6; }
.template-tree ul { list-style: none; padding-left: 20px; margin: 0; }
.template-tree > ul { padding-left: 0; }
.template-tree li { padding: 2px 0; }
.tree-dir { color: #2563eb; cursor: pointer; user-select: none; }
    .tree-dir::before { content: '📁'; margin-right: 4px; }
    .tree-dir.expanded::before { content: '📂'; margin-right: 4px; }
.tree-file { color: #475569; }
.tree-file a { color: #2563eb; text-decoration: none; }
.tree-file a:hover { text-decoration: underline; }
.tree-file .file-meta { color: #94a3b8; font-size: 12px; margin-left: 8px; }
.tree-actions { margin-left: 8px; }
.tree-actions a { font-size: 12px; color: #64748b; text-decoration: none; margin-right: 8px; }
.tree-actions a:hover { color: #2563eb; }
</style>

<script>
function switchTheme(theme) {
    location.href = '<?php echo admin_url("Template", "index"); ?>&theme=' + encodeURIComponent(theme);
}
// 目录折叠
document.querySelectorAll('.tree-dir').forEach(function(el) {
    el.addEventListener('click', function() {
        var ul = this.nextElementSibling;
        if (ul && ul.tagName === 'UL') {
            ul.style.display = ul.style.display === 'none' ? 'block' : 'none';
            this.classList.toggle('expanded');
        }
    });
});
</script>

<?php
/**
 * 递归渲染目录树
 */
function renderTree($items, $theme) {
    $html = '<ul>';
    foreach ($items as $item) {
        if ($item['type'] === 'dir') {
            $html .= '<li>';
            $html .= '<span class="tree-dir expanded">' . e($item['name']) . '</span>';
            if (!empty($item['children'])) {
                $html .= renderTree($item['children'], $theme);
            }
            $html .= '</li>';
        } else {
            $editUrl = admin_url('Template', 'edit', ['theme' => $theme, 'file' => $item['path']]);
            $previewUrl = admin_url('Template', 'preview', ['theme' => $theme, 'file' => $item['path']]);
            $html .= '<li class="tree-file">';
            $html .= '<span style="margin-right:4px;">&#128196;</span>';
            $html .= '<a href="' . $editUrl . '">' . e($item['name']) . '</a>';
            $html .= '<span class="file-meta">' . e($item['size']) . ' / ' . e($item['mtime']) . '</span>';
            $html .= '<span class="tree-actions">';
            $html .= '<a href="' . $previewUrl . '" target="_blank">预览</a>';
            $html .= '</span>';
            $html .= '</li>';
        }
    }
    $html .= '</ul>';
    return $html;
}
