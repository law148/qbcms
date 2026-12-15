<?php
/**
 * 表单管理列表
 *
 * @var array $list    表单清单
 * @var array $missing 尚未建表单的业务类型（biz_key => 记录）
 * @var array $seed    播种报告
 * @var array $admin   管理员信息
 */
$saved    = (int)input('saved', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$errorMsg = (string)input('error', '', 'get');
$created  = isset($seed['created']) && is_array($seed['created']) ? $seed['created'] : [];
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 表单定义已更新，新提交按新字段收件，历史记录保持原快照。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 表单定义已删除。</div>
<?php endif; ?>
<?php if (!empty($created)): ?>
<div class="alert alert-success"><strong>已同步内置表单：</strong><?php echo e(implode('、', $created)); ?>。</div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>表单管理</h2>
        <p class="page-desc">每个业务类型对应一张表单定义；这里维护字段、预览与引用关系，业务类型页负责绑定。投稿表单由投稿模块内置维护，不在本列表显示。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('BusinessType'); ?>" class="btn-mini">业务类型</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>表单定义（共 <?php echo count($list); ?> 张）</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($list)): ?>
        <p style="padding:24px;color:#999;">暂无表单定义。</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:150px;">表单名称</th>
                    <th style="width:130px;">业务标识</th>
                    <th style="width:180px;">绑定业务类型</th>
                    <th style="width:80px;">字段数</th>
                    <th style="width:80px;">业务量</th>
                    <th style="width:150px;">更新时间</th>
                    <th style="width:220px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($list as $it): ?>
                <tr>
                    <td><strong><?php echo e($it['name']); ?></strong></td>
                    <td><code style="font-size:12px;color:#4A6CF7;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo e($it['biz_type']); ?></code></td>
                    <td>
                        <?php if ($it['is_bound']): ?>
                        <span class="badge badge-success">已绑定</span> <?php echo e($it['bound']); ?>
                        <?php elseif ($it['bound'] !== ''): ?>
                        <span class="badge badge-muted">同标识业务未绑定</span>
                        <?php else: ?>
                        <span class="badge badge-muted">无对应业务类型</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo (int)$it['field_count']; ?></td>
                    <td><?php echo (int)$it['count']; ?></td>
                    <td><?php echo $it['update_time'] > 0 ? e(format_time($it['update_time'], 'Y-m-d H:i')) : '-'; ?></td>
                    <td class="td-actions">
                        <a href="<?php echo admin_url('BusinessForm', 'form', ['biz_type' => $it['biz_type']]); ?>" class="btn-mini">编辑字段</a>
                        <a href="<?php echo admin_url('BusinessForm', 'preview', ['biz_type' => $it['biz_type']]); ?>" class="btn-mini" target="_blank" rel="noopener">预览</a>
<form method="post" action="<?php echo admin_url('BusinessForm', 'delete'); ?>" style="display:inline;"
                              onsubmit="return confirm('确定删除表单「<?php echo e($it['name']); ?>」吗？有业务记录或被业务类型引用时会被拒绝。');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="biz_type" value="<?php echo e($it['biz_type']); ?>">
                            <button type="submit" class="btn-mini btn-danger-mini">删除</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($missing)): ?>
<div class="panel">
    <div class="panel-header">
        <h3>尚未建表单的业务类型（<?php echo count($missing); ?> 个）</h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:160px;">业务标识</th>
                    <th style="width:200px;">业务名称</th>
                    <th>说明</th>
                    <th style="width:160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($missing as $k => $t): ?>
                <tr>
                    <td><code style="font-size:12px;"><?php echo e($k); ?></code></td>
                    <td><?php echo e($t['name']); ?></td>
                    <td style="color:#999;font-size:13px;">未配置表单时，前台无法提交，后台下拉也不会出现。</td>
                    <td><a href="<?php echo admin_url('BusinessForm', 'form', ['biz_type' => $k]); ?>" class="btn-mini">建表单</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid #ddd; color: #555; background: #fff; text-decoration: none; cursor: pointer; margin-right: 4px; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #e74c3c; border-color: #f5c6c2; }
.btn-danger-mini:hover { background: #fdecea; color: #c0392b; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 16px; border-bottom: 1px solid #f0f0f0; }
.panel-header h3 { font-size: 15px; color: #333; font-weight: 500; }
.panel-body { padding: 0; overflow-x: auto; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; white-space: nowrap; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }
.td-actions { white-space: nowrap; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; background: #f5f5f5; color: #666; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }
</style>