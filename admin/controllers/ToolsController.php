<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 「更多工具」聚合页
 *
 * 定位：把日常运营不常点开的运维/开发类工具收在一页，左侧菜单只保留一个入口，
 *       避免侧栏被低频功能占满。功能本身都在——每项都能从这里进入，原页面、
 *       原权限判定完全不变；唯一例外是「统计分析」（官网版专有模块，入口见侧栏菜单）。
 *
 * 权限：本页自身不设权限点（任何已登录管理员可打开），页面内逐项按各自的权限键
 *       判定可用性；无权限的项会明确标注「无访问权限」而不是隐藏，便于排查授权。
 */
class ToolsController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 工具入口清单
     *
     * @return array 每项：name / controller / desc / perm / icon / official_only
     */
    public static function entries() {
        return [
            [
                'name'       => '日志管理',
                'controller' => 'Log',
                'desc'       => '后台操作日志与系统运行日志的查询、筛选与清理',
                'perm'       => 'log',
                'icon'       => '&#128203;',
            ],
            [
                'name'       => 'Hook 调试',
                'controller' => 'Hook',
                'desc'       => '业务事件清单、已注册监听器与触发日志',
                'perm'       => 'hook',
                'icon'       => '&#9889;',
            ],
            [
                'name'       => '数据库备份',
                'controller' => 'DatabaseBackup',
                'desc'       => '导出数据库备份、下载备份文件与清理历史备份',
                'perm'       => 'database_backup',
                'icon'       => '&#128190;',
            ],
            [
                'name'       => '上传管理',
                'controller' => 'Upload',
                'desc'       => '上传目录与已上传文件的浏览、检索与清理',
                'perm'       => 'upload_manage',
                'icon'       => '&#128194;',
            ],
            [
                'name'       => '接口应用',
                'controller' => 'ApiApp',
                'desc'       => '开放接口的应用、密钥与调用范围管理',
                'perm'       => 'api_app',
                'icon'       => '&#128273;',
            ],
            [
                'name'       => '系统更新',
                'controller' => 'Update',
                'desc'       => '版本检查、在线升级与升级包管理',
                'perm'       => 'update',
                'icon'       => '&#128260;',
            ],
            // 说明：「统计分析」属官网版专有模块（标准版 / 公共版不含 admin/controllers/StatsController.php
            // 与 admin/views/stats/），故**不列入本聚合页**——公共版若列出该入口，点开只会 404。
            // 官网版保留入口，改由侧栏菜单提供（见 admin/views/layout.php 中按模块存在性追加的菜单项）。
        ];
    }

    /**
     * 工具聚合页
     */
    public function index() {
        $entries = [];
        foreach (self::entries() as $item) {
            $allowed = $this->hasPermission($item['perm']);
            $item['allowed'] = $allowed;
            $item['url']     = $allowed ? admin_url($item['controller'], 'index') : '';
            $entries[]       = $item;
        }

        $this->adminDisplay('tools_index', [
            'entries' => $entries,
            'admin'   => $this->getAdmin(),
        ]);
    }
}