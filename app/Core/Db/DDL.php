<?php
/**
 * DDL - 双库（SQLite / MySQL）数据定义语言工具类
 *
 * 职责：
 *   1. 以同一份表定义，生成并执行 SQLite 与 MySQL 两套建表 / 加列语句；
 *   2. 只增列：addColumn 对已存在列做幂等跳过，绝不删除或改写既有列；
 *   3. 类型收敛：列类型只能取 Manifest::FIELD_TYPES 中的可移植集合，
 *      不含 ENUM / SET / TINYTEXT / MySQL 专有 JSON 等方言类型；
 *   4. 标识符强制白名单校验（表名、列名、索引名），杜绝拼接注入；
 *   5. 提供纯函数式 SQL 生成（createTableSql / exportPair / writeInstallFiles），
 *      供“新增数据表时同步产出 install.sql 与 install.mysql.sql”使用；
 *      install 脚本默认使用 {PREFIX} 占位符，安装时替换为目标站点前缀。
 *
 * 依赖：qbcms\Core\Database（执行）、qbcms\Core\Manifest（类型映射与标识符规则）。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

use qbcms\Core\Database;
use qbcms\Core\Manifest;

class DDL
{
    /**
     * 表前缀占位符：install.sql 中以此代替实际前缀，
     * 由 PluginManager::runSqlFile() 在安装时 str_replace 为 DB_PREFIX。
     */
    const PREFIX_PLACEHOLDER = '{PREFIX}';

    /** @var Database */
    private $db;

    /** @var string sqlite | mysql */
    private $dbType;

    /**
     * @param Database|null $db 数据库实例；为空时取全局单例
     */
    public function __construct(?Database $db = null)
    {
        $this->db = $db;
        $this->dbType = defined('DB_TYPE') ? strtolower(DB_TYPE) : 'sqlite';
    }

    /**
     * 数据库实例（延迟解析）
     *
     * 纯 SQL 生成（createTableSql / addColumnSql / exportPair / writeInstallFiles）
     * 不需要数据库连接，故构造函数不再立即连接，便于离线生成安装脚本。
     *
     * @return Database
     */
    private function db()
    {
        if ($this->db === null) {
            $this->db = Database::getInstance();
        }
        return $this->db;
    }

    /**
     * 当前数据库驱动
     * @return string
     */
    public function dbType()
    {
        return $this->dbType;
    }

    /**
     * 取含前缀的表名
     * @param string $name 不含前缀的表名
     * @return string
     */
    public function table($name)
    {
        return $this->db()->table($name);
    }

    // ================================================================
    // 一、Schema 检测
    // ================================================================

    /**
     * 表是否存在
     * @param string $table 不含前缀的表名
     * @return bool
     */
    public function hasTable($table)
    {
        $this->assertTableName($table);
        $full = $this->table($table);
        if ($this->dbType === 'mysql') {
            $row = $this->db()->fetch(
                'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$full]
            );
            return $row && (int)$row['c'] > 0;
        }
        $row = $this->db()->fetch(
            "SELECT COUNT(*) AS c FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$full]
        );
        return $row && (int)$row['c'] > 0;
    }

    /**
     * 列是否存在
     * @param string $table  不含前缀的表名
     * @param string $column 列名
     * @return bool
     */
    public function hasColumn($table, $column)
    {
        $this->assertTableName($table);
        $this->assertColumnName($column);
        $full = $this->table($table);
        if ($this->dbType === 'mysql') {
            $row = $this->db()->fetch(
                'SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$full, $column]
            );
            return $row && (int)$row['c'] > 0;
        }
        $rows = $this->db()->fetchAll("PRAGMA table_info(" . $this->quoteIdent($full) . ")");
        foreach ($rows as $r) {
            if (isset($r['name']) && $r['name'] === $column) {
                return true;
            }
        }
        return false;
    }

    /**
     * 返回表的所有列名
     * @param string $table 不含前缀的表名
     * @return string[]
     */
    public function columns($table)
    {
        $this->assertTableName($table);
        $full = $this->table($table);
        $out = [];
        if ($this->dbType === 'mysql') {
            $rows = $this->db()->fetchAll(
                'SELECT column_name AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position',
                [$full]
            );
            foreach ($rows as $r) {
                $out[] = $r['n'];
            }
            return $out;
        }
        $rows = $this->db()->fetchAll("PRAGMA table_info(" . $this->quoteIdent($full) . ")");
        foreach ($rows as $r) {
            if (isset($r['name'])) {
                $out[] = $r['name'];
            }
        }
        return $out;
    }

    // ================================================================
    // 二、DDL 执行
    // ================================================================

    /**
     * 建表（表已存在则跳过）
     *
     * @param string $table   不含前缀的表名
     * @param array  $columns 列定义：{列名: 定义}
     *        定义形式一（推荐）：['type'=>'text','length'=>120,'nullable'=>false,'default'=>...,'index'=>'','primary'=>bool,'auto_increment'=>bool]
     *        定义形式二（逃生口）：['sql'=>'VARCHAR(64) NOT NULL']
     * @param array  $options ['timestamps'=>bool,'engine'=>'InnoDB','charset'=>'utf8mb4','primary_key'=>'id','if_not_exists'=>bool]
     * @return bool 是否新建（false 表示已存在、未执行）
     */
    public function createTable($table, array $columns, array $options = [])
    {
        $this->assertTableName($table);
        if ($this->hasTable($table)) {
            return false;
        }
        $sql = $this->createTableSql($table, $columns, $options, $this->dbType);
        $this->db()->exec($sql);
        return true;
    }

    /**
     * 加列（只增列；列已存在则幂等跳过，绝不修改既有列）
     * @param string $table  不含前缀的表名
     * @param string $column 列名
     * @param array  $def    列定义（同 createTable 的元素格式）
     * @return bool 是否新增（false 表示列已存在）
     */
    public function addColumn($table, $column, array $def)
    {
        $this->assertTableName($table);
        $this->assertColumnName($column);
        if (!$this->hasTable($table)) {
            throw new \RuntimeException("表 {$table} 不存在，无法加列");
        }
        if ($this->hasColumn($table, $column)) {
            return false;
        }
        $sql = 'ALTER TABLE ' . $this->quoteIdent($this->table($table))
            . ' ADD COLUMN ' . $this->columnSql($column, $def, $this->dbType, false);
        $this->db()->exec($sql);
        return true;
    }

    /**
     * 按模型清单字段集合加列（供字段引擎增量升级使用）
     * @param string $table  不含前缀的表名
     * @param array  $fields Manifest 归一化后的 fields：{列名: [type=>..]}
     * @return array ['added'=>string[], 'skipped'=>string[]]
     */
    public function syncColumns($table, array $fields)
    {
        $added = [];
        $skipped = [];
        foreach ($fields as $name => $def) {
            if ($this->addColumn($table, $name, $def)) {
                $added[] = $name;
            } else {
                $skipped[] = $name;
            }
        }
        return ['added' => $added, 'skipped' => $skipped];
    }

    /**
     * 建索引（索引名同名则跳过）
     * @param string       $table
     * @param array|string $columns
     * @param bool         $unique
     * @param string|null  $name
     * @return bool 是否新建
     */
    public function createIndex($table, $columns, $unique = false, $name = null)
    {
        $this->assertTableName($table);
        $cols = is_array($columns) ? $columns : [$columns];
        foreach ($cols as $c) {
            $this->assertColumnName($c);
        }
        $full = $this->table($table);
        $indexName = $name ?: ('idx_' . $table . '_' . implode('_', $cols));
        // v1.11.0：索引名统一带表前缀。安装脚本建的是带前缀名（qbcms_models_ukey_name），
        // 而调用方传的是不带前缀名，按名判断存在性会漏判、在不带前缀的已有索引旁再建一套。
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        if ($prefix !== '' && strpos($indexName, $prefix) !== 0) {
            $indexName = $prefix . $indexName;
        }
        $this->assertIndexName($indexName);

        if ($this->indexExists($table, $indexName)) {
            return false;
        }
        $sql = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX '
            . $this->quoteIdent($indexName) . ' ON ' . $this->quoteIdent($full)
            . ' (' . implode(', ', array_map([$this, 'quoteIdent'], $cols)) . ')';
        $this->db()->exec($sql);
        return true;
    }

    /**
     * 建索引（支持列排序方向；索引名同名则跳过）
     *
     * 用于与真实查询 ORDER BY 对齐的复合索引：SQLite 支持真正的降序索引，
     * MySQL 5.7 会忽略 DESC（8.0 才生效），故 MySQL 分支去掉方向，仅保证语法兼容；
     * 单列 id / 多列等值前缀的可用性不受影响。
     *
     * @param string       $table
     * @param array|string $defs   列定义，如 ['status', 'is_top DESC', 'id DESC']
     * @param bool         $unique
     * @param string|null  $name
     * @return bool 是否新建
     */
    public function createIndexOrdered($table, $defs, $unique = false, $name = null)
    {
        $this->assertTableName($table);
        $defs = is_array($defs) ? $defs : [$defs];
        if (!$defs) {
            throw new \InvalidArgumentException('索引列不能为空');
        }
        $cols = [];
        foreach ($defs as $def) {
            $def = trim((string)$def);
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\s+(ASC|DESC))?$/i', $def, $m)) {
                throw new \InvalidArgumentException('索引列定义不合法：' . $def);
            }
            $this->assertColumnName($m[1]);
            $cols[] = [$m[1], isset($m[2]) ? strtoupper($m[2]) : ''];
        }
        $full = $this->table($table);
        $indexName = $name ?: ('idx_' . $table . '_' . implode('_', array_map(function ($c) {
            return $c[0];
        }, $cols)));
        // v1.11.0：同 createIndex，索引名统一带表前缀，避免按名判存失效后重复创建
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        if ($prefix !== '' && strpos($indexName, $prefix) !== 0) {
            $indexName = $prefix . $indexName;
        }
        $this->assertIndexName($indexName);

        if ($this->indexExists($table, $indexName)) {
            return false;
        }
        $parts = [];
        foreach ($cols as $c) {
            $parts[] = $this->quoteIdent($c[0])
                . ($c[1] !== '' && $this->dbType !== 'mysql' ? ' ' . $c[1] : '');
        }
        $sql = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX '
            . $this->quoteIdent($indexName) . ' ON ' . $this->quoteIdent($full)
            . ' (' . implode(', ', $parts) . ')';
        $this->db()->exec($sql);
        return true;
    }

    /**
     * 索引是否存在
     * @param string $table 不含前缀的表名
     * @param string $indexName
     * @return bool
     */
    public function indexExists($table, $indexName)
    {
        $this->assertTableName($table);
        $full = $this->table($table);
        if ($this->dbType === 'mysql') {
            $row = $this->db()->fetch(
                'SELECT COUNT(*) AS c FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                [$full, $indexName]
            );
            return $row && (int)$row['c'] > 0;
        }
        $rows = $this->db()->fetchAll("PRAGMA index_list(" . $this->quoteIdent($full) . ")");
        foreach ($rows as $r) {
            if (isset($r['name']) && $r['name'] === $indexName) {
                return true;
            }
        }
        return false;
    }

    /**
     * 删除索引（索引不存在则跳过；绝不删除 SQLite 的隐式唯一索引）
     *
     * 用途：既有站点上由旧版本建立的唯一索引需要按新列集合重建时的唯一入口。
     * 幂等：不存在返回 false；存在则执行 DROP 并返回 true。
     *
     * @param string $table     不含前缀的表名
     * @param string $indexName 索引名（须为显式创建的普通名）
     * @return bool 是否实际删除
     */
    public function dropIndex($table, $indexName)
    {
        $this->assertTableName($table);
        $this->assertIndexName($indexName);
        if (!$this->indexExists($table, $indexName)) {
            return false;
        }
        $full = $this->table($table);
        if ($this->dbType === 'mysql') {
            // MySQL 需指定所属表
            $sql = 'DROP INDEX ' . $this->quoteIdent($indexName) . ' ON ' . $this->quoteIdent($full);
        } else {
            $sql = 'DROP INDEX ' . $this->quoteIdent($indexName);
        }
        $this->db()->exec($sql);
        return true;
    }

    /**
     * 取索引的列顺序
     *
     * 用途：无法依赖索引名判断“索引是否已按目标列集合建立”，故按列集合比对。
     *
     * @param string $table     不含前缀的表名
     * @param string $indexName 索引名
     * @return array 列名数组（按索引内顺序）；索引不存在时为空数组
     */
    public function indexColumns($table, $indexName)
    {
        $this->assertTableName($table);
        $this->assertIndexName($indexName);
        $full = $this->table($table);
        if ($this->dbType === 'mysql') {
            $rows = $this->db()->fetchAll(
                'SELECT column_name AS n FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
                . ' ORDER BY seq_in_index',
                [$full, $indexName]
            );
        } else {
            $rows = $this->db()->fetchAll(
                'PRAGMA index_info(' . $this->quoteIdent($indexName) . ')'
            );
        }
        $cols = [];
        foreach ($rows as $r) {
            // MySQL: column_name AS n；SQLite PRAGMA index_info: name
            if (isset($r['n'])) {
                $cols[] = $r['n'];
            } elseif (isset($r['name'])) {
                $cols[] = $r['name'];
            }
        }
        return $cols;
    }

    /**
     * 列出表上全部唯一索引及其列集合
     *
     * 跳过 SQLite 的隐式索引（sqlite_autoindex_*：由表内联 UNIQUE / PRIMARY KEY 产生，
     * 无法 DROP，且其列集合与显式索引可能重合），只返回可管理的显式唯一索引。
     *
     * @param string $table 不含前缀的表名
     * @return array [索引名 => [列, ...]]
     */
    public function uniqueIndexes($table)
    {
        $this->assertTableName($table);
        $full = $this->table($table);
        $result = [];
        if ($this->dbType === 'mysql') {
            $rows = $this->db()->fetchAll(
                'SELECT index_name AS n, column_name AS c FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ? AND non_unique = 0'
                . ' ORDER BY index_name, seq_in_index',
                [$full]
            );
            foreach ($rows as $r) {
                if (isset($r['n'], $r['c'])) {
                    $result[$r['n']][] = $r['c'];
                }
            }
            return $result;
        }

        $rows = $this->db()->fetchAll('PRAGMA index_list(' . $this->quoteIdent($full) . ')');
        foreach ($rows as $r) {
            if (empty($r['name']) || empty($r['unique'])) {
                continue;
            }
            $name = (string)$r['name'];
            if (strpos($name, 'sqlite_autoindex_') === 0) {
                continue;
            }
            $result[$name] = $this->indexColumns($table, $name);
        }
        return $result;
    }

    // ================================================================
    // 三、SQL 生成（纯函数，可离线产出 install.sql / install.mysql.sql）
    // ================================================================

    /**
     * 生成建表 SQL
     * @param string      $table   不含前缀的表名
     * @param array       $columns 列定义
     * @param array       $options
     * @param string|null $dbType  sqlite | mysql；为空时取当前驱动
     * @param string|null $prefix  表前缀；为空时取 DB_PREFIX
     * @return string
     */
    public function createTableSql($table, array $columns, array $options = [], $dbType = null, $prefix = null)
    {
        $this->assertTableName($table);
        $dbType = $dbType ? strtolower($dbType) : $this->dbType;
        if (!in_array($dbType, ['sqlite', 'mysql'], true)) {
            throw new \InvalidArgumentException('不支持的数据库类型: ' . $dbType);
        }
        if ($prefix === null) {
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        }

        $columns = $this->expandOptions($columns, $options);

        $primaryKey = null;
        if (!empty($options['primary_key'])) {
            $primaryKey = $options['primary_key'];
            $this->assertColumnName($primaryKey);
        }

        $defs = [];
        foreach ($columns as $name => $def) {
            $isPrimary = ($name === $primaryKey);
            $defs[] = $this->columnSql($name, $def, $dbType, $isPrimary, count($defs) === 0);
        }

        // 表级键（$options['keys'] = [['columns'=>[], 'unique'=>bool, 'name'=>string], ...]）
        // 仅 MySQL 内联：MySQL 不支持 CREATE INDEX IF NOT EXISTS，离线脚本只能靠
        // CREATE TABLE IF NOT EXISTS + 内联 KEY 实现幂等；
        // SQLite 不内联，由调用方以 CREATE [UNIQUE] INDEX IF NOT EXISTS 显式产出，
        // 以保证索引名可控（内联 UNIQUE 会生成 sqlite_autoindex_* 自动名，与显式索引名不一致）。
        if ($dbType === 'mysql' && !empty($options['keys']) && is_array($options['keys'])) {
            foreach ($options['keys'] as $key) {
                $defs[] = $this->keySql($key, $dbType);
            }
        }

        // 无显式主键且未声明 primary 时，不自动添加（由调用方显式声明，避免意外）
        $suffix = '';
        if ($dbType === 'mysql') {
            $engine = isset($options['engine']) ? $options['engine'] : 'InnoDB';
            $charset = isset($options['charset']) ? $options['charset'] : 'utf8mb4';
            $this->assertWord($engine, 'engine');
            $this->assertWord($charset, 'charset');
            $suffix = " ENGINE={$engine} DEFAULT CHARSET={$charset}";
        }

        $ifNotExists = !empty($options['if_not_exists']) ? 'IF NOT EXISTS ' : '';
        return 'CREATE TABLE ' . $ifNotExists . $this->quoteIdent($prefix . $table, $dbType)
            . " (\n    " . implode(",\n    ", $defs) . "\n)" . $suffix;
    }

    /**
     * 生成表级键片段（仅 MySQL 使用；SQLite 走独立 CREATE INDEX 语句）
     *
     * @param array  $key    ['columns'=>string|string[], 'unique'=>bool, 'name'=>string]
     * @param string $dbType
     * @return string
     */
    private function keySql(array $key, $dbType)
    {
        $cols = isset($key['columns']) ? $key['columns'] : [];
        $cols = is_array($cols) ? $cols : [$cols];
        if (empty($cols)) {
            throw new \InvalidArgumentException('表级键缺少列定义');
        }
        foreach ($cols as $c) {
            $this->assertColumnName($c);
        }
        $name = isset($key['name']) ? trim((string)$key['name']) : '';
        if ($name !== '') {
            $this->assertIndexName($name);
        }
        $frag = !empty($key['unique']) ? 'UNIQUE KEY' : 'KEY';
        if ($name !== '') {
            $frag .= ' ' . $this->quoteIdent($name, $dbType);
        }
        $frag .= ' (' . implode(', ', array_map(function ($c) use ($dbType) {
            return $this->quoteIdent($c, $dbType);
        }, $cols)) . ')';
        return $frag;
    }

    /**
     * 生成加列 SQL
     * @param string      $table
     * @param string      $column
     * @param array       $def
     * @param string|null $dbType
     * @param string|null $prefix
     * @return string
     */
    public function addColumnSql($table, $column, array $def, $dbType = null, $prefix = null)
    {
        $this->assertTableName($table);
        $this->assertColumnName($column);
        $dbType = $dbType ? strtolower($dbType) : $this->dbType;
        if ($prefix === null) {
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        }
        return 'ALTER TABLE ' . $this->quoteIdent($prefix . $table, $dbType)
            . ' ADD COLUMN ' . $this->columnSql($column, $def, $dbType, false, false);
    }

    /**
     * 一次性导出同一表定义的双库建表 SQL
     * @param string $table
     * @param array  $columns
     * @param array  $options
     * @return array ['sqlite'=>string, 'mysql'=>string]
     */
    public function exportPair($table, array $columns, array $options = [], $prefix = null)
    {
        return [
            'sqlite' => $this->createTableSql($table, $columns, $options, 'sqlite', $prefix),
            'mysql'  => $this->createTableSql($table, $columns, $options, 'mysql', $prefix),
        ];
    }

    /**
     * 以同一份表定义产出可移植的安装脚本文件：
     *   install.sql       （SQLite）
     *   install.mysql.sql （MySQL）
     *
     * 约定：
     *   - 表名一律使用 {PREFIX} 占位符，安装时由 PluginManager::runSqlFile()
     *     替换为目标站点的实际前缀，因此同一份文件可跨站点复用；
     *   - 统一附加 IF NOT EXISTS，重复安装安全（幂等）；
     *   - 支持一次写入多张表。
     *
     * @param string $dir    目标目录（不存在时自动创建）
     * @param array  $tables 单表定义 ['table'=>..,'columns'=>..,'options'=>..]
     *                       或多表列表 [[...],[...]]
     * @return array ['sqlite'=>文件路径, 'mysql'=>文件路径]
     */
    public function writeInstallFiles($dir, array $tables)
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建目录: ' . $dir);
        }

        $list = isset($tables['table']) ? [$tables] : $tables;
        if (empty($list)) {
            throw new \InvalidArgumentException('表定义列表为空');
        }

        $headerS = "-- QBCMS 安装脚本（SQLite 版本）\n"
            . "-- 由 DDL 工具类生成；安装时 {PREFIX} 会替换为实际表前缀\n\n";
        $headerM = "-- QBCMS 安装脚本（MySQL 版本）\n"
            . "-- 由 DDL 工具类生成；安装时 {PREFIX} 会替换为实际表前缀\n\n";
        $sqlite = $headerS;
        $mysql  = $headerM;

        foreach ($list as $t) {
            if (!isset($t['table'], $t['columns'])) {
                throw new \InvalidArgumentException('表定义缺少 table 或 columns');
            }
            $opts = isset($t['options']) ? $t['options'] : [];
            $opts['if_not_exists'] = true;
            $sqlite .= $this->createTableSql($t['table'], $t['columns'], $opts, 'sqlite', self::PREFIX_PLACEHOLDER) . ";\n\n";
            $mysql  .= $this->createTableSql($t['table'], $t['columns'], $opts, 'mysql', self::PREFIX_PLACEHOLDER) . ";\n\n";
        }

        $p1 = $dir . '/install.sql';
        $p2 = $dir . '/install.mysql.sql';
        if (file_put_contents($p1, $sqlite) === false || file_put_contents($p2, $mysql) === false) {
            throw new \RuntimeException('写入安装脚本失败: ' . $dir);
        }
        return ['sqlite' => $p1, 'mysql' => $p2];
    }

    // ================================================================
    // 四、列定义构建
    // ================================================================

    /**
     * 展开 options：自动追加时间戳列
     */
    private function expandOptions(array $columns, array $options)
    {
        if (!empty($options['timestamps'])) {
            if (!isset($columns['created_at'])) {
                $columns['created_at'] = ['type' => 'datetime', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'];
            }
            if (!isset($columns['updated_at'])) {
                $columns['updated_at'] = ['type' => 'datetime', 'nullable' => true, 'default' => null];
            }
        }
        return $columns;
    }

    /**
     * 生成单个列定义片段
     *
     * @param string $name      列名
     * @param array  $def       列定义
     * @param string $dbType
     * @param bool   $isPrimary 是否主键
     * @param bool   $isFirst   是否首列（主键自增需在此处理）
     * @return string
     */
    private function columnSql($name, array $def, $dbType, $isPrimary = false, $isFirst = false)
    {
        $this->assertColumnName($name);

        // 逃生口：直接给出列类型片段（列名仍受白名单校验）
        if (isset($def['sql'])) {
            $fragment = trim((string)$def['sql']);
            if ($fragment === '' || !$this->isSafeTypeFragment($fragment)) {
                throw new \InvalidArgumentException("列 {$name} 的 sql 片段不合法");
            }
            return $this->quoteIdent($name, $dbType) . ' ' . $fragment;
        }

        $type = isset($def['type']) ? $def['type'] : null;
        if (!Manifest::isFieldType($type)) {
            throw new \InvalidArgumentException(
                "列 {$name} 类型不合法（允许：" . implode(', ', Manifest::fieldTypeNames()) . '）'
            );
        }
        $meta = Manifest::FIELD_TYPES[$type];

        // 列类型 + 长度
        $colType = Manifest::columnType($type, $dbType);
        if ($colType === null) {
            throw new \InvalidArgumentException("字段类型 {$type} 缺少 {$dbType} 映射");
        }
        if (!empty($def['length']) && $meta['has_length']) {
            $len = (int)$def['length'];
            if ($len < 1 || $len > 65535) {
                throw new \InvalidArgumentException("列 {$name} 长度越界");
            }
            $colType = 'VARCHAR(' . $len . ')';
        }

        $autoIncrement = !empty($def['auto_increment']);

        // 主键：SQLite 用 INTEGER PRIMARY KEY AUTOINCREMENT（须为整型），MySQL 用 INT ... AUTO_INCREMENT PRIMARY KEY
        if ($isPrimary) {
            if ($dbType === 'sqlite') {
                if (in_array($type, ['int', 'bigint'], true)) {
                    return $this->quoteIdent($name, $dbType) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
                }
                return $this->quoteIdent($name, $dbType) . ' ' . $colType . ' PRIMARY KEY';
            }
            // mysql
            $frag = $this->quoteIdent($name, $dbType) . ' ' . $colType;
            if (in_array($type, ['int', 'bigint'], true)) {
                $frag .= ' AUTO_INCREMENT';
            }
            return $frag . ' NOT NULL PRIMARY KEY';
        }

        $nullable = array_key_exists('nullable', $def) ? (bool)$def['nullable'] : true;
        $frag = $this->quoteIdent($name, $dbType) . ' ' . $colType;

        if ($autoIncrement) {
            if ($dbType === 'sqlite') {
                // SQLite 只允许一个自增列且必须是 INTEGER PRIMARY KEY，这里仅允许在非主键位置报错
                throw new \InvalidArgumentException("列 {$name}：SQLite 自增列须声明为主键");
            }
            $frag .= ' AUTO_INCREMENT';
        }

        if (!$nullable) {
            $frag .= ' NOT NULL';
        }

        if (array_key_exists('default', $def) && $def['default'] !== null) {
            $frag .= ' DEFAULT ' . $this->defaultLiteral($def['default'], $type, $dbType);
        }

        return $frag;
    }

    /**
     * 默认值字面量
     */
    private function defaultLiteral($value, $type, $dbType)
    {
        if (is_string($value) && strtoupper($value) === 'CURRENT_TIMESTAMP') {
            return 'CURRENT_TIMESTAMP';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        // 字符串：单引号包裹，转义单引号
        return "'" . str_replace("'", "''", (string)$value) . "'";
    }

    /**
     * 校验列类型片段是否安全
     * 仅允许：类型名 [+ (长度[,精度])] [+ NOT NULL / NULL] [+ DEFAULT 字面量]
     */
    private function isSafeTypeFragment($fragment)
    {
        $pattern = '/^[A-Za-z][A-Za-z0-9_]*'
            . '(\s*\(\s*[0-9]+\s*(,\s*[0-9]+\s*)?\))?'
            . '(\s+(NOT\s+NULL|NULL))?'
            . '(\s+DEFAULT\s+(\'[^\']*\'|[A-Za-z0-9_.()+-]+))?$/i';
        return preg_match($pattern, $fragment) === 1;
    }

    // ================================================================
    // 五、标识符校验与引用
    // ================================================================

    /**
     * 校验表名（仅标识符模式；系统保留名由调用方先经 Manifest 清单校验拦截）
     */
    private function assertTableName($name)
    {
        if (!is_string($name) || preg_match(Manifest::IDENTIFIER_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException('非法表名: ' . (is_scalar($name) ? $name : gettype($name)));
        }
    }

    /**
     * 校验列名（标识符；列名允许使用系统保留词）
     */
    private function assertColumnName($name)
    {
        if (!is_string($name) || preg_match(Manifest::IDENTIFIER_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException('非法列名: ' . (is_scalar($name) ? $name : gettype($name)));
        }
    }

    /**
     * 校验索引名
     */
    private function assertIndexName($name)
    {
        if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException('非法索引名: ' . (is_scalar($name) ? $name : gettype($name)));
        }
    }

    /**
     * 校验引擎 / 字符集等纯字词参数
     */
    private function assertWord($value, $kind)
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_]+$/', $value) !== 1) {
            throw new \InvalidArgumentException("非法 {$kind}: " . (is_scalar($value) ? $value : gettype($value)));
        }
    }

    /**
     * 反引号 / 双引号安全引用标识符（按驱动）
     * @param string      $ident 允许带点的组合标识符（表.列）
     * @param string|null $dbType 目标方言；为空时取当前驱动
     * @return string
     */
    public function quoteIdent($ident, $dbType = null)
    {
        $dbType = $dbType ? strtolower($dbType) : $this->dbType;
        $q = $dbType === 'mysql' ? '`' : '"';
        $parts = explode('.', (string)$ident);
        foreach ($parts as $p) {
            // 允许 {PREFIX} 占位符（仅允许出现在标识符起始处且至多一次）
            $core = (strpos($p, self::PREFIX_PLACEHOLDER) === 0)
                ? substr($p, strlen(self::PREFIX_PLACEHOLDER))
                : $p;
            if (strpos($core, self::PREFIX_PLACEHOLDER) !== false) {
                throw new \InvalidArgumentException('非法标识符: ' . $ident);
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $core) !== 1) {
                throw new \InvalidArgumentException('非法标识符: ' . $ident);
            }
        }
        return $q . implode($q . '.' . $q, $parts) . $q;
    }
}