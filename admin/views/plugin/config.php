<div class="content-box">
    <div class="content-box-header">
        <h3>插件配置：<?php echo e($plugin['title'] ?? $plugin['name']); ?></h3>
    </div>
    <div class="form-box">
        <div class="form-item">
            <label class="form-label">插件名称</label>
            <div class="form-input"><?php echo e($plugin['name']); ?></div>
        </div>
        <div class="form-item">
            <label class="form-label">版本</label>
            <div class="form-input">v<?php echo e($plugin['version'] ?? '-'); ?></div>
        </div>
        <div class="form-item">
            <label class="form-label">简介</label>
            <div class="form-input"><?php echo e($plugin['description'] ?? '暂无简介'); ?></div>
        </div>
        <div class="form-item">
            <label class="form-label">配置说明</label>
            <div class="form-input">插件自身的配置项由插件开发者通过插件代码提供，此处为插件元信息展示页。</div>
        </div>
        <div class="form-actions">
            <a href="<?php echo admin_url('Plugin', 'index'); ?>" class="btn">返回应用中心</a>
        </div>
    </div>
</div>