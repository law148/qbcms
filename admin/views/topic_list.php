<?php
/**
 * 专题列表视图
 *
 * 接收变量：
 * @var array $topics  专题列表
 * @var array $admin   管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 专题信息已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 专题已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>专题管理</h2>
        <p class="page-desc">管理网站专题，可将文章关联到专题进行聚合展示。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Topic', 'settings'); ?>" class="btn btn-secondary">设置</a>
        <a href="<?php echo admin_url('Topic', 'create'); ?>" class="btn btn-primary">+ 添加专题</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>专题列表</h3>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 60px;">排序</th>
                    <th style="width: 180px;">专题名称</th>
                    <th style="width: 35%;">描述</th>
                    <th style="width: 100px;">封面图</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 80px;">文章数</th>
                    <th style="width: 100px;">专题文章</th>
                    <th style="width: 140px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($topics)): ?>
                <tr>
                    <td colspan="9" style="text-align: center; padding: 40px; color: #999;">
                        暂无专题，点击右上角"添加专题"创建第一个专题
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($topics as $topic): ?>
                <tr>
                    <td style="text-align: center;"><code style="font-size:13px;color:#4A6CF7;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo (int)$topic['id']; ?></code></td>
                    <td style="text-align: center;"><?php echo (int)$topic['sort']; ?></td>
                    <td>
                        <a href="<?php echo topic_url($topic['id']); ?>" target="_blank" title="前台查看" class="cat-name" style="color: #333;">
                            <?php echo e($topic['title']); ?>
                        </a>
                    </td>
                        <td><?php echo e(mb_strcut($topic['description'] ?? '', 0, 40)); ?></td>
                        <td>
                            <?php if (!empty($topic['image'])): ?>
                            <img src="<?php echo e($topic['image']); ?>" style="max-height: 40px; max-width: 80px; object-fit: cover; border-radius: 3px;">
                            <?php else: ?>
                            <span style="color: #999; font-size: 12px;">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($topic['status'] == 1): ?>
                            <span class="badge badge-success">显示</span>
                            <?php else: ?>
                            <span class="badge badge-muted">隐藏</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align: center;">
                            <?php echo (int)($articleCounts[$topic['id']] ?? 0); ?>
                        </td>
                        <td style="text-align: center; white-space: nowrap;">
                            <a href="<?php echo admin_url('Article', 'index', ['topic_id' => $topic['id']]); ?>"
                               class="btn-mini" title="查看文章管理中该专题下的文章">管理文章</a>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Topic', 'edit', ['id' => $topic['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Topic', 'delete', ['id' => $topic['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除专题「<?php echo e($topic['title']); ?>」吗？\n删除前请确保该专题下无文章。');">删除</a>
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
</style>
