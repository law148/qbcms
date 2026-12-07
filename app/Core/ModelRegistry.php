<?php
/**
 * ModelRegistry - 动态内容模型 / 字段引擎的注册中心
 *
 * 职责：
 *   1. 收集并校验全部模型定义，来源分三类，优先级为「运行期 > 数据库 > 系统内置」：
 *        a. builtin    系统内置模型（文章 articles / 单页 pages / 专题 topics），只读、禁止结构性改动；
 *        b. database   后台可视化新建的模型，落库于 qbcms_models / qbcms_model_fields（可缓存）；
 *        c. runtime    插件或主题在运行期通过 register() 声明的模型，不落库、每次请求重建。
 *   2. 启动时调用 ModelSchema::ensure() 幂等补齐表结构（既有站点首次升级自愈）。
 *   3. 数据库来源的模型定义以 JSON 文件缓存，用「行数 + 最大 update_time」四元组作为失效指纹；
 *      任一模型/字段行发生写入即自动失效，无需手工清理。
 *   4. 同时承载插件模板标签注册（registerTemplateTag / templateTags），供 View 层消费。
 *   5. 全部标识符（模型名、表名、字段名、索引名）强制白名单校验，
 *      动态表名/列名一律取自此处，禁止任何原始输入拼接进 SQL。
 *
 * 依赖：qbcms\Core\Database（执行）、qbcms\Core\Db\DDL（表结构检测）、
 *       qbcms\Core\Db\ModelSchema（结构化定义）、qbcms\Core\Manifest（类型与标识符白名单）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\DDL;
use qbcms\Core\Db\ModelSchema;
use qbcms\Core\Manifest;

class ModelRegistry
{
    /** 缓存文件名（落于 CACHE_PATH 下） */
    const CACHE_FILE = 'models.registry.json';

    /** 定义来源 */
    const SOURCE_BUILTIN  = 'builtin';
    const SOURCE_DATABASE = 'database';
    const SOURCE_RUNTIME  = 'runtime';

    /**
     * 每张动态表都隐含的基础列（不允许字段声明覆盖，也不允许作为字段名）
     * 说明：这些列由字段引擎统一维护，用户自定义字段不得与之重名。
     */
    const BASE_COLUMNS = ['id', 'create_time', 'update_time', 'status', 'sort_order'];

    /** @var ModelRegistry|null */
    private static $instance = null;

    /** @var Database|null */
    private $db;

    /** @var DDL|null */
    private $ddl;

    /** @var bool */
    private $cacheEnabled;

    /** @var string|null 缓存目录；为空时取 CACHE_PATH */
    private $cacheDir;

    /** @var array name => 归一化后的模型定义 */
    private $models = [];

    /** @var array tag => 模板标签定义 */
    private $templateTags = [];

    /** @var string[] 收集到的校验/加载错误（不抛异常，供后台诊断） */
    private $errors = [];

    /** @var bool 是否已完成数据库来源定义的加载 */
    private $loaded = false;

    /** @var bool 是否已尝试过结构补齐 */
    private $schemaEnsured = false;

    /** @var array|null ModelSchema::ensure() 的结果 */
    private $schemaResult = null;

    /** @var array table => 列名数组（进程内缓存） */
    private $columnCache = [];

    /**
     * @param Database|null $db           数据库实例；为空时延迟取全局单例
     * @param DDL|null      $ddl          双库 DDL 工具；为空时按需构造
     * @param bool          $cacheEnabled 是否启用磁盘缓存（测试可关闭）
     * @param string|null   $cacheDir     缓存目录；为空时取 CACHE_PATH
     */
    public function __construct($db = null, $ddl = null, $cacheEnabled = true, $cacheDir = null)
    {
        $this->db = $db;
        $this->ddl = $ddl;
        $this->cacheEnabled = (bool)$cacheEnabled;
        $this->cacheDir = $cacheDir;
    }

    /**
     * 全局单例
     * @return ModelRegistry
     */
    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 重置单例（仅测试使用）
     */
    public static function reset()
    {
        self::$instance = null;
    }

    // ================================================================
    // 一、依赖（延迟解析）
    // ================================================================

    /**
     * @return Database
     */
    public function db()
    {
        if ($this->db === null) {
            $this->db = Database::getInstance();
        }
        return $this->db;
    }

    /**
     * @return DDL
     */
    public function ddl()
    {
        if ($this->ddl === null) {
            $this->ddl = new DDL($this->db());
        }
        return $this->ddl;
    }

    /**
     * 当前数据库驱动 sqlite | mysql
     * @return string
     */
    public function dbType()
    {
        return $this->ddl()->dbType();
    }

    /**
     * 缓存目录
     * @return string
     */
    private function cacheDir()
    {
        if ($this->cacheDir !== null) {
            return rtrim($this->cacheDir, '/\\');
        }
        return defined('CACHE_PATH') ? rtrim(CACHE_PATH, '/\\') : sys_get_temp_dir();
    }

    /**
     * 缓存文件绝对路径
     * @return string
     */
    public function cacheFile()
    {
        return $this->cacheDir() . DIRECTORY_SEPARATOR . self::CACHE_FILE;
    }

    // ================================================================
    // 二、结构补齐
    // ================================================================

    /**
     * 幂等补齐 models / model_fields 两表与 categories.model 列（每实例仅执行一次）。
     * 任何异常均被吞掉并记录，绝不因结构问题中断站点。
     *
     * @return array ['created'=>[], 'skipped'=>[], 'added'=>[], 'indexes'=>[]]
     */
    public function ensureSchema()
    {
        if ($this->schemaEnsured) {
            return $this->schemaResult ?: ['created' => [], 'skipped' => [], 'added' => [], 'indexes' => []];
        }
        $this->schemaEnsured = true;
        try {
            $this->schemaResult = ModelSchema::ensure($this->ddl());
        } catch (\Throwable $e) {
            $this->schemaResult = ['created' => [], 'skipped' => [], 'added' => [], 'indexes' => []];
            $this->errors[] = '结构补齐失败: ' . $e->getMessage();
        }
        return $this->schemaResult;
    }

    // ================================================================
    // 三、加载（内置 → 缓存/数据库 → 运行期）
    // ================================================================

    /**
     * 加载全部模型定义（幂等）
     * @return void
     */
    public function load()
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;

        // 1. 系统内置模型始终存在（不写入缓存）
        foreach (self::builtinModels() as $def) {
            $this->register($def, self::SOURCE_BUILTIN, true);
        }

        // 2. 数据库来源：优先读缓存
        $cached = $this->readCache();
        if ($cached !== null) {
            foreach ($cached as $def) {
                $this->register($def, self::SOURCE_DATABASE, false);
            }
            return;
        }

        // 3. 缓存失效：补齐结构后从数据库读取，并回写缓存
        $this->ensureSchema();
        $defs = $this->readDbDefinitions();
        foreach ($defs as $def) {
            $this->register($def, self::SOURCE_DATABASE, false);
        }
        $this->writeCache($defs);
    }

    /**
     * 强制重新加载（清内存 + 删缓存 + 重新读库）
     * @return void
     */
    public function reload()
    {
        $this->models = [];
        $this->loaded = false;
        $this->schemaEnsured = false;
        $this->deleteCache();
        $this->load();
    }

    /**
     * 使缓存失效（删磁盘缓存 + 清内存），下次 load() 重新读库
     * @return void
     */
    public function invalidate()
    {
        $this->deleteCache();
        $this->models = [];
        $this->loaded = false;
    }

    /**
     * 从数据库读取模型与字段定义（未归一化前的原始行 → 归一化数组）
     * @return array
     */
    private function readDbDefinitions()
    {
        $db = $this->db();
        $modelsTable = $db->table(ModelSchema::TABLE_MODELS);
        $fieldsTable = $db->table(ModelSchema::TABLE_MODEL_FIELDS);

        try {
            $modelRows = $db->fetchAll("SELECT * FROM {$modelsTable} ORDER BY sort_order ASC, id ASC");
            $fieldRows = $db->fetchAll("SELECT * FROM {$fieldsTable} ORDER BY model_id ASC, sort_order ASC, id ASC");
        } catch (\Throwable $e) {
            $this->errors[] = '读取模型定义失败: ' . $e->getMessage();
            return [];
        }

        $fieldsByModel = [];
        foreach ($fieldRows as $row) {
            $mid = (int)(isset($row['model_id']) ? $row['model_id'] : 0);
            $fieldsByModel[$mid][] = $row;
        }

        $out = [];
        foreach ($modelRows as $row) {
            $id = (int)(isset($row['id']) ? $row['id'] : 0);
            $fields = [];
            foreach ((isset($fieldsByModel[$id]) ? $fieldsByModel[$id] : []) as $frow) {
                if ((int)(isset($frow['status']) ? $frow['status'] : 1) !== 1) {
                    continue; // 停用字段不参与运行
                }
                $fields[(string)$frow['name']] = [
                    'type'        => isset($frow['type']) ? $frow['type'] : 'text',
                    'label'       => isset($frow['title']) ? $frow['title'] : $frow['name'],
                    'length'      => isset($frow['length']) ? (int)$frow['length'] : 0,
                    'required'    => !empty($frow['required']),
                    'index'       => isset($frow['index_type']) ? $frow['index_type'] : '',
                    'default'     => isset($frow['default_value']) ? $frow['default_value'] : null,
                    'options'     => isset($frow['options']) ? $frow['options'] : '',
                    'searchable'  => !empty($frow['searchable']),
                    // locked=1：系统内置字段（不可删除、不可改字段名与类型）
                    'locked'      => !empty($frow['locked']),
                    // label_locked=1：连显示名也不可改
                    'label_locked' => !empty($frow['label_locked']),
                    'sort_order'  => isset($frow['sort_order']) ? (int)$frow['sort_order'] : 0,
                ];
            }

            $options = isset($row['options']) ? $row['options'] : '';
            $decoded = is_string($options) && $options !== '' ? json_decode($options, true) : [];
            if (!is_array($decoded)) {
                $decoded = [];
            }

            $modelName = isset($row['name']) ? (string)$row['name'] : '';
            $out[] = [
                'name'        => $modelName,
                'title'       => isset($row['title']) ? $row['title'] : '',
                'table'       => isset($row['table_name']) ? $row['table_name'] : '',
                'description' => isset($row['description']) ? $row['description'] : '',
                // 内置模型名（article/page/topic）在库中有行时同样按内置处理，
                // 以便 register() 走「合并自定义字段」分支，并跳过 BASE_COLUMNS 校验
                'is_system'   => in_array($modelName, array_keys(self::builtinModels()), true),
                'status'      => isset($row['status']) ? (int)$row['status'] : 1,
                'sort_order'  => isset($row['sort_order']) ? (int)$row['sort_order'] : 0,
                'id'          => $id,
                'options'     => $decoded,
                'fields'      => $fields,
            ];
        }
        return $out;
    }

    // ================================================================
    // 四、缓存
    // ================================================================

    /**
     * 定义指纹：models / model_fields 两表的（行数, 最大 update_time）四元组。
     * 任一写入都会改变指纹；表不存在时返回 null（强制重建）。
     *
     * @return string|null
     */
    public function stamp()
    {
        try {
            $db = $this->db();
            $m = $db->fetch(
                'SELECT COUNT(*) AS c, COALESCE(MAX(update_time), 0) AS t FROM ' . $db->table(ModelSchema::TABLE_MODELS)
            );
            $f = $db->fetch(
                'SELECT COUNT(*) AS c, COALESCE(MAX(update_time), 0) AS t FROM ' . $db->table(ModelSchema::TABLE_MODEL_FIELDS)
            );
        } catch (\Throwable $e) {
            return null;
        }
        if (!$m || !$f) {
            return null;
        }
        return (int)$m['c'] . ':' . (int)$m['t'] . ':' . (int)$f['c'] . ':' . (int)$f['t'];
    }

    /**
     * 读取缓存；未命中 / 失效 / 关闭缓存时返回 null
     * @return array|null
     */
    private function readCache()
    {
        if (!$this->cacheEnabled) {
            return null;
        }
        $file = $this->cacheFile();
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['stamp']) || !isset($data['models']) || !is_array($data['models'])) {
            return null;
        }
        // 结构修订号不一致即视为失效：代码升级后旧缓存不得继续生效，
        // 否则 ensureSchema() 会被短路，新增列（is_visible / category_id）无法自愈。
        if (!isset($data['revision']) || (int)$data['revision'] !== ModelSchema::SCHEMA_REVISION) {
            return null;
        }
        $stamp = $this->stamp();
        if ($stamp === null || $data['stamp'] !== $stamp) {
            return null;
        }
        return $data['models'];
    }

    /**
     * 写入缓存（原子写：临时文件 + rename）
     * @param array $defs 数据库来源的归一化定义数组
     * @return void
     */
    private function writeCache(array $defs)
    {
        if (!$this->cacheEnabled) {
            return;
        }
        $stamp = $this->stamp();
        if ($stamp === null) {
            return; // 表不可用时不写缓存
        }
        $payload = [
            'version'  => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
            'revision' => ModelSchema::SCHEMA_REVISION,
            'stamp'    => $stamp,
            'time'     => time(),
            'models'   => $defs,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $dir = $this->cacheDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $file = $this->cacheFile();
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return;
        }
        if (!@rename($tmp, $file)) {
            @unlink($file);
            @rename($tmp, $file);
        }
    }

    /**
     * 删除磁盘缓存
     * @return void
     */
    private function deleteCache()
    {
        $file = $this->cacheFile();
        if (is_file($file)) {
            @unlink($file);
        }
    }

    // ================================================================
    // 五、注册与校验
    // ================================================================

    /**
     * 注册一个模型定义
     *
     * @param array  $def             模型定义（name/title/table/fields[]/options[]）
     * @param string $source          来源：builtin | database | runtime
     * @param bool   $allowSystemSeed 是否允许写入系统内置定义（仅初始化时 true）
     * @return bool 是否登记成功
     * @throws \InvalidArgumentException 定义非法
     */
    public function register(array $def, $source = self::SOURCE_RUNTIME, $allowSystemSeed = false)
    {
        $norm = $this->normalizeDefinition($def, $source);

        if (isset($this->models[$norm['name']])) {
            $existing = $this->models[$norm['name']];

            // 系统内置模型：数据库来源按「合并自定义字段」处理 —— 内置字段保留锁定、
            // 结构以内置声明为准；用户在 qbcms_model_fields 中新增的自定义字段并入定义。
            // 其余来源（运行期）一律拒绝覆盖，避免内置模型被替换。
            if (!empty($existing['is_system'])) {
                if (!$allowSystemSeed && $source === self::SOURCE_DATABASE) {
                    $this->models[$norm['name']] = $this->mergeIntoBuiltin($existing, $norm);
                    return true;
                }
                if (!$allowSystemSeed) {
                    $this->errors[] = '模型 ' . $norm['name'] . ' 为系统内置模型，拒绝被 ' . $source . ' 定义覆盖';
                    return false;
                }
            }
            // 数据库来源不得覆盖运行期声明（运行期优先级更高）
            if ($source === self::SOURCE_DATABASE && $existing['source'] === self::SOURCE_RUNTIME) {
                return false;
            }
            // 同类来源重复登记：以先到者为准
            if (!$allowSystemSeed && $source === $existing['source'] && $source !== self::SOURCE_RUNTIME) {
                return false;
            }
        }

        if ($source === self::SOURCE_RUNTIME && empty($def['is_system'])) {
            $norm['is_system'] = false;
        }
        $this->models[$norm['name']] = $norm;
        return true;
    }

    /**
     * 将数据库来源字段合并进系统内置模型定义。
     *
     * 规则：
     *   - 字段顺序以数据库行为准（sort_order ASC, id ASC）；内置声明中库内缺失的字段兜底追加；
     *   - 内置字段（内置声明里已有的）结构（name / type / length / index）以内置声明为准，
     *     可编辑元数据（label（除非 label_locked）/ required / searchable / default / sort_order）以数据库行为准；
     *   - 数据库中的新增字段（内置声明里没有的）按用户自定义字段原样并入（locked=false）。
     *
     * @param array $builtin 已登记的内置模型定义（fields 全部 locked=true）
     * @param array $db      数据库来源归一化定义
     * @return array
     */
    private function mergeIntoBuiltin(array $builtin, array $db)
    {
        $merged = [];
        $dbFields = isset($db['fields']) && is_array($db['fields']) ? $db['fields'] : [];

        foreach ($dbFields as $fname => $dfield) {
            $fname = (string)$fname;
            if (is_array($dfield) && isset($builtin['fields'][$fname])) {
                // 内置字段：结构以内置为准，仅沿用数据库上的可编辑元数据
                $merged[$fname] = $this->mergeBuiltinField($builtin['fields'][$fname], $dfield);
            } elseif (is_array($dfield)) {
                // 用户新增的自定义字段：可增可改可删
                $dfield['name'] = $fname;
                $dfield['locked'] = false;
                $dfield['label_locked'] = false;
                $merged[$fname] = $dfield;
            }
        }

        // 兜底追加：内置声明中库内缺失的字段（保持内置声明顺序）
        foreach ($builtin['fields'] as $fname => $bfield) {
            if (!isset($merged[$fname])) {
                $merged[$fname] = $bfield;
            }
        }

        $builtin['fields'] = $merged;
        // 内置模型的标题 / 描述 / 表名 / 选项以内置声明为准，仅状态与排序沿用数据库
        if (isset($db['status'])) {
            $builtin['status'] = (int)$db['status'];
        }
        return $builtin;
    }

    /**
     * 合并单个内置字段：结构（name / type / length / index）以内置声明为准，
     * 可编辑元数据（label / required / searchable / default / sort_order）以数据库行为准。
     * label_locked=1 时连显示名也以内置声明为准。
     *
     * @param array $bfield 内置声明字段（归一化）
     * @param array $dfield 数据库行字段（归一化）
     * @return array
     */
    public function mergeBuiltinField(array $bfield, array $dfield)
    {
        $out = $bfield;
        $out['locked'] = true;

        if (empty($bfield['label_locked'])) {
            $label = isset($dfield['label']) ? trim((string)$dfield['label']) : '';
            if ($label !== '') {
                $out['label'] = $label;
            }
        }
        if (array_key_exists('required', $dfield)) {
            $out['required'] = !empty($dfield['required']);
        }
        if (array_key_exists('searchable', $dfield)) {
            $out['searchable'] = !empty($dfield['searchable']);
        }
        if (array_key_exists('default', $dfield)) {
            $out['default'] = $dfield['default'];
        }
        if (isset($dfield['sort_order'])) {
            $out['sort_order'] = (int)$dfield['sort_order'];
        }
        return $out;
    }

    /**
     * 校验并归一化模型定义
     *
     * @param array  $def
     * @param string $source
     * @return array
     * @throws \InvalidArgumentException
     */
    public function normalizeDefinition(array $def, $source = self::SOURCE_RUNTIME)
    {
        $errors = $this->validateDefinition($def, $source);
        if (!empty($errors)) {
            throw new \InvalidArgumentException('模型定义非法: ' . implode('; ', $errors));
        }

        $name = strtolower(trim((string)$def['name']));
        $table = isset($def['table']) && $def['table'] !== '' ? strtolower(trim((string)$def['table'])) : $name;
        $title = isset($def['title']) ? trim((string)$def['title']) : '';
        if ($title === '') {
            $title = $name;
        }

        $fields = [];
        $isBuiltin = ($source === self::SOURCE_BUILTIN);
        $i = 0;
        foreach ($def['fields'] as $fname => $fdef) {
            $field = $this->normalizeField((string)$fname, $fdef);
            // 老站点相册模型（1.9.0 前创建）的图集字段未存 with_caption 选项：
            // 默认按「每图配说明」渲染，与内置相册预设一致；显式保存 0 时保持关闭。
            if ($name === 'album' && $field['type'] === 'images' && !array_key_exists('with_caption', $field['options'])) {
                $field['options']['with_caption'] = 1;
            }
            if ($isBuiltin) {
                // 内置模型的全部内置字段锁定：不可删除、不可改字段名与类型。
                // 判定必须用来源（SOURCE_BUILTIN），不得用 is_system —— 否则数据库来源
                // （即用户新增字段所在的 qbcms_model_fields 行）会被误置为锁定。
                $field['locked'] = true;
                // 内置字段排序以声明顺序为准（步长 10，便于后续插入自定义字段）
                $field['sort_order'] = $i * 10;
            }
            $fields[(string)$fname] = $field;
            $i++;
        }

        return [
            'name'        => $name,
            'title'       => $title,
            'table'       => $table,
            'description' => isset($def['description']) ? (string)$def['description'] : '',
            'is_system'   => !empty($def['is_system']),
            'status'      => isset($def['status']) ? (int)$def['status'] : 1,
            'sort_order'  => isset($def['sort_order']) ? (int)$def['sort_order'] : 0,
            'id'          => isset($def['id']) ? (int)$def['id'] : null,
            'options'     => isset($def['options']) && is_array($def['options']) ? $def['options'] : [],
            'source'      => $source,
            'fields'      => $fields,
        ];
    }

    /**
     * 逐条校验模型定义，返回错误列表（空数组表示合法）
     *
     * 说明：系统内置（或 is_system=true）模型描述的是已存在的专用内容表，
     * 其字段天然包含 status / sort_order / create_time / update_time 等基础列，
     * 因此「字段不得与基础列重名」这条只对数据库来源与运行期自定义模型生效。
     *
     * @param array       $def
     * @param string|null $source
     * @return string[]
     */
    public function validateDefinition(array $def, $source = self::SOURCE_RUNTIME)
    {
        $errors = [];

        $isSystemDef = ($source === self::SOURCE_BUILTIN) || !empty($def['is_system']);

        $name = isset($def['name']) ? (string)$def['name'] : '';
        if ($name === '' || !Manifest::isValidIdentifier($name)) {
            $errors[] = 'name: 模型名不合法（小写字母开头，仅限小写字母/数字/下划线，最长 64）';
        } elseif (in_array($name, Manifest::RESERVED_NAMES, true)) {
            $errors[] = 'name: ' . $name . ' 为系统保留名';
        }

        $table = isset($def['table']) && $def['table'] !== '' ? (string)$def['table'] : $name;
        if (!Manifest::isValidIdentifier($table)) {
            $errors[] = 'table: 表名不合法（小写字母开头，仅限小写字母/数字/下划线，最长 64）';
        } elseif (in_array($table, Manifest::RESERVED_NAMES, true)) {
            $errors[] = 'table: ' . $table . ' 为系统保留名';
        }

        $title = isset($def['title']) ? (string)$def['title'] : '';
        if ($title !== '' && mb_strlen($title) > 64) {
            $errors[] = 'title: 模型标题不得超过 64 字符';
        }

        if (isset($def['status']) && !is_numeric($def['status'])) {
            $errors[] = 'status: 状态必须为整数';
        }

        if (!isset($def['fields']) || !is_array($def['fields']) || empty($def['fields'])) {
            $errors[] = 'fields: 至少定义一个字段';
            return $errors;
        }

        foreach ($def['fields'] as $fname => $fdef) {
            $fname = (string)$fname;
            // 字段名只受标识符模式约束：Manifest::RESERVED_NAMES 仅限制
            // 模型名 / 表名，而 pages、topics 等既有表本就有 template 之类的列。
            if (!preg_match(Manifest::IDENTIFIER_PATTERN, $fname)) {
                $errors[] = "fields.{$fname}: 字段名不合法（小写字母开头，仅限小写字母/数字/下划线）";
                continue;
            }
            if (in_array($fname, self::BASE_COLUMNS, true) && !$isSystemDef) {
                $errors[] = "fields.{$fname}: 与字段引擎基础列重名（" . implode('/', self::BASE_COLUMNS) . "）";
                continue;
            }
            if (!is_array($fdef)) {
                $errors[] = "fields.{$fname}: 字段定义必须为数组";
                continue;
            }
            if (!isset($fdef['type']) || !Manifest::isFieldType($fdef['type'])) {
                $errors[] = "fields.{$fname}.type: 字段类型不合法（允许：" . implode(', ', Manifest::fieldTypeNames()) . '）';
                continue;
            }
            $meta = Manifest::fieldTypes();
            $meta = $meta[$fdef['type']];
            if (isset($fdef['length'])) {
                $len = (int)$fdef['length'];
                if ($len < 0 || $len > 65535) {
                    $errors[] = "fields.{$fname}.length: 长度须为 0-65535 的整数";
                } elseif ($len > 0 && empty($meta['has_length'])) {
                    $errors[] = "fields.{$fname}.length: 类型 {$fdef['type']} 不支持自定义长度";
                }
            }
            if (isset($fdef['index']) && !in_array($fdef['index'], Manifest::FIELD_INDEX_TYPES, true)) {
                $errors[] = "fields.{$fname}.index: 只允许 ''/index/unique";
            }
            $needsOptions = in_array($fdef['type'], ['select', 'radio', 'checkbox'], true);
            if ($needsOptions && (empty($fdef['options']) || (!is_array($fdef['options']) && !is_string($fdef['options'])))) {
                $errors[] = "fields.{$fname}.options: 类型 {$fdef['type']} 必须提供选项";
            }
        }

        return $errors;
    }

    /**
     * 归一化单个字段
     * @param string $fname
     * @param array  $def
     * @return array
     */
    public function normalizeField($fname, array $def)
    {
        $type = isset($def['type']) ? (string)$def['type'] : 'text';
        if (!Manifest::isFieldType($type)) {
            $type = 'text';
        }
        $types = Manifest::fieldTypes();
        $meta = $types[$type];

        $length = isset($def['length']) ? (int)$def['length'] : 0;
        if ($length < 0) {
            $length = 0;
        }
        if ($length > 0 && empty($meta['has_length'])) {
            $length = 0;
        }

        $index = isset($def['index']) ? (string)$def['index'] : '';
        if (!in_array($index, Manifest::FIELD_INDEX_TYPES, true)) {
            $index = '';
        }

        $options = isset($def['options']) ? $def['options'] : [];
        if (is_string($options)) {
            $decoded = $options === '' ? [] : json_decode($options, true);
            $options = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($options)) {
            $options = [];
        }

        $label = isset($def['label']) ? trim((string)$def['label']) : '';
        if ($label === '') {
            $label = $fname;
        }

        return [
            'name'       => $fname,
            'label'      => $label,
            'type'       => $type,
            'length'     => $length,
            'required'   => !empty($def['required']),
            'index'      => $index,
            'default'    => isset($def['default']) ? $def['default'] : null,
            'options'    => $options,
            'searchable' => !empty($def['searchable']),
            // 锁定标记：locked=1 为系统内置字段（不可删除、不可改字段名与类型）；
            // label_locked=1 连显示名也不可改。SOURCE_BUILTIN 归一化时统一置 locked=true。
            'locked'       => !empty($def['locked']),
            'label_locked' => !empty($def['label_locked']),
            'sort_order'   => isset($def['sort_order']) ? (int)$def['sort_order'] : 0,
            // 供 DDL 加列使用
            'sql'        => isset($def['sql']) ? $def['sql'] : null,
        ];
    }

    // ================================================================
    // 六、读取
    // ================================================================

    /**
     * 全部模型
     * @param bool $enabledOnly 仅启用的模型
     * @return array name => 定义
     */
    public function all($enabledOnly = false)
    {
        $this->load();
        if (!$enabledOnly) {
            return $this->models;
        }
        $out = [];
        foreach ($this->models as $name => $def) {
            if ((int)$def['status'] === 1) {
                $out[$name] = $def;
            }
        }
        return $out;
    }

    /**
     * 模型名列表
     * @param bool $enabledOnly
     * @return string[]
     */
    public function names($enabledOnly = false)
    {
        return array_keys($this->all($enabledOnly));
    }

    /**
     * 取单个模型定义
     * @param string $name
     * @return array|null
     */
    public function get($name)
    {
        $this->load();
        $name = strtolower(trim((string)$name));
        return isset($this->models[$name]) ? $this->models[$name] : null;
    }

    /**
     * 模型是否存在
     * @param string $name
     * @return bool
     */
    public function has($name)
    {
        return $this->get($name) !== null;
    }

    /**
     * 模型对应表名（不含前缀）；未定义返回 null
     * @param string $name
     * @return string|null
     */
    public function table($name)
    {
        $def = $this->get($name);
        return $def === null ? null : $def['table'];
    }

    /**
     * 模型字段集合（归一化）
     * @param string $name
     * @return array
     */
    public function fields($name)
    {
        $def = $this->get($name);
        return $def === null ? [] : $def['fields'];
    }

    /**
     * 单个字段定义
     * @param string $name
     * @param string $field
     * @return array|null
     */
    public function field($name, $field)
    {
        $fields = $this->fields($name);
        return isset($fields[$field]) ? $fields[$field] : null;
    }

    /**
     * 可搜索字段名列表
     * @param string $name
     * @return string[]
     */
    public function searchableFields($name)
    {
        $out = [];
        foreach ($this->fields($name) as $fname => $def) {
            if (!empty($def['searchable'])) {
                $out[] = $fname;
            }
        }
        return $out;
    }

    /**
     * 模型选项
     * @param string $name
     * @return array
     */
    public function options($name)
    {
        $def = $this->get($name);
        return $def === null ? [] : $def['options'];
    }

    /**
     * 模型是否允许前台投稿
     *
     * 读取模型 options.member_post；未显式配置时按历史行为取默认：
     *   article 默认允许（存量站点原有投稿能力不变），其它模型默认不允许（安全默认）。
     *
     * @param string $name 模型标识
     * @return bool
     */
    public function allowsMemberPost($name)
    {
        $name = (string)$name;
        if ($name === '') {
            return false;
        }
        $opts = $this->options($name);
        if (array_key_exists('member_post', $opts)) {
            return (int)$opts['member_post'] === 1;
        }
        return $name === 'article';
    }

    /**
     * 是否系统内置模型（只读）
     * @param string $name
     * @return bool
     */
    public function isSystem($name)
    {
        $def = $this->get($name);
        return $def !== null && !empty($def['is_system']);
    }

    /**
     * 表实际列名（进程内缓存）
     * @param string $table 不含前缀
     * @return string[]
     */
    public function columnsOf($table)
    {
        if (!isset($this->columnCache[$table])) {
            try {
                $this->columnCache[$table] = $this->ddl()->columns($table);
            } catch (\Throwable $e) {
                $this->columnCache[$table] = [];
            }
        }
        return $this->columnCache[$table];
    }

    /**
     * 字段类型 → 自动表单控件
     * @param string $type
     * @return string
     */
    public function controlFor($type)
    {
        $types = Manifest::fieldTypes();
        return isset($types[$type]) ? $types[$type]['input'] : 'text';
    }

    /**
     * 生成某模型的表单控件描述（供后台自动渲染）
     * @param string $name
     * @return array field => ['label','type','input','required','length','options','default','searchable','index']
     */
    public function formControls($name)
    {
        $out = [];
        foreach ($this->fields($name) as $fname => $def) {
            $out[$fname] = [
                'label'      => $def['label'],
                'type'       => $def['type'],
                'input'      => $this->controlFor($def['type']),
                'required'   => $def['required'],
                'length'     => $def['length'],
                'options'    => $def['options'],
                'default'    => $def['default'],
                'searchable' => $def['searchable'],
                'index'      => $def['index'],
            ];
        }
        return $out;
    }

    /**
     * 收集到的错误
     * @return string[]
     */
    public function errors()
    {
        return $this->errors;
    }

    // ================================================================
    // 七、模板标签注册（供插件 / 核心接入）
    // ================================================================

    /**
     * 注册模板标签
     * @param string $tag    标签名（不含 qbcms: 前缀）
     * @param array  $def    标签定义
     * @param string $source
     * @return bool
     */
    public function registerTemplateTag($tag, array $def, $source = self::SOURCE_RUNTIME)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string)$tag)) {
            $this->errors[] = '模板标签名不合法: ' . (string)$tag;
            return false;
        }
        $this->templateTags[(string)$tag] = [
            'tag'    => (string)$tag,
            'source' => $source,
            'def'    => $def,
        ];
        return true;
    }

    /**
     * 全部模板标签
     * @return array
     */
    public function templateTags()
    {
        return $this->templateTags;
    }

    /**
     * 单个模板标签定义
     * @param string $tag
     * @return array|null
     */
    public function templateTag($tag)
    {
        return isset($this->templateTags[$tag]) ? $this->templateTags[$tag] : null;
    }

    // ================================================================
    // 八、系统内置模型
    // ================================================================

    /**
     * 系统内置模型（文章 / 单页 / 专题）
     *
     * 这三个模型的表由安装程序创建、内容由各自的专用控制器管理，
     * 故一律 is_system=true：字段只读、禁止结构性改动、禁止删除。
     *
     * @return array
     */
    public static function builtinModels()
    {
        return [
            'article' => [
                'name'        => 'article',
                'title'       => '文章',
                'table'       => 'articles',
                'description' => '系统内置文章模型，由文章控制器管理，字段只读。',
                'is_system'   => true,
                'status'      => 1,
                'sort_order'  => 0,
                'options'     => ['primary_key' => 'id', 'managed_by' => 'ArticleController', 'readonly' => true],
                'fields'      => [
                    // title / content 为前台模板、搜索与摘要生成的硬编码调用点，连显示名都不允许改
                    'title'       => ['type' => 'text',     'label' => '标题',   'required' => true, 'searchable' => true, 'label_locked' => true],
                    'subtitle'    => ['type' => 'text',     'label' => '副标题', 'searchable' => true],
                    'description' => ['type' => 'textarea', 'label' => '摘要'],
                    'content'     => ['type' => 'editor',   'label' => '内容',   'label_locked' => true],
                    'thumb'       => ['type' => 'image',    'label' => '缩略图'],
                    'author'      => ['type' => 'text',     'label' => '作者',   'searchable' => true],
                    'source'      => ['type' => 'text',     'label' => '来源'],
                    'seo_title'   => ['type' => 'text',     'label' => 'SEO 标题'],
                    'keywords'    => ['type' => 'text',     'label' => '关键词', 'searchable' => true],
                    'category_id' => ['type' => 'int',      'label' => '栏目ID', 'index' => 'index'],
                    'topic_id'    => ['type' => 'int',      'label' => '专题ID', 'index' => 'index'],
                    'member_id'   => ['type' => 'int',      'label' => '会员ID'],
                    'member_only' => ['type' => 'bool',     'label' => '仅会员可见'],
                    'type'        => ['type' => 'int',      'label' => '类型'],
                    'hits'        => ['type' => 'int',      'label' => '点击量'],
                    'sort_order'  => ['type' => 'int',      'label' => '排序值'],
                    'status'      => ['type' => 'int',      'label' => '状态'],
                    'is_recommend'=> ['type' => 'bool',     'label' => '推荐'],
                    'is_top'      => ['type' => 'bool',     'label' => '置顶'],
                    'publish_time'=> ['type' => 'int',      'label' => '发布时间'],
                    'create_time' => ['type' => 'int',      'label' => '创建时间'],
                    'update_time' => ['type' => 'int',      'label' => '更新时间'],
                ],
            ],
            'page' => [
                'name'        => 'page',
                'title'       => '单页',
                'table'       => 'pages',
                'description' => '系统内置单页模型，由单页控制器管理，字段只读。',
                'is_system'   => true,
                'status'      => 1,
                'sort_order'  => 10,
                'options'     => ['primary_key' => 'id', 'managed_by' => 'PageController', 'readonly' => true],
                'fields'      => [
                    'name'        => ['type' => 'text',     'label' => '名称', 'required' => true, 'searchable' => true],
                    'alias'       => ['type' => 'text',     'label' => '别名', 'required' => true, 'index' => 'unique'],
                    'seo_title'   => ['type' => 'text',     'label' => 'SEO 标题'],
                    'keywords'    => ['type' => 'text',     'label' => '关键词', 'searchable' => true],
                    'description' => ['type' => 'textarea', 'label' => '描述'],
                    'content'     => ['type' => 'editor',   'label' => '内容'],
                    'image'       => ['type' => 'image',    'label' => '图片'],
                    'template'    => ['type' => 'text',     'label' => '模板'],
                    'status'      => ['type' => 'int',      'label' => '状态'],
                    'create_time' => ['type' => 'int',      'label' => '创建时间'],
                    'update_time' => ['type' => 'int',      'label' => '更新时间'],
                ],
            ],
            'topic' => [
                'name'        => 'topic',
                'title'       => '专题',
                'table'       => 'topics',
                'description' => '系统内置专题模型，由专题控制器管理，字段只读。',
                'is_system'   => true,
                'status'      => 1,
                'sort_order'  => 20,
                'options'     => ['primary_key' => 'id', 'managed_by' => 'TopicController', 'readonly' => true],
                'fields'      => [
                    'title'       => ['type' => 'text',     'label' => '标题', 'required' => true, 'searchable' => true],
                    'alias'       => ['type' => 'text',     'label' => '别名', 'index' => 'index'],
                    'seo_title'   => ['type' => 'text',     'label' => 'SEO 标题'],
                    'keywords'    => ['type' => 'text',     'label' => '关键词', 'searchable' => true],
                    'description' => ['type' => 'textarea', 'label' => '描述'],
                    'image'       => ['type' => 'image',    'label' => '图片'],
                    'template'    => ['type' => 'text',     'label' => '模板'],
                    'sort'        => ['type' => 'int',      'label' => '排序值', 'index' => 'index'],
                    'status'      => ['type' => 'int',      'label' => '状态'],
                    'create_time' => ['type' => 'int',      'label' => '创建时间'],
                    'update_time' => ['type' => 'int',      'label' => '更新时间'],
                ],
            ],
        ];
    }
}