<?php
/**
 * 「更多工具」聚合页视图
 *
 * 接收变量：
 * @var array $entries  工具入口清单（每项含 name/desc/icon/perm/allowed/url）
 * @var array $admin    管理员信息
 */
$allowedCount = 0;
foreach ($entries as $e) {
    if (!empty($e['allowed'])) {
        $allowedCount++;
    }
}
?>

<div class="page-header">
    <div class="page-header-left">
        <h2>更多工具</h2>
        <p class="page-desc">
            运维、开发与维护类工具的聚合入口。
        </p>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>可进入的工具（<?php echo (int)$allowedCount; ?> / <?php echo count($entries); ?>）</h3></div>
    <div class="panel-body">
        <div class="tool-grid">
            <?php foreach ($entries as $item): ?>
            <div class="tool-card<?php echo empty($item['allowed']) ? ' tool-card-off' : ''; ?>">
                <div class="tool-card-head">
                    <span class="tool-card-icon"><?php echo $item['icon']; ?></span>
                    <span class="tool-card-name"><?php echo e($item['name']); ?></span>
                    <?php if (empty($item['allowed'])): ?>
                    <span class="tool-badge-off">无访问权限</span>
                    <?php endif; ?>
                </div>
                <div class="tool-card-desc"><?php echo e($item['desc']); ?></div>
                <div class="tool-card-foot">
                    <?php if (!empty($item['allowed'])): ?>
                    <a href="<?php echo e($item['url']); ?>" class="btn btn-primary btn-sm">进入</a>
                    <?php else: ?>
                    <span class="tool-card-denied">需要权限：<code><?php echo e($item['perm']); ?></code>，请联系超级管理员分配</span>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="tool-note">
            说明：本页只做入口聚合，若希望某项置于左侧菜单，可在菜单配置里自行调整。
        </div>
    </div>
</div>

<style>
.tool-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 14px; }
.tool-card { border: 1px solid #e8e8e8; border-radius: 8px; padding: 14px 16px; background: #fff; display: flex; flex-direction: column; gap: 8px; }
.tool-card-off { background: #fafafa; }
.tool-card-head { display: flex; align-items: center; gap: 8px; }
.tool-card-icon { font-size: 18px; line-height: 1; }
.tool-card-name { font-size: 15px; font-weight: 500; color: #333; }
.tool-badge-off { font-size: 12px; color: #999; background: #f0f0f0; border-radius: 10px; padding: 1px 8px; margin-left: auto; }
.tool-card-desc { font-size: 13px; color: #666; line-height: 1.7; flex: 1; }
.tool-card-foot { display: flex; align-items: center; gap: 8px; }
.tool-card-denied { font-size: 12px; color: #999; }
.tool-card-denied code { background: #f5f5f5; border-radius: 3px; padding: 1px 5px; }
.tool-note { margin-top: 16px; font-size: 12px; color: #999; line-height: 1.8; }
.btn-sm { padding: 5px 14px; font-size: 13px; }
</style>