<?php
/**
 * 自定义标签列表视图（v1.11.0：Tab 化）
 *
 * 接收变量：
 * @var array  $tagList    当前页条目（按 Tab 过滤）
 * @var int    $total      当前 Tab 总数
 * @var int    $totalPages 总页数
 * @var int    $page       当前页
 * @var int    $pageSize   每页条数
 * @var string $keyword    搜索关键词
 * @var string $tab        当前 Tab：tag（自定义标签）/ content（自定义内容）
 * @var array  $counts     ['tag'=>int,'content'=>int]
 * @var array  $admin      管理员信息
 */

$saved   = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');

$tab      = (isset($tab) && $tab === 'content') ? 'content' : 'tag';
$isContent = ($tab === 'content');
$counts   = (isset($counts) && is_array($counts)) ? $counts : ['tag' => 0, 'content' => 0];
$tagCount     = (int)($counts['tag'] ?? 0);
$contentCount = (int)($counts['content'] ?? 0);
$tabLabel = $isContent ? '自定义内容' : '自定义标签';

if (!function_exists('ct_page_url')) {
    function ct_page_url($page, $pageSize = 0, $keyword = '', $tab = 'tag') {
        $params = ['tab' => $tab, 'page' => $page];
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        if ($keyword !== '') $params['keyword'] = $keyword;
        return admin_url('CustomTag', 'index', $params);
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>操作成功！</strong> <?php echo e($tabLabel); ?>已保存，前台缓存已同步清除。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> <?php echo e($tabLabel); ?>及对应缓存已清除。</div>
<?php endif; ?>
<?php if (!empty($batchDeleted)): ?>
<div class="alert alert-success"><strong>批量删除成功！</strong> 本次共删除 <?php echo (int)$batchDeleted; ?> 个<?php echo e($tabLabel); ?>，相关缓存已清除。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>自定义标签</h2>
        <p class="page-desc">「自定义标签」按数据源取内容（数据源 + 条件 + 循环体模板）；「自定义内容」在后台存一段可直接修改的 HTML；前台都用 {qbcms:custom name="标识"} 引用。</p>
    </div>
    <div class="page-header-right">
        <div class="ct-help">
            <a href="<?php echo admin_url('TagGuide'); ?>">标签手册</a>
            <span>·</span>
            <a href="<?php echo admin_url('TagGenerator'); ?>">标签生成器</a>
        </div>
        <a href="<?php echo admin_url('CustomTag', 'import'); ?>" class="btn btn-default">导入</a>
        <a href="<?php echo admin_url('CustomTag', 'export', ['type' => $tab]); ?>" class="btn btn-default">导出全部</a>
        <?php if ($isContent): ?>
        <a href="<?php echo admin_url('CustomTag', 'create', ['type' => 'html']); ?>" class="btn btn-primary">+ 新建自定义内容</a>
        <?php else: ?>
        <a href="<?php echo admin_url('CustomTag', 'create'); ?>" class="btn btn-primary">+ 新建自定义标签</a>
        <?php endif; ?>
    </div>
</div>

<!-- Tab：切换对象，切换时重置关键词与页码 -->
<div class="ct-tabs">
    <a class="ct-tab <?php echo $tab === 'tag' ? 'is-active' : ''; ?>"
       href="<?php echo admin_url('CustomTag', 'index', ['tab' => 'tag']); ?>">
        自定义标签 <span class="ct-tab-num"><?php echo $tagCount; ?></span>
    </a>
    <a class="ct-tab <?php echo $tab === 'content' ? 'is-active' : ''; ?>"
       href="<?php echo admin_url('CustomTag', 'index', ['tab' => 'content']); ?>">
        自定义内容 <span class="ct-tab-num"><?php echo $contentCount; ?></span>
    </a>
</div>

<!-- 搜索 + 每页条数（均保留当前 Tab） -->
<div class="panel">
    <div class="panel-body" style="padding:14px 20px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;">
        <form method="get" action="<?php echo admin_url('CustomTag', 'index'); ?>" style="display:flex;gap:8px;align-items:center;margin:0;">
            <input type="hidden" name="c" value="CustomTag">
            <input type="hidden" name="a" value="index">
            <input type="hidden" name="tab" value="<?php echo e($tab); ?>">
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="<?php echo $isContent ? '搜索内容标识/说明…' : '搜索标签名称/描述…'; ?>"
                   style="min-width:220px;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
            <button type="submit" class="btn btn-primary">搜索</button>
            <?php if ($keyword !== ''): ?>
            <a href="<?php echo admin_url('CustomTag', 'index', ['tab' => $tab]); ?>" class="btn-mini">清除</a>
            <?php endif; ?>
        </form>
        <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
            <label>每页</label>
            <select class="form-select-inline" onchange="location.href='<?php echo admin_url('CustomTag', 'index'); ?>&tab=<?php echo e($tab); ?>&pageSize='+this.value<?php echo $keyword !== '' ? "+'&keyword='+encodeURIComponent('" . e($keyword) . "')" : ''; ?>">
                <option value="10" <?php echo $pageSize == 10 ? 'selected' : ''; ?>>10</option>
                <option value="20" <?php echo $pageSize == 20 ? 'selected' : ''; ?>>20</option>
                <option value="50" <?php echo $pageSize == 50 ? 'selected' : ''; ?>>50</option>
                <option value="100" <?php echo $pageSize == 100 ? 'selected' : ''; ?>>100</option>
            </select>
            <label>条</label>
        </div>
    </div>
</div>

<div class="panel">
    <div class="batch-bar" id="batchBar" style="display:none;">
        <label class="batch-select-all"><input type="checkbox" id="selectAll"> <span>全选</span></label>
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <div class="batch-actions">
            <button type="button" class="btn-batch" onclick="batchExport()">批量导出</button>
            <form method="post" action="<?php echo admin_url('CustomTag', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch('删除');" style="display:inline;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="tab" value="<?php echo e($tab); ?>">
                <input type="hidden" name="ids" id="batchDeleteIds" value="">
                <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
            </form>
        </div>
    </div>
    <div class="panel-header">
        <h3><?php echo e($tabLabel); ?>列表（共 <?php echo (int)$total; ?> 个）</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:40px;text-align:center;"><input type="checkbox" id="selectAllHeader"></th>
                    <th style="width:40px;">ID</th>
                    <th style="width:180px;"><?php echo $isContent ? '内容标识' : '标签名称'; ?></th>
                    <th>说明</th>
                    <?php if (!$isContent): ?>
                    <th style="width:80px;">数量</th>
                    <?php endif; ?>
                    <th style="width:90px;">缓存(秒)</th>
                    <th style="width:80px;">状态</th>
                    <th style="width:130px;">前台调用</th>
                    <th style="width:150px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tagList)): ?>
                <tr>
                    <td colspan="<?php echo $isContent ? 8 : 9; ?>" style="text-align:center;padding:40px;color:#999;">
                        <?php if ($isContent): ?>
                        暂无自定义内容，点击右上角「+ 新建自定义内容」创建第一段
                        <?php else: ?>
                        暂无自定义标签，点击右上角「+ 新建自定义标签」创建第一个
                        <?php endif; ?>
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($tagList as $tag): ?>
                    <tr>
                        <td style="text-align:center;"><input type="checkbox" class="row-checkbox" value="<?php echo (int)$tag['id']; ?>"></td>
                        <td style="text-align:center;"><?php echo (int)$tag['id']; ?></td>
                        <td><code style="background:#eef2ff;color:#4A6CF7;padding:2px 8px;border-radius:3px;font-size:13px;"><?php echo e($tag['tag_name']); ?></code></td>
                        <td><?php echo e($tag['tag_desc']); ?></td>
                        <?php if (!$isContent): ?>
                        <td style="text-align:center;"><?php echo (int)$tag['limit_num']; ?></td>
                        <?php endif; ?>
                        <td style="text-align:center;"><?php echo (int)$tag['cache_time']; ?></td>
                        <td style="text-align:center;">
                            <form method="post" action="<?php echo admin_url('CustomTag', 'index', ['toggle' => $tag['id'], 'tab' => $tab, 'page' => $page, 'pageSize' => $pageSize]); ?>" style="display:inline"
                                  onsubmit="return confirm('确定要<?php echo (int)$tag['status'] === 1 ? '停用' : '启用'; ?><?php echo e($tabLabel); ?>「<?php echo e($tag['tag_name']); ?>」吗？');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="toggle" value="<?php echo (int)$tag['id']; ?>">
                                <button type="submit" class="badge" style="background:<?php echo (int)$tag['status'] === 1 ? '#f0fff0;color:#52c41a;' : '#f5f5f5;color:#999;'; ?>border:none;cursor:pointer;">
                                    <?php echo (int)$tag['status'] === 1 ? '启用' : '停用'; ?>
                                </button>
                            </form>
                        </td>
                        <td><code style="background:#f5f5f5;color:#d46b08;padding:2px 6px;border-radius:3px;font-size:12px;">{qbcms:custom name="&quot;<?php echo e($tag['tag_name']); ?>&quot;"}</code></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('CustomTag', 'edit', ['id' => $tag['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('CustomTag', 'export', ['id' => $tag['id']]); ?>" class="btn-mini">导出</a>
                            <a href="<?php echo admin_url('CustomTag', 'delete', ['id' => $tag['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除<?php echo e($tabLabel); ?>「<?php echo e($tag['tag_name']); ?>」吗？\n前台引用该<?php echo $isContent ? '内容' : '标签'; ?>的位置将变为空。');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页（保留 tab / 关键词 / 每页条数） -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo ct_page_url(1, $pageSize, $keyword, $tab); ?>" class="page-link">首页</a>
    <a href="<?php echo ct_page_url($page - 1, $pageSize, $keyword, $tab); ?>" class="page-link">上一页</a>
    <?php endif; ?>
    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo ct_page_url($i, $pageSize, $keyword, $tab); ?>" class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>
    <?php if ($page < $totalPages): ?>
    <a href="<?php echo ct_page_url($page + 1, $pageSize, $keyword, $tab); ?>" class="page-link">下一页</a>
    <a href="<?php echo ct_page_url($totalPages, $pageSize, $keyword, $tab); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
/* 只放本页新增的样式；page-header / panel / btn / data-table / badge / alert 等
   一律沿用 admin.css 全局定义，避免覆盖后台统一外观（阴影、圆角、按钮细节） */
.ct-help { display:flex;align-items:center;gap:6px;font-size:13px;color:#bbb;margin-right:4px; }
.ct-help a { color:#4A6CF7;text-decoration:none; }
.ct-help a:hover { text-decoration:underline; }

/* 与后台「应用中心」的一级切换同款胶囊样式（.appcenter-tabs / .appcenter-tab） */
.ct-tabs { display:flex;gap:6px;padding:4px;margin:0 0 16px;background:#fff;border:1px solid #e8e8e8;border-radius:8px;width:fit-content; }
.ct-tab { padding:7px 22px;border-radius:6px;font-size:14px;color:#475569;text-decoration:none;transition:background .2s,color .2s; }
.ct-tab:hover { background:#f5f8ff;color:#4A6CF7; }
.ct-tab.is-active { background:#4A6CF7;color:#fff; }
.ct-tab.is-active:hover { background:#4A6CF7;color:#fff; }
.ct-tab-num { display:inline-block;min-width:18px;padding:0 6px;margin-left:4px;border-radius:9px;background:#eef2ff;color:#4A6CF7;font-size:12px;line-height:18px;text-align:center; }
.ct-tab.is-active .ct-tab-num { background:rgba(255,255,255,.28);color:#fff; }

/* 说明文字限宽，避免长句把右侧操作区挤走 */
.page-header .page-desc { max-width:760px; }
</style>

<script>
(function () {
    var exportUrl = <?php echo json_encode(admin_url('CustomTag', 'export')); ?>;
    var currentTab = <?php echo json_encode($tab); ?>;
    var tabLabel = <?php echo json_encode($tabLabel); ?>;
    var selectAll = document.getElementById('selectAll');
    var selectAllHeader = document.getElementById('selectAllHeader');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var deleteIds = document.getElementById('batchDeleteIds');
    var rowChecks = document.querySelectorAll('.row-checkbox');

    function updateBar() {
        var checked = document.querySelectorAll('.row-checkbox:checked');
        var ids = Array.prototype.map.call(checked, function (c) { return c.value; }).join(',');
        if (deleteIds) deleteIds.value = ids;
        if (batchCount) batchCount.textContent = checked.length;
        if (batchBar) batchBar.style.display = checked.length > 0 ? 'flex' : 'none';
    }

    function toggleAll(on) {
        Array.prototype.forEach.call(rowChecks, function (c) { c.checked = on; });
        if (selectAll) selectAll.checked = on;
        if (selectAllHeader) selectAllHeader.checked = on;
        updateBar();
    }

    if (selectAll) selectAll.addEventListener('change', function () { toggleAll(this.checked); });
    if (selectAllHeader) selectAllHeader.addEventListener('change', function () { toggleAll(this.checked); });
    Array.prototype.forEach.call(rowChecks, function (c) {
        c.addEventListener('change', function () {
            var all = Array.prototype.every.call(rowChecks, function (x) { return x.checked; });
            if (selectAll) selectAll.checked = all;
            if (selectAllHeader) selectAllHeader.checked = all;
            updateBar();
        });
    });

    window.batchExport = function () {
        var checked = document.querySelectorAll('.row-checkbox:checked');
        if (!checked.length) { alert('请先勾选要导出的' + tabLabel); return; }
        var ids = Array.prototype.map.call(checked, function (c) { return c.value; }).join(',');
        window.location.href = exportUrl + '&ids=' + encodeURIComponent(ids) + '&type=' + encodeURIComponent(currentTab);
    };

    window.confirmBatch = function (msg) {
        var checked = document.querySelectorAll('.row-checkbox:checked');
        if (!checked.length) { alert('请先勾选要操作的' + tabLabel); return false; }
        return confirm(msg + '\n已选中 ' + checked.length + ' 个' + tabLabel);
    };
})();
</script>