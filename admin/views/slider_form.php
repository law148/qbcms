<?php
/**
 * 轮播图添加/编辑表单视图
 *
 * @var array  $slider
 * @var array  $items
 * @var array  $categories
 * @var bool   $isEdit
 * @var array  $admin
 */
$title = $isEdit ? '编辑轮播' : '添加轮播';
$sliderType = $slider['type'] ?? 'custom';
$config = $slider['config'] ?? [];
$isCustom = $sliderType === 'custom';

/**
 * 生成一行图片选择入口（MediaPicker：本地选择 + 上传 + 文件库浏览）
 * 替代原 KindEditor imageDialog / filemanagerDialog 弹窗。
 *
 * @param int|string $index   行序号（动态新增行模板传 __IDX__）
 * @param bool       $isTemplate 是否生成模板（仅用于 JS 动态新增行）
 * @return string
 */
$mkPicker = function ($index, $isTemplate = false) {
    $idx = $isTemplate ? '__IDX__' : (string)$index;
    return \qbcms\Core\MediaPicker::pickerMarkup('slider-img-' . $idx, [
        'browse_scope'  => 'content',
        'preview_id'   => 'slider-prev-' . $idx,
        'button_text'  => '上传',
        'button_class' => 'btn btn-sm',
        'subdir'       => 'image',
        'watermark'    => false,
        'with_browse'  => true,
        'browse_text'  => '文件库',
        'browse_dir'   => 'image',
    ]);
};
$pickerTpl = $mkPicker(0, true);
?>
<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $title; ?></h2>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Slider'); ?>" class="btn btn-secondary">&larr; 返回列表</a>
    </div>
</div>

<div class="panel">
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Slider', 'save'); ?>" id="sliderForm" class="admin-form">
            <input type="hidden" name="id" value="<?php echo (int)($slider['id'] ?? 0); ?>">

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label for="sname">轮播名称 <span class="required">*</span></label>
                    <input type="text" id="sname" name="name" value="<?php echo e($slider['name'] ?? ''); ?>" required maxlength="50" placeholder="如：首页Banner">
                    <p class="field-hint">前台标签调用：<br>
                        <code>{qbcms:slider name="<?php echo e($slider['name'] ?? '轮播名称'); ?>"}</code><br>
                        <code>{qbcms:slider id="<?php echo (int)($slider['id'] ?? 1); ?>"}</code>
                    </p>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label for="stype">轮播类型</label>
                    <select id="stype" name="type" onchange="toggleType(this.value)">
                        <option value="custom" <?php echo $isCustom ? 'selected' : ''; ?>>独立轮播</option>
                        <option value="article" <?php echo !$isCustom ? 'selected' : ''; ?>>文章轮播</option>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label for="swidth">宽度 (px)</label>
                    <input type="number" id="swidth" name="width" value="<?php echo (int)($slider['width'] ?? 0); ?>" min="0" placeholder="0=自适应">
                </div>
                <div class="form-group" style="flex: 1;">
                    <label for="sheight">高度 (px) <span class="required">*</span></label>
                    <input type="number" id="sheight" name="height" value="<?php echo (int)($slider['height'] ?? 400); ?>" required min="50" max="2000">
                </div>
                <div class="form-group" style="flex: 1;">
                    <label for="snum">数量上限</label>
                    <input type="number" id="snum" name="num" value="<?php echo (int)($slider['num'] ?? 5); ?>" min="1" max="20">
                    <p class="field-hint">独立轮播：实际添加几张就显示几张（不超过上限）；文章轮播：截取文章数量</p>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group" style="flex: 1;">
                    <label for="seffect">切换效果</label>
                    <select id="seffect" name="effect">
                        <option value="slide" <?php echo ($slider['effect'] ?? 'slide') === 'slide' ? 'selected' : ''; ?>>滑动</option>
                        <option value="fade" <?php echo ($slider['effect'] ?? '') === 'fade' ? 'selected' : ''; ?>>淡入淡出</option>
                        <option value="cube" <?php echo ($slider['effect'] ?? '') === 'cube' ? 'selected' : ''; ?>>立方体</option>
                    </select>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label for="sautoplay">自动播放</label>
                    <select id="sautoplay" name="autoplay">
                        <option value="1" <?php echo (($slider['autoplay'] ?? 1) == 1) ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo (($slider['autoplay'] ?? 1) == 0) ? 'selected' : ''; ?>>禁用</option>
                    </select>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label for="sstatus">状态</label>
                    <select id="sstatus" name="status">
                        <option value="1" <?php echo (($slider['status'] ?? 1) == 1) ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo (($slider['status'] ?? 1) == 0) ? 'selected' : ''; ?>>停用</option>
                    </select>
                </div>
            </div>

            <!-- ===== 独立轮播：图片列表 ===== -->
            <div id="customPanel" class="panel" style="<?php echo $isCustom ? '' : 'display:none;'; ?> margin-top: 20px;">
                <div class="panel-header">轮播图片</div>
                <div class="panel-body">
                    <p class="field-hint">点击下方按钮添加图片，最多 <?php echo (int)($slider['num'] ?? 5); ?> 张</p>
                    <div id="sliderItems" style="margin-top: 10px;">
                        <?php if (!empty($items)): ?>
                        <?php foreach ($items as $index => $item): ?>
                        <div class="slider-item-row" style="display:flex;gap:8px;align-items:flex-end;margin-bottom:10px;padding:10px;border:1px dashed #ddd;border-radius:4px;">
                            <div style="flex:1.5;">
                                <label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">图片地址</label>
                                <div style="display:flex;gap:4px;align-items:center;">
                                    <input type="text" id="slider-img-<?php echo $index; ?>" name="items[<?php echo $index; ?>][image]" value="<?php echo e($item['image'] ?? ''); ?>" class="input-full" placeholder="图片URL" style="flex:1;min-width:120px;" onchange="sliderPreview(this)">
                                    <?php echo $mkPicker($index); ?>
                                </div>
                                <div class="slider-thumb" id="slider-prev-<?php echo $index; ?>" style="margin-top:4px;">
                                    <?php if (!empty($item['image'])): ?>
                                    <img src="<?php echo e($item['image']); ?>" alt="">
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div style="flex:1;">
                                <label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">标题（可选）</label>
                                <input type="text" name="items[<?php echo $index; ?>][title]" value="<?php echo e($item['title'] ?? ''); ?>" class="input-full" placeholder="显示标题" style="width:100%;">
                            </div>
                            <div style="flex:1;">
                                <label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">跳转链接</label>
                                <input type="text" name="items[<?php echo $index; ?>][link]" value="<?php echo e($item['link'] ?? ''); ?>" class="input-full" placeholder="https://..." style="width:100%;">
                            </div>
                            <div style="width:80px;">
                                <label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">排序</label>
                                <input type="number" name="items[<?php echo $index; ?>][sort_order]" value="<?php echo (int)($item['sort_order'] ?? $index); ?>" style="width:60px;">
                            </div>
                            <button type="button" class="btn btn-sm btn-danger" onclick="this.closest('.slider-item-row').remove()">删除</button>
                        </div>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <button type="button" class="btn btn-secondary" onclick="addSliderItem()" style="margin-top:10px;">+ 添加图片</button>
                </div>
            </div>

            <!-- ===== 文章轮播：栏目筛选 ===== -->
            <div id="articlePanel" class="panel" style="<?php echo !$isCustom ? '' : 'display:none;'; ?> margin-top: 20px;">
                <div class="panel-header">文章筛选</div>
                <div class="panel-body">
                    <div class="form-group">
                        <label style="display:block;margin-bottom:8px;">选择栏目（可多选）</label>
                        <div style="max-height:200px;overflow-y:auto;border:1px solid #ddd;border-radius:4px;padding:10px;">
                            <label style="display:block;margin-bottom:4px;font-size:13px;">
                                <input type="checkbox" name="cids[]" value="0" <?php echo in_array(0, (array)($config['cids'] ?? [])) ? 'checked' : ''; ?>> 全部栏目
                            </label>
                            <?php foreach ($categories as $cat): ?>
                            <label style="display:block;margin-bottom:4px;font-size:13px;<?php echo strpos($cat['name'], '└') !== false ? 'padding-left:20px;' : ''; ?>">
                                <input type="checkbox" name="cids[]" value="<?php echo (int)$cat['id']; ?>" <?php echo in_array((int)$cat['id'], (array)($config['cids'] ?? [])) ? 'checked' : ''; ?>>
                                <?php echo e($cat['name']); ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="field-hint">不选则默认全部栏目</p>
                    </div>

                    <div class="form-row" style="margin-top:15px;">
                        <div class="form-group" style="flex: 1;">
                            <label for="afilter">文章属性</label>
                            <select id="afilter" name="filter">
                                <option value="all" <?php echo ($config['filter'] ?? 'all') === 'all' ? 'selected' : ''; ?>>全部文章</option>
                                <option value="recommend" <?php echo ($config['filter'] ?? '') === 'recommend' ? 'selected' : ''; ?>>推荐文章</option>
                                <option value="top" <?php echo ($config['filter'] ?? '') === 'top' ? 'selected' : ''; ?>>置顶文章</option>
                            </select>
                        </div>
                        <div class="form-group" style="flex: 1;">
                            <label for="aorder">排序方式</label>
                            <select id="aorder" name="order">
                                <option value="time" <?php echo ($config['order'] ?? 'time') === 'time' ? 'selected' : ''; ?>>发布时间</option>
                                <option value="hits" <?php echo ($config['order'] ?? '') === 'hits' ? 'selected' : ''; ?>>点击量</option>
                                <option value="rand" <?php echo ($config['order'] ?? '') === 'rand' ? 'selected' : ''; ?>>随机</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <div class="form-actions" style="margin-top: 20px;">
                <button type="submit" class="btn btn-primary">保存</button>
                <a href="<?php echo admin_url('Slider'); ?>" class="btn btn-secondary">取消</a>
            </div>
        </form>
    </div>
</div>

<style>
.slider-item-row { display: flex; gap: 8px; align-items: flex-end; margin-bottom: 10px; padding: 10px; border: 1px dashed #ddd; border-radius: 4px; }
.slider-item-row input[type="text"], .slider-item-row input[type="number"] { padding: 6px 8px; border: 1px solid #ddd; border-radius: 3px; font-size: 13px; }
.panel-header { padding: 10px 15px; background: #f8f9fa; border-bottom: 1px solid #eee; font-weight: 600; font-size: 14px; }
.slider-thumb img { max-height: 60px; border-radius: 3px; border: 1px solid #eee; }
</style>

<script><?php echo \qbcms\Core\MediaPicker::pickerJS(); ?></script>
<script>
var itemIndex = <?php echo count($items); ?>;
var maxItems = <?php echo (int)($slider['num'] ?? 5); ?>;
var sliderPickerTpl = <?php echo json_encode($pickerTpl, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function toggleType(type) {
    document.getElementById('customPanel').style.display = (type === 'custom') ? 'block' : 'none';
    document.getElementById('articlePanel').style.display = (type === 'article') ? 'block' : 'none';
}

function addSliderItem() {
    var container = document.getElementById('sliderItems');
    if (container.querySelectorAll('.slider-item-row').length >= maxItems) {
        alert('最多添加 ' + maxItems + ' 张图片');
        return;
    }
    var div = document.createElement('div');
    div.className = 'slider-item-row';
    div.innerHTML = '<div style="flex:1.5;"><label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">图片地址</label>' +
        '<div style="display:flex;gap:4px;align-items:center;">' +
        '<input type="text" id="slider-img-' + itemIndex + '" name="items[' + itemIndex + '][image]" class="input-full" placeholder="图片URL" style="flex:1;min-width:120px;" onchange="sliderPreview(this)">' +
        sliderPickerTpl.replace(/__IDX__/g, itemIndex) +
        '</div>' +
        '<div class="slider-thumb" id="slider-prev-' + itemIndex + '" style="margin-top:4px;"></div></div>' +
        '<div style="flex:1;"><label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">标题（可选）</label>' +
        '<input type="text" name="items[' + itemIndex + '][title]" class="input-full" placeholder="显示标题" style="width:100%;"></div>' +
        '<div style="flex:1;"><label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">跳转链接</label>' +
        '<input type="text" name="items[' + itemIndex + '][link]" class="input-full" placeholder="https://..." style="width:100%;"></div>' +
        '<div style="width:80px;"><label style="font-size:12px;color:#666;margin-bottom:4px;display:block;">排序</label>' +
        '<input type="number" name="items[' + itemIndex + '][sort_order]" value="' + itemIndex + '" style="width:60px;"></div>' +
        '<button type="button" class="btn btn-sm btn-danger" onclick="this.closest(\'.slider-item-row\').remove()">删除</button>';
    container.appendChild(div);
    // 动态新增的 MediaPicker 需要重新绑定（bind 幂等，可重复调用）
    if (typeof window.qbcmsMediaPickerRefresh === 'function') { window.qbcmsMediaPickerRefresh(); }
    itemIndex++;
}

function sliderPreview(input) {
    var row = input.closest('.slider-item-row');
    if (!row) return;
    var thumbDiv = row.querySelector('.slider-thumb');
    if (!thumbDiv) return;
    thumbDiv.innerHTML = input.value ? '<img src="' + input.value + '" alt="">' : '';
}
</script>