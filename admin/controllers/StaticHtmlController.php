<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\StaticHtml;
use qbcms\Core\Sitemap;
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
            'msg'     => $msg,
            'type'    => $type,
            'admin'   => $this->getAdmin(),
            'sitemap' => Sitemap::info(),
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

    /**
     * 生成站点地图与 robots.txt（POST）
     *
     * 与「静态化开关」无关：站点地图是全站 URL 清单，
     * 静态化关闭时 /sitemap.xml 也应可用；内容变更后系统已会自动重写。
     */
    public function sitemap() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $res = Sitemap::write();

        if (!empty($res['ok'])) {
            $msg = "站点地图已生成：收录 {$res['urls']} 条地址，输出 /sitemap.xml";
            if (!empty($res['shards'])) {
                $msg .= "（已拆分为 {$res['shards']} 个分片文件）";
            }
            $msg .= ($res['robots'] === 'written')
                ? '，并已生成 /robots.txt'
                : '（robots.txt 已存在，未覆盖）';
            if (!empty($res['weak'])) {
                $msg .= ' | 提示：未配置「网站地址」，当前使用 ' . $res['base']
                      . '，建议到「设置 → 网站地址」填写正式域名后重新生成';
            }
            Log::record('static_html', 'sitemap', 0, '站点地图生成成功：' . $res['urls'] . ' 条');
        } else {
            $msg = '站点地图生成失败：'
                 . (!empty($res['errors']) ? implode('; ', $res['errors']) : '未知错误');
            Log::record('static_html', 'sitemap', 0, '站点地图生成失败');
        }

redirect(admin_url('StaticHtml', 'index', [
            'msg'  => $msg,
            'type' => !empty($res['ok']) ? 'success' : 'error',
        ]));
    }

    /**
     * 清理旧文章产物目录（POST）
     *
     * 1.9.0 起文章静态页改落栏目别名目录，升级后执行一次即可清掉 static/html/article/
     * 下不会再更新的旧副本；所属栏目无可承载别名的文章仍以该目录为产物，保留不删。
     */
    public function legacy() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $sh  = new StaticHtml();
        $res = $sh->clearLegacyArticleDir();

        Log::record('static_html', 'legacy_clean', 0, '清理旧文章目录：' . $res['removed'] . ' 个文件');

        $msg = '旧文章目录已清理：移除 ' . (int)$res['removed'] . ' 个文件';
        if ((int)$res['kept'] > 0) {
            $msg .= '；' . (int)$res['kept'] . ' 个文件被保留（所属栏目无可承载别名，仍以 article/{id}.html 为产物）';
        }

        redirect(admin_url('StaticHtml', 'index', ['msg' => $msg, 'type' => 'success']));
    }
}
