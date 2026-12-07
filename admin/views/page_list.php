<?php
/**
 * 单页列表视图
 *
 * 接收变量：
 * @var array $pages   单页列表
 * @var array $admin   管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 单页信息已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 单页已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>单页管理</h2>
        <p class="page-desc">管理网站独立单页，如关于我们、联系我们等。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Page', 'create'); ?>" class="btn btn-primary">+ 添加单页</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>单页列表</h3>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 60px;">ID</th>
                    <th>单页名称</th>
                    <th style="width: 180px;">别名 (URL)</th>
                    <th style="width: 100px;">模板</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 160px;">更新时间</th>
                    <th style="width: 140px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pages)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; padding: 40px; color: #999;">
                        暂无单页，点击右上角"添加单页"创建第一个单页
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($pages as $page): ?>
                    <tr>
                        <td style="text-align: center;"><?php echo (int)$page['id']; ?></td>
                        <td>
                            <a href="/page/<?php echo e($page['alias']); ?>.html" target="_blank" title="前台查看" class="cat-name" style="color: #333;">
                                <?php echo e($page['name']); ?>
                            </a>
                        </td>
                        <td><code><?php echo e($page['alias']); ?></code></td>
                        <td><?php echo e($page['template'] ?? 'about.html'); ?></td>
                        <td>
                            <?php if ($page['status'] == 1): ?>
                            <span class="badge badge-success">显示</span>
                            <?php else: ?>
                            <span class="badge badge-muted">隐藏</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo !empty($page['update_time']) ? date('Y-m-d H:i', $page['update_time']) : '-'; ?></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Page', 'edit', ['id' => $page['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Page', 'delete', ['id' => $page['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除单页「<?php echo e($page['name']); ?>」吗？');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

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
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }

.btn-mini, .btn-danger-mini {
    display: inline-block; padding: 3px 10px; font-size: 12px;
    border-radius: 3px; text-decoration: none; margin-right: 4px;
    border: 1px solid #ddd; color: #555; background: #fff;
}
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }

code {
    background: #f5f5f5; padding: 2px 6px; border-radius: 3px;
    font-size: 13px; color: #666; font-family: Consolas, monospace;
}
</style>
