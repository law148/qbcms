<?php
/**
 * 办理环节表单视图
 *
 * 接收变量：
 * @var int        $id         0 = 新增，>0 = 编辑
 * @var array|null $row        编辑时的环节记录
 * @var string     $bizType    当前业务类型
 * @var array      $types      业务类型 biz_key => name
 * @var int        $used       该环节被业务使用条数（>0 时业务类型与环节键锁定）
 * @var int        $suggestSeq 建议顺序
 * @var array      $admin
 */
$errorMsg = (string)input('error', '', 'get');
$isEdit   = $id > 0;
$locked   = $isEdit && $used > 0;

$val = function ($field, $default) use ($row) {
    if ($row === null || !array_key_exists($field, $row)) {
        return $default;
    }
    return $row[$field];
};
?>

<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>保存未完成：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑环节' : '新增环节'; ?></h2>
        <p class="page-desc">
            <?php echo $isEdit
                ? '修改只影响之后受理的业务；已受理业务按受理时的环节快照继续办理。'
                : '新增的环节只对之后受理的业务生效，已有业务的进度不变。'; ?>
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('StageDef', 'index', ['biz_type' => $bizType]); ?>" class="btn-mini">← 返回环节列表</a>
    </div>
</div>

<?php if ($locked): ?>
<div class="panel" style="padding:12px 16px;background:#fffbeb;border-color:#fde68a;">
    <div style="font-size:13px;color:#92400e;line-height:1.8;">
        <strong>历史保护：</strong>该环节已被 <strong><?php echo (int)$used; ?></strong> 条业务使用，
        业务类型与环节键已锁定（改键会让历史进度对不上）。可以改名称、顺序、开关与启停，也可以停用，但不能删除。
    </div>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-body" style="padding:20px 24px;">
        <form method="post" action="<?php echo admin_url('StageDef', 'save'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

            <div class="form-row">
                <label class="form-label">业务类型 <span class="req">*</span></label>
                <div class="form-field">
                    <?php if ($isEdit && $locked): ?>
                    <input type="text" value="<?php echo e(isset($types[$bizType]) ? $types[$bizType] : $bizType); ?>" disabled>
                    <input type="hidden" name="biz_type" value="<?php echo e($bizType); ?>">
                    <p class="form-tip">已被业务使用，业务类型不可修改。</p>
                    <?php else: ?>
                    <select name="biz_type" style="min-width:280px;">
                        <?php foreach ($types as $k => $v): ?>
                        <option value="<?php echo e($k); ?>"<?php echo $k === $bizType ? ' selected' : ''; ?>><?php echo e($v); ?>（<?php echo e($k); ?>）</option>
                        <?php endforeach; ?>
                    </select>
                    <p class="form-tip">环节按业务类型各配一套；同一业务类型内的环节键不可重复。</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-row">
                <label class="form-label">环节名称 <span class="req">*</span></label>
                <div class="form-field">
                    <input type="text" name="name" value="<?php echo e((string)$val('name', '')); ?>" maxlength="32" style="width:360px;">
                    <p class="form-tip">会员在「我的业务 → 办理进度」看到的阶段名称，最长 32 字。</p>
                </div>
            </div>

            <div class="form-row">
                <label class="form-label">环节键 <span class="req">*</span></label>
                <div class="form-field">
                    <?php if ($locked): ?>
                    <input type="text" value="<?php echo e((string)$val('stage_key', '')); ?>" disabled>
                    <input type="hidden" name="stage_key" value="<?php echo e((string)$val('stage_key', '')); ?>">
                    <p class="form-tip">已被业务使用，环节键不可修改。</p>
                    <?php else: ?>
                    <input type="text" name="stage_key" value="<?php echo e((string)$val('stage_key', '')); ?>" maxlength="32" style="width:280px;" placeholder="如：survey">
                    <p class="form-tip">小写字母开头，只能包含小写字母、数字、下划线，最长 32 位；创建后尽量不要再改（历史进度按它关联）。</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-row">
                <label class="form-label">办理顺序 <span class="req">*</span></label>
                <div class="form-field">
                    <input type="number" name="seq" value="<?php echo (int)$val('seq', $suggestSeq); ?>" min="1" max="99" style="width:100px;">
                    <p class="form-tip">1–99，同一业务类型内不可与其他环节重复；列表页也可用 ↑ ↓ 调序。</p>
                </div>
            </div>

            <div class="form-row">
                <label class="form-label">办理要求</label>
                <div class="form-field">
                    <label class="chk"><input type="checkbox" name="need_material" value="1"<?php echo (int)$val('need_material', 0) === 1 ? ' checked' : ''; ?>> 需要上传材料才能完成本环节</label>
                    <label class="chk"><input type="checkbox" name="allow_rollback" value="1"<?php echo (int)$val('allow_rollback', 0) === 1 ? ' checked' : ''; ?>> 允许退回到上一环节（补充材料）</label>
                    <label class="chk"><input type="checkbox" name="allow_skip" value="1"<?php echo (int)$val('allow_skip', 0) === 1 ? ' checked' : ''; ?>> 允许跳过本环节</label>
                    <p class="form-tip">「需要上传材料」勾选后，工作人员必须上传回执/材料才能把本环节置为已完成。</p>
                </div>
            </div>

            <div class="form-row">
                <label class="form-label">通知会员</label>
                <div class="form-field">
                    <label class="chk"><input type="checkbox" name="notify_on_enter" value="1"<?php echo (int)$val('notify_on_enter', 1) === 1 ? ' checked' : ''; ?>> 进入本环节时发站内信</label>
                    <label class="chk"><input type="checkbox" name="notify_on_finish" value="1"<?php echo (int)$val('notify_on_finish', 0) === 1 ? ' checked' : ''; ?>> 完成本环节时发站内信</label>
                    <p class="form-tip">不勾选则会员端只在「办理进度」里看到状态，不发送站内信。</p>
                </div>
            </div>

            <div class="form-row">
                <label class="form-label">状态</label>
                <div class="form-field">
                    <select name="status" style="width:160px;">
                        <option value="1"<?php echo (int)$val('status', 1) === 1 ? ' selected' : ''; ?>>启用</option>
                        <option value="0"<?php echo (int)$val('status', 1) === 0 ? ' selected' : ''; ?>>停用</option>
                    </select>
                    <p class="form-tip">停用的环节不参与新业务的进度生成；每种业务类型至少要保留一个启用环节。</p>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn-primary"><?php echo $isEdit ? '保存修改' : '创建环节'; ?></button>
                <a href="<?php echo admin_url('StageDef', 'index', ['biz_type' => $bizType]); ?>" class="btn-mini">取消</a>
            </div>
        </form>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; max-width: 720px; line-height: 1.7; }
.page-header-right { display: flex; align-items: center; }

.btn-primary { display: inline-block; padding: 8px 18px; font-size: 14px; border: none; border-radius: 4px; text-decoration: none; background: #4A6CF7; color: #fff; cursor: pointer; }
.btn-primary:hover { background: #3b5de7; }
.btn-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid #ddd; color: #555; background: #fff; text-decoration: none; cursor: pointer; margin-left: 6px; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-body { padding: 0; }

.form-row { display: flex; gap: 16px; padding: 14px 0; border-bottom: 1px solid #f5f5f5; }
.form-row:last-of-type { border-bottom: none; }
.form-label { width: 120px; flex: 0 0 120px; font-size: 14px; color: #333; padding-top: 7px; }
.form-label .req { color: #e74c3c; }
.form-field { flex: 1; }
.form-field input[type=text], .form-field input[type=number], .form-field select { padding: 7px 10px; border: 1px solid #dcdfe6; border-radius: 4px; font-size: 14px; color: #333; }
.form-field input[type=text]:disabled { background: #f5f5f5; color: #999; }
.form-tip { font-size: 12px; color: #94a3b8; margin-top: 6px; line-height: 1.6; }
.chk { display: block; font-size: 14px; color: #333; margin-bottom: 8px; cursor: pointer; }
.chk input { margin-right: 6px; }
.form-actions { padding: 18px 0 4px 136px; }
</style>