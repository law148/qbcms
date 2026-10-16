<?php
/**
 * 文章列表视图
 * 
 * 接收变量：
 * @var array $list       文章列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var int   $cid        栏目筛选
 * @var string $keyword    搜索关键词
 * @var array $tree       栏目树
 * @var array $admin      管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('article_page_url')) {
    function article_page_url($page, $cid, $keyword, $pageSize = 0) {
        $params = ['page' => $page];
        if ($cid > 0) $params['cid'] = $cid;
        if (!empty($keyword)) $params['keyword'] = $keyword;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Article', 'index', $params);
    }
}

// 状态文本
if (!function_exists('status_text')) {
    function status_text($status) {
        return $status == 1 ? '已发布' : '草稿';
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong> 文章已保存。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 文章已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>文章管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 篇文章</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Article', 'create'); ?>" class="btn btn-primary">+ 发表文章</a>
    </div>
</div>

<!-- 筛选栏 + 分页条数 -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
    <div class="filter-bar">
        <form method="get" action="<?php echo admin_url('Article'); ?>">
            <input type="hidden" name="c" value="Article">
            <input type="hidden" name="a" value="index">
            <select name="cid" class="form-select-inline">
                <option value="0">-- 全部栏目 --</option>
                <?php foreach ($tree as $cat): ?>
                <option value="<?php echo (int)$cat['id']; ?>" 
                        <?php echo $cid === (int)$cat['id'] ? 'selected' : ''; ?>>
                    <?php echo e($cat['level_prefix'] . $cat['name']); ?>
                </option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>" 
                   placeholder="搜索标题..." class="search-input">
            <button type="submit" class="btn btn-default">搜索</button>
            <?php if (!empty($cid) || !empty($keyword)): ?>
            <a href="<?php echo admin_url('Article'); ?>" class="btn btn-default">重置</a>
            <?php endif; ?>
        </form>
    </div>
    <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
        <label>每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Article","index",['cid'=>$cid,'keyword'=>urlencode($keyword)]); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
        <label>条</label>
    </div>
</div>

<!-- 文章表格 -->
<div class="panel">
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Article', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '置顶');">
            <input type="hidden" name="ids" id="batchTopIds" value="">
            <input type="hidden" name="flag" value="is_top">
            <input type="hidden" name="value" value="1">
            <button type="submit" class="btn-batch btn-batch-hide">批量置顶</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '推荐');">
            <input type="hidden" name="ids" id="batchRecommendIds" value="">
            <input type="hidden" name="flag" value="is_recommend">
            <input type="hidden" name="value" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量推荐</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '取消置顶');">
            <input type="hidden" name="ids" id="batchUntopIds" value="">
            <input type="hidden" name="flag" value="is_top">
            <input type="hidden" name="value" value="0">
            <button type="submit" class="btn-batch">取消置顶</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '取消推荐');">
            <input type="hidden" name="ids" id="batchUnrecommendIds" value="">
            <input type="hidden" name="flag" value="is_recommend">
            <input type="hidden" name="value" value="0">
            <button type="submit" class="btn-batch">取消推荐</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '发布');">
            <input type="hidden" name="ids" id="batchPublishIds" value="">
            <input type="hidden" name="status" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量发布</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '设为草稿');">
            <input type="hidden" name="ids" id="batchDraftIds" value="">
            <input type="hidden" name="status" value="0">
            <button type="submit" class="btn-batch">批量草稿</button>
        </form>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 70px;">缩略图</th>
                    <th>标题</th>
                    <th style="width: 120px;">栏目</th>
                    <th style="width: 80px;">作者</th>
                    <th style="width: 55px;">浏览</th>
                    <th style="width: 55px;">点赞</th>
                    <th style="width: 55px;">收藏</th>
                    <th style="width: 60px;">状态</th>
                    <th style="width: 50px;">置顶</th>
                    <th style="width: 50px;">推荐</th>
                    <th style="width: 60px;">排序</th>
                    <th style="width: 150px;">发布时间</th>
                    <th style="width: 160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="15" style="text-align: center; padding: 40px; color: #999;">
                        暂无文章，点击右上角"发表文章"开始创作
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                <tr>
                    <td style="text-align: center;"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                    <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                    <td style="text-align: center;">
                        <?php if (!empty($row['thumb'])): ?>
                        <img src="<?php echo e($row['thumb']); ?>" alt="" style="width: 50px; height: 40px; object-fit: cover; border-radius: 3px;">
                        <?php else: ?>
                        <span style="color: #ccc; font-size: 12px;">-</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="<?php echo article_url($row['id']); ?>" target="_blank"><?php echo e($row['title']); ?></a>
                        <?php if (!empty($row['member_only'])): ?>
                        <span class="badge badge-member">会员</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo e($row['category_name'] ?: '-'); ?></td>
                    <td><?php echo e($row['author'] ?: '-'); ?></td>
                    <td style="text-align: center;"><?php echo (int)$row['hits']; ?></td>
                    <td style="text-align: center;">
                        <span class="text-red"><?php echo (int)($row['like_count'] ?? 0); ?></span>
                    </td>
                    <td style="text-align: center;">
                        <span class="text-yellow"><?php echo (int)($row['favorite_count'] ?? 0); ?></span>
                    </td>
                    <td style="text-align: center;">
                        <?php if ($row['status'] == 1): ?>
                        <span class="text-green">显示</span>
                        <?php else: ?>
                        <span class="text-gray">草稿</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: center;">
                        <?php if (!empty($row['is_top'])): ?>
                        <span class="text-orange">顶</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: center;">
                        <?php if (!empty($row['is_recommend'])): ?>
                        <span class="text-teal">荐</span>
                        <?php endif; ?>
                    </td>
                        <td style="text-align: center;"><?php echo (int)$row['sort_order']; ?></td>
                        <td style="font-size: 12px; color: #999;">
                            <?php $pubTime = $row['publish_time'] ?? $row['create_time'] ?? 0; echo $pubTime > 0 ? date('Y-m-d H:i', $pubTime) : '-'; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Article', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Article', 'delete', ['id' => $row['id']]); ?>" 
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除文章「<?php echo e($row['title']); ?>」吗？');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo article_page_url(1, $cid, $keyword, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo article_page_url($page - 1, $cid, $keyword, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo article_page_url($i, $cid, $keyword, $pageSize); ?>" 
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo article_page_url($page + 1, $cid, $keyword, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo article_page_url($totalPages, $cid, $keyword, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.filter-bar { margin-bottom: 16px; }
.filter-bar form { display: flex; gap: 8px; align-items: center; }
.form-select-inline { padding: 7px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.search-input { padding: 7px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; width: 200px; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 0; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }
.article-title { color: #333; text-decoration: none; font-weight: 500; }
.article-title:hover { color: #4A6CF7; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }
.badge-info { background: #e6f7ff; color: #1890ff; }
.text-green { color: #52c41a; }
.text-gray { color: #999; }
.text-orange { color: #d46b08; }
.text-teal { color: #08979c; }
.text-red { color: #cf1322; }
.text-yellow { color: #d48806; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }
.td-actions .btn-mini,
.td-actions .btn-danger-mini { display: inline-block; vertical-align: middle; margin-bottom: 2px; }

.badge-member { background: #e6f7ff; color: #1890ff; border: 1px solid #91d5ff; margin-left: 4px; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link { padding: 6px 12px; border: 1px solid #ddd; border-radius: 4px; text-decoration: none; color: #555; font-size: 13px; }
.page-link:hover { border-color: #4A6CF7; color: #4A6CF7; }
.page-link.active { background: #4A6CF7; color: #fff; border-color: #4A6CF7; }
.page-info { margin-left: 12px; font-size: 13px; color: #999; }

/* 批量操作栏 */
.batch-bar { display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: #f7f9fc; border-bottom: 1px solid #e8e8e8; }
.batch-bar .batch-count { font-size: 13px; color: #666; margin-right: 8px; }
.batch-form { display: inline; }
.btn-sm { padding: 4px 12px; font-size: 12px; border-radius: 3px; border: 1px solid #ddd; cursor: pointer; }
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
.btn-success { background: #52c41a; border-color: #389e0d; color: #fff; }
.btn-warning { background: #faad14; border-color: #d48806; color: #fff; }
.btn-info { background: #13c2c2; border-color: #08979c; color: #fff; }
.btn-danger { background: #ff4d4f; border-color: #cf1322; color: #fff; }
</style>

<script>
(function() {
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var batchDeleteIds = document.getElementById('batchDeleteIds');
    var batchPublishIds = document.getElementById('batchPublishIds');
    var batchDraftIds = document.getElementById('batchDraftIds');
    var batchTopIds = document.getElementById('batchTopIds');
    var batchRecommendIds = document.getElementById('batchRecommendIds');
    var batchUntopIds = document.getElementById('batchUntopIds');
    var batchUnrecommendIds = document.getElementById('batchUnrecommendIds');

    function updateBatch() {
        var checked = [];
        rowChecks.forEach(function(cb) {
            if (cb.checked) checked.push(cb.value);
        });
        var ids = checked.join(',');
        if (batchDeleteIds) batchDeleteIds.value = ids;
        if (batchPublishIds) batchPublishIds.value = ids;
        if (batchDraftIds) batchDraftIds.value = ids;
        if (batchTopIds) batchTopIds.value = ids;
        if (batchRecommendIds) batchRecommendIds.value = ids;
        if (batchUntopIds) batchUntopIds.value = ids;
        if (batchUnrecommendIds) batchUnrecommendIds.value = ids;
        if (batchCount) batchCount.textContent = checked.length;
        if (batchBar) batchBar.style.display = checked.length > 0 ? 'flex' : 'none';
    }

    if (checkAll) {
        checkAll.addEventListener('change', function() {
            rowChecks.forEach(function(cb) {
                cb.checked = checkAll.checked;
            });
            updateBatch();
        });
    }

    rowChecks.forEach(function(cb) {
        cb.addEventListener('change', updateBatch);
    });

    window.confirmBatch = function(form, actionName) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定要' + actionName + '选中的 ' + ids.split(',').length + ' 项吗？');
    };
})();
</script>
