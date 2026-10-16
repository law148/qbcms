<div class="content-box">
    <div class="content-box-header">
        <h3>卸载插件</h3>
    </div>
    <div class="uninstall-confirm">
        <div class="confirm-icon">⚠️</div>
        <h4>确定要卸载插件「<?php echo e($plugin['title'] ?? $name); ?>」吗？</h4>
        <p class="confirm-desc">卸载后将删除插件数据表和配置文件，此操作不可恢复。</p>
        <div class="confirm-actions">
            <form method="post" action="<?php echo admin_url('Plugin', 'uninstall'); ?>" style="display:inline;">
                <input type="hidden" name="name" value="<?php echo e($plugin['name']); ?>">
                <input type="hidden" name="keep" value="<?php echo e($keep); ?>">
                <?php echo csrf_field(); ?>
                <button type="submit" class="btn btn-danger">确认卸载</button>
            </form>
            <a href="<?php echo admin_url('Plugin', 'index'); ?>" class="btn">取消</a>
        </div>
    </div>
</div>
