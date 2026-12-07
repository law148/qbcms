<?php
/**
 * 留言列表视图（增强版：含筛选、回复功能）
 *
 * 接收变量：
 * @var array $list         留言列表
 * @var int   $total        总数
 * @var int   $totalPages   总页数
 * @var int   $page         当前页
 * @var int   $pageSize     每页条数
 * @var int   $catId         当前筛选类别ID
 * @var string $replyStatus  当前筛选回复状态
 * @var int    $status       当前审核状态筛选（-1=全部, 0=待审核, 1=已通过）
 * @var array $categories   留言类别列表
 * @var array $catMap       类别ID=>名称映射
 * @var array $admin        管理员信息
 */

$deleted     = (int)input('deleted', 0, 'get');
$approved    = (int)input('approved', 0, 'get');
$unapproved  = (int)input('unapproved', 0, 'get');
$replied     = (int)input('replied', 0, 'get');
$errorMsg    = input('error', '', 'get');

if (!function_exists('guestbook_page_url')) {
    function guestbook_page_url($page, $catId, $replyStatus, $status = -1, $pageSize = 0) {
        $params = ['page' => $page];
        if ($catId > 0) $params['cat_id'] = $catId;
        if ($replyStatus !== '') $params['reply_status'] = $replyStatus;
        if ($status >= 0) $params['status'] = $status;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Guestbook', 'index', $params);
    }
}
?>

<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 留言已删除。</div>
<?php endif; ?>
<?php if (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 审核成功！</strong> 留言已通过审核。</div>
<?php endif; ?>
<?php if (!empty($unapproved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong> 留言已隐藏。</div>
<?php endif; ?>
<?php if (!empty($replied)): ?>
<div class="alert alert-success"><strong>✓ 回复成功！</strong> 管理员回复已保存。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>留言管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条留言</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('GuestbookCategory', 'index'); ?>" class="btn btn-secondary">设置</a>
    </div>
</div>

<!-- 筛选器 + 分页条数 -->
<div class="panel" style="margin-bottom: 12px;">
    <div class="panel-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <form method="get" action="" class="filter-bar">
            <input type="hidden" name="c" value="Guestbook">
            <input type="hidden" name="a" value="index">
            <div class="filter-group">
                <label>留言类别</label>
                <select name="cat_id" onchange="this.form.submit()">
                    <option value="0" <?php echo $catId === 0 ? 'selected' : ''; ?>>全部类别</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo (int)$cat['id']; ?>" <?php echo $catId === (int)$cat['id'] ? 'selected' : ''; ?>><?php echo e($cat['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>回复状态</label>
                <select name="reply_status" onchange="this.form.submit()">
                    <option value="" <?php echo $replyStatus === '' ? 'selected' : ''; ?>>全部</option>
                    <option value="replied" <?php echo $replyStatus === 'replied' ? 'selected' : ''; ?>>已回复</option>
                    <option value="unreplied" <?php echo $replyStatus === 'unreplied' ? 'selected' : ''; ?>>未回复</option>
                </select>
            </div>
            <div class="filter-group">
                <label>审核状态</label>
                <select name="status" onchange="this.form.submit()">
                    <option value="-1" <?php echo $status === -1 ? 'selected' : ''; ?>>全部</option>
                    <option value="0" <?php echo $status === 0 ? 'selected' : ''; ?>>待审核</option>
                    <option value="1" <?php echo $status === 1 ? 'selected' : ''; ?>>已通过</option>
                </select>
            </div>

        </form>
        <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
            <label style="font-size:13px;color:#666;">每页</label>
            <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Guestbook","index",["cat_id"=>(int)$catId,"reply_status"=>urlencode($replyStatus),"status"=>(int)$status]); ?>&pageSize='+this.value">
                <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
                <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
                <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
                <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
            </select>
            <label style="font-size:13px;color:#666;">条</label>
        </div>
    </div>
</div>

<!-- 留言表格 -->
<div class="panel">
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Guestbook', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
        <form method="post" action="<?php echo admin_url('Guestbook', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '审核通过');">
            <input type="hidden" name="ids" id="batchApproveIds" value="">
            <input type="hidden" name="status" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量通过</button>
        </form>
        <form method="post" action="<?php echo admin_url('Guestbook', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '隐藏');">
            <input type="hidden" name="ids" id="batchHideIds" value="">
            <input type="hidden" name="status" value="0">
            <button type="submit" class="btn-batch btn-batch-hide">批量隐藏</button>
        </form>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 90px;">类别</th>
                    <th style="width: 90px;">昵称</th>
                    <th style="width: 90px;">会员</th>
                    <th>内容</th>
                    <th style="width: 120px;">回复</th>
                    <th style="width: 80px;">私密</th>
                    <th style="width: 150px;">时间</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 180px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="11" style="text-align: center; padding: 40px; color: #999;">
                        暂无留言
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                <tr>
                    <td style="text-align: center;"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                    <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                    <td style="font-size: 12px; color: #666;">
                            <?php echo !empty($row['category_id']) && isset($catMap[(int)$row['category_id']]) ? e($catMap[(int)$row['category_id']]) : '<span style="color:#ccc;">未分类</span>'; ?>
                        </td>
                        <td><?php echo e($row['author']); ?></td>
                        <td style="font-size: 12px;">
                            <?php if (!empty($row['member_id']) && !empty($row['member_username'])): ?>
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['member_id']]); ?>" title="编辑该会员">
                                <?php echo e($row['member_display_name'] ?: $row['member_username']); ?>
                            </a>
                            <?php else: ?>
                            <span style="color: #ccc;">游客</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 13px; color: #555;">
                            <?php echo e(mb_substr($row['content'], 0, 60)); ?><?php echo mb_strlen($row['content']) > 60 ? '...' : ''; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['reply'])): ?>
                            <span class="badge badge-success" title="<?php echo e(mb_substr($row['reply'], 0, 100)); ?>">已回复</span>
                            <?php else: ?>
                            <span class="badge badge-muted">未回复</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['is_private'])): ?>
                            <span class="badge badge-private">私密</span>
                            <?php else: ?>
                            <span class="badge badge-muted">公开</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: #999;">
                            <?php echo !empty($row['create_time']) ? date('Y-m-d H:i', $row['create_time']) : '-'; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">已通过</span>
                            <?php else: ?>
                            <span class="badge badge-muted">隐藏</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="javascript:void(0)" onclick="toggleReplyForm(<?php echo (int)$row['id']; ?>)" class="btn-mini"><?php echo !empty($row['reply']) ? '修改回复' : '回复'; ?></a>
                            <?php if ($row['status'] == 1): ?>
                            <form method="post" action="<?php echo admin_url('Guestbook', 'unapprove', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">隐藏</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Guestbook', 'approve', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">通过</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Guestbook', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这条留言吗？');">删除</a>
                        </td>
                    </tr>
                    <!-- 内联回复表单 -->
                    <tr id="reply-row-<?php echo (int)$row['id']; ?>" style="display:none;background:#f7f9fc;">
                        <td colspan="10" style="padding: 16px 20px;">
                            <form method="post" action="<?php echo admin_url('Guestbook', 'reply', ['id' => $row['id']]); ?>" class="reply-form">
                                <div class="reply-form-header">
                                    <strong>管理员回复</strong>
                                    <?php if (!empty($row['reply_time'])): ?>
                                    <?php
                                        $replyEdited = !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time'];
                                        $replyMeta = '首次回复：' . date('Y-m-d H:i', $row['reply_time']);
                                        if ($replyEdited) {
                                            $replyMeta .= ' · 最后修改：' . date('Y-m-d H:i', $row['reply_update_time']);
                                        }
                                    ?>
                                    <span style="color:#999;font-size:12px;"><?php echo $replyMeta; ?></span>
                                    <?php endif; ?>
                                </div>
                                <textarea name="reply" rows="3" placeholder="请输入回复内容..." required maxlength="2000"><?php echo !empty($row['reply']) ? e($row['reply']) : ''; ?></textarea>
                                <div class="reply-form-actions">
                                    <button type="submit" class="btn btn-sm" style="background:#1a73e8;">保存回复</button>
                                    <a href="javascript:void(0)" onclick="toggleReplyForm(<?php echo (int)$row['id']; ?>)" class="btn btn-sm" style="background:#999;text-decoration:none;">取消</a>
                                </div>
                            </form>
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
    <a href="<?php echo guestbook_page_url(1, $catId, $replyStatus, $status, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo guestbook_page_url($page - 1, $catId, $replyStatus, $status, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo guestbook_page_url($i, $catId, $replyStatus, $status, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo guestbook_page_url($page + 1, $catId, $replyStatus, $status, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo guestbook_page_url($totalPages, $catId, $replyStatus, $status, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<script>
function toggleReplyForm(id) {
    var row = document.getElementById('reply-row-' + id);
    if (row) {
        row.style.display = row.style.display === 'none' ? 'table-row' : 'none';
    }
}
</script>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 20px; }

.filter-bar { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.filter-group { display: flex; flex-direction: column; gap: 4px; }
.filter-group label { font-size: 12px; color: #666; }
.filter-group select { padding: 6px 10px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; min-width: 120px; }
.filter-group select:focus { border-color: #1a73e8; outline: none; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }
.badge-private { background: #fff2e8; color: #fa8c16; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
.btn-sm { padding: 6px 14px; font-size: 13px; }

.td-actions { white-space: nowrap; }

.reply-form { display: flex; flex-direction: column; gap: 10px; }
.reply-form-header { display: flex; gap: 12px; align-items: center; font-size: 14px; }
.reply-form textarea { width: 100%; padding: 10px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; resize: vertical; font-family: inherit; }
.reply-form textarea:focus { border-color: #1a73e8; outline: none; }
.reply-form-actions { display: flex; gap: 8px; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link { padding: 6px 12px; border: 1px solid #ddd; border-radius: 4px; text-decoration: none; color: #555; font-size: 13px; }
.page-link:hover { border-color: #4A6CF7; color: #4A6CF7; }
.page-link.active { background: #4A6CF7; color: #fff; border-color: #4A6CF7; }
.page-info { margin-left: 12px; font-size: 13px; color: #999; }

/* 批量操作 */
.batch-bar { display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: #f7f9fc; border-bottom: 1px solid #e8e8e8; flex-wrap: wrap; }
.batch-bar .label { font-size: 13px; color: #666; margin-right: 4px; }
.batch-form { margin: 0; }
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
</style>

<script>
(function(){
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var batchDeleteIds = document.getElementById('batchDeleteIds');
    var batchApproveIds = document.getElementById('batchApproveIds');
    var batchHideIds = document.getElementById('batchHideIds');

    function sync() {
        var ids = [];
        rowChecks.forEach(function(cb){
            if (cb.checked) ids.push(cb.value);
        });
        var joined = ids.join(',');
        if (batchDeleteIds) batchDeleteIds.value = joined;
        if (batchApproveIds) batchApproveIds.value = joined;
        if (batchHideIds) batchHideIds.value = joined;
        if (batchCount) batchCount.textContent = ids.length;
        if (batchBar) batchBar.style.display = ids.length ? 'flex' : 'none';
    }

    if (checkAll) {
        checkAll.addEventListener('change', function(){
            rowChecks.forEach(function(cb){ cb.checked = checkAll.checked; });
            sync();
        });
    }
    rowChecks.forEach(function(cb){
        cb.addEventListener('change', sync);
    });

    window.confirmBatch = function(form, actionText) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) { alert('请先勾选要操作的记录'); return false; }
        return confirm('确定要' + actionText + '选中的 ' + ids.split(',').length + ' 条记录吗？');
    };
})();
</script>
