<?php
/**
 * 支付订单列表（真实网关）
 *
 * @var array  $rows            订单记录（含业务标题与会员）
 * @var array  $memberMap       会员 ID => 账号（昵称）
 * @var array  $totals          汇总（分）：pending/paid/refunded/count
 * @var array  $bizMap          业务类型定义
 * @var string $status          当前状态筛选
 * @var string $refundStatus    退款状态筛选
 * @var string $q               关键词（订单号/渠道单号/会员/标题）
 * @var int    $page            当前页码
 * @var int    $pages           总页数
 * @var int    $total           总条数
 * @var array  $statusMap       支付状态文案
 * @var array  $refundStatusMap 退款状态文案
 * @var array  $methods         支付方式 => 名称
 * @var array  $bizStatusMap    业务状态文案
 * @var array  $enabledMethods  当前启用的支付方式
 */
$refunded  = (int)input('refunded', 0, 'get');
$already   = (int)input('already', 0, 'get');
$synced    = (int)input('synced', 0, 'get');
$syncState = trim((string)input('state', '', 'get'));
$closed    = (int)input('closed', 0, 'get');
$rejected  = (int)input('rejected', 0, 'get');
$errorMsg  = (string)input('error', '', 'get');
$notice    = (string)input('notice', '', 'get');

$money = function ($fen) {
    return '¥' . number_format(((int)$fen) / 100, 2, '.', '');
};
$pageUrl = function ($s) use ($refundStatus, $q) {
    $p = [];
    if ($s !== '') { $p['status'] = $s; }
    if ($refundStatus !== '') { $p['refund_status'] = $refundStatus; }
    if ($q !== '') { $p['q'] = $q; }
    return admin_url('Payment', 'index', $p);
};
$token = (string)($_SESSION['csrf_token'] ?? '');
$pageNo = max(1, (int)($page ?? 1));
$pageQs = function ($target) use ($status, $refundStatus, $q) {
    $p = ['c' => 'Payment', 'a' => 'index'];
    if ($status !== '') { $p['status'] = $status; }
    if ($refundStatus !== '') { $p['refund_status'] = $refundStatus; }
    if ($q !== '') { $p['q'] = $q; }
    $p['page'] = (int)$target;
    return './index.php?' . http_build_query($p);
};
?>

<?php if ($refunded): ?>
<div class="alert alert-success">
    <strong>退款已完成。</strong><?php echo $already ? '该订单此前已退款，本次未重复处理。' : '渠道退款成功；对应业务已取消，名额已释放。'; ?>
</div>
<?php endif; ?>
<?php if ($synced): ?>
<?php
$__syncLabels = [
    'SUCCESS' => '支付成功（已补记账）',
    'WAIT' => '待支付',
    'CLOSED' => '已关闭（本地订单已同步取消）',
    'REFUNDED' => '已退款',
    'FAILED' => '支付失败',
    'NOT_FOUND' => '渠道无此订单（可能尚未发起或已过期）',
    'UNKNOWN' => '未知状态',
];
$__syncText = isset($__syncLabels[$syncState]) ? $__syncLabels[$syncState] : ($syncState === '' ? '未知' : $syncState);
?>
<div class="alert alert-success">
    <strong>已同步渠道状态：</strong><?php echo e($__syncText); ?>。
</div>
<?php endif; ?>
<?php if ($rejected): ?>
<div class="alert alert-success"><strong>已驳回退款申请。</strong>会员会收到站内信与驳回原因，订单回到「未退款」，可重新申请。</div>
<?php endif; ?>
<?php if ($closed): ?>
<div class="alert alert-success"><strong>订单已关闭。</strong>对应业务已取消，未支付不占用名额。</div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
<div class="alert alert-success"><?php echo e($notice); ?></div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>支付订单</h2>
        <p class="page-desc">
            业务类型开启「先付费才受理」后，会员提交会在下单时生成订单。支付结果以渠道异步回调为准；
            回调丢失时可用「查询」补记账。退款由这里发起，成功后退款状态与业务状态同步更新。
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Business'); ?>" class="btn-mini">业务工作台</a>
        <a href="<?php echo admin_url('Settings', 'index', ['tab' => 'payment']); ?>" class="btn-mini">支付设置</a>
    </div>
</div>

<div class="card" style="margin-bottom:16px;padding:12px 16px;display:flex;gap:24px;flex-wrap:wrap;">
    <div><span style="color:#64748b;font-size:13px;">待支付</span>
        <div style="font-size:18px;font-weight:600;color:#b45309;"><?php echo $money($totals['pending']); ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">已支付</span>
        <div style="font-size:18px;font-weight:600;color:#15803d;"><?php echo $money($totals['paid']); ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">已退款</span>
        <div style="font-size:18px;font-weight:600;color:#64748b;"><?php echo $money($totals['refunded']); ?></div></div>
    <div><span style="color:#64748b;font-size:13px;">待处理退款申请</span>
        <div style="font-size:18px;font-weight:600;<?php echo (int)$totals['refund_pending'] > 0 ? 'color:#b45309;' : 'color:#94a3b8;'; ?>">
            <?php echo (int)$totals['refund_pending']; ?>
        </div></div>
    <div><span style="color:#64748b;font-size:13px;">订单数</span>
        <div style="font-size:18px;font-weight:600;color:#334155;"><?php echo (int)$totals['count']; ?></div></div>
    <?php if (empty($enabledMethods)): ?>
    <div style="margin-left:auto;color:#b45309;font-size:13px;align-self:center;">
        当前未启用任何支付渠道，前台无法在线支付；请先到「支付设置」配置并启用。
    </div>
    <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px;padding:12px 16px;">
    <form method="get" action="./index.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <input type="hidden" name="c" value="Payment">
        <input type="hidden" name="a" value="index">
        <input type="text" name="q" value="<?php echo e($q); ?>" placeholder="订单号 / 渠道单号 / 退款单号 / 会员 / 标题"
               style="width:280px;padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
        <select name="status" style="padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
            <option value="">全部支付状态</option>
            <?php foreach ($statusMap as $k => $label): ?>
            <option value="<?php echo (int)$k; ?>" <?php echo $status === (string)$k ? 'selected' : ''; ?>><?php echo e($label); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="refund_status" style="padding:5px 8px;border:1px solid #dcdfe6;border-radius:4px;font-size:13px;">
            <option value="">全部退款状态</option>
            <?php foreach ($refundStatusMap as $k => $label): ?>
            <option value="<?php echo (int)$k; ?>" <?php echo $refundStatus === (string)$k ? 'selected' : ''; ?>><?php echo e($label); ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn-primary">筛选</button>
        <a href="<?php echo admin_url('Payment'); ?>" class="btn-mini">重置</a>
        <span style="font-size:13px;color:#64748b;margin-left:auto;">
            共 <strong><?php echo (int)$total; ?></strong> 条 · 第 <?php echo $pageNo; ?>/<?php echo (int)$pages; ?> 页
            <?php if ((int)$totals['refund_pending'] > 0): ?>
            · <a href="<?php echo admin_url('Payment', 'index', ['refund_status' => \qbcms\Core\Db\BusinessSchema::REFUND_REQUESTED]); ?>" style="color:#b45309;">
                有 <?php echo (int)$totals['refund_pending']; ?> 条退款申请待处理
              </a>
            <?php endif; ?>
        </span>
    </form>
    <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;">
        <a href="<?php echo $pageUrl(''); ?>" class="filter-btn <?php echo $status === '' && $refundStatus === '' ? 'active' : ''; ?>">全部</a>
        <?php foreach ($statusMap as $k => $label): ?>
        <a href="<?php echo $pageUrl((string)$k); ?>" class="filter-btn <?php echo $status === (string)$k ? 'active' : ''; ?>">
            <?php echo e($label); ?>
        </a>
        <?php endforeach; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-body">
        <?php if (empty($rows)): ?>
        <p style="padding:24px;color:#999;">暂无支付订单。在业务类型里开启「先付费才受理」后，会员提交该业务会先生成待支付订单。</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:200px;">订单号</th>
                    <th>订单内容 / 会员</th>
                    <th style="width:88px;">金额</th>
                    <th style="width:120px;">渠道</th>
                    <th style="width:90px;">支付状态</th>
                    <th style="width:110px;">退款状态</th>
                    <th style="width:140px;">时间</th>
                    <th style="width:280px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                <?php
                $ps      = (int)$r['status'];
                $rs      = (int)($r['refund_status'] ?? 0);
                $bid     = (int)$r['business_id'];
                $mid     = (int)(isset($r['biz_member']) ? $r['biz_member'] : $r['member_id']);
                $bizKey  = (string)$r['biz_type'];
                $bizName = isset($bizMap[$bizKey]) && $bizMap[$bizKey]['name'] !== '' ? $bizMap[$bizKey]['name'] : $bizKey;
                $bizSt   = isset($r['biz_status']) ? (int)$r['biz_status'] : -1;
                $method  = (string)$r['pay_method'];
                ?>
                <tr>
                    <td>
                        <code style="font-size:12px;color:#2b4eff;background:#f0f4ff;padding:2px 6px;border-radius:4px;"><?php echo e((string)$r['order_no']); ?></code>
                        <?php if (trim((string)($r['channel_trade_no'] ?? '')) !== ''): ?>
                        <div style="color:#94a3b8;font-size:11px;margin-top:3px;word-break:break-all;">渠道单号：<?php echo e((string)$r['channel_trade_no']); ?></div>
                        <?php endif; ?>
                        <?php if (trim((string)($r['refund_no'] ?? '')) !== ''): ?>
                        <div style="color:#94a3b8;font-size:11px;word-break:break-all;">退款单号：<?php echo e((string)$r['refund_no']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="font-weight:600;color:#334155;">
                            <?php echo e((string)(isset($r['subject']) && $r['subject'] !== '' ? $r['subject'] : (isset($r['biz_title']) ? $r['biz_title'] : ''))); ?>
                        </div>
                        <div style="color:#94a3b8;font-size:12px;">
                            <?php echo e($bizName); ?>
                            · <?php echo $mid > 0 ? e(isset($memberMap[$mid]) ? $memberMap[$mid] : '会员#' . $mid) : '游客'; ?>
                            <?php if ($bizSt >= 0 && isset($bizStatusMap[$bizSt])): ?>
                            · 业务：<?php echo e($bizStatusMap[$bizSt]); ?>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td><?php echo $money((int)$r['amount']); ?></td>
                    <td style="font-size:12px;">
                        <?php echo e(isset($methods[$method]) ? $methods[$method] : ($method === '' ? '—' : $method)); ?>
                        <?php if (trim((string)($r['channel_status'] ?? '')) !== ''): ?>
                        <div style="color:#94a3b8;font-size:11px;"><?php echo e((string)$r['channel_status']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_PENDING): ?>
                        <span class="badge badge-warn">待支付</span>
                        <?php elseif ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID): ?>
                        <span class="badge badge-success">已支付</span>
                        <?php elseif ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_REFUNDED): ?>
                        <span class="badge badge-muted">已退款</span>
                        <?php else: ?>
                        <span class="badge badge-muted">已取消</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php
                        $rsLabel = isset($refundStatusMap[$rs]) ? $refundStatusMap[$rs] : '—';
                        if ($rs === \qbcms\Core\Db\BusinessSchema::REFUND_REQUESTED) {
                            echo '<span class="badge badge-warn">' . e($rsLabel) . '</span>';
                        } elseif ($rs === \qbcms\Core\Db\BusinessSchema::REFUND_PROCESSING) {
                            echo '<span class="badge badge-warn">' . e($rsLabel) . '</span>';
                        } elseif ($rs === \qbcms\Core\Db\BusinessSchema::REFUND_SUCCESS) {
                            echo '<span class="badge badge-success">' . e($rsLabel) . '</span>';
                        } elseif ($rs === \qbcms\Core\Db\BusinessSchema::REFUND_FAILED) {
                            echo '<span class="badge badge-error" style="background:#fee2e2;color:#b91c1c;">' . e($rsLabel) . '</span>';
                        } else {
                            echo '<span style="color:#bbb;">—</span>';
                        }
                        if (trim((string)($r['refund_reason'] ?? '')) !== '') {
                            echo '<div style="color:#94a3b8;font-size:11px;margin-top:2px;max-width:140px;">申请理由：' . e(mb_substr((string)$r['refund_reason'], 0, 30)) . '</div>';
                        }
                        if ((int)($r['refund_request_time'] ?? 0) > 0) {
                            echo '<div style="color:#94a3b8;font-size:11px;">申请于 ' . e(date('m-d H:i', (int)$r['refund_request_time'])) . '</div>';
                        }
                        if (trim((string)($r['refund_reject_reason'] ?? '')) !== '' && (int)($r['refund_status'] ?? 0) === 0) {
                            echo '<div style="color:#b91c1c;font-size:11px;margin-top:2px;max-width:140px;">上次驳回：' . e(mb_substr((string)$r['refund_reject_reason'], 0, 30)) . '</div>';
                        }
                        ?>
                    </td>
                    <td style="font-size:12px;color:#64748b;">
                        <?php
                        $ts = $ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_REFUNDED ? (int)$r['refund_time']
                            : ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID ? (int)$r['paid_time'] : (int)$r['create_time']);
                        echo $ts > 0 ? e(date('Y-m-d H:i', $ts)) : '--';
                        ?>
                    </td>
                    <td class="td-actions" style="vertical-align:top;">
                        <?php if ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_PENDING): ?>
                        <form method="post" action="<?php echo admin_url('Payment', 'query'); ?>" style="display:inline-block;">
                            <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini">查询</button>
                        </form>
                        <form method="post" action="<?php echo admin_url('Payment', 'close'); ?>" style="display:inline-block;margin-left:4px;">
                            <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini" onclick="return confirm('关闭该未支付订单？对应业务会被取消。');">关闭</button>
                        </form>
                        <?php elseif ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID): ?>
                        <form method="post" action="<?php echo admin_url('Payment', 'refundOnline'); ?>" style="margin:0;">
                            <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <input type="text" name="reason" placeholder="退款原因（必填）" required
                                   style="width:118px;padding:3px 6px;border:1px solid #dcdfe6;border-radius:4px;font-size:12px;">
                            <button type="submit" class="btn-mini btn-danger-mini"
                                    onclick="return confirm('通过渠道发起退款？成功后对应业务会取消、名额释放。');">在线退款</button>
                        </form>
                        <?php if ($rs === \qbcms\Core\Db\BusinessSchema::REFUND_REQUESTED): ?>
                        <details style="margin-top:4px;">
                            <summary style="cursor:pointer;color:#b45309;font-size:12px;">驳回退款申请</summary>
                            <form method="post" action="<?php echo admin_url('Payment', 'refundReject'); ?>" style="margin-top:4px;">
                                <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                                <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                                <input type="text" name="reason" placeholder="驳回原因（会员可见）" required
                                       style="width:140px;padding:3px 6px;border:1px solid #dcdfe6;border-radius:4px;font-size:12px;">
                                <button type="submit" class="btn-mini"
                                        onclick="return confirm('驳回该退款申请？会员会收到原因，订单回到未退款。');">驳回</button>
                            </form>
                        </details>
                        <?php endif; ?>
                        <details style="margin-top:4px;">
                            <summary style="cursor:pointer;color:#64748b;font-size:12px;">手动登记退款</summary>
                            <form method="post" action="<?php echo admin_url('Payment', 'refund'); ?>" style="margin-top:4px;">
                                <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                                <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                                <input type="text" name="note" placeholder="退款方式 / 流水号" required
                                       style="width:118px;padding:3px 6px;border:1px solid #dcdfe6;border-radius:4px;font-size:12px;">
                                <button type="submit" class="btn-mini"
                                        onclick="return confirm('按手动登记退款处理？不会调用渠道。');">登记</button>
                            </form>
                        </details>
                        <form method="post" action="<?php echo admin_url('Payment', 'refundQuery'); ?>" style="display:inline-block;margin-left:4px;">
                            <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini">退款查询</button>
                        </form>
                        <?php elseif ($ps === \qbcms\Core\Db\BusinessSchema::PAYMENT_REFUNDED || $rs > 0 || trim((string)($r['refund_no'] ?? '')) !== ''): ?>
                        <form method="post" action="<?php echo admin_url('Payment', 'refundQuery'); ?>" style="display:inline-block;">
                            <input type="hidden" name="_token" value="<?php echo e($token); ?>">
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini">退款查询</button>
                        </form>
                        <?php else: ?>
                        <span style="color:#bbb;font-size:12px;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ((int)$pages > 1): ?>
        <div style="padding:12px 0;display:flex;gap:8px;align-items:center;justify-content:center;font-size:13px;">
            <?php if ($pageNo > 1): ?>
            <a class="btn-mini" href="<?php echo e($pageQs(1)); ?>">首页</a>
            <a class="btn-mini" href="<?php echo e($pageQs($pageNo - 1)); ?>">上一页</a>
            <?php endif; ?>
            <span style="color:#64748b;">第 <?php echo $pageNo; ?> / <?php echo (int)$pages; ?> 页</span>
            <?php if ($pageNo < (int)$pages): ?>
            <a class="btn-mini" href="<?php echo e($pageQs($pageNo + 1)); ?>">下一页</a>
            <a class="btn-mini" href="<?php echo e($pageQs((int)$pages)); ?>">末页</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>