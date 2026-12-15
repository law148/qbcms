<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\RecycleModel;

/**
 * 回收站控制器
 * 列表查看、恢复、彻底删除、清空
 */
class RecycleController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 回收站列表（分页 + 类型筛选）
     */
    public function index() {
        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('recycle'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('recycle');
        }

        $typeFilter = input('type', '', 'get');
        if (!in_array($typeFilter, ['', 'article', 'comment', 'guestbook'])) {
            $typeFilter = '';
        }

        $recycleModel = new RecycleModel();
        $result = $recycleModel->getList($page, $pageSize, $typeFilter);

        // 为每条记录附加类型标签
        foreach ($result['list'] as &$row) {
            $row['type_label'] = RecycleModel::getTypeLabel($row['type']);
            $row['delete_time_str'] = !empty($row['delete_time']) ? date('Y-m-d H:i', $row['delete_time']) : '-';
        }
        unset($row);

        $this->adminDisplay('recycle_index', [
            'list'        => $result['list'],
            'total'       => $result['total'],
            'totalPages'  => $result['totalPages'],
            'page'        => $result['page'],
            'pageSize'    => $result['pageSize'],
            'typeFilter'  => $typeFilter,
            'types'       => RecycleModel::$typeLabels,
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 恢复记录到原表
     */
public function restore() {
        // M1 修复：恢复操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Recycle'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Recycle'));
        }

        $recycleModel = new RecycleModel();
        $result = $recycleModel->restore($id);

        if ($result['success']) {
            Log::record('recycle', 'restore', $id, $result['type'] ?? '');
            redirect(admin_url('Recycle') . '&restored=1');
        } else {
            redirect(admin_url('Recycle') . '&error=' . urlencode($result['message']));
        }
    }

    /**
     * 彻底删除（从回收站清除）
     */
    public function destroy() {
        // M1 修复：彻底删除操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Recycle'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Recycle'));
        }

        $recycleModel = new RecycleModel();
        $recycleModel->destroy($id);
        Log::record('recycle', 'delete', $id, '彻底删除');
        redirect(admin_url('Recycle') . '&destroyed=1');
    }

    /**
     * 清空回收站
     */
    public function clearAll() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Recycle'));
        }
        $recycleModel = new RecycleModel();
        $recycleModel->clearAll();
        Log::record('recycle', 'clear', 0, '清空回收站');
        redirect(admin_url('Recycle') . '&cleared=1');
    }
}
