<?php
namespace qbcms\Core;

/**
 * 轻量级 SMTP 邮件发送类
 * 支持 AUTH LOGIN 认证、TLS/SSL、HTML/纯文本
 * 配置从 site_config() 自动读取
 */
class Mailer
{
    private $host;
    private $port;
    private $secure;    // '' | 'ssl' | 'tls'
    private $username;
    private $password;
    private $fromName;
    private $fromEmail;
    private $timeout = 10;
    private $debug = false;

    /**
     * 从网站设置构造实例
     */
    public static function fromSettings()
    {
        $settings = site_config();
        $m = new self();
        $m->host      = $settings['smtp_host']      ?? '';
        $m->port      = (int)($settings['smtp_port'] ?? 587);
        $m->secure    = $settings['smtp_secure']    ?? 'tls';
        $m->username  = $settings['smtp_username']  ?? '';
        $m->password  = self::resolvePassword((string)($settings['smtp_password'] ?? ''));
        $m->fromName  = $settings['smtp_from_name'] ?? ($settings['site_name'] ?? '网站管理员');
        $m->fromEmail = $settings['smtp_from_email'] ?? ($settings['smtp_username'] ?? '');
        return $m;
    }

    /**
     * M1 修复：解析 SMTP 密码
     *
     * 库中可能是加密存储的密文（SecretBox），也可能是升级前的历史明文；
     * 密文但站点密钥缺失/损坏时返回空串（宁可发信失败也不要发出错误凭据）。
     *
     * @param string $stored 库中存储值
     * @return string 明文密码
     */
    private static function resolvePassword($stored)
    {
        if ($stored === '') {
            return '';
        }
        if (!SecretBox::isEncrypted($stored)) {
            return $stored;
        }
        try {
            return SecretBox::decrypt($stored);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 发送邮件
     * @param string|array $to      收件人邮箱（或多个 ['a@b.com','c@d.com']）
     * @param string       $subject 主题
     * @param string       $body    正文（支持 HTML）
     * @param bool         $isHtml  是否为 HTML 邮件
     * @return bool
     */
    public function send($to, $subject, $body, $isHtml = true)
    {
        if (!$this->isConfigured()) {
            return false;
        }

        if (is_array($to)) {
            $to = implode(',', $to);
        }

        // 优先使用内置 mail()（当未配置 SMTP 或主机为 mail() 时）
        if ($this->host === 'mail()' || empty($this->host)) {
            return $this->sendMail($to, $subject, $body, $isHtml);
        }

        return $this->sendSmtp($to, $subject, $body, $isHtml);
    }

    /**
     * 使用 PHP mail() 发送
     */
    private function sendMail($to, $subject, $body, $isHtml)
    {
        $headers = "From: {$this->fromName} <{$this->fromEmail}>\r\n";
        if ($isHtml) {
            $headers .= "MIME-Version: 1.0\r\n";
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        } else {
            $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
        }
        $headers .= "X-Mailer: qbcms/1.0\r\n";

        return mail($to, $subject, $body, $headers);
    }

    /**
     * 使用 SMTP 协议发送
     */
    private function sendSmtp($to, $subject, $body, $isHtml)
    {
        $host = $this->host;
        $port = $this->port;
        $timeout = $this->timeout;

        // 端口与加密兼容性修正：465 端口为 SMTPS，应直接使用 ssl 而非 STARTTLS(tls)
        $secure = $this->secure;
        if ($secure === 'tls' && $port == 465) {
            $secure = 'ssl';
        }

        // 处理 ssl:// 前缀
        if ($secure === 'ssl') {
            $host = 'ssl://' . $host;
        }

        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (!$fp) {
            return false;
        }

        stream_set_timeout($fp, $timeout);

        // 读取响应
        $this->readResponse($fp);

        // EHLO
        $this->sendCommand($fp, "EHLO qbcms");
        $resp = $this->readResponse($fp);

        // STARTTLS
        if ($secure === 'tls') {
            $this->sendCommand($fp, "STARTTLS");
            $this->readResponse($fp);
            $crypto = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$crypto) {
                fclose($fp);
                return false;
            }
            $this->sendCommand($fp, "EHLO qbcms");
            $this->readResponse($fp);
        }

        // AUTH LOGIN
        $this->sendCommand($fp, "AUTH LOGIN");
        $this->readResponse($fp);
        $this->sendCommand($fp, base64_encode($this->username));
        $this->readResponse($fp);
        $this->sendCommand($fp, base64_encode($this->password));
        $resp = $this->readResponse($fp);
        if (strpos($resp, '235') !== 0) {
            fclose($fp);
            return false;
        }

        // MAIL FROM
        $from = $this->fromEmail ?: $this->username;
        $this->sendCommand($fp, "MAIL FROM:<{$from}>");
        $this->readResponse($fp);

        // RCPT TO
        $recipients = explode(',', $to);
        foreach ($recipients as $recipient) {
            $recipient = trim($recipient);
            if ($recipient) {
                $this->sendCommand($fp, "RCPT TO:<{$recipient}>");
                $this->readResponse($fp);
            }
        }

        // DATA
        $this->sendCommand($fp, "DATA");
        $this->readResponse($fp);

        // 构建邮件内容
        $boundary = 'qbcms_' . md5(time() . rand());
        $date = date('r');
        $messageId = '<' . md5(uniqid()) . '@qbcms>';

        $data = "Date: {$date}\r\n";
        $data .= "To: {$to}\r\n";
        $data .= "From: =?UTF-8?B?" . base64_encode($this->fromName) . "?= <{$from}>\r\n";
        $data .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $data .= "Message-Id: {$messageId}\r\n";
        $data .= "MIME-Version: 1.0\r\n";
        $data .= "X-Mailer: qbcms/1.0\r\n";

        if ($isHtml) {
            $data .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n\r\n";
            $data .= "--{$boundary}\r\n";
            $data .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $data .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $data .= chunk_split(base64_encode(strip_tags($body))) . "\r\n";
            $data .= "--{$boundary}\r\n";
            $data .= "Content-Type: text/html; charset=UTF-8\r\n";
            $data .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $data .= chunk_split(base64_encode($body)) . "\r\n";
            $data .= "--{$boundary}--\r\n";
        } else {
            $data .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $data .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $data .= chunk_split(base64_encode($body));
        }

        $data .= "\r\n.\r\n";
        fputs($fp, $data);
        $resp = $this->readResponse($fp);

        // QUIT
        $this->sendCommand($fp, "QUIT");
        fclose($fp);

        return strpos($resp, '250') === 0;
    }

    /**
     * 发送命令
     */
    private function sendCommand($fp, $cmd)
    {
        fputs($fp, $cmd . "\r\n");
        if ($this->debug) {
            echo '> ' . $cmd . "\n";
        }
    }

    /**
     * 读取 SMTP 响应
     */
    private function readResponse($fp)
    {
        $response = '';
        while (!feof($fp)) {
            $line = fgets($fp, 512);
            $response .= $line;
            if (substr($line, 3, 1) === ' ') {
                break;
            }
        }
        if ($this->debug) {
            echo '< ' . trim($response) . "\n";
        }
        return $response;
    }

    /**
     * 检查 SMTP 是否已配置
     */
    public function isConfigured()
    {
        return !empty($this->host) && !empty($this->username);
    }

    /**
     * 从模板表读取邮件模板并发送（场景通知用）
     * @param string $code      模板 code（qbcms_email_templates.code）
     * @param string|array $to  收件人邮箱
     * @param array $replaceMap 占位符替换映射（如 ['{username}' => '...']）
     * @return bool 是否成功（未配置 SMTP 或模板缺失时返回 false，不抛异常）
     */
    public static function sendTemplate($code, $to, array $replaceMap = [])
    {
        try {
            if (empty($to)) {
                return false;
            }
            $db = \qbcms\Core\Database::getInstance();
            $table = $db->table('email_templates');
            $tpl = $db->fetch("SELECT * FROM {$table} WHERE code = ?", [$code]);
            if (!$tpl) {
                return false;
            }
            $subject = (string)($tpl['subject'] ?? '');
            $body = (string)($tpl['body'] ?? '');
            $map = array_merge(['{site_name}' => site_config('site_name', '本站')], $replaceMap);
            $subject = str_replace(array_keys($map), array_values($map), $subject);
            $body = str_replace(array_keys($map), array_values($map), $body);
            $isHtml = ((int)($tpl['is_html'] ?? 1) === 1);

            $mailer = static::fromSettings();
            return $mailer->send($to, $subject, $body, $isHtml);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 设置调试模式
     */
    public function setDebug($debug)
    {
        $this->debug = (bool)$debug;
        return $this;
    }
}
