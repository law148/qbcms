<?php
/**
 * 站内消息管理列表
 *
 * @var array  $rows       当前页消息（含 username/display_name/role_id）
 * @var int    $total      总条数
 * @var int    $pages      总页数
 * @var int    $page       当前页
 * @var array  $f          当前筛选条件
 * @var array  $stats      汇总：total/unread/business/system/broadcast
 * @var array  $memberMap  会员 ID => 显示名
 * @var array  $roleMap    角色 ID => 名称
 * @var array  $typeMap    类型 => 名称
 */
$sent    = (int)input('sent', 0, 'get');
$batch   = trim((string)input('batch', '', 'get'));
$deleted = (int)input('deleted', 0, 'get');
$marked  = (int)input('marked', 0, 'get');
$markedRead = (string)input('read', '1', 'get');
$errorMsg = (string)input('error', '', 'get');
$token = (string)($_SESSION['csrf_token'] ?? '');
$typeMap = isset($typeMap) ? $typeMap : ['business' => '业务通知', 'system' => '系统通知', 'broadcast' => '广播'];

$pageQs = function ($target) use ($f) {
    $p = ['c' => 'Message', 'a' => 'index'];
    foreach (['q', 'type', 'is_read', 'member_id', 'from', 'to', 'batch_id'] as $k) {
        if (isset($f[$k]) && (string)$f[$k] !== '' && (string)$f[$k] !== '0') {
            $p[$k] = $f[$k];
        }
    }
    $p['page'] = (int)$target;
    return './index.php?' . http_build_query($p);
};
$memberLabel = function ($id, $username, $display) {
    $id = (int)$id;
    if ($id <= 0) {
        return '—';
    }
    $name = trim((string)$display) !== '' ? (string)$display : (string)$username;
    return $name !== '' ? $name . '（#' . $id . '）' : '#' . $id;
};
?>

<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>
<?php if ($sent > 0): ?>
<div class="alert alert-success">
    <strong>已发送 <?php echo $sent; ?> 条消息。</strong>
    <?php if ($batch !== ''): ?>批次 <code><?php echo e($batch); ?></code>，可在下方按批次查看或整批删除。<?php endif; ?>
</div>
<?php endif; ?>
<?php if ($deleted > 0): ?>
<div class="alert alert-success"><strong>已删除 <?php echo $deleted; ?> 条消息。</strong></div>
<?php endif; ?>
<?php if ($marked > 0): ?>
<div class="alert alert-success"><strong>已标记 <?php echo $marked; ?> 条为<?php echo $markedRead === '0' ? '未读' : '已读'; ?>。</strong></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>消息管理</h2>
        <p class="page-desc">
            站内信与业务通知在这里统一查看。业务通知同时受「网站设置 → 邮件通知 → 业务通知」开关控制邮箱发送，站内消息始终写入。
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Message', 'broadcast'); ?>" class="btn-primary">+ 发送消息</a>
    </div>
</div>

<div class="card" style="margin-bottom:16px;padding:12px 16px;display:flex;gap:28px;flex-wrap:wrap;">
    <div><span style="color:#64748b;font-size:13px;">全部消息</span>
        <div style="font-size:18px;font-weight:600;color:#334155;"><?php echo (int)$stats['total']; ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">未读</span>
        <div style="font-size:18px;font-weight:600;color:#b45309;"><?php echo (int)$stats['unread']; ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">业务通知</span>
        <div style="font-size:18px;font-weight:600;color:#1a73e8;"><?php echo (int)$stats['business']; ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">系统通知</span>
        <div style="font-size:18px;font-weight:600;color:#0f766e;"><?php echo (int)$stats['system']; ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">广播</span>
        <div style="font-size:18px;font-weight:600;color:#7c3aed;"><?php echo (int)$stats['broadcast']; ?></div></div>
</div>

<div class="card" style="margin-bottom:16px;padding:12px 16px;">
    <form method="get" action="./index.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <input type="hidden" name="c" value="Message">
        <input type="hidden" name="a" value="index">
        <input type="text" name="q" value="<?php echo e($f['q']); ?>" placeholder="标题 / 内容 / 会员账号"
               style="width:240px;padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
        <select name="type" style="padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
            <option value="">全部类型</option>
            <?php foreach ($typeMap as $k => $label): ?>
            <option value="<?php echo e($k); ?>" <?php echo $f['type'] === $k ? 'selected' : ''; ?>><?php echo e($label); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="is_read" style="padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
            <option value="">全部状态</option>
            <option value="0" <?php echo $f['is_read'] === '0' ? 'selected' : ''; ?>>未读</option>
            <option value="1" <?php echo $f['is_read'] === '1' ? 'selected' : ''; ?>>已读</option>
        </select>
        <input type="date" name="from" value="<?php echo e($f['from']); ?>" style="padding:4px 6px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
        <span style="color:#94a3b8;">至</span>
        <input type="date" name="to" value="<?php echo e($f['to']); ?>" style="padding:4px 6px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
        <input type="number" name="member_id" value="<?php echo $f['member_id'] > 0 ? (int)$f['member_id'] : ''; ?>" placeholder="会员 ID"
               style="width:90px;padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
        <?php if ($f['batch_id'] !== ''): ?>
        <input type="hidden" name="batch_id" value="<?php echo e($f['batch_id']); ?>">
        <?php endif; ?>
        <button type="submit" class="btn-primary">筛选</button>
        <a href="<?php echo admin_url('Message'); ?>" class="btn-mini">重置</a>
        <span style="font-size:13px;color:#64748b;margin-left:auto;">共 <strong><?php echo (int)$total; ?></strong> 条 · 第 <?php echo (int)$page; ?>/<?php echo (int)$pages; ?> 页</span>
    </form>
    <?php if ($f['batch_id'] !== ''): ?>
    <div style="margin-top:8px;font-size:13px;color:#7c3aed;">
        正在查看广播批次 <code><?php echo e($f['batch_id']); ?></code>
        <a href="<?php echo admin_url('Message'); ?>" style="margin-left:8px;">查看全部</a>
    </div>
    <?php endif; ?>
</div>

<div class="panel">
    <div class="panel-body">
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;flex-wrap:wrap;">
            <label style="font-size:13px;color:#475569;display:inline-flex;align-items:center;gap:6px;">
                <input type="checkbox" id="msgCheckAll" style="margin:0;"> 全选本页
            </label>
            <button type="button" class="btn-mini" onclick="msgBatch('<?php echo admin_url('Message', 'mark'); ?>', {read: '1'})">标记已读</button>
            <button type="button" class="btn-mini" onclick="msgBatch('<?php echo admin_url('Message', 'mark'); ?>', {read: '0'})">标记未读</button>
            <button type="button" class="btn-mini btn-danger-mini" onclick="msgBatch('<?php echo admin_url('Message', 'delete'); ?>', null, '删除选中的消息？')">删除选中</button>
            <span style="font-size:12px;color:#94a3b8;">删除不可恢复；业务通知删除后不影响业务记录本身</span>
        </div>

        <?php if (empty($rows)): ?>
        <p style="padding:24px;color:#999;">暂无消息。会员提交业务、状态变更时会产生业务通知；也可以用右上角「发送消息」发广播。</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:36px;"></th>
                    <th style="width:150px;">会员</th>
                    <th style="width:90px;">类型</th>
                    <th>标题 / 内容</th>
                    <th style="width:70px;">状态</th>
                    <th style="width:140px;">时间</th>
                    <th style="width:70px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                <tr>
                    <td><input type="checkbox" class="msg-check" value="<?php echo (int)$r['id']; ?>" style="margin:0;"></td>
                    <td style="font-size:12px;">
                        <?php echo e($memberLabel($r['member_id'], isset($r['username']) ? $r['username'] : '', isset($r['display_name']) ? $r['display_name'] : '')); ?>
                        <?php if (!empty($r['role_id']) && isset($roleMap[(int)$r['role_id']])): ?>
                        <div style="color:#94a3b8;"><?php echo e($roleMap[(int)$r['role_id']]); ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php
                        $t = (string)$r['type'];
                        $cls = $t === 'business' ? 'badge-success' : ($t === 'broadcast' ? 'badge-warn' : 'badge-muted');
                        echo '<span class="badge ' . $cls . '">' . e(isset($typeMap[$t]) ? $typeMap[$t] : $t) . '</span>';
                        ?>
                    </td>
                    <td>
                        <div style="font-weight:600;color:#334155;"><?php echo e((string)$r['title']); ?></div>
                        <details style="margin-top:2px;">
                            <summary style="cursor:pointer;color:#1a73e8;font-size:12px;">查看内容</summary>
                            <div style="white-space:pre-wrap;color:#475569;font-size:12px;margin-top:4px;background:#fafbfd;border:1px solid #eef1f5;border-radius:6px;padding:8px 10px;max-height:240px;overflow:auto;"><?php echo e((string)$r['content']); ?></div>
                        </details>
                        <?php if ((string)$r['batch_id'] !== ''): ?>
                        <div style="margin-top:2px;font-size:11px;color:#94a3b8;">
                            批次 <a href="<?php echo admin_url('Message', 'index', ['batch_id' => $r['batch_id']]); ?>" style="color:#7c3aed;"><?php echo e((string)$r['batch_id']); ?></a>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ((int)$r['is_read'] === 0): ?>
                        <span class="badge badge-warn">未读</span>
                        <?php else: ?>
                        <span class="badge badge-muted">已读</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:12px;color:#64748b;"><?php echo (int)$r['create_time'] > 0 ? e(date('Y-m-d H:i', (int)$r['create_time'])) : '--'; ?></td>
                    <td>
                        <form method="post" action="<?php echo admin_url('Message', 'delete'); ?>" style="margin:0;">
                            <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini" onclick="return confirm('删除这条消息？');">删除</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ((int)$pages > 1): ?>
        <div style="padding:12px 0;display:flex;gap:8px;align-items:center;justify-content:center;font-size:13px;">
            <?php if ($page > 1): ?>
            <a class="btn-mini" href="<?php echo e($pageQs(1)); ?>">首页</a>
            <a class="btn-mini" href="<?php echo e($pageQs($page - 1)); ?>">上一页</a>
            <?php endif; ?>
            <span style="color:#64748b;">第 <?php echo (int)$page; ?> / <?php echo (int)$pages; ?> 页</span>
            <?php if ($page < (int)$pages): ?>
            <a class="btn-mini" href="<?php echo e($pageQs($page + 1)); ?>">下一页</a>
            <a class="btn-mini" href="<?php echo e($pageQs((int)$pages)); ?>">末页</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var all = document.getElementById('msgCheckAll');
    if (all) {
        all.addEventListener('change', function () {
            document.querySelectorAll('.msg-check').forEach(function (cb) { cb.checked = all.checked; });
        });
    }
    window.msgBatch = function (action, extra, confirmText) {
        var ids = Array.prototype.map.call(document.querySelectorAll('.msg-check:checked'), function (cb) { return cb.value; });
        if (!ids.length) { alert('请先勾选消息'); return; }
        if (confirmText && !window.confirm(confirmText)) { return; }
        var f = document.createElement('form');
        f.method = 'post';
        f.action = action;
        ids.forEach(function (id) {
            var i = document.createElement('input');
            i.type = 'hidden'; i.name = 'ids[]'; i.value = id;
            f.appendChild(i);
        });
        var t = document.createElement('input');
        t.type = 'hidden'; t.name = '_token'; t.value = <?php echo json_encode($token); ?>;
        f.appendChild(t);
        if (extra) {
            Object.keys(extra).forEach(function (k) {
                var i = document.createElement('input');
                i.type = 'hidden'; i.name = k; i.value = extra[k];
                f.appendChild(i);
            });
        }
        document.body.appendChild(f);
        f.submit();
    };
})();
</script>