<?php
/**
 * 表单字段编辑
 *
 * @var string $bizType 业务标识（新建时可为空）
 * @var array|null $def 现有定义
 * @var array $fields   规范化后的字段
 * @var array $types    可选业务类型（biz_key,name）
 * @var array $typesArr 字段类型白名单（type => 名称）
 * @var array $admin    管理员信息
 */
$errorMsg = (string)input('error', '', 'get');
$isEdit   = is_array($def);
$name     = $isEdit ? (string)$def['name'] : '';
$rows     = !empty($fields) ? $fields : [
    ['name' => 'title', 'label' => '标题', 'type' => 'text', 'required' => true, 'options' => [], 'placeholder' => ''],
];
?>

<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>保存失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑表单：' . e($name) : '新建表单'; ?></h2>
        <p class="page-desc">字段名用于业务快照的键，提交后不建议再改；删除字段只影响新提交。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('BusinessForm'); ?>" class="btn btn-secondary">返回列表</a>
        <?php if ($bizType !== ''): ?>
        <a href="<?php echo admin_url('BusinessForm', 'preview', ['biz_type' => $bizType]); ?>" class="btn" target="_blank" rel="noopener" style="margin-left:8px;">预览</a>
        <?php endif; ?>
    </div>
</div>

<form method="post" action="<?php echo admin_url('BusinessForm', 'save'); ?>">
    <?php echo csrf_field(); ?>
    <div class="card" style="padding:20px;margin-bottom:16px;">
        <div class="form-group">
            <label>业务类型 <span style="color:#e74c3c;">*</span></label>
            <?php if ($isEdit): ?>
            <input type="text" value="<?php echo e($bizType); ?>" disabled>
            <input type="hidden" name="biz_type" value="<?php echo e($bizType); ?>">
            <p class="hint">表单与业务类型一一对应，标识不可在此修改。</p>
            <?php else: ?>
            <select name="biz_type" required>
                <option value="">请选择业务类型</option>
                <?php foreach ($types as $t): ?>
                <option value="<?php echo e($t['biz_key']); ?>" <?php echo $bizType === $t['biz_key'] ? 'selected' : ''; ?>>
                    <?php echo e($t['name']); ?>（<?php echo e($t['biz_key']); ?>）
                </option>
                <?php endforeach; ?>
            </select>
            <p class="hint">先有业务类型才有表单；未建表单的业务类型会在列表页列在下方。</p>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label>表单名称 <span style="color:#e74c3c;">*</span></label>
            <input type="text" name="name" value="<?php echo e($name); ?>" required>
        </div>
    </div>

    <div class="card" style="padding:20px;">
        <h3 style="font-size:15px;margin:0 0 12px;">字段定义</h3>
        <table class="field-table" id="fieldTable">
            <thead>
                <tr>
                    <th style="width:140px;">字段名</th>
                    <th style="width:140px;">显示名</th>
                    <th style="width:120px;">类型</th>
                    <th style="width:70px;">必填</th>
                    <th style="width:180px;">选项（逗号分隔）</th>
                    <th>占位提示</th>
                    <th style="width:60px;">操作</th>
                </tr>
            </thead>
            <tbody id="fieldBody">
                <?php foreach ($rows as $f): ?>
                <tr>
                    <td><input type="text" name="f_name[]" value="<?php echo e($f['name']); ?>" placeholder="如 realname"></td>
                    <td><input type="text" name="f_label[]" value="<?php echo e($f['label']); ?>" placeholder="如 姓名"></td>
                    <td>
                        <select name="f_type[]">
                            <?php foreach ($typesArr as $tk => $tl): ?>
                            <option value="<?php echo e($tk); ?>" <?php echo $f['type'] === $tk ? 'selected' : ''; ?>><?php echo e($tl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td>
                        <select name="f_required[]">
                            <option value="0" <?php echo empty($f['required']) ? 'selected' : ''; ?>>否</option>
                            <option value="1" <?php echo !empty($f['required']) ? 'selected' : ''; ?>>是</option>
                        </select>
                    </td>
                    <td><input type="text" name="f_options[]" value="<?php echo e(is_array($f['options']) ? implode(',', $f['options']) : ''); ?>" placeholder="仅下拉/单选/多选"></td>
                    <td><input type="text" name="f_placeholder[]" value="<?php echo e(isset($f['placeholder']) ? $f['placeholder'] : ''); ?>"></td>
                    <td><button type="button" class="btn-mini btn-danger-mini" onclick="removeRow(this);">删除</button></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p style="margin-top:10px;">
            <button type="button" class="btn btn-secondary" onclick="addRow();">+ 添加字段</button>
            <button type="submit" class="btn btn-primary" style="margin-left:8px;">保存表单</button>
        </p>
        <p class="hint" style="color:#999;font-size:12px;">
            字段名规则：字母或下划线开头，可含数字；保留名（_token、biz_type、id、form_id 等）不可用。
            保存时会按内核规范重新校验并去重。
        </p>
    </div>
</form>

<template id="rowTpl">
    <tr>
        <td><input type="text" name="f_name[]" placeholder="如 realname"></td>
        <td><input type="text" name="f_label[]" placeholder="如 姓名"></td>
        <td>
            <select name="f_type[]">
                <?php foreach ($typesArr as $tk => $tl): ?>
                <option value="<?php echo e($tk); ?>"><?php echo e($tl); ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td>
            <select name="f_required[]"><option value="0">否</option><option value="1">是</option></select>
        </td>
        <td><input type="text" name="f_options[]" placeholder="仅下拉/单选/多选"></td>
        <td><input type="text" name="f_placeholder[]"></td>
        <td><button type="button" class="btn-mini btn-danger-mini" onclick="removeRow(this);">删除</button></td>
    </tr>
</template>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.field-table { width: 100%; border-collapse: collapse; }
.field-table th { background: #fafafa; padding: 8px 10px; text-align: left; font-size: 12px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; }
.field-table td { padding: 6px 8px; border-bottom: 1px solid #f2f2f2; }
.field-table input, .field-table select { width: 100%; padding: 6px 8px; border: 1px solid #ddd; border-radius: 4px; font-size: 13px; box-sizing: border-box; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid #ddd; color: #555; background: #fff; cursor: pointer; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #e74c3c; border-color: #f5c6c2; }
.btn-danger-mini:hover { background: #fdecea; color: #c0392b; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }
</style>

<script>
function addRow() {
    var tpl = document.getElementById('rowTpl');
    var node = tpl.content.cloneNode(true);
    document.getElementById('fieldBody').appendChild(node);
}
function removeRow(btn) {
    var tr = btn.closest('tr');
    var body = document.getElementById('fieldBody');
    if (body.querySelectorAll('tr').length <= 1) {
        alert('至少保留一行字段');
        return;
    }
    tr.parentNode.removeChild(tr);
}
</script>