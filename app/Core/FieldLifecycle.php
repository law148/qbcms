<?php
/**
 * FieldLifecycle - 字段生命周期：幽灵列体检、备份与清理
 *
 * 背景：模型字段删除只把 model_fields.status 置 0，物理列永久保留。
 * 招聘表 52 列里只有 15 个活跃字段，29 个幽灵列既拖慢写入，也让「建完可用」失真。
 *
 * 处理纪律：
 *   1. 只处理「物理表有、模型可写列没有」的列，系统列与活跃字段永不进入清理范围；
 *   2. 清理前必须备份数据库（SQLite 直接复制文件），备份失败即中止；
 *   3. SQLite 走 ALTER TABLE DROP COLUMN（3.35+ 原生支持，保留其余列与索引）；
 *      MySQL 要求维护窗口，本类只给建议、不自动执行；
 *   4. 任何一步失败回滚，并在操作日志留痕。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class FieldLifecycle
{
    /** @var \qbcms\Core\Database */
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    /**
     * 单模型体检：返回活跃字段、幽灵列与建议
     *
     * @param string $name 模型标识
     * @return array ['ok'=>bool,'reason'=>string,'model'=>string,'table'=>string,'active'=>array,'ghost'=>array,'rows'=>int]
     */
    public function report($name)
    {
        $name = strtolower(trim((string)$name));
        $def = ModelRegistry::instance()->get($name);
        if (!is_array($def)) {
            return ['ok' => false, 'reason' => '模型不存在', 'model' => $name, 'table' => '', 'active' => [], 'ghost' => [], 'rows' => 0];
        }
        if (!empty($def['is_system'])) {
            return ['ok' => false, 'reason' => '系统内置模型的列由内核维护，不做体检', 'model' => $name, 'table' => (string)$def['table'], 'active' => [], 'ghost' => [], 'rows' => 0];
        }
        $table = (string)$def['table'];
        if (!$this->hasTable($table)) {
            return ['ok' => false, 'reason' => '数据表不存在', 'model' => $name, 'table' => $table, 'active' => [], 'ghost' => [], 'rows' => 0];
        }

        $dm = DynamicModel::of($name);
        $active = $dm ? $dm->fields() : [];
        $allowed = $dm ? $dm->allowedColumns() : array_keys($active);
        $physical = $this->columns($table);
        $ghost = [];
        foreach ($physical as $col => $meta) {
            if (in_array($col, $allowed, true)) {
                continue;
            }
            $ghost[$col] = $meta;
        }
        $rows = 0;
        try {
            $rows = (int)$this->db->fetchColumn('SELECT COUNT(*) FROM ' . $this->db->table($table));
        } catch (\Throwable $e) {
        }
        return [
            'ok'     => true,
            'reason' => '',
            'model'  => $name,
            'table'  => $table,
            'active' => array_keys($active),
            'ghost'  => $ghost,
            'rows'   => $rows,
        ];
    }

    /**
     * 全部自定义模型的体检结果
     * @return array
     */
    public function reportAll()
    {
        $out = [];
        foreach (ModelRegistry::instance()->all(true) as $name => $def) {
            if (!empty($def['is_system'])) {
                continue;
            }
            $out[$name] = $this->report($name);
        }
        return $out;
    }

    /**
     * 清理幽灵列（默认只做 SQLite；MySQL 返回维护提示）
     *
     * @param string $name    模型标识
     * @param array  $columns 要删除的列名（必须是体检结果中的幽灵列）
     * @param string $actor   操作人（写日志）
     * @return array ['ok'=>bool,'reason'=>string,'dropped'=>array,'backup'=>string]
     */
    public function cleanup($name, array $columns, $actor = '')
    {
        $report = $this->report($name);
        if (empty($report['ok'])) {
            return ['ok' => false, 'reason' => (string)$report['reason'], 'dropped' => [], 'backup' => ''];
        }
        $ghost = array_keys($report['ghost']);
        $columns = array_values(array_unique(array_filter(array_map(function ($c) {
            return trim((string)$c);
        }, $columns), function ($c) {
            return $c !== '';
        })));
        if (empty($columns)) {
            return ['ok' => false, 'reason' => '未指定要清理的列', 'dropped' => [], 'backup' => ''];
        }
        foreach ($columns as $col) {
            if (!in_array($col, $ghost, true)) {
                return ['ok' => false, 'reason' => '列 ' . $col . ' 不在幽灵列清单内，已拒绝清理', 'dropped' => [], 'backup' => ''];
            }
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $col)) {
                return ['ok' => false, 'reason' => '列名不合法：' . $col, 'dropped' => [], 'backup' => ''];
            }
        }
        if (defined('DB_TYPE') && strtolower((string)DB_TYPE) !== 'sqlite') {
            return [
                'ok'     => false,
                'reason' => 'MySQL 请在维护窗口执行：ALTER TABLE ' . $this->db->table($report['table'])
                    . ' DROP COLUMN ' . implode(', DROP COLUMN ', $columns) . '；本工具不自动执行',
                'dropped' => [],
                'backup'  => '',
            ];
        }

        $backup = $this->backupDatabase();
        if ($backup === '') {
            return ['ok' => false, 'reason' => '数据库备份失败，已中止清理', 'dropped' => [], 'backup' => ''];
        }

        $dropped = [];
        $table = $this->db->table($report['table']);
        try {
            $pdo = $this->db->getPdo();
            $pdo->beginTransaction();
            foreach ($columns as $col) {
                $pdo->exec('ALTER TABLE ' . $table . ' DROP COLUMN "' . str_replace('"', '', $col) . '"');
                $dropped[] = $col;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            try {
                if (isset($pdo) && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (\Throwable $e2) {
            }
            return ['ok' => false, 'reason' => '清理失败：' . $e->getMessage(), 'dropped' => $dropped, 'backup' => $backup];
        }

        try {
            ModelRegistry::instance()->reload();
        } catch (\Throwable $e) {
        }
        try {
            Log::record('content_model', 'field_cleanup', 0,
                '模型 ' . $name . ' 清理幽灵列：' . implode(',', $dropped) . '；备份：' . $backup . '；操作人：' . $actor);
        } catch (\Throwable $e) {
        }
        try {
            StaticHtml::trigger('model', ['name' => $name], 'edit');
        } catch (\Throwable $e) {
        }
        return ['ok' => true, 'reason' => '', 'dropped' => $dropped, 'backup' => $backup];
    }

    /**
     * 备份数据库文件（仅 SQLite）
     * @return string 备份文件绝对路径；失败返回空串
     */
    private function backupDatabase()
    {
        if (!defined('DB_SQLITE_PATH') || (string)DB_SQLITE_PATH === '' || !is_file(DB_SQLITE_PATH)) {
            return '';
        }
        $dir = ROOT_PATH . '/data/backup/field_cleanup_' . date('Ymd_His');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return '';
        }
        $target = $dir . '/' . basename((string)DB_SQLITE_PATH);
        if (!@copy((string)DB_SQLITE_PATH, $target)) {
            return '';
        }
        return $target;
    }

    /** 物理列（name => type/notnull/default/pk） */
    private function columns($table)
    {
        $out = [];
        try {
            $rows = $this->db->fetchAll('PRAGMA table_info(' . $this->db->table($table) . ')');
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ($rows as $r) {
            $name = isset($r['name']) ? (string)$r['name'] : '';
            if ($name === '') {
                continue;
            }
            $out[$name] = [
                'type'    => isset($r['type']) ? (string)$r['type'] : '',
                'notnull' => isset($r['notnull']) ? (int)$r['notnull'] : 0,
                'default' => isset($r['dflt_value']) ? $r['dflt_value'] : null,
                'pk'      => isset($r['pk']) ? (int)$r['pk'] : 0,
            ];
        }
        return $out;
    }

    /** 表是否存在 */
    private function hasTable($table)
    {
        try {
            $n = $this->db->fetchColumn(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$this->db->table($table)]
            );
            return (int)$n > 0;
        } catch (\Throwable $e) {
            try {
                $this->db->fetchColumn('SELECT COUNT(*) FROM ' . $this->db->table($table));
                return true;
            } catch (\Throwable $e2) {
                return false;
            }
        }
    }
}