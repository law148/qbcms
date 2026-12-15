<?php
/**
 * 动态内容表单视图（新增 / 编辑共用，字段驱动）
 *
 * 接收变量：
 * @var string $action    create 或 edit
 * @var string $modelName 模型标识
 * @var array  $modelDef  模型定义
 * @var array  $controls  字段表单描述（field => ['label','type','input','required','options','default',...]）
 * @var array  $row       编辑时内容行（已按字段类型 hydrate），新增时为空数组
 * @var array  $admin     管理员信息
 *
 * 说明：控件由字段类型（type）驱动自动生成，无需为每个内容类型写专用视图；
 *       提交字段名用 field[<字段名>]（多选为 field[<字段名>][]），与控制器 contentSave() 对齐。
 */

$errorMsg = input('error', '', 'get');

$modelTitle = isset($modelDef['title']) && $modelDef['title'] !== '' ? $modelDef['title'] : $modelName;
$rowId      = isset($row['id']) ? (int)$row['id'] : 0;
$isEdit     = ($action === 'edit');

$formAction = $isEdit
    ? admin_url('ContentModel', 'contentEdit', ['name' => $modelName, 'id' => $rowId])
    : admin_url('ContentModel', 'contentCreate', ['name' => $modelName]);

require_once __DIR__ . '/media.php';

/**
 * 取值：优先取行内值，新增态回落到字段默认值
 * @return mixed
 */
if (!function_exists('cf_field_value')) {
    function cf_field_value($fname, $ctrl, $row)
    {
        if (is_array($row) && array_key_exists($fname, $row)) {
            return $row[$fname];
        }
        return isset($ctrl['default']) ? $ctrl['default'] : '';
    }
}

/** 选项数组归一化为 [['value'=>..,'label'=>..], ...] */
if (!function_exists('cf_normalize_options')) {
    function cf_normalize_options($opts)
    {
        $out = [];
        if (!is_array($opts)) {
            return $out;
        }
        foreach ($opts as $item) {
            if (is_array($item)) {
                $value = isset($item['value']) ? (string)$item['value'] : '';
                $label = isset($item['label']) && $item['label'] !== '' ? (string)$item['label'] : $value;
            } else {
                $value = (string)$item;
                $label = (string)$item;
            }
            if ($value === '') {
                continue;
            }
            $out[] = ['value' => $value, 'label' => $label];
        }
        return $out;
    }
}

/** date/datetime/time 值归一化为对应原生控件的期望格式 */
if (!function_exists('cf_temporal_value')) {
    function cf_temporal_value($type, $value)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }
        if ($type === 'date') {
            return strlen($value) > 10 ? substr($value, 0, 10) : $value;
        }
        if ($type === 'time') {
            return strlen($value) > 8 ? substr($value, 0, 8) : $value;
        }
        // datetime-local：2026-10-26 18:55:00 -> 2026-10-26T18:55
        $value = str_replace(' ', 'T', $value);
        return strlen($value) > 16 ? substr($value, 0, 16) : $value;
    }
}

$editorFields = [];   // 需要初始化富文本编辑器的字段
$imageFields  = [];   // 使用 MediaPicker 的字段

if (!function_exists('cf_render_control')) {
    /**
     * 按字段类型渲染控件 HTML
     * @param string $fname
     * @param array  $ctrl
     * @param mixed  $value
     * @param array  $state  出参：收集含编辑器的字段等
     * @return string
     */
    function cf_render_control($fname, $ctrl, $value, &$state, $modelName = '')
    {
        $type    = isset($ctrl['type']) ? (string)$ctrl['type'] : 'text';
        $inputId = 'field_' . $fname;
        $reqAttr = !empty($ctrl['required']) ? ' required' : '';
        $ph      = '';
        $name    = 'field[' . $fname . ']';

        switch ($type) {
            case 'textarea':
                return '<textarea id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input cf-textarea" rows="5"'
                    . $reqAttr . '>' . e((string)$value) . '</textarea>';

            case 'editor':
                $state['editors'][] = $fname;
                return '<textarea id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input cf-editor" rows="10"'
                    . $reqAttr . '>' . e((string)$value) . '</textarea>';

            case 'json':
                if (is_array($value)) {
                    $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                }
                return '<textarea id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input cf-textarea cf-mono" rows="6"'
                    . ' placeholder="{&quot;key&quot;: &quot;value&quot;}">' . e((string)$value) . '</textarea>';

            case 'int':
            case 'bigint':
                return '<input type="number" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(is_array($value) ? '' : (string)$value) . '" step="1"' . $reqAttr . '>';

            case 'decimal':
                return '<input type="number" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(is_array($value) ? '' : (string)$value) . '" step="any"' . $reqAttr . '>';

            case 'bool':
                return '<label class="cf-switch"><input type="checkbox" name="' . e($name) . '" value="1"'
                    . (!empty($value) ? ' checked' : '') . '> <span>启用</span></label>';

            case 'date':
                return '<input type="date" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(cf_temporal_value('date', is_array($value) ? '' : $value)) . '"' . $reqAttr . '>';

            case 'datetime':
                return '<input type="datetime-local" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(cf_temporal_value('datetime', is_array($value) ? '' : $value)) . '"' . $reqAttr . '>';

            case 'time':
                return '<input type="time" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(cf_temporal_value('time', is_array($value) ? '' : $value)) . '"' . $reqAttr . '>';

            case 'select':
                $opts = cf_normalize_options(isset($ctrl['options']) ? $ctrl['options'] : []);
                if (empty($opts)) {
                    return '<input type="text" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                        . ' value="' . e(is_array($value) ? '' : (string)$value) . '"' . $reqAttr . '>';
                }
                $cur = is_array($value) ? '' : (string)$value;
                $html = '<select id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"' . $reqAttr . '>';
                $html .= '<option value="">请选择</option>';
                foreach ($opts as $o) {
                    $html .= '<option value="' . e($o['value']) . '"' . ($cur === $o['value'] ? ' selected' : '') . '>'
                        . e($o['label']) . '</option>';
                }
                $html .= '</select>';
                return $html;

            case 'radio':
                $opts = cf_normalize_options(isset($ctrl['options']) ? $ctrl['options'] : []);
                if (empty($opts)) {
                    return '<input type="text" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                        . ' value="' . e(is_array($value) ? '' : (string)$value) . '"' . $reqAttr . '>';
                }
                $cur = is_array($value) ? '' : (string)$value;
                $html = '<div class="cf-inline-opts">';
                foreach ($opts as $i => $o) {
                    $html .= '<label class="cf-opt"><input type="radio" name="' . e($name) . '" value="' . e($o['value']) . '"'
                        . ($cur === $o['value'] ? ' checked' : '') . ($reqAttr !== '' && $i === 0 ? ' required' : '') . '> '
                        . e($o['label']) . '</label>';
                }
                $html .= '</div>';
                return $html;

            case 'checkbox':
                $opts = cf_normalize_options(isset($ctrl['options']) ? $ctrl['options'] : []);
                if (empty($opts)) {
                    return '<input type="text" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                        . ' value="' . e(is_array($value) ? implode(',', array_map('strval', $value)) : (string)$value) . '"' . $reqAttr . '>';
                }
                $arr = is_array($value) ? array_map('strval', $value) : ($value === '' || $value === null ? [] : [(string)$value]);
                $html = '<div class="cf-inline-opts">';
                foreach ($opts as $o) {
                    $html .= '<label class="cf-opt"><input type="checkbox" name="' . e($name) . '[]" value="' . e($o['value']) . '"'
                        . (in_array($o['value'], $arr, true) ? ' checked' : '') . '> ' . e($o['label']) . '</label>';
                }
                $html .= '</div>';
                return $html;

            case 'image':
                $state['images'][] = $fname;
                $cur = is_array($value) ? '' : (string)$value;
                $previewId = $inputId . '_preview';
                $html  = '<div class="cf-img-field">';
                $html .= '<div class="cf-img-box" id="' . e($previewId) . '">';
                if ($cur !== '') {
                    $html .= '<img src="' . e($cur) . '" alt="">';
                } else {
                    $html .= '<span class="cf-img-empty">图片</span>';
                }
                $html .= '</div>';
                $html .= '<div class="cf-img-actions">';
                $html .= \qbcms\Core\MediaPicker::pickerMarkup($inputId, [
                    'browse_scope'    => 'content',
                    'preview_id'     => $previewId,
                    'subdir'         => 'image',
                    'button_text'    => '选择图片',
                    'button_class'   => 'btn-plain',
                    'with_browse'    => true,
                    'browse_text'    => '从文件库选择',
                    'browse_dir'     => 'image',
                    'clear_text'     => '清除',
                    'clear_class'    => 'btn-mini btn-danger-mini',
                    'placeholder'    => '<span class="cf-img-empty">图片</span>',
                ]);
                $html .= '</div>';
                $html .= '<input type="text" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input cf-img-url"'
                    . ' value="' . e($cur) . '" placeholder="也可直接粘贴图片地址">';
                $html .= '</div>';
                return $html;

            case 'images':
                $state['images'][] = $fname;
                $withCaption = !empty($ctrl['options']['with_caption']);
                $thumbWrapId = $inputId . '_thumbs';
                $callbackFn = 'qbmsImages_' . preg_replace('/[^A-Za-z0-9_]/', '', $fname);
                // 仅相册模型的图集字段写入 uploads/album/，其它模型与普通图片字段保持 uploads/image/
                $isAlbumModel = ($modelName === 'album');
                $uploadSubdir = $isAlbumModel ? 'album' : 'image';
                $browseDir    = $isAlbumModel ? '' : 'image';
                $items = [];
                if ($withCaption) {
                    $raw = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$value;
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $it) {
                            if (is_array($it) && !empty($it['image'])) {
                                $items[] = ['image' => (string)$it['image'], 'caption' => (string)($it['caption'] ?? '')];
                            }
                        }
                    } else {
                        // 兼容旧的逗号串：首次打开时按图给空说明
                        foreach (array_filter(array_map('trim', explode(',', $raw))) as $u) {
                            $items[] = ['image' => $u, 'caption' => ''];
                        }
                    }
                    $hiddenVal = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    $items = array_map(function ($u) {
                        return ['image' => $u, 'caption' => ''];
                    }, array_filter(array_map('trim', explode(',', is_array($value) ? implode(',', $value) : (string)$value))));
                    $hiddenVal = implode(',', array_map(function ($it) { return $it['image']; }, $items));
                }
                $html  = '<div class="cf-images-field' . ($withCaption ? ' with-caption' : '') . '" data-field="' . e($fname) . '" data-caption="' . ($withCaption ? '1' : '0') . '">';
                $html .= '<div class="cf-images-grid" id="' . e($thumbWrapId) . '">';
                foreach ($items as $idx => $it) {
                    if ($withCaption) {
                        $html .= '<div class="cf-images-item" draggable="true" data-url="' . e($it['image']) . '" data-index="' . $idx . '">'
                            . '<span class="cf-img-index">' . ($idx + 1) . '</span>'
                            . '<div class="cf-img-thumb"><img src="' . e($it['image']) . '" alt=""></div>'
                            . '<div class="cf-img-body">'
                            . '<div class="cf-img-name" title="' . e(basename($it['image'])) . '">' . e(basename($it['image'])) . '</div>'
                            . '<input type="text" class="cf-img-caption" maxlength="500" placeholder="图片标题（可留空）" value="' . e($it['caption']) . '">'
                            . '</div>'
                            . '<button type="button" class="cf-images-del cf-img-remove" title="删除这张">&times;</button>'
                            . '</div>';
                    } else {
                        $html .= '<div class="cf-images-item" data-url="' . e($it['image']) . '">'
                            . '<img src="' . e($it['image']) . '" alt="">'
                            . '<button type="button" class="cf-images-del" title="移除该图">&times;</button>'
                            . '</div>';
                    }
                }
                $html .= '</div>';
                $html .= '<div class="cf-img-actions">';
                $html .= \qbcms\Core\MediaPicker::pickerMarkup($inputId, [
                    'browse_scope' => 'content',
                    'preview_id'  => $thumbWrapId,
                    'subdir'      => $uploadSubdir,
                    'button_text' => '添加图片',
                    'button_class' => 'btn-plain',
                    'with_browse' => true,
                    'browse_text' => '从文件库选择',
                    'browse_dir'  => $browseDir,
                    'multiple'    => true,
                    'callback'    => $callbackFn,
                    'placeholder' => '',
                ]);
                $html .= '<button type="button" class="btn-mini btn-danger-mini cf-images-clear" data-target="' . e($inputId) . '">清空全部</button>';
                $html .= '</div>';
                $html .= '<input type="hidden" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-images-value"'
                    . ' data-caption="' . ($withCaption ? '1' : '0') . '" value="' . e($hiddenVal) . '">';
                $html .= '<p class="cf-images-tip">' . ($withCaption
                    ? '可批量上传或从文件库多选追加；每张图下方可填写图片标题，按住图片拖动可调整顺序，点右上角 × 可移除。'
                    : '可批量上传或从文件库多选追加，按添加顺序排列；点缩略图右上角 × 可单张移除。') . '</p>';
                $html .= '</div>';
                return $html;

            case 'file':
                return '<input type="text" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(is_array($value) ? '' : (string)$value) . '" placeholder="文件地址"' . $reqAttr . '>';

            case 'email':
                return '<input type="email" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(is_array($value) ? '' : (string)$value) . '"' . $reqAttr . '>';

            case 'url':
                return '<input type="url" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(is_array($value) ? '' : (string)$value) . '" placeholder="https://"' . $reqAttr . '>';

            case 'text':
            default:
                return '<input type="text" id="' . e($inputId) . '" name="' . e($name) . '" class="cf-input"'
                    . ' value="' . e(is_array($value) ? implode(',', array_map('strval', $value)) : (string)$value) . '"' . $reqAttr . '>';
        }
    }
}
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑' : '新增'; ?> · <?php echo e($modelTitle); ?></h2>
        <p class="page-desc">
            <?php echo $isEdit ? '修改后保存即生效。' : '填写后保存即写入该模型的数据表。'; ?>
            带 <span class="required">*</span> 的为必填字段。
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ContentModel', 'content', ['name' => $modelName]); ?>" class="btn-plain">返回列表</a>
    </div>
</div>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form" id="cfForm">
    <input type="hidden" name="name" value="<?php echo e($modelName); ?>">
    <?php if ($isEdit): ?>
    <input type="hidden" name="id" value="<?php echo (int)$rowId; ?>">
    <?php endif; ?>

    <div class="panel">
        <div class="panel-header"><h3><?php echo e($modelTitle); ?> 内容</h3></div>
        <div class="panel-body">
            <?php $cfTree = (isset($tree) && is_array($tree)) ? $tree : []; $cfCid = isset($selectedCid) ? (int)$selectedCid : 0; ?>
            <?php if (!empty($cfTree)): ?>
            <div class="cf-field">
                <label class="cf-label" for="field_category_id">所属栏目 <span class="required">*</span></label>
                <div class="cf-control">
                    <select id="field_category_id" name="category_id" class="cf-input" required>
                        <option value="">-- 请选择栏目 --</option>
                        <?php foreach ($cfTree as $cat): ?>
                        <option value="<?php echo (int)$cat['id']; ?>"<?php echo $cfCid === (int)$cat['id'] ? ' selected' : ''; ?>><?php echo e($cat['level_prefix'] . $cat['name'] . ((isset($cat['is_visible']) && (int)$cat['is_visible'] !== 1) ? '（导航隐藏）' : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <?php else: ?>
            <div class="cf-empty">当前模型尚未绑定栏目，请先到「栏目管理」新建或编辑栏目，并把「模型」设为「<?php echo e($modelTitle); ?>」。</div>
            <?php endif; ?>
            <?php
            $cfOpts       = (isset($modelDef['options']) && is_array($modelDef['options'])) ? $modelDef['options'] : [];
            $cfFeatureTop = !empty($cfOpts['feature_top']);
            $cfFeatureRec = !empty($cfOpts['feature_recommend']);
            ?>
            <?php if ($cfFeatureTop || $cfFeatureRec): ?>
            <div class="cf-field">
                <label class="cf-label">模型特性</label>
                <div class="cf-control">
                    <?php if ($cfFeatureTop): ?>
                    <label style="display:inline-block;margin-right:16px;font-weight:normal;">
                        <input type="checkbox" name="is_top" value="1" <?php echo (int)($row['is_top'] ?? 0) ? 'checked' : ''; ?>> 置顶
                    </label>
                    <?php endif; ?>
                    <?php if ($cfFeatureRec): ?>
                    <label style="display:inline-block;font-weight:normal;">
                        <input type="checkbox" name="is_recommend" value="1" <?php echo (int)($row['is_recommend'] ?? 0) ? 'checked' : ''; ?>> 推荐
                    </label>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php if (empty($controls)): ?>
            <div class="cf-empty">该模型尚未定义字段，请先到「模型设置」添加字段。</div>
            <?php else: ?>
                <?php $__cfState = ['editors' => [], 'images' => [], 'gallery' => []]; ?>
                <?php foreach ($controls as $fname => $ctrl): ?>
                <?php
                $ctype  = isset($ctrl['type']) ? (string)$ctrl['type'] : 'text';
                $clabel = isset($ctrl['label']) && $ctrl['label'] !== '' ? $ctrl['label'] : $fname;
                $creq   = !empty($ctrl['required']);
                $value  = cf_field_value($fname, $ctrl, $row);
                if ($ctype === 'images') { $__cfState['gallery'][] = $fname; }
                ?>
                <div class="cf-field">
                    <label class="cf-label" for="field_<?php echo e($fname); ?>">
                        <?php echo e($clabel); ?><?php if ($creq): ?> <span class="required">*</span><?php endif; ?>
                        <span class="cf-type-tag"><?php echo e($ctype); ?></span>
                    </label>
                    <div class="cf-control">
                        <?php echo cf_render_control($fname, $ctrl, $value, $__cfState, $modelName); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn-primary"><?php echo $isEdit ? '保存内容' : '创建内容'; ?></button>
        <a href="<?php echo admin_url('ContentModel', 'content', ['name' => $modelName]); ?>" class="btn-plain">取消返回</a>
    </div>
</form>

<?php $__cfEditors = isset($__cfState['editors']) ? $__cfState['editors'] : []; ?>
<?php $__cfImages  = isset($__cfState['images']) ? $__cfState['images'] : []; ?>

<?php if (!empty($__cfEditors)): ?>
<?php require __DIR__ . '/editor.php'; ?>
<?php editor_scripts(); ?>
<script>
<?php foreach ($__cfEditors as $__fname): ?>
<?php editor_init('#field_' . $__fname, ['height' => '400px'], 'field_' . $__fname); ?>
<?php endforeach; ?>
</script>
<?php endif; ?>

<?php if (!empty($__cfImages)): ?>
<script><?php echo \qbcms\Core\MediaPicker::pickerJS(); ?></script>
<?php endif; ?>

<?php $__cfGallery = isset($__cfState['gallery']) ? $__cfState['gallery'] : []; ?>
<?php if (!empty($__cfGallery)): ?>
<script>
(function () {
    function isCaptionMode(input) {
        return input.getAttribute('data-caption') === '1';
    }
    function normalizeItems(arr) {
        var out = [];
        (arr || []).forEach(function (it) {
            if (!it) { return; }
            var image = typeof it === 'string' ? it : (it.image || '');
            image = String(image || '').trim();
            if (!image) { return; }
            out.push({ image: image, caption: String((it && it.caption) || '') });
        });
        return out;
    }
    function parseItems(input) {
        var v = (input.value || '').trim();
        if (!v) { return []; }
        if (isCaptionMode(input)) {
            try {
                var arr = JSON.parse(v);
                if (Array.isArray(arr)) { return normalizeItems(arr); }
            } catch (e) { /* 旧格式：按逗号回退 */ }
        }
        return normalizeItems(v.split(',').map(function (s) { return s.trim(); }));
    }
    function syncInput(input, items) {
        if (isCaptionMode(input)) {
            input.value = JSON.stringify(items.map(function (it) {
                return { image: it.image, caption: it.caption || '' };
            }));
        } else {
            input.value = items.map(function (it) { return it.image; }).join(',');
        }
    }
    function renderGrid(wrap, input) {
        var items = parseItems(input);
        var capMode = isCaptionMode(input);
        wrap.innerHTML = '';
        items.forEach(function (it, idx) {
            var item = document.createElement('div');
            item.className = 'cf-images-item';
            item.setAttribute('data-url', it.image);
            item.setAttribute('data-index', String(idx));
            var img = document.createElement('img');
            img.src = it.image;
            img.alt = '';

            if (capMode) {
                item.setAttribute('draggable', 'true');
                var idxTag = document.createElement('span');
                idxTag.className = 'cf-img-index';
                idxTag.textContent = String(idx + 1);
                var thumb = document.createElement('div');
                thumb.className = 'cf-img-thumb';
                thumb.appendChild(img);

                var body = document.createElement('div');
                body.className = 'cf-img-body';
                var name = document.createElement('div');
                name.className = 'cf-img-name';
                name.title = String(it.image || '').split('/').pop();
                name.textContent = name.title;
                var cap = document.createElement('input');
                cap.type = 'text';
                cap.className = 'cf-img-caption';
                cap.maxLength = 500;
                cap.placeholder = '图片标题（可留空）';
                cap.value = it.caption || '';
                body.appendChild(name);
                body.appendChild(cap);

                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'cf-images-del cf-img-remove';
                remove.title = '删除这张';
                remove.textContent = '×';

                item.appendChild(idxTag);
                item.appendChild(thumb);
                item.appendChild(body);
                item.appendChild(remove);
            } else {
                item.appendChild(img);
                var del = document.createElement('button');
                del.type = 'button';
                del.className = 'cf-images-del';
                del.title = '移除该图';
                del.textContent = '×';
                item.appendChild(del);
            }
            wrap.appendChild(item);
        });
    }
    function bindField(fname) {
        var input = document.getElementById('field_' + fname);
        if (!input) { return; }
        var wrap = document.getElementById('field_' + fname + '_thumbs');
        if (!wrap) { return; }

        // 多选上传 / 文件库多选完成后回调：追加（去重），说明留空
        window['qbmsImages_' + fname] = function (urls) {
            if (!urls || !urls.length) { return; }
            var items = parseItems(input);
            var exists = {};
            items.forEach(function (it) { exists[it.image] = true; });
            urls.forEach(function (u) {
                u = String(u || '').trim();
                if (u && !exists[u]) { exists[u] = true; items.push({ image: u, caption: '' }); }
            });
            syncInput(input, items);
            renderGrid(wrap, input);
        };

        // 单张删除（事件委托）
        wrap.addEventListener('click', function (e) {
            if (!e.target.closest('.cf-images-del')) { return; }
            var item = e.target.closest('.cf-images-item');
            if (!item) { return; }
            var items = parseItems(input);
            var idx = parseInt(item.getAttribute('data-index'), 10);
            if (isNaN(idx) || idx < 0 || idx >= items.length) { return; }
            items.splice(idx, 1);
            syncInput(input, items);
            renderGrid(wrap, input);
        });

        // 标题输入：只同步隐藏域，不重绘，保持焦点
        wrap.addEventListener('input', function (e) {
            var cap = e.target.closest('.cf-img-caption');
            if (!cap) { return; }
            var item = cap.closest('.cf-images-item');
            var items = parseItems(input);
            var idx = parseInt(item.getAttribute('data-index'), 10);
            if (isNaN(idx) || idx < 0 || idx >= items.length) { return; }
            items[idx].caption = cap.value;
            syncInput(input, items);
        });

        // 拖拽排序：拖动期间只移动 DOM（避免重绘中断拖拽），松手后按 DOM 顺序重建隐藏域
        var dragEl = null;
        function commitOrder() {
            var items = parseItems(input);
            var els = wrap.querySelectorAll('.cf-images-item');
            if (els.length !== items.length) { return; }
            var ordered = [];
            for (var i = 0; i < els.length; i++) {
                var el = els[i];
                var capInput = el.querySelector('.cf-img-caption');
                ordered.push({
                    image: el.getAttribute('data-url') || '',
                    caption: capInput ? capInput.value : ''
                });
                el.setAttribute('data-index', String(i));
                var tag = el.querySelector('.cf-img-index');
                if (tag) { tag.textContent = String(i + 1); }
            }
            syncInput(input, ordered);
        }
        wrap.addEventListener('dragstart', function (e) {
            var item = e.target.closest('.cf-images-item[draggable="true"]');
            if (!item) { return; }
            dragEl = item;
            item.classList.add('cf-img-dragging');
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                try { e.dataTransfer.setData('text/plain', 'move'); } catch (err) {}
            }
        });
        wrap.addEventListener('dragover', function (e) {
            if (!dragEl) { return; }
            e.preventDefault();
            var target = e.target.closest('.cf-images-item[draggable="true"]');
            if (!target || target === dragEl) { return; }
            var rect = target.getBoundingClientRect();
            var after = (e.clientY - rect.top) > rect.height / 2;
            wrap.insertBefore(dragEl, after ? target.nextSibling : target);
        });
        wrap.addEventListener('drop', function (e) {
            if (dragEl) { e.preventDefault(); }
        });
        wrap.addEventListener('dragend', function () {
            if (!dragEl) { return; }
            dragEl.classList.remove('cf-img-dragging');
            dragEl = null;
            commitOrder();
        });

        var clearBtn = document.querySelector('.cf-images-clear[data-target="field_' + fname + '"]');
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                if (!confirm('确定清空本图集的全部图片？')) { return; }
                input.value = isCaptionMode(input) ? '[]' : '';
                renderGrid(wrap, input);
            });
        }
        renderGrid(wrap, input);
    }
    var fields = <?php echo json_encode(array_values($__cfGallery), JSON_UNESCAPED_UNICODE); ?>;
    function init() { fields.forEach(bindField); }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else { init(); }
})();
</script>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; line-height: 1.6; }
.page-header-right { display: flex; gap: 10px; align-items: center; }
.required { color: #ff4d4f; }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; border: none; cursor: pointer; background: #4A6CF7; color: #fff; text-decoration: none; }
.btn-primary:hover { background: #3b5de7; }
.btn-plain { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; border: 1px solid #ddd; background: #fff; color: #555; text-decoration: none; cursor: pointer; }
.btn-plain:hover { border-color: #4A6CF7; color: #4A6CF7; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; }
.panel-header { padding: 14px 16px; border-bottom: 1px solid #f0f0f0; }
.panel-header h3 { font-size: 15px; color: #333; font-weight: 500; }
.panel-body { padding: 18px 16px; }

.cf-field { display: flex; gap: 16px; margin-bottom: 18px; }
.cf-label { width: 140px; flex: none; padding-top: 8px; font-size: 13px; color: #555; text-align: right; }
.cf-type-tag { display: inline-block; margin-left: 4px; padding: 0 6px; font-size: 11px; line-height: 1.7; border-radius: 3px; background: #f0f4ff; color: #8ba0d8; }
.cf-control { flex: 1; min-width: 0; }

.cf-input { width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 14px; border: 1px solid #ddd; border-radius: 4px; background: #fff; }
.cf-textarea { resize: vertical; line-height: 1.5; }
.cf-mono { font-family: Consolas, Monaco, monospace; font-size: 13px; }

.cf-switch { display: inline-flex; align-items: center; gap: 6px; font-size: 14px; color: #333; }
.cf-inline-opts { display: flex; flex-wrap: wrap; gap: 6px 18px; padding-top: 4px; }
.cf-opt { display: inline-flex; align-items: center; gap: 5px; font-size: 14px; color: #333; }

.cf-img-field { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; }
.cf-img-box { width: 160px; height: 120px; border: 1px solid #e0e0e0; border-radius: 4px; background: #fafafa; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.cf-img-box img { max-width: 100%; max-height: 100%; object-fit: contain; }
.cf-img-empty { color: #bbb; font-size: 13px; }
.cf-img-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.cf-img-url { width: 100%; margin-top: 4px; }

/* 图集（多图）控件 */
.cf-images-field { width: 100%; }
.cf-images-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); gap: 10px; margin-bottom: 10px; }
.cf-images-item { position: relative; border: 1px solid #e0e0e0; border-radius: 4px; background: #fafafa; overflow: hidden; aspect-ratio: 1 / 1; }
.cf-images-item img { width: 100%; height: 100%; object-fit: cover; display: block; }
.cf-images-del { position: absolute; top: 4px; right: 4px; width: 22px; height: 22px; line-height: 20px; text-align: center; border: none; border-radius: 50%; background: rgba(0,0,0,.55); color: #fff; font-size: 15px; cursor: pointer; padding: 0; }
.cf-images-del:hover { background: #ff4d4f; }
.cf-images-tip { margin-top: 8px; font-size: 12px; color: #999; line-height: 1.6; }
/* 图集（开启每图配说明）：一行 4 张，窄屏 3 / 2 张；图下显示图片名与标题输入；拖拽排序 */
.cf-images-field.with-caption .cf-images-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.cf-images-field.with-caption .cf-images-item {
    position: relative; display: block; aspect-ratio: auto;
    padding: 8px; border: 1px solid #ececec; border-radius: 8px; background: #fafafa;
    cursor: grab; overflow: visible;
}
.cf-images-field.with-caption .cf-images-item.cf-img-dragging { opacity: .5; outline: 2px dashed #4A6CF7; cursor: grabbing; }
.cf-img-thumb { aspect-ratio: 4 / 3; border-radius: 6px; overflow: hidden; background: #f0f0f0; }
.cf-img-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.cf-img-index {
    position: absolute; left: 14px; top: 14px; z-index: 1;
    min-width: 20px; padding: 0 6px; line-height: 20px; text-align: center;
    border-radius: 10px; background: rgba(0,0,0,.55); color: #fff; font-size: 12px; font-weight: 600;
}
.cf-img-body { margin-top: 8px; display: flex; flex-direction: column; gap: 6px; }
.cf-img-name { font-size: 12px; color: #888; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cf-img-caption {
    width: 100%; box-sizing: border-box; padding: 6px 8px;
    border: 1px solid #ddd; border-radius: 6px; font-size: 12px; line-height: 1.6; font-family: inherit;
}
.cf-img-caption:focus { border-color: #4A6CF7; outline: none; box-shadow: 0 0 0 2px rgba(74,108,247,.1); }
.cf-images-field.with-caption .cf-img-remove {
    position: absolute; top: 12px; right: 12px; width: 24px; height: 24px; line-height: 22px;
    padding: 0; border: none; border-radius: 50%; background: rgba(0,0,0,.55); color: #fff;
    font-size: 15px; cursor: pointer;
}
.cf-images-field.with-caption .cf-img-remove:hover { background: #ff4d4f; }
@media (max-width: 1200px) { .cf-images-field.with-caption .cf-images-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 900px) { .cf-images-field.with-caption .cf-images-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px) { .cf-images-field.with-caption .cf-images-grid { grid-template-columns: 1fr; } }

.cf-empty { padding: 24px; text-align: center; color: #999; font-size: 13px; border: 1px dashed #e0e0e0; border-radius: 4px; }

.form-actions { display: flex; gap: 10px; align-items: center; padding-bottom: 30px; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid #ddd; color: #555; background: #fff; cursor: pointer; text-decoration: none; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }
</style>