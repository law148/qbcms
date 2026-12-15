<?php
/**
 * BizMigration - 业务化转型的「运行期幂等自愈」迁移
 *
 * 定位：升级现场执行升级任务的是**升级前的旧代码**（PHP 类无法热重载），因此升级包里的
 * 新版 Updater 钩子在本轮不会生效。为保证既有站点升级（或整包覆盖）后立刻可用，这里把
 * 与版本相关的数据补齐放到「请求启动链」上，由新代码在升级后的第一个请求幂等自愈：
 *   1. 业务域三表（business / message / form_def）与索引 —— 由 BusinessSchema::ensure() 补齐；
 *   2. 默认业务表单定义 —— 由 FormService::seedDefaults() 播种；
 *   3. 会员业务权限键（apply / contribution）—— 只增不减，'*' 角色跳过；
 *   4. 旧「表单」插件登记清理（name = form）；
 *   5. 旧「表单」插件独占表（form / form_entry）清理 —— 与已移除的 db/ 增量 SQL 等价，
 *      改由新代码在升级后的第一个请求执行（独立标记 settings.form_retire_1_6_0）。
 *
 * 全部步骤 try/catch，任一失败只影响该步，不阻断站点；完成后写标记（settings.biz_migration_1_6_0），
 * 之后仅做一次成本极低的标记读取即直接返回（旧表清理另有独立标记，已迁移站点也会补跑一次）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\BusinessSchema;

class BizMigration
{
    /** 迁移完成标记的 settings 键 */
    const FLAG_KEY = 'biz_migration_1_6_0';

    /** 需要补齐的业务权限键（只增不减） */
    const PERM_KEYS = ['apply', 'contribution'];

    /** 需要补齐权限键的默认会员角色名 */
    const PERM_ROLE = '普通会员';

    /** 旧「表单」插件独占表清理标记的 settings 键（与主标记独立，便于已迁移站点补跑） */
    const RETIRE_FLAG_KEY = 'form_retire_1_6_0';

    /** 旧「表单」插件独占表（不含表前缀） */
    const RETIRE_TABLES = ['form', 'form_entry'];

    /**
     * 幂等执行迁移
     *
     * @param bool $force 为真时忽略完成标记强制执行（用于排障）
     * @return array ['ran'=>bool,'reason'=>string,'form_def'=>array,'perms'=>array,'plugin'=>bool,'retire'=>array]
     */
    public static function ensure($force = false)
    {
        $db = Database::getInstance();

        if (!$force) {
            try {
                $done = $db->fetchColumn(
                    'SELECT value FROM ' . $db->table('settings') . ' WHERE name = ? LIMIT 1',
                    [self::FLAG_KEY]
                );
                if ((string)$done === '1') {
                    // 已迁移站点仍需补跑一次旧表清理（该项晚于主标记引入，使用独立标记）
                    return [
                        'ran'    => false,
                        'reason' => 'already_done',
                        'retire' => self::retireLegacyFormTables($force),
                    ];
                }
            } catch (\Throwable $e) {
                // 读标记失败时按未迁移处理（后续步骤各自幂等）
            }
        }

        $result = ['ran' => true, 'reason' => '', 'schema' => '', 'form_def' => [], 'perms' => [], 'plugin' => false];
        $ok = true;

        // 0. 业务域三表与索引（本类自带，不依赖 ModelStore 是否被访问）
        try {
            $ensure = BusinessSchema::ensure(new \qbcms\Core\Db\DDL());
            $result['schema'] = implode(',', $ensure['created']);
        } catch (\Throwable $e) {
            $ok = false;
            $result['reason'] = trim($result['reason'] . ' schema:' . $e->getMessage());
        }

        // 1. 默认业务表单定义
        try {
            $result['form_def'] = (new FormService($db))->seedDefaults();
        } catch (\Throwable $e) {
            $ok = false;
            $result['reason'] = trim($result['reason'] . ' form_def:' . $e->getMessage());
        }

        // 2. 会员业务权限键补齐（只增不减；'*' 全权限角色跳过）
        try {
            $table = $db->table('member_roles');
            foreach ($db->fetchAll("SELECT * FROM {$table}") as $role) {
                if ((string)$role['name'] !== self::PERM_ROLE) {
                    continue;
                }
                if ((string)$role['permissions'] === '*') {
                    $result['perms'][] = 'skipped_has_all';
                    continue;
                }
                $perms = json_decode((string)$role['permissions'], true);
                if (!is_array($perms)) {
                    $perms = [];
                }
                $before = $perms;
                foreach (self::PERM_KEYS as $k) {
                    if (!in_array($k, $perms, true)) {
                        $perms[] = $k;
                    }
                }
                if ($before !== $perms) {
                    $db->update(
                        'member_roles',
                        ['permissions' => json_encode(array_values($perms), JSON_UNESCAPED_UNICODE)],
                        'id = ?',
                        [(int)$role['id']]
                    );
                    $result['perms'][] = 'updated:' . (int)$role['id'];
                } else {
                    $result['perms'][] = 'kept:' . (int)$role['id'];
                }
            }
        } catch (\Throwable $e) {
            $ok = false;
            $result['reason'] = trim($result['reason'] . ' perms:' . $e->getMessage());
        }

        // 3. 旧「表单」插件登记清理
        try {
            $db->delete('plugins', 'name = ?', ['form']);
            $result['plugin'] = true;
        } catch (\Throwable $e) {
            $result['reason'] = trim($result['reason'] . ' plugin:' . $e->getMessage());
        }

        // 4. 旧「表单」插件独占表清理（与 db/1.6.0 的 DROP 等价，改由新代码执行）
        try {
            $result['retire'] = self::retireLegacyFormTables($force);
        } catch (\Throwable $e) {
            $result['retire'] = ['ran' => false, 'reason' => 'retire:' . $e->getMessage(), 'tables' => []];
        }

        // 5. 写完成标记：仅在关键步骤（建表 / 表单定义 / 权限键）全部成功时写入，
        //    否则下次请求继续重试（各步皆幂等），避免「失败一次就永久跳过自愈」。
        $result['flagged'] = false;
        if (!$ok) {
            return $result;
        }
        try {
            $settings = $db->table('settings');
            $row = $db->fetch("SELECT id FROM {$settings} WHERE name = ? LIMIT 1", [self::FLAG_KEY]);
            if ($row) {
                $db->update('settings', ['value' => '1'], 'id = ?', [(int)$row['id']]);
            } else {
                $db->insert('settings', ['name' => self::FLAG_KEY, 'value' => '1', 'description' => '业务化转型运行期自愈完成标记']);
            }
            $result['flagged'] = true;
        } catch (\Throwable $e) {
            // 标记写失败：下次请求会再跑一遍（各步皆幂等）
        }

        return $result;
    }

    /**
     * 旧「表单」插件独占表退场清理（等价于原 db/1.6.0/1.6.0_retire_form_plugin.sql）
     *
     * 为什么放在运行期：升级现场执行升级任务的是升级前的旧代码，只有它认识 manifest.db 里的
     * 增量 SQL；把 DROP 挪到新代码的启动链后，升级包不再需要携带任何 SQL（manifest.db 恒空）。
     *
     * 幂等与安全：
     *   1. 独立标记 settings.form_retire_1_6_0，既有站点即使已置 biz_migration_1_6_0 也会补跑一次；
     *   2. 存在性探测用一次 SELECT，不依赖 sqlite_master / information_schema 的方言差异；
     *   3. 只删 form / form_entry 两张插件独占表，不动业务与内容表；
     *   4. 任一张表删除失败不写标记，下次请求重试；日志失败不影响主流程。
     *
     * @param bool $force 为真时忽略清理标记强制执行（排障用）
     * @return array ['ran'=>bool,'reason'=>string,'tables'=>array]
     */
    public static function retireLegacyFormTables($force = false)
    {
        $db = Database::getInstance();

        if (!$force) {
            try {
                $done = $db->fetchColumn(
                    'SELECT value FROM ' . $db->table('settings') . ' WHERE name = ? LIMIT 1',
                    [self::RETIRE_FLAG_KEY]
                );
                if ((string)$done === '1') {
                    return ['ran' => false, 'reason' => 'already_done', 'tables' => []];
                }
            } catch (\Throwable $e) {
                // 读取标记失败时继续尝试（探测与 DROP 均幂等）
            }
        }

        $report = ['ran' => true, 'reason' => '', 'tables' => []];
        $failed = false;

        foreach (self::RETIRE_TABLES as $name) {
            $table = $db->table($name);
            try {
                $db->fetchColumn('SELECT COUNT(*) FROM ' . $table);
            } catch (\Throwable $e) {
                // 表不存在：升级前就没启用过该插件，无需处理
                $report['tables'][$name] = 'absent';
                continue;
            }
            try {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
                $report['tables'][$name] = 'dropped';
            } catch (\Throwable $e) {
                $failed = true;
                $report['tables'][$name] = 'error';
                $report['reason'] = trim($report['reason'] . ' ' . $name . ':' . $e->getMessage());
            }
        }

        if ($failed) {
            // 未清干净不写标记：下次请求重试（探测与 DROP 均幂等）
            return $report;
        }

        try {
            $settings = $db->table('settings');
            $row = $db->fetch("SELECT id FROM {$settings} WHERE name = ? LIMIT 1", [self::RETIRE_FLAG_KEY]);
            $desc = '旧「表单」插件独占表清理完成（form / form_entry）';
            if ($row) {
                $db->update('settings', ['value' => '1', 'description' => $desc], 'id = ?', [(int)$row['id']]);
            } else {
                $db->insert('settings', ['name' => self::RETIRE_FLAG_KEY, 'value' => '1', 'description' => $desc]);
            }
        } catch (\Throwable $e) {
            // 标记写失败只影响“下次是否重跑”，不影响本次清理结果
        }

        // 日志正文带上实际动作（未开启“记录详细数据”时也能看出删了什么）
        $dropped = [];
        foreach ($report['tables'] as $t => $state) {
            if ($state === 'dropped') {
                $dropped[] = $t;
            }
        }

        try {
            Log::record(
                'update',
                'retire_form',
                0,
                'form,form_entry',
                $report['tables'],
                $dropped ? 'dropped:' . implode(',', $dropped) : 'absent'
            );
        } catch (\Throwable $e) {
            // 日志失败不影响清理结果
        }

        return $report;
    }

    /**
     * 业务域结构与数据是否已就绪（供排障/自检）
     */
    public static function status()
    {
        $db = Database::getInstance();
        $out = ['tables' => [], 'form_def' => 0, 'flag' => ''];
        foreach ([BusinessSchema::TABLE_BUSINESS, BusinessSchema::TABLE_MESSAGE, BusinessSchema::TABLE_FORM_DEF] as $t) {
            try {
                $db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table($t));
                $out['tables'][$t] = true;
            } catch (\Throwable $e) {
                $out['tables'][$t] = false;
            }
        }
        try {
            $out['form_def'] = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table(BusinessSchema::TABLE_FORM_DEF));
        } catch (\Throwable $e) {
        }
        try {
            $out['flag'] = (string)$db->fetchColumn('SELECT value FROM ' . $db->table('settings') . ' WHERE name = ? LIMIT 1', [self::FLAG_KEY]);
        } catch (\Throwable $e) {
        }
        return $out;
    }
}