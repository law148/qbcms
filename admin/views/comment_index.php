<?php
/**
 * 评论列表视图（含审核、管理员回复）
 *
 * 接收变量：
 * @var array $list       评论列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var array $admin      管理员信息
 */

$deleted     = (int)input('deleted', 0, 'get');
$approved    = (int)input('approved', 0, 'get');
$unapproved  = (int)input('unapproved', 0, 'get');
$replied     = (int)input('replied', 0, 'get');
$errorMsg    = input('error', '', 'get');

if (!function_exists('comment_page_url')) {
    function comment_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        $status = (int)input('status', -1, 'get');
        if ($status >= 0) $params['status'] = $status;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Comment', 'index', $params);
    }
}
?>

<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 评论已删除。</div>
<?php endif; ?>
<?php if (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 审核成功！</strong> 评论已通过审核。</div>
<?php endif; ?>
<?php if (!empty($unapproved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong> 评论已隐藏。</div>
<?php endif; ?>
<?php if (!empty($replied)): ?>
<div class="alert alert-success"><strong>✓ 回复成功！</strong> 管理员回复已保存。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>评论管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条评论</p>
    </div>
</div>

<!-- 状态筛选 + 分页条数 -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
    <div class="filter-tabs">
        <a href="<?php echo admin_url('Comment'); ?>" class="filter-tab <?php echo ($status ?? -1) < 0 ? 'active' : ''; ?>">全部</a>
        <a href="<?php echo admin_url('Comment', 'index', ['status' => 0]); ?>" class="filter-tab <?php echo ($status ?? -1) === 0 ? 'active' : ''; ?>">待审核</a>
        <a href="<?php echo admin_url('Comment', 'index', ['status' => 1]); ?>" class="filter-tab <?php echo ($status ?? -1) === 1 ? 'active' : ''; ?>">已通过</a>
    </div>
    <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:#666;">
        <label style="font-size:13px;color:#666;">每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url('Comment','index',['status'=>(int)($status??-1)]); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
        <label style="font-size:13px;color:#666;">条</label>
    </div>
</div>

<!-- 评论表格 -->
<div class="panel">
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Comment', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
        <form method="post" action="<?php echo admin_url('Comment', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '审核通过');">
            <input type="hidden" name="ids" id="batchApproveIds" value="">
            <input type="hidden" name="status" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量通过</button>
        </form>
        <form method="post" action="<?php echo admin_url('Comment', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '隐藏');">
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
                    <th style="width: 180px;">标题</th>
                    <th style="width: 90px;">模型</th>
                    <th style="width: 100px;">昵称</th>
                    <th style="width: 100px;">会员</th>
                    <th>内容</th>
                    <th style="width: 90px;">回复</th>
                    <th style="width: 120px;">IP</th>
                    <th style="width: 100px;">邮箱</th>
                    <th style="width: 150px;">时间</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 200px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="13" style="text-align: center; padding: 40px; color: #999;">
                        暂无评论
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                <tr>
                    <td style="text-align: center;"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                    <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <?php $target = (isset($row['target']) && is_array($row['target'])) ? $row['target'] : null; ?>
                        <td>
                            <?php if ($target && !empty($target['resolved']) && !empty($target['url'])): ?>
                            <a href="<?php echo e($target['url']); ?>" target="_blank" title="<?php echo e($target['title']); ?>">
                                <?php echo e(mb_substr($target['title'], 0, 25)); ?><?php echo mb_strlen($target['title']) > 25 ? '...' : ''; ?>
                            </a>
                            <?php else: ?>
                            <span style="color: #999;"><?php echo e($target ? $target['title'] : '内容已删除或不可解析'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: #666;">
                            <?php
                            $modelLabel = (string)($row['target_model_label'] ?? '—');
                            $modelUrl   = (string)($row['target_model_url'] ?? '');
                            ?>
                            <?php if ($modelUrl !== ''): ?>
                            <a href="<?php echo e($modelUrl); ?>" target="_blank" title="查看「<?php echo e($modelLabel); ?>」的内容列表"><?php echo e($modelLabel); ?></a>
                            <?php elseif ($modelLabel === '不可归属'): ?>
                            <span style="color: #999;" title="无法归属到现有内容模型：该评论提交时未记录模型标识，或对应模型已不存在"><?php echo e($modelLabel); ?></span>
                            <?php else: ?>
                            <?php echo e($modelLabel); ?>
                            <?php endif; ?>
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
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['ip']); ?></td>
                        <td style="font-size: 12px; color: #999;"><?php echo e($row['email'] ?: '-'); ?></td>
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
                            <form method="post" action="<?php echo admin_url('Comment', 'unapprove', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">隐藏</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Comment', 'approve', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">通过</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Comment', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这条评论吗？');">删除</a>
                        </td>
                    </tr>
                    <!-- 内联回复表单 -->
                    <tr id="reply-row-<?php echo (int)$row['id']; ?>" style="display:none;background:#f7f9fc;">
                        <td colspan="13" style="padding: 16px 20px;">
                            <form method="post" action="<?php echo admin_url('Comment', 'reply', ['id' => $row['id']]); ?>" class="reply-form">
                                <div class="reply-form-header">
                                    <strong>管理员回复</strong>
                                    <?php if (!empty($row['reply_time'])): ?>
                                    <?php
                                        $replyEdited = !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time'];
                                        $replyMeta = '首次回复：' . date('Y-m-d H:i', $row['reply_time']);
                                        if ($replyEdited) {
                                            $replyMeta .= ' · 最后修改：' . date('Y-m-d H:i', $row['reply_update_time']);
                                        }
                                        if (!empty($row['reply_admin'])) {
                                            $replyMeta .= ' · ' . $row['reply_admin'];
                                        }
                                    ?>
                                    <span style="color:#999;font-size:12px;"><?php echo e($replyMeta); ?></span>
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
    <a href="<?php echo comment_page_url(1, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo comment_page_url($page - 1, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo comment_page_url($i, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo comment_page_url($page + 1, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo comment_page_url($totalPages, $pageSize); ?>" class="page-link">末页</a>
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

.filter-tabs { display: flex; gap: 0; margin-bottom: 16px; border-bottom: 2px solid #e2e8f0; }
.filter-tab { padding: 8px 18px; font-size: 13px; color: #64748b; text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -2px; }
.filter-tab:hover { color: #4A6CF7; }
.filter-tab.active { color: #4A6CF7; border-bottom-color: #4A6CF7; font-weight: 500; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 0; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }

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

/* 批量操作栏 */
.batch-bar { display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: #f7f9fc; border-bottom: 1px solid #e8e8e8; flex-wrap: wrap; }
.batch-bar .batch-count { font-size: 13px; color: #666; margin-right: 8px; }
.batch-form { display: inline; }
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
</style>

<script>
(function() {
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var batchDeleteIds = document.getElementById('batchDeleteIds');
    var batchApproveIds = document.getElementById('batchApproveIds');
    var batchHideIds = document.getElementById('batchHideIds');

    function updateBatch() {
        var checked = [];
        rowChecks.forEach(function(cb) {
            if (cb.checked) checked.push(cb.value);
        });
        var ids = checked.join(',');
        if (batchDeleteIds) batchDeleteIds.value = ids;
        if (batchApproveIds) batchApproveIds.value = ids;
        if (batchHideIds) batchHideIds.value = ids;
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