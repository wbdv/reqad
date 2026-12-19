<?php
/**
 * Reqad: "Unsubscribe" for mailing list messages, from their List-Unsubscribe
 * header (RFC 2369) - one click where the sender supports it (RFC 8058).
 *
 * Placed by scripts/update/setup_webmail_mail_tools.sh from the packaged copy in
 * scripts/mail/roundcube/reqad_unsubscribe/ (Roundcube is not in the rpm).
 *
 * A message with the header gets a bar above its text: "This message is from a
 * mailing list. [Unsubscribe]". After the user confirms, the way is chosen from
 * the header as the SERVER reads it again (never a link the browser sends):
 *   1. one-click: List-Unsubscribe-Post: List-Unsubscribe=One-Click and an
 *      https link - this server POSTs "List-Unsubscribe=One-Click" there
 *      (https on port 443 only, public addresses only, pinned to the address
 *      checked, no redirects followed, 10 s);
 *   2. mailto: - an email from the user's default identity, through webmail's
 *      own SMTP (so the send limits apply);
 *   3. an http(s) page - opened in a new tab by the browser; also offered when
 *      the one-click request was refused.
 * Not offered in the spam folder: an unsubscribe link in real spam only tells
 * the sender the address is read ("Not spam" first, for a real list).
 */
class reqad_unsubscribe extends rcube_plugin
{
    public $task = 'mail';

    public function init()
    {
        $this->add_hook('storage_init', [$this, 'storage_init']);
        $this->add_hook('message_objects', [$this, 'message_objects']);
        $this->register_action('plugin.reqad_unsubscribe', [$this, 'unsubscribe']);

        $action = rcmail::get_instance()->action;
        if ($action === 'show' || $action === 'preview') {
            $this->add_texts('localization/', true);
            $this->include_script('reqad_unsubscribe.js');
        }
    }

    /* fetch the two headers with the others, so the message view has them */
    public function storage_init($args)
    {
        $want = 'LIST-UNSUBSCRIBE LIST-UNSUBSCRIBE-POST';
        $args['fetch_headers'] = trim(($args['fetch_headers'] ?? '') . ' ' . $want);
        return $args;
    }

    public function message_objects($args)
    {
        $msg = $args['message'] ?? null;
        if (!is_object($msg) || empty($msg->headers) || empty($msg->uid)) {
            return $args;
        }
        $rcmail = rcmail::get_instance();
        if ($this->in_spam_folder($msg->folder)) {
            return $args;
        }
        $way = $this->way($msg->headers);
        if (!$way) {
            return $args;
        }

        $rcmail->output->set_env('reqad_unsub', [
            'way' => $way['way'],
            'to' => $way['show'],
            'link' => $way['link'],
        ]);

        // the first word of the class is the alert style elastic gives it
        $args['content'][] = html::div(['class' => 'information', 'id' => 'reqad-unsubscribe'],
            html::span(null, rcube::Q($this->gettext('fromlist'))) . ' '
            . html::a(['href' => '#unsubscribe', 'onclick' => 'return rcmail.reqad_unsubscribe()'],
                rcube::Q($this->gettext('unsubscribe')))
        );

        return $args;
    }

    /* POST _uid, _mbox: unsubscribe by one-click or mailto */
    public function unsubscribe()
    {
        $rcmail = rcmail::get_instance();
        $this->add_texts('localization/');
        $uid = rcube_utils::get_input_string('_uid', rcube_utils::INPUT_POST);
        $mbox = rcube_utils::get_input_string('_mbox', rcube_utils::INPUT_POST);
        $out = ['ok' => false, 'message' => $this->gettext('failed'), 'link' => ''];

        $headers = ($uid !== '' && $mbox !== '') ? $rcmail->get_storage()->get_message_headers($uid, $mbox) : null;
        $way = $headers ? $this->way($headers) : null;
        if (!$way || $this->in_spam_folder($mbox)) {
            $rcmail->output->command('plugin.reqad_unsubscribe_done', $out);
            $rcmail->output->send();
        }
        $out['link'] = $way['link'];

        if ($way['way'] === 'oneclick') {
            if ($this->one_click($way['url'])) {
                $out = ['ok' => true, 'message' => $this->gettext('done'), 'link' => ''];
            } else {
                $out['message'] = $this->gettext('notaccepted');
            }
        } elseif ($way['way'] === 'mailto') {
            $err = $this->send_mail($way['mailto']);
            if ($err === '') {
                $out = ['ok' => true, 'message' => $this->gettext('mailsent'), 'link' => ''];
            } else {
                $out['message'] = $this->gettext('mailfailed');
                rcube::write_log('errors', 'reqad_unsubscribe: mail to ' . $way['mailto']['to'] . ' not sent: ' . $err);
            }
        }

        $rcmail->output->command('plugin.reqad_unsubscribe_done', $out);
        $rcmail->output->send();
    }

    private function in_spam_folder($folder)
    {
        $junk = (string) rcmail::get_instance()->config->get('junk_mbox');
        return $folder !== null && $junk !== '' && $folder === $junk;
    }

    private static function header($headers, $name)
    {
        $v = $headers->get($name, false);
        if (is_array($v)) {
            $v = implode(', ', $v);
        }
        return trim(preg_replace('/\s+/', ' ', (string) $v));
    }

    /**
     * What the headers offer: ['way' => oneclick|mailto|link, 'show' => what the
     * confirmation names, 'link' => an http(s) page for the browser or '',
     * 'url' / 'mailto' => details] or null.
     */
    private function way($headers)
    {
        $list = self::header($headers, 'list-unsubscribe');
        if ($list === '' || strlen($list) > 4000) {
            return null;
        }
        $https = $http = $mailto = null;
        if (preg_match_all('/<([^<>\s]{1,2000})>/', $list, $m)) {
            foreach ($m[1] as $u) {
                $scheme = strtolower((string) parse_url($u, PHP_URL_SCHEME));
                if ($scheme === 'https' && !$https && self::host_of($u) !== '') {
                    $https = $u;
                } elseif ($scheme === 'http' && !$http && self::host_of($u) !== '') {
                    $http = $u;
                } elseif ($scheme === 'mailto' && !$mailto) {
                    $mailto = self::parse_mailto($u);
                }
            }
        }
        $page = $https ?: $http;
        $post = self::header($headers, 'list-unsubscribe-post');
        if ($https && preg_match('/^List-Unsubscribe=One-Click$/i', $post)) {
            return ['way' => 'oneclick', 'show' => self::host_of($https), 'url' => $https, 'link' => $https];
        }
        if ($mailto) {
            return ['way' => 'mailto', 'show' => $mailto['to'], 'mailto' => $mailto, 'link' => (string) $page];
        }
        if ($page) {
            return ['way' => 'link', 'show' => self::host_of($page), 'link' => $page];
        }
        return null;
    }

    private static function host_of($url)
    {
        $h = parse_url($url, PHP_URL_HOST);
        if (!is_string($h) || !preg_match('/^[A-Za-z0-9.-]{1,253}$/', $h)) {
            return '';
        }
        return strtolower($h);
    }

    private static function parse_mailto($u)
    {
        $rest = substr($u, 7);
        $q = '';
        if (($p = strpos($rest, '?')) !== false) {
            $q = substr($rest, $p + 1);
            $rest = substr($rest, 0, $p);
        }
        $to = rawurldecode($rest);
        if (strpos($to, ',') !== false || !rcube_utils::check_email($to, false)) {
            return null;
        }
        $subject = $body = '';
        foreach (explode('&', $q) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $k = strtolower(rawurldecode($k));
            $v = rawurldecode($v);
            if ($k === 'subject') {
                $subject = $v;
            } elseif ($k === 'body') {
                $body = $v;
            }
        }
        $subject = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_substr($subject, 0, 200)));
        $body = mb_substr(str_replace("\0", '', $body), 0, 2000);
        return ['to' => $to, 'subject' => $subject !== '' ? $subject : 'unsubscribe',
            'body' => trim($body) !== '' ? $body : 'unsubscribe'];
    }

    /* public addresses only: no loopback, private, link-local, reserved, CGNAT */
    private static function public_ip($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $n = ip2long($ip);
            if (($n & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000)) {
                return false;
            }
        } else {
            $b = inet_pton($ip);
            // IPv4-mapped / NAT64 / 6to4 forms could hide a private IPv4 address
            if ($b === false || substr($b, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
                || substr($b, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)
                || substr($b, 0, 2) === "\x20\x02") {
                return false;
            }
        }
        return true;
    }

    private function one_click($url)
    {
        $p = parse_url($url);
        $host = self::host_of($url);
        if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || $host === ''
            || (isset($p['port']) && (int) $p['port'] !== 443) || isset($p['user']) || isset($p['pass'])
            || !function_exists('curl_init')) {
            return false;
        }
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = $r['ip'];
                } elseif (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (!$ips) {
            return false;
        }
        foreach ($ips as $ip) {      // one non-public answer and it is not asked at all
            if (!self::public_ip($ip)) {
                rcube::write_log('errors', "reqad_unsubscribe: $host resolves to a non-public address, not asked");
                return false;
            }
        }
        $ip = $ips[0];
        $pin = strpos($ip, ':') !== false ? "[$ip]" : $ip;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => 'List-Unsubscribe=One-Click',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Reqad-Webmail; List-Unsubscribe)',
            CURLOPT_RESOLVE => ["$host:443:$pin"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_MAXFILESIZE => 262144,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code >= 200 && $code < 400) {
            return true;
        }
        rcube::write_log('errors', "reqad_unsubscribe: one-click POST to $host answered " . ($code ?: $err));
        return false;
    }

    /* '' when sent, else the error */
    private function send_mail($m)
    {
        $rcmail = rcmail::get_instance();
        $ident = $rcmail->user->get_identity();
        $from = is_array($ident) ? (string) ($ident['email'] ?? '') : '';
        if ($from === '') {
            $from = (string) $rcmail->get_user_email();
        }
        if ($from === '' || !rcube_utils::check_email($from, false)) {
            return 'no sender address';
        }
        $from = rcube_utils::idn_to_ascii($from);
        $to = rcube_utils::idn_to_ascii($m['to']);

        $mime = new Mail_mime("\r\n");
        $mime->setParam('text_encoding', 'quoted-printable');
        $mime->setParam('head_encoding', 'quoted-printable');
        $mime->setParam('head_charset', RCUBE_CHARSET);
        $mime->setParam('text_charset', RCUBE_CHARSET . ';format=flowed');
        $mime->headers([
            'Date' => $rcmail->user_date(),
            'From' => $from,
            'To' => $to,
            'Subject' => $m['subject'],
            'Message-ID' => $rcmail->gen_message_id($from),
            'User-Agent' => $rcmail->config->get('useragent'),
        ], false, true);
        $mime->setTXTBody(rcube_mime::format_flowed($m['body'], 76, RCUBE_CHARSET));

        $error = null;
        $sent = $rcmail->deliver_message($mime, $from, $to, $error);
        if ($sent) {
            return '';
        }
        return is_array($error) ? (string) ($error['label'] ?? 'smtp error') : 'smtp error';
    }
}
