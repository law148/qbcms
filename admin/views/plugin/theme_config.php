<?php
/**
 * 主题配置项视图（theme.json settings）
 *
 * @var string     $themeName 主题目录名
 * @var array|null $themeMeta theme.json 内容
 * @var array      $schema    配置项 schema
 * @var array      $values    当前值（默认值 ⊕ 站点已保存值）
 * @var string     $success   成功提示
 * @var string     $error     错误提示
 */
$title = ($themeMeta !== null && !empty($themeMeta['title'])) ? (string)$themeMeta['title'] : $themeName;
?>
<?php if (!empty($success)): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="content-box">
    <div class="content-box-header">
        <h3>主题配置：<?php echo e($title); ?> <span style="font-size:12px;color:#999;font-weight:400;"><?php echo e($themeName); ?></span></h3>
    </div>
    <div class="form-box">
        <form method="post" action="<?php echo admin_url('Plugin', 'themeConfig', ['name' => $themeName]); ?>">
            <?php echo csrf_field(); ?>
            <?php foreach ($schema as $field): ?>
            <div class="form-item">
                <label class="form-label"><?php echo e($field['label']); ?></label>
                <div class="form-input">
                    <?php $val = isset($values[$field['key']]) ? $values[$field['key']] : $field['default']; ?>
                    <?php if ($field['type'] === 'textarea'): ?>
                    <textarea name="settings[<?php echo e($field['key']); ?>]" rows="4" style="width:100%;max-width:560px;padding:8px 10px;border:1px solid #ddd;border-radius:4px;"><?php echo e((string)$val); ?></textarea>
                    <?php elseif ($field['type'] === 'select'): ?>
                    <select name="settings[<?php echo e($field['key']); ?>]" style="padding:7px 10px;border:1px solid #ddd;border-radius:4px;min-width:200px;">
                        <?php foreach ($field['options'] as $ok => $ov): ?>
                        <option value="<?php echo e($ok); ?>" <?php echo ((string)$val === (string)$ok) ? 'selected' : ''; ?>><?php echo e($ov); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php elseif ($field['type'] === 'checkbox'): ?>
                    <label style="display:inline-flex;align-items:center;gap:6px;">
                        <input type="checkbox" name="settings[<?php echo e($field['key']); ?>]" value="1" <?php echo !empty($val) ? 'checked' : ''; ?>>
                        <span style="color:#666;font-size:13px;">启用</span>
                    </label>
                    <?php elseif ($field['type'] === 'color'): ?>
                    <input type="color" name="settings[<?php echo e($field['key']); ?>]" value="<?php echo e((string)$val); ?>" style="width:60px;height:32px;padding:0;border:1px solid #ddd;border-radius:4px;">
                    <?php elseif ($field['type'] === 'number'): ?>
                    <input type="number" name="settings[<?php echo e($field['key']); ?>]" value="<?php echo e((string)$val); ?>" style="width:160px;padding:7px 10px;border:1px solid #ddd;border-radius:4px;">
                    <?php else: ?>
                    <input type="text" name="settings[<?php echo e($field['key']); ?>]" value="<?php echo e((string)$val); ?>" style="width:100%;max-width:420px;padding:7px 10px;border:1px solid #ddd;border-radius:4px;">
                    <?php endif; ?>
                    <?php if ($field['description'] !== ''): ?>
                    <div style="font-size:12px;color:#999;margin-top:4px;"><?php echo e($field['description']); ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">保存配置</button>
                <a href="<?php echo admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']); ?>" class="btn">返回主题列表</a>
            </div>
        </form>
    </div>
</div>

<style>
.form-box { padding: 20px; }
.form-item { display: flex; gap: 16px; padding: 12px 0; border-bottom: 1px solid #f0f0f0; }
.form-item:last-child { border-bottom: 0; }
.form-label { width: 160px; flex: none; color: #333; font-size: 14px; padding-top: 6px; }
.form-input { flex: 1; }
.form-actions { padding-top: 18px; display: flex; gap: 10px; }
.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }
</style>