<?php
/**
 * 业务审核工作台（后台视图）
 *
 * 接收变量：
 * @var array $list       业务记录（含 payload_items 快照）
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var string $view     视图：todo=待办(待处理+处理中) all=全部 status=单个状态
 * @var int   $status    单个状态视图下的状态值：0待处理 1处理中 2已完成 3已拒绝 4已取消
 * @var array $counts    各状态数量（与当前类型/处理人筛选同口径）
 * @var int   $todoTotal 待办总数
 * @var int   $allTotal  全部总数
 * @var string $bizType   业务类型筛选
 * @var array $statusMap  状态文案
 * @var array $bizMap     业务类型定义
 * @var array $admin      管理员信息
 */

$done      = (int)input('done', 0, 'get');
$approved  = (int)input('approved', 0, 'get');
$already   = (int)input('already', 0, 'get');
$modelId   = (int)input('model_id', 0, 'get');
$rejected  = (int)input('rejected', 0, 'get');
$assigned  = (int)input('assigned', 0, 'get');
$errorMsg  = (string)input('error', '', 'get');

$mine   = isset($mine) ? (int)$mine : 0;
$admins = isset($admins) && is_array($admins) ? $admins : [];
$view   = isset($view) ? (string)$view : 'todo';
if (!in_array($view, ['todo', 'all', 'status'], true)) {
    $view = 'todo';
}
$counts    = (isset($counts) && is_array($counts)) ? $counts : [];
$todoTotal = isset($todoTotal) ? (int)$todoTotal : 0;
$allTotal  = isset($allTotal) ? (int)$allTotal : 0;
$postOnly  = isset($postOnly) ? (int)$postOnly : 0;

if (!function_exists('biz_page_url')) {
    /** 生成工作台列表链接：视图 + 状态 + 类型 + 每页 + 只看我的 + 仅看投稿 */
    function biz_page_url($page, $view = 'todo', $status = 0, $bizType = '', $pageSize = 20, $mine = 0, $post = 0) {
        $params = ['page' => $page, 'view' => $view, 'pageSize' => $pageSize];
        if ($view === 'status') {
            $params['status'] = (int)$status;
        }
        if ($bizType !== '') {
            $params['biz_type'] = $bizType;
        }
        if ($mine) {
            $params['mine'] = 1;
        }
        if ($post) {
            $params['post'] = 1;
        }
        return admin_url('Business', 'index', $params);
    }
}

if (!function_exists('biz_value_html')) {
    /**
     * 快照值渲染：本站上传路径输出为可点击链接（图片附缩略图），其它值原样转义
     *
     * @param mixed $value
     * @return string
     */
    function biz_value_html($value)
    {
        $v = (string)$value;
        if ($v !== '' && preg_match('#^/uploads/[A-Za-z0-9_\-./]+$#', $v)) {
            $ext   = strtolower(pathinfo($v, PATHINFO_EXTENSION));
            $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
            $html  = '';
            if ($isImg) {
                $html .= '<img src="' . e($v) . '" alt="" style="max-height:40px;border-radius:4px;vertical-align:middle;margin-right:6px;">';
            }
            $html .= '<a class="biz-file" href="' . e($v) . '" target="_blank" rel="noopener">'
                   . ($isImg ? '查看图片' : '查看附件') . '</a>';
            return $html;
        }
        return e($v);
    }
}

$statusKeys = [0 => '待处理', 1 => '处理中', 2 => '已完成', 3 => '已拒绝', 4 => '已取消', 5 => '待支付'];
?>

<style>
/* 业务工作台列表：宽度足够时横向铺满整页，页面变窄才竖向堆叠 */
.biz-table-wrap { width: 100%; }
.biz-table {
    width: 100%;
    border-collapse: collapse;
}
.biz-table th,
.biz-table td {
    padding: 10px 12px;
    text-align: left;
    vertical-align: top;
    border-bottom: 1px solid #f0f0f0;
    font-size: 13px;
}
.biz-table th {
    background: #f9fafb;
    font-weight: 500;
    color: #64748b;
    white-space: nowrap;
}
.biz-table tr:hover { background: #f9fafb; }
.biz-table .c-id     { width: 56px; }
.biz-table .c-type   { width: 96px; }
.biz-table .c-title  { width: auto; }
.biz-table .c-member { width: 120px; }
.biz-table .c-age    { width: 76px; white-space: nowrap; }
.biz-table .c-status { width: 136px; }
.biz-table .c-action { width: 218px; }

/* 业务内容：标题为主，摘要一行最多两项，其余走「查看全部资料」 */
.biz-title { font-weight: 600; color: #1f2937; line-height: 1.5; }
.biz-summary { margin-top: 4px; color: #94a3b8; font-size: 12px; line-height: 1.7; }
.biz-sum-item { margin-right: 12px; white-space: nowrap; }
.biz-open {
    display: inline-block; margin-left: 2px; padding: 0; border: 0; background: none;
    color: #1a5fd0; font-size: 12px; cursor: pointer; text-decoration: underline;
}
.biz-note { margin-top: 2px; color: #64748b; font-size: 12px; }
.biz-handler { margin-top: 2px; color: #94a3b8; font-size: 12px; font-weight: 400; }
.biz-updated {
    display: inline-block; margin-left: 8px; padding: 0 8px; border-radius: 10px;
    background: #fff7e6; border: 1px solid #fed7aa; color: #b45309;
    font-size: 11px; font-weight: 500; line-height: 18px; vertical-align: middle;
}

/* 办理：一组操作按钮共用一条意见输入，指派收进折叠区 */
.biz-act-note {
    width: 100%; padding: 5px 8px; font-size: 12px; border: 1px solid #e2e8f0;
    border-radius: 6px; margin-bottom: 6px;
}
.biz-act-cat {
    width: 100%; padding: 5px 8px; font-size: 12px; border: 1px solid #e2e8f0;
    border-radius: 6px; margin-bottom: 6px; background: #fff; color: #334155;
}
.biz-act-cat:focus { border-color: #4A6CF7; outline: none; }
.biz-act-btns { display: flex; gap: 6px; }
.biz-act-btns .btn-sm { padding: 3px 10px; font-size: 12px; }
.biz-assign { margin-top: 8px; }
.biz-assign summary {
    cursor: pointer; font-size: 12px; color: #64748b; list-style: none;
}
.biz-assign summary::-webkit-details-marker { display: none; }
.biz-assign summary::before { content: '▸ '; color: #94a3b8; }
.biz-assign[open] summary::before { content: '▾ '; }
.biz-assign form { display: flex; gap: 6px; margin-top: 6px; }
.biz-assign select { flex: 1; min-width: 0; padding: 3px 6px; font-size: 12px; border: 1px solid #e2e8f0; border-radius: 6px; }

/* 状态筛选：从页头移到筛选卡内，按 chip 排一行 */
.biz-status-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
.biz-status-label { font-size: 13px; color: #666; margin-right: 2px; }
.biz-status-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px;
    border: 1px solid #e5e7eb; border-radius: 999px; font-size: 12.5px; color: #475569;
    text-decoration: none; background: #fff;
}
.biz-status-chip:hover { border-color: #c7d2fe; color: #1a5fd0; }
.biz-status-chip.active { background: #eef4ff; border-color: #bfd3f8; color: #1a5fd0; font-weight: 600; }
.biz-status-count { color: #94a3b8; font-weight: 400; }

/* 列表工具条：批量办理与导出收进同一条，居中留白 */
.biz-toolbar {
    display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
    padding: 10px 14px; border-bottom: 1px solid #f1f5f9; background: #fbfcfe;
}
.biz-batch { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 0; }
.biz-toolbar-label { font-size: 13px; color: #475569; font-weight: 600; }
.biz-batch select, .biz-batch input {
    padding: 4px 8px; font-size: 12.5px; border: 1px solid #e2e8f0; border-radius: 6px;
}
.biz-batch input { width: 220px; }
.biz-toolbar-hint { font-size: 12px; color: #94a3b8; }
.biz-export { margin-left: auto; }

/* 空态：独立区块，不与其他控件重叠 */
.biz-empty { padding: 36px 24px; text-align: center; }
.biz-empty-title { font-size: 14px; color: #475569; margin-bottom: 6px; }
.biz-empty-hint { margin: 0; font-size: 13px; color: #94a3b8; }

/* 页面宽度不足（扣除侧栏后的内容区放不下六列）时改为竖向排列 */
@media (max-width: 1100px) {
    .biz-table,
    .biz-table tbody,
    .biz-table tr,
    .biz-table td { display: block; width: 100%; }
    .biz-table thead { display: none; }
    .biz-table tr {
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 10px 14px;
        margin-bottom: 12px;
    }
    .biz-table tr:hover { background: transparent; }
    .biz-table td,
    .biz-table td.c-id,
    .biz-table td.c-type,
    .biz-table td.c-title,
    .biz-table td.c-member,
    .biz-table td.c-age,
    .biz-table td.c-status,
    .biz-table td.c-action {
        width: 100%;
        border: 0;
        padding: 5px 0;
    }
    .biz-table td::before {
        content: attr(data-label);
        display: block;
        font-size: 11px;
        color: #94a3b8;
        margin-bottom: 2px;
    }
    .biz-table .c-action form { margin-top: 6px; }
    .biz-table .c-action form:first-child { margin-top: 0; }
}
</style>

<?php if (!empty($approved) && !empty($already)): ?>
<div class="alert alert-info"><strong>该业务此前已办结。</strong> 本次为重复提交，未重复写入内容<?php echo $modelId > 0 ? '（已生成的记录 ID ' . (int)$modelId . '）' : ''; ?>，也未重复发送通知。</div>
<?php elseif (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 已通过！</strong> 业务已办结<?php echo $modelId > 0 ? '，并已写入内容模型（ID ' . (int)$modelId . '）' : ''; ?>，会员已收到通知。</div>
<?php endif; ?>
<?php if (!empty($rejected)): ?>
<div class="alert alert-success"><strong>✓ 已拒绝！</strong> 会员已收到处理意见。</div>
<?php endif; ?>
<?php if (!empty($done)): ?>
<div class="alert alert-success"><strong>✓ 已标记处理中。</strong></div>
<?php endif; ?>
<?php if (!empty($assigned)): ?>
<div class="alert alert-success"><strong>✓ 已指派。</strong> 处理人已更新，记录状态不变。</div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>业务工作台</h2>
        <p class="page-desc">
            <?php if ($view === 'todo'): ?>
            待办 <?php echo (int)$todoTotal; ?> 条（待处理 + 处理中）
            <?php elseif ($view === 'all'): ?>
            全部 <?php echo (int)$allTotal; ?> 条
            <?php else: ?>
            <?php echo e(isset($statusKeys[$status]) ? $statusKeys[$status] : '') ?> <?php echo (int)(isset($counts[$status]) ? $counts[$status] : 0); ?> 条
            <?php endif; ?>
            · 当前筛选 <?php echo (int)$total; ?> 条
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo biz_page_url(1, 'todo', 0, '', $pageSize, $mine); ?>"
           class="filter-btn <?php echo ($view === 'todo' && !$postOnly) ? 'active' : ''; ?>">待办 <?php echo (int)$todoTotal; ?></a>
        <a href="<?php echo biz_page_url(1, 'all', 0, '', $pageSize, $mine); ?>"
           class="filter-btn <?php echo ($view === 'all' && !$postOnly) ? 'active' : ''; ?>">全部 <?php echo (int)$allTotal; ?></a>
        <a href="<?php echo biz_page_url(1, 'todo', 0, '', $pageSize, $mine, 1); ?>"
           class="filter-btn <?php echo $postOnly ? 'active' : ''; ?>">仅看投稿</a>
    </div>
</div>

<?php $__myAssigned = isset($myAssigned) ? (int)$myAssigned : 0; ?>
<?php if (!$mine && !$postOnly && $__myAssigned > 0): ?>
<div class="alert" style="background:#eff6ff;border:1px solid #bfdbfe;color:#1d4ed8;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
    <strong>有 <?php echo $__myAssigned; ?> 条业务指派给你办理。</strong>
    <a href="<?php echo biz_page_url(1, 'todo', 0, '', $pageSize, 1); ?>" style="color:#1d4ed8;font-weight:600;text-decoration:none;">只看我的 →</a>
    <span style="color:#3b82f6;font-size:12px;">已办结或在其他同事名下的记录不在其中。</span>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px;padding:12px 16px;">
    <form method="get" action="<?php echo admin_url('Business', 'index'); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <?php /* GET 提交会丢弃 action 里的查询串，这里显式带上控制器与动作，避免筛完跳回后台首页 */ ?>
        <input type="hidden" name="c" value="Business">
        <input type="hidden" name="a" value="index">
        <input type="hidden" name="view" value="<?php echo e($view); ?>">
        <?php if ($view === 'status'): ?>
        <input type="hidden" name="status" value="<?php echo (int)$status; ?>">
        <?php endif; ?>
        <?php if ($postOnly): ?>
        <input type="hidden" name="post" value="1">
        <?php endif; ?>
        <label style="font-size:13px;color:#666;">业务类型</label>
        <select name="biz_type" class="form-select-inline" onchange="this.form.submit()">
            <option value="">全部</option>
            <?php foreach ($bizMap as $key => $def): ?>
                <option value="<?php echo e($key); ?>" <?php echo $bizType === $key ? 'selected' : ''; ?>>
                    <?php echo e($def['name'] !== '' ? $def['name'] : $key); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <label style="font-size:13px;color:#666;display:flex;align-items:center;gap:6px;cursor:pointer;">
            <input type="checkbox" name="mine" value="1" <?php echo $mine ? 'checked' : ''; ?> onchange="this.form.submit()">
            只看我的
        </label>
        <span style="font-size:13px;color:#999;">共 <?php echo (int)$total; ?> 条 · 第 <?php echo (int)$page; ?>/<?php echo (int)$totalPages; ?> 页</span>
    </form>
    <div class="biz-status-row">
        <span class="biz-status-label">状态</span>
        <?php foreach ($statusKeys as $k => $label): ?>
            <a href="<?php echo biz_page_url(1, 'status', $k, '', $pageSize, $mine); ?>"
               class="biz-status-chip <?php echo (!$postOnly && $view === 'status' && (int)$status === (int)$k) ? 'active' : ''; ?>">
                <?php echo e($label); ?><span class="biz-status-count"><?php echo (int)(isset($counts[$k]) ? $counts[$k] : 0); ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ((int)input('batch_ok', 0, 'get') > 0 || (int)input('batch_skip', 0, 'get') > 0): ?>
<div class="alert alert-success">
    批量办理完成：成功 <?php echo (int)input('batch_ok', 0, 'get'); ?> 条，跳过 <?php echo (int)input('batch_skip', 0, 'get'); ?> 条（状态不允许或已办结）。
</div>
<?php endif; ?>

<?php
$exportParams = ['view' => $view, 'pageSize' => $pageSize];
if ($view === 'status') { $exportParams['status'] = $status; }
if ($bizType !== '') { $exportParams['biz_type'] = $bizType; }
if ($mine) { $exportParams['mine'] = 1; }
if ($postOnly) { $exportParams['post'] = 1; }
?>

<div class="card">
    <?php if (empty($list)): ?>
        <div class="biz-empty">
            <div class="biz-empty-title">当前筛选下没有业务记录</div>
            <p class="biz-empty-hint">
                可以切换上方「待办 / 全部」或状态筛选；若确实没有提交，会员端提交后会出现在这里。
            </p>
        </div>
    <?php else: ?>
    <div class="biz-toolbar">
        <form id="batchForm" method="post" action="<?php echo admin_url('Business', 'batch'); ?>" class="biz-batch">
            <?php echo csrf_field(); ?>
            <span class="biz-toolbar-label">批量办理</span>
            <select name="batch_action">
                <option value="approve">通过</option>
                <option value="reject">拒绝</option>
                <option value="processing">标记处理中</option>
            </select>
            <input type="text" name="note" placeholder="统一处理意见（可选）">
            <?php if (!empty($catOptions)): ?>
            <select name="category_id" title="批量通过时内容落到哪个栏目（仅对同模型记录生效）">
                <option value="0">落库栏目…</option>
                <?php foreach ($catOptions as $cmodel => $opts): ?>
                <optgroup label="<?php echo e((string)$cmodel); ?>">
                    <?php foreach ($opts as $c): ?>
                    <option value="<?php echo (int)$c['id']; ?>"><?php echo e((string)$c['level_prefix'] . (string)$c['name']); ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <button type="submit" class="btn btn-sm"
                    onclick="if(!document.querySelectorAll('input[name=\'ids[]\']:checked').length){alert('请先勾选要办理的记录');return false;} return confirm('确认对勾选记录执行批量办理？');">
                执行
            </button>
            <span class="biz-toolbar-hint">已办结或状态不允许的记录会自动跳过</span>
        </form>
        <a href="<?php echo admin_url('Business', 'export', $exportParams); ?>" class="btn btn-sm biz-export">导出当前筛选 CSV</a>
    </div>
    <div class="biz-table-wrap">
    <table class="table biz-table">
        <thead>
            <tr>
                <th style="width:34px;"><input type="checkbox" id="bizCheckAll" title="全选"></th>
                <th class="c-id">ID</th>
                <th class="c-type">类型</th>
                <th class="c-title">业务内容</th>
                <th class="c-member">会员</th>
                <th class="c-status">状态 / 处理人</th>
                <th class="c-age">停留</th>
                <th class="c-action">办理</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($list as $row): ?>
            <tr>
                <td><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" form="batchForm"></td>
                <td class="c-id" data-label="ID"><?php echo (int)$row['id']; ?></td>
                <td class="c-type" data-label="类型">
                    <?php
                    $def = isset($bizMap[$row['biz_type']]) ? $bizMap[$row['biz_type']] : null;
                    echo e($def && $def['name'] !== '' ? $def['name'] : $row['biz_type']);
                    ?>
                </td>
                <td class="c-title" data-label="业务内容">
                    <div class="biz-title">
                        <?php echo e($row['title']); ?>
                        <?php
                        // 会员补充资料后状态不变，用标记提示处理人有更新
                        $hasSupplement = false;
                        foreach ((array)$row['payload_items'] as $pi) {
                            if (isset($pi['name']) && (string)$pi['name'] === '补充资料') {
                                $hasSupplement = true;
                                break;
                            }
                        }
                        if ($hasSupplement && in_array((int)$row['status'], [0, 1], true)) {
                            echo '<span class="biz-updated">资料已更新</span>';
                        }
                        ?>
                    </div>
                    <?php if (!empty($row['payload_items'])): ?>
                        <div class="biz-summary">
                            <?php
                            $shown = array_slice($row['payload_items'], 0, 2);
                            $parts = [];
                            foreach ($shown as $it) {
                                $parts[] = '<span class="biz-sum-item">' . e($it['label']) . '：' . biz_value_html($it['value']) . '</span>';
                            }
                            echo implode('', $parts);
                            ?>
                            <button type="button" class="biz-open biz-detail-btn"
                                    data-id="<?php echo (int)$row['id']; ?>"
                                    data-url="<?php echo admin_url('Business', 'detail', ['id' => (int)$row['id']]); ?>">
                                查看全部资料（<?php echo count($row['payload_items']); ?> 项）
                            </button>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($row['admin_note'])): ?>
                        <div class="biz-note">处理意见：<?php echo e($row['admin_note']); ?></div>
                    <?php endif; ?>
                </td>
                <td class="c-member" data-label="会员"><?php echo e(isset($row['member_display']) ? $row['member_display'] : ((int)$row['member_id'] > 0 ? (int)$row['member_id'] : '游客')); ?></td>
                <td class="c-status" data-label="状态 / 处理人">
                    <?php echo e(isset($statusMap[$row['status']]) ? $statusMap[$row['status']] : $row['status']); ?>
                    <div class="biz-handler">
                        <?php $handlerName = isset($row['handler_name']) ? (string)$row['handler_name'] : ''; ?>
                        <?php echo $handlerName !== '' ? '处理人：' . e($handlerName) : '<span style="color:#94a3b8;">未指派</span>'; ?>
                    </div>
                </td>
                <td class="c-age" data-label="停留">
                    <span<?php echo !empty($row['overdue']) ? ' style="color:#b91c1c;font-weight:600;"' : ''; ?>>
                        <?php echo e(isset($row['age_text']) ? $row['age_text'] : ''); ?><?php echo !empty($row['overdue']) ? ' · 超期' : ''; ?>
                    </span>
                </td>
                <td class="c-action" data-label="办理">
                    <form method="post" class="biz-act" action="<?php echo admin_url('Business', 'processing', ['id' => $row['id']]); ?>">
                        <?php echo csrf_field(); ?>
                        <?php if (!empty($row['cat_model']) && !empty($catOptions[$row['cat_model']])): ?>
                        <?php
                        // 「通过」时内容落到哪个栏目：默认取提交快照里的栏目，其次业务类型的默认栏目
                        $catHint = $row['cat_from'] === 'payload' ? '取自提交内容'
                                 : ($row['cat_from'] === 'type' ? '取自业务类型默认栏目' : '请选择栏目');
                        ?>
                        <select name="category_id" class="biz-act-cat" title="审核通过时内容落到哪个栏目（<?php echo e($catHint); ?>）">
                            <option value="0">选择栏目…</option>
                            <?php foreach ($catOptions[$row['cat_model']] as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo (int)$row['cat_selected'] === (int)$c['id'] ? 'selected' : ''; ?>>
                                <?php echo e((string)$c['level_prefix'] . (string)$c['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                        <input type="text" name="note" class="biz-act-note" placeholder="处理意见（可选）">
                        <div class="biz-act-btns">
                            <button type="submit" class="btn btn-sm">处理中</button>
                            <button type="submit" class="btn btn-sm btn-primary"
                                    formaction="<?php echo admin_url('Business', 'approve', ['id' => $row['id']]); ?>"
                                    onclick="return confirm('确认通过并写入内容模型？');">通过</button>
                            <button type="submit" class="btn btn-sm btn-danger"
                                    formaction="<?php echo admin_url('Business', 'reject', ['id' => $row['id']]); ?>"
                                    onclick="return confirm('确认拒绝该业务？');">拒绝</button>
                        </div>
                    </form>
                    <?php if (!empty($admins)): ?>
                    <details class="biz-assign">
                        <summary>指派给…</summary>
                        <form method="post" action="<?php echo admin_url('Business', 'assign', ['id' => $row['id']]); ?>">
                            <?php echo csrf_field(); ?>
                            <select name="handler_id">
                                <option value="0">不指派</option>
                                <?php foreach ($admins as $a): ?>
                                    <option value="<?php echo (int)$a['id']; ?>" <?php echo (int)$row['handler_id'] === (int)$a['id'] ? 'selected' : ''; ?>>
                                        <?php echo e($a['display_name'] ?? $a['username'] ?? ''); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm">指派</button>
                        </form>
                    </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

    <?php if ((int)$totalPages > 1): ?>
    <div class="pagination" style="padding:12px;">
        <?php for ($p = 1; $p <= (int)$totalPages; $p++): ?>
            <a href="<?php echo biz_page_url($p, $view, $status, $bizType, $pageSize, $mine, $postOnly); ?>"
               class="<?php echo $p === (int)$page ? 'active' : ''; ?>"><?php echo $p; ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<div id="bizDetailMask" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:9999;">
    <div style="max-width:680px;margin:6vh auto;background:#fff;border-radius:12px;box-shadow:0 18px 48px rgba(15,23,42,.28);max-height:84vh;display:flex;flex-direction:column;">
        <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid #eef2f7;">
            <strong style="font-size:15px;">业务资料</strong>
            <button type="button" id="bizDetailClose" class="btn-mini">关闭</button>
        </div>
        <div id="bizDetailBody" style="padding:16px 18px;overflow:auto;font-size:13px;color:#334155;"></div>
    </div>
</div>

<script>
(function () {
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }
    function valueHtml(v) {
        var s = String(v == null ? '' : v);
        if (/^\/uploads\/[A-Za-z0-9_\-\/\.]+$/.test(s)) {
            var isImg = /\.(jpg|jpeg|png|gif|webp|bmp)$/i.test(s);
            return (isImg ? '<img src="' + esc(s) + '" style="max-height:52px;border-radius:4px;vertical-align:middle;margin-right:6px;">' : '')
                 + '<a href="' + esc(s) + '" target="_blank" rel="noopener" style="color:#1a5fd0;text-decoration:underline;">'
                 + (isImg ? '查看图片' : '查看附件') + '</a>';
        }
        return esc(s);
    }
    var mask = document.getElementById('bizDetailMask');
    var body = document.getElementById('bizDetailBody');
    var close = document.getElementById('bizDetailClose');
    if (!mask || !body) { return; }
    function hide() { mask.style.display = 'none'; }
    close && close.addEventListener('click', hide);
    mask.addEventListener('click', function (e) { if (e.target === mask) { hide(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.biz-detail-btn') : null;
        if (!btn) { return; }
        var url = btn.getAttribute('data-url');
        body.innerHTML = '<p style="color:#94a3b8;">加载中…</p>';
        mask.style.display = 'block';
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success) {
                    body.innerHTML = '<p style="color:#b91c1c;">' + esc((res && res.message) || '加载失败') + '</p>';
                    return;
                }
                var it = res.item || {};
                var bizTypeText = it.biz_type_name
                    ? esc(it.biz_type_name) + ' <span style="color:#94a3b8;font-size:12px;">（' + esc(it.biz_type) + '）</span>'
                    : esc(it.biz_type);
                var targetText = it.target_title
                    ? (it.target_url
                        ? '<a href="' + esc(it.target_url) + '" target="_blank" rel="noopener" style="color:#2b4eff;text-decoration:none;">' + esc(it.target_title) + '</a>'
                        : esc(it.target_title))
                    : '<span style="color:#bbb;">-</span>';
                var rows = [
                    ['受理编号', it.receipt_no ? '<code style="font-family:Consolas,Monaco,monospace;color:#2b4eff;background:#f0f4ff;padding:1px 6px;border-radius:4px;">' + esc(it.receipt_no) + '</code>' : ''],
                    ['记录 ID', esc(it.id)],
                    ['业务类型', bizTypeText],
                    ['申请产品', targetText],
                    ['标题', esc(it.title)],
                    ['状态', esc(it.status_label || it.status)],
                    ['会员 ID', esc(it.member_id)],
                    ['提交时间', it.create_time ? new Date(it.create_time * 1000).toLocaleString() : ''],
                    ['处理意见', esc(it.admin_note || '')]
                ];
                if (it.trade) {
                    var tradeText = parseInt(it.trade.amount_pending, 10) === 1
                        ? '<span style="color:#b45309;">待核定（金额需在「交易记录」录入）</span>'
                        : '¥' + esc(it.trade.amount_text)
                          + (parseInt(it.trade.quantity, 10) > 1 ? ' × ' + esc(it.trade.quantity) : '');
                    rows.push(['交易收款', tradeText
                        + ' · ' + esc(it.trade.pay_label)
                        + (it.trade.pay_status === 0 ? '（请到「交易记录」确认收款）' : '')]);
                }
                var html = '<table style="width:100%;border-collapse:collapse;">';
                rows.forEach(function (r) {
                    html += '<tr><th style="width:96px;text-align:left;color:#64748b;font-weight:500;padding:6px 8px 6px 0;vertical-align:top;">'
                          + r[0] + '</th><td style="padding:6px 0;border-bottom:1px solid #f1f5f9;">' + (r[1] || '<span style="color:#bbb;">-</span>') + '</td></tr>';
                });
                html += '</table>';
                var items = it.payload_items || [];
                html += '<div style="margin-top:14px;font-weight:600;color:#334155;">提交内容（' + items.length + ' 项）</div>';
                html += '<table style="width:100%;border-collapse:collapse;margin-top:6px;">';
                items.forEach(function (p) {
                    html += '<tr><th style="width:120px;text-align:left;color:#64748b;font-weight:500;padding:6px 8px 6px 0;vertical-align:top;">'
                          + esc(p.label || p.name) + '</th><td style="padding:6px 0;border-bottom:1px solid #f1f5f9;word-break:break-all;">'
                          + valueHtml(p.value) + '</td></tr>';
                });
                html += '</table>';

                // 流转历史：每次状态变更/撤回/重提/补资料的意见，admin_note 覆盖也不丢
                var logs = it.logs || [];
                html += '<div style="margin-top:16px;font-weight:600;color:#334155;">流转记录（' + logs.length + ' 条）</div>';
                if (!logs.length) {
                    html += '<p style="color:#94a3b8;font-size:12px;margin:6px 0;">暂无流转记录（本次升级前的历史状态未记录）。</p>';
                } else {
                    html += '<table style="width:100%;border-collapse:collapse;margin-top:6px;font-size:12px;">';
                    logs.forEach(function (lg) {
                        var eventText = lg.event === 'supplement' ? '补充资料'
                                      : (lg.event === 'cancel' ? '会员撤回'
                                      : (lg.event === 'resubmit' ? '修改重提'
                                      : (lg.event === 'approve_failed' ? '审核失败' : '状态变更')));
                        var flow = (lg.event === 'supplement' || lg.event === 'approve_failed')
                            ? esc(lg.to_label || '')
                            : (esc(lg.from_label || '') + ' → ' + esc(lg.to_label || ''));
                        html += '<tr><td style="white-space:nowrap;color:#64748b;padding:5px 10px 5px 0;border-bottom:1px solid #f1f5f9;">'
                              + esc(lg.time_text) + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid #f1f5f9;">' + eventText + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid #f1f5f9;">' + flow + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid #f1f5f9;">' + esc(lg.handler || '-') + '</td>'
                              + '<td style="padding:5px 0;border-bottom:1px solid #f1f5f9;color:#475569;">' + esc(lg.note || '') + '</td></tr>';
                    });
                    html += '</table>';
                }

                // 办理环节：多环节业务的线上标注与操作
                var stages = it.stages || [];
                var sp = it.stage_progress || {};
                if (stages.length) {
                    html += '<div style="margin-top:16px;font-weight:600;color:#334155;">办理环节（' + (sp.done || 0) + '/' + (sp.total || 0) + '）'
                          + (sp.current ? ' · 当前：' + esc(sp.current) : '') + '</div>';
                    html += '<div style="height:6px;background:#eef2f7;border-radius:3px;overflow:hidden;margin:6px 0 10px;">'
                          + '<span style="display:block;height:100%;width:' + (sp.percent || 0) + '%;background:#1f5fa9;"></span></div>';
                    html += '<table style="width:100%;border-collapse:collapse;font-size:12px;">';
                    stages.forEach(function (st) {
                        var badgeColor = st.status === 1 ? '#1f5fa9' : (st.status === 2 ? '#15803d' : (st.status === 3 ? '#b45309' : (st.status === 5 ? '#b91c1c' : '#64748b')));
                        var ops = '';
                        if (st.status === 1) {
                            ops = '<a href="#" onclick="bizStageAction(' + it.id + ',\'' + st.stage_key + '\',\'complete\',\'' + st.name + '\');return false;" style="color:#1f5fa9;margin-right:8px;">完成</a>'
                                + '<a href="#" onclick="bizStageAction(' + it.id + ',\'' + st.stage_key + '\',\'rollback\',\'' + st.name + '\');return false;" style="color:#b45309;margin-right:8px;">退回</a>'
                                + '<a href="#" onclick="bizStageAction(' + it.id + ',\'' + st.stage_key + '\',\'terminate\',\'' + st.name + '\');return false;" style="color:#b91c1c;">终止</a>';
                        } else if (st.status === 3) {
                            ops = '<a href="#" onclick="bizStageAction(' + it.id + ',\'' + st.stage_key + '\',\'resume\',\'' + st.name + '\');return false;" style="color:#1f5fa9;">恢复办理</a>';
                        }
                        var atts = st.attachments_list || [];
                        atts.forEach(function (a) {
                            var path = (a && a.path) ? a.path : a;
                            var nm = (a && a.name) ? a.name : '';
                            var isVisible = a && parseInt(a.visible, 10) === 1;
                            ops += '<div style="margin-top:2px;"><a href="' + esc(path) + '" target="_blank" style="color:#1f5fa9;font-size:12px;">'
                                 + (nm ? esc(nm) : '下载回执') + '</a>'
                                 + (isVisible
                                     ? '<span style="font-size:11px;color:#15803d;margin-left:4px;">会员可见</span>'
                                     : '<span style="font-size:11px;color:#94a3b8;margin-left:4px;">仅内部</span>')
                                 + '</div>';
                        });
                        if (st.status === 1) {
                            ops += '<form method="post" enctype="multipart/form-data" action="<?php echo admin_url('Business', 'stageUpload'); ?>" style="margin-top:4px;">'
                                 + '<input type="hidden" name="id" value="' + it.id + '">'
                                 + '<input type="hidden" name="stage_key" value="' + st.stage_key + '">'
                                 + csrfHidden()
                                 + '<input type="file" name="file" required style="font-size:11px;width:140px;">'
                                 + ' <label style="font-size:11px;color:#475569;white-space:nowrap;"><input type="checkbox" name="member_visible" value="1"> 会员可见</label>'
                                 + ' <button type="submit" style="font-size:11px;">上传</button></form>';
                        }
                        html += '<tr>'
                              + '<td style="white-space:nowrap;color:#64748b;padding:5px 10px 5px 0;border-bottom:1px solid #f1f5f9;">' + esc(st.seq) + '. ' + esc(st.name) + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid #f1f5f9;"><span style="color:' + badgeColor + ';">' + esc(st.status_label || '') + '</span></td>'
                              + '<td style="padding:5px 10px;border-bottom:1px solid #f1f5f9;color:#475569;">' + esc(st.note || '') + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 0;border-bottom:1px solid #f1f5f9;">' + ops + '</td></tr>';
                    });
                    html += '</table>';
                }

                body.innerHTML = html;
            })
            .catch(function () {
                body.innerHTML = '<p style="color:#b91c1c;">加载失败，请刷新后重试。</p>';
            });
    });
})();
</script>

<script>
(function () {
    var all = document.getElementById('bizCheckAll');
    if (!all) { return; }
    all.addEventListener('change', function () {
        var boxes = document.querySelectorAll('input[name="ids[]"]');
        for (var i = 0; i < boxes.length; i++) { boxes[i].checked = all.checked; }
    });
})();

/**
 * 阶段操作：完成 / 退回 / 跳过 / 终止 / 恢复
 * 通过动态表单 POST 到 Business@stage，携带 CSRF token。
 */
function csrfHidden() {
    var t = document.querySelector('input[name="_token"]');
    return t ? '<input type="hidden" name="_token" value="' + t.value + '">' : '';
}

function bizStageAction(id, key, action, name) {
    var tip = action === 'complete' ? '填写处理意见（可空）：'
            : (action === 'resume' ? '填写说明（可空）：' : '请填写意见（必填）：');
    var note = window.prompt('「' + name + '」' + tip);
    if (note === null) { return; }
    if (action !== 'complete' && action !== 'resume' && note.trim() === '') {
        alert('该操作必须填写意见');
        return;
    }
    var form = document.createElement('form');
    form.method = 'post';
    form.action = '<?php echo admin_url('Business', 'stage'); ?>';
    var data = {id: id, stage_key: key, action: action, note: note};
    Object.keys(data).forEach(function (k) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = k; i.value = data[k];
        form.appendChild(i);
    });
    var tok = document.querySelector('input[name="_token"]');
    if (tok) {
        var t = document.createElement('input');
        t.type = 'hidden'; t.name = '_token'; t.value = tok.value;
        form.appendChild(t);
    }
    document.body.appendChild(form);
    form.submit();
}
</script>