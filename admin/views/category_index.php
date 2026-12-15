<?php
/**
 * 栏目列表视图（树形展示）
 * 
 * 接收变量：
 * @var array $tree          树形栏目列表（含 level_prefix）
 * @var array $contentCounts 栏目内容数映射（catId => int）
 * @var array $modelTitles   模型标识 => 模型名称 映射
 * @var array $admin         管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$batchCount = (int)input('batch_count', 0, 'get');
$errorMsg = input('error', '', 'get');
$contentCounts = isset($contentCounts) ? $contentCounts : [];
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong> 栏目信息已更新。<?php if ($batchCount > 0) echo "（本次共影响 {$batchCount} 条记录）"; ?></div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 栏目已删除。<?php if ($batchCount > 0) echo "（本次共影响 {$batchCount} 条记录）"; ?></div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>栏目管理</h2>
        <p class="page-desc">管理网站栏目，支持无限级目录树。每个栏目可绑定独立模板。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Category', 'create'); ?>" class="btn btn-primary">+ 添加栏目</a>
    </div>
</div>

<div class="panel">
    <!-- 批量操作栏（勾选后显示） -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <label class="batch-select-all">
            <input type="checkbox" id="selectAll"> <span>全选</span>
        </label>
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <div class="batch-actions">
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('启用');">
                <input type="hidden" name="batch_action" value="batch_enable">
                <input type="hidden" name="ids" id="batchEnableIds" value="">
                <button type="submit" class="btn-batch btn-batch-show"><i class="fas fa-power-off"></i> 批量启用</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('停用');">
                <input type="hidden" name="batch_action" value="batch_disable">
                <input type="hidden" name="ids" id="batchDisableIds" value="">
                <button type="submit" class="btn-batch btn-batch-hide"><i class="fas fa-ban"></i> 批量停用</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('加入导航');">
                <input type="hidden" name="batch_action" value="batch_show">
                <input type="hidden" name="ids" id="batchShowIds" value="">
                <button type="submit" class="btn-batch btn-batch-show"><i class="fas fa-eye"></i> 批量加入导航</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('移出导航');">
                <input type="hidden" name="batch_action" value="batch_hide">
                <input type="hidden" name="ids" id="batchHideIds" value="">
                <button type="submit" class="btn-batch btn-batch-hide"><i class="fas fa-eye-slash"></i> 批量移出导航</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('删除');">
                <input type="hidden" name="batch_action" value="batch_delete">
                <input type="hidden" name="ids" id="batchDeleteIds" value="">
                <button type="submit" class="btn-batch btn-batch-delete"><i class="fas fa-trash"></i> 批量删除</button>
            </form>
        </div>
    </div>

    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;"><input type="checkbox" id="selectAllHeader"></th>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 50px;">排序</th>
                    <th>栏目名称</th>
                    <th style="width: 90px;">模型名称</th>
                    <th style="width: 120px;">别名</th>
                    <th style="width: 120px;">列表模板</th>
                    <th style="width: 120px;">文章模板</th>
                    <th style="width: 100px;">栏目状态</th>
                    <th style="width: 100px;">导航显示</th>
                    <th style="width: 80px;">内容数</th>
                    <th style="width: 180px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tree)): ?>
                <tr>
                    <td colspan="12" style="text-align: center; padding: 40px; color: #999;">
                        暂无栏目，点击右上角"添加栏目"创建第一个栏目
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($tree as $cat): ?>
                <tr>
                    <td style="text-align: center;">
                        <input type="checkbox" name="ids[]" value="<?php echo (int)$cat['id']; ?>" class="row-checkbox">
                    </td>
                    <td style="text-align: center;"><code style="font-size:13px;color:#4A6CF7;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo (int)$cat['id']; ?></code></td>
                    <td style="text-align: center;"><?php echo (int)$cat['sort_order']; ?></td>
                    <td>
                        <?php echo $cat['level_prefix']; ?>
                        <span class="cat-name"><?php echo e($cat['name']); ?></span>
                            <?php if ($cat['parent_id'] == 0): ?>
                            <span class="badge badge-top">顶级</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                            $__modelName = strtolower(trim((string)($cat['model'] ?? '')));
                            $__modelName = $__modelName !== '' ? $__modelName : 'article';
                            $__modelTitle = (isset($modelTitles[$__modelName]) && $modelTitles[$__modelName] !== '')
                                ? $modelTitles[$__modelName] : $__modelName;
                            echo e($__modelTitle);
                            ?>
                        </td>
                        <td><?php echo e($cat['alias'] ?: '-'); ?></td>
                        <td><?php echo e($cat['template'] ?: '默认'); ?></td>
                        <td><?php echo e($cat['article_template'] ?: '默认'); ?></td>
                        <td style="text-align: center;">
                            <?php $__catStatus = (int)($cat['status'] ?? 1) === 1 ? 1 : 0; ?>
                            <form method="post" action="<?php echo admin_url('Category', 'toggle'); ?>" style="display:inline;">
                                <input type="hidden" name="id" value="<?php echo (int)$cat['id']; ?>">
                                <input type="hidden" name="field" value="status">
                                <input type="hidden" name="value" value="<?php echo $__catStatus === 1 ? 0 : 1; ?>">
                                <button type="submit" class="btn-mini<?php echo $__catStatus === 1 ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $__catStatus === 1 ? '当前启用，点击停用（前台 404）' : '当前停用，点击启用'; ?>"><?php echo $__catStatus === 1 ? '启用' : '停用'; ?></button>
                            </form>
                        </td>
                        <td style="text-align: center;">
                            <?php $__catVisible = (int)($cat['is_visible'] ?? 1) === 1 ? 1 : 0; ?>
                            <form method="post" action="<?php echo admin_url('Category', 'toggle'); ?>" style="display:inline;">
                                <input type="hidden" name="id" value="<?php echo (int)$cat['id']; ?>">
                                <input type="hidden" name="field" value="is_visible">
                                <input type="hidden" name="value" value="<?php echo $__catVisible === 1 ? 0 : 1; ?>">
                                <button type="submit" class="btn-mini<?php echo $__catVisible === 1 ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $__catVisible === 1 ? '当前显示，点击隐藏（不进导航，仍可直链访问）' : '当前隐藏，点击显示（加入导航）'; ?>"><?php echo $__catVisible === 1 ? '显示' : '隐藏'; ?></button>
                            </form>
                        </td>
                        <td style="text-align: center;"><?php echo (int)(isset($contentCounts[$cat['id']]) ? $contentCounts[$cat['id']] : 0); ?></td>
                        <td class="td-actions">
                            <?php
                            // 「内容管理」入口按栏目所绑模型分流：
                            //   article / 未指定  -> 文章管理（带栏目筛选）
                            //   topic / page     -> 内置管理页（专题管理 / 单页管理）
                            //   link             -> 友情链接管理（链接不挂在栏目下，按模型独立维护）
                            //   guestbook        -> 留言管理
                            //   其他模型         -> 通用内容管理页（带栏目作用域）
                            // 入口型模型（page/topic/guestbook/link）只承载一个固定页面，不提供「添加子栏」。
                            $catModel = strtolower(trim((string)($cat['model'] ?? '')));
                            if ($catModel === '') {
                                $catModel = 'article';
                            }
                            $entryOnly = in_array($catModel, ['page', 'topic', 'guestbook', 'link'], true);
                            $contentLabel = '内容管理';
                            switch ($catModel) {
                                case 'article':
                                    $contentUrl = admin_url('Article', 'index', ['cid' => $cat['id']]);
                                    break;
                                case 'topic':
                                    $contentUrl = admin_url('Topic');
                                    break;
                                case 'page':
                                    $contentUrl = admin_url('Page');
                                    break;
                                case 'link':
                                    $contentUrl = admin_url('Link');
                                    $contentLabel = '管理链接';
                                    break;
                                case 'guestbook':
                                    $contentUrl = admin_url('Guestbook');
                                    $contentLabel = '管理留言';
                                    break;
                                default:
                                    $contentUrl = admin_url('ContentModel', 'content', ['name' => $catModel, 'category_id' => $cat['id']]);
                            }
                            ?>
                            <a href="<?php echo $contentUrl; ?>" class="btn-mini"><?php echo $contentLabel; ?></a>
                            <?php if (!$entryOnly): ?>
                            <a href="<?php echo admin_url('Category', 'create', ['parent_id' => $cat['id']]); ?>" class="btn-mini">添加子栏</a>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Category', 'edit', ['id' => $cat['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Category', 'delete', ['id' => $cat['id']]); ?>" 
                               class="btn-mini btn-danger-mini" 
                               onclick="return confirm('确定删除栏目「<?php echo e($cat['name']); ?>」吗？\n删除前请确保无子栏目和文章。');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function() {
    var selectAll = document.getElementById('selectAll');
    var selectAllHeader = document.getElementById('selectAllHeader');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var rowChecks = document.querySelectorAll('.row-checkbox');

    function updateBatchBar() {
        var checked = document.querySelectorAll('.row-checkbox:checked');
        var ids = Array.prototype.map.call(checked, function(cb) { return cb.value; }).join(',');
        ['batchEnableIds', 'batchDisableIds', 'batchShowIds', 'batchHideIds', 'batchDeleteIds'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.value = ids;
        });
        if (batchCount) batchCount.textContent = checked.length;
        if (batchBar) batchBar.style.display = checked.length > 0 ? 'flex' : 'none';
    }

    function toggleAll(checked) {
        rowChecks.forEach(function(cb) { cb.checked = checked; });
        if (selectAll) selectAll.checked = checked;
        if (selectAllHeader) selectAllHeader.checked = checked;
        updateBatchBar();
    }

    if (selectAll) selectAll.addEventListener('change', function() { toggleAll(this.checked); });
    if (selectAllHeader) selectAllHeader.addEventListener('change', function() { toggleAll(this.checked); });

    rowChecks.forEach(function(cb) {
        cb.addEventListener('change', function() {
            var allChecked = Array.from(rowChecks).every(function(c) { return c.checked; });
            if (selectAll) selectAll.checked = allChecked;
            if (selectAllHeader) selectAllHeader.checked = allChecked;
            updateBatchBar();
        });
    });

    window.confirmBatch = function(msg) {
        var checked = document.querySelectorAll('.row-checkbox:checked');
        if (checked.length === 0) {
            alert('请先勾选要操作的栏目');
            return false;
        }
        return confirm(msg + '\n已选中 ' + checked.length + ' 条记录');
    };
})();
</script>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { 
    background: #fafafa; padding: 10px 12px; text-align: left; 
    font-size: 13px; color: #666; font-weight: 500;
    border-bottom: 1px solid #e8e8e8;
}
.data-table td { 
    padding: 10px 12px; font-size: 14px; color: #333;
    border-bottom: 1px solid #f0f0f0;
}
.data-table tbody tr:hover { background: #f7f9fc; }
.data-table .cat-name { font-weight: 500; }

.badge {
    display: inline-block; padding: 1px 8px; border-radius: 10px; 
    font-size: 12px; font-weight: normal; line-height: 1.6;
}
.badge-top { background: #e6f7ff; color: #1890ff; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }

.btn-mini, .btn-danger-mini {
    display: inline-block; padding: 3px 10px; font-size: 12px;
    border-radius: 3px; text-decoration: none; margin-right: 4px;
    border: 1px solid #ddd; color: #555; background: #fff;
}
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
/* 状态一体按钮激活态：绿底白字（与文章列表一致） */
.btn-flag-on { color: #fff; background: #16a34a; border-color: #16a34a; }
.btn-flag-on:hover { color: #fff; background: #12813c; border-color: #12813c; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }
.td-actions .btn-mini,
.td-actions .btn-danger-mini { display: inline-block; vertical-align: middle; margin-bottom: 2px; }

/* 批量操作栏 */
.batch-bar {
    display: flex;
    align-items: center;
    padding: 12px 16px;
    background: #fafafa;
    border-bottom: 1px solid #e8e8e8;
    gap: 16px;
    flex-wrap: wrap;
}
.batch-select-all {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    color: #333;
    cursor: pointer;
    user-select: none;
}
.batch-select-all input[type="checkbox"] {
    width: 16px;
    height: 16px;
    cursor: pointer;
}
.batch-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.btn-batch {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 6px 14px;
    font-size: 13px;
    border-radius: 4px;
    border: 1px solid #ddd;
    background: #fff;
    color: #555;
    cursor: pointer;
    transition: all 0.2s;
}
.btn-batch:hover {
    opacity: 0.85;
}
.btn-batch-show {
    border-color: #b7eb8f;
    color: #389e0d;
    background: #f0fff0;
}
.btn-batch-hide {
    border-color: #ffd591;
    color: #d48806;
    background: #fffbe6;
}
.btn-batch-delete {
    border-color: #ffccc7;
    color: #cf1322;
    background: #fff2f0;
}
.batch-hint {
    font-size: 12px;
    color: #999;
    margin-left: auto;
}
@media (max-width: 768px) {
    .batch-bar { flex-direction: column; align-items: flex-start; }
    .batch-hint { margin-left: 0; }
}
</style>
