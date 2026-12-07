<?php
/**
 * 日志详情视图
 *
 * 接收变量：
 * @var array|null $log         日志记录详情
 * @var array|null $objectData  解析后的操作数据快照
 * @var string     $error       错误消息（日志不存在时）
 * @var array      $admin       管理员信息
 */

// 当前管理员权限
$canDelete = in_array('*', $admin['permissions'] ?? []) || in_array('log_delete', $admin['permissions'] ?? []);
?>

<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>提示：</strong><?php echo e($error); ?></div>
<div style="margin-top:20px;">
    <a href="<?php echo admin_url('Log'); ?>" class="btn" style="background:#1a73e8;">返回日志列表</a>
</div>
<?php else: ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>日志详情 #<?php echo (int)$log['id']; ?></h2>
        <p class="page-desc">查看单条操作日志的详细信息</p>
    </div>
    <div class="page-header-right">
        <?php if ($canDelete): ?>
        <a href="<?php echo admin_url('Log', 'delete', ['id' => $log['id']]); ?>"
           class="btn btn-danger"
           onclick="return confirm('确定删除这条日志吗？');">删除此日志</a>
        <?php endif; ?>
    </div>
</div>

<div class="detail-info">
    <div class="info-row">
        <span class="info-label">管理员</span>
        <?php $adminDisplay = ($adminNames ?? [])[$log['admin_username']] ?? $log['admin_username']; ?>
        <span class="info-value"><?php echo e($adminDisplay); ?><?php if ((string)$adminDisplay !== (string)$log['admin_username']): ?>（<?php echo e($log['admin_username']); ?>）<?php endif; ?> <code style="font-size:11px;color:#aaa;">ID: <?php echo (int)$log['admin_id']; ?></code></span>
    </div>
    <div class="info-row">
        <span class="info-label">功能模块</span>
        <span class="info-value">
            <span class="badge badge-module-<?php echo e($log['module']); ?>"><?php echo e($log['module_label']); ?></span>
            <code style="font-size:11px;color:#aaa;margin-left:6px;"><?php echo e($log['module']); ?></code>
        </span>
    </div>
    <div class="info-row">
        <span class="info-label">操作类型</span>
        <span class="info-value">
            <span class="badge badge-action-<?php echo e($log['action']); ?>"><?php echo e($log['action_label']); ?></span>
            <code style="font-size:11px;color:#aaa;margin-left:6px;"><?php echo e($log['action']); ?></code>
        </span>
    </div>
    <div class="info-row">
        <span class="info-label">对象 ID</span>
        <span class="info-value"><?php echo !empty($log['object_id']) ? (int)$log['object_id'] : '-'; ?></span>
    </div>
    <div class="info-row">
        <span class="info-label">对象名称</span>
        <span class="info-value"><?php echo e($log['object_name'] ?? '-'); ?></span>
    </div>
    <div class="info-row">
        <span class="info-label">操作结果</span>
        <span class="info-value"><?php echo e($log['result'] ?: '成功'); ?></span>
    </div>
    <div class="info-row">
        <span class="info-label">IP 地址</span>
        <span class="info-value"><?php echo e($log['ip']); ?></span>
    </div>
    <div class="info-row">
        <span class="info-label">操作时间</span>
        <span class="info-value"><?php echo e($log['time_str']); ?></span>
    </div>
</div>

<?php if (!empty($objectData)): ?>
<div class="panel" style="margin-top: 20px;">
    <div class="panel-header">
        <h3>操作数据快照</h3>
    </div>
    <div class="panel-body">
        <?php if (is_array($objectData)): ?>
        <table class="data-table" style="width:100%;">
            <thead>
                <tr>
                    <th style="width: 180px;">字段</th>
                    <th>值</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($objectData as $field => $value): ?>
                <tr>
                    <td style="font-weight:500;color:#555;"><?php echo e($field); ?></td>
                    <td style="font-size:13px;color:#333;word-break:break-all;">
                        <?php
                        if (is_array($value) || is_object($value)) {
                            echo e(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                        } elseif (is_bool($value)) {
                            echo $value ? 'true' : 'false';
                        } elseif ($value === null) {
                            echo '<span style="color:#ccc;">NULL</span>';
                        } else {
                            echo e((string)$value);
                        }
                        ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <pre style="background:#f5f5f5;padding:12px;border-radius:4px;font-size:13px;overflow-x:auto;margin:0;white-space:pre-wrap;word-break:break-all;"><?php echo e((string)$objectData); ?></pre>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div style="margin-top: 20px;">
    <a href="<?php echo admin_url('Log'); ?>" class="btn" style="background:#1a73e8;">返回日志列表</a>
</div>

<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }
.page-header-right { display: flex; gap: 8px; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.detail-info { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; overflow: hidden; }
.info-row { display: flex; border-bottom: 1px solid #f0f0f0; }
.info-row:last-child { border-bottom: none; }
.info-label { width: 120px; min-width: 120px; padding: 12px 16px; font-size: 13px; color: #999; background: #fafafa; font-weight: 500; }
.info-value { padding: 12px 16px; font-size: 14px; color: #333; flex: 1; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-module-category  { background: #e6f7ff; color: #1890ff; }
.badge-module-article   { background: #f6ffed; color: #52c41a; }
.badge-module-comment   { background: #fff7e6; color: #fa8c16; }
.badge-module-guestbook { background: #fff0f6; color: #eb2f96; }
.badge-module-topic     { background: #f9f0ff; color: #722ed1; }
.badge-module-member    { background: #e6fffb; color: #13c2c2; }
.badge-module-setting   { background: #f5f5f5; color: #595959; }
.badge-module-admin     { background: #fff1f0; color: #cf1322; }
.badge-module-role      { background: #fcffe6; color: #a0d911; }
.badge-module-recycle   { background: #fffbe6; color: #d4b106; }
.badge-module-login     { background: #e6f4ff; color: #0958d9; }

.badge-action-add     { background: #f6ffed; color: #389e0d; }
.badge-action-edit    { background: #e6f7ff; color: #096dd9; }
.badge-action-delete  { background: #fff1f0; color: #cf1322; }
.badge-action-audit   { background: #fff7e6; color: #d46b08; }
.badge-action-login   { background: #e6fffb; color: #08979c; }
.badge-action-logout  { background: #f5f5f5; color: #595959; }
.badge-action-clear   { background: #fff1f0; color: #cf1322; }
.badge-action-restore { background: #f6ffed; color: #389e0d; }
.badge-action-config  { background: #fff7e6; color: #d46b08; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: #fafafa; padding: 10px 12px; text-align: left; font-size: 13px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.data-table td { padding: 10px 12px; font-size: 14px; color: #333; border-bottom: 1px solid #f0f0f0; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
.btn-danger { background: #ff4d4f; }
.btn-danger:hover { background: #ff7875; }
</style>
