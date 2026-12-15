<?php
/**
 * ContentModelController - 后台「内容模型」管理与通用内容 CRUD
 *
 * 职责：
 *   1. 模型管理：列出 / 新建 / 编辑 / 删除动态内容模型（字段引擎）。
 *      系统内置模型（文章 / 单页 / 专题）只读：可查看，禁止编辑与删除。
 *   2. 内容管理：对任意动态模型做列表 / 新增 / 编辑 / 删除，
 *      表单控件由字段类型驱动，无需为每个内容类型写专用控制器与视图。
 *
 * 依赖：qbcms\Core\Db\ModelStore（元数据与结构）、qbcms\Core\DynamicModel（内容 CRUD）、
 *       qbcms\Core\ModelRegistry（字段定义与表单控件描述）、qbcms\Core\Manifest（字段类型白名单）。
 *
 * 权限：本控制器映射到权限标识 content_model（见 _rbac_permission_map.md）。
 *
 * @package adminc
 */
namespace adminc;

use qbcms\Core\ContentCapabilities;
use qbcms\Core\ContentModelPresets;
use qbcms\Core\Controller;
use qbcms\Core\Db\ModelStore;
use qbcms\Core\DynamicModel;
use qbcms\Core\Log;
use qbcms\Core\Manifest;
use qbcms\Core\ModelRegistry;

class ContentModelController extends Controller
{
    /** @var ModelStore */
    private $store;

    /** @var int 内容列表每页条数 */
    const PER_PAGE = 20;

    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->store = new ModelStore($this->db, null, ModelRegistry::instance());
    }

    /**
     * 重活前置：把会话数据写盘并释放 PHP 会话文件锁
     *
     * 背景：index()/content() 每次都会做表结构自愈（DDL + 内置模型播种）。PHP 默认在请求
     * 结束才写 session 文件；一旦请求耗时过长被 FastCGI/IIS 终止，本次会话写入随之丢失，
     * 下一次点击就被 checkAdminLogin() 判定为未登录，表现为「点内容模型 → 跳回登录页」。
     * 先 session_write_close() 后登录态已落盘；渲染需要 CSRF token 时由 ensure_session() 重开。
     *
     * @return void
     */
    private function releaseSessionForSchemaWork()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    // ================================================================
    // 一、模型管理
    // ================================================================

    /**
     * 模型列表
     */
    public function index()
    {
        // 模型（定义）管理需精确持有 content_model，模型内容子键不可进入
        if (!$this->hasPermission('content_model')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        // 结构自愈是本页唯一的重活（建表/加列/播种），MySQL 大表上可能耗时数十秒：
        // 先把会话落盘并释放文件锁，避免请求超时或被 IIS 终止时会话没写回，
        // 导致下一次点击被当成未登录而踢回登录页（多站点反馈的「点内容模型就退出」）。
        $this->releaseSessionForSchemaWork();
        $error = '';
        try {
            $models = $this->store->listModels(false);
        } catch (\Throwable $e) {
            $models = [];
            $error = '模型结构自愈失败：' . $e->getMessage();
            error_log('[QBCMS ContentModel] listModels failed: ' . $e->getMessage());
        }
        $schemaErrors = $this->store->schemaErrors();
        if ($error === '' && !empty($schemaErrors)) {
            $error = implode('；', $schemaErrors);
        }
        $this->adminDisplay('content_model_index', [
            'models' => $models,
            'error'  => $error,
            'admin'  => $this->getAdmin(),
        ]);
    }

    /**
     * 新建模型（GET 显示表单 / POST 提交）
     */
    public function create()
    {
        // 新建模型（定义）需精确持有 content_model
        if (!$this->hasPermission('content_model')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($this->isPost()) {
            $this->save();
            return;
        }
        // 常用模型预设：选择后预填模型信息与字段；
        // 模型标识、数据表名、URL 前缀固定为预设标识，其余内容与字段可继续修改。
        $presetKey = strtolower(trim((string)input('preset', '', 'get')));
        $presets   = ContentModelPresets::all();
        $preset    = ContentModelPresets::get($presetKey);
        if ($preset === null) {
            $presetKey = '';
        }
        $model  = [];
        $fields = [];
        if ($preset !== null) {
            $presetOptions = isset($preset['options']) && is_array($preset['options']) ? $preset['options'] : [];
            $presetOptions['url_mode']   = 'prefix';
            $presetOptions['url_prefix'] = $presetKey;
            $model = [
                'name'        => $presetKey,
                'title'       => (string)$preset['title'],
                'table'       => $presetKey,
                'description' => (string)$preset['description'],
                'status'      => 1,
                'sort_order'  => (int)$preset['sort_order'],
                'options'     => $presetOptions,
            ];
            $fields = $preset['fields'];
        }
        $existingPresets = [];
        foreach ($presets as $pk => $pv) {
            if ($this->store->findModel($pk) !== null) {
                $existingPresets[$pk] = true;
            }
        }
        $this->adminDisplay('content_model_form', [
            'action'          => 'create',
            'model'           => $model,
            'fields'          => $fields,
            'fieldTypes'      => Manifest::fieldTypes(),
            'memberRoles'     => $this->memberRoleOptions(),
            'admin'           => $this->getAdmin(),
            'presets'         => $presets,
            'presetKey'       => $presetKey,
            'presetLocked'    => $preset !== null,
            'existingPresets' => $existingPresets,
        ]);
    }

    /**
     * 编辑模型（GET 显示表单 / POST 提交）
     */
    public function edit()
    {
        // 字段/定义编辑需精确持有 content_model
        if (!$this->hasPermission('content_model')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        // 同 index()：列表页也会触发结构自愈，先释放会话锁再干活
        $this->releaseSessionForSchemaWork();
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        // 内置模型允许进入「字段管理」：内置字段不可删、不可改字段名与类型，
        // 但可改显示名/必填/可搜索/排序，并可新增与维护自定义字段。
        if ($this->isPost()) {
            $this->save();
            return;
        }
        $this->adminDisplay('content_model_form', [
            'action'      => 'edit',
            'model'       => $def,
            'fields'      => $def['fields'],
            'fieldTypes'  => Manifest::fieldTypes(),
            'memberRoles' => $this->memberRoleOptions(),
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 保存模型（供 create/edit 的 POST 分支调用）
     */
    private function save()
    {
        if (!$this->hasPermission('content_model')) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return;
        }
        $action = (string)input('action', 'create', 'post');

        // 常用模型预设：新建时若携带预设标识，模型标识与数据表名强制以预设为准，
        // 避免前端改动导致预设字段与表结构错位；标题、说明、字段等仍取提交值。
        $presetKey = strtolower(trim((string)input('preset', '', 'post')));
        $presetApplied = ($action === 'create' && ContentModelPresets::has($presetKey));
        // 克隆为自定义标识：product2 / en_product 等。留空或与预设同名时沿用预设标识，
        // 表名与 URL 前缀跟随最终标识，字段与模板从预设复制，互不影响。
        $presetName = $presetApplied ? strtolower(trim((string)input('preset_name', '', 'post'))) : '';
        if ($presetName !== '' && !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $presetName)) {
            redirect(admin_url('ContentModel', 'create', ['preset' => $presetKey])
                . '&error=' . urlencode('自定义模型标识需以小写字母开头，仅含小写字母、数字与下划线'));
            return;
        }
        $name = $presetApplied
            ? ($presetName !== '' ? $presetName : $presetKey)
            : strtolower(trim((string)input('name', '', 'post')));

        $meta = [
            'name'        => $name,
            'title'       => (string)input('title', '', 'post'),
            'table'       => $presetApplied ? $name : (string)input('table', '', 'post'),
            'description' => (string)input('description', '', 'post'),
            'status'      => (int)input('status', 1, 'post'),
            'sort_order'  => (int)input('sort_order', 0, 'post'),
        ];
        $duplicateFields = [];
        $fields = $this->collectFieldsFromPost($duplicateFields);

        // 预设套用：textarea 类字段的 placeholder/hint 由字段 options 承载，而字段表里该类型的
        // options 输入框是禁用的、不随表单提交，保存后会被清成空数组（新装站点因此丢失示例与说明）。
        // 这里按预设定义把空缺的 options 补回；用户已提交的 options 一律不覆盖。
        if ($presetApplied) {
            $presetDef    = ContentModelPresets::get($presetKey);
            $presetFields = (isset($presetDef['fields']) && is_array($presetDef['fields'])) ? $presetDef['fields'] : [];
            foreach ($fields as $pfn => $pfdef) {
                if (!empty($pfdef['options'])) {
                    continue;
                }
                if (empty($presetFields[$pfn]['options']) || !is_array($presetFields[$pfn]['options'])) {
                    continue;
                }
                $fields[$pfn]['options'] = $presetFields[$pfn]['options'];
            }
        }
        if (!empty($duplicateFields)) {
            // 字段名即数据表列名，重复会被静默合并成一列；必须拒绝并明确指出是哪几个
            $errUrl = ($action === 'edit')
                ? admin_url('ContentModel', 'edit', ['name' => $name])
                : admin_url('ContentModel', 'create');
            redirect($errUrl . '&error=' . urlencode(
                '字段名重复：' . implode('、', $duplicateFields)
                . '。字段名是数据表列名，必须唯一（不区分大小写），请修改后重新提交。'
            ));
            return;
        }

        // ---- 系统内置模型：走「内置字段锁定 + 自定义字段可扩展」专用保存路径 ----
        // 仅开放字段元数据编辑：内置字段结构（name/type/length/index）以内置声明为准，
        // 可改显示名（label_locked 除外）、必填、可搜索、默认值、排序；
        // 可新增 / 修改 / 删除自定义字段（删除前若已有数据须二次确认）。
        // 模型级标题、表名、状态、URL 配置一律不改（由系统维护）。
        if ($action === 'edit') {
            $existing = $this->store->findModel($name);
            if (!empty($existing['is_system'])) {
                // 内置模型的「允许前台投稿」属于模型能力配置（options），仍允许单独调整
                if (isset($_POST['member_post'])) {
                    $this->store->setModelOption($name, 'member_post', ((int)input('member_post', 0, 'post') === 1) ? 1 : 0);
                }
                $confirmDelete = ((int)input('field_confirm', 0, 'post') === 1);
                try {
                    $this->store->saveBuiltinFields($name, $meta, $fields, $confirmDelete);
                } catch (\Throwable $e) {
                    redirect(admin_url('ContentModel', 'edit', ['name' => $name]) . '&error=' . urlencode($e->getMessage()));
                    return;
                }
                redirect(admin_url('ContentModel') . '&saved=1');
                return;
            }
        }

        // ---- URL 命名配置（写入 options JSON，不改表结构）----
        $urlMode = strtolower(trim((string)input('url_mode', 'prefix', 'post')));
        if ($urlMode !== 'category') {
            $urlMode = 'prefix';
        }
        $urlPrefix = trim((string)input('url_prefix', '', 'post'));
        $urlPrefix = preg_replace('/[^A-Za-z0-9-]/', '', $urlPrefix);
        $urlPrefix = strtolower($urlPrefix);
        if ($presetApplied) {
            $urlMode   = 'prefix';
            $urlPrefix = $name;
        }
        if ($urlMode === 'category') {
            $urlPrefix = $name;
        } elseif ($urlPrefix === '') {
            $urlPrefix = $name;
        }
        if ($urlMode === 'prefix' && $name !== '') {
            $conflict = $this->validateUrlPrefix($urlPrefix, $name);
            if ($conflict !== '') {
                $errUrl = ($action === 'edit')
                    ? admin_url('ContentModel', 'edit', ['name' => $name])
                    : admin_url('ContentModel', 'create');
                redirect($errUrl . '&error=' . urlencode($conflict));
                return;
            }
        }
        $options = [];
        if ($action === 'edit') {
            $oldDef = $this->store->findModel($name);
            if (is_array($oldDef) && isset($oldDef['options']) && is_array($oldDef['options'])) {
                $options = $oldDef['options'];
            }
        } elseif ($presetApplied) {
            // 预设自带的展示参数与模板名随模型一起复制（列表/详情模板不会被派生成 product2_list）
            $presetDef = ContentModelPresets::get($presetKey);
            if (is_array($presetDef) && isset($presetDef['options']) && is_array($presetDef['options'])) {
                $options = $presetDef['options'];
            }
        }
        $options['url_mode']   = $urlMode;
        $options['url_prefix'] = $urlPrefix;
        // ---- 前台投稿开关（写入 options JSON，不改表结构）----
        // 与栏目级「允许会员投稿」共同决定会员投稿下拉；非文章模型开启时后台提示需同时打开栏目开关。
        $options['member_post'] = ((int)input('member_post', 0, 'post') === 1) ? 1 : 0;
        // ---- 模型能力开关（声明式能力表驱动：写入 options JSON）----
        // 列型能力：关闭时只停用渲染与写入白名单，不回滚物理列（避免数据丢失）。
        // 门控型能力：不建物理列，开关与主体维度由消费点（前台渲染 / 受理端 / 读取端）读取。
        // 统一做「等于 1 才为 1，否则为 0」的归一化，避免空值阻塞写入。
        foreach (ContentCapabilities::available() as $capKey => $capDef) {
            $options[$capKey] = ((int)input($capKey, 0, 'post') === 1) ? 1 : 0;
            if ($capDef['audienceKey'] !== '') {
                $audience = (string)input($capDef['audienceKey'], $capDef['audience'], 'post');
                if (!in_array($audience, [
                    ContentCapabilities::AUDIENCE_GUEST,
                    ContentCapabilities::AUDIENCE_MEMBER,
                    ContentCapabilities::AUDIENCE_ROLE,
                ], true)) {
                    $audience = $capDef['audience'];
                }
                $options[$capDef['audienceKey']] = $audience;

                // 主体为「仅指定角色」时记录角色白名单；其它主体与空白名单一律清除，避免残留旧配置
                $rolesKey = ContentCapabilities::audienceRolesKey($capKey);
                $roles    = [];
                if ($audience === ContentCapabilities::AUDIENCE_ROLE
                    && isset($_POST[$rolesKey]) && is_array($_POST[$rolesKey])) {
                    foreach ($_POST[$rolesKey] as $rid) {
                        $rid = (int)$rid;
                        if ($rid > 0 && !in_array($rid, $roles, true)) {
                            $roles[] = $rid;
                        }
                    }
                }
                if (!empty($roles)) {
                    $options[$rolesKey] = $roles;
                } else {
                    unset($options[$rolesKey]);
                }
            }
        }

        // ---- 会员受限字段（模型层声明，逐字段门控）----
        // 只接受本模型实际存在的字段名（白名单在保存时校验），字段被移除后自动从清单中剔除；
        // 清单为空即表示该模型不做字段级会员限制，同时移除旧键，避免残留失效配置。
        $restrictedRaw = (isset($_POST['restricted_fields']) && is_array($_POST['restricted_fields']))
            ? $_POST['restricted_fields'] : [];
        $restricted    = [];
        if (!empty($restrictedRaw)) {
            $validFieldNames = array_keys($fields);
            foreach ($restrictedRaw as $rfName) {
                $rfName = (string)$rfName;
                if ($rfName !== ''
                    && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $rfName)
                    && in_array($rfName, $validFieldNames, true)
                    && !in_array($rfName, $restricted, true)) {
                    $restricted[] = $rfName;
                }
            }
        }
        if (!empty($restricted)) {
            $options[ContentCapabilities::OPTION_RESTRICTED_FIELDS] = $restricted;
        } else {
            unset($options[ContentCapabilities::OPTION_RESTRICTED_FIELDS]);
        }
        $meta['options'] = $options;

        $backUrl = ($action === 'edit')
            ? admin_url('ContentModel', 'edit', ['name' => $name])
            : admin_url('ContentModel', 'create');

        try {
            if ($action === 'edit') {
                $this->store->updateModel($name, $meta, $fields);
            } else {
                $this->store->createModel($meta, $fields);
                $this->generateTemplates($name);
            }
        } catch (\Throwable $e) {
            redirect($backUrl . '&error=' . urlencode($e->getMessage()));
            return;
        }
        // 模型保存成功后，按特性开关补齐内容表物理列（只增列，幂等）
        $this->syncFeatureColumns($name, $options);
        // 能力开关（含门控型与主体维度）变更后，按模型全量重建历史详情静态页：
        // 现有 trigger('model', ['name'=>..]) 在无 id 时会早退、不重建历史详情，
        // 只重建单条详情与模型列表页，故关闭评论后旧静态页会残留评论区。
        // refreshModelAll() 是实例方法（trigger() 才是静态入口），必须实例化后调用；
        // 静态刷新失败不应阻断模型保存主流程，故做兜底。
        try {
            (new \qbcms\Core\StaticHtml())->refreshModelAll($name);
        } catch (\Throwable $e) {
            // 静默：保存已成功，静态刷新交由后续重新生成兜底
        }
        $this->clearTplCache();
        redirect(admin_url('ContentModel') . '&saved=1');
    }

    /**
     * 按「模型特性开关」补内容表物理列（置顶 / 推荐）
     *
     * 说明：
     *   - 列型能力的物理列不在字段引擎管辖范围内（字段列一律 nullable 无 default），
     *     故直接走 DDL::addColumn，列定义取自声明式能力表的 columnDef（int NOT NULL DEFAULT 0）。
     *   - 只增列不删列：开关关闭时不回滚物理列，避免数据丢失；渲染与写入侧通过白名单
     *     （DynamicModel::featureColumns() ∩ actualColumns）自动失效，安全无副作用。
     *   - 仅对自定义内容表生效，内置模型（article/page/topic）不在此处理。
     *
     * @param string $name    模型标识
     * @param array  $options 已组装的模型 options
     * @return void
     */
    private function syncFeatureColumns($name, array $options)
    {
        $def = $this->store->findModel($name);
        if (!is_array($def) || !empty($def['is_system'])) {
            return;
        }
        $table = isset($def['table']) ? (string)$def['table'] : '';
        if ($table === '') {
            return;
        }
        $featureMap = ContentCapabilities::columnMap();
        $ddl = $this->store->ddl();
        if (!$ddl->hasTable($table)) {
            return;
        }
        foreach ($featureMap as $optKey => $column) {
            if (empty($options[$optKey]) || $ddl->hasColumn($table, $column)) {
                continue;
            }
            $capDef = ContentCapabilities::get($optKey);
            $columnDef = (is_array($capDef) && !empty($capDef['columnDef']))
                ? $capDef['columnDef']
                : ['type' => 'int', 'nullable' => false, 'default' => 0];
            try {
                $ddl->addColumn($table, $column, $columnDef);
            } catch (\Throwable $e) {
                // 补列失败不阻断保存：模型仍可用，仅特性列缺失（渲染/写入侧自动失效）
            }
        }
    }

    /**
     * 校验模型的 URL 前缀是否可用（新建 / 编辑共用）
     *
     * 规则：
     *   1. 格式 [a-z][a-z0-9-]{0,62}
     *   2. 不得与系统保留地址（Manifest::RESERVED_SEGMENTS）冲突
     *   3. 不得与其它自定义模型（url_mode=prefix）的前缀冲突
     *   4. 不得与任何栏目别名冲突；放行「别名 == 本模型前缀」的绑定情形
     *
     * @param string $prefix   候选前缀
     * @param string $selfName 当前模型标识（编辑时跳过自身）
     * @return string 冲突说明（可用时为空字符串）
     */
    private function validateUrlPrefix($prefix, $selfName)
    {
        $prefix = strtolower(trim((string)$prefix));
        if ($prefix === '') {
            return 'URL 前缀不能为空';
        }
        if (!preg_match('/^[a-z][a-z0-9-]{0,62}$/', $prefix)) {
            return 'URL 前缀格式不合法：需以小写字母开头，可含小写字母、数字与连字符';
        }
        if (in_array($prefix, Manifest::RESERVED_SEGMENTS, true)) {
            return 'URL 前缀 "' . $prefix . '" 与系统保留地址冲突，请更换';
        }

        $models = $this->store->listModels(true);
        foreach ($models as $mname => $mdef) {
            $mname = strtolower(trim((string)$mname));
            if ($mname === '' || $mname === (string)$selfName) {
                continue;
            }
            if (!empty($mdef['is_system'])) {
                continue;
            }
            $opts = isset($mdef['options']) && is_array($mdef['options']) ? $mdef['options'] : [];
            $mode = isset($opts['url_mode']) ? strtolower(trim((string)$opts['url_mode'])) : 'prefix';
            if ($mode === 'category') {
                continue;
            }
            $other = isset($opts['url_prefix']) ? strtolower(trim((string)$opts['url_prefix'])) : '';
            if ($other === '') {
                $other = $mname;
            }
            if ($other !== '' && $other === $prefix) {
                $title = (isset($mdef['title']) && $mdef['title'] !== '') ? (string)$mdef['title'] : $mname;
                return 'URL 前缀 "' . $prefix . '" 已被内容模型「' . $title . '」占用，请更换';
            }
        }

        $conf = $this->aliasConflictModel($prefix);
        if ($conf !== null) {
            list($ownerModel, $ownerName) = $conf;
            if ($ownerModel !== (string)$selfName) {
                return 'URL 前缀 "' . $prefix . '" 与栏目「' . $ownerName . '」的别名冲突，请更换';
            }
        }
        return '';
    }

    /**
     * 查找占用指定别名的栏目（模型前缀与栏目别名冲突守卫）
     *
     * @param string $alias 栏目别名
     * @return array|null 命中返回 [栏目绑定模型, 栏目名称]，无冲突返回 null
     */
    private function aliasConflictModel($alias)
    {
        $alias = trim((string)$alias);
        if ($alias === '') {
            return null;
        }
        try {
            $row = $this->db->fetch(
                'SELECT name, model FROM ' . $this->db->table('categories')
                . ' WHERE alias = ? AND alias != ? LIMIT 1',
                [$alias, '']
            );
        } catch (\Throwable $e) {
            return null;
        }
        if (is_array($row)) {
            $owner = (isset($row['model']) && $row['model'] !== '') ? strtolower(trim((string)$row['model'])) : '';
            $cname = isset($row['name']) ? (string)$row['name'] : $alias;
            return [$owner, $cname];
        }
        return null;
    }

    /**
     * 新建模型后落一份前台模板骨架，避免新模型「有数据无模板」
     *
     * 仅在目标文件不存在时生成，绝不覆盖用户已有模板；
     * 生成失败不影响模型创建结果。
     *
     * @param string $name 模型标识
     */
    private function generateTemplates($name)
    {
        $name = (string)$name;
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
            return;
        }

        $theme = (string)\site_config('template', 'default');
        if ($theme === '' || !preg_match('#^[A-Za-z0-9_\-]+$#', $theme)) {
            $theme = 'default';
        }

        $base = defined('TEMPLATE_PATH') ? TEMPLATE_PATH : dirname(__DIR__, 2) . '/template';
        $base = rtrim($base, '/\\');
        $dir  = $base . '/' . $theme;
        if (!is_dir($dir)) {
            return;
        }

        $map = [
            $name . '_list'   => 'content_list',
            $name . '_detail' => 'content_detail',
        ];

        foreach ($map as $target => $source) {
            $targetFile = $dir . '/' . $target . '.html';
            if (file_exists($targetFile)) {
                continue;
            }
            $src = null;
            foreach ([$dir . '/' . $source . '.html', $base . '/default/' . $source . '.html'] as $cand) {
                if (is_file($cand)) {
                    $src = $cand;
                    break;
                }
            }
            if ($src === null) {
                continue;
            }
            @copy($src, $targetFile);
        }
    }

    /**
     * 字段体检：列出各自定义模型的幽灵列，可按需清理（SQLite 自动备份后执行）
     */
    public function health()
    {
        if (!$this->hasPermission('content_model')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $lifecycle = new \qbcms\Core\FieldLifecycle();

        if ($this->isPost()) {
            $model = strtolower(trim((string)input('model', '', 'post')));
            $columns = isset($_POST['columns']) && is_array($_POST['columns']) ? $_POST['columns'] : [];
            $confirm = ((int)input('confirm', 0, 'post') === 1);
            if (!$confirm) {
                redirect(admin_url('ContentModel', 'health') . '&error=' . urlencode('请先勾选「已备份并确认清理」'));
                return;
            }
            $res = $lifecycle->cleanup($model, $columns, (string)($this->getAdmin()['username'] ?? ''));
            $msg = $res['ok']
                ? '已清理 ' . count($res['dropped']) . ' 个幽灵列；备份：' . $res['backup']
                : (string)$res['reason'];
            if ($res['ok']) {
                redirect(admin_url('ContentModel', 'health') . '&saved=1&msg=' . urlencode($msg));
            }
            redirect(admin_url('ContentModel', 'health') . '&error=' . urlencode($msg));
            return;
        }

        $reports = $lifecycle->reportAll();
        $totalGhost = 0;
        foreach ($reports as $r) {
            if (!empty($r['ok'])) {
                $totalGhost += count($r['ghost']);
            }
        }
        $this->adminDisplay('content_model_health', [
            'reports'    => $reports,
            'totalGhost' => $totalGhost,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 删除模型（强制 POST；系统内置模型拒绝删除）
     */
    public function delete()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('ContentModel'));
        }
        if (!$this->hasPermission('content_model')) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return;
        }
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }
        try {
            $this->store->deleteModel($name, true);
        } catch (\Throwable $e) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode($e->getMessage()));
            return;
        }
        Log::record('content_model', 'delete', 0, $def['title'] . '(' . $name . ')');
        redirect(admin_url('ContentModel') . '&deleted=1');
    }

    // ================================================================
    // 二、内容 CRUD（字段驱动）
    // ================================================================

    /**
     * 内容列表（分页 + 关键词搜索：仅覆盖可搜索字段）
     */
    public function content()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if (!$this->hasContentModelPerm($name)) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }

        $model = DynamicModel::of($name);
        $page = max(1, (int)input('page', 1, 'get'));
        $keyword = trim((string)input('keyword', '', 'get'));
        $categoryId = (int)input('category_id', 0, 'get');

        $whereParts = [];
        $params = [];
        if ($keyword !== '') {
            $searchable = $model->searchableFields();
            if (!empty($searchable)) {
                $like = [];
                foreach ($searchable as $col) {
                    $like[] = $col . ' LIKE ?';
                    $params[] = '%' . $keyword . '%';
                }
                $whereParts[] = '(' . implode(' OR ', $like) . ')';
            }
        }

        // 栏目作用域：仅在所选栏目内列出内容（栏目须存在、模型须一致，且内容表含 category_id 列）
        $categoryName = '';
        if ($categoryId > 0) {
            $catRow = $this->model('Category')->findById($categoryId);
            if ($catRow && strtolower((string)($catRow['model'] ?? 'article')) === $name && $model->hasColumn('category_id')) {
                $whereParts[] = 'category_id = ?';
                $params[] = $categoryId;
                $categoryName = (string)($catRow['name'] ?? '');
            } else {
                $categoryId = 0;
            }
        }
        $where = empty($whereParts) ? '1=1' : implode(' AND ', $whereParts);

        $order = isset($def['options']['admin_order']) && $def['options']['admin_order'] !== ''
            ? $def['options']['admin_order']
            : 'sort_order ASC, id DESC';
        $pager = $model->paginate($page, self::PER_PAGE, $where, $params, $order);

        $controls = ModelRegistry::instance()->formControls($name);

        // 业务关联数（如招聘岗位的投递数）：注册表里绑定同一 model 的交互型业务按 target_id 聚合
        $bizCountLabel = '';
        $bizCounts     = [];
        $relBiz        = [];
        foreach (\qbcms\Core\BizRegistry::all() as $bKey => $bDef) {
            if (strtolower(trim((string)$bDef['model'])) !== strtolower($name)) {
                continue;
            }
            if (\qbcms\Core\BizRegistry::writesContent($bDef)) {
                continue;   // 仅统计不落内容模型的交互型业务
            }
            if (\qbcms\Core\BizRegistry::isInternal($bKey)) {
                continue;
            }
            $relBiz[] = (string)$bKey;
        }
        if (!empty($relBiz) && !empty($pager['list'])) {
            $holders = implode(',', array_fill(0, count($relBiz), '?'));
            $params2 = array_merge([strtolower($name)], $relBiz);
            try {
                $rows2 = $this->db->fetchAll(
                    'SELECT target_id, COUNT(*) AS c FROM ' . $this->db->table('business')
                    . ' WHERE model = ? AND target_id > 0 AND status <> 4 AND biz_type IN (' . $holders . ')'
                    . ' GROUP BY target_id',
                    $params2
                );
                foreach ($rows2 as $r2) {
                    $bizCounts[(int)$r2['target_id']] = (int)$r2['c'];
                }
                $bizCountLabel = ($relBiz === ['apply']) ? '投递数' : '业务数';
            } catch (\Throwable $e) {
                $bizCounts = [];
                $bizCountLabel = '';
            }
        }

        $this->adminDisplay('content_list', [
            'modelName'    => $name,
            'modelDef'     => $def,
            'controls'     => $controls,
            'listFields'   => $this->listFields($controls),
            'rows'         => $pager['list'],
            'pager'        => $pager,
            'keyword'      => $keyword,
            'categoryId'   => $categoryId,
            'categoryName' => $categoryName,
            'bizCounts'    => $bizCounts,
            'bizCountLabel'=> $bizCountLabel,
            // 批量操作能力：状态列 / 栏目归属列决定对应按钮是否出现
            'hasStatus'    => $model->hasColumn('status'),
            'moveCats'     => $model->hasColumn('category_id')
                ? $this->model('Category')->getTreeByModel($name, 0, 0, false)
                : [],
            // 拖拽排序只开给相册类列表（有 sort_order 列的 album 模型），其他模型仍靠排序值
            'sortable'     => ($name === 'album' && $model->hasColumn('sort_order')),
            'admin'        => $this->getAdmin(),
        ]);
    }

    /**
     * 列表展示字段：只挑能大致看懂一条记录的关键字段
     *
     * 全部字段铺开会让列表被图片、图集、富文本、链接等宽字段撑破，
     * 因此列表默认显示「主字段 + 最多 3 个轻量字段」，完整内容在编辑页查看。
     *
     * @param array $controls formControls() 结果
     * @return array 字段子集（主字段在前，其余保持原顺序）
     */
    private function listFields(array $controls)
    {
        if (empty($controls)) {
            return [];
        }
        $max = 4;
        // 适合列表展示的轻量类型：短文本、选择、数值、日期等；图片/图集/文件/富文本/多行文本/链接一律不进列表
        $light = ['text', 'select', 'radio', 'bool', 'int', 'bigint', 'decimal', 'date', 'datetime', 'time', 'email'];

        // 主字段：优先常见命名，否则取模型第一个字段
        $primary = '';
        foreach (['title', 'name', 'subject', 'question', 'company', 'nickname'] as $candidate) {
            if (isset($controls[$candidate])) {
                $primary = $candidate;
                break;
            }
        }
        if ($primary === '') {
            $names   = array_keys($controls);
            $primary = (string)$names[0];
        }

        $picked = [$primary => $controls[$primary]];
        foreach ($controls as $field => $ctrl) {
            if (count($picked) >= $max) {
                break;
            }
            if ($field === $primary) {
                continue;
            }
            $type = isset($ctrl['type']) ? strtolower((string)$ctrl['type']) : 'text';
            if (!in_array($type, $light, true)) {
                continue;
            }
            $picked[$field] = $ctrl;
        }

        // 轻量字段不足（例如相册模型只有标题 + 图片 + 多行文本）时，用多行文本补足，单元格内仍按单行省略
        if (count($picked) < $max) {
            foreach ($controls as $field => $ctrl) {
                if (count($picked) >= $max) {
                    break;
                }
                if (isset($picked[$field])) {
                    continue;
                }
                $type = isset($ctrl['type']) ? strtolower((string)$ctrl['type']) : 'text';
                if ($type !== 'textarea') {
                    continue;
                }
                $picked[$field] = $ctrl;
            }
        }
        return $picked;
    }

    /**
     * 新增内容（GET 显示表单 / POST 提交）
     */
    public function contentCreate()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if (!$this->hasContentModelPerm($name)) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }
        if ($this->isPost()) {
            $this->contentSave();
            return;
        }
        $categoryId = (int)input('category_id', 0, 'get');
        if ($categoryId <= 0) {
            $categoryId = (int)input('category_id', 0, 'post');
        }
        if ($categoryId > 0) {
            $catRow = $this->model('Category')->findById($categoryId);
            if (!$catRow || strtolower((string)($catRow['model'] ?? 'article')) !== $name) {
                $categoryId = 0;
            }
        }
        $this->adminDisplay('content_form', [
            'action'    => 'create',
            'modelName' => $name,
            'modelDef'  => $def,
            'controls'  => ModelRegistry::instance()->formControls($name),
            'row'       => [],
            'tree'      => $this->model('Category')->getTreeByModel($name, 0, 0, false),
            'selectedCid' => $categoryId,
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑内容（GET 显示表单 / POST 提交）
     */
    public function contentEdit()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if (!$this->hasContentModelPerm($name)) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }
        $id = (int)input('id', 0, 'get');
        if ($this->isPost()) {
            $this->contentSave();
            return;
        }

        $model = DynamicModel::of($name);
        $row = $id > 0 ? $model->find($id) : null;
        if ($row === null) {
            redirect(admin_url('ContentModel', 'content', ['name' => $name]) . '&error=' . urlencode('内容不存在'));
        }
        $this->adminDisplay('content_form', [
            'action'    => 'edit',
            'modelName' => $name,
            'modelDef'  => $def,
            'controls'  => ModelRegistry::instance()->formControls($name),
            'row'       => $row,
            'tree'      => $this->model('Category')->getTreeByModel($name, 0, 0, false),
            'selectedCid' => (int)($row['category_id'] ?? 0),
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 归一化「每图配说明」图集字段
     *
     * 入参可以是 JSON 图项数组，也可以是旧的逗号分隔路径（兼容手工/接口提交）；
     * 输出统一为 [{"image":"...","caption":"..."}] 的 JSON 字符串。
     * 图片路径为空、说明超过 500 字会写入 $errors，交由调用方拒绝保存。
     *
     * @param string $raw
     * @param string $label
     * @param array  $errors
     * @return string
     */
    private function normalizeGalleryItems($raw, $label, array &$errors)
    {
        $raw = trim((string)$raw);
        if ($raw === '' || $raw === '[]') {
            return '[]';
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $items = [];
            foreach (array_filter(array_map('trim', explode(',', $raw))) as $u) {
                $items[] = ['image' => $u, 'caption' => ''];
            }
            return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $items = [];
        foreach ($decoded as $i => $it) {
            $image = is_array($it) ? trim((string)($it['image'] ?? '')) : trim((string)$it);
            if ($image === '') {
                $errors[] = $label . ' 第 ' . ($i + 1) . ' 项缺少图片地址';
                continue;
            }
            $caption = is_array($it) ? (string)($it['caption'] ?? '') : '';
            if (mb_strlen($caption) > 500) {
                $errors[] = $label . ' 第 ' . ($i + 1) . ' 项说明超过 500 字';
                $caption = mb_substr($caption, 0, 500);
            }
            $items[] = ['image' => $image, 'caption' => $caption];
        }
        return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 保存内容（供 contentCreate/contentEdit 的 POST 分支调用）
     */
    private function contentSave()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if (!$this->hasContentModelPerm($name)) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }
        $model = DynamicModel::of($name);

        $raw = isset($_POST['field']) && is_array($_POST['field']) ? $_POST['field'] : [];
        $data = [];
        $missing = [];
        $galleryErrors = [];
        foreach ($def['fields'] as $fname => $fdef) {
            $type = isset($fdef['type']) ? $fdef['type'] : 'text';
            if ($type === 'bool') {
                $data[$fname] = !empty($raw[$fname]) ? 1 : 0;
                continue;
            }
            if ($type === 'checkbox') {
                $val = isset($raw[$fname]) ? $raw[$fname] : [];
                $data[$fname] = is_array($val) ? $val : [$val];
                continue;
            }
            $val = isset($raw[$fname]) ? $raw[$fname] : '';
            if (is_array($val)) {
                $val = implode(',', $val);
            }
            $val = (string)$val;
            // 图集开启「每图配说明」：校验并归一化为 [{image,caption}] JSON，说明与图强绑定
            if ($type === 'images' && !empty($fdef['options']['with_caption'])) {
                $label = isset($fdef['label']) && $fdef['label'] !== '' ? (string)$fdef['label'] : $fname;
                $val = $this->normalizeGalleryItems($val, $label, $galleryErrors);
            }
            // datetime-local 控件提交形如 2026-10-26T18:55，归一化为库可识别的 2026-10-26 18:55:00
            if ($type === 'datetime' && trim($val) !== '') {
                $val = str_replace('T', ' ', trim($val));
                if (strlen($val) === 16) {
                    $val .= ':00';
                }
            }
            $data[$fname] = $val;
            if (!empty($fdef['required']) && trim($val) === '') {
                $missing[] = isset($fdef['label']) ? $fdef['label'] : $fname;
            }
        }

        $backUrl = $id > 0
            ? admin_url('ContentModel', 'contentEdit', ['name' => $name, 'id' => $id])
            : admin_url('ContentModel', 'contentCreate', ['name' => $name]);
        if (!empty($missing)) {
            redirect($backUrl . '&error=' . urlencode('必填字段未填写: ' . implode('、', $missing)));
            return;
        }
        if (!empty($galleryErrors)) {
            redirect($backUrl . '&error=' . urlencode('图集校验未通过: ' . implode('；', $galleryErrors)));
            return;
        }

        // 栏目归属校验：所选栏目必须存在，且其模型为当前模型，跨模型提交一律拒绝
        $categoryId = (int)input('category_id', 0, 'post');
        $catRow = $categoryId > 0 ? $this->model('Category')->findById($categoryId) : false;
        if (!$catRow) {
            redirect($backUrl . '&error=' . urlencode('请选择所属栏目'));
            return;
        }
        if (strtolower((string)($catRow['model'] ?? 'article')) !== $name) {
            redirect($backUrl . '&error=' . urlencode('所选栏目不属于当前模型'));
            return;
        }
        $data['category_id'] = $categoryId;

        // 字段级校验：与业务表单共用 FieldRules 的类型词表，补邮箱/链接/整数/日期/JSON/长度/唯一
        $uniqueCheck = function ($field, $value) use ($model, $id) {
            try {
                if (!in_array($field, $model->allowedColumns(), true)) {
                    return false;
                }
                $sql = 'SELECT COUNT(*) FROM ' . $model->fullTable() . ' WHERE `' . $field . '` = ?';
                $params = [$value];
                if ($id > 0) {
                    $sql .= ' AND id != ?';
                    $params[] = $id;
                }
                return (int)$this->db->fetchColumn($sql, $params) > 0;
            } catch (\Throwable $e) {
                return false;
            }
        };
        $fieldWarnings = [];
        $fieldErrors = \qbcms\Core\FieldRules::validateContent(
            $def['fields'], $data, $uniqueCheck, ['id' => $id], $fieldWarnings
        );
        if (!empty($fieldErrors)) {
            redirect($backUrl . '&error=' . urlencode('字段校验未通过: ' . implode('；', $fieldErrors)));
            return;
        }

        // 模型特性开关：仅在对应特性启用时写入，避免关闭后编辑清空既有标记
        $modelOpts = (isset($def['options']) && is_array($def['options'])) ? $def['options'] : [];
        foreach (ContentCapabilities::columnMap() as $capKey => $column) {
            if (ContentCapabilities::enabled($modelOpts, $capKey)) {
                $data[$column] = ((int)input($column, 0, 'post') === 1) ? 1 : 0;
            }
        }

        $isEdit = $id > 0;
        try {
            if ($isEdit) {
                $model->update($id, $data);
            } else {
                $id = $model->insert($data);
            }
        } catch (\Throwable $e) {
            redirect($backUrl . '&error=' . urlencode($e->getMessage()));
            return;
        }

        // 静态化：重新生成该记录详情页与所属模型列表（草稿由生成器按 status 过滤）
        \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => (int)$id], $isEdit ? 'edit' : 'publish');
        $this->clearTplCache();

        $backToList = admin_url('ContentModel', 'content', ['name' => $name, 'category_id' => $categoryId]) . '&saved=1';
        // 保存到导航隐藏栏目：只提示不阻断（内容前台仍可访问，只是不进导航）
        if (isset($catRow['is_visible']) && (int)$catRow['is_visible'] !== 1) {
            $fieldWarnings[] = '所属栏目「' . (string)($catRow['name'] ?? '') . '」当前为导航隐藏状态：内容前台仍可访问，但不会出现在栏目导航中';
        }
        if (!empty($fieldWarnings)) {
            $backToList .= '&warn=' . urlencode(implode('；', $fieldWarnings));
        }
        redirect($backToList);
    }

    /**
     * 删除内容（强制 POST）
     */
    public function contentDelete()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('ContentModel'));
        }
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if (!$this->hasContentModelPerm($name)) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }
        if ($id <= 0) {
            redirect(admin_url('ContentModel', 'content', ['name' => $name]) . '&error=' . urlencode('缺少内容 ID'));
        }

        try {
            DynamicModel::of($name)->delete($id);
        } catch (\Throwable $e) {
            redirect(admin_url('ContentModel', 'content', ['name' => $name]) . '&error=' . urlencode($e->getMessage()));
            return;
        }
        Log::record('content_model', 'delete', $id, $name . ' #' . $id);

        // 静态化：移除该记录详情页并刷新所属模型列表
        \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'delete');
        $this->clearTplCache();

        redirect(admin_url('ContentModel', 'content', ['name' => $name]) . '&deleted=1');
    }

    /**
     * 内容特性标记切换（置顶 / 推荐，强制 POST）
     *
     * 仅对「启用了相应模型特性」的自定义模型生效。写入后同步静态化并清模板缓存。
     */
    public function contentFlag()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('ContentModel'));
        }
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if (!$this->hasContentModelPerm($name)) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }
        $flag = (string)input('flag', '', 'post');
        if ($flag === '') {
            $flag = (string)input('flag', '', 'get');
        }

        $backUrl = admin_url('ContentModel', 'content', ['name' => $name]);

        $opts = (isset($def['options']) && is_array($def['options'])) ? $def['options'] : [];
        $allowed = [];
        foreach (ContentCapabilities::columnMap() as $capKey => $column) {
            if (ContentCapabilities::enabled($opts, $capKey)) {
                $allowed[] = $column;
            }
        }
        if ($id <= 0 || !in_array($flag, $allowed, true)) {
            redirect($backUrl . '&error=' . urlencode('参数错误或该特性未启用'));
            return;
        }

        $model = DynamicModel::of($name);
        $row = $model->find($id);
        if (!$row) {
            redirect($backUrl . '&error=' . urlencode('内容不存在'));
            return;
        }
        $value = ((int)($row[$flag] ?? 0)) ? 0 : 1;
        try {
            $model->update($id, [$flag => $value]);
        } catch (\Throwable $e) {
            redirect($backUrl . '&error=' . urlencode($e->getMessage()));
            return;
        }
        Log::record('content_model', 'flag', $id, $name . ' #' . $id . ' ' . $flag . '=' . $value);

        \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'edit');
        $this->clearTplCache();

        redirect($backUrl . '&saved=1');
    }

    /**
     * 切换单条内容的显示状态（status 1 ↔ 0）
     *
     * 用于列表「状态」列的单条切换：批量隐藏后逐条核对时，无需进编辑页即可看出并改回。
     * 仅对自定义模型、且模型有 status 列时可用；权限沿用 content_model / content_model_{name}，
     * 与批量操作同一口径：真实 POST + CSRF（由基类统一校验）+ 日志 + 静态刷新。
     */
    public function contentStatus()
    {
        if (!$this->isPost()) {
            redirect(admin_url('ContentModel'));
        }
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if (!$this->hasContentModelPerm($name)) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return;
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
        }

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }

        // 回跳保留列表当前的栏目 / 搜索 / 页码筛选，避免切换状态后回到第一页
        $back = ['name' => $name];
        $backCat = (int)input('category_id', 0, 'post');
        $backKw  = trim((string)input('keyword', '', 'post'));
        $backPg  = (int)input('page', 1, 'post');
        if ($backCat > 0) { $back['category_id'] = $backCat; }
        if ($backKw !== '') { $back['keyword'] = $backKw; }
        if ($backPg > 1) { $back['page'] = $backPg; }
        $backUrl = admin_url('ContentModel', 'content', $back);

        $model = DynamicModel::of($name);
        if (!$model->hasColumn('status')) {
            redirect($backUrl . '&error=' . urlencode('该模型没有显示状态字段'));
            return;
        }
        if ($id <= 0) {
            redirect($backUrl . '&error=' . urlencode('参数错误'));
            return;
        }
        $row = $model->find($id);
        if (!$row) {
            redirect($backUrl . '&error=' . urlencode('内容不存在'));
            return;
        }
        $value = (!isset($row['status']) || (int)$row['status'] === 1) ? 0 : 1;
        try {
            $model->update($id, ['status' => $value]);
        } catch (\Throwable $e) {
            redirect($backUrl . '&error=' . urlencode($e->getMessage()));
            return;
        }
        Log::record('content_model', 'status', $id, $name . ' #' . $id . ' status=' . $value);

        \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'edit');
        $this->clearTplCache();

        redirect($backUrl . '&saved=1');
    }

    /* ================================================================
     * 批量操作（与文章列表同一套口径：真实 POST + 权限 + 日志 + 静态刷新）
     * ================================================================ */

    /**
     * 批量操作公共前置：解析模型名、校验权限与模型可用性
     * @return array [模型名, 模型定义]；校验失败返回 ['', null]（已跳转）
     */
    private function batchContext()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if ($name === '' || !$this->hasContentModelPerm($name)) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('无操作权限'));
            return ['', null];
        }
        $def = $this->store->findModel($name);
        if ($def === null) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('模型不存在'));
            return ['', null];
        }
        if (!empty($def['is_system'])) {
            redirect(admin_url('ContentModel') . '&error=' . urlencode('系统内置模型请使用对应的专用管理页面'));
            return ['', null];
        }
        return [$name, $def];
    }

    /**
     * 批量操作的 ID 列表（逗号分隔，去重去非法值）
     * @return int[]
     */
    private function batchIds()
    {
        $idsStr = (string)input('ids', '', 'post');
        if ($idsStr === '') {
            $idsStr = (string)input('ids', '', 'get');
        }
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $idsStr)))));
    }

    /**
     * 批量删除内容
     */
    public function batchDelete()
    {
        list($name, $def) = $this->batchContext();
        if ($name === '') { return; }
        $backUrl = admin_url('ContentModel', 'content', ['name' => $name]);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect($backUrl);
        }
        $ids = $this->batchIds();
        if (empty($ids)) {
            redirect($backUrl . '&error=' . urlencode('未选择任何内容'));
        }
        $model = DynamicModel::of($name);
        $ok = 0;
        $fail = [];
        foreach ($ids as $id) {
            try {
                $model->delete($id);
                Log::record('content_model', 'delete', $id, $name . ' #' . $id . '（批量）');
                \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'delete');
                $ok++;
            } catch (\Throwable $e) {
                $fail[] = $id;
            }
        }
        $this->clearTplCache();
        $url = $backUrl . '&deleted=' . $ok;
        if (!empty($fail)) {
            $url .= '&error=' . urlencode('部分内容删除失败：#' . implode(',#', $fail));
        }
        redirect($url);
    }

    /**
     * 批量改状态（显示 / 隐藏）
     */
    public function batchStatus()
    {
        list($name, $def) = $this->batchContext();
        if ($name === '') { return; }
        $backUrl = admin_url('ContentModel', 'content', ['name' => $name]);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect($backUrl);
        }
        $model = DynamicModel::of($name);
        if (!$model->hasColumn('status')) {
            redirect($backUrl . '&error=' . urlencode('该模型没有状态字段'));
        }
        $ids = $this->batchIds();
        if (empty($ids)) {
            redirect($backUrl . '&error=' . urlencode('未选择任何内容'));
        }
        $status = (int)input('status', 1, 'post') ? 1 : 0;
        $ok = 0;
        foreach ($ids as $id) {
            try {
                $model->update($id, ['status' => $status]);
                Log::record('content_model', 'status', $id, $name . ' #' . $id . ' 状态改为 ' . $status . '（批量）');
                \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'edit');
                $ok++;
            } catch (\Throwable $e) {
                // 单条失败不阻断其余记录
            }
        }
        $this->clearTplCache();
        redirect($backUrl . '&saved=' . $ok);
    }

    /**
     * 批量移动栏目（仅同模型栏目）
     */
    public function batchMove()
    {
        list($name, $def) = $this->batchContext();
        if ($name === '') { return; }
        $backUrl = admin_url('ContentModel', 'content', ['name' => $name]);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect($backUrl);
        }
        $model = DynamicModel::of($name);
        if (!$model->hasColumn('category_id')) {
            redirect($backUrl . '&error=' . urlencode('该模型的记录没有栏目归属字段'));
        }
        $ids = $this->batchIds();
        if (empty($ids)) {
            redirect($backUrl . '&error=' . urlencode('未选择任何内容'));
        }
        $targetCid = (int)input('target_cid', 0, 'post');
        $cat = $this->model('Category')->findById($targetCid);
        if (!$cat || strtolower((string)($cat['model'] ?? 'article')) !== $name) {
            redirect($backUrl . '&error=' . urlencode('请选择同模型的目标栏目'));
        }
        $ok = 0;
        foreach ($ids as $id) {
            try {
                $model->update($id, ['category_id' => $targetCid]);
                Log::record('content_model', 'move', $id, $name . ' #' . $id . ' 移入栏目 #' . $targetCid . '（批量）');
                \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'edit');
                $ok++;
            } catch (\Throwable $e) {
                // 单条失败不阻断其余记录
            }
        }
        $this->clearTplCache();
        redirect($backUrl . '&saved=' . $ok);
    }

    /**
     * 批量置顶 / 推荐（仅模型启用对应特性时可用）
     */
    public function batchFlag()
    {
        list($name, $def) = $this->batchContext();
        if ($name === '') { return; }
        $backUrl = admin_url('ContentModel', 'content', ['name' => $name]);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect($backUrl);
        }
        $ids = $this->batchIds();
        if (empty($ids)) {
            redirect($backUrl . '&error=' . urlencode('未选择任何内容'));
        }
        $flag  = (string)input('flag', '', 'post');
        $value = (int)input('value', 0, 'post') ? 1 : 0;
        $opts = (isset($def['options']) && is_array($def['options'])) ? $def['options'] : [];
        $allowed = [];
        foreach (ContentCapabilities::columnMap() as $capKey => $column) {
            if (ContentCapabilities::enabled($opts, $capKey)) {
                $allowed[] = $column;
            }
        }
        if (!in_array($flag, $allowed, true)) {
            redirect($backUrl . '&error=' . urlencode('该特性未启用'));
        }
        $model = DynamicModel::of($name);
        $ok = 0;
        foreach ($ids as $id) {
            try {
                $model->update($id, [$flag => $value]);
                Log::record('content_model', 'flag', $id, $name . ' #' . $id . ' ' . $flag . '=' . $value . '（批量）');
                \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'edit');
                $ok++;
            } catch (\Throwable $e) {
                // 单条失败不阻断其余记录
            }
        }
        $this->clearTplCache();
        redirect($backUrl . '&saved=' . $ok);
    }

    /**
     * 拖动排序（相册类列表）：按提交的 ID 顺序重写 sort_order，返回 JSON 供前端就地保存
     */
    public function sortContent()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '') {
            $name = strtolower(trim((string)input('name', '', 'post')));
        }
        if ($name === '' || !$this->hasContentModelPerm($name)) {
            $this->json(['ok' => 0, 'msg' => '无操作权限'], 403);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['ok' => 0, 'msg' => '仅支持 POST'], 405);
            return;
        }
        $model = DynamicModel::of($name);
        if (!$model->hasColumn('sort_order')) {
            $this->json(['ok' => 0, 'msg' => '该模型没有排序字段'], 400);
            return;
        }
        $ids = $this->batchIds();
        if (empty($ids)) {
            $this->json(['ok' => 0, 'msg' => '未收到排序数据'], 400);
            return;
        }
        $base = (int)input('base', 10, 'post');
        if ($base <= 0) {
            $base = 10;
        }
        $ok = 0;
        foreach ($ids as $i => $id) {
            try {
                $model->update($id, ['sort_order' => ($i + 1) * $base]);
                \qbcms\Core\StaticHtml::trigger('model', ['name' => $name, 'id' => $id], 'edit');
                $ok++;
            } catch (\Throwable $e) {
                // 单条失败不阻断其余记录
            }
        }
        Log::record('content_model', 'sort', 0, $name . ' 拖动排序（' . $ok . ' 条）');
        $this->clearTplCache();
        $this->json(['ok' => 1, 'saved' => $ok]);
    }

    // ================================================================
    // 三、内部工具
    // ================================================================

    /**
     * 会员角色下拉数据（供能力主体维度使用）
     * @return array [['id'=>int,'name'=>string], ...]
     */
    private function memberRoleOptions()
    {
        try {
            $roles = (new \model\MemberRoleModel())->getAllRoles();
        } catch (\Throwable $e) {
            $roles = [];
        }
        $out = [];
        foreach ((array)$roles as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $out[] = ['id' => (int)$row['id'], 'name' => (string)($row['name'] ?? ('角色 #' . (int)$row['id']))];
        }
        return $out;
    }

    /**
     * 从 POST 采集字段定义（表单控件由字段类型驱动，行内以数组下标区分）
     * @return array [fname => ['type','label','length','required','index','default','options','searchable']]
     */
    /**
     * 收集提交的字段定义
     *
     * 字段名统一转小写后作为数据表列名，因此大小写不同也视为同一字段；
     * 同名重复时后一行会覆盖前一行，最终只落一列。这里必须把重复项通过
     * $duplicates 报出，由保存入口拦下并提示，不能让用户误以为两行都生效。
     *
     * @param array $duplicates 输出：重复出现的字段名（去重，保持首次出现顺序）
     * @return array [fname => 字段定义]
     */
    private function collectFieldsFromPost(&$duplicates = null)
    {
        $duplicates = [];
        $raw = isset($_POST['fields']) && is_array($_POST['fields']) ? $_POST['fields'] : [];
        $out = [];
        foreach ($raw as $r) {
            if (!is_array($r)) {
                continue;
            }
            $fname = strtolower(trim(isset($r['name']) ? (string)$r['name'] : ''));
            if ($fname === '') {
                continue;
            }
            if (isset($out[$fname]) && !in_array($fname, $duplicates, true)) {
                $duplicates[] = $fname;
            }
            $type = isset($r['type']) ? (string)$r['type'] : 'text';
            $options = $this->parseOptionLines(isset($r['options']) ? $r['options'] : '');
            // 图集字段：每图配说明开关写入字段 options，供表单控件与渲染识别；
            // 显式存 0/1，避免「关闭」被相册模型的默认开启覆盖
            if ($type === 'images') {
                $options['with_caption'] = !empty($r['with_caption']) ? 1 : 0;
            }
            $fields = [
                'type'       => $type,
                'label'      => isset($r['label']) ? (string)$r['label'] : '',
                'required'   => !empty($r['required']),
                'index'      => isset($r['index']) ? (string)$r['index'] : '',
                'default'    => isset($r['default']) ? (string)$r['default'] : '',
                'searchable' => !empty($r['searchable']),
                'options'    => $options,
                'sort_order' => isset($r['sort_order']) ? (int)$r['sort_order'] : 0,
            ];
            if (isset($r['length']) && $r['length'] !== '') {
                $fields['length'] = (int)$r['length'];
            }
            $out[$fname] = $fields;
        }
        return $out;
    }

    /**
     * 解析选项文本（每行一项：value|label；无 | 时值与标签相同）
     * @param mixed $text
     * @return array [['value'=>..,'label'=>..], ...]
     */
    private function parseOptionLines($text)
    {
        if (is_array($text)) {
            return $text; // 已是结构化数组（如插件声明）原样保留
        }
        $text = (string)$text;
        if (trim($text) === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (strpos($line, '|') !== false) {
                list($value, $label) = explode('|', $line, 2);
                $value = trim($value);
                $label = trim($label);
            } else {
                $value = $line;
                $label = $line;
            }
            if ($value === '') {
                continue;
            }
            $out[] = ['value' => $value, 'label' => $label === '' ? $value : $label];
        }
        return $out;
    }

    /**
     * 当前管理员是否可管理指定动态模型的内容
     * 父键 content_model 覆盖全部模型；子键 content_model_{模型名} 仅覆盖该模型。
     * @param string $name 模型名
     * @return bool
     */
    private function hasContentModelPerm($name)
    {
        if ($this->hasPermission('content_model')) {
            return true;
        }
        $name = strtolower(trim((string)$name));
        return $name !== '' && $this->hasPermission('content_model_' . $name);
    }

    /**
     * 是否 POST 请求（CLI 环境视为否）
     * @return bool
     */
    private function isPost()
    {
        return PHP_SAPI !== 'cli'
            && isset($_SERVER['REQUEST_METHOD'])
            && strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'POST';
    }
}