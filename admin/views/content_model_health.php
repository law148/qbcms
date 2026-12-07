<?php
/**
 * 字段体检视图
 *
 * @var array $reports    各自定义模型的体检结果
 * @var int   $totalGhost 幽灵列总数
 * @var array $admin      管理员信息
 */
$saved    = (int)input('saved', 0, 'get');
$errorMsg = input('error', '', 'get');
$okMsg    = input('msg', '', 'get');
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>清理完成。</strong><?php echo e($okMsg); ?></div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>字段体检</h2>
        <p class="page-desc">
            字段删除后只停用定义、物理列会保留。这里列出「表里有列、模型已不再使用」的幽灵列，
            可按需清理；清理前自动备份数据库，系统列与活跃字段不会进入清理范围。
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ContentModel'); ?>" class="btn-plain">返回内容模型</a>
    </div>
</div>

<div class="alert" style="background:#fff8e6;border:1px solid #f0d59a;color:#7a5b12;">
    当前共检测到 <strong><?php echo (int)$totalGhost; ?></strong> 个幽灵列。
    SQLite 站点会在清理前把数据库复制到 <code>data/backup/field_cleanup_时间戳/</code>；
    MySQL 站点只给出维护窗口命令，不自动执行。
</div>

<?php foreach ($reports as $name => $r): ?>
<div class="panel">
    <div class="panel-header">
        <h3>
            <?php echo e($name); ?>
            <span style="font-weight:400;color:#888;font-size:13px;">
                表 <?php echo e($r['table'] ?? '-'); ?> · 记录 <?php echo (int)($r['rows'] ?? 0); ?> 条 ·
                活跃字段 <?php echo count($r['active'] ?? []); ?> 个 ·
                幽灵列 <?php echo count($r['ghost'] ?? []); ?> 个
            </span>
        </h3>
    </div>
    <div class="panel-body">
        <?php if (empty($r['ok'])): ?>
        <p class="panel-tip"><?php echo e($r['reason']); ?></p>
        <?php elseif (empty($r['ghost'])): ?>
        <p class="panel-tip">没有幽灵列，结构与字段定义一致。</p>
        <?php else: ?>
        <form method="post" action="<?php echo admin_url('ContentModel', 'health'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="model" value="<?php echo e($name); ?>">
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
                <?php foreach ($r['ghost'] as $col => $meta): ?>
                <label style="display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px solid #e5e7eb;border-radius:8px;background:#fafafa;font-size:13px;">
                    <input type="checkbox" name="columns[]" value="<?php echo e($col); ?>" checked>
                    <span><?php echo e($col); ?></span>
                    <span style="color:#999;"><?php echo e($meta['type']); ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;color:#842029;margin-bottom:10px;">
                <input type="checkbox" name="confirm" value="1">
                已了解风险并确认清理所选列（不可撤销，备份文件保留在 data/backup）
            </label>
            <div>
                <button type="submit" class="btn-primary">清理所选幽灵列</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>