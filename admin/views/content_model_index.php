<?php
/**
 * 内容模型列表视图
 *
 * 接收变量：
 * @var array $models  模型定义集合（name => 定义，含系统内置）
 * @var array $admin   管理员信息
 *
 * 说明：系统内置模型（文章 / 单页 / 专题）由各自的专用控制器管理内容，
 *       本页对其模型级信息（标识 / 表名 / 名称 / 状态 / 排序 / 访问方式）只读展示，
 *       禁止删除；内置字段锁定、不可删除或改名改类型，但可进入「字段管理」新增自定义字段。
 */

$saved    = (int)input('saved', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$errorMsg = (isset($error) && $error !== '') ? $error : input('error', '', 'get');

if (!function_exists('cm_field_count')) {
    function cm_field_count($def)
    {
        return (isset($def['fields']) && is_array($def['fields'])) ? count($def['fields']) : 0;
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 内容模型已更新，对应数据表结构已同步。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 内容模型与其数据表已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>内容模型</h2>
        <p class="page-desc">定义网站的内容类型（数据表与字段）。新建模型并添加字段后，即可零代码增删改查其内容。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ContentModel', 'health'); ?>" class="btn-plain" style="margin-right:8px;">字段体检</a>
        <a href="<?php echo admin_url('ContentModel', 'create'); ?>" class="btn-primary">+ 新建模型</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>模型列表</h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 140px;">模型标识</th>
                    <th style="width: 160px;">模型名称</th>
                    <th style="width: 160px;">数据表</th>
                    <th style="width: 80px;">字段数</th>
                    <th style="width: 90px;">来源</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 300px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($models)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; padding: 40px; color: #999;">
                        暂无内容模型，点击右上角"新建模型"创建第一个模型
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($models as $name => $def): ?>
                    <?php
                    $isSystem = !empty($def['is_system']);
                    $title    = isset($def['title']) && $def['title'] !== '' ? $def['title'] : $name;
                    $table    = isset($def['table']) ? $def['table'] : '';
                    $status   = isset($def['status']) ? (int)$def['status'] : 1;
                    ?>
                <tr>
                    <td><code style="font-size:13px;color:#4A6CF7;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo e($name); ?></code></td>
                    <td><?php echo e($title); ?></td>
                    <td><code style="font-size:12px;color:#666;"><?php echo e($table); ?></code></td>
                    <td style="text-align: center;"><?php echo (int)cm_field_count($def); ?></td>
                    <td>
                        <?php if ($isSystem): ?>
                        <span class="badge badge-info">系统内置</span>
                        <?php else: ?>
                        <span class="badge">自定义</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($status === 1): ?>
                        <span class="badge badge-success">启用</span>
                        <?php else: ?>
                        <span class="badge badge-muted">停用</span>
                        <?php endif; ?>
                    </td>
                    <td class="td-actions">
                        <?php if ($isSystem): ?>
                        <a href="<?php echo admin_url('ContentModel', 'edit', ['name' => $name]); ?>" class="btn-mini">字段管理</a>
                        <span style="color: #999; font-size: 12px; margin-left: 4px;">模型信息由系统维护</span>
                        <?php else: ?>
                        <a href="<?php echo admin_url('ContentModel', 'edit', ['name' => $name]); ?>" class="btn-mini">编辑模型</a>
                        <a href="<?php echo admin_url('ContentModel', 'delete', ['name' => $name]); ?>"
                           class="btn-mini btn-danger-mini"
                           onclick="return confirm('确定删除模型「<?php echo e($title); ?>」吗？\n该模型的数据表与全部字段定义都会被一并删除，且不可恢复！');">删除</a>
                        <?php endif; ?>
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

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; text-decoration: none; background: #4A6CF7; color: #fff; }
.btn-primary:hover { background: #3b5de7; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 16px; border-bottom: 1px solid #f0f0f0; }
.panel-header h3 { font-size: 15px; color: #333; font-weight: 500; }
.panel-body { padding: 0; overflow-x: auto; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; background: #f5f5f5; color: #666; }
.badge-success { background: #f0fff0; color: #52c41a; }
.badge-muted { background: #f5f5f5; color: #999; }
.badge-info { background: #e6f7ff; color: #1890ff; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid #ddd; color: #555; background: #fff; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

.td-actions { white-space: nowrap; }
</style>