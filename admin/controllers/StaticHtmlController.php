<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\StaticHtml;
use qbcms\Core\Log;

/**
 * 静态 HTML 管理控制器
 * 提供「一键生成」「全部清理」等工具入口
 */
class StaticHtmlController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 静态 HTML 工具首页
     */
    public function index() {
        $msg  = input('msg', '', 'get');
        $type = input('type', 'info', 'get');

        $this->adminDisplay('static_html', [
            'msg'    => $msg,
            'type'   => $type,
            'admin'  => $this->getAdmin(),
        ]);
    }

    /**
     * 一键生成全部静态页面（AJAX / POST）
     */
    public function generate() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $sh = new StaticHtml();
        $result = $sh->rebuildAll();

        if (!empty($result['errors'])) {
            Log::record('static_html', 'generate', 0, '生成失败: ' . implode(', ', $result['errors']));
        } else {
            Log::record('static_html', 'generate', 0, '静态页生成成功');
        }

        $msg = "生成完成：成功 {$result['ok']} 个，失败 {$result['fail']} 个";
        if (!empty($result['errors'])) {
            $msg .= ' | ' . implode('; ', $result['errors']);
        }
        redirect(admin_url('StaticHtml', 'index', ['msg' => $msg, 'type' => $result['fail'] > 0 ? 'warning' : 'success']));
    }

    /**
     * 清理全部静态文件（AJAX / POST）
     */
    public function clear() {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $sh = new StaticHtml();
        $sh->clearAll();

        Log::record('static_html', 'clear', 0, '静态页已清理');

        redirect(admin_url('StaticHtml', 'index', ['msg' => '静态文件已全部清理', 'type' => 'success']));
    }
}
