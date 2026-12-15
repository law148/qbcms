<?php
/**
 * 内容模型表单视图（新建 / 编辑共用）
 *
 * 接收变量：
 * @var string $action     create 或 edit
 * @var array  $model      编辑时为模型定义，新建时为空数组
 * @var array  $fields     字段定义集合（fname => 定义），新建时为空数组
 * @var array  $fieldTypes 字段类型白名单（Manifest::fieldTypes()）
 * @var array  $admin      管理员信息
 *
 * 说明：模型标识与数据表名创建后不可更改（避免与已写入数据脱节），编辑态只读展示；
 *       移除某个字段只会把 model_fields.status 置 0 停用，历史列与数据不会丢失。
 */

$errorMsg = input('error', '', 'get');

$modelName  = isset($model['name']) ? (string)$model['name'] : '';
$modelTitle = isset($model['title']) ? (string)$model['title'] : '';
$modelTable = isset($model['table']) ? (string)$model['table'] : '';
$modelDesc  = isset($model['description']) ? (string)$model['description'] : '';
$modelStat  = isset($model['status']) ? (int)$model['status'] : 1;
$modelSort  = isset($model['sort_order']) ? (int)$model['sort_order'] : 0;

$modelOpts     = (isset($model['options']) && is_array($model['options'])) ? $model['options'] : [];
$modelUrlMode  = isset($modelOpts['url_mode']) ? strtolower(trim((string)$modelOpts['url_mode'])) : 'prefix';
if ($modelUrlMode !== 'category') {
    $modelUrlMode = 'prefix';
}
$modelUrlPrefix = isset($modelOpts['url_prefix']) ? (string)$modelOpts['url_prefix'] : '';
if ($modelUrlPrefix === '') {
    $modelUrlPrefix = $modelName;
}

// 模型能力开关（声明式能力表驱动）：列型能力写入 options JSON 并由 DDL 补物理列；
// 门控型能力不建列，由前台渲染、受理端与读取端共同消费。渲染逻辑见下方「模型能力」区块。

$isEdit    = ($action === 'edit');
// 系统内置模型：模型级信息（标识/表名/名称/状态/排序/URL）由系统维护、只读；
// 页面仅用于「字段管理」——内置字段锁定、自定义字段可扩展。
$isBuiltin = !empty($model['is_system']);

// 常用模型预设（仅新建时由控制器传入）：presetLocked 为真表示标识/表名/URL 前缀固定
$presets         = (isset($presets) && is_array($presets)) ? $presets : [];
$presetKey       = isset($presetKey) ? (string)$presetKey : '';
$presetLocked    = !empty($presetLocked);
$existingPresets = (isset($existingPresets) && is_array($existingPresets)) ? $existingPresets : [];

$formAction = ($action === 'edit')
    ? admin_url('ContentModel', 'edit', ['name' => $modelName])
    : admin_url('ContentModel', 'create');

/** 选项数组 → 每行「值|标签」文本 */
if (!function_exists('cmf_options_text')) {
    function cmf_options_text($opts)
    {
        if (!is_array($opts) || empty($opts)) {
            return '';
        }
        $lines = [];
        foreach ($opts as $item) {
            if (!is_array($item)) {
                $lines[] = (string)$item;
                continue;
            }
            $value = isset($item['value']) ? (string)$item['value'] : '';
            $label = isset($item['label']) ? (string)$item['label'] : '';
            if ($value === '') {
                continue;
            }
            $lines[] = ($label === '' || $label === $value) ? $value : ($value . '|' . $label);
        }
        return implode("\n", $lines);
    }
}

// 字段类型 → JS 元信息（标签 + 是否带长度 + 是否带选项）
$jsTypes = [];
foreach ($fieldTypes as $tName => $tDef) {
    $jsTypes[$tName] = [
        'label'      => isset($tDef['label']) ? (string)$tDef['label'] : $tName,
        'has_length' => !empty($tDef['has_length']),
        'has_options' => in_array($tName, ['select', 'radio', 'checkbox'], true),
    ];
}
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php
            if ($isBuiltin) {
                echo '字段管理：' . e($modelTitle);
            } else {
                echo $action === 'edit' ? '编辑内容模型' : '新建内容模型';
            }
        ?></h2>
        <p class="page-desc">
            <?php if ($isBuiltin): ?>
                系统内置模型：内置字段不可删除、不可改字段名与类型（仅可调整显示名、必填、可搜索、排序）；可新增自定义字段，自定义字段可增可改可删。
            <?php elseif ($action === 'edit'): ?>
                调整模型名称、字段定义；数据表结构只会新增字段列，已移除字段仅停用、不删除历史数据。
            <?php else: ?>
                定义模型标识与字段后，系统会自动创建数据表，随后即可零代码增删改查其内容。
            <?php endif; ?>
            <?php if (!$isBuiltin): ?>
            <br>填写顺序：① 基本信息 → ② 字段定义 → ③ 前台投稿 → ④ 模型能力 → ⑤ 字段的登录可见性。
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ContentModel'); ?>" class="btn-plain">返回列表</a>
    </div>
</div>

<?php if (!$isEdit && !empty($presets)): ?>
<div class="panel">
    <div class="panel-header"><h3>从常用模型开始</h3></div>
    <div class="panel-body">
        <p class="panel-tip">
            选择常用模型可自动填入模型信息、能力开关与字段；套用后模型标识、数据表名与 URL 前缀随标识生成，其余内容与字段可修改、删除或继续新增。
            <?php if ($presetKey !== '' && isset($presets[$presetKey])): ?>
            <br>当前已套用：<strong><?php echo e($presets[$presetKey]['title']); ?></strong>
            <?php endif; ?>
        </p>
        <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:10px;">
            <a class="btn-plain" href="<?php echo admin_url('ContentModel', 'create'); ?>"
               style="<?php echo $presetKey === '' ? 'border-color:#4A6CF7;color:#4A6CF7;' : ''; ?>">新建（空白）</a>
            <?php foreach ($presets as $pk => $pv): ?>
                <?php if (!empty($existingPresets[$pk])): ?>
                <span class="btn-plain" style="opacity:.45;cursor:not-allowed;"
                      title="该模型已存在，可直接在模型列表中编辑"><?php echo e($pv['title']); ?>（已存在）</span>
                <?php else: ?>
                <a class="btn-plain" href="<?php echo admin_url('ContentModel', 'create', ['preset' => $pk]); ?>"
                   style="<?php echo $presetKey === $pk ? 'border-color:#4A6CF7;color:#4A6CF7;' : ''; ?>"><?php echo e($pv['title']); ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form" id="cmForm">
    <input type="hidden" name="action" value="<?php echo e($action); ?>">
    <input type="hidden" name="preset" value="<?php echo e($presetLocked ? $presetKey : ''); ?>">
    <input type="hidden" name="field_confirm" value="0" id="cmFieldConfirm">

    <div class="panel">
        <div class="panel-header"><h3>1 · 基本信息</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <div class="form-group">
                    <label>模型标识 <span class="required">*</span></label>
                    <?php if ($action === 'edit'): ?>
                    <input type="text" name="name" value="<?php echo e($modelName); ?>" readonly>
                    <div class="hint">模型标识创建后不可更改</div>
<?php else: ?>
                    <?php if ($presetLocked): ?>
                    <input type="text" name="preset_name" value="<?php echo e($presetKey); ?>"
                           required pattern="[a-z][a-z0-9_]{0,63}">
                    <div class="hint">
                        已套用常用模型，默认使用预设标识 <code><?php echo e($presetKey); ?></code>；
                        改成 <code>product2</code>、<code>en_product</code> 等即可克隆一套独立模型，
                        字段与列表/详情模板会一并复制，表名与 URL 前缀随新标识。
                    </div>
                    <?php else: ?>
                    <input type="text" name="name" value="<?php echo e($modelName); ?>"
                           placeholder="如 product、job、case" required pattern="[a-z][a-z0-9_]{0,63}">
                    <div class="hint">小写字母开头，可含小写字母、数字与下划线，最长 64 位；将同时作为默认数据表名</div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label>模型名称 <span class="required">*</span></label>
                    <?php if ($isBuiltin): ?>
                    <input type="text" value="<?php echo e($modelTitle); ?>" readonly>
                    <input type="hidden" name="title" value="<?php echo e($modelTitle); ?>">
                    <div class="hint">系统内置模型名称由系统维护，不可更改</div>
                    <?php else: ?>
                    <input type="text" name="title" value="<?php echo e($modelTitle); ?>"
                           placeholder="如 产品、招聘岗位" required>
                    <div class="hint">显示在后台菜单与页面标题中的中文名称</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>数据表名</label>
                    <?php if ($action === 'edit'): ?>
                    <input type="text" value="<?php echo e($modelTable); ?>" readonly>
                    <input type="hidden" name="table" value="<?php echo e($modelTable); ?>">
                    <div class="hint">数据表名创建后不可更改</div>
<?php else: ?>
                    <input type="text" name="table" value="<?php echo e($modelTable); ?>"
                           placeholder="留空则与模型标识相同" pattern="[a-z][a-z0-9_]{0,62}"
                           <?php echo $presetLocked ? 'readonly' : ''; ?>>
                    <div class="hint">留空时自动使用模型标识；系统会自动加上站点表前缀</div>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label>状态</label>
                    <?php if ($isBuiltin): ?>
                    <input type="text" value="<?php echo $modelStat === 1 ? '启用' : '停用'; ?>" readonly>
                    <input type="hidden" name="status" value="<?php echo (int)$modelStat; ?>">
                    <div class="hint">系统内置模型状态由系统维护，不可更改</div>
                    <?php else: ?>
                    <select name="status">
                        <option value="1" <?php echo $modelStat === 1 ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo $modelStat === 0 ? 'selected' : ''; ?>>停用</option>
                    </select>
                    <div class="hint">停用后模型定义仍保留，但不参与前台输出</div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$isBuiltin): ?>
            <div class="form-row">
                <div class="form-group">
                    <label>排序</label>
                    <input type="number" name="sort_order" value="<?php echo (int)$modelSort; ?>" min="0" step="1">
                    <div class="hint">数值越小越靠前</div>
                </div>
                <div class="form-group">
                    <label>模型说明</label>
                    <input type="text" name="description" value="<?php echo e($modelDesc); ?>" maxlength="500"
                           placeholder="选填，用于说明该模型的用途">
                    <div class="hint">仅在模型列表与编辑页展示</div>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
<label>访问方式</label>
                    <?php if ($presetLocked): ?>
                    <input type="text" value="独立前缀" readonly>
                    <input type="hidden" name="url_mode" value="prefix">
                    <?php else: ?>
                    <select name="url_mode" id="cmUrlMode">
                        <option value="prefix" <?php echo $modelUrlMode === 'prefix' ? 'selected' : ''; ?>>独立前缀</option>
                        <option value="category" <?php echo $modelUrlMode === 'category' ? 'selected' : ''; ?>>跟随栏目别名</option>
                    </select>
                    <?php endif; ?>
                    <div class="hint">独立前缀：以固定前缀直达，如 /product/；跟随栏目别名：使用所绑定栏目的别名，如 /products/</div>
                </div>
                <div class="form-group">
<label>URL 前缀</label>
                    <input type="text" name="url_prefix" id="cmUrlPrefix" value="<?php echo e($modelUrlPrefix); ?>"
                           placeholder="留空则与模型标识相同" pattern="[a-z][a-z0-9-]{0,62}"
                           <?php echo $presetLocked ? 'readonly' : ''; ?>>
                    <div class="hint">仅「独立前缀」模式生效；小写字母开头，可含小写字母、数字与连字符，不得与系统保留地址或现有栏目别名冲突</div>
                </div>
            </div>

            <?php endif; ?>


            <?php if ($isBuiltin): ?>
            <div class="hint">系统内置模型的标识、表名、名称、状态、排序与访问方式均由系统维护；本页仅管理字段。</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-header">
            <h3>2 · 字段定义</h3>
            <p class="panel-tip">
                <?php if ($isBuiltin): ?>
                    系统内置字段（带「系统内置字段」标记）不可删除、不可改字段名与类型，仅可调整显示名、必填、可搜索、排序与默认值；下方可新增自定义字段，自定义字段可增可改可删，删除前若已有数据会要求二次确认。
                <?php else: ?>
                    字段名同时作为数据表列名，创建后不可改名；删除行只会停用该字段，历史数据不受影响。
                <?php endif; ?>
            </p>
        </div>
        <div class="panel-body">
            <div class="cm-field-wrap">
                <table class="cm-field-table">
                    <thead>
                        <tr>
                            <th style="width: 150px;">字段名</th>
                            <th style="width: 140px;">显示名称</th>
                            <th style="width: 130px;">类型</th>
                            <th style="width: 100px;">长度</th>
                            <th style="width: 60px;" class="cm-center">必填</th>
                            <th style="width: 110px;">索引</th>
                            <th style="width: 130px;">默认值</th>
                            <th style="width: 190px;">选项</th>
<th style="width: 70px;" class="cm-center">可搜索</th>
                            <th style="width: 76px;" class="cm-center">排序</th>
                            <th style="width: 70px;" class="cm-center">操作</th>
                        </tr>
                    </thead>
                    <tbody id="cmFieldBody">
                        <?php
                        $rowIndex = 0;
                        foreach ($fields as $fname => $fdef):
                            $fType    = isset($fdef['type']) ? (string)$fdef['type'] : 'text';
                            if (!isset($jsTypes[$fType])) {
                                $fType = 'text';
                            }
                            $fLabel   = isset($fdef['label']) ? (string)$fdef['label'] : $fname;
                            $fLength  = isset($fdef['length']) ? (int)$fdef['length'] : 0;
                            $fReq     = !empty($fdef['required']);
                            $fIndex   = isset($fdef['index']) ? (string)$fdef['index'] : '';
                            $fDefault = isset($fdef['default']) ? (string)$fdef['default'] : '';
                            $fOptions = isset($fdef['options']) ? $fdef['options'] : [];
                            $fSearch  = !empty($fdef['searchable']);
                            $hasLen   = !empty($jsTypes[$fType]['has_length']);
                            $hasOpt   = !empty($jsTypes[$fType]['has_options']);
                            $i        = $rowIndex++;
                            ?>
                        <?php
                        $fLocked  = !empty($fdef['locked']);        // 系统内置字段：不可删、不可改字段名与类型
                        $fLLocked = !empty($fdef['label_locked']);  // 连显示名也不可改（如文章 title / content）
                        ?>
                        <tr class="cm-field-row<?php echo $fLocked ? ' cm-locked' : ''; ?>">
                            <td>
                                <?php if ($fLocked): ?>
                                <input type="text" value="<?php echo e($fname); ?>" class="cm-in cm-name" readonly>
                                <input type="hidden" name="fields[<?php echo $i; ?>][name]" value="<?php echo e($fname); ?>">
                                <?php else: ?>
                                <input type="text" name="fields[<?php echo $i; ?>][name]"
                                       value="<?php echo e($fname); ?>" placeholder="如 sku" class="cm-in cm-name">
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($fLocked && $fLLocked): ?>
                                <input type="text" value="<?php echo e($fLabel); ?>" class="cm-in cm-label" readonly>
                                <?php else: ?>
                                <input type="text" name="fields[<?php echo $i; ?>][label]"
                                       value="<?php echo e($fLabel); ?>" placeholder="如 货号" class="cm-in cm-label">
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($fLocked): ?>
                                <select class="cm-in cm-type" disabled>
                                    <?php foreach ($fieldTypes as $tName => $tDef): ?>
                                    <option value="<?php echo e($tName); ?>" <?php echo $fType === $tName ? 'selected' : ''; ?>>
                                        <?php echo e(isset($tDef['label']) ? $tDef['label'] : $tName); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="hidden" name="fields[<?php echo $i; ?>][type]" value="<?php echo e($fType); ?>">
                                <?php else: ?>
                                <select name="fields[<?php echo $i; ?>][type]" class="cm-in cm-type">
                                    <?php foreach ($fieldTypes as $tName => $tDef): ?>
                                    <option value="<?php echo e($tName); ?>" <?php echo $fType === $tName ? 'selected' : ''; ?>>
                                        <?php echo e(isset($tDef['label']) ? $tDef['label'] : $tName); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($fLocked): ?>
                                <input type="text" value="<?php echo $hasLen && $fLength > 0 ? (int)$fLength : ''; ?>"
                                       class="cm-in cm-len" readonly>
                                <?php else: ?>
                                <input type="number" name="fields[<?php echo $i; ?>][length]"
                                       value="<?php echo $hasLen && $fLength > 0 ? (int)$fLength : ''; ?>"
                                       class="cm-in cm-len" min="0" step="1" placeholder="默认"
                                       <?php echo $hasLen ? '' : 'disabled'; ?>>
                                <?php endif; ?>
                            </td>
                            <td class="cm-center">
                                <input type="checkbox" name="fields[<?php echo $i; ?>][required]" value="1"
                                       <?php echo $fReq ? 'checked' : ''; ?>>
                            </td>
                            <td>
                                <?php if ($fLocked): ?>
                                <select class="cm-in" disabled>
                                    <option value="" <?php echo $fIndex === '' ? 'selected' : ''; ?>>无</option>
                                    <option value="index" <?php echo $fIndex === 'index' ? 'selected' : ''; ?>>普通索引</option>
                                    <option value="unique" <?php echo $fIndex === 'unique' ? 'selected' : ''; ?>>唯一索引</option>
                                </select>
                                <input type="hidden" name="fields[<?php echo $i; ?>][index]" value="<?php echo e($fIndex); ?>">
                                <?php else: ?>
                                <select name="fields[<?php echo $i; ?>][index]" class="cm-in">
                                    <option value="" <?php echo $fIndex === '' ? 'selected' : ''; ?>>无</option>
                                    <option value="index" <?php echo $fIndex === 'index' ? 'selected' : ''; ?>>普通索引</option>
                                    <option value="unique" <?php echo $fIndex === 'unique' ? 'selected' : ''; ?>>唯一索引</option>
                                </select>
                                <?php endif; ?>
                            </td>
                            <td>
                                <input type="text" name="fields[<?php echo $i; ?>][default]"
                                       value="<?php echo e($fDefault); ?>" class="cm-in" placeholder="选填">
                            </td>
                            <td>
                                <?php
                                $fCaption = is_array($fOptions) && !empty($fOptions['with_caption']);
                                $capStyle = $fType === 'images' ? '' : 'display:none;';
                                ?>
                                <?php if ($fLocked): ?>
                                <textarea class="cm-in cm-opts" rows="2" readonly><?php echo e(cmf_options_text($fOptions)); ?></textarea>
                                <?php if ($fType === 'images'): ?>
                                <input type="hidden" name="fields[<?php echo $i; ?>][with_caption]" value="<?php echo $fCaption ? '1' : '0'; ?>">
                                <span class="cm-withcap-note"><?php echo $fCaption ? '每图配说明已开启' : '每图配说明未开启'; ?></span>
                                <?php endif; ?>
                                <?php else: ?>
                                <textarea name="fields[<?php echo $i; ?>][options]" class="cm-in cm-opts" rows="2"
                                          placeholder="每行一项：值|标签"
                                          <?php echo $hasOpt ? '' : 'disabled'; ?>><?php echo e(cmf_options_text($fOptions)); ?></textarea>
                                <label class="cm-withcap" style="display:<?php echo $capStyle; ?>align-items:center;gap:4px;font-size:12px;color:#555;margin-top:4px;">
                                    <input type="checkbox" name="fields[<?php echo $i; ?>][with_caption]" value="1"
                                           <?php echo $fCaption ? 'checked' : ''; ?>>
                                    每图配说明
                                </label>
                                <?php endif; ?>
</td>
                            <td class="cm-center">
                                <input type="number" name="fields[<?php echo $i; ?>][sort_order]"
                                       value="<?php echo (int)(isset($fdef['sort_order']) ? $fdef['sort_order'] : 0); ?>"
                                       class="cm-in cm-sort" min="0" step="1" placeholder="0">
                            </td>
                            <td class="cm-center">
                                <input type="checkbox" name="fields[<?php echo $i; ?>][searchable]" value="1"
                                       <?php echo $fSearch ? 'checked' : ''; ?>>
                            </td>
                            <td class="cm-center">
                                <?php if ($fLocked): ?>
                                <span class="cm-lock-tip" title="系统内置字段，不可删除">系统内置字段</span>
                                <?php else: ?>
                                <button type="button" class="btn-mini btn-danger-mini cm-del">删除</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (empty($fields)): ?>
                <div class="cm-empty" id="cmEmpty">还没有字段，点击下方「+ 添加字段」开始定义。</div>
                <?php endif; ?>
            </div>

            <div class="cm-field-actions">
                <button type="button" class="btn-plain" id="cmAddField">+ 添加字段</button>
                <span class="cm-tip">常用字段：标题(text)、封面图(image)、介绍(editor)、排序(int) 等。</span>
            </div>
        </div>
    </div>

    <?php
    // 前台投稿开关：模型级配置，内置模型与自定义模型都可用
    $modelPostOn    = \qbcms\Core\ModelRegistry::instance()->allowsMemberPost($modelName);
    $isArticleModel = ($modelName === 'article');
    ?>
    <div class="panel">
        <div class="panel-header">
            <h3>3 · 前台投稿</h3>
            <p class="panel-tip">决定会员能否通过会员中心向本模型的栏目投稿；还需到「栏目管理」把对应栏目的「允许会员投稿」一并勾上。</p>
        </div>
        <div class="panel-body">
            <label style="display:block;font-weight:normal;">
                <input type="checkbox" name="member_post" value="1" id="cmMemberPost" <?php echo $modelPostOn ? 'checked' : ''; ?>>
                允许前台投稿（会员可按本模型字段向已开启投稿的栏目提交内容）
            </label>
            <p class="panel-tip" style="margin:6px 0 0 22px;">
                <?php if ($isArticleModel): ?>
                文章模型默认开启；关闭后文章栏目即使勾选「允许会员投稿」，会员投稿下拉也不会出现该栏目。
                <?php else: ?>
                本模型默认关闭。开启后会员端将按本模型字段生成投稿表单（图片/附件类字段不在会员表单中展示，需审核后由管理员补充）。
                <?php endif; ?>
            </p>
            <p id="cmMemberPostWarn" style="display:none;margin:6px 0 0 22px;color:#b45309;font-size:12px;">
                提示：非文章模型开启投稿后，请确认该模型的字段足以让会员独立填写，并到栏目管理开启对应栏目。
            </p>
        </div>
    </div>
    <?php if (!$isArticleModel): ?>
    <script>
    (function () {
        var cb = document.getElementById('cmMemberPost');
        var warn = document.getElementById('cmMemberPostWarn');
        if (!cb || !warn) { return; }
        function sync() { warn.style.display = cb.checked ? 'block' : 'none'; }
        cb.addEventListener('change', sync);
        sync();
    })();
    </script>
    <?php endif; ?>

    <?php if (!$isBuiltin): ?>
    <div class="panel">
        <div class="panel-header">
            <h3>4 · 模型能力</h3>
            <p class="panel-tip">决定内容是否可以置顶、推荐、评论；勾选「允许评论」后可进一步限定评论权限范围。</p>
        </div>
        <div class="panel-body">
            <div class="form-row">
                <div class="form-group">
                    <label>模型能力</label>
                    <?php if (!$isEdit): ?>
                    <div class="cm-presets">
                        <span>快速预设</span>
                        <button type="button" class="cm-preset-btn" data-preset="content">内容型（可置顶推荐、开放评论）</button>
                        <button type="button" class="cm-preset-btn" data-preset="data">资料型（只读展示、关闭评论）</button>
                        <span class="cm-presets-tip">套用后仍可逐项调整</span>
                    </div>
                    <?php endif; ?>
                    <?php foreach (\qbcms\Core\ContentCapabilities::available() as $capKey => $capDef): ?>
                    <?php
                    $capChecked = \qbcms\Core\ContentCapabilities::formChecked($capKey, $modelOpts, !$isEdit);
                    if ($capDef['kind'] === \qbcms\Core\ContentCapabilities::KIND_COLUMN) {
                        $capText = '启用「' . $capDef['label'] . '」（内容列表可标记，前台列表按此项优先排序）';
                    } else {
                        $capText = '启用「' . $capDef['label'] . '」（关闭后前台不再显示对应区块，相关提交也会被拒绝）';
                    }
                    ?>
                    <label style="display:block;font-weight:normal;">
                        <input type="checkbox" name="<?php echo e($capKey); ?>" value="1" <?php echo $capChecked ? 'checked' : ''; ?>>
                        <?php echo $capText; ?>
                    </label>
                    <?php if ($capDef['audienceKey'] !== ''): ?>
                    <?php
                    $capAudience = \qbcms\Core\ContentCapabilities::audience($modelOpts, $capKey);
                    $capAudRoles = \qbcms\Core\ContentCapabilities::audienceRoles($modelOpts, $capKey);
                    $roleList    = (isset($memberRoles) && is_array($memberRoles)) ? $memberRoles : [];
                    ?>
                    <?php if ($capKey === 'feature_comment'): ?>
                    <?php
                    // 会员视角两档：游客及会员均可 / 限定角色。
                    // 存量「仅登录会员」等价于「限定角色 + 未勾选角色」（不选表示任意登录会员），
                    // 故一律按「是否 guest」二分显示，与前台放行判据 audienceAllows() 语义一致。
                    $commentScopeGuest = ($capAudience === \qbcms\Core\ContentCapabilities::AUDIENCE_GUEST);
                    ?>
                    <div class="cm-scope" id="cmCommentScope" style="<?php echo $capChecked ? '' : 'display:none;'; ?>">
                        <div class="cm-scope-title">评论权限范围</div>
                        <div class="cm-scope-radios">
                            <label>
                                <input type="radio" name="feature_comment_audience" value="guest" <?php echo $commentScopeGuest ? 'checked' : ''; ?>>
                                游客及会员均可
                            </label>
                            <label>
                                <input type="radio" name="feature_comment_audience" value="role" <?php echo $commentScopeGuest ? '' : 'checked'; ?>>
                                限定角色
                            </label>
                        </div>
                        <div class="cm-scope-roles" id="cmCommentRoles" style="<?php echo $commentScopeGuest ? 'display:none;' : ''; ?>">
                            <div class="cm-scope-roles-title">谁可以评论<span class="cm-scope-sub">不选表示任意登录会员</span></div>
                            <?php if (empty($roleList)): ?>
                            <div class="hint">暂无会员角色，可在「管理权限 → 会员角色」中新增</div>
                            <?php elseif (count($roleList) <= 4): ?>
                            <div class="cm-role-checks">
                                <?php foreach ($roleList as $roleItem): ?>
                                <label>
                                    <input type="checkbox" name="feature_comment_roles[]" value="<?php echo (int)$roleItem['id']; ?>" <?php echo in_array((int)$roleItem['id'], $capAudRoles, true) ? 'checked' : ''; ?>>
                                    <?php echo e($roleItem['name']); ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?>
                            <select name="feature_comment_roles[]" multiple size="<?php echo min(4, max(2, count($roleList))); ?>">
                                <?php foreach ($roleList as $roleItem): ?>
                                <option value="<?php echo (int)$roleItem['id']; ?>" <?php echo in_array((int)$roleItem['id'], $capAudRoles, true) ? 'selected' : ''; ?>><?php echo e($roleItem['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>
                            <div class="hint">该名单只作用于评论：名单外的会员与游客同等受限；不选表示任意登录会员（即仅登录后可评论）。</div>
                        </div>
                    </div>
                    <?php else: ?>
                    <label style="display:block;font-weight:normal;margin:2px 0 4px 24px;">
                        <span style="color:#666;">谁可以：</span>
                        <select name="<?php echo e($capDef['audienceKey']); ?>" style="padding:4px 8px;">
                            <?php foreach (\qbcms\Core\ContentCapabilities::audienceLabels() as $audVal => $audText): ?>
                            <option value="<?php echo e($audVal); ?>" <?php echo $capAudience === $audVal ? 'selected' : ''; ?>><?php echo e($audText); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label style="display:block;font-weight:normal;margin:0 0 8px 24px;">
                        <span style="color:#666;">限定角色（仅当主体选「仅指定会员角色」时生效，可多选；不选表示任意登录会员）：</span>
                        <?php if (empty($roleList)): ?>
                        <span style="color:#999;">暂无会员角色</span>
                        <?php else: ?>
                        <select name="<?php echo e(\qbcms\Core\ContentCapabilities::audienceRolesKey($capKey)); ?>[]" multiple
                                size="<?php echo min(4, max(2, count($roleList))); ?>" style="padding:4px 8px;min-width:220px;vertical-align:top;">
                            <?php foreach ($roleList as $roleItem): ?>
                            <option value="<?php echo (int)$roleItem['id']; ?>" <?php echo in_array((int)$roleItem['id'], $capAudRoles, true) ? 'selected' : ''; ?>><?php echo e($roleItem['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                    </label>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    <details class="cm-adv">
                        <summary>关于这些开关</summary>
                        <div class="cm-adv-body">置顶与推荐只是给内容加上标记，前台列表按标记优先排序；关闭开关不会清除已有的标记，也不会删除内容。关闭评论后前台不再显示评论区，相关提交也会被拒绝。「允许评论」在已有模型上默认开启（保证既有站点不受影响）、新建模型默认关闭；如需仅登录会员可评论：把「评论权限范围」选为「限定角色」且不勾选任何角色即可（不选表示任意登录会员）。</div>
                    </details>
                </div>
            </div>

        </div>
    </div>

    <div class="panel">
        <div class="panel-header">
            <h3>5 · 字段的登录可见性</h3>
            <p class="panel-tip">与上方「字段定义」实时同步：新增、改名、删除字段都会立即反映到这里，不需要先保存再重新进入。勾选项随本次保存一起生效。</p>
        </div>
        <div class="panel-body">
            <?php
            $capRestrictedFields = \qbcms\Core\ContentCapabilities::restrictedFields($modelOpts);
            $restrictableFields  = (isset($fields) && is_array($fields)) ? $fields : [];
            ?>
            <div class="cm-access-list" id="cmAccessList">
                <?php foreach ($restrictableFields as $rfName => $rfDef): ?>
                <?php
                $rfLabel = (isset($rfDef['label']) && $rfDef['label'] !== '') ? (string)$rfDef['label'] : (string)$rfName;
                $rfType  = isset($rfDef['type']) ? (string)$rfDef['type'] : 'text';
                ?>
                <div class="cm-access-row" data-field="<?php echo e($rfName); ?>">
                    <div class="cm-access-info">
                        <span class="cm-access-name"><?php echo e($rfLabel); ?></span>
                        <span class="cm-access-meta"><?php echo e($rfName); ?> · <?php echo e($rfType); ?></span>
                    </div>
                    <label class="cm-access-switch">
                        <input type="checkbox" name="restricted_fields[]" value="<?php echo e($rfName); ?>" <?php echo in_array($rfName, $capRestrictedFields, true) ? 'checked' : ''; ?>>
                        仅登录可见
                    </label>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="cm-access-empty" id="cmAccessEmpty" style="display:<?php echo empty($restrictableFields) ? 'block' : 'none'; ?>;">
                上方「字段定义」里还没有字段。填好字段名后，这里会立即出现对应的勾选项。
            </div>
            <details class="cm-adv">
                <summary>勾选后会发生什么</summary>
                <div class="cm-adv-body">详情页对未登录访客隐藏这些字段的值并显示登录提示，同一内容的其它字段照常展示；列表、搜索与标签页不受影响。勾选后，该模型的内容详情页改为动态渲染（列表页仍可生成静态文件），避免这些字段的值被写进静态文件。</div>
            </details>
            <div class="cm-access-tip">实际放行还受栏目层影响：内容所属栏目若开启「仅会员可读」或把「字段级可见性」设为继承/强制启用，则栏目人群白名单之外的会员与游客同等受限（名单在栏目编辑页设置）。此处只声明模型层哪些字段属于受限字段。</div>
        </div>
    </div>
    <?php endif; ?>

    <div class="form-actions">
        <button type="submit" class="btn-primary"><?php echo $isBuiltin ? '保存字段' : ($action === 'edit' ? '保存模型' : '创建模型'); ?></button>
        <a href="<?php echo admin_url('ContentModel'); ?>" class="btn-plain">取消返回</a>
    </div>
</form>

<script>
(function () {
    var CM_TYPES = <?php echo json_encode($jsTypes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var body = document.getElementById('cmFieldBody');
    var emptyTip = document.getElementById('cmEmpty');
    var nextIndex = <?php echo (int)$rowIndex; ?>;

    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function typeOptions(selected) {
        var html = '';
        for (var k in CM_TYPES) {
            if (!CM_TYPES.hasOwnProperty(k)) { continue; }
            html += '<option value="' + esc(k) + '"' + (k === selected ? ' selected' : '') + '>' + esc(CM_TYPES[k].label) + '</option>';
        }
        return html;
    }

    function indexOptions(selected) {
        var opts = [['', '无'], ['index', '普通索引'], ['unique', '唯一索引']];
        var html = '';
        for (var i = 0; i < opts.length; i++) {
            html += '<option value="' + opts[i][0] + '"' + (opts[i][0] === selected ? ' selected' : '') + '>' + opts[i][1] + '</option>';
        }
        return html;
    }

    function rowHTML(i, d) {
        d = d || {};
        var h = '<tr class="cm-field-row">';
        h += '<td><input type="text" name="fields[' + i + '][name]" value="' + esc(d.name) + '" placeholder="如 sku" class="cm-in cm-name"></td>';
        h += '<td><input type="text" name="fields[' + i + '][label]" value="' + esc(d.label) + '" placeholder="如 货号" class="cm-in cm-label"></td>';
        h += '<td><select name="fields[' + i + '][type]" class="cm-in cm-type">' + typeOptions(d.type || 'text') + '</select></td>';
        h += '<td><input type="number" name="fields[' + i + '][length]" value="" class="cm-in cm-len" min="0" step="1" placeholder="默认"></td>';
        h += '<td class="cm-center"><input type="checkbox" name="fields[' + i + '][required]" value="1"></td>';
        h += '<td><select name="fields[' + i + '][index]" class="cm-in">' + indexOptions(d.index || '') + '</select></td>';
        h += '<td><input type="text" name="fields[' + i + '][default]" value="" class="cm-in" placeholder="选填"></td>';
        h += '<td><textarea name="fields[' + i + '][options]" class="cm-in cm-opts" rows="2" placeholder="每行一项：值|标签"></textarea>';
        h += '<label class="cm-withcap" style="display:none;align-items:center;gap:4px;font-size:12px;color:#555;margin-top:4px;">';
        h += '<input type="checkbox" name="fields[' + i + '][with_caption]" value="1"> 每图配说明</label></td>';
        h += '<td class="cm-center"><input type="checkbox" name="fields[' + i + '][searchable]" value="1"></td>';
        h += '<td class="cm-center"><input type="number" name="fields[' + i + '][sort_order]" value="" class="cm-in cm-sort" min="0" step="1" placeholder="0"></td>';
        h += '<td class="cm-center"><button type="button" class="btn-mini btn-danger-mini cm-del">删除</button></td>';
        h += '</tr>';
        return h;
    }

    function syncRow(tr) {
        // 系统内置字段行：字段名/类型/长度/索引/选项均由系统维护，不做类型联动改写
        if (tr.classList && tr.classList.contains('cm-locked')) { return; }
        var sel = tr.querySelector('.cm-type');
        if (!sel) { return; }
        var meta = CM_TYPES[sel.value] || {};
        var len = tr.querySelector('.cm-len');
        if (len) {
            len.disabled = !meta.has_length;
            if (!meta.has_length) { len.value = ''; }
        }
        var opts = tr.querySelector('.cm-opts');
        if (opts) {
            opts.disabled = !meta.has_options;
            if (!meta.has_options) { opts.value = ''; }
        }
        var cap = tr.querySelector('.cm-withcap');
        if (cap) {
            cap.style.display = sel.value === 'images' ? 'inline-flex' : 'none';
        }
    }

    function syncAll() {
        var rows = body ? body.querySelectorAll('.cm-field-row') : [];
        for (var i = 0; i < rows.length; i++) { syncRow(rows[i]); }
        if (emptyTip) {
            emptyTip.style.display = rows.length ? 'none' : 'block';
        }
    }

    function addRow(data) {
        if (!body) { return; }
        var tmp = document.createElement('tbody');
        tmp.innerHTML = rowHTML(nextIndex++, data);
        var tr = tmp.querySelector('tr');
        body.appendChild(tr);
        syncRow(tr);
        if (emptyTip) { emptyTip.style.display = 'none'; }
        return tr;
    }

    var addBtn = document.getElementById('cmAddField');
    if (addBtn) {
        addBtn.addEventListener('click', function () { addRow({ type: 'text' }); });
    }

    if (body) {
        body.addEventListener('change', function (e) {
            if (e.target && e.target.classList && e.target.classList.contains('cm-type')) {
                syncRow(e.target.closest('.cm-field-row'));
            }
        });
        body.addEventListener('click', function (e) {
            if (e.target && e.target.classList && e.target.classList.contains('cm-del')) {
                var tr = e.target.closest('.cm-field-row');
                if (!tr) { return; }
                if (tr.classList && tr.classList.contains('cm-locked')) { return; }
                if (!window.confirm('删除该字段后，其已有数据将不可恢复，确定删除？')) { return; }
                var confirmInput = document.getElementById('cmFieldConfirm');
                if (confirmInput) { confirmInput.value = '1'; }
                tr.parentNode.removeChild(tr);
                syncAll();
            }
        });
    }

    var urlModeSel = document.getElementById('cmUrlMode');
    var urlPrefixIn = document.getElementById('cmUrlPrefix');
    function syncUrlMode() {
        if (!urlModeSel || !urlPrefixIn) { return; }
        urlPrefixIn.disabled = (urlModeSel.value === 'category');
    }
    if (urlModeSel) {
        urlModeSel.addEventListener('change', syncUrlMode);
        syncUrlMode();
    }

    syncAll();
})();
</script>

<script>
// ===== L3：新建模型能力预设 =====
(function () {
    var btns = document.querySelectorAll('.cm-preset-btn');
    if (!btns.length) { return; }
    function setSwitch(name, on) {
        var el = document.querySelector('input[type="checkbox"][name="' + name + '"]');
        if (el) { el.checked = !!on; }
    }
    function setAudience(value) {
        // 会员视角两档为单选（guest / role）；若仍是旧式下拉则直接设值
        var el = document.querySelector('select[name="feature_comment_audience"]');
        if (el) {
            if (value === 'guest' || value === 'role' || value === 'member') { el.value = value; }
            if (window.cmSyncCommentScope) { window.cmSyncCommentScope(); }
            return;
        }
        var list = document.querySelectorAll('input[type="radio"][name="feature_comment_audience"]');
        for (var i = 0; i < list.length; i++) {
            list[i].checked = (list[i].value === (value === 'guest' ? 'guest' : 'role'));
        }
        if (window.cmSyncCommentScope) { window.cmSyncCommentScope(); }
    }
    var PRESETS = {
        content: { feature_top: 1, feature_recommend: 1, feature_comment: 1, audience: 'guest' },
        data:    { feature_top: 0, feature_recommend: 0, feature_comment: 0 }
    };
    function apply(name) {
        var cfg = PRESETS[name];
        if (!cfg) { return; }
        for (var k in cfg) {
            if (!cfg.hasOwnProperty(k)) { continue; }
            if (k === 'audience') { setAudience(cfg[k]); } else { setSwitch(k, cfg[k]); }
        }
        // 「允许评论」被套用/取消后，评论权限范围要跟着显隐
        if (window.cmSyncCommentScope) { window.cmSyncCommentScope(); }
    }
    for (var i = 0; i < btns.length; i++) {
        btns[i].addEventListener('click', function () { apply(this.getAttribute('data-preset')); });
    }
})();
</script>

<script>
// ===== 字段的登录可见性清单：与「字段定义」实时同步 =====
// 新增 / 删除 / 改名 / 改显示名都立即反映到清单，因此新建字段的当次即可勾选可见性，
// 不需要先保存、再重新进入页面。勾选状态按字段名暂存，改名时随字段一起迁移。
(function () {
    var body = document.getElementById('cmFieldBody');
    var list = document.getElementById('cmAccessList');
    var empty = document.getElementById('cmAccessEmpty');
    if (!body || !list) { return; }

    var state = {};

    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function val(tr, sel) {
        var el = tr.querySelector(sel);
        return el ? String(el.value || '').trim() : '';
    }

    function capture() {
        var boxes = list.querySelectorAll('input[type="checkbox"][name="restricted_fields[]"]');
        for (var i = 0; i < boxes.length; i++) {
            state[boxes[i].value] = boxes[i].checked;
        }
    }

    function rebuild() {
        capture();
        var rows = body.querySelectorAll('.cm-field-row');
        var html = '';
        var count = 0;
        for (var i = 0; i < rows.length; i++) {
            var tr = rows[i];
            var name = val(tr, '.cm-name');
            if (!name) { continue; }
            tr.setAttribute('data-field-name', name);
            var label = val(tr, '.cm-label') || name;
            var type = val(tr, '.cm-type');
            html += '<div class="cm-access-row" data-field="' + esc(name) + '">'
                 + '<div class="cm-access-info">'
                 + '<span class="cm-access-name">' + esc(label) + '</span>'
                 + '<span class="cm-access-meta">' + esc(name) + (type ? ' \u00b7 ' + esc(type) : '') + '</span>'
                 + '</div>'
                 + '<label class="cm-access-switch">'
                 + '<input type="checkbox" name="restricted_fields[]" value="' + esc(name) + '"'
                 + (state[name] ? ' checked' : '') + '> 仅登录可见</label>'
                 + '</div>';
            count++;
        }
        list.innerHTML = html;
        list.style.display = count ? '' : 'none';
        if (empty) { empty.style.display = count ? 'none' : 'block'; }
    }

    // 初始化：记下每个字段行当前的字段名，并从服务端渲染的清单取初始勾选状态
    (function init() {
        var rows = body.querySelectorAll('.cm-field-row');
        for (var i = 0; i < rows.length; i++) {
            rows[i].setAttribute('data-field-name', val(rows[i], '.cm-name'));
        }
        capture();
        rebuild();
    })();

    list.addEventListener('change', function (e) {
        var t = e.target;
        if (t && t.name === 'restricted_fields[]') { state[t.value] = t.checked; }
    });

    body.addEventListener('input', function (e) {
        var t = e.target;
        if (!t || !t.classList) { return; }
        if (t.classList.contains('cm-name')) {
            var tr = t.closest ? t.closest('.cm-field-row') : null;
            if (!tr) { return; }
            capture();
            var oldName = tr.getAttribute('data-field-name') || '';
            var newName = String(t.value || '').trim();
            if (oldName !== '' && oldName !== newName && state.hasOwnProperty(oldName)) {
                state[newName] = state[oldName];
                delete state[oldName];
            }
            tr.setAttribute('data-field-name', newName);
            rebuild();
            return;
        }
        if (t.classList.contains('cm-label')) { rebuild(); }
    });

    body.addEventListener('change', function (e) {
        var t = e.target;
        if (!t || !t.classList) { return; }
        if (t.classList.contains('cm-label') || t.classList.contains('cm-type')) { rebuild(); }
    });

// 添加 / 删除字段行
    if (window.MutationObserver) {
        new MutationObserver(function () { rebuild(); }).observe(body, { childList: true });
    }
})();
</script>

<script>
// ===== 字段名唯一性校验：重复时直接拦下并提示（后端 ContentModelController 同样校验，双保险） =====
(function () {
    var form = document.getElementById('cmForm');
    if (!form) { return; }
    form.addEventListener('submit', function (e) {
        var rows = form.querySelectorAll('.cm-field-row');
        var seen = {}, dup = [];
        for (var i = 0; i < rows.length; i++) {
            var input = rows[i].querySelector('input[type="text"][name$="[name]"]');
            if (!input) { continue; }
            var v = String(input.value || '').trim().toLowerCase();
            if (v === '') { continue; }
            if (Object.prototype.hasOwnProperty.call(seen, v)) {
                if (dup.indexOf(v) < 0) { dup.push(v); }
            } else {
                seen[v] = 1;
            }
        }
        if (dup.length > 0) {
            e.preventDefault();
            alert('字段名重复：' + dup.join('、') + '\n字段名是数据表列名，必须唯一（不区分大小写），请修改后再保存。');
            return false;
        }
    });
})();
</script>

<script>
// ===== 评论权限范围：勾选「允许评论」后才显示；选「限定角色」时才显示角色名单 =====
(function () {
    var capBox = document.querySelector('input[type="checkbox"][name="feature_comment"]');
    var scope  = document.getElementById('cmCommentScope');
    var roles  = document.getElementById('cmCommentRoles');
    if (!scope) { return; }

    function syncRoles() {
        if (!roles) { return; }
        var limited = false;
        var list = document.querySelectorAll('input[type="radio"][name="feature_comment_audience"]');
        for (var i = 0; i < list.length; i++) {
            if (list[i].checked && list[i].value !== 'guest') { limited = true; }
        }
        roles.style.display = limited ? '' : 'none';
    }

    function syncScope() {
        scope.style.display = (capBox && capBox.checked) ? '' : 'none';
        syncRoles();
    }

    window.cmSyncCommentScope = syncScope;

    if (capBox) { capBox.addEventListener('change', syncScope); }
    var list = document.querySelectorAll('input[type="radio"][name="feature_comment_audience"]');
    for (var i = 0; i < list.length; i++) { list[i].addEventListener('change', syncRoles); }
    syncScope();
})();
</script>

<style>
.page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; max-width: 720px; line-height: 1.6; }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; border: none; cursor: pointer; background: #4A6CF7; color: #fff; text-decoration: none; }
.btn-primary:hover { background: #3b5de7; }
.btn-plain { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; border: 1px solid #ddd; background: #fff; color: #555; text-decoration: none; cursor: pointer; }
.btn-plain:hover { border-color: #4A6CF7; color: #4A6CF7; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; }
.panel-header { padding: 14px 16px; border-bottom: 1px solid #f0f0f0; }
.panel-header h3 { font-size: 15px; color: #333; font-weight: 500; }
.panel-tip { font-size: 12px; color: #999; margin-top: 4px; }
.panel-body { padding: 16px; }

.form-row { display: flex; gap: 20px; margin-bottom: 16px; }
.form-row .form-group { flex: 1; }
.form-group label { display: block; font-size: 13px; color: #555; margin-bottom: 6px; }
.form-group input[type=text], .form-group input[type=number], .form-group select {
    width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 14px;
    border: 1px solid #ddd; border-radius: 4px; background: #fff;
}
.form-group input[readonly] { background: #f7f7f7; color: #888; }
.form-group .hint { font-size: 12px; color: #999; margin-top: 4px; line-height: 1.5; }
.required { color: #ff4d4f; }

.cm-field-wrap { overflow-x: auto; }
.cm-field-table { width: 100%; min-width: 1180px; border-collapse: collapse; }
.cm-field-table th { background: #fafafa; padding: 8px 8px; text-align: left; font-size: 12px; color: #666; font-weight: 500; border-bottom: 1px solid #e8e8e8; white-space: nowrap; }
.cm-field-table td { padding: 6px 8px; border-bottom: 1px solid #f0f0f0; vertical-align: top; }
.cm-field-table .cm-center { text-align: center; }
.cm-in { width: 100%; box-sizing: border-box; padding: 5px 7px; font-size: 13px; border: 1px solid #ddd; border-radius: 3px; background: #fff; }
.cm-in:disabled { background: #f5f5f5; color: #bbb; }
.cm-field-row.cm-locked .cm-in[readonly] { background: #f7f7f7; color: #888; }
.cm-lock-tip { display: inline-block; font-size: 12px; color: #999; line-height: 1.6; }
textarea.cm-in { resize: vertical; line-height: 1.4; }
.cm-empty { padding: 24px; text-align: center; color: #999; font-size: 13px; border: 1px dashed #e0e0e0; border-radius: 4px; margin-top: 10px; }

.cm-field-actions { margin-top: 14px; display: flex; align-items: center; gap: 12px; }
.cm-tip { font-size: 12px; color: #999; }

.form-actions { display: flex; gap: 10px; align-items: center; padding-bottom: 30px; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid #ddd; color: #555; background: #fff; cursor: pointer; }
.btn-mini:hover { border-color: #4A6CF7; color: #4A6CF7; }
.btn-danger-mini { color: #ff4d4f; border-color: #ffccc7; }
.btn-danger-mini:hover { background: #fff2f0; }

/* ===== L1/L3：能力预设、可展开说明、字段登录可见性清单 ===== */
.cm-presets { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 2px 0 10px; padding: 8px 12px; background: #f7f8fa; border: 1px dashed #dcdfe6; border-radius: 4px; }
.cm-presets span { font-size: 13px; color: #666; }
.cm-presets-tip { font-size: 12px; color: #999; }
.cm-preset-btn { padding: 4px 12px; font-size: 13px; border: 1px solid #dcdfe6; background: #fff; color: #555; border-radius: 3px; cursor: pointer; }
.cm-preset-btn:hover { border-color: #4A6CF7; color: #4A6CF7; }

.cm-adv { margin-top: 8px; border: 1px solid #eef0f3; border-radius: 4px; background: #fafbfc; }
.cm-adv > summary { padding: 8px 12px; font-size: 13px; color: #666; cursor: pointer; list-style: revert; }
.cm-adv .cm-adv-body { padding: 0 12px 12px; font-size: 12px; color: #777; line-height: 1.7; }

.cm-access-list { border: 1px solid #eef0f3; border-radius: 4px; overflow: hidden; }
.cm-access-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 8px 12px; border-bottom: 1px solid #f4f6f8; background: #fff; }
.cm-access-row:last-child { border-bottom: none; }
.cm-access-info { display: flex; flex-direction: column; min-width: 0; }
.cm-access-name { font-size: 13px; color: #333; }
.cm-access-meta { font-size: 12px; color: #999; }
.cm-access-switch { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: #555; cursor: pointer; white-space: nowrap; margin: 0; }
.cm-access-switch input[type="checkbox"] { width: 15px; height: 15px; }
/* 字段登录可见性：空清单提示（清单与字段定义实时同步，故不再要求「先保存再回来」） */
.cm-access-empty { padding: 18px 12px; text-align: center; color: #999; font-size: 13px; border: 1px dashed #e0e0e0; border-radius: 4px; }
.cm-access-tip { font-size: 12px; color: #999; margin-top: 10px; line-height: 1.7; }

/* 评论权限范围（会员视角两档 + 角色勾选），样式参照栏目编辑页「访问范围」 */
.cm-scope { margin: 8px 0 10px 24px; padding: 10px 12px; background: #fafbfc; border: 1px solid #eef0f3; border-radius: 4px; }
.cm-scope-title { font-size: 13px; color: #555; margin-bottom: 6px; }
.cm-scope-radios { display: flex; flex-wrap: wrap; gap: 6px 18px; }
.cm-scope-radios label { display: inline-flex; align-items: center; gap: 6px; font-weight: 400; font-size: 13px; color: #333; cursor: pointer; }
.cm-scope-radios input[type="radio"] { width: 15px; height: 15px; }
.cm-scope-roles { margin-top: 8px; padding: 8px 10px; background: #fff; border: 1px solid #eef0f3; border-radius: 4px; }
.cm-scope-roles-title { font-size: 13px; color: #555; margin-bottom: 6px; }
.cm-scope-sub { font-size: 12px; color: #999; margin-left: 6px; }
.cm-role-checks { display: flex; flex-wrap: wrap; gap: 6px 18px; }
.cm-role-checks label { display: inline-flex; align-items: center; gap: 6px; font-weight: 400; font-size: 13px; color: #333; cursor: pointer; }
.cm-role-checks input[type="checkbox"] { width: 15px; height: 15px; }
</style>