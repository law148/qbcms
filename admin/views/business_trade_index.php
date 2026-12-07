<?php
/**
 * 交易记录列表（P3 最小交易骨架）
 *
 * @var array  $rows       交易记录（含 business 标题与会员 ID）
 * @var array  $memberMap  会员 ID => 账号（昵称）
 * @var array  $totals     汇总：pending/paid/refunded（分）、count/pending_count
 * @var array  $bizMap     业务类型定义
 * @var string $payStatus  当前收款状态筛选
 * @var string $bizType    当前业务类型筛选
 * @var array  $payLabels  收款状态文案
 * @var array  $admin      管理员信息
 */
$paid     = (int)input('paid', 0, 'get');
$refunded = (int)input('refunded', 0, 'get');
$already  = (int)input('already', 0, 'get');
$errorMsg = (string)input('error', '', 'get');

$money = function ($fen) {
    return '¥' . number_format(((int)$fen) / 100, 2, '.', '');
};
$pageUrl = function ($status) use ($bizType) {
    $q = ['view' => 'all'];
    if ($status !== '' && $status !== null) {
        $q['pay_status'] = $status;
    }
    if ($bizType !== '') {
        $q['biz_type'] = $bizType;
    }
    return admin_url('BusinessTrade', 'index', $q);
};
?>

<?php if ($paid): ?>
<div class="alert alert-success">
    <strong>✓ 已确认收款。</strong><?php echo $already ? '该交易此前已确认，本次未重复记账。' : '会员在「我的业务」中看到的收款状态会同步更新。'; ?>
</div>
<?php endif; ?>
<?php if ($refunded): ?>
<div class="alert alert-success">
    <strong>✓ 已登记退款。</strong><?php echo $already ? '该交易此前已登记退款，本次未重复登记。' : '退款说明已保存，便于后续对账。'; ?>
</div>
<?php endif; ?>
<?php if ((int)input('pay_changed', 0, 'get')): ?>
<div class="alert alert-success">
    <strong>✓ 收款状态已更新。</strong>作废后该笔不再计入待收款；恢复后重新进入待收款，金额保持不变。
</div>
<?php endif; ?>
<?php if ((int)input('amount_updated', 0, 'get')): ?>
<div class="alert alert-success">
    <strong>✓ 应收金额已更新。</strong><?php echo (int)input('unchanged', 0, 'get') ? '金额未变化，未重复写入。' : '会员在「我的业务」中看到的应收金额会同步更新。'; ?>
</div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>交易记录</h2>
        <p class="page-desc">
            交易型业务受理后在此登记收款。线下收款完成请点「确认收款」；需要退费请点「登记退款」并填写说明。
            本页只记账，不接第三方支付、不影响业务办结状态。
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Business'); ?>" class="btn-mini">业务工作台</a>
        <a href="<?php echo admin_url('BusinessType'); ?>" class="btn-mini">业务配置</a>
    </div>
</div>

<div class="card" style="margin-bottom:16px;padding:12px 16px;display:flex;gap:24px;flex-wrap:wrap;">
    <div><span style="color:#64748b;font-size:13px;">待收款</span>
        <div style="font-size:18px;font-weight:600;color:#b45309;"><?php echo $money($totals['pending']); ?>
            <span style="font-size:12px;color:#94a3b8;font-weight:400;">（<?php echo (int)$totals['pending_count']; ?> 笔）</span></div></div>
    <div><span style="color:#64748b;font-size:13px;">已收款</span>
        <div style="font-size:18px;font-weight:600;color:#15803d;"><?php echo $money($totals['paid']); ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">已退款</span>
        <div style="font-size:18px;font-weight:600;color:#64748b;"><?php echo $money($totals['refunded']); ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">交易笔数</span>
        <div style="font-size:18px;font-weight:600;color:#334155;"><?php echo (int)$totals['count']; ?></div></div>
</div>

<div class="card" style="margin-bottom:16px;padding:12px 16px;">
    <form method="get" action="<?php echo admin_url('BusinessTrade', 'index'); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <input type="hidden" name="c" value="BusinessTrade">
        <input type="hidden" name="a" value="index">
        <label style="font-size:13px;color:#666;">业务类型</label>
        <select name="biz_type" class="form-select-inline" onchange="this.form.submit()">
            <option value="">全部</option>
            <?php foreach ($bizMap as $key => $def): ?>
                <option value="<?php echo e($key); ?>" <?php echo $bizType === $key ? 'selected' : ''; ?>>
                    <?php echo e($def['name'] !== '' ? $def['name'] : $key); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if ($payStatus !== ''): ?>
        <input type="hidden" name="pay_status" value="<?php echo e($payStatus); ?>">
        <?php endif; ?>
        <span style="font-size:13px;color:#999;">共 <?php echo count($rows); ?> 条（最多显示最近 300 条）</span>
    </form>
    <div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;">
        <a href="<?php echo $pageUrl(''); ?>" class="filter-btn <?php echo $payStatus === '' ? 'active' : ''; ?>">全部</a>
        <?php foreach ($payLabels as $k => $label): ?>
        <a href="<?php echo $pageUrl((string)$k); ?>" class="filter-btn <?php echo $payStatus === (string)$k ? 'active' : ''; ?>">
            <?php echo e($label); ?>
        </a>
        <?php endforeach; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-body">
        <?php if (empty($rows)): ?>
        <p style="padding:24px;color:#999;">暂无交易记录。交易型业务（业务类型勾选「交易型业务」）受理后会在这里出现一笔「待收款」交易。</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:150px;">受理编号</th>
                    <th style="width:110px;">业务类型</th>
                    <th>业务标题 / 会员</th>
                    <th style="width:100px;">应收金额</th>
                    <th style="width:90px;">收款状态</th>
                    <th style="width:150px;">登记时间</th>
                    <th style="width:280px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                <?php
                $bid     = (int)$r['business_id'];
                $status  = (int)$r['pay_status'];
                $mid     = (int)(isset($r['biz_member']) ? $r['biz_member'] : 0);
                $bizKey  = (string)$r['biz_type'];
                $bizName = isset($bizMap[$bizKey]) && $bizMap[$bizKey]['name'] !== '' ? $bizMap[$bizKey]['name'] : $bizKey;
                $receipt = \model\BusinessModel::receiptNo(['id' => $bid, 'create_time' => (int)(isset($r['biz_time']) ? $r['biz_time'] : $r['create_time'])]);
                $qty     = (int)$r['quantity'];
                ?>
                <tr>
                    <td><code style="font-size:12px;color:#2b4eff;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo e($receipt); ?></code></td>
                    <td><?php echo e($bizName); ?></td>
                    <td>
                        <div style="font-weight:600;color:#334155;"><?php echo e((string)(isset($r['biz_title']) ? $r['biz_title'] : '')); ?></div>
                        <div style="color:#94a3b8;font-size:12px;">
                            <?php echo $mid > 0 ? e(isset($memberMap[$mid]) ? $memberMap[$mid] : '会员#' . $mid) : '游客'; ?>
                            <?php if ($bid > 0): ?>
                            · <a href="<?php echo admin_url('Business', 'index', ['view' => 'all']); ?>" style="color:#4A6CF7;">到工作台查看</a>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <?php if ((int)$r['amount'] > 0): ?>
                            <?php echo $money((int)$r['amount']); ?>
                            <?php if ($qty > 1): ?><span style="color:#94a3b8;font-size:12px;">×<?php echo $qty; ?></span><?php endif; ?>
                        <?php else: ?>
                            <span style="color:#b45309;font-weight:600;" title="系统无法可靠估算，请在此录入应收金额">待核定</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($status === \qbcms\Core\Db\BusinessSchema::PAY_PENDING): ?>
                        <span class="badge badge-warn">待收款</span>
                        <?php elseif ($status === \qbcms\Core\Db\BusinessSchema::PAY_PAID): ?>
                        <span class="badge badge-success">已收款</span>
                        <?php elseif ($status === \qbcms\Core\Db\BusinessSchema::PAY_VOID): ?>
                        <span class="badge badge-muted" style="background:#f1f5f9;color:#64748b;">已作废</span>
                        <?php else: ?>
                        <span class="badge badge-muted">已退款</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:12px;color:#64748b;">
                        <?php
                        $ts = $status === \qbcms\Core\Db\BusinessSchema::PAY_REFUNDED ? (int)$r['refund_time']
                            : ($status === \qbcms\Core\Db\BusinessSchema::PAY_PAID ? (int)$r['paid_time'] : (int)$r['create_time']);
                        echo $ts > 0 ? e(date('Y-m-d H:i', $ts)) : '--';
                        if (trim((string)$r['note']) !== '') {
                            echo '<div style="margin-top:2px;">' . e(mb_substr((string)$r['note'], 0, 40)) . '</div>';
                        }
                        ?>
                    </td>
                    <td class="td-actions">
                        <?php if ($status === \qbcms\Core\Db\BusinessSchema::PAY_PENDING): ?>
                        <form method="post" action="<?php echo admin_url('BusinessTrade', 'amount'); ?>" style="display:inline-block;margin-bottom:4px;">
                            <input type="hidden" name="_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <input type="text" name="amount" value="<?php echo (int)$r['amount'] > 0 ? e(number_format((int)$r['amount'] / 100, 2, '.', '')) : ''; ?>"
                                   placeholder="<?php echo (int)$r['amount'] > 0 ? '金额（元）' : '填入应收金额'; ?>"
                                   title="应收金额（元），按实际应收费用核定后可修改" style="width:92px;padding:3px 6px;border:1px solid #dcdfe6;border-radius:4px;">
                            <button type="submit" class="btn-mini" onclick="return confirm('按输入的金额更新应收金额？');">改金额</button>
                        </form>
                        <form method="post" action="<?php echo admin_url('BusinessTrade', 'confirm'); ?>" style="display:inline-block;">
                            <input type="hidden" name="_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <input type="text" name="note" placeholder="收款备注（可选）" style="width:120px;padding:3px 6px;border:1px solid #dcdfe6;border-radius:4px;">
                            <button type="submit" class="btn-mini" onclick="return confirm('确认已收到该笔款项？');">确认收款</button>
                        </form>
                        <form method="post" action="<?php echo admin_url('BusinessTrade', 'voidAmount'); ?>" style="display:inline-block;">
                            <input type="hidden" name="_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini" onclick="return confirm('作废该笔应收？作废后不再计入待收款；业务若重新受理可再恢复。');">作废</button>
                        </form>
                        <?php elseif ($status === \qbcms\Core\Db\BusinessSchema::PAY_PAID): ?>
                        <form method="post" action="<?php echo admin_url('BusinessTrade', 'refund'); ?>" style="display:inline-block;">
                            <input type="hidden" name="_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <input type="text" name="note" placeholder="退款说明（必填）" style="width:120px;padding:3px 6px;border:1px solid #dcdfe6;border-radius:4px;">
                            <button type="submit" class="btn-mini btn-danger-mini" onclick="return confirm('登记退款？请确认退款已实际完成。');">登记退款</button>
                        </form>
                        <?php elseif ($status === \qbcms\Core\Db\BusinessSchema::PAY_VOID): ?>
                        <form method="post" action="<?php echo admin_url('BusinessTrade', 'restoreAmount'); ?>" style="display:inline-block;">
                            <input type="hidden" name="_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini" onclick="return confirm('恢复为待收款？请确认该业务仍需收取该笔费用。');">恢复待收款</button>
                        </form>
                        <?php else: ?>
                        <span style="color:#bbb;font-size:12px;">已完结</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>