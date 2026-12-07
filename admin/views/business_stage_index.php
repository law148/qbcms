<?php
/**
 * 办理环节列表视图
 *
 * 接收变量：
 * @var string $bizType     当前业务类型键
 * @var string $bizName     当前业务类型名称
 * @var array  $types       业务类型 biz_key => name
 * @var array  $typeEnabled biz_key => 启用环节数
 * @var array|null $typeRow 当前业务类型记录（enabled 等）
 * @var array  $rows       当前类型的环节（含停用，按 seq）
 * @var array  $usedMap    环节 ID => 被业务使用条数
 * @var int    $usedTotal  当前类型被使用的环节记录总数
 * @var int    $bizCount   当前类型的业务条数
 * @var array  $copySources 可复制的源类型 biz_key => name
 * @var array  $admin
 */
$saved    = (int)input('saved', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$copied   = input('copied', null, 'get');
$skipped  = (int)input('skipped', 0, 'get');
$errorMsg = (string)input('error', '', 'get');

$total  = count($rows);
$enabled = 0;
foreach ($rows as $r) {
    if ((int)$r['status'] === 1) {
        $enabled++;
    }
}
$typeOn = $typeRow && !empty($typeRow['enabled']);
?>

<?php if ($saved): ?>
<div class="alert alert-success"><strong>已保存。</strong> 环节配置已更新，从现在起新受理的业务按新配置生成办理进度。</div>
<?php endif; ?>
<?php if ($deleted): ?>
<div class="alert alert-success"><strong>已删除。</strong> 后续序号已自动前移。</div>
<?php endif; ?>
<?php if ($copied !== null && $copied !== ''): ?>
<div class="alert alert-success"><strong>已复制 <?php echo (int)$copied; ?> 个环节。</strong>
    <?php if ($skipped > 0): ?>跳过 <?php echo $skipped; ?> 个已存在的环节键。<?php endif; ?>
</div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作未完成：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>办理环节</h2>
        <p class="page-desc">按业务类型维护办理环节：顺序、名称、需要材料、退回与跳过、通知、启停。业务受理时按这里的配置生成该业务的办理进度。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('StageDef', 'form', ['biz_type' => $bizType]); ?>" class="btn-primary">+ 新增环节</a>
        <a href="<?php echo admin_url('BusinessType'); ?>" class="btn-mini" style="margin-left:8px;">业务配置</a>
    </div>
</div>

<?php if (empty($types)): ?>
<div class="panel">
    <div class="panel-body">
        <p style="padding:24px;color:#999;">还没有任何业务类型。请先到「业务配置」创建业务类型，再回来配置办理环节。</p>
    </div>
</div>
<?php else: ?>
<div class="panel" style="padding:12px 16px;background:#fafbfd;">
    <form method="get" action="<?php echo admin_url('StageDef'); ?>" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <input type="hidden" name="c" value="StageDef">
        <input type="hidden" name="a" value="index">
        <label style="font-size:13px;color:#475569;">业务类型</label>
        <select name="biz_type" onchange="this.form.submit()" style="padding:6px 10px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;min-width:260px;">
            <?php foreach ($types as $k => $v): ?>
            <?php $cnt = isset($typeEnabled[$k]) ? (int)$typeEnabled[$k] : 0; ?>
            <option value="<?php echo e($k); ?>"<?php echo $k === $bizType ? ' selected' : ''; ?>>
                <?php echo e($v); ?>（<?php echo e($k); ?>）<?php echo $cnt > 0 ? '· ' . $cnt . ' 个环节' : '· 未配置'; ?>
            </option>
            <?php endforeach; ?>
        </select>
        <?php if (!$typeOn): ?>
        <span class="badge badge-muted">该业务类型已停用，前台无入口</span>
        <?php endif; ?>
        <span style="font-size:12px;color:#94a3b8;">共 <?php echo $total; ?> 个环节，其中启用 <?php echo $enabled; ?> 个</span>
    </form>
</div>

<div class="panel" style="padding:12px 16px;background:#fffbeb;border-color:#fde68a;">
    <div style="font-size:13px;color:#92400e;line-height:1.8;">
        <strong>生效范围：</strong>环节配置只在业务<strong>首次受理</strong>时读取并生成该业务的办理进度（快照）。
        已受理的业务仍按受理时的环节继续办理，改名、调序、启停都不影响它们的进度；
        当前该业务类型已有 <strong><?php echo (int)$bizCount; ?></strong> 条业务<?php echo $usedTotal > 0 ? '，累计产生 ' . (int)$usedTotal . ' 条环节进度记录' : ''; ?>。
        已被业务使用过的环节<strong>不能删除、不能改环节键</strong>，如需下线请「停用」。
    </div>
</div>

<div class="panel">
    <div class="panel-header" style="display:flex;justify-content:space-between;align-items:center;">
        <h3><?php echo e($bizName); ?> · 办理环节</h3>
        <?php if (empty($rows) && !empty($copySources)): ?>
        <form method="post" action="<?php echo admin_url('StageDef', 'copy'); ?>" style="display:flex;gap:8px;align-items:center;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="to" value="<?php echo e($bizType); ?>">
            <select name="from" style="padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
                <?php foreach ($copySources as $k => $v): ?>
                <option value="<?php echo e($k); ?>"><?php echo e($v); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-mini">用该类型的环节初始化</button>
        </form>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <?php if (empty($rows)): ?>
        <div style="padding:24px;">
            <p style="color:#b45309;margin-bottom:10px;"><strong>当前业务类型还没有配置任何环节。</strong>
                没有环节时，会员提交业务后不会生成办理进度，后台也看不到环节流转。</p>
            <p style="color:#64748b;font-size:13px;line-height:1.8;">
                两种补齐方式：1）点右上角「+ 新增环节」逐个建；2）<?php echo !empty($copySources) ? '用上方下拉选择已配置的业务类型，一键复制其环节。' : '先到已配置环节的业务类型，在列表顶部复制过来。'; ?>
            </p>
        </div>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:56px;">顺序</th>
                    <th style="width:190px;">环节名称</th>
                    <th style="width:140px;">环节键</th>
                    <th style="width:80px;" title="该环节办理时是否要求上传材料">需材料</th>
                    <th style="width:80px;" title="是否允许退回到上一环节">可退回</th>
                    <th style="width:80px;" title="是否允许跳过本环节">可跳过</th>
                    <th style="width:80px;" title="进入本环节时给会员发站内信">进入通知</th>
                    <th style="width:80px;" title="完成本环节时给会员发站内信">完成通知</th>
                    <th style="width:110px;">使用情况</th>
                    <th style="width:80px;">状态</th>
                    <th style="width:230px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $i => $r): ?>
                <?php
                $rid   = (int)$r['id'];
                $on    = ((int)$r['status'] === 1);
                $usedN = isset($usedMap[$rid]) ? (int)$usedMap[$rid] : 0;
                $first = ($i === 0);
                $last  = ($i === count($rows) - 1);
                ?>
                <tr>
                    <td><strong><?php echo (int)$r['seq']; ?></strong></td>
                    <td><?php echo e($r['name']); ?></td>
                    <td><code style="font-size:12px;color:#4A6CF7;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo e($r['stage_key']); ?></code></td>
                    <td><?php echo (int)$r['need_material'] === 1 ? '<span class="badge badge-success">需要</span>' : '<span class="badge badge-muted">不需要</span>'; ?></td>
                    <td><?php echo (int)$r['allow_rollback'] === 1 ? '<span class="badge badge-success">允许</span>' : '<span class="badge badge-muted">禁止</span>'; ?></td>
                    <td><?php echo (int)$r['allow_skip'] === 1 ? '<span class="badge badge-success">允许</span>' : '<span class="badge badge-muted">禁止</span>'; ?></td>
                    <td><?php echo (int)$r['notify_on_enter'] === 1 ? '<span class="badge badge-success">发</span>' : '<span class="badge badge-muted">不发</span>'; ?></td>
                    <td><?php echo (int)$r['notify_on_finish'] === 1 ? '<span class="badge badge-success">发</span>' : '<span class="badge badge-muted">不发</span>'; ?></td>
                    <td>
                        <?php if ($usedN > 0): ?>
                        <span class="badge badge-warn"><?php echo $usedN; ?> 条业务</span>
                        <?php else: ?>
                        <span style="color:#999;font-size:12px;">未使用</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($on): ?>
                        <span class="badge badge-success">启用</span>
                        <?php else: ?>
                        <span class="badge badge-muted">已停用</span>
                        <?php endif; ?>
                    </td>
                    <td class="td-actions">
                        <a href="<?php echo admin_url('StageDef', 'form', ['id' => $rid]); ?>" class="btn-mini">编辑</a>

                        <form method="post" action="<?php echo admin_url('StageDef', 'move'); ?>" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo $rid; ?>">
                            <input type="hidden" name="dir" value="up">
                            <button type="submit" class="btn-mini"<?php echo $first ? ' disabled style="opacity:.45;cursor:not-allowed;"' : ''; ?> title="上移">↑</button>
                        </form>
                        <form method="post" action="<?php echo admin_url('StageDef', 'move'); ?>" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo $rid; ?>">
                            <input type="hidden" name="dir" value="down">
                            <button type="submit" class="btn-mini"<?php echo $last ? ' disabled style="opacity:.45;cursor:not-allowed;"' : ''; ?> title="下移">↓</button>
                        </form>

                        <form method="post" action="<?php echo admin_url('StageDef', 'toggle'); ?>" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo $rid; ?>">
                            <button type="submit" class="btn-mini"><?php echo $on ? '停用' : '启用'; ?></button>
                        </form>

                        <?php if ($usedN > 0): ?>
                        <span style="color:#bbb;font-size:12px;" title="已有业务使用该环节，为保护历史进度不提供删除">不可删</span>
                        <?php else: ?>
                        <form method="post" action="<?php echo admin_url('StageDef', 'delete'); ?>" style="display:inline;"
                              onsubmit="return confirm('确定删除环节「<?php echo e($r['name']); ?>」吗？删除后后续序号自动前移。');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo $rid; ?>">
                            <button type="submit" class="btn-mini btn-danger-mini">删除</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($rows) && !empty($copySources)): ?>
<div class="panel">
    <div class="panel-header"><h3>从其它业务类型复制环节</h3></div>
    <div style="padding:14px 16px;">
        <form method="post" action="<?php echo admin_url('StageDef', 'copy'); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="to" value="<?php echo e($bizType); ?>">
            <span style="font-size:13px;color:#475569;">把</span>
            <select name="from" style="padding:6px 10px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
                <?php foreach ($copySources as $k => $v): ?>
                <option value="<?php echo e($k); ?>"><?php echo e($v); ?>（<?php echo e($k); ?>）</option>
                <?php endforeach; ?>
            </select>
            <span style="font-size:13px;color:#475569;">的启用环节追加到「<?php echo e($bizName); ?>」，已存在的环节键自动跳过。</span>
            <button type="submit" class="btn-mini">复制</button>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; max-width: 760px; line-height: 1.7; }
.page-header-right { display: flex; align-items: center; }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; text-decoration: none; background: #4A6CF7; color: #fff; }
.btn-primary:hover { background: #3b5de7; }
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
.badge-warn { background: #fff7e6; color: #d46b08; }
</style>