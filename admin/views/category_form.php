<?php
/**
 * 栏目表单视图（创建/编辑共用）
 * 
 * 接收变量：
 * @var string $action     create 或 edit
 * @var array  $category   编辑时为栏目数据，创建时为空数组
 * @var array  $tree       栏目树（用于父级选择）
 * @var array  $templates  可用模板列表
 * @var array  $models     可绑定的内容模型列表（name/title/is_system/list_template/detail_template）
 * @var array  $admin      管理员信息
 */

// 便捷取值
if (!function_exists('cat_val')) {
    function cat_val($category, $key, $default = '') {
        return e($category[$key] ?? $default);
    }
}

require_once __DIR__ . '/media.php';

// 从 GET 获取预设 parent_id（从列表页"添加子栏"链接过来）
$preselectParent = (int)input('parent_id', 0, 'get');
$errorMsg = input('error', '', 'get');
$warnMsg  = input('warn', '', 'get');

// 父栏目选中值
$selectedParent = !empty($category) ? (int)($category['parent_id'] ?? 0) : $preselectParent;

// 内容模型：编辑时取栏目已绑定的模型，新建时默认文章
$models = isset($models) && is_array($models) ? $models : [];
$currentModel = !empty($category['model']) ? (string)$category['model'] : 'article';
$modelNames = array_column($models, 'name');
if (!in_array($currentModel, $modelNames, true)) {
    // 已绑定的模型不可用时回退文章模型，避免表单选中项与提交值不一致
    $currentModel = in_array('article', $modelNames, true)
        ? 'article'
        : ($modelNames ? (string)$modelNames[0] : 'article');
}

// 单页模型栏目：已绑定的单页（编辑态回填；新建态为空）
$boundPage = (isset($boundPage) && is_array($boundPage)) ? $boundPage : [];
$isPageModel = ($currentModel === 'page');
// 专题模型：可关联的专题列表与当前选中值
$topics = (isset($topics) && is_array($topics)) ? $topics : [];
$isGuestbook = ($currentModel === 'guestbook');
// 友链：与留言同构的入口型栏目——栏目只承载 /link/ 展示页，链接本身在「友情链接」管理里维护
$isLinkModel = ($currentModel === 'link');
// 入口型模型（专题/留言/友链）：只保留入口级字段，内容渲染相关项不显示
$isEntryOnly = in_array($currentModel, ['guestbook', 'topic', 'link'], true);
// 专题/留言/友链的封面图、SEO 与模板统一在各自「设置页」维护（专题列表页 / 留言板 / 友情链接页），
// 栏目只决定它放在哪、叫什么、是否显示。这里给出只读的「当前生效模板 + 去设置」指引，避免两处各填一遍。
$entryTplInfo = [
    'guestbook' => [
        'tpl'     => (string)site_config('guestbook_template', ''),
        'default' => 'guestbook.html',
        'name'    => '留言板设置',
        'url'     => admin_url('GuestbookCategory', 'index'),
    ],
    'link' => [
        'tpl'     => (string)site_config('link_template', ''),
        'default' => 'link/list.html',
        'name'    => '友情链接页设置',
        'url'     => admin_url('Link', 'settings'),
    ],
    'topic' => [
        'tpl'     => (string)site_config('topic_list_template', ''),
        'default' => 'topic_list.html',
        'name'    => '专题列表页设置',
        'url'     => admin_url('Topic', 'settings'),
    ],
];
$currentTopicId = isset($currentTopicId) ? (int)$currentTopicId : 0;
// 单页模型：可绑定的已有单页与当前绑定（0=新建单页，保持“栏目即单页”）
$pages = (isset($pages) && is_array($pages)) ? $pages : [];
$currentPageId = isset($currentPageId) ? (int)$currentPageId : 0;
$isPageBound = ($isPageModel && $currentPageId > 0);
// 通用转向：入口型模型（专题/留言/已绑定单页）自身已有目标，不再提供链接设置
$linkTypes = ['default' => '默认（使用栏目自身的页面）', 'category' => '站内栏目', 'content' => '站内内容', 'external' => '外部链接', 'file' => '文件', 'mail' => '邮件'];
$linkType = (string)($category['link_type'] ?? 'default');
if (!isset($linkTypes[$linkType])) { $linkType = 'default'; }
$linkUrl = (string)($category['link_url'] ?? '');
$linkTarget = (int)($category['link_target'] ?? 0) === 1;
$showLinkSetting = !($isEntryOnly || $isPageBound);
// 转向生效：栏目只作为入口，内容模型相关字段不再参与渲染
$linkActive = ($linkType !== 'default');

// 表单提交地址
$formAction = ($action === 'edit') 
    ? admin_url('Category', 'edit', ['id' => $category['id'] ?? 0])
    : admin_url('Category', 'create');
?>

<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>
<?php if (!empty($warnMsg)): ?>
<div class="alert" style="background:#fffbeb;border:1px solid #fcd34d;color:#92400e;"><strong>提示：</strong><?php echo e($warnMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2><?php echo $action === 'edit' ? '编辑栏目' : '添加栏目'; ?></h2>
    <p class="page-desc"><?php echo $action === 'edit' ? '修改栏目信息和模板设置' : '创建新栏目，可设置父级栏目和绑定模板'; ?></p>
</div>

<?php if (!empty($accessSummary) && is_array($accessSummary)): ?>
<div class="access-summary">
    <span class="access-summary-label">当前生效</span>
    <?php foreach ($accessSummary as $as): ?>
    <span class="access-chip access-chip-<?php echo e($as['state']); ?>"><?php echo e($as['label']); ?>：<?php echo e($as['value']); ?></span>
    <?php endforeach; ?>
    <span class="access-summary-tip">按已保存的设置计算</span>
</div>
<?php endif; ?>

<form method="post" action="<?php echo $formAction; ?>" class="settings-form">

    <!-- ===== 1 内容模型（第一步：先定模型，模板候选按它呈现） ===== -->
    <div class="panel">
        <div class="panel-header"><h3>1 内容模型</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>内容模型 <span class="required">*</span></label>
                <select name="model" id="cat-model" class="form-select">
                    <?php
                    // 分组呈现：内容模型（装内容）与功能页面（一个固定页面）分开，避免选错
                    $modelGroups = ['content' => '内容模型', 'page' => '功能页面'];
                    foreach ($modelGroups as $gKey => $gLabel):
                        $groupItems = array_values(array_filter($models, function ($m) use ($gKey) {
                            $g = isset($m['group']) ? (string)$m['group'] : 'content';
                            return $g === $gKey;
                        }));
                        if (!$groupItems) { continue; }
                    ?>
                    <optgroup label="<?php echo e($gLabel); ?>">
                    <?php foreach ($groupItems as $mdl): ?>
                    <option value="<?php echo e($mdl['name']); ?>"
                            data-list-template="<?php echo e($mdl['list_template']); ?>"
                            data-detail-template="<?php echo e($mdl['detail_template']); ?>"
                            data-is-system="<?php echo !empty($mdl['is_system']) ? '1' : '0'; ?>"
                            <?php echo $currentModel === $mdl['name'] ? 'selected' : ''; ?>>
                        <?php echo e($mdl['title']); ?>
                    </option>
                    <?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?>
                </select>
<div class="hint">第一步：先选定该栏目承载的内容类型。文章模型按栏目别名访问，其它模型进入对应模型的内容列表，可随时改绑；下一步的模板候选会按这里的模型呈现。</div>
            </div>
            <div class="form-group" id="cat-topic-group" style="<?php echo $currentModel === 'topic' ? '' : 'display:none;'; ?>">
                <label>关联专题</label>
                <select name="topic_id" class="form-select">
                    <option value="0">-- 不关联（栏目链接指向专题列表 /topic/） --</option>
                    <?php foreach ($topics as $tp): ?>
                    <option value="<?php echo (int)$tp['id']; ?>"
                            <?php echo $currentTopicId === (int)$tp['id'] ? 'selected' : ''; ?>>
                        <?php echo e($tp['title']); ?><?php echo $tp['alias'] !== '' ? '（/topic/' . e($tp['alias']) . '/）' : ''; ?><?php echo (int)$tp['status'] === 1 ? '' : '（已停用）'; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">关联后导航链接指向 <code>/topic/{专题别名}/</code>；不关联则指向 <code>/topic/</code> 专题列表。栏目别名地址仍可访问，会 301 到专题地址。</div>
            </div>
            <div class="form-group" id="cat-page-link-group" style="<?php echo $isPageModel ? '' : 'display:none;'; ?>">
                <label>关联单页</label>
                <select name="page_id" class="form-select" id="cat-page-link">
                    <option value="0" <?php echo $currentPageId === 0 ? 'selected' : ''; ?>>-- 新建单页（在本页填写内容） --</option>
                    <?php foreach ($pages as $pg): ?>
                    <option value="<?php echo (int)$pg['id']; ?>"
                            <?php echo $currentPageId === (int)$pg['id'] ? 'selected' : ''; ?>>
                        <?php echo e($pg['name']); ?><?php echo $pg['alias'] !== '' ? '（/page/' . e($pg['alias']) . '.html）' : ''; ?><?php echo (int)$pg['status'] === 1 ? '' : '（已停用）'; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">选择已有单页时，栏目地址 <code>/栏目别名/</code> 会 301 到该单页；本页不填写正文与 SEO。留空则新建一篇单页并把内容写在本页。</div>
            </div>
        </div>
    </div>

    <!-- ===== 2 栏目信息 ===== -->
    <div class="panel">
<div class="panel-header"><h3>2 栏目信息<span id="cat-page-info-tag" style="<?php echo ($isPageModel && !$isPageBound) ? '' : 'display:none;'; ?>">（单页模型下，本节即页面信息）</span></h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>栏目名称 <span class="required">*</span><span id="cat-page-name-tag" class="required" style="<?php echo ($isPageModel && !$isPageBound) ? '' : 'display:none;'; ?>">（同时作为页面标题）</span></label>
                <input type="text" name="name" id="cat-name" value="<?php echo cat_val($category, 'name'); ?>" 
                       placeholder="<?php echo $currentModel === 'article' ? '如：新闻动态' : ''; ?>" required>
            </div>
            <div class="form-group">
                <label>父级栏目</label>
                <select name="parent_id" class="form-select"<?php echo $isEntryOnly ? ' disabled' : ''; ?>>
                    <option value="0">-- 顶级栏目 --</option>
                    <?php foreach ($tree as $cat): ?>
                    <?php 
                    // 编辑时排除自身及其子栏目
                    $catId = (int)$cat['id'];
                    $isDisabled = '';
                    if ($action === 'edit' && $catId === (int)($category['id'] ?? 0)) {
                        $isDisabled = 'disabled';
                    }
                    ?>
                    <option value="<?php echo $catId; ?>" 
                            <?php echo $selectedParent === $catId ? 'selected' : ''; ?>
                            <?php echo $isDisabled; ?>>
                        <?php echo e($cat['level_prefix'] . $cat['name']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($isEntryOnly): ?>
                <input type="hidden" name="parent_id" id="cat-parent-hidden" value="0"<?php echo $isEntryOnly ? '' : ' disabled'; ?>>
                <div class="hint">当前是入口型模型（专题/单页/留言/友链），栏目只承载一个固定页面，固定为顶级栏目，不支持子栏目。</div>
                <?php else: ?>
                <div class="hint">选择父级栏目可创建子栏目，支持无限级嵌套</div>
                <?php endif; ?>
            </div>
            <div class="form-row">
                <div class="form-group" style="flex: 2;">
                    <label>栏目别名</label>
                    <input type="text" name="alias" value="<?php echo cat_val($category, 'alias'); ?>" 
                           placeholder="如：news（用于 URL 友好显示）">
                    <div class="hint">英文或拼音，留空则使用栏目 ID</div>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label>排序值</label>
                    <input type="number" name="sort_order" value="<?php echo cat_val($category, 'sort_order', '0'); ?>" 
                           min="0">
                    <div class="hint">数字越小排序越靠前</div>
                </div>
            </div>

            <!-- 通用转向 -->
            <div class="form-group" id="cat-link-group"<?php echo $showLinkSetting ? '' : ' style="display:none;"'; ?>>
                <label>链接设置</label>
                <div class="form-row" style="gap:12px;align-items:flex-start;">
                    <div class="form-group" style="flex:1;">
                        <label style="font-weight:400;">转向类型</label>
                        <select name="link_type" id="cat-link-type" class="form-select">
                            <?php foreach ($linkTypes as $ltKey => $ltLabel): ?>
                            <option value="<?php echo e($ltKey); ?>" <?php echo $linkType === $ltKey ? 'selected' : ''; ?>><?php echo e($ltLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="flex:2;">
                        <label style="font-weight:400;">目标地址</label>
                        <select name="link_url" id="cat-link-cat" class="form-select" disabled>
                            <option value="">-- 选择站内栏目 --</option>
                            <?php foreach ($tree as $node): ?>
                                <?php if ((int)$node['id'] === (int)($category['id'] ?? 0)) { continue; } ?>
                            <option value="<?php echo (int)$node['id']; ?>" <?php echo ($linkType === 'category' && (string)$node['id'] === $linkUrl) ? 'selected' : ''; ?>>
                                <?php echo e($node['level_prefix'] . $node['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="link_url" id="cat-link-content" class="form-select" disabled>
                            <option value="">-- 选择站内内容（单页） --</option>
                            <?php foreach ($pages as $pg): ?>
                            <option value="<?php echo (int)$pg['id']; ?>" <?php echo ($linkType === 'content' && (string)$pg['id'] === $linkUrl) ? 'selected' : ''; ?>>
                                <?php echo e($pg['name']); ?><?php echo $pg['alias'] !== '' ? '（' . e($pg['alias']) . '）' : ''; ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="link_url" id="cat-link-url"
                               value="<?php echo (in_array($linkType, ['external','file','mail'], true)) ? e($linkUrl) : ''; ?>"
                               placeholder="https://example.com" class="form-control" disabled>
                        <div class="hint" id="cat-link-hint">留空则按栏目自身页面访问</div>
                    </div>
                </div>
                <label id="cat-link-target-label"<?php echo in_array($linkType, ['external','file'], true) ? '' : ' style="display:none;"'; ?>>
                    <input type="hidden" name="link_target" value="0">
                    <input type="checkbox" name="link_target" value="1" <?php echo $linkTarget ? 'checked' : ''; ?>>
                    新窗口打开
                </label>
                <div class="hint">转向后，栏目地址与导航链接都会指向该目标；站内目标建议选栏目或内容，避免手填出错。</div>
            </div>

            <!-- 栏目图片 -->
            <div class="form-group" id="cat-image-group"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                <label>栏目图片</label>
                <div class="thumb-layout">
                    <div class="thumb-preview" id="cat-thumb-preview">
                        <?php if (!empty($category['image'])): ?>
                        <img src="<?php echo e($category['image']); ?>" alt="栏目图片" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                        <?php else: ?>
                        <div class="thumb-placeholder">暂无图片</div>
                        <?php endif; ?>
                    </div>
                    <div class="thumb-info">
                        <input type="text" name="image" id="cat-image" value="<?php echo cat_val($category, 'image'); ?>" placeholder="图片 URL 或上传后自动填充" class="form-control">
                        <div class="thumb-actions">
                            <?php echo \qbcms\Core\MediaPicker::pickerMarkup('cat-image', [
                                'browse_scope'  => 'content',
                                'preview_id'   => 'cat-thumb-preview',
                                'button_text'  => '上传图片',
                                'button_class' => 'btn btn-primary',
                                'subdir'       => 'image',
                                'watermark'    => false,
                                'with_browse'  => true,
                                'browse_text'  => '从文件库选择',
                                'browse_dir'   => 'image',
                                'clear_text'   => '清空',
                                'clear_class'  => 'btn btn-primary',
                                'placeholder'  => '<div class="thumb-placeholder">暂无图片</div>',
                            ]); ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="form-group" id="cat-seo-group"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                <label>SEO 标题</label>
                <input type="text" name="seo_title" value="<?php echo cat_val($category, 'seo_title'); ?>"
                       placeholder="自定义搜索引擎标题，留空则使用栏目名称">
                <div class="hint">自定义 title 标签，留空则使用栏目名称</div>
            </div>
            <div class="form-group" id="cat-kw-group"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                <label>关键词</label>
                <input type="text" name="keywords" value="<?php echo cat_val($category, 'keywords'); ?>"
                       placeholder="多个关键词用英文逗号分隔">
            </div>
<div class="form-group" id="cat-desc-group"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                <label>栏目描述</label>
                <textarea name="description" rows="2" 
                          placeholder="栏目的详细描述，可用于 SEO"><?php echo cat_val($category, 'description'); ?></textarea>
            </div>
            <div class="form-group" id="cat-page-body-group" style="<?php echo ($isPageModel && !$isPageBound && !$linkActive) ? '' : 'display:none;'; ?>">
                <label>页面正文<span class="required">（单页模型下，此正文即页面内容）</span></label>
                <textarea name="page_content" id="cat-page-content"><?php echo e($boundPage['content'] ?? ''); ?></textarea>
                <div class="hint">栏目地址 <code>/<?php echo e($category['alias'] ?? '栏目别名'); ?>/</code> 直接展示这篇页面；标题、别名、封面、SEO 均取本节上方的同名栏目字段。</div>
            </div>
            <?php if ($action === 'create'): ?>
            <div class="cat-presets" id="cat-presets"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                <span class="cat-presets-label">快速预设</span>
                <button type="button" class="cat-preset-btn" data-preset="public">公开栏目（游客可读）</button>
                <button type="button" class="cat-preset-btn" data-preset="member">会员栏目（正文需登录）</button>
                <button type="button" class="cat-preset-btn" data-preset="restricted">受限栏目（再选可见角色）</button>
                <span class="cat-presets-tip">套用后仍可逐项调整</span>
            </div>
            <?php endif; ?>
            <div class="form-group">
                <?php
                $catRoleList   = (isset($memberRoles) && is_array($memberRoles)) ? $memberRoles : [];
                $catRoleRaw    = (string)($category['member_roles'] ?? '');
                $catRoleIds    = [];
                foreach (explode(',', $catRoleRaw) as $rid) {
                    $rid = (int)trim($rid);
                    if ($rid > 0) {
                        $catRoleIds[] = $rid;
                    }
                }
                $catRestrict = strtolower(trim((string)($category['member_restrict'] ?? 'inherit')));
                if (!in_array($catRestrict, ['inherit', 'on', 'off'], true)) {
                    $catRestrict = 'inherit';
                }
                // 字段级可见性只对自定义模型内容生效；绑定系统内置模型的栏目隐藏该高级项（控件保留，避免保存丢值）
                $catModelIsSystem = true;
                foreach ($models as $mdlItem) {
                    if ((string)$mdlItem['name'] === $currentModel) {
                        $catModelIsSystem = !empty($mdlItem['is_system']);
                        break;
                    }
                }
                ?>
                <label>栏目状态</label>
                <select name="status">
                    <option value="1" <?php echo (int)($category['status'] ?? 1) === 1 ? 'selected' : ''; ?>>启用</option>
                    <option value="0" <?php echo (int)($category['status'] ?? 1) === 0 ? 'selected' : ''; ?>>停用</option>
                </select>
                <div class="hint" style="margin-bottom:10px;">停用后栏目及该栏目下的内容在前台不可访问</div>
                <label>访问范围</label>
                <div class="checkbox-group">
                    <label>
                        <input type="hidden" name="is_visible" value="0">
                        <input type="checkbox" name="is_visible" value="1"
                               <?php echo ($category['is_visible'] ?? 1) == 1 ? 'checked' : ''; ?>>
                        在栏目导航中显示（取消勾选后仍可通过直链访问，内容、搜索与标签调用不受影响）
                    </label>
                    <label id="cat-member-read-label"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                        <input type="hidden" name="member_read" value="0">
                        <input type="checkbox" name="member_read" value="1" id="cat-member-read"
                               <?php echo ($category['member_read'] ?? 0) == 1 ? 'checked' : ''; ?>>
                        仅会员可读全文（勾选后正文需登录后查看；列表与搜索仍照常展示标题与摘要）
                    </label>
<?php
                    // 允许会员投稿：新建栏目默认不勾选（存量栏目按已保存值）
                    if (array_key_exists('member_post', $category)) {
                        $catMemberPost = (int)$category['member_post'] === 1;
                    } else {
                        $catMemberPost = false;
                    }
                    ?>
                    <label id="cat-member-post-label"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
                        <input type="hidden" name="member_post" value="0">
                        <input type="checkbox" name="member_post" value="1" id="cat-member-post"
                               <?php echo $catMemberPost ? 'checked' : ''; ?>>
                        允许会员投稿（会员中心可向本栏目投稿；需同时开启所属内容模型的「允许前台投稿」）
                    </label>
                </div>
                <div class="hint" id="catMemberPostWarn" style="display:none;color:#b45309;">
                    当前栏目绑定的是非文章模型：仅当该模型的「允许前台投稿」也已开启时会员才可投稿；会员表单将按该模型字段生成，图片/附件类字段需审核后由管理员补充。
                </div>
                <div class="cat-roles" id="catRoles" style="<?php echo (!$isEntryOnly && !$linkActive && ($category['member_read'] ?? 0) == 1) ? '' : 'display:none;'; ?>">
                    <div class="cat-roles-title">谁可以看<span class="cat-roles-sub">不选表示任意登录会员</span></div>
                    <?php if (empty($catRoleList)): ?>
                    <div class="hint">暂无会员角色，可在「管理权限 → 会员角色」中新增</div>
                    <?php elseif (count($catRoleList) <= 4): ?>
                    <div class="cat-role-checks">
                        <?php foreach ($catRoleList as $roleItem): ?>
                        <label>
                            <input type="checkbox" name="member_roles[]" value="<?php echo (int)$roleItem['id']; ?>" <?php echo in_array((int)$roleItem['id'], $catRoleIds, true) ? 'checked' : ''; ?>>
                            <?php echo e($roleItem['name']); ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <select name="member_roles[]" multiple size="<?php echo min(4, max(2, count($catRoleList))); ?>">
                        <?php foreach ($catRoleList as $roleItem): ?>
                        <option value="<?php echo (int)$roleItem['id']; ?>" <?php echo in_array((int)$roleItem['id'], $catRoleIds, true) ? 'selected' : ''; ?>><?php echo e($roleItem['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <div class="hint">该名单对「仅会员可读全文」与「字段级可见性」同时生效：名单外的会员与游客同等受限。</div>
                </div>
                <details class="cat-adv" id="catAdv"<?php echo ($catModelIsSystem || $isEntryOnly || $linkActive) ? ' style="display:none;"' : ''; ?>>
                    <summary>高级：字段级可见性（仅自定义模型内容）</summary>
                    <div class="cat-adv-body">
                        <select name="member_restrict">
                            <option value="inherit" <?php echo $catRestrict === 'inherit' ? 'selected' : ''; ?>>跟随内容模型声明（推荐）</option>
                            <option value="on" <?php echo $catRestrict === 'on' ? 'selected' : ''; ?>>本栏目所有内容都要登录后才能看</option>
                            <option value="off" <?php echo $catRestrict === 'off' ? 'selected' : ''; ?>>本栏目不做字段级限制（全部公开）</option>
                        </select>
                        <div class="hint">控制本栏目下自定义模型内容的字段是否对未登录访客隐藏；选「都要登录后才能看」而内容模型未声明隐藏字段时，整篇正文按受限处理。绑定系统内置模型的栏目不受此项影响。</div>
                    </div>
                </details>
            </div>
        </div>
    </div>

    <!-- ===== 3 页面模板（专题/留言/友链：模板在各自设置页，这里只给只读指引） ===== -->
    <div class="panel" id="cat-entry-tpl-wrap"<?php echo $isEntryOnly ? '' : ' style="display:none;"'; ?>>
        <div class="panel-header"><h3>3 页面模板</h3></div>
        <div class="panel-body">
            <?php foreach ($entryTplInfo as $entryModel => $entryInfo): ?>
            <div class="cat-entry-tpl" data-model="<?php echo e($entryModel); ?>"<?php echo $currentModel === $entryModel ? '' : ' style="display:none;"'; ?>>
                <div style="font-size:14px;color:#333;margin-bottom:6px;">
                    当前生效模板：<code><?php echo e($entryInfo['tpl'] !== '' ? $entryInfo['tpl'] : $entryInfo['default']); ?></code>
                </div>
                <div class="hint">该页面的封面图、SEO 与模板在「<?php echo e($entryInfo['name']); ?>」里维护。<a href="<?php echo $entryInfo['url']; ?>">去设置</a></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ===== 3 模板设置（第三步：按所选模型挑模板） ===== -->
    <div class="panel" id="cat-tpl-panel"<?php echo ($isEntryOnly || $isPageBound || $linkActive) ? ' style="display:none;"' : ''; ?>>
        <div class="panel-header"><h3>3 模板设置</h3></div>
        <div class="panel-body">
            <div class="form-row" id="cat-tpl-normal">
                <?php
                $tplGroups   = (isset($templateGroups) && is_array($templateGroups)) ? $templateGroups : [];
                $allTemplates = array_values($templates);
                $currentList   = (string)($category['template'] ?? '');
                $currentDetail = (string)($category['article_template'] ?? '');
                $listOptions   = isset($tplGroups['list']) ? $tplGroups['list'] : $allTemplates;
                $detailOptions = isset($tplGroups['detail']) ? $tplGroups['detail'] : $allTemplates;
                // 已失效的历史值仍然保留在下拉里并标注，避免保存时被静默清空
                if ($currentList !== '' && !in_array($currentList, $listOptions, true)) {
                    $listOptions[] = $currentList;
                }
                if ($currentDetail !== '' && !in_array($currentDetail, $detailOptions, true)) {
                    $detailOptions[] = $currentDetail;
                }
                ?>
                <div class="form-group">
                    <label>列表页模板</label>
                    <select name="template" class="form-select">
                        <option value="">-- 使用默认模板(list.html) --</option>
                        <?php foreach ($listOptions as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>"
                                <?php echo $currentList === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html<?php echo in_array($tplName, $allTemplates, true) ? '' : '（已失效）'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">仅列出当前主题下的列表类模板（<?php echo e($modelName ?? ($category['model'] ?? 'article')); ?> 优先）</div>
                </div>
                <div class="form-group">
                    <label>详情页模板</label>
                    <select name="article_template" class="form-select">
                        <option value="">-- 使用默认模板(article.html) --</option>
                        <?php foreach ($detailOptions as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>"
                                <?php echo $currentDetail === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html<?php echo in_array($tplName, $allTemplates, true) ? '' : '（已失效）'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">仅列出当前主题下的详情类模板（模型专属模板优先）</div>
                </div>
            </div>
            <div class="form-row" id="cat-tpl-page" style="<?php echo ($isPageModel && !$isPageBound && !$linkActive) ? '' : 'display:none;'; ?>">
                <div class="form-group" style="flex: 1;">
                    <label>单页模板</label>
                    <select name="page_template" class="form-select">
                        <option value="">-- 使用默认单页模板(about.html) --</option>
                        <?php foreach ($allTemplates as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>"
                                <?php echo $currentList === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html<?php echo in_array($tplName, $allTemplates, true) ? '' : '（已失效）'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">单页模型下，栏目地址直接渲染这篇页面，只需要一个页面模板</div>
                </div>
            </div>
            <div class="info-box" id="cat-tpl-tip-normal">
                模板文件统一放置在 <code>template/<?php echo e(site_config('template', DEFAULT_TEMPLATE)); ?>/</code> 目录下。
                最后一步按上面所选「内容模型」挑模板：候选会随模型切换刷新，并把该模型的默认模板置顶（标注「模型默认」）。
                留空则按「模型默认模板（{模型名}_list / _detail）→ 通用模板（content_list / content_detail）」顺序回退。
                如果没有可选模板，请先在模板目录中创建 .html 文件。
            </div>
            <div class="info-box" id="cat-tpl-tip-page" style="display:none;">
                单页模型：栏目地址 <code>/栏目别名/</code> 输出绑定的那一篇页面，只使用上方「单页模板」；列表与详情模板不参与渲染。
                模板文件同样位于 <code>template/<?php echo e(site_config('template', DEFAULT_TEMPLATE)); ?>/</code> 目录，留空时使用 about.html。
            </div>
        </div>
    </div>

    <!-- ===== 提交按钮 ===== -->
    <div class="form-actions">
        <button type="submit" class="btn btn-primary">
            <?php echo $action === 'edit' ? '保存修改' : '创建栏目'; ?>
        </button>
        <a href="<?php echo admin_url('Category'); ?>" class="btn btn-default">返回列表</a>
    </div>

</form>

<?php if (!empty($hasContent) && !empty($moveTargets)): ?>
<div class="panel" style="margin-top:16px;">
    <div class="panel-header"><h3>内容迁移（换绑模型前）</h3></div>
    <div class="panel-body">
        <p class="panel-tip">
            该栏目已有内容。要把栏目换绑到其它模型，请先把内容迁移到同一模型的另一个栏目；
            勾选「迁移后删除源栏目」即为合并操作。
        </p>
        <form method="post" action="<?php echo admin_url('Category', 'moveContent'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="source_id" value="<?php echo (int)($category['id'] ?? 0); ?>">
            <div class="form-row">
                <div class="form-group">
                    <label>迁移到栏目</label>
                    <select name="target_id" class="form-select" required>
                        <option value="">-- 选择同模型栏目 --</option>
                        <?php foreach ($moveTargets as $node): ?>
                        <option value="<?php echo (int)$node['id']; ?>">
                            <?php echo e(($node['level_prefix'] ?? '') . $node['name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>合并</label>
                    <label class="checkbox-group" style="display:flex;align-items:center;gap:8px;font-weight:400;">
                        <input type="checkbox" name="merge" value="1">
                        迁移后删除源栏目
                    </label>
                </div>
            </div>
            <div class="form-actions" style="text-align:left;padding:8px 0;">
                <button type="submit" class="btn">迁移内容</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<style>
.page-header { margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 12px 20px; background: #fafafa; border-bottom: 1px solid #e8e8e8; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

/* 限制在 .settings-form 内，避免覆盖其他组件样式 */
.settings-form .form-group { margin-bottom: 16px; }
.settings-form .form-group label { display: block; margin-bottom: 6px; font-size: 14px; color: #555; font-weight: 500; }
.settings-form .form-group .required { color: #ff4d4f; }
.settings-form .form-group input[type="text"],
.settings-form .form-group input[type="number"],
.settings-form .form-group textarea,
.settings-form .form-group select {
    width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px;
    font-size: 14px; color: #333; font-family: inherit;
}
.settings-form .form-group input:focus,
.settings-form .form-group textarea:focus,
.settings-form .form-group select:focus {
    border-color: #4A6CF7; outline: none; box-shadow: 0 0 0 2px rgba(74,108,247,0.1);
}
.settings-form .form-group textarea { resize: vertical; }
.settings-form .form-group .hint { font-size: 12px; color: #999; margin-top: 4px; }

.form-row { display: flex; gap: 16px; }
.form-row .form-group { flex: 1; }

.settings-form .checkbox-group { padding-top: 4px; }
.settings-form .checkbox-group label { display: inline-flex; align-items: center; gap: 6px; font-weight: 400; cursor: pointer; }
.settings-form .checkbox-group input[type="checkbox"] { width: 16px; height: 16px; }

.info-box { background: #f0f7ff; border: 1px solid #d0e3ff; padding: 12px 16px; border-radius: 4px; font-size: 13px; color: #555; margin-top: 12px; }
.info-box code { background: #e8f0fe; padding: 1px 6px; border-radius: 3px; font-family: Consolas, monospace; color: #4A6CF7; }

.form-actions { text-align: center; padding: 20px 0; }
.form-actions .btn { margin: 0 6px; }

@media (max-width: 768px) { .form-row { flex-direction: column; gap: 0; } }

/* 栏目图片区域样式 */
.thumb-layout { display: flex; gap: 16px; align-items: flex-start; }
.thumb-preview { width: 200px; min-height: 100px; border: 1px solid #e8e8e8; border-radius: 6px; background: #fff; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.thumb-preview img { max-height: 140px; max-width: 100%; object-fit: cover; }
.thumb-placeholder { font-size: 13px; color: #999; padding: 20px; }
.thumb-info { flex: 1; }
.thumb-info input { margin-bottom: 10px; }
.thumb-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.thumb-actions .btn { font-size: 13px; padding: 4px 12px; }

@media (max-width: 768px) { 
    .thumb-layout { flex-direction: column; } 
    .thumb-preview { width: 100%; } 
}

/* ===== L1/L3：访问范围区块、预设与当前生效摘要 ===== */
.cat-presets { margin-bottom: 14px; padding: 10px 12px; background: #f7f8fa; border: 1px dashed #dcdfe6; border-radius: 4px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.cat-presets-label { font-size: 13px; color: #666; }
.cat-presets-tip { font-size: 12px; color: #999; }
.cat-preset-btn { padding: 4px 12px; font-size: 13px; border: 1px solid #dcdfe6; background: #fff; color: #555; border-radius: 3px; cursor: pointer; }
.cat-preset-btn:hover { border-color: #4A6CF7; color: #4A6CF7; }

.settings-form .cat-roles { margin: 8px 0 4px 24px; padding: 10px 12px; background: #fafbfc; border: 1px solid #eef0f3; border-radius: 4px; }
.cat-roles-title { font-size: 13px; color: #555; margin-bottom: 6px; }
.cat-roles-sub { font-size: 12px; color: #999; margin-left: 6px; }
.cat-role-checks { display: flex; flex-wrap: wrap; gap: 6px 18px; }
.cat-role-checks label { display: inline-flex; align-items: center; gap: 6px; font-weight: 400; font-size: 13px; color: #333; cursor: pointer; }
.cat-role-checks input[type="checkbox"] { width: 15px; height: 15px; }

.settings-form .cat-adv { margin-top: 10px; border: 1px solid #eef0f3; border-radius: 4px; background: #fafbfc; }
.settings-form .cat-adv > summary { padding: 8px 12px; font-size: 13px; color: #666; cursor: pointer; list-style: revert; }
.settings-form .cat-adv .cat-adv-body { padding: 4px 12px 12px; }
.settings-form .cat-adv select { width: 100%; max-width: 360px; }

.access-summary { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px 14px; margin-bottom: 16px; background: #f7f9ff; border: 1px solid #dbe4ff; border-radius: 4px; }
.access-summary-label { font-size: 13px; color: #4A6CF7; font-weight: 500; }
.access-chip { font-size: 12px; padding: 2px 10px; border-radius: 10px; background: #fff; border: 1px solid #e3e8f5; color: #555; }
.access-chip-limited { border-color: #ffd8bf; background: #fff7f0; color: #b45a00; }
.access-chip-off { border-color: #e0e0e0; background: #f5f5f5; color: #999; }
.access-summary-tip { font-size: 12px; color: #999; margin-left: auto; }
</style>

<!-- ===== 内容模型联动模板候选 ===== -->
<script>
(function () {
    var allTemplates = <?php echo json_encode(array_values($templates), JSON_UNESCAPED_UNICODE); ?>;
    var modelSel = document.getElementById('cat-model');
    if (!modelSel || !allTemplates) { return; }

    function preferred() {
        var opt = modelSel.options[modelSel.selectedIndex];
        if (!opt) { return { list: '', detail: '' }; }
        return {
            list: opt.getAttribute('data-list-template') || '',
            detail: opt.getAttribute('data-detail-template') || ''
        };
    }

    function rebuild(selectName, pref, defaultLabel, preserve) {
        var sel = document.querySelector('select[name="' + selectName + '"]');
        if (!sel) { return; }
        var keep = sel.value;
        var names = [];
        if (pref && allTemplates.indexOf(pref) !== -1) { names.push(pref); }
        for (var i = 0; i < allTemplates.length; i++) {
            if (names.indexOf(allTemplates[i]) === -1) { names.push(allTemplates[i]); }
        }

        while (sel.firstChild) { sel.removeChild(sel.firstChild); }

        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = '-- 使用默认模板(' + defaultLabel + ') --';
        sel.appendChild(empty);

        for (var j = 0; j < names.length; j++) {
            var o = document.createElement('option');
            o.value = names[j];
            o.textContent = names[j] + '.html' + (j === 0 && pref === names[0] ? '（模型默认）' : '');
            sel.appendChild(o);
        }

        if (preserve && keep && names.indexOf(keep) !== -1) {
            sel.value = keep;
        } else if (pref && names.indexOf(pref) !== -1) {
            sel.value = pref;
        }
    }

    function refresh(preserve) {
        var p = preferred();
        rebuild('template', p.list, 'list.html', preserve);
        rebuild('article_template', p.detail, 'article.html', preserve);
    }

    modelSel.addEventListener('change', function () { refresh(false); });
    refresh(true);
})();
</script>

<script>
// ===== L1/L3：访问范围联动与新建预设 =====
(function () {
    var readBox = document.getElementById('cat-member-read');
    var roleBox = document.getElementById('catRoles');
    var advBox = document.getElementById('catAdv');

    var modelSel = document.getElementById('cat-model');

    function syncRoles() {
        if (readBox && roleBox) { roleBox.style.display = readBox.checked ? '' : 'none'; }
    }

    function syncAdv() {
        if (!advBox || !modelSel) { return; }
        var opt = modelSel.options[modelSel.selectedIndex];
        var isSystem = !!(opt && opt.getAttribute('data-is-system') === '1');
        advBox.style.display = isSystem ? 'none' : '';
        if (isSystem) { advBox.open = false; }
    }

    function setCheck(name, on) {
        var el = document.querySelector('input[type="checkbox"][name="' + name + '"]');
        if (el) { el.checked = !!on; }
    }

    function setSelect(name, value) {
        var el = document.querySelector('select[name="' + name + '"]');
        if (el) { el.value = value; }
    }

    function clearRoles() {
        var els = document.querySelectorAll('[name="member_roles[]"]');
        for (var i = 0; i < els.length; i++) {
            if (els[i].type === 'checkbox') { els[i].checked = false; }
            else if (els[i].type === 'select-multiple') { els[i].selectedIndex = -1; }
        }
    }

    // 允许会员投稿：非文章模型勾选时给出提醒（是否真正可用还取决于模型开关）
    var postBox  = document.getElementById('cat-member-post');
    var postWarn = document.getElementById('catMemberPostWarn');
    function syncPost() {
        if (!postBox || !postWarn || !modelSel) { return; }
        var mdl = modelSel.value || 'article';
        postWarn.style.display = (mdl !== 'article' && postBox.checked) ? 'block' : 'none';
    }
    if (postBox) { postBox.addEventListener('change', syncPost); }
    if (modelSel) { modelSel.addEventListener('change', syncPost); }

    // 入口型模型（专题/留言/友链）：只承载一个固定页面，
    // 链接设置（转向）、图片、SEO、关键词、描述、快速预设、访问范围与模板设置一律收起。
    // 单页模型不在此列：单页需要「单页模板」与页面正文，且允许挂在父栏目下。
    // 服务端已按「当前模型」渲染初始可见性；此处补前端联动，避免新建页先选文章、再切入口型时残留一堆无意义字段。
    // 该集合是「入口型」的唯一判定源，供下方 syncPanel() 复用，避免两处各写一份导致漂移。
    var ENTRY_MODELS = ['topic', 'guestbook', 'link'];
    window.CAT_ENTRY_MODELS = ENTRY_MODELS;
    // 图片/SEO/关键词/描述不在此列：留言、友链这类「有自己的页面」的入口型栏目要保留，
    // 由下方 syncPanel() 里的 hideContent 按「是否为跳转型」决定。
    var ENTRY_BLOCKS = [
        'cat-link-group', 'cat-presets', 'cat-tpl-panel',
        'cat-member-read-label', 'cat-member-post-label'
    ];
    var parentSel    = document.querySelector('select[name="parent_id"]');
    var parentHidden = document.getElementById('cat-parent-hidden');
    function syncEntry() {
        if (!modelSel) { return; }
        var isEntry = ENTRY_MODELS.indexOf(modelSel.value) !== -1;
        for (var i = 0; i < ENTRY_BLOCKS.length; i++) {
            var el = document.getElementById(ENTRY_BLOCKS[i]);
            if (el) { el.style.display = isEntry ? 'none' : ''; }
        }
        if (parentSel) {
            if (isEntry) {
                parentSel.value = '0';
                parentSel.setAttribute('disabled', 'disabled');
            } else {
                parentSel.removeAttribute('disabled');
            }
        }
        if (parentHidden) { parentHidden.disabled = !isEntry; }
    }

    if (readBox) { readBox.addEventListener('change', syncRoles); }
    if (modelSel) { modelSel.addEventListener('change', syncAdv); }
    if (modelSel) { modelSel.addEventListener('change', syncEntry); }
    syncRoles();
    syncAdv();
    syncPost();

    var PRESETS = {
        public:     { visible: 1, read: 0, restrict: 'inherit', open: false },
        member:     { visible: 1, read: 1, restrict: 'inherit', open: false },
        restricted: { visible: 1, read: 1, restrict: 'inherit', open: true }
    };
    var btns = document.querySelectorAll('.cat-preset-btn');
    function applyPreset(name) {
        var cfg = PRESETS[name];
        if (!cfg) { return; }
        setCheck('is_visible', cfg.visible);
        setCheck('member_read', cfg.read);
        setSelect('member_restrict', cfg.restrict);
        clearRoles();
        syncRoles();
        if (advBox) { advBox.open = !!cfg.open; }
    }
    for (var i = 0; i < btns.length; i++) {
        btns[i].addEventListener('click', function () { applyPreset(this.getAttribute('data-preset')); });
    }
})();
</script>

<!-- ===== 单页内容区：随模型切换显示 + 富文本编辑器（首次显示时初始化） ===== -->
<?php
if (!class_exists(\qbcms\Core\Editor::class)) {
    $__editorCore = dirname(__DIR__, 2) . '/app/Core/Editor.php';
    if (is_file($__editorCore)) {
        require_once $__editorCore;
    }
    unset($__editorCore);
}
$catEditorType = \qbcms\Core\Editor::currentId();
if ($catEditorType !== 'kindeditor'):
    require_once __DIR__ . '/editor.php';
    editor_scripts();
?>
<script>
window.catInitPageEditor = function () {
    <?php editor_init('#cat-page-content', ['height' => '420px']); ?>
};
</script>
<?php else: ?>
<link rel="stylesheet" href="<?php echo e('assets/kindeditor/themes/default/default.css'); ?>">
<script src="<?php echo e('assets/kindeditor/kindeditor-all-min.js'); ?>"></script>
<script src="<?php echo e('assets/kindeditor/lang/zh-CN.js'); ?>"></script>
<script src="<?php echo e('assets/kindeditor/plugins/multiimage/multiimage.html5.js'); ?>"></script>
<script>
window.catInitPageEditor = function () {
    if (!window.KindEditor || typeof window.KindEditor.create !== 'function') { return; }
    if (window.__catPageEditor) { return; }
    // 直接 create：本脚本位于编辑器脚本之后，KindEditor 已就绪；
    // 不使用 KindEditor.ready（页面进入时其 ready 队列已触发完，回调不会再次执行）
    window.__catPageEditor = window.KindEditor.create('#cat-page-content', {
        uploadJson: '<?php echo media_upload_url(); ?>',
        imageSizeLimit: '<?php echo \qbcms\Core\MediaPicker::clientImageSizeLimit(); ?>',
        fileManagerJson: '<?php echo media_browse_url(); ?>',
        allowFileManager: true,
        // v1.11.0：正文区字号与 TinyMCE 对齐（原为浏览器默认，观感偏小）
        cssData: 'body{font-size:14px;line-height:1.7;}',
        width: '100%',
        height: '420px'
    });
};
</script>
<?php endif; ?>
<script>
(function () {
    var bodyGroup = document.getElementById('cat-page-body-group');
    var modelSel = document.getElementById('cat-model');
    var nameInput = document.getElementById('cat-name');
    var aliasInput = document.querySelector('input[name="alias"]');
    if (!modelSel) { return; }

    var editorReady = false;
    var infoTag = document.getElementById('cat-page-info-tag');
    var nameTag = document.getElementById('cat-page-name-tag');

    // 别名自动生成：仅当别名为空或仍由系统自动生成时跟随栏目名称
    var aliasAuto = !!aliasInput && aliasInput.value.trim() === '';
    var aliasTimer = null;
    var lastNameAuto = '';

    function fetchAlias() {
        if (!aliasInput || !nameInput || !aliasAuto) { return; }
        if (aliasInput.value.trim() !== '' && aliasInput.value !== lastNameAuto) { return; }
        var name = nameInput.value.trim();
        if (!name) { return; }
        var url = '<?php echo admin_url('Category', 'slug'); ?>' + '&name=' + encodeURIComponent(name);
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!aliasAuto || !d || typeof d.alias !== 'string' || d.alias === '') { return; }
                aliasInput.value = d.alias;
                lastNameAuto = d.alias;
            })
            .catch(function () {});
    }

    
    var presetBox = document.getElementById('cat-presets');
    var readLabel = document.getElementById('cat-member-read-label');
    var postLabel = document.getElementById('cat-member-post-label');
    var postWarnBox = document.getElementById('catMemberPostWarn');
    var rolesBox = document.getElementById('catRoles');
    var advBox = document.getElementById('catAdv');
    // 记录初始显隐，切回非留言模型时原样恢复
    var presetDefault = presetBox ? presetBox.style.display : '';
    var readDefault = readLabel ? readLabel.style.display : '';
    var postDefault = postLabel ? postLabel.style.display : '';
    var rolesDefault = rolesBox ? rolesBox.style.display : '';
    var advDefault = advBox ? advBox.style.display : '';
    var imageGroup = document.getElementById('cat-image-group');
    var seoGroup = document.getElementById('cat-seo-group');
    var kwGroup = document.getElementById('cat-kw-group');
    var descGroup = document.getElementById('cat-desc-group');
    var tplPanel = document.getElementById('cat-tpl-panel');
    var topicGroup = document.getElementById('cat-topic-group');
    var tplNormal = document.getElementById('cat-tpl-normal');
    var tplPage = document.getElementById('cat-tpl-page');
    var tplTipNormal = document.getElementById('cat-tpl-tip-normal');
    var tplTipPage = document.getElementById('cat-tpl-tip-page');
    var pageLinkGroup = document.getElementById('cat-page-link-group');
    var pageLinkSel = document.getElementById('cat-page-link');

    var linkGroup = document.getElementById('cat-link-group');
    var linkTypeSel = document.getElementById('cat-link-type');
    var linkCat = document.getElementById('cat-link-cat');
    var linkContent = document.getElementById('cat-link-content');
    var linkUrlInput = document.getElementById('cat-link-url');
    var linkHint = document.getElementById('cat-link-hint');
    var linkTargetLabel = document.getElementById('cat-link-target-label');

    function syncLink() {
        if (!linkTypeSel) { return; }
        var t = linkTypeSel.value;
        var hints = {
            category: '选择站内栏目：前台访问时跳到该栏目地址',
            content: '选择站内内容（单页）：前台访问时跳到该单页地址',
            external: '填写完整外部地址，需以 http:// 或 https:// 开头',
            file: '填写站内文件路径，如 /uploads/file/xxx.pdf',
            mail: '填写收件邮箱，前台会以 mailto: 打开',
            default: '留空则按栏目自身页面访问'
        };
        if (linkHint) { linkHint.textContent = hints[t] || hints.default; }
        if (linkCat) { linkCat.disabled = (t !== 'category'); linkCat.style.display = (t === 'category') ? '' : 'none'; }
        if (linkContent) { linkContent.disabled = (t !== 'content'); linkContent.style.display = (t === 'content') ? '' : 'none'; }
        if (linkUrlInput) {
            var textMode = (t === 'external' || t === 'file' || t === 'mail');
            linkUrlInput.disabled = !textMode;
            linkUrlInput.style.display = textMode ? '' : 'none';
            linkUrlInput.placeholder = (t === 'mail') ? 'name@example.com' : (t === 'file' ? '/uploads/file/xxx.pdf' : 'https://example.com');
        }
        if (linkTargetLabel) {
            linkTargetLabel.style.display = (t === 'external' || t === 'file') ? '' : 'none';
        }
    }

    function syncPanel() {
        var isPage = (modelSel.value === 'page');
        var isPageBound = isPage && pageLinkSel && pageLinkSel.value !== '0';
        var isLinkActive = linkTypeSel && linkTypeSel.value !== 'default';
        if (pageLinkGroup) { pageLinkGroup.style.display = isPage ? '' : 'none'; }
        if (bodyGroup) { bodyGroup.style.display = (isPage && !isPageBound && !isLinkActive) ? '' : 'none'; }
        if (infoTag) { infoTag.style.display = isPage ? '' : 'none'; }
        if (nameTag) { nameTag.style.display = isPage ? '' : 'none'; }
        // 专题模型才显示「关联专题」
        if (topicGroup) { topicGroup.style.display = (modelSel.value === 'topic') ? '' : 'none'; }

        // 留言/专题/友链：只留栏目名称等入口信息，隐藏重复的图片/SEO/描述/模板
        var isGuestbook = (modelSel.value === 'guestbook');
        // 与上方 ENTRY_MODELS 同源判定（友链此前漏判，导致入口型栏目的链接设置/快速预设/访问范围/模板设置又被打回可见）
        var entryModels = window.CAT_ENTRY_MODELS || ['topic', 'guestbook', 'link'];
        var isEntryOnly = entryModels.indexOf(modelSel.value) !== -1;
        // 入口型栏目自身已有目标，隐藏通用转向；切回内容型恢复
        if (linkGroup) { linkGroup.style.display = (isEntryOnly || isPageBound) ? 'none' : ''; }
        // 图片/SEO/描述：专题、留言、友链的页面外观统一在各自设置页维护，栏目里不再承担；
        // 绑定已有单页、转向生效时同样隐藏。
        var hideContent = (isEntryOnly || isPageBound || isLinkActive);
        if (imageGroup) { imageGroup.style.display = hideContent ? 'none' : ''; }
        if (seoGroup) { seoGroup.style.display = hideContent ? 'none' : ''; }
        if (kwGroup) { kwGroup.style.display = hideContent ? 'none' : ''; }
        if (descGroup) { descGroup.style.display = hideContent ? 'none' : ''; }
        // 模板设置：入口型一律收起（留言本、友链页的模板由内核固定）
        var hideTpl = (isEntryOnly || isPageBound || isLinkActive);
        if (tplPanel) { tplPanel.style.display = hideTpl ? 'none' : ''; }
        // 专题/留言/友链：只显示当前模型对应的「当前生效模板 + 去设置」指引
        var entryTplWrap = document.getElementById('cat-entry-tpl-wrap');
        if (entryTplWrap) {
            entryTplWrap.style.display = isEntryOnly ? '' : 'none';
            var entryTplItems = entryTplWrap.querySelectorAll('.cat-entry-tpl');
            for (var ti = 0; ti < entryTplItems.length; ti++) {
                entryTplItems[ti].style.display = entryTplItems[ti].getAttribute('data-model') === modelSel.value ? '' : 'none';
            }
        }
        // 留言模型：这些访问控制项对留言本不生效，整组隐藏
        if (presetBox) { presetBox.style.display = (isEntryOnly || isLinkActive) ? 'none' : presetDefault; }
        if (readLabel) { readLabel.style.display = (isEntryOnly || isLinkActive) ? 'none' : readDefault; }
        if (postLabel) { postLabel.style.display = (isEntryOnly || isLinkActive) ? 'none' : postDefault; }
        if (postWarnBox && (isEntryOnly || isLinkActive)) { postWarnBox.style.display = 'none'; }
        if (rolesBox) { rolesBox.style.display = (isEntryOnly || isLinkActive) ? 'none' : rolesDefault; }
        if (advBox) { advBox.style.display = (isEntryOnly || isLinkActive) ? 'none' : advDefault; }
        // 单页模型下模板设置只保留「单页模板」
        if (tplNormal) { tplNormal.style.display = isPage ? 'none' : ''; }
        if (tplPage) { tplPage.style.display = (isPage && !isPageBound && !isLinkActive) ? '' : 'none'; }
        if (tplTipNormal) { tplTipNormal.style.display = isPage ? 'none' : ''; }
        if (tplTipPage) { tplTipPage.style.display = (isPage && !isPageBound && !isLinkActive) ? '' : 'none'; }
        // 非文章模型去掉「如：新闻动态」的示例提示（与所选模型不符）
        if (nameInput) { nameInput.placeholder = (modelSel.value === 'article') ? '如：新闻动态' : ''; }
        if (!isPage || isPageBound || isLinkActive) { return; }
        if (!editorReady && typeof window.catInitPageEditor === 'function') {
            editorReady = true;
            try { window.catInitPageEditor(); } catch (e) {}
        }
    }

    modelSel.addEventListener('change', syncPanel);
    if (pageLinkSel) { pageLinkSel.addEventListener('change', syncPanel); }
    if (linkTypeSel) {
        linkTypeSel.addEventListener('change', function () { syncLink(); syncPanel(); });
    }
    syncLink();

    if (nameInput) {
        nameInput.addEventListener('input', function () {
            if (!aliasAuto) { return; }
            if (aliasTimer) { clearTimeout(aliasTimer); }
            aliasTimer = setTimeout(fetchAlias, 300);
        });
    }
    if (aliasInput) {
        // 用户手改别名后不再自动覆盖；清空则恢复自动生成
        aliasInput.addEventListener('input', function () {
            aliasAuto = aliasInput.value.trim() === '';
        });
    }

    syncPanel();
})();
</script>

<!-- ===== 栏目图片上传（MediaPicker 统一入口：本地选择 + 上传 + 文件库） ===== -->
<script><?php echo \qbcms\Core\MediaPicker::pickerJS(); ?></script>