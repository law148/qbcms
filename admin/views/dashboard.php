<?php
/** @var int $articleCount */
/** @var int $categoryCount */
/** @var int $publishedCount */
/** @var int $pendingComment */
/** @var int $pendingGuestbook */
/** @var int $pendingContribution */
/** @var int $todayMember */
/** @var bool $canComment */
/** @var bool $canGuestbook */
/** @var bool $canContribution */
/** @var bool $canMember */
/** @var array $updateNotice */
/** @var bool $installExists */
/** @var string $installPath */
/** @var array $admin */
?>

<?php if (!empty($installExists)): ?>
<div class="panel" style="border-color:#f59e0b;background:#fffbf0;">
    <div class="panel-body" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <span style="font-size:20px;">&#9888;</span>
        <div style="flex:1;">
            <strong>安全提醒：检测到安装目录 install/ 仍存在</strong>
            <div style="font-size:12px;color:#a16207;margin-top:4px;">请通过 FTP 软件或主机管理面板删除 <code><?php echo e($installPath); ?></code> 整个目录（含 index.php 与锁文件），防止安装向导被他人利用重新初始化站点。删除后前台、后台均可正常访问。</div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($updateNotice)): ?>
<div class="panel" style="border-color:#f59e0b;background:#fffbf0;">
    <div class="panel-body" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <span style="font-size:20px;">&#9888;</span>
        <div style="flex:1;">
            <strong>发现新版本：QBCMS v<?php echo e(isset($updateNotice['latest_version']) ? $updateNotice['latest_version'] : ''); ?></strong>
            <span style="color:#888;margin-left:10px;">当前 v<?php echo defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'; ?></span>
            <?php if (!empty($updateNotice['changelog'])): ?>
            <div style="font-size:12px;color:#a16207;margin-top:4px;max-height:40px;overflow:hidden;"><?php echo e($updateNotice['changelog']); ?></div>
            <?php endif; ?>
        </div>
        <a href="<?php echo admin_url('Update'); ?>" class="btn" style="background:#f59e0b;border-color:#f59e0b;color:#fff;">前往系统更新</a>
    </div>
</div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">文章总数</div>
        <div class="stat-value"><?php echo $articleCount; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">已发布文章</div>
        <div class="stat-value"><?php echo $publishedCount; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">栏目总数</div>
        <div class="stat-value"><?php echo $categoryCount; ?></div>
    </div>
</div>

<!-- 快捷待办卡片（按权限显示） -->
<?php
$quickCards = [];
if ($canContribution) {
    $quickCards[] = [
        'label' => '待审核投稿',
        'value' => $pendingContribution,
        'color' => '#f59e0b',
        'href'  => admin_url('Contribution'),
    ];
}
if ($canComment) {
    $quickCards[] = [
        'label' => '待审核评论',
        'value' => $pendingComment,
        'color' => '#ef4444',
        'href'  => admin_url('Comment', 'index', ['status' => 0]),
    ];
}
if ($canGuestbook) {
    $quickCards[] = [
        'label' => '待审核留言',
        'value' => $pendingGuestbook,
        'color' => '#3b82f6',
        'href'  => admin_url('Guestbook', 'index', ['status' => 0]),
    ];
}
if ($canMember) {
    $quickCards[] = [
        'label' => '今日会员注册',
        'value' => $todayMember,
        'color' => '#10b981',
        'href'  => admin_url('Member'),
    ];
}
?>
<?php if (!empty($quickCards)): ?>
<div class="quick-grid">
    <?php foreach ($quickCards as $card): ?>
    <a href="<?php echo $card['href']; ?>" class="quick-card">
        <div class="quick-card-icon" style="background: <?php echo $card['color']; ?>;"></div>
        <div class="quick-card-body">
            <div class="quick-card-value"><?php echo (int)$card['value']; ?></div>
            <div class="quick-card-label"><?php echo e($card['label']); ?></div>
        </div>
        <div class="quick-card-arrow">›</div>
    </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>快捷操作</h3>
    </div>
    <div class="panel-body" style="display:flex;gap:12px;flex-wrap:wrap;">
        <a href="<?php echo admin_url('Article', 'create'); ?>" class="btn">发表文章</a>
        <a href="<?php echo admin_url('Category', 'create'); ?>" class="btn btn-secondary">添加栏目</a>
        <a href="<?php echo admin_url('Settings'); ?>" class="btn btn-secondary">网站设置</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>系统信息</h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <tr><td>当前管理员</td><td><?php echo e($admin['username'] ?? ''); ?></td></tr>
            <tr><td>PHP 版本</td><td><?php echo PHP_VERSION; ?></td></tr>
            <tr><td>数据库类型</td><td><?php echo strtoupper(DB_TYPE); ?></td></tr>
            <tr><td>后台目录</td><td>/<?php echo e(ADMIN_DIR); ?>/</td></tr>
            <tr><td>模板目录</td><td>/template/<?php echo e(site_config('template', DEFAULT_TEMPLATE)); ?>/</td></tr>
        </table>
    </div>
</div>

<style>
/* 快捷待办卡片 */
.quick-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}
.quick-card {
    display: flex;
    align-items: center;
    gap: 14px;
    background: #fff;
    border: 1px solid #e8e8e8;
    border-radius: 8px;
    padding: 16px;
    text-decoration: none;
    transition: all 0.2s;
}
.quick-card:hover {
    box-shadow: 0 4px 14px rgba(0,0,0,0.1);
    transform: translateY(-2px);
    border-color: #d0d9e8;
}
.quick-card-icon {
    width: 12px;
    height: 52px;
    border-radius: 6px;
    flex-shrink: 0;
}
.quick-card-body { flex: 1; }
.quick-card-value {
    font-size: 26px;
    font-weight: 600;
    color: #333;
    line-height: 1.2;
}
.quick-card-label {
    font-size: 13px;
    color: #888;
    margin-top: 2px;
}
.quick-card-arrow {
    font-size: 22px;
    color: #c0c8d4;
    transition: transform 0.2s;
}
.quick-card:hover .quick-card-arrow {
    color: #4A6CF7;
    transform: translateX(3px);
}
</style>