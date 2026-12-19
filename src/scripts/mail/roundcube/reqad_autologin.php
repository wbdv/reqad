<?php

/**
 * Reqad webmail auto-login.
 *
 * Lets the Reqad panel open a mailbox in Roundcube without knowing the user's
 * password, by authenticating as that mailbox with dovecot's master user.
 *
 * The master password never reaches the browser. The panel writes a single-use
 * ticket to its own SQLite database and sends the browser only an opaque token;
 * this plugin exchanges the token for an address, deletes the row on read, and
 * refuses anything older than 30 seconds.
 *
 * The token is accepted from POST ONLY, deliberately. As a query string it would
 * be written to the nginx access log, the browser history, and any Referer the
 * webmail page later sends to a third party -- single use and a 30 second life
 * make that survivable, but a POST body lands in none of them. Reading $_GET
 * here would quietly reopen all three.
 *
 * Roundcube here is served by the same php-fpm pool as the panel (both run as
 * the `reqad` user), so the database is simply readable — there is no shared
 * secret file and no extra service.
 *
 * The IMAP bind uses SASL PLAIN proxy authorization: authzid is the mailbox,
 * authcid is the master user. That is why the session username stays the plain
 * address, rather than the `user*master` form a separator-based login produces.
 *
 * The webmail session lives only as long as the panel session that opened it.
 * The ticket names that panel session (auth_sessions.id, db/1046.sql); it is
 * kept in the Roundcube session and checked on every request, and once the
 * panel session is gone -- logout, revoked, expired, idle -- the mailbox is
 * logged out too. Basic-auth panels have no sessions and leave it empty.
 *
 * Webmail Home (the reqad-account add-on, port 2096): when its nginx part is
 * there (/etc/reqad/webmail-home.conf) mailbox owners sign in on Home and
 * come here with a ticket of their Home session. Roundcube's own login page
 * then sends them to Home's (and its login form is refused, so Home's checks
 * cannot be walked around), sessions opened from Home get a "Webmail Home"
 * button in the menu, and logging out here ends the Home session too. Their
 * Settings > Filters (managesieve) is left out: Home's Filters page edits the
 * same rules.
 *
 * NOTE: this plugin deliberately declares no $task. It must be initialized on
 * every request of an auto-logged-in session, not just on 'login' — storage_init
 * has to re-apply the proxy credentials each time Roundcube reconnects to IMAP,
 * and a task-restricted plugin is never loaded once the task becomes 'mail'.
 *
 * @license GNU GPLv3+
 */
class reqad_autologin extends rcube_plugin
{
    private $db_path = '/usr/local/reqad/db/reqad.db';

    /** @var string|null address to log in as, set once a ticket is redeemed */
    private $target = null;

    /** @var string panel session (auth_sessions.id) the ticket was minted by */
    private $panel_sid = '';

    /** Roundcube's background polls: they must not count as panel activity. */
    private $background_actions = ['refresh', 'keep-alive'];

    /** Webmail Home's nginx part: present = Home is in front of this Roundcube. */
    private $home_conf = '/etc/reqad/webmail-home.conf';

    /** @var string type of the session the ticket came from ('mailbox' = Webmail Home) */
    private $panel_type = '';

    /** @var array the Home session being logged out (taken in startup, before the session is gone) */
    private $logout = null;

    public function init()
    {
        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('authenticate', [$this, 'authenticate']);
        $this->add_hook('storage_init', [$this, 'storage_init']);
        $this->add_hook('managesieve_connect', [$this, 'managesieve_connect']);
        $this->add_hook('smtp_connect', [$this, 'smtp_connect']);
        $this->add_hook('login_after', [$this, 'login_after']);
        $this->add_hook('unauthenticated', [$this, 'unauthenticated']);
        $this->add_hook('logout_after', [$this, 'logout_after']);

        if (!empty($_SESSION['reqad_home']) && !empty($_SESSION['user_id'])) {
            $this->home_button();
            // the mailbox's filters are Home's Filters page (the same Sieve rules)
            $this->add_hook('settings_actions', [$this, 'home_settings_actions']);
        }
    }

    /**
     * A session opened from Webmail Home: Settings > Filters (managesieve) is
     * left out, since Home has its own Filters page for the same rules. This
     * plugin is listed after managesieve, so its hook runs after the one that
     * adds the entry.
     */
    public function home_settings_actions($args)
    {
        $args['actions'] = array_values(array_filter((array) ($args['actions'] ?? []), function ($a) {
            return strpos((string) ($a['action'] ?? ''), 'plugin.managesieve') !== 0;
        }));

        return $args;
    }

    /** managesieve's pages in a Home session: Home's Filters page instead. */
    private function home_filters_redirect($args)
    {
        if (empty($_SESSION['reqad_home']) || strpos((string) ($args['action'] ?? ''), 'plugin.managesieve') !== 0) {
            return;
        }
        if (!empty($_REQUEST['_framed']) || !empty($_REQUEST['_remote'])) {
            // inside Settings' frame or an AJAX call: nothing of managesieve
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><p><a href="/filters/" target="_top">Filters</a></p>';
            exit;
        }
        header('Location: /filters/', true, 302);
        exit;
    }

    /** Is Webmail Home in front of this Roundcube? Needs auto-login too: Home opens it with tickets. */
    private function home_in_front()
    {
        return is_file($this->home_conf) && $this->master_password() !== '';
    }

    /**
     * The "Webmail Home" button in the menu: a white R (the Reqad mark, drawn in
     * the colour of the other menu icons) back to Home's page. The label in the
     * languages Home has; the rest get the English one.
     */
    private function home_button()
    {
        $rc = rcmail::get_instance();
        if (empty($rc->output) || $rc->output->type != 'html' || $rc->output->get_env('framed')) {
            return;
        }
        $labels = ['en' => 'Webmail Home', 'ro' => 'Acasă webmail', 'de' => 'Webmail-Start', 'fr' => 'Accueil webmail',
                   'es' => 'Inicio de webmail', 'el' => 'Αρχική webmail', 'zh' => '网页邮箱主页', 'ar' => 'رئيسية بريد الويب'];
        $lang  = strtolower((string) ($_SESSION['language'] ?? 'en_US'));
        $short = substr($lang, 0, 2);
        $text  = $labels[$short] ?? $labels['en'];
        $this->add_button([
            'type'       => 'link',
            'href'       => '/',
            'class'      => 'reqad-home',
            'innerclass' => 'inner',
            'label'      => ['name' => 'reqad_home', $lang => $text, 'en_us' => $labels['en']],
            'title'      => ['name' => 'reqad_home', $lang => $text, 'en_us' => $labels['en']],
        ], 'taskbar');
        $r = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='430 330 2640 2520'><path d='M3016 1197C2979 1367 2909 1505 2808 1610 2707 1718 2574 1802 2407 1866L2688 2702C2690 2708 2692 2714 2692 2720 2692 2746 2681 2770 2660 2790 2639 2810 2615 2820 2589 2820H2113C2068 2820 2036 2810 2017 2792 1998 2776 1983 2752 1974 2724L1728 1972H1342L1168 2724C1164 2750 1149 2772 1125 2792 1102 2810 1076 2820 1048 2820H553C525 2820 502 2810 487 2792 469 2772 463 2750 469 2724L990 451C997 425 1010 403 1033 385 1059 365 1085 357 1112 357H2098C2371 357 2594 415 2771 531 2947 646 3035 810 3035 1022 3035 1089 3029 1147 3016 1197ZM2011 902H1584L1466 1423H1895C2139 1423 2281 1335 2321 1161 2326 1129 2328 1107 2328 1099 2328 968 2223 902 2011 902Z'/></svg>";
        $url = 'data:image/svg+xml,' . rawurlencode($r);
        $rc->output->add_header('<style>'
            . '#taskmenu a.reqad-home:before{content:"\\00a0";background-color:currentColor;'
            . '-webkit-mask:url("' . $url . '") center/auto 1.05em no-repeat;mask:url("' . $url . '") center/auto 1.05em no-repeat}'
            // the skin's three menus: labels under the icons (wide screens, "Webmail Home" on
            // two lines like the label it replaces), icons only, rows (phones)
            . '@media screen and (min-width:1025px){#taskmenu a.reqad-home{height:auto;min-height:58px}'
            . '#taskmenu a.reqad-home .inner{display:block;white-space:normal;overflow:visible;line-height:1.15}}'
            . '@media screen and (min-width:481px) and (max-width:1024px){#taskmenu a.reqad-home:before{height:42px!important}}'
            . '@media screen and (max-width:480px){#taskmenu a.reqad-home:before{height:47px!important}}'
            // managesieve's "Create filter" in the message menu (Home has the Filters page)
            . '.filterlink,a.filterlink{display:none!important}'
            . '</style>');
    }

    /**
     * Not logged in, and Home is in front: its sign-in page instead of ours
     * (the ticket POST never gets here: it logs in first).
     */
    public function unauthenticated($args)
    {
        if ($this->home_in_front()) {
            header('Location: /login/', true, 302);
            exit;
        }

        return $args;
    }

    /**
     * Logging out of a session opened from Webmail Home ends the Home session
     * too (only a 'mailbox' session: a mailbox opened from 2087 or 2083 leaves
     * that panel's session alone), then goes to Home's sign-in page with its
     * "logged out" notice (Home's one-shot message cookie, same origin).
     */
    public function logout_after($args)
    {
        if ($this->logout === null || !$this->home_in_front()) {
            return $args;
        }
        $sid = $this->logout['sid'];
        if (preg_match('/^[0-9a-f]{64}$/', $sid) && ($db = $this->open_db())) {
            $stmt = $db->prepare("DELETE FROM auth_sessions WHERE id = :id
                                  AND principal_id IN (SELECT id FROM auth_principals WHERE type = 'mailbox')");
            if ($stmt) {
                $stmt->bindValue(':id', $sid, SQLITE3_TEXT);
                $stmt->execute();
            }
        }
        setcookie('__Host-reqad_wm_msg', rawurlencode('You have been logged out.'), ['expires' => 0, 'path' => '/',
                  'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
        header('Location: /login/', true, 302);
        exit;
    }

    /**
     * Redeem the ticket and turn the request into a login action.
     *
     * An existing session is destroyed first, for two reasons. The admin may be
     * opening a DIFFERENT mailbox than the one already open, and without this
     * they would simply be shown the session they already had. And Roundcube
     * runs request_security_check() on every POST once a user is logged in
     * (index.php), which demands a _token this request cannot have -- so a
     * second auto-login into a live session died with "REQUEST CHECK FAILED"
     * instead of switching account.
     *
     * kill_session() calls $user->reset(), which empties $RCMAIL->user->ID and
     * routes the request into the login branch, ahead of that CSRF check.
     */
    public function startup($args)
    {
        // a Home session's logout: remember it while the session still exists
        if ($args['task'] === 'logout' && !empty($_SESSION['reqad_home'])) {
            $this->logout = ['sid' => (string) ($_SESSION['reqad_panel_sid'] ?? '')];
        }

        $this->home_filters_redirect($args);

        // POST only -- see the note at the top of this file.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['_reqad_login'])) {
            return $this->check_panel_session($args);
        }

        $target = $this->consume_ticket((string) $_POST['_reqad_login']);
        if ($target === '' || $this->master_password() === '') {
            // expired, already used, forged, or the feature was turned off:
            // fall through to the normal login form rather than saying which
            return $args;
        }

        if (!empty($_SESSION['user_id'])) {
            rcmail::get_instance()->kill_session();
        }

        $this->target   = $target;
        $args['task']   = 'login';
        $args['action'] = 'login';

        return $args;
    }

    /**
     * Supply the credentials for the login Roundcube is now performing.
     *
     * The password handed over is the master password. It is what Roundcube
     * encrypts into the session and what storage_init() below hands back as the
     * authcid secret; the user's own password is never involved.
     */
    public function authenticate($args)
    {
        if ($this->target === null) {
            // Home in front: mailbox owners sign in there (its lockouts and,
            // later, its second step); a password typed into Roundcube's own
            // form is refused (and counted by reqad_guard like a wrong one)
            if ($this->home_in_front()) {
                $args['abort'] = true;
                $args['valid'] = true;
            }
            return $args;
        }

        $args['user']        = $this->target;
        $args['pass']        = $this->master_password();
        $args['cookiecheck'] = false;
        $args['valid']       = true;

        return $args;
    }

    /**
     * Mark the session, once Roundcube has regenerated it.
     *
     * This cannot be done in startup() or authenticate(): rcmail::login()
     * regenerates the session on success, so anything written to $_SESSION
     * before that point is discarded. login_after runs after the new session
     * exists, which is what makes the flag survive to the next request.
     */
    public function login_after($args)
    {
        if ($this->target !== null) {
            $_SESSION['reqad_autologin'] = true;
            $_SESSION['reqad_panel_sid'] = $this->panel_sid;
            // opened from Webmail Home: its button, and logout ends Home's session
            $_SESSION['reqad_home'] = $this->panel_type === 'mailbox';
        }

        return $args;
    }

    /**
     * End an auto-logged-in session whose panel session has ended.
     *
     * Runs from startup(), before index.php looks at the session: once it is
     * killed here, Roundcube shows its login page with "session invalid or
     * expired" (or, for an AJAX call, sends the browser there).
     *
     * A session with no reqad_panel_sid at all predates the binding and cannot
     * be checked, so it is ended as well -- opening Webmail again from the
     * panel starts a bound one.
     */
    private function check_panel_session($args)
    {
        if (empty($_SESSION['reqad_autologin']) || empty($_SESSION['user_id'])) {
            return $args;
        }

        if (!isset($_SESSION['reqad_panel_sid'])) {
            $alive = false;
        } elseif ($_SESSION['reqad_panel_sid'] === '') {
            $alive = true;                      // basic-auth panel: nothing to follow
        } else {
            $touch = !in_array((string) $args['action'], $this->background_actions, true);
            $alive = $this->panel_session_alive((string) $_SESSION['reqad_panel_sid'], $touch);
        }

        if (!$alive) {
            rcmail::get_instance()->kill_session();
        }

        return $args;
    }

    /**
     * Is the panel session still logged in, by the panel's own rules
     * (app/auth/auth.php auth_session_lookup)? Active state, principal active,
     * not past its hard expiry, not idle longer than auth-idle-minutes.
     *
     * Using the webmail is using the panel, so a real webmail request counts as
     * activity for the idle timeout ($touch, at most once a minute like the
     * panel itself). Roundcube's background polls do not, or a webmail tab left
     * open would keep the panel logged in for the full auth-max-hours.
     *
     * A database error counts as "not alive": failing closed only costs a
     * click on Webmail in the panel.
     */
    private function panel_session_alive($sid, $touch)
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $sid)) {
            return false;
        }

        $db = $this->open_db();
        if (!$db) {
            return false;
        }

        $stmt = $db->prepare("SELECT s.last_seen, s.expires_at
                              FROM auth_sessions s JOIN auth_principals p ON p.id = s.principal_id
                              WHERE s.id = :id AND s.state = 'active' AND p.status = 'active'");
        if (!$stmt) {
            return false;
        }
        $stmt->bindValue(':id', $sid, SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
        if (!is_array($row)) {
            return false;
        }

        $now  = time();
        $idle = 60 * $this->setting_int('auth-idle-minutes', 30);
        if ($now >= (int) $row['expires_at'] || $now - (int) $row['last_seen'] > $idle) {
            return false;
        }

        if ($touch && $now - (int) $row['last_seen'] >= 60) {
            $up = $db->prepare('UPDATE auth_sessions SET last_seen = :ts WHERE id = :id');
            if ($up) {
                $up->bindValue(':ts', $now, SQLITE3_INTEGER);
                $up->bindValue(':id', $sid, SQLITE3_TEXT);
                $up->execute();
            }
        }

        return true;
    }

    /** A numeric panel setting, with the panel's default (auth_cfg()). */
    private function setting_int($name, $default)
    {
        $db = $this->open_db();
        if (!$db) {
            return $default;
        }
        $stmt = $db->prepare('SELECT value FROM settings WHERE name = :n');
        if (!$stmt) {
            return $default;
        }
        $stmt->bindValue(':n', $name, SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
        $v   = is_array($row) && isset($row['value']) ? (string) $row['value'] : '';

        return ($v !== '' && ctype_digit($v)) ? (int) $v : $default;
    }

    /**
     * Bind as the master user on behalf of the mailbox.
     *
     * SASL PLAIN sends `authzid \0 authcid \0 password`, so dovecot sees the
     * mailbox as the identity being assumed and the master user as the one
     * proving itself. auth_type must be forced: the default 'check' can settle
     * on a mechanism with no proxy-authorization form.
     *
     * $this->target covers the initial login (the session flag does not exist
     * yet at that point); the session flag covers every request after it.
     */
    public function storage_init($args)
    {
        if ($this->target === null && empty($_SESSION['reqad_autologin'])) {
            return $args;
        }

        $pass = $this->master_password();
        if ($pass === '') {
            return $args;
        }

        $args['auth_type'] = 'PLAIN';
        $args['auth_cid']  = 'reqad-master';
        $args['auth_pw']   = $pass;

        return $args;
    }

    /**
     * Bind as the master user for the Sieve (filters) connection too.
     *
     * The managesieve plugin connects with $_SESSION['username'] and the
     * decrypted session password. In an auto-logged-in session that password is
     * the MASTER password, and dovecot rejects it as the mailbox's own password
     * -- so Settings > Filters died with "Authentication failed" while IMAP
     * worked fine. Same PLAIN proxy-authorization bind as storage_init(): the
     * mailbox is the authzid, the master user the authcid.
     *
     * Only the extra auth_* fields are set; 'user' stays the mailbox so the
     * script still belongs to the right account.
     */
    public function managesieve_connect($args)
    {
        if ($this->target === null && empty($_SESSION['reqad_autologin'])) {
            return $args;
        }

        $pass = $this->master_password();
        if ($pass === '') {
            return $args;
        }

        $args['auth_type'] = 'PLAIN';
        $args['auth_cid']  = 'reqad-master';
        $args['auth_pw']   = $pass;

        return $args;
    }

    /**
     * Bind as the master user for sending too.
     *
     * With smtp_user '%u' / smtp_pass '%p' Roundcube signs in to Exim as the
     * mailbox with the session password -- in an auto-logged-in session the
     * MASTER password, which dovecot rejects as the mailbox's own (535). Same
     * PLAIN proxy bind as storage_init(): rcube_smtp turns smtp_auth_cid into
     * the authcid and makes the mailbox the authzid, and Exim's dovecot
     * authenticator then sets $authenticated_id to the mailbox, so the sending
     * limits still count it against the mailbox's domain.
     *
     * An empty smtp_user means no SMTP AUTH at all; binding the master user
     * then would sign in as reqad-master itself and fail, so it is left alone.
     */
    public function smtp_connect($args)
    {
        if (empty($_SESSION['reqad_autologin']) || (string) $args['smtp_user'] === '') {
            return $args;
        }

        $pass = $this->master_password();
        if ($pass === '') {
            return $args;
        }

        $args['smtp_auth_type'] = 'PLAIN';
        $args['smtp_auth_cid']  = 'reqad-master';
        $args['smtp_auth_pw']   = $pass;

        return $args;
    }

    /**
     * Look a token up, delete it, and return the address it stood for.
     * Returns '' for anything unknown, malformed or expired.
     */
    private function consume_ticket($token)
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return '';
        }

        $db = $this->open_db();
        if (!$db) {
            return '';
        }

        $stmt = $db->prepare('SELECT email, created, session_id FROM webmail_tickets WHERE token = :t');
        if (!$stmt) {
            return '';
        }
        $stmt->bindValue(':t', $token, SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;

        // delete unconditionally: a token is good exactly once, valid or not
        $del = $db->prepare('DELETE FROM webmail_tickets WHERE token = :t');
        if ($del) {
            $del->bindValue(':t', $token, SQLITE3_TEXT);
            $del->execute();
        }

        if (!is_array($row) || empty($row['email'])) {
            return '';
        }
        if ((time() - (int) $row['created']) > 30) {
            return '';
        }

        $this->panel_sid = (string) $row['session_id'];
        $this->panel_type = '';
        if ($this->panel_sid !== '') {
            $q = $db->prepare('SELECT p.type FROM auth_sessions s JOIN auth_principals p ON p.id = s.principal_id WHERE s.id = :id');
            if ($q) {
                $q->bindValue(':id', $this->panel_sid, SQLITE3_TEXT);
                $r = $q->execute();
                $t = $r ? $r->fetchArray(SQLITE3_ASSOC) : false;
                $this->panel_type = is_array($t) ? (string) $t['type'] : '';
            }
        }

        return (string) $row['email'];
    }

    private function master_password()
    {
        static $pass = null;
        if ($pass !== null) {
            return $pass;
        }

        $pass = '';
        $db   = $this->open_db();
        if (!$db) {
            return $pass;
        }

        $stmt = $db->prepare('SELECT value FROM settings WHERE name = :n');
        if (!$stmt) {
            return $pass;
        }
        $stmt->bindValue(':n', 'webmail-master-pass', SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;

        if (is_array($row) && isset($row['value'])) {
            $pass = (string) $row['value'];
        }

        return $pass;
    }

    private function open_db()
    {
        static $db = false;
        if ($db !== false) {
            return $db;
        }

        $db = null;
        if (!class_exists('SQLite3') || !is_readable($this->db_path)) {
            return $db;
        }
        try {
            $db = new SQLite3($this->db_path, SQLITE3_OPEN_READWRITE);
            $db->busyTimeout(2000);
        } catch (Exception $e) {
            $db = null;
        }

        return $db;
    }
}
