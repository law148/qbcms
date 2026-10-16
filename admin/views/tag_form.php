<?php
/**
 * tags表单视图（创建/编辑共用）
 *
 * 接收变量：
 * @var string $action     create 或 edit
 * @var array  $tag        编辑时为tags数据，创建时为空数组
 * @var array  $admin      管理员信息
 */

$errorMsg = input('error', '', 'get');

$formAction = ($action === 'edit')
    ? admin_url('Tag', 'edit', ['id' => $tag['id'] ?? 0])
    : admin_url('Tag', 'create');
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $action === 'edit' ? '编辑tags' : '添加tags'; ?></h2>
    <p class="page-desc"><?php echo $action === 'edit' ? '修改tags名称' : '创建新的文章tags'; ?></p>
</div>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form">
    <div class="panel">
        <div class="panel-header"><h3>tags信息</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>tags名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo e($tag['name'] ?? ''); ?>"
                       placeholder="如：教程" required autofocus>
                <div class="hint">tags名称不能重复。<?php echo $action === 'edit' ? '修改后，所有关联此tags的文章将自动更新。' : '创建后可在文章编辑页通过此tags名关联文章。'; ?></div>
            </div>
            <?php if ($action === 'edit' && isset($tag['count'])): ?>
            <div class="form-group">
                <label>当前关联文章数</label>
                <div class="static-value"><?php echo (int)$tag['count']; ?> 篇</div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary">
            <?php echo $action === 'edit' ? '保存修改' : '创建tags'; ?>
        </button>
        <a href="<?php echo admin_url('Tag'); ?>" class="btn btn-default">返回列表</a>
    </div>
</form>

<style>
.page-header { margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 12px 20px; background: #fafafa; border-bottom: 1px solid #e8e8e8; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.settings-form .form-group { margin-bottom: 16px; }
.settings-form .form-group label { display: block; margin-bottom: 6px; font-size: 14px; color: #555; font-weight: 500; }
.settings-form .form-group .required { color: #ff4d4f; }
.settings-form .form-group input[type="text"],
.settings-form .form-group .form-select {
    width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px;
    font-size: 14px; color: #333; font-family: inherit; background: #fff;
}
.settings-form .form-group input:focus,
.settings-form .form-group .form-select:focus {
    border-color: #4A6CF7; outline: none; box-shadow: 0 0 0 2px rgba(74,108,247,0.1);
}
.settings-form .form-group .hint { font-size: 12px; color: #999; margin-top: 4px; }
.static-value { font-size: 14px; color: #333; padding: 8px 0; }

.form-actions { text-align: center; padding: 20px 0; }
.form-actions .btn { margin: 0 6px; }
</style>
