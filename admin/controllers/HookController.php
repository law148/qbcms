<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Hook;

/**
 * Hook 事件中心调试控制器
 *
 * 功能：
 * - index:  调试总览（事件清单、已注册监听器、调试开关、触发日志）  [hook]
 * - clear:  清空触发日志                                            [hook]
 */
class HookController extends Controller
{
    /** 内置业务事件清单（名称 => 说明），供插件开发者参考 */
    private static $eventDocs = [
        'article.before_create'      => '文章创建前（Filter，可修改提交数据后入库）',
        'article.after_create'       => '文章创建成功后（Action，参数：文章ID、提交数据）',
        'article.before_edit'        => '文章编辑前（Filter，可修改提交数据后入库）',
        'article.after_edit'         => '文章编辑成功后（Action，参数：文章ID、提交数据）',
        'article.before_delete'      => '文章删除前（Action，参数：文章ID、文章数据）',
        'article.after_delete'       => '文章删除后（Action，参数：文章ID、文章数据）',
        'comment.after_add'          => '前台评论提交成功后（Action，参数：评论ID、文章ID、评论数据）',
        'member.after_register'      => '会员注册成功后（Action，参数：会员ID、会员数据、注册结果）',
        'member.after_login'         => '会员登录成功后（Action，参数：会员ID、会员数据）',
        'member.after_profile_update'=> '会员资料修改成功后（Action，参数：会员ID、更新数据）',
        'guestbook.after_add'        => '留言提交成功后（Action，参数：留言ID、留言数据）',
    ];

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 调试总览
     */
    public function index() {
        if (!$this->hasPermission('hook')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $saved = false;

        // POST: 保存调试开关
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $enabled = input('hook_debug', '0', 'post');
            $settingsModel = $this->model('Settings');
            $settingsModel->set('hook_debug', in_array($enabled, ['1', 'on', 'true'], true) ? '1' : '0');
            Hook::getInstance()->refreshDebug();
            $saved = true;
        }

        $panel = self::panelData();

        $this->adminDisplay('hook_index', array_merge($panel, [
            'saved' => $saved,
            'admin' => $this->getAdmin(),
        ]));
    }

    /**
     * Hook 调试面板数据
     *
     * 供「更多工具 → Hook 调试」页面装配面板数据。
     *
     * @return array debugEnabled / listeners / listenerCount / logLines / logSize / logExists / events
     */
    public static function panelData() {
        $hook = Hook::getInstance();

        // 当前已注册监听器（事件 => 监听器明细）
        $listeners = [];
        foreach ($hook->getEvents() as $event) {
            $items = $hook->getListeners($event);
            foreach ($items as &$it) {
                $it['callback_desc'] = self::describeCallback($it['callback']);
            }
            unset($it);
            $listeners[$event] = $items;
        }

        // 触发日志
        $log = $hook->readLog(200);

        // 事件清单（合并内置文档 + 当前已注册的）
        $events = [];
        foreach (self::$eventDocs as $name => $desc) {
            $events[] = [
                'name'      => $name,
                'desc'      => $desc,
                'listeners' => count($hook->getListeners($name)),
            ];
        }

        return [
            'debugEnabled'  => $hook->isDebugEnabled(),
            'listeners'     => $listeners,
            'listenerCount' => $hook->count(),
            'logLines'      => $log['lines'],
            'logSize'       => $log['size'],
            'logExists'     => $log['exists'],
            'events'        => $events,
        ];
    }

    /**
     * 清空触发日志
     */
    public function clear() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Hook'));
        }
        if (!$this->hasPermission('hook')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        Hook::getInstance()->clearLog();
        redirect(admin_url('Hook') . '&cleared=1');
    }

    /**
     * 将回调描述为可读文本
     * @param callable $cb
     * @return string
     */
    private static function describeCallback($cb) {
        if (is_string($cb)) {
            return $cb;
        }
        if (is_array($cb) && count($cb) === 2) {
            $who = is_object($cb[0]) ? get_class($cb[0]) : (string)$cb[0];
            return $who . '::' . $cb[1] . '()';
        }
        if ($cb instanceof \Closure) {
            return 'Closure #' . spl_object_hash($cb);
        }
        return 'callable';
    }
}