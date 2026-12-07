<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\BizRegistry;
use qbcms\Core\StageAttachments;

/**
 * 附件汇总
 *
 * 全站业务资料（会员申请材料 + 各环节上传的资料）集中查看、下载与归档：
 *   1. 列表按业务聚合展示，可按来源/可见性/业务类型/关键词筛选；
 *   2. 环节资料可逐项切换「会员可见 / 仅内部」，会员端只显示可见项；
 *   3. 支持导出 CSV 清单，便于归档留痕。
 *
 * 权限：复用业务权限键 business，不新增权限点（避免权限迁移）。
 */
class AttachmentController extends Controller
{
    /** 每页条数 */
    const PAGE_SIZE = 50;

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 附件列表
     */
    public function index() {
        if (!$this->hasPermission('attachment')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $all        = $this->collect();
        $stats      = $this->stats($all);
        $byBusiness = $this->groupByBusiness($all);

        // 只按业务展示：每笔业务一行/一卡，一份打包；资料明细随业务展开
        $pageSize   = 20;
        $totalBiz   = count($byBusiness);
        $totalPages = max(1, (int)ceil($totalBiz / $pageSize));
        $page       = (int)input('page', 1, 'get');
        if ($page < 1) { $page = 1; }
        if ($page > $totalPages) { $page = $totalPages; }
        $slice = array_slice($byBusiness, ($page - 1) * $pageSize, $pageSize);

        $this->adminDisplay('business_attachment_index', [
            'byBusiness' => $slice,
            'stats'      => $stats,
            'totalBiz'   => $totalBiz,
            'page'       => $page,
            'pageSize'   => $pageSize,
            'totalPages' => $totalPages,
            'changed'    => (int)input('changed', 0, 'get') === 1,
            'error'      => (string)input('error', '', 'get'),
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 切换环节资料的会员可见性
     */
    public function toggle() {
        if (!$this->hasPermission('attachment')) {
            redirect(admin_url('Dashboard'));
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('Attachment'));
        }

        $bid     = (int)input('business_id', 0, 'post');
        $key     = trim((string)input('stage_key', '', 'post'));
        $path    = trim((string)input('path', '', 'post'));
        $visible = ((int)input('visible', 0, 'post') === 1) ? StageAttachments::VISIBLE_MEMBER : StageAttachments::VISIBLE_INTERNAL;
        if ($bid <= 0 || $key === '' || $path === '') {
            redirect(admin_url('Attachment', 'index', ['error' => urlencode('参数不完整')]));
        }

        $stage = $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
            [$bid, $key]
        );
        if (!$stage) {
            redirect(admin_url('Attachment', 'index', ['error' => urlencode('环节不存在')]));
        }
        $encoded = StageAttachments::setVisible($stage['attachments'], $path, $visible);
        if ($encoded === null) {
            redirect(admin_url('Attachment', 'index', ['error' => urlencode('附件不存在')]));
        }
        $this->db->update('business_stage', [
            'attachments' => $encoded,
            'update_time' => time(),
        ], 'id = ?', [(int)$stage['id']]);

        try {
            \qbcms\Core\Log::record('business', 'edit', $bid, '附件可见性调整为' . ($visible === StageAttachments::VISIBLE_MEMBER ? '会员可见' : '仅内部') . '：' . basename($path));
        } catch (\Throwable $e) {
        }
        redirect(admin_url('Attachment', 'index', ['changed' => 1]));
    }

    /**
     * 导出 CSV 清单（按当前筛选）
     */
    public function export() {
        if (!$this->hasPermission('attachment')) {
            redirect(admin_url('Dashboard'));
        }
        $rows = $this->applyFilter($this->collect(), $this->readFilters());

        $filename = 'business_attachments_' . date('Ymd_His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['受理编号', '业务标题', '业务类型', '会员', '来源', '文件名', '路径', '可见性', '大小(字节)', '时间'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, [
                $this->csvSafe($r['receipt_no']),
                $this->csvSafe($r['title']),
                $this->csvSafe($r['biz_type_name'] !== '' ? $r['biz_type_name'] : $r['biz_type']),
                $this->csvSafe($r['member_display']),
                $this->csvSafe($r['source']),
                $this->csvSafe($r['name']),
                $this->csvSafe($r['path']),
                StageAttachments::visibleLabel((int)$r['visible']),
                (int)$r['size'],
                !empty($r['time']) ? date('Y-m-d H:i:s', (int)$r['time']) : '',
            ], ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /**
     * 读取筛选条件
     */
    private function readFilters() {
        return [
            'source'   => (string)input('source', '', 'get'),
            'visible'  => (string)input('visible', '', 'get'),
            'biz_type' => trim((string)input('biz_type', '', 'get')),
            'keyword'  => trim((string)input('keyword', '', 'get')),
        ];
    }

    /**
     * 汇总全部附件
     *
     * @return array
     */
    private function collect() {
        $businesses = [];
        try {
            $businesses = $this->model('Business')->findAll('*', '1=1', [], 'id DESC', 5000, 0);
        } catch (\Throwable $e) {
            $businesses = [];
        }
        if (empty($businesses)) {
            return [];
        }

        $stageMap = [];
        try {
            $stages = $this->db->fetchAll(
                'SELECT * FROM ' . $this->db->table('business_stage') . ' ORDER BY business_id ASC, seq ASC'
            );
            foreach ($stages as $st) {
                $stageMap[(int)$st['business_id']][] = $st;
            }
        } catch (\Throwable $e) {
            $stageMap = [];
        }

        $memberMap = [];
        try {
            foreach ($this->model('Member')->findAll('id, username', '1=1', [], 'id ASC', 5000, 0) as $m) {
                $memberMap[(int)$m['id']] = (string)$m['username'];
            }
        } catch (\Throwable $e) {
            $memberMap = [];
        }

        $bizNames = [];
        try {
            foreach (BizRegistry::all() as $key => $def) {
                $bizNames[$key] = isset($def['name']) && $def['name'] !== '' ? (string)$def['name'] : (string)$key;
            }
        } catch (\Throwable $e) {
            $bizNames = [];
        }

        $rows = [];
        foreach ($businesses as $b) {
            $bid    = (int)$b['id'];
            $bizKey = (string)$b['biz_type'];
            $mid    = (int)$b['member_id'];
            $base   = [
                'business_id'    => $bid,
                'receipt_no'     => \model\BusinessModel::receiptNo($b),
                'title'          => (string)$b['title'],
                'biz_type'       => $bizKey,
                'biz_type_name'  => isset($bizNames[$bizKey]) ? $bizNames[$bizKey] : $bizKey,
                'member_id'      => $mid,
                'member_display' => $mid > 0
                    ? (isset($memberMap[$mid]) ? $memberMap[$mid] : '会员#' . $mid . '（已删除）')
                    : '游客',
                'status'         => (int)$b['status'],
            ];

            // 会员申请材料：快照里指向本站上传目录的字段
            $items = \model\BusinessModel::decodePayload(isset($b['payload']) ? (string)$b['payload'] : '');
            foreach ($items as $it) {
                $val = isset($it['value']) ? trim((string)$it['value']) : '';
                if ($val === '' || strpos($val, '/uploads/') !== 0) {
                    continue;
                }
                $label = isset($it['label']) && $it['label'] !== ''
                    ? (string)$it['label']
                    : (isset($it['name']) && $it['name'] !== '' ? (string)$it['name'] : '申请材料');
                $rows[] = array_merge($base, [
                    'kind'      => 'payload',
                    'stage_key' => '',
                    'source'    => '申请材料：' . $label,
                    'name'      => basename($val),
                    'path'      => $val,
                    'visible'   => StageAttachments::VISIBLE_MEMBER, // 会员自己提交的材料，会员端本就可见
                    'time'      => (int)$b['create_time'],
                    'size'      => $this->fileSize($val),
                ]);
            }

            // 各环节上传的资料（含历史纯路径数据）
            $stages = isset($stageMap[$bid]) ? $stageMap[$bid] : [];
            foreach ($stages as $st) {
                foreach (StageAttachments::normalize($st['attachments']) as $att) {
                    $rows[] = array_merge($base, [
                        'kind'       => 'stage',
                        'stage_key'  => (string)$st['stage_key'],
                        'stage_seq'  => (int)$st['seq'],
                        'stage_name' => (string)$st['name'],
                        'source'     => '环节：' . (string)$st['name'],
                        'name'      => (string)$att['name'],
                        'path'      => (string)$att['path'],
                        'visible'   => (int)$att['visible'],
                        'time'      => (int)$att['time'] > 0 ? (int)$att['time'] : (int)$st['finish_time'],
                        'size'      => (int)$att['size'] > 0 ? (int)$att['size'] : $this->fileSize((string)$att['path']),
                    ]);
                }
            }
        }

        usort($rows, function ($a, $b) {
            if ((int)$a['time'] === (int)$b['time']) {
                return (int)$b['business_id'] <=> (int)$a['business_id'];
            }
            return (int)$b['time'] <=> (int)$a['time'];
        });
        return $rows;
    }

    /**
     * 应用筛选
     */
    private function applyFilter(array $rows, array $f) {
        $out = [];
        $kw  = $f['keyword'] !== '' ? mb_strtolower($f['keyword'], 'UTF-8') : '';
        foreach ($rows as $r) {
            if ($f['source'] === 'payload' && $r['kind'] !== 'payload') { continue; }
            if ($f['source'] === 'stage' && $r['kind'] !== 'stage') { continue; }
            if ($f['visible'] === '1' && (int)$r['visible'] !== StageAttachments::VISIBLE_MEMBER) { continue; }
            if ($f['visible'] === '0' && (int)$r['visible'] !== StageAttachments::VISIBLE_INTERNAL) { continue; }
            if ($f['biz_type'] !== '' && $r['biz_type'] !== $f['biz_type']) { continue; }
            if ($kw !== '') {
                $hay = mb_strtolower(
                    $r['title'] . ' ' . $r['receipt_no'] . ' ' . $r['name'] . ' ' . $r['source'] . ' ' . $r['member_display'],
                    'UTF-8'
                );
                if (mb_strpos($hay, $kw) === false) { continue; }
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * 全量统计（不受筛选影响）
     */
    private function stats(array $rows) {
        $size = 0;
        $visible = 0;
        foreach ($rows as $r) {
            $size += (int)$r['size'];
            if ((int)$r['visible'] === StageAttachments::VISIBLE_MEMBER) {
                $visible++;
            }
        }
        return [
            'total'    => count($rows),
            'size'     => $size,
            'size_text'=> StageAttachments::humanSize($size),
            'visible'  => $visible,
            'internal' => count($rows) - $visible,
            'business' => count(array_unique(array_map(function ($r) { return (int)$r['business_id']; }, $rows))),
        ];
    }

    /**
     * 上传文件体积（路径不存在时返回 0）
     */
    private function fileSize($path) {
        $rel = preg_replace('#^/uploads#', '', (string)$path);
        $abs = rtrim(UPLOAD_PATH, '/\\') . $rel;
        return is_file($abs) ? (int)filesize($abs) : 0;
    }

    /**
     * CSV 单元格防公式注入
     */
    private function csvSafe($value) {
        $s = (string)$value;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) {
            $s = "'" . $s;
        }
        return $s;
    }

    /**
     * 按业务聚合（归档打包入口）
     *
     * @param array $rows collect() 的行
     * @return array
     */
    private function groupByBusiness(array $rows) {
        $map = [];
        foreach ($rows as $r) {
            $bid = (int)$r['business_id'];
            if (!isset($map[$bid])) {
                $map[$bid] = [
                    'business_id'    => $bid,
                    'receipt_no'     => (string)$r['receipt_no'],
                    'title'          => (string)$r['title'],
                    'biz_type_name'  => (string)$r['biz_type_name'],
                    'member_display' => (string)$r['member_display'],
                    'payload'        => 0,
                    'stage'          => 0,
                    'count'          => 0,
                    'size'           => 0,
                    'visible'        => 0,
                    'internal'       => 0,
                    'items'          => [],
                ];
            }
            $map[$bid]['count']++;
            $map[$bid]['items'][] = $r; // 明细随业务展开，页面只按业务展示
            $map[$bid]['size'] += (int)$r['size'];
            if ($r['kind'] === 'payload') {
                $map[$bid]['payload']++;
            } else {
                $map[$bid]['stage']++;
            }
            if ((int)$r['visible'] === StageAttachments::VISIBLE_MEMBER) {
                $map[$bid]['visible']++;
            } else {
                $map[$bid]['internal']++;
            }
        }
        $out = array_values($map);
        usort($out, function ($a, $b) {
            return (int)$b['business_id'] <=> (int)$a['business_id'];
        });
        return $out;
    }

    /**
     * 按业务打包下载（申请材料 + 全部环节资料，分目录 + 附件清单）
     *
     * 归档视角：后台可见的资料全部打包，清单内标注每份资料的会员可见性。
     */
    public function package() {
        if (!$this->hasPermission('attachment')) {
            redirect(admin_url('Dashboard'));
        }
        $bid = (int)input('id', 0, 'get');
        if ($bid <= 0) {
            redirect(admin_url('Attachment', 'index', ['error' => urlencode('缺少业务 ID')]));
        }
        $row = $this->model('Business')->findById($bid);
        if (!$row) {
            redirect(admin_url('Attachment', 'index', ['error' => urlencode('业务记录不存在')]));
        }

        $zipPath = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
                 . 'bizatt_' . $bid . '_' . bin2hex(random_bytes(4)) . '.zip';
        $res = $this->buildArchive($row, $zipPath);
        if (empty($res['ok'])) {
            @unlink($zipPath);
            redirect(admin_url('Attachment', 'index', ['error' => urlencode((string)($res['message'] ?? '打包失败'))]));
        }
        try {
            \qbcms\Core\Log::record('business', 'export', $bid, '打包业务资料 ' . (int)$res['count'] . ' 个文件');
        } catch (\Throwable $e) {
        }

        $archiveName = $this->safeName((string)$res['receipt'] . '_' . (string)$res['title'], 80) . '.zip';
        $asciiName   = 'business_' . $bid . '_' . date('Ymd_His') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($archiveName));
        header('Content-Length: ' . (string)@filesize($zipPath));
        header('Cache-Control: no-store');
        readfile($zipPath);
        @unlink($zipPath);
        exit;
    }

    /**
     * 生成业务资料压缩包
     *
     * @param array  $row     业务行
     * @param string $zipPath 目标 zip 路径
     * @return array ['ok'=>bool,'message'=>string,'count'=>int,'missing'=>int,'receipt'=>string,'title'=>string,'entries'=>string[]]
     */
    private function buildArchive(array $row, $zipPath) {
        $bid = (int)$row['id'];
        $rows = [];
        foreach ($this->collect() as $r) {
            if ((int)$r['business_id'] === $bid) {
                $rows[] = $r;
            }
        }
        if (empty($rows)) {
            return ['ok' => false, 'message' => '该业务暂无附件资料，未生成压缩包'];
        }
        if (!class_exists('\\ZipArchive')) {
            return ['ok' => false, 'message' => '服务器未启用 ZIP 扩展，无法打包'];
        }

        $receipt = (string)$rows[0]['receipt_no'];
        $title   = (string)$rows[0]['title'];
        $root    = $this->safeName($receipt . '_' . $title, 80);

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return ['ok' => false, 'message' => '无法创建压缩包文件'];
        }

        $manifest = [['受理编号', '业务标题', '业务类型', '会员', '来源', '文件名', '可见性', '大小(字节)', '时间', '包内路径']];
        $used = [];
        $count = 0;
        $missing = 0;
        $entries = [];

        foreach ($rows as $r) {
            $abs = $this->absPath((string)$r['path']);
            $dirName = ($r['kind'] === 'payload')
                ? '00_申请材料'
                : 'S' . str_pad((string)(int)($r['stage_seq'] ?? 0), 2, '0', STR_PAD_LEFT)
                  . '_' . $this->safeName((string)($r['stage_name'] ?? ''), 40);

            $fileName = $this->safeName((string)$r['name'], 80);
            $key = $dirName . '/' . $fileName;
            $n = 1;
            while (isset($used[$key])) {
                $n++;
                $info   = pathinfo($fileName);
                $suffix = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
                $base   = isset($info['filename']) ? $info['filename'] : $fileName;
                $fileName = $base . '(' . $n . ')' . $suffix;
                $key = $dirName . '/' . $fileName;
            }
            $used[$key] = true;

            $inZip = $root . '/' . $dirName . '/' . $fileName;
            $ok = is_file($abs) && @$zip->addFile($abs, $inZip);
            if ($ok) {
                $count++;
                $entries[] = $inZip;
            } else {
                $missing++;
                $inZip = '';
            }

            $manifest[] = [
                $receipt,
                $title,
                (string)$r['biz_type_name'],
                (string)$r['member_display'],
                (string)$r['source'],
                (string)$r['name'],
                StageAttachments::visibleLabel((int)$r['visible']),
                (int)$r['size'],
                !empty($r['time']) ? date('Y-m-d H:i:s', (int)$r['time']) : '',
                $inZip !== '' ? $inZip : '（文件缺失，未打包）',
            ];
        }

        if ($count === 0) {
            $zip->close();
            @unlink($zipPath);
            return ['ok' => false, 'message' => '附件文件均缺失，未生成压缩包'];
        }

        $csv = "\xEF\xBB\xBF";
        foreach ($manifest as $line) {
            $csv .= $this->csvLine($line);
        }
        $entries[] = $root . '/附件清单.csv';
        $zip->addFromString($root . '/附件清单.csv', $csv);
        $zip->close();

        return [
            'ok'      => true,
            'message' => '',
            'count'   => $count,
            'missing' => $missing,
            'receipt' => $receipt,
            'title'   => $title,
            'size'    => (int)@filesize($zipPath),
            'entries' => $entries,
        ];
    }

    /**
     * 拼接一行 CSV（转义引号 + 公式注入防护）
     */
    private function csvLine(array $fields) {
        $cells = [];
        foreach ($fields as $v) {
            $s = (string)$v;
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) {
                $s = "'" . $s;
            }
            $cells[] = '"' . str_replace('"', '""', $s) . '"';
        }
        return implode(',', $cells) . "\r\n";
    }

    /**
     * 文件名/目录名安全化（去掉路径分隔符与非法字符）
     */
    private function safeName($name, $max = 60) {
        $s = trim((string)$name);
        $s = preg_replace('#[\\\\/:*?"<>|\r\n\t]#u', '_', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        if ($s === '' || $s === null) {
            $s = '未命名';
        }
        if (mb_strlen($s, 'UTF-8') > $max) {
            $s = mb_substr($s, 0, $max, 'UTF-8');
        }
        return $s;
    }

    /**
     * 站点相对路径 → 物理路径
     */
    private function absPath($path) {
        $rel = preg_replace('#^/uploads#', '', (string)$path);
        return rtrim(UPLOAD_PATH, '/\\') . $rel;
    }
}