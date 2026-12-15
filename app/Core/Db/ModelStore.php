<?php
/**
 * ModelStore - 动态内容模型的持久化与结构同步
 *
 * 职责：
 *   1. 管理 models / model_fields 两张元数据表的读写（建、改、删、查）。
 *   2. 依据字段定义同步动态内容表的物理结构（只建表、只增列，绝不删列改列），
 *      并补齐字段索引；双库（SQLite / MySQL）统一走 DDL 抽象。
 *   3. 与 ModelRegistry 协同：写库后失效并重载注册中心，保证定义与结构一致。
 *
 * 设计要点：
 *   - 动态字段列一律 nullable、不生成列级 DEFAULT：既避开 MySQL 8.0.13 之前
 *     TEXT/BLOB 不允许 DEFAULT 的限制，也避开「给已有数据的表 ADD COLUMN NOT NULL
 *     且无默认值」在两个数据库都会失败的问题；required 只在应用层（表单）校验。
 *   - 字段被移除时不删列、不删行，仅把 model_fields.status 置 0；
 *     ModelRegistry 读取时会跳过 status !== 1 的字段，历史数据因此不会丢失。
 *   - 表名默认取模型名，创建后不可更改（避免与已写入数据脱节）。
 *
 * 注意（进程内缓存）：
 *   ModelRegistry 的列缓存（columnsOf）不随 invalidate()/reload() 清空。
 *   生产流程为「写库 -> 重定向 -> 新请求」，天然规避；若要在同一进程内紧接着
 *   用 DynamicModel 操作刚建/刚改的表，请先调用 ModelStore::resetRegistry()。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

use qbcms\Core\Database;
use qbcms\Core\Manifest;
use qbcms\Core\ModelRegistry;

class ModelStore
{
    /** 元数据表名（不含前缀） */
    const TABLE_MODELS = ModelSchema::TABLE_MODELS;
    const TABLE_FIELDS = ModelSchema::TABLE_MODEL_FIELDS;

    /** @var Database|null */
    private $db;

    /** @var DDL|null */
    private $ddl;

    /** @var ModelRegistry|null */
    private $registry;

    /** @var bool 结构是否已补齐 */
    private $ensured = false;

    /** @var array 结构自愈过程中的失败项（不阻断读取，供后台页提示） */
    private $schemaErrors = [];

    /**
     * @param Database|null      $db
     * @param DDL|null           $ddl
     * @param ModelRegistry|null $registry
     */
    public function __construct($db = null, $ddl = null, $registry = null)
    {
        $this->db = $db;
        $this->ddl = $ddl;
        $this->registry = $registry;
    }

    // ================================================================
    // 一、依赖（延迟解析）
    // ================================================================

    /** @return Database */
    public function db()
    {
        if ($this->db === null) {
            $this->db = Database::getInstance();
        }
        return $this->db;
    }

    /** @return DDL */
    public function ddl()
    {
        if ($this->ddl === null) {
            $this->ddl = new DDL($this->db());
        }
        return $this->ddl;
    }

    /** @return ModelRegistry */
    public function registry()
    {
        if ($this->registry === null) {
            $this->registry = ModelRegistry::instance();
        }
        return $this->registry;
    }

    /**
     * 幂等补齐核心内容 / 业务表的索引（安装、后台控制台、内容模型页共用）
     *
     * v1.11.0：文章 6 条 + 业务 4 条复合索引与真实查询 ORDER BY 对齐。
     * 纯安装由 install 直接建索引；存量站点由后台控制台首访与内容模型页自愈补建，
     * 因此不能只依赖本方法的调用方（曾出现纯净安装后 articles 零索引）。
     *
     * @return bool 是否无异常完成
     */
    public function ensureCoreIndexes()
    {
        try {
            $ddl = $this->ddl();
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
            $ddl->createIndex('articles', ['category_id', 'status', 'create_time'], false, $prefix . 'articles_category_idx');
            $ddl->createIndex('articles', ['status', 'create_time'], false, $prefix . 'articles_status_idx');
            $ddl->createIndex('categories', ['parent_id', 'sort_order'], false, $prefix . 'categories_parent_idx');
            $ddl->createIndex('categories', ['alias'], false, $prefix . 'categories_alias_idx');
            $ddl->createIndex('categories', ['status'], false, $prefix . 'categories_status_idx');

            // v1.11.0：与真实查询 ORDER BY 对齐的复合索引（万条级实测：
            // QBCMS_万条级索引方案收益_测试站_20261213.md；幂等，失败不阻断启动）
            $ddl->createIndexOrdered('articles', ['status', 'member_only', 'is_top DESC', 'create_time DESC', 'id DESC'], false, $prefix . 'articles_c1_idx');
            $ddl->createIndexOrdered('articles', ['is_top DESC', 'sort_order', 'id DESC'], false, $prefix . 'articles_c2_idx');
            $ddl->createIndexOrdered('articles', ['status', 'member_only', 'is_top DESC', 'id DESC'], false, $prefix . 'articles_d1_idx');
            $ddl->createIndexOrdered('articles', ['status', 'member_id', 'is_top DESC', 'sort_order', 'id DESC'], false, $prefix . 'articles_d4_idx');
            $ddl->createIndexOrdered('articles', ['category_id', 'is_top DESC', 'sort_order', 'id DESC'], false, $prefix . 'articles_c3_idx');
            $ddl->createIndexOrdered('articles', ['status', 'category_id', 'is_top DESC', 'create_time DESC', 'id DESC'], false, $prefix . 'articles_c4_idx');
            $ddl->createIndexOrdered('business', ['status', 'id DESC'], false, $prefix . 'business_status_idx');
            $ddl->createIndexOrdered('business', ['member_id', 'id DESC'], false, $prefix . 'business_member_id_idx');
            $ddl->createIndexOrdered('business', ['biz_type', 'status', 'id DESC'], false, $prefix . 'business_type_status_idx');
            $ddl->createIndexOrdered('business', ['handler_id', 'status', 'id DESC'], false, $prefix . 'business_handler_idx');
            return true;
        } catch (\Throwable $e) {
            error_log('[QBCMS ModelStore] core indexes failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 幂等补齐 models / model_fields 两表与 categories.model 列（每实例一次），
     * 并幂等播种系统内置模型的元数据行（见 seedBuiltinModels）。
     * @return bool
     */
    public function ensure()
    {
        if ($this->ensured) {
            return true;
        }
        $this->ensured = true;

        // 每一步都独立兜底：任一 DDL 失败（无 ALTER 权限、方言差异、存量表结构冲突）
        // 只记录原因，不得让「内容模型」整页 500——表已在、数据可读时应照常列出模型。
        try {
            ModelSchema::ensure($this->ddl());
        } catch (\Throwable $e) {
            $this->schemaErrors[] = '模型表结构补齐失败：' . $e->getMessage();
            error_log('[QBCMS ModelStore] ModelSchema::ensure failed: ' . $e->getMessage());
        }
        // B0 业务域：幂等补齐 business / message 两张基础表（与模型表同一启动链）
        try {
            BusinessSchema::ensure($this->ddl());
        } catch (\Throwable $e) {
            $this->schemaErrors[] = '业务域表结构补齐失败：' . $e->getMessage();
            error_log('[QBCMS ModelStore] BusinessSchema::ensure failed: ' . $e->getMessage());
        }
        // 核心内容表二级索引：articles / categories 的高频查询路径（幂等，失败不阻断启动）
        $this->ensureCoreIndexes();
        // v1.11.0：上传类型默认值迁移（仅当站点仍是旧版默认时，幂等且不覆盖自定义）
        SettingsMigration::ensureUploadTypes();
        // B0–B2 运行期幂等自愈：默认表单定义、会员业务权限键、旧插件登记清理
        // （升级现场由旧代码执行，故数据补齐放在启动链上由新代码自愈）
        try {
            \qbcms\Core\BizMigration::ensure();
        } catch (\Throwable $e) {
            // 自愈失败不得影响站点启动
        }
        try {
            $this->seedBuiltinModels();
        } catch (\Throwable $e) {
            $this->schemaErrors[] = '内置模型数据播种失败：' . $e->getMessage();
            error_log('[QBCMS ModelStore] seedBuiltinModels failed: ' . $e->getMessage());
        }
        return true;
    }

    /**
     * 幂等播种系统内置模型的元数据行（models + model_fields）
     *
     * 目的：让内置模型（article / page / topic）在库中拥有真实的 models 行与完整的
     * model_fields 行（locked=1），从而既能承载用户后续新增的自定义字段，又避免
     * 「库中有模型行但零字段」使 ModelRegistry::all() 整批抛错。
     *
     * 规则（只增不删）：
     *   - models 行缺失则插入（is_system=1）；已存在则完全不动（保护用户调整）。
     *   - model_fields 行按内置声明逐字段补齐缺失项（locked=1、label_locked 沿用声明、
     *     sort_order = 声明序号 * 10）；已存在的行不覆盖（保护用户对显示名/必填/排序的调整）。
     *   - 内置字段声明减少时不删行、不停用行（由后续升级另行处理）。
     *
     * @return int 写入的行数（models 行 + fields 行），0 表示无变化
     */
    public function seedBuiltinModels()
    {
        $written = 0;
        $now = time();

        foreach (ModelRegistry::builtinModels() as $def) {
            $name = isset($def['name']) ? (string)$def['name'] : '';
            if ($name === '') {
                continue;
            }
            $norm = $this->registry()->normalizeDefinition($def, ModelRegistry::SOURCE_BUILTIN);

            $row = $this->modelRow($name);
            if ($row === null) {
                $modelId = (int)$this->db()->insert(self::TABLE_MODELS, [
                    'name'        => $norm['name'],
                    'title'       => mb_substr($norm['title'], 0, 100),
                    'table_name'  => mb_substr($norm['table'], 0, 64),
                    'is_system'   => 1,
                    'description' => mb_substr($norm['description'], 0, 500),
                    'options'     => $this->encodeOptions($norm['options']),
                    'status'      => (int)$norm['status'],
                    'sort_order'  => (int)$norm['sort_order'],
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $written++;
            } else {
                $modelId = (int)$row['id'];
            }

            $existing = [];
            foreach ($this->fieldRows($modelId) as $fr) {
                $existing[(string)$fr['name']] = $fr;
            }

            $order = 0;
            foreach ($norm['fields'] as $fname => $fdef) {
                $fname = (string)$fname;
                if (!isset($existing[$fname])) {
                    $fdef['locked'] = true;
                    $fdef['sort_order'] = $order * 10;
                    $this->insertFieldRow($modelId, $fname, $fdef, $order * 10, true);
                    $written++;
                }
                $order++;
            }
        }

        if ($written > 0) {
            // 播种写入后使注册中心缓存失效，下次 load() 重新读库
            $this->registry()->invalidate();
        }
        return $written;
    }

    /**
     * 清空注册中心单例（含进程内列缓存）
     * 仅在同一进程内需要紧接着操作刚新建/刚改动的动态表时调用。
     * @return void
     */
    public static function resetRegistry()
    {
        ModelRegistry::reset();
    }

    // ================================================================
    // 二、读取
    // ================================================================

    /**
     * 全部模型定义（含系统内置）
     * @param bool $enabledOnly
     * @return array name => 定义
     */
    /**
     * 结构自愈阶段的失败项（供后台页把真实原因展示给管理员）
     * @return array
     */
    public function schemaErrors()
    {
        return $this->schemaErrors;
    }

    public function listModels($enabledOnly = false)
    {
        $this->ensure();
        return $this->registry()->all($enabledOnly);
    }

    /**
     * 单个模型定义（含系统内置，可读）
     * @param string $name
     * @return array|null
     */
    public function findModel($name)
    {
        $this->ensure();
        return $this->registry()->get($name);
    }

    /**
     * models 表的原始行（系统内置模型在库中无行，返回 null）
     * @param string $name
     * @return array|null
     */
    public function modelRow($name)
    {
        $table = $this->db()->table(self::TABLE_MODELS);
        $row = $this->db()->fetch("SELECT * FROM {$table} WHERE name = ? LIMIT 1", [(string)$name]);
        return ($row === false || $row === null) ? null : $row;
    }

    /**
     * 是否存在 models 数据库记录
     * @param string $name
     * @return bool
     */
    public function hasModelRow($name)
    {
        return $this->modelRow($name) !== null;
    }

    /**
     * 某模型的全部字段行（含已停用）
     * @param int $modelId
     * @return array
     */
    public function fieldRows($modelId)
    {
        $table = $this->db()->table(self::TABLE_FIELDS);
        return $this->db()->fetchAll(
            "SELECT * FROM {$table} WHERE model_id = ? ORDER BY sort_order ASC, id ASC",
            [(int)$modelId]
        );
    }

    // ================================================================
    // 三、写入：模型
    // ================================================================

    /**
     * 新建模型：建动态表 + 写元数据
     *
     * @param array $meta    ['name','title','table','description','status','sort_order','options']
     * @param array $fields  [fname => ['type','label','length','required','index','default','options','searchable']]
     * @return string 归一化后的模型名
     * @throws \InvalidArgumentException 定义非法 / 冲突
     * @throws \RuntimeException         表操作失败
     */
    public function createModel(array $meta, array $fields)
    {
        $this->ensure();

        $name = isset($meta['name']) ? strtolower(trim((string)$meta['name'])) : '';
        if ($name === '') {
            throw new \InvalidArgumentException('模型名不能为空');
        }
        if ($this->registry()->has($name)) {
            throw new \InvalidArgumentException('模型 ' . $name . ' 已存在');
        }

        $def = $this->buildDefinition($name, $meta, $fields, false, null);
        $norm = $this->registry()->normalizeDefinition($def, ModelRegistry::SOURCE_DATABASE);
        $table = $norm['table'];

        if ($this->ddl()->hasTable($table)) {
            throw new \InvalidArgumentException('数据表 ' . $table . ' 已存在，请更换模型名或表名');
        }

        $this->applySchema($table, $norm['fields']);
        $this->syncFeatureColumns($table, $norm['options']);

        $now = time();
        $row = [
            'name'        => $norm['name'],
            'title'       => mb_substr($norm['title'], 0, 100),
            'table_name'  => mb_substr($table, 0, 64),
            'is_system'   => 0,
            'description' => mb_substr($norm['description'], 0, 500),
            'options'     => $this->encodeOptions($norm['options']),
            'status'      => (int)$norm['status'],
            'sort_order'  => (int)$norm['sort_order'],
            'create_time' => $now,
            'update_time' => $now,
        ];
        $modelId = (int)$this->db()->insert(self::TABLE_MODELS, $row);

        $order = 0;
        foreach ($norm['fields'] as $fname => $fdef) {
            $this->insertFieldRow($modelId, $fname, $fdef, $order * 10);
            $order++;
        }

        $this->refreshRegistry();
        return $norm['name'];
    }

    /**
     * 更新模型：只增列、同步字段行（移除的字段仅停用）
     * 表名与模型名不可更改；系统内置模型拒绝改动。
     *
     * @param string $name
     * @param array  $meta
     * @param array  $fields
     * @return string
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function updateModel($name, array $meta, array $fields)
    {
        $this->ensure();

        $name = strtolower(trim((string)$name));
        $existing = $this->registry()->get($name);
        if ($existing === null) {
            throw new \InvalidArgumentException('模型 ' . $name . ' 不存在');
        }
        if (!empty($existing['is_system'])) {
            throw new \RuntimeException('系统内置模型 ' . $name . ' 为只读，禁止结构性改动');
        }

        $table = $existing['table'];
        $def = $this->buildDefinition($name, $meta, $fields, false, $table);
        $def['table'] = $table; // 表名不可改
        $norm = $this->registry()->normalizeDefinition($def, ModelRegistry::SOURCE_DATABASE);

        $modelRow = $this->modelRow($name);
        if ($modelRow === null) {
            throw new \RuntimeException('模型 ' . $name . ' 缺少数据库记录，无法更新');
        }
        $modelId = (int)$modelRow['id'];

        // 只增列（新字段），已存在列绝不改动
        $this->applySchema($table, $norm['fields']);
        $this->syncFeatureColumns($table, $norm['options']);

        $now = time();
        $this->db()->update(self::TABLE_MODELS, [
            'title'       => mb_substr($norm['title'], 0, 100),
            'description' => mb_substr($norm['description'], 0, 500),
            'options'     => $this->encodeOptions($norm['options']),
            'status'      => (int)$norm['status'],
            'sort_order'  => (int)$norm['sort_order'],
            'update_time' => $now,
        ], 'id = ?', [$modelId]);

        $this->syncFieldRows($modelId, $norm['fields']);

        $this->refreshRegistry();
        return $norm['name'];
    }

    /**
     * 单独写入一个模型 options 开关（不改字段结构，供内置模型的模型级配置使用）
     *
     * 内置模型的字段与元信息由系统维护，但「允许前台投稿」属模型能力配置，
     * 需要在字段管理路径之外单独可写，故提供本方法。已有 options 原样保留。
     *
     * @param string $name  模型标识
     * @param string $key   options 键（如 member_post）
     * @param mixed  $value 值
     * @return bool
     */
    public function setModelOption($name, $key, $value)
    {
        $this->ensure();
        $row = $this->modelRow((string)$name);
        if ($row === null) {
            return false;
        }
        $opts = [];
        if (isset($row['options']) && is_string($row['options']) && $row['options'] !== '') {
            $decoded = json_decode($row['options'], true);
            if (is_array($decoded)) {
                $opts = $decoded;
            }
        }
        $opts[(string)$key] = $value;
        $this->db()->update(self::TABLE_MODELS, [
            'options'     => $this->encodeOptions($opts),
            'update_time' => time(),
        ], 'id = ?', [(int)$row['id']]);
        $this->refreshRegistry();
        return true;
    }

    /**
     * 删除模型：删元数据行 + 删字段行 +（可选）删动态表
     * 系统内置模型拒绝删除。
     *
     * @param string $name
     * @param bool   $dropTable 是否一并删掉动态内容表
     * @return bool
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function deleteModel($name, $dropTable = true)
    {
        $this->ensure();

        $name = strtolower(trim((string)$name));
        $existing = $this->registry()->get($name);
        if ($existing === null) {
            throw new \InvalidArgumentException('模型 ' . $name . ' 不存在');
        }
        if (!empty($existing['is_system'])) {
            throw new \RuntimeException('系统内置模型 ' . $name . ' 为只读，禁止删除');
        }

        // P0 引用守卫：栏目绑定、业务类型引用、内容记录任一存在时拒绝删除，
        // 避免栏目指向不存在的表或业务审核落库失败。
        $refs = [];
        $db = $this->db();
        try {
            $catCount = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table('categories') . ' WHERE model = ?',
                [$name]
            );
            if ($catCount > 0) {
                $refs[] = $catCount . ' 个栏目';
            }
        } catch (\Throwable $e) {
            // 旧库缺 model 列时不阻断，交由栏目侧兼容逻辑处理
        }
        try {
            $bizCount = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table('business_type') . ' WHERE model = ?',
                [$name]
            );
            if ($bizCount > 0) {
                $refs[] = $bizCount . ' 个业务类型';
            }
        } catch (\Throwable $e) {
        }
        $table = isset($existing['table']) ? (string)$existing['table'] : '';
        if ($table !== '' && $this->ddl()->hasTable($table)) {
            try {
                $contentCount = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table($table));
                if ($contentCount > 0) {
                    $refs[] = $contentCount . ' 条内容记录';
                }
            } catch (\Throwable $e) {
                // 表不可读时按存在内容处理，避免误删
                $refs[] = '内容表不可读';
            }
        }
        if (!empty($refs)) {
            throw new \RuntimeException(
                '模型 ' . $name . ' 仍被引用，不能删除：' . implode('、', $refs)
                . '。请先解除栏目/业务绑定并清理内容后再删除。'
            );
        }

        $row = $this->modelRow($name);
        if ($row !== null) {
            $this->db()->delete(self::TABLE_FIELDS, 'model_id = ?', [(int)$row['id']]);
            $this->db()->delete(self::TABLE_MODELS, 'id = ?', [(int)$row['id']]);
        }

        if ($dropTable) {
            $this->dropTable($existing['table']);
        }

        $this->refreshRegistry();
        return true;
    }

    /**
     * 内置模型字段管理：仅同步可编辑元数据，并支持新增/修改/删除自定义字段
     *
     * 内置字段（内置声明中已有的字段）：
     *   - 不可删除；不可改字段名与字段类型（结构 name/type/length/index 以内置声明为准）；
     *   - 可改显示名（label_locked=1 的字段如文章 title/content 除外）、是否必填、
     *     是否可搜索、默认值、排序。
     * 自定义字段（用户在 qbcms_model_fields 中新增的字段，locked=0）：
     *   - 可增可改可删；删除（停用）前若已有数据必须显式确认（$confirmDelete=true）。
     *
     * 说明：
     *   - 绝不调用 applySchema 处理内置字段，避免给内置内容表（如 qbcms_articles）新建索引；
     *     仅对「库中尚不存在的自定义字段」补列。
     *   - 内置模型的标题 / 表名 / 选项 / 状态一律不改（由系统维护），仅字段元数据可编辑。
     *
     * @param string $name         内置模型名（article / page / topic）
     * @param array  $meta         模型级信息（内置模型忽略，保留签名以统一调用）
     * @param array  $fields       [fname => ['label','required','searchable','default','type','length','index','options']]
     * @param bool   $confirmDelete 是否允许删除（停用）已有数据的自定义字段
     * @return array ['inserted'=>int,'updated'=>int,'disabled'=>int,'columns'=>int]
     * @throws \InvalidArgumentException 定义非法
     * @throws \RuntimeException         模型非内置 / 缺少库记录 / 需要确认删除
     */
    public function saveBuiltinFields($name, array $meta, array $fields, $confirmDelete = false)
    {
        $this->ensure();

        $name = strtolower(trim((string)$name));
        $builtins = ModelRegistry::builtinModels();
        if (!isset($builtins[$name])) {
            throw new \InvalidArgumentException('模型 ' . $name . ' 不是系统内置模型');
        }

        $row = $this->modelRow($name);
        if ($row === null) {
            throw new \RuntimeException('模型 ' . $name . ' 缺少数据库记录，无法保存字段');
        }
        $modelId = (int)$row['id'];
        $table = isset($row['table_name']) && $row['table_name'] !== '' ? (string)$row['table_name'] : $name;

        // 内置声明为字段结构（name/type/length/index）的权威来源
        $declared = $this->registry()->normalizeDefinition($builtins[$name], ModelRegistry::SOURCE_BUILTIN);
        $declaredFields = $declared['fields'];

        $byName = [];
        foreach ($this->fieldRows($modelId) as $r) {
            $byName[(string)$r['name']] = $r;
        }

        $now = time();
        $plan = [];
        $newCustom = [];
        $order = 0;

        foreach ($fields as $fname => $fdef) {
            $fname = (string)$fname;
            if ($fname === '' || !is_array($fdef)) {
                continue;
            }

            if (isset($declaredFields[$fname])) {
                // ---- 内置字段：结构以内置声明为准，仅取可编辑元数据 ----
                $bmeta = $declaredFields[$fname];
                if (!isset($byName[$fname])) {
                    // 老库缺失该内置字段行：补齐
                    $bmeta['sort_order'] = $order * 10;
                    $plan[] = ['op' => 'insert_builtin', 'name' => $fname, 'fdef' => $bmeta, 'order' => $order];
                } else {
                    $dmeta = [
                        'label'        => isset($fdef['label']) ? trim((string)$fdef['label']) : '',
                        'required'     => !empty($fdef['required']),
                        'searchable'   => !empty($fdef['searchable']),
                        'default'      => array_key_exists('default', $fdef) ? $fdef['default'] : null,
                        'sort_order'   => $order * 10,
                        'label_locked' => !empty($bmeta['label_locked']),
                    ];
                    $merged = $this->registry()->mergeBuiltinField($bmeta, $dmeta);
                    $plan[] = ['op' => 'update_builtin', 'id' => (int)$byName[$fname]['id'], 'fdef' => $merged, 'order' => $order];
                    unset($byName[$fname]);
                }
            } else {
                // ---- 自定义字段 ----
                if (!Manifest::isValidIdentifier($fname)) {
                    throw new \InvalidArgumentException('字段名 ' . $fname . ' 不合法（小写字母开头，仅限小写字母/数字/下划线，最长 64）');
                }
                if (in_array($fname, ModelRegistry::BASE_COLUMNS, true)) {
                    throw new \InvalidArgumentException('字段名 ' . $fname . ' 为系统基础列，禁止使用');
                }
                $nf = $this->registry()->normalizeField($fname, $fdef);
                $nf['locked'] = false;
                $nf['label_locked'] = false;
                if (isset($byName[$fname])) {
                    $plan[] = ['op' => 'update_custom', 'id' => (int)$byName[$fname]['id'], 'fdef' => $nf, 'order' => $order];
                    unset($byName[$fname]);
                } else {
                    $newCustom[$fname] = $nf;
                    $plan[] = ['op' => 'insert_custom', 'name' => $fname, 'fdef' => $nf, 'order' => $order];
                }
            }
            $order++;
        }

        // 未提交的现有字段：内置字段绝不停用；自定义字段需确认后停用
        $toDisable = [];
        foreach ($byName as $fname => $r) {
            if ((int)$r['status'] === 0) {
                continue;
            }
            if (!empty($r['locked'])) {
                continue; // 内置字段不可删除
            }
            $toDisable[] = $r;
        }
        if (!empty($toDisable)) {
            if (!$confirmDelete) {
                $names = [];
                foreach ($toDisable as $r) {
                    $names[] = (string)$r['name'];
                }
                $withData = $this->fieldsWithData($table, $names);
                if (!empty($withData)) {
                    throw new \RuntimeException('字段 ' . implode('、', $withData) . ' 已有数据，删除后该字段数据将不可恢复，请确认后重试');
                }
                throw new \RuntimeException('字段 ' . implode('、', $names) . ' 将被删除停用，请确认后重试');
            }
        }

        // 仅对「库中尚不存在的自定义字段」同步物理结构（只增列，不碰内置字段）
        $columns = 0;
        if (!empty($newCustom)) {
            $this->applySchema($table, $newCustom);
            $columns = count($newCustom);
        }

        // 落库
        $inserted = 0;
        $updated = 0;
        $disabled = 0;
        foreach ($plan as $p) {
            switch ($p['op']) {
                case 'insert_builtin':
                    $this->insertFieldRow($modelId, $p['name'], $p['fdef'], $p['order'] * 10, true);
                    $inserted++;
                    break;
                case 'update_builtin':
                    $this->updateFieldRow($p['id'], $p['fdef'], $p['order'] * 10, true);
                    $updated++;
                    break;
                case 'update_custom':
                    $this->updateFieldRow($p['id'], $p['fdef'], $p['order'] * 10, false);
                    $updated++;
                    break;
                case 'insert_custom':
                    $this->insertFieldRow($modelId, $p['name'], $p['fdef'], $p['order'] * 10, false);
                    $inserted++;
                    break;
            }
        }
        foreach ($toDisable as $r) {
            $this->db()->update(self::TABLE_FIELDS, [
                'status'      => 0,
                'update_time' => $now,
            ], 'id = ?', [(int)$r['id']]);
            $disabled++;
        }

        if ($inserted || $updated || $disabled || $columns) {
            // 推进 models.update_time：注册中心缓存键包含 models.MAX(update_time)
            $this->db()->update(self::TABLE_MODELS, ['update_time' => $now], 'id = ?', [$modelId]);
        }

        $this->refreshRegistry();
        return ['inserted' => $inserted, 'updated' => $updated, 'disabled' => $disabled, 'columns' => $columns];
    }

    /**
     * 判断动态字段是否已有数据（非空行数 > 0）
     *
     * @param string $table 不含前缀的表名
     * @param string $field
     * @return bool
     */
    public function fieldHasData($table, $field)
    {
        $with = $this->fieldsWithData($table, [$field]);
        return !empty($with);
    }

    /**
     * 返回其中已有数据的字段名列表
     *
     * 说明：用 CAST(col AS CHAR) 而非 AS TEXT —— MySQL 不支持 CAST(x AS TEXT)，
     * 而 SQLite 亦接受 CHAR（TEXT 亲和）。读表/列失败时按「无数据」处理，不阻塞删除流程。
     *
     * @param string $table 不含前缀的表名
     * @param array  $fieldNames
     * @return string[]
     */
    public function fieldsWithData($table, array $fieldNames)
    {
        $out = [];
        $table = (string)$table;
        try {
            if ($table === '' || !$this->ddl()->hasTable($table)) {
                return $out;
            }
            $full = $this->db()->table($table);
            foreach ($fieldNames as $f) {
                $f = (string)$f;
                if ($f === '' || !$this->ddl()->hasColumn($table, $f)) {
                    continue;
                }
                $col = $this->ddl()->quoteIdent($f);
                $sql = "SELECT COUNT(*) AS c FROM {$full} WHERE {$col} IS NOT NULL AND CAST({$col} AS CHAR) <> ''";
                $row = $this->db()->fetch($sql);
                $cnt = is_array($row) ? (int)(isset($row['c']) ? $row['c'] : 0) : 0;
                if ($cnt > 0) {
                    $out[] = $f;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    // ================================================================
    // 四、写入：动态表结构
    // ================================================================

    /**
     * 同步动态内容表结构（建表或只增列）并补齐字段索引
     *
     * @param string $table  不含前缀的表名
     * @param array  $fields 归一化字段定义
     * @return array ['table'=>string,'created'=>bool]
     */
    public function applySchema($table, array $fields)
    {
        $table = (string)$table;
        $columns = $this->columnDefinitions($fields);

        $created = false;
        if (!$this->ddl()->hasTable($table)) {
            $this->ddl()->createTable($table, $columns, ['primary_key' => 'id']);
            $created = true;
        } else {
            foreach ($columns as $cname => $cdef) {
                if ($cname === 'id') {
                    continue; // 主键列不重复添加
                }
                $this->ddl()->addColumn($table, $cname, $cdef);
            }
        }

        // 索引（幂等：createIndex 内部先查 indexExists）
        foreach ($fields as $fname => $fdef) {
            $idx = isset($fdef['index']) ? (string)$fdef['index'] : '';
            if ($idx !== 'index' && $idx !== 'unique') {
                continue;
            }
            $unique = ($idx === 'unique');
            $this->ddl()->createIndex($table, $fname, $unique, $this->indexName($table, $fname, $unique));
        }

        return ['table' => $table, 'created' => $created];
    }

    /**
     * 删除动态表
     * @param string $table 不含前缀的表名
     * @return bool
     */
    public function dropTable($table)
    {
        $full = $this->ddl()->table($table);
        $this->db()->exec('DROP TABLE IF EXISTS ' . $this->ddl()->quoteIdent($full));
        return true;
    }

    /**
     * 索引名（全小写、≤64 字符、首字符为字母，满足标识符校验）
     * @param string $table
     * @param string $fname
     * @param bool   $unique
     * @return string
     */
    public function indexName($table, $fname, $unique)
    {
        return substr((string)$table, 0, 20) . '_' . substr((string)$fname, 0, 20) . ($unique ? '_ukey' : '_idx');
    }

    /**
     * 组装完整列定义（顺序：id -> 用户字段 -> status/sort_order/create_time/update_time）
     * @param array $fields 归一化字段定义
     * @return array
     */
    private function columnDefinitions(array $fields)
    {
        $columns = [
            'id' => ['type' => 'int', 'auto_increment' => true],
        ];
        // 内容按栏目归属：动态内容表统一带 category_id（只增列，默认 0 表示未归属栏目）
        $columns[ModelSchema::CONTENT_CATEGORY_COLUMN] = ModelSchema::contentCategoryColumn();
        foreach ($fields as $fname => $fdef) {
            $columns[(string)$fname] = $this->fieldColumn($fdef);
        }
        $columns['status'] = ['type' => 'int', 'nullable' => false, 'default' => 1];
        $columns['sort_order'] = ['type' => 'int', 'nullable' => false, 'default' => 0];
        $columns['create_time'] = ['type' => 'int', 'nullable' => false, 'default' => 0];
        $columns['update_time'] = ['type' => 'int', 'nullable' => false, 'default' => 0];
        return $columns;
    }

    /**
     * 单个动态字段 → 列定义（可空、无列级 DEFAULT）
     * @param array $fdef
     * @return array
     */
    private function fieldColumn(array $fdef)
    {
        $type = isset($fdef['type']) ? (string)$fdef['type'] : 'text';
        $col = ['type' => $type, 'nullable' => true];
        $types = Manifest::fieldTypes();
        if (!empty($fdef['length']) && !empty($types[$type]['has_length'])) {
            $col['length'] = (int)$fdef['length'];
        }
        return $col;
    }

    // ================================================================
    // 五、写入：字段行
    // ================================================================

    /**
     * 插入字段行
     * @param int         $modelId
     * @param string      $fname
     * @param array       $fdef   归一化字段定义
     * @param int         $order  顺序（从 0 起）
     * @param bool|null   $locked 锁定标记；null 时取 $fdef['locked']
     * @return int 新行主键
     */
    private function insertFieldRow($modelId, $fname, array $fdef, $order, $locked = null)
    {
        $now = time();
        if ($locked === null) {
            $locked = !empty($fdef['locked']);
        }
        return (int)$this->db()->insert(self::TABLE_FIELDS, [
            'model_id'      => (int)$modelId,
            'name'          => mb_substr((string)$fname, 0, 64),
            'title'         => mb_substr($this->fieldLabel($fname, $fdef), 0, 100),
            'type'          => $this->fieldType($fdef),
            'length'        => isset($fdef['length']) ? (int)$fdef['length'] : 0,
            'required'      => !empty($fdef['required']) ? 1 : 0,
            'index_type'    => isset($fdef['index']) ? (string)$fdef['index'] : '',
            'default_value' => $this->defaultValue($fdef),
            'options'       => $this->encodeOptions(isset($fdef['options']) ? $fdef['options'] : []),
            'sort_order'    => (int)$order,
            'searchable'    => !empty($fdef['searchable']) ? 1 : 0,
            'locked'        => $locked ? 1 : 0,
            'label_locked'  => !empty($fdef['label_locked']) ? 1 : 0,
            'status'        => 1,
            'create_time'   => $now,
            'update_time'   => $now,
        ]);
    }

    /**
     * 更新字段行（重新启用已停用字段时同样走这里，status 复位为 1）
     * @param int         $id
     * @param array       $fdef
     * @param int         $order
     * @param bool|null   $locked 锁定标记；null 时取 $fdef['locked']
     * @return int 影响行数
     */
    private function updateFieldRow($id, array $fdef, $order, $locked = null)
    {
        if ($locked === null) {
            $locked = !empty($fdef['locked']);
        }
        return (int)$this->db()->update(self::TABLE_FIELDS, [
            'title'         => mb_substr(isset($fdef['label']) ? (string)$fdef['label'] : '', 0, 100),
            'type'          => $this->fieldType($fdef),
            'length'        => isset($fdef['length']) ? (int)$fdef['length'] : 0,
            'required'      => !empty($fdef['required']) ? 1 : 0,
            'index_type'    => isset($fdef['index']) ? (string)$fdef['index'] : '',
            'default_value' => $this->defaultValue($fdef),
            'options'       => $this->encodeOptions(isset($fdef['options']) ? $fdef['options'] : []),
            'sort_order'    => (int)$order,
            'searchable'    => !empty($fdef['searchable']) ? 1 : 0,
            'locked'        => $locked ? 1 : 0,
            'label_locked'  => !empty($fdef['label_locked']) ? 1 : 0,
            'status'        => 1,
            'update_time'   => time(),
        ], 'id = ?', [(int)$id]);
    }

    /**
     * 同步字段行：新增/更新 + 停用被移除的字段
     * @param int   $modelId
     * @param array $fields 归一化字段定义
     * @return array ['inserted'=>int,'updated'=>int,'disabled'=>int]
     */
    private function syncFieldRows($modelId, array $fields)
    {
        $rows = $this->fieldRows($modelId);
        $byName = [];
        foreach ($rows as $r) {
            $byName[(string)$r['name']] = $r;
        }

        // 字段顺序：以字段定义中的 sort_order 为准（后台字段管理可编辑）；
        // 未指定（0/空）的字段排在已指定字段之后，按提交顺序递增，步长 10 留出手工插空余量
        $items = [];
        $maxSort = 0;
        $idx = 0;
        foreach ($fields as $fname => $fdef) {
            $sort = isset($fdef['sort_order']) ? (int)$fdef['sort_order'] : 0;
            if ($sort < 0) { $sort = 0; }
            if ($sort > $maxSort) { $maxSort = $sort; }
            $items[] = ['name' => $fname, 'fdef' => $fdef, 'sort' => $sort, 'pos' => $idx++];
        }
        usort($items, function ($a, $b) {
            if ($a['sort'] === $b['sort']) { return $a['pos'] - $b['pos']; }
            $sa = $a['sort'] > 0 ? $a['sort'] : PHP_INT_MAX;
            $sb = $b['sort'] > 0 ? $b['sort'] : PHP_INT_MAX;
            if ($sa === $sb) { return $a['pos'] - $b['pos']; }
            return $sa < $sb ? -1 : 1;
        });

        $inserted = 0;
        $updated = 0;
        $auto = $maxSort;
        foreach ($items as $item) {
            $fname = (string)$item['name'];
            $fdef  = $item['fdef'];
            if ($item['sort'] > 0) {
                $sortVal = $item['sort'];
            } else {
                $auto += 10;
                $sortVal = $auto;
            }
            if (isset($byName[$fname])) {
                $this->updateFieldRow((int)$byName[$fname]['id'], $fdef, $sortVal);
                $updated++;
                unset($byName[$fname]);
            } else {
                $this->insertFieldRow($modelId, $fname, $fdef, $sortVal);
                $inserted++;
            }
        }

        $disabled = 0;
        foreach ($byName as $r) {
            if ((int)$r['status'] !== 0) {
                $this->db()->update(self::TABLE_FIELDS, [
                    'status'      => 0,
                    'update_time' => time(),
                ], 'id = ?', [(int)$r['id']]);
                $disabled++;
            }
        }

        return ['inserted' => $inserted, 'updated' => $updated, 'disabled' => $disabled];
    }

    // ================================================================
    // 六、内部工具
    // ================================================================

    /**
     * 构造注册中心可识别的模型定义
     * @param string      $name
     * @param array       $meta
     * @param array       $fields
     * @param bool        $isSystem
     * @param string|null $table
     * @return array
     */
    private function buildDefinition($name, array $meta, array $fields, $isSystem = false, $table = null)
    {
        if ($table === null) {
            $table = isset($meta['table']) && $meta['table'] !== '' ? (string)$meta['table'] : $name;
        }
        return [
            'name'        => $name,
            'title'       => isset($meta['title']) ? (string)$meta['title'] : $name,
            'table'       => $table,
            'description' => isset($meta['description']) ? (string)$meta['description'] : '',
            'is_system'   => (bool)$isSystem,
            'status'      => isset($meta['status']) ? (int)$meta['status'] : 1,
            'sort_order'  => isset($meta['sort_order']) ? (int)$meta['sort_order'] : 0,
            'options'     => isset($meta['options']) && is_array($meta['options']) ? $meta['options'] : [],
            'fields'      => $fields,
        ];
    }

    /**
     * 按模型能力开关补齐物理列（置顶 / 推荐等列型能力）
     *
     * 任何调用 createModel/updateModel 的入口（后台、插件、脚本）都应得到与开关一致的列，
     * 不只依赖后台控制器保存后再补一次。
     *
     * @param string $table
     * @param array  $options
     * @return void
     */
    private function syncFeatureColumns($table, array $options)
    {
        if ($table === '' || !$this->ddl()->hasTable($table)) {
            return;
        }
        $map = \qbcms\Core\ContentCapabilities::columnMap();
        foreach ($map as $key => $column) {
            if (empty($options[$key])) {
                continue;
            }
            if ($this->ddl()->hasColumn($table, $column)) {
                continue;
            }
            $def = \qbcms\Core\ContentCapabilities::get($key);
            $columnDef = is_array($def) && !empty($def['columnDef']) ? $def['columnDef'] : ['type' => 'int', 'nullable' => false, 'default' => 0];
            try {
                $this->ddl()->addColumn($table, $column, $columnDef);
            } catch (\Throwable $e) {
                // 补列失败不阻断模型创建：渲染与写入侧会按实际列自动失效
            }
        }
    }

    /**
     * options 序列化（models.options / model_fields.options 均为 NOT NULL 无默认，必须给值）
     * @param mixed $options
     * @return string
     */
    private function encodeOptions($options)
    {
        if (!is_array($options)) {
            $options = [];
        }
        $json = json_encode($options, JSON_UNESCAPED_UNICODE);
        return $json === false ? '[]' : $json;
    }

    /**
     * default_value 归一化：空串与 null 一律存 null（列为可空）
     * @param array $fdef
     * @return string|null
     */
    private function defaultValue(array $fdef)
    {
        $v = isset($fdef['default']) ? $fdef['default'] : null;
        if ($v === null || $v === '') {
            return null;
        }
        if (is_array($v)) {
            $json = json_encode($v, JSON_UNESCAPED_UNICODE);
            return $json === false ? null : $json;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        return (string)$v;
    }

    /** @param string $fname @param array $fdef @return string */
    private function fieldLabel($fname, array $fdef)
    {
        $label = isset($fdef['label']) ? trim((string)$fdef['label']) : '';
        return $label === '' ? (string)$fname : $label;
    }

    /** @param array $fdef @return string */
    private function fieldType(array $fdef)
    {
        $type = isset($fdef['type']) ? (string)$fdef['type'] : 'text';
        return Manifest::isFieldType($type) ? $type : 'text';
    }

    /**
     * 失效并重载注册中心（不清进程内列缓存，见类注释）
     * @return void
     */
    private function refreshRegistry()
    {
        $reg = $this->registry();
        $reg->invalidate();
        $reg->reload();
    }
}